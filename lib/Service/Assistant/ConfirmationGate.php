<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Service\Assistant;

use Mcp\Schema\Elicitation\BooleanSchemaDefinition;
use Mcp\Schema\Elicitation\ElicitationSchema;
use Mcp\Schema\Enum\ElicitAction;
use Mcp\Schema\Enum\ElicitationMode;
use Mcp\Schema\Request\ElicitRequest;
use Mcp\Schema\Result\ElicitResult;

/**
 * Answers the MCP server's confirmation questions for one agent turn.
 *
 * The server guards a tool that changes existing data (`nextcloud-mcp/effect`
 * `in_place`) with an elicitation: it asks before it changes anything, and
 * refuses unless the answer is an accept. This callback never accepts on its
 * own. On the turn that asks, it records the question and answers `cancel`, so
 * the server changes nothing and the user sees the question on the
 * Assistant's Confirm card. Only when the user confirms is the same call
 * repeated, with the digest of the question they saw; the callback accepts
 * that call only if the server asks exactly the same question again.
 *
 * Nothing the model writes reaches this class: the digest to accept comes
 * from the stored pending call, which only the Assistant's `confirmation`
 * input consumes ({@see \OCA\Astrolabe\TaskProcessing\ContextAgentProvider}).
 *
 * Only yes/no questions are answered: a form whose schema is a single boolean
 * field, or no fields at all. Anything else (URL mode, other fields, a tool
 * that is not a confirmable write) is declined, and the turn tells the user
 * the assistant cannot collect that input.
 *
 * It is a plain invokable on purpose, not an implementation of the SDK's
 * `ElicitationCallbackInterface`: Astrolabe maps the SDK's classes only when
 * a connection opens ({@see \OCA\Astrolabe\Service\Mcp\McpClientFactory}),
 * and the agent builds this gate before that. A class that implements an SDK
 * interface could not even be declared then. The factory wraps the gate in
 * the interface once the SDK is loadable.
 */
final class ConfirmationGate {
	public const CANNOT_COLLECT = 'This tool asks for input the assistant cannot collect. Nothing was changed.';

	private bool $confirmable = false;
	private ?string $expectedDigest = null;
	private int $asked = 0;
	/** @var array{message: string, schema: array<string, mixed>, digest: string}|null */
	private ?array $question = null;
	private bool $refused = false;

	/**
	 * Prepare for one `callTool()`. Every answer this gate gives belongs to
	 * the call that started last.
	 *
	 * @param bool $confirmable whether the tool is one the server guards with a confirmation
	 * @param string|null $expectedDigest the digest of the question the user confirmed; null on a first call
	 */
	public function begin(bool $confirmable, ?string $expectedDigest = null): void {
		$this->confirmable = $confirmable;
		$this->expectedDigest = $expectedDigest;
		$this->asked = 0;
		$this->question = null;
		$this->refused = false;
	}

	/**
	 * The question recorded during the last call and answered with `cancel`,
	 * or null when there was none.
	 *
	 * @return array{message: string, schema: array<string, mixed>, digest: string}|null
	 */
	public function question(): ?array {
		return $this->question;
	}

	/** Whether the server asked anything during the last call. */
	public function asked(): bool {
		return $this->asked > 0;
	}

	/** Whether the last call asked for input this gate cannot collect. */
	public function refused(): bool {
		return $this->refused;
	}

	public function __invoke(ElicitRequest $request): ElicitResult {
		$schema = $request->mode === ElicitationMode::Form && $request->requestedSchema instanceof ElicitationSchema
			? $request->requestedSchema->jsonSerialize()
			: null;
		return $this->answer($request->mode, $request->message, $schema);
	}

	/**
	 * The decision itself, on the request's plain parts.
	 *
	 * Kept apart from `__invoke()` so that every form a server may send can be
	 * tested, including one the SDK's schema class cannot represent (a form
	 * with no fields).
	 *
	 * @param array<string, mixed>|null $schema the requested schema as JSON data; null outside form mode
	 */
	public function answer(ElicitationMode $mode, string $message, ?array $schema): ElicitResult {
		$this->asked++;
		$field = $mode === ElicitationMode::Form && $schema !== null ? self::confirmField($schema) : false;
		if (!$this->confirmable || $field === false) {
			$this->refused = true;
			return new ElicitResult(ElicitAction::Decline);
		}
		if ($this->asked > 1) {
			// One question per call: a server that asks again within the same
			// call is asking something the user has not seen.
			return new ElicitResult(ElicitAction::Cancel);
		}

		/** @var array<string, mixed> $schema */
		$digest = self::digest($message, $schema);
		if ($this->expectedDigest !== null && hash_equals($this->expectedDigest, $digest)) {
			$this->expectedDigest = null;
			// No content for a form without fields: accepting the question is
			// the yes. An empty PHP array would go out as a JSON list, which is
			// not an object a server can read as form content.
			return new ElicitResult(ElicitAction::Accept, $field === null ? null : [$field => true]);
		}

		$this->question = ['message' => $message, 'schema' => $schema, 'digest' => $digest];
		return new ElicitResult(ElicitAction::Cancel);
	}

	/**
	 * The field that carries the yes, null for a form with no fields, or false
	 * when the form asks for anything other than one boolean.
	 *
	 * @param array<string, mixed> $schema
	 */
	public static function confirmField(array $schema): string|false|null {
		if (isset($schema['type']) && $schema['type'] !== 'object') {
			return false;
		}
		/** @var mixed $properties */
		$properties = $schema['properties'] ?? [];
		if ($properties instanceof \stdClass) {
			$properties = (array)$properties;
		}
		if (!is_array($properties)) {
			return false;
		}
		if ($properties === []) {
			return null;
		}
		if (count($properties) !== 1) {
			return false;
		}
		$name = array_key_first($properties);
		/** @var mixed $definition */
		$definition = $properties[$name];
		if ($definition instanceof BooleanSchemaDefinition) {
			return (string)$name;
		}
		if ($definition instanceof \stdClass) {
			$definition = (array)$definition;
		}
		return is_array($definition) && ($definition['type'] ?? null) === 'boolean' ? (string)$name : false;
	}

	/**
	 * SHA-256 over the message and the requested schema, in canonical JSON
	 * (object keys sorted at every level), so that the same question always
	 * gives the same digest and any change to it gives another.
	 *
	 * @param array<string, mixed> $schema
	 */
	public static function digest(string $message, array $schema): string {
		return hash('sha256', json_encode(
			self::canonical(['message' => $message, 'requestedSchema' => $schema]),
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
		));
	}

	private static function canonical(mixed $value): mixed {
		if ($value instanceof \JsonSerializable) {
			return self::canonical($value->jsonSerialize());
		}
		if ($value instanceof \stdClass) {
			$value = (array)$value;
		}
		if (!is_array($value)) {
			return $value;
		}
		if (array_is_list($value)) {
			return array_map(self::canonical(...), $value);
		}
		ksort($value, SORT_STRING);
		return array_map(self::canonical(...), $value);
	}
}
