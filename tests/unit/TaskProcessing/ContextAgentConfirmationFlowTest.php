<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\TaskProcessing;

use Mcp\Schema\Request\ElicitRequest;
use OCA\Astrolabe\Db\AgentConversation;
use OCA\Astrolabe\Db\AgentConversationMapper;
use OCA\Astrolabe\Service\Assistant\AgentLoop;
use OCA\Astrolabe\Service\Assistant\AssistantCapabilities;
use OCA\Astrolabe\Service\Assistant\AttachmentResolver;
use OCA\Astrolabe\TaskProcessing\ContextAgentProvider;
use OCA\Astrolabe\Tests\Unit\Db\InMemoryAgentPendingCallMapper;
use OCA\Astrolabe\Tests\Unit\Service\Assistant\ConfirmationGateTest;
use OCA\Astrolabe\Tests\Unit\Service\Assistant\ExemplarMcpServer;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Ask, then confirm or cancel, across two `process()` turns: the real
 * provider, agent loop, confirmation gate and pending-call policy, against a
 * fake MCP server serving the Exemplar tool.
 *
 * How it is marked: the fake server is a mocked MCP client driven by the
 * {@see ExemplarMcpServer} trait, so it runs in the unit tier on every CI
 * lane, in group `confirmation-flow`. It skips itself only when the MCP SDK's
 * elicitation classes are not installed (`setUp()`), which is the one thing
 * the fake needs to start. The real server's side of the same exchange is a
 * Pact gap, named in the PR that added this test.
 */
#[Group('confirmation-flow')]
final class ContextAgentConfirmationFlowTest extends TestCase {
	use ExemplarMcpServer;

	private InMemoryAgentPendingCallMapper $pending;
	private AgentConversation $conversation;

	protected function setUp(): void {
		parent::setUp();
		if (!class_exists(ElicitRequest::class)) {
			$this->markTestSkipped('The MCP SDK is not installed, so the fake MCP server cannot start.');
		}
		$this->pending = new InMemoryAgentPendingCallMapper($this->createMock(IDBConnection::class));
		$this->conversation = new AgentConversation();
		$this->conversation->setId(1);
		$this->conversation->setToken('tok-flow');
		$this->conversation->setUserId('alice');
		$this->conversation->setDecodedHistory([]);
	}

	private function provider(): ContextAgentProvider {
		$conversations = $this->createMock(AgentConversationMapper::class);
		$conversations->method('findForUser')->willReturnCallback(
			fn (string $token, string $userId): ?AgentConversation => $token === 'tok-flow' && $userId === 'alice' ? $this->conversation : null,
		);
		$conversations->method('appendTurns')->willReturnCallback(
			static function (AgentConversation $conversation, array $turns, int $keep): bool {
				$conversation->appendTurns($turns, $keep);
				return true;
			},
		);
		return new ContextAgentProvider($this->loop(), $conversations, $this->createMock(LoggerInterface::class), $this->pending, $this->createMock(AttachmentResolver::class), $this->createMock(AssistantCapabilities::class));
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, list<string>|string>
	 */
	private function turn(ContextAgentProvider $provider, string $input, int $confirmation = 0, array $extra = []): array {
		return $provider->process('alice', [
			'input' => $input,
			'confirmation' => $confirmation,
			'conversation_token' => 'tok-flow',
		] + $extra, static function (float $p): void {
		});
	}

	/**
	 * Not named `ask()`: that is the fake server's own method, and a method
	 * here would override the trait's.
	 *
	 * @return array<string, list<string>|string> the first turn's output
	 */
	private function firstTurnAsks(ContextAgentProvider $provider): array {
		$this->modelTurns = [$this->modelCalls([['name' => 'example_archive_note', 'args' => self::ARGS]])];
		$first = $this->turn($provider, 'Archive my packing list');

		$actions = json_decode((string)$first['actions'], true);
		$this->assertSame(ConfirmationGateTest::MESSAGE, $actions[0]['args']['question'] ?? null);
		$this->assertFalse($this->archived, 'asking changes nothing');
		$this->assertCount(1, $this->pending->rows);
		return $first;
	}

	public function testAskThenConfirmArchivesOnce(): void {
		$provider = $this->provider();
		$this->firstTurnAsks($provider);

		$this->modelTurns = [['output' => 'The note is archived.', 'tool_calls' => '']];
		$second = $this->turn($provider, '', 1);

		$this->assertTrue($this->archived);
		$this->assertStringContainsString('The note is archived.', (string)$second['output']);
		$this->assertSame('', $second['actions']);
		$this->assertSame([], $this->pending->rows, 'the confirmation is used up');
		$this->assertSame(2, count(array_filter($this->calls, static fn (array $c): bool => $c['name'] === 'example_archive_note')));

		// A second Confirm finds nothing to run.
		$third = $this->turn($provider, '', 1);
		$this->assertSame(AgentLoop::EXPIRED, $third['output']);
		$this->assertSame(2, count($this->calls));
	}

	/** @return iterable<string, array{array<string, mixed>, bool}> */
	public static function confirmInstructions(): iterable {
		yield 'present' => [['user_instructions' => "Close each answer with a line starting with 'In short:'"], true];
		yield 'empty' => [['user_instructions' => ''], false];
		yield 'whitespace only' => [['user_instructions' => "  \n "], false];
		yield 'not a string' => [['user_instructions' => 7], false];
		yield 'missing' => [[], false];
	}

	/** The model round after a confirmation gets the block exactly when instructions were sent. */
	#[DataProvider('confirmInstructions')]
	public function testTheRoundAfterAConfirmationCarriesTheInstructionsOnlyWhenPresent(array $extra, bool $block): void {
		$provider = $this->provider();
		$this->firstTurnAsks($provider);

		$this->modelTurns = [['output' => 'The note is archived.', 'tool_calls' => '']];
		$this->turn($provider, '', 1, $extra);

		$this->assertTrue($this->archived);
		$systemPrompt = (string)$this->tasks[count($this->tasks) - 1]->getInput()['system_prompt'];
		$this->assertSame($block, str_contains($systemPrompt, AgentLoop::INSTRUCTIONS_LABEL));
		if ($block) {
			$this->assertStringEndsWith("\n'In short:'", str_replace("with a line starting with 'In short:'", "\n'In short:'", $systemPrompt));
		} else {
			$this->assertMatchesRegularExpression('/\nNow: [^\n]+\.$/', $systemPrompt, 'nothing after the Now: line');
		}
	}

	public function testAskThenCancelChangesNothing(): void {
		$provider = $this->provider();
		$this->firstTurnAsks($provider);
		$callsBefore = count($this->calls);
		$tasksBefore = count($this->tasks);

		$second = $this->turn($provider, '', 0);

		$this->assertSame(AgentLoop::NOTHING_CHANGED, $second['output']);
		$this->assertFalse($this->archived);
		$this->assertSame([], $this->pending->rows);
		$this->assertSame($callsBefore, count($this->calls), 'no tool call');
		$this->assertSame($tasksBefore, count($this->tasks), 'no model call');
	}
}
