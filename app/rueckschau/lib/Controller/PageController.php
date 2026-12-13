<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Controller;

use OCA\Rueckschau\Service\Bridge;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\NotFoundResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\IURLGenerator;

class PageController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private Bridge $bridge,
		private IURLGenerator $urls,
	) {
		parent::__construct($appName, $request);
	}

	#[FrontpageRoute(verb: 'GET', url: '/')]
	public function index(string $slot = ''): TemplateResponse|NotFoundResponse {
		$years = $this->bridge->photoYears();
		return $this->year($years[0] ?? '', $slot);
	}

	#[FrontpageRoute(verb: 'GET', url: '/year/{year}', requirements: ['year' => '[0-9]{4}'])]
	public function year(string $year, string $slot = ''): TemplateResponse|NotFoundResponse {
		$years = $this->bridge->photoYears();
		$rows = $this->bridge->photos($year);
		if ($year === '' && $years === []) {
			return new TemplateResponse('rueckschau', 'photos', ['years' => [], 'year' => '', 'slots' => [], 'groups' => [], 'slot' => '']);
		}
		if ($rows === null) {
			return new NotFoundResponse();
		}
		$slots = array_count_values(array_column($rows, 'slot'));
		ksort($slots);
		if ($slot !== '') {
			$rows = array_filter($rows, static fn (array $row): bool => $row['slot'] === $slot);
		}
		$groups = [];
		foreach ($rows as $row) {
			$row['thumb'] = $this->urls->linkToRoute('core.Preview.getPreviewByFileId', [
				'fileId' => $row['fileid'], 'x' => 256, 'y' => 256, 'a' => 1,
			]);
			$groups[$row['motive']][] = $row;
		}
		foreach ($groups as &$photos) {
			usort($photos, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
		}
		unset($photos);
		uasort($groups, static fn (array $a, array $b): int => $b[0]['score'] <=> $a[0]['score']);
		return new TemplateResponse('rueckschau', 'photos', [
			'years' => array_map(fn (string $y): array => [
				'year' => $y,
				'url' => $this->urls->linkToRoute('rueckschau.page.year', ['year' => $y]),
			], $years),
			'year' => $year,
			'slot' => $slot,
			'all' => $this->urls->linkToRoute('rueckschau.page.year', ['year' => $year]),
			'slots' => array_map(fn (string $name, int $count): array => [
				'name' => $name,
				'count' => $count,
				'url' => $this->urls->linkToRoute('rueckschau.page.year', ['year' => $year, 'slot' => $name]),
			], array_keys($slots), $slots),
			'groups' => $groups,
		]);
	}
}
