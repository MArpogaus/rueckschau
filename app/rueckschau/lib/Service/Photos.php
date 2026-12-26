<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCP\AppFramework\Db\TTransactional;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * The photos of each user with the groups and grades of photosieve.
 */
class Photos {
	use TTransactional;

	public const LABELS = ['day', 'place', 'motif', 'scene', 'duplicate', 'trip', 'duplicate_source'];
	public const GRADES = ['sharpness', 'exposure', 'eyes', 'smile', 'taste', 'quality', 'shot', 'best'];
	private const TABLE = 'rueckschau_photos';
	private const WHOLE = ['own', 'width', 'height', 'place', 'motif', 'scene', 'duplicate'];
	private const TEXTS = ['version', 'taken', 'day', 'place_name', 'country', 'trip', 'duplicate_source'];

	public function __construct(
		private IDBConnection $db,
	) {
	}

	/**
	 * @return array<int, string> the version of each photo that has grades, by file id
	 */
	public function versions(string $userId): array {
		$query = $this->db->getQueryBuilder();
		$query->select('fileid', 'version')
			->from(self::TABLE)
			->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)))
			->andWhere($query->expr()->isNotNull('quality'));
		$found = [];
		$result = $query->executeQuery();
		while ($row = $result->fetch()) {
			$found[(int)$row['fileid']] = $row['version'];
		}
		$result->closeCursor();
		return $found;
	}

	/**
	 * @return array<int, array<string, mixed>> the photos of the user by file id, in the order of their time
	 */
	public function all(string $userId): array {
		return $this->rows($this->of($userId));
	}

	/**
	 * @param int[] $ids
	 * @return array<int, array<string, mixed>> these photos of the user by file id, in the order of their time
	 */
	public function some(string $userId, array $ids): array {
		$found = [];
		foreach (array_chunk($ids, 1000) as $some) {
			$query = $this->of($userId);
			$query->andWhere($query->expr()->in('fileid', $query->createNamedParameter($some, IQueryBuilder::PARAM_INT_ARRAY)));
			$found += $this->rows($query);
		}
		return $found;
	}

	private function of(string $userId): IQueryBuilder {
		$query = $this->db->getQueryBuilder();
		return $query->select('fileid', ...self::WHOLE, ...self::TEXTS, ...self::GRADES)
			->from(self::TABLE)
			->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)))
			->orderBy('taken')
			->addOrderBy('fileid');
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private function rows(IQueryBuilder $query): array {
		$found = [];
		$result = $query->executeQuery();
		while ($row = $result->fetch()) {
			foreach (self::WHOLE as $name) {
				$row[$name] = $row[$name] === null ? null : (int)$row[$name];
			}
			foreach (self::GRADES as $name) {
				$row[$name] = $row[$name] === null ? null : (float)$row[$name];
			}
			$row['fileid'] = (int)$row['fileid'];
			$found[$row['fileid']] = $row;
		}
		$result->closeCursor();
		return $found;
	}

	/**
	 * Replace all photos of the user in one transaction.
	 *
	 * @param array<int, array<string, string>> $rows by file id; an empty text means unknown
	 */
	public function replace(string $userId, array $rows): void {
		$this->atomic(function () use ($userId, $rows): void {
			$this->forget($userId);
			$insert = $this->db->getQueryBuilder();
			$columns = [...self::WHOLE, ...self::TEXTS, ...self::GRADES];
			$insert->insert(self::TABLE)->values(
				['user_id' => $insert->createParameter('user_id'), 'fileid' => $insert->createParameter('fileid')]
				+ array_combine($columns, array_map($insert->createParameter(...), $columns)),
			);
			$insert->setParameter('user_id', $userId);
			foreach ($rows as $id => $row) {
				$insert->setParameter('fileid', $id, IQueryBuilder::PARAM_INT);
				foreach ($columns as $name) {
					$value = $row[$name] ?? '';
					$insert->setParameter($name, match (true) {
						$value === '' => null,
						in_array($name, self::WHOLE, true) => (int)$value,
						default => $value,
					}, $value === '' ? IQueryBuilder::PARAM_NULL : (in_array($name, self::WHOLE, true) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
				}
				$insert->executeStatement();
			}
		}, $this->db);
	}

	public function forget(string $userId): void {
		$query = $this->db->getQueryBuilder();
		$query->delete(self::TABLE)->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)));
		$query->executeStatement();
	}
}
