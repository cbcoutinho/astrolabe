<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Settings;

use Eris\Generators;
use Eris\TestTrait;
use OCA\Astrolabe\Settings\ConnectionSettings;
use OCA\Astrolabe\Tests\Unit\PropertyGenerators;
use PHPUnit\Framework\TestCase;

final class ConnectionSettingsTest extends TestCase {
	use TestTrait;

	private const EDGE = 'Remove the space or invisible character at the start or end.';
	private const INNER = 'Must not contain spaces or invisible characters.';
	private const URL = 'Must be a full http:// or https:// URL.';
	private const CREDENTIALS = 'Must not contain a username or password.';
	private const INVALID = 'Contains invalid characters.';

	/**
	 * @dataProvider provideValid
	 */
	public function testAcceptsValidValue(string $key, string $value): void {
		$this->assertSame([], ConnectionSettings::validate([$key => $value]));
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function provideValid(): array {
		return [
			'empty URL (unconfigured)' => [ConnectionSettings::SERVER_URL, ''],
			'empty secret (keep stored)' => [ConnectionSettings::WEBHOOK_SECRET, ''],
		];
	}

	/**
	 * @dataProvider provideInvalid
	 */
	public function testRejectsInvalidValue(string $key, string $value, string $message): void {
		$this->assertSame([$key => $message], ConnectionSettings::validate([$key => $value]));
	}

	/**
	 * @return array<string, array{string, string, string}>
	 */
	public static function provideInvalid(): array {
		return [
			'invalid UTF-8' => [ConnectionSettings::CLIENT_ID, "client\xff", self::INVALID],
			'URL without scheme' => [ConnectionSettings::SERVER_URL, 'acme.example.com', self::URL],
			'non-http scheme' => [ConnectionSettings::SERVER_URL, 'ftp://acme.example.com', self::URL],
			'scheme without host' => [ConnectionSettings::PUBLIC_URL, 'https://', self::URL],
			// Rejected by both parse_url() and the form's `new URL()`.
			'out-of-range port' => [ConnectionSettings::SERVER_URL, 'https://host:99999', self::URL],
			'port without host' => [ConnectionSettings::SERVER_URL, 'https://:443', self::URL],
			// `new URL` would read the host as "path"; the form checks for "//<host>".
			'triple slash' => [ConnectionSettings::SERVER_URL, 'https:///path', self::URL],
		];
	}

	/**
	 * A value is accepted exactly when no rule is broken. Each example draws a
	 * valid value and breaks at most one rule, so a check that dropped a single
	 * rule fails here; the expected verdict comes from which rule was broken.
	 */
	public function testAcceptsExactlyTheValuesThatBreakNoRule(): void {
		$label = PropertyGenerators::text(['a', 'z', '0', '9', '-']);
		$host = Generators::map(
			static fn (array $labels): string => 'h' . implode('.', $labels),
			Generators::seq($label),
		);
		$url = Generators::map(
			static fn (array $t): string => "{$t[0]}://{$t[1]}{$t[2]}{$t[3]}",
			Generators::tuple(
				// The scheme check lowercases on purpose: `HTTPS://` is a valid URL.
				Generators::elements('https', 'http', 'HTTPS'),
				$host,
				Generators::elements('', ':1', ':8000', ':65535'),
				Generators::map(static fn (string $p): string => $p === '' ? '' : "/$p", PropertyGenerators::text(['a', '0', '/', '_', '.', '-'])),
			),
		);
		// Wrapped so a middle exists for the inner-character breaker.
		$token = Generators::map(
			static fn (string $t): string => "k{$t}k",
			PropertyGenerators::text(['a', 'Z', '0', '#', '$', '%', '&', '+', '/', '=', '_', '-', '.', ':', '~', 'é']),
		);
		$invisible = Generators::elements(' ', "\t", "\n", "\r", "\0", "\u{00A0}", "\u{200B}", "\u{2028}", "\u{FEFF}");

		$this->forAll(
			Generators::elements(ConnectionSettings::SERVER_URL, ConnectionSettings::PUBLIC_URL, ConnectionSettings::CLIENT_ID, ConnectionSettings::WEBHOOK_SECRET),
			$url,
			$token,
			Generators::elements('none', 'start', 'end', 'middle', 'credentials'),
			$invisible,
			Generators::elements('user@', 'user:pw@'),
		)->then(function (string $key, string $url, string $token, string $breaker, string $char, string $userinfo): void {
			$isUrl = in_array($key, [ConnectionSettings::SERVER_URL, ConnectionSettings::PUBLIC_URL], true);
			$value = $isUrl ? $url : $token;
			$middle = intdiv(mb_strlen($value), 2);
			[$value, $expected] = match ($breaker) {
				'none' => [$value, null],
				'start' => [$char . $value, self::EDGE],
				'end' => [$value . $char, self::EDGE],
				'middle' => [mb_substr($value, 0, $middle) . $char . mb_substr($value, $middle), self::INNER],
				// Only a URL is checked for credentials; elsewhere `@` is just a character.
				'credentials' => [$isUrl ? str_replace('://', "://$userinfo", $value) : $userinfo . $value, $isUrl ? self::CREDENTIALS : null],
			};

			$this->assertSame($expected === null ? [] : [$key => $expected], ConnectionSettings::validate([$key => $value]), json_encode($value));
		});
	}

	/** For any input, including invalid UTF-8, validation returns one of its documented messages or nothing. */
	public function testAnyValueYieldsOnlyADocumentedMessage(): void {
		$messages = [self::EDGE, self::INNER, self::URL, self::CREDENTIALS, self::INVALID];
		$this->forAll(
			Generators::elements(ConnectionSettings::SERVER_URL, ConnectionSettings::PUBLIC_URL, ConnectionSettings::CLIENT_ID, ConnectionSettings::WEBHOOK_SECRET),
			PropertyGenerators::text([...PropertyGenerators::AWKWARD, "\xff", 'https://', '@', ':99999']),
		)->then(function (string $key, string $value) use ($messages): void {
			$errors = ConnectionSettings::validate([$key => $value]);
			$this->assertContains($errors[$key] ?? null, [null, ...$messages]);
			$this->assertSame([], array_diff(array_keys($errors), [$key]));
		});
	}

	public function testReportsEveryInvalidField(): void {
		$errors = ConnectionSettings::validate([
			ConnectionSettings::SERVER_URL => 'https://ok.example.com',
			ConnectionSettings::PUBLIC_URL => 'nope',
			ConnectionSettings::CLIENT_ID => ' id',
		]);

		$this->assertSame([ConnectionSettings::PUBLIC_URL, ConnectionSettings::CLIENT_ID], array_keys($errors));
	}
}
