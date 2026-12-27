<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCP\ITagManager;

/**
 * What the user says about a photo. Each decision can be taken back.
 */
class Judgement {
	public const KINDS = [
		'mine' => Decisions::MINE,
		'reject' => Decisions::REJECTED,
		'belongs' => Decisions::BELONGS,
	];
	private const AGAINST = ['mine' => 'reject', 'like' => 'reject', 'reject' => 'mine'];

	public function __construct(
		private Decisions $decisions,
		private Photos $photos,
		private ITagManager $tags,
	) {
	}

	/**
	 * A photo cannot be rejected and be a pick or a new favorite, so the later
	 * decision takes the other one back.
	 *
	 * @param string $what a key of KINDS, or like
	 * @param int[] $ids
	 * @param string $collection only for belongs
	 * @return list<int> the photos that changed or already had this decision
	 * @throws Refusal
	 */
	public function decide(string $userId, string $what, bool $on, array $ids, string $collection = ''): array {
		if ($what !== 'like' && !isset(self::KINDS[$what])) {
			throw new Refusal('action');
		}
		if ($what === 'belongs' && preg_match('/^[a-z0-9_-]{1,32}:[0-9a-z-]{1,32}$/D', $collection) !== 1) {
			throw new Refusal('gone');
		}
		$ids = array_keys($this->photos->some($userId, $ids));
		if ($what === 'like') {
			$this->like($userId, $on, $ids);
		} else {
			$this->set($userId, $what, $on, array_map(static fn (int $id): string => $what === 'belongs' ? "$collection:$id" : (string)$id, $ids));
		}
		if ($on && isset(self::AGAINST[$what])) {
			$this->set($userId, self::AGAINST[$what], false, array_map('strval', $ids));
		}
		return $ids;
	}

	/**
	 * @param int[] $ids
	 */
	public function see(string $userId, array $ids): void {
		$this->decisions->add($userId, Decisions::SEEN, array_map('strval', array_keys($this->photos->some($userId, $ids))));
	}

	public function hide(string $userId, string $collection, bool $on): void {
		if ($on) {
			$this->decisions->add($userId, Decisions::HIDDEN, [$collection]);
		} else {
			$this->decisions->remove($userId, Decisions::HIDDEN, [$collection]);
		}
	}

	/**
	 * @param list<string> $objects
	 */
	private function set(string $userId, string $what, bool $on, array $objects): void {
		if ($on) {
			$this->decisions->add($userId, self::KINDS[$what], $objects);
		} else {
			$this->decisions->remove($userId, self::KINDS[$what], $objects);
		}
	}

	/**
	 * @param list<int> $ids
	 * @throws Refusal
	 */
	private function like(string $userId, bool $on, array $ids): void {
		$tags = $this->tags->load('files', [], false, $userId) ?? throw new Refusal('favorites');
		foreach ($ids as $id) {
			$on ? $tags->addToFavorites($id) : $tags->removeFromFavorites($id);
		}
	}
}
