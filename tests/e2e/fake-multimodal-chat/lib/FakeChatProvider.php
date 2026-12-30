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
 *
 * A question containing "Search for: <words>." asks for nc_semantic_search
 * with those words as its query instead, when that tool is offered, so a
 * spec can get an answer whose Sources list cites a document it indexed.
 *
 * A question containing "List due cards." asks for deck_get_cards_by_due_date
 * when it is offered, and the answer to it lists one line per returned row:
 * its title and its `[[L<n>]]` marker. When no row carries a link_ref (a
 * server whose rows have no doc_type), the answer says "Fake model: no link
 * refs." instead.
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

	/** The phrase that asks for a semantic search with the given words. */
	private const SEARCH_PATTERN = '/Search for: ([A-Za-z0-9 ]+)\./';

	private const SEARCH_TOOL = 'nc_semantic_search';

	/** The phrase that asks for the due-date listing. */
	private const DUE_PHRASE = 'List due cards.';

	private const DUE_TOOL = 'deck_get_cards_by_due_date';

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
			if (str_contains($prompt, self::DUE_PHRASE)) {
				return ['output' => self::dueAnswer($prompt), 'tool_calls' => ''];
			}
		} else {
			$names = self::toolNames($input['tools'] ?? null);
			if (in_array(self::DUE_TOOL, $names, true) && str_contains($prompt, self::DUE_PHRASE)) {
				sleep(self::TOOL_WAIT_SECONDS);
				return ['output' => '', 'tool_calls' => json_encode([['id' => 'fake-1', 'name' => self::DUE_TOOL, 'args' => new \stdClass()]])];
			}
			if (in_array(self::SEARCH_TOOL, $names, true)
				&& preg_match_all(self::SEARCH_PATTERN, $prompt, $m) > 0) {
				sleep(self::TOOL_WAIT_SECONDS);
				$query = trim((string)end($m[1]));
				return ['output' => '', 'tool_calls' => json_encode([['id' => 'fake-1', 'name' => self::SEARCH_TOOL, 'args' => ['query' => $query]]])];
			}
			$tool = self::readTool($names);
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

	/** One line per row that carries a link_ref: its title, then its marker. */
	private static function dueAnswer(string $prompt): string {
		if (preg_match_all('/"link_ref":"(L\d+)"[^{}]*?"title":"((?:[^"\\\\]|\\\\.)*)"/', $prompt, $m, PREG_SET_ORDER) === 0) {
			return 'Fake model: no link refs.';
		}
		$lines = [];
		foreach ($m as $row) {
			$title = json_decode('"' . $row[2] . '"');
			$lines[] = '- ' . (is_string($title) ? $title : $row[2]) . ' [[' . $row[1] . ']]';
		}
		return "Fake model: due cards.\n\n" . implode("\n", $lines);
	}

	/**
	 * One offered tool to call: a listing or search tool when there is one, else
	 * the first. The e2e lanes give the agent read scopes only, so every
	 * offered tool reads.
	 *
	 * @param list<string> $names
	 */
	private static function readTool(array $names): ?string {
		foreach ($names as $name) {
			if (str_contains($name, 'list') || str_contains($name, 'search')) {
				return $name;
			}
		}
		return $names[0] ?? null;
	}

	/**
	 * The names of the offered tools.
	 *
	 * @return list<string>
	 */
	private static function toolNames(mixed $tools): array {
		$decoded = is_string($tools) ? json_decode($tools, true) : null;
		if (!is_array($decoded)) {
			return [];
		}
		$names = [];
		foreach ($decoded as $tool) {
			$name = is_array($tool) ? ($tool['function']['name'] ?? null) : null;
			if (is_string($name) && $name !== '') {
				$names[] = $name;
			}
		}
		return $names;
	}
}
