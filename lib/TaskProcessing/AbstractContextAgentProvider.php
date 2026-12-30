<?php

declare(strict_types=1);

namespace OCA\Astrolabe\TaskProcessing;

use OCA\Astrolabe\AppInfo\Application;
use OCA\Astrolabe\Db\AgentConversation;
use OCA\Astrolabe\Db\AgentConversationMapper;
use OCA\Astrolabe\Db\AgentPendingCallMapper;
use OCA\Astrolabe\Service\Assistant\AgentException;
use OCA\Astrolabe\Service\Assistant\AgentLoop;
use OCA\Astrolabe\Service\Assistant\AssistantCapabilities;
use OCA\Astrolabe\Service\Assistant\AttachmentResolver;
use OCP\TaskProcessing\EShapeType;
use OCP\TaskProcessing\Exception\ProcessingException;
use OCP\TaskProcessing\Exception\UserFacingProcessingException;
use OCP\TaskProcessing\ISynchronousProvider;
use OCP\TaskProcessing\ShapeDescriptor;
use OCP\TaskProcessing\ShapeEnumValue;
use Psr\Log\LoggerInterface;

/**
 * Backs the Assistant's "Chat with AI" with Astrolabe's own agent.
 *
 * `core:contextagent:interaction` is a **core** task type, and Assistant decides
 * it has an agent purely by asking whether that task type has a provider
 * (`ChatService::isContextAgentAvailable()`). Registering here is therefore
 * enough to take over the chat — no AppAPI, no ExApp, and no `context_chat`.
 *
 * If Nextcloud's own `context_agent` is also installed, both claim the task type
 * and the admin chooses between them in the AI settings via
 * `getPreferredProvider()`. Registration is gated on an admin opt-in for exactly
 * that reason: silently rewiring every chat on install would be rude.
 *
 * **Confirmations.** With the default read scopes nothing can change. When an
 * admin adds write scopes, the agent is offered only tools that the MCP server
 * guards with a confirmation (and tools that write only the server's own
 * records); see {@see AgentLoop}. When such a tool asks its question, the turn
 * ends with the question in `output` and as the one action in `actions`, and
 * the call waits in {@see AgentPendingCallMapper}: valid once, for this user
 * and conversation, for 10 minutes. The next turn decides it:
 *
 * - `confirmation` 1 consumes it and repeats the call with the stored
 *   arguments; the model is not asked for them again;
 * - `confirmation` 0 with an empty message cancels it, with no tool or model call;
 * - a new message drops it and runs a normal turn.
 *
 * **Two task types, one turn.** {@see ContextAgentProvider} serves
 * `core:contextagent:interaction`, {@see MultimodalContextAgentProvider} serves
 * `core:contextagent:multimodal-interaction` (Nextcloud 35), which adds file
 * attachments. Both run every turn through this class and the same
 * {@see AgentLoop}; only {@see acceptsAttachments()} tells them apart.
 */
abstract class AbstractContextAgentProvider implements ISynchronousProvider {
	/** What the history says when a new message replaced a pending confirmation. */
	public const NOT_CARRIED_OUT = '(The action that was waiting for confirmation was not carried out: the user sent a new message instead. Nothing was changed.)';

	/** The turn has files, but no model provider that reads files is available. */
	public const FILES_UNAVAILABLE = 'Attached files cannot be read right now: no model that reads files is available. Please ask an administrator, or send the question without files.';

	/** An attached file is not one this user can read. Names no path. */
	public const FILE_REFUSED = 'An attached file could not be opened. It may have been deleted, or you may not have access to it. Nothing was sent to the model.';

	/** A remembered file has become unreadable since an earlier turn. */
	public const EARLIER_FILE_GONE = 'Note: one earlier file in this chat is no longer available, so it was left out.';

	/** The prompt of a turn that sends files without text. */
	public const FILES_ONLY_PROMPT = 'Please look at the attached file(s).';

	/** @psalm-suppress PossiblyUnusedMethod — constructed via DI. */
	public function __construct(
		private AgentLoop $agentLoop,
		private AgentConversationMapper $conversations,
		private LoggerInterface $logger,
		private AgentPendingCallMapper $pendingCalls,
		private AttachmentResolver $attachments,
		private AssistantCapabilities $capabilities,
	) {
	}

	/** Whether this provider's task type carries `input_attachments`. */
	abstract protected function acceptsAttachments(): bool;

	#[\Override]
	public function getName(): string {
		return 'Astrolabe';
	}

	#[\Override]
	public function getExpectedRuntime(): int {
		// A few model round-trips plus tool calls. Only an estimate Nextcloud
		// shows in the UI; the real ceiling is the loop's own budget.
		return 60;
	}

