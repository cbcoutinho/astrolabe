<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Db;

use OCA\Astrolabe\Db\AgentPendingCall;
use OCA\Astrolabe\Db\AgentPendingCallMapper;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * The single-use policy of a pending confirmation.
 *
 * There is no DB-backed test tier, so the two statements behind consume() are
 * substituted by an in-memory table. Its lookup deliberately matches on the
 * token alone, so that the user check in consume() itself is what is tested.
 */
final class AgentPendingCallMapperTest extends TestCase {
	private const NOW = 1_800_000_000;

	private function pending(int $id, string $userId, string $token, int $expiresAt): AgentPendingCall {
		$pending = new AgentPendingCall();
		$pending->setId($id);
		$pending->setUserId($userId);
		$pending->setToken($token);
		$pending->setTool('example_archive_note');
		$pending->setArguments('{"note_id":42}');
		$pending->setDigest(str_repeat('a', 64));
		$pending->setExpiresAt($expiresAt);
		return $pending;
	}

	/**
	 * @param list<AgentPendingCall> $rows
	 */
	private function mapper(array $rows): AgentPendingCallMapper {
		return new class($this->createMock(IDBConnection::class), $rows) extends AgentPendingCallMapper {
			/** @var list<AgentPendingCall> */
			public array $rows = [];

			/** @param list<AgentPendingCall> $rows */
			public function __construct(IDBConnection $db, array $rows) {
				parent::__construct($db);
				$this->rows = $rows;
			}

			#[\Override]
			protected function findFor(string $userId, string $token): ?AgentPendingCall {
				foreach ($this->rows as $row) {
					if ($row->getToken() === $token) {
						return $row;
					}
				}
				return null;
			}

			#[\Override]
			protected function deleteRow(AgentPendingCall $pending): int {
				foreach ($this->rows as $i => $row) {
					if ($row->getId() === $pending->getId()) {
						unset($this->rows[$i]);
						return 1;
					}
				}
				return 0;
			}
		};
	}

	public function testTheOwnerConsumesItOnce(): void {
		$mapper = $this->mapper([$this->pending(1, 'alice', 'tok-1', self::NOW + 60)]);

		$first = $mapper->consume('alice', 'tok-1', self::NOW);
		$second = $mapper->consume('alice', 'tok-1', self::NOW);

		$this->assertNotNull($first);
		$this->assertSame(['note_id' => 42], $first->toCall()['arguments']);
		$this->assertNull($second, 'single use: only the first consume runs');
	}

	/** Two turns that both read the row: only the one whose delete removed it may run it. */
	public function testAConsumeThatLosesTheDeleteGetsNothing(): void {
		$row = $this->pending(1, 'alice', 'tok-1', self::NOW + 60);
		$racing = new class($this->createMock(IDBConnection::class), $row) extends AgentPendingCallMapper {
			public function __construct(
				IDBConnection $db,
				private AgentPendingCall $row,
			) {
				parent::__construct($db);
			}

			#[\Override]
			protected function findFor(string $userId, string $token): ?AgentPendingCall {
				return $this->row;
			}

			#[\Override]
			protected function deleteRow(AgentPendingCall $pending): int {
				return 0;
			}
		};

		$this->assertNull($racing->consume('alice', 'tok-1', self::NOW));
	}

	public function testAnotherUserCannotConsumeIt(): void {
		$mapper = $this->mapper([$this->pending(1, 'alice', 'tok-1', self::NOW + 60)]);

		$this->assertNull($mapper->consume('mallory', 'tok-1', self::NOW));
		$this->assertCount(1, $mapper->rows, 'and the owner\'s call is left alone');
	}

	public function testAnotherConversationCannotConsumeIt(): void {
		$mapper = $this->mapper([$this->pending(1, 'alice', 'tok-1', self::NOW + 60)]);

		$this->assertNull($mapper->consume('alice', 'tok-2', self::NOW));
		$this->assertNull($mapper->consume('alice', '', self::NOW));
		$this->assertCount(1, $mapper->rows);
	}

	public function testAnExpiredCallIsRemovedButNotUsed(): void {
		$mapper = $this->mapper([$this->pending(1, 'alice', 'tok-1', self::NOW)]);

		$this->assertNull($mapper->consume('alice', 'tok-1', self::NOW));
		$this->assertCount(0, $mapper->rows);
	}

	public function testTheExpiryMatchesTheServersApprovalTtl(): void {
		$this->assertSame(600, AgentPendingCallMapper::TTL);
	}
}
