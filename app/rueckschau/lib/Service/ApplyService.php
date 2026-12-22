<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCA\Photos\Album\AlbumMapper;
use OCA\Photos\Exception\AlreadyInAlbumException;
use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\DB\Exception;
use OCP\IAppConfig;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\ITagManager;
use OCP\IUserManager;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use OCP\SystemTag\TagNotFoundException;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

class ApplyService {
	public const JOURNAL = 'journal.tsv';
	private const MAX_TRIPS = 366;
	public const WHY = [
		'trash_off' => 'the trash is not enabled for the user',
		'favorites_unreadable' => 'the favorites cannot be read',
		'albums_unreadable' => 'the albums cannot be read',
		'keeper' => 'is the keeper',
		'not_file' => 'not a file that the user owns',
		'favorite' => 'favorite',
		'protected' => 'protected folder',
		'album' => 'in an album',
		'trash_small' => 'larger than the trash takes',
		'keeper_gone' => 'the keeper is gone',
		'changed' => 'changed since the run',
		'pixels' => 'the member has no fewer pixels than the keeper',
		'not_member' => 'not a member of the group or view',
		'trash_failed' => 'the trash did not take the file',
	];

	public function __construct(
		private ISystemTagManager $tags,
		private ISystemTagObjectMapper $mapper,
		private IRootFolder $root,
		private IAppDataFactory $appData,
		private Bridge $bridge,
		private IUserConfig $userConfig,
		private IUserManager $users,
		private IAppManager $apps,
		private ContainerInterface $container,
		private LoggerInterface $logger,
		private IAppConfig $appConfig,
		private ITagManager $tagManager,
	) {
	}

	/**
	 * Make the restricted tag hold exactly the files of the user in $fileIds.
	 *
	 * @param int[] $fileIds
	 * @return array{added: int, removed: int, notChanged: int}
	 */
	public function setTag(string $userId, string $tagName, array $fileIds): array {
		$home = $this->root->getUserFolder($userId);
		$tag = $this->tag($tagName);
		$requested = array_unique($fileIds);
		$have = array_map('intval', $this->mapper->getObjectIdsForTags([$tag->getId()], 'files'));
		$notChanged = 0;
		$add = [];
		foreach (array_diff($requested, $have) as $id) {
			if ($this->owns($home, $userId, $id)) {
				$add[] = $id;
			} else {
				$notChanged++;
			}
		}
		$remove = array_values(array_diff($have, $requested));
		$added = [];
		$removed = [];
		try {
			foreach ($add as $id) {
				$this->mapper->assignTags((string)$id, 'files', [$tag->getId()]);
				$added[] = $id;
			}
			foreach ($remove as $id) {
				$this->mapper->unassignTags((string)$id, 'files', [$tag->getId()]);
				$removed[] = $id;
			}
		} finally {
			$this->journal($tagName, $added, $removed);
		}
		return ['added' => count($added), 'removed' => count($removed), 'notChanged' => $notChanged];
	}

