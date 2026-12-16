<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Service;

use Eris\Generators;
use Eris\TestTrait;
use OCA\Astrolabe\Service\McpServerClient;
use OCA\Astrolabe\Tests\Unit\PropertyGenerators;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * McpServerClient::suspensionError() parses the hosting gateway's 402 body.
 *
 * The data provider pins the gateway's contract: there is no Pact provider for
 * it (nextcloud-mcp-server never sends it), so a change to the body must change
 * the parser and these cases together.
 */
class SuspensionErrorTest extends TestCase {
	use TestTrait;

	/** @return array<string, array{int, string, array<string, mixed>|null}> */
	public static function bodies(): array {
		$suspended = static fn (?string $reason): array => [
			'error' => 'tenant_suspended',
			'tenant_suspended' => true,
			'reason' => $reason,
		];
		return [
			'payment overdue' => [402, '{"error":"tenant_suspended","reason":"payment_overdue"}', $suspended('payment_overdue')],
			'subscription paused' => [402, '{"error":"tenant_suspended","reason":"subscription_paused"}', $suspended('subscription_paused')],
			'no reason' => [402, '{"error":"tenant_suspended"}', $suspended(null)],
			'null reason' => [402, '{"error":"tenant_suspended","reason":null}', $suspended(null)],
			'unknown reason' => [402, '{"error":"tenant_suspended","reason":"something_else"}', $suspended(null)],
			'non-string reason' => [402, '{"error":"tenant_suspended","reason":42}', $suspended(null)],
			'array reason' => [402, '{"error":"tenant_suspended","reason":["payment_overdue"]}', $suspended(null)],
			'extra fields are dropped' => [402, '{"error":"tenant_suspended","reason":"payment_overdue","message":"call 555-0100"}', $suspended('payment_overdue')],
			'non-JSON body' => [402, 'Payment Required', null],
			'empty body' => [402, '', null],
			'JSON scalar' => [402, '"tenant_suspended"', null],
			'JSON list' => [402, '["tenant_suspended"]', null],
			'different error' => [402, '{"error":"payment_required"}', null],
			'error not exactly the token' => [402, '{"error":"Tenant_Suspended"}', null],
			'suspension body on 403' => [403, '{"error":"tenant_suspended","reason":"payment_overdue"}', null],
			'suspension body on 200' => [200, '{"error":"tenant_suspended"}', null],
			'suspension body on 503' => [503, '{"error":"tenant_suspended"}', null],
		];
	}

	/** @param array<string, mixed>|null $expected */
	#[DataProvider('bodies')]
	public function testParsesTheGatewayBody(int $status, string $body, ?array $expected): void {
		$this->assertSame($expected, McpServerClient::suspensionError($status, $body));
	}

	public function testNeverThrowsAndReturnsOnlyItsShape(): void {
		// Biased toward the real token and reasons so the success branch is reached.
		$error = Generators::frequency(
			[3, Generators::constant('tenant_suspended')],
			[1, PropertyGenerators::text()],
			[1, Generators::oneOf(Generators::int(), Generators::bool(), Generators::constant(null))],
		);
		$reason = Generators::frequency(
			[3, Generators::elements('payment_overdue', 'subscription_paused')],
			[1, PropertyGenerators::text()],
			[1, Generators::oneOf(Generators::int(), Generators::bool(), Generators::constant(null), Generators::seq(PropertyGenerators::text()))],
		);
		$body = Generators::frequency(
			[4, Generators::map(
				static fn (array $t): string => (string)json_encode(['error' => $t[0], 'reason' => $t[1], 'extra' => $t[2]]),
				Generators::tuple($error, $reason, PropertyGenerators::text()),
			)],
			[1, PropertyGenerators::text()],
			[1, Generators::elements('null', '[]', '{}', '"x"', '1', '{"error":null}', '[["tenant_suspended"]]')],
		);
		$status = Generators::frequency([3, Generators::constant(402)], [1, Generators::choose(100, 599)]);

		$this->forAll($status, $body)->withMaxSize(10)->then(function (int $status, string $body): void {
			$result = McpServerClient::suspensionError($status, $body);
			if ($result === null) {
				$this->addToAssertionCount(1);
				return;
			}
			$this->assertSame(402, $status);
			$this->assertSame(['error', 'tenant_suspended', 'reason'], array_keys($result));
			$this->assertSame('tenant_suspended', $result['error']);
			$this->assertTrue($result['tenant_suspended']);
			$this->assertContains($result['reason'], ['payment_overdue', 'subscription_paused', null]);
		});
	}
}
