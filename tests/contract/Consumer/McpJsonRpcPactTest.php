<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Contract\Consumer;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\HttpFactory;
use Mcp\Client\Client;
use OCA\Astrolabe\Service\Mcp\McpClientFactory;
use OCA\Astrolabe\Service\McpApp\ViewTools;
use OCA\Astrolabe\Service\McpTokenMinter;
use OCP\App\IAppManager;
use OCP\IConfig;
use PhpPact\Consumer\InteractionBuilder;
use PhpPact\Consumer\Matcher\Matcher;
use PhpPact\Consumer\Model\ConsumerRequest;
use PhpPact\Consumer\Model\ProviderResponse;
use PhpPact\Standalone\MockService\MockServerConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Consumer contract: astrolabe -> nextcloud-mcp-server's MCP JSON-RPC surface
 * (`POST /mcp`), the part the MCP App viewer depends on (ADR-0001 §2/§3,
 * ADR-043 §5 and §9A; Deck board 11 card #1769).
 *
 * Astrolabe's real McpClientFactory and the mcp/sdk client drive the mock, so
 * the pact holds the requests astrolabe actually sends: the handshake, then
 * `tools/list` (read by ViewTools to choose a viewer from argument names) and
 * `tools/call open_document` (whose `structuredContent.focus_chunk` drives the
 * stale-passage notice).
 *
 * The provider pacticipant is `nextcloud-mcp-server-mcp`, separate from the
 * `/api/v1` pact's `nextcloud-mcp-server`: this surface is verified against an
 * in-process app with faked provider states, not against the live stack.
 * The server runs stateless (no Mcp-Session-Id) with JSON responses.
 *
 * Only the calls astrolabe's PHP makes are pinned. The view's own calls through
 * the host proxy (read_document_bytes, read_document_chunks) pass through
 * unchanged and belong to the view harness (ADR-043 §9B).
 */
final class McpJsonRpcPactTest extends TestCase {
	private const VIEWER = 'ui://nextcloud-mcp/document-viewer.html';
	private const FILE_ID = 4242;
	private const NOTE_ID = 77;

	private Matcher $m;

	protected function setUp(): void {
		parent::setUp();
		$this->m = new Matcher();
	}

	private function config(): MockServerConfig {
		$config = new MockServerConfig();
		$config
			->setConsumer('astrolabe')
			->setProvider('nextcloud-mcp-server-mcp')
			->setPactDir(__DIR__ . '/../pacts');
		if ($logLevel = getenv('PACT_LOGLEVEL')) {
			$config->setLogLevel($logLevel);
		}
		return $config;
	}

	/** A JSON-RPC POST to /mcp with the given body. */
	private function post(array $body): ConsumerRequest {
		return (new ConsumerRequest())
			->setMethod('POST')
			->setPath('/mcp')
			->addHeader('Authorization', $this->m->regex('Bearer test-token', '^Bearer \S+$'))
			->addHeader('Content-Type', 'application/json')
			->setBody($body);
	}

	private function json(array $body): ProviderResponse {
		return (new ProviderResponse())
			->setStatus(200)
			->addHeader('Content-Type', $this->m->regex('application/json', '^application/json'))
			->setBody($body);
	}

	/**
	 * The handshake every connection makes: initialize, then the initialized
	 * notification. The server is stateless, so it sends no Mcp-Session-Id and
	 * the client opens no listen stream or session DELETE.
	 */
	private function handshake(InteractionBuilder $builder): void {
		$builder
			->uponReceiving('an MCP initialize request from astrolabe')
			->with($this->post([
				'jsonrpc' => '2.0',
				'id' => $this->m->integer(1),
				'method' => 'initialize',
				'params' => [
					// Pinned on purpose: McpClientFactory pins this revision, and moving
					// to another one changes this pact.
					'protocolVersion' => '2025-11-25',
					// The MCP Apps extension: without it the server offers no app tools.
					'capabilities' => ['extensions' => ['io.modelcontextprotocol/ui' => ['mimeTypes' => ['text/html;profile=mcp-app']]]],
					'clientInfo' => $this->m->like(['name' => 'Astrolabe', 'version' => '0.0.0', 'description' => 'Nextcloud Astrolabe']),
				],
			]))
			->willRespondWith($this->json([
				'jsonrpc' => '2.0',
				'id' => $this->m->integer(1),
				'result' => [
					'protocolVersion' => '2025-11-25',
					'capabilities' => ['tools' => $this->m->like(new \stdClass())],
					'serverInfo' => $this->m->like(['name' => 'Nextcloud MCP', 'version' => '0.0.0']),
				],
			]), false);

		$builder->newInteraction();
		$builder
			->uponReceiving('the MCP initialized notification from astrolabe')
			->with($this->post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']))
			->willRespondWith((new ProviderResponse())->setStatus(202), false);

		$builder->newInteraction();
	}

	/** An MCP App connection through astrolabe's own factory, pointed at the mock. */
	private function connect(MockServerConfig $config): Client {
		$minter = $this->createMock(McpTokenMinter::class);
		$minter->method('mintForUser')->willReturn('test-token');
		$ncConfig = $this->createMock(IConfig::class);
		$ncConfig->method('getSystemValue')->willReturnCallback(
			static fn (string $key, mixed $default): mixed => $key === 'mcp_server_url' ? (string)$config->getBaseUri() : $default,
		);
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppVersion')->willReturn('0.0.0');
		$http = new HttpFactory();
		$factory = new McpClientFactory($minter, $ncConfig, $appManager, new GuzzleClient(['http_errors' => false]), $http, $http, new NullLogger());
		return $factory->connect('alice', '', true);
	}

	/** One viewer tool as tools/list returns it: the argument names astrolabe probes, matched by presence. */
	private function viewerTool(string $name, array $properties, string $view = self::VIEWER, string $scope = 'files.read'): array {
		return [
			'name' => $name,
			'inputSchema' => [
				'type' => 'object',
				'properties' => array_map(fn (): mixed => $this->m->like(new \stdClass()), array_flip($properties)),
			],
			// Read-only, so the host runs it without asking the user to confirm.
			'annotations' => ['readOnlyHint' => true],
			'_meta' => [
				'ui' => ['resourceUri' => $view],
				// Without published scopes astrolabe drops the tool (fail closed).
				ViewTools::SCOPES_META_KEY => $this->m->eachLike($this->m->regex($scope, '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$')),
			],
		];
	}

	public function testToolsListNamesTheViewerToolsAndTheirArguments(): void {
		$config = $this->config();
		$builder = new InteractionBuilder($config);
		$this->handshake($builder);
		$builder
			->given('the document viewer tools are listed')
			->uponReceiving('a tools/list request from astrolabe')
			->with($this->post(['jsonrpc' => '2.0', 'id' => $this->m->integer(2), 'method' => 'tools/list']))
			->willRespondWith($this->json([
				'jsonrpc' => '2.0',
				'id' => $this->m->integer(2),
				'result' => [
					// Contains these two, in any order, among whatever else is listed.
					'tools' => $this->m->arrayContaining([
						$this->viewerTool('open_document', ['file_id', 'chunk_index', 'chunk_start', 'chunk_end']),
						$this->viewerTool('read_document_bytes', ['file_id', 'offset']),
					]),
				],
			]));

		$client = $this->connect($config);
		try {
			$tools = ViewTools::fromListing($client->listTools()->tools, self::VIEWER);
		} finally {
			$client->disconnect();
		}

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$this->assertContains('chunk_start', $tools['open_document']['params'] ?? []);
		$this->assertContains('chunk_end', $tools['open_document']['params'] ?? []);
		$this->assertContains('offset', $tools['read_document_bytes']['params'] ?? []);
		$this->assertSame('files.read', $tools['open_document']['scopes'] ?? null);
		$this->assertFalse($tools['open_document']['write'] ?? true);
	}

	/** @return array<string, mixed> open_document's structuredContent from the mock. */
	private function openDocument(string $state, string $description, array $arguments, mixed $focus): array {
		return $this->launch($state, $description, 'open_document', $arguments, [
			'file_id' => self::FILE_ID,
			'focus_chunk' => $focus,
			'chunks' => $this->m->eachLike(['index' => 1, 'start' => 120, 'end' => 480]),
		]);
	}

	/**
	 * One launch-tool call, as McpAppController relays the host's: the tool name
	 * is exact, the arguments are recorded with their real values.
	 *
	 * @param array<string, mixed> $structuredContent the answer the consumer relies on
	 * @return array<string, mixed> the structuredContent from the mock
	 */
	private function launch(string $state, string $description, string $tool, array $arguments, array $structuredContent): array {
		$config = $this->config();
		$builder = new InteractionBuilder($config);
		$this->handshake($builder);
		$builder
			->given($state)
			->uponReceiving($description)
			->with($this->post([
				'jsonrpc' => '2.0',
				'id' => $this->m->integer(2),
				'method' => 'tools/call',
				// The tool name is exact; the arguments are recorded with their real
				// values, which the provider states are written against.
				'params' => ['name' => $tool, 'arguments' => $this->m->like($arguments)],
			]))
			->willRespondWith($this->json([
				'jsonrpc' => '2.0',
				'id' => $this->m->integer(2),
				'result' => [
					'content' => $this->m->eachLike(['type' => 'text', 'text' => 'Opened.']),
					'structuredContent' => $structuredContent,
				],
			]));

		$client = $this->connect($config);
		try {
			$result = $client->callTool($tool, $arguments)->jsonSerialize();
		} finally {
			$client->disconnect();
		}

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$this->assertIsArray($result['structuredContent'] ?? null);
		return $result['structuredContent'];
	}

	public function testOpenDocumentResolvesMatchingOffsetsToAChunk(): void {
		$content = $this->openDocument(
			'file 4242 is indexed with a chunk at offsets 120..480',
			'an open_document call with offsets that match a chunk',
			['file_id' => self::FILE_ID, 'chunk_start' => 120, 'chunk_end' => 480],
			$this->m->integer(1),
		);
		$this->assertIsInt($content['focus_chunk']);
	}

	public function testOpenDocumentAnswersNullForOffsetsMatchingNoChunk(): void {
		$content = $this->openDocument(
			'file 4242 is indexed but no chunk has offsets 121..480',
			'an open_document call with offsets that match no chunk',
			['file_id' => self::FILE_ID, 'chunk_start' => 121, 'chunk_end' => 480],
			null,
		);
		$this->assertNull($content['focus_chunk']);
	}

	public function testOpenDocumentEchoesAKnownChunkIndex(): void {
		$content = $this->openDocument(
			'file 4242 is indexed',
			'an open_document call with a chunk index',
			['file_id' => self::FILE_ID, 'chunk_index' => 2],
			2,
		);
		$this->assertSame(2, $content['focus_chunk']);
	}

	public function testToolsListNamesTheRecordViewerTool(): void {
		$config = $this->config();
		$builder = new InteractionBuilder($config);
		$this->handshake($builder);
		$builder
			->given('the record viewer tools are listed')
			->uponReceiving('a tools/list request from astrolabe for the record viewer')
			->with($this->post(['jsonrpc' => '2.0', 'id' => $this->m->integer(2), 'method' => 'tools/list']))
			->willRespondWith($this->json([
				'jsonrpc' => '2.0',
				'id' => $this->m->integer(2),
				'result' => [
					'tools' => $this->m->arrayContaining([
						$this->viewerTool('open_record', ['doc_type', 'doc_id', 'chunk_start', 'chunk_end'], ViewTools::RECORD_VIEWER_URI, 'notes.read'),
					]),
				],
			]));

		$client = $this->connect($config);
		try {
			$tools = ViewTools::fromListing($client->listTools()->tools, ViewTools::RECORD_VIEWER_URI);
		} finally {
			$client->disconnect();
		}

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		// Astrolabe launches it with these, and mints its published scopes.
		$this->assertEqualsCanonicalizing(['doc_type', 'doc_id', 'chunk_start', 'chunk_end'], $tools['open_record']['params'] ?? null);
		$this->assertNotSame('', $tools['open_record']['scopes'] ?? '');
		$this->assertFalse($tools['open_record']['write'] ?? true);
	}

	/** @return array<string, mixed> open_record's structuredContent from the mock. */
	private function openRecord(string $state, string $description, array $arguments, mixed $focus): array {
		return $this->launch($state, $description, 'open_record', $arguments, [
			'doc_type' => 'note',
			'doc_id' => self::NOTE_ID,
			'title' => $this->m->like('Homelab notes'),
			'text' => $this->m->like('The cluster runs three control-plane nodes.'),
			'size' => $this->m->integer(43),
			'truncated' => $this->m->boolean(false),
			'focus' => $focus,
		]);
	}

	public function testOpenRecordResolvesMatchingOffsetsToAPassage(): void {
		$content = $this->openRecord(
			'note 77 is indexed with a passage at offsets 0..43',
			'an open_record call with offsets that match a passage',
			['doc_type' => 'note', 'doc_id' => self::NOTE_ID, 'chunk_start' => 0, 'chunk_end' => 43],
			['start' => $this->m->integer(0), 'end' => $this->m->integer(43)],
		);
		$this->assertIsInt($content['focus']['start'] ?? null);
		$this->assertIsInt($content['focus']['end'] ?? null);
	}

	public function testOpenRecordAnswersNullForOffsetsMatchingNoPassage(): void {
		$content = $this->openRecord(
			'note 77 is indexed but no passage has offsets 1..43',
			'an open_record call with offsets that match no passage',
			['doc_type' => 'note', 'doc_id' => self::NOTE_ID, 'chunk_start' => 1, 'chunk_end' => 43],
			null,
		);
		$this->assertNull($content['focus']);
	}
}
