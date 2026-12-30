<?php

declare(strict_types=1);

namespace OCA\Astrolabe\TaskProcessing;

use OCA\Astrolabe\AppInfo\Application;
use OCA\Astrolabe\Service\Assistant\AgentLoop;
use Psr\Log\LoggerInterface;

/**
 * The tool steps of one agent turn: the readable titles of the tools it
 * called, in call order, each once.
 *
 * They become the turn's final `sources`. With a report callback (Nextcloud
 * 35's intermediate output, only when the task prefers streaming), the whole
 * list so far is also reported when a call starts and again when it returns,
 * so that the 2-second DB throttle of `setTaskIntermediateOutput()` cannot hide
 * the last step from a client that polls.
 *
 * A report never changes the turn: one that throws or returns false is logged
 * once per turn, without the label, and the turn goes on as before.
 */
final class StepReporter {
	/** @var list<string> */
	private array $labels = [];
	private bool $failureLogged = false;

	private ?\Closure $report;

	/**
	 * @param callable|null $report Nextcloud's intermediate-output callback: takes the output array, returns false when the task is no longer running
	 */
	public function __construct(
		private LoggerInterface $logger,
		?callable $report = null,
	) {
		$this->report = $report === null ? null : \Closure::fromCallable($report);
	}

	/**
	 * One call of the turn, by its tool's readable title. {@see AgentLoop} calls
	 * it when the call starts and again when it returns (its second argument,
	 * not needed here: both report the whole list).
	 */
	public function step(string $label): void {
		if (!in_array($label, $this->labels, true)) {
			$this->labels[] = $label;
		}
		if ($this->report === null) {
			return;
		}
		try {
			/** @var mixed $accepted */
			$accepted = ($this->report)([
				'output' => '',
				// A JSON string: the Assistant JSON.parse()s the intermediate sources.
				'sources' => json_encode($this->labels, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
			]);
			if ($accepted === false) {
				// The task is no longer running. Whether to stop the loop is an open
				// question; for now the turn ends as it would have.
				$this->failed(null);
			}
		} catch (\Throwable $e) {
			$this->failed($e);
		}
	}

	/** @return list<string> */
	public function labels(): array {
		return $this->labels;
	}

	private function failed(?\Throwable $e): void {
		if ($this->failureLogged) {
			return;
		}
		$this->failureLogged = true;
		$this->logger->debug('Could not report the agent\'s tool steps; the turn goes on', [
			'error' => $e === null ? 'the task is no longer running' : $e::class,
			'app' => Application::APP_ID,
		]);
	}
}
