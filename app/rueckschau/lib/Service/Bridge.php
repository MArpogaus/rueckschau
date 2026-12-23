<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCP\IConfig;

class Bridge {
	public const STATES = ['running', 'done', 'failed'];
	public const STALE = 37 * 3600;
	public const STATUS = 'status-feed.json';

	public function __construct(
		private IConfig $config,
	) {
	}

	public function dir(): string {
		$data = rtrim($this->config->getSystemValueString('datadirectory'), '/');
		$instance = $this->config->getSystemValueString('instanceid');
		return $data . '/appdata_' . $instance . '/rueckschau';
	}

	/**
	 * @return array{state: string, time: int, detail: string}|null
	 *   the status of the last feed run, null when no valid status exists
	 */
	public function status(): ?array {
		$raw = @file_get_contents($this->dir() . '/' . self::STATUS);
		$status = $raw === false ? null : json_decode($raw, true);
		if (!is_array($status) || !in_array($status['state'] ?? null, self::STATES, true)) {
			return null;
		}
		return [
			'state' => $status['state'],
			'time' => (int)($status['time'] ?? 0),
			'detail' => is_string($status['detail'] ?? null) ? $status['detail'] : '',
		];
	}

	/**
	 * A running status older than the run limit plus 1 h is stale: the host
	 * stopped the run without a report, for example after a power loss.
	 */
	public function stale(array $status): bool {
		return $status['state'] === 'running' && $status['time'] <= time() - self::STALE;
	}
}
