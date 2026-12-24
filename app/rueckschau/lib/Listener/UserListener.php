<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Listener;

use OCA\Rueckschau\Service\Decisions;
use OCA\Rueckschau\Service\FeedFiles;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserCreatedEvent;
use OCP\User\Events\UserDeletedEvent;

/**
 * Delete the decisions and the feed files of a user id when Nextcloud
 * deletes or makes its account, so that a new account never sees them.
 *
 * @template-implements IEventListener<UserCreatedEvent|UserDeletedEvent>
 */
class UserListener implements IEventListener {
	public function __construct(
		private Decisions $decisions,
		private FeedFiles $files,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof UserCreatedEvent || $event instanceof UserDeletedEvent) {
			$this->decisions->forget($event->getUser()->getUID());
			$this->files->forget($event->getUser()->getUID());
		}
	}
}
