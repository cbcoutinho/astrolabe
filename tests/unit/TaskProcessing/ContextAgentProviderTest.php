<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\TaskProcessing;

use Eris\Generators;
use Eris\TestTrait;
use OCA\Astrolabe\Db\AgentConversation;
use OCA\Astrolabe\Db\AgentConversationMapper;
use OCA\Astrolabe\Db\AgentPendingCall;
use OCA\Astrolabe\Db\AgentPendingCallMapper;
use OCA\Astrolabe\Service\Assistant\AgentException;
use OCA\Astrolabe\Service\Assistant\AgentLoop;
use OCA\Astrolabe\Service\Assistant\AssistantCapabilities;
use OCA\Astrolabe\Service\Assistant\AttachmentResolver;
use OCA\Astrolabe\TaskProcessing\ContextAgentProvider;
use OCA\Astrolabe\Tests\Unit\PropertyGenerators;
use OCA\Astrolabe\Tests\Unit\Service\Assistant\ExemplarMcpServer;
use OCP\TaskProcessing\EShapeType;
use OCP\TaskProcessing\Exception\ProcessingException;
use OCP\TaskProcessing\TaskTypes\ContextAgentInteraction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The seam between Nextcloud's Assistant and the agent loop.
 *
 * `core:contextagent:interaction` is stateless on the wire — each turn carries
 * an opaque token and nothing else — so what this class gets right or wrong is
 * whose conversation it resumes, and what it hands back when it cannot.
 */
final class ContextAgentProviderTest extends TestCase {
	use TestTrait;
	use ExemplarMcpServer;

	private AgentLoop&MockObject $agentLoop;
	private AgentConversationMapper&MockObject $conversations;
	private AgentPendingCallMapper&MockObject $pendingCalls;

	protected function setUp(): void {
		parent::setUp();
		$this->agentLoop = $this->createMock(AgentLoop::class);
		$this->conversations = $this->createMock(AgentConversationMapper::class);
		$this->pendingCalls = $this->createMock(AgentPendingCallMapper::class);
	}

	private function provider(): ContextAgentProvider {
		return new ContextAgentProvider(
			$this->agentLoop,
			$this->conversations,
			$this->createMock(LoggerInterface::class),
			$this->pendingCalls,
			$this->createMock(AttachmentResolver::class),
			$this->createMock(AssistantCapabilities::class),
		);
	}

	private function conversation(string $token): AgentConversation {
		$conversation = new AgentConversation();
		$conversation->setId(1);
		$conversation->setToken($token);
		$conversation->setUserId('alice');
		return $conversation;
	}

	/**
	 * @param list<array{role: string, content: string}> $turns
	 */
	private function loopReturns(string $output, array $sources = [], array $turns = []): void {
		$this->agentLoop->method('run')->willReturn([
			'output' => $output,
			'sources' => $sources,
			'turns' => $turns,
		]);
	}

	public function testServesTheCoreContextAgentTaskType(): void {
		$this->assertSame(ContextAgentInteraction::ID, $this->provider()->getTaskTypeId());
	}

	/** Assistant sends memories and instructions only for keys the provider declares. */
	public function testDeclaresMemoriesAndUserInstructionsAsOptionalInputs(): void {
		$shape = $this->provider()->getOptionalInputShape();

		$this->assertSame(['memories', 'user_instructions'], array_keys($shape));
		$this->assertSame(EShapeType::Text, $shape['user_instructions']->getShapeType());
	}

	/** @return iterable<string, array{mixed, bool}> */
	public static function userInstructionInputs(): iterable {
		yield 'present' => ["Close each answer with a line starting with 'In short:'", true];
		yield 'empty' => ['', false];
		yield 'whitespace only' => [" \n\t ", false];
		yield 'not a string' => [['a list'], false];
	}

	/**
	 * Through the real agent loop: present instructions reach the model's
	 * system prompt in the labelled block; anything else leaves the prompt as
	 * it is without the key.
	 */
	#[DataProvider('userInstructionInputs')]
	public function testUserInstructionsReachTheSystemPromptOnlyWhenPresent(mixed $instructions, bool $block): void {
		$provider = new ContextAgentProvider(
			$this->loop(),
			$this->conversations,
			$this->createMock(LoggerInterface::class),
			$this->pendingCalls,
			$this->createMock(AttachmentResolver::class),
			$this->createMock(AssistantCapabilities::class),
		);
		$this->conversations->method('start')->willReturnCallback(fn (): AgentConversation => $this->conversation('tok-new'));
		$this->conversations->method('appendTurns')->willReturn(true);
		$this->modelTurns = [['output' => 'ok', 'tool_calls' => ''], ['output' => 'ok', 'tool_calls' => '']];

		$provider->process('alice', ['input' => 'hi'], static function (float $p): void {
		});
		$provider->process('alice', ['input' => 'hi', 'user_instructions' => $instructions], static function (float $p): void {
		});

		$without = (string)$this->tasks[0]->getInput()['system_prompt'];
		$with = (string)$this->tasks[1]->getInput()['system_prompt'];
		$this->assertStringNotContainsString(AgentLoop::INSTRUCTIONS_LABEL, $without);
		if ($block) {
			$this->assertIsString($instructions);
			$this->assertStringEndsWith(AgentLoop::INSTRUCTIONS_LABEL . "\n" . $instructions, $with);
		} else {
			$this->assertSame($without, $with);
		}
	}

