<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Service;

use Eris\Generators;
use Eris\TestTrait;
use OCA\Astrolabe\Service\McpServerClient;
use OCA\Astrolabe\Tests\Unit\PropertyGenerators;
use PHPUnit\Framework\TestCase;

/**
 * McpServerClient::folderScopeError() parses the MCP server's body, which is
 * untrusted: it must never throw, and only ever return one of its two shapes.
 */
class FolderScopeErrorTest extends TestCase {
	use TestTrait;

	public function testNeverThrowsAndReturnsOnlyItsShapes(): void {
		$folders = Generators::oneOf(
			Generators::seq(PropertyGenerators::text()),
			Generators::seq(Generators::oneOf(Generators::int(), Generators::bool(), PropertyGenerators::text())),
			PropertyGenerators::text(),
			Generators::constant(null),
		);
		// Biased toward the two real tokens so both success branches are reached.
		$error = Generators::frequency(
			[3, Generators::elements('folder_not_found', 'folder_lookup_failed')],
			[1, PropertyGenerators::text()],
		);
		$body = Generators::frequency(
			[4, Generators::map(
				static fn (array $t): string => (string)json_encode(['error' => $t[0], 'folders' => $t[1]]),
				Generators::tuple($error, $folders),
			)],
			[1, PropertyGenerators::text()],
			[1, Generators::elements('null', '[]', '"x"', '1', '{"error":null}', '[["folder_not_found"]]')],
		);
		$status = Generators::frequency([3, Generators::elements(400, 503)], [1, Generators::choose(100, 599)]);

		$this->forAll($status, $body)->withMaxSize(10)->then(function (int $status, string $body): void {
			$result = McpServerClient::folderScopeError($status, $body);
			if ($result === null) {
				$this->addToAssertionCount(1);
				return;
			}
			$this->assertArrayNotHasKey('status', $result);
			if ($result['error'] === 'folder_not_found') {
				$this->assertSame(400, $status);
				$this->assertSame(['error', 'folder_not_found', 'folders'], array_keys($result));
				$this->assertTrue(array_is_list($result['folders']));
				foreach ($result['folders'] as $folder) {
					$this->assertIsString($folder);
				}
				return;
			}
			$this->assertSame(503, $status);
			$this->assertSame(['error' => 'folder_lookup_failed', 'folder_lookup_failed' => true], $result);
		});
	}
}
