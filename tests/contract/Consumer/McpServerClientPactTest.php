<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Contract\Consumer;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\HttpFactory;
use OCA\Astrolabe\Service\McpServerClient;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IRequest;
use PhpPact\Consumer\InteractionBuilder;
use PhpPact\Consumer\Matcher\Matcher;
use PhpPact\Consumer\Model\ConsumerRequest;
use PhpPact\Consumer\Model\ProviderResponse;
use PhpPact\Standalone\MockService\MockServerConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Consumer contract: astrolabe (McpServerClient) -> nextcloud-mcp-server /api/v1.
 *
 * This is the other half of the bidirectional contract in ADR-029. astrolabe's
 * McpServerClient consumes the MCP server's management API; this test pins the
 * request shape and response contract it depends on, producing a pact with
 * consumer=astrolabe, provider=nextcloud-mcp-server that the MCP server verifies.
 *
 * Scope: the public, stateless ``GET /api/v1/status`` call (twice — once for
 * the response shape, once for the ``X-Request-Id`` correlation header), plus the
 * bearer-authenticated ``POST /api/v1/vector-sync/purge`` consent-purge call
 * (with a provider state). Full provider verification of the authenticated
 * surface (search, webhooks, apps, purge) needs
 * provider-state + token handling stood up on the MCP side — the deferred
 * follow-up (see tests/contract/README.md); the published pact rides the
 * broker's pending flow until then.
 *
 * It is an INTEGRATION test: pact-php boots its bundled Rust mock server (needs
 * ext-ffi), so it runs in the contract suite, not ``composer test:unit``.
 */
final class McpServerClientPactTest extends TestCase {
	private function mockServerConfig(): MockServerConfig {
		$config = new MockServerConfig();
		$config
			->setConsumer('astrolabe')
			->setProvider('nextcloud-mcp-server')
			->setPactDir(__DIR__ . '/../pacts');
		if ($logLevel = getenv('PACT_LOGLEVEL')) {
			$config->setLogLevel($logLevel);
		}
		return $config;
	}

	/**
	 * Build McpServerClient with a real PSR-18 client pointed at the mock server.
	 */
	private function clientFor(MockServerConfig $config, ?IRequest $request = null): McpServerClient {
		$ncConfig = $this->createMock(IConfig::class);
		$ncConfig->method('getSystemValue')
			->willReturnCallback(function (string $key, $default) use ($config) {
				if ($key === 'mcp_server_url') {
					return (string)$config->getBaseUri();
				}
				return $default;
			});

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppVersion')->willReturn('0.0.0');

		$factory = new HttpFactory();
		return new McpServerClient(
			new GuzzleClient(['http_errors' => false]),
			$factory,
			$factory,
			$ncConfig,
			$this->createMock(LoggerInterface::class),
			$appManager,
			$request,
		);
	}

	/**
	 * As clientFor(), but also configures the shared webhook secret so
	 * McpServerClient::sendSyncEvent() authenticates to the ingress instead of
	 * short-circuiting (it refuses to POST an unauthenticated payload).
	 */
	private function clientForWithWebhookSecret(MockServerConfig $config, string $secret): McpServerClient {
		$ncConfig = $this->createMock(IConfig::class);
		$ncConfig->method('getSystemValue')
			->willReturnCallback(function (string $key, $default) use ($config, $secret) {
				if ($key === 'mcp_server_url') {
					return (string)$config->getBaseUri();
				}
				if ($key === 'mcp_webhook_secret') {
					return $secret;
				}
				return $default;
			});

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppVersion')->willReturn('0.0.0');

		$factory = new HttpFactory();
		return new McpServerClient(
			new GuzzleClient(['http_errors' => false]),
			$factory,
			$factory,
			$ncConfig,
			$this->createMock(LoggerInterface::class),
			$appManager,
		);
	}

