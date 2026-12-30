<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Service\Assistant;

use OCA\Astrolabe\AppInfo\Application;
use OCA\Astrolabe\Service\ChunkLink;
use OCP\IURLGenerator;

/**
 * Builds citations from what the tools actually returned.
 *
 * The alternative — asking the model to name its sources in prose — produces
 * text that reads like a citation but is unverifiable: nothing connects
 * "note #78" to a document that was really consulted, and a model that invents
 * one is indistinguishable from a model that read one. Everything here comes
 * from a tool's structured result, so a citation exists only if a document was
 * genuinely returned.
 *
 * Deep links reuse the query format the search page already opens, which is
 * the same one {@see \OCA\Astrolabe\Search\SemanticSearchProvider} emits for
 * Unified Search — so a citation lands on the passage, not merely the file.
 */
final class CitationCollector {
	/**
	 * Citations kept per turn. Enough to attribute an answer without turning the
	 * sources popover into a second search-results page.
	 */
	private const MAX_CITATIONS = 10;

	/**
	 * Lowest calibrated relevance listed when the answer names no document.
	 *
	 * Only `cross_encoder_calibrated` scores are probabilities (ADR-034 in
	 * nextcloud-mcp-server); fusion and uncalibrated scores only order rows,
	 * so no cut-off applies to them.
	 */
	public const MIN_CALIBRATED_RELEVANCE = 0.5;

	/** Short type words that tell apart listed entries sharing a title. */
	private const TYPE_LABELS = [
		'note' => 'note',
		'file' => 'file',
		'deck_card' => 'card',
		'collective_page' => 'page',
		'news_item' => 'news',
		'mail_message' => 'mail',
		'calendar' => 'event',
		'calendar_event' => 'event',
		'contact' => 'contact',
	];

	/**
	 * Every citable row the model saw, in the order first seen, keyed to dedupe.
	 * Which of them are listed is decided at the end of the turn ({@see listed()}).
	 *
	 * @var array<string, array{title: string, url: string, doc_type: string, calibrated: ?float, top: bool}>
	 */
	private array $citations = [];

	/** Search calls whose rows were collected, to find each call's top row. */
	private int $calls = 0;

	/** The final answer text, once known; null lists as for an answer naming nothing. */
	private ?string $answer = null;

	/**
	 * Tools that returned rows carrying no `doc_type`, and so could not be cited.
	 *
	 * Recorded rather than swallowed: an answer that quietly loses its citations
	 * looks the same as one that had no sources, and the difference matters.
	 *
	 * @var array<string, true>
	 */
	private array $uncitable = [];

	/**
	 * Constructed per agent turn, never shared.
	 *
	 * This is stateful, and a TaskProcessing worker is a long-running process
	 * serving many tasks: a container-shared instance would carry one user's
	 * citations into the next user's answer.
	 */
	public function __construct(
		private IURLGenerator $urlGenerator,
	) {
	}

