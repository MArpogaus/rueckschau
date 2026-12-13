<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use OCP\SystemTag\TagNotFoundException;

class ApplyService {
	public const JOURNAL = 'journal.tsv';

	public function __construct(
		private ISystemTagManager $tags,
		private ISystemTagObjectMapper $mapper,
		private IRootFolder $root,
		private IAppDataFactory $appData,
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
