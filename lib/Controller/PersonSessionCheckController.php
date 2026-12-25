<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Controller;

use OCA\Astrolabe\Service\McpApp\InteractiveSession;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IRequest;

/**
 * TEST-ONLY: answers whether the session check of a confirmed call to a
 * person-confirmed tool ({@see InteractiveSession::allowsConfirmation()},
 * the one {@see McpAppController::callTool()} runs) would refuse this
 * request, for the Playwright login-type tests against a real Nextcloud.
 *
 * The e2e lanes run Astrolabe against the real MCP server, whose pinned image
 * has no person-confirmed tool yet, and Astrolabe has one MCP server URL per
 * instance, so the fake MCP server's person-confirmed tool cannot be listed
 * in those lanes without breaking their other specs.
 *
 * Every request answers 404 unless the system config (config.php) flag
 * `astrolabe.person_session_check_endpoint_enabled` is true. Only the e2e
 * lanes' setup hooks set it. It must never be enabled in production: it tells
 * a caller how its session is classified. It records and forwards nothing.
 * `#[NoCSRFRequired]` so that the CSRF token is judged by the shared check
 * itself, as it is for callTool, rather than refused earlier by the framework.
 *
 * @psalm-api — routed via appinfo/routes.php.
 */
final class PersonSessionCheckController extends Controller {
	public const SYSTEM_FLAG = 'astrolabe.person_session_check_endpoint_enabled';

	/** @psalm-suppress PossiblyUnusedMethod — instantiated by the Nextcloud DI container. */
	public function __construct(
		string $appName,
		IRequest $request,
		private IConfig $config,
		private InteractiveSession $session,
	) {
		parent::__construct($appName, $request);
	}

	/** @psalm-suppress PossiblyUnusedMethod — routed via appinfo/routes.php. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	public function check(): JSONResponse {
		if (!$this->config->getSystemValueBool(self::SYSTEM_FLAG, false)) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		}
		if (!$this->session->allowsConfirmation()) {
			return new JSONResponse(['error' => InteractiveSession::REFUSAL_MESSAGE, 'code' => InteractiveSession::REFUSAL_CODE], Http::STATUS_FORBIDDEN);
		}
		return new JSONResponse(['interactive' => true]);
	}
}
