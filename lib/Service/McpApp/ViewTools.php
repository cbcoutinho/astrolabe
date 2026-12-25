<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Service\McpApp;

use Mcp\Schema\Content\TextResourceContents;
use Mcp\Schema\ResourceDefinition;
use Mcp\Schema\Tool;
use OCA\Astrolabe\Service\Mcp\McpClientFactory;
use OCP\ICache;
use OCP\ICacheFactory;
use Psr\Log\LoggerInterface;

/**
 * The tools a ui:// view may call through the host, discovered from the MCP
 * server rather than listed here.
 *
 * The server publishes the scopes each viewer tool needs in its
 * `_meta["nextcloud-mcp/scopes"]`, and the union on the view resource. tools/list
 * hides a tool whose scopes the token lacks, so the view's tools are listed with
 * a token requesting that union; the IdP narrows it to what this user may have,
 * which is how a user without files.write never gets apply_changes. Each call is
 * then made with a token for that tool's own scopes, except the view's launch
 * tool, which gets the scopes of all the tools listed ({@see self::scopesFor()}).
 *
 * Trust: this trusts the configured MCP server to say which of its tools a
 * view may call and which scopes they need, as it is already trusted with
 * the user's tokens and data. The host's own guarantees do not depend on it:
 * the IdP caps every token at the user's grant and the Astrolabe client's
 * allowed scopes, scopes must be well-formed, only tools bound to this view
 * or marked for it and visible to apps are reachable, and a tool not
 * declared read-only waits for the user's confirmation.
 *
 * @psalm-suppress ClassMustBeFinal — kept non-final so the controller tests can mock it.
 */
class ViewTools {
	public const SCOPES_META_KEY = 'nextcloud-mcp/scopes';
	public const EFFECT_META_KEY = 'nextcloud-mcp/effect';
	/** Where a host may offer a view's launch tool (nextcloud-mcp-server ADR-044 §3). */
	public const LAUNCH_META_KEY = 'nextcloud-mcp/launch';
	/**
	 * The views that may call a tool without the tool opening them
	 * (nextcloud-mcp-server ADR-043 §4): such a tool is published without
	 * `_meta.ui.resourceUri`, so a model call of it opens no view.
	 */
	public const VIEWS_META_KEY = 'nextcloud-mcp/views';
	/**
	 * C7: a person-confirmed tool (nextcloud-mcp-server ADR-047). Only the
	 * literal `true` counts; the host then records the person's confirmation
	 * for the MCP server to consume ({@see PersonConfirmation}).
	 */
	public const PERSON_META_KEY = 'nextcloud-mcp/person';
	/** The document viewer McpAppHost.vue embeds. */
	public const DOCUMENT_VIEWER_URI = 'ui://nextcloud-mcp/document-viewer.html';
	/**
	 * The record viewer (nextcloud-mcp-server 0.237.0+) for notes, Deck cards,
	 * news items and mail: its launch tool open_record takes a doc_type and doc_id.
	 */
	public const RECORD_VIEWER_URI = 'ui://nextcloud-mcp/record-viewer.html';
	/**
	 * Each built-in view's launch tool, whose result describes the whole view:
	 * it is minted with the scopes of all the view's tools ({@see self::scopesFor()}).
	 * Any other view's launch tool is the one publishing {@see self::LAUNCH_META_KEY}.
	 * These two keep their own routing (viewerChoice.js), so launchEntries()
	 * leaves them out.
	 */
	public const LAUNCH_TOOLS = [
		self::DOCUMENT_VIEWER_URI => 'open_document',
		self::RECORD_VIEWER_URI => 'open_record',
	];
	/** Longest view URI accepted: each distinct URI costs a lookup and a cache entry. */
	public const MAX_URI = 512;
	/**
	 * Short: a server upgrade or a changed scope grant shows up within minutes.
	 * The key is the user and URI, not their grant, so for up to this long a
	 * user who lost a scope still sees the tool, whose call then fails at the
	 * IdP (every token is capped there), and one who gained it waits.
	 */
	private const TTL = 300;
	/** An empty answer is kept briefly: an upgrade shows up fast, a flood does not reconnect. */
	public const EMPTY_TTL = 30;
	/** Room for a tool title in the host's confirmation. */
	private const MAX_TITLE = 80;
	/** An argument name worth passing to the page. */
	private const PARAM_PATTERN = '/^[A-Za-z_]\w{0,63}\z/';
	/** Most argument names kept per tool. */
	private const MAX_PARAMS = 32;
	/** An enum value worth passing to the page, such as a doc type ("collective_page"). */
	private const ENUM_VALUE_PATTERN = '/^[A-Za-z0-9_.\-]{1,64}\z/';
	/** Most values kept per enum. */
	private const MAX_ENUM_VALUES = 32;
	/** An OAuth scope token as the MCP server names them (e.g. "files.read"). */
	private const SCOPE_PATTERN = '/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\z/';
	/** A launch label: plain text, as the server validates it. */
	private const LABEL_PATTERN = '/^[^\x00-\x1f<>]{1,40}\z/u';
	/** A MIME type a file_action applies to, e.g. application/pdf. */
	/** A Material Design Icons name, as the server publishes it; never a URL or markup. */
	private const ICON_PATTERN = '/^[a-z0-9]+(-[a-z0-9]+)*\z/';
	private const MAX_ICON = 64;
	private const MIME_PATTERN = '/^[a-z0-9][a-z0-9.+-]{0,63}\/[a-z0-9][a-z0-9.+-]{0,63}\z/';
	/** Most launchable views offered: each costs a listing per page load. */
	private const MAX_VIEWS = 16;
	/** Most views one tool's {@see self::VIEWS_META_KEY} marker may name. */
	private const MAX_MARKED_VIEWS = 16;

