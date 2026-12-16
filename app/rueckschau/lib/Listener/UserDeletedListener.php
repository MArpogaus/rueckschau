<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Listener;

use OCA\Rueckschau\Service\Decisions;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/**
 * @template-implements IEventListener<UserDeletedEvent>
 */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private Decisions $decisions,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof UserDeletedEvent) {
			$this->decisions->forget($event->getUser()->getUID());
		}
	}
}
