<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Source;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Config\IUserMountCache;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;

/**
 * The photos of a user as the app Memories indexed them, read only.
 */
class Memories {
	private const DATES = ['SubSecDateTimeOriginal', 'DateTimeOriginal', 'SubSecCreateDate', 'CreateDate'];
	private const COUNTRY = 2;
	private const TOWN = 8;

	public function __construct(
		private IDBConnection $db,
		private IUserMountCache $mounts,
		private IConfig $config,
	) {
	}

	/**
	 * The photos that the user can open, without videos. Memories takes the
	 * file time when a photo has no capture time. Then taken is empty here.
	 * An unknown size is empty too.
	 *
	 * @return \Generator<int, array{version: string, name: string, own: bool, taken: string, lat: string, lon: string, width: int|string, height: int|string}> by file id
	 */
	public function photos(IUser $user): \Generator {
		$seen = [];
		foreach ($this->mounts->getMountsForUser($user) as $mount) {
			$own = $mount->getMountPoint() === '/' . $user->getUID() . '/';
			$root = $own ? 'files' : $mount->getRootInternalPath();
			foreach ($this->below($mount->getStorageId(), $root) as $row) {
				$id = (int)$row['fileid'];
				if (isset($seen[$id])) {
					continue;
				}
				$seen[$id] = true;
				yield $id => [
					'version' => $row['etag'],
					'name' => $row['name'],
					'own' => $own,
					'taken' => self::isDated((string)$row['exif']) ? substr((string)$row['datetaken'], 0, 19) : '',
					'lat' => (string)$row['lat'],
					'lon' => (string)$row['lon'],
					'width' => (int)$row['w'] ?: '',
					'height' => (int)$row['h'] ?: '',
				];
			}
		}
	}

	/**
	 * The town and the country of the photos with a position, in the language of the user.
	 *
	 * @return array<int, array{place_name?: string, country?: string}> by file id
	 */
	public function places(IUser $user): array {
		$language = explode('_', $this->config->getUserValue($user->getUID(), 'core', 'lang', 'en'))[0];
		$names = [];
		$query = $this->db->getQueryBuilder();
		$query->select('osm_id', 'name', 'admin_level', 'other_names')
			->from('memories_planet')
			->where($query->expr()->gte('admin_level', $query->createNamedParameter(self::COUNTRY, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->lte('admin_level', $query->createNamedParameter(self::TOWN, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->in('osm_id', $query->createFunction($this->used())));
		$result = $query->executeQuery();
		while ($row = $result->fetch()) {
			$level = (int)$row['admin_level'];
			$others = json_decode((string)$row['other_names'], true);
			$local = $level !== self::COUNTRY && preg_match('/\p{Latin}/u', $row['name']) === 1 ? $row['name'] : '';
			$names[(int)$row['osm_id']] = [$level, ($others[$language] ?? '') ?: $local ?: ($others['en'] ?? '') ?: $row['name']];
		}
		$result->closeCursor();
		return $this->named($names);
	}

	private function used(): string {
		$used = $this->db->getQueryBuilder();
		return $used->selectDistinct('osm_id')->from('memories_places')->getSQL();
	}

	/**
	 * @param array<int, array{int, string}> $names the level and the name by OSM id
	 * @return array<int, array{place_name?: string, country?: string}>
	 */
	private function named(array $names): array {
		$query = $this->db->getQueryBuilder();
		$result = $query->select('fileid', 'osm_id')->from('memories_places')->executeQuery();
		$found = [];
		$levels = [];
		while ($row = $result->fetch()) {
			[$level, $name] = $names[(int)$row['osm_id']] ?? [0, ''];
			$id = (int)$row['fileid'];
			if ($level === self::COUNTRY) {
				$found[$id]['country'] = $name;
			}
			if ($level > ($levels[$id] ?? 0)) {
				$levels[$id] = $level;
				$found[$id]['place_name'] = $name;
			}
		}
		$result->closeCursor();
		return $found;
	}

	/**
	 * @return \Generator<array<string, mixed>>
	 */
	private function below(int $storage, string $root): \Generator {
		$query = $this->db->getQueryBuilder();
		$query->select('m.fileid', 'f.etag', 'f.name', 'm.datetaken', 'm.exif', 'm.lat', 'm.lon', 'm.w', 'm.h')
			->from('memories', 'm')
			->innerJoin('m', 'filecache', 'f', $query->expr()->eq('f.fileid', 'm.fileid'))
			->where($query->expr()->eq('f.storage', $query->createNamedParameter($storage, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('m.isvideo', $query->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
			->andWhere($query->expr()->eq('m.orphan', $query->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)));
		if ($root !== '') {
			$query->andWhere($query->expr()->orX(
				$query->expr()->eq('f.path', $query->createNamedParameter($root)),
				$query->expr()->like('f.path', $query->createNamedParameter($this->db->escapeLikeParameter($root) . '/%')),
			));
		}
		$result = $query->executeQuery();
		while ($row = $result->fetch()) {
			yield $row;
		}
		$result->closeCursor();
	}

	private static function isDated(string $exif): bool {
		$tags = json_decode($exif, true);
		foreach (is_array($tags) ? self::DATES : [] as $name) {
			if (preg_match('/^(?!0000)\d{4}/', (string)($tags[$name] ?? '')) === 1) {
				return true;
			}
		}
		return false;
	}
}
