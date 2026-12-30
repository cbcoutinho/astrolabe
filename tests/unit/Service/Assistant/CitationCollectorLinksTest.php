<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Service\Assistant;

use Eris\TestTrait;
use OCA\Astrolabe\Service\Assistant\AgentLoop;
use OCA\Astrolabe\Service\Assistant\CitationCollector;
use OCA\Astrolabe\Tests\Unit\PropertyGenerators;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Inline links for listed items: rows found by shape at any depth, a
 * `link_ref` handed to the model in place of the address, its `[[L<n>]]`
 * marker replaced by the row's own link, and links the model writes kept only
 * when it was given their address. All values here are invented.
 */
final class CitationCollectorLinksTest extends TestCase {
	use TestTrait;

	private function collector(): CitationCollector {
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')->willReturn('/apps/astrolabe/');
		$urlGenerator->method('getAbsoluteURL')
			->willReturnCallback(static fn (string $path): string => 'https://cloud.example' . $path);
		return new CitationCollector($urlGenerator);
	}

	/** @return array<string, mixed> */
	private static function card(int $id, string $title, ?string $url = 'default'): array {
		return [
			'id' => $id,
			'title' => $title,
			'duedate' => '2027-02-09T23:40:00Z',
			'doc_type' => 'deck_card',
			'url' => $url === 'default' ? 'https://cloud.example/apps/deck/card/' . $id : $url,
		];
	}

	/** Prepare, shorten and collect, as AgentLoop::invoke() does; returns the model's text. */
	private static function feed(CitationCollector $collector, string $tool, string $raw, ?\DateTimeZone $zone = null, int $limit = 8000): string {
		$text = $collector->prepare($raw, $zone);
		[$text, $citable] = AgentLoop::shorten($text, $limit);
		$collector->collect($tool, $citable, $text);
		return $text;
	}

	public function testRowsUnderCardsGetARefAsTheirFirstKeyAndLoseTheirUrl(): void {
		$collector = $this->collector();
		$text = self::feed($collector, 'deck_get_cards_by_due_date', json_encode(['cards' => [self::card(1, 'Pay rent'), self::card(2, 'Renew passport')]], JSON_THROW_ON_ERROR));

		$decoded = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
		$this->assertSame('link_ref', array_key_first($decoded['cards'][0]));
		$this->assertSame('L1', $decoded['cards'][0]['link_ref']);
		$this->assertSame('L2', $decoded['cards'][1]['link_ref']);
		$this->assertArrayNotHasKey('url', $decoded['cards'][0]);
	}

	public function testRefsAreUniqueAcrossToolCallsOfOneTurn(): void {
		$collector = $this->collector();
		$first = self::feed($collector, 'a', json_encode(['cards' => [self::card(1, 'A')]], JSON_THROW_ON_ERROR));
		$second = self::feed($collector, 'b', json_encode(['cards' => [self::card(2, 'B')]], JSON_THROW_ON_ERROR));

		$this->assertStringContainsString('"link_ref":"L1"', $first);
		$this->assertStringContainsString('"link_ref":"L2"', $second);
	}

	public function testFindsCardsNestedInABoardOverview(): void {
		$collector = $this->collector();
		$raw = json_encode(['board' => ['id' => 4, 'title' => 'Home'], 'stacks' => [
			['id' => 9, 'title' => 'To do', 'cards' => [self::card(5, 'Fix the tap')]],
		]], JSON_THROW_ON_ERROR);
		self::feed($collector, 'deck_get_board_overview', $raw);

		$this->assertSame('- [Fix the tap](https://cloud.example/apps/deck/card/5)', $collector->renderMarkers('- Fix the tap [[L1]]'));
	}

	public function testFindsFileRowsThatHaveAFileIdButNoId(): void {
		$collector = $this->collector();
		$raw = json_encode(['files' => [[
			'file_id' => 812,
			'name' => 'Invoice 2027.pdf',
			'doc_type' => 'file',
			'url' => 'https://cloud.example/f/812',
		]]], JSON_THROW_ON_ERROR);
		self::feed($collector, 'nc_webdav_list_directory', $raw);

		$this->assertSame('[Invoice 2027](https://cloud.example/f/812)', $collector->renderMarkers('Invoice 2027 [[L1]]'));
	}

