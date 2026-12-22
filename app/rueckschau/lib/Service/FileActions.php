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
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\ITagManager;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

class FileActions {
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
		private ILockingProvider $locks,
	) {
	}

	/**
	 * Check each delete candidate of a feed view. A null value means that
	 * the file may go to the trash now; a key of WHY says why it may not. A
	 * file in an album of any user stays. A file that the trash refuses for
	 * its size stays, because a delete that the trash refuses deletes the
	 * file for good. The keeper must exist, and the etags of both files must
	 * be those of the run.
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
		$favorites = $this->tagManager->load('files', [], false, $userId)?->getFavorites();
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
				!is_array($favorites) => 'favorites_unreadable',
				$albums === null => 'albums_unreadable',
				$node === null => 'not_file',
				in_array($id, $favorites, true) => 'favorite',
				$this->isProtected($home->getRelativePath($node->getPath()), $folders) => 'protected',
				$albums->getForFile($id) !== [] => 'album',
				$limit >= 0 && $node->getSize() >= $limit => 'trash_small',
				$keeper === null => 'keeper_gone',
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
	public function addToAlbum(string $userId, int $albumId, string $name, array $ids): int {
		$mapper = $this->container->get(AlbumMapper::class);
		$have = array_map(static fn ($file): int => $file->getFileId(), $mapper->getForAlbumIdAndUserWithFiles($albumId, $userId, []));
		$added = [];
		try {
			foreach (array_diff($ids, $have) as $id) {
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
	 * @return string[] path prefixes relative to the files root of the user
	 */
	public function protectedFolders(): array {
		$stored = json_decode($this->appConfig->getValueString('rueckschau', 'protected_folders', '[]'), true);
		$folders = is_array($stored) ? array_filter($stored, 'is_string') : [];
		return array_values(array_map(static fn (string $path): string => rtrim(\Normalizer::normalize($path) ?: $path, '/'), $folders));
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
	public function trash(string $userId, array $ids, array $candidates, string $label): array {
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
			if ($trashed !== [] || $refused !== []) {
				$this->journal("trash:$label", $trashed, array_keys($refused));
			}
			if ($deleted !== []) {
				$this->journal("deleted:$label", $deleted, []);
			}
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
		return $this->root->getFirstNodeById($id) === null ? 'deleted' : 'trashed';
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
