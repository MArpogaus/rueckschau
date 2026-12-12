<?php

declare(strict_types=1);

namespace OCA\Photobook\Controller;

use InvalidArgumentException;
use OCA\Photobook\Service\Bridge;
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
		} catch (RuntimeException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		}
		return new RedirectResponse(
			$this->urls->linkToRoute('settings.AdminSettings.index', ['section' => 'photobook'])
		);
	}
}
