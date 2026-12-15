<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Settings;

use OCA\Astrolabe\Service\BackgroundSyncCredentialStorage;
use OCA\Astrolabe\Service\McpServerClient;
use OCA\Astrolabe\Service\SearchSources;
use OCA\Astrolabe\Settings\Personal;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The personal settings page when the MCP server status is an error: a
 * suspension by the hosting gateway is not shown as a connectivity problem.
 */
final class PersonalTest extends TestCase {
	private McpServerClient&MockObject $client;

	protected function setUp(): void {
		parent::setUp();
		$this->client = $this->createMock(McpServerClient::class);
		$this->client->method('getPublicServerUrl')->willReturn('https://mcp.example.test');
	}

	private function form(): TemplateResponse {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$l = $this->createMock(IL10N::class);
		// Marks the text as translated, so the test sees it went through t().
		$l->method('t')->willReturnCallback(static fn (string $text): string => '[t] ' . $text);

		return (new Personal(
			$this->client,
			$session,
			$this->createMock(BackgroundSyncCredentialStorage::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(IInitialState::class),
			$this->createMock(SearchSources::class),
			$l,
		))->getForm();
	}

	/** @return array<string, array{string|null}> */
	public static function reasons(): array {
		return [
			'payment overdue' => ['payment_overdue'],
			'subscription paused' => ['subscription_paused'],
			'no reason' => [null],
		];
	}

	#[DataProvider('reasons')]
	public function testSuspensionShowsTheUserMessageOnly(?string $reason): void {
		$this->client->method('getStatus')->willReturn([
			'error' => 'tenant_suspended',
			'tenant_suspended' => true,
			'reason' => $reason,
		]);

		$response = $this->form();

		$this->assertSame('settings/suspended', $response->getTemplateName());
		$this->assertSame(
			['message' => '[t] This service is suspended. Contact your administrator.'],
			$response->getParams(),
		);
	}

	public function testOtherErrorsKeepTheConnectivityError(): void {
		$this->client->method('getStatus')->willReturn(['error' => 'Unexpected HTTP 402 from MCP server']);

		$response = $this->form();

		$this->assertSame('settings/error', $response->getTemplateName());
		$this->assertSame('Cannot connect to MCP server', $response->getParams()['error']);
		$this->assertSame('Unexpected HTTP 402 from MCP server', $response->getParams()['details']);
	}
}
