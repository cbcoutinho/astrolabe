<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\TaskProcessing;

use OCA\Astrolabe\AppInfo\Application;
use OCA\Astrolabe\Db\AgentConversation;
use OCA\Astrolabe\Db\AgentConversationMapper;
use OCA\Astrolabe\Db\AgentPendingCall;
use OCA\Astrolabe\Db\AgentPendingCallMapper;
use OCA\Astrolabe\Service\Assistant\AgentException;
use OCA\Astrolabe\Service\Assistant\AgentLoop;
use OCA\Astrolabe\Service\Assistant\AssistantCapabilities;
use OCA\Astrolabe\Service\Assistant\AttachmentResolver;
use OCA\Astrolabe\TaskProcessing\AbstractContextAgentProvider;
use OCA\Astrolabe\TaskProcessing\ContextAgentProvider;
use OCA\Astrolabe\TaskProcessing\MultimodalContextAgentProvider;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\TaskProcessing\Exception\ProcessingException;
use OCP\TaskProcessing\Exception\UserFacingProcessingException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The agent chat with file attachments (`core:contextagent:multimodal-interaction`).
 *
 * The conversation store is a mock that keeps state on one entity, so a test
 * can run two turns of the same chat. Which ids are readable is the
 * `$readable` set; the resolver itself has its own tests at the bottom.
 */
final class MultimodalContextAgentProviderTest extends TestCase {
	private AgentLoop&MockObject $agentLoop;
	private AgentConversationMapper&MockObject $conversations;
	private AgentPendingCallMapper&MockObject $pendingCalls;
	private AssistantCapabilities&MockObject $capabilities;
	private AgentConversation $conversation;
	/** @var list<int> */
	private array $readable = [];
	private bool $multimodalChat = true;
	/** @var list<list<int>> attachments of each run() call */
	private array $sent = [];

	protected function setUp(): void {
		parent::setUp();
		$this->agentLoop = $this->createMock(AgentLoop::class);
		$this->pendingCalls = $this->createMock(AgentPendingCallMapper::class);
		$this->capabilities = $this->createMock(AssistantCapabilities::class);
		$this->capabilities->method('isMultimodalChatAvailable')->willReturnCallback(fn (): bool => $this->multimodalChat);

		$this->conversation = new AgentConversation();
		$this->conversation->setId(1);
		$this->conversation->setToken('tok-1');
		$this->conversation->setUserId('alice');
		$this->conversation->setDecodedHistory([]);

		$this->conversations = $this->createMock(AgentConversationMapper::class);
		$this->conversations->method('findForUser')->willReturnCallback(
			fn (string $token, string $userId): ?AgentConversation => $token === 'tok-1' && $userId === 'alice' ? $this->conversation : null,
		);
		$this->conversations->method('start')->willReturnCallback(fn (): AgentConversation => $this->conversation);
		$this->conversations->method('appendTurns')->willReturnCallback(
			static function (AgentConversation $conversation, array $turns, int $keep): bool {
				$conversation->appendTurns($turns, $keep);
				return true;
			},
		);
		$this->conversations->method('rememberFiles')->willReturnCallback(
			static function (AgentConversation $conversation, array $ids): bool {
				$conversation->setDecodedFileIds($ids);
				return true;
			},
		);
	}

	private function resolver(): AttachmentResolver&MockObject {
		$resolver = $this->createMock(AttachmentResolver::class);
		$resolver->method('resolve')->willReturnCallback(
			fn (string $userId, array $ids): array => [
				'readable' => array_values(array_filter($ids, fn (int $id): bool => in_array($id, $this->readable, true))),
				'refused' => array_values(array_filter($ids, fn (int $id): bool => !in_array($id, $this->readable, true))),
			],
		);
		return $resolver;
	}

	/**
	 * @param class-string<AbstractContextAgentProvider> $class
	 */
	private function provider(string $class = MultimodalContextAgentProvider::class): AbstractContextAgentProvider {
		return new $class(
			$this->agentLoop,
			$this->conversations,
			$this->createMock(LoggerInterface::class),
			$this->pendingCalls,
			$this->resolver(),
			$this->capabilities,
		);
	}

