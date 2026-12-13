<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Settings;

use OCP\IURLGenerator;
use OCP\Settings\IIconSection;

class Section implements IIconSection {
	public function __construct(
		private IURLGenerator $urls,
	) {
	}

	public function getID(): string {
		return 'rueckschau';
	}

	public function getName(): string {
		return 'Rückschau';
	}

	public function getPriority(): int {
		return 80;
	}

	public function getIcon(): string {
		return $this->urls->imagePath('rueckschau', 'app-dark.svg');
	}
}
