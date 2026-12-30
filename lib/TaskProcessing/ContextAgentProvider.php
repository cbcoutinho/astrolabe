<?php

declare(strict_types=1);

namespace OCA\Astrolabe\TaskProcessing;

use OCA\Astrolabe\AppInfo\Application;
use OCP\TaskProcessing\TaskTypes\ContextAgentInteraction;

/**
 * Serves `core:contextagent:interaction`, the Assistant's text agent chat.
 *
 * The Assistant offers agent mode at all only while this task type has a
 * provider, so it stays registered next to
 * {@see MultimodalContextAgentProvider}. The turn itself lives in
 * {@see AbstractContextAgentProvider}.
 *
 * Not final: {@see OptionsAwareContextAgentProvider} extends it on Nextcloud 35.
 *
 * @psalm-suppress UnusedClass — registered as a TaskProcessing provider.
 */
class ContextAgentProvider extends AbstractContextAgentProvider {
	#[\Override]
	public function getId(): string {
		return Application::APP_ID . ':contextagent';
	}

	#[\Override]
	public function getTaskTypeId(): string {
		return ContextAgentInteraction::ID;
	}

	#[\Override]
	protected function acceptsAttachments(): bool {
		return false;
	}
}
