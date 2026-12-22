<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCA\Photos\Album\AlbumMapper;
use OCA\Photos\Exception\AlreadyInAlbumException;
use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\DB\Exception;
use OCP\IAppConfig;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\ITagManager;
use OCP\IUserManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

class ApplyService {
	public const JOURNAL = 'journal.tsv';
	public const WHY = [
		'trash_off' => 'the trash is not enabled for the user',
		'favorites_unreadable' => 'the favorites cannot be read',
		'albums_unreadable' => 'the albums cannot be read',
		'not_file' => 'not a file that the user owns',
		'favorite' => 'favorite',
		'protected' => 'protected folder',
		'album' => 'in an album',
		'trash_small' => 'larger than the trash takes',
		'keeper_gone' => 'the keeper is gone',
		'changed' => 'changed since the run',
		'not_member' => 'not in the view',
		'trash_failed' => 'the trash did not take the file',
	];

	public function __construct(
		private IRootFolder $root,
		private IAppDataFactory $appData,
		private IUserConfig $userConfig,
		private IUserManager $users,
		private IAppManager $apps,
		private ContainerInterface $container,
		private LoggerInterface $logger,
		private IAppConfig $appConfig,
		private ITagManager $tagManager,
	) {
	}

	/**
	 * Check each file that may go to the trash while its keeper stays: the
	 * checks of deleteVerdicts, then the keeper must exist and must not be
	 * newer than $since.
	 *
	 * @param array<int, int> $keepers keeper file id by file id
	 * @return array<int, ?string> by file id: null when the file may go to the trash, else a key of WHY
	 */
	public function keeperVerdicts(string $userId, array $keepers, int $since): array {
		$base = $this->deleteVerdicts($userId, array_keys($keepers), $since);
		$home = $this->root->getUserFolder($userId);
		$nodes = [];
		$verdicts = [];
		foreach ($keepers as $id => $keeper) {
			if (!array_key_exists($keeper, $nodes)) {
				$nodes[$keeper] = $this->file($home, $userId, $keeper);
			}
			$verdicts[$id] = self::keeperCheck($base[$id], $nodes[$keeper], $since);
		}
		return $verdicts;
	}

	/**
	 * The verdict of deleteVerdicts, then the keeper must exist and must
	 * not be newer than $since.
	 */
	private static function keeperCheck(?string $why, ?File $keeper, int $since): ?string {
		return match (true) {
			$why !== null && $why !== 'changed' => $why,
			$keeper === null => 'keeper_gone',
			$why === 'changed' || $keeper->getMTime() > $since => 'changed',
			default => null,
		};
	}

	/**
	 * Check each delete candidate of a feed view. A null value means that
	 * the file may go to the trash now; a key of WHY says why it may not. A file that is newer than $since (the
	 * time of the engine file) changed after the run. A file in an album of
	 * any user stays. A file that the trash refuses for its size stays,
	 * because a delete that the trash refuses deletes the file for good.
	 *
	 * @param int[] $ids
	 * @return array<int, ?string> by file id
	 */
	public function deleteVerdicts(string $userId, array $ids, int $since): array {
		$user = $this->users->get($userId);
		$trash = $user !== null && $this->apps->isEnabledForUser('files_trashbin', $user);
		$home = $this->root->getUserFolder($userId);
		$favorites = $this->tagManager->load('files', [], false, $userId)?->getFavorites();
		$folders = $this->protectedFolders();
		$limit = $this->trashLimit($userId);
		try {
			$albums = $this->container->get(AlbumMapper::class);
		} catch (\Throwable) {
			$albums = null;
		}
		$verdicts = [];
		foreach ($ids as $id) {
			$node = $this->file($home, $userId, $id);
			$verdicts[$id] = match (true) {
				!$trash => 'trash_off',
				!is_array($favorites) => 'favorites_unreadable',
				$albums === null => 'albums_unreadable',
				$node === null => 'not_file',
				in_array($id, $favorites, true) => 'favorite',
				$this->isProtected($home->getRelativePath($node->getPath()), $folders) => 'protected',
				$albums->getForFile($id) !== [] => 'album',
				$limit >= 0 && $node->getSize() >= $limit => 'trash_small',
				$node->getMTime() > $since => 'changed',
				default => null,
			};
		}
		return $verdicts;
	}