	private ICache $cache;

	/** @psalm-suppress PossiblyUnusedMethod — constructed via DI. */
	public function __construct(
		private McpClientFactory $clientFactory,
		ICacheFactory $cacheFactory,
		private LoggerInterface $logger,
	) {
		// Bump the version when the entry shape changes; isEntries() drops a stale one anyway.
		$this->cache = $cacheFactory->createDistributed('astrolabe-mcp-app-tools-v8');
	}

	/**
	 * Name => what calling it needs, for the tools `$uri` may call as `$userId`.
	 *
	 * @return array<string, array{scopes: string, write: bool, title: string, params: list<string>, person?: bool, enums?: array<string, list<string>>, launch?: array{placement: string, label: string, icon: string, mime_types: list<string>}}>
	 * @throws \Throwable when the MCP server cannot be reached; nothing is cached then
	 */
	public function forView(string $userId, string $uri): array {
		$key = hash('sha256', json_encode([$userId, $uri], JSON_THROW_ON_ERROR));
		/** @var mixed $cached */
		$cached = $this->cache->get($key);
		if (self::isEntries($cached)) {
			return $cached;
		}
		// The resource needs no scope; its _meta names the ones to list with.
		$client = $this->clientFactory->connect($userId, '', true);
		try {
			$contents = $client->readResource($uri)->contents[0] ?? null;
		} finally {
			$client->disconnect();
		}
		$scopes = self::scopes($contents instanceof TextResourceContents ? $contents->meta : null);
		$tools = [];
		if ($scopes !== '') {
			$client = $this->clientFactory->connect($userId, $scopes, true);
			try {
				$tools = self::fromListing($client->listTools()->tools, $uri);
			} finally {
				$client->disconnect();
			}
		}
		// An empty answer (an older server, or none of its tools reachable) is
		// cached only briefly, so a server upgrade takes effect within seconds.
		$this->cache->set($key, $tools, $tools === [] ? self::EMPTY_TTL : self::TTL);
		return $tools;
	}

	/**
	 * The tools in a tools/list result that `$uri` may call: bound to that view
	 * (`_meta.ui.resourceUri`) or marked for it ({@see self::VIEWS_META_KEY}),
	 * visible to apps, and publishing their scopes. A tool without published
	 * scopes is left out (fail closed): there is no token to mint for it.
	 *
	 * The marker grants the call only (ADR-0002 §6): a marked tool's launch is
	 * ignored, and a built-in view's launch tool must be bound to it.
	 *
	 * @param array<array-key, Tool> $listed
	 * @return array<string, array{scopes: string, write: bool, title: string, params: list<string>, person?: bool, enums?: array<string, list<string>>, launch?: array{placement: string, label: string, icon: string, mime_types: list<string>}}>
	 */
	public static function fromListing(array $listed, string $uri): array {
		$tools = [];
		foreach ($listed as $tool) {
			$bound = self::reach($tool, $uri);
			$scopes = $bound === null ? '' : self::scopes($tool->meta);
			if ($scopes === '') {
				continue;
			}
			// Anything not declared read-only is a write, which the host confirms,
			// except one that says it changes only records the MCP server keeps
			// (nextcloud-mcp-server ADR-046 §4), never the user's files.
			$entry = [
				'scopes' => $scopes,
				'write' => $tool->annotations?->readOnlyHint !== true && ($tool->meta[self::EFFECT_META_KEY] ?? null) !== 'record',
				// What the host names in its confirmation.
				'title' => mb_substr(self::title($tool), 0, self::MAX_TITLE),
				// What the page probes for server features (ADR-0001 §2), such as
				// `offset` on a paged read_document_bytes.
				'params' => self::params($tool),
			];
			// Person-confirmed (C7): only a write can be, and only the literal true.
			if ($entry['write'] && ($tool->meta[self::PERSON_META_KEY] ?? null) === true) {
				$entry['person'] = true;
			}
			// What the page reads server support from (ADR-0001 §2), such as
			// the doc types open_record's `doc_type` takes. Only present when
			// the tool has an enum argument.
			$enums = self::enums($tool);
			if ($enums !== []) {
				$entry['enums'] = $enums;
			}
			// Where the host may offer it; a malformed launch is not offered, nor
			// one on a tool only marked for this view.
			$launch = $bound ? self::launch($tool->meta) : null;
			if ($launch !== null) {
				$entry['launch'] = $launch;
			}
			$tools[$tool->name] = $entry;
		}
		return $tools;
	}

