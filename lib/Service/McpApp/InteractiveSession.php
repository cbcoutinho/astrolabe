<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Service\McpApp;

use OCP\IRequest;
use OCP\ISession;

/**
 * Whether the current request comes from a person's interactive browser
 * session, for person-confirmed tools only (nextcloud-mcp-server ADR-047,
 * ADR-0002 §7). One check, shared by {@see \OCA\Astrolabe\Controller\McpAppController::callTool()}
 * and the flag-guarded test endpoint, so the two cannot drift apart.
 *
 * Why a marker set at login and not a check of the request alone (read in
 * nextcloud/server master and user_oidc main, not tested on a live server):
 *
 * - `Request::passesCSRFCheck()` accepts any request with a non-empty
 *   `OCS-APIRequest` header once the strict cookie check passes, so an app
 *   password request with that header passes it. The CSRF token is therefore
 *   checked here explicitly ({@see self::hasValidCsrfToken()}).
 * - The session value `app_password` is set for app-password logins by
 *   Bearer, Basic or the login form, but only after the login event
 *   (`Session::tryTokenLogin()`, `Session::logClientIn()`), and never for a
 *   `user_oidc` bearer token or Basic with the real password.
 * - A header login creates a session; a later request with only that
 *   session's cookie has no header and no `app_password`, can fetch a CSRF
 *   token, and looks like a browser. Only a marker written when the session
 *   began ({@see \OCA\Astrolabe\Listener\InteractiveLoginListener}) tells them apart.
 *
 * Accepted exception: a `user_oidc` bearer token of the user already signed
 * in to the session runs no new login (`OC_User::loginWithApache()` returns
 * early), so the marker stays; that request is refused by the header check.
 *
 * Out of scope: a program that controls the person's logged-in browser.
 *
 * @psalm-suppress ClassMustBeFinal — kept non-final so the controller tests can mock it.
 */
class InteractiveSession {
	/** C0.2: set to '1' by the login listener for a qualifying login. */
	public const MARKER = 'astrolabe_interactive_login';
	/** C0.3: the error code of a refused confirmation. */
	public const REFUSAL_CODE = 'interactive_session_required';
	public const REFUSAL_MESSAGE = 'Confirming this change needs your browser session. Log out and log in again in this browser, then retry.';
	/** Headers a non-browser login authenticates with. */
	private const AUTH_HEADERS = ['Authorization', 'AUTHORIZATION-APP-API'];
	/** Where Nextcloud keeps the raw CSRF token (`OC\Security\CSRF\TokenStorage\SessionStorage`). */
	private const CSRF_SESSION_KEY = 'requesttoken';

	/** @psalm-suppress PossiblyUnusedMethod — constructed via DI. */
	public function __construct(
		private IRequest $request,
		private ISession $session,
	) {
	}

	/**
	 * Whether a login now running may set the marker: the request carries no
	 * authentication header and the session no app password. Checked again
	 * on every confirmation, since `app_password` is written after the event.
	 */
	public function loginQualifies(): bool {
		return !$this->hasAuthHeader() && !$this->hasAppPassword();
	}

	/**
	 * Set the marker for a qualifying login, remove it for any other.
	 *
	 * @param bool $tokenLogin the login used a stored token (an app password,
	 *                         or a session token re-read from the cookie): never a fresh browser login
	 */
	public function markLogin(bool $tokenLogin = false): void {
		if (!$tokenLogin && $this->loginQualifies()) {
			$this->session->set(self::MARKER, '1');
		} else {
			$this->session->remove(self::MARKER);
		}
	}

	/**
	 * Whether this request may record a person's confirmation: the session
	 * has the marker, the request has no authentication header, the session
	 * no app password, and the request a valid CSRF token.
	 */
	public function allowsConfirmation(): bool {
		return $this->session->get(self::MARKER) === '1'
			&& !$this->hasAuthHeader()
			&& !$this->hasAppPassword()
			&& $this->hasValidCsrfToken();
	}

	private function hasAuthHeader(): bool {
		foreach (self::AUTH_HEADERS as $header) {
			if ($this->request->getHeader($header) !== '') {
				return true;
			}
		}
		return false;
	}

	private function hasAppPassword(): bool {
		/** @var mixed $appPassword */
		$appPassword = $this->session->get('app_password');
		return $appPassword !== null && $appPassword !== '';
	}

	/**
	 * The request's CSRF token matches the session's, checked here rather
	 * than by `IRequest::passesCSRFCheck()`, which an `OCS-APIRequest` header
	 * satisfies. The strict cookie check still has to pass.
	 */
	private function hasValidCsrfToken(): bool {
		if (!$this->request->passesStrictCookieCheck()) {
			return false;
		}
		/** @var mixed $expected */
		$expected = $this->session->get(self::CSRF_SESSION_KEY);
		if (!is_string($expected) || $expected === '') {
			return false;
		}
		$sent = $this->request->getHeader('requesttoken');
		if ($sent === '') {
			/** @var mixed $param */
			$param = $this->request->getParam('requesttoken');
			$sent = is_string($param) ? $param : '';
		}
		$decrypted = self::decryptCsrfToken($sent);
		return $decrypted !== '' && hash_equals($expected, $decrypted);
	}

	/**
	 * The raw token behind a request token as the page sends it,
	 * `base64(token XOR pad):base64(pad)` (`OC\Security\CSRF\CsrfToken`);
	 * '' for anything malformed.
	 */
	public static function decryptCsrfToken(string $sent): string {
		$parts = explode(':', $sent);
		if (count($parts) !== 2) {
			return '';
		}
		$obfuscated = base64_decode($parts[0], true);
		$pad = base64_decode($parts[1], true);
		if ($obfuscated === false || $pad === false || $obfuscated === '' || strlen($obfuscated) !== strlen($pad)) {
			return '';
		}
		return $obfuscated ^ $pad;
	}
}
