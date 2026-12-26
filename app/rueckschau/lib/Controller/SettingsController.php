<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Controller;

use OCA\Rueckschau\Service\FeedSettings;
use OCA\Rueckschau\Service\Folders;
use OCA\Rueckschau\Service\ScopeRules;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;

class SettingsController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private FeedSettings $settings,
		private IUserSession $session,
		private IURLGenerator $urls,
		private Folders $folders,
	) {
		parent::__construct($appName, $request);
	}

	#[FrontpageRoute(verb: 'POST', url: '/settings')]
	#[NoAdminRequired]
	public function save(string $on = '', string $taste = '', string $uncertain = ''): JSONResponse {
		$content = ScopeRules::fromForm($this->request->getParams());
		$userId = $this->session->getUser()->getUID();
		$errors = $this->settings->save($userId, $on === '1', $content);
		if ($errors === []) {
			$this->settings->setViews($userId, $taste === '1', $uncertain === '1');
		}
		return new JSONResponse(['errors' => $errors], $errors === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	/**
	 * Choose the folders of the views of the library.
	 */
	#[FrontpageRoute(verb: 'POST', url: '/folders')]
	#[NoAdminRequired]
	public function narrow(string $folders = ''): JSONResponse {
		$wrong = $this->folders->choose($this->session->getUser()->getUID(), $folders);
		return new JSONResponse($wrong === [] ? [] : ['error' => 'No such folder: ' . implode(', ', $wrong)]);
	}

	#[FrontpageRoute(verb: 'POST', url: '/protected')]
	public function protect(string $folders = ''): RedirectResponse {
		$this->folders->set($folders);
		return new RedirectResponse($this->urls->linkToRoute('settings.AdminSettings.index', ['section' => 'rueckschau']));
	}
}