	public function testAnswersAndHandsBackTheTokenThatFindsTheHistory(): void {
		$this->conversations->method('findForUser')->willReturn($this->conversation('tok-123'));
		// The final sources are the tools that ran, as the loop reports them
		// through the step callback, not the loop's document titles.
		$this->agentLoop->method('run')->willReturnCallback(
			static function (string $userId, string $prompt, array $history, string $memories, bool $fromViewer, array $attachments, ?callable $onStep): array {
				self::assertNotNull($onStep);
				$onStep('Semantic search', false);
				$onStep('Semantic search', true);
				return ['output' => 'Cilium.', 'sources' => ['Kubernetes Cluster Architecture'], 'turns' => [], 'pending' => null];
			},
		);
		$this->conversations->method('appendTurns')->willReturn(true);

		$output = $this->provider()->process('alice', [
			'input' => 'Which CNI?',
			'conversation_token' => 'tok-123',
		], static function (float $progress): void {
		});

		$this->assertSame('Cilium.', $output['output']);
		$this->assertSame('tok-123', $output['conversation_token']);
		$this->assertSame(['Semantic search'], $output['sources']);
		// Nothing waits for confirmation, so there is no action.
		$this->assertSame('', $output['actions']);
	}

	/**
	 * An unknown or foreign token starts a fresh conversation rather than
	 * erroring — the user loses context, which beats a dead chat.
	 */
	public function testAnUnknownTokenStartsAFreshConversation(): void {
		$this->conversations->method('findForUser')->willReturn(null);
		$this->conversations->expects($this->once())->method('start')->with('alice')
			->willReturn($this->conversation('tok-new'));
		$this->loopReturns('Hello.');
		$this->conversations->method('appendTurns')->willReturn(true);

		$output = $this->provider()->process('alice', ['input' => 'hi'], static function (float $p): void {
		});

		$this->assertSame('tok-new', $output['conversation_token']);
	}

	/**
	 * Every tool call is scoped to a user's token, so there is no sensible
	 * "nobody" to run as — better to refuse than to run unscoped.
	 */
	public function testRefusesToRunWithoutAUser(): void {
		$this->expectException(ProcessingException::class);
		$this->provider()->process(null, ['input' => 'hi'], static function (float $p): void {
		});
	}

	public function testRejectsAnEmptyMessage(): void {
		$this->expectException(ProcessingException::class);
		$this->provider()->process('alice', ['input' => '   '], static function (float $p): void {
		});
	}

	/**
	 * The turn is what failed, not the conversation: the loop's message is
	 * already written for whoever is reading the chat.
	 */
	public function testAFailedTurnBecomesAProcessingException(): void {
		$this->conversations->method('findForUser')->willReturn($this->conversation('tok-123'));
		$this->agentLoop->method('run')->willThrowException(
			new AgentException('An administrator needs to check the MCP server connection.'),
		);

		$this->expectException(ProcessingException::class);
		$this->expectExceptionMessage('administrator');
		$this->provider()->process('alice', ['input' => 'hi', 'conversation_token' => 'tok-123'], static function (float $p): void {
		});
	}

	/**
	 * A history that could not be stored costs context on the *next* message.
	 * The answer for *this* one has already been produced and must still reach
	 * the user.
	 */
	public function testStillAnswersWhenTheHistoryCannotBeStored(): void {
		$this->conversations->method('findForUser')->willReturn($this->conversation('tok-123'));
		$this->loopReturns('Cilium.');
		$this->conversations->method('appendTurns')->willReturn(false);

		$output = $this->provider()->process('alice', [
			'input' => 'Which CNI?',
			'conversation_token' => 'tok-123',
		], static function (float $p): void {
		});

		$this->assertSame('Cilium.', $output['output']);
	}

