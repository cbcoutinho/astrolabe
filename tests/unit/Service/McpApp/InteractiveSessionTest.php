<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Service\McpApp;

use Eris\Generators;
use Eris\TestTrait;
use OCA\Astrolabe\Listener\InteractiveLoginListener;
use OCA\Astrolabe\Service\McpApp\InteractiveSession;
use OCA\Astrolabe\Tests\Unit\PropertyGenerators;
use OCP\IUser;
use OCP\User\Events\PostLoginEvent;
use OCP\User\Events\UserLoggedInWithCookieEvent;
use PHPUnit\Framework\TestCase;

/**
 * Which logins may confirm a person-confirmed tool (Requirement 5, C0.2,
 * C0.3): the login listener's marker, then the request checks. Each case
 * follows what Nextcloud does for that login type ({@see InteractiveLoginListener}).
 */
final class InteractiveSessionTest extends TestCase {
	use TestTrait;

	private const BEARER = ['Authorization' => 'Bearer invented-token'];
	private const BASIC = ['Authorization' => 'Basic YWxpY2U6aW52ZW50ZWQ='];

	private InteractiveSessionFixture $session;

	protected function setUp(): void {
		parent::setUp();
		$this->session = new InteractiveSessionFixture($this);
	}

	/** @param array<string, string> $headers of the login request */
	private function login(bool $tokenLogin, array $headers = []): void {
		$event = new PostLoginEvent($this->createMock(IUser::class), 'alice', '', $tokenLogin);
		(new InteractiveLoginListener($this->session->request($headers)))->handle($event);
	}

	/** A follow-up that sends only the cookie the login returned, with a CSRF token fetched with it. */
	private function cookieOnlyFollowUpIsRefused(): void {
		$this->assertFalse($this->session->browser()->allowsConfirmation(), 'the cookie-only follow-up is refused too');
	}

	public function testThePasswordFormMayConfirm(): void {
		$this->login(false);

		$this->assertSame('1', $this->session->values[InteractiveSession::MARKER]);
		$this->assertTrue($this->session->browser()->allowsConfirmation());
	}

	/** user_oidc's browser callback runs completeLogin() without a header, like the form. */
	public function testSingleSignOnInTheBrowserMayConfirm(): void {
		$this->login(false);

		$this->assertTrue($this->session->browser()->allowsConfirmation());
	}

	public function testTheRememberMeCookieMayConfirm(): void {
		$event = new UserLoggedInWithCookieEvent($this->createMock(IUser::class), null);
		(new InteractiveLoginListener($this->session->request()))->handle($event);

		$this->assertTrue($this->session->browser()->allowsConfirmation());
	}

	public function testAnAppPasswordByBearerIsRefused(): void {
		$this->login(true, self::BEARER);
		// Session::tryTokenLogin() writes it after the login event.
		$this->session->values['app_password'] = 'invented-app-password';

		$this->assertArrayNotHasKey(InteractiveSession::MARKER, $this->session->values);
		$this->assertFalse($this->session->request(self::BEARER + ['requesttoken' => InteractiveSessionFixture::sentToken()])->allowsConfirmation());
		$this->cookieOnlyFollowUpIsRefused();
	}

	public function testAnAppPasswordByBasicIsRefused(): void {
		$this->login(true, self::BASIC);
		$this->session->values['app_password'] = 'invented-app-password';

		$this->assertFalse($this->session->request(self::BASIC + ['requesttoken' => InteractiveSessionFixture::sentToken()])->allowsConfirmation());
		$this->cookieOnlyFollowUpIsRefused();
	}

	/** No header on the form post: the token login and the app_password written after it refuse it. */
	public function testAnAppPasswordTypedIntoTheLoginFormIsRefused(): void {
		$this->login(true);
		$this->session->values['app_password'] = 'invented-app-password';

		$this->assertArrayNotHasKey(InteractiveSession::MARKER, $this->session->values);
		$this->cookieOnlyFollowUpIsRefused();
	}

	/** Even had the marker survived, a session holding an app password is refused. */
	public function testASessionWithAnAppPasswordIsRefusedWhateverTheMarker(): void {
		$this->session->values[InteractiveSession::MARKER] = '1';
		$this->session->values['app_password'] = 'invented-app-password';

		$this->assertFalse($this->session->browser()->allowsConfirmation());
	}

