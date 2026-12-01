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
		// Near-misses an anchoring or sign bug would let through, alongside
		// arbitrary text and other scalar types.
		$nearMiss = Generators::map(
			static fn (array $t): string => $t[0] . $t[1] . $t[2],
			Generators::tuple(
				Generators::elements(['', '-', '+', ' ', '0x', "\n"]),
				Generators::map('strval', Generators::choose(0, 9999)),
				Generators::elements([' ', "\n", 'a', '.0', 'e3', '']),
			),
		);
		$this->forAll(Generators::oneOf(
			$nearMiss,
			PropertyGenerators::text(),
			Generators::choose(-1_000_000, -1),
			Generators::choose(ChunkLink::MAX_INDEX + 1, PHP_INT_MAX),
			Generators::elements([null, true, false, 1.0, 3.5, [], ['1']]),
		))->then(function (mixed $value): void {
			$valid = (is_int($value) && $value >= 0 && $value <= ChunkLink::MAX_INDEX)
				|| (is_string($value) && preg_match('/^\d{1,7}\z/', $value) === 1 && (int)$value <= ChunkLink::MAX_INDEX);
			$this->assertSame($valid ? (int)$value : null, ChunkLink::index($value), var_export($value, true));
		});
	}

	public function testTheBoundIsInclusive(): void {
		$this->assertSame(ChunkLink::MAX_INDEX, ChunkLink::index(ChunkLink::MAX_INDEX));
		$this->assertNull(ChunkLink::index(ChunkLink::MAX_INDEX + 1));
		$this->assertNull(ChunkLink::index('1000001'));
		// A trailing newline, which PCRE `$` would accept.
		$this->assertNull(ChunkLink::index("3\n"));
	}
}
