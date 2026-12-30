<?php

declare(strict_types=1);

namespace OCA\Astrolabe\AppInfo;

use GuzzleHttp\Psr7\HttpFactory;
use OCA\Astrolabe\Capabilities;
use OCA\Astrolabe\Http\NextcloudPsr18Client;
use OCA\Astrolabe\Listener\AstrolabeAdminSettingsListener;
use OCA\Astrolabe\Listener\SyncEventListener;
use OCA\Astrolabe\Search\SemanticSearchProvider;
use OCA\Astrolabe\Service\Assistant\AssistantCapabilities;
use OCA\Astrolabe\Service\WebhookPresets;
use OCA\Astrolabe\Settings\Admin;
use OCA\Astrolabe\Settings\AstrolabeAgentSettings;
use OCA\Astrolabe\TaskProcessing\ContextAgentProvider;
use OCA\Astrolabe\TaskProcessing\MultimodalContextAgentProvider;
use OCA\Astrolabe\TaskProcessing\OptionsAwareContextAgentProvider;
use OCA\Astrolabe\TaskProcessing\OptionsAwareMultimodalContextAgentProvider;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\Settings\Events\DeclarativeSettingsGetValueEvent;
use OCP\Settings\Events\DeclarativeSettingsSetValueEvent;
use Psr\Container\ContainerInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;

class Application extends App implements IBootstrap {
	public const APP_ID = 'astrolabe';

	/** Nextcloud 35's interface for providers that receive the task's options (a string: the interface does not exist on 33 and 34). */
	public const OPTIONS_AWARE_PROVIDER = 'OCP\TaskProcessing\ISynchronousOptionsAwareProvider';

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	public function register(IRegistrationContext $context): void {
		// PSR-18 / PSR-17 plumbing for McpServerClient. Production wraps
		// Nextcloud's IClient (preserving its TLS / proxy / DNS config) behind
		// the standard ClientInterface; contract and unit tests swap in any
		// PSR-18 client (e.g. the Pact mock server).
		$context->registerService(ClientInterface::class, function (ContainerInterface $c): ClientInterface {
			$clientService = $c->get(IClientService::class);
			return new NextcloudPsr18Client($clientService->newClient());
		});
		$context->registerService(HttpFactory::class, static fn (): HttpFactory => new HttpFactory());
		$context->registerServiceAlias(RequestFactoryInterface::class, HttpFactory::class);
		$context->registerServiceAlias(StreamFactoryInterface::class, HttpFactory::class);

		// MCP App document viewer as a rich reference, e.g. in the Assistant chat (POC)
		$context->registerReferenceProvider(\OCA\Astrolabe\Reference\McpAppReferenceProvider::class);
		$context->registerEventListener(
			\OCP\Collaboration\Reference\RenderReferenceEvent::class,
			\OCA\Astrolabe\Listener\McpAppReferenceListener::class,
		);

		// Register unified search provider for semantic search
		$context->registerSearchProvider(SemanticSearchProvider::class);

		// Advertise admin-approved searchable sources to the MCP server via the
		// OCS capabilities endpoint.
		$context->registerCapability(Capabilities::class);

		// Register declarative admin settings
		$context->registerDeclarativeSettings(AstrolabeAgentSettings::class);

		// Register event listeners for declarative settings
		$context->registerEventListener(
			DeclarativeSettingsGetValueEvent::class,
			AstrolabeAdminSettingsListener::class
		);
		$context->registerEventListener(
			DeclarativeSettingsSetValueEvent::class,
			AstrolabeAdminSettingsListener::class
		);

		// Take over the Assistant's agent chat — but only when the admin has asked
		// for it. Assistant treats the task type as available the moment any
		// provider registers, so registering unconditionally would silently
		// rewire every chat on the instance. Read directly from app config rather
		// than via AssistantCapabilities: asking IManager which task types exist
		// while it is still collecting providers would recurse.
		$enabled = $this->agentEnabled();
		// Attachments: only on Nextcloud 35 (the task type class exists) and
		// only when a multimodal chat provider was seen, else the Assistant
		// shows an attach button that could only fail. The flag comes from
		// AssistantCapabilities, for the same recursion reason as above.
		$providers = self::agentProviders(
			$enabled,
			class_exists(MultimodalContextAgentProvider::TASK_TYPE_CLASS),
			$enabled && $this->appConfigBool(AssistantCapabilities::MULTIMODAL_CHAT_KNOWN),
			// Nextcloud 35: the providers that report the agent's tool steps.
			interface_exists(self::OPTIONS_AWARE_PROVIDER),
		);
		foreach ($providers as $provider) {
			$context->registerTaskProcessingProvider($provider);
		}
	}