	private function loopAnswers(string $output = 'One red square.'): void {
		$this->agentLoop->method('run')->willReturnCallback(
			function (string $userId, string $prompt, array $history, string $memories = '', bool $fromViewer = false, array $attachments = []) use ($output): array {
				$this->sent[] = $attachments;
				return [
					'output' => $output,
					'sources' => [],
					'turns' => [['role' => 'human', 'content' => $prompt], ['role' => 'assistant', 'content' => $output]],
					'pending' => null,
				];
			},
		);
	}

	/**
	 * @param list<int> $files
	 * @return array<string, mixed>
	 */
	private function turn(string $text, array $files = [], int $confirmation = 0, string $token = 'tok-1'): array {
		return $this->provider()->process('alice', [
			'input' => $text,
			'input_attachments' => $files,
			'confirmation' => $confirmation,
			'conversation_token' => $token,
			'memories' => [],
		], static function (): void {
		});
	}

	// AC-1, AC-2

	public function testDeclaresUserInstructionsAsATextInputNextToMemories(): void {
		$shape = $this->provider()->getOptionalInputShape();

		$this->assertSame(['memories', 'user_instructions'], array_keys($shape));
		$this->assertSame(\OCP\TaskProcessing\EShapeType::Text, $shape['user_instructions']->getShapeType());
	}

	public function testServesTheMultimodalTaskType(): void {
		$this->assertSame('core:contextagent:multimodal-interaction', $this->provider()->getTaskTypeId());
		$this->assertNotSame($this->provider()->getId(), $this->provider(ContextAgentProvider::class)->getId());
	}

	/**
	 * @return iterable<string, array{bool, bool, bool, list<class-string>}>
	 */
	public static function registrations(): iterable {
		$both = [ContextAgentProvider::class, MultimodalContextAgentProvider::class];
		yield 'all three' => [true, true, true, $both];
		yield 'toggle off' => [false, true, true, []];
		yield 'no multimodal agent class' => [true, false, true, [ContextAgentProvider::class]];
		yield 'no multimodal chat known' => [true, true, false, [ContextAgentProvider::class]];
		yield 'only the toggle' => [true, false, false, [ContextAgentProvider::class]];
	}

	/**
	 * @param list<class-string> $expected
	 */
	#[DataProvider('registrations')]
	public function testRegistersTheMultimodalProviderOnlyWhenAllThreeHold(bool $enabled, bool $classExists, bool $known, array $expected): void {
		$this->assertSame($expected, Application::agentProviders($enabled, $classExists, $known));
	}

	// AC-4

	public function testAFileTheUserCannotReadIsRefusedWithoutAModelCall(): void {
		$this->readable = [];
		$this->agentLoop->expects($this->never())->method('run');

		$out = $this->turn('What is in this sketch?', [501]);

		$this->assertSame(AbstractContextAgentProvider::FILE_REFUSED, $out['output']);
		$this->assertStringNotContainsString('/', $out['output'], 'names no path');
		$this->assertSame([], $out['output_attachments']);
		$this->assertSame([], $this->conversation->getDecodedFileIds());
	}

	public function testTheResolverAcceptsOnlyReadableFilesInTheUsersFolder(): void {
		$readable = $this->createMock(File::class);
		$readable->method('isReadable')->willReturn(true);
		$unreadable = $this->createMock(File::class);
		$unreadable->method('isReadable')->willReturn(false);
		$folder = $this->createMock(Folder::class);
		$folder->method('getFirstNodeById')->willReturnMap([
			[1, $readable],
			[2, $unreadable],
			[3, $this->createMock(Folder::class)],
			[4, null],
		]);
		$root = $this->createMock(IRootFolder::class);
		$root->expects($this->once())->method('getUserFolder')->with('alice')->willReturn($folder);

		$result = (new AttachmentResolver($root, $this->createMock(LoggerInterface::class)))->resolve('alice', [1, 2, 3, 4]);

		$this->assertSame(['readable' => [1], 'refused' => [2, 3, 4]], $result);
	}

	// AC-3 (provider side), AC-5