	/**
	 * Harvest any documents named in a tool's result.
	 *
	 * Tool output is JSON in a text block, and its shape varies by tool, so this
	 * reads defensively: anything unrecognised yields no citations rather than an
	 * error. A tool that returns prose is simply not a source of citations.
	 *
	 * A row must carry its own `doc_type`. Deriving it from the tool name was
	 * tried and removed: it copies the server's tool taxonomy into this app,
	 * where it silently rots as tools are added or renamed, and a wrong guess
	 * produces a confident link into the wrong app. Tools that omit `doc_type`
	 * are simply not citable until they supply it — see the follow-up card
	 * against nextcloud-mcp-server.
	 */
	public function collect(string $toolName, string $toolResult): void {
		try {
			/** @var mixed $decoded */
			$decoded = json_decode($toolResult, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return;
		}

		if (!is_array($decoded)) {
			return;
		}

		// `results` is the semantic-search shape; `sources` is what the
		// answer-generating variant returns.
		/** @var mixed $rows */
		$rows = $decoded['results'] ?? $decoded['sources'] ?? null;
		if (!is_array($rows)) {
			return;
		}

		$this->calls++;
		$top = true;
		/** @var mixed $row */
		foreach ($rows as $row) {
			if (is_array($row) && $this->add($row, $toolName, $top)) {
				$top = false;
			}
		}
	}

	/**
	 * The final answer, which decides which candidates are listed.
	 *
	 * Candidates the answer names by title are listed. When it names none,
	 * calibrated candidates scoring at least {@see MIN_CALIBRATED_RELEVANCE}
	 * are; when there are none of those either, the top citable row of each
	 * search call is. So a turn that saw a citable row always lists one.
	 */
	public function forAnswer(string $answer): void {
		$this->answer = $answer;
	}

	/**
	 * The entries to list, each with its display title.
	 *
	 * @return list<array{title: string, url: string}>
	 */
	private function listed(): array {
		$answer = self::normalize($this->answer ?? '');
		$chosen = array_filter($this->citations, static fn (array $c): bool => $answer !== '' && self::names($answer, $c['title']));
		if ($chosen === []) {
			$chosen = array_filter($this->citations, static fn (array $c): bool => $c['calibrated'] !== null && $c['calibrated'] >= self::MIN_CALIBRATED_RELEVANCE);
		}
		if ($chosen === []) {
			$chosen = array_filter($this->citations, static fn (array $c): bool => $c['top']);
		}
		$chosen = array_slice(array_values($chosen), 0, self::MAX_CITATIONS);

		$counts = [];
		foreach ($chosen as $c) {
			$key = self::normalize($c['title']);
			$counts[$key] = ($counts[$key] ?? 0) + 1;
		}

		return array_map(static fn (array $c): array => [
			'title' => $counts[self::normalize($c['title'])] > 1
				? sprintf('%s (%s)', $c['title'], self::TYPE_LABELS[$c['doc_type']] ?? $c['doc_type'])
				: $c['title'],
			'url' => $c['url'],
		], $chosen);
	}

	/** Lower case, whitespace runs collapsed to one space, trimmed. */
	private static function normalize(string $text): string {
		return trim(mb_strtolower(preg_replace('/\s+/u', ' ', $text) ?? $text));
	}

	/**
	 * Whether the normalized answer names the title as whole words, with or
	 * without its file extension.
	 */
	private static function names(string $answer, string $title): bool {
		$title = self::normalize($title);
		$forms = [$title];
		if (preg_match('/^(.+)\.[\p{L}\p{N}]{1,6}$/u', $title, $m) === 1) {
			$forms[] = trim($m[1]);
		}
		foreach ($forms as $form) {
			if ($form === '') {
				continue;
			}
			$pattern = '/(?<![\p{L}\p{N}_])' . preg_quote($form, '/') . '(?![\p{L}\p{N}_])/u';
			if (preg_match($pattern, $answer) === 1) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Human-readable document names, for the Assistant's sources popover.
	 *
	 * Titles rather than tool names: the popover renders each entry as plain
	 * text, so "Kubernetes Cluster Architecture" tells the reader something and
	 * "nc_semantic_search" does not.
	 *
	 * @return list<string>
	 */
	public function titles(): array {
		return array_map(
			static fn (array $citation): string => $citation['title'],
			$this->listed(),
		);
	}

	/**
	 * Tools whose results could not be cited for want of a `doc_type`.
	 *
	 * @return list<string>
	 */
	public function uncitableTools(): array {
		return array_keys($this->uncitable);
	}

	/**
	 * A markdown list of links to append to the answer.
	 *
	 * This goes in the message body because that is the only place Assistant
	 * renders markdown — the sources popover interpolates plain text, so a link
	 * there would show as its own source.
	 */
	public function markdown(): string {
		$listed = $this->listed();
		if ($listed === []) {
			return '';
		}

		$lines = [];
		foreach ($listed as $citation) {
			$lines[] = sprintf('- [%s](%s)', self::linkLabel($citation['title']), $citation['url']);
		}

		return "\n\n**Sources**\n" . implode("\n", $lines);
	}

	/** Bare URL so Assistant's reference extraction turns it into the viewer widget. */
	private ?string $appLink = null;
	private bool $appLinkHasProposal = false;

	public function appLink(): ?string {
		return $this->appLink;
	}

	/**
	 * Record a successful open_document call as an MCP App viewer link (POC);
	 * {@see \OCA\Astrolabe\Reference\McpAppReferenceProvider} renders it.
	 *
	 * @param array<string, mixed> $args the tool call's arguments
	 * @param ?string $proposalId stored redact_text ({@see \OCA\Astrolabe\Service\McpApp\RedactionProposals}); the
	 *                            strings themselves never go into the link
	 */
	public function openApp(array $args, ?string $proposalId = null, ?string $view = null): void {
		$fileId = $args['file_id'] ?? null;
		// First open wins, except that a later open carrying a proposal replaces
		// one without: models often open first, then re-open with redact_text.
		if (!is_numeric($fileId) || ($this->appLink !== null && ($proposalId === null || $this->appLinkHasProposal))) {
			return;
		}
		$this->appLinkHasProposal = $proposalId !== null;
		$params = ['app_file_id' => (int)$fileId];
		if (is_numeric($args['chunk_index'] ?? null)) {
			$params['chunk_index'] = (int)$args['chunk_index'];
		}
		if ($proposalId !== null) {
			$params['proposal'] = $proposalId;
		}
		// A view other than the document viewer, e.g. a plugin's; the host
		// resolves its launch tool, so the link never names a tool.
		if ($view !== null) {
			$params['app_view'] = $view;
		}
		$this->appLink = $this->urlGenerator->getAbsoluteURL(
			$this->urlGenerator->linkToRoute(Application::APP_ID . '.page.index') . '?' . http_build_query($params),
		);
	}

	/**
	 * @param array<array-key, mixed> $row
	 * @param bool $top whether this is the first citable row of its search call
	 * @return bool whether the row was citable
	 */
	private function add(array $row, string $toolName, bool $top): bool {
		/** @var mixed $id */
		$id = $row['id'] ?? null;
		/** @var mixed $docType */
		$docType = $row['doc_type'] ?? null;
		if (($id === null || $id === '') || !is_string($docType) || $docType === '') {
			// Without both, the link would not resolve to anything. A tool that
			// omits doc_type yields no citation rather than a guessed one.
			$this->uncitable[$toolName] = true;
			return false;
		}

		/** @var mixed $rawTitle */
		$rawTitle = $row['title'] ?? null;
		$title = is_string($rawTitle) && trim($rawTitle) !== ''
			? trim($rawTitle)
			: sprintf('%s %s', $docType, (string)$id);

		/** @var mixed $relevance */
		$relevance = $row['relevance'] ?? null;
		$calibrated = ($row['relevance_source'] ?? null) === 'cross_encoder_calibrated' && (is_int($relevance) || is_float($relevance))
			? (float)$relevance
			: null;

		$key = $docType . ':' . (string)$id;
		if (isset($this->citations[$key])) {
			// Seen before: keep its first place, but remember the best evidence.
			$known = $this->citations[$key];
			$this->citations[$key]['top'] = $known['top'] || $top;
			if ($calibrated !== null && ($known['calibrated'] === null || $calibrated > $known['calibrated'])) {
				$this->citations[$key]['calibrated'] = $calibrated;
			}
			return true;
		}

		$this->citations[$key] = [
			'title' => $title,
			'url' => $this->urlGenerator->getAbsoluteURL($this->deepLink($row, $docType, (string)$id, $title)),
			'doc_type' => $docType,
			'calibrated' => $calibrated,
			'top' => $top,
		];
		return true;
	}

	/**
	 * @param array<array-key, mixed> $row
	 */
	private function deepLink(array $row, string $docType, string $id, string $title): string {
		$params = [
			'doc_type' => $docType,
			'doc_id' => $id,
			'title' => $title,
		];

		// Offsets are what let the viewer open at the passage rather than the top
		// of the document; they are absent from some tools, which is not an error.
		foreach (['chunk_start_offset' => 'chunk_start', 'chunk_end_offset' => 'chunk_end'] as $from => $to) {
			/** @var mixed $value */
			$value = $row[$from] ?? null;
			if (is_int($value) || (is_string($value) && $value !== '')) {
				$params[$to] = (string)$value;
			}
		}

		// The chunk's index next to its offsets, so the link opens focused on
		// servers that take offsets and on those that don't (ADR-0001 §3).
		$chunkIndex = ChunkLink::index($row['chunk_index'] ?? null);
		if ($chunkIndex !== null) {
			$params['chunk_index'] = (string)$chunkIndex;
		}

		// Identifiers the viewer's access check needs for non-file types.
		foreach (['path', 'page_number', 'board_id', 'mailbox_id'] as $key) {
			/** @var mixed $value */
			$value = $row[$key] ?? null;
			if (is_scalar($value) && (string)$value !== '') {
				$params[$key] = (string)$value;
			}
		}

		return $this->urlGenerator->linkToRoute(Application::APP_ID . '.page.index')
			. '?' . http_build_query($params);
	}

	/**
	 * Render a document title as the text of a one-line markdown link.
	 *
	 * Titles are file and note names, so they can hold anything: a `]` would end
	 * the link early, a trailing `\` would escape the link's own closing bracket,
	 * a backtick pair would open a code span across it, and a newline would end
	 * the list item mid-link. Whitespace runs collapse to one space, and the
	 * backslash is escaped along with the others so an escape never pairs with a
	 * character the title already had.
	 *
	 * This guards the link's structure only: `*`, `_` or `<` in a title can still
	 * render as emphasis or inline HTML inside the label, which is cosmetic.
	 */
	public static function linkLabel(string $title): string {
		return addcslashes(preg_replace('/\s+/', ' ', $title) ?? $title, '\\[]`');
	}
}