	/**
	 * Make the albums of the user hold the picks of the year: one album with
	 * the picks of the year collection and one per trip with the picks of the
	 * trips collection. Only albums with a stored id change. Refuses unless
	 * the picks of photos-<year>.tsv are exactly $yearIds, the picks of
	 * tripphotos-<year>.tsv are exactly $tripIds with each id once,
	 * summary-<year>.json has at most one trip per day of a year and each
	 * trip index of tripphotos-<year>.tsv exists in summary-<year>.json.
	 *
	 * @param int[] $yearIds
	 * @param int[] $tripIds
	 * @return array{albums: int, added: int, removed: int, skipped: int}
	 */
	public function setAlbums(string $userId, string $year, array $yearIds, array $tripIds): array {
		$user = $this->users->get($userId);
		if ($user === null || !$this->apps->isEnabledForUser('photos', $user)) {
			throw new RuntimeException($user === null ? 'user not found' : 'the Photos app must be enabled for the user');
		}
		$rows = $this->bridge->photos($year);
		$tripRows = $this->bridge->tripPhotos($year);
		$trips = $this->bridge->summary($year);
		if ($rows === null || $tripRows === null || $trips === null) {
			throw new RuntimeException("no valid photos-$year.tsv, tripphotos-$year.tsv and summary-$year.json in the app data; run the year again");
		}
		if (count($trips) > self::MAX_TRIPS) {
			throw new RuntimeException('the summary has more trips than a year has days');
		}
		$picks = self::picks($rows);
		if (!self::same($picks, $yearIds)) {
			throw new RuntimeException("the picks of photos-$year.tsv are not the year ids");
		}
		$tripPicks = self::picks($tripRows);
		if (count($tripPicks) !== count(array_unique($tripPicks)) || !self::same($tripPicks, $tripIds)) {
			throw new RuntimeException("the picks of tripphotos-$year.tsv are not the trip ids, each once");
		}
		$wanted = ["Rückschau $year" => $picks];
		$bad = [];
		foreach ($tripRows as $row) {
			if ($row['slot'] === 'empty') {
				continue;
			}
			if (!preg_match('/^[0-9]+$/D', $row['trip']) || (int)$row['trip'] >= count($trips)) {
				throw new RuntimeException("a pick of tripphotos-$year.tsv has a trip that summary-$year.json does not have");
			}
			$name = $this->tripName($trips[(int)$row['trip']], $year);
			if ($name === null) {
				$bad[$row['trip']] = true;
				continue;
			}
			$wanted[$name][] = $row['fileid'];
		}
		$mapper = $this->container->get(AlbumMapper::class);
		$stored = json_decode($this->userConfig->getValueString($userId, 'rueckschau', 'albums', '', true), true);
		$stored = is_array($stored) ? $stored : [];
		$names = array_unique([...array_keys($wanted), ...array_filter(
			array_keys($stored),
			static fn (string $name): bool => str_starts_with($name, "Reise $year-"),
		)]);
		$home = $this->root->getUserFolder($userId);
		$total = ['albums' => 0, 'added' => 0, 'removed' => 0, 'skipped' => count($bad)];
		try {
			foreach ($names as $name) {
				$ids = array_values(array_unique($wanted[$name] ?? []));
				$id = $this->album($mapper, $userId, $name, $stored, $ids !== []);
				if ($id === null) {
					if ($ids !== []) {
						$total['skipped']++;
						$this->logger->warning("rueckschau: the album $name exists and is not made by the app");
					}
					continue;
				}
				$done = $this->syncAlbum($mapper, $home, $userId, $id, $name, $ids);
				$total['albums']++;
				$total['added'] += $done['added'];
				$total['removed'] += $done['removed'];
				$total['skipped'] += $done['skipped'];
			}
		} finally {
			$this->userConfig->setValueString($userId, 'rueckschau', 'albums', json_encode($stored, JSON_UNESCAPED_UNICODE), true);
		}
		return $total;
	}

	/**
	 * Check each member of the groups of copies. A null value means that the
	 * member may go to the trash now; a key of WHY says why it may not. A file
	 * that is newer than $since (the time of the copies file) changed after
	 * the run and is refused.
	 *
	 * @param array<int, array{keeper: array{fileid: int, w: int, h: int}, members: list<array{fileid: int, w: int, h: int}>}> $groups by group id
	 * @return array<int, array<int, ?string>> by group id, then member file id
	 */
	public function copyVerdicts(string $userId, array $groups, int $since): array {
		$members = array_merge([], ...array_map(static fn (array $group): array => array_column($group['members'], 'fileid'), array_values($groups)));
		$base = $this->deleteVerdicts($userId, $members, $since);
		$home = $this->root->getUserFolder($userId);
		$verdicts = [];
		foreach ($groups as $id => $group) {
			$keeper = $group['keeper'];
			$keeperNode = $this->file($home, $userId, $keeper['fileid']);
			foreach ($group['members'] as $member) {
				$why = $base[$member['fileid']];
				$verdicts[$id][$member['fileid']] = match (true) {
					in_array($why, ['trash_off', 'favorites_unreadable'], true) => $why,
					$member['fileid'] === $keeper['fileid'] => 'keeper',
					default => self::keeperCheck($why, $keeperNode, $since)
						?? ($member['w'] * $member['h'] >= $keeper['w'] * $keeper['h'] ? 'pixels' : null),
				};
			}
		}
		return $verdicts;
	}

	/**
	 * Check each file that may go to the trash while its keeper stays: the
	 * checks of deleteVerdicts, then the keeper must exist and must not be
	 * newer than $since.
	 *
	 * @param array<int, int> $keepers keeper file id by file id
	 * @return array<int, ?string> by file id: null when the file may go to the trash, else a key of WHY
	 */
	public function keeperVerdicts(string $userId, array $keepers, int $since): array {
		$base = $this->deleteVerdicts($userId, array_keys($keepers), $since);
		$home = $this->root->getUserFolder($userId);
		$nodes = [];
		$verdicts = [];
		foreach ($keepers as $id => $keeper) {
			if (!array_key_exists($keeper, $nodes)) {
				$nodes[$keeper] = $this->file($home, $userId, $keeper);
			}
			$verdicts[$id] = self::keeperCheck($base[$id], $nodes[$keeper], $since);
		}
		return $verdicts;
	}

