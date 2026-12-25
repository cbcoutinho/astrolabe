<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\FakeMcpServer;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\HttpFactory;
use Mcp\Client\Client;
use Mcp\Client\Handler\Request\ElicitationCallbackInterface;
use Mcp\Client\Handler\Request\ElicitationRequestHandler;
use Mcp\Client\Transport\HttpTransport;
use Mcp\Schema\ClientCapabilities;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Elicitation\BooleanSchemaDefinition;
use Mcp\Schema\Enum\ElicitAction;
use Mcp\Schema\Request\ElicitRequest;
use Mcp\Schema\Result\ElicitResult;
use PHPUnit\Framework\TestCase;

/**
 * The fake MCP server (`tests/fake-mcp-server/server.php`), run for real under
 * `php -S` and driven through mcp/sdk's own client.
 *
 * Each test starts the built-in server on a free local port with a fresh
 * temporary state directory, and tearDown stops it. When the built-in server
 * cannot start (no free port, no `proc_open`, or it exits or does not listen
 * within a few seconds), the test is skipped with markTestSkipped rather than
 * failed: that is the environment, not the server.
 */
final class FakeMcpServerTest extends TestCase {
	private const START_TIMEOUT_SECONDS = 10;

	private string $stateDir;
	private string $stderrFile;
	private int $port = 0;
	/** @var resource|null */
	private $process = null;
	/** @var list<ElicitRequest> the questions the server asked */
	private array $asked = [];
	private ElicitResult $answer;

	protected function setUp(): void {
		parent::setUp();
		$this->stateDir = sys_get_temp_dir() . '/astrolabe-fake-mcp-' . bin2hex(random_bytes(6));
		mkdir($this->stateDir, 0700, true);
		$this->stderrFile = $this->stateDir . '.stderr';
		touch($this->stderrFile);
		$this->answer = new ElicitResult(ElicitAction::Accept, ['confirm' => true]);
	}

	protected function tearDown(): void {
		$this->stopServer();
		self::removeTree($this->stateDir);
		@unlink($this->stderrFile);
		parent::tearDown();
	}

	public function testHealthAnswers200(): void {
		$this->startServer($this->stateDir);

		[$status, $body] = $this->get('/health');

		$this->assertSame(200, $status);
		$this->assertNotSame('', trim($body));
	}

	public function testAnyOtherPathIs404(): void {
		$this->startServer($this->stateDir);

		$this->assertSame(404, $this->get('/nowhere')[0]);
	}

	public function testListsBothToolsWithTheirAnnotations(): void {
		$this->startServer($this->stateDir);
		$client = $this->client();

		$tools = [];
		foreach ($client->listTools()->tools as $tool) {
			$tools[$tool->name] = $tool;
		}
		$client->disconnect();

		$this->assertArrayHasKey('example_list_notes', $tools);
		$this->assertTrue($tools['example_list_notes']->annotations?->readOnlyHint);

		$this->assertArrayHasKey('example_archive_note', $tools);
		$archive = $tools['example_archive_note'];
		$this->assertSame('Archive note', $archive->title);
		$this->assertFalse($archive->annotations?->readOnlyHint);
		$this->assertTrue($archive->annotations?->destructiveHint);
		$this->assertSame('in_place', $archive->meta['nextcloud-mcp/effect'] ?? null);
		$this->assertSame('integer', $archive->inputSchema['properties']['note_id']['type'] ?? null);
		$this->assertSame(['note_id'], $archive->inputSchema['required'] ?? null);
	}

	/** C7: the person-confirmed tool carries the flag, the other tools do not. */
	public function testListsAPersonConfirmedWriteWithThePersonFlag(): void {
		$this->startServer($this->stateDir);
		$client = $this->client();

		$tools = [];
		foreach ($client->listTools()->tools as $tool) {
			$tools[$tool->name] = $tool;
		}
		$client->disconnect();

		$this->assertArrayHasKey('example_archive_note_confirmed', $tools);
		$person = $tools['example_archive_note_confirmed'];
		$this->assertTrue($person->meta['nextcloud-mcp/person'] ?? null);
		$this->assertSame('in_place', $person->meta['nextcloud-mcp/effect'] ?? null);
		$this->assertFalse($person->annotations?->readOnlyHint);
		$this->assertSame('string', $person->inputSchema['properties']['approval']['type'] ?? null);
		$this->assertArrayNotHasKey('nextcloud-mcp/person', $tools['example_archive_note']->meta ?? []);
		$this->assertArrayNotHasKey('nextcloud-mcp/person', $tools['example_list_notes']->meta ?? []);
	}

