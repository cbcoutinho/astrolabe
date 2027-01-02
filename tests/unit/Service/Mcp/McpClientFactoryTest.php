<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Service\Mcp;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Mcp\Client\Builder;
use Mcp\Client\Client;
use Mcp\Client\Handler\Request\ElicitationRequestHandler;
use Mcp\Client\Transport\HttpTransport;
use Mcp\Schema\ClientCapabilities;
use OCA\Astrolabe\Service\Assistant\ConfirmationGate;
use OCA\Astrolabe\Service\Mcp\ConfirmWritesExtension;
use OCA\Astrolabe\Service\Mcp\McpClientFactory;
use OCA\Astrolabe\Service\Mcp\McpUnavailableException;
use OCA\Astrolabe\Service\McpTokenMinter;
use OCP\App\IAppManager;
use OCP\IConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class McpClientFactoryTest extends TestCase {
	/** nextcloud-mcp-server's document_viewer.MAX_BYTES: the largest PDF the viewer serves. */
	private const SERVER_MAX_PDF_BYTES = 25 * 1024 * 1024;

	private McpTokenMinter&MockObject $tokenMinter;
	/** @var list<RequestInterface> every request the transport sent */
	private array $sent = [];

	public function testAnMcpAppConnectionCarriesTheLargestPdfTheViewerServes(): void {
		// read_document_bytes and preview_changes return the PDF base64-encoded
		// in one tool result; allow 64 KiB for the JSON-RPC envelope around it.
		// Padded base64 length: 4 characters per started 3 bytes.
		$encoded = 4 * intdiv(self::SERVER_MAX_PDF_BYTES + 2, 3);
		foreach (McpClientFactory::messageLimits(true) as $limit) {
			$this->assertGreaterThan($encoded + 64 * 1024, $limit);
		}
	}

	public function testOtherConnectionsKeepTheSdkDefault(): void {
		$this->assertSame([
			'maxSseBufferBytes' => HttpTransport::DEFAULT_MAX_SSE_BUFFER_BYTES,
			'maxResponseBodyBytes' => HttpTransport::DEFAULT_MAX_RESPONSE_BODY_BYTES,
		], McpClientFactory::messageLimits(false));
	}

	/**
	 * A factory whose HTTP client records each request and answers 401, so the
	 * connect fails at once (the SDK does not retry an authorization failure)
	 * after the request has been seen.
	 */
	private function factory(): McpClientFactory {
		$this->tokenMinter = $this->createMock(McpTokenMinter::class);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(
			static fn (string $key, mixed $default = ''): mixed => $key === 'mcp_server_url' ? 'http://mcp.example:8000' : $default,
		);
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppVersion')->willReturn('1.0.0');
		$httpClient = $this->createMock(ClientInterface::class);
		$httpClient->method('sendRequest')->willReturnCallback(
			function (RequestInterface $request): Response {
				$this->sent[] = $request;
				return new Response(401);
			},
		);
		$factory = new HttpFactory();
		return new McpClientFactory(
			$this->tokenMinter,
			$config,
			$appManager,
			$httpClient,
			$factory,
			$factory,
			$this->createMock(LoggerInterface::class),
		);
	}

	public function testATokenlessConnectionSendsNoAuthorizationAndMintsNoToken(): void {
		$factory = $this->factory();
		$this->tokenMinter->expects($this->never())->method('mintForUser');

		try {
			$factory->connectUnauthenticated('http://localhost:8002/');
			$this->fail('a refused connection must throw');
		} catch (McpUnavailableException) {
		}

		$this->assertNotEmpty($this->sent);
		foreach ($this->sent as $request) {
			$this->assertSame('http://localhost:8002/mcp', (string)$request->getUri());
			$this->assertFalse($request->hasHeader('Authorization'));
		}
	}

	public function testAUserConnectionStillSendsTheBearerToken(): void {
		$factory = $this->factory();
		$this->tokenMinter->expects($this->once())->method('mintForUser')->with('alice')->willReturn('user-token');

		try {
			$factory->connect('alice');
			$this->fail('a refused connection must throw');
		} catch (McpUnavailableException) {
		}

		$this->assertNotEmpty($this->sent);
		foreach ($this->sent as $request) {
			$this->assertSame('http://mcp.example:8000/mcp', (string)$request->getUri());
			$this->assertSame('Bearer user-token', $request->getHeaderLine('Authorization'));
		}
	}

	/** A private field of the builder: the SDK offers no getter for what was configured. */
	private static function configured(Builder $builder, string $property): mixed {
		return (new \ReflectionProperty(Builder::class, $property))->getValue($builder);
	}

	/**
	 * The Assistant agent's connection declares form elicitation, never URL
	 * mode, and registers the handler that answers it.
	 */
	public function testAnAgentConnectionDeclaresFormElicitationAndRegistersTheHandler(): void {
		$builder = McpClientFactory::configure(Client::builder(), false, new ConfirmationGate(), new NullLogger());

		$capabilities = self::configured($builder, 'capabilities');
		$this->assertInstanceOf(ClientCapabilities::class, $capabilities);
		$wire = json_decode((string)json_encode($capabilities), true);
		$this->assertSame(['form' => []], $wire['elicitation'] ?? null, 'form mode only');
		// The builder folds enabled extensions into these capabilities on build().
		$this->assertSame([ConfirmWritesExtension::EXTENSION_ID => []], self::configured($builder, 'extensions'), 'the confirm-writes opt-in, with empty settings');
		$wire = (string)json_encode($capabilities->withExtensions(self::configured($builder, 'extensions')));
		$this->assertStringContainsString('"nextcloud-mcp\\/confirm-writes":{}', $wire, 'settings go out as an empty object');

		$handlers = self::configured($builder, 'requestHandlers');
		$this->assertCount(1, $handlers);
		$this->assertInstanceOf(ElicitationRequestHandler::class, $handlers[0]);
	}

	/** MCP App, viewer chat and probe connections keep the SDK's default capabilities. */
	public function testOtherConnectionsDeclareNoElicitation(): void {
		foreach ([true, false] as $apps) {
			$builder = McpClientFactory::configure(Client::builder(), $apps, null, new NullLogger());

			$capabilities = self::configured($builder, 'capabilities');
			$this->assertNull($capabilities, 'nothing beyond the SDK default');
			$this->assertArrayNotHasKey(ConfirmWritesExtension::EXTENSION_ID, self::configured($builder, 'extensions'), 'no opt-in without the handler');
			$this->assertSame([], self::configured($builder, 'requestHandlers'));
		}
		$this->assertNull(McpClientFactory::capabilities(false));
		$default = json_decode((string)json_encode(new ClientCapabilities()), true);
		$this->assertArrayNotHasKey('elicitation', is_array($default) ? $default : []);
	}
}
