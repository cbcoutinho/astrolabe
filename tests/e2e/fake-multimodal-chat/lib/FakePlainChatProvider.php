<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AstrolabeE2eFakeChat;

/**
 * The same fake model on `core:text2text:chat`. The Assistant shows its
 * "Chat with AI" entry only when a provider for this task type exists.
 */
class FakePlainChatProvider extends FakeChatProvider {
	public function getId(): string {
		return 'astrolabe_e2e_fake_plain_chat';
	}

	public function getName(): string {
		return 'Astrolabe e2e fake plain chat';
	}

	public function getTaskTypeId(): string {
		return 'core:text2text:chat';
	}
}
