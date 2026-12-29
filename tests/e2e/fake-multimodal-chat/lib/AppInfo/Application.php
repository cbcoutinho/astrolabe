<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AstrolabeE2eFakeChat\AppInfo;

use OCA\AstrolabeE2eFakeChat\FakeChatProvider;
use OCA\AstrolabeE2eFakeChat\FakeMultimodalChatProvider;
use OCA\AstrolabeE2eFakeChat\FakePlainChatProvider;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

/**
 * Test-only app for the e2e stack (Nextcloud 35 lane): fake chat models so the
 * Assistant's agent chat can run through Astrolabe without a real model.
 */
class Application extends App implements IBootstrap {
	public function __construct() {
		parent::__construct('astrolabe_e2e_fake_chat');
	}

	public function register(IRegistrationContext $context): void {
		$context->registerTaskProcessingProvider(FakeChatProvider::class);
		$context->registerTaskProcessingProvider(FakeMultimodalChatProvider::class);
		$context->registerTaskProcessingProvider(FakePlainChatProvider::class);
	}

	public function boot(IBootContext $context): void {
	}
}
