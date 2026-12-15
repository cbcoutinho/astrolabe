<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Service;

use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IRequest;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * HTTP client for communicating with the MCP server's management API.
 *
 * This service wraps the MCP server's REST API endpoints defined in ADR-018.
 * It handles authentication via OAuth bearer tokens and provides typed methods
 * for all management operations.
 */
class McpServerClient {
	/**
	 * The server's cap on `limit` for /api/v1/search, i.e. one page. The page's
	 * own clamp (App.vue) mirrors it.
	 */
	public const MAX_SEARCH_LIMIT = 100;

	private ClientInterface $httpClient;
	private RequestFactoryInterface $requestFactory;
	private StreamFactoryInterface $streamFactory;
	private IConfig $config;
	private LoggerInterface $logger;
	private ?IRequest $request;
	private string $baseUrl;
	private string $userAgent;
	private string $webhookSecret;

	public function __construct(
		ClientInterface $httpClient,
		RequestFactoryInterface $requestFactory,
		StreamFactoryInterface $streamFactory,
		IConfig $config,
		LoggerInterface $logger,
		IAppManager $appManager,
		?IRequest $request = null,
	) {
		$this->httpClient = $httpClient;
		$this->requestFactory = $requestFactory;
		$this->streamFactory = $streamFactory;
		$this->config = $config;
		$this->logger = $logger;
		// Nullable so background jobs and CLI, which have no HTTP request to
		// correlate against, construct this without one.
		$this->request = $request;

		// Get MCP server configuration from Nextcloud config
		$baseUrl = $this->config->getSystemValue('mcp_server_url', 'http://localhost:8000');
		$this->baseUrl = is_string($baseUrl) ? $baseUrl : 'http://localhost:8000';

		// User-Agent identifies this app + version to the MCP server, so backend
		// access logs can see which Astrolabe release is calling them.
		$this->userAgent = 'Nextcloud-Astrolabe/' . $appManager->getAppVersion('astrolabe');

		// Shared secret for the webhook ingress (POST /webhooks/nextcloud). Must
		// equal the MCP server's WEBHOOK_SECRET. Empty ⇒ sendSyncEvent refuses to
		// deliver (never posts an unauthenticated payload).
		$this->webhookSecret = (string)$this->config->getSystemValue('mcp_webhook_secret', '');
	}

	/**
	 * Merge a Nextcloud-Astrolabe User-Agent header into the request options.
	 *
	 * Use at every outbound HTTP call site so MCP server logs see a stable
	 * client identity instead of Guzzle's default UA.
	 *
	 * @param array<string, mixed> $options
	 * @return array<string, mixed>
	 */
	private function withUserAgent(array $options = []): array {
		/** @var array<string, string> $headers */
		$headers = $options['headers'] ?? [];
		$headers['User-Agent'] = $this->userAgent;

		// Correlation headers. Astrolabe emits no spans of its own — it runs on
		// managed storage with no OTLP collector in reach — so rather than mint
		// a traceparent whose parent span would never arrive (leaving every
		// backend trace with a permanently missing root), it forwards
		// identifiers the backend can attach to the spans it already records.
		//
		// X-Request-Id is Nextcloud's own reqId, the value that prefixes every
		// line this request writes to nextcloud.log. That makes it the join key
		// between a user-visible failure, this app's logs, and the backend
		// trace — without inventing anything.
		//
		// An inbound traceparent is forwarded when present so that a future
		// OTel PHP setup, or any instrumented caller upstream of Nextcloud,
		// links end to end with no further change here: the backend already
		// extracts it (see ObservabilityMiddleware).
		if ($this->request !== null) {
			$headers['X-Request-Id'] = $this->request->getId();

			$traceparent = $this->request->getHeader('traceparent');
			if ($traceparent !== '') {
				$headers['traceparent'] = $traceparent;
				$tracestate = $this->request->getHeader('tracestate');
				if ($tracestate !== '') {
					$headers['tracestate'] = $tracestate;
				}
			}
		}

		$options['headers'] = $headers;
		return $options;
	}

	/**
	 * Build a PSR-7 request from the small subset of Guzzle-style options the
	 * call sites use ('headers', 'json', 'query') and send it via the PSR-18
	 * client.
	 *
	 * PSR-18 clients return a response for every HTTP status and only throw on
	 * transport errors, so the legacy 'http_errors' option is implicit and
	 * ignored here; callers detect non-2xx via detectErrorResponse() or the
	 * status guard in sendAndDecode().
	 *
	 * @param array<string, mixed> $options
	 */
	private function send(string $method, string $url, array $options = []): ResponseInterface {
		/** @var array<string, scalar> $query */
		$query = $options['query'] ?? [];
		if ($query !== []) {
			$separator = str_contains($url, '?') ? '&' : '?';
			$url .= $separator . http_build_query($query);
		}

		$request = $this->requestFactory->createRequest($method, $url);

		/** @var array<string, string> $headers */
		$headers = $options['headers'] ?? [];
		foreach ($headers as $name => $value) {
			$request = $request->withHeader($name, $value);
		}

		if (array_key_exists('json', $options)) {
			$body = json_encode($options['json'], JSON_THROW_ON_ERROR);
			$request = $request->withBody($this->streamFactory->createStream($body));
			if (!$request->hasHeader('Content-Type')) {
				$request = $request->withHeader('Content-Type', 'application/json');
			}
		}

		return $this->httpClient->sendRequest($request);
	}

