<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Controller;

use OCA\Rueckschau\Service\Cleanup;
use OCA\Rueckschau\Service\FeedException;
use OCA\Rueckschau\Service\FileActions;
use OCA\Rueckschau\Service\Folders;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The data of the page "Clean up" as JSON.
 */
class CleanupController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private Cleanup $cleanup,
		private Folders $folders,
		private IUserSession $session,
	) {
		parent::__construct($appName, $request);
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/cleanup')]
	#[NoAdminRequired]
	public function index(): JSONResponse {
		$userId = $this->userId();
		return new JSONResponse([...$this->cleanup->count($userId), 'folders' => $this->folders->chosen($userId)]);
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/cleanup/copies')]
	#[NoAdminRequired]
	public function copies(string $kind = '', int $skip = 0): JSONResponse {
		return new JSONResponse($this->cleanup->pairs($this->userId(), $kind, max(0, $skip)));
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/cleanup/shots')]
	#[NoAdminRequired]
	public function shots(int $skip = 0): JSONResponse {
		return new JSONResponse($this->cleanup->shots($this->userId(), max(0, $skip)));
	}

	/**
	 * @param string $what copies or shots
	 * @param int[] $ids
	 */
	#[FrontpageRoute(verb: 'POST', url: '/api/cleanup/trash')]
	#[NoAdminRequired]
	public function trash(string $what = '', array $ids = []): JSONResponse {
		return $this->answer(function () use ($what, $ids): array {
			if (!in_array($what, [Cleanup::COPIES, Cleanup::SHOTS], true)) {
				throw new FeedException('action');
			}
			$done = $this->cleanup->trash($this->userId(), $what, self::whole($ids));
			$why = array_map(static fn (string $key): string => FileActions::WHY[$key], $done['refused']);
			return ['refused' => (object)$why, 'why' => array_values(array_unique($why))] + $done;
		});
	}

	/**
	 * @param int[] $ids
	 * @param int[] $liked
	 * @param int[] $marked
	 */
	#[FrontpageRoute(verb: 'POST', url: '/api/cleanup/restore')]
	#[NoAdminRequired]
	public function restore(array $ids = [], array $liked = [], array $marked = []): JSONResponse {
		return $this->answer(fn (): array => ['back' => $this->cleanup->restore($this->userId(), self::whole($ids), self::whole($liked), self::whole($marked))]);
	}

	/**
	 * @param int[] $ids
	 */
	#[FrontpageRoute(verb: 'POST', url: '/api/cleanup/keep')]
	#[NoAdminRequired]
	public function keep(array $ids = [], bool $on = true): JSONResponse {
		$this->cleanup->keep($this->userId(), self::whole($ids), $on);
		return new JSONResponse([]);
	}

	/**
	 * @param \Closure(): array $work
	 */
	private function answer(\Closure $work): JSONResponse {
		try {
			return new JSONResponse($work());
		} catch (FeedException $e) {
			return new JSONResponse(['error' => ucfirst(FeedException::WHY[$e->why]) . '.']);
		}
	}

	/**
	 * @return list<int>
	 */
	private static function whole(array $values): array {
		return array_slice(array_map('intval', array_values(array_filter($values, 'is_scalar'))), 0, 200);
	}

	private function userId(): string {
		return $this->session->getUser()->getUID();
	}
}
