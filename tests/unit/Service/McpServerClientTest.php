<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Service;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use OCA\Astrolabe\Service\McpServerClient;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for McpServerClient.
 *
 * Focused on the HTTP 428 (Precondition Required) provisioning path —
 * the MCP server returns 428 when the user has not completed Login Flow v2,
 * and McpServerClient surfaces that as a structured marker for the controller
 * to map to a "complete authorization" CTA.
 *
 * The client speaks PSR-18 (ADR-029): the constructor takes a
 * Psr\Http\Client\ClientInterface plus PSR-17 factories, so these tests stub
 * the client's sendRequest() and build requests with the real Guzzle factory.
 */
final class McpServerClientTest extends TestCase {
	private ClientInterface&MockObject $httpClient;
	private IConfig&MockObject $config;
	private LoggerInterface&MockObject $logger;
	private IAppManager&MockObject $appManager;
	private IRequest&MockObject $request;
	private McpServerClient $client;

	protected function setUp(): void {
		parent::setUp();

		$this->httpClient = $this->createMock(ClientInterface::class);
		$this->config = $this->createMock(IConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->request = $this->createMock(IRequest::class);
		$this->request->method('getId')->willReturn('nc-req-id-123');
		$this->request->method('getHeader')->willReturn('');

		$this->config->method('getSystemValue')
			->willReturnCallback(function (string $key, $default) {
				if ($key === 'mcp_server_url') {
					return 'http://mcp-server:8000'; // NOSONAR
				}
				return $default;
			});

		$this->appManager->method('getAppVersion')
			->with('astrolabe')
			->willReturn('0.14.0');

		$factory = new HttpFactory();
		$this->client = new McpServerClient(
			$this->httpClient,
			$factory,
			$factory,
			$this->config,
			$this->logger,
			$this->appManager,
			$this->request,
		);
	}

	private function makeResponse(int $statusCode, string $body): ResponseInterface {
		return new Response($statusCode, [], $body);
	}

	// =========================================================================
	// listWebhooks() — 428 provisioning path
	// =========================================================================

	public function testListWebhooksReturnsProvisioningMarkerOn428(): void {
		$response = $this->makeResponse(428, json_encode([
			'message' => 'App password not provisioned',
		]));

		$this->httpClient->expects($this->once())
			->method('sendRequest')
			->willReturn($response);

		$result = $this->client->listWebhooks('access-token');

		$this->assertArrayHasKey('error', $result);
		$this->assertArrayHasKey('provisioning_required', $result);
		$this->assertTrue($result['provisioning_required']);
		$this->assertEquals('App password not provisioned', $result['error']);
	}

	public function testListWebhooksUsesFallbackMessageWhen428BodyHasNoMessage(): void {
		$response = $this->makeResponse(428, json_encode(['detail' => 'whatever']));

		$this->httpClient->method('sendRequest')->willReturn($response);

		$result = $this->client->listWebhooks('access-token');

		$this->assertTrue($result['provisioning_required'] ?? false);
		$this->assertStringContainsString(
			'Nextcloud access not provisioned',
			$result['error']
		);
	}

	public function testListWebhooksUsesFallbackMessageWhen428BodyIsNotJson(): void {
		$response = $this->makeResponse(428, 'not-json');

		$this->httpClient->method('sendRequest')->willReturn($response);

		$result = $this->client->listWebhooks('access-token');

		$this->assertTrue($result['provisioning_required'] ?? false);
		$this->assertStringContainsString(
			'Nextcloud access not provisioned',
			$result['error']
		);
	}

	// =========================================================================
	// listWebhooks() — non-2xx fallback (the issue raised by the reviewer:
	// without a general fallback, e.g. a 401 with no top-level "error" key
	// would silently be treated as success.)
	// =========================================================================

	public function testListWebhooksReturnsErrorOn401WithNoErrorKey(): void {
		$response = $this->makeResponse(401, json_encode(['detail' => 'Unauthorized']));

		$this->httpClient->method('sendRequest')->willReturn($response);

		$result = $this->client->listWebhooks('access-token');

		$this->assertArrayHasKey('error', $result);
		$this->assertStringContainsString('401', $result['error']);
		$this->assertArrayNotHasKey('provisioning_required', $result);
	}

	public function testListWebhooksReturnsErrorOn500(): void {
		$response = $this->makeResponse(500, '');

		$this->httpClient->method('sendRequest')->willReturn($response);

		$result = $this->client->listWebhooks('access-token');

		$this->assertArrayHasKey('error', $result);
		$this->assertStringContainsString('500', $result['error']);
	}

	public function testListWebhooksParsesSuccessfulResponse(): void {
		$response = $this->makeResponse(200, json_encode([
			'webhooks' => [
				['id' => 1, 'event' => 'OCA\\Files::postCreate'],
			],
		]));

		$this->httpClient->method('sendRequest')->willReturn($response);

		$result = $this->client->listWebhooks('access-token');

		$this->assertArrayNotHasKey('error', $result);
		$this->assertArrayNotHasKey('provisioning_required', $result);
		$this->assertCount(1, $result['webhooks'] ?? []);
	}

	// =========================================================================
	// User-Agent header — verifies outbound MCP calls identify the app/version
	// so backend access logs can attribute requests to a specific Astrolabe build.
	// =========================================================================

	public function testOutboundRequestsIncludeAstrolabeUserAgent(): void {
		$captured = null;
		$this->httpClient->expects($this->once())
			->method('sendRequest')
			->with($this->callback(function (RequestInterface $request) use (&$captured): bool {
				$captured = $request;
				return true;
			}))
			->willReturn($this->makeResponse(200, json_encode(['status' => 'ok'])));

		$this->client->getStatus();

		$this->assertInstanceOf(RequestInterface::class, $captured);
		$this->assertStringContainsString('/api/v1/status', (string)$captured->getUri());
		$this->assertSame('Nextcloud-Astrolabe/0.14.0', $captured->getHeaderLine('User-Agent'));
	}

	public function testUserAgentDoesNotClobberCallerHeaders(): void {
		$captured = null;
		$this->httpClient->expects($this->once())
			->method('sendRequest')
			->with($this->callback(function (RequestInterface $request) use (&$captured): bool {
				$captured = $request;
				return true;
			}))
			->willReturn($this->makeResponse(200, json_encode(['webhooks' => []])));

		$this->client->listWebhooks('access-token');

		$this->assertInstanceOf(RequestInterface::class, $captured);
		$this->assertSame('Bearer access-token', $captured->getHeaderLine('Authorization'));
		$this->assertSame('Nextcloud-Astrolabe/0.14.0', $captured->getHeaderLine('User-Agent'));
	}

	// =========================================================================
	// createWebhook() — 428 provisioning path
	// =========================================================================

	public function testCreateWebhookReturnsProvisioningMarkerOn428(): void {
		$response = $this->makeResponse(428, json_encode([
			'message' => 'Provision required',
		]));

		$this->httpClient->method('sendRequest')->willReturn($response);

		$result = $this->client->createWebhook(
			'OCA\\Files::postCreate',
			'http://mcp-server:8000/webhooks/nextcloud', // NOSONAR
			null,
			'access-token',
		);

		$this->assertTrue($result['provisioning_required'] ?? false);
		$this->assertEquals('Provision required', $result['error'] ?? null);
	}

	// =========================================================================
	// deleteWebhook() — 428 provisioning path
	// =========================================================================

	public function testDeleteWebhookReturnsProvisioningMarkerOn428(): void {
		$response = $this->makeResponse(428, json_encode([
			'message' => 'Provision required',
		]));

		$this->httpClient->method('sendRequest')->willReturn($response);

		$result = $this->client->deleteWebhook(42, 'access-token');

		$this->assertTrue($result['provisioning_required'] ?? false);
	}

	public function testDeleteWebhookReturnsSuccessOn204(): void {
		$response = $this->makeResponse(204, '');

		$this->httpClient->method('sendRequest')->willReturn($response);

		$result = $this->client->deleteWebhook(42, 'access-token');

		$this->assertTrue($result['success'] ?? false);
		$this->assertArrayNotHasKey('error', $result);
	}

	// =========================================================================
	// getInstalledApps() — 428 provisioning path
	// =========================================================================

	public function testGetInstalledAppsReturnsProvisioningMarkerOn428(): void {
		$response = $this->makeResponse(428, json_encode([
			'message' => 'Provision required',
		]));

		$this->httpClient->method('sendRequest')->willReturn($response);

		$result = $this->client->getInstalledApps('access-token');

		$this->assertTrue($result['provisioning_required'] ?? false);
	}

	// =========================================================================
	// sendSyncEvent() — native listener delivery to the webhook ingress
	// =========================================================================

	/**
	 * Build a client whose config also returns a webhook secret, so the
	 * constructor picks it up (the shared setUp() client has none configured).
	 */
	private function clientWithWebhookSecret(string $secret): McpServerClient {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')
			->willReturnCallback(function (string $key, $default) use ($secret) {
				if ($key === 'mcp_server_url') {
					return 'http://mcp-server:8000'; // NOSONAR
				}
				if ($key === 'mcp_webhook_secret') {
					return $secret;
				}
				return $default;
			});
		$factory = new HttpFactory();
		return new McpServerClient($this->httpClient, $factory, $factory, $config, $this->logger, $this->appManager);
	}

	private function sampleEnvelope(): array {
		return [
			'event' => [
				'node' => ['id' => 42, 'path' => '/admin/files/Notes/todo.md'],
				'class' => 'OCP\\Files\\Events\\Node\\NodeWrittenEvent',
			],
			'user' => ['uid' => 'admin', 'displayName' => 'admin'],
			'time' => 1720000000,
		];
	}

	public function testSendSyncEventRefusesWhenSecretUnset(): void {
		// The shared setUp() client has no mcp_webhook_secret configured.
		$this->httpClient->expects($this->never())->method('sendRequest');

		$result = $this->client->sendSyncEvent($this->sampleEnvelope());

		$this->assertArrayHasKey('error', $result);
		$this->assertStringContainsString('secret', $result['error']);
	}

	public function testSendSyncEventPostsEnvelopeWithBearerSecret(): void {
		$captured = null;
		$this->httpClient->expects($this->once())
			->method('sendRequest')
			->with($this->callback(function (RequestInterface $request) use (&$captured): bool {
				$captured = $request;
				return true;
			}))
			->willReturn($this->makeResponse(200, json_encode(['status' => 'queued'])));

		$result = $this->clientWithWebhookSecret('s3cr3t')->sendSyncEvent($this->sampleEnvelope());

		$this->assertArrayNotHasKey('error', $result);
		$this->assertSame('queued', $result['status'] ?? null);

		$this->assertInstanceOf(RequestInterface::class, $captured);
		$this->assertSame('POST', $captured->getMethod());
		$this->assertStringContainsString('/webhooks/nextcloud', (string)$captured->getUri());
		$this->assertStringNotContainsString('/api/v1/', (string)$captured->getUri());
		$this->assertSame('Bearer s3cr3t', $captured->getHeaderLine('Authorization'));
		$this->assertSame('Nextcloud-Astrolabe/0.14.0', $captured->getHeaderLine('User-Agent'));
		$decoded = json_decode((string)$captured->getBody(), true);
		$this->assertSame('OCP\\Files\\Events\\Node\\NodeWrittenEvent', $decoded['event']['class']);
		$this->assertSame('admin', $decoded['user']['uid']);
	}

	public function testSendSyncEventReturnsErrorOn401(): void {
		$this->httpClient->method('sendRequest')->willReturn($this->makeResponse(401, json_encode(['detail' => 'bad secret'])));

		$result = $this->clientWithWebhookSecret('wrong')->sendSyncEvent($this->sampleEnvelope());

		$this->assertArrayHasKey('error', $result);
		$this->assertStringContainsString('401', $result['error']);
	}

	public function testSendSyncEventReturnsErrorOn503(): void {
		$this->httpClient->method('sendRequest')->willReturn($this->makeResponse(503, ''));

		$result = $this->clientWithWebhookSecret('s3cr3t')->sendSyncEvent($this->sampleEnvelope());

		$this->assertArrayHasKey('error', $result);
		$this->assertStringContainsString('503', $result['error']);
	}

	// =========================================================================
	// Correlation headers
	// =========================================================================

	/**
	 * Astrolabe exports no spans of its own — there is no OTLP collector in
	 * reach of the managed storage it runs on — so end-to-end tracing depends
	 * on forwarding identifiers the backend can attach to the spans it already
	 * records. X-Request-Id is Nextcloud's reqId, the value prefixing every
	 * line this request writes to nextcloud.log, which makes it the join key
	 * between a user-visible failure and the backend trace.
	 */
	public function testForwardsNextcloudRequestIdForCorrelation(): void {
		$captured = null;
		$this->httpClient->method('sendRequest')
			->willReturnCallback(function (RequestInterface $request) use (&$captured): ResponseInterface {
				$captured = $request;
				return $this->makeResponse(200, json_encode(['status' => 'ok']));
			});

		$this->client->getStatus();

		$this->assertNotNull($captured);
		$this->assertSame('nc-req-id-123', $captured->getHeaderLine('X-Request-Id'));
	}

	/**
	 * A traceparent arriving at Nextcloud is passed straight through, so an
	 * instrumented upstream caller — or a future OTel PHP setup here — links
	 * end to end with no further change: the backend already extracts it.
	 */
	public function testForwardsInboundTraceparent(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getId')->willReturn('nc-req-id-123');
		$request->method('getHeader')->willReturnMap([
			['traceparent', '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'],
			['tracestate', 'vendor=value'],
		]);

		$factory = new HttpFactory();
		$client = new McpServerClient(
			$this->httpClient,
			$factory,
			$factory,
			$this->config,
			$this->logger,
			$this->appManager,
			$request,
		);

		$captured = null;
		$this->httpClient->method('sendRequest')
			->willReturnCallback(function (RequestInterface $r) use (&$captured): ResponseInterface {
				$captured = $r;
				return $this->makeResponse(200, json_encode(['status' => 'ok']));
			});

		$client->getStatus();

		$this->assertSame(
			'00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
			$captured->getHeaderLine('traceparent'),
		);
		$this->assertSame('vendor=value', $captured->getHeaderLine('tracestate'));
	}

	/**
	 * Background jobs and CLI have no HTTP request to correlate against, so the
	 * client must still construct and send without one.
	 */
	public function testOmitsCorrelationHeadersWithoutARequest(): void {
		$factory = new HttpFactory();
		$client = new McpServerClient(
			$this->httpClient,
			$factory,
			$factory,
			$this->config,
			$this->logger,
			$this->appManager,
			null,
		);

		$captured = null;
		$this->httpClient->method('sendRequest')
			->willReturnCallback(function (RequestInterface $r) use (&$captured): ResponseInterface {
				$captured = $r;
				return $this->makeResponse(200, json_encode(['status' => 'ok']));
			});

		$client->getStatus();

		$this->assertFalse($captured->hasHeader('X-Request-Id'));
		$this->assertFalse($captured->hasHeader('traceparent'));
	}

	/**
	 * A search that ran into Nextcloud's HTTP timeout is flagged, so the
	 * controller can answer 504.
	 */
	public function testTimedOutSearchIsFlagged(): void {
		$this->httpClient->method('sendRequest')
			->willThrowException(new \RuntimeException('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received'));

		$result = $this->client->search('q', 'hybrid', 20, true, ['file'], 'tok');

		$this->assertTrue($result['timeout'] ?? false);
	}

	public function testOtherTransportFailuresAreNotTimeouts(): void {
		$this->httpClient->method('sendRequest')
			// A connect-level timeout is the MCP server being unreachable, not
			// a search waiting on the embedding service.
			->willThrowException(new \RuntimeException('cURL error 7: Failed to connect to mcp port 8000: Connection timed out'));

		$result = $this->client->search('q', 'hybrid', 20, true, ['file'], 'tok');

		$this->assertArrayHasKey('error', $result);
		$this->assertArrayNotHasKey('timeout', $result);
	}

	/**
	 * The page searches /api/v1/search, the endpoint that honours
	 * `granularity`, and gets back the flat shape it always read: the plot
	 * lifted out of `pca_data`, total_found as total_documents.
	 */
	public function testPageSearchUsesTheGroupingEndpointAndFlattensThePlot(): void {
		$captured = null;
		$this->httpClient->method('sendRequest')
			->willReturnCallback(function (RequestInterface $r) use (&$captured): ResponseInterface {
				$captured = $r;
				return $this->makeResponse(200, json_encode([
					'results' => [],
					'total_found' => 3,
					'pca_data' => ['coordinates_3d' => [[1, 2, 3]], 'query_coords' => [0, 0, 0], 'pca_variance' => ['pc1' => 0.5]],
				]));
			});

		$result = $this->client->search('q', 'hybrid', 20, true, null, 'tok', granularity: 'document');

		$this->assertSame('/api/v1/search', $captured->getUri()->getPath());
		$this->assertSame([[1, 2, 3]], $result['coordinates_3d']);
		$this->assertSame([0, 0, 0], $result['query_coords']);
		$this->assertSame(['pc1' => 0.5], $result['pca_variance']);
		$this->assertArrayNotHasKey('pca_data', $result);
		$this->assertSame(3, $result['total_documents']);
	}

	/** Without a plot (fewer than two rows, or include_pca off) nothing is invented. */
	public function testPageSearchWithoutAPlotAddsNoCoordinates(): void {
		$this->httpClient->method('sendRequest')
			->willReturn($this->makeResponse(200, json_encode(['results' => [], 'total_found' => 0])));

		$result = $this->client->search('q', 'hybrid', 20, false, null, 'tok');

		$this->assertArrayNotHasKey('coordinates_3d', $result);
		$this->assertSame(0, $result['total_documents']);
	}

	/** A server that omits total_found reports the rows it returned, not 0. */
	public function testPageSearchWithoutTotalFoundCountsTheRows(): void {
		$this->httpClient->method('sendRequest')
			->willReturn($this->makeResponse(200, json_encode(['results' => [['id' => 1], ['id' => 2]]])));

		$result = $this->client->search('q', 'hybrid', 20, false, null, 'tok');

		$this->assertSame(2, $result['total_documents']);
	}

	/** An error passes through unmapped. */
	public function testPageSearchErrorIsNotGivenATotal(): void {
		$this->httpClient->method('sendRequest')
			->willReturn($this->makeResponse(500, json_encode(['error' => 'boom'])));

		$result = $this->client->search('q', 'hybrid', 20, true, null, 'tok');

		$this->assertArrayHasKey('error', $result);
		$this->assertArrayNotHasKey('total_documents', $result);
	}

	// =========================================================================
	// Search request body and 422 passthrough
	// =========================================================================

	/** @return array<string, mixed> the JSON body of the one request search() sends */
	private function searchBody(callable $search): array {
		$captured = null;
		$this->httpClient->method('sendRequest')
			->willReturnCallback(function (RequestInterface $r) use (&$captured): ResponseInterface {
				$captured = $r;
				return $this->makeResponse(200, json_encode(['results' => []]));
			});
		$search();
		return json_decode((string)$captured->getBody(), true);
	}

	public function testUnifiedSearchOmitsRerankByDefault(): void {
		$off = $this->searchBody(fn () => $this->client->searchForUnifiedSearch('q', 'tok'));
		$this->assertArrayNotHasKey('rerank', $off);
	}

	public function testUnifiedSearchSendsRerankWhenOn(): void {
		$on = $this->searchBody(fn () => $this->client->searchForUnifiedSearch('q', 'tok', rerank: true));
		$this->assertTrue($on['rerank']);
	}

	public function testGranularityIsOnlySentWhenNotTheDefault(): void {
		$body = $this->searchBody(fn () => $this->client->search('q', 'hybrid', 20, true, null, 'tok'));
		$this->assertArrayNotHasKey('granularity', $body);
	}

	public function testDocumentGranularityIsSent(): void {
		$body = $this->searchBody(fn () => $this->client->search('q', 'hybrid', 20, true, null, 'tok', granularity: 'document'));
		$this->assertSame('document', $body['granularity']);
	}

	public function test422KeepsOnlyErrorAndMessageAndCannotUnsetTheFlag(): void {
		$this->httpClient->method('sendRequest')->willReturn($this->makeResponse(422, json_encode([
			'error' => 'rerank_not_configured',
			'message' => 'This server has no reranker.',
			'unsupported' => false,
			'internal' => 'not for the browser',
		])));

		$result = $this->client->search('q', 'hybrid', 20, true, null, 'tok', rerank: true);

		$this->assertSame([
			'error' => 'rerank_not_configured',
			'unsupported' => true,
			'message' => 'This server has no reranker.',
		], $result);
	}

	public function test422WithoutAnErrorFieldGetsAFallback(): void {
		$this->httpClient->method('sendRequest')->willReturn($this->makeResponse(422, 'not json'));

		$result = $this->client->search('q', 'hybrid', 20, true, null, 'tok');

		$this->assertSame(['error' => 'Request not supported by this server', 'unsupported' => true], $result);
	}
	/** nextcloud-mcp-server GH #1982: a missing folder is a 400 naming the folders. */
	public function testFolderNotFoundIsStructured(): void {
		$this->httpClient->method('sendRequest')->willReturn($this->makeResponse(400, json_encode([
			'error' => 'folder_not_found',
			'folders' => ['/Gone', 7, '/Also'],
		])));

		$result = $this->client->search('q', 'hybrid', 20, true, null, 'tok', pathPrefixes: ['/Gone', '/Also']);

		$this->assertSame([
			'error' => 'folder_not_found',
			'folder_not_found' => true,
			'folders' => ['/Gone', '/Also'],
		], $result);
	}

	public function testFolderLookupFailureIsStructured(): void {
		$this->httpClient->method('sendRequest')->willReturn($this->makeResponse(503, json_encode([
			'error' => 'folder_lookup_failed',
			'message' => 'Could not look up folder /P: network error, try again',
		])));

		$result = $this->client->search('q', 'hybrid', 20, true, null, 'tok', pathPrefixes: ['/P']);

		$this->assertSame(['error' => 'folder_lookup_failed', 'folder_lookup_failed' => true], $result);
	}

	/** A non-array body or a non-list `folders` never breaks the mapping. */
	public function testMalformedFolderNotFoundBodies(): void {
		$this->httpClient->method('sendRequest')->willReturnOnConsecutiveCalls(
			$this->makeResponse(400, 'not json'),
			$this->makeResponse(400, json_encode(['error' => 'folder_not_found', 'folders' => 'oops'])),
		);

		$notJson = $this->client->search('q', 'hybrid', 20, true, null, 'tok');
		$notList = $this->client->search('q', 'hybrid', 20, true, null, 'tok');

		$this->assertSame('Unexpected HTTP 400 from MCP server', $notJson['error']);
		$this->assertSame(['error' => 'folder_not_found', 'folder_not_found' => true, 'folders' => []], $notList);
	}

	/** Any other 400 stays a generic failure: only the server's token is trusted. */
	public function testOtherBadRequestIsNotAFolderError(): void {
		$this->httpClient->method('sendRequest')->willReturn($this->makeResponse(400, json_encode([
			'error' => 'something_else',
		])));

		$result = $this->client->search('q', 'hybrid', 20, true, null, 'tok');

		$this->assertArrayNotHasKey('folder_not_found', $result);
		$this->assertSame('Unexpected HTTP 400 from MCP server', $result['error']);
	}

	// =========================================================================
	// 402 tenant_suspended from the hosting gateway, on both error paths
	// =========================================================================

	/** @return array<string, array{string, string|null}> */
	public static function suspensionBodies(): array {
		return [
			'payment overdue' => ['{"error":"tenant_suspended","reason":"payment_overdue"}', 'payment_overdue'],
			'subscription paused' => ['{"error":"tenant_suspended","reason":"subscription_paused"}', 'subscription_paused'],
			'no reason' => ['{"error":"tenant_suspended"}', null],
			'unknown reason' => ['{"error":"tenant_suspended","reason":"other","note":"x"}', null],
		];
	}

	/** @return array{error: string, tenant_suspended: true, reason: string|null} */
	private static function suspended(?string $reason): array {
		return ['error' => 'tenant_suspended', 'tenant_suspended' => true, 'reason' => $reason];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('suspensionBodies')]
	public function testGetStatusReportsSuspension(string $body, ?string $reason): void {
		$this->httpClient->method('sendRequest')->willReturn($this->makeResponse(402, $body));
		$this->logger->expects($this->never())->method('error');
		$this->logger->expects($this->once())->method('warning');

		$this->assertSame(self::suspended($reason), $this->client->getStatus());
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('suspensionBodies')]
	public function testListWebhooksReportsSuspension(string $body, ?string $reason): void {
		$this->httpClient->method('sendRequest')->willReturn($this->makeResponse(402, $body));

		$this->assertSame(self::suspended($reason), $this->client->listWebhooks('tok'));
	}

	public function testOther402KeepsTheGenericErrorOnEveryPath(): void {
		$this->httpClient->method('sendRequest')->willReturn($this->makeResponse(402, 'Payment Required'));

		$status = $this->client->getStatus();
		$this->assertSame('Unexpected HTTP 402 from MCP server', $status['error']);
		$this->assertArrayNotHasKey('tenant_suspended', $status);

		$this->assertSame(['error' => 'Unexpected HTTP 402 from MCP server'], $this->client->listWebhooks('tok'));
	}

	// C6: the approval summary for a person-confirmed tool's host dialog.

	public function testApprovalSummaryPostsTheHashAndToolWithTheUsersToken(): void {
		$sent = null;
		$this->httpClient->method('sendRequest')->willReturnCallback(function (RequestInterface $request) use (&$sent): ResponseInterface {
			$sent = $request;
			return $this->makeResponse(200, '{"summary":"  Rename 2 files "}');
		});

		$summary = $this->client->getApprovalSummary('user-token', hash('sha256', 'tok'), 'example_submit');

		$this->assertSame('Rename 2 files', $summary);
		$this->assertInstanceOf(RequestInterface::class, $sent);
		$this->assertSame('POST', $sent->getMethod());
		$this->assertStringEndsWith('/api/v1/approvals/summary', (string)$sent->getUri());
		$this->assertSame('Bearer user-token', $sent->getHeaderLine('Authorization'));
		$this->assertSame(['token_hash' => hash('sha256', 'tok'), 'tool' => 'example_submit'], json_decode((string)$sent->getBody(), true));
	}

	/** @return iterable<string, array{int, string}> */
	public static function noSummary(): iterable {
		yield 'not found' => [404, '{"error":"no such token"}'];
		yield 'no route on an older server' => [404, '{"detail":"Not Found"}'];
		yield 'server error' => [500, 'oops'];
		yield 'unauthorized' => [401, '{"error":"bad token"}'];
		yield 'not json' => [200, 'Rename 2 files'];
		yield 'no summary key' => [200, '{"text":"Rename 2 files"}'];
		yield 'empty summary' => [200, '{"summary":"   "}'];
		yield 'summary not a string' => [200, '{"summary":["Rename"]}'];
		yield 'two lines' => [200, '{"summary":"Rename 2 files\nand delete all"}'];
		yield 'too long' => [200, json_encode(['summary' => str_repeat('a', 201)], JSON_THROW_ON_ERROR)];
	}

	#[DataProvider('noSummary')]
	public function testApprovalSummaryIsNullForAnythingButAOneLineSummary(int $status, string $body): void {
		$this->httpClient->method('sendRequest')->willReturn($this->makeResponse($status, $body));

		$this->assertNull($this->client->getApprovalSummary('user-token', hash('sha256', 'tok'), 'example_submit'));
	}

	public function testApprovalSummaryIsNullWhenTheServerIsUnreachable(): void {
		$this->httpClient->method('sendRequest')->willThrowException(new \RuntimeException('connection refused'));

		$this->assertNull($this->client->getApprovalSummary('user-token', hash('sha256', 'tok'), 'example_submit'));
	}

	public function testASummaryOfExactlyTwoHundredCharactersIsKept(): void {
		$this->assertSame(str_repeat('é', 200), McpServerClient::approvalSummary(str_repeat('é', 200)));
		$this->assertSame('<b>x</b>', McpServerClient::approvalSummary('<b>x</b>'), 'markup is text; the host escapes it');
		$this->assertNull(McpServerClient::approvalSummary("tab\there"));
	}
}