	/**
	 * The agent providers to register. The text provider whenever the admin
	 * toggle is on (the Assistant offers agent mode only with it), the
	 * multimodal one only when all three conditions hold. Where the
	 * options-aware interface exists (Nextcloud 35), their subclasses that
	 * implement it, with the same provider IDs; elsewhere those subclasses are
	 * never loaded, since they name an interface that does not exist.
	 *
	 * @return list<class-string<\OCP\TaskProcessing\IProvider>>
	 */
	public static function agentProviders(bool $agentEnabled, bool $taskTypeExists, bool $multimodalChatKnown, bool $optionsAware = false): array {
		if (!$agentEnabled) {
			return [];
		}
		$providers = [$optionsAware ? OptionsAwareContextAgentProvider::class : ContextAgentProvider::class];
		if ($taskTypeExists && $multimodalChatKnown) {
			$providers[] = $optionsAware ? OptionsAwareMultimodalContextAgentProvider::class : MultimodalContextAgentProvider::class;
		}
		return $providers;
	}

	private function appConfigBool(string $key): bool {
		try {
			return \OCP\Server::get(IAppConfig::class)->getValueBool(self::APP_ID, $key, false);
		} catch (\Throwable) {
			return false;
		}
	}

	private function agentEnabled(): bool {
		try {
			$appConfig = \OCP\Server::get(IAppConfig::class);
			return $appConfig->getValueBool(
				self::APP_ID,
				Admin::SETTING_AGENT_ENABLED,
				Admin::DEFAULT_AGENT_ENABLED,
			);
		} catch (\Throwable $e) {
			// register() runs on every request including installation, when the
			// config table may not be readable yet. Defaulting to off means a
			// failure here cannot hijack the Assistant.
			//
			// Logged because "not installed yet" and "the container is broken"
			// look identical from here, and the second one would otherwise
			// disable the agent permanently without ever saying so. Best effort:
			// during installation the logger may be no more available than the
			// config was.
			try {
				\OCP\Server::get(LoggerInterface::class)->debug(
					'Could not read the Astrolabe agent toggle; leaving the provider unregistered',
					['exception' => $e, 'app' => self::APP_ID],
				);
			} catch (\Throwable) {
				// Nothing left to report with.
			}

			return false;
		}
	}

	public function boot(IBootContext $context): void {
		// Subscribe our native sync listener to exactly the event classes of the
		// presets the admin has enabled (mirrors webhook_listeners' dynamic
		// registration). Config is read fresh each request, so toggling a preset
		// takes effect on the next request with no cache to invalidate.
		// addServiceListener() takes a string class name, so subscribing to an
		// event from an app that isn't installed is harmless — it simply never fires.
		$context->injectFn(function (IEventDispatcher $dispatcher, IAppConfig $appConfig): void {
			if (!$appConfig->getValueBool(self::APP_ID, Admin::SETTING_NATIVE_SYNC_ENABLED, Admin::DEFAULT_NATIVE_SYNC_ENABLED)) {
				return;
			}

			$enabledPresets = WebhookPresets::decodeEnabledPresetIds(
				$appConfig->getValueString(self::APP_ID, Admin::SETTING_ENABLED_SYNC_PRESETS, Admin::DEFAULT_ENABLED_SYNC_PRESETS),
			);

			$eventClasses = [];
			foreach ($enabledPresets as $presetId) {
				foreach (WebhookPresets::getPresetEvents($presetId) as $eventClass) {
					$eventClasses[$eventClass] = true;
				}
			}

			foreach (array_keys($eventClasses) as $eventClass) {
				$dispatcher->addServiceListener($eventClass, SyncEventListener::class, -1);
			}
		});
	}
}
