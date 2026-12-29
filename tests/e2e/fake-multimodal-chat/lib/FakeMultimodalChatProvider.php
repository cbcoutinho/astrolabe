<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AstrolabeE2eFakeChat;

/** The same fake model on `core:text2text:multimodal-chatwithtools`. */
class FakeMultimodalChatProvider extends FakeChatProvider {
	public function getId(): string {
		return 'astrolabe_e2e_fake_multimodal_chat';
	}

	public function getName(): string {
		return 'Astrolabe e2e fake multimodal chat';
	}

	public function getTaskTypeId(): string {
		return 'core:text2text:multimodal-chatwithtools';
	}

	public function process(?string $userId, array $input, callable $reportProgress): array {
		// The task type requires the key, also when the model returns no files.
		return parent::process($userId, $input, $reportProgress) + ['output_attachments' => []];
	}
}
