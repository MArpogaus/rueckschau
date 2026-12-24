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
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;

class FeedController extends Controller {
	public const PHOTOS = 120;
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
	public function index(string $scope = '', string $saved = '', string $hid = '', string $undone = '', string $error = ''): TemplateResponse {
		$userId = $this->userId();
		$feed = $this->feed->feed($userId);
		$results = $feed['results'] ?? [];
		$scopes = array_unique(array_column($results, 'scope'));
		sort($scopes);
		if ($scope !== '') {
			$results = array_values(array_filter($results, static fn (array $result): bool => $result['scope'] === $scope));
		}
		$views = $this->feed->views($userId, array_column($results, 'id'));
		return new TemplateResponse('rueckschau', 'feed', [
			'ran' => $feed !== null,
			'on' => $this->settings->on($userId),
			'notice' => $this->notice($userId, $saved, $hid),
			'undone' => in_array($undone, ['saved', 'hidden'], true) ? $undone : '',
			'error' => FeedException::WHY[$error] ?? '',
			'scope' => $scope,
			'scopes' => array_map(fn (string $name): array => [
				'name' => $name, 'url' => $this->urls->linkToRoute('rueckschau.feed.index', ['scope' => $name]),
			], $scopes),
			'all' => $this->urls->linkToRoute('rueckschau.feed.index'),
			'cards' => array_map(fn (array $result): array => $result + [
				'title' => FeedFiles::title($result),
				'dates' => FeedFiles::dates($result),
				'thumb' => $views[$result['id']]['best'] === [] ? '' : $this->thumb(array_key_first($views[$result['id']]['best'])),
				'url' => $this->urls->linkToRoute('rueckschau.feed.view', ['result' => $result['id'], 'view' => 'picks']),
				'action' => $this->urls->linkToRoute('rueckschau.feed.decide', ['result' => $result['id']]),
			], $results),
			'settings' => $this->urls->linkToRoute('settings.PersonalSettings.index', ['section' => 'rueckschau']),
		]);
	}

