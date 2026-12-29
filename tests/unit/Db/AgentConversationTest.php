<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Db;

use Eris\Generator;
use Eris\Generators;
use Eris\TestTrait;
use OCA\Astrolabe\Db\AgentConversation;
use OCA\Astrolabe\Tests\Unit\PropertyGenerators;
use PHPUnit\Framework\TestCase;

/**
 * The stored half of the history bound, and the append that makes a write safe
 * to retry against a row someone else changed in the meantime.
 */
final class AgentConversationTest extends TestCase {
	use TestTrait;

	private function conversation(array $history = []): AgentConversation {
		$conversation = new AgentConversation();
		$conversation->setDecodedHistory($history);
		return $conversation;
	}

	public function testAppendsToWhatIsAlreadyStored(): void {
		$conversation = $this->conversation([
			['role' => 'human', 'content' => 'What is in my cluster note?'],
			['role' => 'assistant', 'content' => 'It describes the homelab cluster.'],
		]);

		$conversation->appendTurns([
			['role' => 'human', 'content' => 'Which CNI?'],
			['role' => 'assistant', 'content' => 'Cilium.'],
		], 20);

		$this->assertCount(4, $conversation->getDecodedHistory());
		$this->assertSame(
			['role' => 'assistant', 'content' => 'Cilium.'],
			$conversation->getDecodedHistory()[3],
		);
	}

	/**
	 * The retry path: the row was re-read after losing a race, so the turn is
	 * appended onto the *other* turn's history rather than replacing it. Both
	 * survive — which is the entire reason the write is guarded.
	 */
	public function testAppendingOntoAConcurrentTurnKeepsBoth(): void {
		$conversation = $this->conversation([
			['role' => 'human', 'content' => 'first question'],
			['role' => 'assistant', 'content' => 'first answer'],
		]);

		$conversation->appendTurns([
			['role' => 'human', 'content' => 'second question'],
			['role' => 'assistant', 'content' => 'second answer'],
		], 20);

		$contents = array_column($conversation->getDecodedHistory(), 'content');
		$this->assertContains('first answer', $contents);
		$this->assertContains('second answer', $contents);
	}

	/**
	 * Storage is bounded as well as what is sent, or the row grows forever even
	 * though only the tail is ever read.
	 */
	public function testKeepsOnlyTheMostRecentTurns(): void {
		$history = [];
		for ($i = 0; $i < 60; $i++) {
			$history[] = ['role' => $i % 2 === 0 ? 'human' : 'assistant', 'content' => 'turn ' . $i];
		}
		$conversation = $this->conversation($history);

		$conversation->appendTurns([['role' => 'assistant', 'content' => 'newest']], 20);

		$stored = $conversation->getDecodedHistory();
		$this->assertCount(20, $stored);
		$this->assertSame(['role' => 'assistant', 'content' => 'newest'], $stored[19]);
	}

	/**
	 * A corrupt row should cost the user their context, not their next message.
	 */
	public function testUnreadableHistoryIsTreatedAsEmpty(): void {
		$conversation = new AgentConversation();
		$conversation->setHistory('not json at all');

		$conversation->appendTurns([['role' => 'human', 'content' => 'hello']], 20);

		$this->assertSame([['role' => 'human', 'content' => 'hello']], $conversation->getDecodedHistory());
	}

	/**
	 * An unwritten row reads as no turns, not as a decode failure the caller has
	 * to reason about — the initial value is deliberately not valid JSON.
	 */
	public function testAFreshConversationHasNoTurns(): void {
		$this->assertSame([], (new AgentConversation())->getDecodedHistory());
	}

