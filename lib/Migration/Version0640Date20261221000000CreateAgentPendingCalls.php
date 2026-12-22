<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Table holding the Assistant agent's tool calls that wait for confirmation.
 *
 * One row per conversation at most (unique on the token), looked up by user
 * and token, and deleted when used, cancelled or expired. See
 * `AgentPendingCallMapper`.
 *
 * @psalm-suppress UnusedClass — discovered and run by the migration framework.
 */
final class Version0640Date20261221000000CreateAgentPendingCalls extends SimpleMigrationStep {
	#[\Override]
	public function name(): string {
		return 'Create the Astrolabe agent pending call table';
	}

	#[\Override]
	public function description(): string {
		return 'Stores agent tool calls that wait for the user to confirm or cancel them.';
	}

	/**
	 * @param \Closure(): ISchemaWrapper $schemaClosure
	 * @param array<array-key, mixed> $options
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('astrolabe_agent_pending')) {
			return null;
		}

		$table = $schema->createTable('astrolabe_agent_pending');
		$table->addColumn('id', Types::BIGINT, [
			'autoincrement' => true,
			'notnull' => true,
			'length' => 20,
		]);
		$table->addColumn('token', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->addColumn('user_id', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->addColumn('tool', Types::STRING, [
			'notnull' => true,
			'length' => 255,
		]);
		// Nullable: a tool may have neither a title nor a name worth showing, and
		// an empty string is left out of the INSERT (see AgentPendingCall).
		$table->addColumn('title', Types::STRING, [
			'notnull' => false,
			'length' => 255,
		]);
		// TEXT columns get no usable default on MySQL/MariaDB; the entity always
		// writes `arguments`, and `message` may be empty, so it is nullable.
		$table->addColumn('arguments', Types::TEXT, [
			'notnull' => true,
		]);
		$table->addColumn('message', Types::TEXT, [
			'notnull' => false,
		]);
		$table->addColumn('digest', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->addColumn('destructive', Types::SMALLINT, [
			'notnull' => true,
			'default' => 0,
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
		// At most one pending call per conversation.
		$table->addUniqueIndex(['token'], 'astrolabe_agpend_token');
		$table->addIndex(['expires_at'], 'astrolabe_agpend_expires');

		return $schema;
	}
}
