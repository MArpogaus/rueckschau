<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCA\Rueckschau\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\DB\Exception;
use OCP\IDBConnection;
use OCP\IUserManager;
use RuntimeException;

class FeedSettings {
	private const APP = Application::APP_ID;
	public const ON = 'feed';
	private const TASTE = 'taste';
	private const UNCERTAIN = 'uncertain';

	public function __construct(
		private IUserConfig $userConfig,
		private IUserManager $users,
		private IAppManager $apps,
		private IDBConnection $db,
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
		return array_filter([
			'scopes' => $this->userConfig->getValueArray($userId, self::APP, 'scopes'),
			'people' => $this->userConfig->getValueArray($userId, self::APP, 'people'),
		]);
	}

	/**
	 * The people that the user named in Recognize.
	 *
	 * @return array<string, int> the number of photos by name, the most first; empty without Recognize
	 */
	public function people(string $userId): array {
		$query = $this->db->getQueryBuilder();
		$query->select('c.title')
			->selectAlias($query->createFunction('COUNT(DISTINCT ' . $query->getColumnName('d.file_id') . ')'), 'photos')
			->from('recognize_face_clusters', 'c')
			->innerJoin('c', 'recognize_face_detections', 'd', $query->expr()->eq('d.cluster_id', 'c.id'))
			->where($query->expr()->eq('c.user_id', $query->createNamedParameter($userId)))
			->andWhere($query->expr()->eq('d.user_id', $query->createNamedParameter($userId)))
			->andWhere($query->expr()->neq('c.title', $query->createNamedParameter('')))
			->groupBy('c.title')
			->orderBy('photos', 'DESC')
			->addOrderBy('c.title');
		try {
			$rows = $query->executeQuery()->fetchAll();
		} catch (Exception) {
			return [];
		}
		return array_map('intval', array_column($rows, 'photos', 'title'));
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
	 * Check the scopes file with the rules of the engine and store it with
	 * the switch. Nothing is stored when the check finds an error. Scopes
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
