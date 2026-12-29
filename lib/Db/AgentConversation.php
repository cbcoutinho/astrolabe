<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Db;

use OCP\AppFramework\Db\Entity;

/**
 * One agent conversation, addressed by an opaque token.
 *
 * @method string getToken()
 * @method void setToken(string $token)
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getHistory()
 * @method void setHistory(string $history)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 * @method int getRevision()
 * @method void setRevision(int $revision)
 * @method string|null getFileIds()
 * @method void setFileIds(?string $fileIds)
 *
 * @psalm-suppress PropertyNotSetInConstructor — Entity populates via setters.
 */
final class AgentConversation extends Entity {
	/** @psalm-suppress PossiblyUnusedProperty — read and written by QBMapper via the magic accessors. */
	protected string $token = '';
	/** @psalm-suppress PossiblyUnusedProperty — read and written by QBMapper via the magic accessors. */
	protected string $userId = '';
	/**
	 * Empty rather than '[]', so that setting it on a fresh row is a *change*.
	 *
	 * `Entity::setter()` returns early when the new value already equals the
	 * property, which leaves the field out of `getUpdatedFields()` and so out of
	 * the INSERT that `QBMapper` builds. A default of '[]' therefore made
	 * `AgentConversationMapper::start()` write a row with no `history` column at
	 * all — fine where the column carries a database default, but on MySQL and
	 * MariaDB it does not: Doctrine's `AbstractMySQLPlatform` nulls the default
	 * of every TEXT and BLOB column before emitting the DDL, so the default the
	 * migration declares never reaches the database. Under STRICT_TRANS_TABLES
	 * the insert then failed outright with "Field 'history' doesn't have a
	 * default value", and every Assistant chat turn died before reaching the
	 * agent. Keeping the initial value distinct from any value we would store
	 * means the column is always written explicitly.
	 *
	 * @psalm-suppress PossiblyUnusedProperty — read and written by QBMapper via the magic accessors.
	 */
	protected string $history = '';
	/** @psalm-suppress PossiblyUnusedProperty — read and written by QBMapper via the magic accessors. */
	protected int $updatedAt = 0;
	/** @psalm-suppress PossiblyUnusedProperty — read and written by QBMapper via the magic accessors. */
	protected int $revision = 0;
	/**
	 * JSON list of the file ids attached in this conversation, oldest first.
	 *
	 * @psalm-suppress PossiblyUnusedProperty — read and written by QBMapper via the magic accessors.
	 */
	protected ?string $fileIds = null;

	/** How many files a conversation remembers: integration_openai's per-task maximum. */
	public const MAX_FILES = 10;

	public function __construct() {
		$this->addType('token', 'string');
		$this->addType('userId', 'string');
		$this->addType('history', 'string');
		$this->addType('updatedAt', 'integer');
		$this->addType('revision', 'integer');
		$this->addType('fileIds', 'string');
	}

	/**
	 * The remembered file ids, or none if the column is empty or unreadable.
	 *
	 * @return list<int>
	 */
	public function getDecodedFileIds(): array {
		try {
			/** @var mixed $decoded */
			$decoded = json_decode($this->fileIds ?? '', true, 4, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return [];
		}
		return is_array($decoded) ? self::normaliseFileIds($decoded) : [];
	}

	/**
	 * @param list<int> $ids
	 */
	public function setDecodedFileIds(array $ids): void {
		$this->setFileIds(json_encode(self::normaliseFileIds($ids), JSON_THROW_ON_ERROR));
	}

	/**
	 * Positive integer ids, each once, in order of their last mention, at most
	 * {@see MAX_FILES} of them: the oldest go first.
	 *
	 * @param array<array-key, mixed> $ids
	 * @return list<int>
	 */
	public static function normaliseFileIds(array $ids): array {
		$kept = [];
		/** @var mixed $id */
		foreach ($ids as $id) {
			if (is_string($id) && ctype_digit($id)) {
				// A digit string past PHP_INT_MAX is no file id; a plain cast
				// would saturate it to PHP_INT_MAX.
				$id = filter_var(ltrim($id, '0'), FILTER_VALIDATE_INT);
			}
			if (!is_int($id) || $id <= 0) {
				continue;
			}
			// Mentioned again: it moves to the end, so it is the last to drop.
			unset($kept[$id]);
			$kept[$id] = $id;
		}
		return array_values(array_slice($kept, -self::MAX_FILES, null, true));
	}

	/**
	 * The stored turns, or an empty list if the column is unreadable.
	 *
	 * Decoding defensively rather than throwing: a corrupt row should cost the
	 * user their context, not their ability to send the next message. The same
	 * path covers the unwritten default above, which is not valid JSON.
	 *
	 * @return list<array{role: string, content: string}>
	 */
	public function getDecodedHistory(): array {
		try {
			/** @var mixed $decoded */
			$decoded = json_decode($this->history, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return [];
		}
		if (!is_array($decoded)) {
			return [];
		}

		$turns = [];
		/** @var mixed $turn */
		foreach ($decoded as $turn) {
			if (!is_array($turn)) {
				continue;
			}
			/** @var mixed $role */
			$role = $turn['role'] ?? null;
			/** @var mixed $content */
			$content = $turn['content'] ?? null;
			if (is_string($role) && is_string($content)) {
				$turns[] = ['role' => $role, 'content' => $content];
			}
		}
		return $turns;
	}

	/**
	 * @param list<array{role: string, content: string}> $turns
	 */
	public function setDecodedHistory(array $turns): void {
		$this->setHistory(json_encode($turns, JSON_THROW_ON_ERROR));
	}

	/**
	 * Add a turn to whatever this row already holds, keeping the last $keep.
	 *
	 * Appending rather than replacing is what makes the write safe to retry
	 * against a row someone else has since changed: re-reading and re-appending
	 * keeps both turns, where re-writing a history computed before their write
	 * would drop theirs.
	 *
	 * Trimming here bounds what is *stored*, mirroring the bound the agent loop
	 * applies to what it *sends*; without it the row grows forever even though
	 * only the tail is ever read.
	 *
	 * @param list<array{role: string, content: string}> $turns
	 */
	public function appendTurns(array $turns, int $keep): void {
		$this->setDecodedHistory(array_slice(
			[...$this->getDecodedHistory(), ...$turns],
			-$keep,
		));
	}
}
