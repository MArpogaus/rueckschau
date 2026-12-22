<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Controller;

use OCA\Rueckschau\Service\ApplyService;
use OCA\Rueckschau\Service\Bridge;
use OCA\Rueckschau\Service\MissingGroupException;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\NotFoundResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;

class CopiesController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private Bridge $bridge,
		private ApplyService $service,
		private IURLGenerator $urls,
		private IUserSession $session,
	) {
		parent::__construct($appName, $request);
	}

	#[FrontpageRoute(verb: 'GET', url: '/copies/{year}', requirements: ['year' => '[0-9]{4}'])]
	#[NoCSRFRequired]
	public function index(string $year, int $trashed = -1, int $deleted = 0, array $why = [], int $stale = 0): TemplateResponse|NotFoundResponse {
		$groups = $this->bridge->copies($year);
		if ($groups === null) {
			return new NotFoundResponse();
		}
		$userId = $this->session->getUser()->getUID();
		$groups = array_diff_key($groups, array_flip($this->service->skippedGroups($userId, $year)));
		$all = $this->service->copyVerdicts($userId, $groups, $this->bridge->copiesTime($year));
		$offered = 0;
		$open = 0;
		$first = null;
		foreach ($groups as $id => $group) {
			$count = count(array_filter($all[$id], static fn (?string $reason): bool => $reason === null));
			if ($count === 0) {
				continue;
			}
			$offered += $count;
			$open++;
			$first ??= ['id' => $id, 'group' => $group, 'verdicts' => $all[$id]];
		}
		$counts = [];
		foreach ($why as $key => $count) {
			if (isset(ApplyService::WHY[$key]) && is_scalar($count)) {
				$counts[ApplyService::WHY[$key]] = max(0, (int)$count);
			}
		}
		$thumb = fn (int $fileId): string => $this->urls->linkToRoute('core.Preview.getPreviewByFileId', [
			'fileId' => $fileId, 'x' => 256, 'y' => 256, 'a' => 1,
		]);
		return new TemplateResponse('rueckschau', 'copies', [
			'year' => $year,
			'back' => $this->urls->linkToRoute('rueckschau.page.year', ['year' => $year]),
			'groups' => $open,
			'offered' => $offered,
			'first' => $first,
			'thumb' => $thumb,
			'action' => $first === null ? '' : $this->urls->linkToRoute('rueckschau.copies.act', ['year' => $year, 'group' => $first['id']]),
			'trashed' => $trashed,
			'deleted' => max(0, $deleted),
			'refused' => $counts,
			'reasons' => ApplyService::WHY,
			'stale' => $stale === 1,
		]);
	}

	/**
	 * @param int[] $ids
	 */
	#[FrontpageRoute(verb: 'POST', url: '/copies/{year}/{group}', requirements: ['year' => '[0-9]{4}', 'group' => '[0-9]+'])]
	public function act(string $year, int $group, string $action = '', array $ids = []): RedirectResponse|DataResponse {
		$userId = $this->session->getUser()->getUID();
		$query = [];
		try {
			if ($action === 'skip') {
				$this->service->skipGroup($userId, $year, $group);
			} elseif ($action === 'trash') {
				$done = $this->service->trashCopies($userId, $year, $group, array_map('intval', array_filter($ids, 'is_scalar')));
				$query = ['trashed' => count($done['trashed']), 'why' => array_count_values($done['refused'])] + array_filter(['deleted' => count($done['deleted'])]);
			} else {
				return new DataResponse(['message' => 'action must be trash or skip'], Http::STATUS_BAD_REQUEST);
			}
		} catch (MissingGroupException) {
			$query = ['stale' => 1];
		}
		return new RedirectResponse($this->urls->linkToRoute('rueckschau.copies.index', ['year' => $year] + $query));
	}
}