	/**
	 * Run an HTTP request closure, optionally route non-2xx responses through
	 * detectErrorResponse(), JSON-decode the body, and turn any failure
	 * (transport, non-2xx, malformed JSON) into a structured ['error' => …]
	 * array. Centralises the try / decode / catch boilerplate that previously
	 * lived in every public method.
	 *
	 * @param callable(): ResponseInterface $request HTTP request closure
	 * @param string $errorMessage Log message on failure
	 * @param array<string, mixed> $logContext Extra fields merged into the log entry
	 * @param bool $usesErrorDetection When true, runs non-2xx responses through detectErrorResponse()
	 * @return array<string, mixed>
	 *
	 * @psalm-suppress MixedReturnTypeCoercion - body returns dynamic json_decode shape; callers narrow via their own @return.
	 */
	private function sendAndDecode(
		callable $request,
		string $errorMessage,
		array $logContext = [],
		bool $usesErrorDetection = false,
	): array {
		try {
			$response = $request();
			if ($usesErrorDetection) {
				$errorResult = $this->detectErrorResponse($response);
				if ($errorResult !== null) {
					return $errorResult;
				}
			} else {
				// PSR-18 clients don't throw on HTTP status, so preserve the
				// prior http_errors=true behaviour for callers that don't run
				// their own error detection.
				$statusCode = $response->getStatusCode();
				$folderError = self::folderScopeError($response->getStatusCode(), (string)$response->getBody());
				if ($folderError !== null) {
					return $folderError;
				}
				$suspension = $this->suspension($response);
				if ($suspension !== null) {
					return $suspension;
				}
				// 422 is the exception: a well-formed request this deployment
				// cannot serve (unsupported algorithm, document granularity on
				// a dense-only algorithm, reranking when unconfigured). The
				// server sends a structured, actionable body; turning it into a
				// RuntimeException discards that and surfaces to the user as an
				// opaque 500 that reads like an outage.
				if ($statusCode === 422) {
					return $this->unsupportedResponse($response);
				}
				if ($statusCode < 200 || $statusCode >= 300) {
					throw new \RuntimeException("Unexpected HTTP $statusCode from MCP server");
				}
			}
			/** @var mixed $data */
			$data = json_decode((string)$response->getBody(), true);
			if (json_last_error() !== JSON_ERROR_NONE) {
				throw new \RuntimeException('Invalid JSON response from server');
			}
			return is_array($data) ? $data : [];
		} catch (\Exception $e) {
			$this->logger->error($errorMessage, ['error' => $e->getMessage()] + $logContext);
			return ['error' => $e->getMessage()] + (self::isTimeout($e) ? ['timeout' => true] : []);
		}
	}

	/**
	 * A 422 from the MCP server: a well-formed request this deployment cannot
	 * serve (unsupported algorithm, document granularity on a dense-only
	 * algorithm, reranking when unconfigured). Its error is actionable, so it
	 * is passed on instead of becoming an opaque 500.
	 *
	 * Only `error` and `message` are kept: they are what the UI shows, and
	 * forwarding arbitrary server JSON to the browser is not. `unsupported`
	 * is set here and cannot be overridden by the body.
	 *
	 * @return array{error: string, unsupported: true, message?: string}
	 */
	private function unsupportedResponse(ResponseInterface $response): array {
		/** @var mixed $decoded */
		$decoded = json_decode((string)$response->getBody(), true);
		/** @var mixed $error */
		$error = is_array($decoded) ? ($decoded['error'] ?? null) : null;
		/** @var mixed $message */
		$message = is_array($decoded) ? ($decoded['message'] ?? null) : null;
		$result = [
			'error' => is_string($error) ? $error : 'Request not supported by this server',
			'unsupported' => true,
		];
		if (is_string($message)) {
			$result['message'] = $message;
		}
		return $result;
	}

	/**
	 * The MCP server's answer to a `path_prefixes` folder it could not use
	 * (nextcloud-mcp-server GH #1982): 400 `folder_not_found` names the missing
	 * folders, 503 `folder_lookup_failed` means Nextcloud could not be asked
	 * and a retry may succeed. Older servers never send either; they matched
	 * the folder as text instead.
	 *
	 * Only the token and the folder list are kept, as for {@see unsupportedResponse()}.
	 * Never sets `status`, which the case-search caller adds. Pure, so it is
	 * property-tested over arbitrary bodies.
	 *
	 * @return array{error: 'folder_not_found', folder_not_found: true, folders: list<string>}|array{error: 'folder_lookup_failed', folder_lookup_failed: true}|null
	 */
	public static function folderScopeError(int $status, string $body): ?array {
		if ($status !== 400 && $status !== 503) {
			return null;
		}
		/** @var mixed $decoded */
		$decoded = json_decode($body, true);
		if (!is_array($decoded)) {
			return null;
		}
		/** @var mixed $error */
		$error = $decoded['error'] ?? null;
		if ($status === 400 && $error === 'folder_not_found') {
			/** @var mixed $folders */
			$folders = $decoded['folders'] ?? [];
			return [
				'error' => 'folder_not_found',
				'folder_not_found' => true,
				'folders' => is_array($folders) ? array_values(array_filter($folders, 'is_string')) : [],
			];
		}
		if ($status === 503 && $error === 'folder_lookup_failed') {
			return ['error' => 'folder_lookup_failed', 'folder_lookup_failed' => true];
		}
		return null;
	}

