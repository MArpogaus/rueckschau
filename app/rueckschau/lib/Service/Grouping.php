<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

/**
 * Split the photos of a user into collections. A photo is a row of Photos.
 */
class Grouping {
	private const COUNTRY_SHARE = 0.2;
	private const MAIN_SHARE = 0.8;

	/**
	 * A photo without a capture time is uncertain. It joins the collection of
	 * the day in its file name, or the one with a photo of its motif.
	 *
	 * @param array<int, array<string, mixed>> $photos
	 * @param array{name: string, by: string, min_photos: int, share: int} $scope
	 * @param list<list<string>> $groups the people that get a collection
	 * @param array<string, list<int>> $people the photos of each person
	 * @return array<string, array<string, mixed>> by id: by, share, title, year, start, end, sure and uncertain with file ids
	 */
	public static function split(array $photos, array $scope, array $groups, array $people): array {
		$towns = self::towns($photos);
		$parts = [];
		if ($scope['by'] === 'people') {
			foreach ($groups as $group) {
				$ids = array_intersect(...array_map(static fn (string $name): array => $people[$name] ?? [], [...$group, $group[0]]));
				$parts[self::person($group)] = array_values(array_intersect(array_keys($photos), $ids));
			}
		} else {
			foreach ($photos as $id => $photo) {
				$key = self::key($photo, $scope['by'], $towns);
				if ($key !== '') {
					$parts[$key][] = $id;
				}
			}
		}
		$undated = array_filter($photos, static fn (array $photo): bool => $photo['taken'] === null && $photo['duplicate'] === null);
		$byMotif = [];
		foreach ($undated as $id => $photo) {
			$byMotif[$photo['motif'] ?? -$id][] = $id;
		}
		$names = array_combine(array_map(self::person(...), $groups), $groups);
		$everyday = $scope['by'] === 'trip' ? self::everyday($photos) : [];
		$found = [];
		foreach ($parts as $key => $ids) {
			$sure = array_values(array_filter($ids, static fn (int $id): bool => $photos[$id]['taken'] !== null));
			if (count($sure) < $scope['min_photos']) {
				continue;
			}
			$rows = Selection::take($photos, $sure);
			$motifs = array_unique(array_filter(array_column($rows, 'motif'), 'is_int'));
			$near = $scope['by'] === 'people' ? [] : array_merge([], ...array_values(array_intersect_key($byMotif, array_flip($motifs))));
			$days = array_column($rows, 'day');
			$found[$scope['name'] . ':' . $key] = [
				'by' => $scope['by'],
				'share' => $scope['share'],
				'title' => isset($names[$key]) ? implode(', ', $names[$key]) : self::title($rows, $scope['by'], $towns, $everyday),
				'year' => (int)substr(max($days), 0, 4),
				'start' => min($days),
				'end' => max($days),
				'sure' => $sure,
				'uncertain' => array_values(array_unique([...array_diff($ids, $sure), ...$near])),
			];
		}
		return $found;
	}

	/**
	 * @param array<string, mixed> $photo
	 * @param array<int, string> $towns
	 */
	private static function key(array $photo, string $by, array $towns): string {
		$year = substr((string)$photo['day'], 0, 4);
		return match (true) {
			$photo['duplicate'] !== null && $photo['taken'] === null => '',
			$by === 'trip' => (string)$photo['trip'],
			$by === 'year' => $year,
			$year === '' || $photo['trip'] !== null || ($towns[$photo['place'] ?? 0] ?? '') === '' => '',
			default => "$year-" . self::digest($towns[$photo['place']]),
		};
	}

	/**
	 * The town of each place: the name that most of its photos have.
	 *
	 * @param array<int, array<string, mixed>> $photos
	 * @return array<int, string>
	 */
	private static function towns(array $photos): array {
		$count = [];
		foreach ($photos as $photo) {
			if ($photo['place'] !== null && (string)$photo['place_name'] !== '') {
				$count[$photo['place']][$photo['place_name']] = ($count[$photo['place']][$photo['place_name']] ?? 0) + 1;
			}
		}
		return array_map(self::most(...), $count);
	}

	/**
	 * The countries of each year with a large part of the photos outside of trips.
	 *
	 * @param array<int, array<string, mixed>> $photos
	 * @return array<string, list<string>> by year
	 */
	private static function everyday(array $photos): array {
		$count = [];
		foreach ($photos as $photo) {
			if ($photo['trip'] === null && (string)$photo['country'] !== '') {
				$count[substr((string)$photo['day'], 0, 4)][] = $photo['country'];
			}
		}
		return array_map(self::large(...), $count);
	}

	/**
	 * @param list<string> $names
	 * @return list<string> the names with at least COUNTRY_SHARE, in their first order
	 */
	private static function large(array $names): array {
		$count = array_count_values($names);
		return array_map('strval', array_keys(array_filter($count, static fn (int $n): bool => $n >= self::COUNTRY_SHARE * count($names))));
	}

	/**
	 * @param array<string, int> $count
	 */
	private static function most(array $count): string {
		ksort($count);
		return (string)array_search(max($count), $count, true);
	}

	/**
	 * A trip has the names of its large countries in the order of the visit,
	 * without the everyday ones. It has the name of its main town when one
	 * place holds nearly all photos or its main country is an everyday one.
	 *
	 * @param array<int, array<string, mixed>> $rows in the order of their time
	 * @param array<int, string> $towns
	 * @param array<string, list<string>> $everyday
	 */
	private static function title(array $rows, string $by, array $towns, array $everyday): string {
		$year = substr((string)reset($rows)['day'], 0, 4);
		$places = array_count_values(array_filter(array_column($rows, 'place'), 'is_int'));
		$town = $places === [] ? '' : $towns[array_search(max($places), $places, true)] ?? '';
		if ($by !== 'trip') {
			return $by === 'year' ? "Year $year" : "$town $year";
		}
		$countries = array_values(array_filter(array_column($rows, 'country')));
		$main = $countries === [] ? '' : self::most(array_count_values($countries));
		$usual = array_merge($everyday[$year] ?? [], $everyday[substr((string)end($rows)['day'], 0, 4)] ?? []);
		if (($places !== [] && max($places) >= self::MAIN_SHARE * array_sum($places)) || in_array($main, $usual, true)) {
			return $town ?: $main ?: 'Trip';
		}
		return implode(', ', array_diff(self::large($countries), $usual)) ?: $town ?: 'Trip';
	}

	/**
	 * @param list<string> $group
	 */
	private static function person(array $group): string {
		sort($group, SORT_STRING);
		return self::digest(str_replace('","', '", "', (string)json_encode($group, JSON_UNESCAPED_SLASHES)));
	}

	private static function digest(string $text): string {
		return substr(hash('sha256', $text), 0, 12);
	}
}
