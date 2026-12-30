<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Service\Assistant;

use Eris\Generators;
use Eris\TestTrait;
use OCA\Astrolabe\Service\Assistant\CitationCollector;
use OCA\Astrolabe\Tests\Unit\PropertyGenerators;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Citations exist to be checkable. A model can write "Source: note #78" whether
 * or not it read anything, so these tests pin that a citation appears only when
 * a tool genuinely returned that document, and that its link resolves to the
 * passage rather than merely the app.
 */
final class CitationCollectorTest extends TestCase {
	use TestTrait;

	private function collector(): CitationCollector {
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')->willReturn('/apps/astrolabe/');
		$urlGenerator->method('getAbsoluteURL')
			->willReturnCallback(static fn (string $path): string => 'https://cloud.example' . $path);
		return new CitationCollector($urlGenerator);
	}

	private function searchResult(array ...$rows): string {
		return json_encode(['success' => true, 'results' => $rows], JSON_THROW_ON_ERROR);
	}

	public function testCitesADocumentReturnedByASearch(): void {
		$collector = $this->collector();
		$collector->collect('nc_semantic_search', $this->searchResult([
			'id' => 78,
			'doc_type' => 'note',
			'title' => 'Kubernetes Cluster Architecture',
			'chunk_start_offset' => 120,
			'chunk_end_offset' => 460,
		]));

		$this->assertSame(['Kubernetes Cluster Architecture'], $collector->titles());

		$markdown = $collector->markdown();
		$this->assertStringContainsString('[Kubernetes Cluster Architecture](', $markdown);
		$this->assertStringContainsString('doc_id=78', $markdown);
		$this->assertStringContainsString('doc_type=note', $markdown);
		// The offsets are what open the viewer at the passage rather than the top.
		$this->assertStringContainsString('chunk_start=120', $markdown);
		$this->assertStringContainsString('chunk_end=460', $markdown);
	}

	public function testACitationCarriesTheChunkIndexNextToTheOffsets(): void {
		$collector = $this->collector();
		$collector->collect('nc_semantic_search', $this->searchResult([
			'id' => 42,
			'doc_type' => 'file',
			'title' => 'Report',
			'chunk_index' => 3,
			'chunk_start_offset' => 120,
			'chunk_end_offset' => 460,
		], [
			'id' => 43,
			'doc_type' => 'file',
			'title' => 'Other',
			'chunk_index' => -1,
			'chunk_start_offset' => 0,
			'chunk_end_offset' => 9,
		]));
		$collector->forAnswer('Report and Other both say so.');

		$markdown = $collector->markdown();
		// Focused on servers either side of offset support (ADR-0001 §3).
		$this->assertMatchesRegularExpression('/doc_id=42[^)]*chunk_index=3(?![0-9])/', $markdown);
		$this->assertStringContainsString('chunk_start=120', $markdown);
		// An index the page would not accept is left out, not passed on.
		$this->assertDoesNotMatchRegularExpression('/doc_id=43[^)]*chunk_index/', $markdown);
	}

	/**
	 * The whole point: prose from the model is not a citation. Only a structured
	 * tool result produces one.
	 */
	public function testProseYieldsNoCitations(): void {
		$collector = $this->collector();
		$collector->collect('nc_semantic_search', 'According to your note "Kubernetes Cluster Architecture" (note #78), ...');

		$this->assertSame([], $collector->titles());
		$this->assertSame('', $collector->markdown());
	}

	public function testAlsoReadsTheAnswerToolsSourcesShape(): void {
		$collector = $this->collector();
		$collector->collect('nc_semantic_search_answer', json_encode([
			'generated_answer' => 'It uses Cilium.',
			'sources' => [['id' => 78, 'doc_type' => 'note', 'title' => 'Kubernetes Cluster Architecture']],
		], JSON_THROW_ON_ERROR));

		$this->assertSame(['Kubernetes Cluster Architecture'], $collector->titles());
	}

	public function testTheSameDocumentIsCitedOnceAcrossSeveralResults(): void {
		$collector = $this->collector();
		$row = ['id' => 78, 'doc_type' => 'note', 'title' => 'Kubernetes Cluster Architecture'];
		$collector->collect('nc_semantic_search', $this->searchResult($row, $row));
		$collector->collect('nc_semantic_search', $this->searchResult($row));

		$this->assertCount(1, $collector->titles());
	}