	public function testEveryLineOfADueDateListGetsItsOwnLink(): void {
		$collector = $this->collector();
		self::feed($collector, 'deck_get_cards_by_due_date', json_encode(['cards' => [self::card(1, 'Pay rent'), self::card(2, 'Renew passport')]], JSON_THROW_ON_ERROR));

		$out = $collector->renderMarkers("- Pay rent [[L1]]\n- Renew passport [[L2]]");
		$this->assertSame("- [Pay rent](https://cloud.example/apps/deck/card/1)\n- [Renew passport](https://cloud.example/apps/deck/card/2)", $out);
	}

	public function testTwoCardsWithTheSameTitleGetTwoDifferentLinks(): void {
		$collector = $this->collector();
		self::feed($collector, 'deck_get_cards_by_due_date', json_encode(['cards' => [self::card(1, 'Water plants'), self::card(2, 'Water plants')]], JSON_THROW_ON_ERROR));

		$out = $collector->renderMarkers("- Water plants [[L1]]\n- Water plants [[L2]]");
		$this->assertStringContainsString('[Water plants](https://cloud.example/apps/deck/card/1)', $out);
		$this->assertStringContainsString('[Water plants](https://cloud.example/apps/deck/card/2)', $out);
	}

	public function testAMarkerAfterOtherTextBecomesALinkLabelledWithTheType(): void {
		$collector = $this->collector();
		self::feed($collector, 't', json_encode(['cards' => [self::card(1, 'Pay rent')]], JSON_THROW_ON_ERROR));

		$this->assertSame('- the rent one [card](https://cloud.example/apps/deck/card/1)', $collector->renderMarkers('- the rent one [[L1]]'));
	}

	public function testARowWithoutAUrlGetsNoRefAndNoLink(): void {
		$collector = $this->collector();
		$text = self::feed($collector, 't', json_encode(['cards' => [self::card(1, 'Pay rent', null)]], JSON_THROW_ON_ERROR));

		$this->assertStringNotContainsString('link_ref', $text);
		$this->assertSame('- Pay rent', $collector->renderMarkers('- Pay rent [[L1]]'));
	}

	public function testMarkersNeverIssuedOrForRowsCutByShortenAreRemoved(): void {
		$collector = $this->collector();
		$cards = [];
		for ($i = 1; $i <= 60; $i++) {
			$cards[] = self::card($i, sprintf('Card number %d with a long title to take room', $i));
		}
		$text = self::feed($collector, 'deck_get_cards_by_due_date', json_encode(['cards' => $cards], JSON_THROW_ON_ERROR), null, 2000);

		$this->assertStringContainsString('"link_ref":"L1"', $text);
		$this->assertStringNotContainsString('"link_ref":"L60"', $text);
		$out = $collector->renderMarkers("- Card number 60 with a long title to take room [[L60]]\n- Ghost [[L99]]");
		$this->assertSame("- Card number 60 with a long title to take room\n- Ghost", $out);
	}

	public function testACardsResultOverTheLimitIsCutByWholeRowsAndOnlyKeptRowsLink(): void {
		$collector = $this->collector();
		$cards = [];
		for ($i = 1; $i <= 80; $i++) {
			$cards[] = self::card($i, sprintf('Due card %d', $i)) + ['description' => str_repeat('x', 120)];
		}
		$raw = json_encode(['cards' => $cards], JSON_THROW_ON_ERROR);
		$this->assertGreaterThan(8000, strlen($raw));

		$text = self::feed($collector, 'deck_get_cards_by_due_date', $raw);

		$decoded = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
		$this->assertLessThanOrEqual(8000, strlen($text));
		$kept = count($decoded['cards']);
		$this->assertLessThan(80, $kept);
		$this->assertStringContainsString('cards left out', $decoded['truncated']);
		$this->assertStringContainsString('(https://cloud.example/apps/deck/card/1)', $collector->renderMarkers('Due card 1 [[L1]]'));
		$this->assertSame('Due card 80', $collector->renderMarkers('Due card 80 [[L80]]'));
	}

