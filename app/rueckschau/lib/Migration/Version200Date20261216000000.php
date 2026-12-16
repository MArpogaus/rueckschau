<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version200Date20261216000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('rueckschau_decisions')) {
			return null;
		}
		$table = $schema->createTable('rueckschau_decisions');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16]);
		$table->addColumn('object', Types::STRING, ['notnull' => true, 'length' => 128]);
		$table->addColumn('album', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
		$table->addColumn('created', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['user_id', 'kind', 'object'], 'rueckschau_dec_uko');
		return $schema;
	}
}
