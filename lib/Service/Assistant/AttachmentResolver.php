<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Service\Assistant;

use OCA\Astrolabe\AppInfo\Application;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use Psr\Log\LoggerInterface;

/**
 * Decides which attached file ids the agent may hand to the model.
 *
 * Core already checks that the task's user has a mount of each file. This
 * check comes on top: an id is forwarded only if it resolves in the asking
 * user's own folder to a file they can read. Astrolabe never reads the content;
 * the model provider does.
 *
 * @psalm-suppress ClassMustBeFinal — kept non-final so it can be mocked in the
 *   provider unit tests, mirroring the other Service classes.
 */
class AttachmentResolver {
	/** @psalm-suppress PossiblyUnusedMethod — constructed via DI. */
	public function __construct(
		private IRootFolder $rootFolder,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Split ids into readable files and the rest. Names no path: the result
	 * holds ids only.
	 *
	 * @param list<int> $ids
	 * @return array{readable: list<int>, refused: list<int>}
	 */
	public function resolve(string $userId, array $ids): array {
		$readable = [];
		$refused = [];
		if ($ids === []) {
			return ['readable' => [], 'refused' => []];
		}
		try {
			$folder = $this->rootFolder->getUserFolder($userId);
		} catch (\Throwable $e) {
			$this->logger->warning('Could not open the user folder to check attachments', [
				'exception' => $e,
				'app' => Application::APP_ID,
			]);
			return ['readable' => [], 'refused' => $ids];
		}
		foreach ($ids as $id) {
			try {
				$node = $folder->getFirstNodeById($id);
				$ok = $node instanceof File && $node->isReadable();
			} catch (\Throwable) {
				$ok = false;
			}
			if ($ok) {
				$readable[] = $id;
			} else {
				$refused[] = $id;
			}
		}
		return ['readable' => $readable, 'refused' => $refused];
	}

	/**
	 * The `input_attachments` slot as file ids. Anything else in it is ignored.
	 *
	 * @param array<string, mixed> $input
	 * @return list<int>
	 */
	public static function fromInput(array $input): array {
		/** @var mixed $raw */
		$raw = $input['input_attachments'] ?? [];
		if ($raw instanceof File) {
			$raw = [$raw];
		}
		if (!is_array($raw)) {
			return [];
		}
		$ids = [];
		/** @var mixed $item */
		foreach ($raw as $item) {
			// Core hands a synchronous provider File objects for a file slot;
			// plain ids are accepted too.
			$ids[] = $item instanceof File ? $item->getId() : (is_int($item) || is_string($item) ? $item : null);
		}
		return \OCA\Astrolabe\Db\AgentConversation::normaliseFileIds($ids);
	}
}
