<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Service\Assistant;

use Mcp\Client\Client;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Elicitation\ElicitationSchema;
use Mcp\Schema\Enum\ElicitAction;
use Mcp\Schema\Enum\ElicitationMode;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\Request\ElicitRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Result\ElicitResult;
use Mcp\Schema\Result\ListToolsResult;
use Mcp\Schema\Tool;
use Mcp\Schema\ToolAnnotations;
use OCA\Astrolabe\Service\Assistant\AgentLoop;
use OCA\Astrolabe\Service\Assistant\ConfirmationGate;
use OCA\Astrolabe\Service\Mcp\McpClientFactory;
use OCA\Astrolabe\Service\McpApp\RedactionProposals;
use OCA\Astrolabe\Settings\Admin as AdminSettings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\Security\ISecureRandom;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use Psr\Log\LoggerInterface;

/**
 * A fake MCP server serving the invented Exemplar tools, for tests that use
 * {@see AgentLoop} against a mocked client.
 *
 * It answers `example_archive_note` like the server's guard does: it asks its
 * question through the callback the loop handed to the factory, and changes
 * something only when the answer is an accept.
 *
 * @psalm-suppress PropertyNotSetInConstructor
 */
trait ExemplarMcpServer {
	public const ARGS = ['note_id' => 42];

	protected ?ConfirmationGate $gate = null;
	protected bool $gateOffered = false;
	/** @var list<array{name: string, arguments: array<string, mixed>}> */
	protected array $calls = [];
	/** @var list<ElicitResult> */
	protected array $answers = [];
	/** @var 'form'|'empty'|'string'|'url' */
	protected string $form = 'form';
	protected string $message = ConfirmationGateTest::MESSAGE;
	protected bool $archived = false;
	/** @var list<Task> */
	protected array $tasks = [];
	/** @var list<array{output: string, tool_calls: string}> */
	protected array $modelTurns = [];
	/** @var list<Tool> tools listed after the Exemplar ones, e.g. an asking create tool */
	protected array $extraTools = [];
	protected ?ProtocolVersion $protocol = ProtocolVersion::V2026_07_28;
	/** Whether the asking create tool really asks (a server that does not is a bug). */
	protected bool $createAsks = true;
	/** @var list<array{level: string, message: string, context: array<string, mixed>}> */
	protected array $logged = [];
	/** @var list<array<string, mixed>> notes the fake server created */
	protected array $created = [];

	protected function loop(): AgentLoop {
		$client = $this->createMock(Client::class);
		$client->method('listTools')->willReturnCallback(fn (): ListToolsResult => new ListToolsResult([...self::tools(), ...$this->extraTools]));
		$client->method('getProtocolVersion')->willReturnCallback(fn (): ?ProtocolVersion => $this->protocol);
		$client->method('callTool')->willReturnCallback(fn (string $name, array $arguments = []): CallToolResult => $this->serve($name, $arguments));

		$factory = $this->createMock(McpClientFactory::class);
		$factory->method('connect')->willReturnCallback(
			function (string $userId, string $scopes = '', bool $apps = false, ?ConfirmationGate $gate = null) use ($client): Client {
				$this->gate = $gate;
				$this->gateOffered = $gate !== null;
				return $client;
			},
		);

		$taskProcessing = $this->createMock(IManager::class);
		$taskProcessing->method('runTask')->willReturnCallback(function (Task $task): Task {
			$this->tasks[] = $task;
			$turn = array_shift($this->modelTurns) ?? ['output' => 'done', 'tool_calls' => ''];
			$task->setStatus(Task::STATUS_SUCCESSFUL);
			$task->setOutput($turn);
			return $task;
		});

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $key === AdminSettings::SETTING_AGENT_SCOPES
				? AdminSettings::DEFAULT_AGENT_SCOPES . ' notes.write'
				: $default,
		);
		$appConfig->method('getValueInt')->willReturnCallback(
			static fn (string $app, string $key, int $default): int => $key === AdminSettings::SETTING_AGENT_TIMEOUT ? 600 : $default,
		);

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')->willReturn('/apps/astrolabe/');
		$urlGenerator->method('getAbsoluteURL')->willReturnCallback(static fn (string $path): string => 'https://cloud.example' . $path);

		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(static fn (string $key, mixed $default = ''): mixed => $default);

