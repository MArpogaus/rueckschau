<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCA\Rueckschau\TaskProcessing\FaceProvider;
use OCP\IUserManager;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;

/**
 * Give the faces that photosieve found to Recognize.
 */
class Faces {
	private const TASKS = 20;
	private const WAIT = 3 * 24 * 3600;
	private const MIN_SIZE = 0.03;
	private const MAX_YAW = 50.0;

	public function __construct(
		private IManager $tasks,
		private IUserManager $users,
		private Exchange $exchange,
		private Photos $photos,
	) {
	}

	/**
	 * Answer the waiting tasks. A task with a photo that photosieve did not
	 * search for faces yet waits for a later night, at most for WAIT seconds.
	 *
	 * @param list<string> $userIds the users who turned Rückschau on
	 * @return array{answered: int, waiting: int, missing: int} missing counts the photos in the answers that nobody searched
	 */
	public function answer(array $userIds): array {
		$graded = [];
		foreach ($userIds as $userId) {
			$user = $this->users->get($userId);
			if ($user !== null && $this->exchange->hasNewFaces($user)) {
				$graded += $this->photos->versions($userId);
			}
		}
		$count = ['answered' => 0, 'waiting' => 0, 'missing' => 0];
		$seen = [];
		while (($tasks = $this->tasks->getNextScheduledTasks([FaceProvider::TYPE], $seen, self::TASKS)) !== []) {
			$ready = [];
			foreach ($tasks as $task) {
				$seen[] = (int)$task->getId();
				$missing = count(array_diff_key(array_flip(self::files($task)), $graded));
				if ($missing > 0 && (int)$task->getScheduledAt() > time() - self::WAIT) {
					$count['waiting']++;
				} else {
					$count['missing'] += $missing;
					$ready[] = $task;
				}
			}
			$faces = $this->faces($userIds, array_flip(array_merge([], ...array_map(self::files(...), $ready))));
			foreach ($ready as $task) {
				$output = array_map(static fn (int $id): string => implode("\n", $faces[$id] ?? []), self::files($task));
				$this->tasks->setTaskResult((int)$task->getId(), null, ['output' => $output]);
				$count['answered']++;
			}
		}
		return $count;
	}

	/**
	 * @return list<int>
	 */
	private static function files(Task $task): array {
		return array_map('intval', array_values($task->getInput()['input'] ?? []));
	}

	/**
	 * The faces of some photos as Recognize reads them. A photo that two
	 * users can open counts once. Small faces and faces from the side stay
	 * out, because Recognize never groups the first and mixes up the second.
	 *
	 * @param list<string> $userIds
	 * @param array<int, int> $wanted by file id
	 * @return array<int, list<string>> one JSON text per face, by file id
	 */
	private function faces(array $userIds, array $wanted): array {
		$found = [];
		foreach ($userIds as $userId) {
			$user = $this->users->get($userId);
			$known = $found;
			foreach ($user === null || $wanted === [] ? [] : $this->exchange->faces($user) as $id => $face) {
				if (!isset($wanted[$id]) || isset($known[$id]) || !self::isClear($face)) {
					continue;
				}
				$found[$id][] = json_encode([
					'x' => (float)$face['x'],
					'y' => (float)$face['y'],
					'width' => (float)$face['width'],
					'height' => (float)$face['height'],
					'score' => (float)$face['score'],
					'vector' => array_map(static fn (float $value): float => round($value, 6), array_values(unpack('g*', base64_decode($face['vector'])))),
				], JSON_THROW_ON_ERROR);
			}
		}
		return $found;
	}

	/**
	 * @param array<string, string> $face
	 */
	private static function isClear(array $face): bool {
		return $face['vector'] !== '' && $face['yaw'] !== ''
			&& min((float)$face['width'], (float)$face['height']) >= self::MIN_SIZE
			&& abs((float)$face['yaw']) <= self::MAX_YAW;
	}
}
