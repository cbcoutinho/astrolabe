<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Controller;

use OCP\AppFramework\Http;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The status endpoints and a hosted MCP server suspended by the hosting
 * gateway: a 402 with a stable code. Only the admin-only endpoints carry the
 * reason; the user's vectorStatus() leaves the key out.
 */
final class ApiControllerStatusTest extends AbstractApiControllerTestCase {
	/** @return array<string, array{array<string, mixed>, string|null}> */
	public static function suspendedResults(): array {
		$suspended = static fn (mixed $reason, array $extra = []): array => [
			'error' => 'tenant_suspended',
			'tenant_suspended' => true,
			'reason' => $reason,
		] + $extra;
		return [
			'payment overdue' => [$suspended('payment_overdue'), 'payment_overdue'],
			'subscription paused' => [$suspended('subscription_paused'), 'subscription_paused'],
			'no reason' => [$suspended(null), null],
			'unknown reason and an extra field' => [$suspended('other', ['message' => 'gateway text']), null],
		];
	}

	/** @param array<string, mixed> $result */
	#[DataProvider('suspendedResults')]
	public function testVectorStatusIsA402WithoutReason(array $result, ?string $reason): void {
		$this->client->method('getVectorSyncStatus')->willReturn($result);

		$response = $this->controller->vectorStatus();

		$this->assertSame(Http::STATUS_PAYMENT_REQUIRED, $response->getStatus());
		$this->assertSame([
			'success' => false,
			'code' => 'tenant_suspended',
			'error' => 'This service is suspended.',
		], $response->getData());
	}

	/** @param array<string, mixed> $result */
	#[DataProvider('suspendedResults')]
	public function testServerStatusIsA402WithReason(array $result, ?string $reason): void {
		$this->client->method('getStatus')->willReturn($result);

		$response = $this->controller->serverStatus();

		$this->assertSame(Http::STATUS_PAYMENT_REQUIRED, $response->getStatus());
		$this->assertSame([
			'success' => false,
			'code' => 'tenant_suspended',
			'reason' => $reason,
			'error' => 'This service is suspended.',
		], $response->getData());
	}

	/** @param array<string, mixed> $result */
	#[DataProvider('suspendedResults')]
	public function testAdminVectorStatusIsA402WithReason(array $result, ?string $reason): void {
		$this->client->method('getVectorSyncStatus')->willReturn($result);

		$response = $this->controller->adminVectorStatus();

		$this->assertSame(Http::STATUS_PAYMENT_REQUIRED, $response->getStatus());
		$this->assertSame([
			'success' => false,
			'code' => 'tenant_suspended',
			'reason' => $reason,
			'error' => 'This service is suspended.',
		], $response->getData());
	}

	public function testOtherErrorsStay500(): void {
		$this->client->method('getStatus')->willReturn(['error' => 'Unexpected HTTP 402 from MCP server']);
		$this->client->method('getVectorSyncStatus')->willReturn(['error' => 'Unexpected HTTP 402 from MCP server']);

		foreach ([
			$this->controller->vectorStatus(),
			$this->controller->serverStatus(),
			$this->controller->adminVectorStatus(),
		] as $response) {
			$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
			$this->assertArrayNotHasKey('code', $response->getData());
		}
	}
}
