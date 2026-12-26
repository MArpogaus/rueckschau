<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Controller;

use OCA\Rueckschau\Service\Cleanup;
use OCA\Rueckschau\Service\FeedException;
use OCA\Rueckschau\Service\FeedService;
use OCA\Rueckschau\Service\FileActions;
use OCA\Rueckschau\Service\Folders;
use OCA\Rueckschau\Service\PhotoLinks;
use OCA\Viewer\Event\LoadViewer;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;

class CleanupController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private Cleanup $cleanup,
		private FeedService $feed,
		private Folders $folders,
		private PhotoLinks $photos,
		private IURLGenerator $urls,
		private IUserSession $session,
		private IEventDispatcher $events,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * The scenes after the place $after, so a page stays right when scenes
	 * leave the list.
	 */
	#[FrontpageRoute(verb: 'GET', url: '/cleanup')]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(string $after = ''): TemplateResponse {
		$userId = $this->userId();
		$scenes = $this->cleanup->scenes($userId);
		$page = $this->cleanup->page($userId, $scenes, $after);
		$ids = [];
		foreach ($page['scenes'] as $scene) {
			array_push($ids, $scene['keeper'], ...array_keys($scene['shots']));
		}
		$details = $this->feed->details($userId, $ids);
		if (class_exists(LoadViewer::class)) {
			$this->events->dispatchTyped(new LoadViewer());
		}
		return new TemplateResponse('rueckschau', 'cleanup', [
			'summary' => Cleanup::summary($scenes),
			'time' => $this->cleanup->time($userId),
			'scenes' => array_map(fn (array $scene): array => $this->scene($scene, $details), $page['scenes']),
			'first' => $after === '',
			'more' => $page['next'] === '' ? '' : $this->urls->linkToRoute('rueckschau.cleanup.index', ['after' => $page['next']]),
			'reasons' => FileActions::WHY,
			'folders' => $this->folders->chosen($userId),
			'narrow' => $this->urls->linkToRoute('rueckschau.settings.narrow'),
			'action' => $this->urls->linkToRoute('rueckschau.cleanup.act'),
			'undo' => $this->urls->linkToRoute('rueckschau.cleanup.undo'),
			'start' => $this->urls->linkToRoute('rueckschau.cleanup.index'),
			'back' => $this->urls->linkToRoute('rueckschau.feed.index'),
			'trash' => $this->urls->linkToRoute('files.view.indexView', ['view' => 'trashbin']),
		]);
	}

	/**
	 * @param int[] $trash
	 * @param int[] $keep
	 */
	#[FrontpageRoute(verb: 'POST', url: '/cleanup')]
	#[NoAdminRequired]
	public function act(int $time = 0, int $keeper = 0, array $trash = [], array $keep = []): JSONResponse {
		try {
			$done = $this->cleanup->act($this->userId(), $time, $keeper, self::ids($trash), self::ids($keep));
		} catch (FeedException $e) {
			return self::error($e);
		}
		return new JSONResponse(['text' => Cleanup::receipt($done), 'trashed' => $done['trashed'], 'kept' => $done['kept'], 'deleted' => $done['deleted']]);
	}

	/**
	 * @param int[] $trashed
	 * @param int[] $kept
	 */
	#[FrontpageRoute(verb: 'POST', url: '/cleanup/undo')]
	#[NoAdminRequired]
	public function undo(array $trashed = [], array $kept = []): JSONResponse {
		$trashed = self::ids($trashed);
		try {
			$back = $this->cleanup->undo($this->userId(), $trashed, self::ids($kept));
		} catch (FeedException $e) {
			return self::error($e);
		}
		$lost = count($trashed) - count($back);
		return new JSONResponse(['lost' => $lost, 'text' => $lost === 0
			? 'Undone.'
			: 'Restored ' . count($back) . ' of ' . count($trashed) . '. The others are not in the trash any more.']);
	}

	/**
	 * @param array{keeper: int, shots: array<int, array{taken: string}>, verdicts: array<int, ?string>} $scene
	 * @param array<int, array{path: string, mime: string, etag: string}> $details
	 * @return array<string, mixed>
	 */
	private function scene(array $scene, array $details): array {
		$shots = [];
		foreach ($scene['shots'] as $id => $shot) {
			$taken = date_create($shot['taken']);
			$shots[$shot['taken'] . sprintf('%020d', $id)] = [
				...$this->photos->photo($id, $details),
				'taken' => $taken->format('j F Y, H:i'),
				'why' => $scene['verdicts'][$id],
			];
		}
		ksort($shots, SORT_STRING);
		$first = min(array_column($scene['shots'], 'taken'));
		return [
			'day' => date_create($first)->format('j M Y, H:i'),
			'keeper' => $this->photos->photo($scene['keeper'], $details),
			'shots' => array_values($shots),
			'going' => count(array_filter($scene['verdicts'], 'is_null')),
		];
	}

	/**
	 * @return int[]
	 */
	private static function ids(array $values): array {
		return array_map('intval', array_values(array_filter($values, 'is_scalar')));
	}

	private static function error(FeedException $e): JSONResponse {
		return new JSONResponse(['error' => ucfirst(FeedException::WHY[$e->why]) . '.']);
	}

	private function userId(): string {
		return $this->session->getUser()->getUID();
	}
}
