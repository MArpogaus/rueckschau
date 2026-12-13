<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Controller;

use InvalidArgumentException;
use OCA\Rueckschau\Service\ApplyService;
use OCA\Rueckschau\Service\Bridge;
use OCA\Rueckschau\Service\BusyException;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use RuntimeException;

class RunController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private Bridge $bridge,
		private ApplyService $service,
		private IURLGenerator $urls,
	) {
		parent::__construct($appName, $request);
	}

	#[FrontpageRoute(verb: 'POST', url: '/run')]
	public function run(string $target = ''): RedirectResponse|DataResponse {
		try {
			$this->bridge->request($target);
		} catch (InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (BusyException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		} catch (RuntimeException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		return $this->back();
	}

	#[FrontpageRoute(verb: 'POST', url: '/withdraw')]
	public function withdraw(): RedirectResponse|DataResponse {
		try {
			$this->bridge->withdraw();
		} catch (RuntimeException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		return $this->back();
	}

	#[FrontpageRoute(verb: 'POST', url: '/protected')]
	public function protect(string $folders = ''): RedirectResponse|DataResponse {
		try {
			$this->service->setProtectedFolders($folders);
		} catch (RuntimeException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return $this->back();
	}

	private function back(): RedirectResponse {
		return new RedirectResponse(
			$this->urls->linkToRoute('settings.AdminSettings.index', ['section' => 'rueckschau'])
		);
	}
}
