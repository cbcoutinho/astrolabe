<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Controller;

use Eris\Generators;
use Eris\TestTrait;
use Mcp\Client\Client;
use Mcp\Schema\Content\BlobResourceContents;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Result\ReadResourceResult;
use Mcp\Schema\Tool;
use Mcp\Schema\ToolAnnotations;
use OCA\Astrolabe\Controller\McpAppController;
use OCA\Astrolabe\Service\Assistant\AgentException;
use OCA\Astrolabe\Service\Assistant\AgentLoop;
use OCA\Astrolabe\Service\Assistant\AssistantCapabilities;
use OCA\Astrolabe\Service\Mcp\McpClientFactory;
use OCA\Astrolabe\Service\Mcp\McpUnavailableException;
use OCA\Astrolabe\Service\McpApp\InteractiveSession;
use OCA\Astrolabe\Service\McpApp\PersonConfirmation;
use OCA\Astrolabe\Service\McpApp\RedactionProposals;
use OCA\Astrolabe\Service\McpApp\ViewTools;
use OCA\Astrolabe\Service\McpServerClient;
use OCA\Astrolabe\Service\McpTokenMinter;
use OCA\Astrolabe\Tests\Unit\Db\InMemoryApprovalConfirmationMapper;
use OCA\Astrolabe\Tests\Unit\PropertyGenerators;
use OCA\Astrolabe\Tests\Unit\Service\McpApp\InteractiveSessionFixture;
use OCP\AppFramework\Http;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The MCP App host proxy: which tools the view may reach (as discovered by
 * ViewTools), that writes wait for the host's confirmation, and that redaction
 * strings and review controls come only from the server-side proposal store,
 * never from the (untrusted) view.
 */
final class McpAppControllerTest extends TestCase {
	use TestTrait;

	private const ID = 'abcdefghijklmnopqrstuvwx';
	private const URI = 'ui://nextcloud-mcp/document-viewer.html';
	/** What a server before the SAR plugin publishes for the viewer (ViewTools::forView). */
	private const VIEW_TOOLS = [
		'open_document' => ['scopes' => 'files.read', 'write' => false, 'title' => 'Open Document', 'params' => ['file_id', 'redact_text', 'review']],
		'preview_changes' => ['scopes' => 'files.read', 'write' => false, 'title' => 'Preview Changes', 'params' => ['file_id', 'changes', 'etag']],
		'apply_changes' => ['scopes' => 'files.read files.write', 'write' => true, 'title' => 'Save a Changed Copy', 'params' => ['file_id', 'changes', 'etag']],
	];
	/** What the server publishes for the record viewer (0.237.0+). */
	private const RECORD_TOOLS = [
		'open_record' => ['scopes' => 'deck.read mail.read news.read notes.read', 'write' => false, 'title' => 'Open Record', 'params' => ['doc_type', 'doc_id', 'chunk_start', 'chunk_end']],
	];

	/** A plugin view opened from the navigation: its tools take no file id. */
	private const NAV_URI = 'ui://example/echo.html';
	private const NAV_TOOLS = [
		'example_open_echo' => ['scopes' => 'example.read', 'write' => false, 'title' => 'Example: open', 'params' => [],
			'launch' => ['placement' => 'navigation', 'label' => 'Example', 'icon' => 'puzzle-outline', 'mime_types' => []]],
		'example_echo' => ['scopes' => 'example.read', 'write' => false, 'title' => 'Example: echo', 'params' => ['text']],
	];

	/** A plugin view whose other tools are marked for it (`nextcloud-mcp/views`), not bound to it. */
	private const MARKED_URI = 'ui://example/home.html';

	/**
	 * What forView() makes of a listing with a bound launch tool and two marked
	 * tools, one a write that also (wrongly) publishes a launch.
	 *
	 * @return array<string, array{scopes: string, write: bool, title: string, params: list<string>, enums?: array<string, list<string>>, launch?: array{placement: string, label: string, icon: string, mime_types: list<string>}}>
	 */
	private static function markedViewTools(): array {
		$launch = ['placement' => 'navigation', 'label' => 'Example', 'icon' => 'puzzle-outline'];
		$marked = static fn (string $scope, string $effect): array => [
			ViewTools::VIEWS_META_KEY => [self::MARKED_URI], ViewTools::SCOPES_META_KEY => [$scope], ViewTools::EFFECT_META_KEY => $effect,
		];
		$tool = static fn (string $name, array $meta, bool $readOnly, ?string $title = null): Tool => new Tool(
			$name, $title, ['type' => 'object'], null, new ToolAnnotations(readOnlyHint: $readOnly), null, $meta,
		);
		return ViewTools::fromListing([
			$tool('example_save', [...$marked('example.write', 'copy'), ViewTools::LAUNCH_META_KEY => $launch], false, 'Example: save'),
			$tool('example_home', [
				'ui' => ['resourceUri' => self::MARKED_URI], ViewTools::SCOPES_META_KEY => ['example.read'],
				ViewTools::EFFECT_META_KEY => 'read', ViewTools::LAUNCH_META_KEY => $launch,
			], true),
			$tool('example_ping', $marked('example.read', 'read'), true),
		], self::MARKED_URI);
	}