	/**
	 * How `$tool` reaches the view at `$uri`: true when bound to it, false when
	 * only marked for it, null when the view may not call it (neither, or not
	 * visible to apps). A built-in view's launch tool ({@see self::LAUNCH_TOOLS})
	 * must be bound: the marker grants the call only, never the launch.
	 */
	private static function reach(Tool $tool, string $uri): ?bool {
		$ui = $tool->meta['ui'] ?? [];
		if (!is_array($ui)) {
			return null;
		}
		$bound = ($ui['resourceUri'] ?? null) === $uri;
		$marked = !$bound && in_array($uri, self::views($tool->meta), true)
			&& (self::LAUNCH_TOOLS[$uri] ?? null) !== $tool->name;
		// MCP Apps: no visibility means ["model", "app"].
		$visibility = $ui['visibility'] ?? ['model', 'app'];
		if (!($bound || $marked) || !is_array($visibility) || !in_array('app', $visibility, true)) {
			return null;
		}
		return $bound;
	}

	/**
	 * The launch tools of the views other than the built-in ones, for the page
	 * to offer (nextcloud-mcp-server ADR-044 §3): found from resources/list,
	 * each view then listed as {@see self::forView()} lists it, so a launch
	 * tool is offered only when the user could call it. A view whose listing
	 * fails is left out, so one broken plugin view does not hide the others.
	 *
	 * @return list<array{uri: string, tool: string, placement: string, label: string, icon: string, mime_types: list<string>, params: list<string>}>
	 * @throws \Throwable when the MCP server cannot be reached
	 */
	public function launchEntries(string $userId): array {
		$client = $this->clientFactory->connect($userId, '', true);
		try {
			$resources = $client->listResources()->resources;
		} finally {
			$client->disconnect();
		}
		$entries = [];
		foreach (self::launchableViews($resources) as $uri) {
			try {
				$tools = $this->forView($userId, $uri);
			} catch (\Throwable $e) {
				$this->logger->warning('Could not list the tools of view {uri}; not offering its launch tool', ['uri' => $uri, 'exception' => $e]);
				continue;
			}
			foreach ($tools as $name => $tool) {
				if (isset($tool['launch'])) {
					$entries[] = ['uri' => $uri, 'tool' => $name, ...$tool['launch'], 'params' => $tool['params']];
					break;  // one launch tool per view
				}
			}
		}
		return $entries;
	}

	/**
	 * The launch tool of the view at `$uri` among its listed tools: the
	 * built-in one ({@see self::LAUNCH_TOOLS}), else the one publishing a
	 * launch; null when neither is listed for this user.
	 *
	 * @param array<string, array{launch?: array<array-key, mixed>, ...}> $tools as forView() returned them
	 */
	public static function launchTool(array $tools, string $uri): ?string {
		$builtIn = self::LAUNCH_TOOLS[$uri] ?? null;
		if ($builtIn !== null) {
			return isset($tools[$builtIn]) ? $builtIn : null;
		}
		foreach ($tools as $name => $tool) {
			if (isset($tool['launch'])) {
				return $name;
			}
		}
		return null;
	}

	/**
	 * The views a tool's {@see self::VIEWS_META_KEY} marker names, or [] when it
	 * has none or the marker is malformed as a whole (fail closed): not a list
	 * of strings, empty, over the cap, holding a duplicate, or an entry that is
	 * not a view URI.
	 *
	 * @param array<array-key, mixed>|null $meta
	 * @return list<string>
	 */
	public static function views(?array $meta): array {
		$views = $meta[self::VIEWS_META_KEY] ?? null;
		if (!self::isNameList($views) || $views === [] || count($views) > self::MAX_MARKED_VIEWS
			|| count(array_unique($views)) !== count($views)) {
			return [];
		}
		foreach ($views as $view) {
			if (!self::isViewUri($view)) {
				return [];
			}
		}
		return $views;
	}