	public function testGetStatusHonoursTheManagementContract(): void {
		$matcher = new Matcher();
		$config = $this->mockServerConfig();

		$request = (new ConsumerRequest())
			->setMethod('GET')
			->setPath('/api/v1/status');

		// The fields McpServerClient::getStatus() relies on; matched by type so the
		// contract pins the shape, not the MCP server's exact values.
		// ``supported_search_types`` is the query-type vocabulary the UI gates its
		// algorithm picker on and SearchCapabilities enforces.
		$response = (new ProviderResponse())
			->setStatus(200)
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'version' => $matcher->like('0.1.0'),
				'auth_mode' => $matcher->like('basic'),
				'vector_sync_enabled' => $matcher->boolean(false),
				'uptime_seconds' => $matcher->integer(123),
				'management_api_version' => $matcher->like('1.0'),
				'supported_search_types' => $matcher->eachLike('semantic'),
				// Gates the SAR export UI (SearchCapabilities::isSarAvailable).
				'sar_available' => $matcher->boolean(false),
			]);

		$builder = new InteractionBuilder($config);
		$builder
			->uponReceiving('a request for MCP server status')
			->with($request)
			->willRespondWith($response);

		$status = $this->clientFor($config)->getStatus();

		// The mock server echoes the matcher example values, so these assertions
		// are intentionally coupled to the `$matcher->like(...)` examples above.
		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$this->assertArrayNotHasKey('error', $status);
		$this->assertSame('0.1.0', $status['version'] ?? null);
		$this->assertSame('basic', $status['auth_mode'] ?? null);
		$this->assertFalse($status['vector_sync_enabled'] ?? null);
		$this->assertSame(123, $status['uptime_seconds'] ?? null);
		$this->assertSame('1.0', $status['management_api_version'] ?? null);
		$this->assertSame(['semantic'], $status['supported_search_types'] ?? null);
		$this->assertFalse($status['sar_available'] ?? null);
	}

	/**
	 * SAR case create: the case astrolabe opens for the current user.
	 */
	public function testCreateSarCaseHonoursTheContract(): void {
		$matcher = new Matcher();
		$config = $this->mockServerConfig();

		$request = (new ConsumerRequest())
			->setMethod('POST')
			->setPath('/api/v1/sar/cases')
			->addHeader('Authorization', $matcher->regex('Bearer mint-token', 'Bearer .+'))
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'folder' => $matcher->like('/Team'),
				'name' => $matcher->like('SAR-1'),
				'subject' => $matcher->eachLike('Jane Doe'),
				'description' => $matcher->like('ref 7'),
			]);

		$response = (new ProviderResponse())
			->setStatus(201)
			->addHeader('Content-Type', 'application/json')
			->setBody(self::sarCaseBody($matcher, 'open'));

		$builder = new InteractionBuilder($config);
		$builder
			->given('a user with background access can create a SAR case')
			->uponReceiving('a request to create a SAR case')
			->with($request)
			->willRespondWith($response);

		$result = $this->clientFor($config)->sarCases('POST', '', 'mint-token', [
			'folder' => '/Team',
			'name' => 'SAR-1',
			'subject' => ['Jane Doe'],
			'description' => 'ref 7',
		]);

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$this->assertSame(101, $result['case_id'] ?? null);
	}

	/**
	 * SAR case items: adding a search result to the case, with its reason and
	 * the query that found it, and logging the query.
	 */
	public function testChangeSarCaseItemsHonoursTheContract(): void {
		$matcher = new Matcher();
		$config = $this->mockServerConfig();

		$request = (new ConsumerRequest())
			->setMethod('POST')
			->setPath('/api/v1/sar/cases/101/items')
			->addHeader('Authorization', $matcher->regex('Bearer mint-token', 'Bearer .+'))
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'add' => $matcher->eachLike([
					'doc_type' => $matcher->like('file'),
					'doc_id' => $matcher->like('12'),
					'reason' => $matcher->like('mentions the subject'),
					'title' => $matcher->like('Letter'),
					'found_by' => $matcher->like('jane doe'),
				]),
				'remove' => [],
				'queries' => $matcher->eachLike([
					'text' => $matcher->like('jane doe'),
					'hits' => $matcher->integer(3),
				]),
			]);

		$response = (new ProviderResponse())
			->setStatus(200)
			->addHeader('Content-Type', 'application/json')
			->setBody(self::sarCaseBody($matcher, 'open'));

		$builder = new InteractionBuilder($config);
		$builder
			->given('an open SAR case 101 exists')
			->uponReceiving('a request to add documents to a SAR case')
			->with($request)
			->willRespondWith($response);

		$result = $this->clientFor($config)->sarCases('POST', '/101/items', 'mint-token', [
			'add' => [[
				'doc_type' => 'file',
				'doc_id' => '12',
				'reason' => 'mentions the subject',
				'title' => 'Letter',
				'found_by' => 'jane doe',
			]],
			'remove' => [],
			'queries' => [['text' => 'jane doe', 'hits' => 3]],
		]);

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$this->assertSame('open', $result['case']['state'] ?? null);
	}

	/**
	 * SAR case search: the search page's own filters, sent to the case, which
	 * returns one row per document with the navigation metadata the result
	 * list reads, and logs the query.
	 */
	public function testSarCaseSearchHonoursTheContract(): void {
		$matcher = new Matcher();
		$config = $this->mockServerConfig();

		$request = (new ConsumerRequest())
			->setMethod('POST')
			->setPath('/api/v1/sar/cases/101/search')
			->addHeader('Authorization', $matcher->regex('Bearer mint-token', 'Bearer .+'))
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'query' => 'grievance',
				'algorithm' => 'hybrid',
				'limit' => 20,
				'include_pca' => false,
				'doc_types' => ['file'],
				'modified_after' => '2023-01-01T00:00:00Z',
				'path_prefixes' => ['/HR/Conduct'],
				'fusion' => 'rrf',
				'offset' => 0,
				'granularity' => 'document',
			]);

		$response = (new ProviderResponse())
			->setStatus(200)
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'results' => $matcher->eachLike([
					'id' => $matcher->integer(12),
					'doc_type' => $matcher->like('file'),
					'title' => $matcher->like('Letter.pdf'),
					'relevance' => $matcher->number(0.8),
					'relevance_source' => $matcher->like('fusion_ordinal'),
					'metadata' => $matcher->like(['path' => '/HR/Conduct/Letter.pdf']),
				]),
				'total_found' => $matcher->integer(1),
				'algorithm_used' => $matcher->like('hybrid'),
				'granularity' => 'document',
			]);

		$builder = new InteractionBuilder($config);
		$builder
			->given('an open SAR case 101 exists')
			->uponReceiving('a filtered search for a SAR case')
			->with($request)
			->willRespondWith($response);

		$result = $this->clientFor($config)->search(
			'grievance',
			'hybrid',
			20,
			false,
			['file'],
			'mint-token',
			'2023-01-01T00:00:00Z',
			null,
			['/HR/Conduct'],
			101,
			0,
		);

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$this->assertSame(1, $result['total_documents'] ?? null);
		$this->assertSame('/HR/Conduct/Letter.pdf', $result['results'][0]['metadata']['path'] ?? null);
	}

	/**
	 * Exact phrase search for a SAR case: every document containing the
	 * phrase, unranked, one row per document. `total_found` is the true count,
	 * which the page uses to fetch every page before "Add all".
	 */
	public function testExactSarCaseSearchHonoursTheContract(): void {
		$matcher = new Matcher();
		$config = $this->mockServerConfig();

		$request = (new ConsumerRequest())
			->setMethod('POST')
			->setPath('/api/v1/sar/cases/101/search')
			->addHeader('Authorization', $matcher->regex('Bearer mint-token', 'Bearer .+'))
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'query' => 'Jane Doe',
				'algorithm' => 'exact',
				'limit' => 100,
				'include_pca' => false,
				'doc_types' => ['file'],
				'fusion' => 'rrf',
				'offset' => 100,
				'granularity' => 'document',
			]);

		$response = (new ProviderResponse())
			->setStatus(200)
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'results' => $matcher->eachLike([
					'id' => $matcher->integer(12),
					'doc_type' => $matcher->like('file'),
					'title' => $matcher->like('Letter.pdf'),
					'relevance' => $matcher->number(1.0),
					'relevance_source' => 'exact_match',
				]),
				'total_found' => $matcher->integer(250),
				'algorithm_used' => 'exact',
				'granularity' => 'document',
				'truncated' => $matcher->boolean(false),
			]);

		$builder = new InteractionBuilder($config);
		$builder
			->given('an open SAR case 101 exists')
			->uponReceiving('an exact phrase search for a SAR case, second page')
			->with($request)
			->willRespondWith($response);

		$result = $this->clientFor($config)->search(
			'Jane Doe',
			'exact',
			100,
			false,
			['file'],
			'mint-token',
			null,
			null,
			null,
			101,
			100,
			false,
			'rrf',
			'document',
		);

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$this->assertSame(250, $result['total_documents'] ?? null);
		$this->assertSame('exact_match', $result['results'][0]['relevance_source'] ?? null);
	}

	/**
	 * SAR case list: what the SAR page lists (name, state, item count).
	 */
	public function testListSarCasesHonoursTheContract(): void {
		$matcher = new Matcher();
		$config = $this->mockServerConfig();

		$request = (new ConsumerRequest())
			->setMethod('GET')
			->setPath('/api/v1/sar/cases')
			->addHeader('Authorization', $matcher->regex('Bearer mint-token', 'Bearer .+'));

		$response = (new ProviderResponse())
			->setStatus(200)
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'cases' => $matcher->eachLike([
					'case_id' => $matcher->integer(101),
					'path' => $matcher->like('/Team/SAR-1/sar-case.json'),
					'name' => $matcher->like('SAR-1'),
					'state' => $matcher->regex('open', 'open|exporting|ready_for_audit|closed'),
					'items' => $matcher->integer(1),
					'updated_at' => $matcher->like('2026-09-25T08:00:00+00:00'),
				]),
			]);

		$builder = new InteractionBuilder($config);
		$builder
			->given('an open SAR case 101 exists')
			->uponReceiving('a request to list SAR cases')
			->with($request)
			->willRespondWith($response);

		$result = $this->clientFor($config)->sarCases('GET', '', 'mint-token');

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$this->assertSame('SAR-1', $result['cases'][0]['name'] ?? null);
	}

	/**
	 * SAR case get: what the case page and the export progress read.
	 */
	public function testGetSarCaseHonoursTheContract(): void {
		$result = $this->getExportedSarCase(
			'an exported SAR case 101 exists',
			'a request for a SAR case',
		);

		$this->assertSame('ready_for_audit', $result['case']['state'] ?? null);
		$this->assertSame('done', $result['latest_export']['state'] ?? null);
	}

	/**
	 * SAR case get from a server that reports rendering methods: how many
	 * exported documents kept their original layout (redacted in place) and
	 * how many were rendered from text. The case panel shows both counts.
	 * Older servers omit `rendering`; the panel then hides the line.
	 */
	public function testGetSarCaseWithRenderingCountsHonoursTheContract(): void {
		$matcher = new Matcher();
		$result = $this->getExportedSarCase(
			'an exported SAR case 101 with rendering counts exists',
			'a request for a SAR case whose export reports rendering counts',
			[
				'total' => $matcher->integer(2),
				'processed' => $matcher->integer(2),
				'rendering' => [
					'original_layout' => $matcher->integer(1),
					'text' => $matcher->integer(1),
				],
			],
		);

		$this->assertIsInt($result['latest_export']['rendering']['original_layout'] ?? null);
		$this->assertIsInt($result['latest_export']['rendering']['text'] ?? null);
	}

	/**
	 * Runs a GET /api/v1/sar/cases/101 interaction whose response carries a
	 * finished `latest_export`, and returns what the client read.
	 *
	 * @param array<string, mixed> $latestExportFields fields that replace or
	 *                                                 extend the default
	 *                                                 `latest_export` fields
	 * @return array<string, mixed>
	 */
	private function getExportedSarCase(string $providerState, string $description, array $latestExportFields = []): array {
		$matcher = new Matcher();
		$config = $this->mockServerConfig();

		$request = (new ConsumerRequest())
			->setMethod('GET')
			->setPath('/api/v1/sar/cases/101')
			->setQuery(['offset' => '0', 'limit' => '200'])
			->addHeader('Authorization', $matcher->regex('Bearer mint-token', 'Bearer .+'));

		$body = self::sarCaseBody($matcher, 'ready_for_audit');
		// array_merge keeps the default key order and replaces values in place,
		// so the pact contents stay the same as with an inline array.
		$body['latest_export'] = array_merge([
			'state' => $matcher->regex('done', 'running|done|failed'),
			'archive_path' => $matcher->like('/Team/SAR-1/exports/SAR-1-v1.zip'),
			'total' => $matcher->integer(1),
			'processed' => $matcher->integer(1),
			'failed' => $matcher->integer(0),
		], $latestExportFields);
		$response = (new ProviderResponse())
			->setStatus(200)
			->addHeader('Content-Type', 'application/json')
			->setBody($body);

		$builder = new InteractionBuilder($config);
		$builder
			->given($providerState)
			->uponReceiving($description)
			->with($request)
			->willRespondWith($response);

		$result = $this->clientFor($config)->sarCases('GET', '/101', 'mint-token', null, ['offset' => 0, 'limit' => 200]);

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');

		return $result;
	}

	/**
	 * SAR case export: starting the redacted archive (202; the case locks).
	 */
	public function testExportSarCaseHonoursTheContract(): void {
		$matcher = new Matcher();
		$config = $this->mockServerConfig();

		$request = (new ConsumerRequest())
			->setMethod('POST')
			->setPath('/api/v1/sar/cases/101/exports')
			->addHeader('Authorization', $matcher->regex('Bearer mint-token', 'Bearer .+'))
			->addHeader('Content-Type', 'application/json')
			->setBody(new \stdClass());

		$response = (new ProviderResponse())
			->setStatus(202)
			->addHeader('Content-Type', 'application/json')
			->setBody(self::sarCaseBody($matcher, 'exporting'));

		$builder = new InteractionBuilder($config);
		$builder
			->given('an open SAR case 101 exists')
			->uponReceiving('a request to export a SAR case')
			->with($request)
			->willRespondWith($response);

		$result = $this->clientFor($config)->sarCases('POST', '/101/exports', 'mint-token', []);

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$this->assertSame('exporting', $result['case']['state'] ?? null);
	}

	/**
	 * The case fields the SAR views read.
	 *
	 * @return array<string, mixed>
	 */
	private static function sarCaseBody(Matcher $matcher, string $state): array {
		return [
			'case_id' => $matcher->integer(101),
			'path' => $matcher->like('/Team/SAR-1/sar-case.json'),
			'items_total' => $matcher->integer(1),
			'case' => [
				'name' => $matcher->like('SAR-1'),
				'description' => $matcher->like('ref 7'),
				'state' => $matcher->regex($state, 'open|exporting|ready_for_audit|closed'),
				'subject' => $matcher->eachLike('Jane Doe'),
				'items' => $matcher->eachLike([
					'doc_type' => $matcher->like('file'),
					'doc_id' => $matcher->like('12'),
					'reason' => $matcher->like('mentions the subject'),
					'title' => $matcher->like('Letter'),
				]),
				'updated_at' => $matcher->like('2026-09-25T08:00:00+00:00'),
			],
		];
	}

	/**
	 * Correlation contract: every request carries Nextcloud's reqId.
	 *
	 * astrolabe exports no spans of its own — there is no OTLP collector within
	 * reach of the managed storage it runs on — so end-to-end tracing depends on
	 * the MCP server recording an identifier astrolabe forwards. ``X-Request-Id``
	 * is Nextcloud's reqId, the value prefixing every line the same request
	 * writes to ``nextcloud.log``, which makes it the join key between a
	 * user-visible failure and the backend trace.
	 *
	 * Pinned as a contract because the value is only useful if the provider
	 * actually reads it: astrolabe sending the header and the MCP server
	 * attaching it to spans are two halves of one agreement, and this is the
	 * consumer half.
	 */
	public function testForwardsNextcloudRequestIdForTraceCorrelation(): void {
		$matcher = new Matcher();
		$config = $this->mockServerConfig();

		$request = (new ConsumerRequest())
			->setMethod('GET')
			->setPath('/api/v1/status')
			->addHeader('X-Request-Id', $matcher->like('nc-req-id-123'));

		$response = (new ProviderResponse())
			->setStatus(200)
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'version' => $matcher->like('0.1.0'),
				'auth_mode' => $matcher->like('basic'),
				'vector_sync_enabled' => $matcher->boolean(false),
				'uptime_seconds' => $matcher->integer(123),
				'management_api_version' => $matcher->like('1.0'),
				'supported_search_types' => $matcher->eachLike('semantic'),
			]);

		$builder = new InteractionBuilder($config);
		$builder
			->uponReceiving('a request carrying the Nextcloud request id')
			->with($request)
			->willRespondWith($response);

		$ncRequest = $this->createMock(IRequest::class);
		$ncRequest->method('getId')->willReturn('nc-req-id-123');
		$ncRequest->method('getHeader')->willReturn('');

		$status = $this->clientFor($config, $ncRequest)->getStatus();

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$this->assertArrayNotHasKey('error', $status);
	}

	/**
	 * Strict gating contract: when vector sync is disabled the server advertises
	 * ``supported_search_types: []`` and rejects any explicit search algorithm
	 * with HTTP 422 ``unsupported_search_type`` rather than silently returning
	 * nothing. (Keyword vs hybrid is now a per-document indexing choice on the
	 * server — the ``keyword-index`` tag — not a keyword-only server mode; when
	 * vector sync is on all three algorithms are offered.)
	 *
	 * astrolabe gates the request client-side from ``/api/v1/status`` (see
	 * SearchCapabilities) and hides the options in its UI, but this pins the
	 * server-side backstop the client relies on. The provider state names the
	 * precondition the MCP server sets up; it matches the handler registered on
	 * the provider side.
	 */
	public function testSearchRejectsUnsupportedAlgorithmWhenVectorSyncDisabled(): void {
		$matcher = new Matcher();
		$config = $this->mockServerConfig();

		$request = (new ConsumerRequest())
			->setMethod('POST')
			->setPath('/api/v1/search')
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'query' => $matcher->like('leadership award'),
				// The field under test — pinned exactly; the rest are incidental.
				'algorithm' => 'semantic',
				'limit' => $matcher->like(10),
				'include_pca' => $matcher->boolean(true),
				'fusion' => $matcher->like('rrf'),
			]);

		$response = (new ProviderResponse())
			->setStatus(422)
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'error' => 'unsupported_search_type',
				'requested' => 'semantic',
				// Vector sync off → nothing is supported.
				'supported_search_types' => [],
			]);

		$builder = new InteractionBuilder($config);
		$builder
			->given('the server has vector sync disabled')
			->uponReceiving('a semantic search request when vector sync is disabled')
			->with($request)
			->willRespondWith($response);

		$result = $this->clientFor($config)->search('leadership award', 'semantic');

		// The client maps the non-2xx status to a structured error array; the
		// contract's job is to pin the request shape + the 422 response body.
		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$this->assertArrayHasKey('error', $result);
	}

	/**
	 * "One row per document" (`granularity: document`) has no dense-only
	 * implementation, so the server answers 422
	 * `granularity_unsupported_for_algorithm` for a semantic search. The page
	 * disables the option for semantic, but this pins the backstop: the client
	 * passes the server's error through as `unsupported` rather than an opaque
	 * failure.
	 */
	public function testSearchRejectsDocumentGranularityForSemantic(): void {
		$matcher = new Matcher();
		$config = $this->mockServerConfig();

		$request = (new ConsumerRequest())
			->setMethod('POST')
			->setPath('/api/v1/search')
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'query' => $matcher->like('leadership award'),
				// The fields under test -- pinned exactly.
				'algorithm' => 'semantic',
				'granularity' => 'document',
				'limit' => $matcher->like(10),
				'include_pca' => $matcher->boolean(false),
				'fusion' => $matcher->like('rrf'),
			]);

		$response = (new ProviderResponse())
			->setStatus(422)
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'error' => 'granularity_unsupported_for_algorithm',
				'granularity' => 'document',
				'algorithm' => 'semantic',
				'supported_algorithms' => $matcher->eachLike('bm25'),
			]);

		$builder = new InteractionBuilder($config);
		$builder
			->given('the server advertises hybrid search support')
			->uponReceiving('a semantic search request for one row per document')
			->with($request)
			->willRespondWith($response);

		$result = $this->clientFor($config)->search(
			'leadership award',
			'semantic',
			10,
			false,
			granularity: 'document',
		);

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$this->assertSame('granularity_unsupported_for_algorithm', $result['error'] ?? null);
		$this->assertTrue($result['unsupported'] ?? null);
	}

	/**
	 * Reranked search: astrolabe sends `rerank: true` whenever the server
	 * advertises `rerank_available` (SearchCapabilities::isRerankAvailable),
	 * and reads back `reranked` plus each row's `rerank_score` and calibrated
	 * `relevance` -- the values the result list and the 3D plot report.
	 */
	public function testRerankedSearchHonoursTheContract(): void {
		$matcher = new Matcher();
		$config = $this->mockServerConfig();

		$request = (new ConsumerRequest())
			->setMethod('POST')
			->setPath('/api/v1/search')
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'query' => $matcher->like('leadership award'),
				'algorithm' => $matcher->like('hybrid'),
				'limit' => $matcher->like(10),
				'include_pca' => $matcher->boolean(false),
				'fusion' => $matcher->like('rrf'),
				// The field under test -- pinned exactly.
				'rerank' => true,
			]);

		$response = (new ProviderResponse())
			->setStatus(200)
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'results' => $matcher->eachLike([
					'id' => $matcher->integer(12),
					'doc_type' => $matcher->like('note'),
					'title' => $matcher->like('Award nominations'),
					'score' => $matcher->number(0.0328),
					'rerank_score' => $matcher->number(0.91),
					'relevance' => $matcher->number(0.87),
					'relevance_source' => $matcher->like('cross_encoder_calibrated'),
				]),
				'total_found' => $matcher->integer(1),
				'algorithm_used' => $matcher->like('hybrid'),
				'reranked' => $matcher->boolean(true),
			]);

		$builder = new InteractionBuilder($config);
		$builder
			->given('the server has reranking configured')
			->uponReceiving('a reranked search request')
			->with($request)
			->willRespondWith($response);

		$result = $this->clientFor($config)->search(
			'leadership award',
			'hybrid',
			10,
			false,
			rerank: true,
		);

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$this->assertTrue($result['reranked'] ?? null);
		$this->assertIsFloat($result['results'][0]['rerank_score'] ?? null);
	}

	/**
	 * A folder filter naming a folder that does not exist (nextcloud-mcp-server
	 * GH #1982): the server answers 400 `folder_not_found` with the missing
	 * folders, rather than matching the folder's name as text. The client turns
	 * it into a structured `folder_not_found` result the page can explain.
	 */
	public function testSearchWithAMissingFolderIsA400(): void {
		$matcher = new Matcher();
		$config = $this->mockServerConfig();

		$request = (new ConsumerRequest())
			->setMethod('POST')
			->setPath('/api/v1/search')
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'query' => $matcher->like('leadership award'),
				'algorithm' => $matcher->like('hybrid'),
				'limit' => $matcher->like(10),
				'include_pca' => $matcher->boolean(false),
				'fusion' => $matcher->like('rrf'),
				// The field under test.
				'path_prefixes' => $matcher->eachLike('/Missing'),
			]);

		$response = (new ProviderResponse())
			->setStatus(400)
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'error' => 'folder_not_found',
				'folders' => $matcher->eachLike('/Missing'),
			]);

		$builder = new InteractionBuilder($config);
		$builder
			->given('the requested search folder does not exist')
			->uponReceiving('a search scoped to a folder that does not exist')
			->with($request)
			->willRespondWith($response);

		$result = $this->clientFor($config)->search(
			'leadership award',
			'hybrid',
			10,
			false,
			pathPrefixes: ['/Missing'],
		);

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$this->assertTrue($result['folder_not_found'] ?? null);
		$this->assertSame(['/Missing'], $result['folders'] ?? null);
	}

	/**
	 * The search page's plot: with `include_pca` the server nests the 3D
	 * coordinates under `pca_data`, which McpServerClient::search() lifts to
	 * the top-level `coordinates_3d`/`query_coords` the page draws.
	 */
	public function testPageSearchWithThePlotHonoursTheContract(): void {
		$matcher = new Matcher();
		$config = $this->mockServerConfig();

		$request = (new ConsumerRequest())
			->setMethod('POST')
			->setPath('/api/v1/search')
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'query' => $matcher->like('leadership award'),
				'algorithm' => $matcher->like('hybrid'),
				'limit' => $matcher->like(10),
				// The field under test -- pinned exactly.
				'include_pca' => true,
				'fusion' => $matcher->like('rrf'),
			]);

		$response = (new ProviderResponse())
			->setStatus(200)
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'results' => $matcher->eachLike([
					'id' => $matcher->integer(12),
					'doc_type' => $matcher->like('note'),
					'title' => $matcher->like('Award nominations'),
					'score' => $matcher->number(0.0328),
				]),
				'total_found' => $matcher->integer(2),
				'pca_data' => [
					'coordinates_3d' => $matcher->eachLike($matcher->eachLike($matcher->number(0.12))),
					'query_coords' => $matcher->eachLike($matcher->number(0.0)),
				],
			]);

		$builder = new InteractionBuilder($config);
		$builder
			->given('the server advertises hybrid search support')
			->uponReceiving('a search page request with the 3D plot')
			->with($request)
			->willRespondWith($response);

		$result = $this->clientFor($config)->search('leadership award', 'hybrid', 10, true);

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$this->assertIsArray($result['coordinates_3d'] ?? null);
		$this->assertIsArray($result['query_coords'] ?? null);
		$this->assertSame(2, $result['total_documents'] ?? null);
	}

	/**
	 * Unified Search (the Nextcloud global search bar) reranks too:
	 * SemanticSearchProvider sends `rerank: true` on the bearer-authenticated
	 * `/api/v1/search` whenever the status advertises `rerank_available`, and
	 * reports each row's calibrated `relevance` in its subline.
	 */
	public function testRerankedUnifiedSearchHonoursTheContract(): void {
		$matcher = new Matcher();
		$config = $this->mockServerConfig();

		$request = (new ConsumerRequest())
			->setMethod('POST')
			->setPath('/api/v1/search')
			->addHeader('Authorization', $matcher->regex('Bearer mint-token', 'Bearer .+'))
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'query' => $matcher->like('leadership award'),
				'algorithm' => $matcher->like('hybrid'),
				'fusion' => $matcher->like('rrf'),
				'score_threshold' => $matcher->number(0.0),
				'limit' => $matcher->like(10),
				'offset' => $matcher->like(0),
				'include_pca' => $matcher->boolean(false),
				'include_chunks' => $matcher->boolean(true),
				'doc_types' => $matcher->eachLike('note'),
				// The field under test -- pinned exactly.
				'rerank' => true,
			]);

		$response = (new ProviderResponse())
			->setStatus(200)
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'results' => $matcher->eachLike([
					'id' => $matcher->integer(12),
					'doc_type' => $matcher->like('note'),
					'title' => $matcher->like('Award nominations'),
					'score' => $matcher->number(0.0328),
					'relevance' => $matcher->number(0.87),
				]),
				'total_found' => $matcher->integer(1),
			]);

		$builder = new InteractionBuilder($config);
		$builder
			->given('the server has reranking configured')
			->uponReceiving('a reranked unified search request')
			->with($request)
			->willRespondWith($response);

		$result = $this->clientFor($config)->searchForUnifiedSearch(
			'leadership award',
			'mint-token',
			limit: 10,
			docTypes: ['note'],
			rerank: true,
		);

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$this->assertIsFloat($result['results'][0]['relevance'] ?? null);
	}

	/**
	 * Consent-purge contract: when an admin disables a source for semantic
	 * search, McpServerClient::purgeDocTypes() asks the MCP server to delete the
	 * already-indexed content for that source's doc type(s). This pins the
	 * request shape (bearer-authenticated POST with a doc_types array) and the
	 * ``purged`` map the client reads back.
	 *
	 * The provider state names the precondition the MCP server sets up before
	 * replaying this interaction (an admin caller authorised to purge). Provider
	 * verification of this authenticated endpoint is the deferred follow-up
	 * (ADR-029); the published pact rides the broker's pending flow until then.
	 */
	public function testPurgeDocTypesHonoursTheContract(): void {
		$matcher = new Matcher();
		$config = $this->mockServerConfig();

		$request = (new ConsumerRequest())
			->setMethod('POST')
			->setPath('/api/v1/vector-sync/purge')
			->addHeader('Authorization', $matcher->regex('Bearer mint-token', 'Bearer .+'))
			->addHeader('Content-Type', 'application/json')
			->setBody([
				// Any non-empty array of doc-type strings; the gate sends the
				// disabled source's catalog doc types (e.g. files -> "file").
				'doc_types' => $matcher->eachLike('file'),
			]);

		// 200 with a per-doc-type deleted count. ``failed`` is omitted on full
		// success (the MCP server only includes it on partial failure), so the
		// contract pins only the ``purged`` map the client returns to the admin.
		$response = (new ProviderResponse())
			->setStatus(200)
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'purged' => [
					'file' => $matcher->integer(4),
				],
			]);

		$builder = new InteractionBuilder($config);
		$builder
			->given('an admin can purge indexed documents')
			->uponReceiving('a request to purge a disabled source\'s doc types')
			->with($request)
			->willRespondWith($response);

		$result = $this->clientFor($config)->purgeDocTypes(['file'], 'mint-token');

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$this->assertArrayNotHasKey('error', $result);
		$this->assertSame(4, $result['purged']['file'] ?? null);
	}

	/**
	 * Native-sync delivery contract: astrolabe's own listeners POST the Nextcloud
	 * webhook envelope to the MCP server's ingress ``POST /webhooks/nextcloud``
	 * (guarded by the shared WEBHOOK_SECRET), replacing the previous
	 * "register webhooks via the MCP server" indirection. This pins the request
	 * shape the MCP server's webhook_parser.py reads — ``event`` (with ``class``
	 * and the serialized node), ``user.uid``, ``time`` — plus the bearer-secret
	 * header and the ``{status}`` acknowledgement the delivery job checks.
	 *
	 * Provider verification of this authenticated ingress is the deferred
	 * follow-up (ADR-029); the published pact rides the broker's pending flow.
	 */
	public function testSendSyncEventHonoursTheIngressContract(): void {
		$matcher = new Matcher();
		$config = $this->mockServerConfig();

		$request = (new ConsumerRequest())
			->setMethod('POST')
			->setPath('/webhooks/nextcloud')
			->addHeader('Authorization', $matcher->regex('Bearer test-secret', 'Bearer .+'))
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'event' => [
					'node' => [
						'id' => $matcher->integer(42),
						'path' => $matcher->like('/admin/files/Notes/todo.md'),
					],
					'class' => $matcher->like('OCP\\Files\\Events\\Node\\NodeWrittenEvent'),
				],
				'user' => [
					'uid' => $matcher->like('admin'),
					'displayName' => $matcher->like('admin'),
				],
				'time' => $matcher->integer(1720000000),
			]);

		// The ingress acknowledges receipt fast (queued/ignored); the delivery job
		// only checks for a non-error result, so the contract pins ``status``.
		$response = (new ProviderResponse())
			->setStatus(200)
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'status' => $matcher->like('queued'),
			]);

		$builder = new InteractionBuilder($config);
		$builder
			->uponReceiving('a native sync event for an indexed note')
			->with($request)
			->willRespondWith($response);

		$envelope = [
			'event' => [
				'node' => ['id' => 42, 'path' => '/admin/files/Notes/todo.md'],
				'class' => 'OCP\\Files\\Events\\Node\\NodeWrittenEvent',
			],
			'user' => ['uid' => 'admin', 'displayName' => 'admin'],
			'time' => 1720000000,
		];
		$result = $this->clientForWithWebhookSecret($config, 'test-secret')->sendSyncEvent($envelope);

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$this->assertArrayNotHasKey('error', $result);
		$this->assertSame('queued', $result['status'] ?? null);
	}

	/**
	 * Collectives sync (collectives_sync preset): a page saved as a file into a
	 * collective's folder is delivered with the ``event.collective`` marker
	 * (``source: "collectives"``, plus the collective ``id`` when the mount
	 * exposes it). The MCP server maps a marked ``.md`` event to a
	 * ``collective_page`` index task and says so in its acknowledgement.
	 *
	 * Unlike the Notes interaction above, these run under a provider state, so
	 * the provider verifies them with a configured webhook ingress.
	 */
	public function testSendsAMarkedCollectivesPageWriteWithItsCollectiveId(): void {
		$matcher = new Matcher();
		$this->assertCollectivesDeliveryQueued(
			'a marked Collectives page write with its collective id',
			[
				'node' => [
					'id' => $matcher->integer(148),
					'path' => $matcher->like('/dana/files/Collectives/Field Guide/Tide tables.md'),
				],
				'collective' => [
					'source' => 'collectives',
					'id' => $matcher->integer(7),
				],
				'class' => 'OCP\\Files\\Events\\Node\\NodeWrittenEvent',
			],
			[
				'node' => ['id' => 148, 'path' => '/dana/files/Collectives/Field Guide/Tide tables.md'],
				'collective' => ['source' => 'collectives', 'id' => 7],
				'class' => 'OCP\\Files\\Events\\Node\\NodeWrittenEvent',
			],
			'148',
		);
	}

	public function testSendsAMarkedCollectivesPageCreateWithoutACollectiveId(): void {
		$matcher = new Matcher();
		$this->assertCollectivesDeliveryQueued(
			'a marked Collectives page create without a collective id',
			[
				'node' => [
					'id' => $matcher->integer(149),
					'path' => $matcher->like('/dana/files/Collectives/Field Guide/Mooring knots.md'),
				],
				'collective' => [
					'source' => 'collectives',
				],
				'class' => 'OCP\\Files\\Events\\Node\\NodeCreatedEvent',
			],
			[
				'node' => ['id' => 149, 'path' => '/dana/files/Collectives/Field Guide/Mooring knots.md'],
				'collective' => ['source' => 'collectives'],
				'class' => 'OCP\\Files\\Events\\Node\\NodeCreatedEvent',
			],
			'149',
		);
	}

	public function testSendsAMarkedCollectivesPageRenameWithSourceAndTarget(): void {
		$matcher = new Matcher();
		$this->assertCollectivesDeliveryQueued(
			'a marked Collectives page rename with source and target',
			[
				'source' => [
					'id' => $matcher->integer(148),
					'path' => $matcher->like('/dana/files/Collectives/Field Guide/Tides.md'),
				],
				'target' => [
					'id' => $matcher->integer(148),
					'path' => $matcher->like('/dana/files/Collectives/Field Guide/Tide tables.md'),
				],
				'collective' => [
					'source' => 'collectives',
					'id' => $matcher->integer(7),
				],
				'class' => 'OCP\\Files\\Events\\Node\\NodeRenamedEvent',
			],
			[
				'source' => ['id' => 148, 'path' => '/dana/files/Collectives/Field Guide/Tides.md'],
				'target' => ['id' => 148, 'path' => '/dana/files/Collectives/Field Guide/Tide tables.md'],
				'collective' => ['source' => 'collectives', 'id' => 7],
				'class' => 'OCP\\Files\\Events\\Node\\NodeRenamedEvent',
			],
			'148',
		);
	}

	/**
	 * Pin one marked Collectives delivery: the envelope astrolabe sends, under
	 * the provider state ``the webhook ingress is configured``, answered with a
	 * queued ``collective_page`` index task.
	 *
	 * @param array<string, mixed> $eventMatcher the ``event`` body with matchers
	 * @param array<string, mixed> $event the same ``event`` as the listener builds it
	 */
	private function assertCollectivesDeliveryQueued(string $description, array $eventMatcher, array $event, string $pageId): void {
		$matcher = new Matcher();
		$config = $this->mockServerConfig();

		$request = (new ConsumerRequest())
			->setMethod('POST')
			->setPath('/webhooks/nextcloud')
			->addHeader('Authorization', $matcher->regex('Bearer test-secret', 'Bearer .+'))
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'event' => $eventMatcher,
				'user' => [
					'uid' => $matcher->like('dana'),
					'displayName' => $matcher->like('dana'),
				],
				'time' => $matcher->integer(1720000000),
			]);

		$response = (new ProviderResponse())
			->setStatus(200)
			->addHeader('Content-Type', 'application/json')
			->setBody([
				'status' => 'queued',
				'doc_type' => 'collective_page',
				'doc_id' => $matcher->like($pageId),
				'operation' => 'index',
			]);

		$builder = new InteractionBuilder($config);
		$builder
			->given('the webhook ingress is configured')
			->uponReceiving($description)
			->with($request)
			->willRespondWith($response);

		$envelope = [
			'event' => $event,
			'user' => ['uid' => 'dana', 'displayName' => 'dana'],
			'time' => 1720000000,
		];
		$result = $this->clientForWithWebhookSecret($config, 'test-secret')->sendSyncEvent($envelope);

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$this->assertArrayNotHasKey('error', $result);
		$this->assertSame('queued', $result['status'] ?? null);
		$this->assertSame('collective_page', $result['doc_type'] ?? null);
		$this->assertSame($pageId, $result['doc_id'] ?? null);
	}
}
