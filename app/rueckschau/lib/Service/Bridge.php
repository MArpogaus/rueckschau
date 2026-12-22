<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use InvalidArgumentException;
use OCP\IConfig;
use RuntimeException;

class Bridge {
	public const TARGET = '/^(?:[0-9]{4}|evaluate|feed)$/';
	public const REQUEST = '/^(?:[0-9]{4}|evaluate)$/';
	public const STATES = ['running', 'ranked', 'done', 'failed'];
	public const STALE = 37 * 3600;
	public const PHOTO_COLUMNS = ['fileid', 'event', 'trip', 'moment', 'motive', 'scene', 'score', 'slot', 'reason'];
	public const PHOTOS_MAX = 4 * 1024 * 1024;
	public const COPY_COLUMNS = ['group', 'fileid', 'keeper', 'cos', 'w', 'h'];
	public const COPIES_MAX = 4 * 1024 * 1024;
	public const TEXT_MAX = 1024 * 1024;

	public function __construct(
		private IConfig $config,
	) {
	}

	public const STATUS_FILES = ['status.json', 'status-feed.json'];

	public function dir(): string {
		$data = rtrim($this->config->getSystemValueString('datadirectory'), '/');
		$instance = $this->config->getSystemValueString('instanceid');
		return $data . '/appdata_' . $instance . '/rueckschau';
	}

	/**
	 * The status of the last year run or backtest, then that of the last
	 * feed run, each when it exists.
	 *
	 * @return list<array{target: string, state: string, time: int, detail: string}>
	 */
	public function statuses(): array {
		return array_values(array_filter(array_map(fn (string $name): ?array => $this->status($name), self::STATUS_FILES)));
	}

	public function status(string $name): ?array {
		$raw = @file_get_contents($this->dir() . '/' . $name);
		$status = $raw === false ? null : json_decode($raw, true);
		if (!is_array($status)
			|| !is_string($status['target'] ?? null)
			|| !preg_match(self::TARGET, $status['target'])
			|| !in_array($status['state'] ?? null, self::STATES, true)) {
			return null;
		}
		return [
			'target' => $status['target'],
			'state' => $status['state'],
			'time' => (int)($status['time'] ?? 0),
			'detail' => is_string($status['detail'] ?? null) ? $status['detail'] : '',
		];
	}

	public function pending(): ?string {
		$raw = @file_get_contents($this->dir() . '/request');
		return $raw === false ? null : trim($raw);
	}

	public function working(?array $status): bool {
		return $status !== null && in_array($status['state'], ['running', 'ranked'], true);
	}

	public function stale(?array $status): bool {
		return $this->working($status) && $status['time'] <= time() - self::STALE;
	}

	public function busy(): bool {
		$active = array_filter($this->statuses(), fn (array $status): bool => $this->working($status) && !$this->stale($status));
		return $this->pending() !== null || $active !== [];
	}

	public function reports(): array {
		$reports = $this->texts('report-');
		ksort($reports);
		return $reports;
	}

	public function trips(): array {
		$trips = $this->texts('trips-');
		krsort($trips);
		return $trips;
	}

	/**
	 * @return list<string> the years that have a photos file, newest first
	 */
	public function photoYears(): array {
		$years = [];
		foreach (glob($this->dir() . '/photos-[0-9][0-9][0-9][0-9].tsv') ?: [] as $path) {
			$years[] = substr(basename($path), 7, 4);
		}
		rsort($years);
		return $years;
	}

	/**
	 * @return list<array{fileid: int, event: string, trip: string, moment: string, motive: string, scene: string, score: float, slot: string, reason: string}>|null
	 *   null when the year has no valid file
	 */
	public function photos(string $year): ?array {
		return $this->photoTable('photos', $year);
	}

	/**
	 * @return list<array{fileid: int, event: string, trip: string, moment: string, motive: string, scene: string, score: float, slot: string, reason: string}>|null
	 *   the rows of the trips collection; null when the year has no valid file
	 */
	public function tripPhotos(string $year): ?array {
		return $this->photoTable('tripphotos', $year);
	}

	/**
	 * @return list<array{fileid: int, event: string, trip: string, moment: string, motive: string, scene: string, score: float, slot: string, reason: string}>|null
	 */
	private function photoTable(string $prefix, string $year): ?array {
		if (!preg_match('/^[0-9]{4}$/D', $year)) {
			return null;
		}
		$path = $this->dir() . '/' . $prefix . '-' . $year . '.tsv';
		if (!self::fits($path, self::PHOTOS_MAX)) {
			return null;
		}
		$lines = @file($path, FILE_IGNORE_NEW_LINES);
		if ($lines === false || array_shift($lines) !== implode("\t", self::PHOTO_COLUMNS)) {
			return null;
		}
		$rows = [];
		foreach ($lines as $line) {
			$cells = explode("\t", $line);
			if (count($cells) !== count(self::PHOTO_COLUMNS) || !ctype_digit($cells[0]) || !is_numeric($cells[6]) || !is_finite((float)$cells[6])) {
				continue;
			}
			$row = array_combine(self::PHOTO_COLUMNS, $cells);
			$row['fileid'] = (int)$row['fileid'];
			$row['score'] = (float)$row['score'];
			$rows[] = $row;
		}
		return $rows;
	}