	public function testDistinguishesDocumentsThatShareAnIdAcrossTypes(): void {
		$collector = $this->collector();
		$collector->collect('nc_semantic_search', $this->searchResult(
			['id' => 78, 'doc_type' => 'note', 'title' => 'A note'],
			['id' => 78, 'doc_type' => 'file', 'title' => 'A file'],
		));
		$collector->forAnswer('See A note and A file.');

		$this->assertSame(['A note', 'A file'], $collector->titles());
	}

	/**
	 * A row that cannot produce a working link is worse than no citation: it
	 * looks authoritative and goes nowhere.
	 *
	 * @dataProvider unlinkableRows
	 */
	public function testSkipsRowsThatCannotBeLinked(array $row): void {
		$collector = $this->collector();
		$collector->collect('nc_semantic_search', $this->searchResult($row));

		$this->assertSame([], $collector->titles());
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function unlinkableRows(): array {
		return [
			'no id' => [['doc_type' => 'note', 'title' => 'Untethered']],
			// nc_semantic_search rows always carry their own type, so a row without
			// one is malformed rather than inferable.
			'no doc_type' => [['id' => 78, 'title' => 'Untethered']],
			'empty doc_type' => [['id' => 78, 'doc_type' => '', 'title' => 'Untethered']],
			'empty id' => [['id' => '', 'doc_type' => 'note', 'title' => 'Untethered']],
		];
	}

	/**
	 * Deriving the type from the tool name was tried and removed: it copies the
	 * server's tool taxonomy into this app, where it rots as tools change, and a
	 * wrong guess links confidently into the wrong app. Tools must supply
	 * doc_type; until they do, their results are not citable.
	 */
	public function testARowWithoutADocTypeIsNotCitedEvenWhenTheToolImpliesOne(): void {
		$collector = $this->collector();
		$collector->collect('nc_notes_search_notes', $this->searchResult([
			'id' => 78,
			'title' => 'Kubernetes Cluster Architecture',
		]));

		$this->assertSame([], $collector->titles());
	}

	/**
	 * The gap has to be visible: an answer that quietly loses its citations is
	 * indistinguishable from one that had no sources.
	 */
	public function testReportsWhichToolsCouldNotBeCited(): void {
		$collector = $this->collector();
		$collector->collect('nc_notes_search_notes', $this->searchResult(['id' => 78, 'title' => 'A note']));
		$collector->collect('nc_semantic_search', $this->searchResult([
			'id' => 9, 'doc_type' => 'file', 'title' => 'A file',
		]));

		$this->assertSame(['nc_notes_search_notes'], $collector->uncitableTools());
		$this->assertSame(['A file'], $collector->titles());
	}

	public function testReportsNothingWhenEveryRowWasCitable(): void {
		$collector = $this->collector();
		$collector->collect('nc_semantic_search', $this->searchResult([
			'id' => 9, 'doc_type' => 'file', 'title' => 'A file',
		]));

		$this->assertSame([], $collector->uncitableTools());
	}

	public function testFallsBackToAnIdentifierWhenATitleIsMissing(): void {
		$collector = $this->collector();
		$collector->collect('nc_semantic_search', $this->searchResult(['id' => 78, 'doc_type' => 'note']));

		$this->assertSame(['note 78'], $collector->titles());
	}

	/**
	 * A bracket in a filename would otherwise terminate the markdown link early
	 * and leave a broken URL in the answer.
	 */
	public function testEscapesBracketsInTitles(): void {
		$collector = $this->collector();
		$collector->collect('nc_semantic_search', $this->searchResult([
			'id' => 9,
			'doc_type' => 'file',
			'title' => 'Report [final]',
		]));

		$this->assertStringContainsString('[Report \[final\]](', $collector->markdown());
	}

	/**
	 * A title ending in a backslash used to escape the link's own closing
	 * bracket, and a newline split the list item: found by the property below.
	 */
	public function testABackslashOrNewlineInATitleCannotBreakTheLink(): void {
		$this->assertSame('Q3 \\\\', CitationCollector::linkLabel('Q3 \\'));
		$this->assertSame('first second', CitationCollector::linkLabel("first\r\nsecond"));
	}

	/**
	 * For any title, the label holds no character that could end the link or
	 * the line, and reading its escapes back yields the title.
	 */
	public function testLinkLabelIsInertAndLossless(): void {
		$this->forAll(PropertyGenerators::text())
			->then(function (string $title): void {
				$label = CitationCollector::linkLabel($title);

				$unescaped = preg_replace('/\\\\(.)/s', '$1', $label);
				$this->assertSame(preg_replace('/\s+/', ' ', $title), $unescaped);

				$bare = preg_replace('/\\\\./s', '', $label);
				$this->assertSame(0, preg_match('/[\\\\\[\]`\r\n]/', $bare), "unescaped special in: $label");
			});
	}

	public function testCapsTheNumberOfCitations(): void {
		$collector = $this->collector();
		$rows = [];
		for ($i = 1; $i <= 40; $i++) {
			$rows[] = ['id' => $i, 'doc_type' => 'note', 'title' => 'Note ' . $i];
		}
		$collector->collect('nc_semantic_search', $this->searchResult(...$rows));
		// The cap applies to what is listed, here every candidate by name.
		$collector->forAnswer(implode(', ', array_column($rows, 'title')));

		$this->assertCount(10, $collector->titles());
	}

	/**
	 * For any text at all, collecting never throws and cites nothing it cannot
	 * read. Random text never forms a valid result document; the structured
	 * side is the next property.
	 */
	public function testToleratesAnyText(): void {
		$this->forAll(PropertyGenerators::text([...PropertyGenerators::AWKWARD, "\xff"]))->then(function (string $raw): void {
			$collector = $this->collector();
			$collector->collect('nc_semantic_search', $raw);
			$this->assertSame([], $collector->titles());
		});
	}

	/**
	 * Valid JSON in every shape but the one it reads (a scalar, an object
	 * without `results`/`sources`, either key holding a scalar or a list of
	 * scalars) yields no citations.
	 */
	public function testCitesNothingFromJsonWithoutResultRows(): void {
		$scalar = Generators::oneOf(PropertyGenerators::text(), Generators::int(), Generators::bool(), Generators::constant(null));
		$otherKey = Generators::suchThat(
			static fn (string $k): bool => !in_array($k, ['results', 'sources'], true) && !is_numeric($k),
			PropertyGenerators::text(),
		);
		$document = Generators::oneOf(
			$scalar,
			Generators::map(static fn (array $t): array => [$t[0] => $t[1]], Generators::tuple($otherKey, $scalar)),
			Generators::map(
				static fn (array $t): array => [$t[0] => $t[1]],
				Generators::tuple(Generators::elements('results', 'sources'), Generators::oneOf($scalar, Generators::seq($scalar))),
			),
		);
		$this->forAll($document)->withMaxSize(10)->then(function (mixed $document): void {
			$collector = $this->collector();
			$collector->collect('nc_semantic_search', json_encode($document, JSON_THROW_ON_ERROR));
			$this->assertSame([], $collector->titles(), json_encode($document, JSON_THROW_ON_ERROR));
		});
	}

	private function threeCandidates(): CitationCollector {
		$collector = $this->collector();
		$collector->collect('nc_semantic_search', $this->searchResult(
			['id' => 1, 'doc_type' => 'note', 'title' => 'Garden watering schedule'],
			['id' => 2, 'doc_type' => 'file', 'title' => 'Quarterly report.pdf'],
			['id' => 3, 'doc_type' => 'deck_card', 'title' => 'Order new seeds'],
		));
		return $collector;
	}

	public function testListsOnlyTheCandidateTheAnswerNames(): void {
		$collector = $this->threeCandidates();
		$collector->forAnswer('Water twice a week, as the Garden watering schedule says.');

		$this->assertSame(['Garden watering schedule'], $collector->titles());
	}

	public function testNamingMatchesCaseInsensitivelyAcrossWhitespace(): void {
		$collector = $this->threeCandidates();
		$collector->forAnswer("See ORDER  NEW\nseeds.");

		$this->assertSame(['Order new seeds'], $collector->titles());
	}

	public function testAFileIsNamedWithoutItsExtension(): void {
		$collector = $this->threeCandidates();
		$collector->forAnswer('The Quarterly report shows growth.');

		$this->assertSame(['Quarterly report.pdf'], $collector->titles());
	}

	public function testATitleInsideAnotherWordIsNotANaming(): void {
		$collector = $this->collector();
		$collector->collect('nc_semantic_search', $this->searchResult(
			['id' => 1, 'doc_type' => 'note', 'title' => 'Plan'],
			['id' => 2, 'doc_type' => 'note', 'title' => 'Budget'],
		));
		$collector->forAnswer('The Budget covers the planning phase.');

		$this->assertSame(['Budget'], $collector->titles());
	}

	public function testWithoutANamingCalibratedCandidatesAtTheCutOffAreListed(): void {
		$collector = $this->collector();
		$collector->collect('nc_semantic_search', $this->searchResult(
			['id' => 1, 'doc_type' => 'note', 'title' => 'Low', 'relevance' => 0.2, 'relevance_source' => 'cross_encoder_calibrated'],
			['id' => 2, 'doc_type' => 'note', 'title' => 'High', 'relevance' => 0.9, 'relevance_source' => 'cross_encoder_calibrated'],
			['id' => 3, 'doc_type' => 'note', 'title' => 'Edge', 'relevance' => 0.5, 'relevance_source' => 'cross_encoder_calibrated'],
			['id' => 4, 'doc_type' => 'note', 'title' => 'Under', 'relevance' => 0.49, 'relevance_source' => 'cross_encoder_calibrated'],
		));
		$collector->forAnswer('Nothing named here.');

		$this->assertSame(['High', 'Edge'], $collector->titles());
	}

	/** @return array<string, array{array<string, mixed>, string}> */
	public static function uncalibratedScores(): array {
		return [
			'fusion_ordinal' => [['relevance' => 0.95, 'relevance_source' => 'fusion_ordinal'], 'results'],
			'uncalibrated' => [['relevance' => 0.95, 'relevance_source' => 'uncalibrated'], 'results'],
			'no relevance (sources)' => [[], 'sources'],
			'calibrated, all below the cut' => [['relevance' => 0.3, 'relevance_source' => 'cross_encoder_calibrated'], 'results'],
		];
	}

	/** @param array<string, mixed> $score */
	#[DataProvider('uncalibratedScores')]
	public function testWithoutANamingOrACalibratedHitEachSearchsTopRowIsListed(array $score, string $key): void {
		$collector = $this->collector();
		foreach ([['First top', 'First second'], ['Second top', 'Second second']] as $call => $titles) {
			$rows = [];
			foreach ($titles as $i => $title) {
				$rows[] = ['id' => $call * 10 + $i, 'doc_type' => 'note', 'title' => $title] + $score;
			}
			$collector->collect('nc_semantic_search', json_encode([$key => $rows], JSON_THROW_ON_ERROR));
		}
		$collector->forAnswer('An answer naming nothing.');

		$this->assertSame(['First top', 'Second top'], $collector->titles());
	}

	public function testSourcesSharingATitleCarryTheirType(): void {
		$collector = $this->collector();
		$collector->collect('nc_semantic_search', $this->searchResult(
			['id' => 1, 'doc_type' => 'collective_page', 'title' => 'Release plan'],
			['id' => 2, 'doc_type' => 'deck_card', 'title' => 'Release plan'],
			['id' => 3, 'doc_type' => 'note', 'title' => 'Launch checklist'],
		));
		$collector->forAnswer('The Release plan and the Launch checklist agree.');

		$this->assertSame(['Release plan (page)', 'Release plan (card)', 'Launch checklist'], $collector->titles());
		$markdown = $collector->markdown();
		$this->assertStringContainsString('[Release plan (page)](', $markdown);
		$this->assertStringContainsString('[Release plan (card)](', $markdown);
		$this->assertStringContainsString('[Launch checklist](', $markdown);
	}

	public function testCarriesAccessIdentifiersIntoTheLink(): void {
		$collector = $this->collector();
		$collector->collect('nc_semantic_search', $this->searchResult([
			'id' => 12,
			'doc_type' => 'deck_card',
			'title' => 'Ship the agent',
			'board_id' => 5,
		]));

		// The viewer re-checks access using these before showing anything.
		$this->assertStringContainsString('board_id=5', $collector->markdown());
	}
}