	/**
	 * Declares `sources` on top of the task type's own output shape.
	 *
	 * Assistant persists `$taskOutput['sources']` and renders it in the
	 * "Information sources & actions" popover, and
	 * `Manager::setTaskResult()` validates against the task type's shape *plus*
	 * the provider's optional shape — so this is what makes citations survive.
	 *
	 * @return ShapeDescriptor[]
	 */
	#[\Override]
	public function getOptionalOutputShape(): array {
		return [
			'sources' => new ShapeDescriptor(
				'Sources',
				'Tools the assistant used.',
				EShapeType::ListOfTexts,
			),
		];
	}

	/**
	 * Declaring `memories` is what makes Assistant send it.
	 *
	 * ChatService inspects the provider's optional input shape and, only if this
	 * key is present, passes summaries of the user's earlier chats
	 * (SessionSummaryService::getMemories). It is the sanctioned way for the
	 * Assistant to hand context to a provider, so it is worth accepting rather
	 * than reconstructing that context ourselves.
	 *
	 * @return ShapeDescriptor[]
	 */
	#[\Override]
	public function getOptionalInputShape(): array {
		return [
			'memories' => new ShapeDescriptor(
				'Memories',
				'What the Assistant recalls about this user from earlier chats.',
				EShapeType::ListOfTexts,
			),
			// Assistant (4.3+) sends its admin's and user's instructions only when
			// this key is declared; AgentLoop places them, labelled, after its own
			// prompt (ADR 0003).
			'user_instructions' => new ShapeDescriptor(
				'User instructions',
				'Instructions from the Assistant settings, appended to the system prompt.',
				EShapeType::Text,
			),
		];
	}

	/**
	 * @return array<string, numeric|string>
	 */
	#[\Override]
	public function getOptionalInputShapeDefaults(): array {
		return [];
	}

	/**
	 * @return array<array-key, ShapeEnumValue[]>
	 */
	#[\Override]
	public function getOptionalInputShapeEnumValues(): array {
		return [];
	}

	/**
	 * @return array<array-key, ShapeEnumValue[]>
	 */
	#[\Override]
	public function getOptionalOutputShapeEnumValues(): array {
		return [];
	}

	/**
	 * @return array<string, numeric|string>
	 */
	#[\Override]
	public function getInputShapeDefaults(): array {
		return [];
	}

	/**
	 * @return array<array-key, ShapeEnumValue[]>
	 */
	#[\Override]
	public function getInputShapeEnumValues(): array {
		return [];
	}

	/**
	 * @return array<array-key, ShapeEnumValue[]>
	 */
	#[\Override]
	public function getOutputShapeEnumValues(): array {
		return [];
	}

	/**
	 * Assistant's `user_instructions`, trimmed; anything but a string counts as none.
	 *
	 * @param array<string, mixed> $input
	 */
	public static function userInstructions(array $input): string {
		/** @var mixed $value */
		$value = $input['user_instructions'] ?? null;
		return is_string($value) ? trim($value) : '';
	}

