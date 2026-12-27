<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCA\Rueckschau\Source\Memories;
use OCA\Rueckschau\Source\Recognize;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IPreview;
use OCP\ITagManager;
use OCP\IUser;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The folder that the app shares with photosieve. The app writes the photos
 * and reads the grades. All files are tables with tabs and a header.
 */
class Exchange {
	private const SIZE = 1024;
	private const PHOTO = ['id', 'path', 'version', 'name', 'taken', 'lat', 'lon', 'width', 'height', 'own', 'liked'];
	private const FACE = ['id', 'x', 'y', 'width', 'height', 'person'];

	public function __construct(
		private Memories $memories,
		private Recognize $recognize,
		private Photos $photos,
		private IRootFolder $root,
		private IPreview $previews,
		private ITagManager $tags,
		private Decisions $decisions,
		private IConfig $config,
		private LoggerInterface $logger,
	) {
	}

	public function dir(IUser $user): string {
		$uid = $user->getUID();
		if (preg_match('/^[A-Za-z0-9_.@-]+$/D', $uid) !== 1 || $uid === '.' || $uid === '..') {
			throw new RuntimeException('this user id cannot be a folder name');
		}
		$data = rtrim($this->config->getSystemValueString('datadirectory'), '/');
		return $data . '/appdata_' . $this->config->getSystemValueString('instanceid') . "/rueckschau/$uid";
	}

	/**
	 * Write the photos of the user, the newest first, and the faces with a
	 * name. A new or changed photo gets a preview, up to a limit per run. The
	 * others have an empty path, so photosieve takes what it stored before.
	 * Without a store each photo counts as new.
	 *
	 * @return array{photos: int, previews: int, faces: int}
	 */
	public function export(IUser $user, int $limit): array {
		$dir = $this->dir($user);
		$this->clear("$dir/previews");
		$graded = is_file("$dir/store.sqlite") ? $this->photos->versions($user->getUID()) : [];
		$favorites = array_flip($this->tags->load('files', [], false, $user->getUID())?->getFavorites() ?: []);
		$trashed = array_keys($this->decisions->of($user->getUID(), Decisions::TRASHED_PHOTO));
		$photos = iterator_to_array($this->memories->photos($user));
		krsort($photos);
		$rows = [];
		$count = 0;
		foreach ($photos as $id => $photo) {
			$path = '';
			if ($count < $limit && ($graded[$id] ?? null) !== $photo['version'] && $this->preview($user, $id, "$dir/previews/$id")) {
				$path = "previews/$id";
				$count++;
			}
			$rows[] = [...$photo, 'id' => $id, 'path' => $path, 'own' => (int)$photo['own'], 'liked' => (int)isset($favorites[$id])];
		}
		$faces = $this->recognize->faces($user->getUID());
		self::write("$dir/named.tsv", self::FACE, $faces);
		self::write("$dir/photos.tsv", self::PHOTO, $rows);
		$this->decisions->remove($user->getUID(), Decisions::TRASHED_PHOTO, array_map('strval', array_intersect(array_keys($photos), $trashed)));
		return ['photos' => count($rows), 'previews' => $count, 'faces' => count($faces)];
	}

	/**
	 * Replace the grades of the user with the ones that photosieve wrote.
	 * The faces of the last night go away, because they do not fit new photos.
	 *
	 * @return int the number of photos
	 * @throws RuntimeException when the grades do not belong to the last export; the old grades then stay
	 */
	public function import(IUser $user): int {
		$dir = $this->dir($user);
		$photos = iterator_to_array(self::read("$dir/photos.tsv", self::PHOTO));
		$grades = iterator_to_array(self::read("$dir/grades.tsv", ['id', 'version', ...Photos::LABELS, ...Photos::GRADES]));
		if ($photos === [] || array_diff_key($photos, $grades) !== [] || array_diff_key($grades, $photos) !== []) {
			throw new RuntimeException('the grades and the photos do not match');
		}
		$places = $this->memories->places($user);
		$rows = [];
		foreach ($grades as $id => $grade) {
			$rows[$id] = ($places[$id] ?? []) + $grade + $photos[$id];
		}
		$this->photos->replace($user->getUID(), $rows);
		$trashed = array_keys($this->decisions->of($user->getUID(), Decisions::TRASHED_PHOTO));
		$this->decisions->remove($user->getUID(), Decisions::TRASHED_PHOTO, array_map('strval', array_diff($trashed, array_keys($rows))));
		$this->clear("$dir/previews");
		if (is_file("$dir/faces.tsv")) {
			unlink("$dir/faces.tsv");
		}
		return count($rows);
	}