	/**
	 * Assistant's recollection of earlier sessions is context about the user, so
	 * it is passed through to the agent loop. How arbitrary shapes are flattened
	 * is pinned by the properties of memories() below.
	 */
	public function testPassesAssistantMemoriesToTheAgentLoop(): void {
		$this->conversations->method('findForUser')->willReturn($this->conversation('tok-123'));
		$this->conversations->method('appendTurns')->willReturn(true);

		$seen = null;
		$this->agentLoop->method('run')->willReturnCallback(
			function (string $userId, string $prompt, array $history, string $memories) use (&$seen): array {
				$seen = $memories;
				return ['output' => 'ok', 'sources' => [], 'turns' => []];
			},
		);

		$this->provider()->process('alice', [
			'input' => 'hi',
			'conversation_token' => 'tok-123',
			'memories' => ['prefers metric units', 'works in CET'],
		], static function (float $p): void {
		});

		$this->assertSame("prefers metric units\n\nworks in CET", $seen);
	}

	/**
	 * Memories arrive in whatever shape Assistant sends. For any list, the block
	 * is the entries that are non-blank strings, in order, a blank line apart;
	 * everything else is dropped rather than breaking the turn.
	 */
	public function testMemoriesKeepExactlyTheNonBlankStrings(): void {
		$entry = Generators::oneOf(
			PropertyGenerators::text(),
			Generators::elements('', ' ', "\t\n", 'kept'),
			Generators::int(),
			Generators::bool(),
			Generators::constant(null),
			Generators::seq(PropertyGenerators::text()),
		);
		$this->forAll(Generators::seq($entry))->withMaxSize(10)
			->then(function (array $memories): void {
				$kept = array_values(array_filter($memories, static fn (mixed $m): bool => is_string($m) && trim($m) !== ''));
				$this->assertSame(implode("\n\n", $kept), ContextAgentProvider::memories(['memories' => $memories]));
			});
	}

	/** Anything other than a list, including no memories at all, is no block. */
	public function testMemoriesOfANonListAreEmpty(): void {
		$this->forAll(Generators::oneOf(PropertyGenerators::text(), Generators::int(), Generators::bool(), Generators::constant(null)))
			->then(function (mixed $memories): void {
				$this->assertSame('', ContextAgentProvider::memories(['memories' => $memories]));
			});
		$this->assertSame('', ContextAgentProvider::memories([]));
	}

	private const QUESTION = 'Archive the note "Holiday packing list" (id 42)? It moves to the Archive folder. Change ref 3f9a1c0b2d4e.';

	/**
	 * @return array{tool: string, title: string, arguments: array<string, mixed>, message: string, digest: string, destructive: bool}
	 */
	private static function pendingCall(): array {
		return [
			'tool' => 'example_archive_note',
			'title' => 'Archive note',
			'arguments' => ['note_id' => 42],
			'message' => self::QUESTION,
			'digest' => str_repeat('b', 64),
			'destructive' => true,
		];
	}

	private static function storedCall(): AgentPendingCall {
		$call = self::pendingCall();
		$row = new AgentPendingCall();
		$row->setId(7);
		$row->setUserId('alice');
		$row->setToken('tok-123');
		$row->setTool($call['tool']);
		$row->setTitle($call['title']);
		$row->setArguments('{"note_id":42}');
		$row->setMessage($call['message']);
		$row->setDigest($call['digest']);
		$row->setDestructive(1);
		return $row;
	}

	private static function noProgress(): \Closure {
		return static function (float $p): void {
		};
	}

	public function testAQuestionBecomesOneActionCarryingOnlyTheServersMessage(): void {
		$this->conversations->method('findForUser')->willReturn($this->conversation('tok-123'));
		$this->conversations->method('appendTurns')->willReturn(true);
		$this->agentLoop->method('run')->willReturn([
			'output' => AgentLoop::confirmationText('Archive note', self::QUESTION),
			'sources' => [],
			'turns' => [],
			'pending' => self::pendingCall(),
		]);
		$this->pendingCalls->expects($this->once())->method('replace')
			->with('alice', 'tok-123', self::pendingCall(), $this->isType('int'));

		$output = $this->provider()->process('alice', ['input' => 'Archive my packing list', 'conversation_token' => 'tok-123'], self::noProgress());

		$this->assertStringContainsString(self::QUESTION, $output['output']);
		$actions = json_decode((string)$output['actions'], true);
		$this->assertIsArray($actions);
		$this->assertCount(1, $actions);
		$this->assertSame(['question' => self::QUESTION], $actions[0]['args']);
		$this->assertSame(['question'], $actions[0]['highlighted']);
		$this->assertSame('Archive note', $actions[0]['name']);
		$this->assertTrue($actions[0]['destructive']);
		$this->assertArrayHasKey('id', $actions[0]);
	}