	/**
	 * Flatten Assistant's memories into a single block, if it sent any.
	 *
	 * @param array<string, mixed> $input
	 */
	public static function memories(array $input): string {
		/** @var mixed $memories */
		$memories = $input['memories'] ?? null;
		if (!is_array($memories)) {
			return '';
		}

		$lines = [];
		/** @var mixed $memory */
		foreach ($memories as $memory) {
			if (is_string($memory) && trim($memory) !== '') {
				$lines[] = $memory;
			}
		}

		return $lines === [] ? '' : implode("\n\n", $lines);
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, list<string>|string>
	 * @throws ProcessingException
	 */
	#[\Override]
	public function process(?string $userId, array $input, callable $reportProgress): array {
		return $this->turn($userId, $input, $reportProgress, null);
	}

	/**
	 * One turn. With `$reportOutput` (Nextcloud 35, a task that prefers
	 * streaming), the tool steps are reported as they run; see {@see StepReporter}.
	 *
	 * @param array<string, mixed> $input
	 * @param callable|null $reportOutput Nextcloud's intermediate-output callback, or null to report nothing
	 * @return array<string, list<string>|string>
	 * @throws ProcessingException
	 */
	protected function turn(?string $userId, array $input, callable $reportProgress, ?callable $reportOutput): array {
		if ($userId === null) {
			// Every tool call is scoped to a user's token; there is no sensible
			// "nobody" to run as.
			throw new ProcessingException('The assistant agent requires a signed-in user');
		}

		/** @var mixed $rawPrompt */
		$rawPrompt = $input['input'] ?? '';
		$prompt = is_string($rawPrompt) ? trim($rawPrompt) : '';
		$confirmed = self::confirmed($input);

		/** @var mixed $rawToken */
		$rawToken = $input['conversation_token'] ?? '';
		$token = is_string($rawToken) ? $rawToken : '';

		$conversation = $this->conversations->findForUser($token, $userId);

		// The Assistant's Confirm and Cancel buttons both send an empty message,
		// with `confirmation` 1 or 0. Only that input consumes a pending call:
		// nothing the model writes can.
		$steps = new StepReporter($this->logger, $reportOutput);
		if ($confirmed) {
			return $this->confirmTurn($userId, $conversation, $token, $input, $reportProgress, $steps);
		}

		// Confirm and Cancel have returned above, so attachments are read only
		// on a normal turn: a pending call runs with its stored arguments.
		$newFiles = $this->acceptsAttachments() ? AttachmentResolver::fromInput($input) : [];

		// An empty message cancels a pending call even if files came with it;
		// without one, files alone are a question (below).
		if ($prompt === '') {
			$cancelled = $conversation !== null && $this->pendingCalls->discard($userId, $conversation->getToken());
			if ($cancelled) {
				return $this->cancelTurn($conversation);
			}
			if ($newFiles === []) {
				throw new ProcessingException('The message was empty');
			}
		}
		if ($prompt === '') {
			// Files without text are a question too.
			$prompt = self::FILES_ONLY_PROMPT;
		}

		$files = ['readable' => [], 'refused' => []];
		if ($newFiles !== []) {
			$files = $this->attachments->resolve($userId, $newFiles);
			if ($files['refused'] !== []) {
				// Not one model call with a file this user cannot read.
				return self::reply(self::FILE_REFUSED, $conversation?->getToken() ?? $token);
			}
		}

		$history = [];
		if ($conversation === null) {
			$conversation = $this->conversations->start($userId);
		} else {
			$history = $conversation->getDecodedHistory();
			if ($this->pendingCalls->discard($userId, $conversation->getToken())) {
				// A new message instead of Confirm or Cancel: the earlier action
				// is dropped, and the model is told so.
				$note = ['role' => 'assistant', 'content' => self::NOT_CARRIED_OUT];
				$history[] = $note;
				$this->conversations->appendTurns($conversation, [$note], AgentLoop::MAX_HISTORY_TURNS);
			}
		}

		$remembered = $this->acceptsAttachments() ? $conversation->getDecodedFileIds() : [];
		$earlier = array_values(array_diff($remembered, $newFiles));
		// Checked again on every turn: access can change between turns.
		$kept = $earlier === [] ? ['readable' => [], 'refused' => []] : $this->attachments->resolve($userId, $earlier);
		$attached = AgentConversation::normaliseFileIds([...$kept['readable'], ...$files['readable']]);

		if ($attached !== [] && !$this->capabilities->isMultimodalChatAvailable()) {
			// The model provider went away since registration. A text-only turn
			// still runs below; a turn with files cannot.
			if ($newFiles !== []) {
				return self::reply(self::FILES_UNAVAILABLE, $conversation->getToken());
			}
			// Not sent this turn, but still remembered for when the model is back.
			$sent = [];
		} else {
			$sent = $attached;
		}

		$reportProgress(0.1);

		try {
			$result = $this->agentLoop->run(
				$userId,
				$prompt,
				$history,
				self::memories($input),
				false,
				$sent,
				$steps->step(...),
				self::userInstructions($input),
			);
		} catch (AgentException $e) {
			throw $this->failed($e);
		}

		// Only after the model answered: a file it refused would otherwise be sent
		// again, and fail, on every later turn of the chat.
		if ($this->acceptsAttachments() && $attached !== $remembered && ($newFiles !== [] || $kept['refused'] !== [])) {
			if (!$this->conversations->rememberFiles($conversation, $attached, $kept['refused'])) {
				$this->logger->warning('Could not store the files of an agent conversation', [
					'app' => Application::APP_ID,
				]);
			}
		}

		if ($kept['refused'] !== []) {
			$result['output'] = self::EARLIER_FILE_GONE . "\n\n" . $result['output'];
		}

		return $this->finish($userId, $conversation, $result, $reportProgress, $steps);
	}

	/**
	 * "Confirm those actions": consume the pending call and repeat it.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, list<string>|string>
	 * @throws ProcessingException
	 */
	private function confirmTurn(string $userId, ?AgentConversation $conversation, string $token, array $input, callable $reportProgress, StepReporter $steps): array {
		$pending = $conversation === null
			? null
			: $this->pendingCalls->consume($userId, $conversation->getToken(), time());
		if ($conversation === null || $pending === null) {
			return self::reply(AgentLoop::EXPIRED, $conversation?->getToken() ?? $token);
		}
		$reportProgress(0.1);
		try {
			$result = $this->agentLoop->confirm(
				$userId,
				$pending->toCall(),
				$conversation->getDecodedHistory(),
				self::memories($input),
				$steps->step(...),
				self::userInstructions($input),
			);
		} catch (AgentException $e) {
			throw $this->failed($e);
		}
		return $this->finish($userId, $conversation, $result, $reportProgress, $steps);
	}

	/**
	 * An empty message without `confirmation` 1 while a call was pending (and
	 * has just been dropped): Cancel, with no tool call and no model call.
	 *
	 * @return array<string, list<string>|string>
	 */
	private function cancelTurn(AgentConversation $conversation): array {
		$this->conversations->appendTurns($conversation, [
			['role' => 'assistant', 'content' => '(The pending action was cancelled. ' . AgentLoop::NOTHING_CHANGED . ')'],
		], AgentLoop::MAX_HISTORY_TURNS);
		return self::reply(AgentLoop::NOTHING_CHANGED, $conversation->getToken());
	}

	/**
	 * Whether this turn is the Assistant's "Confirm those actions".
	 *
	 * @param array<string, mixed> $input
	 */
	public static function confirmed(array $input): bool {
		/** @var mixed $raw */
		$raw = $input['confirmation'] ?? 0;
		return (is_int($raw) || is_float($raw) || (is_string($raw) && is_numeric($raw))) && (int)$raw === 1;
	}

	/**
	 * The Assistant's `actions` for a pending call: one action, carrying only
	 * the server's question. Older Assistant versions show `name` and `args`
	 * only, which is enough, because the question is one of the `args`.
	 *
	 * @param array{tool: string, title: string, arguments: array<string, mixed>, message: string, digest: string, destructive: bool} $pending
	 */
	public static function actions(array $pending): string {
		return json_encode([[
			// Not the model's call id: nothing in the card comes from the model.
			'id' => substr($pending['digest'], 0, 16),
			'name' => $pending['title'],
			'args' => ['question' => $pending['message']],
			'highlighted' => ['question'],
			'destructive' => $pending['destructive'],
		]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	}

	/**
	 * @param array{output: string, sources: list<string>, turns: list<array{role: string, content: string}>, pending?: array{tool: string, title: string, arguments: array<string, mixed>, message: string, digest: string, destructive: bool}|null} $result
	 * @return array<string, list<string>|string>
	 */
	private function finish(string $userId, AgentConversation $conversation, array $result, callable $reportProgress, StepReporter $steps): array {
		$reportProgress(0.9);

		$actions = '';
		$pending = $result['pending'] ?? null;
		if ($pending !== null) {
			try {
				$this->pendingCalls->replace($userId, $conversation->getToken(), $pending, time());
				$actions = self::actions($pending);
			} catch (\Throwable $e) {
				// Without a stored call a Confirm could not run, so no card either:
				// the user is told it can be retried instead.
				$this->logger->warning('Could not store a pending agent call', [
					'exception' => $e,
					'app' => Application::APP_ID,
				]);
				$result['output'] = 'This action needs your confirmation, but it could not be prepared. '
					. AgentLoop::NOTHING_CHANGED . ' Please try again.';
			}
		}

		// Guarded against a turn that raced this one on the same token; if it
		// still cannot be stored, the answer is returned anyway and the cost is
		// context on the *next* message, not this one.
		if (!$this->conversations->appendTurns($conversation, $result['turns'], AgentLoop::MAX_HISTORY_TURNS)) {
			$this->logger->warning('Could not store an agent turn; the conversation may lose context', [
				'app' => Application::APP_ID,
			]);
		}

		return [
			'output' => $result['output'],
			// Handing the same token back keeps the next turn on this history.
			'conversation_token' => $conversation->getToken(),
			// A pending confirmation, else empty.
			'actions' => $actions,
			// The tools that ran, by readable title: the same list as the last
			// step report. The documents are cited as links in `output`.
			'sources' => $steps->labels(),
		];
	}

	/**
	 * A reply Astrolabe writes itself, with no tool or model call.
	 *
	 * @return array<string, list<string>|string>
	 */
	private static function reply(string $output, string $token): array {
		return [
			'output' => $output,
			'conversation_token' => $token,
			'actions' => '',
			'sources' => [],
		];
	}

	private function failed(AgentException $e): ProcessingException {
		$this->logger->warning('Astrolabe agent turn failed', [
			'exception' => $e,
			'app' => Application::APP_ID,
		]);
		if ($e->isUserFacing()) {
			// The model provider wrote this for the user; the Assistant shows a
			// task's userFacingErrorMessage in the chat.
			return new UserFacingProcessingException($e->getMessage(), 0, $e, $e->getMessage());
		}
		return new ProcessingException($e->getMessage(), 0, $e);
	}
}