	/** A plugin view with a person-confirmed tool (C7) beside an ordinary approval. */
	private const PERSON_URI = 'ui://example/inbox.html';
	private const APPROVAL = 'invented-approval-token';

	/**
	 * What forView() makes of a listing with a person-confirmed tool, an
	 * ordinary in-place approval, and a tool whose person flag is not `true`.
	 *
	 * @return array<string, array{scopes: string, write: bool, title: string, params: list<string>, person?: bool, enums?: array<string, list<string>>, launch?: array{placement: string, label: string, icon: string, mime_types: list<string>}}>
	 */
	private static function personViewTools(): array {
		$meta = static fn (array $extra): array => [
			'ui' => ['resourceUri' => self::PERSON_URI, 'visibility' => ['app']],
			ViewTools::SCOPES_META_KEY => ['example.write'], ViewTools::EFFECT_META_KEY => 'in_place', ...$extra,
		];
		$schema = ['type' => 'object', 'properties' => ['approval' => ['type' => 'string']]];
		$tool = static fn (string $name, array $extra): Tool => new Tool(
			$name, 'Example: ' . $name, $schema, null, new ToolAnnotations(readOnlyHint: false), null, $meta($extra),
		);
		return ViewTools::fromListing([
			$tool('example_submit', [ViewTools::PERSON_META_KEY => true]),
			$tool('example_apply', []),
			$tool('example_stringly', [ViewTools::PERSON_META_KEY => 'true']),
		], self::PERSON_URI);
	}

	private Client&MockObject $client;
	private RedactionProposals $proposals;
	private McpAppController $controller;
	/** @var \Closure(InteractiveSession): McpAppController */
	private \Closure $build;
	private InMemoryApprovalConfirmationMapper $confirmations;
	private McpServerClient&MockObject $mcpServer;
	private InteractiveSessionFixture $session;
	/** What the MCP server answers for C6. */
	private ?string $summary = 'Rename 2 files';
	/** @var list<array{string, string}> C6 lookups made: [token hash, tool] */
	private array $summaryLookups = [];
	private AgentLoop&MockObject $agentLoop;
	private LoggerInterface&MockObject $logger;
	private AssistantCapabilities&MockObject $assistant;
	private bool $agentAvailable = true;
	/** @var list<array{string, array<string, mixed>}> */
	private array $calls = [];
	/** @var list<string> scopes of each minted client */
	private array $minted = [];
	/** @var array<string, array{scopes: string, write: bool, title: string, params: list<string>}> what forView() lists for the document viewer */
	private array $documentTools = self::VIEW_TOOLS;
	/** Scopes no token can be minted for, as when the user lost a scope since the listing was cached. */
	private ?string $unmintable = null;

	protected function setUp(): void {
		parent::setUp();
		$store = [];
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(static function (string $key) use (&$store): mixed {
			return $store[$key] ?? null;
		});
		$cache->method('set')->willReturnCallback(static function (string $key, mixed $value) use (&$store): bool {
			$store[$key] = $value;
			return true;
		});
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);
		$random = $this->createMock(ISecureRandom::class);
		$random->method('generate')->willReturn(self::ID);
		$this->proposals = new RedactionProposals($cacheFactory, $random, $this->createMock(\Psr\Log\LoggerInterface::class));

