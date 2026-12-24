<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCA\Photos\Album\AlbumMapper;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\ITagManager;
use OCP\IUserManager;
use Psr\Container\ContainerInterface;

class FeedService {
	public const ALBUM_MAX = 64;

	public function __construct(
		private FeedFiles $files,
		private Decisions $decisions,
		private FileActions $actions,
		private IRootFolder $root,
		private ITagManager $tagManager,
		private IUserManager $users,
		private IAppManager $apps,
		private ContainerInterface $container,
	) {
	}

	/**
	 * @return array{results: list<array<string, mixed>>, saved: int, hidden: int}|null
	 *   the live results of the user, newest first; null before the first run
	 */
	public function feed(string $userId): ?array {
		$results = $this->files->results($userId);
		if ($results === null) {
			return null;
		}
		$hidden = $this->decisions->of($userId, Decisions::HIDDEN_RESULT);
		$saved = $this->decisions->of($userId, Decisions::SAVED_RESULT);
		$live = array_values(array_filter(
			$results,
			static fn (array $result): bool => !array_key_exists($result['id'], $hidden) && !array_key_exists($result['id'], $saved),
		));
		usort($live, static fn (array $a, array $b): int => [$b['end'], $b['start'], $a['id']] <=> [$a['end'], $a['start'], $b['id']]);
		return ['results' => $live, 'saved' => count($saved), 'hidden' => count($hidden)];
	}

	/**
	 * @return array<string, mixed>|null the live result with this id
	 */
	public function result(string $userId, string $id): ?array {
		$live = array_filter($this->feed($userId)['results'] ?? [], static fn (array $result): bool => $result['id'] === $id);
		return $live === [] ? null : reset($live);
	}

	/**
	 * @return array<string, mixed>|null the result with this id that the user saved or hid
	 */
	public function decided(string $userId, string $id, string $kind): ?array {
		if (!array_key_exists($id, $this->decisions->of($userId, $kind))) {
			return null;
		}
		$found = array_filter($this->files->results($userId) ?? [], static fn (array $result): bool => $result['id'] === $id);
		return $found === [] ? null : reset($found);
	}

	/**
	 * @param string[] $ids
	 * @return array<string, array<string, array<int, string>>> by result id, then view: the local time of each photo that the user did not hide, by file id in rank order
	 */
	public function views(string $userId, array $ids): array {
		$hidden = $this->decisions->of($userId, Decisions::HIDDEN_PHOTO);
		$trashed = $this->decisions->of($userId, Decisions::TRASHED_PHOTO);
		$time = $this->files->time($userId);
		return array_map(static fn (array $views): array => array_combine(
			array_keys($views),
			array_map(
				static fn (string $view, array $files): array => array_filter(
					$files,
					static fn (int $fileId): bool => !array_key_exists("$view:$fileId", $hidden) && !array_key_exists("$time:$fileId", $trashed),
					ARRAY_FILTER_USE_KEY,
				),
				array_keys($views),
				$views,
			),
		), $this->files->views($userId, $ids));
	}

	/**
	 * @return int[] the favorites of the user
	 */
	public function favorites(string $userId): array {
		$favorites = $this->tagManager->load('files', [], false, $userId)?->getFavorites();
		return is_array($favorites) ? array_map('intval', $favorites) : [];
	}

	/**
	 * @param int[] $ids delete candidates of the result
	 * @return array<int, array{keeper: int, etag: string, keeper_etag: string}> by file id; an id without a valid keeper is missing
	 */
	public function candidates(string $userId, string $id, array $ids): array {
		return array_intersect_key($this->files->candidates($userId, $id), array_flip($ids));
	}

	/**
	 * @param array<int, array{keeper: int, etag: string, keeper_etag: string}> $candidates by file id, from candidates
	 * @return array<int, ?string> by file id: null when the file may go to the trash, else a key of WHY
	 */
	public function deleteVerdicts(string $userId, array $candidates): array {
		return $this->actions->deleteVerdicts($userId, $candidates);
	}

