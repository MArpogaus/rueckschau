<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCA\Photos\Album\AlbumMapper;
use OCA\Photos\Exception\AlreadyInAlbumException;
use OCP\App\IAppManager;
use OCP\DB\Exception;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\ITagManager;
use OCP\IUserManager;
use Psr\Container\ContainerInterface;
use RuntimeException;

class FeedService {
	public const ALBUM_MAX = 64;

	public function __construct(
		private FeedFiles $files,
		private Decisions $decisions,
		private ApplyService $apply,
		private IRootFolder $root,
		private ITagManager $tagManager,
		private IUserManager $users,
		private IAppManager $apps,
		private ContainerInterface $container,
	) {
	}

	/**
	 * @return array{taste: bool, results: list<array<string, mixed>>, saved: int, hidden: int}|null
	 *   the live results of the user, newest first; null before the first run
	 */
	public function feed(string $userId): ?array {
		$file = $this->files->results($userId);
		if ($file === null) {
			return null;
		}
		$hidden = $this->decisions->of($userId, Decisions::HIDDEN_RESULT);
		$saved = $this->decisions->of($userId, Decisions::SAVED_RESULT);
		$live = array_values(array_filter(
			$file['results'],
			static fn (array $result): bool => !array_key_exists($result['id'], $hidden) && !array_key_exists($result['id'], $saved),
		));
		usort($live, static fn (array $a, array $b): int => [$b['end'], $b['start'], $a['id']] <=> [$a['end'], $a['start'], $b['id']]);
		return ['taste' => $file['taste'], 'results' => $live, 'saved' => count($saved), 'hidden' => count($hidden)];
	}

	/**
	 * @return array<string, mixed>|null the live result with this id
	 */
	public function result(string $userId, string $id): ?array {
		$live = array_filter($this->feed($userId)['results'] ?? [], static fn (array $result): bool => $result['id'] === $id);
		return $live === [] ? null : reset($live);
	}

	/**
	 * @return list<int> the file ids of one view of a live result that the user did not hide, best first
	 */
	public function photos(string $userId, string $id, string $view): array {
		if ($this->result($userId, $id) === null) {
			return [];
		}
		$hidden = $this->decisions->of($userId, Decisions::HIDDEN_PHOTO);
		$ids = array_column($this->files->photos($userId, $id, $view) ?? [], 'fileid');
		return array_values(array_filter($ids, static fn (int $fileId): bool => !array_key_exists("$view:$fileId", $hidden)));
	}

	/**
	 * @return int[] the favorites of the user
	 */
	public function favorites(string $userId): array {
		$favorites = $this->tagManager->load('files', [], false, $userId)?->getFavorites();
		return is_array($favorites) ? array_map('intval', $favorites) : [];
	}

	/**
	 * @param int[] $ids
	 * @return array<int, ?string> by file id: null when the file may go to the trash, else a key of WHY
	 */
	public function deleteVerdicts(string $userId, array $ids): array {
		return $this->apply->deleteVerdicts($userId, $ids, $this->files->time($userId));
	}