	public function testAPassageRowKeepsTheViewerLinkAndItsSourcesEntry(): void {
		$collector = $this->collector();
		$raw = json_encode(['results' => [[
			'id' => 78, 'doc_type' => 'note', 'title' => 'Cluster notes', 'chunk_index' => 2, 'url' => 'https://cloud.example/apps/notes/78',
		]]], JSON_THROW_ON_ERROR);
		$text = self::feed($collector, 'nc_semantic_search', $raw);

		$this->assertStringContainsString('"url":"https://cloud.example/apps/notes/78"', $text, 'passage rows keep their url');
		$collector->forAnswer('The cluster has three nodes.');
		$markdown = $collector->markdown();
		$this->assertStringContainsString('[Cluster notes](https://cloud.example/apps/astrolabe/?doc_type=note&doc_id=78', $markdown);
		$this->assertStringContainsString('chunk_index=2', $markdown);
	}

	public function testARowLinkedInlineIsNotListedUnderSources(): void {
		$collector = $this->collector();
		self::feed($collector, 't', json_encode(['cards' => [self::card(1, 'Pay rent')]], JSON_THROW_ON_ERROR));

		$answer = $collector->renderMarkers('- Pay rent [[L1]]');
		$collector->forAnswer($answer);
		$this->assertSame('', $collector->markdown());
	}

	public function testARowNamedByTitleWithoutAMarkerIsListed(): void {
		$collector = $this->collector();
		self::feed($collector, 't', json_encode(['cards' => [self::card(1, 'Pay rent'), self::card(2, 'Renew passport')]], JSON_THROW_ON_ERROR));

		$collector->forAnswer($collector->renderMarkers('Next is Pay rent.'));
		$this->assertSame("\n\n**Sources**\n- [Pay rent](https://cloud.example/apps/deck/card/1)", $collector->markdown());
	}

	public function testRowsWithoutADocTypeGetNoRefAndAreUncitable(): void {
		$collector = $this->collector();
		$raw = json_encode(['results' => [['file_id' => 3, 'name' => 'a.pdf', 'url' => 'https://cloud.example/f/3']]], JSON_THROW_ON_ERROR);
		$text = self::feed($collector, 'nc_webdav_find_by_type', $raw);

		$this->assertSame($raw, $text);
		$this->assertSame('a.pdf', $collector->renderMarkers('a.pdf [[L1]]'));
		$this->assertSame(['nc_webdav_find_by_type'], $collector->uncitableTools());
	}

	public function testTimesAreLocalisedAndRefsAddedInOneStep(): void {
		$collector = $this->collector();
		$text = $collector->prepare(json_encode(['cards' => [self::card(1, 'Pay rent')]], JSON_THROW_ON_ERROR), new \DateTimeZone('Europe/Berlin'));

		$decoded = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
		$this->assertSame('L1', $decoded['cards'][0]['link_ref']);
		$this->assertSame('Wednesday 10 February 2027, 00:40 (2027-02-10T00:40:00+01:00)', $decoded['cards'][0]['duedate']);
		$this->assertSame('not json "doc_type" 2027-02-09T23:40:00Z"', $collector->prepare('not json "doc_type" 2027-02-09T23:40:00Z"', new \DateTimeZone('Europe/Berlin')));
	}

	public function testAMarkdownLinkToAnUnknownAddressKeepsOnlyItsLabel(): void {
		$this->assertSame('See the guide.', $this->collector()->keepKnownLinks('See [the guide](https://made-up.example/guide).'));
	}

	public function testABareUnknownUrlBecomesACodeSpan(): void {
		$this->assertSame('Open `https://made-up.example/x`.', $this->collector()->keepKnownLinks('Open https://made-up.example/x.'));
	}

