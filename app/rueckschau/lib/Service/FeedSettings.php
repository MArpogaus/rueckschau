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
}
