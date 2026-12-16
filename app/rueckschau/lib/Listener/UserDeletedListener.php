<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Listener;

use OCA\Rueckschau\Service\Decisions;
use OCA\Rueckschau\Service\FeedFiles;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/**
 * @template-implements IEventListener<UserDeletedEvent>
 */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private Decisions $decisions,
		private FeedFiles $files,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof UserDeletedEvent) {
			$this->decisions->forget($event->getUser()->getUID());
			$this->files->forget($event->getUser()->getUID());
		}
	}
}
