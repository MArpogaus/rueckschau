<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

class Decisions {
	public const MINE = 'photo-mine';
	public const REJECTED = 'photo-rejected';
	public const BELONGS = 'photo-belongs';
	public const SEEN = 'photo-seen';
	public const HIDDEN_PHOTO = 'photo-hidden';
	public const TRASHED_PHOTO = 'photo-trashed';
	public const HIDDEN_RESULT = 'result-hidden';
	public const SAVED_RESULT = 'result-saved';
	public const OFFERED_PICK = 'album-offered';
	public const FEED_FAVORITE = 'favorite-feed';
	private const TABLE = 'rueckschau_decisions';

	public function __construct(
		private IDBConnection $db,
	) {
	}

	/**
	 * @return array<string, ?int> the objects of one kind of the user, with their album
	 */
	public function of(string $userId, string $kind): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('object', 'album')
			->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter($kind)));
		$found = [];
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$found[(string)$row['object']] = $row['album'] === null ? null : (int)$row['album'];
		}
		$result->closeCursor();
		return $found;
	}

	/**
	 * Record the objects of one kind for the user; known objects stay as they are.
	 *
	 * @param string[] $objects
	 * @return int the number of new records
	 */
	public function add(string $userId, string $kind, array $objects, ?int $album = null): int {
		$known = $this->of($userId, $kind);
		$added = 0;
		foreach (array_unique($objects) as $object) {
			if (array_key_exists($object, $known)) {
				continue;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->insert(self::TABLE)->values([
				'user_id' => $qb->createNamedParameter($userId),
				'kind' => $qb->createNamedParameter($kind),
				'object' => $qb->createNamedParameter($object),
				'album' => $qb->createNamedParameter($album, $album === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
			]);
			try {
				$qb->executeStatement();
				$added++;
			} catch (Exception $e) {
				if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $e;
				}
			}
		}
		return $added;
	}

	/**
	 * Delete the records of some objects of one kind for the user.
	 *
	 * @param string[] $objects
	 * @return int the number of deleted records
	 */
	public function remove(string $userId, string $kind, array $objects): int {
		if ($objects === []) {
			return 0;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter($kind)))
			->andWhere($qb->expr()->in('object', $qb->createNamedParameter(array_values($objects), IQueryBuilder::PARAM_STR_ARRAY)));
		return $qb->executeStatement();
	}

	public function forget(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
	}
}