	/** Whether `$uri` is well formed enough to be a view: ui://, and capped in length. */
	public static function isViewUri(string $uri): bool {
		return str_starts_with($uri, 'ui://') && strlen($uri) <= self::MAX_URI
			&& preg_match('/[\s\x00-\x1f"<>]/', $uri) !== 1;
	}

	/**
	 * The ui:// views in a resources/list result worth listing for launch
	 * tools: not a built-in one, with a well-formed URI, publishing scopes.
	 *
	 * @param array<array-key, ResourceDefinition> $resources
	 * @return list<string>
	 */
	public static function launchableViews(array $resources): array {
		$uris = [];
		foreach ($resources as $resource) {
			$uri = $resource->uri;
			if (self::isViewUri($uri) && !isset(self::LAUNCH_TOOLS[$uri]) && self::scopes($resource->meta) !== '') {
				$uris[$uri] = true;
			}
		}
		return array_slice(array_keys($uris), 0, self::MAX_VIEWS);
	}

	/**
	 * A tool's published launch, or null when it has none or any part is
	 * malformed. This host offers file_action and navigation; a file_action
	 * without MIME types applies to no file, and navigation applies to none.
	 * `icon` is '' when absent or malformed: the page then uses its default.
	 *
	 * @param array<array-key, mixed>|null $meta
	 * @return array{placement: string, label: string, icon: string, mime_types: list<string>}|null
	 */
	public static function launch(?array $meta): ?array {
		$launch = $meta[self::LAUNCH_META_KEY] ?? null;
		if (!is_array($launch)) {
			return null;
		}
		$placement = $launch['placement'] ?? null;
		$label = $launch['label'] ?? null;
		if (!in_array($placement, ['file_action', 'navigation'], true)
			|| !is_string($label) || preg_match(self::LABEL_PATTERN, $label) !== 1) {
			return null;
		}
		$icon = $launch['icon'] ?? '';
		if (!is_string($icon) || strlen($icon) > self::MAX_ICON || preg_match(self::ICON_PATTERN, $icon) !== 1) {
			$icon = '';
		}
		$mimes = $placement === 'file_action' ? $launch['applies_to']['mime_types'] ?? [] : [];
		if (!self::isNameList($mimes) || count($mimes) > self::MAX_ENUM_VALUES) {
			return null;
		}
		foreach ($mimes as $mime) {
			if (preg_match(self::MIME_PATTERN, $mime) !== 1) {
				return null;
			}
		}
		return ['placement' => $placement, 'label' => $label, 'icon' => $icon, 'mime_types' => $mimes];
	}

	/**
	 * The argument names in the tool's inputSchema, capped in count and length:
	 * the page only tests for names it knows.
	 *
	 * @return list<string>
	 */
	private static function params(Tool $tool): array {
		$properties = $tool->inputSchema['properties'] ?? null;
		if (!is_array($properties)) {
			return [];
		}
		$names = [];
		foreach (array_keys($properties) as $name) {
			if (is_string($name) && preg_match(self::PARAM_PATTERN, $name) === 1) {
				$names[] = $name;
			}
		}
		return array_slice($names, 0, self::MAX_PARAMS);
	}

	/**
	 * Argument name => its enum's string values, for the arguments in the
	 * tool's inputSchema that declare one. Names and values are capped and
	 * must be well formed; anything else is left out.
	 *
	 * @return array<string, list<string>>
	 */
	private static function enums(Tool $tool): array {
		$properties = $tool->inputSchema['properties'] ?? null;
		if (!is_array($properties)) {
			return [];
		}
		$enums = [];
		/** @psalm-suppress MixedAssignment inputSchema is untyped JSON */
		foreach ($properties as $name => $schema) {
			if (count($enums) >= self::MAX_PARAMS) {
				break;
			}
			if (!is_string($name) || preg_match(self::PARAM_PATTERN, $name) !== 1
				|| !is_array($schema) || !is_array($schema['enum'] ?? null)) {
				continue;
			}
			$values = [];
			/** @psalm-suppress MixedAssignment enum values are untyped JSON */
			foreach ($schema['enum'] as $value) {
				if (is_string($value) && preg_match(self::ENUM_VALUE_PATTERN, $value) === 1) {
					$values[] = $value;
				}
			}
			if ($values !== []) {
				$enums[$name] = array_slice(array_values(array_unique($values)), 0, self::MAX_ENUM_VALUES);
			}
		}
		return $enums;
	}

