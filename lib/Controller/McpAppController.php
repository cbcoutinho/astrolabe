<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Controller;

use Mcp\Schema\Content\TextResourceContents;
use OCA\Astrolabe\AppInfo\Application;
use OCA\Astrolabe\Http\McpAppViewResponse;
use OCA\Astrolabe\Service\Assistant\AgentException;
use OCA\Astrolabe\Service\Assistant\AgentLoop;
use OCA\Astrolabe\Service\Assistant\AssistantCapabilities;
use OCA\Astrolabe\Service\Mcp\McpClientFactory;
use OCA\Astrolabe\Service\Mcp\McpUnavailableException;
use OCA\Astrolabe\Service\McpApp\InteractiveSession;
use OCA\Astrolabe\Service\McpApp\PersonConfirmation;
use OCA\Astrolabe\Service\McpApp\RedactionProposals;
use OCA\Astrolabe\Service\McpApp\ViewTools;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * MCP Apps host proxy (exploratory POC): the browser-side host relays the
 * view's tools/call, the ui:// resource read and ui/message through here, so
 * every MCP call runs with this user's own minted token.
 *
 * @psalm-api
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
final class McpAppController extends Controller {
	/** Origins kept per CSP directive; a viewer needs one or two. */
	private const MAX_CSP_DOMAINS = 10;
	private const MAX_MESSAGE_CHARS = 4000;
	/** Arguments only a stored proposal supplies to a tool taking redact_text; dropped from what the page sends it. */
	private const PROPOSAL_ARGS = ['proposal' => true, 'redact_text' => true, 'review' => true];
	public const AGENT_UNAVAILABLE = 'The assistant is not available. Reload the page, or ask an administrator to enable it.';

	public function __construct(
		string $appName,
		IRequest $request,
		private McpClientFactory $clientFactory,
		private AgentLoop $agentLoop,
		private IUserSession $userSession,
		private RedactionProposals $proposals,
		private ViewTools $viewTools,
		private LoggerInterface $logger,
		private AssistantCapabilities $assistantCapabilities,
		private PersonConfirmation $personConfirmation,
		private InteractiveSession $interactiveSession,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Relay a view's tools/call. Which tools `$uri` may call, and the scopes to
	 * mint for each, come from the MCP server ({@see ViewTools}). A write needs
	 * `$confirmed`, which the host sets after asking the user. For an ordinary
	 * write that is a UX step against the sandboxed view, which cannot reach
	 * this API: the user's own session could send it.
	 *
	 * For a person-confirmed tool (C7, nextcloud-mcp-server ADR-047) the dialog
	 * is an authorization step: the dialog shows the MCP server's summary of the
	 * change, and a confirmed call is recorded for the MCP server to consume
	 * only from a person's browser session ({@see self::callPersonTool()}).
	 *
	 * `$launch` calls the view's launch tool, whatever `$name` says: a chat
	 * link names only the view, and which tool opens it comes from this
	 * user's listing ({@see ViewTools::launchTool()}), never from the link.
	 *
	 * @param array<string, mixed> $arguments
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	public function callTool(string $name, array $arguments = [], string $uri = '', bool $confirmed = false, bool $launch = false): JSONResponse {
		if (!ViewTools::isViewUri($uri)) {
			return new JSONResponse(['error' => 'Only ui:// views may call tools'], Http::STATUS_BAD_REQUEST);
		}
		try {
			$tools = $this->viewTools->forView($this->uid(), $uri);
		} catch (McpUnavailableException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_SERVICE_UNAVAILABLE);
		} catch (\Throwable $e) {
			return $this->upstreamError("Could not list the viewer's tools", $e);
		}
		if ($tools === []) {
			// Most likely a server from before tools published their scopes
			// (_meta["nextcloud-mcp/scopes"]); say so rather than refuse each tool.
			$this->logger->info('The MCP server published no tools for {uri}; it may predate viewer tool discovery', ['uri' => $uri]);
			return new JSONResponse(['error' => 'The MCP server offers no tools for this view. It may need to be updated.'], Http::STATUS_FORBIDDEN);
		}
		if ($launch) {
			$name = ViewTools::launchTool($tools, $uri) ?? '';
		}
		$tool = $tools[$name] ?? null;
		if ($tool === null) {
			return new JSONResponse(['error' => "Tool '$name' is not available to this app"], Http::STATUS_FORBIDDEN);
		}
		$invalidId = self::normalizeIdArgument($uri, $tool['params'], $arguments);
		if ($invalidId !== null) {
			return $invalidId;
		}
		// A person-confirmed tool (C7, nextcloud-mcp-server ADR-047): the MCP
		// server runs it only after consuming a confirmation recorded here, so
		// the host dialog is an authorization step for it, not only UX. What
		// the listing does not mark is relayed as before (below): an old or
		// cached listing then gets the MCP server's refusal, the safe result.
		if ($tool['write'] && ($tool['person'] ?? false) === true) {
			return $this->callPersonTool($name, $tool, $arguments, $confirmed);
		}
		if ($tool['write'] && !$confirmed) {
			return new JSONResponse(['error' => 'This change needs your confirmation', 'confirm' => true, 'title' => $tool['title']], Http::STATUS_CONFLICT);
		}
		// Only a tool that takes redact_text gets a stored proposal, and the page
		// never supplies one to it (open_document before nextcloud-mcp-server
		// moved redaction to the SAR plugin, or that plugin's launch tool).
		// Every other tool gets its arguments as sent.
		if (in_array('redact_text', $tool['params'], true)) {
			$arguments = $this->withProposal($arguments);
		}
		// The launch tool gets the view's scopes, so its `can` matches the view.
		// Its own scopes are the fallback: the listing is cached for minutes, and
		// a user who lost a scope since still opens the view, read-only.
		return $this->withClient(
			ViewTools::scopesFor($tools, $uri, $name),
			fn ($c) => $c->callTool($name, $arguments)->jsonSerialize(),
			$tool['scopes'],
		);
	}

