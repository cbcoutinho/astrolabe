<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Listener;

use OCA\Astrolabe\AppInfo\Application;
use OCA\Astrolabe\BackgroundJob\SyncEventDeliveryJob;
use OCA\Astrolabe\Service\WebhookEventFilter;
use OCA\Astrolabe\Service\WebhookPresets;
use OCA\Astrolabe\Settings\Admin;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\EventDispatcher\IWebhookCompatibleEvent;
use OCP\Files\Events\Node\AbstractNodeEvent;
use OCP\Files\Events\Node\AbstractNodesEvent;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\Node;
use OCP\IAppConfig;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Native replacement for the previous "register webhooks via the MCP server"
 * path: reacts to Nextcloud node/tag (and app) events and enqueues delivery of
 * the exact webhook envelope Nextcloud's own webhook engine would POST to the
 * MCP server's ingress ``/webhooks/nextcloud``.
 *
 * Subscribed dynamically at boot (see {@see Application::boot()}) to only the
 * event classes of the presets the admin has enabled, so this handler is never
 * woken for events we don't care about. Mirrors the shape of core's
 * `webhook_listeners` `WebhooksEventListener`: build the envelope, apply the
 * preset filter, enqueue an async delivery job rather than calling out inline.
 *
 * @template-implements IEventListener<Event>
 */
final class SyncEventListener implements IEventListener {
	/**
	 * The mount provider class of every Collectives mount (CollectiveMountPoint
	 * passes it to core's MountPoint). Compared as a string: Collectives may
	 * not be installed, and Astrolabe never loads its classes.
	 */
	public const COLLECTIVES_MOUNT_PROVIDER = 'OCA\\Collectives\\Mount\\MountProvider';
	/** Fallback detection: the storage wrapper Collectives puts on a collective's folder. */
	public const COLLECTIVES_STORAGE = 'OCA\\Collectives\\Mount\\CollectiveStorage';