	public function copiesTime(string $year): int {
		return (int)@filemtime($this->dir() . '/copies-' . $year . '.tsv');
	}

	/**
	 * @return array<int, array{keeper: array{fileid: int, w: int, h: int}, members: list<array{fileid: int, cos: float, w: int, h: int}>}>|null
	 *   the groups of strict copies of the year by group id, null when the year has no valid file
	 */
	public function copies(string $year): ?array {
		if (!preg_match('/^[0-9]{4}$/D', $year)) {
			return null;
		}
		$path = $this->dir() . '/copies-' . $year . '.tsv';
		if (!self::fits($path, self::COPIES_MAX)) {
			return null;
		}
		$lines = @file($path, FILE_IGNORE_NEW_LINES);
		if ($lines === false || array_shift($lines) !== implode("\t", self::COPY_COLUMNS)) {
			return null;
		}
		$groups = [];
		foreach ($lines as $line) {
			$cells = explode("\t", $line);
			if (count($cells) !== count(self::COPY_COLUMNS)
				|| !ctype_digit($cells[0]) || !ctype_digit($cells[1]) || !in_array($cells[2], ['0', '1'], true)
				|| !is_numeric($cells[3]) || !is_finite((float)$cells[3]) || !ctype_digit($cells[4]) || !ctype_digit($cells[5])) {
				continue;
			}
			$row = ['fileid' => (int)$cells[1], 'cos' => (float)$cells[3], 'w' => (int)$cells[4], 'h' => (int)$cells[5]];
			if ($cells[2] === '1') {
				$groups[(int)$cells[0]]['keeper'] = $row;
			} else {
				$groups[(int)$cells[0]]['members'][] = $row;
			}
		}
		return array_filter($groups, static fn (array $group): bool => isset($group['keeper'], $group['members']));
	}

	/**
	 * @return list<array{start: string, end: string, place: string}>|null
	 *   the trips of the year, null when the year has no valid summary
	 */
	public function summary(string $year): ?array {
		if (!preg_match('/^[0-9]{4}$/D', $year)) {
			return null;
		}
		$path = $this->dir() . '/summary-' . $year . '.json';
		if (!self::fits($path, self::TEXT_MAX)) {
			return null;
		}
		$summary = json_decode((string)@file_get_contents($path), true);
		if (!is_array($summary) || !is_array($summary['trips'] ?? null) || !array_is_list($summary['trips'])) {
			return null;
		}
		$trips = [];
		foreach ($summary['trips'] as $trip) {
			$trips[] = [
				'start' => is_string($trip['start'] ?? null) ? $trip['start'] : '',
				'end' => is_string($trip['end'] ?? null) ? $trip['end'] : '',
				'place' => is_string($trip['place'] ?? null) ? $trip['place'] : '',
			];
		}
		return $trips;
	}

	private static function fits(string $path, int $max): bool {
		return is_file($path) && (int)@filesize($path) <= $max;
	}

	private function texts(string $prefix): array {
		$texts = [];
		foreach (glob($this->dir() . '/' . $prefix . '*.txt') ?: [] as $path) {
			if (!self::fits($path, self::TEXT_MAX)) {
				continue;
			}
			$texts[substr(basename($path, '.txt'), strlen($prefix))] = [
				'text' => (string)file_get_contents($path),
				'time' => (int)filemtime($path),
			];
		}
		return $texts;
	}

	public function request(string $target): void {
		if (!preg_match(self::REQUEST, $target)) {
			throw new InvalidArgumentException('target must be a year or evaluate');
		}
		$dir = $this->dir();
		if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
			throw new RuntimeException('cannot create ' . $dir);
		}
		if ($this->busy()) {
			throw new BusyException('a run is requested or running');
		}
		$tmp = @tempnam($dir, 'request.');
		if ($tmp === false) {
			throw new RuntimeException('cannot write in ' . $dir);
		}
		try {
			if (realpath(dirname($tmp)) !== realpath($dir)
				|| file_put_contents($tmp, $target . "\n") === false) {
				throw new RuntimeException('cannot write in ' . $dir);
			}
			if (!@link($tmp, $dir . '/request')) {
				if (!file_exists($dir . '/request')) {
					throw new RuntimeException('cannot link the request in ' . $dir);
				}
				throw new BusyException('a run is requested or running');
			}
		} finally {
			unlink($tmp);
		}
	}

	public function withdraw(): void {
		$path = $this->dir() . '/request';
		if (is_file($path) && !unlink($path) && is_file($path)) {
			throw new RuntimeException('cannot withdraw the request');
		}
	}
}
