<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Service\Assistant;

/**
 * An agent turn could not be completed.
 *
 * Messages here reach the user in the Assistant chat, so they are written to be
 * read by one — what went wrong and, where possible, what to check.
 *
 * `userFacing` marks a message that came from the model provider's own
 * `userFacingErrorMessage` (an unsupported file type, a file too large): the
 * provider wrote it for the user, so the agent provider hands it on as a
 * `UserFacingProcessingException` and the Assistant shows it as is.
 */
final class AgentException extends \RuntimeException {
	public function __construct(
		string $message,
		?\Throwable $previous = null,
		private bool $userFacing = false,
	) {
		parent::__construct($message, 0, $previous);
	}

	public function isUserFacing(): bool {
		return $this->userFacing;
	}
}
