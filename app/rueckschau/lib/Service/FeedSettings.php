<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCA\Rueckschau\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\IUserManager;
use RuntimeException;

class FeedSettings {
	private const APP = Application::APP_ID;
	public const ON = 'feed';

	public function __construct(
		private IUserConfig $userConfig,
		private IUserManager $users,
		private IAppManager $apps,
	) {
	}

	/**
	 * @return string[] the enabled users with the app and the feed on, sorted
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
	 * @return array<string, mixed> the scopes file of the user, empty for the defaults
	 */
	public function file(string $userId): array {
		if ($this->users->get($userId) === null) {
			throw new RuntimeException("no user $userId");
		}
		$raw = $this->userConfig->getValueString($userId, self::APP, 'scopes', '');
		if ($raw === '') {
			return [];
		}
		$scopes = json_decode($raw, true);
		if (!is_array($scopes) || !array_is_list($scopes)) {
			throw new RuntimeException("the stored scopes of $userId are no JSON list");
		}
		return ['scopes' => $scopes];
	}

	public function on(string $userId): bool {
		return $this->userConfig->getValueString($userId, self::APP, self::ON, '') === '1';
	}

	/**
	 * Check the scopes file with the rules of the engine and store it with
	 * the switch. Nothing is stored when the check finds an error. Scopes
	 * that equal the defaults are not stored, so a new default reaches the
	 * user.
	 *
	 * @param array<string, mixed> $content
	 * @return array<string, string> the errors of ScopeRules::check
	 */
	public function save(string $userId, bool $on, array $content): array {
		$errors = ScopeRules::check($content);
		if ($errors !== []) {
			return $errors;
		}
		$scopes = $content['scopes'] ?? ScopeRules::DEFAULT;
		if ($scopes === ScopeRules::DEFAULT) {
			$this->userConfig->deleteUserConfig($userId, self::APP, 'scopes');
		} else {
			$this->userConfig->setValueString($userId, self::APP, 'scopes', json_encode($scopes, JSON_UNESCAPED_UNICODE));
		}
		$this->userConfig->setValueString($userId, self::APP, self::ON, $on ? '1' : '0');
		return [];
	}
}
