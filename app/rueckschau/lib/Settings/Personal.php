<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Settings;

use OCA\Rueckschau\Service\ScopeRules;
use OCA\Rueckschau\Service\UserSettings;
use OCA\Rueckschau\Source\Recognize;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Settings\ISettings;

class Personal implements ISettings {
	public function __construct(
		private UserSettings $settings,
		private Recognize $recognize,
		private IUserSession $session,
		private IURLGenerator $urls,
	) {
	}

	public function getForm(): TemplateResponse {
		$userId = $this->session->getUser()->getUID();
		$stored = $this->stored($userId);
		$blank = array_fill_keys(ScopeRules::FIELDS, '');
		$row = static fn (mixed $scope): array => array_map(
			static fn (mixed $value): string => is_scalar($value) ? (string)$value : '',
			is_array($scope) ? array_intersect_key($scope + $blank, $blank) : $blank,
		);
		$scopes = array_values($stored['scopes']);
		if (!in_array('people', array_column($scopes, 'by'), true)) {
			$scopes[] = ScopeRules::DEFAULT[3];
		}
		$chosen = array_values(array_filter($stored['people'], is_array(...)));
		$photos = array_map('count', $this->recognize->people($userId));
		$names = array_unique([...array_map('strval', array_keys($photos)), ...array_merge(...$chosen)]);
		$group = static fn (array $people): array => [
			'names' => implode(', ', $people),
			'value' => json_encode($people, JSON_UNESCAPED_UNICODE),
			'on' => in_array($people, $chosen, true),
			'photos' => count($people) === 1 ? $photos[$people[0]] ?? 0 : null,
		];
		return new TemplateResponse('rueckschau', 'personal', [
			'people' => array_map(static fn (string $name): array => $group([$name]), array_values($names)),
			'groups' => array_map($group, array_values(array_filter($chosen, static fn (array $people): bool => count($people) > 1))),
			'on' => $stored['on'],
			'taste' => $this->settings->taste($userId),
			'uncertain' => $this->settings->uncertain($userId),
			'rows' => array_map($row, $scopes),
			'bys' => ScopeRules::BYS,
			'max_name' => ScopeRules::MAX_NAME,
			'action' => $this->urls->linkToRoute('rueckschau.settings.save'),
			'page' => $this->urls->linkToRoute('rueckschau.page.index'),
		], '');
	}

	public function getSection(): string {
		return 'rueckschau';
	}

	public function getPriority(): int {
		return 50;
	}

	/**
	 * @return array{on: bool, scopes: list<array<string, mixed>>, people: list<list<string>>}
	 */
	private function stored(string $userId): array {
		$file = $this->settings->file($userId);
		return [
			'on' => $this->settings->on($userId),
			'scopes' => $file['scopes'] ?? ScopeRules::DEFAULT,
			'people' => $file['people'] ?? [],
		];
	}
}
