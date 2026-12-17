<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Http;

use OCP\IConfig;

/**
 * Lets requests to the configured MCP server reach a local/private address without
 * turning off Nextcloud's protection for every app (`allow_local_remote_servers`).
 *
 * Opt-in with the system config `mcp_server_allow_local` (bool, default false). When set,
 * only requests whose scheme, host and port equal those of `mcp_server_url` carry
 * Nextcloud's per-request `allow_local_address` flag; any other URL keeps the default checks.
 */
final class LocalMcpServerAccess {
	public const CONFIG_KEY = 'mcp_server_allow_local';

	/**
	 * Client options to merge into a request to $url.
	 *
	 * @return array{nextcloud?: array{allow_local_address: true}}
	 */
	public static function optionsFor(IConfig $config, string $url): array {
		if (!$config->getSystemValueBool(self::CONFIG_KEY, false)) {
			return [];
		}
		$server = self::origin((string)$config->getSystemValue('mcp_server_url', ''));
		if ($server === null || $server !== self::origin($url)) {
			return [];
		}
		return ['nextcloud' => ['allow_local_address' => true]];
	}

	/** scheme://host:port in lower case, with the default port filled in; null if $url has no host. */
	private static function origin(string $url): ?string {
		$parts = parse_url($url);
		if (!is_array($parts) || empty($parts['host'])) {
			return null;
		}
		$scheme = strtolower((string)($parts['scheme'] ?? 'http'));
		$port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
		return $scheme . '://' . strtolower((string)$parts['host']) . ':' . $port;
	}
}
