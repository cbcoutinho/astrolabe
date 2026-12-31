<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Service\Assistant;

use Mcp\Schema\Enum\ElicitAction;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\Tool;
use Mcp\Schema\ToolAnnotations;
use OCA\Astrolabe\Service\Assistant\AgentLoop;
use PHPUnit\Framework\TestCase;

/**
 * Built-in writes the server asks about (`nextcloud-mcp/confirmation`), for a
 * client that opted in with `nextcloud-mcp/confirm-writes`, against the fake
 * Exemplar server with an invented create-note tool.
 */
final class AgentLoopAskingWritesTest extends TestCase {
	use ExemplarMcpServer;

	private const NOTE = ['title' => 'Weekend hike plan', 'content' => 'Pack water and a map.'];

	/** @return list<string> */
	private function offeredTools(int $task = 0): array {
		$tools = json_decode((string)$this->tasks[$task]->getInput()['tools'], true);
		return array_map(static fn (array $t): string => $t['function']['name'], is_array($tools) ? $tools : []);
	}

	/** @return list<string> */
	private function calledTools(): array {
		return array_map(static fn (array $c): string => $c['name'], $this->calls);
	}

	/** @return array{tool: string, title: string, arguments: array<string, mixed>, message: string, digest: string, destructive: bool} */
	private function pendingCreate(): array {
		return [
			'tool' => 'example_create_note',
			'title' => 'Create note',
			'arguments' => self::NOTE,
			'message' => ConfirmationGateTest::MESSAGE,
			'digest' => ConfirmationGateTest::digestOf(),
			'destructive' => false,
		];
	}

	private function createCall(): array {
		return $this->modelCalls([['name' => 'example_create_note', 'args' => self::NOTE]]);
	}

	public function testAMarkedToolIsConfirmableAndAnUnmarkedWriteStaysAWrite(): void {
		$this->assertSame(AgentLoop::KIND_CONFIRMABLE, AgentLoop::classify(self::createNoteTool()));
		$this->assertSame(AgentLoop::KIND_WRITE, AgentLoop::classify(self::createNoteTool(false)));
		$copy = new Tool('example_copy_note', null, ['type' => 'object'], null, new ToolAnnotations(readOnlyHint: false), null, [AgentLoop::EFFECT_META => 'copy']);
		$this->assertSame(AgentLoop::KIND_WRITE, AgentLoop::classify($copy));
		$other = new Tool('example_create_note', null, ['type' => 'object'], null, new ToolAnnotations(readOnlyHint: false), null, [AgentLoop::CONFIRMATION_META => 'something-else']);
		$this->assertSame(AgentLoop::KIND_WRITE, AgentLoop::classify($other), 'only the "elicitation" value counts');
	}

	public function testAMarkedToolIsOfferedOnAnAssistantTurn(): void {
		$this->extraTools = [self::createNoteTool()];

		$this->loop()->run('alice', 'Make a note', []);

		$this->assertContains('example_create_note', $this->offeredTools());
	}

	public function testAMarkedToolIsNotOfferedInTheViewerChat(): void {
		$this->extraTools = [self::createNoteTool()];
		$this->modelTurns = [$this->createCall()];

		$this->loop()->run('alice', 'Make a note', [], '', true);

		$this->assertFalse($this->gateOffered, 'the viewer chat connects without a gate');
		$this->assertNotContains('example_create_note', $this->offeredTools());
		$this->assertSame([], $this->calledTools(), 'the named tool is refused without a call');
		$this->assertSame([], $this->created);
	}

	public function testWithoutAWriteScopeNoWriteToolIsOffered(): void {
		// The server filters the listing by scope: without notes.write it omits the tool.
		$this->extraTools = [];

		$this->loop()->run('alice', 'Make a note', []);

		$this->assertNotContains('example_create_note', $this->offeredTools());
		$this->assertNotContains('example_copy_note', $this->offeredTools());
	}

	public function testAnUnmarkedWriteIsRefusedWhenTheModelNamesIt(): void {
		$this->extraTools = [self::createNoteTool(false)];
		$this->modelTurns = [$this->createCall()];

		$this->loop()->run('alice', 'Make a note', []);

		$this->assertNotContains('example_create_note', $this->offeredTools());
		$this->assertSame([], $this->calledTools());
		$this->assertSame([], $this->created);
	}

