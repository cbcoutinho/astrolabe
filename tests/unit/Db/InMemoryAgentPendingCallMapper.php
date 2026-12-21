<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Db;

use OCA\Astrolabe\Db\AgentPendingCall;
use OCA\Astrolabe\Db\AgentPendingCallMapper;
use OCP\AppFramework\Db\Entity;
use OCP\IDBConnection;

/**
 * The pending-call mapper over an array instead of a database, for tests that
 * drive several turns. Only the SQL is replaced: replace(), consume() and
 * discard() run as written.
 *
 * @psalm-suppress MissingTemplateParam
 */
final class InMemoryAgentPendingCallMapper extends AgentPendingCallMapper {
	/** @var array<int, AgentPendingCall> */
	public array $rows = [];
	private int $nextId = 1;

	public function __construct(IDBConnection $db) {
		parent::__construct($db);
	}

	#[\Override]
	public function insert(Entity $entity): Entity {
		$entity->setId($this->nextId++);
		/** @var AgentPendingCall $entity */
		$this->rows[(int)$entity->getId()] = $entity;
		return $entity;
	}

	#[\Override]
	public function deleteExpired(int $now): int {
		$before = count($this->rows);
		$this->rows = array_filter($this->rows, static fn (AgentPendingCall $row): bool => $row->getExpiresAt() > $now);
		return $before - count($this->rows);
	}

	#[\Override]
	protected function findFor(string $userId, string $token): ?AgentPendingCall {
		foreach ($this->rows as $row) {
			if ($row->getUserId() === $userId && $row->getToken() === $token) {
				return $row;
			}
		}
		return null;
	}

	#[\Override]
	protected function deleteRow(AgentPendingCall $pending): int {
		if (!isset($this->rows[(int)$pending->getId()])) {
			return 0;
		}
		unset($this->rows[(int)$pending->getId()]);
		return 1;
	}

	#[\Override]
	protected function deleteFor(string $userId, string $token): int {
		$before = count($this->rows);
		$this->rows = array_filter(
			$this->rows,
			static fn (AgentPendingCall $row): bool => !($row->getUserId() === $userId && $row->getToken() === $token),
		);
		return $before - count($this->rows);
	}
}