	/** The first non-empty of the tool's title, its annotations' title and its name. */
	private static function title(Tool $tool): string {
		foreach ([$tool->title, $tool->annotations?->title] as $title) {
			if ($title !== null && $title !== '') {
				return $title;
			}
		}
		return $tool->name;
	}

	/**
	 * Whether a cached value has the shape forView() returns, so an entry from
	 * an older shape (or anything else in the cache) is looked up again
	 * instead of failing later.
	 *
	 * @psalm-assert-if-true array<string, array{scopes: string, write: bool, title: string, params: list<string>, person?: bool, enums?: array<string, list<string>>, launch?: array{placement: string, label: string, icon: string, mime_types: list<string>}}> $value
	 */
	public static function isEntries(mixed $value): bool {
		if (!is_array($value)) {
			return false;
		}
		foreach ($value as $name => $tool) {
			if (!is_string($name) || !is_array($tool)
				|| !is_string($tool['scopes'] ?? null) || !is_bool($tool['write'] ?? null) || !is_string($tool['title'] ?? null)
				|| !self::isNameList($tool['params'] ?? null)
				|| (array_key_exists('person', $tool) && !is_bool($tool['person']))
				|| (array_key_exists('enums', $tool) && !self::isEnumMap($tool['enums']))
				|| (array_key_exists('launch', $tool) && !self::isLaunch($tool['launch']))) {
				return false;
			}
		}
		return true;
	}

	/** @psalm-assert-if-true array{placement: string, label: string, icon: string, mime_types: list<string>} $value */
	private static function isLaunch(mixed $value): bool {
		return is_array($value) && is_string($value['placement'] ?? null) && is_string($value['label'] ?? null)
			&& is_string($value['icon'] ?? null) && self::isNameList($value['mime_types'] ?? null);
	}

	/** @psalm-assert-if-true array<string, list<string>> $value */
	private static function isEnumMap(mixed $value): bool {
		if (!is_array($value)) {
			return false;
		}
		foreach ($value as $name => $values) {
			if (!is_string($name) || !self::isNameList($values)) {
				return false;
			}
		}
		return true;
	}

	/** @psalm-assert-if-true list<string> $value */
	private static function isNameList(mixed $value): bool {
		if (!is_array($value) || !array_is_list($value)) {
			return false;
		}
		foreach ($value as $item) {
			if (!is_string($item)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The scopes to mint for calling `$name` from `$uri`, given the view's tools
	 * as forView() returned them.
	 *
	 * Every tool gets its own scopes, except the view's launch tool
	 * ({@see self::LAUNCH_TOOLS}, or the tool publishing a launch): its result's `can` (e.g. `can.save`) tells the
	 * view what the user may do in the whole view, which the server derives from
	 * the token's scopes. So it gets the union of the scopes of the tools listed
	 * for this user. That listing was made with a token the IdP had already
	 * narrowed to the user's grant, and tools/list hides a tool whose scopes the
	 * token lacks, so the union never names a scope the user lacks: a user
	 * without files.write has no apply_changes, and opens read-only.
	 *
	 * @param array<string, array{scopes: string, write: bool, title: string, params: list<string>, person?: bool, enums?: array<string, list<string>>, launch?: array{placement: string, label: string, icon: string, mime_types: list<string>}}> $tools
	 */
	public static function scopesFor(array $tools, string $uri, string $name): string {
		$own = $tools[$name]['scopes'] ?? '';
		$launch = (self::LAUNCH_TOOLS[$uri] ?? null) === $name || isset($tools[$name]['launch']);
		if ($own === '' || !$launch) {
			return $own;
		}
		$union = [];
		foreach ([$tools[$name], ...array_values($tools)] as $tool) {
			foreach (explode(' ', $tool['scopes']) as $scope) {
				if ($scope !== '') {
					$union[$scope] = true;
				}
			}
		}
		return implode(' ', array_keys($union));
	}

	/**
	 * The published scopes as a space-separated list, or '' when there are none
	 * or any is malformed (all or nothing: a half-read list would mint the wrong token).
	 *
	 * @param array<array-key, mixed>|null $meta
	 */
	public static function scopes(?array $meta): string {
		$scopes = $meta[self::SCOPES_META_KEY] ?? null;
		if (!is_array($scopes) || $scopes === []) {
			return '';
		}
		foreach ($scopes as $scope) {
			if (!is_string($scope) || preg_match(self::SCOPE_PATTERN, $scope) !== 1) {
				return '';
			}
		}
		/** @var list<string> $scopes */
		return implode(' ', array_values(array_unique($scopes)));
	}
}
