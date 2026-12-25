<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Controller;

use OCA\Astrolabe\Controller\ApprovalConfirmationController;
use OCA\Astrolabe\Db\ApprovalConfirmationMapper;
use OCA\Astrolabe\Tests\Unit\Db\InMemoryApprovalConfirmationMapper;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** The C3 consumption endpoint the MCP server calls before a person-confirmed tool runs. */
final class ApprovalConfirmationControllerTest extends TestCase {
	private const NOW = 1_800_000_000;
	private const TOOL = 'example_apply_person';

	private InMemoryApprovalConfirmationMapper $mapper;
	private int $now = self::NOW;

	protected function setUp(): void {
		parent::setUp();
		$this->mapper = new InMemoryApprovalConfirmationMapper($this->createMock(IDBConnection::class));
		$this->mapper->record('alice', self::TOOL, hash('sha256', 'tok-1'), self::NOW - 60);
	}

	/** @param array<string, mixed> $params */
	private function consume(array $params): Http\JSONResponse {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $key): mixed => $params[$key] ?? null);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$controller = new ApprovalConfirmationController('astrolabe', $request, $this->mapper, $time, $this->createMock(LoggerInterface::class));
		return $controller->consume();
	}

	/** @return array<string, mixed> */
	private static function body(string $user = 'alice', string $tool = self::TOOL, string $token = 'tok-1'): array {
		return ['user_id' => $user, 'tool' => $tool, 'token_hash' => hash('sha256', $token)];
	}

	public function testAMatchIsConfirmedWithTheTimeItWasRecorded(): void {
		$response = $this->consume(self::body());

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['confirmed' => true, 'confirmed_at' => self::NOW - 60], $response->getData());
	}

	public function testASpentConfirmationIsNotFound(): void {
		$this->consume(self::body());
		$response = $this->consume(self::body());

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame(['confirmed' => false], $response->getData());
	}

	public function testAnExpiredConfirmationIsNotFound(): void {
		$this->now = self::NOW - 60 + ApprovalConfirmationMapper::TTL;
		$response = $this->consume(self::body());

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame(['confirmed' => false], $response->getData());
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function noMatch(): iterable {
		yield 'unknown token' => [self::body(token: 'tok-2')];
		yield 'other user' => [self::body(user: 'bob')];
		yield 'other tool' => [self::body(tool: 'example_other')];
	}

	/** @param array<string, mixed> $body */
	#[DataProvider('noMatch')]
	public function testNoMatchIsNotFoundAndLeavesTheRow(array $body): void {
		$response = $this->consume($body);

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame(['confirmed' => false], $response->getData());
		$this->assertCount(1, $this->mapper->rows);
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function malformed(): iterable {
		yield 'empty' => [[]];
		yield 'no user' => [['tool' => self::TOOL, 'token_hash' => hash('sha256', 'x')]];
		yield 'user not a string' => [['user_id' => 7, 'tool' => self::TOOL, 'token_hash' => hash('sha256', 'x')]];
		yield 'empty tool' => [['user_id' => 'alice', 'tool' => '', 'token_hash' => hash('sha256', 'x')]];
		yield 'plaintext token' => [['user_id' => 'alice', 'tool' => self::TOOL, 'token_hash' => 'tok-1']];
		yield 'uppercase hash' => [['user_id' => 'alice', 'tool' => self::TOOL, 'token_hash' => strtoupper(hash('sha256', 'tok-1'))]];
		yield 'hash with a newline' => [['user_id' => 'alice', 'tool' => self::TOOL, 'token_hash' => hash('sha256', 'tok-1') . "\n"]];
		yield 'hash as a list' => [['user_id' => 'alice', 'tool' => self::TOOL, 'token_hash' => [hash('sha256', 'tok-1')]]];
	}

	/** @param array<string, mixed> $body */
	#[DataProvider('malformed')]
	public function testAMalformedBodyIsABadRequest(array $body): void {
		$response = $this->consume($body);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertCount(1, $this->mapper->rows);
	}

	/** SecurityMiddleware makes a method admin-only unless it carries one of these. */
	public function testTheRouteIsAdminOnly(): void {
		$method = new \ReflectionMethod(ApprovalConfirmationController::class, 'consume');

		$this->assertSame([], $method->getAttributes(NoAdminRequired::class));
		$this->assertSame([], $method->getAttributes(PublicPage::class));
		$this->assertStringNotContainsString('@NoAdminRequired', (string)$method->getDocComment());
	}

	public function testTheRouteIsRegistered(): void {
		/** @var array{routes: list<array{name: string, url: string, verb: string}>} $routes */
		// Not require_once: it returns true, not the routes, once another test loaded the file.
		$routes = require dirname(__DIR__, 3) . '/appinfo/routes.php'; // NOSONAR
		$this->assertContains(
			['name' => 'approval_confirmation#consume', 'url' => '/api/v1/approvals/confirmations/consume', 'verb' => 'POST'],
			$routes['routes'],
		);
	}
}
