<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Controller;

use OCA\Astrolabe\Controller\PersonSessionCheckController;
use OCA\Astrolabe\Service\McpApp\InteractiveSession;
use OCP\AppFramework\Http;
use OCP\IConfig;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

/** The flag-guarded test-only endpoint behind the e2e login-type tests. */
final class PersonSessionCheckControllerTest extends TestCase {
	private function controller(bool $flag, bool $allows): PersonSessionCheckController {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')
			->with(PersonSessionCheckController::SYSTEM_FLAG, false)
			->willReturn($flag);
		$session = $this->createMock(InteractiveSession::class);
		$session->method('allowsConfirmation')->willReturn($allows);
		return new PersonSessionCheckController('astrolabe', $this->createMock(IRequest::class), $config, $session);
	}

	public function testIsNotFoundWhileTheSystemFlagIsUnset(): void {
		foreach ([true, false] as $allows) {
			$response = $this->controller(false, $allows)->check();
			$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
			$this->assertSame([], $response->getData());
		}
	}

	public function testRefusesWithTheSessionCodeLikeCallTool(): void {
		$response = $this->controller(true, false)->check();

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame(InteractiveSession::REFUSAL_CODE, $response->getData()['code']);
	}

	public function testAnInteractiveSessionPasses(): void {
		$response = $this->controller(true, true)->check();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['interactive' => true], $response->getData());
	}
}
