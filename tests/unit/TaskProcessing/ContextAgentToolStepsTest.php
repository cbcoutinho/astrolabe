<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\TaskProcessing;

use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Enum\ElicitAction;
use Mcp\Schema\Request\ElicitRequest;
use Mcp\Schema\Result\CallToolResult;
use OCA\Astrolabe\AppInfo\Application;
use OCA\Astrolabe\Db\AgentConversation;
use OCA\Astrolabe\Db\AgentConversationMapper;
use OCA\Astrolabe\Service\Assistant\AssistantCapabilities;
use OCA\Astrolabe\Service\Assistant\AttachmentResolver;
use OCA\Astrolabe\TaskProcessing\AbstractContextAgentProvider;
use OCA\Astrolabe\TaskProcessing\ContextAgentProvider;
use OCA\Astrolabe\TaskProcessing\MultimodalContextAgentProvider;
use OCA\Astrolabe\TaskProcessing\OptionsAwareContextAgentProvider;
use OCA\Astrolabe\TaskProcessing\OptionsAwareMultimodalContextAgentProvider;
use OCA\Astrolabe\TaskProcessing\StepReporter;
use OCA\Astrolabe\Tests\Unit\Db\InMemoryAgentPendingCallMapper;
use OCA\Astrolabe\Tests\Unit\Service\Assistant\ExemplarMcpServer;
use OCP\IDBConnection;
use OCP\TaskProcessing\SynchronousProviderOptions;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The agent's tool steps: reported as intermediate output on Nextcloud 35
 * when the task prefers streaming, and returned as the final `sources` on
 * every version. The real providers and agent loop, against the fake
 * Exemplar MCP server.
 *
 * Tests that need Nextcloud 35's options-aware interface skip themselves where
 * it does not exist (the OCP-min PHPUnit job); the rest run everywhere.
 */
final class ContextAgentToolStepsTest extends TestCase {
	use ExemplarMcpServer;

	/** An invented search query, to check that no report carries arguments. */
	private const QUERY = 'Lighthouse maintenance plan';
	/** An invented document title the read tool returns. */
	private const DOC_TITLE = 'Harbour inspection checklist';

	private InMemoryAgentPendingCallMapper $pending;
	private AgentConversation $conversation;
	/** @var list<array<string, mixed>> */
	private array $reports = [];

	protected function setUp(): void {
		parent::setUp();
		if (!class_exists(ElicitRequest::class)) {
			$this->markTestSkipped('The MCP SDK is not installed, so the fake MCP server cannot start.');
		}
		$this->reset();
	}

	private function reset(): void {
		$this->pending = new InMemoryAgentPendingCallMapper($this->createMock(IDBConnection::class));
		$this->conversation = new AgentConversation();
		$this->conversation->setId(1);
		$this->conversation->setToken('tok-steps');
		$this->conversation->setUserId('alice');
		$this->conversation->setDecodedHistory([]);
		$this->calls = [];
		$this->tasks = [];
		$this->reports = [];
		$this->archived = false;
	}

	private static function requireOptionsAware(): void {
		if (!interface_exists(Application::OPTIONS_AWARE_PROVIDER)) {
			self::markTestSkipped('Nextcloud\'s options-aware provider interface does not exist in this OCP (it arrives in 35).');
		}
	}

	/** The read tool returns one citable note, and echoes nothing of its arguments. */
	private function serve(string $name, array $arguments): CallToolResult {
		$this->calls[] = ['name' => $name, 'arguments' => $arguments];
		if ($name === 'example_list_notes') {
			return new CallToolResult([new TextContent(json_encode([
				'results' => [['id' => 7, 'doc_type' => 'note', 'title' => self::DOC_TITLE]],
			], JSON_THROW_ON_ERROR))]);
		}
		if ($name !== 'example_archive_note') {
			return new CallToolResult([new TextContent('ok')]);
		}
		$answer = $this->ask();
		if ($answer === null || $answer->action !== ElicitAction::Accept) {
			return new CallToolResult([new TextContent('Not changed.')], true);
		}
		$this->archived = true;
		return new CallToolResult([new TextContent('Archived note 42.')]);
	}

	/**
	 * @template T of AbstractContextAgentProvider
	 * @param class-string<T> $class
	 * @return T
	 */
	private function provider(string $class): AbstractContextAgentProvider {
		$conversations = $this->createMock(AgentConversationMapper::class);
		$conversations->method('findForUser')->willReturnCallback(
			fn (string $token, string $userId): ?AgentConversation => $token === 'tok-steps' && $userId === 'alice' ? $this->conversation : null,
		);
		$conversations->method('appendTurns')->willReturnCallback(
			static function (AgentConversation $conversation, array $turns, int $keep): bool {
				$conversation->appendTurns($turns, $keep);
				return true;
			},
		);
		return new $class($this->loop(), $conversations, $this->createMock(LoggerInterface::class), $this->pending, $this->createMock(AttachmentResolver::class), $this->createMock(AssistantCapabilities::class));
	}