	/**
	 * The verdict of deleteVerdicts, then the keeper must exist and must
	 * not be newer than $since.
	 */
	private static function keeperCheck(?string $why, ?File $keeper, int $since): ?string {
		return match (true) {
			$why !== null && $why !== 'changed' => $why,
			$keeper === null => 'keeper_gone',
			$why === 'changed' || $keeper->getMTime() > $since => 'changed',
			default => null,
		};
	}

	/**
	 * Delete the checked members of one group of the year through Nextcloud,
	 * which moves them to the trash of the user. The result says where each
	 * file went (see trash).
	 *
	 * @param int[] $ids
	 * @return array{trashed: int[], deleted: int[], refused: array<int, string>} refused by file id, with a key of WHY
	 */
	public function trashCopies(string $userId, string $year, int $group, array $ids): array {
		$found = $this->bridge->copies($year)[$group] ?? null;
		if ($found === null) {
			throw new MissingGroupException("no group $group in the copies file of $year");
		}
		$verdicts = $this->copyVerdicts($userId, [$group => $found], $this->bridge->copiesTime($year))[$group];
		return $this->trash($userId, $ids, $verdicts, "$year:$group");
	}

	/**
	 * Check each delete candidate of a feed view, and each member of a group
	 * of copies. A null value means that the file may go to the trash now; a
	 * key of WHY says why it may not. A file that is newer than $since (the
	 * time of the engine file) changed after the run. A file in an album of
	 * any user stays. A file that the trash refuses for its size stays,
	 * because a delete that the trash refuses deletes the file for good.
	 *
	 * @param int[] $ids
	 * @return array<int, ?string> by file id
	 */
	public function deleteVerdicts(string $userId, array $ids, int $since): array {
		$user = $this->users->get($userId);
		$trash = $user !== null && $this->apps->isEnabledForUser('files_trashbin', $user);
		$home = $this->root->getUserFolder($userId);
		$favorites = $this->tagManager->load('files', [], false, $userId)?->getFavorites();
		$folders = $this->protectedFolders();
		$limit = $this->trashLimit($userId);
		try {
			$albums = $this->container->get(AlbumMapper::class);
		} catch (\Throwable) {
			$albums = null;
		}
		$verdicts = [];
		foreach (array_unique($ids) as $id) {
			$node = $this->file($home, $userId, $id);
			$verdicts[$id] = match (true) {
				!$trash => 'trash_off',
				!is_array($favorites) => 'favorites_unreadable',
				$albums === null => 'albums_unreadable',
				$node === null => 'not_file',
				in_array($id, $favorites, true) => 'favorite',
				$this->isProtected($home->getRelativePath($node->getPath()), $folders) => 'protected',
				$albums->getForFile($id) !== [] => 'album',
				$limit >= 0 && $node->getSize() >= $limit => 'trash_small',
				$node->getMTime() > $since => 'changed',
				default => null,
			};
		}
		return $verdicts;
	}

	/**
	 * The size from which the trash refuses a file of the user, as the trash
	 * app reads it: the user value, else the app value; -1 means no limit.
	 */
	private function trashLimit(string $userId): float {
		$user = $this->userConfig->getValueString($userId, 'files_trashbin', 'trashbin_size', '-1');
		if (is_numeric($user) && (float)$user > -1) {
			return (float)$user;
		}
		$app = $this->appConfig->getValueString('files_trashbin', 'trashbin_size', '-1');
		return is_numeric($app) ? (float)$app : -1.0;
	}

	/**
	 * Delete candidates of a feed view through Nextcloud, which moves them to
	 * the trash of the user. A candidate goes only while its keeper exists.
	 * The result says where each file went (see trash).
	 *
	 * @param int[] $ids
	 * @param array<int, int> $keepers keeper file id by file id
	 * @return array{trashed: int[], deleted: int[], refused: array<int, string>} refused by file id, with a key of WHY
	 */
	public function trashFiles(string $userId, array $ids, array $keepers, int $since, string $label): array {
		return $this->trash($userId, $ids, $this->keeperVerdicts($userId, $keepers, $since), $label);
	}

	/**
	 * Add files to an album of the user. Files in the album stay as they are.
	 *
	 * @param int[] $ids
	 * @return int the number of added files
	 */
	public function addToAlbum(string $userId, int $albumId, string $name, array $ids): int {
		$mapper = $this->container->get(AlbumMapper::class);
		$have = array_map(static fn ($file): int => $file->getFileId(), $mapper->getForAlbumIdAndUserWithFiles($albumId, $userId, []));
		$added = [];
		try {
			$this->addFiles($mapper, $albumId, $userId, array_diff($ids, $have), $added);
		} finally {
			if ($added !== []) {
				$this->journal("album:feed:$userId:$name", $added, []);
			}
		}
		return count($added);
	}

