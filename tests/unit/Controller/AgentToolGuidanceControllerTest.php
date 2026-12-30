<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Controller;

use OCA\Astrolabe\AppInfo\Application;
use OCA\Astrolabe\Controller\AgentToolGuidanceController;
use OCA\Astrolabe\Service\Assistant\AgentLoop;
use OCA\Astrolabe\Settings\Admin as AdminSettings;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\IAppConfig;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The admin-only route behind the "Tool guidance for the model" setting. */
final class AgentToolGuidanceControllerTest extends TestCase {
	/** @var array<string, string> app config, by key */
	private array $stored = [];

	private function controller(): AgentToolGuidanceController {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => $app === Application::APP_ID ? ($this->stored[$key] ?? $default) : $default,
		);
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->stored[$key] = $value;
				return true;
			},
		);
		$appConfig->method('deleteKey')->willReturnCallback(
			function (string $app, string $key): void {
				unset($this->stored[$key]);
			},
		);
		return new AgentToolGuidanceController(Application::APP_ID, $this->createMock(IRequest::class), $appConfig);
	}

	private function seed(): void {
		$this->stored = [
			AdminSettings::SETTING_AGENT_TOOL_GUIDANCE => 'Old guidance.',
			AdminSettings::SETTING_AGENT_TOOL_GUIDANCE_BASE => AgentLoop::builtInGuidanceFingerprint(),
		];
	}

	public function testSavingAValueStoresItTrimmedWithTheBuiltInFingerprint(): void {
		$response = $this->controller()->save("  Prefer the calendar tool for dates.\n");

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame([
			AdminSettings::SETTING_AGENT_TOOL_GUIDANCE => 'Prefer the calendar tool for dates.',
			AdminSettings::SETTING_AGENT_TOOL_GUIDANCE_BASE => hash('sha256', AgentLoop::BUILT_IN_GUIDANCE),
		], $this->stored);
		$this->assertFalse($response->getData()['stale']);
	}

	/** @return iterable<string, array{string}> */
	public static function resets(): iterable {
		yield 'empty' => [''];
		yield 'whitespace only' => [" \n\t "];
		yield 'the built-in text' => [AgentLoop::BUILT_IN_GUIDANCE];
		yield 'the built-in text with surrounding whitespace' => ["\n" . AgentLoop::BUILT_IN_GUIDANCE . "\n"];
	}

	#[DataProvider('resets')]
	public function testSavingAResetValueDeletesBothKeys(string $value): void {
		$this->seed();

		$response = $this->controller()->save($value);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame([], $this->stored);
		$this->assertSame('', $response->getData()['value']);
		$this->assertSame(AgentLoop::BUILT_IN_GUIDANCE, $response->getData()['builtIn']);
	}

	public function testAValueOverTheLimitIsRefusedAndNothingIsStored(): void {
		$this->seed();
		$before = $this->stored;

		$response = $this->controller()->save(str_repeat('é', AgentLoop::MAX_GUIDANCE_CHARS + 1));

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertArrayHasKey('error', $response->getData());
		$this->assertSame($before, $this->stored);
	}

	public function testAValueAtTheLimitIsStored(): void {
		$value = str_repeat('é', AgentLoop::MAX_GUIDANCE_CHARS);

		$this->assertSame(Http::STATUS_OK, $this->controller()->save($value)->getStatus());
		$this->assertSame($value, $this->stored[AdminSettings::SETTING_AGENT_TOOL_GUIDANCE]);
	}

	public function testTheLimitAppliesToTheTrimmedValue(): void {
		$value = str_repeat('é', AgentLoop::MAX_GUIDANCE_CHARS);

		$this->assertSame(Http::STATUS_OK, $this->controller()->save("  \n" . $value . "\n  ")->getStatus());
		$this->assertSame($value, $this->stored[AdminSettings::SETTING_AGENT_TOOL_GUIDANCE]);
	}

	public function testGetReportsStaleWhenTheStoredFingerprintDiffers(): void {
		$this->seed();
		$this->assertFalse($this->controller()->get()->getData()['stale']);

		$this->stored[AdminSettings::SETTING_AGENT_TOOL_GUIDANCE_BASE] = hash('sha256', 'an older built-in guidance');
		$data = $this->controller()->get()->getData();

		$this->assertTrue($data['stale']);
		$this->assertSame('Old guidance.', $data['value']);
		$this->assertSame(AgentLoop::BUILT_IN_GUIDANCE, $data['builtIn']);
	}

	public function testNothingStoredIsNotStale(): void {
		$this->assertSame(
			['value' => '', 'builtIn' => AgentLoop::BUILT_IN_GUIDANCE, 'stale' => false],
			$this->controller()->get()->getData(),
		);
	}

	/** Without #[NoAdminRequired], Nextcloud's security middleware lets admins only. */
	public function testTheRouteIsAdminOnly(): void {
		foreach (['get', 'save'] as $method) {
			$attributes = (new \ReflectionMethod(AgentToolGuidanceController::class, $method))->getAttributes(NoAdminRequired::class);
			$this->assertSame([], $attributes, $method);
		}
		// require_once returns the array only on the first load; nothing else in the unit tier loads routes.php.
		$routes = require_once __DIR__ . '/../../../appinfo/routes.php';
		$this->assertIsArray($routes);
		$found = array_values(array_filter(
			$routes['routes'],
			static fn (array $r): bool => str_starts_with($r['name'], 'agent_tool_guidance#'),
		));
		$this->assertSame(
			[['agent_tool_guidance#get', '/api/admin/agent-tool-guidance', 'GET'], ['agent_tool_guidance#save', '/api/admin/agent-tool-guidance', 'PUT']],
			array_map(static fn (array $r): array => [$r['name'], $r['url'], $r['verb']], $found),
		);
	}
}