	/** @psalm-suppress PossiblyUnusedMethod — constructed via DI. */
	public function __construct(
		private IJobList $jobList,
		private IUserSession $userSession,
		private IAppConfig $appConfig,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		// Only events that can serialize themselves for a webhook are deliverable;
		// this is also what core's webhook engine requires.
		if (!$event instanceof IWebhookCompatibleEvent) {
			return;
		}

		if (!$this->appConfig->getValueBool(Application::APP_ID, Admin::SETTING_NATIVE_SYNC_ENABLED, Admin::DEFAULT_NATIVE_SYNC_ENABLED)) {
			return;
		}
		$enabledPresets = $this->enabledPresets();
		if ($enabledPresets === []) {
			return;
		}

		// Build the envelope and enqueue delivery. This runs synchronously on the
		// triggering file/tag operation's request, so it must never throw: a bug
		// in envelope-building, in Collectives mount detection, or a transient
		// IJobList::add() failure would otherwise turn a routine file save into
		// a 500 — the exact failure the async QueuedJob design exists to prevent.
		// Fail closed: log and drop the event (the MCP polling scanner
		// reconciles anything not delivered).
		try {
			// The Collectives marker goes on before the preset loop, so it is
			// present whichever enabled preset matches first (files_sync also
			// covers a page write, and would otherwise deliver it unmarked).
			$collective = null;
			if (in_array(WebhookPresets::COLLECTIVES_PRESET_ID, $enabledPresets, true)) {
				try {
					$collective = $this->collectiveMarker($event);
				} catch (\Throwable $e) {
					// Unmarked, the event still reaches any other preset that
					// matches it (files_sync); the scanner picks the page up.
					$this->logger->debug('Could not tell whether a node is on a Collectives mount', ['error' => $e->getMessage()]);
				}
			}

			$user = $collective !== null ? $this->resolveActingUser($event) : $this->resolveUser($event);
			if ($user === null) {
				// The MCP ingress drops an envelope with a null user, so there is
				// nothing to deliver. Common in contexts we can't attribute.
				$this->logger->debug('Skipping sync event with no resolvable user', ['event_class' => $event::class]);
				return;
			}

			$eventData = $event->getWebhookSerializable();
			$eventData['class'] = $event::class;
			if ($collective !== null) {
				$eventData['collective'] = $collective;
			}
			$envelope = [
				'event' => $eventData,
				'user' => $user,
				'time' => time(),
			];

			// Enqueue at most one delivery for this fired event even when several
			// enabled presets cover the same event class (e.g. Notes + All-Files both
			// listen for NodeWrittenEvent): the payload is identical, so a second
			// delivery would be redundant. Deliver on the first matching filter.
			foreach ($enabledPresets as $presetId) {
				$preset = WebhookPresets::getPreset($presetId);
				if ($preset === null || !isset($preset['events']) || !is_array($preset['events'])) {
					continue;
				}
				/** @var mixed $presetEvent */
				foreach ($preset['events'] as $presetEvent) {
					if (!is_array($presetEvent) || ($presetEvent['event'] ?? null) !== $event::class) {
						continue;
					}
					/** @psalm-suppress MixedAssignment preset filter is an untyped array literal */
					$rawFilter = $presetEvent['filter'] ?? [];
					$filter = is_array($rawFilter) ? $rawFilter : [];
					if (WebhookEventFilter::matches($filter, $envelope)) {
						$this->jobList->add(SyncEventDeliveryJob::class, [$envelope, bin2hex(random_bytes(5))]);
						return;
					}
				}
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to enqueue sync event; dropping (scanner will reconcile)', [
				'event_class' => $event::class,
				'error' => $e->getMessage(),
			]);
		}
	}

	/**
	 * The preset ids the admin has enabled (JSON list app-config).
	 *
	 * @return list<string>
	 */
	private function enabledPresets(): array {
		return WebhookPresets::decodeEnabledPresetIds(
			$this->appConfig->getValueString(Application::APP_ID, Admin::SETTING_ENABLED_SYNC_PRESETS, Admin::DEFAULT_ENABLED_SYNC_PRESETS),
		);
	}

	/**
	 * The `event.collective` marker for a create or write whose node, or a
	 * rename whose target, lies on a Collectives mount; null for anything else,
	 * including every delete event.
	 *
	 * Detection uses the mount's provider class, which every collective's
	 * mount reports, and falls back to the storage wrapper class. The
	 * collective id is the mount's folder id (Collectives mounts a collective's
	 * folder under the collective's own id); it is left out when unreadable or
	 * not a positive integer, and the MCP server then resolves it.
	 *
	 * @return array{source: string, id?: int}|null
	 * @psalm-suppress ArgumentTypeCoercion CollectiveStorage is another app's class, named by string
	 */
	private function collectiveMarker(Event $event): ?array {
		if ($event instanceof NodeRenamedEvent) {
			$node = $event->getTarget();
		} elseif ($event instanceof NodeCreatedEvent || $event instanceof NodeWrittenEvent) {
			$node = $event->getNode();
		} else {
			return null;
		}

		$mount = $node->getMountPoint();
		// The storage check is a fallback for Collectives versions whose mounts
		// do not report the mount provider class.
		if ($mount->getMountProvider() !== self::COLLECTIVES_MOUNT_PROVIDER
			&& !$node->getStorage()->instanceOfStorage(self::COLLECTIVES_STORAGE)) {
			return null;
		}

		$marker = ['source' => WebhookPresets::COLLECTIVES_MARKER_SOURCE];
		try {
			/** @psalm-suppress MixedAssignment the folder id is read from another app's mount class */
			$id = method_exists($mount, 'getFolderId') ? $mount->getFolderId() : null;
			if (is_int($id) && $id > 0) {
				$marker['id'] = $id;
			}
		} catch (\Throwable $e) {
			$this->logger->debug('Could not read the collective id of a Collectives mount', ['error' => $e->getMessage()]);
		}
		return $marker;
	}

	/**
	 * The member who changed a Collectives page: the session user, else the uid
	 * segment of the node path (``/{uid}/files/...``, the mount as that member
	 * sees it). Never the storage owner: a collective's storage is not owned by
	 * the member editing it.
	 *
	 * @return array{uid: string, displayName: string}|null
	 */
	private function resolveActingUser(Event $event): ?array {
		$sessionUser = $this->userSession->getUser();
		if ($sessionUser !== null) {
			return ['uid' => $sessionUser->getUID(), 'displayName' => $sessionUser->getDisplayName()];
		}
		$node = $this->eventNode($event);
		return $node !== null ? $this->userFromPath($node) : null;
	}

	/** The node an event is about: a rename's target, or a single-node event's node. */
	private function eventNode(Event $event): ?Node {
		if ($event instanceof AbstractNodesEvent) {
			return $event->getTarget();
		}
		if ($event instanceof AbstractNodeEvent) {
			return $event->getNode();
		}
		return null;
	}

	/**
	 * The first path segment of a node path is the uid (``/{uid}/files/...``).
	 *
	 * @return array{uid: string, displayName: string}|null
	 */
	private function userFromPath(Node $node): ?array {
		try {
			$segments = explode('/', ltrim($node->getPath(), '/'));
			if ($segments[0] !== '') {
				return ['uid' => $segments[0], 'displayName' => $segments[0]];
			}
		} catch (\Throwable $e) {
			$this->logger->debug('Could not read node path for sync event', ['error' => $e->getMessage()]);
		}
		return null;
	}

	/**
	 * Resolve the uid + display name the document belongs to. Used for every
	 * event without the Collectives marker ({@see self::resolveActingUser()}
	 * handles marked ones).
	 *
	 * Prefers the **node owner** over the acting session user for node-carrying
	 * events (`AbstractNodeEvent`/`AbstractNodesEvent` — Files/Notes): these can
	 * fire in a background/cron/WebDAV context with no session, and when an admin
	 * edits another user's file the document (and the MCP per-user app-password
	 * used to index it) belongs to the owner, not the actor. Falls back to the
	 * session user, then to the ``/{uid}/files/...`` path segment.
	 *
	 * **Non-node events (SystemTag `MapperEvent`, Deck, etc.) have no `Node`, so
	 * they use the acting session user.** That's correct for the normal in-session
	 * case (a user tagging a file, editing a card); a tag/card change fired purely
	 * from a background/cron/`occ` context with no session would find no user and
	 * be skipped — an accepted limitation (owner-resolution for those types is a
	 * follow-up), since those events overwhelmingly originate in a user request.
	 *
	 * @return array{uid: string, displayName: string}|null
	 */
	private function resolveUser(Event $event): ?array {
		$node = null;
		try {
			$node = $this->eventNode($event);
			$owner = $node?->getOwner();
			if ($owner !== null) {
				return ['uid' => $owner->getUID(), 'displayName' => $owner->getDisplayName()];
			}
		} catch (\Throwable $e) {
			$this->logger->debug('Could not read node owner for sync event', ['error' => $e->getMessage()]);
		}

		$sessionUser = $this->userSession->getUser();
		if ($sessionUser !== null) {
			return ['uid' => $sessionUser->getUID(), 'displayName' => $sessionUser->getDisplayName()];
		}

		// Last resort: the first path segment of a node path is the owner uid
		// (``/{uid}/files/...``). Only meaningful for node events.
		return $node !== null ? $this->userFromPath($node) : null;
	}
}
