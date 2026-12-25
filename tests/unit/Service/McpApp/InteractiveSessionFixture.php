<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Service\McpApp;

use OCA\Astrolabe\Service\McpApp\InteractiveSession;
use OCP\IRequest;
use OCP\ISession;
use PHPUnit\Framework\TestCase;

/**
 * A session and the requests made in it, for the login-type cases of
 * {@see InteractiveSession}: the session's values persist across requests,
 * each request brings its own headers.
 */
final class InteractiveSessionFixture {
	/** The raw CSRF token the session holds, as Nextcloud keeps it. */
	public const CSRF = 'invented-raw-csrf-token-0123456789';

	/** @var array<string, mixed> */
	public array $values = ['requesttoken' => self::CSRF];

	public function __construct(
		private TestCase $test,
	) {
	}

	/** The token as the page sends it: `base64(token XOR pad):base64(pad)`. */
	public static function sentToken(string $raw = self::CSRF): string {
		$pad = random_bytes(strlen($raw));
		return base64_encode($raw ^ $pad) . ':' . base64_encode($pad);
	}

	/**
	 * The session check for one request in this session.
	 *
	 * @param array<string, string> $headers
	 */
	public function request(array $headers = [], bool $strictCookie = true): InteractiveSession {
		$request = (new \ReflectionMethod(TestCase::class, 'createMock'))->invoke($this->test, IRequest::class);
		/** @var IRequest&\PHPUnit\Framework\MockObject\MockObject $request */
		$request->method('getHeader')->willReturnCallback(static fn (string $name): string => $headers[$name] ?? '');
		$request->method('getParam')->willReturn(null);
		$request->method('passesStrictCookieCheck')->willReturn($strictCookie);

		$session = (new \ReflectionMethod(TestCase::class, 'createMock'))->invoke($this->test, ISession::class);
		/** @var ISession&\PHPUnit\Framework\MockObject\MockObject $session */
		$session->method('get')->willReturnCallback(fn (string $key): mixed => $this->values[$key] ?? null);
		$session->method('set')->willReturnCallback(function (string $key, mixed $value): void {
			$this->values[$key] = $value;
		});
		$session->method('remove')->willReturnCallback(function (string $key): void {
			unset($this->values[$key]);
		});
		return new InteractiveSession($request, $session);
	}

	/** A browser request: no auth header, the CSRF token in the `requesttoken` header. */
	public function browser(): InteractiveSession {
		return $this->request(['requesttoken' => self::sentToken()]);
	}
}
