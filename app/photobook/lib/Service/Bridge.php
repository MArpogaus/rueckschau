<?php

declare(strict_types=1);

namespace OCA\Photobook\Service;

use InvalidArgumentException;
use OCP\IConfig;
use RuntimeException;

class Bridge {
	public const TARGET = '/^(?:[0-9]{4}|evaluate)$/';
	public const STATES = ['running', 'ranked', 'done', 'failed'];
	public const STALE = 37 * 3600;

	public function __construct(
		private IConfig $config,
	) {
	}

	public function dir(): string {
		$data = rtrim($this->config->getSystemValueString('datadirectory'), '/');
		$instance = $this->config->getSystemValueString('instanceid');
		return $data . '/appdata_' . $instance . '/photobook';
	}

	public function status(): ?array {
		$raw = @file_get_contents($this->dir() . '/status.json');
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
			'detail' => (string)($status['detail'] ?? ''),
		];
	}

	public function pending(): ?string {
		$raw = @file_get_contents($this->dir() . '/request');
		return $raw === false ? null : trim($raw);
	}

	public function busy(): bool {
		$status = $this->status();
		return $this->pending() !== null
			|| ($status !== null && $status['state'] === 'running' && $status['time'] > time() - self::STALE);
	}

	public function reports(): array {
		$reports = [];
		foreach (glob($this->dir() . '/report-*.txt') ?: [] as $path) {
			$reports[substr(basename($path, '.txt'), 7)] = (string)file_get_contents($path);
		}
		ksort($reports);
		return $reports;
	}

	public function request(string $target): void {
		if (!preg_match(self::TARGET, $target)) {
			throw new InvalidArgumentException('target must be a year or evaluate');
		}
		$dir = $this->dir();
		if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
			throw new RuntimeException('cannot create ' . $dir);
		}
		if ($this->busy()) {
			throw new RuntimeException('a run is requested or running');
		}
		if (file_put_contents($dir . '/request.tmp', $target . "\n") === false
			|| !rename($dir . '/request.tmp', $dir . '/request')) {
			throw new RuntimeException('cannot write the request');
		}
	}
}