	/**
	 * @param int[] $ids
	 * @return int[] the ids of files that the user owns; an album of Photos takes only these
	 */
	public function ownFiles(string $userId, array $ids): array {
		$home = $this->root->getUserFolder($userId);
		return array_values(array_filter($ids, fn (int $id): bool => $this->owns($home, $userId, $id)));
	}

	/**
	 * Clean a text for an album name: no control characters, no slash and
	 * single spaces.
	 */
	public static function cleanName(string $text): string {
		return trim(preg_replace('/[\x00-\x1f\x7f\/\s]+/u', ' ', $text) ?? '');
	}

	/**
	 * @return int[] the groups of the year that the user skipped
	 */
	public function skippedGroups(string $userId, string $year): array {
		$stored = json_decode($this->userConfig->getValueString($userId, 'rueckschau', "skipped-$year", '[]', true), true);
		return is_array($stored) ? array_map('intval', $stored) : [];
	}

	public function skipGroup(string $userId, string $year, int $group): void {
		$skipped = array_values(array_unique([...$this->skippedGroups($userId, $year), $group]));
		$this->userConfig->setValueString($userId, 'rueckschau', "skipped-$year", json_encode($skipped), true);
	}

	/**
	 * @return string[] path prefixes relative to the files root of the user
	 */
	public function protectedFolders(): array {
		$stored = json_decode($this->appConfig->getValueString('rueckschau', 'protected_folders', '[]'), true);
		return is_array($stored) ? array_values(array_filter($stored, 'is_string')) : [];
	}

	/**
	 * @param string $lines one folder per line
	 * @throws RuntimeException when a line has a . or .. segment
	 */
	public function setProtectedFolders(string $lines): void {
		$folders = [];
		foreach (preg_split('/\R/u', $lines) ?: [] as $line) {
			$segments = array_values(array_filter(explode('/', trim($line)), static fn (string $part): bool => $part !== ''));
			if (array_intersect($segments, ['.', '..']) !== []) {
				throw new RuntimeException("a folder must not have a . or .. segment: $line");
			}
			if ($segments !== []) {
				$folders[] = '/' . implode('/', $segments);
			}
		}
		$this->appConfig->setValueString('rueckschau', 'protected_folders', json_encode(array_values(array_unique($folders)), JSON_UNESCAPED_UNICODE));
	}

