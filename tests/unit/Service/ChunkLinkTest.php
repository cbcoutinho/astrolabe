<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Service;

use Eris\Generators;
use Eris\TestTrait;
use OCA\Astrolabe\Service\ChunkLink;
use OCA\Astrolabe\Tests\Unit\PropertyGenerators;
use PHPUnit\Framework\TestCase;

/**
 * The chunk index a new link carries (ADR-0001 §3): taken from an untrusted
 * MCP result row, so only a value the page's link parser also accepts may
 * reach the URL.
 */
final class ChunkLinkTest extends TestCase {
	use TestTrait;

	public function testAnIndexInRangeIsKeptWhetherIntegerOrDigits(): void {
		$this->forAll(Generators::choose(0, ChunkLink::MAX_INDEX), Generators::bool())
			->then(function (int $index, bool $asString): void {
				$this->assertSame($index, ChunkLink::index($asString ? (string)$index : $index));
			});
	}

	public function testAnyOtherValueIsDropped(): void {
		// Every value here is invalid by construction, so the verdict is always
		// null: valid digits wrapped in at least one stray character (the
		// near-misses an anchoring or sign bug would let through), text that
		// always holds a non-digit, out-of-range numbers, and other types.
		$nearMiss = Generators::map(
			static fn (array $t): string => $t[0] . $t[1] . $t[2],
			Generators::suchThat(
				static fn (array $t): bool => $t[0] !== '' || $t[2] !== '',
				Generators::tuple(
					Generators::elements(['', '-', '+', ' ', '0x', "\n"]),
					Generators::map('strval', Generators::choose(0, 9999)),
					Generators::elements([' ', "\n", 'a', '.0', 'e3', '']),
				),
			),
		);
		$this->forAll(Generators::oneOf(
			$nearMiss,
			Generators::map(static fn (string $s): string => $s . 'x', PropertyGenerators::text()),
			Generators::choose(-1_000_000, -1),
			Generators::choose(ChunkLink::MAX_INDEX + 1, PHP_INT_MAX),
			Generators::map('strval', Generators::choose(ChunkLink::MAX_INDEX + 1, 9_999_999)),
			Generators::elements([null, true, false, 1.0, 3.5, [], ['1']]),
		))->then(function (mixed $value): void {
			$this->assertNull(ChunkLink::index($value), var_export($value, true));
		});
	}

	public function testTheBoundIsInclusive(): void {
		$this->assertSame(ChunkLink::MAX_INDEX, ChunkLink::index(ChunkLink::MAX_INDEX));
		$this->assertNull(ChunkLink::index(ChunkLink::MAX_INDEX + 1));
		$this->assertNull(ChunkLink::index('1000001'));
		// A trailing newline, which PCRE `$` would accept.
		$this->assertNull(ChunkLink::index("3\n"));
		// Leading zeros are plain digits, as the page's parseLink also reads them.
		$this->assertSame(7, ChunkLink::index('007'));
	}
}
