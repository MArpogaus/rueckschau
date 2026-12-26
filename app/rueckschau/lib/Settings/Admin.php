<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Settings;

use OCA\Rueckschau\Service\Folders;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;

class Admin implements ISettings {
	public function __construct(
		private Folders $folders,
		private IURLGenerator $urls,
	) {
	}

	public function getForm(): TemplateResponse {
		return new TemplateResponse('rueckschau', 'admin', [
			'protected' => implode("\n", $this->folders->all()),
			'unknown' => $this->folders->unknown(),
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
