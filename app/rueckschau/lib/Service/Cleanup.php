<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

/**
 * The weak shots of the whole library by scene. A scene is the keeper and
 * the delete candidates that name it.
 */
class Cleanup {
	private const SCENES = 12;
	private const PHOTOS = 150;
	private const CHECKS = 1000;
	private const VIEW = 'delete';

	public function __construct(
		private FeedService $feed,
		private FeedFiles $files,
		private FileActions $actions,
		private Decisions $decisions,
		private Folders $folders,
	) {
	}

	/**
	 * The scenes with a weak shot outside the protected folders, the largest
	 * first. The key gives the place of a scene in this order.
	 *
	 * @return array<string, array<int, array{taken: string, keeper: int, etag: string, keeper_etag: string}>> the weak shots by file id
	 */
	public function scenes(string $userId): array {
		$rows = $this->rows($userId);
		$protected = Folders::inside($this->folders->dirs($userId, array_keys($rows)), $this->folders->all());
		return self::group(array_diff_key($rows, $protected));
	}

	/**
	 * @param array<int, array{keeper: int}> $rows
	 * @return array<string, array<int, array{keeper: int}>>
	 */
	public static function group(array $rows): array {
		$byKeeper = [];
		foreach ($rows as $id => $row) {
			$byKeeper[$row['keeper']][$id] = $row;
		}
		$scenes = [];
		foreach ($byKeeper as $keeper => $shots) {
			$scenes[sprintf('%08d.%020d', 99_999_999 - count($shots), $keeper)] = $shots;
		}
		ksort($scenes, SORT_STRING);
		return $scenes;
	}

	/**
	 * One page of scenes after the place $after. A scene without a shot that
	 * may go now stays out. No scene is cut, so a page can hold more photos
	 * than PHOTOS. After CHECKS checked shots the page ends, also without a
	 * scene.
	 *
	 * @param array<string, array<int, array{keeper: int}>> $scenes the result of scenes
	 * @return array{scenes: list<array{keeper: int, shots: array<int, array<string, mixed>>, verdicts: array<int, ?string>}>, next: string} next is empty on the last page
	 */
	public function page(string $userId, array $scenes, string $after): array {
		$found = [];
		$photos = 0;
		$checked = 0;
		$last = '';
		foreach ($scenes as $place => $shots) {
			if (strcmp($place, $after) <= 0) {
				continue;
			}
			if (count($found) >= self::SCENES || $photos >= self::PHOTOS || $checked >= self::CHECKS) {
				return ['scenes' => $found, 'next' => $last];
			}
			$last = $place;
			$checked += count($shots);
			$verdicts = $this->actions->deleteVerdicts($userId, $shots);
			if (in_array(null, $verdicts, true)) {
				$found[] = ['keeper' => reset($shots)['keeper'], 'shots' => $shots, 'verdicts' => $verdicts];
				$photos += count($shots);
			}
		}
		return ['scenes' => $found, 'next' => ''];
	}

	/**
	 * @param array<string, array<int, array<string, mixed>>> $scenes
	 */
	public static function summary(array $scenes): string {
		$shots = array_sum(array_map('count', $scenes));
		return self::number(count($scenes), 'scene') . ' · ' . self::number($shots, 'weak shot');
	}

	/**
	 * @param array{trashed: int[], deleted: int, refused: array<int, string>, kept: int[]} $done the result of act
	 */
	public static function receipt(array $done): string {
		$trashed = count($done['trashed']);
		$why = array_unique(array_map(static fn (string $key): string => FileActions::WHY[$key], $done['refused']));
		return implode(' ', array_filter([
			$trashed === 0 && $done['refused'] === [] && $done['deleted'] === 0 ? 'Kept all.' : self::number($trashed, 'weak shot') . ' moved to the trash.',
			$done['refused'] === [] ? '' : count($done['refused']) . ' stayed: ' . implode(', ', $why) . '.',
			$done['deleted'] === 0 ? '' : $done['deleted'] . ' gone for good: the trash could not keep them.',
		]));
	}

	private static function number(int $count, string $noun): string {
		return number_format($count) . " $noun" . ($count === 1 ? '' : 's');
	}

	public function time(string $userId): int {
		return $this->files->time($userId);
	}

	/**
	 * Move some weak shots of one scene to the trash and keep others for good.
	 * The call must name the feed files and the keeper that the page showed.
	 * With newer feed files or another keeper, no file moves. The keeper and
	 * the kept shots never come back as weak shots.
	 *
	 * @param int $time the time of the feed files of the page
	 * @param int[] $trash
	 * @param int[] $keep
	 * @return array{trashed: int[], deleted: int, refused: array<int, string>, kept: int[]} refused by file id, with a key of WHY; kept has the new records
	 * @throws FeedException
	 */
	public function act(string $userId, int $time, int $keeper, array $trash, array $keep): array {
		if ($time !== $this->files->time($userId)) {
			throw new FeedException('stale');
		}
		$shots = array_filter($this->rows($userId), static fn (array $row): bool => $row['keeper'] === $keeper);
		$trash = array_values(array_unique($trash));
		$members = array_values(array_intersect($trash, array_keys($shots)));
		$done = $members === []
			? ['trashed' => [], 'deleted' => [], 'refused' => []]
			: $this->actions->trash($userId, $members, array_intersect_key($shots, array_flip($members)));
		$gone = [...$done['trashed'], ...$done['deleted']];
		$this->addTrashed($userId, $time, $gone);
		$kept = array_diff(array_intersect($keep, array_keys($shots)), $members);
		return [
			'trashed' => $done['trashed'],
			'deleted' => count($done['deleted']),
			'refused' => array_fill_keys(array_diff($trash, $members), 'not_member') + $done['refused'],
			'kept' => $gone === [] && $kept === [] ? [] : $this->keep($userId, [$keeper, ...$kept]),
		];
	}

	/**
	 * Take a call of act back.
	 *
	 * @param int[] $trashed
	 * @param int[] $kept
	 * @return int[] the files that came back from the trash
	 * @throws FeedException
	 */
	public function undo(string $userId, array $trashed, array $kept): array {
		$back = $trashed === [] ? [] : $this->actions->restore($userId, $trashed);
		$this->decisions->remove($userId, Decisions::TRASHED_PHOTO, array_filter(
			array_keys($this->decisions->of($userId, Decisions::TRASHED_PHOTO)),
			static fn (string $object): bool => in_array((int)substr(strrchr($object, ':') ?: '', 1), $back, true),
		));
		$this->decisions->remove($userId, Decisions::HIDDEN_PHOTO, array_map(self::object(...), $kept));
		return $back;
	}

	/**
	 * @return array<int, array{taken: string, keeper: int, etag: string, keeper_etag: string}>
	 */
	private function rows(string $userId): array {
		return $this->feed->views($userId, [FeedFiles::LIBRARY], [self::VIEW])[FeedFiles::LIBRARY][self::VIEW];
	}

	/**
	 * @param int[] $ids
	 * @return int[] the ids without an earlier record
	 */
	private function keep(string $userId, array $ids): array {
		$known = $this->decisions->of($userId, Decisions::HIDDEN_PHOTO);
		$new = array_values(array_filter($ids, static fn (int $id): bool => !array_key_exists(self::object($id), $known)));
		$this->decisions->add($userId, Decisions::HIDDEN_PHOTO, array_map(self::object(...), $new));
		return $new;
	}

	private static function object(int $id): string {
		return self::VIEW . ":$id";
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
}
