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
		$status = $this->bridge->status();
		return new TemplateResponse('rueckschau', 'admin', [
			'status' => $status,
			'when' => $status === null ? '' : $this->dates->formatDateTime($status['time']),
			'stale' => $status !== null && $this->bridge->stale($status),
			'protected' => implode("\n", $this->service->protectedFolders()),
			'protect' => $this->urls->linkToRoute('rueckschau.settings.protect'),
		], '');
	}

	public function getSection(): string {
		return 'rueckschau';
	}

	public function getPriority(): int {
		return 50;
	}
}
