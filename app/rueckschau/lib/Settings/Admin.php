<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Settings;

use OCA\Rueckschau\Service\ApplyService;
use OCA\Rueckschau\Service\Bridge;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IDateTimeFormatter;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;

class Admin implements ISettings {
	public function __construct(
		private Bridge $bridge,
		private ApplyService $service,
		private IURLGenerator $urls,
		private IDateTimeFormatter $dates,
	) {
	}

	public function getForm(): TemplateResponse {
		$dated = fn (array $texts): array => array_map(fn (array $text): array => [
			'text' => $text['text'],
			'when' => $this->dates->formatDateTime($text['time']),
		], $texts);
		return new TemplateResponse('rueckschau', 'admin', [
			'statuses' => array_map(fn (array $status): array => [
				'status' => $status,
				'when' => $this->dates->formatDateTime($status['time']),
				'stale' => $this->bridge->stale($status),
			], $this->bridge->statuses()),
			'pending' => $this->bridge->pending(),
			'busy' => $this->bridge->busy(),
			'reports' => $dated($this->bridge->reports()),
			'trips' => $dated($this->bridge->trips()),
			'year' => (string)((int)date('Y') - 1),
			'action' => $this->urls->linkToRoute('rueckschau.run.run'),
			'protected' => implode("\n", $this->service->protectedFolders()),
			'protect' => $this->urls->linkToRoute('rueckschau.run.protect'),
			'withdraw' => $this->urls->linkToRoute('rueckschau.run.withdraw'),
		], '');
	}

	public function getSection(): string {
		return 'rueckschau';
	}

	public function getPriority(): int {
		return 50;
	}
}
