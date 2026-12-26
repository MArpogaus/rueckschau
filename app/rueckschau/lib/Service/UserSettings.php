<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCA\Rueckschau\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\IUserManager;

class UserSettings {
	private const APP = Application::APP_ID;
	public const ON = 'feed';
	private const TASTE = 'taste';
	private const UNCERTAIN = 'uncertain';

	public function __construct(
		private IUserConfig $userConfig,
		private IUserManager $users,
		private IAppManager $apps,
	) {
	}

	/**
	 * @return string[] the enabled users who turned the app on, sorted
	 */
	public function users(): array {
		$found = [];
		foreach ($this->userConfig->searchUsersByValueString(self::APP, self::ON, '1') as $uid) {
			$user = $this->users->get($uid);
			if ($user !== null && $user->isEnabled() && $this->apps->isEnabledForUser(self::APP, $user)) {
				$found[] = $uid;
			}
		}
		sort($found, SORT_STRING);
		return $found;
	}

	/**
	 * @return array<string, mixed> the scopes and the people of the user, empty for the defaults
	 */
	public function file(string $userId): array {
		return array_filter([
			'scopes' => $this->userConfig->getValueArray($userId, self::APP, 'scopes'),
			'people' => $this->userConfig->getValueArray($userId, self::APP, 'people'),
		]);
	}

	/**
	 * @return bool whether the taste decides between shots that are about as good
	 */
	public function taste(string $userId): bool {
		return $this->userConfig->getValueBool($userId, self::APP, self::TASTE, true);
	}

	/**
	 * @return bool whether a collection shows its uncertain photos at first
	 */
	public function uncertain(string $userId): bool {
		return $this->userConfig->getValueBool($userId, self::APP, self::UNCERTAIN);
	}

	public function setViews(string $userId, bool $taste, bool $uncertain): void {
		$this->userConfig->setValueBool($userId, self::APP, self::TASTE, $taste);
		$this->userConfig->setValueBool($userId, self::APP, self::UNCERTAIN, $uncertain);
	}

	public function on(string $userId): bool {
		return $this->userConfig->getValueString($userId, self::APP, self::ON, '') === '1';
	}

	/**
	 * Check the scopes and the people and store them with the switch. Nothing is stored when the check finds an error. Scopes
	 * that equal the defaults are not stored, so a new default reaches the
	 * user.
	 *
	 * @param array<string, mixed> $content the scopes and the people
	 * @return array<string, string> the errors of ScopeRules::check
	 */
	public function save(string $userId, bool $on, array $content): array {
		$errors = ScopeRules::check($content);
		if ($errors !== []) {
			return $errors;
		}
		if ($content['scopes'] === ScopeRules::DEFAULT) {
			$this->userConfig->deleteUserConfig($userId, self::APP, 'scopes');
		} else {
			$this->userConfig->setValueArray($userId, self::APP, 'scopes', $content['scopes']);
		}
		$this->userConfig->setValueArray($userId, self::APP, 'people', $content['people']);
		$this->userConfig->setValueString($userId, self::APP, self::ON, $on ? '1' : '0');
		return [];
	}
}
