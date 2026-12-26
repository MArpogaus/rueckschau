<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCA\Rueckschau\Source\Recognize;
use OCP\ITagManager;

/**
 * The collections of a user: the photos with their grades, and what the user
 * decided about them.
 */
class Library {
	public const SHOWN = ['fileid', 'taken', 'day', 'motif', 'scene', 'duplicate', 'width', 'height', 'sharpness', 'exposure', 'eyes', 'smile', 'taste', 'shot', 'liked', 'mine', 'rejected'];

	private const TRIP_REST = 7 * 86400;

	public function __construct(
		private Photos $photos,
		private Decisions $decisions,
		private UserSettings $settings,
		private Recognize $recognize,
		private Albums $albums,
		private FileActions $actions,
		private ITagManager $tags,
	) {
	}

	/**
	 * @return list<array<string, mixed>> the collections, the latest first: id, by, title, year, start, end, count, new, cover, hidden, album
	 */
	public function collections(string $userId): array {
		$photos = $this->photos($userId);
		$seen = $this->decisions->of($userId, Decisions::SEEN);
		$hidden = $this->decisions->of($userId, Decisions::HIDDEN);
		$saved = $this->decisions->of($userId, Decisions::SAVED);
		$names = $this->albums->names($userId);
		$added = $this->decisions->of($userId, Decisions::BELONGS);
		$covers = [];
		$found = [];
		foreach ($this->split($userId, $photos) as $id => $collection) {
			$sure = self::sure($added, $id, $collection);
			$picks = self::picks($sure, $collection, $photos);
			$shown = array_merge([], ...array_column($picks, 'shown'));
			$cover = current(array_diff($shown, $covers)) ?: ($shown[0] ?? null);
			$covers[] = $cover;
			$found[] = [
				'id' => $id,
				'by' => $collection['by'],
				'title' => $collection['title'],
				'year' => $collection['year'],
				'start' => $collection['start'],
				'end' => $collection['end'],
				'count' => count($sure),
				'new' => count(array_filter($shown, static fn (int $photo): bool => !$photos[$photo]['mine'] && !array_key_exists($photo, $seen))),
				'cover' => $cover,
				'hidden' => array_key_exists($id, $hidden),
				'album' => $names[$saved[$id] ?? 0] ?? null,
			];
		}
		usort($found, static fn (array $a, array $b): int => [$b['year'], $b['end'], $a['id']] <=> [$a['year'], $a['end'], $b['id']]);
		return $found;
	}

	/**
	 * @return array<string, mixed>|null the collection with its photos, its motifs and its picks; null when it does not exist
	 */
	public function collection(string $userId, string $id): ?array {
		$photos = $this->photos($userId);
		$collection = $this->split($userId, $photos, $id)[$id] ?? null;
		if ($collection === null) {
			return null;
		}
		$sure = self::sure($this->decisions->of($userId, Decisions::BELONGS), $id, $collection);
		$motifs = Selection::motifs(Selection::take($photos, $sure));
		$all = array_values(array_unique([...array_merge([], ...array_column($motifs, 'shots')), ...$collection['uncertain']]));
		sort($all);
		$flaws = Selection::sceneFlaws(array_intersect_key($photos, array_flip($all)));
		$picks = Selection::picks($motifs, $photos, $collection['by'], $collection['share']);
		$album = $this->album($userId, $id);
		$offers = array_merge([], ...array_column(array_intersect_key($motifs, array_flip($picks)), 'shown'));
		return [
			'id' => $id,
			'by' => $collection['by'],
			'title' => $collection['title'],
			'start' => $collection['start'],
			'end' => $collection['end'],
			'year' => $collection['year'],
			'album' => $album['name'] ?? null,
			'album_new' => $album === null ? 0 : count($this->albums->newPicks($userId, $album['id'], array_filter($offers, static fn (int $photo): bool => $photos[$photo]['own'] === 1))),
			'hidden' => array_key_exists($id, $this->decisions->of($userId, Decisions::HIDDEN)),
			'growing' => self::isGrowing($collection),
			'show_uncertain' => $this->settings->uncertain($userId),
			'photos' => array_map(static fn (int $photo): array => array_intersect_key($photos[$photo], array_flip(self::SHOWN)) + ['flaws' => $flaws[$photo] ?? []], $all),
			'uncertain' => array_values(array_diff($collection['uncertain'], $sure)),
			'added' => array_values(array_intersect($collection['uncertain'], $sure)),
			'motifs' => array_map(static fn (int $motif, array $row): array => ['id' => $motif] + $row, array_keys($motifs), $motifs),
			'picks' => $picks,
			'seen' => array_values(array_intersect($all, array_keys($this->decisions->of($userId, Decisions::SEEN)))),
		];
	}

	/**
	 * Save the picks as an album, or add the new ones to the album of the
	 * collection. Uncertain photos and photos of other people stay out.
	 *
	 * @return array{album: string, added: int}|null null when the collection does not exist
	 * @throws Refusal
	 */
	public function save(string $userId, string $id): ?array {
		$photos = $this->photos($userId);
		$collection = $this->split($userId, $photos, $id)[$id] ?? null;
		if ($collection === null) {
			return null;
		}
		$sure = self::sure($this->decisions->of($userId, Decisions::BELONGS), $id, $collection);
		$picks = array_merge([], ...array_column(self::picks($sure, $collection, $photos), 'shown'));
		$album = $this->album($userId, $id);
		$own = $this->actions->ownFiles($userId, $album === null ? $picks : $this->albums->newPicks($userId, $album['id'], $picks));
		if ($own === []) {
			throw new Refusal('no_photo');
		}
		if ($album === null) {
			$title = $collection['by'] === 'trip' ? "{$collection['title']} {$collection['year']}" : $collection['title'];
			$albumId = $this->albums->create($userId, $title, $own);
			$this->decisions->remove($userId, Decisions::SAVED, [$id]);
			$this->decisions->add($userId, Decisions::SAVED, [$id], $albumId);
		} else {
			$albumId = $album['id'];
			$this->actions->addToAlbum($userId, $albumId, $own);
		}
		$this->albums->offer($userId, $albumId, $picks);
		return ['album' => $this->albums->names($userId)[$albumId], 'added' => count($own)];
	}

