<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCA\Photos\Album\AlbumMapper;
use OCA\Photos\Exception\AlreadyInAlbumException;
use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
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
	 * Make the albums of the user hold the picks of the year: one album for the
	 * year and one per trip. Only albums with a stored id change. Refuses
	 * unless the picks of the photos file are exactly $ids and each trip index
	 * of a pick exists in the summary.
	 *
	 * @param int[] $ids
	 * @return array{albums: int, added: int, removed: int, skipped: int}
	 */
	public function setAlbums(string $userId, string $year, array $ids): array {
		$user = $this->users->get($userId);
		if ($user === null || !$this->apps->isEnabledForUser('photos', $user)) {
			throw new RuntimeException($user === null ? 'user not found' : 'the Photos app must be enabled for the user');
		}
		$rows = $this->bridge->photos($year);
		$trips = $this->bridge->summary($year);
		if ($rows === null || $trips === null) {
			throw new RuntimeException("no valid photos and summary files for $year");
		}
		$picks = [];
		foreach ($rows as $row) {
			if ($row['slot'] === 'empty') {
				continue;
			}
			if (!preg_match('/^-?[0-9]+$/D', $row['trip']) || (int)$row['trip'] >= count($trips)) {
				throw new RuntimeException("a pick of the photos file has a trip that the summary does not have");
			}
			$picks[] = $row['fileid'];
		}
		$picks = array_unique($picks);
		$given = array_unique($ids);
		sort($picks);
		sort($given);
		if ($picks !== $given) {
			throw new RuntimeException('the picks of the photos file are not the given file ids');
		}
		$wanted = ["Rückschau $year" => []];
		$bad = [];
		foreach ($rows as $row) {
			if ($row['slot'] === 'empty') {
				continue;
			}
			$wanted["Rückschau $year"][] = $row['fileid'];
			if ((int)$row['trip'] < 0) {
				continue;
			}
			$name = $this->tripName($trips[(int)$row['trip']]);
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

	private function tripName(array $trip): ?string {
		$date = '/^\d{4}-\d{2}-\d{2}$/D';
		if (!preg_match($date, $trip['start']) || !preg_match($date, $trip['end'])) {
			return null;
		}
		$clean = static fn (string $text): string => trim(preg_replace('/[\x00-\x1f\x7f\/ ]+/u', ' ', $text));
		$place = trim(mb_substr($clean($trip['place']), 0, 64));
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
			foreach ($add as $id) {
				try {
					$mapper->addFile($albumId, $id, $userId);
					$added[] = $id;
				} catch (AlreadyInAlbumException) {
				}
			}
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
		foreach ($home->getById($id) as $node) {
			if ($node instanceof File && $node->getOwner()?->getUID() === $userId) {
				return true;
			}
		}
		return false;
	}

	private function journal(string $tag, array $added, array $removed): void {
		$folder = $this->appData->get('rueckschau')->getFolder('/');
		$line = implode("\t", [gmdate('c'), $tag, implode(',', $added), implode(',', $removed)]) . "\n";
		try {
			$file = $folder->getFile(self::JOURNAL);
			$file->putContent($file->getContent() . $line);
		} catch (NotFoundException) {
			$folder->newFile(self::JOURNAL, $line);
		}
	}
}