	public function testALinkToAnAddressARowCarriedStays(): void {
		$collector = $this->collector();
		self::feed($collector, 't', json_encode(['cards' => [self::card(1, 'Pay rent')]], JSON_THROW_ON_ERROR));

		$text = 'See [rent](https://cloud.example/apps/deck/card/1).';
		$this->assertSame($text, $collector->keepKnownLinks($text));
	}

	public function testAUrlInsideCodeStaysAsItIs(): void {
		$text = "Run `curl https://made-up.example/api` or\n```\nwget https://made-up.example/b\n```";
		$this->assertSame($text, $this->collector()->keepKnownLinks($text));
	}

	public function testAUrlQuotedFromAToolResultStaysALink(): void {
		$collector = $this->collector();
		self::feed($collector, 'nc_notes_get_note', json_encode(['id' => 4, 'content' => 'Start at https://wiki.example.org/team/onboarding today'], JSON_THROW_ON_ERROR));

		$text = 'The note points to https://wiki.example.org/team/onboarding.';
		$this->assertSame($text, $collector->keepKnownLinks($text));
	}

	public function testAUrlOnlyInTheUsersMessageStaysALink(): void {
		$collector = $this->collector();
		$collector->conversation('Summarise https://docs.example.net/page please', []);

		$text = 'About [that page](https://docs.example.net/page): it is short.';
		$this->assertSame($text, $collector->keepKnownLinks($text));
	}

	public function testALinkFromAnEarlierAnswerInTheChatStaysALink(): void {
		$collector = $this->collector();
		$collector->conversation('Give me that link again', [
			['role' => 'assistant', 'content' => 'Here: [Pay rent](https://cloud.example/apps/deck/card/1)'],
		]);

		$text = 'Again: [Pay rent](https://cloud.example/apps/deck/card/1)';
		$this->assertSame($text, $collector->keepKnownLinks($text));
	}

	/** A collector that issued L1 for the card "Pay rent" and read a tool result naming the wiki address. */
	private function withRentAndWiki(): CitationCollector {
		$collector = $this->collector();
		self::feed($collector, 'deck_get_cards_by_due_date', json_encode(['cards' => [self::card(1, 'Pay rent')]], JSON_THROW_ON_ERROR));
		self::feed($collector, 'nc_notes_get_note', json_encode(['id' => 9, 'content' => 'Read https://wiki.example.org/team first; also https://wiki.example.org/a*b.'], JSON_THROW_ON_ERROR));
		return $collector;
	}

	/** @return array<string, array{string, string}> */
	public static function bareUrlsNextToMarkup(): array {
		$known = 'https://wiki.example.org/team';
		$unknown = 'https://made-up.example/x';
		return [
			'known in bold' => ["**$known**", "**$known**"],
			'known in italics' => ["*$known*", "*$known*"],
			'known in a table cell' => ["|$known|", "|$known|"],
			'known in curly quotes' => ["\u{201C}$known\u{201D}", "\u{201C}$known\u{201D}"],
			'known before a full stop' => ["See $known.", "See $known."],
			'known address that ends in a star' => ['https://wiki.example.org/a*b', 'https://wiki.example.org/a*b'],
			'unknown in bold' => ["**$unknown**", "**`$unknown`**"],
			'unknown in italics' => ["*$unknown*", "*`$unknown`*"],
			'unknown in a table cell' => ["|$unknown|", "|`$unknown`|"],
			'unknown in curly quotes' => ["\u{201C}$unknown\u{201D}", "\u{201C}`$unknown`\u{201D}"],
		];
	}

	#[DataProvider('bareUrlsNextToMarkup')]
	public function testABareUrlNextToMarkupKeepsTheMarkupOutside(string $input, string $expected): void {
		$this->assertSame($expected, $this->withRentAndWiki()->keepKnownLinks($input));
	}

