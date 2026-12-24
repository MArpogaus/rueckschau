<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCA\Files_Trashbin\Trashbin;
use OCA\Photos\Album\AlbumMapper;
use OCA\Photos\Exception\AlreadyInAlbumException;
use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\DB\Exception;
use OCP\IAppConfig;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\ITagManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class FileActions {
	public const WHY = [
		'trash_off' => 'your trash is off',
		'albums_unreadable' => 'the albums cannot be read',
		'not_file' => 'not your own file',
		'favorite' => 'favorite',
		'protected' => 'in a protected folder',
		'album' => 'in an album',
		'trash_small' => 'larger than the trash takes',
		'keeper_gone' => 'the better photo is gone',
		'keeper_goes' => 'the better photo would go too',
		'changed' => 'changed since last night',
		'not_member' => 'no longer in this view',
		'trash_failed' => 'the trash did not take the file',
	];

	public function __construct(
		private IRootFolder $root,
		private IUserConfig $userConfig,
		private IUserManager $users,
		private IAppManager $apps,
		private ContainerInterface $container,
		private LoggerInterface $logger,
		private IAppConfig $appConfig,
		private ITagManager $tagManager,
		private ILockingProvider $locks,
	) {
	}

	/**
	 * Check each delete candidate of a feed view. A null value means that
	 * the file may go to the trash now; a key of WHY says why it may not. A
	 * favorite of any user stays, and so does a file in an album of any user. A file that the trash refuses for
	 * its size stays, because a delete that the trash refuses deletes the
	 * file for good. The keeper must exist and be no candidate of the same
	 * call, and the etags of both files must be those of the run.
	 *
	 * @param array<int, array{keeper: int, etag: string, keeper_etag: string}> $candidates by file id
	 * @return array<int, ?string> by file id
	 */
	public function deleteVerdicts(string $userId, array $candidates): array {
		if ($candidates === []) {
			return [];
		}
		$user = $this->users->get($userId);
		$trash = $user !== null && $this->apps->isEnabledForUser('files_trashbin', $user);
		$home = $this->root->getUserFolder($userId);
		$folders = $this->protectedFolders();
		$limit = $this->trashLimit($userId);
		try {
			$albums = $this->container->get(AlbumMapper::class);
		} catch (\Throwable) {
			$albums = null;
		}
		$keepers = [];
		$verdicts = [];
		foreach ($candidates as $id => $candidate) {
			$node = $this->file($home, $userId, $id);
			$keeper = $keepers[$candidate['keeper']] ??= $this->file($home, $userId, $candidate['keeper']);
			$verdicts[$id] = match (true) {
				!$trash => 'trash_off',
				$albums === null => 'albums_unreadable',
				$node === null => 'not_file',
				$this->tagManager->getUsersFavoritingObject('files', $id) !== [] => 'favorite',
				$this->isProtected($home->getRelativePath($node->getPath()), $folders) => 'protected',
				$albums->getForFile($id) !== [] => 'album',
				$limit >= 0 && $node->getSize() >= $limit => 'trash_small',
				$keeper === null => 'keeper_gone',
				isset($candidates[$candidate['keeper']]) => 'keeper_goes',
				$node->getEtag() !== $candidate['etag'] || $keeper->getEtag() !== $candidate['keeper_etag'] => 'changed',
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
	 * Add files to an album of the user. Files in the album stay as they are.
	 *
	 * @param int[] $ids
	 * @return int the number of added files
	 */
	public function addToAlbum(string $userId, int $albumId, array $ids): int {
		$mapper = $this->container->get(AlbumMapper::class);
		$added = 0;
		foreach (array_diff($ids, $this->albumFiles($userId, $albumId)) as $id) {
			try {
				$mapper->addFile($albumId, $id, $userId);
				$added++;
			} catch (AlreadyInAlbumException) {
			} catch (Exception $e) {
				if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $e;
				}
			}
		}
		return $added;
	}

	/**
	 * @return int[] the file ids of an album of the user
	 */
	public function albumFiles(string $userId, int $albumId): array {
		$files = $this->container->get(AlbumMapper::class)->getForAlbumIdAndUserWithFiles($albumId, $userId, []);
		return array_map(static fn ($file): int => $file->getFileId(), $files);
	}

	/**
	 * @param int[] $ids
	 * @return int[] the ids of files that the user owns; an album of Photos takes only these
	 */
	public function ownFiles(string $userId, array $ids): array {
		$home = $this->root->getUserFolder($userId);
		return array_values(array_filter($ids, fn (int $id): bool => $this->file($home, $userId, $id) !== null));
	}

	/**
	 * Clean a text for an album name: no control characters, no slash and
	 * single spaces.
	 */
	public static function cleanName(string $text): string {
		return trim(preg_replace('/[\x00-\x1f\x7f\/\s]+/u', ' ', $text) ?? '');
	}

	/**
	 * A value that is no list of plain paths protects all files.
	 *
	 * @return string[] path prefixes relative to the files root of the user
	 */
	public function protectedFolders(): array {
		$stored = json_decode($this->appConfig->getValueString('rueckschau', 'protected_folders', '[]'), true);
		return array_values(array_map(static function (mixed $entry): string {
			$path = is_string($entry) ? trim(\Normalizer::normalize($entry) ?: $entry) : '';
			$segments = array_filter(explode('/', $path), static fn (string $part): bool => $part !== '');
			return '/' . (array_intersect($segments, ['.', '..']) === [] ? implode('/', $segments) : '');
		}, is_array($stored) ? $stored : ['/']));
	}

	/**
	 * @param string $lines one folder per line
	 */
	public function setProtectedFolders(string $lines): void {
		$folders = array_filter(preg_split('/\R/u', $lines) ?: ['/'], static fn (string $line): bool => trim($line) !== '');
		$this->appConfig->setValueString('rueckschau', 'protected_folders', json_encode(array_values($folders), JSON_UNESCAPED_UNICODE));
	}

	/**
	 * @return string[] the protected folders that no user has, for example after a typing error
	 */
	public function unknownFolders(): array {
		$unknown = $this->protectedFolders();
		$this->users->callForSeenUsers(function (IUser $user) use (&$unknown): bool {
			$home = $this->root->getUserFolder($user->getUID());
			$unknown = array_filter($unknown, static fn (string $path): bool => !self::hasFolder($home, $path));
			return $unknown !== [];
		});
		return array_values($unknown);
	}

	private static function hasFolder(Folder $folder, string $path): bool {
		$found = [$folder];
		foreach (array_filter(explode('/', mb_strtolower($path)), static fn (string $part): bool => $part !== '') as $name) {
			$children = array_merge(...array_map(static fn (Folder $parent): array => $parent->getDirectoryListing(), $found));
			$found = array_filter($children, static fn ($node): bool => $node instanceof Folder && mb_strtolower($node->getName()) === $name);
		}
		return $found !== [];
	}

	private function isProtected(?string $path, array $folders): bool {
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
	 * Delete each candidate that passes deleteVerdicts through Nextcloud, so
	 * that the trash app and the listeners of other apps see the delete. The
	 * trash app deletes a file for good when its move fails or another app
	 * keeps the file out of the trash. So the result reads where each file
	 * went: refused when it stays in the files of the user, trashed when
	 * Nextcloud still holds it (in the trash), deleted when it is gone. Only
	 * one call per user runs at a time, so that awaitTrashNames holds.
	 *
	 * @param int[] $ids
	 * @param array<int, array{keeper: int, etag: string, keeper_etag: string}> $candidates by file id
	 * @return array{trashed: int[], deleted: int[], refused: array<int, string>} refused by file id, with a key of WHY
	 * @throws FeedException when another call of the user runs
	 */
	public function trash(string $userId, array $ids, array $candidates): array {
		$lock = 'rueckschau/' . md5($userId);
		try {
			$this->locks->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException) {
			throw new FeedException('trash_runs');
		}
		$trashed = [];
		$deleted = [];
		$refused = [];
		try {
			$verdicts = $this->deleteVerdicts($userId, $candidates);
			$home = $this->root->getUserFolder($userId);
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
			$this->locks->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
		return ['trashed' => $trashed, 'deleted' => $deleted, 'refused' => $refused];
	}

	/**
	 * @return string trashed, deleted or trash_failed
	 */
	private function delete(Folder $home, string $userId, int $id): string {
		try {
			$node = $this->file($home, $userId, $id);
			if ($node !== null) {
				$this->awaitTrashNames($home, $userId, $node);
				$node->delete();
			}
		} catch (\Throwable $e) {
			$this->logger->warning('rueckschau: the delete failed: ' . $e->getMessage());
		}
		if ($this->file($home, $userId, $id) !== null) {
			return 'trash_failed';
		}
		if ($this->root->getFirstNodeById($id) !== null) {
			return 'trashed';
		}
		$this->logger->warning("rueckschau: the trash did not keep the file $id");
		return 'deleted';
	}

	/**
	 * Wait while the trash holds a file of this name from this second. The
	 * trash names a file by its name and the second of the delete. It
	 * deletes a file that already has this name for good. Nextcloud deletes
	 * the video of a Live Photo with the photo, so its name counts too.
	 */
	private function awaitTrashNames(Folder $home, string $userId, File $photo): void {
		$video = $home->getFirstNodeById((int)($photo->getMetadata()['files-live-photo'] ?? 0));
		$names = array_filter([$photo->getName(), $video?->getName()]);
		$taken = fn (string $name): bool => $this->root->nodeExists("/$userId/files_trashbin/files/" . Trashbin::getTrashFilename($name, time()));
		while (array_filter($names, $taken) !== []) {
			usleep(50_000);
		}
	}

	private function file(Folder $home, string $userId, int $id): ?File {
		foreach ($home->getById($id) as $node) {
			if ($node instanceof File && $node->getOwner()?->getUID() === $userId) {
				return $node;
			}
		}
		return null;
	}
}