	/**
	 * @return iterable<int, array<string, string>> the faces that photosieve found, by file id; an id comes once per face
	 */
	public function faces(IUser $user): iterable {
		$path = $this->dir($user) . '/faces.tsv';
		return is_file($path) ? self::read($path, ['id', 'x', 'y', 'width', 'height', 'score', 'yaw', 'vector']) : [];
	}

	/**
	 * @return bool whether the step for the faces was complete after the last import
	 */
	public function hasFaces(IUser $user): bool {
		return is_file($this->dir($user) . '/faces.tsv');
	}

	public function forget(IUser $user): void {
		try {
			$dir = $this->dir($user);
		} catch (RuntimeException) {
			return;
		}
		if (is_dir($dir)) {
			$this->clear("$dir/previews");
			rmdir("$dir/previews");
			$this->clear($dir);
			rmdir($dir);
		}
	}

	private function preview(IUser $user, int $id, string $path): bool {
		try {
			$file = $this->root->getUserFolder($user->getUID())->getFirstNodeById($id);
			return $file instanceof File
				&& file_put_contents($path, $this->previews->getPreview($file, self::SIZE, self::SIZE)->getContent()) !== false;
		} catch (\Throwable $e) {
			$this->logger->info("rueckschau: no preview for the file $id: " . $e->getMessage());
			return false;
		}
	}

	private function clear(string $dir): void {
		if (!is_dir($dir) && !mkdir($dir, 0o700, true)) {
			throw new RuntimeException("cannot make the folder $dir");
		}
		foreach (new \FilesystemIterator($dir) as $file) {
			unlink($file->getPathname());
		}
	}

	/**
	 * @param list<string> $columns
	 * @param iterable<array<string, mixed>> $rows
	 */
	private static function write(string $path, array $columns, iterable $rows): void {
		is_link("$path.part") || is_file("$path.part") ? unlink("$path.part") : null;
		$out = fopen("$path.part", 'xb');
		if ($out === false) {
			throw new RuntimeException("cannot write $path");
		}
		$written = fwrite($out, implode("\t", $columns) . "\n") !== false;
		foreach ($rows as $row) {
			$cells = array_map(static fn (string $name): string => preg_replace('/[\t\r\n]+/', ' ', (string)$row[$name]), $columns);
			$written = $written && fwrite($out, implode("\t", $cells) . "\n") !== false;
		}
		if (!fclose($out) || !$written || !rename("$path.part", $path)) {
			throw new RuntimeException("cannot write $path");
		}
	}

	/**
	 * @param list<string> $columns the columns that must be there
	 * @return \Generator<int, array<string, string>> by file id
	 */
	private static function read(string $path, array $columns): \Generator {
		$in = is_file($path) ? fopen($path, 'rb') : false;
		if ($in === false) {
			throw new RuntimeException("cannot read $path");
		}
		$names = explode("\t", rtrim((string)fgets($in), "\n"));
		if (array_diff($columns, $names) !== []) {
			throw new RuntimeException("$path misses columns: " . implode(', ', array_diff($columns, $names)));
		}
		while (($line = fgets($in)) !== false) {
			$cells = explode("\t", rtrim($line, "\n"));
			if (count($cells) !== count($names) || !ctype_digit($cells[array_search('id', $names, true)])) {
				throw new RuntimeException("$path has a broken row");
			}
			$row = array_combine($names, $cells);
			yield (int)$row['id'] => $row;
		}
		fclose($in);
	}
}