	/**
	 * Act on photos of one view of a live result. Ids outside the view count as refused.
	 * A trash also counts the files that are gone but not in the trash (deleted).
	 *
	 * @param int[] $ids
	 * An album also counts the files that it had already (known).
	 *
	 * @return array{done: int, deleted?: int, known?: int, refused: array<int, string>} refused by file id, with a key of WHY
	 * @throws FeedException
	 */
	public function act(string $userId, string $id, string $view, string $action, array $ids, string $album = ''): array {
		if ($this->result($userId, $id) === null) {
			throw new FeedException('gone');
		}
		$ids = array_values(array_unique($ids));
		$members = array_values(array_intersect($ids, array_keys($this->views($userId, [$id])[$id][$view] ?? [])));
		$refused = array_fill_keys(array_diff($ids, $members), 'not_member');
		if ($action === 'trash') {
			if ($view !== 'delete') {
				throw new FeedException('trash_view');
			}
			$time = $this->files->time($userId);
			$done = $this->actions->trash($userId, $members, $this->candidates($userId, $id, $members));
			$this->addTrashed($userId, $time, [...$done['trashed'], ...$done['deleted']]);
			return ['done' => count($done['trashed']), 'deleted' => count($done['deleted']), 'refused' => $refused + $done['refused']];
		}
		if ($action === 'hide') {
			$this->decisions->add($userId, Decisions::HIDDEN_PHOTO, array_map(static fn (int $fileId): string => "$view:$fileId", $members));
			return ['done' => count($members), 'refused' => $refused];
		}
		if ($action === 'favorite') {
			$readable = $this->readable($userId, $members);
			$refused += array_fill_keys(array_diff($members, $readable), 'not_file');
			$tags = $this->tagManager->load('files', [], false, $userId);
			if ($tags === null) {
				throw new FeedException('favorites');
			}
			$known = $this->favorites($userId);
			foreach ($readable as $fileId) {
				$tags->addToFavorites($fileId);
			}
			$this->decisions->add($userId, Decisions::FEED_FAVORITE, array_map('strval', array_diff($readable, $known)));
			return ['done' => count($readable), 'refused' => $refused];
		}
		if ($action === 'album') {
			$name = self::albumName($album);
			$own = $this->actions->ownFiles($userId, $members);
			$refused += array_fill_keys(array_diff($members, $own), 'not_file');
			if ($own === []) {
				throw new FeedException('no_photo');
			}
			$mapper = $this->albums($userId);
			$known = $mapper->getByName($name, $userId);
			$albumId = $known === null ? $mapper->create($userId, $name)->getId() : $known->getId();
			$added = $this->actions->addToAlbum($userId, $albumId, $own);
			return ['done' => $added, 'known' => count($own) - $added, 'refused' => $refused];
		}
		throw new FeedException('action');
	}

	/**
	 * Keep files out of the views until a run writes newer feed files. Then
	 * the export knows whether a file came back from the trash.
	 *
	 * @param int $time the time of the feed files
	 * @param int[] $ids
	 */
	private function addTrashed(string $userId, int $time, array $ids): void {
		$old = array_filter(
			array_keys($this->decisions->of($userId, Decisions::TRASHED_PHOTO)),
			static fn (string $object): bool => !str_starts_with($object, "$time:"),
		);
		$this->decisions->remove($userId, Decisions::TRASHED_PHOTO, $old);
		$this->decisions->add($userId, Decisions::TRASHED_PHOTO, array_map(static fn (int $id): string => "$time:$id", $ids));
	}

	/**
	 * @throws FeedException when a later run still adds photos to the result
	 */
	public function hide(string $userId, string $id): bool {
		$result = $this->result($userId, $id);
		if ($result === null) {
			return false;
		}
		self::closed($result);
		return $this->decisions->add($userId, Decisions::HIDDEN_RESULT, [$id]) === 1;
	}

	/**
	 * Take back the hide or the save of a result. A saved album stays.
	 *
	 * @return string saved or hidden for the decision that went, empty when there was none
	 */
	public function undo(string $userId, string $id): string {
		if ($this->decisions->remove($userId, Decisions::SAVED_RESULT, [$id]) > 0) {
			return 'saved';
		}
		return $this->decisions->remove($userId, Decisions::HIDDEN_RESULT, [$id]) > 0 ? 'hidden' : '';
	}