	/**
	 * The size from which the trash refuses a file of the user, as the trash
	 * app reads it: the user value, else the app value; -1 means no limit.
	 */
	private function trashLimit(string $userId): float {
		$user = $this->userConfig->getValueString($userId, 'files_trashbin', 'trashbin_size', '-1');
		if (is_numeric($user) && (float)$user > -1) {
			return (float)$user;
		}
		$app = $this->appConfig->getValueString('files_trashbin', 'trashbin_size', '-1');
		return is_numeric($app) ? (float)$app : -1.0;
	}

	/**
	 * Delete candidates of a feed view through Nextcloud, which moves them to
	 * the trash of the user. A candidate goes only while its keeper exists.
	 * The result says where each file went (see trash).
	 *
	 * @param int[] $ids
	 * @param array<int, int> $keepers keeper file id by file id
	 * @return array{trashed: int[], deleted: int[], refused: array<int, string>} refused by file id, with a key of WHY
	 */
	public function trashFiles(string $userId, array $ids, array $keepers, int $since, string $label): array {
		return $this->trash($userId, $ids, $this->keeperVerdicts($userId, $keepers, $since), $label);
	}

	/**
	 * Add files to an album of the user. Files in the album stay as they are.
	 *
	 * @param int[] $ids
	 * @return int the number of added files
	 */
	public function addToAlbum(string $userId, int $albumId, string $name, array $ids): int {
		$mapper = $this->container->get(AlbumMapper::class);
		$have = array_map(static fn ($file): int => $file->getFileId(), $mapper->getForAlbumIdAndUserWithFiles($albumId, $userId, []));
		$added = [];
		try {
			$this->addFiles($mapper, $albumId, $userId, array_diff($ids, $have), $added);
		} finally {
			if ($added !== []) {
				$this->journal("album:feed:$userId:$name", $added, []);
			}
		}
		return count($added);
	}

	/**
	 * @param int[] $ids
	 * @return int[] the ids of files that the user owns; an album of Photos takes only these
	 */
	public function ownFiles(string $userId, array $ids): array {
		$home = $this->root->getUserFolder($userId);
		return array_values(array_filter($ids, fn (int $id): bool => $this->owns($home, $userId, $id)));
	}

	/**
	 * Clean a text for an album name: no control characters, no slash and
	 * single spaces.
	 */
	public static function cleanName(string $text): string {
		return trim(preg_replace('/[\x00-\x1f\x7f\/\s]+/u', ' ', $text) ?? '');
	}

	/**
	 * @return string[] path prefixes relative to the files root of the user
	 */
	public function protectedFolders(): array {
		$stored = json_decode($this->appConfig->getValueString('rueckschau', 'protected_folders', '[]'), true);
		return is_array($stored) ? array_values(array_filter($stored, 'is_string')) : [];
	}

	/**
	 * @param string $lines one folder per line
	 * @throws RuntimeException when a line has a . or .. segment
	 */
	public function setProtectedFolders(string $lines): void {
		$folders = [];
		foreach (preg_split('/\R/u', $lines) ?: [] as $line) {
			$segments = array_values(array_filter(explode('/', trim($line)), static fn (string $part): bool => $part !== ''));
			if (array_intersect($segments, ['.', '..']) !== []) {
				throw new RuntimeException("a folder must not have a . or .. segment: $line");
			}
			if ($segments !== []) {
				$folders[] = '/' . implode('/', $segments);
			}
		}
		$this->appConfig->setValueString('rueckschau', 'protected_folders', json_encode(array_values(array_unique($folders)), JSON_UNESCAPED_UNICODE));
	}

