<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Service\Assistant;

use OCA\Astrolabe\Service\Assistant\ToolResultTimes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ToolResultTimesTest extends TestCase {
	private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

	private static function localize(string $value, string $zone): string {
		$text = json_encode(['duedate' => $value], self::FLAGS);
		$decoded = json_decode(ToolResultTimes::localize($text, new \DateTimeZone($zone)), true, 512, JSON_THROW_ON_ERROR);
		return $decoded['duedate'];
	}

	/** @return array<string, array{string, string, string}> */
	public static function conversions(): array {
		return [
			'winter, past local midnight' => ['2027-02-09T23:40:00Z', 'Europe/Amsterdam', 'Wednesday 10 February 2027, 00:40 (2027-02-10T00:40:00+01:00)'],
			'summer offset, converted in any season' => ['2027-08-17T22:50:00Z', 'Europe/Amsterdam', 'Wednesday 18 August 2027, 00:50 (2027-08-18T00:50:00+02:00)'],
			'spring change, before' => ['2027-03-28T00:30:00Z', 'Europe/Amsterdam', 'Sunday 28 March 2027, 01:30 (2027-03-28T01:30:00+01:00)'],
			'spring change, after' => ['2027-03-28T01:30:00Z', 'Europe/Amsterdam', 'Sunday 28 March 2027, 03:30 (2027-03-28T03:30:00+02:00)'],
			'west of UTC, previous local day' => ['2027-02-10T03:20:00Z', 'America/Chicago', 'Tuesday 9 February 2027, 21:20 (2027-02-09T21:20:00-06:00)'],
			'no seconds' => ['2027-02-09T23:40Z', 'Europe/Amsterdam', 'Wednesday 10 February 2027, 00:40 (2027-02-10T00:40:00+01:00)'],
			'fractional seconds kept' => ['2027-02-09T23:40:05.123456Z', 'Europe/Amsterdam', 'Wednesday 10 February 2027, 00:40 (2027-02-10T00:40:05.123456+01:00)'],
			'UTC user' => ['2027-02-09T23:40:00Z', 'UTC', 'Tuesday 9 February 2027, 23:40 (2027-02-09T23:40:00+00:00)'],
		];
	}

	#[DataProvider('conversions')]
	public function testConvertsAUtcValueIntoTheUsersZone(string $value, string $zone, string $expected): void {
		$this->assertSame($expected, self::localize($value, $zone));
	}

	/** @return array<string, array{string}> */
	public static function untouchedTexts(): array {
		return [
			'a date without a time' => ['{"due":"2027-02-09"}'],
			'a floating time' => ['{"start":"2027-02-09T23:40:00"}'],
			'a UTC offset written as +00:00' => ['{"start":"2027-02-09T23:40:00+00:00"}'],
			'a numeric offset' => ['{"start":"2027-02-09T18:40:00-05:00","start_tz":"America/New_York"}'],
			'a Unix timestamp' => ['{"modified":1802216400}'],
			'an object key that looks like a time' => ['{"2027-02-09T23:40:00Z":"meeting"}'],
			'not a real date' => ['{"due":"2027-02-30T10:00:00Z"}'],
			'not a real hour' => ['{"due":"2027-02-09T24:00:00Z"}'],
			'lower-case suffix' => ['{"due":"2027-02-09T23:40:00z"}'],
			'prose holding a UTC time' => ['Card "Renew certificate" is due 2027-02-09T23:40:00Z.'],
			'a bare UTC time, not JSON' => ['2027-02-09T23:40:00Z'],
			'malformed JSON' => ['{"due":"2027-02-09T23:40:00Z"'],
			'JSON with odd spacing and nothing to convert' => ["{ \"a\" : [ 1 , {} ],\n \"b\":\"x\\/y\" }"],
		];
	}

	/** Nothing to convert: the result comes back byte for byte. */
	#[DataProvider('untouchedTexts')]
	public function testLeavesTextWithNothingToConvertUnchanged(string $text): void {
		$this->assertSame($text, ToolResultTimes::localize($text, new \DateTimeZone('Europe/Amsterdam')));
	}

	public function testOnlyAWholeValueIsConvertedNotATimeInsideLongerText(): void {
		$row = [
			'id' => 3,
			'title' => 'Review 2027-02-09T23:40:00Z',
			'excerpt' => 'Minutes of the meeting held 2027-02-09T23:40:00Z in room B',
			'etag' => '"2027-02-09T23:40:00Z-abc"',
			'duedate' => '2027-02-09T23:40:00Z',
		];
		$text = json_encode(['results' => [$row]], self::FLAGS);

		$out = json_decode(ToolResultTimes::localize($text, new \DateTimeZone('Europe/Amsterdam')), true, 512, JSON_THROW_ON_ERROR);

		$this->assertSame(['results' => [array_replace($row, [
			'duedate' => 'Wednesday 10 February 2027, 00:40 (2027-02-10T00:40:00+01:00)',
		])]], $out);
	}

	public function testKeepsEmptyObjectsAndTheResultsShape(): void {
		$text = '{"results":[{"id":1,"meta":{},"tags":[],"due":"2027-02-09T23:40:00Z"}],"filters":{},"ok":true,"n":null}';

		$this->assertSame(
			'{"results":[{"id":1,"meta":{},"tags":[],"due":"Wednesday 10 February 2027, 00:40 (2027-02-10T00:40:00+01:00)"}],"filters":{},"ok":true,"n":null}',
			ToolResultTimes::localize($text, new \DateTimeZone('Europe/Amsterdam')),
		);
	}

	public function testConvertsValuesInAListAndAtTheTop(): void {
		$zone = new \DateTimeZone('Europe/Amsterdam');
		$this->assertSame(
			'["Wednesday 10 February 2027, 00:40 (2027-02-10T00:40:00+01:00)","x"]',
			ToolResultTimes::localize('["2027-02-09T23:40:00Z","x"]', $zone),
		);
		$this->assertSame(
			'"Wednesday 10 February 2027, 00:40 (2027-02-10T00:40:00+01:00)"',
			ToolResultTimes::localize('"2027-02-09T23:40:00Z"', $zone),
		);
	}

	/** The ISO part in parentheses is the same moment as the input. */
	public function testTheIsoPartIsTheSameMoment(): void {
		$converted = self::localize('2027-10-31T00:59:59Z', 'Europe/Amsterdam');
		$this->assertSame(1, preg_match('/\((.+)\)$/', $converted, $m));
		$this->assertSame(
			(new \DateTimeImmutable('2027-10-31T00:59:59Z'))->getTimestamp(),
			(new \DateTimeImmutable($m[1]))->getTimestamp(),
		);
	}
}
