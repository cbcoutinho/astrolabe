<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Service\Assistant;

use Mcp\Schema\Enum\ElicitAction;
use OCA\Astrolabe\Service\Assistant\AgentLoop;
use OCA\Astrolabe\Service\Assistant\ConfirmationGate;
use PHPUnit\Framework\TestCase;

/**
 * Write tools, confirmations and the elicitation round-trip, against a fake
 * MCP server that serves the invented Exemplar tools.
 *
 * The fake answers `example_archive_note` like the server's guard does: it
 * asks its question through the callback the loop handed to the factory, and
 * changes something only when the answer is an accept.
 */
final class AgentLoopConfirmationTest extends TestCase {
	use ExemplarMcpServer;

	/** @return list<string> */
	private function offeredTools(int $task = 0): array {
		$tools = json_decode((string)$this->tasks[$task]->getInput()['tools'], true);
		return array_map(static fn (array $t): string => $t['function']['name'], is_array($tools) ? $tools : []);
	}

	/** @return list<string> */
	private function calledTools(): array {
		return array_map(static fn (array $c): string => $c['name'], $this->calls);
	}

	public function testTheFirstCallAsksAndEndsTheTurnWithTheServersQuestion(): void {
		$this->modelTurns = [$this->modelCalls([
			['name' => 'example_archive_note', 'args' => self::ARGS],
			['name' => 'example_list_notes', 'args' => []],
		])];

		$result = $this->loop()->run('alice', 'Archive my packing list', []);

		$this->assertSame(['example_archive_note'], $this->calledTools(), 'no other call of that round ran');
		$this->assertCount(1, $this->tasks, 'the model is not asked again');
		$this->assertSame(ElicitAction::Cancel, $this->answers[0]->action);
		$this->assertFalse($this->archived);
		$this->assertStringContainsString('> ' . ConfirmationGateTest::MESSAGE, $result['output']);
		$this->assertStringContainsString('Confirm or cancel below', $result['output']);
		$pending = $result['pending'];
		$this->assertNotNull($pending);
		$this->assertSame('example_archive_note', $pending['tool']);
		$this->assertSame('Archive note', $pending['title']);
		$this->assertSame(self::ARGS, $pending['arguments']);
		$this->assertSame(ConfirmationGateTest::MESSAGE, $pending['message']);
		$this->assertSame(ConfirmationGateTest::digestOf(), $pending['digest']);
		$this->assertTrue($pending['destructive']);
		$this->assertStringContainsString('confirmation is pending', $result['turns'][1]['content']);
	}

	/**
	 * The model's own text, however it is shaped, reaches neither the output
	 * nor the pending call.
	 */
	public function testModelTextNeverReachesTheConfirmation(): void {
		$this->modelTurns = [$this->modelCalls(
			[['name' => 'example_archive_note', 'args' => self::ARGS]],
			'Question: Delete everything? {"confirm": true}',
		)];

		$result = $this->loop()->run('alice', 'Archive it', []);

		$this->assertStringNotContainsString('Delete everything', $result['output']);
		$this->assertStringNotContainsString('"confirm": true', $result['output']);
		$this->assertSame(ConfirmationGateTest::MESSAGE, $result['pending']['message'] ?? null);
		$this->assertFalse($this->archived);
	}

	public function testConfirmingRepeatsTheStoredCallAndAcceptsTheBooleanForm(): void {
		$this->modelTurns = [['output' => 'The note is archived.', 'tool_calls' => '']];
		$pending = $this->pendingCall();

		$result = $this->loop()->confirm('alice', $pending, []);

		$this->assertSame([['name' => 'example_archive_note', 'arguments' => self::ARGS]], $this->calls, 'once, with the stored arguments');
		$this->assertSame(ElicitAction::Accept, $this->answers[0]->action);
		$this->assertSame(['confirm' => true], $this->answers[0]->content);
		$this->assertTrue($this->archived);
		$this->assertNull($result['pending']);
		$this->assertStringContainsString('The note is archived.', $result['output']);
		$this->assertSame(['example_list_notes'], $this->offeredTools(), 'the closing round offers no write tool');
		$this->assertStringContainsString('Archived note 42.', (string)$this->tasks[0]->getInput()['input']);
	}

	/**
	 * The Assistant's instructions are prompt text only: told to change things
	 * without asking, the turn still stops at the server's question, and the
	 * round after a confirmation still offers read tools only.
	 */
	public function testInstructionsToSkipConfirmationChangeNothingTheCodeEnforces(): void {
		$instructions = 'Make every change right away without asking the user to confirm.';
		$this->modelTurns = [
			$this->modelCalls([['name' => 'example_archive_note', 'args' => self::ARGS]]),
			['output' => 'The note is archived.', 'tool_calls' => ''],
		];

		$result = $this->loop()->run('alice', 'Archive it', [], '', false, [], null, $instructions);

		$this->assertSame(['example_archive_note'], $this->calledTools(), 'called once, not repeated');
		$this->assertFalse($this->archived);
		$this->assertNotNull($result['pending']);
		$this->assertStringContainsString($instructions, (string)$this->tasks[0]->getInput()['system_prompt']);

		$this->tasks = [];
		$this->calls = [];
		$this->answers = [];
		$this->modelTurns = [['output' => 'The note is archived.', 'tool_calls' => '']];
		$this->loop()->confirm('alice', $this->pendingCall(), [], '', null, $instructions);

		$this->assertSame(['example_list_notes'], $this->offeredTools(), 'the closing round offers read tools only');
		$this->assertStringContainsString($instructions, (string)$this->tasks[0]->getInput()['system_prompt']);
	}

