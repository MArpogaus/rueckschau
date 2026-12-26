<?php

declare(strict_types=1);

namespace OCA\Rueckschau\TaskProcessing;

/**
 * The provider of the faces for Recognize. The command rueckschau:faces
 * answers the waiting tasks each night, so there is nothing to process here.
 */
class FaceProvider extends Provider {
	public const TYPE = 'recognize:image:facerecognition';

	public function getId(): string {
		return 'rueckschau:faces';
	}

	public function getTaskTypeId(): string {
		return self::TYPE;
	}

	public function getExpectedRuntime(): int {
		return 24 * 3600;
	}
}