	public function testThePersonConfirmedToolArchivesWithoutAQuestion(): void {
		$this->startServer($this->stateDir);
		$client = $this->client();

		$client->callTool('example_archive_note_confirmed', ['note_id' => 42, 'approval' => 'invented-approval']);
		$client->disconnect();

		$this->assertSame([], $this->asked);
		$this->assertStringContainsString('archived note 42', (string)file_get_contents($this->stderrFile));
	}

	public function testAnAcceptedAnswerArchivesNote42Once(): void {
		$this->startServer($this->stateDir);
		$client = $this->client();

		$this->assertFalse($this->archived($client, 42), 'note 42 starts out not archived');

		$client->callTool('example_archive_note', ['note_id' => 42]);
		$this->assertTrue($this->archived($client, 42));
		// Asked once, with one boolean field.
		$this->assertCount(1, $this->asked);
		$properties = $this->asked[0]->requestedSchema?->properties ?? [];
		$this->assertCount(1, $properties);
		$this->assertInstanceOf(BooleanSchemaDefinition::class, array_values($properties)[0]);

		// A second accepted call finds it archived and changes nothing.
		$client->callTool('example_archive_note', ['note_id' => 42]);
		$client->disconnect();
		$this->assertTrue($this->archived($this->client(), 42));

		$this->assertSame(1, $this->changeLines(), 'one stderr line per change');
	}

	/**
	 * @dataProvider refusals
	 */
	public function testARefusedAnswerChangesNothing(ElicitResult $answer): void {
		$this->answer = $answer;
		$this->startServer($this->stateDir);
		$client = $this->client();

		$result = $client->callTool('example_archive_note', ['note_id' => 42]);

		$this->assertStringContainsString('Nothing was changed', self::text($result->content));
		$this->assertCount(1, $this->asked);
		$this->assertFalse($this->archived($client, 42));
		$client->disconnect();
		$this->assertSame(0, $this->changeLines());
	}

	/**
	 * @return array<string, array{ElicitResult}>
	 */
	public static function refusals(): array {
		return [
			'declined' => [new ElicitResult(ElicitAction::Decline)],
			'cancelled' => [new ElicitResult(ElicitAction::Cancel)],
			'accepted, but not ticked' => [new ElicitResult(ElicitAction::Accept, ['confirm' => false])],
		];
	}

	public function testAnUnknownNoteChangesNothing(): void {
		$this->startServer($this->stateDir);
		$client = $this->client();

		$result = $client->callTool('example_archive_note', ['note_id' => 404]);
		$client->disconnect();

		$this->assertStringContainsString('Nothing was changed', self::text($result->content));
		$this->assertSame([], $this->asked, 'nothing to confirm for a note that does not exist');
		$this->assertSame(0, $this->changeLines());
	}

	public function testTheStateSurvivesARestart(): void {
		$this->startServer($this->stateDir);
		$client = $this->client();
		$client->callTool('example_archive_note', ['note_id' => 42]);
		$client->disconnect();

		$this->stopServer();
		$this->startServer($this->stateDir);

		$this->assertTrue($this->archived($this->client(), 42));
	}

	/** Without a state directory nothing is served and nothing is written. */
	public function testWithoutAStateDirEveryRequestIs500AndNothingIsWritten(): void {
		$serverDir = dirname(__DIR__, 2) . '/fake-mcp-server';
		$before = scandir($serverDir);
		$this->startServer(null);

		foreach (['/health', '/mcp', '/nowhere'] as $path) {
			[$status, $body, $contentType] = $this->get($path);
			$this->assertSame(500, $status, $path);
			$this->assertStringStartsWith('text/plain', $contentType, $path);
			$this->assertStringContainsString('ASTROLABE_FAKE_MCP_STATE_DIR', $body, $path);
		}

		$this->assertSame($before, scandir($serverDir), 'no file next to the server');
		$this->assertSame(['.', '..'], scandir($this->stateDir), 'no file in an unnamed state dir');
	}