	public function testAFileFromAnEarlierTurnIsSentAgainOnTheNextTurn(): void {
		$this->readable = [501];
		$this->loopAnswers();

		$this->turn('Describe this sketch.', [501]);
		$out = $this->turn('What colour was the square?');

		$this->assertSame([[501], [501]], $this->sent);
		$this->assertSame('One red square.', $out['output']);
		$this->assertSame([501], $this->conversation->getDecodedFileIds());
	}

	public function testARememberedFileThatBecameUnreadableIsDroppedAndTheTurnAnswers(): void {
		$this->conversation->setDecodedFileIds([501, 502]);
		$this->readable = [502];
		$this->loopAnswers('Still here.');

		$out = $this->turn('And the survey?');

		$this->assertSame([[502]], $this->sent);
		$this->assertStringStartsWith(AbstractContextAgentProvider::EARLIER_FILE_GONE, $out['output']);
		$this->assertStringContainsString('Still here.', $out['output']);
		$this->assertSame([502], $this->conversation->getDecodedFileIds());
	}

	public function testTheRememberedListKeepsTheTenNewestFiles(): void {
		$this->conversation->setDecodedFileIds(range(1, 10));
		$this->readable = range(1, 12);
		$this->loopAnswers();

		$this->turn('Two more.', [11, 12]);

		$this->assertSame(range(3, 12), $this->conversation->getDecodedFileIds());
		$this->assertSame([range(3, 12)], $this->sent);
	}

	public function testNormalisingFileIdsDropsTheOldestAndRepeats(): void {
		$this->assertSame([2, 3, 1], AgentConversation::normaliseFileIds([1, 2, 3, 1, 'x', -4, 0]));
		$this->assertSame(range(6, 15), AgentConversation::normaliseFileIds(range(1, 15)));
		$this->assertCount(AgentConversation::MAX_FILES, AgentConversation::normaliseFileIds(range(1, 50)));
	}

	// AC-6

	public function testAUserFacingModelErrorBecomesAUserFacingProcessingException(): void {
		$this->readable = [503];
		$this->agentLoop->method('run')->willThrowException(new AgentException('Invalid input file type', null, true));

		try {
			$this->turn('Read my notes.', [503]);
			$this->fail('expected the turn to fail');
		} catch (UserFacingProcessingException $e) {
			$this->assertSame('Invalid input file type', $e->getUserFacingMessage());
		}
	}

	public function testAnyOtherFailureKeepsTheGenericProcessingException(): void {
		$this->agentLoop->method('run')->willThrowException(new AgentException('The assistant model could not answer.'));

		try {
			$this->turn('Hello');
			$this->fail('expected the turn to fail');
		} catch (ProcessingException $e) {
			$this->assertNotInstanceOf(UserFacingProcessingException::class, $e);
			$this->assertSame('The assistant model could not answer.', $e->getMessage());
		}
	}

	public function testAFileTheModelRefusedIsNotSentAgain(): void {
		$this->readable = [501, 503];
		$this->conversation->setDecodedFileIds([501]);
		$this->agentLoop->method('run')->willThrowException(new AgentException('Invalid input file type', null, true));

		try {
			$this->turn('Read my notes.', [503]);
			$this->fail('expected the turn to fail');
		} catch (UserFacingProcessingException) {
			$this->assertSame([501], $this->conversation->getDecodedFileIds());
		}
	}

	// AC-7

	public function testFilesWithoutTextAreANormalTurn(): void {
		$this->readable = [501];
		$this->loopAnswers();

		$out = $this->turn('', [501]);

		$this->assertSame('One red square.', $out['output']);
		$this->assertSame([[501]], $this->sent);
		$this->assertSame([], $out['output_attachments']);
	}

