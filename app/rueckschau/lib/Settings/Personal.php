<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Settings;

use OCA\Rueckschau\Service\FeedSettings;
use OCA\Rueckschau\Service\ScopeRules;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Settings\ISettings;

class Personal implements ISettings {
	public const DRAFT = 'rueckschau-draft';

	public function __construct(
		private FeedSettings $settings,
		private IUserSession $session,
		private ISession $store,
		private IURLGenerator $urls,
	) {
	}

	public function getForm(): TemplateResponse {
		$userId = $this->session->getUser()->getUID();
		$draft = $this->store->get(self::DRAFT);
		$this->store->remove(self::DRAFT);
		if (!is_array($draft)) {
			$draft = $this->stored($userId);
		}
		$blank = array_fill_keys(ScopeRules::FIELDS, '');
		$row = static fn (mixed $scope): array => array_map(
			static fn (mixed $value): string => is_scalar($value) ? (string)$value : '',
			is_array($scope) ? array_intersect_key($scope + $blank, $blank) : $blank,
		);
		$scopes = is_array($draft['scopes']) ? array_values($draft['scopes']) : [];
		$chosen = array_values(array_filter($draft['people'], is_array(...)));
		$photos = $this->settings->people($userId);
		$names = array_unique([...array_map('strval', array_keys($photos)), ...array_merge(...$chosen)]);
		$group = static fn (array $people): array => [
			'names' => implode(', ', $people),
			'value' => json_encode($people),
			'on' => in_array($people, $chosen, true),
			'photos' => count($people) === 1 ? $photos[$people[0]] ?? 0 : null,
		];
		return new TemplateResponse('rueckschau', 'personal', [
			'people' => array_map(static fn (string $name): array => $group([$name]), array_values($names)),
			'groups' => array_map($group, array_values(array_filter($chosen, static fn (array $people): bool => count($people) > 1))),
			'on' => $draft['on'],
			'rows' => array_map($row, $scopes) ?: [$blank],
			'errors' => $draft['errors'],
			'saved' => $draft['saved'] ?? false,
			'bys' => ScopeRules::BYS,
			'max_name' => ScopeRules::MAX_NAME,
			'action' => $this->urls->linkToRoute('rueckschau.settings.save'),
			'feed' => $this->urls->linkToRoute('rueckschau.feed.index'),
		], '');
	}

	public function getSection(): string {
		return 'rueckschau';
	}

	public function getPriority(): int {
		return 50;
	}

	/**
	 * @return array{on: bool, scopes: list<array<string, mixed>>, people: list<list<string>>, errors: array<string, string>}
	 */
	private function stored(string $userId): array {
		$file = $this->settings->file($userId);
		$scopes = $file['scopes'] ?? ScopeRules::DEFAULT;
		if (!in_array('people', array_column($scopes, 'by'), true)) {
			$scopes[] = ScopeRules::DEFAULT[3];
		}
		return [
			'on' => $this->settings->on($userId),
			'scopes' => $scopes,
			'people' => $file['people'] ?? [],
			'errors' => [],
		];
	}
}