	/**
	 * The record viewer's tools take a doc_id, and every other view's tools a
	 * file_id, except a view opened from the navigation, whose tools may take
	 * neither (a case id, or nothing). A tool that takes the id, or a call
	 * that sends one, must have a valid one, normalized to an int in
	 * `$arguments`. Checked before confirming, so a bad call never asks the
	 * user. Returns the 400 answer for an invalid id, else null.
	 *
	 * @param list<string> $params
	 * @param array<string, mixed> $arguments
	 */
	private static function normalizeIdArgument(string $uri, array $params, array &$arguments): ?JSONResponse {
		$idArg = $uri === ViewTools::RECORD_VIEWER_URI ? 'doc_id' : 'file_id';
		if (!in_array($idArg, $params, true) && !array_key_exists($idArg, $arguments)) {
			return null;
		}
		$id = self::fileId($arguments[$idArg] ?? null);
		if ($id === null) {
			return new JSONResponse(['error' => "$idArg must be an integer"], Http::STATUS_BAD_REQUEST);
		}
		$arguments[$idArg] = $id;
		return null;
	}

	/**
	 * Relay a call to a person-confirmed tool. Unconfirmed: answer the host
	 * with the MCP server's summary of the change (C0.1), or refuse when it
	 * has none. Confirmed: only from a person's browser session
	 * ({@see InteractiveSession}, C0.3), and only after the confirmation for
	 * the token's hash is recorded (C2); a failed write is not forwarded.
	 *
	 * @param array{scopes: string, write: bool, title: string, params: list<string>, person?: bool, ...} $tool
	 * @param array<string, mixed> $arguments
	 */
	private function callPersonTool(string $name, array $tool, array $arguments, bool $confirmed): JSONResponse {
		/** @var mixed $approval */
		$approval = $arguments['approval'] ?? null;
		if (!is_string($approval) || $approval === '') {
			return new JSONResponse(['error' => 'This change needs an approval from its page. Reload the page and try again.'], Http::STATUS_BAD_REQUEST);
		}
		$uid = $this->uid();
		if (!$confirmed) {
			$summary = $this->personConfirmation->summary($uid, $name, $approval);
			if ($summary === null) {
				return new JSONResponse([
					'error' => 'The MCP server did not describe this change, so it cannot be confirmed. Reload the page and try again, or ask an administrator to update the MCP server.',
					'confirm' => false,
					'code' => 'summary_unavailable',
				], Http::STATUS_CONFLICT);
			}
			return new JSONResponse([
				'error' => 'This change needs your confirmation',
				'confirm' => true,
				'title' => $tool['title'],
				'summary' => $summary,
			], Http::STATUS_CONFLICT);
		}
		if (!$this->interactiveSession->allowsConfirmation()) {
			$this->logger->info('MCP App host: refused a person confirmation for {tool} outside an interactive browser session', ['tool' => $name, 'app' => Application::APP_ID]);
			return new JSONResponse(['error' => InteractiveSession::REFUSAL_MESSAGE, 'code' => InteractiveSession::REFUSAL_CODE], Http::STATUS_FORBIDDEN);
		}
		try {
			$this->personConfirmation->record($uid, $name, $approval);
		} catch (\Throwable $e) {
			$this->logger->error('MCP App host: could not record a person confirmation', ['exception' => $e, 'app' => Application::APP_ID]);
			return new JSONResponse(['error' => 'Your confirmation could not be saved. Nothing was changed; try again later.'], Http::STATUS_SERVICE_UNAVAILABLE);
		}
		return $this->withClient($tool['scopes'], fn ($c) => $c->callTool($name, $arguments)->jsonSerialize());
	}

