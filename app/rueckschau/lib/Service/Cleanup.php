<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCP\ITagManager;

/**
 * The photos that can go to the trash: copies of a better file, and shots
 * with a clear flaw next to a better shot of the same scene.
 */
class Cleanup {
	public const COPIES = 'copies';
	public const SHOTS = 'shots';
	private const COPIES_PER_PAGE = 200;
	private const SCENES_PER_PAGE = 20;

	public function __construct(
		private Library $library,
		private Decisions $decisions,
		private FileActions $actions,
		private Folders $folders,
		private ITagManager $tags,
	) {
	}

	/**
	 * @return array{copies: int, shots: int} the number of copies, and of scenes with a flawed shot
	 */
	public function count(string $userId): array {
		$photos = $this->photos($userId);
		return ['copies' => count($this->copies($userId, $photos)), 'shots' => count($this->scenes($userId, $photos))];
	}

	/**
	 * @param string $kind identical, smaller or empty for both
	 * @return array{groups: list<array{title: string, pairs: list<array<string, mixed>>}>, left: int} left counts the copies after this page
	 */
	public function pairs(string $userId, string $kind, int $skip): array {
		$photos = $this->photos($userId);
		$copies = array_filter($this->copies($userId, $photos), static fn (array $copy): bool => $kind === '' || $copy['kind'] === $kind);
		$page = array_slice($copies, $skip, self::COPIES_PER_PAGE, true);
		$verdicts = $this->actions->deleteVerdicts($userId, $this->candidates($page, $photos), $this->liked($userId));
		$details = $this->folders->files($userId, [...array_keys($page), ...array_column($page, 'keeper')]);
		$groups = [];
		foreach ($page as $id => $copy) {
			$year = substr((string)$photos[$copy['keeper']]['day'], 0, 4) ?: 'No date';
			$groups[$year][] = [
				...$copy,
				'id' => $id,
				'liked' => $photos[$id]['liked'],
				'why' => isset($verdicts[$id]) ? FileActions::WHY[$verdicts[$id]] : null,
				'path' => $details[$id]['path'] ?? '',
				'size' => $details[$id]['size'] ?? 0,
				'keeper_path' => $details[$copy['keeper']]['path'] ?? '',
			];
		}
		return [
			'groups' => array_map(static fn (int|string $year, array $pairs): array => ['title' => (string)$year, 'pairs' => $pairs], array_keys($groups), $groups),
			'left' => max(0, count($copies) - $skip - count($page)),
		];
	}

	/**
	 * @return array{scenes: list<array{best: int, shots: list<array<string, mixed>>}>, left: int}
	 */
	public function shots(string $userId, int $skip): array {
		$photos = $this->photos($userId);
		$scenes = $this->scenes($userId, $photos);
		$page = array_slice($scenes, $skip, self::SCENES_PER_PAGE, true);
		$found = [];
		foreach ($page as $best => $shots) {
			$flawed = array_filter(array_map(static fn (int $id): array => Selection::flaws($photos[$id], $photos[$best]), array_combine($shots, $shots)));
			$others = array_fill_keys(array_diff($shots, [$best]), ['keeper' => $best]);
			$verdicts = $this->actions->deleteVerdicts($userId, $this->candidates($others, $photos));
			$found[] = ['best' => $best, 'shots' => array_map(static fn (int $id): array => [
				...array_intersect_key($photos[$id], array_flip(Library::SHOWN)),
				'flaws' => $flawed[$id] ?? [],
				'why' => isset($verdicts[$id]) ? FileActions::WHY[$verdicts[$id]] : null,
			], $shots)];
		}
		return ['scenes' => $found, 'left' => max(0, count($scenes) - $skip - count($page))];
	}

	/**
	 * Move photos to the trash. The better photo comes from the data of the
	 * last run and not from the page. The mark of a favorite moves to it.
	 *
	 * @param string $what COPIES or SHOTS
	 * @param int[] $ids
	 * @return array{trashed: int[], deleted: int[], refused: array<int, string>, liked: int[], marked: int[]} liked holds the copies that lost their mark, marked the files that got it
	 * @throws FeedException
	 */
	public function trash(string $userId, string $what, array $ids): array {
		$photos = $this->photos($userId);
		$chosen = array_intersect_key($what === self::COPIES ? $this->copies($userId, $photos) : $this->keepers($photos), array_flip($ids));
		$candidates = $this->candidates($chosen, $photos);
		$favorites = $what === self::COPIES ? $this->liked($userId) : [];
		$verdicts = $this->actions->deleteVerdicts($userId, $candidates, $favorites);
		$liked = array_values(array_intersect(array_keys($verdicts, null, true), $favorites));
		$marked = array_values(array_unique(array_diff(array_map(static fn (int $id): int => $chosen[$id]['keeper'], $liked), $favorites)));
		$this->mark($userId, $marked, $liked);
		$done = $this->actions->trash($userId, array_intersect_key($candidates, array_filter($verdicts, 'is_null')));
		$gone = [...$done['trashed'], ...$done['deleted']];
		$this->mark($userId, array_diff($liked, $gone), []);
		$this->decisions->add($userId, Decisions::TRASHED_PHOTO, array_map('strval', $gone));
		$done['refused'] += array_filter($verdicts) + array_fill_keys(array_diff($ids, array_keys($chosen)), 'not_member');
		return $done + ['liked' => array_values(array_intersect($liked, $done['trashed'])), 'marked' => $marked];
	}

