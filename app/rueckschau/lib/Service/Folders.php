<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCP\Config\IUserConfig;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;

class Folders {
	private const CHOSEN = 'folders';

	public function __construct(
		private IAppConfig $appConfig,
		private IUserConfig $userConfig,
		private IDBConnection $db,
		private IUserManager $users,
		private IRootFolder $root,
	) {
	}

	/**
	 * A value that is no list of plain paths protects all files.
	 *
	 * @return string[] path prefixes relative to the files root of the user
	 */
	public function all(): array {
		$stored = json_decode($this->appConfig->getValueString('rueckschau', 'protected_folders', '[]'), true);
		return array_values(array_map(self::path(...), is_array($stored) ? $stored : ['/']));
	}

	/**
	 * @param string $lines one folder per line
	 */
	public function set(string $lines): void {
		$this->appConfig->setValueString('rueckschau', 'protected_folders', json_encode(self::lines($lines), JSON_UNESCAPED_UNICODE));
	}

	/**
	 * @return string[] the folders that the views of the library show to the user, empty for all
	 */
	public function chosen(string $userId): array {
		return array_values(array_filter($this->userConfig->getValueArray($userId, 'rueckschau', self::CHOSEN), 'is_string'));
	}

	/**
	 * Choose the folders of the views of the library. An empty text or the
	 * line / means all folders. A line that names no folder of the user is an
	 * error, and then nothing is stored.
	 *
	 * @param string $text one folder per line
	 * @return string[] the lines that name no folder
	 */
	public function choose(string $userId, string $text): array {
		$home = $this->root->getUserFolder($userId);
		$paths = [];
		$wrong = [];
		foreach (self::lines($text) as $line) {
			$path = self::path($line);
			if ($path === '/' ? trim($line, "/ \t") !== '' : !self::has($home, $path)) {
				$wrong[] = $line;
			}
			$paths[] = $path;
		}
		if ($wrong === []) {
			$this->userConfig->setValueArray($userId, 'rueckschau', self::CHOSEN, in_array('/', $paths, true) ? [] : array_values(array_unique($paths)));
		}
		return $wrong;
	}

	/**
	 * The folder of each of the files that the user owns.
	 *
	 * @param int[] $ids
	 * @return array<int, string> the path relative to the files root of the user, by file id
	 */
	public function dirs(string $userId, array $ids): array {
		return array_map(static fn (array $file): string => dirname($file['path']), $this->files($userId, $ids));
	}

	/**
	 * The path and the size of each of the files that the user owns.
	 *
	 * @param int[] $ids
	 * @return array<int, array{path: string, size: int}> by file id
	 */
	public function files(string $userId, array $ids): array {
		$storage = $this->root->getUserFolder($userId)->getStorage()->getCache()->getNumericStorageId();
		$files = [];
		foreach (array_chunk(array_values(array_unique($ids)), 1000) as $part) {
			$query = $this->db->getQueryBuilder();
			$query->select('fileid', 'path', 'size')
				->from('filecache')
				->where($query->expr()->eq('storage', $query->createNamedParameter($storage, IQueryBuilder::PARAM_INT)))
				->andWhere($query->expr()->in('fileid', $query->createNamedParameter($part, IQueryBuilder::PARAM_INT_ARRAY)));
			$result = $query->executeQuery();
			while ($row = $result->fetch()) {
				if (str_starts_with($row['path'], 'files/')) {
					$files[(int)$row['fileid']] = ['path' => substr($row['path'], strlen('files')), 'size' => (int)$row['size']];
				}
			}
			$result->closeCursor();
		}
		return $files;
	}

	/**
	 * @param array<int, string> $dirs the result of dirs
	 * @param string[] $folders
	 * @return array<int, string> the files in one of the folders or below it
	 */
	public static function inside(array $dirs, array $folders): array {
		$known = [];
		return array_filter($dirs, static function (string $dir) use (&$known, $folders): bool {
			return $known[$dir] ??= self::covers($dir, $folders);
		});
	}

	/**
	 * @return string[] the protected folders that no user has, for example after a typing error
	 */
	public function unknown(): array {
		$unknown = $this->all();
		$this->users->callForSeenUsers(function (IUser $user) use (&$unknown): bool {
			$home = $this->root->getUserFolder($user->getUID());
			$unknown = array_filter($unknown, static fn (string $path): bool => !self::has($home, $path));
			return $unknown !== [];
		});
		return array_values($unknown);
	}

	/**
	 * @param string[] $folders the result of all
	 */
	public static function covers(?string $path, array $folders): bool {
		if ($path === null) {
			return true;
		}
		foreach ($folders as $folder) {
			if (str_starts_with(mb_strtolower("$path/"), mb_strtolower(rtrim($folder, '/') . '/'))) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A path with a segment . or .. gives the root.
	 */
	private static function path(mixed $entry): string {
		$path = is_string($entry) ? trim(\Normalizer::normalize($entry) ?: $entry) : '';
		$segments = array_filter(explode('/', $path), static fn (string $part): bool => $part !== '');
		return '/' . (array_intersect($segments, ['.', '..']) === [] ? implode('/', $segments) : '');
	}

	/**
	 * @return list<string>
	 */
	private static function lines(string $text): array {
		return array_values(array_filter(preg_split('/\R/u', $text) ?: ['/'], static fn (string $line): bool => trim($line) !== ''));
	}

	private static function has(Folder $folder, string $path): bool {
		$found = [$folder];
		foreach (array_filter(explode('/', mb_strtolower($path)), static fn (string $part): bool => $part !== '') as $name) {
			$children = array_merge(...array_map(static fn (Folder $parent): array => $parent->getDirectoryListing(), $found));
			$found = array_filter($children, static fn ($node): bool => $node instanceof Folder && mb_strtolower($node->getName()) === $name);
		}
		return $found !== [];
	}
}
