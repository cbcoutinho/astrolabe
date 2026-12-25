<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Table holding the confirmations a person gave in the MCP App host dialog
 * for person-confirmed tools (nextcloud-mcp-server ADR-047).
 *
 * At most one row per user, tool and token hash, deleted when the MCP server
 * consumes it or when it expires. See `ApprovalConfirmationMapper`.
 *
 * @psalm-suppress UnusedClass — discovered and run by the migration framework.
 */
final class Version0680Date20261225000000CreateApprovalConfirmations extends SimpleMigrationStep {
	#[\Override]
	public function name(): string {
		return 'Create the Astrolabe approval confirmation table';
	}

	#[\Override]
	public function description(): string {
		return 'Stores the confirmations people give for person-confirmed MCP tool calls until the MCP server consumes them.';
	}

	/**
	 * @param \Closure(): ISchemaWrapper $schemaClosure
	 * @param array<array-key, mixed> $options
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('astrolabe_approval_conf')) {
			return null;
		}

		$table = $schema->createTable('astrolabe_approval_conf');
		$table->addColumn('id', Types::BIGINT, [
			'autoincrement' => true,
			'notnull' => true,
			'length' => 20,
		]);
		$table->addColumn('user_id', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->addColumn('tool', Types::STRING, [
			'notnull' => true,
			'length' => 255,
		]);
		// Lowercase hex SHA-256 of the approval token; the token itself is never stored.
		$table->addColumn('token_hash', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->addColumn('created_at', Types::INTEGER, [
			'notnull' => true,
			'default' => 0,
		]);
		$table->addColumn('expires_at', Types::INTEGER, [
			'notnull' => true,
			'default' => 0,
		]);

		/** @psalm-suppress DeprecatedMethod — the replacement is not in the OCP surface. */
		$table->setPrimaryKey(['id']);
		// A token is bound to one user and tool. Unique per user, not on the hash
		// alone, so no other user can occupy a hash; the tool stays out of the
		// key to keep it within index length limits.
		$table->addUniqueIndex(['user_id', 'token_hash'], 'astrolabe_apconf_hash');
		$table->addIndex(['expires_at'], 'astrolabe_apconf_expires');

		return $schema;
	}
}
