<?php

declare(strict_types=1);

namespace OCA\Astrolabe\TaskProcessing;

use OCP\TaskProcessing\ISynchronousOptionsAwareProvider;

/**
 * {@see MultimodalContextAgentProvider} on Nextcloud 35: the same provider and
 * ID, plus the agent's tool steps while it works ({@see OptionsAwareTurn},
 * which also names the Nextcloud change that streaming the answer text needs).
 *
 * Names a 35-only interface, so `Application` registers it only when that
 * interface exists, and loads it nowhere else.
 *
 * @psalm-suppress UnusedClass — registered as a TaskProcessing provider.
 */
final class OptionsAwareMultimodalContextAgentProvider extends MultimodalContextAgentProvider implements ISynchronousOptionsAwareProvider {
	use OptionsAwareTurn;
}
