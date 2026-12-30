<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Controller;

use OCA\Astrolabe\AppInfo\Application;
use OCA\Astrolabe\Service\Assistant\AgentLoop;
use OCA\Astrolabe\Settings\Admin as AdminSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IRequest;

/**
 * The admin's replacement for the agent's editable tool guidance (ADR 0003).
 *
 * Admin-only: no method carries `#[NoAdminRequired]`, so Nextcloud's security
 * middleware refuses everyone else. Only the editable guidance is replaced;
 * the code-owned paragraphs of the prompt are built by {@see AgentLoop}
 * whatever is stored here.
 */
class AgentToolGuidanceController extends Controller {
	/** @psalm-suppress PossiblyUnusedMethod — constructed via DI. */
	public function __construct(
		string $appName,
		IRequest $request,
		private IAppConfig $appConfig,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * The stored guidance, the built-in one and whether the built-in one changed
	 * since the stored value was saved.
	 *
	 * @psalm-suppress PossiblyUnusedMethod — routed.
	 */
	public function get(): JSONResponse {
		$value = $this->appConfig->getValueString(Application::APP_ID, AdminSettings::SETTING_AGENT_TOOL_GUIDANCE, '');
		$base = $this->appConfig->getValueString(Application::APP_ID, AdminSettings::SETTING_AGENT_TOOL_GUIDANCE_BASE, '');
		return new JSONResponse([
			'value' => $value,
			'builtIn' => AgentLoop::BUILT_IN_GUIDANCE,
			'stale' => $value !== '' && $base !== AgentLoop::builtInGuidanceFingerprint(),
		]);
	}

	/**
	 * Save a replacement. Empty, whitespace-only or the built-in text itself
	 * resets to the built-in guidance.
	 *
	 * @psalm-suppress PossiblyUnusedMethod — routed.
	 */
	public function save(string $value = ''): JSONResponse {
		if (mb_strlen($value) > AgentLoop::MAX_GUIDANCE_CHARS) {
			return new JSONResponse(
				['error' => sprintf('Tool guidance can be at most %d characters long.', AgentLoop::MAX_GUIDANCE_CHARS)],
				Http::STATUS_BAD_REQUEST,
			);
		}
		$value = trim($value);
		if ($value === '' || $value === trim(AgentLoop::BUILT_IN_GUIDANCE)) {
			$this->appConfig->deleteKey(Application::APP_ID, AdminSettings::SETTING_AGENT_TOOL_GUIDANCE);
			$this->appConfig->deleteKey(Application::APP_ID, AdminSettings::SETTING_AGENT_TOOL_GUIDANCE_BASE);
			return $this->get();
		}
		$this->appConfig->setValueString(Application::APP_ID, AdminSettings::SETTING_AGENT_TOOL_GUIDANCE, $value);
		$this->appConfig->setValueString(Application::APP_ID, AdminSettings::SETTING_AGENT_TOOL_GUIDANCE_BASE, AgentLoop::builtInGuidanceFingerprint());
		return $this->get();
	}
}
