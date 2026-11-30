<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Controller;

use OCA\Astrolabe\Controller\PageController;
use OCA\Astrolabe\Service\Assistant\AssistantCapabilities;
use OCA\Astrolabe\Service\Mcp\McpUnavailableException;
use OCA\Astrolabe\Service\McpApp\ViewTools;
use OCA\Astrolabe\Service\SearchCapabilities;
use OCA\Astrolabe\Service\SearchSources;
use OCP\AppFramework\Services\IInitialState;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The search page's app-config initial state for the MCP App host
 * (ADR-0001 §5): whether the agent is available, and the viewer's tools from
 * the cached listing, which must never make the page fail to render.
 */
final class PageControllerTest extends TestCase {
	private const VIEW_TOOLS = [
		'open_document' => ['scopes' => 'files.read', 'write' => false, 'title' => 'Open Document'],
		'apply_changes' => ['scopes' => 'files.read files.write', 'write' => true, 'title' => 'Save a Changed Copy'],
	];

	/**
	 * Render the page and return the app-config it provided.
	 *
	 * @param \Closure(ViewTools): void $listing configures the ViewTools mock
	 * @return array<string, mixed>
	 */
	private function appConfig(\Closure $listing, bool $agentAvailable = false, ?string $uid = 'alice'): array {
		$provided = [];
		$initialState = $this->createMock(IInitialState::class);
		$initialState->method('provideInitialState')->willReturnCallback(
			static function (string $key, mixed $data) use (&$provided): void {
				$provided[$key] = $data;
			},
		);
		$assistant = $this->createMock(AssistantCapabilities::class);
		$assistant->method('isAgentAvailable')->willReturn($agentAvailable);
		$assistant->method('getSummaryModes')->willReturn([]);
		$viewTools = $this->createMock(ViewTools::class);
		$listing($viewTools);
		$userSession = $this->createMock(IUserSession::class);
		if ($uid !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$userSession->method('getUser')->willReturn($user);
		}

		$controller = new PageController(
			'astrolabe',
			$this->createMock(IRequest::class),
			$this->createMock(IAppConfig::class),
			$initialState,
			$this->createMock(SearchSources::class),
			$this->createMock(SearchCapabilities::class),
			$assistant,
			$viewTools,
			$userSession,
			$this->createMock(LoggerInterface::class),
		);
		$controller->index();

		$this->assertArrayHasKey('app-config', $provided);
		$this->assertIsArray($provided['app-config']);
		/** @var array<string, mixed> */
		return $provided['app-config'];
	}

	public function testListsTheViewerToolsForTheDocumentViewer(): void {
		$config = $this->appConfig(function (ViewTools $viewTools): void {
			$viewTools->expects($this->once())->method('forView')
				->with('alice', ViewTools::DOCUMENT_VIEWER_URI)
				->willReturn(self::VIEW_TOOLS);
		});

		$this->assertSame(['open_document', 'apply_changes'], $config['mcpAppTools']);
	}

	public function testAnEmptyListingOffersNoViewer(): void {
		$config = $this->appConfig(static function (ViewTools $viewTools): void {
			$viewTools->method('forView')->willReturn([]);
		});

		$this->assertSame([], $config['mcpAppTools']);
	}

	public function testAnUnreachableServerStillRendersThePage(): void {
		$config = $this->appConfig(static function (ViewTools $viewTools): void {
			$viewTools->method('forView')->willThrowException(new McpUnavailableException('Astrolabe could not reach the MCP server.'));
		});

		$this->assertSame([], $config['mcpAppTools']);
	}

	/** Not only the documented exception: any failure of the listing falls back. */
	public function testAnyListingFailureStillRendersThePage(): void {
		$config = $this->appConfig(static function (ViewTools $viewTools): void {
			$viewTools->method('forView')->willThrowException(new \TypeError('unexpected listing'));
		});

		$this->assertSame([], $config['mcpAppTools']);
	}

	public function testNoUserMeansNoListing(): void {
		$config = $this->appConfig(function (ViewTools $viewTools): void {
			$viewTools->expects($this->never())->method('forView');
		}, uid: null);

		$this->assertSame([], $config['mcpAppTools']);
	}

	public function testPassesAgentAvailability(): void {
		$none = static function (ViewTools $viewTools): void {
			$viewTools->method('forView')->willReturn([]);
		};

		$this->assertTrue($this->appConfig($none, agentAvailable: true)['agentAvailable']);
		$this->assertFalse($this->appConfig($none, agentAvailable: false)['agentAvailable']);
	}
}
