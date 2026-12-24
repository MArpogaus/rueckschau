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
	 * The results of the user by year, newest first. The keys album and
	 * album_name hold the album that the user saved the result to, null without one.
	 *
	 * @param bool $hidden only the results that the user hid, else only the others
	 * @return list<array<string, mixed>>|null null before the first run
	 */
	public function feed(string $userId, bool $hidden = false): ?array {
		$results = $this->files->results($userId);
		if ($results === null) {
			return null;
		}
		$gone = self::matches($results, $this->decisions->of($userId, Decisions::HIDDEN_RESULT));
		$albums = $this->decisions->of($userId, Decisions::SAVED_RESULT);
		$saved = self::matches($results, $albums);
		$names = $this->albumNames($userId);
		$found = [];
		foreach ($results as $result) {
			if (isset($gone[$result['id']]) === $hidden) {
				$album = $albums[$saved[$result['id']] ?? ''] ?? 0;
				$name = $names[$album] ?? null;
				$found[] = $result + ['album' => $name === null ? null : $album, 'album_name' => $name];
			}
		}
		$order = static fn (array $result): array => [$result['year'], -(int)array_search($result['by'], ScopeRules::BYS, true), $result['end'], $result['start']];
		usort($found, static fn (array $a, array $b): int => $order($b) <=> $order($a) ?: $a['id'] <=> $b['id']);
		return $found;
	}

	/**
	 * Find the decision of each result. The id of a trip holds its first
	 * date, and an earlier photo moves it. So a trip also takes a decision of
	 * its scope whose date lies in the trip and whose own trip is gone.
	 *
	 * @param list<array<string, mixed>> $results
	 * @param array<string, ?int> $decisions by the id of the result at that time
	 * @return array<string, string> the key in $decisions by result id
	 */
	private static function matches(array $results, array $decisions): array {
		$ids = array_column($results, 'id', 'id');
		$found = array_intersect_key($ids, $decisions);
		foreach (array_keys(array_diff_key($decisions, $ids)) as $old) {
			[$scope, $key] = explode(':', $old, 2);
			$day = substr($key, 0, 10);
			foreach ($results as $result) {
				if ($result['by'] === 'trip' && $result['scope'] === $scope && preg_match('/^\d{4}-\d\d-\d\d$/D', $day) === 1 && $result['start'] <= $day && $day <= $result['end']) {
					$found[$result['id']] ??= $old;
				}
			}
		}
		return $found;
	}

	/**
	 * @return array<string, mixed>|null the result with this id, among the hidden ones or the others
	 */
	public function result(string $userId, string $id, bool $hidden = false): ?array {
		$found = array_filter($this->feed($userId, $hidden) ?? [], static fn (array $result): bool => $result['id'] === $id);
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
	 * Show a hidden result again.
	 */
	public function show(string $userId, string $id): bool {
		return $this->forget($userId, Decisions::HIDDEN_RESULT, $id) !== null;
	}

	/**
	 * Cut the link of a result to its album. The album stays.
	 */
	public function unlink(string $userId, string $id): bool {
		$albumId = $this->forget($userId, Decisions::SAVED_RESULT, $id);
		$offered = array_keys($this->decisions->of($userId, Decisions::OFFERED_PICK));
		$this->decisions->remove($userId, Decisions::OFFERED_PICK, array_filter(
			$offered,
			static fn (string $object): bool => str_starts_with($object, "$albumId:"),
		));
		return $albumId !== null;
	}

	/**
	 * @return int|null the album of the deleted decision, 0 without an album; null when there was no decision
	 */
	private function forget(string $userId, string $kind, string $id): ?int {
		$decisions = $this->decisions->of($userId, $kind);
		$old = self::matches($this->files->results($userId) ?? [], $decisions)[$id] ?? $id;
		return $this->decisions->remove($userId, $kind, [$old]) > 0 ? $decisions[$old] ?? 0 : null;
	}

	/**
	 * Save the picks of a result without an album as a new album. The run
	 * never changes it. The result keeps the id of the album, so a new name
	 * of the album keeps the link.
	 *
	 * @return bool false when the result is not live or has an album
	 * @throws FeedException
	 */
	public function save(string $userId, string $id): bool {
		$result = $this->result($userId, $id);
		if ($result === null || $result['album'] !== null) {
			return false;
		}
		self::closed($result);
		$picks = $this->picks($userId, $id);
		$own = $this->actions->ownFiles($userId, $picks);
		if ($own === []) {
			throw new FeedException('no_photo');
		}
		$mapper = $this->albums($userId);
		$base = self::albumName(self::albumTitle($result));
		$name = $base;
		for ($n = 2; $mapper->getByName($name, $userId) !== null; $n++) {
			$name = mb_substr($base, 0, self::ALBUM_MAX - 6) . " ($n)";
		}
		$albumId = $mapper->create($userId, $name)->getId();
		$this->actions->addToAlbum($userId, $albumId, $own);
		$this->unlink($userId, $id);
		$this->decisions->add($userId, Decisions::SAVED_RESULT, [$id], $albumId);
		$this->offer($userId, $albumId, $picks);
		return true;
	}

	/**
	 * Add the new picks of a saved result to its album. No photo leaves it.
	 *
	 * @return array{album: string, added: int}|null null when the result is not live or has no album
	 * @throws FeedException
	 */
	public function extend(string $userId, string $id): ?array {
		$result = $this->result($userId, $id);
		if ($result === null || $result['album'] === null) {
			return null;
		}
		self::closed($result);
		$picks = $this->picks($userId, $id);
		$added = $this->actions->addToAlbum($userId, $result['album'], $this->newPicks($userId, $result['album'], $picks));
		$this->offer($userId, $result['album'], $picks);
		return ['album' => $result['album_name'], 'added' => $added];
	}

	/**
	 * The picks that the user owns, that are not in the album and that no
	 * click offered to it. So a photo that the user took out is not new.
	 *
	 * @param int[] $picks
	 * @return int[]
	 */
	public function newPicks(string $userId, int $albumId, array $picks): array {
		$offered = $this->decisions->of($userId, Decisions::OFFERED_PICK);
		$new = array_filter($picks, static fn (int $fileId): bool => !array_key_exists("$albumId:$fileId", $offered));
		return $this->actions->ownFiles($userId, array_diff($new, $this->actions->albumFiles($userId, $albumId)));
	}

	/**
	 * @param int[] $picks
	 */
	private function offer(string $userId, int $albumId, array $picks): void {
		$this->decisions->add($userId, Decisions::OFFERED_PICK, array_map(static fn (int $fileId): string => "$albumId:$fileId", $picks));
	}

	/**
	 * @return int[]
	 */
	private function picks(string $userId, string $id): array {
		return array_keys($this->views($userId, [$id])[$id]['picks']);
	}

	/**
	 * @param array<string, mixed> $result
	 */
	private static function albumTitle(array $result): string {
		$title = FeedFiles::title($result);
		if ($result['by'] !== 'trip') {
			return $title;
		}
		$dates = ', ' . FeedFiles::dates($result);
		return mb_substr($title, 0, self::ALBUM_MAX - mb_strlen($dates)) . $dates;
	}

	/**
	 * @return array<int, string> the names of the albums of the user by id; empty without the Photos app
	 */
	public function albumNames(string $userId): array {
		try {
			$names = [];
			foreach ($this->albums($userId)->getForUser($userId) as $album) {
				$names[$album->getId()] = $album->getTitle();
			}
			return $names;
		} catch (FeedException) {
			return [];
		}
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
