<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Service;

/**
 * What a link to a passage carries besides its offsets (ADR-0001 §3).
 *
 * New links carry the chunk's index next to its offsets, so they open focused
 * whether or not the MCP server's `open_document` takes offsets: an older
 * server focuses by `chunk_index`, a newer one by the offsets.
 */
final class ChunkLink {
	/**
	 * Largest index accepted: the MCP server's own bound on chunk_index
	 * (nextcloud-mcp-server's /api/v1/chunk-context validates it to
	 * 0..1,000,000 in api/visualization.py).
	 */
	public const MAX_INDEX = 1_000_000;

	/**
	 * The chunk index from an MCP result row, or null when the row has none
	 * usable: only a non-negative integer, or a string of plain digits, counts.
	 * Leading zeros are allowed, as the page's parseLink() allows them.
	 */
	public static function index(mixed $value): ?int {
		if (is_string($value) && preg_match('/^\d{1,7}\z/', $value) === 1) {
			$value = (int)$value;
		}
		return is_int($value) && $value >= 0 && $value <= self::MAX_INDEX ? $value : null;
	}
}