	/**
	 * Swap a viewer link's proposal id for the stored redact_text, for this user
	 * only ({@see RedactionProposals}). Unknown or expired: open without regions.
	 *
	 * @param array<string, mixed> $arguments
	 * @return array<string, mixed>
	 */
	private function withProposal(array $arguments): array {
		$id = isset($arguments['proposal']) && is_string($arguments['proposal']) ? $arguments['proposal'] : null;
		$arguments = array_diff_key($arguments, self::PROPOSAL_ARGS);
		$fileId = self::fileId($arguments['file_id'] ?? null);
		if (is_string($id) && $fileId !== null) {
			$texts = $this->proposals->texts($this->uid(), $id, $fileId);
			if ($texts !== []) {
				$arguments['redact_text'] = $texts;
			}
			$review = $this->proposals->review($this->uid(), $id, $fileId);
			if ($review !== null) {
				$arguments['review'] = $review;
			}
		}
		return $arguments;
	}

	/** A positive file id as an int or a digit-only string; anything else (e.g. "1e3", -7) is no id. */
	public static function fileId(mixed $value): ?int {
		if (is_string($value) && ctype_digit($value) && strlen($value) < 19) {
			$value = (int)$value;
		}
		return is_int($value) && $value > 0 ? $value : null;
	}

