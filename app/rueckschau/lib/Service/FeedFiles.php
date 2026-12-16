<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

class FeedFiles {
	public const VIEWS = ['picks', 'best', 'delete'];
	public const PHOTO_COLUMNS = ['result', 'view', 'rank', 'fileid', 'score'];
	public const PHOTOS_MAX = 64 * 1024 * 1024;
	public const RESULTS_MAX = 1024 * 1024;
	public const RESULT_ID = '/^(?=.{3,120}$)[a-z0-9_-]+:[0-9a-z-]+$/D';

	public function __construct(
		private Bridge $bridge,
	) {
	}

	/**
	 * @return array{taste: bool, scopes: list<array<string, mixed>>, results: list<array<string, mixed>>}|null
	 *   the results of the last run of the user; null without a valid file
	 */
	public function results(string $userId): ?array {
		$dir = $this->dir($userId);
		$path = $dir . '/results.json';
		if ($dir === null || !is_file($path) || (int)@filesize($path) > self::RESULTS_MAX) {
			return null;
		}
		$file = json_decode((string)@file_get_contents($path), true);
		if (!is_array($file) || !is_array($file['results'] ?? null) || !array_is_list($file['results'])) {
			return null;
		}
		$results = [];
		foreach ($file['results'] as $result) {
			$clean = self::clean($result);
			if ($clean !== null) {
				$results[] = $clean;
			}
		}
		$scopes = is_array($file['scopes'] ?? null) && array_is_list($file['scopes']) ? $file['scopes'] : [];
		return ['taste' => ($file['taste'] ?? false) === true, 'scopes' => $scopes, 'results' => $results];
	}

	/**
	 * @return array<string, mixed>|null the result with this id
	 */
	public function result(string $userId, string $id): ?array {
		foreach ($this->results($userId)['results'] ?? [] as $result) {
			if ($result['id'] === $id) {
				return $result;
			}
		}
		return null;
	}

	/**
	 * @return list<array{fileid: int, rank: int, score: float}>|null the photos of one view, best first
	 */
	public function photos(string $userId, string $id, string $view): ?array {
		$dir = $this->dir($userId);
		$path = $dir . '/photos.tsv';
		if ($dir === null || !in_array($view, self::VIEWS, true) || !is_file($path) || (int)@filesize($path) > self::PHOTOS_MAX) {
			return null;
		}
		$handle = @fopen($path, 'rb');
		if ($handle === false) {
			return null;
		}
		try {
			if (rtrim((string)fgets($handle), "\n") !== implode("\t", self::PHOTO_COLUMNS)) {
				return null;
			}
			$prefix = $id . "\t" . $view . "\t";
			$rows = [];
			while (($line = fgets($handle)) !== false) {
				if (!str_starts_with($line, $prefix)) {
					continue;
				}
				$cells = explode("\t", rtrim($line, "\n"));
				if (count($cells) === 5 && ctype_digit($cells[2]) && ctype_digit($cells[3]) && is_numeric($cells[4])) {
					$rows[] = ['fileid' => (int)$cells[3], 'rank' => (int)$cells[2], 'score' => (float)$cells[4]];
				}
			}
		} finally {
			fclose($handle);
		}
		usort($rows, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);
		return $rows;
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