		return new AgentLoop(
			$taskProcessing,
			$factory,
			$appConfig,
			$urlGenerator,
			$this->recordingLogger(),
			new RedactionProposals($this->createMock(ICacheFactory::class), $this->createMock(ISecureRandom::class), $this->createMock(LoggerInterface::class)),
			$config,
			$this->createMock(ITimeFactory::class),
			$this->createMock(IUserConfig::class),
			$this->createMock(\OCA\Astrolabe\Service\SearchCapabilities::class),
		);
	}

	/** @return list<Tool> */
	/** An invented create-note tool, marked as asking when $marked. */
	protected static function createNoteTool(bool $marked = true): Tool {
		$schema = ['type' => 'object', 'properties' => ['title' => ['type' => 'string'], 'content' => ['type' => 'string']]];
		return new Tool('example_create_note', 'Create note', $schema, 'Create a note', new ToolAnnotations(readOnlyHint: false), null, $marked ? [AgentLoop::CONFIRMATION_META => AgentLoop::CONFIRMATION_ELICITATION] : null);
	}

	private function recordingLogger(): LoggerInterface {
		$logger = $this->createMock(LoggerInterface::class);
		foreach (['warning', 'info', 'error'] as $level) {
			$logger->method($level)->willReturnCallback(function (string|\Stringable $message, array $context = []) use ($level): void {
				$this->logged[] = ['level' => $level, 'message' => (string)$message, 'context' => $context];
			});
		}
		return $logger;
	}

	private static function tools(): array {
		$schema = ['type' => 'object', 'properties' => ['note_id' => ['type' => 'integer']]];
		return [
			new Tool('example_list_notes', 'List notes', $schema, 'List notes', new ToolAnnotations(readOnlyHint: true)),
			new Tool('example_start_batch', 'Start batch', $schema, 'Start a batch', new ToolAnnotations(readOnlyHint: false), null, ['nextcloud-mcp/effect' => 'record']),
			new Tool('example_archive_note', 'Archive note', $schema, 'Archive a note', new ToolAnnotations(readOnlyHint: false, destructiveHint: true), null, ['nextcloud-mcp/effect' => 'in_place']),
			new Tool('example_copy_note', 'Copy note', $schema, 'Copy a note', new ToolAnnotations(readOnlyHint: false), null, ['nextcloud-mcp/effect' => 'copy']),
		];
	}

	/** @param array<string, mixed> $arguments */
	private function serve(string $name, array $arguments): CallToolResult {
		$this->calls[] = ['name' => $name, 'arguments' => $arguments];
		if ($name === 'example_list_notes') {
			$this->ask();
			return new CallToolResult([new TextContent('Holiday packing list (id 42)')]);
		}
		if ($name === 'example_create_note') {
			$answer = $this->createAsks ? $this->ask() : null;
			if ($this->createAsks && ($answer === null || $answer->action !== ElicitAction::Accept || ($answer->content['confirm'] ?? null) !== true)) {
				return new CallToolResult([new TextContent('Not changed: ' . ($answer?->action->value ?? 'no answer') . '.')], true);
			}
			$this->created[] = $arguments;
			return new CallToolResult([new TextContent('Created note 7.')]);
		}
		if ($name !== 'example_archive_note') {
			return new CallToolResult([new TextContent('ok')]);
		}
		$answer = $this->ask();
		if ($answer === null || $answer->action !== ElicitAction::Accept) {
			return new CallToolResult([new TextContent('Not changed: ' . ($answer?->action->value ?? 'no answer') . '.')], true);
		}
		$this->archived = true;
		return new CallToolResult([new TextContent('Archived note 42.')]);
	}

	/** Whether the read tool asks a question too (it never should). */
	protected bool $listAsks = false;

	/**
	 * Ask the configured question, the way the SDK hands it to the callback.
	 * Only the confirmable tool asks, and the read tool when `$listAsks` is set.
	 */
	private function ask(): ?ElicitResult {
		if ($this->gate === null || ($this->calls[count($this->calls) - 1]['name'] === 'example_list_notes' && !$this->listAsks)) {
			return null;
		}
		$answer = match ($this->form) {
			'form' => ($this->gate)(new ElicitRequest($this->message, ElicitationSchema::fromArray(ConfirmationGateTest::BOOLEAN_FORM))),
			'string' => ($this->gate)(new ElicitRequest($this->message, ElicitationSchema::fromArray(['type' => 'object', 'properties' => ['reason' => ['type' => 'string']]]))),
			'url' => ($this->gate)(new ElicitRequest($this->message, null, ElicitationMode::Url, 'https://example.test/approve')),
			// The SDK cannot parse a form without fields, so the decision is
			// asked for directly.
			'empty' => $this->gate->answer(ElicitationMode::Form, $this->message, ConfirmationGateTest::EMPTY_FORM),
		};
		$this->answers[] = $answer;
		return $answer;
	}

	/** @param list<array{name: string, args: array<string, mixed>}> $calls */
	private function modelCalls(array $calls, string $output = ''): array {
		return ['output' => $output, 'tool_calls' => json_encode($calls)];
	}

}