	private function isProtected(?string $path, array $folders): bool {
		if ($path === null) {
			return true;
		}
		$path = mb_strtolower($path);
		foreach ($folders as $folder) {
			$folder = mb_strtolower($folder);
			if ($path === $folder || str_starts_with($path, $folder . '/')) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Delete each passed file through Nextcloud, so that the trash app and
	 * the listeners of other apps see the delete. The trash app deletes a
	 * file for good when its move fails or another app keeps the file out
	 * of the trash. So the result reads where each file went: refused when
	 * it stays in the files of the user, trashed when Nextcloud still holds
	 * it (in the trash), deleted when it is gone.
	 *
	 * @param int[] $ids
	 * @param array<int, ?string> $verdicts by file id
	 * @return array{trashed: int[], deleted: int[], refused: array<int, string>}
	 */
	private function trash(string $userId, array $ids, array $verdicts, string $label): array {
		$home = $this->root->getUserFolder($userId);
		$trashed = [];
		$deleted = [];
		$refused = [];
		try {
			foreach (array_unique($ids) as $id) {
				$why = array_key_exists($id, $verdicts) ? $verdicts[$id] : 'not_member';
				$why ??= $this->delete($home, $userId, $id);
				match ($why) {
					'trashed' => $trashed[] = $id,
					'deleted' => $deleted[] = $id,
					default => $refused[$id] = $why,
				};
			}
		} finally {
			if ($trashed !== [] || $refused !== []) {
				$this->journal("trash:$label", $trashed, array_keys($refused));
			}
			if ($deleted !== []) {
				$this->journal("deleted:$label", $deleted, []);
			}
		}
		return ['trashed' => $trashed, 'deleted' => $deleted, 'refused' => $refused];
	}

	/**
	 * @param int[] $ids
	 * @param int[] $added the ids that the album took, filled as the adds go
	 */
	private function addFiles(AlbumMapper $mapper, int $albumId, string $userId, array $ids, array &$added): void {
		foreach ($ids as $id) {
			try {
				$mapper->addFile($albumId, $id, $userId);
				$added[] = $id;
			} catch (AlreadyInAlbumException) {
			} catch (Exception $e) {
				if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $e;
				}
			}
		}
	}

	/**
	 * @return string trashed, deleted or trash_failed
	 */
	private function delete(Folder $home, string $userId, int $id): string {
		try {
			$this->file($home, $userId, $id)?->delete();
		} catch (\Throwable $e) {
			$this->logger->warning('rueckschau: the delete failed: ' . $e->getMessage());
		}
		if ($this->file($home, $userId, $id) !== null) {
			return 'trash_failed';
		}
		return $this->root->getFirstNodeById($id) === null ? 'deleted' : 'trashed';
	}

	private function file(Folder $home, string $userId, int $id): ?File {
		foreach ($home->getById($id) as $node) {
			if ($node instanceof File && $node->getOwner()?->getUID() === $userId) {
				return $node;
			}
		}
		return null;
	}

	/**
	 * @return int[] the file ids of the rows with a slot other than empty
	 */
	private static function picks(array $rows): array {
		return array_column(array_filter($rows, static fn (array $row): bool => $row['slot'] !== 'empty'), 'fileid');
	}

	private static function same(array $a, array $b): bool {
		$a = array_values(array_unique($a));
		$b = array_values(array_unique($b));
		sort($a);
		sort($b);
		return $a === $b;
	}

	private function tripName(array $trip, string $year): ?string {
		$date = '/^' . $year . '-\d{2}-\d{2}$/D';
		if (!preg_match($date, $trip['start']) || !preg_match($date, $trip['end'])) {
			return null;
		}
		$place = trim(mb_substr(self::cleanName($trip['place']), 0, 64));
		$name = 'Reise ' . $trip['start'] . ' bis ' . $trip['end'];
		return $place === '' ? $name : "$name ($place)";
	}

	private function album(AlbumMapper $mapper, string $userId, string $name, array &$stored, bool $create): ?int {
		$known = isset($stored[$name]) ? $mapper->get((int)$stored[$name]) : null;
		if ($known !== null && $known->getUserId() === $userId) {
			return $known->getId();
		}
		unset($stored[$name]);
		if (!$create || $mapper->getByName($name, $userId) !== null) {
			return null;
		}
		$stored[$name] = $mapper->create($userId, $name)->getId();
		return $stored[$name];
	}

	/**
	 * @param int[] $ids
	 * @return array{added: int, removed: int, skipped: int}
	 */
	private function syncAlbum(AlbumMapper $mapper, Folder $home, string $userId, int $albumId, string $name, array $ids): array {
		$files = $mapper->getForAlbumIdAndUserWithFiles($albumId, $userId, []);
		$have = array_map(static fn ($file): int => $file->getFileId(), $files);
		$mine = array_map(
			static fn ($file): int => $file->getFileId(),
			array_filter($files, static fn ($file): bool => $file->getOwner() === $userId),
		);
		$add = array_filter(array_diff($ids, $have), fn (int $id): bool => $this->owns($home, $userId, $id));
		$skipped = count(array_diff($ids, $have)) - count($add);
		$remove = array_values(array_diff($mine, $ids));
		$added = [];
		$removed = [];
		try {
			$this->addFiles($mapper, $albumId, $userId, $add, $added);
			foreach ($remove as $id) {
				$mapper->removeFile($albumId, $id);
				$removed[] = $id;
			}
		} finally {
			if ($added !== [] || $removed !== []) {
				$this->journal("album:$name", $added, $removed);
			}
		}
		return ['added' => count($added), 'removed' => count($removed), 'skipped' => $skipped];
	}

	private function tag(string $name): ISystemTag {
		try {
			return $this->tags->getTag($name, true, false);
		} catch (TagNotFoundException) {
			return $this->tags->createTag($name, true, false);
		}
	}

	private function owns(Folder $home, string $userId, int $id): bool {
		return $this->file($home, $userId, $id) !== null;
	}

	private function journal(string $tag, array $added, array $removed): void {
		$line = implode("\t", [gmdate('c'), $tag, implode(',', $added), implode(',', $removed)]) . "\n";
		try {
			$folder = $this->appData->get('rueckschau')->getFolder('/');
			try {
				$file = $folder->getFile(self::JOURNAL);
				$file->putContent($file->getContent() . $line);
			} catch (NotFoundException) {
				$folder->newFile(self::JOURNAL, $line);
			}
		} catch (\Throwable $e) {
			$this->logger->error('rueckschau: the journal line was not written (' . trim($line) . '): ' . $e->getMessage());
		}
	}
}