	/**
	 * The hosting gateway's answer when the hosted MCP server is suspended.
	 *
	 * Contract: HTTP 402 with a JSON object body whose `error` is exactly
	 * `tenant_suspended`, plus an optional `reason` that is one of
	 * `payment_overdue` or `subscription_paused`. The hosting gateway in front
	 * of the MCP server sends it for every path; nextcloud-mcp-server itself
	 * never does, so no Pact interaction can pin it (no provider could verify
	 * it). It is pinned instead by the data provider in
	 * `tests/unit/Service/SuspensionErrorTest.php`: a change to that body must
	 * change this parser and that data provider together.
	 *
	 * Only the token and the mapped reason are kept: a missing, null, unknown
	 * or non-string `reason` becomes null, and nothing else from the body is
	 * passed on. `Content-Type` is not consulted. Never sets `status`, which
	 * the case-search caller adds. Pure, so it is property-tested over
	 * arbitrary bodies, and it never throws.
	 *
	 * @return array{error: 'tenant_suspended', tenant_suspended: true, reason: 'payment_overdue'|'subscription_paused'|null}|null
	 */
	public static function suspensionError(int $status, string $body): ?array {
		if ($status !== 402) {
			return null;
		}
		/** @var mixed $decoded */
		$decoded = json_decode($body, true);
		if (!is_array($decoded)) {
			return null;
		}
		if (($decoded['error'] ?? null) !== 'tenant_suspended') {
			return null;
		}
		/** @var mixed $reason */
		$reason = $decoded['reason'] ?? null;
		return [
			'error' => 'tenant_suspended',
			'tenant_suspended' => true,
			'reason' => $reason === 'payment_overdue' || $reason === 'subscription_paused' ? $reason : null,
		];
	}

	/**
	 * {@see suspensionError()} for a response, with a warning log (never the
	 * body) when it matches.
	 *
	 * @return array{error: 'tenant_suspended', tenant_suspended: true, reason: 'payment_overdue'|'subscription_paused'|null}|null
	 */
	private function suspension(ResponseInterface $response): ?array {
		$suspension = self::suspensionError($response->getStatusCode(), (string)$response->getBody());
		if ($suspension !== null) {
			$this->logger->warning('MCP server is suspended by the hosting gateway', ['reason' => $suspension['reason']]);
		}
		return $suspension;
	}

	/**
	 * Convert a non-2xx response into a structured error array.
	 *
	 * Webhook-related methods set ``http_errors => false`` on the Guzzle
	 * client so they can intercept HTTP 428 (Precondition Required) — the
	 * MCP server returns that when the user has not completed Login Flow v2
	 * provisioning, and the controller maps it to a "complete authorization"
	 * CTA. Once exceptions are disabled, every other non-2xx response would
	 * silently fall through to ``json_decode`` and be treated as success, so
	 * this helper turns any non-2xx into an explicit error array.
	 *
	 * 428 → ``provisioning_required => true`` (mapped to a CTA in the UI).
	 * 422 → the server's error, see {@see unsupportedResponse()}.
	 * 402 from the hosting gateway → see {@see suspensionError()}.
	 * Any other non-2xx → generic error with the status code in the message.
	 * 2xx → null (caller continues with the success path).
	 *
	 * @return array{error: string, provisioning_required?: true, unsupported?: true, message?: string, tenant_suspended?: true, reason?: 'payment_overdue'|'subscription_paused'|null}|null
	 */
	private function detectErrorResponse(ResponseInterface $response): ?array {
		$statusCode = $response->getStatusCode();

		$suspension = $this->suspension($response);
		if ($suspension !== null) {
			return $suspension;
		}

		if ($statusCode === 428) {
			return [
				'error' => $this->extractProvisioningMessage($response),
				'provisioning_required' => true,
			];
		}

		// 422 = well-formed request this server cannot serve (unsupported search
		// algorithm, document granularity on a dense-only algorithm, reranking
		// on a deployment without it). The server sends a structured, actionable
		// body; collapsing it into "Unexpected HTTP 422" throws that away and
		// surfaces to the user as an opaque 500. Pass the server's own error
		// through so the caller can act on it.
		if ($statusCode === 422) {
			return $this->unsupportedResponse($response);
		}

		if ($statusCode < 200 || $statusCode >= 300) {
			return ['error' => "Unexpected HTTP $statusCode from MCP server"];
		}

		return null;
	}

	/**
	 * Pull the human-readable message out of a 428 response body, falling
	 * back to a generic "complete authorization" string if the body is not
	 * a JSON object or has no ``message`` field.
	 *
	 * @psalm-suppress MixedAssignment $rawMessage is intentionally mixed
	 *                  until is_string narrows it to a string below.
	 */
	private function extractProvisioningMessage(ResponseInterface $response): string {
		$default = 'Nextcloud access not provisioned. Complete authorization in Personal Settings.';

		$decoded = json_decode((string)$response->getBody(), true);
		if (!is_array($decoded)) {
			return $default;
		}

		$rawMessage = $decoded['message'] ?? null;
		return is_string($rawMessage) ? $rawMessage : $default;
	}