	/** @return array<string, array{string, string}> */
	public static function markersAfterTitles(): array {
		$link = '[Pay rent](https://cloud.example/apps/deck/card/1)';
		return [
			'bold' => ['- **Pay rent** [[L1]]', "- **$link**"],
			'bold with underscores' => ['- __Pay rent__ [[L1]]', "- __{$link}__"],
			'italics' => ['- *Pay rent* [[L1]]', "- *$link*"],
			'italics with an underscore' => ['- _Pay rent_ [[L1]]', "- _{$link}_"],
			'straight quotes' => ['- "Pay rent" [[L1]]', "- \"$link\""],
			'curly quotes' => ["- \u{201C}Pay rent\u{201D} [[L1]]", "- \u{201C}$link\u{201D}"],
			'single curly quotes' => ["- \u{2018}Pay rent\u{2019} [[L1]]", "- \u{2018}$link\u{2019}"],
			'text between keeps the type label' => ['- Pay rent (due today) [[L1]]', '- Pay rent (due today) [card](https://cloud.example/apps/deck/card/1)'],
			'marker as a link target' => ['- [Pay rent]([[L1]])', "- $link"],
			'marker as a reference' => ['- [Pay rent][[L1]]', "- $link"],
			'link target never issued' => ['- [Pay rent]([[L9]])', '- Pay rent'],
			'reference never issued' => ['- [Pay rent][[L9]]', '- Pay rent'],
			'marker in a code span' => ['Write `[[L1]]` after a name', 'Write `[[L1]]` after a name'],
			'marker in a fenced block' => ["```\nPay rent [[L1]]\n```", "```\nPay rent [[L1]]\n```"],
		];
	}

	#[DataProvider('markersAfterTitles')]
	public function testMarkersAfterWrappedTitlesAndInLinkSyntax(string $input, string $expected): void {
		$this->assertSame($expected, $this->withRentAndWiki()->renderMarkers($input));
	}

	public function testAMarkerInLinkSyntaxForARowCutByShortenKeepsOnlyItsLabel(): void {
		$collector = $this->collector();
		$cards = [];
		for ($i = 1; $i <= 80; $i++) {
			$cards[] = self::card($i, 'Card ' . $i);
		}
		self::feed($collector, 'deck_get_cards_by_due_date', json_encode(['cards' => $cards], JSON_THROW_ON_ERROR), null, 1000);

		$this->assertSame('- Card 80', $collector->renderMarkers('- [Card 80]([[L80]])'));
	}

	/** @return array<string, array{string, string}> */
	public static function unknownMarkdownLinks(): array {
		return [
			'parentheses in the address' => ['[w](https://bad.example/a_(b))', 'w'],
			'a title' => ['[w](https://bad.example "T")', 'w'],
			'a single-quoted title' => ["[w](https://bad.example 'T')", 'w'],
			'an empty target' => ['[w]()', 'w'],
			'an empty link' => ['a []() b', 'a  b'],
		];
	}

	#[DataProvider('unknownMarkdownLinks')]
	public function testAnUnknownMarkdownLinkKeepsOnlyItsLabel(string $input, string $expected): void {
		$this->assertSame($expected, $this->collector()->keepKnownLinks($input));
	}

	public function testAKnownLinkWithATitleStays(): void {
		$text = '[team](https://wiki.example.org/team "Team page")';
		$this->assertSame($text, $this->withRentAndWiki()->keepKnownLinks($text));
	}

	public function testNeitherFunctionThrowsOnAnyText(): void {
		$this->forAll(PropertyGenerators::text([...PropertyGenerators::AWKWARD, '[[L1]]', '[[L', 'https://', '<', '>', '|', "\u{201D}", 'Pay rent']))
			->then(function (string $text): void {
				$collector = $this->withRentAndWiki();
				$this->assertIsString($collector->keepKnownLinks($collector->renderMarkers($text)));
			});
	}

	public function testTextWithoutLinksOrMarkersComesBackUnchanged(): void {
		// No "(": so no "](" of a markdown link, and no "L" or "http" of a marker or URL.
		$this->forAll(PropertyGenerators::text(array_values(array_diff(PropertyGenerators::AWKWARD, ['(']))))
			->then(function (string $text): void {
				$collector = $this->withRentAndWiki();
				$this->assertSame($text, $collector->renderMarkers($text));
				$this->assertSame($text, $collector->keepKnownLinks($text));
			});
	}
}
