<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

class FeedFiles {
	public const VIEWS = ['picks', 'best', 'delete'];
	public const PHOTO_COLUMNS = ['result', 'view', 'rank', 'fileid', 'score'];
	public const PHOTOS_MAX = 64 * 1024 * 1024;
	public const RESULTS_MAX = 1024 * 1024;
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
		if ($dir === null || !is_file($dir . '/results.json') || (int)@filesize($dir . '/results.json') > self::RESULTS_MAX) {
			return null;
		}
		$file = json_decode((string)@file_get_contents($dir . '/results.json'), true);
		if (!is_array($file) || !is_array($file['results'] ?? null) || !array_is_list($file['results'])) {
			return null;
		}
		return array_values(array_filter(array_map(self::clean(...), $file['results'])));
	}

	/**
	 * Read the views of some results in one pass over photos.tsv.
	 *
	 * @param string[] $ids
	 * @return array<string, array<string, list<int>>> by result id, then view: the file ids in rank order
	 */
	public function views(string $userId, array $ids): array {
		$found = array_fill_keys($ids, array_fill_keys(self::VIEWS, []));
		$dir = $this->dir($userId);
		$path = $dir . '/photos.tsv';
		if ($ids === [] || $dir === null || !is_file($path) || (int)@filesize($path) > self::PHOTOS_MAX) {
			return $found;
		}
		$handle = @fopen($path, 'rb');
		if ($handle === false) {
			return $found;
		}
		try {
			if (rtrim((string)fgets($handle), "\n") !== implode("\t", self::PHOTO_COLUMNS)) {
				return $found;
			}
			while (($line = fgets($handle)) !== false) {
				$cells = explode("\t", rtrim($line, "\n"));
				if (count($cells) === 5 && isset($found[$cells[0]][$cells[1]]) && ctype_digit($cells[2]) && ctype_digit($cells[3])) {
					$found[$cells[0]][$cells[1]][(int)$cells[2]] = (int)$cells[3];
				}
			}
		} finally {
			fclose($handle);
		}
		foreach ($found as &$views) {
			foreach ($views as &$files) {
				ksort($files);
				$files = array_values($files);
			}
		}
		return $found;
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
		$place = $result['place'] !== '' ? ' (' . $result['place'] . ')' : '';
		return match ($result['by']) {
			'year' => 'Year ' . $result['key'],
			'trip' => 'Trip ' . $result['start'] . ' to ' . $result['end'] . $place,
			'month' => 'Month ' . $result['key'],
			'place' => ($result['place'] !== '' ? $result['place'] : 'Place') . ' ' . $result['year'],
			default => $result['id'],
		};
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
		$number = static fn (mixed $value): int => is_int($value) && $value >= 0 ? $value : 0;
		$views = is_array($result['views'] ?? null) ? $result['views'] : [];
		return [
			'id' => $result['id'],
			'scope' => $text('scope'),
			'by' => $text('by'),
			'year' => $number($result['year'] ?? null),
			'key' => $text('key'),
			'start' => substr($text('start'), 0, 10),
			'end' => substr($text('end'), 0, 10),
			'place' => mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $text('place')) ?? ''), 0, 64),
			'photos' => $number($result['photos'] ?? null),
			'favorites' => $number($result['favorites'] ?? null),
			'score' => $text('score'),
			'cover' => is_int($result['cover'] ?? null) ? $result['cover'] : null,
			'views' => array_combine(self::VIEWS, array_map(static fn (string $v): int => $number($views[$v] ?? null), self::VIEWS)),
		];
	}
}