	/**
	 * Save the picks of a live result as a new album. The run never changes it.
	 *
	 * @return array{album: string, added: int}|null null when the result is not live
	 * @throws FeedException
	 */
	public function save(string $userId, string $id): ?array {
		$result = $this->result($userId, $id);
		if ($result === null) {
			return null;
		}
		self::closed($result);
		$picks = $this->actions->ownFiles($userId, array_keys($this->views($userId, [$id])[$id]['picks']));
		if ($picks === []) {
			throw new FeedException('no_photo');
		}
		$mapper = $this->albums($userId);
		$base = self::albumName(self::albumTitle($result));
		$name = $base;
		for ($n = 2; $mapper->getByName($name, $userId) !== null; $n++) {
			$name = mb_substr($base, 0, self::ALBUM_MAX - 6) . " ($n)";
		}
		$albumId = $mapper->create($userId, $name)->getId();
		$this->decisions->add($userId, Decisions::SAVED_RESULT, [$id], $albumId);
		return ['album' => $name, 'added' => $this->actions->addToAlbum($userId, $albumId, $picks)];
	}

	/**
	 * @param array<string, mixed> $result
	 */
	private static function albumTitle(array $result): string {
		$title = FeedFiles::title($result);
		return match ($result['by']) {
			'year' => "Year $title",
			'trip' => $title . ', ' . FeedFiles::dates($result),
			default => $title,
		};
	}

	/**
	 * @return string|null the name of the album of a saved result, while the album exists
	 */
	public function savedAlbum(string $userId, string $id): ?string {
		$albumId = $this->decisions->of($userId, Decisions::SAVED_RESULT)[$id] ?? null;
		if ($albumId === null) {
			return null;
		}
		$album = $this->albums($userId)->get($albumId);
		return $album !== null && $album->getUserId() === $userId ? $album->getTitle() : null;
	}

	/**
	 * @return string|null the name when the user has an album of this name
	 */
	public function albumOf(string $userId, string $name): ?string {
		$name = self::cleanAlbum($name);
		return $name !== '' && $this->albums($userId)->getByName($name, $userId) !== null ? $name : null;
	}

	/**
	 * An open result takes no save and no hide: its period has not ended, or the index lacks photos of its year.
	 *
	 * @param array<string, mixed> $result
	 * @throws FeedException
	 */
	private static function closed(array $result): void {
		if ($result['open']) {
			throw new FeedException('open');
		}
	}

	/**
	 * @throws FeedException when the name is empty
	 */
	public static function albumName(string $text): string {
		$name = self::cleanAlbum($text);
		if ($name === '') {
			throw new FeedException('album_name');
		}
		return $name;
	}

	/**
	 * @return bool whether the user has the Memories app, which shows albums
	 */
	public function memories(string $userId): bool {
		$user = $this->users->get($userId);
		return $user !== null && $this->apps->isEnabledForUser('memories', $user);
	}

	private static function cleanAlbum(string $text): string {
		return trim(mb_substr(FileActions::cleanName($text), 0, self::ALBUM_MAX));
	}

	private function albums(string $userId): AlbumMapper {
		$user = $this->users->get($userId);
		if ($user === null || !$this->apps->isEnabledForUser('photos', $user)) {
			throw new FeedException('photos_off');
		}
		return $this->container->get(AlbumMapper::class);
	}

	/**
	 * What the Viewer app needs to show files, by file id. A file that the
	 * user cannot read is missing.
	 *
	 * @param int[] $ids
	 * @return array<int, array{path: string, mime: string, etag: string}>
	 */
	public function details(string $userId, array $ids): array {
		$home = $this->root->getUserFolder($userId);
		$details = [];
		foreach (array_unique($ids) as $id) {
			$node = $home->getFirstNodeById($id);
			$path = $node instanceof File ? $home->getRelativePath($node->getPath()) : null;
			if ($path !== null) {
				$details[$id] = ['path' => $path, 'mime' => $node->getMimeType(), 'etag' => $node->getEtag()];
			}
		}
		return $details;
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
