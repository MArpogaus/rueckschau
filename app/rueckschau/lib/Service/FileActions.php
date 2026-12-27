<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCA\Files_Trashbin\Trash\ITrashManager;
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
use OCP\Files\Node;
use OCP\ITagManager;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Share\IManager;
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
		'shared' => 'shared',
		'kept' => 'you keep it',
		'trash_small' => 'larger than the trash takes',
		'keeper_gone' => 'the better photo is gone',
		'keeper_goes' => 'the better photo would go too',
		'changed' => 'changed since last night',
		'differs' => 'not the same content',
		'not_member' => 'no longer in this list',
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
		private Folders $folders,
		private IManager $shares,
	) {
	}

	/**
	 * Check each file that shall go to the trash. A null value means that it
	 * may go now; a key of WHY says why it may not. A favorite of any user
	 * stays, and so does a file in an album of any user or with a share that
	 * ends with it. A file that the trash refuses for its size stays, because Nextcloud then deletes it for
	 * good. The keeper must exist and be no candidate of the same
	 * call, and the etags of both files must be those of the run.
	 *
	 * @param array<int, array{keeper: int, etag: string, keeper_etag: string, identical: bool}> $candidates by file id
	 * @param int[] $liked favorites of the user whose mark moves to the keeper
	 * @return array<int, ?string> by file id
	 */
	public function deleteVerdicts(string $userId, array $candidates, array $liked = []): array {
		if ($candidates === []) {
			return [];
		}
		$user = $this->users->get($userId);
		$trash = $user !== null && $this->apps->isEnabledForUser('files_trashbin', $user);
		$home = $this->root->getUserFolder($userId);
		$folders = $this->folders->all();
		$limit = $this->trashLimit($userId);
		try {
			$albums = $this->container->get(AlbumMapper::class);
		} catch (\Throwable) {
			$albums = null;
		}
		$keepers = [];
		$open = [];
		$verdicts = [];
		foreach ($candidates as $id => $candidate) {
			$node = $this->file($home, $userId, $id);
			$keeper = $keepers[$candidate['keeper']] ??= $this->file($home, $userId, $candidate['keeper']);
			$verdicts[$id] = match (true) {
				!$trash => 'trash_off',
				$albums === null => 'albums_unreadable',
				$node === null => 'not_file',
				array_diff($this->tagManager->getUsersFavoritingObject('files', $id), in_array($id, $liked, true) ? [$userId] : []) !== [] => 'favorite',
				Folders::covers($home->getRelativePath($node->getPath()), $folders) => 'protected',
				$albums->getForFile($id) !== [] => 'album',
				$limit >= 0 && $node->getSize() >= $limit => 'trash_small',
				$keeper === null => 'keeper_gone',
				isset($candidates[$candidate['keeper']]) => 'keeper_goes',
				$this->shared($home, $node, $keeper, $open) => 'shared',
				$node->getEtag() !== $candidate['etag'] || $keeper->getEtag() !== $candidate['keeper_etag'] => 'changed',
				$candidate['identical'] && !self::same($node, $keeper) => 'differs',
				default => null,
			};
		}
		return $verdicts;
	}

	/**
	 * Whether a share ends with the file: its own one, or one of its folder
	 * for somebody who cannot open the keeper.
	 *
	 * @param array<int, list<string>> $open who can open a folder, by its id
	 */
	private function shared(Folder $home, File $file, File $keeper, array &$open): bool {
		$open[$home->getId()] = [$home->getOwner()->getUID()];
		$folders = array_map(static fn (File $one): Folder => $one->getParent(), [$file, $keeper]);
		foreach ($folders as $folder) {
			$open[$folder->getId()] ??= $this->readers($folder, true);
		}
		return count($this->readers($file, false)) > 1 || array_diff($open[$folders[0]->getId()], $open[$folders[1]->getId()]) !== [];
	}

	/**
	 * @param bool $parents with the shares of the folders above
	 * @return list<string> the users, the owner too, and the kinds of open links
	 */
	private function readers(Node $node, bool $parents): array {
		$access = $this->shares->getAccessList($node, $parents);
		$users = $access['users'] ?? [];
		unset($access['users']);
		return [...$users, ...array_map(static fn (string $kind): string => "link:$kind", array_keys(array_filter($access)))];
	}

	private static function same(File $a, File $b): bool {
		return $a->getSize() === $b->getSize() && $a->hash('sha256') === $b->hash('sha256');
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
	 * Delete each candidate that passes deleteVerdicts through Nextcloud, so
	 * that the trash app and the listeners of other apps see the delete. The
	 * trash app deletes a file for good when its move fails or another app
	 * keeps the file out of the trash. So the result reads where each file
	 * went: refused when it stays in the files of the user, trashed when
	 * Nextcloud still holds it (in the trash), deleted when it is gone. Only
	 * one call per user runs at a time, so that awaitTrashNames holds.
	 *
	 * @param array<int, array{keeper: int, etag: string, keeper_etag: string, identical: bool}> $candidates by file id
	 * @param int[] $liked favorites of the user that may go
	 * @return array{trashed: int[], deleted: int[], refused: array<int, string>} refused by file id, with a key of WHY
	 * @throws Refusal when another call of the user runs
	 */
	public function trash(string $userId, array $candidates, array $liked = []): array {
		return $this->alone($userId, function () use ($userId, $candidates, $liked): array {
			$trashed = [];
			$deleted = [];
			$refused = [];
			$home = $this->root->getUserFolder($userId);
			foreach ($this->deleteVerdicts($userId, $candidates, $liked) as $id => $why) {
				$why ??= $this->delete($home, $userId, $id);
				match ($why) {
					'trashed' => $trashed[] = $id,
					'deleted' => $deleted[] = $id,
					default => $refused[$id] = $why,
				};
			}
			return ['trashed' => $trashed, 'deleted' => $deleted, 'refused' => $refused];
		});
	}

	/**
	 * Move files from the trash of the user back to their old folder. The
	 * trash app gives a file another name when its old one is taken, and it
	 * brings the video of a Live Photo back with the photo.
	 *
	 * @param int[] $ids
	 * @return int[] the files that are back
	 * @throws Refusal when another call of the user runs
	 */
	public function restore(string $userId, array $ids): array {
		return $this->alone($userId, function () use ($userId, $ids): array {
			$trash = $this->container->get(ITrashManager::class);
			$user = $this->users->get($userId);
			foreach ($user === null ? [] : $trash->listTrashRoot($user) as $item) {
				if (in_array($item->getId(), $ids, true)) {
					try {
						$trash->restoreItem($item);
					} catch (\Throwable $e) {
						$this->logger->warning('rueckschau: the restore failed: ' . $e->getMessage());
					}
				}
			}
			$home = $this->root->getUserFolder($userId);
			return array_values(array_filter($ids, fn (int $id): bool => $this->file($home, $userId, $id) !== null));
		});
	}

	/**
	 * @param \Closure(): array $work
	 * @throws Refusal when another call of the user runs
	 */
	private function alone(string $userId, \Closure $work): array {
		$lock = 'rueckschau/' . md5($userId);
		try {
			$this->locks->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException) {
			throw new Refusal('trash_runs');
		}
		try {
			return $work();
		} finally {
			$this->locks->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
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
