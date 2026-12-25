<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Controller;

use OCA\Astrolabe\Db\ApprovalConfirmationMapper;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * The MCP server consumes a person's confirmation here before it runs a
 * person-confirmed tool (C3, nextcloud-mcp-server ADR-047).
 *
 * Admin-only, like `credentials#getCredentials`: the method carries no
 * `#[NoAdminRequired]`, so Nextcloud's SecurityMiddleware refuses anyone but
 * an admin, and the MCP server calls it with its OAuth client-credentials
 * token. `#[NoCSRFRequired]` because that caller is a server with a bearer
 * token, not a browser session; a cross-site form post cannot send the JSON
 * body this needs, and the most a forged call could do is spend a
 * confirmation, never create one.
 *
 * It only deletes: at most one unexpired row, matched on user, tool and token
 * hash. It never lists rows and never says why there was no match.
 *
 * @psalm-api — routed via appinfo/routes.php.
 */
final class ApprovalConfirmationController extends Controller {
	/** @psalm-suppress PossiblyUnusedMethod — instantiated by the Nextcloud DI container. */
	public function __construct(
		string $appName,
		IRequest $request,
		private ApprovalConfirmationMapper $confirmations,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/** @psalm-suppress PossiblyUnusedMethod — routed via appinfo/routes.php. */
	#[NoCSRFRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	public function consume(): JSONResponse {
		/** @var mixed $userId */
		$userId = $this->request->getParam('user_id');
		/** @var mixed $tool */
		$tool = $this->request->getParam('tool');
		/** @var mixed $tokenHash */
		$tokenHash = $this->request->getParam('token_hash');
		if (!is_string($userId) || $userId === '' || !is_string($tool) || $tool === ''
			|| !is_string($tokenHash) || !ApprovalConfirmationMapper::isTokenHash($tokenHash)) {
			return new JSONResponse(['error' => 'Expected user_id, tool and a lowercase hex SHA-256 token_hash'], Http::STATUS_BAD_REQUEST);
		}
		$row = $this->confirmations->consume($userId, $tool, $tokenHash, $this->time->getTime());
		if ($row === null) {
			// Low level, but there: a refused tool run shows up next to it.
			$this->logger->debug('No person confirmation to consume for tool {tool} of user {uid}', ['tool' => $tool, 'uid' => $userId]);
			return new JSONResponse(['confirmed' => false], Http::STATUS_NOT_FOUND);
		}
		$this->logger->info('Person confirmation consumed for tool {tool} of user {uid}', ['tool' => $tool, 'uid' => $userId]);
		return new JSONResponse(['confirmed' => true, 'confirmed_at' => $row->getCreatedAt()]);
	}
}