	/**
	 * The view itself, served from our origin so the iframe gets its own CSP
	 * (a srcdoc frame would inherit Nextcloud's nonce-only script-src). Embed
	 * with sandbox="allow-scripts" and no allow-same-origin: the frame is then
	 * opaque-origin and cannot reach Nextcloud cookies or DOM.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function view(string $uri): Response {
		if (!str_starts_with($uri, 'ui://')) {
			return new JSONResponse(['error' => 'Only ui:// resources'], Http::STATUS_BAD_REQUEST);
		}
		try {
			// The resource needs no scope.
			$client = $this->clientFactory->connect($this->uid(), '', true);
			try {
				$contents = $client->readResource($uri)->contents[0] ?? null;
			} finally {
				$client->disconnect();
			}
		} catch (McpUnavailableException $e) {
			// Thrown by connect(), before there is a client to disconnect.
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_SERVICE_UNAVAILABLE);
		} catch (\Throwable $e) {
			return $this->upstreamError('Could not load the viewer', $e);
		}
		if (!$contents instanceof TextResourceContents) {
			return new JSONResponse(['error' => 'Resource has no HTML'], Http::STATUS_BAD_GATEWAY);
		}
		/** @var mixed $csp */
		$csp = $contents->meta['ui']['csp'] ?? [];
		return new McpAppViewResponse($contents->text, self::viewCsp(is_array($csp) ? $csp : []));
	}

	/** @param array<array-key, mixed> $csp _meta.ui.csp of the resource */
	public static function viewCsp(array $csp): string {
		$list = static function (string $key) use ($csp): string {
			$domains = array_filter(
				(array)($csp[$key] ?? []),
				static fn ($d) => is_string($d) && preg_match('#^https://[a-z0-9.-]+(:\d+)?\z#i', $d) === 1,
			);
			return implode(' ', array_slice($domains, 0, self::MAX_CSP_DOMAINS));
		};
		$res = $list('resourceDomains');
		$connect = $list('connectDomains');
		return implode('; ', array_map('trim', [
			"default-src 'none'",
			"base-uri 'none'",
			"form-action 'none'",
			// pdf.js 4+ decodes scanned pages (JPEG 2000, JBIG2) in wasm; this allows
			// compiling it, and nothing like eval().
			"script-src 'unsafe-inline' 'wasm-unsafe-eval' $res",
			"style-src 'unsafe-inline' $res",
			"img-src data: blob: $res",
			"font-src data: $res",
			"worker-src blob: $res",
			'connect-src ' . ($connect !== '' ? $connect : "'none'"),
			"frame-ancestors 'self'",
		]));
	}

	/** The viewer's current staged state, for the user's next chat turn (POC). */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function modelContext(int $fileId, string $text): JSONResponse {
		if (self::fileId($fileId) === null) {
			return new JSONResponse(['error' => 'Invalid file id'], Http::STATUS_BAD_REQUEST);
		}
		// Not gated on isAgentAvailable() (unlike message()): this only caches
		// text for the user's next chat turn and starts nothing, so a stale page
		// that still advertises updateModelContext does no harm.
		// saveViewerContext caps the text (CONTEXT_MAX_CHARS) before caching it.
		$this->proposals->saveViewerContext($this->uid(), $fileId, $text);
		return new JSONResponse([]);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function message(string $text): JSONResponse {
		// A page loaded while the agent was available keeps advertising
		// `message` until reload (ADR-0001 §5). Once the agent is off, answer
		// at once with an error for the answers panel instead of starting a turn.
		if (!$this->assistantCapabilities->isAgentAvailable()) {
			return new JSONResponse(['error' => self::AGENT_UNAVAILABLE], Http::STATUS_SERVICE_UNAVAILABLE);
		}
		try {
			// No history: a widget message starts fresh. The viewer's state is
			// added server-side, fenced as data (AgentLoop::viewerState).
			$result = $this->agentLoop->run($this->uid(), mb_substr($text, 0, self::MAX_MESSAGE_CHARS), [], '', true);
		} catch (AgentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_GATEWAY);
		} catch (\Throwable $e) {
			return $this->upstreamError('The assistant could not answer', $e);
		}
		return new JSONResponse(['output' => $result['output'], 'sources' => $result['sources']]);
	}

	/**
	 * Log the detail, tell the browser only what failed: transport and MCP
	 * errors can carry internal URLs or token errors. (McpUnavailableException
	 * and AgentException messages are written for users and pass through.)
	 */
	private function upstreamError(string $message, \Throwable $e): JSONResponse {
		$this->logger->warning("MCP App host: $message", ['exception' => $e, 'app' => Application::APP_ID]);
		return new JSONResponse(['error' => $message], Http::STATUS_BAD_GATEWAY);
	}

	private function uid(): string {
		return $this->userSession->getUser()?->getUID() ?? '';
	}

	/**
	 * @param callable(\Mcp\Client\Client): array<array-key, mixed> $fn
	 * @param string $fallback scopes to retry with when no token for `$scopes` can be minted
	 */
	private function withClient(string $scopes, callable $fn, string $fallback = ''): JSONResponse {
		try {
			$client = $this->clientFactory->connect($this->uid(), $scopes, true);
		} catch (McpUnavailableException $e) {
			if ($fallback === '' || $fallback === $scopes) {
				return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_SERVICE_UNAVAILABLE);
			}
			return $this->withClient($fallback, $fn);
		}
		try {
			return new JSONResponse($fn($client));
		} catch (\Throwable $e) {
			return $this->upstreamError('The MCP server could not complete the request', $e);
		} finally {
			try {
				$client->disconnect();
			} catch (\Throwable $e) {
				// The response is already decided; a failed disconnect only leaks a socket.
				$this->logger->debug('MCP App host: disconnect failed', ['exception' => $e, 'app' => Application::APP_ID]);
			}
		}
	}
}
