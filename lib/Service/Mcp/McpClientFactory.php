<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Service\Mcp;

use Mcp\Client\Builder;
use Mcp\Client\Client;
use Mcp\Client\Handler\Request\ElicitationCallbackInterface;
use Mcp\Client\Handler\Request\ElicitationRequestHandler;
use Mcp\Client\Transport\HttpTransport;
use Mcp\Schema\ClientCapabilities;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\Request\ElicitRequest;
use Mcp\Schema\Result\ElicitResult;
use OCA\Astrolabe\AppInfo\Application;
use OCA\Astrolabe\Service\McpTokenMinter;
use OCA\Astrolabe\Service\McpTokenMintException;
use OCP\App\IAppManager;
use OCP\IConfig;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Builds a per-user MCP client against `nextcloud-mcp-server`'s `/mcp` endpoint.
 *
 * Astrolabe talks to that server over two channels, and this is the second one.
 * The management API ({@see \OCA\Astrolabe\Service\McpServerClient}) carries
 * search, sync and status; `/mcp` carries the tool catalogue —
 * roughly 150 tools spanning notes, files, calendar, deck and the rest — which is
 * what lets a model act on a user's Nextcloud rather than just read search hits.
 *
 * **Per-user tokens are the whole point.** The server scopes every result by the
 * token's `sub` and filters `tools/list` by its scopes, so a single shared
 * credential would leak one user's data to another. That is precisely why this
 * cannot be delegated to Nextcloud's Context Agent, whose MCP configuration
 * carries one static credential per instance.
 *
 * Tokens come from {@see McpTokenMinter}, which needs no session and therefore
 * works inside a background job — which is where a TaskProcessing provider runs.
 *
 * @psalm-suppress ClassMustBeFinal — kept non-final so it can be mocked in the
 *   unit tests, mirroring the other Service classes.
 */
class McpClientFactory {
	/**
	 * Long enough for a tool that talks to Nextcloud and back, short enough that a
	 * wedged call cannot hold a worker for the whole agent budget.
	 */
	private const REQUEST_TIMEOUT = 60;

	private const INIT_TIMEOUT = 20;

	/**
	 * The largest single MCP message an MCP App connection accepts. The
	 * document viewer's tools return a whole PDF, base64-encoded, in one tool
	 * result, and the MCP server serves PDFs up to 25 MiB: about 33.4 MiB
	 * encoded. The SDK's 8 MiB default refused a 6.6 MB PDF ("SSE stream
	 * aborted: buffered … bytes without a complete event"). Other connections
	 * keep the SDK's defaults.
	 *
	 * Decoding such a message holds a few copies of it (buffer, JSON, bytes),
	 * so opening the largest PDF needs roughly 100–130 MiB of PHP memory_limit;
	 * Nextcloud recommends 512 MiB.
	 */
	public const MCP_APP_MAX_MESSAGE_BYTES = 40 * 1024 * 1024;

