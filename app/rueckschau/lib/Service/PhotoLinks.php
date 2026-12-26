<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

use OCP\IURLGenerator;

class PhotoLinks {
	public function __construct(
		private IURLGenerator $urls,
	) {
	}

	/**
	 * What the template shot needs to show a photo.
	 *
	 * @param array<int, array{path: string, mime: string, etag: string}> $details the result of FeedService::details
	 * @return array{fileid: int, thumb: string, open: string, file: ?array{path: string, mime: string, etag: string}}
	 */
	public function photo(int $fileId, array $details): array {
		return [
			'fileid' => $fileId,
			'thumb' => $this->thumb($fileId),
			'open' => $this->urls->linkToRoute('files.view.showFile', ['fileid' => $fileId]),
			'file' => $details[$fileId] ?? null,
		];
	}

	public function thumb(int $fileId): string {
		return $this->urls->linkToRoute('core.Preview.getPreviewByFileId', ['fileId' => $fileId, 'x' => 1024, 'y' => 1024, 'a' => 1]);
	}
}
