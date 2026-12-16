<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCP\Config\IUserConfig;
use OCP\IUserManager;
use RuntimeException;

class FeedSettings {
	public const APP = 'rueckschau';
	public const ON = 'feed';
	public const KEYS = ['scopes', 'book_years', 'assisted_years'];

	public function __construct(
		private IUserConfig $userConfig,
		private IUserManager $users,
	) {
	}

	/**
	 * @return string[] the enabled users with the feed on, sorted
	 */
	public function users(): array {
		$found = [];
		foreach ($this->userConfig->searchUsersByValueString(self::APP, self::ON, '1') as $uid) {
			if ($this->users->get($uid)?->isEnabled()) {
				$found[] = $uid;
			}
		}
		sort($found, SORT_STRING);
		return $found;
	}

	/**
	 * @return array<string, mixed> the stored keys of the scopes file of the user
	 */
	public function file(string $userId): array {
		if ($this->users->get($userId) === null) {
			throw new RuntimeException("no user $userId");
		}
		$file = [];
		foreach (self::KEYS as $key) {
			$raw = $this->userConfig->getValueString($userId, self::APP, $key, '');
			if ($raw === '') {
				continue;
			}
			$value = json_decode($raw, true);
			if (!is_array($value) || !array_is_list($value)) {
				throw new RuntimeException("the stored $key of $userId is no JSON list");
			}
			$file[$key] = $value;
		}
		return $file;
	}

	public function on(string $userId): bool {
		return $this->userConfig->getValueString($userId, self::APP, self::ON, '') === '1';
	}

	/**
	 * Check the scopes file with the rules of the engine and store it with
	 * the switch. Nothing is stored when the check finds an error.
	 *
	 * @param array<string, mixed> $content
	 * @return array<string, string> the errors of ScopeRules::check
	 */
	public function save(string $userId, bool $on, array $content): array {
		$errors = ScopeRules::check($content);
		if ($errors !== []) {
			return $errors;
		}
		foreach (self::KEYS as $key) {
			if (array_key_exists($key, $content)) {
				$this->userConfig->setValueString($userId, self::APP, $key, json_encode($content[$key], JSON_UNESCAPED_UNICODE));
			} else {
				$this->userConfig->deleteUserConfig($userId, self::APP, $key);
			}
		}
		$this->userConfig->setValueString($userId, self::APP, self::ON, $on ? '1' : '0');
		return [];
	}
}