		$this->client = $this->createMock(Client::class);
		$this->client->method('callTool')->willReturnCallback(function (string $name, array $args): CallToolResult {
			$this->calls[] = [$name, $args];
			return new CallToolResult([new TextContent('ok')]);
		});
		$clientFactory = $this->createMock(McpClientFactory::class);
		$clientFactory->method('connect')->willReturnCallback(function (string $uid, string $scopes): Client {
			$this->minted[] = $scopes;
			if ($scopes === $this->unmintable) {
				throw new McpUnavailableException('no token');
			}
			return $this->client;
		});
		$viewTools = $this->createMock(ViewTools::class);
		$viewTools->method('forView')->willReturnCallback(
			fn (string $uid, string $uri): array => match ($uri) {
				self::URI => $this->documentTools,
				ViewTools::RECORD_VIEWER_URI => self::RECORD_TOOLS,
				self::NAV_URI => self::NAV_TOOLS,
				self::MARKED_URI => self::markedViewTools(),
				self::PERSON_URI => self::personViewTools(),
				default => [],
			},
		);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$this->agentLoop = $this->createMock(AgentLoop::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->assistant = $this->createMock(AssistantCapabilities::class);
		$this->assistant->method('isAgentAvailable')->willReturnCallback(fn (): bool => $this->agentAvailable);
		$this->confirmations = new InMemoryApprovalConfirmationMapper($this->createMock(IDBConnection::class));
		$this->mcpServer = $this->createMock(McpServerClient::class);
		$this->mcpServer->method('getApprovalSummary')->willReturnCallback(function (string $token, string $hash, string $tool): ?string {
			$this->summaryLookups[] = [$hash, $tool];
			return $this->summary;
		});
		$minter = $this->createMock(McpTokenMinter::class);
		$minter->method('mintForUser')->willReturn('invented-user-token');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_800_000_000);
		$personConfirmation = new PersonConfirmation($this->mcpServer, $minter, $this->confirmations, $time, $this->createMock(LoggerInterface::class));
		$this->session = new InteractiveSessionFixture($this);
		$this->build = fn (InteractiveSession $session): McpAppController => new McpAppController(
			'astrolabe',
			$this->createMock(IRequest::class),
			$clientFactory,
			$this->agentLoop,
			$userSession,
			$this->proposals,
			$viewTools,
			$this->logger,
			$this->assistant,
			$personConfirmation,
			$session,
		);
		$this->controller = ($this->build)($this->session->browser());
	}

	public function testRefusesToolsTheViewMayNotCall(): void {
		$response = $this->controller->callTool('nc_webdav_delete_resource', ['path' => '/'], self::URI);

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame([], $this->calls);
	}

	public function testRefusesACallFromANonUiView(): void {
		$response = $this->controller->callTool('open_document', ['file_id' => 7], 'https://evil.example/x.html');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame([], $this->calls);
	}

	public function testRefusesAnOverlongViewUri(): void {
		$response = $this->controller->callTool('open_document', ['file_id' => 7], 'ui://' . str_repeat('a', 600));

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame([], $this->minted);
	}

	public function testAServerOfferingNoToolsIsReportedAsPossiblyOutdated(): void {
		$response = $this->controller->callTool('open_document', ['file_id' => 7], 'ui://nextcloud-mcp/other.html');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertStringContainsString('updated', json_encode($response->getData(), JSON_THROW_ON_ERROR));
	}

	/** Only the host sets $confirmed, after asking; the view cannot skip it. */
	public function testAWriteWaitsForTheHostsConfirmation(): void {
		$response = $this->controller->callTool('apply_changes', ['file_id' => 7, 'etag' => 'e1'], self::URI);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertTrue($response->getData()['confirm']);
		// The host names the change in its confirmation.
		$this->assertSame('Save a Changed Copy', $response->getData()['title']);
		$this->assertSame([], $this->calls);
	}

	public function testABadWriteIsRefusedBeforeAskingTheUser(): void {
		$response = $this->controller->callTool('apply_changes', ['file_id' => 'x'], self::URI);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testConfirmedChangesNothingForAReadTool(): void {
		$response = $this->controller->callTool('preview_changes', ['file_id' => 7], self::URI, true);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['files.read'], $this->minted);
	}

	public function testEachCallIsMintedWithItsToolsOwnScopes(): void {
		$this->controller->callTool('preview_changes', ['file_id' => 7], self::URI);
		$this->controller->callTool('apply_changes', ['file_id' => 7, 'etag' => 'e1'], self::URI, true);

		$this->assertSame(['files.read', 'files.read files.write'], $this->minted);
	}

	/** The launch result's `can.save` needs files.write on its token, so it gets the view's scopes. */
	public function testTheLaunchCallIsMintedWithTheViewsScopes(): void {
		$response = $this->controller->callTool('open_document', ['file_id' => 7], self::URI);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['files.read files.write'], $this->minted);
	}

	/** Only the launch tool is widened: the view's other tools keep their own scopes. */
	public function testOnlyTheLaunchCallGetsTheViewsScopes(): void {
		$this->controller->callTool('preview_changes', ['file_id' => 7], self::URI);
		$this->controller->callTool('open_document', ['file_id' => 7], self::URI);
		$this->controller->callTool('preview_changes', ['file_id' => 7], self::URI);

		$this->assertSame(['files.read', 'files.read files.write', 'files.read'], $this->minted);
	}

	/** Without files.write the server lists no apply_changes, and the viewer still opens, read-only. */
	public function testAUserWithoutFilesWriteStillOpensReadOnly(): void {
		$this->documentTools = array_diff_key(self::VIEW_TOOLS, ['apply_changes' => true]);

		$response = $this->controller->callTool('open_document', ['file_id' => 7], self::URI);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['files.read'], $this->minted);
		$this->assertSame([['open_document', ['file_id' => 7]]], $this->calls);
	}

	/** A stale listing may name a scope the user lost: the launch falls back to its own scopes. */
	public function testALaunchWhoseViewScopesCannotBeMintedOpensWithItsOwn(): void {
		$this->unmintable = 'files.read files.write';

		$response = $this->controller->callTool('open_document', ['file_id' => 7], self::URI);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['files.read files.write', 'files.read'], $this->minted);
		$this->assertSame([['open_document', ['file_id' => 7]]], $this->calls);
	}

	/** Other tools have no fallback: a write never retries with fewer scopes. */
	public function testANonLaunchCallIsNotRetried(): void {
		$this->unmintable = 'files.read files.write';

		$response = $this->controller->callTool('apply_changes', ['file_id' => 7, 'etag' => 'e1'], self::URI, true);

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame(['files.read files.write'], $this->minted);
		$this->assertSame([], $this->calls);
	}

	/** A redaction proposal still reaches the launch call made with the view's scopes. */
	public function testAProposalOpensWithTheViewsScopes(): void {
		$id = $this->proposals->store('alice', 7, ['Jane Doe']);

		$this->controller->callTool('open_document', ['file_id' => 7, 'proposal' => $id], self::URI);

		$this->assertSame(['files.read files.write'], $this->minted);
		$this->assertSame('open_document', $this->calls[0][0]);
		$this->assertArrayHasKey('redact_text', $this->calls[0][1]);
	}

	public function testADiscoveryFailureIsLoggedAndNotRelayed(): void {
		$viewTools = $this->createMock(ViewTools::class);
		$viewTools->method('forView')->willThrowException(new \RuntimeException('http://mcp.internal:8000 401'));
		$this->logger->expects($this->once())->method('warning');
		$controller = new McpAppController(
			'astrolabe',
			$this->createMock(IRequest::class),
			$this->createMock(McpClientFactory::class),
			$this->agentLoop,
			$this->createMock(IUserSession::class),
			$this->proposals,
			$viewTools,
			$this->logger,
			$this->assistant,
			$this->createMock(PersonConfirmation::class),
			$this->createMock(InteractiveSession::class),
		);

		$response = $controller->callTool('open_document', ['file_id' => 7], self::URI);

		$this->assertSame(Http::STATUS_BAD_GATEWAY, $response->getStatus());
		$this->assertStringNotContainsString('internal', json_encode($response->getData(), JSON_THROW_ON_ERROR));
	}

	public function testSwapsTheProposalIdForTheStoredTextsAndReview(): void {
		$review = ['heading' => 'People', 'buttons' => [['label' => 'Only A', 'set' => 'only', 'groups' => ['Person A']]]];
		$id = $this->proposals->store('alice', 7, [['text' => 'Jane Doe', 'group' => 'Person A']], $review);

		$response = $this->controller->callTool('open_document', ['file_id' => 7, 'proposal' => $id], self::URI);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame([['open_document', [
			'file_id' => 7,
			'redact_text' => [['text' => 'Jane Doe', 'group' => 'Person A']],
			'review' => $review,
		]]], $this->calls);
	}

	/** The view is untrusted: whatever it sends for these is dropped. */
	public function testDropsClientSuppliedRedactTextAndReview(): void {
		$this->controller->callTool('open_document', [
			'file_id' => 7,
			'redact_text' => ['injected'],
			'review' => ['heading' => 'injected'],
		], self::URI);

		$this->assertSame([['open_document', ['file_id' => 7]]], $this->calls);
	}

	/** A server whose open_document no longer redacts (nextcloud-mcp-server with the SAR plugin). */
	public function testAToolWithoutRedactTextGetsNoProposal(): void {
		$tools = self::VIEW_TOOLS;
		$tools['open_document']['params'] = ['file_id', 'chunk_index'];
		$this->documentTools = $tools;
		$id = $this->proposals->store('alice', 7, ['Jane Doe']);

		$this->controller->callTool('open_document', ['file_id' => 7, 'proposal' => $id], self::URI);

		// The id is passed on as sent, never resolved to the stored texts.
		$this->assertSame([['open_document', ['file_id' => 7, 'proposal' => $id]]], $this->calls);
	}

	public function testAnotherUsersOrFilesProposalOpensWithoutRegions(): void {
		$this->proposals->store('bob', 7, ['bob secret']);
		$this->controller->callTool('open_document', ['file_id' => 7, 'proposal' => self::ID], self::URI);

		$this->proposals->store('alice', 8, ['other file']);
		$this->controller->callTool('open_document', ['file_id' => 7, 'proposal' => self::ID], self::URI);

		$this->assertSame([
			['open_document', ['file_id' => 7]],
			['open_document', ['file_id' => 7]],
		], $this->calls);
	}

	public function testANavigationViewsToolsNeedNoFileId(): void {
		$response = $this->controller->callTool('example_echo', ['text' => 'hi'], self::NAV_URI);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame([['example_echo', ['text' => 'hi']]], $this->calls);
	}

	public function testLaunchingANavigationViewSendsNoArguments(): void {
		$this->controller->callTool('', [], self::NAV_URI, false, true);

		$this->assertSame([['example_open_echo', []]], $this->calls);
	}

	/** A view calls a tool marked for it with that tool's own scopes. */
	public function testAViewCallsAToolMarkedForIt(): void {
		$response = $this->controller->callTool('example_ping', [], self::MARKED_URI);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['example.read'], $this->minted);
		$this->assertSame([['example_ping', []]], $this->calls);
	}

	/** A marked write waits for the host's confirmation, as a bound one does. */
	public function testAMarkedWriteWaitsForTheHostsConfirmation(): void {
		$response = $this->controller->callTool('example_save', [], self::MARKED_URI);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertTrue($response->getData()['confirm']);
		$this->assertSame('Example: save', $response->getData()['title']);
		$this->assertSame([], $this->calls);
	}

	/**
	 * The launch is the bound tool, never a marked one that publishes a launch,
	 * and it is minted with the scopes of the marked tools too.
	 */
	public function testTheLaunchIsTheBoundToolWithTheMarkedToolsScopes(): void {
		$this->controller->callTool('example_save', [], self::MARKED_URI, false, true);

		$this->assertSame([['example_home', []]], $this->calls);
		$this->assertSame(['example.read example.write'], $this->minted);
	}

	/** A file id the page sends is checked even when the tool does not list one. */
	public function testAMalformedFileIdIsRefusedForAnyTool(): void {
		$response = $this->controller->callTool('example_echo', ['text' => 'x', 'file_id' => '1e3'], self::NAV_URI);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame([], $this->calls);
	}

	public function testOtherToolsPassArgumentsThrough(): void {
		$args = ['file_id' => 7, 'etag' => 'e1', 'review' => ['heading' => 'its own']];
		$this->controller->callTool('preview_changes', $args, self::URI);

		// A tool's own `review` (or any name a proposal also uses) is not touched.
		$this->assertSame([['preview_changes', $args]], $this->calls);
	}

	public function testViewCspDefaultsToNothingExternal(): void {
		$csp = McpAppController::viewCsp([]);

		$this->assertStringContainsString("default-src 'none'", $csp);
		$this->assertStringContainsString("connect-src 'none'", $csp);
		$this->assertStringContainsString("frame-ancestors 'self'", $csp);
		$this->assertStringContainsString("base-uri 'none'", $csp);
		$this->assertStringContainsString("form-action 'none'", $csp);
		$this->assertStringContainsString("script-src 'unsafe-inline' 'wasm-unsafe-eval';", $csp);
		$this->assertStringNotContainsString("'unsafe-eval'", $csp);
		$this->assertStringNotContainsString('https:', $csp);
	}

	public function testViewCspAllowsOnlyWellFormedHttpsOrigins(): void {
		$csp = McpAppController::viewCsp([
			'resourceDomains' => ['https://cdn.example.com', 'http://plain.example', 'https://x.example; script-src *', 42, 'https://ok.example:8443'],
			'connectDomains' => ['https://api.example.com'],
		]);

		$this->assertStringContainsString('script-src \'unsafe-inline\' \'wasm-unsafe-eval\' https://cdn.example.com https://ok.example:8443', $csp);
		$this->assertStringContainsString('connect-src https://api.example.com', $csp);
		$this->assertStringNotContainsString('plain.example', $csp);
		$this->assertStringNotContainsString('script-src *', $csp);
	}

	/** "1e3" is numeric and would cast to file 1000; only digits name a file. */
	public function testFileIdMustBeAnIntOrDigits(): void {
		$this->assertSame(7, McpAppController::fileId(7));
		$this->assertSame(7, McpAppController::fileId('7'));
		foreach ([-7, 0, '0', '1e3', '7.0', ' 7', '-7', '', '0x7', null, 7.0, '99999999999999999999'] as $bad) {
			$this->assertNull(McpAppController::fileId($bad), var_export($bad, true));
		}
	}

	public function testANonDigitFileIdIsRefusedBeforeAnyCall(): void {
		$id = $this->proposals->store('alice', 1000, ['Jane Doe']);
		$response = $this->controller->callTool('open_document', ['file_id' => '1e3', 'proposal' => $id], self::URI);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame([], $this->calls);
	}

	public function testAWriteNeedsAValidFileId(): void {
		foreach ([['file_id' => '7; drop'], ['file_id' => 7.5], []] as $arguments) {
			$response = $this->controller->callTool('apply_changes', $arguments + ['changes' => [], 'etag' => 'e1'], self::URI, true);
			$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus(), var_export($arguments, true));
		}
		$this->assertSame([], $this->calls);
	}

	public function testADigitStringFileIdIsPassedOnAsAnInt(): void {
		$this->controller->callTool('apply_changes', ['file_id' => '7', 'etag' => 'e1'], self::URI, true);

		$this->assertSame([['apply_changes', ['file_id' => 7, 'etag' => 'e1']]], $this->calls);
	}

	/** The record viewer's tools take a doc_id, minted with the record scopes. */
	public function testARecordCallTakesADocIdAsAnInt(): void {
		$this->controller->callTool('open_record', ['doc_type' => 'note', 'doc_id' => '42', 'chunk_start' => 0, 'chunk_end' => 10], ViewTools::RECORD_VIEWER_URI);

		$this->assertSame([['open_record', ['doc_type' => 'note', 'doc_id' => 42, 'chunk_start' => 0, 'chunk_end' => 10]]], $this->calls);
		$this->assertSame(['deck.read mail.read news.read notes.read'], $this->minted);
	}

	/** A record call needs a doc_id, not a file_id, and a bad one never reaches the server. */
	public function testARecordCallWithoutAValidDocIdIsRefused(): void {
		foreach ([['file_id' => 42], ['doc_id' => '1e3'], ['doc_id' => 0], []] as $arguments) {
			$response = $this->controller->callTool('open_record', $arguments + ['doc_type' => 'note'], ViewTools::RECORD_VIEWER_URI);
			$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus(), var_export($arguments, true));
		}
		$this->assertSame([], $this->calls);
	}

	/** A record tool is only callable from the record viewer. */
	public function testTheDocumentViewerCannotCallARecordTool(): void {
		$response = $this->controller->callTool('open_record', ['doc_type' => 'note', 'doc_id' => 42, 'file_id' => 42], self::URI);

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame([], $this->calls);
	}

	public function testAnUpstreamFailureIsLoggedAndNotRelayed(): void {
		$client = $this->createMock(Client::class);
		$client->method('callTool')->willThrowException(new \RuntimeException('POST http://mcp.internal:8000/mcp: 401 invalid_token'));
		$this->logger->expects($this->once())->method('warning');

		$response = $this->controllerWith($client)->callTool('preview_changes', ['file_id' => 7], self::URI);

		$this->assertSame(Http::STATUS_BAD_GATEWAY, $response->getStatus());
		$this->assertStringNotContainsString('internal', json_encode($response->getData(), JSON_THROW_ON_ERROR));
	}

	public function testViewRefusesANonUiUri(): void {
		$response = $this->controller->view('https://evil.example/x.html');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testViewRefusesAResourceWithoutHtml(): void {
		$client = $this->createMock(Client::class);
		$client->method('readResource')->willReturn(new ReadResourceResult([new BlobResourceContents('ui://x', 'text/html', 'AAAA')]));

		$response = $this->controllerWith($client)->view('ui://x');

		$this->assertSame(Http::STATUS_BAD_GATEWAY, $response->getStatus());
	}

	public function testViewHidesTheUpstreamError(): void {
		$client = $this->createMock(Client::class);
		$client->method('readResource')->willThrowException(new \RuntimeException('token for alice at http://mcp.internal'));
		$this->logger->expects($this->once())->method('warning');

		$response = $this->controllerWith($client)->view('ui://x');

		$this->assertSame(Http::STATUS_BAD_GATEWAY, $response->getStatus());
		$this->assertStringNotContainsString('internal', json_encode($response->getData(), JSON_THROW_ON_ERROR));
	}

	public function testModelContextIsStoredForTheCurrentUserOnly(): void {
		$this->controller->modelContext(7, 'Jane Doe: on');

		$this->assertSame(['file_id' => 7, 'text' => 'Jane Doe: on'], $this->proposals->viewerContext('alice'));
		$this->assertNull($this->proposals->viewerContext('bob'));
	}

	public function testModelContextRefusesANonPositiveFileId(): void {
		foreach ([0, -7] as $bad) {
			$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->modelContext($bad, 'x')->getStatus());
		}
		$this->assertNull($this->proposals->viewerContext('alice'));
	}

	/** AgentException messages are written for users, so they pass through. */
	public function testMessageReportsAFailedTurn(): void {
		$this->agentLoop->method('run')->willThrowException(new AgentException('No tools are available to the assistant.'));

		$response = $this->controller->message('hello');

		$this->assertSame(Http::STATUS_BAD_GATEWAY, $response->getStatus());
		$this->assertSame(['error' => 'No tools are available to the assistant.'], $response->getData());
	}

	public function testMessageIsCappedAndMarkedAsFromTheViewer(): void {
		$this->agentLoop->expects($this->once())->method('run')
			->with('alice', $this->callback(static fn (string $p): bool => mb_strlen($p) === 4000), [], '', true)
			->willReturn(['output' => 'ok', 'sources' => [], 'turns' => []]);

		$this->controller->message(str_repeat('x', 10000));
	}

	/**
	 * A page loaded with the agent keeps advertising `message` (ADR-0001 §5):
	 * once the agent is off, the request ends in an error at once, without a turn.
	 */
	public function testMessageFailsFastOnceTheAgentIsUnavailable(): void {
		$this->agentAvailable = false;
		$this->agentLoop->expects($this->never())->method('run');

		$response = $this->controller->message('Summarize this document');

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame(['error' => McpAppController::AGENT_UNAVAILABLE], $response->getData());
	}

	public function testMessageHidesAnUnexpectedFailure(): void {
		$this->agentLoop->method('run')->willThrowException(new \RuntimeException('http://internal:8000 token expired'));

		$response = $this->controller->message('hello');

		$this->assertSame(Http::STATUS_BAD_GATEWAY, $response->getStatus());
		$this->assertStringNotContainsString('internal', json_encode($response->getData()) ?: '');
	}

	/** Found by the property below: PCRE's `$` also matches before a final newline. */
	public function testViewCspRefusesAnOriginWithATrailingNewline(): void {
		$csp = McpAppController::viewCsp(['resourceDomains' => ["https://cdn.example\n"]]);

		$this->assertStringNotContainsString("\n", $csp);
		$this->assertStringNotContainsString('cdn.example', $csp);
	}

	public function testViewCspKeepsAtMostTenOriginsPerDirective(): void {
		$domains = array_map(static fn (int $i): string => "https://cdn$i.example", range(1, 25));
		$csp = McpAppController::viewCsp(['resourceDomains' => $domains]);

		$this->assertStringContainsString('https://cdn10.example', $csp);
		$this->assertStringNotContainsString('https://cdn11.example', $csp);
	}

	/**
	 * Whatever the server declares, the header keeps its eight directives and
	 * only well-formed https origins: no ';', newline or quote gets in from input.
	 */
	public function testViewCspNeverCarriesSeparatorsOrQuotesFromInput(): void {
		$alphabet = ['a', 'z', '0', '9', '.', '-', ':', ';', "\n", "\r", "'", '"', ' ', '/', '*'];
		$domain = Generators::oneOf(
			PropertyGenerators::text($alphabet),
			Generators::map(static fn (string $s): string => 'https://' . $s, PropertyGenerators::text($alphabet)),
			Generators::map(static fn (string $s): string => 'https://cdn.example' . $s, PropertyGenerators::text($alphabet)),
		);
		$baseQuotes = substr_count(McpAppController::viewCsp([]), "'");
		$this->forAll(Generators::seq($domain), Generators::seq($domain))->withMaxSize(15)
			->then(function (array $res, array $connect) use ($baseQuotes): void {
				$csp = McpAppController::viewCsp(['resourceDomains' => $res, 'connectDomains' => $connect]);
				$this->assertCount(10, explode('; ', $csp));
				$this->assertDoesNotMatchRegularExpression('/[\r\n"]/', $csp);
				$this->assertLessThanOrEqual($baseQuotes, substr_count($csp, "'"));
				foreach (preg_split('/[; ]+/', $csp) ?: [] as $token) {
					if (str_starts_with($token, 'https://')) {
						$this->assertMatchesRegularExpression('#^https://[a-z0-9.-]+(:\d+)?$#i', $token);
					}
				}
			});
	}

	private function controllerWith(Client $client): McpAppController {
		$clientFactory = $this->createMock(McpClientFactory::class);
		$clientFactory->method('connect')->willReturn($client);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);
		$viewTools = $this->createMock(ViewTools::class);
		$viewTools->method('forView')->willReturn(self::VIEW_TOOLS);
		return new McpAppController(
			'astrolabe',
			$this->createMock(IRequest::class),
			$clientFactory,
			$this->agentLoop,
			$userSession,
			$this->proposals,
			$viewTools,
			$this->logger,
			$this->assistant,
			$this->createMock(PersonConfirmation::class),
			$this->createMock(InteractiveSession::class),
		);
	}

	// Person-confirmed tools (C7, nextcloud-mcp-server ADR-047).

	public function testTheListingMarksOnlyALiteralTruePersonFlag(): void {
		$tools = self::personViewTools();

		$this->assertTrue($tools['example_submit']['person'] ?? false);
		$this->assertArrayNotHasKey('person', $tools['example_apply']);
		$this->assertArrayNotHasKey('person', $tools['example_stringly']);
	}

	public function testAnUnconfirmedPersonCallAsksWithTheServersSummary(): void {
		$response = $this->controller->callTool('example_submit', ['approval' => self::APPROVAL], self::PERSON_URI);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$data = $response->getData();
		$this->assertTrue($data['confirm']);
		$this->assertSame('Example: example_submit', $data['title']);
		$this->assertSame('Rename 2 files', $data['summary']);
		$this->assertSame([[hash('sha256', self::APPROVAL), 'example_submit']], $this->summaryLookups, 'looked up by the C1 hash');
		$this->assertSame([], $this->calls);
		$this->assertSame([], $this->confirmations->rows, 'nothing is recorded before the person confirms');
	}

	/** A 404, an error or a server without C6 all reach the host as no summary. */
	public function testWithoutASummaryThePersonCallCannotBeConfirmed(): void {
		$this->summary = null;

		$response = $this->controller->callTool('example_submit', ['approval' => self::APPROVAL], self::PERSON_URI);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$data = $response->getData();
		$this->assertFalse($data['confirm']);
		$this->assertSame('summary_unavailable', $data['code']);
		$this->assertIsString($data['error']);
		$this->assertArrayNotHasKey('summary', $data);
		$this->assertSame([], $this->calls);
		$this->assertSame([], $this->confirmations->rows);
	}

	public function testAConfirmedPersonCallIsRecordedBeforeItIsForwarded(): void {
		$recordedFirst = null;
		$this->client = $this->createMock(Client::class);
		$this->client->method('callTool')->willReturnCallback(function (string $name, array $args) use (&$recordedFirst): CallToolResult {
			$recordedFirst = count($this->confirmations->rows) === 1;
			$this->calls[] = [$name, $args];
			return new CallToolResult([new TextContent('ok')]);
		});
		$this->session->values[InteractiveSession::MARKER] = '1';
		$controller = ($this->build)($this->session->browser());

		$response = $controller->callTool('example_submit', ['approval' => self::APPROVAL], self::PERSON_URI, true);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertTrue($recordedFirst, 'recorded before the call went out');
		$this->assertSame([['example_submit', ['approval' => self::APPROVAL]]], $this->calls);
		$row = array_values($this->confirmations->rows)[0];
		$this->assertSame(['alice', 'example_submit', hash('sha256', self::APPROVAL)], [$row->getUserId(), $row->getTool(), $row->getTokenHash()]);
		$this->assertStringNotContainsString(self::APPROVAL, serialize($this->confirmations->rows), 'the plaintext token is not stored');
	}

	public function testAPersonToolWithoutAnApprovalIsABadRequest(): void {
		$this->session->values[InteractiveSession::MARKER] = '1';
		$controller = ($this->build)($this->session->browser());
		foreach ([[], ['approval' => ''], ['approval' => 7], ['approval' => ['x']]] as $arguments) {
			foreach ([false, true] as $confirmed) {
				$response = $controller->callTool('example_submit', $arguments, self::PERSON_URI, $confirmed);
				$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
			}
		}
		$this->assertSame([], $this->calls);
		$this->assertSame([], $this->confirmations->rows);
		$this->assertSame([], $this->summaryLookups);
	}

	public function testAFailedRecordIsUnavailableAndNotForwarded(): void {
		$this->session->values[InteractiveSession::MARKER] = '1';
		$this->confirmations->failInsert = new \RuntimeException('database is gone');
		$controller = ($this->build)($this->session->browser());

		$response = $controller->callTool('example_submit', ['approval' => self::APPROVAL], self::PERSON_URI, true);

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertIsString($response->getData()['error']);
		$this->assertSame([], $this->calls);
	}

	/** @return iterable<string, array{array<string, string>, bool}> */
	public static function notAPersonsSession(): iterable {
		yield 'no marker' => [[], false];
		yield 'Authorization header' => [['Authorization' => 'Bearer invented'], true];
		yield 'app API header' => [['AUTHORIZATION-APP-API' => 'invented'], true];
		yield 'OCS header without a CSRF token' => [['OCS-APIRequest' => 'true'], true];
	}

	/** @param array<string, string> $headers */
	#[DataProvider('notAPersonsSession')]
	public function testAConfirmedPersonCallOutsideAPersonsSessionIsRefused(array $headers, bool $marked): void {
		if ($marked) {
			$this->session->values[InteractiveSession::MARKER] = '1';
		}
		$token = isset($headers['OCS-APIRequest']) ? [] : ['requesttoken' => InteractiveSessionFixture::sentToken()];
		$controller = ($this->build)($this->session->request($headers + $token));

		$response = $controller->callTool('example_submit', ['approval' => self::APPROVAL], self::PERSON_URI, true);

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame(InteractiveSession::REFUSAL_CODE, $response->getData()['code']);
		$this->assertSame([], $this->calls);
		$this->assertSame([], $this->confirmations->rows);
	}

	public function testASessionWithAnAppPasswordCannotConfirm(): void {
		$this->session->values[InteractiveSession::MARKER] = '1';
		$this->session->values['app_password'] = 'invented-app-password';
		$controller = ($this->build)($this->session->browser());

		$response = $controller->callTool('example_submit', ['approval' => self::APPROVAL], self::PERSON_URI, true);

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame([], $this->calls);
	}

	/**
	 * The session checks are for person-confirmed tools only: an ordinary
	 * approval from a session without the marker, or with an Authorization
	 * header, is forwarded as before, with no record and no 403.
	 */
	public function testAnOrdinaryApprovalIsRelayedAsBeforeFromAnySession(): void {
		foreach ([[], ['Authorization' => 'Bearer invented']] as $headers) {
			$controller = ($this->build)($this->session->request($headers));

			$asked = $controller->callTool('example_apply', ['approval' => self::APPROVAL], self::PERSON_URI);
			$this->assertSame(Http::STATUS_CONFLICT, $asked->getStatus());
			$this->assertTrue($asked->getData()['confirm']);
			$this->assertArrayNotHasKey('summary', $asked->getData());

			$response = $controller->callTool('example_apply', ['approval' => self::APPROVAL], self::PERSON_URI, true);
			$this->assertSame(Http::STATUS_OK, $response->getStatus());
		}
		$this->assertCount(2, $this->calls);
		$this->assertSame([], $this->confirmations->rows);
		$this->assertSame([], $this->summaryLookups);
	}

	/** A listing without the flag (an old or cached one) is forwarded without a record; the MCP server then refuses. */
	public function testAToolTheListingDoesNotMarkIsForwardedWithoutARecord(): void {
		$controller = ($this->build)($this->session->request(['Authorization' => 'Bearer invented']));

		$response = $controller->callTool('example_stringly', ['approval' => self::APPROVAL], self::PERSON_URI, true);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame([['example_stringly', ['approval' => self::APPROVAL]]], $this->calls);
		$this->assertSame([], $this->confirmations->rows);
	}
}