	/**
	 * Get server status (version, auth mode, features).
	 *
	 * Public endpoint - no authentication required.
	 *
	 * @return array{
	 *   version?: string,
	 *   auth_mode?: string,
	 *   vector_sync_enabled?: bool,
	 *   webhooks_enabled?: bool,
	 *   supported_search_types?: list<string>,
	 *   sar_available?: bool,
	 *   rerank_available?: bool,
	 *   uptime_seconds?: int,
	 *   management_api_version?: string,
	 *   tenant_suspended?: true,
	 *   reason?: 'payment_overdue'|'subscription_paused'|null,
	 *   error?: string
	 * }
	 *
	 * The `supported_search_types` array advertises which query algorithms this
	 * server can serve — `["semantic","bm25","hybrid"]` when vector sync is on
	 * (all three; keyword-vs-hybrid is a per-document choice, not a server mode),
	 * `[]` when vector sync is off. Consumed by
	 * {@see \OCA\Astrolabe\Service\SearchCapabilities} to gate the algorithm
	 * picker and reject unsupported requests.
	 *
	 * @psalm-suppress MoreSpecificReturnType, LessSpecificReturnStatement - sendAndDecode returns array<string, mixed>; runtime shape comes from MCP server JSON.
	 */
	public function getStatus(): array {
		return $this->sendAndDecode(
			fn (): ResponseInterface => $this->send('GET',
				$this->baseUrl . '/api/v1/status',
				$this->withUserAgent(),
			),
			'Failed to get MCP server status',
			['server_url' => $this->baseUrl],
		);
	}

	/**
	 * Get vector sync status (indexing metrics).
	 *
	 * Public endpoint - no authentication required.
	 * Only available if VECTOR_SYNC_ENABLED=true on server.
	 *
	 * @return array{
	 *   status?: string,
	 *   indexed_documents?: int,
	 *   pending_documents?: int,
	 *   last_sync_time?: string,
	 *   documents_per_second?: float,
	 *   errors_24h?: int,
	 *   tenant_suspended?: true,
	 *   reason?: 'payment_overdue'|'subscription_paused'|null,
	 *   error?: string
	 * }
	 *
	 * @psalm-suppress MoreSpecificReturnType, LessSpecificReturnStatement - sendAndDecode returns array<string, mixed>; runtime shape comes from MCP server JSON.
	 */
	public function getVectorSyncStatus(): array {
		return $this->sendAndDecode(
			fn (): ResponseInterface => $this->send('GET',
				$this->baseUrl . '/api/v1/vector-sync/status',
				$this->withUserAgent(),
			),
			'Failed to get vector sync status',
		);
	}

