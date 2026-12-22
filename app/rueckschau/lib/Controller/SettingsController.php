<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Controller;

use OCA\Rueckschau\Service\ApplyService;
use OCA\Rueckschau\Service\FeedSettings;
use OCA\Rueckschau\Service\ScopeRules;
use OCA\Rueckschau\Settings\Personal;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserSession;
use RuntimeException;

class SettingsController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private FeedSettings $settings,
		private IUserSession $session,
		private ISession $store,
		private IURLGenerator $urls,
		private ApplyService $service,
	) {
		parent::__construct($appName, $request);
	}

	#[FrontpageRoute(verb: 'POST', url: '/settings')]
	#[NoAdminRequired]
	public function save(string $on = ''): RedirectResponse {
		$form = $this->request->getParams();
		$content = ScopeRules::fromForm($form);
		$errors = $this->settings->save($this->session->getUser()->getUID(), $on === '1', $content);
		$text = static fn (string $key): string => is_string($form[$key] ?? null) ? trim($form[$key]) : '';
		$this->store->set(Personal::DRAFT, [
			'on' => $on === '1',
			'scopes' => $content['scopes'],
			'book_years' => $text('book_years'),
			'assisted_years' => $text('assisted_years'),
			'errors' => $errors,
			'saved' => $errors === [],
		]);
		return new RedirectResponse($this->urls->linkToRoute('settings.PersonalSettings.index', ['section' => 'rueckschau']));
	}

	#[FrontpageRoute(verb: 'POST', url: '/protected')]
	public function protect(string $folders = ''): RedirectResponse|DataResponse {
		try {
			$this->service->setProtectedFolders($folders);
		} catch (RuntimeException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return new RedirectResponse($this->urls->linkToRoute('settings.AdminSettings.index', ['section' => 'rueckschau']));
	}
}
