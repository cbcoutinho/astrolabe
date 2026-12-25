<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Service\McpApp;

use OCA\Astrolabe\Db\ApprovalConfirmationMapper;
use OCA\Astrolabe\Service\McpServerClient;
use OCA\Astrolabe\Service\McpTokenMinter;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * The host's two duties for a person-confirmed tool (nextcloud-mcp-server
 * ADR-047, ADR-0002 §7): fetch the summary the MCP server bound to the
 * approval token, for the host dialog (C6), and record the person's
 * confirmation for the MCP server to consume (C2, C3).
 *
 * Both work on the token's hash (C1) only: the token itself is never stored.
 *
 * @psalm-suppress ClassMustBeFinal — kept non-final so the controller tests can mock it.
 */
class PersonConfirmation {
	/** @psalm-suppress PossiblyUnusedMethod — constructed via DI. */
	public function __construct(
		private McpServerClient $client,
		private McpTokenMinter $tokenMinter,
		private ApprovalConfirmationMapper $confirmations,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/** C1: the lowercase hex SHA-256 of the UTF-8 bytes of the token as sent. */
	public static function tokenHash(string $approval): string {
		return hash('sha256', $approval);
	}

	/**
	 * The server-written summary of the change behind `$approval`, or null
	 * when the MCP server has none for this user and tool (or cannot say).
	 */
	public function summary(string $userId, string $tool, string $approval): ?string {
		try {
			$token = $this->tokenMinter->mintForUser($userId);
		} catch (\Throwable $e) {
			$this->logger->warning('Could not mint a token to fetch the approval summary', ['exception' => $e]);
			return null;
		}
		return $this->client->getApprovalSummary($token, self::tokenHash($approval), $tool);
	}

	/**
	 * Record that the person confirmed `$tool` for `$approval`.
	 *
	 * @throws \Throwable when the row cannot be written; the call must then not be forwarded
	 */
	public function record(string $userId, string $tool, string $approval): void {
		$this->confirmations->record($userId, $tool, self::tokenHash($approval), $this->time->getTime());
	}
}
