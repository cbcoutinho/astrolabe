<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Db;

use OCA\Astrolabe\Db\ApprovalConfirmation;
use OCA\Astrolabe\Db\ApprovalConfirmationMapper;
use OCP\AppFramework\Db\Entity;
use OCP\IDBConnection;

/**
 * The confirmation mapper over an array instead of a database. Only the SQL
 * is replaced: record() and consume() run as written.
 *
 * @psalm-suppress MissingTemplateParam
 */
final class InMemoryApprovalConfirmationMapper extends ApprovalConfirmationMapper {
	/** @var array<int, ApprovalConfirmation> */
	public array $rows = [];
	private int $nextId = 1;
	/** When set, insert() throws it, as a failed write would. */
	public ?\Throwable $failInsert = null;

	public function __construct(IDBConnection $db) {
		parent::__construct($db);
	}

	#[\Override]
	public function insert(Entity $entity): Entity {
		if ($this->failInsert !== null) {
			throw $this->failInsert;
		}
		$entity->setId($this->nextId++);
		/** @var ApprovalConfirmation $entity */
		$this->rows[(int)$entity->getId()] = $entity;
		return $entity;
	}

	#[\Override]
	public function deleteExpired(int $now): void {
		$this->rows = array_filter($this->rows, static fn (ApprovalConfirmation $row): bool => $row->getExpiresAt() > $now);
	}

	#[\Override]
	protected function findFor(string $userId, string $tool, string $tokenHash): ?ApprovalConfirmation {
		foreach ($this->rows as $row) {
			if ($row->getUserId() === $userId && $row->getTool() === $tool && $row->getTokenHash() === $tokenHash) {
				return $row;
			}
		}
		return null;
	}

	#[\Override]
	protected function deleteRow(ApprovalConfirmation $row): int {
		if (!isset($this->rows[(int)$row->getId()])) {
			return 0;
		}
		unset($this->rows[(int)$row->getId()]);
		return 1;
	}

	#[\Override]
	protected function deleteFor(string $userId, string $tokenHash): void {
		$this->rows = array_filter(
			$this->rows,
			static fn (ApprovalConfirmation $row): bool => !($row->getUserId() === $userId && $row->getTokenHash() === $tokenHash),
		);
	}
}
