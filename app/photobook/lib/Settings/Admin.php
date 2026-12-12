<?php

declare(strict_types=1);

namespace OCA\Photobook\Settings;

use OCA\Photobook\Service\Bridge;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IDateTimeFormatter;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;

class Admin implements ISettings {
	public function __construct(
		private Bridge $bridge,
		private IURLGenerator $urls,
		private IDateTimeFormatter $dates,
	) {
	}

	public function getForm(): TemplateResponse {
		$status = $this->bridge->status();
		$reports = [];
		foreach ($this->bridge->reports() as $variant => $report) {
			$reports[$variant] = [
				'text' => $report['text'],
				'when' => $this->dates->formatDateTime($report['time']),
			];
		}
		return new TemplateResponse('photobook', 'admin', [
			'status' => $status,
			'when' => $status === null ? '' : $this->dates->formatDateTime($status['time']),
			'stale' => $this->bridge->stale($status),
			'pending' => $this->bridge->pending(),
			'busy' => $this->bridge->busy(),
			'reports' => $reports,
			'year' => (string)((int)date('Y') - 1),
			'action' => $this->urls->linkToRoute('photobook.run.run'),
			'withdraw' => $this->urls->linkToRoute('photobook.run.withdraw'),
		], '');
	}

	public function getSection(): string {
		return 'photobook';
	}

	public function getPriority(): int {
		return 50;
	}
}
