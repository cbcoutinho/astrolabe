<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Service\Assistant;

use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use Psr\Log\LoggerInterface;

/**
 * What is left of the summary tier's scratch storage: the sweep that deletes
 * its leftovers.
 *
 * Image summaries staged rendered PDF pages in a hidden folder in each user's
 * storage, deleted when their task settled. The summary tier is gone (ADR-0001
 * §4), so nothing writes there any more. A task still queued when an instance
 * upgraded can leave a folder behind, and {@see \OCA\Astrolabe\BackgroundJob\SweepSummaryScratchJob}
 * removes it once it is a day old. Remove both in a later release.
 *
 * @psalm-suppress ClassMustBeFinal — kept non-final so it can be mocked, like the other Service classes.
 */
class ScratchImageStore {
	/** Where the summary tier staged its pages. */
	public const SCRATCH_DIR = '.astrolabe/summaries';

	/** @psalm-suppress PossiblyUnusedMethod — constructed via DI. */
	public function __construct(
		private IRootFolder $rootFolder,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Delete batches older than $maxAge seconds for one user.
	 */
	public function sweep(string $userId, int $maxAge): int {
		try {
			$userFolder = $this->rootFolder->getUserFolder($userId);
			if (!$userFolder->nodeExists(self::SCRATCH_DIR)) {
				return 0;
			}
			$root = $userFolder->get(self::SCRATCH_DIR);
			if (!$root instanceof Folder) {
				throw new NotFoundException('scratch root is not a folder');
			}
		} catch (\Throwable) {
			return 0;
		}

		$cutoff = time() - $maxAge;
		$removed = 0;
		foreach ($root->getDirectoryListing() as $node) {
			if ($node->getMTime() >= $cutoff) {
				continue;
			}
			try {
				$node->delete();
				$removed++;
			} catch (\Throwable $e) {
				$this->logger->warning('Could not sweep a summary scratch folder', [
					'exception' => $e,
					'user_id' => $userId,
				]);
			}
		}
		return $removed;
	}
}
