<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Controller;

use OCA\Rueckschau\Service\Albums;
use OCA\Rueckschau\Service\Refusal;
use OCA\Rueckschau\Service\FileActions;
use OCA\Rueckschau\Service\Judgement;
use OCA\Rueckschau\Service\Library;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The data of the pages as JSON.
 */
class LibraryController extends Api {
	private const ID = '[a-z0-9_-]+:[0-9a-z-]+';

	public function __construct(
		string $appName,
		IRequest $request,
		private Library $library,
		private Judgement $judgement,
		private Albums $albums,
		private FileActions $actions,
		IUserSession $session,
	) {
		parent::__construct($appName, $request, $session);
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/collections')]
	#[NoAdminRequired]
	public function collections(): JSONResponse {
		return new JSONResponse($this->library->collections($this->userId()));
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/collections/{id}', requirements: ['id' => self::ID])]
	#[NoAdminRequired]
	public function collection(string $id): JSONResponse {
		return $this->answer(fn (): array => $this->library->collection($this->userId(), $id) ?? throw new Refusal('gone'));
	}

	/**
	 * @param int[] $ids
	 */
	#[FrontpageRoute(verb: 'POST', url: '/api/seen')]
	#[NoAdminRequired]
	public function seen(array $ids = []): JSONResponse {
		$this->judgement->see($this->userId(), self::whole($ids));
		return new JSONResponse([]);
	}

	#[FrontpageRoute(verb: 'POST', url: '/api/seen/all')]
	#[NoAdminRequired]
	public function seenAll(): JSONResponse {
		$this->library->seeAll($this->userId());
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
		return $this->answer(function () use ($what, $on, $ids, $shots, $id): array {
			$done = $this->judgement->decide($this->userId(), $what, $on, self::whole($ids), $id);
			return ['done' => $done, 'motif' => $shots === [] ? null : $this->library->motif($this->userId(), self::whole($shots))];
		});
	}

	/**
	 * Save the picks of a collection as an album, or add the new ones.
	 */
	#[FrontpageRoute(verb: 'POST', url: '/api/collections/{id}/album', requirements: ['id' => self::ID])]
	#[NoAdminRequired]
	public function save(string $id): JSONResponse {
		return $this->answer(fn (): array => $this->library->save($this->userId(), $id) ?? throw new Refusal('gone'));
	}

	#[FrontpageRoute(verb: 'POST', url: '/api/collections/{id}/hidden', requirements: ['id' => self::ID])]
	#[NoAdminRequired]
	public function hide(string $id, bool $on = true): JSONResponse {
		return $this->answer(function () use ($id, $on): array {
			if ($on && ($this->library->collection($this->userId(), $id)['growing'] ?? false)) {
				throw new Refusal('open');
			}
			$this->judgement->hide($this->userId(), $id, $on);
			return [];
		});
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
		return $this->answer(function () use ($name, $ids): array {
			$own = $this->actions->ownFiles($this->userId(), self::whole($ids)) ?: throw new Refusal('no_photo');
			return ['added' => $this->albums->addNamed($this->userId(), Albums::name($name), $own)];
		});
	}
}
