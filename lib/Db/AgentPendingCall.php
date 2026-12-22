<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A tool call that waits for the user's confirmation.
 *
 * Written when the MCP server asked a confirmation question and the agent
 * answered `cancel`; consumed (deleted) by the one turn whose `confirmation`
 * input confirms it. See {@see AgentPendingCallMapper}.
 *
 * @method string getToken()
 * @method void setToken(string $token)
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getTool()
 * @method void setTool(string $tool)
 * @method string|null getTitle()
 * @method void setTitle(string $title)
 * @method string getArguments()
 * @method void setArguments(string $arguments)
 * @method string|null getMessage()
 * @method void setMessage(string $message)
 * @method string getDigest()
 * @method void setDigest(string $digest)
 * @method int getDestructive()
 * @method void setDestructive(int $destructive)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getExpiresAt()
 * @method void setExpiresAt(int $expiresAt)
 *
 * @psalm-suppress PossiblyUnusedProperty — read and written by QBMapper via the magic accessors.
 * @psalm-suppress PropertyNotSetInConstructor — Entity populates via setters.
 */
final class AgentPendingCall extends Entity {
	protected string $token = '';
	protected string $userId = '';
	protected string $tool = '';
	protected ?string $title = null;
	// Empty, not '{}': Entity::setter() skips a value equal to the current one,
	// and QBMapper would then leave the column out of the INSERT (see
	// AgentConversation::$history). What is stored is always JSON, never ''.
	protected string $arguments = '';
	protected ?string $message = null;
	protected string $digest = '';
	protected int $destructive = 0;
	protected int $createdAt = 0;
	protected int $expiresAt = 0;

	public function __construct() {
		$this->addType('token', 'string');
		$this->addType('userId', 'string');
		$this->addType('tool', 'string');
		$this->addType('title', 'string');
		$this->addType('arguments', 'string');
		$this->addType('message', 'string');
		$this->addType('digest', 'string');
		$this->addType('destructive', 'integer');
		$this->addType('createdAt', 'integer');
		$this->addType('expiresAt', 'integer');
	}

	/**
	 * The call as the agent loop repeats it.
	 *
	 * @return array{tool: string, title: string, arguments: array<string, mixed>, message: string, digest: string, destructive: bool}
	 */
	public function toCall(): array {
		try {
			/** @var mixed $arguments */
			$arguments = json_decode($this->arguments, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			$arguments = [];
		}
		/** @var array<string, mixed> $arguments */
		$arguments = is_array($arguments) ? $arguments : [];

		return [
			'tool' => $this->tool,
			'title' => (string)$this->title,
			'arguments' => $arguments,
			'message' => (string)$this->message,
			'digest' => $this->digest,
			'destructive' => $this->destructive === 1,
		];
	}
}
