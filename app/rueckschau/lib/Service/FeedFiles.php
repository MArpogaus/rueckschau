<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

class FeedFiles {
	public const VIEWS = ['picks', 'best'];
	public const LIBRARY = 'library:all';
	public const PHOTO_COLUMNS = ['result', 'view', 'rank', 'fileid', 'keeper', 'etag', 'keeper_etag', 'taken'];
	private const TAKEN = '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D';
	public const RESULT_ID = '/^[a-z0-9_-]{1,32}:[0-9a-z-]{1,32}$/D';

	public function __construct(
		private Bridge $bridge,
	) {
	}

	/**
	 * @return list<array<string, mixed>>|null the results of the last run of the user; null without a valid file
	 */
	public function results(string $userId): ?array {
		$dir = $this->dir($userId);
		if ($dir === null || !is_file($dir . '/results.json')) {
			return null;
		}
		$file = json_decode((string)@file_get_contents($dir . '/results.json'), true);
		if (!is_array($file) || !is_array($file['results'] ?? null) || !array_is_list($file['results'])) {
			return null;
		}
		return array_values(array_filter(array_map(self::clean(...), $file['results'])));
	}

	/**
	 * Read the rows of some results in one pass over photos.tsv. A row of the
	 * view delete has the keeper, the top own photo of its scene or its larger
	 * copy, and the etags of both files in the run.
	 *
	 * @param string[] $ids
	 * @param string[] $views the views to read
	 * @return array<string, array<string, array<int, array{taken: string, keeper: int, etag: string, keeper_etag: string}>>> by result id, then view, then file id, in rank order
	 */
	public function rows(string $userId, array $ids, array $views = self::VIEWS): array {
		$found = array_fill_keys($ids, array_fill_keys($views, []));
		$this->scan($userId, $ids, static function (array $cells) use (&$found): void {
			if (isset($found[$cells[0]][$cells[1]])) {
				$found[$cells[0]][$cells[1]][(int)$cells[2]] = [(int)$cells[3], ['taken' => $cells[7], 'keeper' => (int)$cells[4], 'etag' => $cells[5], 'keeper_etag' => $cells[6]]];
			}
		});
		foreach ($found as &$byView) {
			foreach ($byView as &$files) {
				ksort($files);
				$files = array_column($files, 1, 0);
			}
		}
		return $found;
	}

	/**
	 * Pass each well-formed row of photos.tsv of the given results to $take.
	 *
	 * @param string[] $ids
	 * @param callable(list<string>): void $take
	 */
	private function scan(string $userId, array $ids, callable $take): void {
		$dir = $this->dir($userId);
		$path = $dir . '/photos.tsv';
		if ($ids === [] || $dir === null || !is_file($path)) {
			return;
		}
		$handle = @fopen($path, 'rb');
		if ($handle === false) {
			return;
		}
		$wanted = array_flip($ids);
		try {
			if (rtrim((string)fgets($handle), "\n") !== implode("\t", self::PHOTO_COLUMNS)) {
				return;
			}
			while (($line = fgets($handle)) !== false) {
				$id = strstr($line, "\t", true);
				if ($id === false || !isset($wanted[$id])) {
					continue;
				}
				$cells = explode("\t", rtrim($line, "\n"));
				if (count($cells) === count(self::PHOTO_COLUMNS) && ctype_digit($cells[2]) && ctype_digit($cells[3]) && ctype_digit($cells[4]) && preg_match(self::TAKEN, $cells[7])) {
					$take($cells);
				}
			}
		} finally {
			fclose($handle);
		}
	}

	public function time(string $userId): int {
		$dir = $this->dir($userId);
		return $dir === null ? 0 : (int)@filemtime($dir . '/photos.tsv');
	}

	/**
	 * A title for a result, from its grouping and key.
	 *
	 * @param array<string, mixed> $result
	 */
	public static function title(array $result): string {
		$place = mb_substr($result['place'], 0, 30);
		return match ($result['by']) {
			'year' => 'Year ' . $result['year'],
			'trip' => $place !== '' ? $place : 'Trip',
			'place' => $place . ' ' . $result['year'],
			'people' => $result['people'],
			'library' => 'Best of everything',
			default => $result['id'],
		};
	}

	/**
	 * The first and the last day of a result, for example 7 to 25 November 2026.
	 *
	 * @param array<string, mixed> $result
	 */
	public static function dates(array $result): string {
		$start = date_create($result['start']);
		$end = date_create($result['end']);
		if ($start === false || $end === false) {
			return '';
		}
		$from = match (true) {
			$start == $end => null,
			$start->format('Y') !== $end->format('Y') => 'j F Y',
			$start->format('m') !== $end->format('m') => 'j F',
			default => 'j',
		};
		return ($from === null ? '' : $start->format($from) . ' to ') . $end->format('j F Y');
	}

	/**
	 * Delete the feed files of a user.
	 */
	public function forget(string $userId): void {
		$dir = $this->dir($userId);
		if ($dir === null || !is_dir($dir)) {
			return;
		}
		foreach (glob($dir . '/*') ?: [] as $path) {
			@unlink($path);
		}
		@rmdir($dir);
	}

	private function dir(string $userId): ?string {
		if (!preg_match('/^[A-Za-z0-9_.@-]+$/D', $userId) || $userId === '.' || $userId === '..') {
			return null;
		}
		return $this->bridge->dir() . '/users/' . $userId;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function clean(mixed $result): ?array {
		if (!is_array($result) || !is_string($result['id'] ?? null) || !preg_match(self::RESULT_ID, $result['id'])) {
			return null;
		}
		$text = static fn (string $key): string => is_string($result[$key] ?? null) ? $result[$key] : '';
		$name = static fn (string $key): string => mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $text($key)) ?? ''), 0, 64);
		$number = static fn (mixed $value): int => is_int($value) && $value >= 0 ? $value : 0;
		return [
			'id' => $result['id'],
			'scope' => $text('scope'),
			'by' => $text('by'),
			'year' => $number($result['year'] ?? null),
			'start' => substr($text('start'), 0, 10),
			'end' => substr($text('end'), 0, 10),
			'place' => $name('place'),
			'people' => $name('people'),
			'photos' => $number($result['photos'] ?? null),
			'open' => ($result['open'] ?? null) === true,
		];
	}
}
