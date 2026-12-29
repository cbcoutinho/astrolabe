<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AstrolabeE2eFakeChat;

use OCP\Files\File;
use OCP\TaskProcessing\ISynchronousProvider;

/**
 * A deterministic `core:text2text:chatwithtools` model: it never calls a tool
 * and answers with a fixed sentence. The multimodal subclass also names each
 * attachment it was given, with its MIME type.
 */
class FakeChatProvider implements ISynchronousProvider {
	public function getId(): string {
		return 'astrolabe_e2e_fake_chat';
	}

	public function getName(): string {
		return 'Astrolabe e2e fake chat';
	}

	public function getTaskTypeId(): string {
		return 'core:text2text:chatwithtools';
	}

	public function getExpectedRuntime(): int {
		return 1;
	}

	public function getOptionalInputShape(): array {
		return [];
	}

	public function getOptionalOutputShape(): array {
		return [];
	}

	public function getInputShapeEnumValues(): array {
		return [];
	}

	public function getInputShapeDefaults(): array {
		return [];
	}

	public function getOptionalInputShapeEnumValues(): array {
		return [];
	}

	public function getOptionalInputShapeDefaults(): array {
		return [];
	}

	public function getOutputShapeEnumValues(): array {
		return [];
	}

	public function getOptionalOutputShapeEnumValues(): array {
		return [];
	}

	public function process(?string $userId, array $input, callable $reportProgress): array {
		$files = [];
		foreach ((array)($input['input_attachments'] ?? []) as $file) {
			if ($file instanceof File) {
				$files[] = $file->getName() . ' (' . $file->getMimeType() . ')';
			}
		}

		$output = $files === []
			? 'Fake model: no attachments.'
			: 'Fake model saw: ' . implode(', ', $files) . '.';

		return ['output' => $output, 'tool_calls' => ''];
	}
}
