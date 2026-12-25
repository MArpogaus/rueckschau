<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Controller;

use OCA\Rueckschau\Service\FileActions;
use OCA\Rueckschau\Service\FeedSettings;
use OCA\Rueckschau\Service\ScopeRules;
use OCA\Rueckschau\Settings\Personal;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserSession;

class SettingsController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private FeedSettings $settings,
		private IUserSession $session,
		private ISession $store,
		private IURLGenerator $urls,
		private FileActions $actions,
	) {
		parent::__construct($appName, $request);
	}

	#[FrontpageRoute(verb: 'POST', url: '/settings')]
	#[NoAdminRequired]
	public function save(string $on = ''): RedirectResponse {
		$content = ScopeRules::fromForm($this->request->getParams());
		$errors = $this->settings->save($this->session->getUser()->getUID(), $on === '1', $content);
		$this->store->set(Personal::DRAFT, [
			'on' => $on === '1',
			'scopes' => $content['scopes'],
			'people' => $content['people'],
			'errors' => $errors,
			'saved' => $errors === [],
		]);
		return new RedirectResponse($this->urls->linkToRoute('settings.PersonalSettings.index', ['section' => 'rueckschau']));
	}

	#[FrontpageRoute(verb: 'POST', url: '/protected')]
	public function protect(string $folders = ''): RedirectResponse {
		$this->actions->setProtectedFolders($folders);
		return new RedirectResponse($this->urls->linkToRoute('settings.AdminSettings.index', ['section' => 'rueckschau']));
	}
}
