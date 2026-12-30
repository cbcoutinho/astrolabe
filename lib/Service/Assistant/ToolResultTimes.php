<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Service\Assistant;

/**
 * Rewrites the UTC times in a tool result into the user's time zone, before
 * the model reads it.
 *
 * Asked to convert `…T23:40:00Z` itself, a model usually gets the hour right
 * but keeps the UTC day past local midnight and guesses the weekday. So the
 * conversion is done here, and the model is handed a value it can show as it
 * is, with the exact moment in parentheses for a tool argument:
 * `Wednesday 10 February 2027, 00:40 (2027-02-10T00:40:00+01:00)`.
 *
 * Only a JSON string value whose whole content is an ISO 8601 date-time with
 * the `Z` suffix is converted. Object keys, times inside longer text, dates
 * without a time, floating times and numeric offsets stay byte for byte: an
 * explicit offset can carry a calendar event's zone binding, which the model
 * must be able to pass back unchanged. A result that is not JSON, or has
 * nothing to convert, is returned as it came.
 */
final class ToolResultTimes {
	private const UTC_TIME = '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2})(\.\d+)?)?Z$/';

	/** The flags {@see AgentLoop::shorten()} re-encodes with. */
	public const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

	/** @psalm-api the one-step form of {@see localizeTree()}, for a result with nothing else to rewrite */
	public static function localize(string $text, \DateTimeZone $zone): string {
		// Cheap exit: no `Z"` means no candidate value.
		if (!str_contains($text, 'Z"')) {
			return $text;
		}
		try {
			/** @var mixed $decoded */
			$decoded = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return $text;
		}

		$changed = false;
		$converted = self::localizeTree($decoded, $zone, $changed);
		if (!$changed) {
			return $text;
		}
		$encoded = json_encode($converted, self::JSON_FLAGS);
		return $encoded === false ? $text : $encoded;
	}

	/**
	 * One value in the user's zone, or null when it is not a whole UTC
	 * date-time (or not a real one, such as 30 February).
	 */
	public static function convert(string $value, \DateTimeZone $zone): ?string {
		if (preg_match(self::UTC_TIME, $value, $m) !== 1) {
			return null;
		}
		[, $year, $month, $day, $hour, $minute] = $m;
		$second = ($m[6] ?? '') === '' ? '00' : $m[6];
		$fraction = $m[7] ?? '';
		if (!checkdate((int)$month, (int)$day, (int)$year) || (int)$hour > 23 || (int)$minute > 59 || (int)$second > 59) {
			return null;
		}

		$utc = new \DateTimeImmutable(
			sprintf('%s-%s-%sT%s:%s:%s', $year, $month, $day, $hour, $minute, $second),
			new \DateTimeZone('UTC'),
		);
		// The offset of that moment in that zone, not today's.
		$local = $utc->setTimezone($zone);

		return sprintf(
			'%s (%s%s%s)',
			$local->format('l j F Y, H:i'),
			$local->format('Y-m-d\\TH:i:s'),
			$fraction,
			$local->format('P'),
		);
	}

	/**
	 * The same conversion on an already decoded tree (objects as `stdClass`),
	 * so a caller that rewrites other parts of the result decodes it once.
	 * Sets `$changed` when a value was converted.
	 *
	 * @return scalar|null|array<array-key, mixed>|\stdClass
	 */
	public static function localizeTree(mixed $value, \DateTimeZone $zone, bool &$changed): mixed {
		return self::walk($value, $zone, $changed);
	}

	/** @return scalar|null|array<array-key, mixed>|\stdClass */
	private static function walk(mixed $value, \DateTimeZone $zone, bool &$changed): mixed {
		if (is_string($value)) {
			$converted = self::convert($value, $zone);
			if ($converted === null) {
				return $value;
			}
			$changed = true;
			return $converted;
		}
		if (is_array($value)) {
			/** @var mixed $item */
			foreach ($value as $i => $item) {
				$value[$i] = self::walk($item, $zone, $changed);
			}
			return $value;
		}
		if ($value instanceof \stdClass) {
			// Through an array, so an empty or numeric key survives; an empty
			// object comes back as `{}`.
			$properties = (array)$value;
			/** @var mixed $item */
			foreach ($properties as $key => $item) {
				$properties[$key] = self::walk($item, $zone, $changed);
			}
			return (object)$properties;
		}
		// What else json_decode() gives: numbers, booleans and null.
		return is_scalar($value) ? $value : null;
	}
}
