<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Controller;

use OCA\Rueckschau\Service\Albums;
use OCA\Rueckschau\Service\FeedException;
use OCA\Rueckschau\Service\FileActions;
use OCA\Rueckschau\Service\Judgement;
use OCA\Rueckschau\Service\Library;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The data of the pages as JSON.
 */
class LibraryController extends Controller {
	private const ID = '[a-z0-9_-]+:[0-9a-z-]+';

	public function __construct(
		string $appName,
		IRequest $request,
		private Library $library,
		private Judgement $judgement,
		private Albums $albums,
		private FileActions $actions,
		private IUserSession $session,
	) {
		parent::__construct($appName, $request);
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/collections')]
	#[NoAdminRequired]
	public function collections(): JSONResponse {
		return new JSONResponse($this->library->collections($this->userId()));
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/collections/{id}', requirements: ['id' => self::ID])]
	#[NoAdminRequired]
	public function collection(string $id): JSONResponse {
		$found = $this->library->collection($this->userId(), $id);
		return $found === null ? self::error(new FeedException('gone')) : new JSONResponse($found);
	}

	/**
	 * Mark the picks of a collection as seen, or of all collections without an id.
	 */
	#[FrontpageRoute(verb: 'POST', url: '/api/seen')]
	#[NoAdminRequired]
	public function seen(string $id = ''): JSONResponse {
		$this->library->see($this->userId(), $id === '' ? null : [$id]);
		return new JSONResponse([]);
	}

	/**
	 * Decide on photos and return the motif of the photos as it is now.
	 *
	 * @param string $what one of Judgement::KINDS
	 * @param bool $on false takes the decision back
	 * @param int[] $ids
	 * @param int[] $shots all shots of the motif in the collection, empty when the page needs no motif
	 */
	#[FrontpageRoute(verb: 'POST', url: '/api/decide')]
	#[NoAdminRequired]
	public function decide(string $what, bool $on = true, array $ids = [], array $shots = [], string $id = ''): JSONResponse {
		$userId = $this->userId();
		try {
			$done = $this->judgement->decide($userId, $what, $on, self::whole($ids), $id);
		} catch (FeedException $e) {
			return self::error($e);
		}
		$shots = self::whole($shots);
		return new JSONResponse(['done' => $done, 'motif' => $shots === [] ? null : $this->library->motif($userId, $shots)]);
	}

	/**
	 * Save the picks of a collection as an album, or add the new ones.
	 */
	#[FrontpageRoute(verb: 'POST', url: '/api/collections/{id}/album', requirements: ['id' => self::ID])]
	#[NoAdminRequired]
	public function save(string $id): JSONResponse {
		try {
			$done = $this->library->save($this->userId(), $id);
		} catch (FeedException $e) {
			return self::error($e);
		}
		return $done === null ? self::error(new FeedException('gone')) : new JSONResponse($done);
	}

	#[FrontpageRoute(verb: 'POST', url: '/api/collections/{id}/hidden', requirements: ['id' => self::ID])]
	#[NoAdminRequired]
	public function hide(string $id, bool $on = true): JSONResponse {
		$this->judgement->hide($this->userId(), $id, $on);
		return new JSONResponse([]);
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/albums')]
	#[NoAdminRequired]
	public function albums(): JSONResponse {
		return new JSONResponse(array_values($this->albums->names($this->userId())));
	}

	/**
	 * Add photos to the album of this name; make the album when it is new.
	 *
	 * @param int[] $ids
	 */
	#[FrontpageRoute(verb: 'POST', url: '/api/albums')]
	#[NoAdminRequired]
	public function add(string $name = '', array $ids = []): JSONResponse {
		$userId = $this->userId();
		try {
			$own = $this->actions->ownFiles($userId, self::whole($ids));
			if ($own === []) {
				throw new FeedException('no_photo');
			}
			return new JSONResponse(['added' => $this->albums->addNamed($userId, Albums::name($name), $own)]);
		} catch (FeedException $e) {
			return self::error($e);
		}
	}

	/**
	 * An answer with the status 200, because a proxy can replace the content
	 * of an error status and block the user after some of them.
	 */
	private static function error(FeedException $e): JSONResponse {
		return new JSONResponse(['error' => ucfirst(FeedException::WHY[$e->why]) . '.']);
	}

	/**
	 * @return list<int>
	 */
	private static function whole(array $values): array {
		return array_slice(array_values(array_unique(array_map('intval', array_filter($values, 'is_scalar')))), 0, 1000);
	}

	private function userId(): string {
		return $this->session->getUser()->getUID();
	}
}
