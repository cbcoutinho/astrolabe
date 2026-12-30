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
	 * Refs issued this turn, across all tool calls ({@see prepare()}).
	 *
	 * @var array<string, array{title: string, url: string, doc_type: string, key: string, passage: bool}>
	 */
	private array $refs = [];

	/** @var array<string, true> refs whose rows the model read */
	private array $visibleRefs = [];

	/** @var array<string, true> citation keys linked on their own line, so not listed again */
	private array $inline = [];

	/** @var array<string, true> addresses this turn's rows carried */
	private array $known = [];

	/** @var list<string> tool results as the model read them, and the conversation */
	private array $seen = [];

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
	public function collect(string $toolName, string $toolResult, ?string $seen = null): void {
		$seen ??= $toolResult;
		$this->seen[] = $seen;

		// Refs the model can link: issued this turn, and present both in the
		// text it read and in the rows that text kept. A result byte-cut past
		// its rows ('' here) yields none.
		if ($toolResult !== '' && preg_match_all('/"link_ref":"(L\d+)"/', $seen, $m) > 0) {
			foreach ($m[1] as $ref) {
				if (!isset($this->refs[$ref]) || !str_contains($toolResult, '"link_ref":"' . $ref . '"')) {
					continue;
				}
				$this->visibleRefs[$ref] = true;
				$entry = $this->refs[$ref];
				if (!$entry['passage'] && !isset($this->citations[$entry['key']])) {
					// Listed under Sources only when the answer names it by title.
					$this->citations[$entry['key']] = [
						'title' => $entry['title'],
						'url' => $entry['url'],
						'doc_type' => $entry['doc_type'],
						'calibrated' => null,
						'top' => false,
					];
				}
			}
		}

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
			if (!is_array($row)) {
				continue;
			}
			// A row linked to its own `url` was handled above.
			/** @var mixed $ref */
			$ref = $row['link_ref'] ?? null;
			if (is_string($ref) && isset($this->refs[$ref]) && !$this->refs[$ref]['passage']) {
				continue;
			}
			if ($this->add($row, $toolName, $top)) {
				$top = false;
			}
		}
	}

	/**
	 * The user's message, the chat so far and the instructions the model was
	 * given (the Assistant's `user_instructions` and the tool guidance):
	 * addresses in them are ones the model may repeat as links
	 * ({@see keepKnownLinks()}). Memories are not passed here.
	 *
	 * @param list<array{role: string, content: string}> $history
	 * @param list<string> $instructions
	 */
	public function conversation(string $prompt, array $history, array $instructions = []): void {
		$this->seen[] = $prompt;
		foreach ($history as $turn) {
			$this->seen[] = $turn['content'];
		}
		foreach ($instructions as $text) {
			if ($text !== '') {
				$this->seen[] = $text;
			}
		}
	}

	/**
	 * A tool result as the model reads it: UTC times in the user's zone
	 * ({@see ToolResultTimes}) and a `link_ref` on each linkable row, in one
	 * decode. Text that is not JSON, or holds nothing to change, comes back
	 * byte for byte.
	 *
	 * A linkable row is an object, at any depth and under any key, with a
	 * non-empty `doc_type` and either an absolute http(s) `url` or a
	 * `chunk_index` and `id` (a search passage, linked through Astrolabe's own
	 * viewer). Its `link_ref` is its first key, so a byte-cut row keeps it;
	 * rows other than passages lose their `url`, which the model never needs.
	 */
	public function prepare(string $text, ?\DateTimeZone $zone): string {
		$times = $zone !== null && str_contains($text, 'Z"');
		$links = str_contains($text, '"doc_type"');
		if (!$times && !$links) {
			return $text;
		}
		try {
			/** @var mixed $decoded */
			$decoded = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return $text;
		}

		$changed = false;
		if ($zone !== null && $times) {
			$decoded = ToolResultTimes::localizeTree($decoded, $zone, $changed);
		}
		if ($links) {
			/** @var mixed $decoded */
			$decoded = $this->withRefs($decoded, $changed);
		}
		if (!$changed) {
			return $text;
		}
		$encoded = json_encode($decoded, ToolResultTimes::JSON_FLAGS);
		return $encoded === false ? $text : $encoded;
	}

	private function withRefs(mixed $value, bool &$changed): mixed {
		if (is_array($value)) {
			/** @var mixed $item */
			foreach ($value as $i => $item) {
				/** @psalm-var mixed */
				$value[$i] = $this->withRefs($item, $changed);
			}
			return $value;
		}
		if (!$value instanceof \stdClass) {
			return $value;
		}

		$properties = (array)$value;
		/** @var mixed $item */
		foreach ($properties as $key => $item) {
			/** @psalm-var mixed */
			$properties[$key] = $this->withRefs($item, $changed);
		}
		foreach (['url', 'file_url', 'app_url'] as $key) {
			$address = self::absoluteUrl($properties[$key] ?? null);
			if ($address !== null) {
				$this->known[$address] = true;
			}
		}

		$ref = $this->register($properties);
		if ($ref === null) {
			return (object)$properties;
		}
		$changed = true;
		unset($properties['link_ref']);
		if (!$this->refs[$ref]['passage']) {
			unset($properties['url']);
		}
		return (object)(['link_ref' => $ref] + $properties);
	}

	/**
	 * Issue a ref for a linkable row, or null when it is not one.
	 *
	 * @param array<array-key, mixed> $row
	 */
	private function register(array $row): ?string {
		/** @var mixed $docType */
		$docType = $row['doc_type'] ?? null;
		if (!is_string($docType) || $docType === '') {
			return null;
		}
		/** @var mixed $id */
		$id = $row['id'] ?? null;
		$passage = array_key_exists('chunk_index', $row) && is_scalar($id) && (string)$id !== '';
		$url = self::absoluteUrl($row['url'] ?? null);
		if (!$passage && $url === null) {
			return null;
		}

		$title = null;
		foreach (['title', 'name'] as $key) {
			/** @var mixed $raw */
			$raw = $row[$key] ?? null;
			if (is_string($raw) && trim($raw) !== '') {
				$title = trim($raw);
				break;
			}
		}

		if ($passage) {
			$title ??= sprintf('%s %s', $docType, (string)$id);
			$url = $this->urlGenerator->getAbsoluteURL($this->deepLink($row, $docType, (string)$id, $title));
			$key = $docType . ':' . (string)$id;
		} else {
			$title ??= self::TYPE_LABELS[$docType] ?? $docType;
			$key = $docType . ':' . $url;
		}
		$this->known[$url] = true;

		$ref = 'L' . (string)(count($this->refs) + 1);
		$this->refs[$ref] = ['title' => $title, 'url' => $url, 'doc_type' => $docType, 'key' => $key, 'passage' => $passage];
		return $ref;
	}

	/**
	 * An absolute http(s) URL, with the characters that would break a
	 * markdown link percent-encoded; null for anything else.
	 */
	private static function absoluteUrl(mixed $value): ?string {
		if (!is_string($value) || preg_match('#^https?://[^/\s?\#]+#i', trim($value)) !== 1) {
			return null;
		}
		return str_replace([' ', '(', ')'], ['%20', '%28', '%29'], trim($value));
	}

	/** Emphasis and quotes a title may be wrapped in, longest first. */
	private const TITLE_WRAPPERS = [
		['**', '**'], ['__', '__'], ['*', '*'], ['_', '_'], ['"', '"'], ["\u{201C}", "\u{201D}"], ["\u{2018}", "\u{2019}"],
	];

	/** Markdown link label: no unescaped brackets. */
	private const LABEL = '((?:[^\[\]\\\\\n]|\\\\.)*)';

	/**
	 * Replace each `[[L<n>]]` marker with the link of the row it names.
	 *
	 * Only a ref issued this turn whose row the model actually read is
	 * replaced: the item's title just before the marker becomes the link
	 * text (inside any emphasis or quotes around it), or, when the text there
	 * is not the title, the marker becomes a link labelled with the item's
	 * type. A marker written as a link target, `[label]([[L1]])` or
	 * `[label][[L1]]`, links its label. Every other marker is removed (a
	 * link-syntax one keeps its label). Code spans and fenced blocks are left
	 * as they are.
	 */
	public function renderMarkers(string $text): string {
		if (!str_contains($text, '[[')) {
			return $text;
		}
		return self::outsideCode($text, fn (string $part): string => $this->renderPart($part));
	}

	private function renderPart(string $text): string {
		$pattern = '/\[' . self::LABEL . '\](?:\(\s*\[\[(L\d+)\]\]\s*\)|\[\[(L\d+)\]\](?!\]))|[ \t]*\[\[(L\d+)\]\]/u';
		if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) < 1) {
			return $text;
		}
		$out = '';
		$pos = 0;
		foreach ($matches as $match) {
			[$whole, $offset] = $match[0];
			$before = substr($text, $pos, $offset - $pos);
			$pos = $offset + strlen((string)$whole);
			$label = $match[1][0] ?? null;
			$ref = (string)($match[2][0] ?? $match[3][0] ?? $match[4][0]);
			$entry = isset($this->visibleRefs[$ref]) ? ($this->refs[$ref] ?? null) : null;
			if ($label !== null) {
				if ($entry === null) {
					$out .= $before . $label;
					continue;
				}
				$this->inline[$entry['key']] = true;
				$out .= $before . sprintf('[%s](%s)', $label, $entry['url']);
				continue;
			}
			if ($entry === null) {
				$out .= $before;
				continue;
			}
			$this->inline[$entry['key']] = true;
			$out .= self::linkTitle($before, $entry);
		}
		return $out . substr($text, $pos);
	}

	/**
	 * The text before a marker with the item's title in it linked, inside
	 * emphasis or quotes when the title is wrapped in them; otherwise the
	 * text followed by a link labelled with the item's type.
	 *
	 * @param array{title: string, url: string, doc_type: string, key: string, passage: bool} $entry
	 */
	private static function linkTitle(string $before, array $entry): string {
		foreach (self::TITLE_WRAPPERS as [$open, $close]) {
			if (!str_ends_with($before, $close) || strlen($before) <= strlen($close)) {
				continue;
			}
			$inner = substr($before, 0, -strlen($close));
			$split = self::endsWithTitle($inner, $entry['title'], true);
			if ($split !== null && str_ends_with($split[0], $open)) {
				return $split[0] . sprintf('[%s](%s)', self::linkLabel($split[1]), $entry['url']) . $close;
			}
		}
		$split = self::endsWithTitle($before, $entry['title']);
		if ($split !== null) {
			return $split[0] . sprintf('[%s](%s)', self::linkLabel($split[1]), $entry['url']);
		}
		$label = self::TYPE_LABELS[$entry['doc_type']] ?? $entry['doc_type'];
		return $before . ' ' . sprintf('[%s](%s)', self::linkLabel($label), $entry['url']);
	}

	/**
	 * Apply a rewrite to the text outside fenced code blocks and code spans.
	 *
	 * @param callable(string): string $rewrite
	 */
	private static function outsideCode(string $text, callable $rewrite): string {
		$parts = preg_split('/(```.*?(?:```|\z)|`[^`\n]*`)/s', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
		if ($parts === false) {
			return $text;
		}
		foreach ($parts as $i => $part) {
			if ($i % 2 === 0) {
				$parts[$i] = $rewrite($part);
			}
		}
		return implode('', $parts);
	}

	/**
	 * Split text that ends with the title (with or without its extension,
	 * whitespace and case as {@see names()} ignores them) into what precedes
	 * it and the title as written; null when it does not end with it. A
	 * wrapped title may follow the `_` that opens its emphasis.
	 *
	 * @return array{0: string, 1: string}|null
	 */
	private static function endsWithTitle(string $text, string $title, bool $wrapped = false): ?array {
		$forms = [trim($title)];
		if (preg_match('/^(.+)\.[\p{L}\p{N}]{1,6}$/u', trim($title), $m) === 1) {
			$forms[] = trim($m[1]);
		}
		foreach ($forms as $form) {
			$words = preg_split('/\s+/u', $form, -1, PREG_SPLIT_NO_EMPTY);
			if ($words === false || $words === []) {
				continue;
			}
			$pattern = '/(?<![\p{L}\p{N}' . ($wrapped ? '' : '_') . '])(' . implode('\s+', array_map(static fn (string $w): string => preg_quote($w, '/'), $words)) . ')$/iu';
			if (preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE) === 1) {
				return [substr($text, 0, $m[1][1]), $m[1][0]];
			}
		}
		return null;
	}

	/** Characters a bare URL may be followed by that are markup or punctuation, not part of it. */
	private const URL_TRAILERS = ".,;:!?'\"*_|~\u{201D}\u{2019}\u{00BB}";

	/**
	 * Keep only links whose address the model was given this turn.
	 *
	 * Outside code, a markdown link, autolink or bare URL stays when its
	 * address is one a row carried, or appears word for word in a tool result
	 * the model read, the user's message, the chat so far or the instructions.
	 * Any other markdown link keeps only its label, and any other autolink or
	 * bare URL becomes a code span: still readable, no longer clickable.
	 * Markup or punctuation right after a bare URL stays outside it, unless a
	 * known address includes it.
	 */
	public function keepKnownLinks(string $text): string {
		return self::outsideCode($text, fn (string $part): string => preg_replace_callback(
			'/\[' . self::LABEL . '\]\(\s*((?:[^()\s]|\([^()\s]*\))*)(?:\s+(?:"[^"\n]*"|\'[^\'\n]*\'|\([^()\n]*\)))?\s*\)'
				. '|<(https?:\/\/[^>\s]+)>|https?:\/\/[^\s<>\[\]`()]+/iu',
			fn (array $m): string => $this->keepLink($m),
			$part,
		) ?? $part);
	}

	/** @param array<array-key, string> $m */
	private function keepLink(array $m): string {
		if (str_starts_with($m[0], '[')) {
			return $this->isKnown($m[2] ?? '') ? $m[0] : ($m[1] ?? '');
		}
		if (($m[3] ?? '') !== '') {
			return $this->isKnown($m[3]) ? $m[0] : '`' . $m[3] . '`';
		}
		// Longest known prefix first, so an address that really ends in one
		// of these characters keeps it.
		$url = $m[0];
		while ($url !== '') {
			if ($this->isKnown($url)) {
				return $url . substr($m[0], strlen($url));
			}
			$last = mb_substr($url, -1);
			if (!str_contains(self::URL_TRAILERS, $last)) {
				break;
			}
			$url = mb_substr($url, 0, -1);
		}
		$url = self::trimTrailers($m[0]);
		return '`' . $url . '`' . substr($m[0], strlen($url));
	}

	private static function trimTrailers(string $url): string {
		while ($url !== '' && str_contains(self::URL_TRAILERS, mb_substr($url, -1))) {
			$url = mb_substr($url, 0, -1);
		}
		return $url;
	}

	private function isKnown(string $address): bool {
		if ($address === '') {
			return false;
		}
		if (isset($this->known[$address])) {
			return true;
		}
		// Also as JSON writes it with escaped slashes.
		$escaped = str_replace('/', '\/', $address);
		foreach ($this->seen as $text) {
			if (str_contains($text, $address) || str_contains($text, $escaped)) {
				return true;
			}
		}
		return false;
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
		$named = array_filter($this->citations, static fn (array $c): bool => $answer !== '' && self::names($answer, $c['title']));
		// An entry linked on its own line is not listed again.
		$chosen = array_diff_key($named, $this->inline);
		if ($named !== []) {
			return self::labelled($chosen);
		}
		if ($chosen === []) {
			$chosen = array_filter($this->citations, static fn (array $c): bool => $c['calibrated'] !== null && $c['calibrated'] >= self::MIN_CALIBRATED_RELEVANCE);
		}
		if ($chosen === []) {
			$chosen = array_filter($this->citations, static fn (array $c): bool => $c['top']);
		}
		return self::labelled(array_diff_key($chosen, $this->inline));
	}

	/**
	 * @param array<string, array{title: string, url: string, doc_type: string, calibrated: ?float, top: bool}> $chosen
	 * @return list<array{title: string, url: string}>
	 */
	private static function labelled(array $chosen): array {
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
