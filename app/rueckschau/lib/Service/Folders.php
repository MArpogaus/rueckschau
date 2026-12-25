<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;

class Folders {
	public function __construct(
		private IAppConfig $appConfig,
		private IUserManager $users,
		private IRootFolder $root,
	) {
	}

	/**
	 * A value that is no list of plain paths protects all files.
	 *
	 * @return string[] path prefixes relative to the files root of the user
	 */
	public function all(): array {
		$stored = json_decode($this->appConfig->getValueString('rueckschau', 'protected_folders', '[]'), true);
		return array_values(array_map(static function (mixed $entry): string {
			$path = is_string($entry) ? trim(\Normalizer::normalize($entry) ?: $entry) : '';
			$segments = array_filter(explode('/', $path), static fn (string $part): bool => $part !== '');
			return '/' . (array_intersect($segments, ['.', '..']) === [] ? implode('/', $segments) : '');
		}, is_array($stored) ? $stored : ['/']));
	}

	/**
	 * @param string $lines one folder per line
	 */
	public function set(string $lines): void {
		$folders = array_filter(preg_split('/\R/u', $lines) ?: ['/'], static fn (string $line): bool => trim($line) !== '');
		$this->appConfig->setValueString('rueckschau', 'protected_folders', json_encode(array_values($folders), JSON_UNESCAPED_UNICODE));
	}

	/**
	 * @return string[] the protected folders that no user has, for example after a typing error
	 */
	public function unknown(): array {
		$unknown = $this->all();
		$this->users->callForSeenUsers(function (IUser $user) use (&$unknown): bool {
			$home = $this->root->getUserFolder($user->getUID());
			$unknown = array_filter($unknown, static fn (string $path): bool => !self::has($home, $path));
			return $unknown !== [];
		});
		return array_values($unknown);
	}

	/**
	 * @param string[] $folders the result of all
	 */
	public static function covers(?string $path, array $folders): bool {
		if ($path === null) {
			return true;
		}
		foreach ($folders as $folder) {
			if (str_starts_with(mb_strtolower("$path/"), mb_strtolower(rtrim($folder, '/') . '/'))) {
				return true;
			}
		}
		return false;
	}

	private static function has(Folder $folder, string $path): bool {
		$found = [$folder];
		foreach (array_filter(explode('/', mb_strtolower($path)), static fn (string $part): bool => $part !== '') as $name) {
			$children = array_merge(...array_map(static fn (Folder $parent): array => $parent->getDirectoryListing(), $found));
			$found = array_filter($children, static fn ($node): bool => $node instanceof Folder && mb_strtolower($node->getName()) === $name);
		}
		return $found !== [];
	}
}