	/**
	 * @param (callable(array<string, mixed>): mixed)|null $report
	 * @return array<string, mixed>
	 */
	private function turn(AbstractContextAgentProvider $provider, string $input, int $confirmation = 0, bool $stream = false, ?callable $report = null): array {
		$input = ['input' => $input, 'confirmation' => $confirmation, 'conversation_token' => 'tok-steps'];
		$progress = static function (float $p): bool {
			return true;
		};
		if ($provider instanceof OptionsAwareContextAgentProvider || $provider instanceof OptionsAwareMultimodalContextAgentProvider) {
			$report ??= function (array $output): bool {
				$this->reports[] = $output;
				return true;
			};
			return $provider->process('alice', $input, $progress, new SynchronousProviderOptions(false, $stream, $report));
		}
		return $provider->process('alice', $input, $progress);
	}

	/** Two offered tools in two rounds, then the answer. */
	private function twoRounds(): void {
		$this->modelTurns = [
			$this->modelCalls([['name' => 'example_list_notes', 'args' => ['query' => self::QUERY]]]),
			$this->modelCalls([['name' => 'example_start_batch', 'args' => ['note_id' => 7]]]),
			['output' => 'Here is what I found.', 'tool_calls' => ''],
		];
	}

	/** @return list<string> the distinct `sources` values, in report order */
	private function reportedSources(): array {
		$seen = [];
		foreach ($this->reports as $report) {
			$this->assertSame('', $report['output']);
			$this->assertIsString($report['sources'], 'the Assistant JSON.parse()s the intermediate sources');
			if (end($seen) !== $report['sources']) {
				$seen[] = $report['sources'];
			}
		}
		return $seen;
	}

	public function testStreamingTurnReportsEachStepAsAJsonString(): void {
		self::requireOptionsAware();
		$this->twoRounds();
		$result = $this->turn($this->provider(OptionsAwareContextAgentProvider::class), 'Find the plan', stream: true);

		$this->assertSame(['["List notes"]', '["List notes","Start batch"]'], $this->reportedSources());
		// Each list is reported when the call starts and when it returns.
		$this->assertCount(4, $this->reports);
		$this->assertSame(['List notes', 'Start batch'], $result['sources']);
	}

	public function testMultimodalStreamingTurnReportsSteps(): void {
		self::requireOptionsAware();
		$this->twoRounds();
		$result = $this->turn($this->provider(OptionsAwareMultimodalContextAgentProvider::class), 'Find the plan', stream: true);

		$this->assertSame(['["List notes"]', '["List notes","Start batch"]'], $this->reportedSources());
		$this->assertSame([], $result['output_attachments']);
	}

	public function testWithoutPreferStreamingNothingIsReported(): void {
		self::requireOptionsAware();
		$this->twoRounds();
		$streamed = $this->turn($this->provider(OptionsAwareContextAgentProvider::class), 'Find the plan', stream: false, report: function (array $output): bool {
			$this->fail('no report without preferStreaming');
		});

		$this->reset();
		$this->twoRounds();
		$plain = $this->turn($this->provider(ContextAgentProvider::class), 'Find the plan');

		$this->assertSame($plain, $streamed);
	}

	/** @return array<string, mixed> a turn that ends with a pending confirmation */
	private function askingTurn(?callable $report): array {
		$this->reset();
		$this->modelTurns = [
			$this->modelCalls([['name' => 'example_list_notes', 'args' => ['query' => self::QUERY]]]),
			$this->modelCalls([['name' => 'example_archive_note', 'args' => self::ARGS]]),
		];
		$provider = $this->provider(OptionsAwareContextAgentProvider::class);
		return $this->turn($provider, 'Archive the plan', stream: $report !== null, report: $report);
	}

	public function testAFailingReportChangesNothingInTheTurn(): void {
		self::requireOptionsAware();
		$baseline = $this->askingTurn(null);
		$this->assertNotSame('', $baseline['actions'], 'the turn ends with a confirmation');

		$throwing = $this->askingTurn(static function (array $output): bool {
			throw new \RuntimeException('notify_push is down');
		});
		$refusing = $this->askingTurn(static fn (array $output): bool => false);

		foreach ([$throwing, $refusing] as $result) {
			$this->assertSame($baseline['output'], $result['output']);
			$this->assertSame($baseline['actions'], $result['actions']);
			$this->assertSame($baseline['conversation_token'], $result['conversation_token']);
			$this->assertSame($baseline['sources'], $result['sources']);
		}
	}

	public function testAReportFailureIsLoggedOncePerTurnWithoutTheLabel(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('debug')->with(
			$this->logicalNot($this->stringContains('List notes')),
			$this->callback(static fn (array $context): bool => !str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'List notes')),
		);
		$steps = new StepReporter($logger, static function (array $output): bool {
			throw new \RuntimeException('down');
		});
		$steps->step('List notes');
		$steps->step('List notes');
		$steps->step('Start batch');

