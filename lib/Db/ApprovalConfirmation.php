<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A person's confirmation of one person-confirmed tool call.
 *
 * Written by the MCP App host relay when the person confirmed the call in
 * the host dialog of their browser session; consumed (deleted) once by the
 * MCP server, server to server, before the tool runs. Only the SHA-256 of the
 * approval token is kept, never the token. See {@see ApprovalConfirmationMapper}.
 *
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getTool()
 * @method void setTool(string $tool)
 * @method string getTokenHash()
 * @method void setTokenHash(string $tokenHash)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getExpiresAt()
 * @method void setExpiresAt(int $expiresAt)
 *
 * @psalm-suppress PossiblyUnusedProperty — read and written by QBMapper via the magic accessors.
 * @psalm-suppress PropertyNotSetInConstructor — Entity populates via setters.
 */
final class ApprovalConfirmation extends Entity {
	protected string $userId = '';
	protected string $tool = '';
	protected string $tokenHash = '';
	protected int $createdAt = 0;
	protected int $expiresAt = 0;

	public function __construct() {
		$this->addType('userId', 'string');
		$this->addType('tool', 'string');
		$this->addType('tokenHash', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('expiresAt', 'integer');
	}
}
