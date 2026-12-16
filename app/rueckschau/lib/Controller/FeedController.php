<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Controller;

use OCA\Rueckschau\Service\ApplyService;
use OCA\Rueckschau\Service\Bridge;
use OCA\Rueckschau\Service\FeedFiles;
use OCA\Rueckschau\Service\FeedService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\NotFoundResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use RuntimeException;

class FeedController extends Controller {
	public const CARDS = 24;
	public const PHOTOS = 60;
	private const RESULT = '[a-z0-9_-]+:[0-9a-z-]+';
	private const VIEW = 'picks|best|delete';

	public function __construct(
		string $appName,
		IRequest $request,
		private FeedService $feed,
		private Bridge $bridge,
		private IURLGenerator $urls,
		private IUserSession $session,
		private IGroupManager $groups,
	) {
		parent::__construct($appName, $request);
	}

	#[FrontpageRoute(verb: 'GET', url: '/feed')]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(string $scope = '', int $page = 1, string $saved = '', int $hid = 0): TemplateResponse {
		$userId = $this->userId();
		$feed = $this->feed->feed($userId);
		$results = $feed['results'] ?? [];
		$scopes = array_count_values(array_column($results, 'scope'));
		ksort($scopes);
		if ($scope !== '') {
			$results = array_values(array_filter($results, static fn (array $result): bool => $result['scope'] === $scope));
		}
		[$page, $pages, $results] = self::page($results, $page, self::CARDS);
		$link = fn (array $query): string => $this->urls->linkToRoute('rueckschau.feed.index', array_filter($query + ['scope' => $scope]));
		return new TemplateResponse('rueckschau', 'feed', [
			'ran' => $feed !== null,
			'taste' => $feed['taste'] ?? false,
			'kept' => ['saved' => $feed['saved'] ?? 0, 'hidden' => $feed['hidden'] ?? 0],
			'scope' => $scope,
			'scopes' => array_map(fn (string $name, int $count): array => [
				'name' => $name, 'count' => $count, 'url' => $link(['scope' => $name]),
			], array_keys($scopes), $scopes),
			'all' => $this->urls->linkToRoute('rueckschau.feed.index'),
			'cards' => array_map(fn (array $result): array => $result + [
				'title' => FeedFiles::title($result),
				'thumb' => $result['cover'] === null ? '' : $this->thumb($result['cover']),
				'links' => array_combine(FeedFiles::VIEWS, array_map(
					fn (string $view): string => $this->urls->linkToRoute('rueckschau.feed.view', ['result' => $result['id'], 'view' => $view]),
					FeedFiles::VIEWS,
				)),
				'action' => $this->urls->linkToRoute('rueckschau.feed.decide', ['result' => $result['id']]),
			], $results),
			'page' => $page,
			'pages' => $pages,
			'previous' => $page > 1 ? $link(['page' => $page - 1]) : '',
			'next' => $page < $pages ? $link(['page' => $page + 1]) : '',
			'saved' => $saved,
			'hid' => $hid === 1,
			'settings' => $this->urls->linkToRoute('settings.PersonalSettings.index', ['section' => 'rueckschau']),
			'years' => $this->groups->isAdmin($userId) && $this->bridge->photoYears() !== [] ? $this->urls->linkToRoute('rueckschau.page.index') : '',
		]);
	}

	#[FrontpageRoute(verb: 'GET', url: '/feed/{result}/{view}', requirements: ['result' => self::RESULT, 'view' => self::VIEW])]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function view(string $result, string $view, int $page = 1, int $done = -1, string $act = '', array $why = []): TemplateResponse|NotFoundResponse {
		$userId = $this->userId();
		$found = $this->feed->result($userId, $result);
		if ($found === null) {
			return new NotFoundResponse();
		}
		[$page, $pages, $ids] = self::page($this->feed->photos($userId, $result, $view), $page, self::PHOTOS);
		$favorites = array_flip($this->feed->favorites($userId));
		$verdicts = $view === 'delete' ? $this->feed->deleteVerdicts($userId, $ids) : [];
		$link = fn (string $v, array $query = []): string => $this->urls->linkToRoute('rueckschau.feed.view', ['result' => $result, 'view' => $v] + $query);
		$refused = [];
		foreach ($why as $key => $count) {
			if (isset(ApplyService::WHY[$key]) && is_scalar($count)) {
				$refused[ApplyService::WHY[$key]] = max(0, (int)$count);
			}
		}
		return new TemplateResponse('rueckschau', 'result', [
			'result' => $found,
			'title' => FeedFiles::title($found),
			'view' => $view,
			'views' => array_map(static fn (string $v): array => [
				'name' => $v, 'count' => $found['views'][$v], 'url' => $link($v),
			], FeedFiles::VIEWS),
			'photos' => array_map(fn (int $id): array => [
				'fileid' => $id,
				'thumb' => $this->thumb($id),
				'favorite' => isset($favorites[$id]),
				'why' => $verdicts[$id] ?? null,
			], $ids),
			'reasons' => ApplyService::WHY,
			'page' => $page,
			'pages' => $pages,
			'previous' => $page > 1 ? $link($view, ['page' => $page - 1]) : '',
			'next' => $page < $pages ? $link($view, ['page' => $page + 1]) : '',
			'action' => $this->urls->linkToRoute('rueckschau.feed.act', ['result' => $result, 'view' => $view]),
			'decide' => $this->urls->linkToRoute('rueckschau.feed.decide', ['result' => $result]),
			'back' => $this->urls->linkToRoute('rueckschau.feed.index'),
			'done' => $done,
			'act' => $act,
			'refused' => $refused,
		]);
	}

	/**
	 * @param int[] $ids
	 */
	#[FrontpageRoute(verb: 'POST', url: '/feed/{result}/{view}', requirements: ['result' => self::RESULT, 'view' => self::VIEW])]
	#[NoAdminRequired]
	public function act(string $result, string $view, string $action = '', array $ids = [], string $album = '', int $page = 1): RedirectResponse|DataResponse|NotFoundResponse {
		$userId = $this->userId();
		if ($this->feed->result($userId, $result) === null) {
			return new NotFoundResponse();
		}
		try {
			$done = $this->feed->act($userId, $result, $view, $action, array_map('intval', array_filter($ids, 'is_scalar')), $album);
		} catch (RuntimeException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return new RedirectResponse($this->urls->linkToRoute('rueckschau.feed.view', [
			'result' => $result, 'view' => $view, 'page' => max(1, $page),
			'act' => $action, 'done' => $done['done'], 'why' => array_count_values($done['refused']),
		]));
	}

	#[FrontpageRoute(verb: 'POST', url: '/feed/{result}', requirements: ['result' => self::RESULT])]
	#[NoAdminRequired]
	public function decide(string $result, string $action = ''): RedirectResponse|DataResponse|NotFoundResponse {
		$userId = $this->userId();
		try {
			if ($action === 'hide') {
				$query = $this->feed->hide($userId, $result) ? ['hid' => 1] : null;
			} elseif ($action === 'save') {
				$saved = $this->feed->save($userId, $result);
				$query = $saved === null ? null : ['saved' => $saved['album']];
			} else {
				return new DataResponse(['message' => 'action must be hide or save'], Http::STATUS_BAD_REQUEST);
			}
		} catch (RuntimeException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return $query === null ? new NotFoundResponse() : new RedirectResponse($this->urls->linkToRoute('rueckschau.feed.index', $query));
	}

	/**
	 * @template T
	 * @param list<T> $items
	 * @return array{int, int, list<T>} the page, the number of pages and the items of the page
	 */
	private static function page(array $items, int $page, int $size): array {
		$pages = max(1, (int)ceil(count($items) / $size));
		$page = min(max(1, $page), $pages);
		return [$page, $pages, array_slice($items, ($page - 1) * $size, $size)];
	}

	private function thumb(int $fileId): string {
		return $this->urls->linkToRoute('core.Preview.getPreviewByFileId', ['fileId' => $fileId, 'x' => 256, 'y' => 256, 'a' => 1]);
	}

	private function userId(): string {
		return $this->session->getUser()->getUID();
	}
}
