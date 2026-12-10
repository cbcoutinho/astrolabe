<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Http;

use OCA\Astrolabe\Http\LocalMcpServerAccess;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocalMcpServerAccessTest extends TestCase {
	private function config(bool $allowLocal, string $serverUrl): IConfig {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')->willReturnCallback(
			static fn (string $key, bool $default = false): bool => $key === LocalMcpServerAccess::CONFIG_KEY ? $allowLocal : $default,
		);
		$config->method('getSystemValue')->willReturnCallback(
			static fn (string $key, mixed $default = ''): mixed => $key === 'mcp_server_url' ? $serverUrl : $default,
		);
		return $config;
	}

	public function testOffByDefault(): void {
		$config = $this->config(false, 'http://mcp:8000');
		$this->assertSame([], LocalMcpServerAccess::optionsFor($config, 'http://mcp:8000/api/v1/status'));
	}

	/** @return array<string, array{string, string}> */
	public static function sameOrigin(): array {
		return [
			'path below server' => ['http://mcp:8000', 'http://mcp:8000/api/v1/search'],
			'trailing slash in setting' => ['http://mcp:8000/', 'http://mcp:8000/mcp'],
			'case-insensitive host' => ['http://MCP:8000', 'http://mcp:8000/api/v1/status'],
			'default https port' => ['https://mcp.internal', 'https://mcp.internal:443/api/v1/status'],
		];
	}

	#[DataProvider('sameOrigin')]
	public function testAllowsOnlyTheConfiguredServer(string $serverUrl, string $requestUrl): void {
		$config = $this->config(true, $serverUrl);
		$this->assertSame(['nextcloud' => ['allow_local_address' => true]], LocalMcpServerAccess::optionsFor($config, $requestUrl));
	}

	/** @return array<string, array{string, string}> */
	public static function otherOrigin(): array {
		return [
			'other host' => ['http://mcp:8000', 'http://192.168.1.1:8000/admin'],
			'other port' => ['http://mcp:8000', 'http://mcp:22/'],
			'other scheme' => ['http://mcp:8000', 'https://mcp:8000/'],
			'server url not set' => ['', 'http://mcp:8000/'],
			'unparsable request url' => ['http://mcp:8000', 'not a url'],
		];
	}

	#[DataProvider('otherOrigin')]
	public function testKeepsDefaultChecksForAnythingElse(string $serverUrl, string $requestUrl): void {
		$config = $this->config(true, $serverUrl);
		$this->assertSame([], LocalMcpServerAccess::optionsFor($config, $requestUrl));
	}
}