	/** loginWithApache() runs completeLogin() without a token, with the Bearer header. */
	public function testAUserOidcBearerTokenIsRefused(): void {
		$this->login(false, self::BEARER);

		$this->assertArrayNotHasKey(InteractiveSession::MARKER, $this->session->values);
		$this->assertFalse($this->session->request(self::BEARER + ['requesttoken' => InteractiveSessionFixture::sentToken()])->allowsConfirmation());
		$this->cookieOnlyFollowUpIsRefused();
	}

	public function testBasicWithTheRealPasswordIsRefused(): void {
		$this->login(false, self::BASIC);

		$this->assertArrayNotHasKey(InteractiveSession::MARKER, $this->session->values);
		$this->assertFalse($this->session->request(self::BASIC + ['requesttoken' => InteractiveSessionFixture::sentToken()])->allowsConfirmation());
		$this->cookieOnlyFollowUpIsRefused();
	}

	public function testTheAppApiHeaderIsRefused(): void {
		$this->login(false, ['AUTHORIZATION-APP-API' => 'invented']);

		$this->assertArrayNotHasKey(InteractiveSession::MARKER, $this->session->values);
		$this->session->values[InteractiveSession::MARKER] = '1';
		$this->assertFalse($this->session->request(['AUTHORIZATION-APP-API' => 'invented', 'requesttoken' => InteractiveSessionFixture::sentToken()])->allowsConfirmation());
	}

	/** passesCSRFCheck() would accept this; the explicit token check does not. */
	public function testTheOcsHeaderDoesNotReplaceTheCsrfToken(): void {
		$this->login(false);

		$this->assertFalse($this->session->request(['OCS-APIRequest' => 'true'])->allowsConfirmation());
	}

	public function testAWrongOrMissingCsrfTokenIsRefused(): void {
		$this->login(false);

		$this->assertFalse($this->session->request()->allowsConfirmation());
		$this->assertFalse($this->session->request(['requesttoken' => InteractiveSessionFixture::sentToken('another-token-of-the-same-size!!!!')])->allowsConfirmation());
		$this->assertFalse($this->session->request(['requesttoken' => InteractiveSessionFixture::CSRF])->allowsConfirmation(), 'the raw token is not the sent form');
		$this->assertFalse($this->session->request(['requesttoken' => InteractiveSessionFixture::sentToken()], strictCookie: false)->allowsConfirmation());
	}

	public function testAMissingMarkerIsRefused(): void {
		$this->assertFalse($this->session->browser()->allowsConfirmation(), 'a session from before the release has no marker');
	}

	public function testAHeaderLoginIntoAMarkedSessionRemovesTheMarker(): void {
		$this->login(false);
		$this->assertSame('1', $this->session->values[InteractiveSession::MARKER]);

		$this->login(true, self::BEARER);

		$this->assertArrayNotHasKey(InteractiveSession::MARKER, $this->session->values);
		$this->cookieOnlyFollowUpIsRefused();
	}

	/**
	 * A user_oidc bearer token of the user already signed in: loginWithApache()
	 * returns early, so no event fires and the marker stays (accepted); the
	 * request itself is refused by the header check.
	 */
	public function testTheSameUserOidcBearerLeavesTheMarkerButIsRefused(): void {
		$this->login(false);

		$check = $this->session->request(self::BEARER + ['requesttoken' => InteractiveSessionFixture::sentToken()]);

		$this->assertSame('1', $this->session->values[InteractiveSession::MARKER]);
		$this->assertFalse($check->allowsConfirmation());
		$this->assertTrue($this->session->browser()->allowsConfirmation(), 'the browser itself still may');
	}

	public function testDecryptingTheSentTokenRoundTrips(): void {
		$this->forAll(Generators::suchThat(static fn (string $s): bool => $s !== '', PropertyGenerators::text()))
			->then(function (string $raw): void {
				$this->assertSame($raw, InteractiveSession::decryptCsrfToken(InteractiveSessionFixture::sentToken($raw)));
			});
	}

	public function testDecryptingNeverFailsOnArbitraryInput(): void {
		$this->forAll(Generators::oneOf(PropertyGenerators::text(), Generators::map(
			static fn (string $s): string => $s . ':' . $s,
			PropertyGenerators::text(),
		)))->then(function (string $sent): void {
			$this->assertIsString(InteractiveSession::decryptCsrfToken($sent));
		});
	}
}
