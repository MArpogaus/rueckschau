<?php

declare(strict_types=1);

return static function (string $name): void {
	$path = [
		'back' => 'M15.4 16.6 10.8 12l4.6-4.6L14 6l-6 6 6 6z',
		'check' => 'M9 16.2 4.8 12l-1.4 1.4L9 19 21 7l-1.4-1.4z',
		'close' => 'M19 6.4 17.6 5 12 10.6 6.4 5 5 6.4l5.6 5.6L5 17.6 6.4 19l5.6-5.6 5.6 5.6 1.4-1.4-5.6-5.6z',
		'lock' => 'M12 17a2 2 0 0 0 2-2 2 2 0 0 0-2-2 2 2 0 0 0-2 2 2 2 0 0 0 2 2m6-9a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V10a2 2 0 0 1 2-2h1V6a5 5 0 0 1 10 0v2zm-6-5a3 3 0 0 0-3 3v2h6V6a3 3 0 0 0-3-3',
		'more' => 'M16 12a2 2 0 0 1 4 0 2 2 0 0 1-4 0m-6 0a2 2 0 0 1 4 0 2 2 0 0 1-4 0m-6 0a2 2 0 0 1 4 0 2 2 0 0 1-4 0',
		'photos' => 'M22 16V4a2 2 0 0 0-2-2H8a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2m-11-4 2 2.7 3-3.7 4 5H8M2 6v14a2 2 0 0 0 2 2h14v-2H4V6',
		'star' => 'M12 17.3 18.2 21l-1.6-7L22 9.2l-7.2-.6L12 2 9.2 8.6 2 9.2 7.5 14l-1.7 7z',
		'trash' => 'M19 4h-3.5l-1-1h-5l-1 1H5v2h14M6 19a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2V7H6z',
	][$name]; ?>
	<svg class="icon" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path fill="currentColor" d="<?php p($path); ?>"/></svg>
<?php };
