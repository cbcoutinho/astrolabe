<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Service\Assistant;

use OCA\Astrolabe\Service\Assistant\AssistantCapabilities;
use OCP\IAppConfig;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\TaskTypes\AnalyzeImages;
use OCP\TaskProcessing\TaskTypes\TextToTextChatWithTools;
use OCP\TaskProcessing\TaskTypes\TextToTextSummary;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Astrolabe never generates text itself, so every Assistant feature is gated on a
 * TaskProcessing provider the admin installed separately. These tests pin the
 * degradation behaviour: missing providers must remove features, not break.
 */
final class AssistantCapabilitiesTest extends TestCase {
	private IManager&MockObject $taskProcessing;
	private IAppConfig&MockObject $appConfig;

	protected function setUp(): void {
		parent::setUp();
		$this->taskProcessing = $this->createMock(IManager::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
	}

	/**
	 * @param list<string> $availableTaskTypes
	 */
	private function service(array $availableTaskTypes, bool $agentEnabled = false): AssistantCapabilities {
		$this->taskProcessing->method('getAvailableTaskTypeIds')->willReturn($availableTaskTypes);
		$this->appConfig->method('getValueBool')->willReturn($agentEnabled);

		return new AssistantCapabilities(
			$this->taskProcessing,
			$this->appConfig,
			$this->createMock(LoggerInterface::class),
		);
	}

	/**
	 * Registration cannot ask IManager, so reading the task types records
	 * whether a multimodal chat provider exists, writing only on a change.
	 */
	public function testReadingTheTaskTypesRecordsWhetherAMultimodalChatProviderExists(): void {
		$this->appConfig->expects($this->once())->method('setValueBool')
			->with('astrolabe', AssistantCapabilities::MULTIMODAL_CHAT_KNOWN, true);

		$this->assertTrue($this->service(['core:text2text:multimodal-chatwithtools'])->isMultimodalChatAvailable());
	}

	public function testAnUnchangedMultimodalFlagIsNotWrittenAgain(): void {
		$this->appConfig->expects($this->never())->method('setValueBool');

		$this->assertFalse($this->service([TextToTextChatWithTools::ID])->isMultimodalChatAvailable());
	}

	/**
	 * The agent needs both halves: admin consent and a tool-calling model. Consent
	 * alone would register a provider that fails on its first tool call, and a
	 * model without consent would silently take over the Assistant's chat.
	 */
	public function testAgentNeedsBothOptInAndAToolCallingModel(): void {
		$this->assertFalse(
			$this->service([TextToTextChatWithTools::ID], agentEnabled: false)->isAgentAvailable(),
			'opt-in is required',
		);
	}

	public function testAgentUnavailableWithoutAToolCallingModel(): void {
		$this->assertFalse(
			$this->service([TextToTextSummary::ID], agentEnabled: true)->isAgentAvailable(),
			'a summary-only provider cannot drive the agent loop',
		);
	}

	public function testAgentAvailableWhenOptedInWithAToolCallingModel(): void {
		$this->assertTrue(
			$this->service([TextToTextChatWithTools::ID], agentEnabled: true)->isAgentAvailable(),
		);
	}

	/**
	 * The admin hint (ADR-0001 §4): a summary provider without a tool-calling one.
	 * One decision over the two task types: each combination is pinned, plus noise.
	 */
	public function testSummaryNeedsAToolCallingProviderOnlyWhenOneIsMissing(): void {
		$cases = [
			[[TextToTextSummary::ID], true],
			[[TextToTextSummary::ID, AnalyzeImages::ID], true],
			[[TextToTextSummary::ID, TextToTextChatWithTools::ID], false],
			[[TextToTextChatWithTools::ID], false],
			[[], false],
		];
		foreach ($cases as [$types, $expected]) {
			$taskProcessing = $this->createMock(IManager::class);
			$taskProcessing->method('getAvailableTaskTypeIds')->willReturn($types);
			$service = new AssistantCapabilities($taskProcessing, $this->appConfig, $this->createMock(LoggerInterface::class));
			$this->assertSame($expected, $service->summaryNeedsToolCallingProvider(), implode(',', $types));
		}
	}

	/**
	 * Capabilities are served on every OCS capabilities request and page render, so
	 * a TaskProcessing failure must degrade to "no AI features" rather than break
	 * the app shell.
	 */
	public function testTaskProcessingFailureDegradesToNoFeatures(): void {
		$this->taskProcessing->method('getAvailableTaskTypeIds')
			->willThrowException(new \RuntimeException('task processing is down'));

		$service = new AssistantCapabilities(
			$this->taskProcessing,
			$this->appConfig,
			$this->createMock(LoggerInterface::class),
		);

		$this->assertFalse($service->summaryNeedsToolCallingProvider());
	}
}
