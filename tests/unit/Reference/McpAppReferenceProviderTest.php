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
 * Which links become the viewer widget, and that only well-formed ids reach
 * the rich object.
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

	/**
	 * A link becomes the viewer widget exactly when it is on this instance,
	 * points at the Astrolabe app, and carries an all-digit file id. Each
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
			$isViewer = str_starts_with($base, 'https://cloud.example/')
				&& in_array($app, ['astrolabe/', 'astrolabe'], true)
				&& $idBreaker === 'none';

			$this->assertSame($isViewer, $this->provider->matchReference($url), $url);
			$reference = $this->provider->resolveReference($url);
			$this->assertSame($isViewer ? (int)$digits : null, $reference?->getRichObject()['file_id'], $url);
		});
	}
}