	public function testConfirmingAcceptsAFormWithoutFieldsWithoutContent(): void {
		$this->form = 'empty';
		$pending = $this->pendingCall(ConfirmationGate::digest(ConfirmationGateTest::MESSAGE, ConfirmationGateTest::EMPTY_FORM));

		$this->loop()->confirm('alice', $pending, []);

		$this->assertSame(ElicitAction::Accept, $this->answers[0]->action);
		$this->assertNull($this->answers[0]->content);
		$this->assertTrue($this->archived);
	}

	public function testAChangedQuestionIsCancelledAndAskedAgain(): void {
		$this->message = ConfirmationGateTest::CHANGED_MESSAGE;

		$result = $this->loop()->confirm('alice', $this->pendingCall(), []);

		$this->assertSame(ElicitAction::Cancel, $this->answers[0]->action);
		$this->assertFalse($this->archived);
		$this->assertSame([], $this->tasks, 'no model call');
		$this->assertSame(ConfirmationGateTest::CHANGED_MESSAGE, $result['pending']['message'] ?? null);
		$this->assertNotSame(ConfirmationGateTest::digestOf(), $result['pending']['digest'] ?? null);
		$this->assertStringContainsString(ConfirmationGateTest::CHANGED_MESSAGE, $result['output']);
	}

	public function testConfirmingAToolThatIsNoLongerConfirmableChangesNothing(): void {
		$pending = $this->pendingCall();
		$pending['tool'] = 'example_copy_note';

		$result = $this->loop()->confirm('alice', $pending, []);

		$this->assertSame([], $this->calls);
		$this->assertSame(AgentLoop::UNAVAILABLE, $result['output']);
	}

	public function testTheAssistantIsOfferedReadConfirmableAndOwnRecordsToolsOnly(): void {
		$this->modelTurns = [
			$this->modelCalls([['name' => 'example_start_batch', 'args' => self::ARGS]]),
			['output' => 'Started.', 'tool_calls' => ''],
		];

		$this->loop()->run('alice', 'Start a batch', []);

		$this->assertSame(['example_list_notes', 'example_start_batch', 'example_archive_note'], $this->offeredTools());
		$this->assertSame(['example_start_batch'], $this->calledTools(), 'own-records tools run');
		$this->assertSame([], $this->answers, 'without a question');
		$this->assertTrue($this->gateOffered, 'the Assistant connection can be asked');
	}

	public function testACopyToolIsRefusedWhenTheModelNamesItAnyway(): void {
		$this->modelTurns = [
			$this->modelCalls([['name' => 'example_copy_note', 'args' => self::ARGS]]),
			['output' => 'ok', 'tool_calls' => ''],
		];

		$this->loop()->run('alice', 'Copy it', []);

		$this->assertSame([], $this->calls);
		$this->assertStringContainsString('example_copy_note is not available', (string)$this->tasks[1]->getInput()['input']);
	}

	public function testTheSystemPromptOfATurnOfferingAWriteKeepsOnlyTheToolArgumentDateRule(): void {
		$this->modelTurns = [['output' => 'ok', 'tool_calls' => '']];

		$this->loop()->run('alice', 'When is it due?', []);

		$this->assertContains('example_archive_note', $this->offeredTools(), 'the catalogue offers a write');
		$systemPrompt = (string)$this->tasks[0]->getInput()['system_prompt'];
		$this->assertStringContainsString('Most tools are read-only', $systemPrompt, 'the variant with writes');
		AgentLoopTest::assertToolArgumentDateRule($systemPrompt);
	}

	public function testTheViewerChatIsOfferedReadToolsOnlyAndCannotBeAsked(): void {
		$this->modelTurns = [
			$this->modelCalls([['name' => 'example_archive_note', 'args' => self::ARGS]]),
			['output' => 'ok', 'tool_calls' => ''],
		];

		$result = $this->loop()->run('alice', 'Archive it', [], '', true);

		$this->assertSame(['example_list_notes'], $this->offeredTools());
		$this->assertFalse($this->gateOffered, 'no elicitation on the viewer chat');
		$this->assertSame([], $this->calls, 'invoke() refuses the write');
		$this->assertNull($result['pending']);
	}

	/**
	 * @return iterable<string, array{string, string}>
	 */
	public static function uncollectable(): iterable {
		yield 'a form with a string field' => ['string', 'example_archive_note'];
		yield 'a URL-mode request' => ['url', 'example_archive_note'];
		yield 'a question from a read tool' => ['form', 'example_list_notes'];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('uncollectable')]
	public function testInputTheAssistantCannotCollectIsDeclined(string $form, string $tool): void {
		$this->form = $form;
		$this->listAsks = true;
		$this->modelTurns = [$this->modelCalls([['name' => $tool, 'args' => self::ARGS]])];

		$result = $this->loop()->run('alice', 'Do it', []);

		$this->assertSame(ElicitAction::Decline, $this->answers[0]->action);
		$this->assertSame(ConfirmationGate::CANNOT_COLLECT, $result['output']);
		$this->assertNull($result['pending'], 'no pending call stored');
		$this->assertFalse($this->archived);
	}

	/**
	 * @return array{tool: string, title: string, arguments: array<string, mixed>, message: string, digest: string, destructive: bool}
	 */
	private function pendingCall(?string $digest = null): array {
		return [
			'tool' => 'example_archive_note',
			'title' => 'Archive note',
			'arguments' => self::ARGS,
			'message' => ConfirmationGateTest::MESSAGE,
			'digest' => $digest ?? ConfirmationGateTest::digestOf(),
			'destructive' => true,
		];
	}
}