	/**
	 * `QBMapper::insert()` writes only the fields `Entity::setter()` marked as
	 * updated, and the setter skips a value that already equals the property. An
	 * initial value of '[]' therefore dropped `history` from the INSERT of an
	 * empty conversation, which MySQL and MariaDB reject outright: Doctrine
	 * strips the declared default from every TEXT column before creating the
	 * table, so it ends up NOT NULL with nothing to fall back on. Postgres and
	 * SQLite kept the default and hid it, which is why it only ever failed in
	 * production.
	 */
	public function testStoringAnEmptyHistoryStillWritesTheColumn(): void {
		$conversation = new AgentConversation();

		$conversation->setDecodedHistory([]);

		$this->assertArrayHasKey(
			'history',
			$conversation->getUpdatedFields(),
			'an empty history must still be written, or MySQL rejects the insert',
		);
		$this->assertSame('[]', $conversation->getHistory());
	}

	/**
	 * Ids as they can arrive from task input or a stored row: a small id range
	 * so that repeats and more than ten distinct ids are common, digit strings
	 * with leading zeros or past PHP_INT_MAX, and things that are no id at all.
	 */
	public static function mixedIds(): Generator {
		return Generators::seq(Generators::frequency(
			[6, Generators::choose(-3, 14)],
			[3, Generators::map(static fn (int $n): string => (string)$n, Generators::choose(-3, 14))],
			[1, Generators::map(static fn (int $n): string => '00' . $n, Generators::choose(0, 14))],
			[1, Generators::elements('99999999999999999999', (string)PHP_INT_MAX, '12' . "\n", ' 12', '+12', '1e3', '0', '')],
			[1, PropertyGenerators::text()],
			[1, Generators::float()],
			[1, Generators::elements(null, true, false, [], [3], ['id' => 4])],
		));
	}

	/**
	 * The id a value stands for, or null: stated from the digits rather than
	 * through a cast, so the overflow of a long digit string is visible.
	 */
	private static function idOf(mixed $value): ?int {
		if (is_int($value)) {
			return $value > 0 ? $value : null;
		}
		if (!is_string($value) || $value === '' || strspn($value, '0123456789') !== strlen($value)) {
			return null;
		}
		$digits = ltrim($value, '0');
		$max = (string)PHP_INT_MAX;
		if ($digits === '' || strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
			return null;
		}
		return (int)$digits;
	}

	/**
	 * Whatever the input, the result is the last ten distinct ids in order of
	 * their last mention, and normalising it again changes nothing.
	 */
	public function testNormalisingKeepsTheTenMostRecentlyMentionedIds(): void {
		$this->forAll(self::mixedIds())->withMaxSize(40)->then(function (array $ids): void {
			$expected = [];
			foreach (array_reverse($ids) as $value) {
				$id = self::idOf($value);
				if ($id !== null && !in_array($id, $expected, true) && count($expected) < AgentConversation::MAX_FILES) {
					$expected[] = $id;
				}
			}
			$expected = array_reverse($expected);

			$normalised = AgentConversation::normaliseFileIds($ids);

			$this->assertSame($expected, $normalised);
			$this->assertSame($normalised, AgentConversation::normaliseFileIds($normalised));
		});
	}

	/** Whatever the stored column holds, reading it gives a list of distinct positive ids. */
	public function testReadingAnyStoredFileIdsNeverFails(): void {
		$this->forAll(Generators::oneOf(
			PropertyGenerators::text(),
			Generators::map(static fn (array $ids): string => json_encode($ids, JSON_THROW_ON_ERROR), self::mixedIds()),
		))->withMaxSize(40)->then(function (string $stored): void {
			$conversation = new AgentConversation();
			$conversation->setFileIds($stored);

			$ids = $conversation->getDecodedFileIds();

			$this->assertLessThanOrEqual(AgentConversation::MAX_FILES, count($ids));
			$this->assertSame(array_values(array_unique($ids)), $ids);
			foreach ($ids as $id) {
				$this->assertIsInt($id);
				$this->assertGreaterThan(0, $id);
			}
		});
	}

	/** Pinned: a digit string past PHP_INT_MAX used to saturate to it, a bogus id. */
	public function testADigitStringPastTheIntegerRangeIsNoFileId(): void {
		$this->assertSame([12], AgentConversation::normaliseFileIds(['99999999999999999999', '0012']));
	}
}