	/**
	 * One view of a result by date. The page starts after the photo that
	 * $after names, so it stays right when photos leave the view.
	 */
	#[FrontpageRoute(verb: 'GET', url: '/feed/{result}/{view}', requirements: ['result' => self::RESULT, 'view' => self::VIEW])]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function view(string $result, string $view, string $after = '', int $done = -1, int $deleted = 0, int $known = 0, string $act = '', array $why = [], string $album = '', string $error = ''): TemplateResponse|RedirectResponse {
		$userId = $this->userId();
		$found = $this->feed->result($userId, $result);
		if ($found === null) {
			return $this->back(['error' => 'gone']);
		}
		$views = $this->feed->views($userId, [$result])[$result];
		$places = [];
		foreach ($views[$view] as $id => $taken) {
			$places[$id] = sprintf('%s.%020d', $taken, $id);
		}
		asort($places, SORT_STRING);
		$left = array_filter($places, static fn (string $place): bool => strcmp($place, $after) > 0);
		$ids = array_slice(array_keys($left), 0, self::PHOTOS);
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
		$days = [];
		foreach ($ids as $id) {
			$taken = date_create($views[$view][$id]);
			$days[$taken->format('Y-m-d')][] = [
				...$this->photo($id, $details),
				'taken' => $taken->format('j F Y, H:i'),
				'favorite' => isset($favorites[$id]),
				'why' => $verdicts[$id] ?? null,
				'keeper' => isset($candidates[$id]) ? $this->photo($candidates[$id]['keeper'], $details) : null,
			];
		}
		$album = $act === 'album' ? $this->albumOf($userId, $album) : null;
		return new TemplateResponse('rueckschau', 'result', [
			'title' => FeedFiles::title($found),
			'dates' => FeedFiles::dates($found),
			'count' => $found['photos'],
			'open' => $found['open'],
			'view' => $view,
			'views' => array_map(static fn (string $v): array => [
				'name' => $v, 'count' => count($views[$v]), 'url' => $link($v),
			], FeedFiles::VIEWS),
			'days' => $days,
			'reasons' => FileActions::WHY,
			'more' => count($left) > count($ids) ? $link($view, ['after' => $places[end($ids)]]) : '',
			'after' => $after,
			'action' => $this->urls->linkToRoute('rueckschau.feed.act', ['result' => $result, 'view' => $view]),
			'decide' => $this->urls->linkToRoute('rueckschau.feed.decide', ['result' => $result]),
			'back' => $this->urls->linkToRoute('rueckschau.feed.index'),
			'trash' => $this->urls->linkToRoute('files.view.indexView', ['view' => 'trashbin']),
			'done' => $done,
			'deleted' => max(0, $deleted),
			'known' => max(0, $known),
			'act' => $act,
			'album' => $album,
			'memories' => $album === null ? '' : $this->memories($userId, $album),
			'refused' => $refused,
			'error' => FeedException::WHY[$error] ?? '',
		]);
	}

	/**
	 * Act on photos of a view. A script asks for JSON: it gets the query of
	 * the notice and the ids that stay, and sends large selections in parts.
	 *
	 * @param int[] $ids
	 */
	#[FrontpageRoute(verb: 'POST', url: '/feed/{result}/{view}', requirements: ['result' => self::RESULT, 'view' => self::VIEW])]
	#[NoAdminRequired]
	public function act(string $result, string $view, string $action = '', array $ids = [], string $album = '', string $after = ''): RedirectResponse|JSONResponse {
		$userId = $this->userId();
		$stay = [];
		try {
			$done = $this->feed->act($userId, $result, $view, $action, array_map('intval', array_filter($ids, 'is_scalar')), $album);
			$stay = array_keys($done['refused']);
			$query = ['act' => $action, 'done' => $done['done'], 'why' => array_count_values($done['refused'])]
				+ array_filter(['deleted' => $done['deleted'] ?? 0, 'known' => $done['known'] ?? 0])
				+ ($action === 'album' ? ['album' => $album] : []);
		} catch (FeedException $e) {
			$query = ['error' => $e->why];
		}
		if (str_contains($this->request->getHeader('Accept'), 'application/json')) {
			return new JSONResponse(['query' => $query, 'stay' => $stay]);
		}
		if ($query === ['error' => 'gone']) {
			return $this->back($query);
		}
		return $this->to('rueckschau.feed.view', ['result' => $result, 'view' => $view] + array_filter(['after' => $after]) + $query);
	}

	#[FrontpageRoute(verb: 'POST', url: '/feed/{result}', requirements: ['result' => self::RESULT])]
	#[NoAdminRequired]
	public function decide(string $result, string $action = '', string $scope = ''): RedirectResponse {
		$userId = $this->userId();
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
		return $this->back($query + array_filter(['scope' => $scope]));
	}

	/**
	 * @return array{id: string, title: string, kind: string, album: ?string, memories: string, undo: string}|null
	 *   the saved or hidden result of a notice; null when the user did not save or hide it
	 */
	private function notice(string $userId, string $saved, string $hid): ?array {
		$kind = $saved !== '' ? Decisions::SAVED_RESULT : Decisions::HIDDEN_RESULT;
		$id = $saved !== '' ? $saved : $hid;
		$found = $id === '' ? null : $this->feed->decided($userId, $id, $kind);
		if ($found === null) {
			return null;
		}
		$album = $kind === Decisions::SAVED_RESULT ? $this->savedAlbum($userId, $id) : null;
		return [
			'id' => $id,
			'title' => FeedFiles::title($found),
			'kind' => $kind === Decisions::SAVED_RESULT ? 'saved' : 'hidden',
			'album' => $album,
			'memories' => $album === null ? '' : $this->memories($userId, $album),
			'undo' => $this->urls->linkToRoute('rueckschau.feed.decide', ['result' => $id]),
		];
	}

	private function memories(string $userId, string $album): string {
		return $this->feed->memories($userId) ? $this->urls->linkToRoute('memories.Page.albums', ['id' => "$userId/$album"]) : '';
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