	/**
	 * Execute semantic search for vector visualization.
	 *
	 * Requires OAuth bearer token for user-filtered search.
	 * Only available if VECTOR_SYNC_ENABLED=true on server.
	 *
	 * @param string $query Search query string
	 * @param string $algorithm Search algorithm: "semantic", "bm25", or "hybrid"
	 * @param int $limit Number of results (max 100)
	 * @param bool $includePca Whether to include PCA coordinates for 2D plot
	 * @param array|null $docTypes Document types to filter (e.g., ['note', 'file'])
	 * @param string|null $token OAuth bearer token for authentication
	 * @param string|null $modifiedAfter RFC 3339 lower bound on last-modified (open if null)
	 * @param string|null $modifiedBefore RFC 3339 upper bound on last-modified (open if null)
	 * @param list<string>|null $pathPrefixes Folder filters (files only), OR-ed; no filter if null/empty
	 * @param int|null $sarCase Search for this SAR case instead: the same filters,
	 *                          one row per document, paged by $offset, and logged in the case
	 * @param int $offset Results to skip (SAR case searches only)
	 * @param bool $rerank Request the cross-encoder rerank stage (opt-in per request)
	 * @param string $fusion Hybrid fusion algorithm: "rrf" or "dbsf"
	 * @param string $granularity Result shape: "chunk" (passages) or "document" (one row per doc)
	 * @param float $minRelevance Server-side relevance cut in [0,1]; 0.0 = no filter
	 * @return array{
	 *   results?: array,
	 *   coordinates_3d?: array,
	 *   query_coords?: array,
	 *   pca_variance?: array,
	 *   algorithm_used?: string,
	 *   total_documents?: int,
	 *   error?: string,
	 *   status?: int,
	 *   timeout?: bool,
	 *   unsupported?: true,
	 *   message?: string,
	 *   folder_not_found?: true,
	 *   folders?: list<string>,
	 *   folder_lookup_failed?: true
	 * }
	 *
	 * @psalm-suppress MoreSpecificReturnType, LessSpecificReturnStatement, InvalidReturnType, MixedReturnTypeCoercion - sendAndDecode returns array<string, mixed>; runtime shape comes from MCP server JSON.
	 */
	public function search(
		string $query,
		string $algorithm = 'hybrid',
		int $limit = 10,
		bool $includePca = true,
		?array $docTypes = null,
		?string $token = null,
		?string $modifiedAfter = null,
		?string $modifiedBefore = null,
		?array $pathPrefixes = null,
		?int $sarCase = null,
		int $offset = 0,
		bool $rerank = false,
		string $fusion = 'rrf',
		string $granularity = 'chunk',
		float $minRelevance = 0.0,
	): array {
		$requestBody = [
			'query' => $query,
			'algorithm' => $algorithm,
			'limit' => min($limit, self::MAX_SEARCH_LIMIT),
			'include_pca' => $includePca,
			// Fusion, granularity and min_relevance were accepted by the server
			// but never sent from this page, so the admin's fusion choice, the
			// document-granularity result shape, and the server-side relevance
			// cut were all unreachable from the app's search UI. Sent
			// explicitly now rather than relying on server defaults, so what
			// the page requests is visible in one place.
			//
			// `fusion` matters beyond ranking: it selects which relevance curve
			// `relevance_for()` applies, so omitting it pinned the reported
			// relevance to the RRF-ordinal mapping regardless of configuration.
			'fusion' => $fusion,
		];

		// Only sent when not the default, like min_relevance and rerank below:
		// a server that predates the field never sees it on an ordinary search.
		if ($granularity !== 'chunk') {
			$requestBody['granularity'] = $granularity;
		}

		// Only sent when actually filtering. The server treats 0.0 as "no
		// filter" anyway, but omitting it keeps the request identical to the
		// previous behaviour for the default case.
		if ($minRelevance > 0.0) {
			$requestBody['min_relevance'] = $minRelevance;
		}

		// Cross-encoder rerank stage. Opt-in PER REQUEST: the MCP server's
		// SEARCH_RERANK_ENABLED is only a capability gate, and `rerank` defaults
		// to false server-side, so a server with reranking fully configured
		// still returns fusion-ordered results unless this field is sent.
		//
		// Only sent when true. An older MCP server rejects unknown fields on
		// some surfaces, and omitting it is exactly the previous behaviour.
		if ($rerank) {
			$requestBody['rerank'] = true;
		}

		// Add doc_types filter if specified
		if ($docTypes !== null && count($docTypes) > 0) {
			$requestBody['doc_types'] = $docTypes;
		}

		// ADR-027 modified-date range filter. Sent as RFC 3339 / ISO 8601
		// strings; the MCP server normalizes them to int Unix seconds for the
		// numeric Range filter. Omitted bounds stay open-ended.
		if ($modifiedAfter !== null && $modifiedAfter !== '') {
			$requestBody['modified_after'] = $modifiedAfter;
		}
		if ($modifiedBefore !== null && $modifiedBefore !== '') {
			$requestBody['modified_before'] = $modifiedBefore;
		}

		// ADR-027 Phase 2 path filter (files only). Sent as a list; the MCP
		// server ORs the folders and scopes each to its descendants. A folder
		// that does not exist is a 400 (see folderScopeError()). Omitted/empty
		// ⇒ no path filter.
		if ($pathPrefixes !== null && count($pathPrefixes) > 0) {
			$requestBody['path_prefixes'] = $pathPrefixes;
		}

		$options = ['json' => $requestBody];

		// Add authorization header if token provided
		if ($token !== null) {
			$options['headers'] = [
				'Authorization' => 'Bearer ' . $token,
			];
		}

		if ($sarCase !== null) {
			// The same filters, sent to the case's search, which runs the MCP
			// server's paged search and logs the query with them.
			// One row per document, except for the dense-only algorithm, which
			// cannot group chunks (the server answers 422 to that combination).
			// Assigned, not `+=`: the page's own granularity is already in the
			// body, and a case search must override it.
			$options['json']['offset'] = max(0, $offset);
			$options['json']['granularity'] = $algorithm === 'semantic' ? 'chunk' : 'document';
			$options['json']['include_pca'] = false;
			$result = $this->sendPassingStatus(
				fn (): ResponseInterface => $this->send('POST',
					$this->baseUrl . "/api/v1/sar/cases/$sarCase/search",
					$this->withUserAgent($options),
				),
				'SAR case search failed',
			);
			if (!isset($result['error'])) {
				/** @var mixed $found */
				$found = $result['total_found'] ?? 0;
				$result['total_documents'] = is_int($found) ? $found : 0;
			}
			/** @psalm-suppress InvalidReturnStatement - same runtime shape as sendAndDecode below. */
			return $result;
		}

		// /api/v1/search, not /api/v1/vector-viz/search: the latter never read
		// `granularity`, so "One row per document" silently returned passages.
		// This one serves the same filters plus grouping, and nests the plot
		// under `pca_data`; lifted here so callers keep the flat shape.
		$result = $this->sendAndDecode(
			fn (): ResponseInterface => $this->send('POST',
				$this->baseUrl . '/api/v1/search',
				$this->withUserAgent($options),
			),
			'Failed to execute search',
			['query' => $query, 'algorithm' => $algorithm],
		);
		if (!isset($result['error'])) {
			/** @var mixed $pca */
			$pca = $result['pca_data'] ?? null;
			unset($result['pca_data']);
			if (is_array($pca)) {
				$result += array_intersect_key($pca, array_flip(['coordinates_3d', 'query_coords', 'pca_variance']));
			}
			// An older server may omit total_found; count the rows rather than report 0 beside them.
			/** @var mixed $rows */
			$rows = $result['results'] ?? null;
			/** @var mixed $found */
			$found = $result['total_found'] ?? (is_array($rows) ? count($rows) : 0);
			$result['total_documents'] = is_int($found) ? $found : 0;
		}
		/** @psalm-suppress InvalidReturnStatement, MixedReturnTypeCoercion - same runtime shape as the SAR branch above. */
		return $result;
	}