	/**
	 * Take a call of trash back.
	 *
	 * @param int[] $ids
	 * @param int[] $liked
	 * @param int[] $marked
	 * @return int[] the files that came back from the trash
	 * @throws FeedException
	 */
	public function restore(string $userId, array $ids, array $liked, array $marked): array {
		$back = $this->actions->restore($userId, $ids);
		$this->decisions->remove($userId, Decisions::TRASHED_PHOTO, array_map('strval', $back));
		$this->mark($userId, array_intersect($liked, $back), array_diff($liked, $back) === [] ? $marked : []);
		return $back;
	}

	/**
	 * Keep all shots of a scene for good, or take that back.
	 *
	 * @param int[] $ids
	 */
	public function keep(string $userId, array $ids, bool $on): void {
		$objects = array_map(static fn (int $id): string => "delete:$id", $ids);
		$on ? $this->decisions->add($userId, Decisions::HIDDEN_PHOTO, $objects) : $this->decisions->remove($userId, Decisions::HIDDEN_PHOTO, $objects);
	}

	/**
	 * @return array<int, array<string, mixed>> the photos in the folders that the user chose
	 */
	private function photos(string $userId): array {
		$photos = array_filter($this->library->photos($userId), static fn (array $photo): bool => $photo['own'] === 1);
		$chosen = $this->folders->chosen($userId);
		return $chosen === [] ? $photos : array_intersect_key($photos, Folders::inside($this->folders->dirs($userId, array_keys($photos)), $chosen));
	}

	/**
	 * Two frames of one burst can look the same, so a copy must have the same
	 * size or fewer pixels. The trash compares the content of files of one size.
	 *
	 * @param array<int, array<string, mixed>> $photos
	 * @return array<int, array{keeper: int, kind: string}> by file id
	 */
	private function copies(string $userId, array $photos): array {
		$found = [];
		$copies = array_filter(array_column($photos, 'duplicate', 'fileid'), static fn (?int $keeper): bool => isset($photos[$keeper ?? 0]));
		$files = $this->folders->files($userId, [...array_keys($copies), ...$copies]);
		foreach (array_intersect_key($copies, $files) as $id => $keeper) {
			$pixels = static fn (int $photo): int => $photos[$photo]['width'] * $photos[$photo]['height'];
			if ($files[$id]['size'] === ($files[$keeper]['size'] ?? 0)) {
				$found[$id] = ['keeper' => $keeper, 'kind' => 'identical'];
			} elseif ($pixels($id) < $pixels($keeper) && $photos[$id]['duplicate_source'] !== 'other') {
				$found[$id] = ['keeper' => $keeper, 'kind' => 'smaller'];
			}
		}
		return $found;
	}

	/**
	 * @param array<int, array<string, mixed>> $photos
	 * @return array<int, list<int>> the shots of each scene with a flawed shot, by the best shot, the largest first
	 */
	private function scenes(string $userId, array $photos): array {
		$kept = $this->decisions->of($userId, Decisions::HIDDEN_PHOTO);
		$scenes = [];
		foreach ($this->keepers($photos) as $id => ['keeper' => $best]) {
			$scenes[$best][] = $id;
		}
		$found = array_filter($scenes, static function (array $shots, int $best) use ($photos, $kept): bool {
			foreach ($shots as $id) {
				if (!$photos[$id]['liked'] && !$photos[$id]['mine'] && !array_key_exists("delete:$id", $kept) && Selection::flaws($photos[$id], $photos[$best]) !== []) {
					return true;
				}
			}
			return false;
		}, ARRAY_FILTER_USE_BOTH);
		$found = array_map(static fn (int $best, array $shots): array => [$best, ...$shots], array_keys($found), $found);
		usort($found, static fn (array $a, array $b): int => [count($b), $a[0]] <=> [count($a), $b[0]]);
		return array_combine(array_column($found, 0), $found);
	}

	/**
	 * @param array<int, array<string, mixed>> $photos
	 * @return array<int, array{keeper: int}> the best shot of the scene of each other shot
	 */
	private function keepers(array $photos): array {
		$scenes = [];
		foreach ($photos as $id => $photo) {
			if ($photo['scene'] !== null) {
				$scenes[$photo['scene']][$id] = $photo;
			}
		}
		$found = [];
		foreach ($scenes as $shots) {
			$best = Selection::best(array_filter($shots, static fn (array $shot): bool => !$shot['rejected']) ?: $shots, false);
			$found += array_fill_keys(array_diff(array_keys($shots), [$best]), ['keeper' => $best]);
		}
		return $found;
	}

	/**
	 * @param array<int, array{keeper: int, kind?: string}> $chosen
	 * @param array<int, array<string, mixed>> $photos
	 * @return array<int, array{keeper: int, etag: string, keeper_etag: string, identical: bool}>
	 */
	private function candidates(array $chosen, array $photos): array {
		$found = [];
		foreach ($chosen as $id => $row) {
			$found[$id] = [
				'keeper' => $row['keeper'],
				'etag' => $photos[$id]['version'],
				'keeper_etag' => $photos[$row['keeper']]['version'],
				'identical' => ($row['kind'] ?? '') === 'identical',
			];
		}
		return $found;
	}

	/**
	 * @return int[]
	 */
	private function liked(string $userId): array {
		return array_map('intval', $this->tags->load('files', [], false, $userId)?->getFavorites() ?: []);
	}

	/**
	 * @param int[] $on the new favorites
	 * @param int[] $off the files that are no favorites any more
	 */
	private function mark(string $userId, array $on, array $off): void {
		$tags = $on === [] && $off === [] ? null : $this->tags->load('files', [], false, $userId);
		foreach ($tags === null ? [] : $on as $id) {
			$tags->addToFavorites($id);
		}
		foreach ($tags === null ? [] : $off as $id) {
			$tags->removeFromFavorites($id);
		}
	}
}
