<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use RuntimeException;

class FeedException extends RuntimeException {
	public const WHY = [
		'album_name' => 'the album needs a name',
		'no_photo' => 'there is no photo to add: an album takes only photos that you own',
		'photos_off' => 'the Photos app must be enabled for the user',
		'favorites' => 'the favorites cannot be read',
		'trash_view' => 'only the view Weak shots moves photos to the trash',
		'trash_runs' => 'your last move to the trash was still running, so this click did nothing',
		'action' => 'the action is unknown',
		'gone' => 'this collection changed or is no longer in Rückschau',
		'open' => 'this collection still grows, so you can save, hide or extend it later',
	];

	public function __construct(
		public readonly string $why,
	) {
		parent::__construct(self::WHY[$why]);
	}
}