	/**
	 * Execute semantic search for Nextcloud Unified Search.
	 *
	 * Simplified search method specifically for the unified search provider.
	 * Uses OAuth bearer token for authentication and user-scoped filtering.
	 *
	 * @param string $query Search query string
	 * @param string $token OAuth bearer token for authentication
	 * @param int $limit Maximum number of results (default: 20)
	 * @param int $offset Pagination offset (default: 0)
	 * @param string $algorithm Search algorithm: hybrid, semantic, or bm25 (default: hybrid)
	 * @param string $fusion Fusion method for hybrid: rrf or dbsf (default: rrf)
	 * @param float $scoreThreshold Minimum score threshold 0-1 (default: 0)
	 * @param ?list<string> $docTypes Admin-approved source doc types to search; null = no restriction
	 * @return array{
	 *   results?: array<array{
	 *     id?: string|int,
	 *     title?: string,
	 *     doc_type?: string,
	 *     excerpt?: string,
	 *     score?: float,
	 *     relevance?: float,
	 *     path?: string,
	 *     board_id?: int,
	 *     card_id?: int
	 *   }>,
	 *   total_found?: int,
	 *   algorithm_used?: string,
	 *   error?: string,
	 *   unsupported?: true,
	 *   message?: string
	 * }
	 *
	 * @psalm-suppress MoreSpecificReturnType, LessSpecificReturnStatement - sendAndDecode returns array<string, mixed>; runtime shape comes from MCP server JSON.
	 */
	public function searchForUnifiedSearch(
		string $query,
		string $token,
		int $limit = 20,
		int $offset = 0,
		string $algorithm = 'hybrid',
		string $fusion = 'rrf',
		float $scoreThreshold = 0.0,
		?array $docTypes = null,
		bool $rerank = false,
	): array {
		$body = [
			'query' => $query,
			'algorithm' => $algorithm,
			'fusion' => $fusion,
			'score_threshold' => $scoreThreshold,
			'limit' => min($limit, self::MAX_SEARCH_LIMIT),
			'offset' => $offset,
			'include_pca' => false,
			'include_chunks' => true,
		];
		// Only sent when on: a server without a reranker rejects it with a 422.
		if ($rerank) {
			$body['rerank'] = true;
		}
		// Restrict to admin-approved, installed source types when provided.
		if ($docTypes !== null) {
			$body['doc_types'] = $docTypes;
		}

		return $this->sendAndDecode(
			fn (): ResponseInterface => $this->send('POST',
				$this->baseUrl . '/api/v1/search',
				$this->withUserAgent([
					'headers' => [
						'Authorization' => 'Bearer ' . $token,
						'Content-Type' => 'application/json',
					],
					'json' => $body,
				]),
			),
			'Unified search failed',
			['query' => $query],
		);
	}

	/**
	 * Check if the MCP server is reachable and healthy.
	 *
	 * @return bool True if server is reachable and healthy
	 */
	public function isServerReachable(): bool {
		$status = $this->getStatus();
		return !isset($status['error']);
	}

	/**
	 * Get the configured MCP server internal URL (for API calls).
	 *
	 * @return string The internal base URL
	 * @psalm-suppress PossiblyUnusedMethod — retained for the native-sync transition (see ApiController migration); slated for removal once native default is proven.
	 */
	public function getServerUrl(): string {
		return $this->baseUrl;
	}

	/**
	 * Get the public MCP server URL (for display, OAuth audience).
	 *
	 * Falls back to internal URL if public URL not configured.
	 *
	 * @return string The public URL users/browsers see
	 */
	public function getPublicServerUrl(): string {
		// getSystemValue's default only applies when the key is *absent*; a key
		// present with an empty-string value returns '', not $this->baseUrl. So
		// fall back explicitly on empty, mirroring McpTokenMinter's resource
		// resolution.
		$publicUrl = (string)$this->config->getSystemValue('mcp_server_public_url', '');
		return $publicUrl !== '' ? $publicUrl : $this->baseUrl;
	}

	/**
	 * List all registered webhooks for a user.
	 *
	 * Requires OAuth bearer token for authentication.
	 *
	 * @param string $token OAuth bearer token
	 * @return array{
	 *   webhooks?: array<array{
	 *     id?: int,
	 *     event?: string,
	 *     uri?: string,
	 *     event_filter?: array,
	 *     enabled?: bool
	 *   }>,
	 *   error?: string,
	 *   provisioning_required?: true
	 * }
	 *
	 * @psalm-suppress MoreSpecificReturnType, LessSpecificReturnStatement - sendAndDecode returns array<string, mixed>; runtime shape comes from MCP server JSON.
	 * @psalm-suppress PossiblyUnusedMethod — retained for the native-sync transition; slated for removal once native default is proven.
	 */
	public function listWebhooks(string $token): array {
		return $this->sendAndDecode(
			fn (): ResponseInterface => $this->send('GET',
				$this->baseUrl . '/api/v1/webhooks',
				$this->withUserAgent([
					'headers' => ['Authorization' => 'Bearer ' . $token],
				]),
			),
			'Failed to list webhooks',
			usesErrorDetection: true,
		);
	}

