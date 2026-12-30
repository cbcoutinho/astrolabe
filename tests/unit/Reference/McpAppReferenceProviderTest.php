<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Reference;

use Eris\Generators;
use Eris\TestTrait;
use OCA\Astrolabe\Reference\McpAppReferenceProvider;
use OCA\Astrolabe\Tests\Unit\PropertyGenerators;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

/**
 * Which links become the viewer widget, that only well-formed ids reach the
 * rich object, and that every other Astrolabe link is claimed and resolves to
 * no preview at all.
 */
final class McpAppReferenceProviderTest extends TestCase {
	use TestTrait;

	private McpAppReferenceProvider $provider;

	protected function setUp(): void {
		parent::setUp();
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('getAbsoluteURL')->willReturn('https://cloud.example/');
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => vsprintf($text, $params));
		$this->provider = new McpAppReferenceProvider($urlGenerator, $l10n);
	}

	public function testResolvesAViewerLinkToItsIds(): void {
		$url = 'https://cloud.example/index.php/apps/astrolabe/?app_file_id=42&chunk_index=3&proposal=abcdefghijklmnopqrstuvwx';

		$this->assertTrue($this->provider->matchReference($url));
		$reference = $this->provider->resolveReference($url);

		$this->assertNotNull($reference);
		$this->assertSame(McpAppReferenceProvider::RICH_OBJECT_TYPE, $reference->getRichObjectType());
		$this->assertSame(
			['file_id' => 42, 'chunk_index' => 3, 'proposal' => 'abcdefghijklmnopqrstuvwx', 'view' => null],
			$reference->getRichObject(),
		);
	}

	public function testOptionalPartsDegradeToNull(): void {
		$reference = $this->provider->resolveReference(
			'https://cloud.example/apps/astrolabe?app_file_id=42&chunk_index=x&proposal=../../etc',
		);

		$this->assertNotNull($reference);
		$this->assertSame(['file_id' => 42, 'chunk_index' => null, 'proposal' => null, 'view' => null], $reference->getRichObject());
	}

	/** A plugin's view travels as its URI only; anything not a well-formed ui:// URI is dropped. */
	public function testAViewIsKeptOnlyWhenItIsAUiUri(): void {
		$view = fn (string $q): mixed => $this->provider->resolveReference('https://cloud.example/apps/astrolabe/?app_file_id=42&' . $q)?->getRichObject()['view'];
		$this->assertSame('ui://sar/redaction-viewer.html', $view('app_view=' . rawurlencode('ui://sar/redaction-viewer.html')));
		foreach (['app_view=https%3A%2F%2Fevil.example', 'app_view=ui%3A%2F%2Fa%22b', 'app_view=ui%3A%2F%2Fa%0A', 'app_view=' . str_repeat('u', 600), 'app_view[]=ui%3A%2F%2Fa'] as $q) {
			$this->assertNull($view($q), $q);
		}
	}

	/** PCRE's `$` matches before a final newline, so the id pattern ends in \z. */
	public function testAProposalWithATrailingNewlineIsDropped(): void {
		$reference = $this->provider->resolveReference(
			'https://cloud.example/apps/astrolabe/?app_file_id=42&proposal=abcdefghijklmnopqrstuvwx%0A',
		);

		$this->assertNotNull($reference);
		$this->assertNull($reference->getRichObject()['proposal']);
	}

	public function testIgnoresTextThatIsNotAUrl(): void {
		$this->assertFalse($this->provider->matchReference('app_file_id=42'));
		$this->assertNull($this->provider->resolveReference('app_file_id=42'));
	}

	/** A citation link from the Sources list is claimed (no OpenGraph fallback) and gets no box. */
	public function testACitationLinkMatchesAndResolvesToNull(): void {
		foreach ([
			'https://cloud.example/apps/astrolabe/?doc_type=note&doc_id=7&title=Quarterly+plan&chunk_index=2',
			'https://cloud.example/index.php/apps/astrolabe/?doc_type=file&doc_id=12&title=Budget.pdf&chunk_start=10&chunk_end=90&page_number=3&path=%2FBudget.pdf',
			'https://cloud.example/apps/astrolabe?doc_type=deck_card&doc_id=5&board_id=2&title=Card',
		] as $url) {
			$this->assertTrue($this->provider->matchReference($url), $url);
			$this->assertNull($this->provider->resolveReference($url), $url);
		}
	}

	public function testACitationLinkOnAnotherHostIsNotMatched(): void {
		foreach ([
			'https://other.example/apps/astrolabe/?doc_type=note&doc_id=7&title=Quarterly+plan&chunk_index=2',
			'https://cloud.example.evil/apps/astrolabe/?doc_type=note&doc_id=7',
			'http://cloud.example/apps/astrolabe/?doc_type=note&doc_id=7',
		] as $url) {
			$this->assertFalse($this->provider->matchReference($url), $url);
			$this->assertNull($this->provider->resolveReference($url), $url);
		}
	}

	/** Astrolabe links with missing or malformed parts are claimed too, and get no box. */
	public function testAnAstrolabeLinkWithMissingPartsMatchesAndResolvesToNull(): void {
		foreach ([
			'https://cloud.example/apps/astrolabe/?doc_type=note&title=No+id',
			'https://cloud.example/apps/astrolabe/?',
			'https://cloud.example/index.php/apps/astrolabe?',
			'https://cloud.example/apps/astrolabe/?app_file_id=abc',
			'https://cloud.example/apps/astrolabe/?app_file_id=-3',
		] as $url) {
			$this->assertTrue($this->provider->matchReference($url), $url);
			$this->assertNull($this->provider->resolveReference($url), $url);
		}
	}

	/** Only the Astrolabe page itself is claimed, not another app's link that mentions it. */
	public function testAnotherAppsLinkMentioningAstrolabeIsNotMatched(): void {
		foreach ([
			'https://cloud.example/apps/files/?dir=/apps/astrolabe/?doc_type=note',
			'https://cloud.example/apps/astrolabe2/?doc_type=note&doc_id=7',
			'https://cloud.example/apps/astrolabe/settings',
		] as $url) {
			$this->assertFalse($this->provider->matchReference($url), $url);
		}
	}

	/** The link's `title` parameter is anyone's to write, so it never reaches a reference. */
	public function testTheTitleParameterNeverReachesAReference(): void {
		$this->forAll(
			PropertyGenerators::text(['Forged', ' ', 'title', '<b>', '7']),
			Generators::elements('doc_type=note&doc_id=7', 'app_file_id=42', 'app_file_id=42&chunk_index=1', ''),
		)->then(function (string $title, string $rest): void {
			$marker = 'Zq' . $title . 'Zq';
			$url = 'https://cloud.example/apps/astrolabe/?' . ($rest === '' ? '' : $rest . '&') . 'title=' . rawurlencode($marker);
			$reference = $this->provider->resolveReference($url);
			if ($reference === null) {
				$this->assertStringNotContainsString('app_file_id', $rest, $url);
				return;
			}
			$this->assertStringNotContainsString($marker, (string)$reference->getTitle(), $url);
			$this->assertStringNotContainsString($marker, (string)json_encode($reference->getRichObject()), $url);
			$this->assertStringNotContainsString($marker, (string)$reference->getDescription(), $url);
		});
	}

	/**
	 * A link becomes the viewer widget exactly when it is on this instance,
	 * points at the Astrolabe app, and carries an all-digit file id; it is
	 * matched (claimed) whenever the first two hold. Each
	 * example breaks at most one of those, by a near miss.
	 */
	public function testMatchesExactlyThisInstancesViewerLinks(): void {
		$this->forAll(
			Generators::elements('https://cloud.example/', 'https://cloud.example/index.php/', 'https://evil.example/', 'https://cloud.example.evil/', 'http://cloud.example/'),
			Generators::elements('astrolabe/', 'astrolabe', 'files/', 'astrolabe2/'),
			// At most 18 digits, so `(int)` never saturates at PHP_INT_MAX.
			Generators::map(static fn (string $d): string => '1' . substr($d, 0, 17), PropertyGenerators::text(['0', '7', '9'])),
			Generators::elements('none', 'junk-suffix', 'junk-prefix', 'empty', 'array', 'missing'),
			// `%0A` as a suffix is the trailing-newline case PCRE's `$` would let through.
			Generators::elements('a', '-', ' ', '%0A', '.', '+', '%20', '0x'),
		)->then(function (string $base, string $app, string $digits, string $idBreaker, string $junk): void {
			$query = match ($idBreaker) {
				'none' => "app_file_id=$digits",
				'junk-suffix' => "app_file_id=$digits$junk",
				'junk-prefix' => "app_file_id=$junk$digits",
				'empty' => 'app_file_id=',
				'array' => "app_file_id[]=$digits",
				'missing' => "file_id=$digits",
			};
			$url = "{$base}apps/{$app}?chunk_index=2&$query";
			$isAstrolabeLink = str_starts_with($base, 'https://cloud.example/')
				&& in_array($app, ['astrolabe/', 'astrolabe'], true);
			$isViewer = $isAstrolabeLink && $idBreaker === 'none';

			// Every Astrolabe link is claimed; only a viewer link resolves to a box.
			$this->assertSame($isAstrolabeLink, $this->provider->matchReference($url), $url);
			$reference = $this->provider->resolveReference($url);
			$this->assertSame($isViewer ? (int)$digits : null, $reference?->getRichObject()['file_id'], $url);
		});
	}
}
