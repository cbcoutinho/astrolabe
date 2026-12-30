<?php

declare(strict_types=1);

namespace OCA\Astrolabe\TaskProcessing;

use OCA\Astrolabe\AppInfo\Application;

/**
 * Serves `core:contextagent:multimodal-interaction` (Nextcloud 35): the agent
 * chat with file attachments.
 *
 * Once this type has a provider, the Assistant sends every agent turn as it,
 * Confirm and Cancel included, with the newest message's files in
 * `input_attachments`. The turn is {@see AbstractContextAgentProvider}'s, the
 * same as the text type's; files make each model call of the turn a
 * `core:text2text:multimodal-chatwithtools` task.
 *
 * Only ID strings here, never the 35-only classes, so the file loads on
 * Nextcloud 33 and 34; `Application` registers it only where the task type
 * class exists. Not final: {@see OptionsAwareMultimodalContextAgentProvider}
 * extends it where the options-aware interface exists.
 *
 * @psalm-suppress UnusedClass — registered as a TaskProcessing provider.
 */
class MultimodalContextAgentProvider extends AbstractContextAgentProvider {
	/** `OCP\TaskProcessing\TaskTypes\MultimodalContextAgentInteraction::ID`. */
	public const TASK_TYPE_ID = 'core:contextagent:multimodal-interaction';

	/** The class whose presence means this Nextcloud has the task type. */
	public const TASK_TYPE_CLASS = 'OCP\TaskProcessing\TaskTypes\MultimodalContextAgentInteraction';

	#[\Override]
	public function getId(): string {
		return Application::APP_ID . ':contextagent-multimodal';
	}

	#[\Override]
	public function getTaskTypeId(): string {
		return self::TASK_TYPE_ID;
	}

	#[\Override]
	protected function acceptsAttachments(): bool {
		return true;
	}

	/**
	 * The task type's shape makes `output_attachments` mandatory, and Astrolabe
	 * generates no files, so every reply carries an empty list.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, list<string>|string>
	 */
	#[\Override]
	protected function turn(?string $userId, array $input, callable $reportProgress, ?callable $reportOutput): array {
		return parent::turn($userId, $input, $reportProgress, $reportOutput) + ['output_attachments' => []];
	}
}
