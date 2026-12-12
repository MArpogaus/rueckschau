<?php

declare(strict_types=1);

namespace OCA\Photobook\Settings;

use OCP\IURLGenerator;
use OCP\Settings\IIconSection;

class Section implements IIconSection {
	public function __construct(
		private IURLGenerator $urls,
	) {
	}

	public function getID(): string {
		return 'photobook';
	}

	public function getName(): string {
		return 'Photobook';
	}

	public function getPriority(): int {
		return 80;
	}

	public function getIcon(): string {
		return $this->urls->imagePath('photobook', 'app-dark.svg');
	}
}
