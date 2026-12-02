<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Controller;

use OCA\Astrolabe\AppInfo\Application;
use OCA\Astrolabe\Service\Assistant\AssistantCapabilities;
use OCA\Astrolabe\Service\McpApp\ViewTools;
use OCA\Astrolabe\Service\SearchCapabilities;
use OCA\Astrolabe\Service\SearchSources;
use OCA\Astrolabe\Settings\Admin as AdminSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * @psalm-api
 */
class PageController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private IAppConfig $appConfig,
		private IInitialState $initialState,
		private SearchSources $searchSources,
		private SearchCapabilities $searchCapabilities,
		private AssistantCapabilities $assistantCapabilities,
		private ViewTools $viewTools,
		private IUserSession $userSession,
		private LoggerInterface $logger,
		private ICacheFactory $cacheFactory,
	) {
		parent::__construct($appName, $request);
	}

	#[NoCSRFRequired]
	#[NoAdminRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'GET', url: '/')]
	public function index(): TemplateResponse {
		// Surface admin-controlled page config to the Vue app. The
		// visualization toggle is the authoritative gate: when off the Plotly
		// panel is hidden and the search request skips PCA.
		$this->initialState->provideInitialState('app-config', [
			'showVisualization' => $this->appConfig->getValueBool(
				Application::APP_ID,
				AdminSettings::SETTING_SHOW_VISUALIZATION,
				AdminSettings::DEFAULT_SHOW_VISUALIZATION,
			),
			// Per-user effective doc types (admin ∩ user), so the search page's
			// type filter only offers sources enabled for this user. The search
			// backend already intersects requested types with this set.
			'enabledDocTypes' => $this->searchSources->effectiveEnabledDocTypes(),
			// Query algorithms the MCP server can actually serve, so the algorithm
			// picker hides all options only when the advertised set is [] (vector
			// sync off). The search backend rejects unsupported requests (422) as
			// the backstop.
			'supportedSearchTypes' => $this->searchCapabilities->getSupportedSearchTypes(),
			// Summary tiers a TaskProcessing provider can actually serve, so the
			// chunk viewer only offers the action when something can answer it.
			// Empty ⇒ the button is hidden entirely. Provided here as well as on
			// the OCS capabilities endpoint so the page needs no extra round-trip.
			'summaryModes' => $this->assistantCapabilities->getSummaryModes(),
			// Whether the MCP server builds redacted SAR export archives. False
			// hides the SAR basket and view entirely (fails closed).
			'sarAvailable' => $this->searchCapabilities->isSarAvailable(),
			// Whether the agent answers the MCP App viewer's Summarize/Ask: the
			// host advertises `message` and `updateModelContext` only then
			// (ADR-0001 §5). An open page keeps this value until it is reloaded.
			'agentAvailable' => $this->assistantCapabilities->isAgentAvailable(),
			// The tools the MCP server lists for the document viewer, each with
			// its argument names. The page decides the viewer from these
			// (ADR-0001 §2); any failure is an empty listing, which keeps every
			// result on the chunk viewer.
			'mcpAppTools' => $this->viewerTools(ViewTools::DOCUMENT_VIEWER_URI),
			// The same for the record viewer, which opens notes, Deck cards,
			// news and mail when listed (0.237.0+). Listed separately, so a
			// server without it still offers the document viewer.
			'mcpRecordTools' => $this->viewerTools(ViewTools::RECORD_VIEWER_URI),
		]);

		$response = new TemplateResponse(
			Application::APP_ID,
			'index',
		);

		// PDF chunk previews are rasterized in the browser by PDF.js, which runs
		// its parser in a Web Worker. Nextcloud's default policy sets no
		// worker-src, so it falls back through child-src to a nonce-only
		// script-src — and a worker URL cannot carry a nonce, so the worker is
		// blocked outright. That block is what previously forced page rendering
		// onto the MCP server, where reading whole documents into memory
		// OOMKilled the API pod.
		//
		// blob: is what the bundled worker actually uses: Vite's inline-worker
		// helper builds a Blob and calls createObjectURL, only falling back to a
		// data: URL if Blob is unavailable. Allowing blob: keeps that fallback
		// off the table, so data: is deliberately not permitted here.
		$csp = new ContentSecurityPolicy();
		$csp->addAllowedWorkerSrcDomain('blob:');
		// Scanned pages (JPEG 2000, JBIG2) decode in wasm; without this PDF.js
		// falls back to a slower JS decoder. Allows compiling wasm, not eval().
		$csp->allowEvalWasm();
		$response->setContentSecurityPolicy($csp);

		return $response;
	}

	/**
	 * Tool name => argument names, from the cached {@see ViewTools} listing for
	 * the view at `$uri`. Never throws: an unreachable server, a user without a token, or
	 * any other failure is "not listed", so rendering the page cannot fail.
	 *
	 * @return array<string, list<string>>
	 */
	private function viewerTools(string $uri): array {
		$userId = $this->userSession->getUser()?->getUID();
		// ViewTools caches only an answer, never a failure. Without this, every
		// page load while the server is down (or the user has no token) would
		// repeat the round trips and wait on the connect timeout.
		// Per view: a server without the record viewer still lists the document viewer.
		$key = hash('sha256', json_encode([$userId ?? '', $uri], JSON_THROW_ON_ERROR));
		if ($userId === null || $this->failedListingCached($key)) {
			return [];
		}
		try {
			// array_map keeps the tool names as keys: { name: [argument names] }.
			return array_map(
				static fn (array $tool): array => $tool['params'],
				$this->viewTools->forView($userId, $uri),
			);
		} catch (\Throwable $e) {
			$this->logger->info('The MCP App view {uri} is not offered: its tools could not be listed', [
				'uri' => $uri,
				'exception' => $e,
				'app' => Application::APP_ID,
			]);
			$this->cacheFailedListing($key);
			return [];
		}
	}

	private function failedListingCached(string $key): bool {
		try {
			return $this->failedListings()->get($key) === true;
		} catch (\Throwable $e) {
			$this->logger->debug('Could not read the failed MCP App listing cache', ['exception' => $e, 'app' => Application::APP_ID]);
			return false;
		}
	}

	private function cacheFailedListing(string $key): void {
		try {
			// As briefly as an empty listing: a recovered server shows up fast.
			$this->failedListings()->set($key, true, ViewTools::EMPTY_TTL);
		} catch (\Throwable $e) {
			$this->logger->debug('Could not cache the failed MCP App listing', ['exception' => $e, 'app' => Application::APP_ID]);
		}
	}

	private function failedListings(): ICache {
		return $this->cacheFactory->createDistributed('astrolabe-mcp-app-listing-failed-v1');
	}
}