	private function startServer(?string $stateDir): void {
		if (!function_exists('proc_open')) {
			$this->markTestSkipped('proc_open is not available, so the built-in server cannot start.');
		}
		$probe = @stream_socket_server('tcp://127.0.0.1:0');
		if ($probe === false) {
			$this->markTestSkipped('No free local port for the built-in server.');
		}
		$name = (string)stream_socket_get_name($probe, false);
		fclose($probe);
		$this->port = (int)substr($name, strrpos($name, ':') + 1);

		$env = getenv();
		unset($env['ASTROLABE_FAKE_MCP_STATE_DIR'], $env['PHP_CLI_SERVER_WORKERS']);
		if ($stateDir !== null) {
			$env['ASTROLABE_FAKE_MCP_STATE_DIR'] = $stateDir;
		}

		$process = proc_open(
			[PHP_BINARY, '-S', '127.0.0.1:' . $this->port, 'tests/fake-mcp-server/server.php'],
			[0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $this->stderrFile, 'a']],
			$pipes,
			dirname(__DIR__, 3),
			$env,
		);
		if (!is_resource($process)) {
			$this->markTestSkipped('The built-in server could not be started.');
		}
		$this->process = $process;

		$deadline = microtime(true) + self::START_TIMEOUT_SECONDS;
		while (microtime(true) < $deadline) {
			if (!proc_get_status($process)['running']) {
				break;
			}
			$socket = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.2);
			if ($socket !== false) {
				fclose($socket);
				return;
			}
			usleep(50_000);
		}
		$this->stopServer();
		$this->markTestSkipped('The built-in server did not start: ' . trim((string)file_get_contents($this->stderrFile)));
	}

	private function stopServer(): void {
		if ($this->process === null) {
			return;
		}
		proc_terminate($this->process);
		proc_close($this->process);
		$this->process = null;
	}

	/** @return array{int, string, string} status, body and Content-Type */
	private function get(string $path): array {
		$response = (new GuzzleClient(['http_errors' => false, 'timeout' => 10]))
			->sendRequest((new HttpFactory())->createRequest('GET', 'http://127.0.0.1:' . $this->port . $path));
		return [$response->getStatusCode(), (string)$response->getBody(), $response->getHeaderLine('Content-Type')];
	}

	/** A client that answers every question with $this->answer and records it. */
	private function client(): Client {
		$callback = new class(function (ElicitRequest $request): ElicitResult {
			$this->asked[] = $request;
			return $this->answer;
		}) implements ElicitationCallbackInterface {
			/** @param \Closure(ElicitRequest): ElicitResult $answer */
			public function __construct(
				private \Closure $answer,
			) {
			}

			public function __invoke(ElicitRequest $request): ElicitResult {
				return ($this->answer)($request);
			}
		};
		$client = Client::builder()
			->setClientInfo('fake-mcp-server-test', '1.0.0')
			->setCapabilities(new ClientCapabilities(elicitation: true))
			->addRequestHandler(new ElicitationRequestHandler($callback))
			->setInitTimeout(10)
			->setRequestTimeout(10)
			->setMaxRetries(0)
			->build();
		$factory = new HttpFactory();
		// No Authorization header: the server accepts none.
		$client->connect(new HttpTransport(
			'http://127.0.0.1:' . $this->port . '/mcp',
			[],
			new GuzzleClient(['http_errors' => false, 'timeout' => 10]),
			$factory,
			$factory,
		));
		return $client;
	}

	private function archived(Client $client, int $id): bool {
		$listing = json_decode(self::text($client->callTool('example_list_notes')->content), true, 512, JSON_THROW_ON_ERROR);
		foreach ($listing['notes'] as $note) {
			if ($note['id'] === $id) {
				return $note['archived'];
			}
		}
		$this->fail(sprintf('note %d is not listed', $id));
	}

	/** @param array<array-key, mixed> $content */
	private static function text(array $content): string {
		$text = '';
		foreach ($content as $part) {
			if ($part instanceof TextContent) {
				$text .= (string)$part->text;
			}
		}
		return $text;
	}

	/** The server's stderr lines recording a change (php -S logs each request there too). */
	private function changeLines(): int {
		return preg_match_all('/^fake-mcp: archived note \d+$/m', (string)file_get_contents($this->stderrFile));
	}

	private static function removeTree(string $dir): void {
		if (!is_dir($dir)) {
			return;
		}
		foreach (new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		) as $entry) {
			/** @var \SplFileInfo $entry */
			$entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
		}
		rmdir($dir);
	}
}
