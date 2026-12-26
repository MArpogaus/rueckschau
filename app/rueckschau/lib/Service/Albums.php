<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCA\Photos\Album\AlbumMapper;
use OCP\App\IAppManager;
use OCP\IUserManager;
use Psr\Container\ContainerInterface;

class Albums {
	public const MAX = 64;

	public function __construct(
		private Decisions $decisions,
		private FileActions $actions,
		private IUserManager $users,
		private IAppManager $apps,
		private ContainerInterface $container,
	) {
	}

	/**
	 * @return array<int, string> the names of the albums of the user by id; empty without the Photos app
	 */
	public function names(string $userId): array {
		try {
			$names = [];
			foreach ($this->mapper($userId)->getForUser($userId) as $album) {
				$names[$album->getId()] = $album->getTitle();
			}
			return $names;
		} catch (FeedException) {
			return [];
		}
	}

	/**
	 * @throws FeedException when the name is empty
	 */
	public static function name(string $text): string {
		$name = trim(mb_substr(trim(preg_replace('/[\x00-\x1f\x7f\/\s]+/u', ' ', $text) ?? ''), 0, self::MAX));
		if ($name === '') {
			throw new FeedException('album_name');
		}
		return $name;
	}

	/**
	 * @param array<string, mixed> $result
	 */
	public static function title(array $result): string {
		$title = FeedFiles::title($result);
		if ($result['by'] !== 'trip') {
			return $title;
		}
		$dates = $result['open'] ? ' ' . $result['year'] : ', ' . FeedFiles::dates($result);
		return mb_substr($title, 0, self::MAX - mb_strlen($dates)) . $dates;
	}

	/**
	 * @return bool whether the user has the Memories app, which shows albums
	 */
	public function memories(string $userId): bool {
		$user = $this->users->get($userId);
		return $user !== null && $this->apps->isEnabledForUser('memories', $user);
	}

	/**
	 * Add own files to the album of this name; make the album when it is new.
	 *
	 * @param int[] $own
	 * @return int the number of added files
	 * @throws FeedException
	 */
	public function addNamed(string $userId, string $name, array $own): int {
		$mapper = $this->mapper($userId);
		$known = $mapper->getByName($name, $userId);
		$albumId = $known === null ? $mapper->create($userId, $name)->getId() : $known->getId();
		return $this->actions->addToAlbum($userId, $albumId, $own);
	}

	/**
	 * Make a new album with own files. A taken name gets a number.
	 *
	 * @param int[] $own
	 * @return int the id of the album
	 * @throws FeedException
	 */
	public function create(string $userId, string $title, array $own): int {
		$mapper = $this->mapper($userId);
		$base = self::name($title);
		$name = $base;
		for ($n = 2; $mapper->getByName($name, $userId) !== null; $n++) {
			$name = mb_substr($base, 0, self::MAX - 6) . " ($n)";
		}
		$albumId = $mapper->create($userId, $name)->getId();
		$this->actions->addToAlbum($userId, $albumId, $own);
		return $albumId;
	}

	/**
	 * The picks that the user owns, that are not in the album and that no
	 * click offered to it. So a photo that the user took out is not new.
	 *
	 * @param int[] $picks
	 * @return int[]
	 */
	public function newPicks(string $userId, int $albumId, array $picks): array {
		$offered = $this->decisions->of($userId, Decisions::OFFERED_PICK);
		$new = array_filter($picks, static fn (int $fileId): bool => !array_key_exists("$albumId:$fileId", $offered));
		return $this->actions->ownFiles($userId, array_diff($new, $this->actions->albumFiles($userId, $albumId)));
	}

	/**
	 * @param int[] $picks
	 */
	public function offer(string $userId, int $albumId, array $picks): void {
		$this->decisions->add($userId, Decisions::OFFERED_PICK, array_map(static fn (int $fileId): string => "$albumId:$fileId", $picks));
	}

	private function mapper(string $userId): AlbumMapper {
		$user = $this->users->get($userId);
		if ($user === null || !$this->apps->isEnabledForUser('photos', $user)) {
			throw new FeedException('photos_off');
		}
		return $this->container->get(AlbumMapper::class);
	}
}