	/**
	 * Create a new webhook registration.
	 *
	 * Requires OAuth bearer token for authentication.
	 *
	 * @param string $event Event type (e.g., "\\OCA\\Files::postCreate")
	 * @param string $uri Callback URI for webhook notifications
	 * @param array|null $eventFilter Optional event filter parameters
	 * @param string $token OAuth bearer token
	 * @return array{
	 *   id?: int,
	 *   event?: string,
	 *   uri?: string,
	 *   event_filter?: array,
	 *   enabled?: bool,
	 *   error?: string,
	 *   provisioning_required?: true
	 * }
	 *
	 * @psalm-suppress MoreSpecificReturnType, LessSpecificReturnStatement - sendAndDecode returns array<string, mixed>; runtime shape comes from MCP server JSON.
	 * @psalm-suppress PossiblyUnusedMethod — retained for the native-sync transition; slated for removal once native default is proven.
	 */
	public function createWebhook(
		string $event,
		string $uri,
		?array $eventFilter,
		string $token,
	): array {
		$requestBody = [
			'event' => $event,
			'uri' => $uri,
		];

		if ($eventFilter !== null) {
			$requestBody['event_filter'] = $eventFilter;
		}

		return $this->sendAndDecode(
			fn (): ResponseInterface => $this->send('POST',
				$this->baseUrl . '/api/v1/webhooks',
				$this->withUserAgent([
					'headers' => [
						'Authorization' => 'Bearer ' . $token,
						'Content-Type' => 'application/json',
					],
					'json' => $requestBody,
				]),
			),
			'Failed to create webhook',
			['event' => $event],
			usesErrorDetection: true,
		);
	}

	/**
	 * Purge all indexed vectors for the given doc types.
	 *
	 * Used when an admin disables a source for semantic search: consent is
	 * binding on data-at-rest, so the already-indexed content for that source's
	 * doc type(s) must be deleted, not just hidden. The purge is global (all
	 * owners) because the admin disable is a global decision.
	 *
	 * Requires OAuth bearer token for authentication.
	 *
	 * @param list<string> $docTypes Doc types to purge (e.g. ['file'])
	 * @param string $token OAuth bearer token
	 * @return array{purged?: array<string, int>, failed?: list<string>, error?: string, provisioning_required?: true}
	 *
	 * @psalm-suppress MoreSpecificReturnType, LessSpecificReturnStatement - sendAndDecode returns array<string, mixed>; runtime shape comes from MCP server JSON.
	 */
	public function purgeDocTypes(array $docTypes, string $token): array {
		return $this->sendAndDecode(
			fn (): ResponseInterface => $this->send('POST',
				$this->baseUrl . '/api/v1/vector-sync/purge',
				$this->withUserAgent([
					'headers' => [
						'Authorization' => 'Bearer ' . $token,
						'Content-Type' => 'application/json',
					],
					'json' => ['doc_types' => $docTypes],
				]),
			),
			'Failed to purge indexed documents',
			usesErrorDetection: true,
		);
	}

	/**
	 * Delete a webhook registration.
	 *
	 * Requires OAuth bearer token for authentication.
	 *
	 * @param int $webhookId Webhook ID to delete
	 * @param string $token OAuth bearer token
	 * @return array{success?: bool, error?: string, provisioning_required?: true, unsupported?: true, message?: string, tenant_suspended?: true, reason?: 'payment_overdue'|'subscription_paused'|null}
	 * @psalm-suppress PossiblyUnusedMethod — retained for the native-sync transition; slated for removal once native default is proven.
	 */
	public function deleteWebhook(int $webhookId, string $token): array {
		try {
			$response = $this->send(
				'DELETE',
				$this->baseUrl . '/api/v1/webhooks/' . $webhookId,
				$this->withUserAgent([
					'headers' => [
						'Authorization' => 'Bearer ' . $token
					],
				])
			);

			$errorResult = $this->detectErrorResponse($response);
			if ($errorResult !== null) {
				return $errorResult;
			}

			// Successful DELETE may return 204 No Content
			if ($response->getStatusCode() === 204) {
				return ['success' => true];
			}

			/** @var mixed $data */
			$data = json_decode((string)$response->getBody(), true);

			if (json_last_error() !== JSON_ERROR_NONE) {
				throw new \RuntimeException('Invalid JSON response from server');
			}

			// A body of literal "null" decodes to null (valid JSON), so guard
			// like sendAndDecode() does — callers index into the return array.
			if (!is_array($data)) {
				return [];
			}
			/** @var array{success?: bool, error?: string, provisioning_required?: true} $data */
			return $data;
		} catch (\Exception $e) {
			$this->logger->error('Failed to delete webhook', [
				'error' => $e->getMessage(),
				'webhook_id' => $webhookId,
			]);
			return ['error' => $e->getMessage()];
		}
	}

	/**
	 * Get list of installed Nextcloud apps.
	 *
	 * Requires OAuth bearer token for authentication.
	 *
	 * @param string $token OAuth bearer token
	 * @return array{
	 *   apps?: array<string>,
	 *   error?: string,
	 *   provisioning_required?: true
	 * }
	 *
	 * @psalm-suppress MoreSpecificReturnType, LessSpecificReturnStatement - sendAndDecode returns array<string, mixed>; runtime shape comes from MCP server JSON.
	 * @psalm-suppress PossiblyUnusedMethod — retained for the native-sync transition; slated for removal once native default is proven.
	 */
	public function getInstalledApps(string $token): array {
		return $this->sendAndDecode(
			fn (): ResponseInterface => $this->send('GET',
				$this->baseUrl . '/api/v1/apps',
				$this->withUserAgent([
					'headers' => ['Authorization' => 'Bearer ' . $token],
				]),
			),
			'Failed to get installed apps',
			usesErrorDetection: true,
		);
	}