	/**
	 * Act on photos of one view of a live result. Ids outside the view count as refused.
	 *
	 * @param int[] $ids
	 * @return array{done: int, refused: array<int, string>} refused by file id, with a key of WHY
	 */
	public function act(string $userId, string $id, string $view, string $action, array $ids, string $album = ''): array {
		$allowed = $this->photos($userId, $id, $view);
		$ids = array_values(array_unique($ids));
		$members = array_values(array_intersect($ids, $allowed));
		$refused = array_fill_keys(array_diff($ids, $members), 'not_member');
		if ($action === 'trash') {
			if ($view !== 'delete') {
				throw new RuntimeException('only the delete view moves photos to the trash');
			}
			$done = $this->apply->trashFiles($userId, $members, $allowed, $this->files->time($userId), "feed:$id");
			$gone = array_merge(...array_map(
				static fn (string $v): array => array_map(static fn (int $fileId): string => "$v:$fileId", $done['trashed']),
				FeedFiles::VIEWS,
			));
			$this->decisions->add($userId, Decisions::HIDDEN_PHOTO, $gone);
			return ['done' => count($done['trashed']), 'refused' => $refused + $done['refused']];
		}
		if ($action === 'hide') {
			$this->decisions->add($userId, Decisions::HIDDEN_PHOTO, array_map(static fn (int $fileId): string => "$view:$fileId", $members));
			return ['done' => count($members), 'refused' => $refused];
		}
		$readable = $this->readable($userId, $members);
		$refused += array_fill_keys(array_diff($members, $readable), 'not_file');
		if ($action === 'favorite') {
			$tags = $this->tagManager->load('files', [], false, $userId);
			if ($tags === null) {
				throw new RuntimeException('the favorites cannot be read');
			}
			foreach ($readable as $fileId) {
				$tags->addToFavorites($fileId);
			}
			return ['done' => count($readable), 'refused' => $refused];
		}
		if ($action === 'album') {
			$mapper = $this->albums($userId);
			$name = self::albumName($album);
			$known = $mapper->getByName($name, $userId);
			$albumId = $known === null ? $mapper->create($userId, $name)->getId() : $known->getId();
			return ['done' => $this->addFiles($mapper, $albumId, $userId, $readable), 'refused' => $refused];
		}
		throw new RuntimeException('action must be favorite, album, hide or trash');
	}

	public function hide(string $userId, string $id): bool {
		return $this->result($userId, $id) !== null && $this->decisions->add($userId, Decisions::HIDDEN_RESULT, [$id]) === 1;
	}

	/**
	 * Save the picks of a live result as a new album. The run never changes it.
	 *
	 * @return array{album: string, added: int}|null null when the result is not live
	 */
	public function save(string $userId, string $id): ?array {
		$result = $this->result($userId, $id);
		if ($result === null) {
			return null;
		}
		$mapper = $this->albums($userId);
		$base = self::albumName(FeedFiles::title($result));
		$name = $base;
		for ($n = 2; $mapper->getByName($name, $userId) !== null; $n++) {
			$name = mb_substr($base, 0, self::ALBUM_MAX - 6) . " ($n)";
		}
		$picks = $this->readable($userId, $this->photos($userId, $id, 'picks'));
		$albumId = $mapper->create($userId, $name)->getId();
		$this->decisions->add($userId, Decisions::SAVED_RESULT, [$id], $albumId);
		return ['album' => $name, 'added' => $this->addFiles($mapper, $albumId, $userId, $picks)];
	}

	public static function albumName(string $text): string {
		$name = trim(mb_substr(trim(preg_replace('/[\x00-\x1f\x7f\/]+/u', ' ', $text) ?? ''), 0, self::ALBUM_MAX));
		if ($name === '') {
			throw new RuntimeException('the album needs a name');
		}
		return $name;
	}

	private function albums(string $userId): AlbumMapper {
		$user = $this->users->get($userId);
		if ($user === null || !$this->apps->isEnabledForUser('photos', $user)) {
			throw new RuntimeException('the Photos app must be enabled for the user');
		}
		return $this->container->get(AlbumMapper::class);
	}

	/**
	 * @param int[] $ids
	 */
	private function addFiles(AlbumMapper $mapper, int $albumId, string $userId, array $ids): int {
		$have = array_map(static fn ($file): int => $file->getFileId(), $mapper->getForAlbumIdAndUserWithFiles($albumId, $userId, []));
		$added = 0;
		foreach (array_diff($ids, $have) as $fileId) {
			try {
				$mapper->addFile($albumId, $fileId, $userId);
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
	 * @param int[] $ids
	 * @return int[] the ids of files that the user can read
	 */
	private function readable(string $userId, array $ids): array {
		$home = $this->root->getUserFolder($userId);
		return array_values(array_filter($ids, static fn (int $fileId): bool => $home->getFirstNodeById($fileId) instanceof File));
	}
}
