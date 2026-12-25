<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Listener;

use OCA\Astrolabe\Service\McpApp\InteractiveSession;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\PostLoginEvent;
use OCP\User\Events\UserLoggedInWithCookieEvent;

/**
 * Sets or removes the interactive-login marker (C0.2) when a login runs, so
 * only a session that began as a person's browser login may confirm a
 * person-confirmed tool ({@see InteractiveSession}).
 *
 * Which events fire for which login (nextcloud/server master, user_oidc main):
 *
 * - `PostLoginEvent`, from `OC\User\Session::completeLogin()`, fires for the
 *   password form (login chain), single sign-on in the browser (user_oidc's
 *   callback calls `completeLogin()` with no header: marker set), app-password
 *   and session-token logins (`loginWithToken()`), Basic with the real
 *   password (`logClientIn()`), and a `user_oidc` bearer token that starts a
 *   new login (`OC_User::loginWithApache()`). The header ones carry
 *   `Authorization`, so the marker is removed. Token logins (`isTokenLogin()`) never get it. `app_password` is written only
 *   after this event, which is why the request check repeats that test.
 * - `UserLoggedInWithCookieEvent`, from `Session::loginWithCookie()`: the
 *   remember-me cookie, which does not run `completeLogin()`. Without it a
 *   browser user whose PHP session expired would lose the marker.
 * - No event: a `user_oidc` bearer token of the user already signed in to
 *   this session (`loginWithApache()` returns early). The marker stays; the
 *   request is refused by the header check. Accepted (ADR-047).
 *
 * @template-implements IEventListener<Event>
 * @psalm-suppress UnusedClass — registered in Application::register().
 */
final class InteractiveLoginListener implements IEventListener {
	/** @psalm-suppress PossiblyUnusedMethod — constructed via DI. */
	public function __construct(
		private InteractiveSession $session,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof PostLoginEvent) {
			// A token login (app password, or a session token read back from the
			// cookie after the session data was lost) is never a fresh browser
			// login, whatever headers it has: no marker. A browser user who hits
			// the second case logs in again.
			$this->session->markLogin($event->isTokenLogin());
		} elseif ($event instanceof UserLoggedInWithCookieEvent) {
			// Remember-me: the browser's own long-lived cookie, checked for headers like any login.
			$this->session->markLogin();
		}
	}
}
