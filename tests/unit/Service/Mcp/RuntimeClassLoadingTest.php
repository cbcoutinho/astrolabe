<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Service\Mcp;

use PHPUnit\Framework\TestCase;

/**
 * Loads the agent's classes the way Nextcloud does at runtime, not the way
 * the unit suite does.
 *
 * The unit suite loads the whole `vendor/autoload.php`, so every SDK class is
 * always loadable there. At runtime Astrolabe never loads it: Nextcloud maps
 * only `OCA\Astrolabe\` to `lib/`, and the SDK becomes loadable only when
 * `McpClientFactory` opens a connection. An app class that implements an SDK
 * interface and is built before that cannot be declared, which the in-process
 * tests cannot see. So these checks run in a separate PHP process that has
 * only the runtime loaders.
 */
final class RuntimeClassLoadingTest extends TestCase {
	/**
	 * The agent builds its confirmation gate before it connects. Building it,
	 * and loading the classes around it, must not need the SDK at all.
	 */
	public function testTheAgentClassesLoadBeforeTheSdkIsMapped(): void {
		$output = self::runtime(<<<'PHP'
			$gate = new \OCA\Astrolabe\Service\Assistant\ConfirmationGate();
			$gate->begin(true);
			\OCA\Astrolabe\Service\Assistant\ConfirmationGate::digest('Archive?', ['type' => 'object', 'properties' => []]);
			foreach ([
				\OCA\Astrolabe\Service\Assistant\AgentLoop::class,
				\OCA\Astrolabe\Service\Mcp\McpClientFactory::class,
				\OCA\Astrolabe\TaskProcessing\ContextAgentProvider::class,
			] as $class) {
				if (!class_exists($class)) {
					throw new \RuntimeException($class . ' did not load');
				}
			}
			$sdk = array_filter(
				array_merge(get_declared_classes(), get_declared_interfaces()),
				static fn (string $name): bool => str_starts_with($name, 'Mcp\\'),
			);
			echo $sdk === [] ? 'ok' : 'SDK loaded early: ' . implode(', ', $sdk);
			PHP);

		$this->assertSame('ok', $output);
	}

	/**
	 * The multimodal agent provider and the classes around it load on a
	 * Nextcloud without the 35-only task type classes, and still name the
	 * multimodal task type. The loader hides those classes, so this checks
	 * the 33/34 case whatever OCP stubs the suite runs against.
	 */
	public function testTheMultimodalProviderLoadsWithoutTheNextcloud35Classes(): void {
		$output = self::runtime(<<<'PHP'
			if (class_exists(\OCA\Astrolabe\TaskProcessing\MultimodalContextAgentProvider::TASK_TYPE_CLASS)) {
				throw new \RuntimeException('expected a Nextcloud without the multimodal task type');
			}
			foreach ([
				\OCA\Astrolabe\TaskProcessing\MultimodalContextAgentProvider::class,
				\OCA\Astrolabe\TaskProcessing\ContextAgentProvider::class,
				\OCA\Astrolabe\Service\Assistant\AttachmentResolver::class,
				\OCA\Astrolabe\Service\Assistant\AssistantCapabilities::class,
				\OCA\Astrolabe\AppInfo\Application::class,
			] as $class) {
				if (!class_exists($class)) {
					throw new \RuntimeException($class . ' did not load');
				}
			}
			$providers = \OCA\Astrolabe\AppInfo\Application::agentProviders(true, class_exists(\OCA\Astrolabe\TaskProcessing\MultimodalContextAgentProvider::TASK_TYPE_CLASS), true);
			$provider = (new \ReflectionClass(\OCA\Astrolabe\TaskProcessing\MultimodalContextAgentProvider::class))->newInstanceWithoutConstructor();
			echo $provider->getTaskTypeId() . ' ' . count($providers);
			PHP, [
			'OCP\\TaskProcessing\\TaskTypes\\MultimodalContextAgentInteraction',
			'OCP\\TaskProcessing\\TaskTypes\\MultimodalChatWithTools',
		]);

		$this->assertSame('core:contextagent:multimodal-interaction 1', $output);
	}

