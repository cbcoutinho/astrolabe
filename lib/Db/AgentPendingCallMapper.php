<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Tool calls waiting for the user's confirmation, one per conversation.
 *
 * A confirmation must be valid once, for the user and the conversation that
 * saw the question, and only for a short time. So every lookup filters on user
 * **and** conversation token, consuming deletes the row and uses it only when
 * that delete removed exactly one row (two concurrent confirms cannot both
 * run), and expired rows are purged whenever one is written.
 *
 * @template-extends QBMapper<AgentPendingCall>
 *
 * @psalm-suppress ClassMustBeFinal — kept non-final so it can be mocked in the
 *   unit tests, mirroring the other mappers.
 */
class AgentPendingCallMapper extends QBMapper {
	/** Matches the MCP server's approval TTL. A constant, not a setting. */
	public const TTL = 10 * 60;

	/** @psalm-suppress PossiblyUnusedMethod — constructed via DI. */
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'astrolabe_agent_pending', AgentPendingCall::class);
	}

	/**
	 * Store the conversation's pending call, replacing any earlier one.
	 *
	 * @param array{tool: string, title: string, arguments: array<string, mixed>, message: string, digest: string, destructive: bool} $call
	 */
	public function replace(string $userId, string $token, array $call, int $now): AgentPendingCall {
		$this->deleteExpired($now);
		$this->deleteFor($userId, $token);

		$pending = new AgentPendingCall();
		$pending->setUserId($userId);
		$pending->setToken($token);
		$pending->setTool($call['tool']);
		$pending->setTitle($call['title']);
		// An object even when empty, so the repeat sends `{}` and not `[]`.
		$pending->setArguments(json_encode(
			$call['arguments'] === [] ? new \stdClass() : $call['arguments'],
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
		));
		$pending->setMessage($call['message']);
		$pending->setDigest($call['digest']);
		$pending->setDestructive($call['destructive'] ? 1 : 0);
		$pending->setCreatedAt($now);
		$pending->setExpiresAt($now + self::TTL);

		return $this->insert($pending);
	}

	/**
	 * Take the conversation's pending call, once.
	 *
	 * Returns null when there is none, when it belongs to another user or
	 * conversation, when another turn consumed it first, or when it expired.
	 * In every case the row is gone afterwards.
	 */
	public function consume(string $userId, string $token, int $now): ?AgentPendingCall {
		if ($userId === '' || $token === '') {
			return null;
		}
		$pending = $this->findFor($userId, $token);
		if ($pending === null) {
			return null;
		}
		// The query already filters on both; checked again because using a
		// pending call on someone else's behalf is the one thing this must not do.
		if ($pending->getUserId() !== $userId || !hash_equals($pending->getToken(), $token)) {
			return null;
		}
		if ($this->deleteRow($pending) !== 1) {
			return null;
		}
		return $pending->getExpiresAt() > $now ? $pending : null;
	}

	/**
	 * Drop the conversation's pending call without using it.
	 *
	 * @return bool whether there was one
	 */
	public function discard(string $userId, string $token): bool {
		if ($userId === '' || $token === '') {
			return false;
		}
		return $this->deleteFor($userId, $token) > 0;
	}

	/** @return int rows removed */
	public function deleteExpired(int $now): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->lte('expires_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}

	/**
	 * Protected as a seam, like {@see AgentConversationMapper::findById()}: the
	 * single-use policy above is what the unit tests pin, without a database.
	 */
	protected function findFor(string $userId, string $token): ?AgentPendingCall {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('token', $qb->createNamedParameter($token, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)));

		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** @return int rows removed: 1 when this caller won the row, 0 when another did */
	protected function deleteRow(AgentPendingCall $pending): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($pending->getId(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($pending->getUserId(), IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('token', $qb->createNamedParameter($pending->getToken(), IQueryBuilder::PARAM_STR)));
		return $qb->executeStatement();
	}

	/** @return int rows removed */
	protected function deleteFor(string $userId, string $token): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('token', $qb->createNamedParameter($token, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)));
		return $qb->executeStatement();
	}
}