	/** @psalm-suppress PossiblyUnusedMethod — constructed via DI. */
	public function __construct(
		private McpTokenMinter $tokenMinter,
		private IConfig $config,
		private IAppManager $appManager,
		private ClientInterface $httpClient,
		private RequestFactoryInterface $requestFactory,
		private StreamFactoryInterface $streamFactory,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Make the MCP SDK loadable without handing Nextcloud our whole vendor tree.
	 *
	 * Requiring `vendor/autoload.php` wholesale is actively dangerous here: this
	 * app's vendor directory also contains doctrine, psr, symfony and guzzle, all
	 * of which the server ships itself. Registering that autoloader let a *dev*
	 * copy of doctrine/dbal shadow the server's, and `QueryBuilder::select()`
	 * started throwing a TypeError for the entire instance — Nextcloud returned
	 * 500s on unrelated endpoints until the autoloader was removed.
	 *
	 * So only the SDK's own namespaces are mapped, and only the ones the client
	 * path needs. Anything the server already provides (PSR interfaces above all)
	 * is deliberately left to the server's autoloader.
	 */
	private static function bootstrapSdk(): void {
		static $registered = false;
		if ($registered) {
			return;
		}
		$registered = true;

		$vendor = dirname(__DIR__, 3) . '/vendor';
		$prefixes = [
			'Mcp\\' => $vendor . '/mcp/sdk/src',
			'Symfony\\Component\\Uid\\' => $vendor . '/symfony/uid',
			'Opis\\JsonSchema\\' => $vendor . '/opis/json-schema/src',
			'Http\\Discovery\\' => $vendor . '/php-http/discovery/src',
		];

		spl_autoload_register(static function (string $class) use ($prefixes): void {
			foreach ($prefixes as $prefix => $dir) {
				if (!str_starts_with($class, $prefix)) {
					continue;
				}
				$relative = str_replace('\\', '/', substr($class, strlen($prefix)));
				$file = $dir . '/' . $relative . '.php';
				if (is_file($file)) {
					require_once $file;
				}
				return;
			}
		});
	}

	/**
	 * The transport's message size caps for a connection: MCP_APP_MAX_MESSAGE_BYTES
	 * for both on an MCP App connection, the SDK's own defaults otherwise.
	 *
	 * @return array{maxSseBufferBytes: int, maxResponseBodyBytes: int}
	 */
	public static function messageLimits(bool $apps): array {
		return $apps
			? ['maxSseBufferBytes' => self::MCP_APP_MAX_MESSAGE_BYTES, 'maxResponseBodyBytes' => self::MCP_APP_MAX_MESSAGE_BYTES]
			: ['maxSseBufferBytes' => HttpTransport::DEFAULT_MAX_SSE_BUFFER_BYTES, 'maxResponseBodyBytes' => HttpTransport::DEFAULT_MAX_RESPONSE_BODY_BYTES];
	}

	/**
	 * The capabilities and handlers a connection declares.
	 *
	 * Public and static so the choice can be tested without a server.
	 *
	 * @param (callable(ElicitRequest): ElicitResult)|null $elicitation see connect()
	 */
	public static function configure(Builder $builder, bool $apps, ?callable $elicitation, LoggerInterface $logger): Builder {
		$capabilities = self::capabilities($elicitation !== null);
		if ($capabilities !== null) {
			$builder->setCapabilities($capabilities);
		}
		if ($elicitation !== null) {
			// The handler is a RequestHandlerInterface<ElicitResult>; the builder's
			// parameter is typed <mixed>, and Psalm's templates are invariant.
			/** @psalm-suppress InvalidArgument */
			$builder->addRequestHandler(new ElicitationRequestHandler(self::callback($elicitation), $logger));
			// The confirm-writes opt-in goes with the handler, from the same
			// argument: a client never asks the server to confirm writes it
			// could not answer, and never answers questions it did not opt into.
			$builder->enableExtension(new ConfirmWritesExtension());
		}
		if ($apps) {
			// MCP Apps host (POC): without it the server's client_supports_apps() is false.
			// The builder folds it into the capabilities set above.
			$builder->enableExtension(new \Mcp\Schema\Extension\Apps\McpApps());
		}
		return $builder;
	}

	/**
	 * The SDK's callback interface around a plain callable.
	 *
	 * Callers pass a callable, not an `ElicitationCallbackInterface`, so that no
	 * app class has to implement an SDK interface: such a class cannot be
	 * declared before bootstrapSdk() runs, and the agent builds its gate before
	 * it opens a connection. The anonymous class is declared only when this
	 * runs, after the SDK is loadable.
	 *
	 * @param callable(ElicitRequest): ElicitResult $answer
	 */
	private static function callback(callable $answer): ElicitationCallbackInterface {
		self::bootstrapSdk();
		return new class(\Closure::fromCallable($answer)) implements ElicitationCallbackInterface {
			/** @param \Closure(ElicitRequest): ElicitResult $answer */
			public function __construct(
				private \Closure $answer,
			) {
			}

			#[\Override]
			public function __invoke(ElicitRequest $request): ElicitResult {
				return ($this->answer)($request);
			}
		};
	}

	/**
	 * Form elicitation only, never URL mode: the agent answers yes/no questions
	 * and nothing else. Null keeps the SDK's default capabilities.
	 */
	public static function capabilities(bool $elicitation): ?ClientCapabilities {
		return $elicitation ? new ClientCapabilities(elicitationForm: true) : null;
	}

	/**
	 * Connect as the given user. The caller owns the client and must disconnect.
	 *
	 * @param string $scopes Space-separated OAuth scopes beyond the defaults. The
	 *                       server filters the tool catalogue by these, so asking for less genuinely
	 *                       narrows what the model can do.
	 *
	 * @param (callable(ElicitRequest): ElicitResult)|null $elicitation Answers the server's
	 *                                                                  confirmation questions. Only the Assistant agent passes one: the connection
	 *                                                                  then declares form elicitation, which is what lets the server run a tool it
	 *                                                                  guards with a confirmation. Every other connection (MCP App host, viewer
	 *                                                                  chat, `occ astrolabe:mcp-probe`) declares none.
	 *
	 * @throws McpUnavailableException
	 */
	public function connect(string $userId, string $scopes = '', bool $apps = false, ?callable $elicitation = null): Client {
		self::bootstrapSdk();

		try {
			$token = $this->tokenMinter->mintForUser($userId, $scopes);
		} catch (McpTokenMintException $e) {
			$this->logger->warning('Astrolabe could not mint an MCP access token: ' . $e->getMessage(), [
				'exception' => $e,
				'app' => Application::APP_ID,
			]);
			throw new McpUnavailableException(
				'Astrolabe could not obtain access to the MCP server on your behalf. '
				. 'An administrator needs to check the OpenID Connect configuration.',
				$e,
			);
		}

		return $this->open(
			$this->endpoint(),
			['Authorization' => 'Bearer ' . $token],
			$apps,
			$elicitation,
			fn (\Throwable $e): string => 'Astrolabe could not connect to the MCP server. ' . $this->explainFailure($e),
		);
	}

	/**
	 * Connect to an MCP server with no credential at all: a test or preview
	 * server, never the real one ({@see \OCA\Astrolabe\Service\Assistant\AgentLoop}).
	 * The caller owns the client and must disconnect.
	 *
	 * No user token is minted and no `Authorization` header is sent: the URL
	 * comes from system config and may point anywhere, so a token for the real
	 * server must never travel to it.
	 *
	 * @param string $baseUrl The server's base URL; `/mcp` is appended.
	 * @param (callable(ElicitRequest): ElicitResult)|null $elicitation as for connect(): the
	 *                                                                  agent passes its turn's confirmation gate, so a test server's confirmable
	 *                                                                  tools are asked and confirmed like the MCP server's.
	 *
	 * @throws McpUnavailableException
	 */
	public function connectUnauthenticated(string $baseUrl, ?callable $elicitation = null): Client {
		self::bootstrapSdk();

		$endpoint = rtrim($baseUrl, '/') . '/mcp';
		return $this->open(
			$endpoint,
			[],
			false,
			$elicitation,
			static fn (\Throwable $e): string => 'Astrolabe could not connect to the test MCP server at '
				. $endpoint . ': ' . $e->getMessage(),
		);
	}

	/**
	 * Build the client and connect it over HTTP.
	 *
	 * @param array<string, string> $headers
	 * @param (callable(ElicitRequest): ElicitResult)|null $elicitation see connect()
	 * @param \Closure(\Throwable): string $diagnosis the log line for a failed connect
	 *
	 * @throws McpUnavailableException
	 */
	private function open(string $endpoint, array $headers, bool $apps, ?callable $elicitation, \Closure $diagnosis): Client {
		$client = self::configure(Client::builder(), $apps, $elicitation, $this->logger)
			->setClientInfo(
				'Astrolabe',
				$this->appManager->getAppVersion(Application::APP_ID),
				'Nextcloud Astrolabe',
			)
			->setInitTimeout(self::INIT_TIMEOUT)
			->setRequestTimeout(self::REQUEST_TIMEOUT)
			->setLogger($this->logger)
			// Pinned so that an SDK update cannot move the wire format unnoticed. A
			// server that does not speak it is reached through the SDK's fallback,
			// the 2025-11-25 `initialize` handshake, at the cost of one round trip.
			->setProtocolVersion(ProtocolVersion::V2026_07_28)
			->build();

		// The PSR-18 client here is Nextcloud's own (see Application::register),
		// so MCP traffic inherits its proxy, CA and SSRF handling rather than
		// opening sockets of its own.
		$limits = self::messageLimits($apps);
		$transport = new HttpTransport(
			$endpoint,
			$headers,
			$this->httpClient,
			$this->requestFactory,
			$this->streamFactory,
			maxSseBufferBytes: $limits['maxSseBufferBytes'],
			maxResponseBodyBytes: $limits['maxResponseBodyBytes'],
		);

		try {
			$client->connect($transport);
		} catch (\Throwable $e) {
			// Two audiences, two messages. The diagnosis names system config keys,
			// which is exactly what the admin who broke the connection needs and
			// exactly what an ordinary user — who is the one actually sitting in
			// the chat when this fires — can do nothing with. The detail goes to
			// the log; the chat gets a sentence that says who can fix it.
			$this->logger->warning($diagnosis($e), [
				'exception' => $e,
				'app' => Application::APP_ID,
			]);
			throw new McpUnavailableException(
				'Astrolabe could not reach the MCP server, so it cannot search your content. '
				. 'An administrator needs to check the connection settings.',
				$e,
			);
		}

		return $client;
	}

	/**
	 * The transport URL, which is deliberately *not* the token's audience.
	 *
	 * `mcp_server_url` is the address this server can actually reach (a service
	 * name inside a container network, typically), while the token is minted
	 * for `mcp_server_public_url` with `/mcp` appended (see
	 * McpTokenMinter::mcpResource()), because that is the resource the MCP
	 * server validates `aud` against. Conflating the two produces a token that is
	 * valid but unusable, or a URL that resolves nowhere.
	 */
	private function endpoint(): string {
		/** @var mixed $base */
		$base = $this->config->getSystemValue('mcp_server_url', 'http://localhost:8000');
		return rtrim(is_string($base) ? $base : 'http://localhost:8000', '/') . '/mcp';
	}

	/**
	 * Turn a connect failure into something an admin can act on, for the log.
	 *
	 * Deliberately not the message the user sees — see the caller.
	 *
	 * A 401 here is almost never a broken token — it is the audience or issuer
	 * disagreeing, and it is genuinely hard to spot because the management API
	 * keeps working throughout: that path deliberately skips both checks, so half
	 * the integration looks healthy while `/mcp` refuses every call.
	 */
	private function explainFailure(\Throwable $e): string {
		$message = $e->getMessage();

		if (str_contains($message, '401') || stripos($message, 'unauthor') !== false) {
			return 'The MCP server rejected Astrolabe\'s token. Check that this server\'s '
				. '"mcp_server_public_url" matches the MCP server\'s NEXTCLOUD_MCP_SERVER_URL '
				. '(the token audience is that URL followed by /mcp), and that its issuer is listed in OIDC_ISSUER or '
				. 'NEXTCLOUD_HOST. Original error: ' . $message;
		}

		return 'Could not reach the MCP server at ' . $this->endpoint() . ': ' . $message;
	}
}
