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
use RuntimeException;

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
		return new TemplateResponse('rueckschau', 'personal', [
			'on' => $draft['on'],
			'rows' => [...array_map($row, $scopes), $blank],
			'book_years' => $draft['book_years'],
			'assisted_years' => $draft['assisted_years'],
			'errors' => $draft['errors'],
			'saved' => $draft['saved'] ?? false,
			'bys' => ScopeRules::BYS,
			'spreads' => ScopeRules::SPREADS,
			'max_name' => ScopeRules::MAX_NAME,
			'max_size' => ScopeRules::MAX_SIZE,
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
	 * @return array{on: bool, scopes: list<array<string, mixed>>, book_years: string, assisted_years: string, errors: array<string, string>}
	 */
	private function stored(string $userId): array {
		$errors = [];
		try {
			$file = $this->settings->file($userId);
		} catch (RuntimeException $e) {
			$file = [];
			$errors['file'] = $e->getMessage();
		}
		$years = static fn (string $key): string => implode(', ', array_map('strval', $file[$key] ?? []));
		return [
			'on' => $this->settings->on($userId),
			'scopes' => $file['scopes'] ?? ScopeRules::DEFAULT,
			'book_years' => $years('book_years'),
			'assisted_years' => $years('assisted_years'),
			'errors' => $errors,
		];
	}
}
