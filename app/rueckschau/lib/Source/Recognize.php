<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Source;

use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * The people that the user named in Recognize, read only.
 */
class Recognize {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	/**
	 * @return list<array{id: int, x: float, y: float, width: float, height: float, person: string}> the faces with a name; empty without Recognize
	 */
	public function faces(string $userId): array {
		$query = $this->named($userId);
		$query->select('d.file_id', 'd.x', 'd.y', 'd.width', 'd.height', 'c.title');
		return array_map(static fn (array $row): array => [
			'id' => (int)$row['file_id'],
			'x' => (float)$row['x'],
			'y' => (float)$row['y'],
			'width' => (float)$row['width'],
			'height' => (float)$row['height'],
			'person' => $row['title'],
		], $this->rows($query));
	}

	/**
	 * @return array<string, list<int>> the photos of each person, the person with the most photos first
	 */
	public function people(string $userId): array {
		$query = $this->named($userId);
		$query->selectDistinct(['c.title', 'd.file_id'])->orderBy('c.title');
		$people = [];
		foreach ($this->rows($query) as $row) {
			$people[$row['title']][] = (int)$row['file_id'];
		}
		uasort($people, static fn (array $a, array $b): int => count($b) <=> count($a));
		return $people;
	}

	private function named(string $userId): IQueryBuilder {
		$query = $this->db->getQueryBuilder();
		return $query->from('recognize_face_detections', 'd')
			->innerJoin('d', 'recognize_face_clusters', 'c', $query->expr()->eq('c.id', 'd.cluster_id'))
			->where($query->expr()->eq('d.user_id', $query->createNamedParameter($userId)))
			->andWhere($query->expr()->eq('c.user_id', $query->createNamedParameter($userId)))
			->andWhere($query->expr()->neq('c.title', $query->createNamedParameter('')));
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function rows(IQueryBuilder $query): array {
		try {
			return $query->executeQuery()->fetchAll();
		} catch (Exception $e) {
			if ($e->getReason() === Exception::REASON_DATABASE_OBJECT_NOT_FOUND) {
				return [];
			}
			throw $e;
		}
	}
}
