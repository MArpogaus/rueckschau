<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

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
		return $data . '/appdata_' . $instance . '/rueckschau';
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
		$status = $this->status();
		return $this->pending() !== null || ($this->working($status) && !$this->stale($status));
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

	private function texts(string $prefix): array {
		$texts = [];
		foreach (glob($this->dir() . '/' . $prefix . '*.txt') ?: [] as $path) {
			$texts[substr(basename($path, '.txt'), strlen($prefix))] = [
				'text' => (string)file_get_contents($path),
				'time' => (int)filemtime($path),
			];
		}
		return $texts;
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
