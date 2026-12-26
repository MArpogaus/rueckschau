<?php

declare(strict_types=1);

namespace OCA\Rueckschau\AppInfo;

use OCA\Rueckschau\Listener\UserListener;
use OCA\Rueckschau\TaskProcessing\FaceProvider;
use OCA\Rueckschau\TaskProcessing\ObjectProvider;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\User\Events\UserCreatedEvent;
use OCP\User\Events\UserDeletedEvent;

class Application extends App implements IBootstrap {
	public const APP_ID = 'rueckschau';

	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(UserCreatedEvent::class, UserListener::class);
		$context->registerEventListener(UserDeletedEvent::class, UserListener::class);
		if (ObjectProvider::fits()) {
			$context->registerTaskProcessingProvider(FaceProvider::class);
			$context->registerTaskProcessingProvider(ObjectProvider::class);
		}
	}

	public function boot(IBootContext $context): void {
	}
}