	public function testConfirmIgnoresAttachmentsAndRepeatsTheStoredCall(): void {
		$pending = new AgentPendingCall();
		$pending->setTool('archive');
		$pending->setTitle('Archive');
		$pending->setArguments('{"id":1}');
		$pending->setMessage('Archive it?');
		$pending->setDigest(str_repeat('a', 64));
		$this->pendingCalls->method('consume')->willReturn($pending);
		$this->agentLoop->expects($this->never())->method('run');
		$this->agentLoop->expects($this->once())->method('confirm')->willReturn([
			'output' => 'Archived.', 'sources' => [], 'turns' => [], 'pending' => null,
		]);

		$out = $this->turn('', [999], 1);

		$this->assertSame('Archived.', $out['output']);
		$this->assertSame([], $out['output_attachments']);
		$this->assertSame([], $this->conversation->getDecodedFileIds(), 'confirm does not remember files');
	}

	public function testExpiredAndCancelRepliesCarryAnEmptyOutputAttachmentList(): void {
		$this->pendingCalls->method('consume')->willReturn(null);
		$this->pendingCalls->method('discard')->willReturn(true);

		$expired = $this->turn('', [], 1);
		$cancelled = $this->turn('', [999], 0);

		$this->assertSame(AgentLoop::EXPIRED, $expired['output']);
		$this->assertSame([], $expired['output_attachments']);
		$this->assertSame(AgentLoop::NOTHING_CHANGED, $cancelled['output']);
		$this->assertSame([], $cancelled['output_attachments']);
	}

	// AC-8

	/**
	 * @return iterable<string, array{class-string<AbstractContextAgentProvider>}>
	 */
	public static function providers(): iterable {
		yield 'text' => [ContextAgentProvider::class];
		yield 'multimodal' => [MultimodalContextAgentProvider::class];
	}

	#[DataProvider('providers')]
	public function testATextTurnWithAToolCallIsTheSameOnBothProviders(string $class): void {
		$turns = [
			['role' => 'human', 'content' => 'How many pear trees?'],
			['role' => 'assistant', 'content' => '412. Sources: survey'],
		];
		$this->agentLoop->expects($this->once())->method('run')
			->with('alice', 'How many pear trees?', [], '', false, [])
			->willReturn(['output' => '412. Sources: survey', 'sources' => ['survey'], 'turns' => $turns, 'pending' => null]);

		$out = $this->provider($class)->process('alice', [
			'input' => 'How many pear trees?',
			'conversation_token' => 'tok-1',
		], static function (): void {
		});
		unset($out['output_attachments']);

		$this->assertSame([
			'output' => '412. Sources: survey',
			'conversation_token' => 'tok-1',
			'actions' => '',
			// No step was reported, so no tool ran: the loop's document titles
			// are not the final sources.
			'sources' => [],
		], $out);
		$this->assertSame($turns, $this->conversation->getDecodedHistory());
	}

	// AC-9

	public function testWithoutAMultimodalModelATextTurnStillAnswers(): void {
		$this->multimodalChat = false;
		$this->conversation->setDecodedFileIds([501]);
		$this->readable = [501];
		$this->loopAnswers('Text only.');

		$out = $this->turn('Hello again');

		$this->assertSame('Text only.', $out['output']);
		$this->assertSame([[]], $this->sent, 'no files reach chatwithtools');
	}

	/**
	 * With the model gone and one remembered file gone too, the readable files
	 * stay remembered for when the model is back: only the gone one is dropped.
	 */
	public function testWithoutAMultimodalModelTheReadableRememberedFilesAreKept(): void {
		$this->multimodalChat = false;
		$this->conversation->setDecodedFileIds([501, 502]);
		$this->readable = [502];
		$this->loopAnswers('Text only.');

		$this->turn('Hello again');

		$this->assertSame([[]], $this->sent, 'no files reach chatwithtools');
		$this->assertSame([502], $this->conversation->getDecodedFileIds());
	}

	public function testWithoutAMultimodalModelATurnWithFilesGetsAClearMessage(): void {
		$this->multimodalChat = false;
		$this->readable = [501];
		$this->agentLoop->expects($this->never())->method('run');

		$out = $this->turn('Describe this.', [501]);

		$this->assertSame(AbstractContextAgentProvider::FILES_UNAVAILABLE, $out['output']);
		$this->assertStringContainsString('cannot be read right now', $out['output']);
		$this->assertSame([], $out['output_attachments']);
	}
}
