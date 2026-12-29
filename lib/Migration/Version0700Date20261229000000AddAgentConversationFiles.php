<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Adds the files a conversation remembers to `astrolabe_agent_conv`.
 *
 * The Assistant sends only the newest message's attachments, so the agent keeps
 * the file ids of a conversation (a JSON list, at most 10) and sends them again
 * on later turns. A column of its own rather than a key on the stored turns:
 * the turns are trimmed to the last 20, and the files must outlive that.
 *
 * @psalm-suppress UnusedClass — discovered and run by the migration framework.
 */
final class Version0700Date20261229000000AddAgentConversationFiles extends SimpleMigrationStep {
	#[\Override]
	public function name(): string {
		return 'Add remembered files to Astrolabe agent conversations';
	}

	#[\Override]
	public function description(): string {
		return 'Stores the ids of files attached in an agent conversation, so follow-up questions can use them.';
	}

	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array<array-key, mixed> $options
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if (!$schema->hasTable('astrolabe_agent_conv')) {
			return null;
		}
		$table = $schema->getTable('astrolabe_agent_conv');
		if ($table->hasColumn('file_ids')) {
			return null;
		}
		// Nullable: existing rows remember no files, and MySQL gives a TEXT
		// column no default.
		$table->addColumn('file_ids', Types::TEXT, [
			'notnull' => false,
		]);
		return $schema;
	}
}
