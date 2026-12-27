<?php

declare(strict_types=1);

namespace OCA\Rueckschau\TaskProcessing;

use OCA\Recognize\Classifiers\Images\ImagenetClassifier;
use OCA\Recognize\Db\QueueFile;
use OCP\App\IAppManager;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\File;
use OCP\Server;
use OCP\TaskProcessing\ISynchronousProvider;
use Psr\Container\ContainerInterface;

/**
 * Pass the object tags back to the model that Recognize has built in.
 * Recognize has one switch for the providers of faces and objects. The model
 * sets the tags itself, so the answer has none. It is no public interface, so
 * the app names the versions of Recognize that it fits.
 */
class ObjectProvider extends Provider implements ISynchronousProvider {
	private const VERSIONS = '/^13\.2\./';

	public function __construct(
		private ContainerInterface $container,
		private IUserMountCache $mounts,
	) {
	}

	public static function fits(): bool {
		return preg_match(self::VERSIONS, Server::get(IAppManager::class)->getAppVersion('recognize')) === 1;
	}

	public function getId(): string {
		return 'rueckschau:objects';
	}

	public function getTaskTypeId(): string {
		return 'recognize:image:classification';
	}

	public function getExpectedRuntime(): int {
		return 600;
	}

	public function process(?string $userId, array $input, callable $reportProgress): array {
		$model = $this->container->get(ImagenetClassifier::class);
		$model->setMaxExecutionTime(0);
		$model->classify(array_values(array_filter(array_map($this->queued(...), $input['input']))));
		return ['output' => array_fill(0, count($input['input']), '')];
	}

	private function queued(File $file): ?QueueFile {
		$mount = $this->mounts->getMountsForFileId($file->getId())[0] ?? null;
		if ($mount === null) {
			return null;
		}
		$queued = new QueueFile();
		$queued->setFileId($file->getId());
		$queued->setStorageId($mount->getStorageId());
		$queued->setRootId($mount->getRootId());
		$queued->setUpdate(false);
		return $queued;
	}
}
