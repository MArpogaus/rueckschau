<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Controller;

use OCA\Rueckschau\Service\FileActions;
use OCA\Rueckschau\Service\Decisions;
use OCA\Rueckschau\Service\FeedException;
use OCA\Rueckschau\Service\FeedFiles;
use OCA\Rueckschau\Service\FeedService;
use OCA\Rueckschau\Service\FeedSettings;
use OCA\Viewer\Event\LoadViewer;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;

class FeedController extends Controller {
	public const CARDS = 24;
	public const PHOTOS = 60;
	private const RESULT = '[a-z0-9_-]+:[0-9a-z-]+';
	private const VIEW = 'picks|best|delete';

	public function __construct(
		string $appName,
		IRequest $request,
		private FeedService $feed,
		private FeedSettings $settings,
		private IURLGenerator $urls,
		private IUserSession $session,
		private IEventDispatcher $events,
	) {
		parent::__construct($appName, $request);
	}

	#[FrontpageRoute(verb: 'GET', url: '/feed')]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(string $scope = '', int $page = 1, string $saved = '', string $hid = '', string $undone = '', string $error = ''): TemplateResponse {
		$userId = $this->userId();
		$feed = $this->feed->feed($userId);
		$results = $feed['results'] ?? [];
		$scopes = array_count_values(array_column($results, 'scope'));
		ksort($scopes);
		if ($scope !== '') {
			$results = array_values(array_filter($results, static fn (array $result): bool => $result['scope'] === $scope));
		}
		[$page, $pages, $results] = self::page($results, $page, self::CARDS);
		$views = $this->feed->views($userId, array_column($results, 'id'));
		$link = fn (array $query): string => $this->urls->linkToRoute('rueckschau.feed.index', array_filter($query + ['scope' => $scope]));
		return new TemplateResponse('rueckschau', 'feed', [
			'ran' => $feed !== null,
			'on' => $this->settings->on($userId),
			'kept' => ['saved' => $feed['saved'] ?? 0, 'hidden' => $feed['hidden'] ?? 0],
			'notice' => $this->notice($userId, $saved, $hid),
			'undone' => in_array($undone, ['saved', 'hidden'], true) ? $undone : '',
			'error' => FeedException::WHY[$error] ?? '',
			'scope' => $scope,
			'scopes' => array_map(fn (string $name, int $count): array => [
				'name' => $name, 'count' => $count, 'url' => $link(['scope' => $name]),
			], array_keys($scopes), $scopes),
			'all' => $this->urls->linkToRoute('rueckschau.feed.index'),
			'cards' => array_map(fn (array $result): array => $result + [
				'title' => FeedFiles::title($result),
				'thumb' => isset($views[$result['id']]['best'][0]) ? $this->thumb($views[$result['id']]['best'][0]) : '',
				'counts' => array_map('count', $views[$result['id']]),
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
			'settings' => $this->urls->linkToRoute('settings.PersonalSettings.index', ['section' => 'rueckschau']),
		]);
	}

	#[FrontpageRoute(verb: 'GET', url: '/feed/{result}/{view}', requirements: ['result' => self::RESULT, 'view' => self::VIEW])]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function view(string $result, string $view, int $page = 1, int $done = -1, int $deleted = 0, int $known = 0, string $act = '', array $why = [], string $album = '', string $error = ''): TemplateResponse|RedirectResponse {
		$userId = $this->userId();
		$found = $this->feed->result($userId, $result);
		if ($found === null) {
			return $this->back(['error' => 'gone']);
		}
		$views = $this->feed->views($userId, [$result])[$result];
		[$page, $pages, $ids] = self::page($views[$view], $page, self::PHOTOS);
		$favorites = array_flip($this->feed->favorites($userId));
		$candidates = $view === 'delete' ? $this->feed->candidates($userId, $result, $ids) : [];
		$verdicts = $this->feed->deleteVerdicts($userId, $candidates);
		$details = $this->feed->details($userId, [...$ids, ...array_column($candidates, 'keeper')]);
		if (class_exists(LoadViewer::class)) {
			$this->events->dispatchTyped(new LoadViewer());
		}
		$link = fn (string $v, array $query = []): string => $this->urls->linkToRoute('rueckschau.feed.view', ['result' => $result, 'view' => $v] + $query);
		$refused = [];
		foreach ($why as $key => $count) {
			if (isset(FileActions::WHY[$key]) && is_scalar($count)) {
				$refused[FileActions::WHY[$key]] = max(0, (int)$count);
			}
		}
		return new TemplateResponse('rueckschau', 'result', [
			'title' => FeedFiles::title($found),
			'open' => $found['open'],
			'view' => $view,
			'views' => array_map(static fn (string $v): array => [
				'name' => $v, 'count' => count($views[$v]), 'url' => $link($v),
			], FeedFiles::VIEWS),
			'photos' => array_map(fn (int $id): array => [
				...$this->photo($id, $details),
				'favorite' => isset($favorites[$id]),
				'why' => $verdicts[$id] ?? null,
				'keeper' => isset($candidates[$id]) ? $this->photo($candidates[$id]['keeper'], $details) : null,
			], $ids),
			'reasons' => FileActions::WHY,
			'page' => $page,
			'pages' => $pages,
			'previous' => $page > 1 ? $link($view, ['page' => $page - 1]) : '',
			'next' => $page < $pages ? $link($view, ['page' => $page + 1]) : '',
			'action' => $this->urls->linkToRoute('rueckschau.feed.act', ['result' => $result, 'view' => $view]),
			'decide' => $this->urls->linkToRoute('rueckschau.feed.decide', ['result' => $result]),
			'back' => $this->urls->linkToRoute('rueckschau.feed.index'),
			'done' => $done,
			'deleted' => max(0, $deleted),
			'known' => max(0, $known),
			'act' => $act,
			'album' => $act === 'album' ? $this->albumOf($userId, $album) : null,
			'refused' => $refused,
			'error' => FeedException::WHY[$error] ?? '',
		]);
	}

