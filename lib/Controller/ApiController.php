<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Controller;

use OCA\Astrolabe\AppInfo\Application;
use OCA\Astrolabe\Service\Access\AccessDecision;
use OCA\Astrolabe\Service\Access\DocumentAccessService;
use OCA\Astrolabe\Service\McpServerClient;
use OCA\Astrolabe\Service\McpTokenMinter;
use OCA\Astrolabe\Service\McpTokenMintException;
use OCA\Astrolabe\Service\SearchCapabilities;
use OCA\Astrolabe\Service\SearchSources;
use OCA\Astrolabe\Service\UnsupportedSearchTypeException;
use OCA\Astrolabe\Service\WebhookPresets;
use OCA\Astrolabe\Settings\Admin as AdminSettings;
use OCA\Astrolabe\Settings\ConnectionSettings;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * API controller for MCP Server UI.
 *
 * Handles form submissions and AJAX requests from settings panels.
 * Authenticates to the MCP server by minting a short-lived JWT for the
 * current Nextcloud session user via McpTokenMinter — no per-user
 * OAuth tokens are persisted by this controller or the app at large.
 *
 * @psalm-api Instantiated by the Nextcloud framework.
 */
class ApiController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private McpServerClient $client,
		private IUserSession $userSession,
		private LoggerInterface $logger,
		private McpTokenMinter $tokenMinter,
		private IConfig $config,
		private IAppConfig $appConfig,
		private SearchSources $searchSources,
		private SearchCapabilities $searchCapabilities,
		private DocumentAccessService $documentAccess,
		private IAppManager $appManager,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Uniform 403 for a document the current user no longer has access to.
	 *
	 * Returned by the content-fetch endpoints when the local access check
	 * (DocumentAccessService) denies — e.g. a file that was shared at index time
	 * but has since been unshared. ``code`` is machine-readable so the frontend
	 * can show a graceful "access revoked" message instead of a generic error.
	 */
	private function accessDeniedResponse(): JSONResponse {
		return new JSONResponse([
			'success' => false,
			'error' => 'You no longer have access to this document.',
			'code' => 'access_denied',
		], Http::STATUS_FORBIDDEN);
	}

	/**
	 * Build the normalized document shape DocumentAccessService expects from the
	 * content endpoints' scalar params (only non-null identifiers are included).
	 *
	 * @param array<string, int|string|null> $identifiers
	 * @return array{doc_type: string, id: string, metadata: array<string, int|string>}
	 */
	private function docForAccessCheck(string $docType, string $id, array $identifiers): array {
		$metadata = [];
		foreach ($identifiers as $key => $value) {
			if ($value !== null && $value !== '') {
				$metadata[$key] = $value;
			}
		}
		return ['doc_type' => $docType, 'id' => $id, 'metadata' => $metadata];
	}

	/**
	 * Drop search results the current user can no longer access, keeping the
	 * parallel ``coordinates_3d`` array index-aligned so the 3D plot stays
	 * consistent. Only DENIED results are dropped; ALLOWED and DELEGATE (types we
	 * don't verify locally, left to the MCP backstop) are kept.
	 *
	 * @param array<string, mixed> $result
	 * @return array<string, mixed>
	 * @psalm-suppress MixedAssignment iterating MCP result items whose element types are dynamic
	 */
	private function filterInaccessibleResults(string $uid, array $result): array {
		$rawResults = $result['results'] ?? null;
		if (!is_array($rawResults)) {
			return $result;
		}
		$results = array_values($rawResults);

		$rawCoords = $result['coordinates_3d'] ?? null;
		$coords = is_array($rawCoords) ? array_values($rawCoords) : [];
		$hasAlignedCoords = count($coords) === count($results);

		$keptResults = [];
		$keptCoords = [];
		foreach ($results as $i => $item) {
			$doc = is_array($item)
				? $this->docFromResult($item)
				: ['doc_type' => '', 'id' => null, 'metadata' => []];
			if ($this->documentAccess->check($uid, $doc) === AccessDecision::DENIED) {
				continue;
			}
			$keptResults[] = $item;
			if ($hasAlignedCoords) {
				$keptCoords[] = $coords[$i];
			}
		}

		$result['results'] = $keptResults;
		if ($hasAlignedCoords) {
			$result['coordinates_3d'] = $keptCoords;
		}
		// Take the dropped rows off the reported count. Subtract rather than
		// clamp to this page: the total spans every page, and a client paging an
		// exact search by it would otherwise stop after one short page.
		$dropped = count($results) - count($keptResults);
		if ($dropped > 0 && isset($result['total_documents']) && is_int($result['total_documents'])) {
			$result['total_documents'] = max(count($keptResults), $result['total_documents'] - $dropped);
		}
		return $result;
	}

	/**
	 * Normalize an MCP search-result item into the DocumentAccessService shape,
	 * folding common top-level identifier keys into metadata.
	 *
	 * @param array<array-key, mixed> $item
	 * @return array{doc_type: string, id: mixed, metadata: array<string, mixed>}
	 * @psalm-suppress MixedAssignment result item fields are dynamic (MCP JSON)
	 */
	private function docFromResult(array $item): array {
		$rawMetadata = $item['metadata'] ?? [];
		/** @var array<string, mixed> $metadata */
		$metadata = is_array($rawMetadata) ? $rawMetadata : [];
		foreach (['board_id', 'mailbox_id', 'calendar_uri', 'calendar_id', 'path'] as $key) {
			if (!isset($metadata[$key]) && isset($item[$key])) {
				$metadata[$key] = $item[$key];
			}
		}
		$rawType = $item['doc_type'] ?? null;
		return [
			'doc_type' => is_string($rawType) ? $rawType : '',
			'id' => $item['id'] ?? null,
			'metadata' => $metadata,
		];
	}

	/**
	 * Mint an MCP token for the current authenticated user, or return a
	 * structured JSONResponse describing why we couldn't.
	 *
	 * Single helper so every endpoint in this controller bails out the
	 * same way and the SonarCloud duplication threshold stays untripped.
	 *
	 * Returns the minted token (string) on success, or a JSONResponse to
	 * return as-is on failure. Callers narrow with ``instanceof JSONResponse``
	 * so the success path keeps a non-null string without tripping Psalm's
	 * nullable-return checks (a tuple return decorrelates the two halves).
	 */
	private function tokenForCurrentUser(string $extraScopes = ''): JSONResponse|string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse([
				'success' => false,
				'error' => 'User not authenticated',
			], Http::STATUS_UNAUTHORIZED);
		}

		try {
			return $this->tokenMinter->mintForUser($user->getUID(), $extraScopes);
		} catch (McpTokenMintException $e) {
			$this->logger->error('MCP token mint failed', [
				'user_id' => $user->getUID(),
				'error' => $e->getMessage(),
			]);
			return new JSONResponse([
				'success' => false,
				'error' => $e->getMessage(),
			], Http::STATUS_SERVICE_UNAVAILABLE);
		}
	}

	/**
	 * Uniform 422 for an algorithm the MCP server does not advertise.
	 *
	 * ``error`` is the exception's human-readable sentence — consistent with the
	 * other errors in this controller, which the UI renders verbatim in an
	 * NcNoteCard — while ``code`` carries the machine-readable token and
	 * ``supported_search_types`` the advertised set for programmatic handling.
	 * Shared by search() and saveSearchSettings() so the payload can't drift.
	 */
	private function unsupportedSearchTypeResponse(UnsupportedSearchTypeException $e): JSONResponse {
		return new JSONResponse([
			'success' => false,
			'error' => $e->getMessage(),
			'code' => 'unsupported_search_type',
			'requested' => $e->getRequested(),
			'supported_search_types' => $e->getSupported(),
		], Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	/**
	 * Execute semantic search via MCP server.
	 *
	 * AJAX endpoint for vector search UI in app page. With $sar_case, the same
	 * search runs for that SAR case: one row per document, paged by $offset,
	 * and logged in the case with its filters (ADR-040).
	 */
	#[NoAdminRequired]
	public function search(
		string $query = '',
		string $algorithm = 'hybrid',
		int $limit = 10,
		string $doc_types = '',
		string $include_pca = 'true',
		string $modified_after = '',
		string $modified_before = '',
		string $path_prefix = '',
		string $path_prefixes = '',
		int $offset = 0,
		int $sar_case = 0,
		string $fusion = '',
		string $granularity = '',
		string $min_relevance = '',
	): JSONResponse {
		if ($sar_case > 0 && !$this->searchCapabilities->isSarAvailable()) {
			return $this->sarUnavailableResponse();
		}
		if (empty($query)) {
			return new JSONResponse([
				'success' => false,
				'error' => 'Missing required parameter: query',
			], Http::STATUS_BAD_REQUEST);
		}

		// ADR-027 modified-date range filter. Validate the RFC 3339 / ISO 8601
		// bounds here so malformed input or an inverted range surfaces as a 400
		// rather than a 500 from the MCP server. Empty string ⇒ open bound.
		$afterTs = null;
		$beforeTs = null;
		try {
			if ($modified_after !== '') {
				$afterTs = (new \DateTimeImmutable($modified_after))->getTimestamp();
			}
			if ($modified_before !== '') {
				$beforeTs = (new \DateTimeImmutable($modified_before))->getTimestamp();
			}
		} catch (\Exception $e) {
			return new JSONResponse([
				'success' => false,
				'error' => 'modified_after/modified_before must be RFC 3339 datetimes',
			], Http::STATUS_BAD_REQUEST);
		}
		if ($afterTs !== null && $beforeTs !== null && $afterTs > $beforeTs) {
			return new JSONResponse([
				'success' => false,
				'error' => 'modified_after must be on or before modified_before',
			], Http::STATUS_BAD_REQUEST);
		}

		// Gate the requested algorithm on what the MCP server advertises *before*
		// minting a token or hitting the MCP server, so a direct or stale client
		// asking for any algorithm while vector sync is off (server advertises [])
		// fails fast with a 422 rather than silently coercing to another type.
		// Mirrors the server's own 422 backstop.
		try {
			$this->searchCapabilities->assertSupported($algorithm);
		} catch (UnsupportedSearchTypeException $e) {
			return $this->unsupportedSearchTypeResponse($e);
		}

		// A case search also logs the query in the case: it needs sar.write, and
		// semantic.read like the MCP server's sar_case_search tool.
		$accessToken = $this->tokenForCurrentUser($sar_case > 0 ? 'sar.write semantic.read' : '');
		if ($accessToken instanceof JSONResponse) {
			return $accessToken;
		}

		// Enforce limit bounds: the MCP server's own cap for /api/v1/search.
		$limit = max(1, min($limit, McpServerClient::MAX_SEARCH_LIMIT));

		// Restrict to admin-approved, installed sources. This is the
		// authoritative consent gate for the in-app search path; the MCP server
		// enforces the same gate independently for its direct Qdrant queries.
		// An empty doc_types filter means "all" only *within* this set, so when
		// the client requests no explicit types we pass the enabled set
		// explicitly rather than null (which the MCP server treats as "every
		// indexed type", bypassing consent).
		$enabledDocTypes = $this->searchSources->effectiveEnabledDocTypes();
		if (!empty($doc_types)) {
			$requested = array_map('trim', explode(',', $doc_types));
			$docTypesArray = array_values(array_intersect($requested, $enabledDocTypes));
		} else {
			$docTypesArray = $enabledDocTypes;
		}

		// No installed + approved source matches the request — nothing to
		// search. Short-circuit instead of falling through to a null filter.
		if ($docTypesArray === []) {
			return new JSONResponse([
				'success' => true,
				'results' => [],
				'algorithm_used' => $algorithm,
				'total_documents' => 0,
			]);
		}

		// A case search is paged by document; the plot is for chunk searches.
		$includePcaBool = $sar_case === 0
			&& in_array(strtolower($include_pca), ['true', '1', 'yes'], true);

		// Server-side enforcement: when the admin has disabled the visualization
		// panel, never compute PCA — regardless of what the client (or a direct
		// API call) requests. The client also skips it, but this is the
		// authoritative gate.
		if (!$this->appConfig->getValueBool($this->appName, AdminSettings::SETTING_SHOW_VISUALIZATION, AdminSettings::DEFAULT_SHOW_VISUALIZATION)) {
			$includePcaBool = false;
		}

		// ADR-027 Phase 2 path filter. Accept a newline-separated path_prefixes
		// list (multi-folder) alongside the legacy single path_prefix; trim,
		// drop blanks, and dedupe so the folders OR cleanly on the MCP server.
		// Newline is the delimiter because, unlike a comma, it can't appear in a
		// POSIX path, so folder names are never split mid-value.
		//
		// Trust boundary: these values are user-controlled but are only used as
		// MatchText *filters* on the indexed file_path payload, never to access
		// the filesystem. The MCP server always AND-s them under an ACL owner
		// filter, so a hostile value (e.g. "/../etc/passwd") can only ever
		// narrow a user's own results — it cannot widen scope or traverse paths.
		// No path-shape validation is applied here precisely so that legitimate,
		// unusual folder names are never silently dropped.
		$pathPrefixesArray = [];
		foreach (array_merge([$path_prefix], explode("\n", $path_prefixes)) as $folder) {
			$folder = trim($folder);
			if ($folder !== '' && !in_array($folder, $pathPrefixesArray, true)) {
				$pathPrefixesArray[] = $folder;
			}
		}
		// Cap the OR-filter width so a malformed/hostile client can't build an
		// unbounded should-clause on the MCP server.
		$pathPrefixesArray = array_slice($pathPrefixesArray, 0, 20);

		// Cross-encoder rerank stage: on whenever the server can serve it, not a
		// user choice. The server only reranks when a request asks, so without
		// this a configured reranker never runs for this app.
		// Never for an exact phrase search: it is unranked (every document
		// containing the phrase), so the server refuses rerank with it.
		$rerankBool = $algorithm !== 'exact' && $this->searchCapabilities->isRerankAvailable();

		// Fusion. Empty ⇒ fall back to the admin setting, so the search page and
		// the global search bar finally agree on which fusion the deployment
		// uses. Validated here rather than passed through: the server clamps an
		// unrecognized value to "rrf" silently, and a silently-ignored setting
		// is what produced this gap in the first place.
		$fusion = strtolower(trim($fusion));
		if ($fusion === '') {
			// A bad stored value is the admin's config, not this request's
			// fault: fall back to the default rather than 400 every search.
			$fusion = strtolower($this->appConfig->getValueString(
				$this->appName,
				AdminSettings::SETTING_SEARCH_FUSION,
				AdminSettings::DEFAULT_SEARCH_FUSION,
			));
			if (!in_array($fusion, ['rrf', 'dbsf'], true)) {
				$fusion = AdminSettings::DEFAULT_SEARCH_FUSION;
			}
		}
		if (!in_array($fusion, ['rrf', 'dbsf'], true)) {
			return new JSONResponse([
				'success' => false,
				'error' => 'fusion must be one of: rrf, dbsf',
			], Http::STATUS_BAD_REQUEST);
		}

		// Result shape. "document" returns one row per document rather than per
		// passage — the shape "which files mention X" needs.
		$granularity = strtolower(trim($granularity));
		if ($granularity === '') {
			$granularity = 'chunk';
		}
		if (!in_array($granularity, ['chunk', 'document'], true)) {
			return new JSONResponse([
				'success' => false,
				'error' => 'granularity must be one of: chunk, document',
			], Http::STATUS_BAD_REQUEST);
		}

		// Server-side relevance cut. Distinct from the search page's slider,
		// which filters client-side over an already-trimmed page; this one is
		// applied before the trim so the response still fills up to `limit`
		// with qualifying rows.
		$minRelevance = 0.0;
		if (trim($min_relevance) !== '') {
			if (!is_numeric($min_relevance)) {
				return new JSONResponse([
					'success' => false,
					'error' => 'min_relevance must be a number between 0 and 1',
				], Http::STATUS_BAD_REQUEST);
			}
			$minRelevance = (float)$min_relevance;
			if ($minRelevance < 0.0 || $minRelevance > 1.0) {
				return new JSONResponse([
					'success' => false,
					'error' => 'min_relevance must be between 0 and 1',
				], Http::STATUS_BAD_REQUEST);
			}
		}

		$search = fn (bool $rerank): array => $this->client->search(
			$query,
			$algorithm,
			$limit,
			$includePcaBool,
			$docTypesArray,
			$accessToken,
			$modified_after !== '' ? $modified_after : null,
			$modified_before !== '' ? $modified_before : null,
			$pathPrefixesArray !== [] ? $pathPrefixesArray : null,
			$sar_case > 0 ? $sar_case : null,
			$offset,
			$rerank,
			$fusion,
			$granularity,
			$minRelevance,
		);
		$result = $search($rerankBool);
		// Reranking degrades, it never fails a search. The capability is cached
		// for up to 30 s, so a reranker removed in that window answers 422:
		// retry once without it. Any other 422 just repeats on the retry.
		if ($rerankBool && (($result['unsupported'] ?? false) === true || ($result['status'] ?? null) === Http::STATUS_UNPROCESSABLE_ENTITY)) {
			$result = $search(false);
		}

		if (($result['timeout'] ?? false) === true) {
			// Not a fault to report as 500 with cURL's text: the search is
			// usually waiting on the embedding service. Keyword search does
			// not need it, which the UI offers instead.
			return new JSONResponse([
				'success' => false,
				'code' => 'search_timeout',
				'error' => 'The search did not finish in time. The embedding service may be starting up or unavailable.',
			], Http::STATUS_GATEWAY_TIMEOUT);
		}
		// A path_prefixes folder the MCP server could not use: the caller's to
		// fix (400) or worth retrying (503), never a 500. Before the case branch,
		// so a case search reports it the same way.
		if (($result['folder_not_found'] ?? false) === true) {
			$folders = $result['folders'] ?? [];
			return new JSONResponse([
				'success' => false,
				'code' => 'folder_not_found',
				'folders' => $folders,
				// English for API callers; the page shows its own translation of `code`.
				'error' => $folders === [] ? 'Folder not found.' : 'Folder not found: ' . implode(', ', $folders),
			], Http::STATUS_BAD_REQUEST);
		}
		if (($result['folder_lookup_failed'] ?? false) === true) {
			return new JSONResponse([
				'success' => false,
				'code' => 'folder_lookup_failed',
				'error' => 'The folder filter could not be checked. Try again shortly.',
			], Http::STATUS_SERVICE_UNAVAILABLE);
		}
		if ($sar_case > 0 && isset($result['error'])) {
			// The case's own answers (closed, gone, not the user's) reach the UI.
			return $this->sarResponse($result, Http::STATUS_OK);
		}
		if (isset($result['error'])) {
			// A 422 from the MCP server means the request was well-formed but
			// this deployment cannot serve it (unsupported algorithm, document
			// granularity on a dense-only algorithm, reranking when it is not
			// configured). That is the caller's to correct, not a server fault
			// — reporting it as 500 tells the user nothing and reads as an
			// outage. Forward the server's own structured body instead.
			if (($result['unsupported'] ?? false) === true) {
				unset($result['unsupported']);
				return new JSONResponse(
					['success' => false] + $result,
					Http::STATUS_UNPROCESSABLE_ENTITY,
				);
			}
			return new JSONResponse([
				'success' => false,
				'error' => $result['error'],
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		// Drop any results the user can no longer access (staleness window),
		// keeping coordinates_3d index-aligned. The MCP server already owner-
		// prefilters, so this is the authoritative real-time check on top.
		$user = $this->userSession->getUser();
		if ($user !== null) {
			$result = $this->filterInaccessibleResults($user->getUID(), $result);
		}

		$response = [
			'success' => true,
			'results' => $result['results'] ?? [],
			'algorithm_used' => $result['algorithm_used'] ?? $algorithm,
			'total_documents' => $result['total_documents'] ?? 0,
			// Whether the rerank stage actually ran. NOT the same as what was
			// requested: reranking degrades to retrieval order rather than
			// failing, so a request with rerank=true can legitimately come back
			// false (reranker down, timed out, or in its failure cooldown).
			// Surfaced so the UI can say which ordering it is showing instead of
			// silently implying the cross-encoder ran.
			'reranked' => $result['reranked'] ?? false,
		];

		if ($includePcaBool) {
			$response['coordinates_3d'] = $result['coordinates_3d'] ?? [];
			$response['query_coords'] = $result['query_coords'] ?? [];
			if (isset($result['pca_variance'])) {
				$response['pca_variance'] = $result['pca_variance'];
			}
		}

		return new JSONResponse($response);
	}

	/**
	 * Get vector sync status from MCP server (public endpoint on the
	 * MCP server, no token required).
	 */
	#[NoAdminRequired]
	public function vectorStatus(): JSONResponse {
		$status = $this->client->getVectorSyncStatus();
		if (isset($status['error'])) {
			return new JSONResponse([
				'success' => false,
				'error' => $status['error'],
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return new JSONResponse([
			'success' => true,
			'status' => $status,
		]);
	}

	/**
	 * Get MCP server status. Admin-only via SecurityMiddleware (no
	 * #[NoAdminRequired]).
	 */
	public function serverStatus(): JSONResponse {
		$status = $this->client->getStatus();
		if (!is_array($status)) {
			return new JSONResponse([
				'success' => false,
				'error' => 'Invalid response from MCP server',
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		if (isset($status['error'])) {
			return new JSONResponse([
				'success' => false,
				'error' => $status['error'],
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		return new JSONResponse(['success' => true, 'status' => $status]);
	}

	/**
	 * Get vector sync status for admin panel. Admin-only.
	 */
	public function adminVectorStatus(): JSONResponse {
		$status = $this->client->getVectorSyncStatus();
		if (!is_array($status)) {
			return new JSONResponse([
				'success' => false,
				'error' => 'Invalid response from MCP server',
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		if (isset($status['error'])) {
			return new JSONResponse([
				'success' => false,
				'error' => $status['error'],
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		return new JSONResponse(['success' => true, 'status' => $status]);
	}

	/**
	 * Save admin search settings. Admin-only.
	 */
	public function saveSearchSettings(
		string $algorithm = AdminSettings::DEFAULT_SEARCH_ALGORITHM,
		string $fusion = AdminSettings::DEFAULT_SEARCH_FUSION,
		int $scoreThreshold = AdminSettings::DEFAULT_SEARCH_SCORE_THRESHOLD,
		int $limit = AdminSettings::DEFAULT_SEARCH_LIMIT,
		bool $showVisualization = AdminSettings::DEFAULT_SHOW_VISUALIZATION,
	): JSONResponse {
		// Parameters are populated by the framework from the JSON request body
		// (no need to read php://input directly).
		// Admins may only persist an algorithm the MCP server can actually serve.
		// The admin UI hides unsupported options, but reject an out-of-band save
		// (e.g. while vector sync is off and the server advertises []) rather than
		// silently coercing to the default, so the stored config never drifts from
		// what the server advertises.
		try {
			$this->searchCapabilities->assertSupported($algorithm);
		} catch (UnsupportedSearchTypeException $e) {
			return $this->unsupportedSearchTypeResponse($e);
		}
		$this->config->setAppValue($this->appName, AdminSettings::SETTING_SEARCH_ALGORITHM, $algorithm);

		$validFusions = ['rrf', 'dbsf'];
		if (!in_array($fusion, $validFusions, true)) {
			$fusion = AdminSettings::DEFAULT_SEARCH_FUSION;
		}
		$this->config->setAppValue($this->appName, AdminSettings::SETTING_SEARCH_FUSION, $fusion);

		$scoreThreshold = max(0, min(100, $scoreThreshold));
		$this->config->setAppValue($this->appName, AdminSettings::SETTING_SEARCH_SCORE_THRESHOLD, (string)$scoreThreshold);

		$limit = max(5, min(100, $limit));
		$this->config->setAppValue($this->appName, AdminSettings::SETTING_SEARCH_LIMIT, (string)$limit);

		// Bool stored via IAppConfig so it round-trips with Admin::getForm()'s
		// getValueBool() read (the string app-config values above are written
		// through IConfig for parity with the rest of this method).
		$this->appConfig->setValueBool($this->appName, AdminSettings::SETTING_SHOW_VISUALIZATION, $showVisualization);

		$this->logger->info('Admin search settings saved', [
			'algorithm' => $algorithm,
			'fusion' => $fusion,
			'scoreThreshold' => $scoreThreshold,
			'limit' => $limit,
			'showVisualization' => $showVisualization,
		]);

		return new JSONResponse([
			'success' => true,
			'settings' => [
				'algorithm' => $algorithm,
				'fusion' => $fusion,
				'scoreThreshold' => $scoreThreshold,
				'limit' => $limit,
				'showVisualization' => $showVisualization,
			],
		]);
	}

	/**
	 * Save the MCP connection settings (system config). Admin-only.
	 *
	 * All-or-nothing: if any value is invalid nothing is stored, and the 422
	 * names each bad field so the form can mark it. An empty webhook secret
	 * keeps the stored one — the form never receives it, so it can't send it back.
	 */
	public function saveConnectionSettings(
		string $serverUrl = '',
		string $publicUrl = '',
		string $clientId = '',
		string $webhookSecret = '',
	): JSONResponse {
		$values = [
			ConnectionSettings::SERVER_URL => $serverUrl,
			ConnectionSettings::PUBLIC_URL => $publicUrl,
			ConnectionSettings::CLIENT_ID => $clientId,
			ConnectionSettings::WEBHOOK_SECRET => $webhookSecret,
		];

		$errors = ConnectionSettings::validate($values);
		if ($errors !== []) {
			return new JSONResponse([
				'success' => false,
				'errors' => $errors,
			], Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		if ($webhookSecret === '') {
			unset($values[ConnectionSettings::WEBHOOK_SECRET]);
		}
		$this->config->setSystemValues($values);

		$this->logger->info('Admin connection settings saved', [
			'fields' => array_keys($values),
		]);

		return new JSONResponse([
			'success' => true,
			'config' => [
				'serverUrl' => $serverUrl,
				'publicUrl' => $publicUrl,
				'clientId' => $clientId,
				'webhookSecretConfigured' => $this->config->getSystemValue(ConnectionSettings::WEBHOOK_SECRET, '') !== '',
			],
		]);
	}

	/**
	 * Save which content sources are approved for semantic search. Admin-only.
	 *
	 * The request carries the desired *disabled* source app ids (toggled-off
	 * sources). Disabling a source is consent-binding on data-at-rest: any
	 * source that transitions enabled->disabled has its already-indexed vectors
	 * purged from the MCP server, not merely hidden.
	 *
	 * The config is persisted first so indexing stops immediately even if the
	 * eager purge cannot run (e.g. the MCP server is unreachable); the MCP
	 * server's scanner reconcile-purge is the backstop. Purge problems are
	 * reported in the response without failing the save.
	 *
	 * @param list<string> $disabledSources Source app ids to disable
	 */
	public function saveSearchSources(array $disabledSources = []): JSONResponse {
		$newDisabled = SearchSources::normalizeSourceIds($disabledSources);
		$oldDisabled = $this->searchSources->getDisabledSources();

		// Doc types of sources that just transitioned enabled -> disabled.
		$newlyDisabled = array_values(array_diff($newDisabled, $oldDisabled));
		$docTypesToPurge = SearchSources::docTypesForSources($newlyDisabled);

		// Persist first: stop future indexing/search before attempting purge.
		$this->appConfig->setValueString(
			$this->appName,
			AdminSettings::SETTING_DISABLED_SEARCH_SOURCES,
			json_encode($newDisabled, JSON_THROW_ON_ERROR),
		);

		$this->logger->info('Admin search sources saved', [
			'disabled' => $newDisabled,
			'newly_disabled' => $newlyDisabled,
		]);

		$purge = null;
		if ($docTypesToPurge !== []) {
			$purge = ['docTypes' => $docTypesToPurge];
			$accessToken = $this->tokenForCurrentUser();
			if ($accessToken instanceof JSONResponse) {
				// Couldn't mint a token to reach the MCP server. The config is
				// already saved, so indexing/search are gated; the scanner will
				// reconcile-purge later. Surface a warning, not a failure.
				$purge['warning'] = 'Could not reach the MCP server to delete indexed documents now; they will be removed on the next sync.';
			} else {
				$result = $this->client->purgeDocTypes($docTypesToPurge, $accessToken);
				if (isset($result['error'])) {
					$purge['warning'] = $result['error'];
				} else {
					$purge['result'] = $result['purged'] ?? [];
					// Partial failure: the MCP server reports which doc types it
					// could not purge. Surface a warning so the admin knows
					// consent isn't yet enforced for them (the MCP scanner
					// backstop will catch up).
					if (isset($result['failed']) && $result['failed'] !== []) {
						$failed = implode(', ', $result['failed']);
						$purge['warning'] = "Some content could not be deleted yet ($failed); it will be removed on the next sync.";
					}
				}
			}
		}

		return new JSONResponse([
			'success' => true,
			'searchSources' => $this->searchSources->installedSources(),
			'purge' => $purge,
		]);
	}

	/**
	 * Save the current user's personal search-source narrowing.
	 *
	 * Any authenticated user may disable sources for *their own* semantic search,
	 * within the admin-enabled ceiling (a user can't re-enable an admin-disabled
	 * source). Unlike the admin endpoint there is no eager purge: shrinking the
	 * user's effective ``enabled_doc_types`` (exposed per-user via the capability)
	 * makes the MCP scanner's per-user consent backstop delete that user's points
	 * on the next sync — see the per-user delete path in vector/scanner.py.
	 *
	 * @param list<string> $disabledSources Source app ids the user disables for themselves
	 */
	#[NoAdminRequired]
	public function saveUserSearchSources(array $disabledSources = []): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse([
				'success' => false,
				'error' => 'User not authenticated',
			], Http::STATUS_UNAUTHORIZED);
		}

		$normalized = SearchSources::normalizeSourceIds($disabledSources);
		// Use Application::APP_ID (not $this->appName) so the write key matches
		// how SearchSources::getUserDisabledSources() reads it back.
		$this->config->setUserValue(
			$user->getUID(),
			Application::APP_ID,
			SearchSources::USER_SETTING_DISABLED_SEARCH_SOURCES,
			json_encode($normalized, JSON_THROW_ON_ERROR),
		);

		$this->logger->info('User search sources saved', [
			'user_id' => $user->getUID(),
			'disabled' => $normalized,
		]);

		return new JSONResponse([
			'success' => true,
			'searchSources' => $this->searchSources->userConfigurableSources(),
		]);
	}

	/**
	 * List sync presets and which are currently enabled. Admin-only.
	 *
	 * Native sync (ADR-…): Astrolabe's own event listeners deliver change events
	 * to the MCP server, so enabling a preset is a local decision — which presets
	 * are on is stored in app-config, and installed-app filtering happens locally
	 * via IAppManager. No MCP round-trip or token is needed here.
	 */
	public function getWebhookPresets(): JSONResponse {
		// Filter presets to apps enabled for the current admin. Use the per-user
		// (non-deprecated) accessor — matching SearchSources::isInstalled's
		// isEnabledForUser semantics — rather than the deprecated getInstalledApps().
		$user = $this->userSession->getUser();
		$installedApps = $user !== null ? $this->appManager->getEnabledAppsForUser($user) : [];
		$presets = WebhookPresets::filterPresetsByInstalledApps($installedApps);
		$enabled = $this->enabledSyncPresets();

		$presetsWithStatus = [];
		foreach ($presets as $presetId => $preset) {
			$presetsWithStatus[$presetId] = array_merge($preset, [
				'enabled' => in_array($presetId, $enabled, true),
			]);
		}

		return new JSONResponse(['success' => true, 'presets' => $presetsWithStatus]);
	}

	/**
	 * Enable a sync preset: add it to the enabled-presets app-config so the
	 * native listener (subscribed at boot) starts delivering its events. Admin-only.
	 */
	public function enableWebhookPreset(string $presetId): JSONResponse {
		$preset = WebhookPresets::getPreset($presetId);
		if ($preset === null) {
			return new JSONResponse([
				'success' => false,
				'error' => "Unknown preset: $presetId",
			], Http::STATUS_BAD_REQUEST);
		}

		$enabled = $this->enabledSyncPresets();
		if (!in_array($presetId, $enabled, true)) {
			$enabled[] = $presetId;
			$this->saveEnabledSyncPresets($enabled);
		}

		$this->logger->info("Enabled sync preset $presetId", ['preset_id' => $presetId]);

		return new JSONResponse([
			'success' => true,
			'message' => "Enabled {$preset['name']}",
		]);
	}

	/**
	 * Disable a sync preset: remove it from the enabled-presets app-config so the
	 * native listener stops delivering its events. Admin-only.
	 */
	public function disableWebhookPreset(string $presetId): JSONResponse {
		$preset = WebhookPresets::getPreset($presetId);
		if ($preset === null) {
			return new JSONResponse([
				'success' => false,
				'error' => "Unknown preset: $presetId",
			], Http::STATUS_BAD_REQUEST);
		}

		$enabled = $this->enabledSyncPresets();
		$filtered = array_values(array_filter($enabled, static fn (string $id): bool => $id !== $presetId));
		if ($filtered !== $enabled) {
			$this->saveEnabledSyncPresets($filtered);
		}

		$this->logger->info("Disabled sync preset $presetId", ['preset_id' => $presetId]);

		return new JSONResponse([
			'success' => true,
			'message' => "Disabled {$preset['name']}",
		]);
	}

	/**
	 * The preset ids the admin has enabled for native sync (JSON list app-config).
	 *
	 * @return list<string>
	 */
	private function enabledSyncPresets(): array {
		return WebhookPresets::decodeEnabledPresetIds(
			$this->appConfig->getValueString(
				Application::APP_ID,
				AdminSettings::SETTING_ENABLED_SYNC_PRESETS,
				AdminSettings::DEFAULT_ENABLED_SYNC_PRESETS,
			),
		);
	}

	/**
	 * @param list<string> $presetIds
	 */
	private function saveEnabledSyncPresets(array $presetIds): void {
		$this->appConfig->setValueString(
			Application::APP_ID,
			AdminSettings::SETTING_ENABLED_SYNC_PRESETS,
			json_encode(array_values(array_unique($presetIds)), JSON_THROW_ON_ERROR),
		);
	}

	/**
	 * Get chunk context for visualization.
	 */
	#[NoAdminRequired]
	public function chunkContext(
		string $doc_type,
		string $doc_id,
		int $start,
		int $end,
		?int $chunk_index = null,
		?int $total_chunks = null,
		?int $board_id = null,
		?int $mailbox_id = null,
		?string $calendar_uri = null,
		?string $path = null,
	): JSONResponse {
		// Local, authoritative access check BEFORE minting a token or calling the
		// MCP server. Guards the staleness window (access revoked since indexing)
		// and stale deep-links that reopen this endpoint directly, bypassing a
		// fresh search. Types we can't verify locally DELEGATE to the MCP backstop.
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['success' => false, 'error' => 'User not authenticated'], Http::STATUS_UNAUTHORIZED);
		}
		$doc = $this->docForAccessCheck($doc_type, $doc_id, [
			'board_id' => $board_id,
			'mailbox_id' => $mailbox_id,
			'calendar_uri' => $calendar_uri,
			'path' => $path,
		]);
		if ($this->documentAccess->check($user->getUID(), $doc) === AccessDecision::DENIED) {
			return $this->accessDeniedResponse();
		}

		$accessToken = $this->tokenForCurrentUser();
		if ($accessToken instanceof JSONResponse) {
			return $accessToken;
		}

		$result = $this->client->getChunkContext(
			$doc_type,
			$doc_id,
			$start,
			$end,
			$accessToken,
			$chunk_index,
			$total_chunks,
		);

		if (isset($result['error'])) {
			// A document the index no longer holds (deleted, unindexed, a stale
			// deep link) is a 404, not a server fault; the viewer says so.
			$notIndexed = ($result['status'] ?? null) === Http::STATUS_NOT_FOUND;
			return new JSONResponse([
				'success' => false,
				'error' => $result['error'],
			], $notIndexed ? Http::STATUS_NOT_FOUND : Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return new JSONResponse($result);
	}

	/*
	 * SAR cases (ADR-040 in nextcloud-mcp-server), proxied to the MCP server's
	 * /api/v1/sar/cases as the current user. The MCP server is the authority on
	 * what the user may read and write (it acts through Nextcloud's permissions
	 * on the case folder); its 4xx answers and messages are passed through for
	 * the UI to show.
	 */

	#[NoAdminRequired]
	public function sarList(): JSONResponse {
		return $this->sarProxy('GET', '');
	}

	/**
	 * @param list<string> $subject The data subject's identifiers (kept in exports)
	 */
	#[NoAdminRequired]
	public function sarCreate(
		string $folder = '',
		string $name = '',
		array $subject = [],
		string $description = '',
	): JSONResponse {
		return $this->sarProxy('POST', '', [
			'folder' => $folder,
			'name' => $name,
			'subject' => $subject,
			'description' => $description,
		], successStatus: Http::STATUS_CREATED);
	}

	/**
	 * Nextcloud 34 rejects a `limit` above 500 before the controller runs (an
	 * HTML 500) unless the parameter declares its own range. The page size is
	 * clamped below, so any value is accepted here.
	 *
	 * @param int<min, max> $limit
	 */
	#[NoAdminRequired]
	public function sarGet(int $id, int $offset = 0, int $limit = 200): JSONResponse {
		// The MCP server's page is at most 1000 items.
		return $this->sarProxy('GET', "/$id", query: [
			'offset' => max(0, $offset),
			'limit' => max(1, min($limit, 1000)),
		]);
	}

	/**
	 * @param list<string>|null $subject
	 */
	#[NoAdminRequired]
	public function sarUpdate(
		int $id,
		?array $subject = null,
		?string $description = null,
		?string $state = null,
	): JSONResponse {
		$body = array_filter(
			['subject' => $subject, 'description' => $description, 'state' => $state],
			fn (mixed $v): bool => $v !== null,
		);
		return $this->sarProxy('PATCH', "/$id", $body);
	}

	/**
	 * @param list<array<array-key, mixed>> $add {doc_type, doc_id, reason?, title?, found_by?, page_start?, page_end?}
	 * @param list<array<array-key, mixed>> $remove {doc_type, doc_id}
	 * @param list<array<array-key, mixed>> $queries {text, hits?}
	 */
	#[NoAdminRequired]
	public function sarItems(int $id, array $add = [], array $remove = [], array $queries = []): JSONResponse {
		return $this->sarProxy('POST', "/$id/items", [
			'add' => $add,
			'remove' => $remove,
			'queries' => $queries,
		]);
	}

	#[NoAdminRequired]
	public function sarExport(int $id, ?string $output_folder = null): JSONResponse {
		$body = $output_folder === null || $output_folder === '' ? [] : ['output_folder' => $output_folder];
		return $this->sarProxy('POST', "/$id/exports", $body, successStatus: Http::STATUS_ACCEPTED);
	}

	/**
	 * @param 'GET'|'POST'|'PATCH' $method
	 * @param array<string, mixed>|null $body
	 * @param array<string, int|string> $query
	 * @param Http::STATUS_OK|Http::STATUS_CREATED|Http::STATUS_ACCEPTED $successStatus
	 */
	private function sarProxy(
		string $method,
		string $path,
		?array $body = null,
		array $query = [],
		int $successStatus = Http::STATUS_OK,
	): JSONResponse {
		if (!$this->searchCapabilities->isSarAvailable()) {
			return $this->sarUnavailableResponse();
		}
		// Reading a case needs sar.read, anything else sar.write (MCP server
		// checks both). Asked for per call, not in every token Astrolabe mints.
		$accessToken = $this->tokenForCurrentUser($method === 'GET' ? 'sar.read' : 'sar.write');
		if ($accessToken instanceof JSONResponse) {
			return $accessToken;
		}
		return $this->sarResponse(
			$this->client->sarCases($method, $path, $accessToken, $body, $query),
			$successStatus,
		);
	}

	private function sarUnavailableResponse(): JSONResponse {
		return new JSONResponse([
			'success' => false,
			'error' => 'The MCP server does not provide SAR cases.',
		], Http::STATUS_NOT_FOUND);
	}

	/**
	 * Statuses the MCP server's SAR endpoints answer with that are passed
	 * through to the browser; anything else becomes a 500.
	 */
	private const SAR_PASSTHROUGH_STATUSES = [400, 401, 403, 404, 409, 422, 502, 503, 504];

	/**
	 * @param array<string, mixed> $result
	 * @param Http::STATUS_OK|Http::STATUS_CREATED|Http::STATUS_ACCEPTED $successStatus
	 */
	private function sarResponse(array $result, int $successStatus): JSONResponse {
		if (isset($result['error'])) {
			/** @var mixed $status */
			$status = $result['status'] ?? null;
			return new JSONResponse([
				'success' => false,
				'error' => $result['error'],
			], in_array($status, self::SAR_PASSTHROUGH_STATUSES, true)
				? $status
				: Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		return new JSONResponse($result, $successStatus);
	}
}
