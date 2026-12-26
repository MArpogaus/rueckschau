<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version300Date20261226000000 extends SimpleMigrationStep {
	private const TEXTS = ['version' => 64, 'taken' => 19, 'day' => 10, 'place_name' => 255, 'country' => 255, 'trip' => 16, 'trip_source' => 8, 'duplicate_source' => 16];
	private const LABELS = ['place', 'motif', 'scene', 'duplicate', 'width', 'height'];
	private const GRADES = ['sharpness', 'exposure', 'eyes', 'smile', 'taste', 'quality', 'shot', 'best'];

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('rueckschau_photos')) {
			return null;
		}
		$table = $schema->createTable('rueckschau_photos');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('fileid', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$table->addColumn('own', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
		foreach (self::TEXTS as $name => $length) {
			$table->addColumn($name, Types::STRING, ['notnull' => false, 'length' => $length]);
		}
		foreach (self::LABELS as $name) {
			$table->addColumn($name, Types::BIGINT, ['notnull' => false]);
		}
		foreach (self::GRADES as $name) {
			$table->addColumn($name, Types::FLOAT, ['notnull' => false]);
		}
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['user_id', 'fileid'], 'rueckschau_photo_uf');
		$table->addIndex(['user_id', 'trip'], 'rueckschau_photo_ut');
		$table->addIndex(['user_id', 'day'], 'rueckschau_photo_ud');
		return $schema;
	}
}