	/**
	 * @param int[] $ids
	 */
	#[FrontpageRoute(verb: 'POST', url: '/feed/{result}/{view}', requirements: ['result' => self::RESULT, 'view' => self::VIEW])]
	#[NoAdminRequired]
	public function act(string $result, string $view, string $action = '', array $ids = [], string $album = '', int $page = 1): RedirectResponse {
		$userId = $this->userId();
		$query = ['result' => $result, 'view' => $view, 'page' => max(1, $page)];
		try {
			$done = $this->feed->act($userId, $result, $view, $action, array_map('intval', array_filter($ids, 'is_scalar')), $album);
		} catch (FeedException $e) {
			return $e->why === 'gone' ? $this->back(['error' => 'gone']) : $this->to('rueckschau.feed.view', $query + ['error' => $e->why]);
		}
		return $this->to('rueckschau.feed.view', $query + [
			'act' => $action, 'done' => $done['done'], 'why' => array_count_values($done['refused']),
		] + array_filter(['deleted' => $done['deleted'] ?? 0, 'known' => $done['known'] ?? 0]) + ($action === 'album' ? ['album' => $album] : []));
	}

	#[FrontpageRoute(verb: 'POST', url: '/feed/{result}', requirements: ['result' => self::RESULT])]
	#[NoAdminRequired]
	public function decide(string $result, string $action = '', string $scope = '', int $page = 1): RedirectResponse {
		$userId = $this->userId();
		$keep = array_filter(['scope' => $scope, 'page' => $page > 1 ? $page : 0]);
		try {
			$query = match ($action) {
				'hide' => $this->feed->hide($userId, $result) ? ['hid' => $result] : ['error' => 'gone'],
				'save' => $this->feed->save($userId, $result) === null ? ['error' => 'gone'] : ['saved' => $result],
				'undo' => array_filter(['undone' => $this->feed->undo($userId, $result)]),
				default => ['error' => 'action'],
			};
		} catch (FeedException $e) {
			$query = ['error' => $e->why];
		}
		return $this->back($query + $keep);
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

	/**
	 * @return array{id: string, title: string, kind: string, album: ?string, undo: string}|null
	 *   the saved or hidden result of a notice; null when the user did not save or hide it
	 */
	private function notice(string $userId, string $saved, string $hid): ?array {
		$kind = $saved !== '' ? Decisions::SAVED_RESULT : Decisions::HIDDEN_RESULT;
		$id = $saved !== '' ? $saved : $hid;
		$found = $id === '' ? null : $this->feed->decided($userId, $id, $kind);
		if ($found === null) {
			return null;
		}
		return [
			'id' => $id,
			'title' => FeedFiles::title($found),
			'kind' => $kind === Decisions::SAVED_RESULT ? 'saved' : 'hidden',
			'album' => $kind === Decisions::SAVED_RESULT ? $this->savedAlbum($userId, $id) : null,
			'undo' => $this->urls->linkToRoute('rueckschau.feed.decide', ['result' => $id]),
		];
	}

	private function savedAlbum(string $userId, string $id): ?string {
		try {
			return $this->feed->savedAlbum($userId, $id);
		} catch (FeedException) {
			return null;
		}
	}

	private function albumOf(string $userId, string $name): ?string {
		try {
			return $this->feed->albumOf($userId, $name);
		} catch (FeedException) {
			return null;
		}
	}

	private function back(array $query): RedirectResponse {
		return $this->to('rueckschau.feed.index', $query);
	}

	private function to(string $route, array $query): RedirectResponse {
		return new RedirectResponse($this->urls->linkToRoute($route, $query));
	}

	/**
	 * @param array<int, array{path: string, mime: string, etag: string}> $details
	 * @return array<string, mixed>
	 */
	private function photo(int $fileId, array $details): array {
		return [
			'fileid' => $fileId,
			'thumb' => $this->thumb($fileId),
			'open' => $this->urls->linkToRoute('files.view.showFile', ['fileid' => $fileId]),
			'file' => $details[$fileId] ?? null,
		];
	}

	private function thumb(int $fileId): string {
		return $this->urls->linkToRoute('core.Preview.getPreviewByFileId', ['fileId' => $fileId, 'x' => 1024, 'y' => 1024, 'a' => 1]);
	}

	private function userId(): string {
		return $this->session->getUser()->getUID();
	}
}
