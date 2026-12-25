<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Confirmations a person gave in the host dialog for a person-confirmed tool
 * (nextcloud-mcp-server ADR-047), waiting for the MCP server to consume them.
 *
 * The same single-use pattern as {@see AgentPendingCallMapper}: every lookup
 * filters on user, tool **and** token hash, consuming deletes the row and
 * uses it only when that delete removed exactly one row (two concurrent
 * consumes cannot both succeed), and expired rows are purged whenever one is
 * written or consumed. Rows are never listed.
 *
 * @template-extends QBMapper<ApprovalConfirmation>
 *
 * @psalm-suppress ClassMustBeFinal — kept non-final so it can be mocked in the
 *   unit tests, mirroring the other mappers.
 */
class ApprovalConfirmationMapper extends QBMapper {
	/** Matches the MCP server's approval TTL (C4). A constant, not a setting. */
	public const TTL = 10 * 60;
	/** A lowercase hex SHA-256 (C1). */
	private const HASH_PATTERN = '/^[0-9a-f]{64}\z/';

	/** @psalm-suppress PossiblyUnusedMethod — constructed via DI. */
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'astrolabe_approval_conf', ApprovalConfirmation::class);
	}

	/** Whether `$hash` is a token hash as C1 defines it. */
	public static function isTokenHash(string $hash): bool {
		return preg_match(self::HASH_PATTERN, $hash) === 1;
	}

	/**
	 * Record a confirmation, replacing an earlier one for the same user, tool
	 * and token hash (C2).
	 *
	 * @throws \InvalidArgumentException for an empty user or tool, or a malformed hash
	 * @throws \OCP\DB\Exception when the row cannot be written
	 */
	public function record(string $userId, string $tool, string $tokenHash, int $now): void {
		if ($userId === '' || $tool === '' || !self::isTokenHash($tokenHash)) {
			throw new \InvalidArgumentException('A confirmation needs a user, a tool and a SHA-256 token hash');
		}
		$this->deleteExpired($now);
		// On user and hash, the unique key: a token is minted for one tool, and a
		// repeat for another tool must replace the row, not collide with it.
		$this->deleteFor($userId, $tokenHash);

		$row = new ApprovalConfirmation();
		$row->setUserId($userId);
		$row->setTool($tool);
		$row->setTokenHash($tokenHash);
		$row->setCreatedAt($now);
		$row->setExpiresAt($now + self::TTL);
		$this->insert($row);
	}

	/**
	 * Take the confirmation for this user, tool and token hash, once.
	 *
	 * Returns null when there is none, when another consume won it, or when it
	 * expired. In every case the matching row is gone afterwards.
	 */
	public function consume(string $userId, string $tool, string $tokenHash, int $now): ?ApprovalConfirmation {
		$this->deleteExpired($now);
		if ($userId === '' || $tool === '' || !self::isTokenHash($tokenHash)) {
			return null;
		}
		$row = $this->findFor($userId, $tool, $tokenHash);
		if ($row === null) {
			return null;
		}
		// The query already filters on all three; checked again because
		// confirming a call on someone else's behalf is what this must never do.
		if ($row->getUserId() !== $userId || $row->getTool() !== $tool || !hash_equals($row->getTokenHash(), $tokenHash)) {
			return null;
		}
		if ($this->deleteRow($row) !== 1) {
			return null;
		}
		return $row->getExpiresAt() > $now ? $row : null;
	}

	public function deleteExpired(int $now): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->lte('expires_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/** Protected as a seam: the single-use policy above is what the unit tests pin, without a database. */
	protected function findFor(string $userId, string $tool, string $tokenHash): ?ApprovalConfirmation {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('token_hash', $qb->createNamedParameter($tokenHash, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('tool', $qb->createNamedParameter($tool, IQueryBuilder::PARAM_STR)));

		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return null;
		}
	}

	/** @return int rows removed: 1 when this caller won the row, 0 when another did */
	protected function deleteRow(ApprovalConfirmation $row): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($row->getId(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($row->getUserId(), IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('tool', $qb->createNamedParameter($row->getTool(), IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('token_hash', $qb->createNamedParameter($row->getTokenHash(), IQueryBuilder::PARAM_STR)));
		return $qb->executeStatement();
	}

	protected function deleteFor(string $userId, string $tokenHash): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('token_hash', $qb->createNamedParameter($tokenHash, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)));
		$qb->executeStatement();
	}
}
