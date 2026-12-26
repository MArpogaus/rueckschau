<?php

declare(strict_types=1);

return static function (array $photo, string $alt): void { ?>
	<a href="<?php p($photo['open']); ?>" class="shot"<?php if ($photo['file'] !== null): ?> data-fileid="<?php p($photo['fileid']); ?>" data-path="<?php p($photo['file']['path']); ?>" data-mime="<?php p($photo['file']['mime']); ?>" data-etag="<?php p($photo['file']['etag']); ?>"<?php endif; ?>>
		<img src="<?php p($photo['thumb']); ?>" width="256" height="256" loading="lazy" alt="<?php p($alt); ?>">
	</a>
<?php };
