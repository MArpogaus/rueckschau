<?php

declare(strict_types=1);

namespace OCA\Rueckschau\TaskProcessing;

use OCP\TaskProcessing\IProvider;

/**
 * What both providers for Recognize share: no option and no default.
 */
abstract class Provider implements IProvider {
	public function getName(): string {
		return 'Rückschau';
	}

	public function getOptionalInputShape(): array {
		return [];
	}

	public function getOptionalOutputShape(): array {
		return [];
	}

	public function getInputShapeEnumValues(): array {
		return [];
	}

	public function getInputShapeDefaults(): array {
		return [];
	}

	public function getOptionalInputShapeEnumValues(): array {
		return [];
	}

	public function getOptionalInputShapeDefaults(): array {
		return [];
	}

	public function getOutputShapeEnumValues(): array {
		return [];
	}

	public function getOptionalOutputShapeEnumValues(): array {
		return [];
	}
}
