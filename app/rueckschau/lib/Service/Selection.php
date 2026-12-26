<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

/**
 * Which photos a collection shows. A photo is an array with motif, scene,
 * day, shot, quality, best and taste of photosieve, and with liked, mine and
 * rejected of the user. All functions take the photos by file id.
 */
class Selection {
	public const MIN = 10;
	public const MAX = 500;
	public const NEAR = 3.0;
	private const BLUR = 30.0;
	private const LIGHT = 60.0;
	private const LIGHT_GAP = 20.0;
	private const EYES = 20.0;

	/**
	 * Group the photos by motif and suggest the best shot of each one. The
	 * suggestion is null when the user rejected all shots.
	 *
	 * @param array<int, array<string, mixed>> $photos
	 * @return array<int, array{shots: list<int>, suggested: ?int, shown: list<int>}> by motif; shown has the picks of the user, else the suggestion
	 */
	public static function motifs(array $photos, bool $taste): array {
		$shots = [];
		foreach ($photos as $id => $photo) {
			$shots[$photo['motif'] ?? -$id][] = $id;
		}
		$found = [];
		foreach ($shots as $motif => $ids) {
			$suggested = self::suggest(self::take($photos, $ids), $taste);
			$mine = array_values(array_filter($ids, static fn (int $id): bool => $photos[$id]['mine']));
			$found[$motif] = ['shots' => $ids, 'suggested' => $suggested, 'shown' => $mine ?: ($suggested === null ? [] : [$suggested])];
		}
		return $found;
	}

	/**
	 * The photos of some ids. For few ids this is much faster than array_intersect_key.
	 *
	 * @param array<int, array<string, mixed>> $photos
	 * @param list<int> $ids
	 * @return array<int, array<string, mixed>>
	 */
	public static function take(array $photos, array $ids): array {
		$taken = [];
		foreach ($ids as $id) {
			$taken[$id] = $photos[$id];
		}
		return $taken;
	}

	/**
	 * The motifs for the short list: a share of the motifs, at least MIN and
	 * at most MAX. A motif with a pick of the user always joins, and one with
	 * a favorite comes first. For a trip, the best motif of each day comes
	 * before a second one of that day. For people, the years take turns.
	 *
	 * @param array<int, array{shown: list<int>}> $motifs the result of motifs
	 * @param array<int, array<string, mixed>> $photos
	 * @return list<int> the motifs, the best first
	 */
	public static function picks(array $motifs, array $photos, string $by, int $share): array {
		$ranked = array_filter($motifs, static fn (array $motif): bool => $motif['shown'] !== []);
		$first = array_map(static fn (array $motif): array => $photos[$motif['shown'][0]], $ranked);
		uksort($first, static fn (int $a, int $b): int => [$first[$b]['liked'], $first[$b]['best'] ?? -1.0, $a] <=> [$first[$a]['liked'], $first[$a]['best'] ?? -1.0, $b]);
		if ($by === 'trip' || $by === 'people') {
			$turns = [];
			$seen = [];
			foreach ($first as $motif => $photo) {
				$part = $by === 'trip' ? $photo['day'] : substr((string)$photo['day'], 0, 4);
				$turn = $seen[$part] = ($seen[$part] ?? -1) + 1;
				$turns[$motif] = $by === 'trip' ? ($photo['liked'] ? 0 : 1 + min($turn, 1)) : $turn;
			}
			asort($turns);
			$first = array_replace($turns, $first);
		}
		$order = array_keys($first);
		$count = min(max((int)ceil($share * count($order) / 100), self::MIN), self::MAX);
		$mine = array_filter($order, static fn (int $motif): bool => $first[$motif]['mine']);
		return array_values(array_unique([...array_slice($order, 0, $count), ...$mine]));
	}

