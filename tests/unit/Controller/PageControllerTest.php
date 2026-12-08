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
use OCP\ICache;
use OCP\ICacheFactory;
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
		'open_document' => ['scopes' => 'files.read', 'write' => false, 'title' => 'Open Document', 'params' => ['file_id', 'chunk_index']],
		'apply_changes' => ['scopes' => 'files.read files.write', 'write' => true, 'title' => 'Save a Changed Copy', 'params' => []],
	];
	private const RECORD_TOOLS = [
		'open_record' => ['scopes' => 'deck.read mail.read news.read notes.read', 'write' => false, 'title' => 'Open Record', 'params' => ['doc_type', 'doc_id', 'chunk_start', 'chunk_end']],
	];

	/**
	 * Render the page and return the app-config it provided.
	 *
	 * @param \Closure(ViewTools): void $listing configures the ViewTools mock
	 * @return array<string, mixed>
	 */
	private function appConfig(\Closure $listing, bool $agentAvailable = false, ?string $uid = 'alice'): array {
		$viewTools = $this->createMock(ViewTools::class);
		$listing($viewTools);
		return $this->render($viewTools, $this->arrayCacheFactory(), $agentAvailable, $uid);
	}

	/**
	 * Render the page with the given listing and cache.
	 *
	 * @return array<string, mixed>
	 */
	private function render(ViewTools $viewTools, ICacheFactory $cacheFactory, bool $agentAvailable = false, ?string $uid = 'alice'): array {
		$provided = [];
		$initialState = $this->createMock(IInitialState::class);
		$initialState->method('provideInitialState')->willReturnCallback(
			static function (string $key, mixed $data) use (&$provided): void {
				$provided[$key] = $data;
			},
		);
		$assistant = $this->createMock(AssistantCapabilities::class);
		$assistant->method('isAgentAvailable')->willReturn($agentAvailable);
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
			$cacheFactory,
		);
		$controller->index();

		$this->assertArrayHasKey('app-config', $provided);
		$this->assertIsArray($provided['app-config']);
		/** @var array<string, mixed> */
		return $provided['app-config'];
	}

	public function testListsTheToolsOfEachViewUnderItsOwnKey(): void {
		$listed = [];
		$config = $this->appConfig(function (ViewTools $viewTools) use (&$listed): void {
			$viewTools->expects($this->exactly(2))->method('forView')
				->willReturnCallback(static function (string $userId, string $uri) use (&$listed): array {
					$listed[] = [$userId, $uri];
					return $uri === ViewTools::RECORD_VIEWER_URI ? self::RECORD_TOOLS : self::VIEW_TOOLS;
				});
		});

		$this->assertSame([['alice', ViewTools::DOCUMENT_VIEWER_URI], ['alice', ViewTools::RECORD_VIEWER_URI]], $listed);
		$this->assertSame(['open_document' => ['file_id', 'chunk_index'], 'apply_changes' => []], $config['mcpAppTools']);
		$this->assertSame(['open_record' => ['doc_type', 'doc_id', 'chunk_start', 'chunk_end']], $config['mcpRecordTools']);
	}

	/** open_record's doc_type enum reaches the page, so the server decides which records open. */
	public function testPassesTheRecordViewersDocTypesFromTheListing(): void {
		$recordTools = ['open_record' => self::RECORD_TOOLS['open_record'] + [
			'enums' => ['doc_type' => ['note', 'deck_card', 'news_item', 'mail_message', 'collective_page']],
		]];
		$config = $this->appConfig(function (ViewTools $viewTools) use ($recordTools): void {
			$viewTools->method('forView')->willReturnCallback(
				static fn (string $userId, string $uri): array => $uri === ViewTools::RECORD_VIEWER_URI ? $recordTools : self::VIEW_TOOLS,
			);
		});

		$this->assertSame(['note', 'deck_card', 'news_item', 'mail_message', 'collective_page'], $config['mcpRecordDocTypes']);
		$this->assertSame(['open_record' => ['doc_type', 'doc_id', 'chunk_start', 'chunk_end']], $config['mcpRecordTools']);
	}

	/** Without a published enum (or without open_record) the page gets null and keeps its defaults. */
	public function testRecordDocTypesAreNullWithoutAnEnum(): void {
		$config = $this->appConfig(function (ViewTools $viewTools): void {
			$viewTools->method('forView')->willReturnCallback(
				static fn (string $userId, string $uri): array => $uri === ViewTools::RECORD_VIEWER_URI ? self::RECORD_TOOLS : self::VIEW_TOOLS,
			);
		});
		$this->assertNull($config['mcpRecordDocTypes']);

		$config = $this->appConfig(static function (ViewTools $viewTools): void {
			$viewTools->method('forView')->willReturn([]);
		});
		$this->assertNull($config['mcpRecordDocTypes']);
	}

	/** A server without the record viewer (before 0.237.0) still offers the document viewer. */
	public function testAFailedRecordListingKeepsTheDocumentViewer(): void {
		$viewTools = $this->createMock(ViewTools::class);
		$viewTools->method('forView')->willReturnCallback(static function (string $userId, string $uri): array {
			if ($uri === ViewTools::RECORD_VIEWER_URI) {
				throw new \RuntimeException('Resource not found');
			}
			return self::VIEW_TOOLS;
		});
		$cacheFactory = $this->arrayCacheFactory();

		$config = $this->render($viewTools, $cacheFactory);
		$this->assertSame([], $config['mcpRecordTools']);
		$this->assertSame(['open_document' => ['file_id', 'chunk_index'], 'apply_changes' => []], $config['mcpAppTools']);
		// Only the record view's failure is remembered: the next render still lists documents.
		$this->assertSame(['open_document' => ['file_id', 'chunk_index'], 'apply_changes' => []], $this->render($viewTools, $cacheFactory)['mcpAppTools']);
		$this->assertSame([ViewTools::EMPTY_TTL], $this->ttls);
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

	/** A failed listing is remembered per user, so the next render skips the round trips. */
	public function testASecondRenderAfterAFailureDoesNotListAgain(): void {
		$viewTools = $this->createMock(ViewTools::class);
		// Once per view on the first render, then not at all.
		$viewTools->expects($this->exactly(2))->method('forView')
			->willThrowException(new McpUnavailableException('Astrolabe could not reach the MCP server.'));
		$cacheFactory = $this->arrayCacheFactory();

		$this->assertSame([], $this->render($viewTools, $cacheFactory)['mcpAppTools']);
		$this->assertSame([], $this->render($viewTools, $cacheFactory)['mcpAppTools']);
		$this->assertSame([ViewTools::EMPTY_TTL, ViewTools::EMPTY_TTL], $this->ttls);
	}

	/** The remembered failure is one user's: another user is still listed. */
	public function testAFailureIsCachedPerUser(): void {
		$viewTools = $this->createMock(ViewTools::class);
		// Two views each for alice and bob; alice's second render is skipped.
		$viewTools->expects($this->exactly(4))->method('forView')
			->willReturnCallback(static function (string $userId): array {
				if ($userId === 'alice') {
					throw new McpUnavailableException('Astrolabe has no token for this user.');
				}
				return self::VIEW_TOOLS;
			});
		$cacheFactory = $this->arrayCacheFactory();

		$this->assertSame([], $this->render($viewTools, $cacheFactory, uid: 'alice')['mcpAppTools']);
		$this->assertSame(['open_document' => ['file_id', 'chunk_index'], 'apply_changes' => []], $this->render($viewTools, $cacheFactory, uid: 'bob')['mcpAppTools']);
		$this->assertSame([], $this->render($viewTools, $cacheFactory, uid: 'alice')['mcpAppTools']);
	}

	/** A successful listing is not remembered as a failure: ViewTools caches answers. */
	public function testASuccessfulListingIsNotRememberedAsAFailure(): void {
		$viewTools = $this->createMock(ViewTools::class);
		$viewTools->expects($this->exactly(4))->method('forView')->willReturn(self::VIEW_TOOLS);
		$cacheFactory = $this->arrayCacheFactory();

		$this->render($viewTools, $cacheFactory);
		$this->assertSame(['open_document' => ['file_id', 'chunk_index'], 'apply_changes' => []], $this->render($viewTools, $cacheFactory)['mcpAppTools']);
		$this->assertSame([], $this->ttls);
	}

	/** A cache that throws on read and write still renders the page with the fallback. */
	public function testABrokenCacheStillRendersThePage(): void {
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willThrowException(new \RuntimeException('cache down'));
		$cache->method('set')->willThrowException(new \RuntimeException('cache down'));
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);
		$viewTools = $this->createMock(ViewTools::class);
		$viewTools->method('forView')->willThrowException(new \TypeError('unexpected listing'));

		$this->assertSame([], $this->render($viewTools, $cacheFactory)['mcpAppTools']);
	}

	/** A cache factory that cannot build the cache still lists and renders. */
	public function testAFailingCacheFactoryStillRendersThePage(): void {
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willThrowException(new \RuntimeException('no cache'));
		$viewTools = $this->createMock(ViewTools::class);
		$viewTools->method('forView')->willReturn(self::VIEW_TOOLS);

		$this->assertSame(['open_document' => ['file_id', 'chunk_index'], 'apply_changes' => []], $this->render($viewTools, $cacheFactory)['mcpAppTools']);
	}

	/** @var list<int> the TTLs the array cache was written with */
	private array $ttls = [];

	private function arrayCacheFactory(): ICacheFactory {
		$store = [];
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(static function (string $key) use (&$store): mixed {
			return $store[$key] ?? null;
		});
		$cache->method('set')->willReturnCallback(function (string $key, mixed $value, int $ttl = 0) use (&$store): bool {
			$store[$key] = $value;
			$this->ttls[] = $ttl;
			return true;
		});
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->willReturn($cache);
		return $factory;
	}
}