	/**
	 * @return array{id: int, name: string}|null the album of the collection, null when it is not saved or the album is gone
	 */
	private function album(string $userId, string $id): ?array {
		$albumId = $this->decisions->of($userId, Decisions::SAVED)[$id] ?? null;
		$name = $this->albums->names($userId)[$albumId ?? 0] ?? null;
		return $name === null ? null : ['id' => $albumId, 'name' => $name];
	}

	/**
	 * The suggestion and the shown shots of one motif, after a decision.
	 *
	 * @param int[] $ids the shots of the motif in the collection
	 * @return array{shots: list<int>, suggested: ?int, shown: list<int>}|null
	 */
	public function motif(string $userId, array $ids): ?array {
		$photos = $this->marked($userId, $this->photos->some($userId, $ids));
		$motifs = Selection::motifs($photos);
		return $motifs === [] ? null : reset($motifs);
	}

	/**
	 * Mark the picks of all collections as seen.
	 */
	public function seeAll(string $userId): void {
		$photos = $this->photos($userId);
		$shown = [];
		$added = $this->decisions->of($userId, Decisions::BELONGS);
		foreach ($this->split($userId, $photos) as $id => $collection) {
			array_push($shown, ...array_merge([], ...array_column(self::picks(self::sure($added, $id, $collection), $collection, $photos), 'shown')));
		}
		$this->decisions->add($userId, Decisions::SEEN, array_map('strval', array_unique($shown)));
	}

	/**
	 * @return array<int, array<string, mixed>> the photos of Photos with liked, mine and rejected, without the ones in the trash
	 */
	public function photos(string $userId): array {
		return $this->marked($userId, array_diff_key($this->photos->all($userId), $this->decisions->of($userId, Decisions::TRASHED_PHOTO)));
	}

	/**
	 * @param array<int, array<string, mixed>> $photos
	 * @return array<int, array<string, mixed>> the photos with liked, mine and rejected; without the taste when the user turned it off
	 */
	private function marked(string $userId, array $photos): array {
		$liked = array_flip($this->tags->load('files', [], false, $userId)?->getFavorites() ?: []);
		$mine = $this->decisions->of($userId, Decisions::MINE);
		$rejected = $this->decisions->of($userId, Decisions::REJECTED);
		$taste = $this->settings->taste($userId);
		foreach ($photos as $id => &$photo) {
			if (!$taste) {
				$photo['taste'] = null;
				$photo['best'] = $photo['quality'];
			}
			$photo['liked'] = isset($liked[$id]);
			$photo['mine'] = array_key_exists($id, $mine);
			$photo['rejected'] = array_key_exists($id, $rejected);
		}
		return $photos;
	}

	/**
	 * @param array<int, array<string, mixed>> $photos
	 * @param ?string $id only the scope of this collection
	 * @return array<string, array<string, mixed>> the collections by id
	 */
	private function split(string $userId, array $photos, ?string $id = null): array {
		$file = $this->settings->file($userId);
		$people = $this->recognize->people($userId);
		$found = [];
		foreach ($file['scopes'] ?? ScopeRules::DEFAULT as $scope) {
			if ($id !== null && !str_starts_with($id, $scope['name'] . ':')) {
				continue;
			}
			$found += Grouping::split($photos, $scope, $file['people'] ?? [], $people);
		}
		return $found;
	}

	/**
	 * New photos can still join the collection: a person, this year, or a trip of the last days.
	 *
	 * @param array<string, mixed> $collection
	 */
	private static function isGrowing(array $collection): bool {
		return match ($collection['by']) {
			'people' => true,
			'trip' => $collection['end'] >= date('Y-m-d', time() - self::TRIP_REST),
			default => $collection['year'] === (int)date('Y'),
		};
	}

	/**
	 * @param array<string, mixed> $added the photos that the user confirmed, by collection and file id
	 * @param array<string, mixed> $collection
	 * @return list<int> the photos with a capture time and the uncertain ones that the user added
	 */
	private static function sure(array $added, string $id, array $collection): array {
		$known = array_filter($collection['uncertain'], static fn (int $photo): bool => array_key_exists("$id:$photo", $added));
		return [...$collection['sure'], ...array_values($known)];
	}

	/**
	 * @param list<int> $sure the result of sure
	 * @param array<string, mixed> $collection
	 * @param array<int, array<string, mixed>> $photos
	 * @return list<array{shots: list<int>, suggested: ?int, shown: list<int>}>
	 */
	private static function picks(array $sure, array $collection, array $photos): array {
		$motifs = Selection::motifs(Selection::take($photos, $sure));
		$picks = Selection::picks($motifs, $photos, $collection['by'], $collection['share']);
		return array_map(static fn (int $motif): array => $motifs[$motif], $picks);
	}
}