	/**
	 * Once the factory maps the SDK, the gate is wired in as the SDK's
	 * elicitation callback and answers through it.
	 */
	public function testTheFactoryWrapsTheGateOnceTheSdkIsMapped(): void {
		$output = self::runtime(<<<'PHP'
			$gate = new \OCA\Astrolabe\Service\Assistant\ConfirmationGate();
			$bootstrap = new \ReflectionMethod(\OCA\Astrolabe\Service\Mcp\McpClientFactory::class, 'bootstrapSdk');
			$bootstrap->invoke(null);
			$builder = \OCA\Astrolabe\Service\Mcp\McpClientFactory::configure(
				\Mcp\Client\Client::builder(), false, $gate, new \Psr\Log\NullLogger(),
			);
			$handlers = (new \ReflectionProperty(\Mcp\Client\Builder::class, 'requestHandlers'))->getValue($builder);
			$callback = (new \ReflectionProperty(\Mcp\Client\Handler\Request\ElicitationRequestHandler::class, 'callback'))->getValue($handlers[0]);
			$gate->begin(false);
			$result = $callback(new \Mcp\Schema\Request\ElicitRequest(
				'Archive?',
				\Mcp\Schema\Elicitation\ElicitationSchema::fromArray(['type' => 'object', 'properties' => ['confirm' => ['type' => 'boolean']]]),
			));
			echo $result->action->value . ' ' . ($gate->refused() ? 'refused' : 'answered');
			PHP);

		// Not a confirmable tool, so the gate declines: the answer came from it.
		$this->assertSame('decline refused', $output);
	}

	/**
	 * Run $body in a fresh PHP process with Nextcloud's runtime loaders only:
	 * the app's own namespace, and the server's OCP and PSR interfaces.
	 * Classes in $hidden are never loaded, as on an older Nextcloud.
	 *
	 * @param list<class-string|string> $hidden
	 */
	private static function runtime(string $body, array $hidden = []): string {
		$root = dirname(__DIR__, 4);
		$prelude = <<<'PHP'
			declare(strict_types=1);
			$root = $argv[1];
			$hidden = json_decode($argv[2], true);
			spl_autoload_register(static function (string $class) use ($root, $hidden): void {
				if (in_array($class, $hidden, true)) {
					return;
				}
				$map = [
					'OCA\\Astrolabe\\' => $root . '/lib/',
					'OCP\\' => $root . '/vendor/nextcloud/ocp/OCP/',
					'Psr\\Log\\' => $root . '/vendor/psr/log/src/',
					'Psr\\Http\\Message\\' => $root . '/vendor/psr/http-message/src/',
					'Psr\\Http\\Client\\' => $root . '/vendor/psr/http-client/src/',
					'Psr\\Container\\' => $root . '/vendor/psr/container/src/',
				];
				foreach ($map as $prefix => $dir) {
					if (str_starts_with($class, $prefix)) {
						$file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
						if (is_file($file)) {
							require $file;
						}
						return;
					}
				}
			});
			PHP;
		$script = tempnam(sys_get_temp_dir(), 'astrolabe-runtime-');
		self::assertIsString($script);
		file_put_contents($script, "<?php\n" . $prelude . "\n" . $body . "\n");
		try {
			$process = proc_open(
				[PHP_BINARY, '-d', 'display_errors=stderr', $script, $root, json_encode($hidden, JSON_THROW_ON_ERROR)],
				[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
				$pipes,
			);
			self::assertIsResource($process);
			$stdout = (string)stream_get_contents($pipes[1]);
			$stderr = (string)stream_get_contents($pipes[2]);
			fclose($pipes[1]);
			fclose($pipes[2]);
			$status = proc_close($process);
		} finally {
			unlink($script);
		}
		self::assertSame(0, $status, 'runtime-only process failed: ' . $stderr . $stdout);
		return $stdout;
	}
}