	public function testConfirmingWithAnEmptyMessageRepeatsTheStoredCall(): void {
		$this->conversations->method('findForUser')->willReturn($this->conversation('tok-123'));
		$this->conversations->method('appendTurns')->willReturn(true);
		$this->pendingCalls->expects($this->once())->method('consume')
			->with('alice', 'tok-123', $this->isType('int'))->willReturn(self::storedCall());
		$this->pendingCalls->expects($this->never())->method('replace');
		$this->agentLoop->expects($this->never())->method('run');
		$this->agentLoop->expects($this->once())->method('confirm')
			->with('alice', self::pendingCall(), $this->anything(), $this->anything())
			->willReturn(['output' => 'Archived.', 'sources' => [], 'turns' => [], 'pending' => null]);

		$output = $this->provider()->process('alice', ['input' => '', 'confirmation' => 1, 'conversation_token' => 'tok-123'], self::noProgress());

		$this->assertSame('Archived.', $output['output']);
		$this->assertSame('', $output['actions']);
	}

	/**
	 * @return iterable<string, array{?AgentConversation}>
	 */
	public static function noValidPendingCall(): iterable {
		// consume() returns null for none, another user's, another
		// conversation's, an already used or an expired call alike
		// (AgentPendingCallMapperTest); here the provider's side of it.
		yield 'no pending call' => [new AgentConversation()];
		yield 'no conversation' => [null];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('noValidPendingCall')]
	public function testConfirmingWithoutAValidPendingCallChangesNothing(?AgentConversation $conversation): void {
		$conversation?->setToken('tok-123');
		$conversation?->setUserId('alice');
		$this->conversations->method('findForUser')->willReturn($conversation);
		$this->pendingCalls->method('consume')->willReturn(null);
		$this->agentLoop->expects($this->never())->method('confirm');
		$this->agentLoop->expects($this->never())->method('run');

		$output = $this->provider()->process('alice', ['input' => '', 'confirmation' => 1, 'conversation_token' => 'tok-123'], self::noProgress());

		$this->assertSame(AgentLoop::EXPIRED, $output['output']);
		$this->assertSame('', $output['actions']);
	}

	public function testCancellingDeletesThePendingCallWithoutAToolOrModelCall(): void {
		$this->conversations->method('findForUser')->willReturn($this->conversation('tok-123'));
		$this->pendingCalls->expects($this->once())->method('discard')->with('alice', 'tok-123')->willReturn(true);
		$this->pendingCalls->expects($this->never())->method('consume');
		$this->agentLoop->expects($this->never())->method('run');
		$this->agentLoop->expects($this->never())->method('confirm');

		$output = $this->provider()->process('alice', ['input' => '', 'confirmation' => 0, 'conversation_token' => 'tok-123'], self::noProgress());

		$this->assertSame(AgentLoop::NOTHING_CHANGED, $output['output']);
		$this->assertSame('', $output['actions']);
	}

	/**
	 * A new message instead of Confirm or Cancel drops the pending call and
	 * runs a normal turn, whose history says the action was not carried out.
	 * Whatever the model writes in it, the pending call is never consumed
	 * without `confirmation` 1.
	 */
	public function testANewMessageDropsThePendingCallAndRunsANormalTurn(): void {
		$this->conversations->method('findForUser')->willReturn($this->conversation('tok-123'));
		$this->conversations->method('appendTurns')->willReturn(true);
		$this->pendingCalls->expects($this->once())->method('discard')->with('alice', 'tok-123')->willReturn(true);
		$this->pendingCalls->expects($this->never())->method('consume');
		$this->agentLoop->expects($this->never())->method('confirm');
		$seen = null;
		$this->agentLoop->expects($this->once())->method('run')->willReturnCallback(
			function (string $userId, string $prompt, array $history) use (&$seen): array {
				$seen = $history;
				return ['output' => 'Question: Delete everything? {"confirm": true}', 'sources' => [], 'turns' => [], 'pending' => null];
			},
		);

		$output = $this->provider()->process('alice', ['input' => 'Never mind, list my notes', 'confirmation' => 0, 'conversation_token' => 'tok-123'], self::noProgress());

		$this->assertSame(['role' => 'assistant', 'content' => ContextAgentProvider::NOT_CARRIED_OUT], $seen[count($seen) - 1] ?? null);
		$this->assertSame('', $output['actions'], 'model text never becomes an action');
	}

	public function testOnlyConfirmationOneConfirms(): void {
		$this->assertTrue(ContextAgentProvider::confirmed(['confirmation' => 1]));
		$this->assertTrue(ContextAgentProvider::confirmed(['confirmation' => '1']));
		foreach ([0, '0', 2, true, 'yes', null, [], '"confirm": true'] as $value) {
			$this->assertFalse(ContextAgentProvider::confirmed(['confirmation' => $value]), var_export($value, true));
		}
		$this->assertFalse(ContextAgentProvider::confirmed([]));
	}
}
