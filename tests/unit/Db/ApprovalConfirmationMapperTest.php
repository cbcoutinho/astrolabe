<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Db;

use OCA\Astrolabe\Db\ApprovalConfirmation;
use OCA\Astrolabe\Db\ApprovalConfirmationMapper;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * The single-use policy of a person's confirmation (C2, C4). The statements
 * are substituted by {@see InMemoryApprovalConfirmationMapper}; record() and
 * consume() run as written.
 */
final class ApprovalConfirmationMapperTest extends TestCase {
	private const NOW = 1_800_000_000;
	private const TOOL = 'example_apply_person';

	private static function hash(string $token): string {
		return hash('sha256', $token);
	}

	private function mapper(): InMemoryApprovalConfirmationMapper {
		return new InMemoryApprovalConfirmationMapper($this->createMock(IDBConnection::class));
	}

	public function testARecordedConfirmationIsConsumedOnce(): void {
		$mapper = $this->mapper();
		$mapper->record('alice', self::TOOL, self::hash('tok-1'), self::NOW);

		$first = $mapper->consume('alice', self::TOOL, self::hash('tok-1'), self::NOW + 1);
		$second = $mapper->consume('alice', self::TOOL, self::hash('tok-1'), self::NOW + 1);

		$this->assertNotNull($first);
		$this->assertSame(self::NOW, $first->getCreatedAt());
		$this->assertNull($second, 'single use: only the first consume succeeds');
		$this->assertSame([], $mapper->rows);
	}

	public function testTheLookupFiltersOnUserToolAndHash(): void {
		$mapper = $this->mapper();
		$mapper->record('alice', self::TOOL, self::hash('tok-1'), self::NOW);

		$this->assertNull($mapper->consume('mallory', self::TOOL, self::hash('tok-1'), self::NOW));
		$this->assertNull($mapper->consume('alice', 'example_other', self::hash('tok-1'), self::NOW));
		$this->assertNull($mapper->consume('alice', self::TOOL, self::hash('tok-2'), self::NOW));
		$this->assertNull($mapper->consume('alice', self::TOOL, 'not-a-hash', self::NOW));
		$this->assertNull($mapper->consume('', self::TOOL, self::hash('tok-1'), self::NOW));
		$this->assertCount(1, $mapper->rows, 'and the owner\'s confirmation is left alone');
		$this->assertNotNull($mapper->consume('alice', self::TOOL, self::hash('tok-1'), self::NOW));
	}

	public function testExpiredRowsArePurgedOnWrite(): void {
		$mapper = $this->mapper();
		$mapper->record('alice', self::TOOL, self::hash('old'), self::NOW);
		$mapper->record('bob', self::TOOL, self::hash('fresh'), self::NOW + ApprovalConfirmationMapper::TTL);

		$this->assertCount(1, $mapper->rows);
		$row = array_values($mapper->rows)[0];
		$this->assertSame('bob', $row->getUserId());
	}

	public function testAnExpiredConfirmationIsNotUsed(): void {
		$mapper = $this->mapper();
		$mapper->record('alice', self::TOOL, self::hash('tok-1'), self::NOW);

		$this->assertNull($mapper->consume('alice', self::TOOL, self::hash('tok-1'), self::NOW + ApprovalConfirmationMapper::TTL));
		$this->assertSame([], $mapper->rows);
	}

	public function testALaterRecordReplacesTheEarlierOne(): void {
		$mapper = $this->mapper();
		$mapper->record('alice', self::TOOL, self::hash('tok-1'), self::NOW);
		$mapper->record('alice', self::TOOL, self::hash('tok-1'), self::NOW + 100);

		$this->assertCount(1, $mapper->rows);
		$this->assertSame(self::NOW + 100 + 600, array_values($mapper->rows)[0]->getExpiresAt());
	}

	/** Two consumes that both read the row: only the one whose delete removed it succeeds. */
	public function testTwoConcurrentConsumesCannotBothSucceed(): void {
		$row = new ApprovalConfirmation();
		$row->setId(1);
		$row->setUserId('alice');
		$row->setTool(self::TOOL);
		$row->setTokenHash(self::hash('tok-1'));
		$row->setExpiresAt(self::NOW + 60);
		$deletes = 0;
		$racing = new class($this->createMock(IDBConnection::class), $row, $deletes) extends ApprovalConfirmationMapper {
			public function __construct(
				IDBConnection $db,
				private ApprovalConfirmation $row,
				private int &$deletes,
			) {
				parent::__construct($db);
			}

			#[\Override]
			public function deleteExpired(int $now): void {
				// Nothing expired in this race: no purge query on the mock connection.
			}

			#[\Override]
			protected function findFor(string $userId, string $tool, string $tokenHash): ?ApprovalConfirmation {
				// Both readers see the row before either deletes it.
				return $this->row;
			}

			#[\Override]
			protected function deleteRow(ApprovalConfirmation $row): int {
				// The database removes the row for the first delete only.
				return $this->deletes++ === 0 ? 1 : 0;
			}
		};

		$first = $racing->consume('alice', self::TOOL, self::hash('tok-1'), self::NOW);
		$second = $racing->consume('alice', self::TOOL, self::hash('tok-1'), self::NOW);

		$this->assertNotNull($first);
		$this->assertNull($second);
	}

	public function testOnlyTheHashIsStoredAndItMustBeWellFormed(): void {
		$mapper = $this->mapper();
		$mapper->record('alice', self::TOOL, self::hash('secret-token'), self::NOW);
		$this->assertStringNotContainsString('secret-token', serialize($mapper->rows));

		$this->expectException(\InvalidArgumentException::class);
		$mapper->record('alice', self::TOOL, 'secret-token', self::NOW);
	}

	public function testTheLifetimeIsTenMinutes(): void {
		$this->assertSame(600, ApprovalConfirmationMapper::TTL);
	}
}