	/**
	 * @param array<int, array<string, mixed>> $photos
	 * @return array<int, list<string>> the flaws of the shots of each scene, by file id
	 */
	public static function sceneFlaws(array $photos): array {
		$found = [];
		foreach (self::better($photos) as $id => $best) {
			$found[$id] = self::flaws($photos[$id], $photos[$best]);
		}
		return $found;
	}

	/**
	 * The best shot of the scene for each other shot. A rejected shot is the
	 * best one only when the user rejected all shots.
	 *
	 * @param array<int, array<string, mixed>> $photos
	 * @return array<int, int> by file id
	 */
	public static function better(array $photos): array {
		$scenes = [];
		foreach ($photos as $id => $photo) {
			if ($photo['scene'] !== null) {
				$scenes[$photo['scene']][$id] = $photo;
			}
		}
		$found = [];
		foreach ($scenes as $shots) {
			$best = self::best(array_filter($shots, static fn (array $shot): bool => !$shot['rejected']) ?: $shots, false);
			$found += array_fill_keys(array_diff(array_keys($shots), [$best]), $best);
		}
		return $found;
	}

	/**
	 * The clear flaws of a shot next to the best shot of its scene.
	 *
	 * @param array<string, mixed> $shot
	 * @param array<string, mixed> $best
	 * @return list<string> blurry, light and eyes
	 */
	public static function flaws(array $shot, array $best): array {
		$gap = static fn (string $grade): float => $shot[$grade] === null || $best[$grade] === null ? 0.0 : $best[$grade] - $shot[$grade];
		return array_keys(array_filter([
			'blurry' => $gap('sharpness') > self::BLUR,
			'light' => $gap('exposure') > self::LIGHT_GAP && $shot['exposure'] < self::LIGHT,
			'eyes' => $gap('eyes') >= self::EYES,
		]));
	}

	/**
	 * The best shot: a favorite, else the best shot of the best scene. A copy
	 * of another shot comes last.
	 *
	 * @param array<int, array<string, mixed>> $shots
	 */
	private static function suggest(array $shots, bool $taste): ?int {
		if (count($shots) === 1) {
			return reset($shots)['rejected'] ? null : array_key_first($shots);
		}
		$scenes = [];
		$originals = array_filter($shots, static fn (array $shot): bool => !$shot['rejected'] && ($shot['duplicate'] === null || $shot['liked']));
		foreach ($originals ?: $shots as $id => $shot) {
			if (!$shot['rejected']) {
				$scenes[$shot['scene'] ?? -$id][$id] = $shot;
			}
		}
		$tops = [];
		foreach ($scenes as $scene) {
			$top = self::best($scene, $taste);
			$tops[$top] = $scene[$top];
		}
		uksort($tops, static fn (int $a, int $b): int => [$tops[$b]['liked'], $tops[$b]['best'] ?? -1.0, $a] <=> [$tops[$a]['liked'], $tops[$a]['best'] ?? -1.0, $b]);
		return array_key_first($tops);
	}

	/**
	 * The best shot of a scene. The taste decides only between shots that are
	 * about as good, so a flawed shot never wins by taste.
	 *
	 * @param non-empty-array<int, array<string, mixed>> $scene
	 */
	public static function best(array $scene, bool $taste): int {
		if (count($scene) === 1) {
			return array_key_first($scene);
		}
		$liked = array_filter($scene, static fn (array $shot): bool => $shot['liked']);
		$scene = $liked ?: $scene;
		$grade = array_map(static fn (array $shot): float => (float)($shot['shot'] ?? $shot['quality'] ?? -1.0), $scene);
		if ($taste) {
			$least = max($grade) - self::NEAR;
			$near = array_filter($grade, static fn (float $value): bool => $value >= $least);
			$grade = array_map(static fn (int $id): float => (float)($scene[$id]['taste'] ?? -1.0), array_combine(array_keys($near), array_keys($near)));
		}
		uksort($grade, static fn (int $a, int $b): int => [$grade[$b], $a] <=> [$grade[$a], $b]);
		return array_key_first($grade);
	}
}