		$this->assertSame(['List notes', 'Start batch'], $steps->labels());
	}

	public function testNoReportCarriesArgumentsResultsOrModelText(): void {
		self::requireOptionsAware();
		$this->twoRounds();
		$this->turn($this->provider(OptionsAwareContextAgentProvider::class), 'Find the plan', stream: true);

		$this->assertNotSame([], $this->reports);
		foreach ($this->reports as $report) {
			$encoded = json_encode($report, JSON_THROW_ON_ERROR);
			$this->assertStringNotContainsString(self::QUERY, $encoded, 'no arguments');
			$this->assertStringNotContainsString(self::DOC_TITLE, $encoded, 'no tool result');
			$this->assertStringNotContainsString('Here is what I found', $encoded, 'no model text');
		}
	}

	public function testConfirmTurnReportsTheConfirmedToolBeforeTheResult(): void {
		self::requireOptionsAware();
		$provider = $this->provider(OptionsAwareContextAgentProvider::class);
		$this->modelTurns = [$this->modelCalls([['name' => 'example_archive_note', 'args' => self::ARGS]])];
		$this->turn($provider, 'Archive my packing list');
		$this->assertCount(1, $this->pending->rows);

		$this->reports = [];
		$this->modelTurns = [['output' => 'The note is archived.', 'tool_calls' => '']];
		$result = $this->turn($provider, '', 1, stream: true);

		$this->assertTrue($this->archived, (string)$result['output']);
		$this->assertSame(['["Archive note"]'], $this->reportedSources());
		$this->assertSame(['Archive note'], $result['sources']);
	}

	public function testFinalSourcesAreTheToolsThatRanAndTheLinksStayInTheAnswer(): void {
		$this->modelTurns = [
			$this->modelCalls([
				['name' => 'example_list_notes', 'args' => ['query' => self::QUERY]],
				['name' => 'example_start_batch', 'args' => ['note_id' => 7]],
			]),
			$this->modelCalls([['name' => 'example_list_notes', 'args' => ['query' => 'again']]]),
			['output' => 'Here is what I found.', 'tool_calls' => ''],
		];
		$result = $this->turn($this->provider(ContextAgentProvider::class), 'Find the plan');

		$this->assertSame(['List notes', 'Start batch'], $result['sources'], 'each tool once, in call order');
		$this->assertMatchesRegularExpression('/\*\*Sources\*\*\n- \[' . self::DOC_TITLE . '\]\([^)]+\)$/', (string)$result['output']);
	}

	public function testAToolThatWasNotOfferedIsNoStep(): void {
		$this->modelTurns = [
			$this->modelCalls([['name' => 'example_unknown_tool', 'args' => []]]),
			['output' => 'Nothing found.', 'tool_calls' => ''],
		];
		$result = $this->turn($this->provider(ContextAgentProvider::class), 'Find the plan');

		$this->assertSame([], $result['sources']);
	}

	public function testOlderNextcloudLoadsTodaysProvidersAndAnswers(): void {
		// Runs in the OCP-min job, where the options-aware interface is missing.
		$this->assertTrue(class_exists(ContextAgentProvider::class));
		$this->assertTrue(class_exists(MultimodalContextAgentProvider::class));
		$this->assertSame('OCP\TaskProcessing\TaskTypes\MultimodalContextAgentInteraction', MultimodalContextAgentProvider::TASK_TYPE_CLASS);

		$this->modelTurns = [['output' => 'Hello there.', 'tool_calls' => '']];
		$result = $this->turn($this->provider(ContextAgentProvider::class), 'Hi');
		$this->assertSame('Hello there.', $result['output']);
		$this->assertSame([], $result['sources']);
	}

	public function testRegistrationPicksTheOptionsAwareClassesOnlyWhereTheInterfaceExists(): void {
		$this->assertSame(
			[ContextAgentProvider::class, MultimodalContextAgentProvider::class],
			Application::agentProviders(true, true, true, false),
		);
		$this->assertSame(
			[OptionsAwareContextAgentProvider::class, OptionsAwareMultimodalContextAgentProvider::class],
			Application::agentProviders(true, true, true, true),
		);
		$this->assertSame([], Application::agentProviders(false, true, true, true));

		self::requireOptionsAware();
		foreach ([[ContextAgentProvider::class, OptionsAwareContextAgentProvider::class], [MultimodalContextAgentProvider::class, OptionsAwareMultimodalContextAgentProvider::class]] as [$today, $aware]) {
			$this->assertSame(
				(new \ReflectionClass($today))->newInstanceWithoutConstructor()->getId(),
				(new \ReflectionClass($aware))->newInstanceWithoutConstructor()->getId(),
			);
		}
	}
}
