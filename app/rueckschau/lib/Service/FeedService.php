<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\ITagManager;

class FeedService {
	public function __construct(
		private FeedFiles $files,
		private Decisions $decisions,
		private FileActions $actions,
		private Albums $albums,
		private IRootFolder $root,
		private ITagManager $tagManager,
	) {
	}

	/**
	 * The results of the user by year, newest first, then the people with the
	 * most photos first. The keys album and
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
		$names = $this->albums->names($userId);
		$found = [];
		foreach ($results as $result) {
			if (isset($gone[$result['id']]) === $hidden) {
				$album = $albums[$saved[$result['id']] ?? ''] ?? 0;
				$name = $names[$album] ?? null;
				$found[] = $result + ['album' => $name === null ? null : $album, 'album_name' => $name];
			}
		}
		$order = static fn (array $result): array => $result['by'] === 'people' ? [0, $result['photos'], '', ''] : [$result['year'], -(int)array_search($result['by'], ScopeRules::BYS, true), $result['end'], $result['start']];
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
	 * @param string[] $views
	 * @return array<string, array<string, array<int, array{taken: string, keeper: int, etag: string, keeper_etag: string}>>> by result id, then view: the rows that the user did not hide, by file id in rank order
	 */
	public function views(string $userId, array $ids, array $views = FeedFiles::VIEWS): array {
		$hidden = $this->decisions->of($userId, Decisions::HIDDEN_PHOTO);
		$trashed = $this->decisions->of($userId, Decisions::TRASHED_PHOTO);
		$time = $this->files->time($userId);
		return array_map(static fn (array $byView): array => array_combine(
			array_keys($byView),
			array_map(
				static fn (string $view, array $files): array => array_filter(
					$files,
					static fn (int $fileId): bool => !array_key_exists("$view:$fileId", $hidden) && !array_key_exists("$time:$fileId", $trashed),
					ARRAY_FILTER_USE_KEY,
				),
				array_keys($byView),
				$byView,
			),
		), $this->files->rows($userId, $ids, $views));
	}

	/**
	 * @return int[] the favorites of the user
	 */
	public function favorites(string $userId): array {
		$favorites = $this->tagManager->load('files', [], false, $userId)?->getFavorites();
		return is_array($favorites) ? array_map('intval', $favorites) : [];
	}

	/**
	 * Act on photos of one view of a live result. Ids outside the view count as refused.
	 * A trash also counts the files that are gone but not in the trash (deleted).
	 * An album also counts the files that it had already (known).
	 *
	 * @param int[] $ids
	 * @return array{done: int, deleted?: int, known?: int, refused: array<int, string>} refused by file id, with a key of WHY
	 * @throws FeedException
	 */
	public function act(string $userId, string $id, string $view, string $action, array $ids, string $album = ''): array {
		if ($this->result($userId, $id) === null) {
			throw new FeedException('gone');
		}
		$ids = array_values(array_unique($ids));
		$rows = $this->views($userId, [$id])[$id][$view] ?? [];
		$members = array_values(array_intersect($ids, array_keys($rows)));
		$refused = array_fill_keys(array_diff($ids, $members), 'not_member');
		return match ($action) {
			'trash' => $this->trashPhotos($userId, $view, $members, $rows, $refused),
			'hide' => $this->hidePhotos($userId, $view, $members, $refused),
			'favorite' => $this->favoritePhotos($userId, $members, $refused),
			'album' => $this->albumPhotos($userId, $members, $refused, $album),
			default => throw new FeedException('action'),
		};
	}

	/**
	 * @param int[] $members
	 * @param array<int, array{keeper: int, etag: string, keeper_etag: string}> $rows the rows of the view, by file id
	 * @param array<int, string> $refused
	 * @return array{done: int, deleted: int, refused: array<int, string>}
	 */
	private function trashPhotos(string $userId, string $view, array $members, array $rows, array $refused): array {
		if ($view !== 'delete') {
			throw new FeedException('trash_view');
		}
		$time = $this->files->time($userId);
		$done = $this->actions->trash($userId, $members, array_intersect_key($rows, array_flip($members)));
		$this->addTrashed($userId, $time, [...$done['trashed'], ...$done['deleted']]);
		return ['done' => count($done['trashed']), 'deleted' => count($done['deleted']), 'refused' => $refused + $done['refused']];
	}

	/**
	 * @param int[] $members
	 * @param array<int, string> $refused
	 * @return array{done: int, refused: array<int, string>}
	 */
	private function hidePhotos(string $userId, string $view, array $members, array $refused): array {
		$this->decisions->add($userId, Decisions::HIDDEN_PHOTO, array_map(static fn (int $fileId): string => "$view:$fileId", $members));
		return ['done' => count($members), 'refused' => $refused];
	}

	/**
	 * @param int[] $members
	 * @param array<int, string> $refused
	 * @return array{done: int, refused: array<int, string>}
	 * @throws FeedException
	 */
	private function favoritePhotos(string $userId, array $members, array $refused): array {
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

	/**
	 * @param int[] $members
	 * @param array<int, string> $refused
	 * @return array{done: int, known: int, refused: array<int, string>}
	 * @throws FeedException
	 */
	private function albumPhotos(string $userId, array $members, array $refused, string $album): array {
		$name = Albums::name($album);
		$own = $this->actions->ownFiles($userId, $members);
		$refused += array_fill_keys(array_diff($members, $own), 'not_file');
		if ($own === []) {
			throw new FeedException('no_photo');
		}
		$added = $this->albums->addNamed($userId, $name, $own);
		return ['done' => $added, 'known' => count($own) - $added, 'refused' => $refused];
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
		if ($result['open']) {
			throw new FeedException('open');
		}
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
		$picks = $this->picks($userId, $id);
		$own = $this->actions->ownFiles($userId, $picks);
		if ($own === []) {
			throw new FeedException('no_photo');
		}
		$albumId = $this->albums->create($userId, Albums::title($result), $own);
		$this->unlink($userId, $id);
		$this->decisions->add($userId, Decisions::SAVED_RESULT, [$id], $albumId);
		$this->albums->offer($userId, $albumId, $picks);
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
		$picks = $this->picks($userId, $id);
		$added = $this->actions->addToAlbum($userId, $result['album'], $this->albums->newPicks($userId, $result['album'], $picks));
		$this->albums->offer($userId, $result['album'], $picks);
		return ['album' => $result['album_name'], 'added' => $added];
	}

	/**
	 * @return int[]
	 */
	private function picks(string $userId, string $id): array {
		return array_keys($this->views($userId, [$id], ['picks'])[$id]['picks']);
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