	private function isProtected(?string $path, array $folders): bool {
		if ($path === null) {
			return true;
		}
		$path = mb_strtolower($path);
		foreach ($folders as $folder) {
			$folder = mb_strtolower($folder);
			if ($path === $folder || str_starts_with($path, $folder . '/')) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Delete each passed file through Nextcloud, so that the trash app and
	 * the listeners of other apps see the delete. The trash app deletes a
	 * file for good when its move fails or another app keeps the file out
	 * of the trash. So the result reads where each file went: refused when
	 * it stays in the files of the user, trashed when Nextcloud still holds
	 * it (in the trash), deleted when it is gone.
	 *
	 * @param int[] $ids
	 * @param array<int, ?string> $verdicts by file id
	 * @return array{trashed: int[], deleted: int[], refused: array<int, string>}
	 */
	private function trash(string $userId, array $ids, array $verdicts, string $label): array {
		$home = $this->root->getUserFolder($userId);
		$trashed = [];
		$deleted = [];
		$refused = [];
		try {
			foreach ($ids as $id) {
				$why = array_key_exists($id, $verdicts) ? $verdicts[$id] : 'not_member';
				$why ??= $this->delete($home, $userId, $id);
				match ($why) {
					'trashed' => $trashed[] = $id,
					'deleted' => $deleted[] = $id,
					default => $refused[$id] = $why,
				};
			}
		} finally {
			if ($trashed !== [] || $refused !== []) {
				$this->journal("trash:$label", $trashed, array_keys($refused));
			}
			if ($deleted !== []) {
				$this->journal("deleted:$label", $deleted, []);
			}
		}
		return ['trashed' => $trashed, 'deleted' => $deleted, 'refused' => $refused];
	}

	/**
	 * @param int[] $ids
	 * @param int[] $added the ids that the album took, filled as the adds go
	 */
	private function addFiles(AlbumMapper $mapper, int $albumId, string $userId, array $ids, array &$added): void {
		foreach ($ids as $id) {
			try {
				$mapper->addFile($albumId, $id, $userId);
				$added[] = $id;
			} catch (AlreadyInAlbumException) {
			} catch (Exception $e) {
				if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $e;
				}
			}
		}
	}

	/**
	 * @return string trashed, deleted or trash_failed
	 */
	private function delete(Folder $home, string $userId, int $id): string {
		try {
			$this->file($home, $userId, $id)?->delete();
		} catch (\Throwable $e) {
			$this->logger->warning('rueckschau: the delete failed: ' . $e->getMessage());
		}
		if ($this->file($home, $userId, $id) !== null) {
			return 'trash_failed';
		}
		return $this->root->getFirstNodeById($id) === null ? 'deleted' : 'trashed';
	}

	private function file(Folder $home, string $userId, int $id): ?File {
		foreach ($home->getById($id) as $node) {
			if ($node instanceof File && $node->getOwner()?->getUID() === $userId) {
				return $node;
			}
		}
		return null;
	}

	private function owns(Folder $home, string $userId, int $id): bool {
		return $this->file($home, $userId, $id) !== null;
	}

	private function journal(string $tag, array $added, array $removed): void {
		$line = implode("\t", [gmdate('c'), $tag, implode(',', $added), implode(',', $removed)]) . "\n";
		try {
			$folder = $this->appData->get('rueckschau')->getFolder('/');
			try {
				$file = $folder->getFile(self::JOURNAL);
				$file->putContent($file->getContent() . $line);
			} catch (NotFoundException) {
				$folder->newFile(self::JOURNAL, $line);
			}
		} catch (\Throwable $e) {
			$this->logger->error('rueckschau: the journal line was not written (' . trim($line) . '): ' . $e->getMessage());
		}
	}
}
