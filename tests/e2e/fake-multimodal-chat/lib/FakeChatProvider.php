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
 * A deterministic `core:text2text:chatwithtools` model. On the first call of
 * an agent turn it waits {@see self::TOOL_WAIT_SECONDS} seconds and asks for
 * one offered read tool (with no arguments); on the call that carries the
 * tool's results it waits {@see self::STEP_WAIT_SECONDS} seconds, so that a
 * client polling every 2 s sees the tool step, and answers with a fixed
 * sentence. The multimodal subclass also names each attachment it
 * was given, with its MIME type.
 */
class FakeChatProvider implements ISynchronousProvider {
	/** How long the answering call waits, so the tool step stays on screen. */
	public const STEP_WAIT_SECONDS = 5;

	/**
	 * How long the tool-asking call waits. Nextcloud stores a task's
	 * intermediate output at most once every 2 s after the task row's last
	 * update, and the agent task's row is updated when it starts running. A
	 * step reported sooner is pushed but never stored, so a client that polls
	 * (no notify_push) would not see it. Waiting here puts the step's first
	 * report past that window.
	 */
	public const TOOL_WAIT_SECONDS = 3;

	/** What Astrolabe's agent loop writes before the tool results it folds into the prompt. */
	private const TOOL_RESULTS_MARKER = 'Your tools returned the following';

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
		$prompt = is_string($input['input'] ?? null) ? $input['input'] : '';
		if (str_contains($prompt, self::TOOL_RESULTS_MARKER)) {
			sleep(self::STEP_WAIT_SECONDS);
		} else {
			$tool = self::readTool($input['tools'] ?? null);
			if ($tool !== null) {
				sleep(self::TOOL_WAIT_SECONDS);
				return ['output' => '', 'tool_calls' => json_encode([['id' => 'fake-1', 'name' => $tool, 'args' => new \stdClass()]])];
			}
		}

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

	/**
	 * One offered tool to call: a listing or search tool when there is one, else
	 * the first. The e2e lanes give the agent read scopes only, so every
	 * offered tool reads.
	 */
	private static function readTool(mixed $tools): ?string {
		$decoded = is_string($tools) ? json_decode($tools, true) : null;
		if (!is_array($decoded)) {
			return null;
		}
		$names = [];
		foreach ($decoded as $tool) {
			$name = is_array($tool) ? ($tool['function']['name'] ?? null) : null;
			if (is_string($name) && $name !== '') {
				$names[] = $name;
			}
		}
		foreach ($names as $name) {
			if (str_contains($name, 'list') || str_contains($name, 'search')) {
				return $name;
			}
		}
		return $names[0] ?? null;
	}
}
