<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Settings;

use OCA\Astrolabe\Settings\Admin;
use PHPUnit\Framework\TestCase;

/**
 * The agent's default scopes stay read-only. Write tools reach the agent only
 * when an admin adds write scopes on purpose.
 */
final class AdminAgentScopesTest extends TestCase {
	public function testTheDefaultAgentScopesAreReadScopesOnly(): void {
		$this->assertSame(
			'semantic.read files.read notes.read webdav.read calendar.read contacts.read deck.read collectives.read',
			Admin::DEFAULT_AGENT_SCOPES,
		);
		$this->assertContains('collectives.read', explode(' ', Admin::DEFAULT_AGENT_SCOPES));
		foreach (explode(' ', Admin::DEFAULT_AGENT_SCOPES) as $scope) {
			$this->assertStringEndsWith('.read', $scope);
		}
	}
}
