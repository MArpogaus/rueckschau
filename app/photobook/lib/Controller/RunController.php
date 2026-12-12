<?php

declare(strict_types=1);

namespace OCA\Photobook\Controller;

use InvalidArgumentException;
use OCA\Photobook\Service\Bridge;
use OCA\Photobook\Service\BusyException;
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

	private function back(): RedirectResponse {
		return new RedirectResponse(
			$this->urls->linkToRoute('settings.AdminSettings.index', ['section' => 'photobook'])
		);
	}
}