	/**
	 * Deliver a Nextcloud change event to the MCP server's webhook ingress.
	 *
	 * Native Astrolabe listeners ({@see \OCA\Astrolabe\Listener\SyncEventListener})
	 * reproduce the exact envelope Nextcloud's webhook engine would POST to
	 * ``{base}/webhooks/nextcloud`` and deliver it here, so the MCP server needs no
	 * changes for the events it already parses. Authenticated with the shared
	 * webhook secret (must equal the server's WEBHOOK_SECRET). When the secret is
	 * unset we refuse to send rather than POST an unauthenticated payload — the MCP
	 * polling scanner remains the backstop.
	 *
	 * @param array<string, mixed> $envelope ``{event: {...serialized, class}, user: {uid, displayName}, time: int}``
	 * @return array{status?: string, error?: string}
	 *
	 * @psalm-suppress MoreSpecificReturnType, LessSpecificReturnStatement - sendAndDecode returns array<string, mixed>; runtime shape comes from MCP server JSON.
	 * @psalm-suppress MixedAssignment $event is read from an untyped envelope, narrowed below.
	 */
	public function sendSyncEvent(array $envelope): array {
		if ($this->webhookSecret === '') {
			return ['error' => 'MCP webhook secret not configured'];
		}

		$event = $envelope['event'] ?? null;
		$eventClass = 'unknown';
		if (is_array($event) && isset($event['class']) && is_string($event['class'])) {
			$eventClass = $event['class'];
		}

		return $this->sendAndDecode(
			fn (): ResponseInterface => $this->send('POST',
				$this->baseUrl . '/webhooks/nextcloud',
				$this->withUserAgent([
					'headers' => [
						'Authorization' => 'Bearer ' . $this->webhookSecret,
						'Content-Type' => 'application/json',
					],
					'json' => $envelope,
				]),
			),
			'Failed to deliver sync event',
			['event_class' => $eventClass],
			usesErrorDetection: true,
		);
	}

	/**
	 * Call the MCP server's SAR case API (ADR-040 in nextcloud-mcp-server) as
	 * the token's user.
	 *
	 * ``$path`` is relative to /api/v1/sar/cases: '' for the collection,
	 * '/{id}', '/{id}/items' or '/{id}/exports'. The MCP server validates and
	 * enforces access (it acts as the token's user, through Nextcloud's
	 * permissions on the case folder), so its status and message are passed
	 * through for the UI to show.
	 *
	 * @param 'GET'|'POST'|'PATCH' $method
	 * @param array<string, mixed>|null $body JSON body
	 * @param array<string, int|string> $query
	 * @return array<string, mixed> The response, or ['error' => string, 'status' => int]
	 */
	public function sarCases(
		string $method,
		string $path,
		string $token,
		?array $body = null,
		array $query = [],
	): array {
		$options = [
			'headers' => ['Authorization' => 'Bearer ' . $token],
			'query' => $query,
		];
		if ($body !== null) {
			// An empty body must still encode as a JSON object, not [].
			$options['json'] = $body === [] ? new \stdClass() : $body;
		}
		return $this->sendPassingStatus(
			fn (): ResponseInterface => $this->send($method,
				$this->baseUrl . '/api/v1/sar/cases' . $path,
				$this->withUserAgent($options),
			),
			'SAR case request failed',
		);
	}

	/**
	 * Like sendAndDecode(), but a non-2xx keeps the server's status code and
	 * `message`, for endpoints whose 4xx answers are meant for the user
	 * (e.g. "an export already exists"). Transport failures become 502.
	 *
	 * @param callable(): ResponseInterface $request
	 * @return array<string, mixed>
	 */
	private function sendPassingStatus(callable $request, string $errorMessage): array {
		try {
			$response = $request();
			$status = $response->getStatusCode();
			/** @var mixed $data */
			$data = json_decode((string)$response->getBody(), true);
			if ($status < 200 || $status >= 300) {
				$folderError = self::folderScopeError($response->getStatusCode(), (string)$response->getBody());
				if ($folderError !== null) {
					return $folderError + ['status' => $status];
				}
				$suspension = $this->suspension($response);
				if ($suspension !== null) {
					return $suspension + ['status' => $status];
				}
				// A readable `message` when the server sends one, else its
				// `error` token (a 422 for an unsupported algorithm has only that).
				/** @var mixed $message */
				$message = is_array($data) ? ($data['message'] ?? $data['error'] ?? null) : null;
				// 4xx are the caller's answers (not found, conflict, ...) and reach
				// the UI; a 5xx is the MCP server failing and needs a log line.
				if ($status >= 500) {
					$this->logger->error($errorMessage, ['status' => $status]);
				}
				return [
					'error' => is_string($message) ? $message : "Unexpected HTTP $status from MCP server",
					'status' => $status,
				];
			}
			if (!is_array($data)) {
				throw new \RuntimeException('Invalid JSON response from server');
			}
			/** @var array<string, mixed> $data */
			return $data;
		} catch (\Exception $e) {
			$this->logger->error($errorMessage, ['error' => $e->getMessage()]);
			return self::isTimeout($e)
				? ['error' => $e->getMessage(), 'status' => 504, 'timeout' => true]
				: ['error' => $e->getMessage(), 'status' => 502];
		}
	}

	/**
	 * Whether a request failed because the MCP server did not answer in time
	 * (Nextcloud's HTTP client gives up after 30 s). A search usually waits
	 * that long on the embedding service, e.g. a GPU backend starting up.
	 * Only cURL's operation timeout (error 28) counts: a connect-level failure
	 * ("Connection timed out", error 7) is the MCP server being unreachable,
	 * which keyword search would not get around either.
	 */
	private static function isTimeout(\Exception $e): bool {
		return str_contains($e->getMessage(), 'cURL error 28');
	}
}