	public function testTheFirstTurnEndsWithTheServersQuestionAndWritesNothing(): void {
		$this->extraTools = [self::createNoteTool()];
		$this->modelTurns = [$this->createCall()];

		$result = $this->loop()->run('alice', 'Make a note', []);

		$this->assertSame(['example_create_note'], $this->calledTools());
		$this->assertSame(ElicitAction::Cancel, $this->answers[0]->action);
		$this->assertSame([], $this->created, 'nothing written');
		$this->assertStringContainsString('> ' . ConfirmationGateTest::MESSAGE, $result['output']);
		$this->assertSame('example_create_note', $result['pending']['tool'] ?? null);
		$this->assertSame(self::NOTE, $result['pending']['arguments'] ?? null);
		$this->assertSame(ConfirmationGateTest::digestOf(), $result['pending']['digest'] ?? null);
	}

	public function testANewMessageInsteadOfConfirmWritesNothing(): void {
		$this->extraTools = [self::createNoteTool()];
		$this->modelTurns = [$this->createCall(), ['output' => 'Never mind.', 'tool_calls' => '']];
		$this->loop()->run('alice', 'Make a note', []);
		$this->loop()->run('alice', 'Actually, never mind', []);

		$this->assertSame([], $this->created);
	}

	public function testConfirmWritesOnce(): void {
		$this->extraTools = [self::createNoteTool()];
		$this->modelTurns = [['output' => 'The note is created.', 'tool_calls' => '']];

		$result = $this->loop()->confirm('alice', $this->pendingCreate(), []);

		$this->assertSame([['name' => 'example_create_note', 'arguments' => self::NOTE]], $this->calls, 'once, with the stored arguments');
		$this->assertSame(ElicitAction::Accept, $this->answers[0]->action);
		$this->assertSame([self::NOTE], $this->created, 'written once');
		$this->assertNull($result['pending']);
		$this->assertStringNotContainsString('without asking', $result['output']);
	}

	public function testAListingWithoutTheMarkerOffersNoAskingTool(): void {
		// The opt-in was lost before tools/list: the server listed the tool unmarked.
		$this->extraTools = [self::createNoteTool(false)];
		$this->modelTurns = [$this->createCall()];

		$this->loop()->run('alice', 'Make a note', []);

		$this->assertNotContains('example_create_note', $this->offeredTools());
		$this->assertNotContains('example_create_note', $this->calledTools());
		$this->assertSame([], $this->created);
	}

	public function testAMarkedToolOnAnOlderProtocolIsNeitherOfferedNorCalled(): void {
		$this->extraTools = [self::createNoteTool()];
		$this->protocol = ProtocolVersion::V2025_11_25;
		$this->modelTurns = [$this->createCall()];

		$result = $this->loop()->run('alice', 'Make a note', []);

		$this->assertNotContains('example_create_note', $this->offeredTools());
		$this->assertNotContains('example_create_note', $this->calledTools(), 'invoke() sends no tools/call');
		$this->assertSame([], $this->created);
		$this->assertNull($result['pending']);
	}

	public function testConfirmingAfterTheMarkerIsLostIsUnavailableWithoutACall(): void {
		$this->extraTools = [self::createNoteTool(false)];

		$result = $this->loop()->confirm('alice', $this->pendingCreate(), []);

		$this->assertSame(AgentLoop::UNAVAILABLE, $result['output']);
		$this->assertSame([], $this->calls, 'no tools/call');
		$this->assertSame([], $this->created);
	}

	public function testConfirmingOnAnOlderProtocolIsUnavailableWithoutACall(): void {
		$this->extraTools = [self::createNoteTool()];
		$this->protocol = ProtocolVersion::V2025_11_25;

		$result = $this->loop()->confirm('alice', $this->pendingCreate(), []);

		$this->assertSame(AgentLoop::UNAVAILABLE, $result['output']);
		$this->assertSame([], $this->calls);
	}

	public function testAServerThatRunsAMarkedToolWithoutAskingIsReported(): void {
		$this->extraTools = [self::createNoteTool()];
		$this->createAsks = false;
		$this->modelTurns = [$this->createCall(), ['output' => 'Your note is ready.', 'tool_calls' => '']];

		$result = $this->loop()->run('alice', 'Make a note', []);

		$this->assertSame([self::NOTE], $this->created, 'the server wrote without asking');
		$this->assertStringContainsString(sprintf(AgentLoop::RAN_WITHOUT_ASKING, 'Create note'), $result['output']);
		$warnings = array_values(array_filter($this->logged, static fn (array $l): bool => $l['level'] === 'warning'));
		$this->assertCount(1, $warnings);
		$this->assertSame('example_create_note', $warnings[0]['context']['tool'] ?? null);
		$logged = (string)json_encode($warnings);
		foreach (self::NOTE as $value) {
			$this->assertStringNotContainsString($value, $logged, 'no arguments or content in the log');
		}
	}
}
