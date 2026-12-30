<?php

declare(strict_types=1);

namespace OCA\Astrolabe\TaskProcessing;

use OCP\TaskProcessing\SynchronousProviderOptions;

/**
 * The Nextcloud 35 `process()`: reports the turn's tool steps as intermediate
 * output when the task prefers streaming (the Assistant's chat does).
 *
 * Only the tool steps, not the answer text. Each model call of the turn is an
 * inner task run with `IManager::runTask()`, and Nextcloud gives the caller of
 * `runTask()` no way to receive that task's partial output: no callback
 * parameter and no event. Streaming the answer therefore needs a Nextcloud
 * change, for example `runTask()` accepting a `SynchronousProviderOptions` or an
 * intermediate-output callback, or an event fired by
 * `setTaskIntermediateOutput()`. Until then `preferStreaming` is not set on the
 * inner tasks.
 *
 * Used only by classes that are loaded on Nextcloud 35, since it names
 * `SynchronousProviderOptions`.
 */
trait OptionsAwareTurn {
	/**
	 * @param array<string, mixed> $input
	 * @return array<string, list<string>|string>
	 * @throws \OCP\TaskProcessing\Exception\ProcessingException
	 */
	#[\Override]
	public function process(?string $userId, array $input, callable $reportProgress, SynchronousProviderOptions $options = new SynchronousProviderOptions()): array {
		return $this->turn(
			$userId,
			$input,
			$reportProgress,
			$options->getPreferStreaming() ? $options->getReportIntermediateOutput() : null,
		);
	}
}
