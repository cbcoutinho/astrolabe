<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Contract\Consumer;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\HttpFactory;
use Mcp\Client\Client;
use OCA\Astrolabe\Service\Assistant\AgentLoop;
use OCA\Astrolabe\Service\Assistant\ConfirmationGate;
use OCA\Astrolabe\Service\Mcp\ConfirmWritesExtension;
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
 * the pact holds the requests astrolabe actually sends: `server/discover`, then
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
	/** Pinned on purpose: McpClientFactory pins this revision, and moving to another one changes this pact. */
	private const PROTOCOL = '2026-07-28';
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

	/**
	 * A JSON-RPC request to /mcp. From 2026-07-28 on there is no session: every
	 * request carries the protocol version, the client and its capabilities.
	 */
	private function rpc(int $id, string $method, array $params = [], ?array $capabilities = null): ConsumerRequest {
		$request = (new ConsumerRequest())
			->setMethod('POST')
			->setPath('/mcp')
			->addHeader('Authorization', $this->m->regex('Bearer test-token', '^Bearer \S+$'))
			->addHeader('Content-Type', 'application/json')
			->addHeader('MCP-Protocol-Version', self::PROTOCOL)
			->addHeader('Mcp-Method', $method)
			->setBody([
				'jsonrpc' => '2.0',
				'id' => $this->m->integer($id),
				'method' => $method,
				'params' => $params + ['_meta' => [
					'io.modelcontextprotocol/protocolVersion' => self::PROTOCOL,
					// The MCP Apps extension: without it the server offers no app tools.
					'io.modelcontextprotocol/clientCapabilities' => $capabilities ?? ['extensions' => ['io.modelcontextprotocol/ui' => ['mimeTypes' => ['text/html;profile=mcp-app']]]],
					'io.modelcontextprotocol/clientInfo' => $this->m->like(['name' => 'Astrolabe', 'version' => '0.0.0', 'description' => 'Nextcloud Astrolabe']),
				]],
			]);
		return isset($params['name']) ? $request->addHeader('Mcp-Name', $params['name']) : $request;
	}

	private function json(array $body): ProviderResponse {
		return (new ProviderResponse())
			->setStatus(200)
			->addHeader('Content-Type', $this->m->regex('application/json', '^application/json'))
			->setBody($body);
	}

	/**
	 * How every connection starts: astrolabe asks which versions the server
	 * speaks. There is no session to open, so nothing else precedes the call.
	 */
	private function discover(InteractionBuilder $builder, ?array $capabilities = null): void {
		$builder
			->uponReceiving('an MCP server/discover request from astrolabe')
			->with($this->rpc(1, 'server/discover', [], $capabilities))
			->willRespondWith($this->json([
				'jsonrpc' => '2.0',
				'id' => $this->m->integer(1),
				'result' => [
					'supportedVersions' => $this->m->arrayContaining([self::PROTOCOL]),
					'capabilities' => ['tools' => $this->m->like(new \stdClass())],
				],
			]), false);

		$builder->newInteraction();
	}

	/** An MCP App connection through astrolabe's own factory, pointed at the mock. */
	private function connect(MockServerConfig $config, ?ConfirmationGate $gate = null): Client {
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
		return $gate === null ? $factory->connect('alice', '', true) : $factory->connect('alice', '', false, $gate);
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
		$this->discover($builder);
		$builder
			->given('the document viewer tools are listed')
			->uponReceiving('a tools/list request from astrolabe')
			->with($this->rpc(2, 'tools/list'))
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
		$this->discover($builder);
		$builder
			->given($state)
			->uponReceiving($description)
			// The tool name is exact; the arguments are recorded with their real
			// values, which the provider states are written against.
			->with($this->rpc(2, 'tools/call', ['name' => $tool, 'arguments' => $this->m->like($arguments)]))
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
		$this->discover($builder);
		$builder
			->given('the record viewer tools are listed')
			->uponReceiving('a tools/list request from astrolabe for the record viewer')
			->with($this->rpc(2, 'tools/list'))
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

	/**
	 * A tool marked for a view (`nextcloud-mcp/views`) rather than bound to it:
	 * the example plugin's example_ping, which its view calls and the model
	 * calls without opening the view (ADR-0002 §6). The pact names no
	 * `ui.resourceUri` for it; astrolabe keeps it for the view from the marker.
	 */
	public function testToolsListNamesAToolMarkedForTheExampleView(): void {
		$view = 'ui://example/home.html';
		$config = $this->config();
		$builder = new InteractionBuilder($config);
		$this->discover($builder);
		$builder
			->given("the example plugin's view tools are listed")
			->uponReceiving('a tools/list request from astrolabe for the example view')
			->with($this->rpc(2, 'tools/list'))
			->willRespondWith($this->json([
				'jsonrpc' => '2.0',
				'id' => $this->m->integer(2),
				'result' => [
					'tools' => $this->m->arrayContaining([[
						'name' => 'example_ping',
						'description' => $this->m->like('Answer with pong.'),
						'inputSchema' => ['type' => 'object'],
						// effect "read" derives a read-only hint: the host runs it without asking.
						'annotations' => ['readOnlyHint' => true],
						'_meta' => [
							ViewTools::VIEWS_META_KEY => $this->m->arrayContaining([$view]),
							ViewTools::SCOPES_META_KEY => ['example.read'],
							ViewTools::EFFECT_META_KEY => 'read',
						],
					]]),
				],
			]));

		$client = $this->connect($config);
		try {
			$listed = $client->listTools()->tools;
		} finally {
			$client->disconnect();
		}

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$ping = array_values(array_filter($listed, static fn ($tool): bool => $tool->name === 'example_ping'))[0] ?? null;
		$this->assertNotNull($ping);
		$this->assertArrayNotHasKey('resourceUri', is_array($ping->meta['ui'] ?? null) ? $ping->meta['ui'] : []);
		$tools = ViewTools::fromListing($listed, $view);
		$this->assertSame('example.read', $tools['example_ping']['scopes'] ?? null);
		$this->assertFalse($tools['example_ping']['write'] ?? true);
		$this->assertArrayNotHasKey('launch', $tools['example_ping'] ?? []);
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

	/**
	 * The due-date listing's rows carry `doc_type` and `url` (Deck card #895):
	 * the Assistant links each listed card on its own line from them. The rows
	 * are pinned in `structuredContent`, which mirrors the JSON text block the
	 * agent reads.
	 */
	public function testDueDateCardsCarryADocTypeAndAUrl(): void {
		$content = $this->launch(
			'a deck card with a due date exists',
			'a tools/call deck_get_cards_by_due_date request from astrolabe',
			'deck_get_cards_by_due_date',
			['due_before' => '2027-03-01T00:00:00+01:00'],
			[
				'cards' => $this->m->eachLike([
					'id' => $this->m->integer(1),
					'title' => $this->m->like('Pay rent'),
					'doc_type' => 'deck_card',
					'url' => $this->m->regex('https://cloud.example/apps/deck/card/1', '^https?://\S+$'),
				]),
			],
		);
		$this->assertSame('deck_card', $content['cards'][0]['doc_type'] ?? null);
		$this->assertMatchesRegularExpression('#^https?://#', (string)($content['cards'][0]['url'] ?? ''));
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

	/** The provider state of the Assistant's confirmed write (cross-repo contract C5). */
	private const NEW_NOTE_STATE = 'a new note can be created';
	private const NEW_NOTE = ['title' => 'Weekend hike plan', 'content' => 'Pack water and a map.', 'category' => ''];
	private const NEW_NOTE_QUESTION = 'Create the note "Weekend hike plan" in no category? Content: Pack water and a map.';
	/** The server's name for this question: the MCP SDK derives it from the function that asks. */
	private const NEW_NOTE_QUESTION_KEY = 'nextcloud_mcp_server.server.notes:_ask_create_note';
	private const CONFIRM_FORM = ['type' => 'object', 'properties' => ['confirm' => ['type' => 'boolean']], 'required' => ['confirm']];

	/**
	 * What an Assistant connection declares on every request: form elicitation
	 * and the confirm-writes opt-in (contract C6), and no MCP Apps extension.
	 *
	 * @return array<string, mixed>
	 */
	private static function assistantCapabilities(): array {
		return [
			'elicitation' => ['form' => new \stdClass()],
			'extensions' => [ConfirmWritesExtension::EXTENSION_ID => new \stdClass()],
		];
	}

	/**
	 * With the opt-in, tools/list marks nc_notes_create_note as a write the
	 * server asks about (contract C1), so the Assistant offers it as confirmable.
	 */
	public function testToolsListMarksTheNoteCreateToolForAnOptedInAssistant(): void {
		$config = $this->config();
		$builder = new InteractionBuilder($config);
		$this->discover($builder, self::assistantCapabilities());
		$builder
			->given(self::NEW_NOTE_STATE)
			->uponReceiving('a tools/list request from the astrolabe assistant with the confirm-writes opt-in')
			->with($this->rpc(2, 'tools/list', [], self::assistantCapabilities()))
			->willRespondWith($this->json([
				'jsonrpc' => '2.0',
				'id' => $this->m->integer(2),
				'result' => [
					'tools' => $this->m->arrayContaining([[
						'name' => 'nc_notes_create_note',
						'inputSchema' => [
							'type' => 'object',
							'properties' => array_map(fn (): mixed => $this->m->like(new \stdClass()), array_flip(array_keys(self::NEW_NOTE))),
						],
						'_meta' => [AgentLoop::CONFIRMATION_META => AgentLoop::CONFIRMATION_ELICITATION],
					]]),
				],
			]));

		$client = $this->connect($config, new ConfirmationGate());
		try {
			$tools = $client->listTools()->tools;
		} finally {
			$client->disconnect();
		}

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$create = array_values(array_filter($tools, static fn ($t): bool => $t->name === 'nc_notes_create_note'));
		$this->assertCount(1, $create);
		$this->assertSame(AgentLoop::KIND_CONFIRMABLE, AgentLoop::classify($create[0]));
	}

	/**
	 * The confirmed call: tools/call first answers with the server's question
	 * (contract C2, an input-required result), and the same call repeated with
	 * the accept returns the created note (contract C4).
	 */
	public function testNoteCreateAsksAndWritesAfterTheAccept(): void {
		$config = $this->config();
		$builder = new InteractionBuilder($config);
		$this->discover($builder, self::assistantCapabilities());
		$call = ['name' => 'nc_notes_create_note', 'arguments' => $this->m->like(self::NEW_NOTE)];
		$builder
			->given(self::NEW_NOTE_STATE)
			->uponReceiving('a tools/call nc_notes_create_note request from the opted-in astrolabe assistant')
			->with($this->rpc(2, 'tools/call', $call, self::assistantCapabilities()))
			->willRespondWith($this->json([
				'jsonrpc' => '2.0',
				'id' => $this->m->integer(2),
				'result' => [
					'resultType' => 'input_required',
					// Sealed by the server and different every time; the repeated call must send it back.
					'requestState' => $this->m->like('v1.sealed-state'),
					'inputRequests' => $this->m->like([
						self::NEW_NOTE_QUESTION_KEY => [
							'method' => 'elicitation/create',
							'params' => [
								'mode' => 'form',
								'message' => self::NEW_NOTE_QUESTION,
								'requestedSchema' => self::CONFIRM_FORM,
							],
						],
					]),
				],
			]), false);
		$builder->newInteraction();
		$builder
			->given(self::NEW_NOTE_STATE)
			->uponReceiving('a tools/call nc_notes_create_note request repeated with the accepted confirmation')
			->with($this->rpc(3, 'tools/call', $call + [
				'inputResponses' => [self::NEW_NOTE_QUESTION_KEY => ['action' => 'accept', 'content' => ['confirm' => true]]],
				// The provider state asks the question first and supplies the real value.
				'requestState' => $this->m->fromProviderState($this->m->like('v1.sealed-state'), '${newNoteRequestState}'),
			], self::assistantCapabilities()))
			->willRespondWith($this->json([
				'jsonrpc' => '2.0',
				'id' => $this->m->integer(3),
				'result' => [
					'content' => $this->m->eachLike(['type' => 'text', 'text' => 'Created note "Weekend hike plan".']),
					'isError' => false,
				],
			]));

		// The SDK repeats the call under a new JSON-RPC id.
		// The confirm turn: the gate accepts only the question the user saw.
		$gate = new ConfirmationGate();
		$gate->begin(true, ConfirmationGate::digest(self::NEW_NOTE_QUESTION, self::CONFIRM_FORM));
		$client = $this->connect($config, $gate);
		try {
			$result = $client->callTool('nc_notes_create_note', self::NEW_NOTE);
		} finally {
			$client->disconnect();
		}

		$this->assertTrue($builder->verify(), 'Pact consumer verification failed');
		$this->assertTrue($gate->asked());
		$this->assertNull($gate->question(), 'accepted, not recorded as a new question');
		$this->assertFalse($result->isError);
	}
}
