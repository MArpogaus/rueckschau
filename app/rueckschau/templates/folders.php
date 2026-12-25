<?php

declare(strict_types=1);

return static function (array $chosen, string $action): void {
	$count = count($chosen); ?>
	<details class="menu narrow">
		<summary><?php p($count === 0 ? 'Folders: whole library' : ($count === 1 ? 'In 1 folder' : "In $count folders")); ?></summary>
		<form method="post" action="<?php p($action); ?>" data-narrow>
			<label for="rueckschau-folders">Show only photos from these folders, one per line. Empty means the whole library.</label>
			<textarea id="rueckschau-folders" name="folders" rows="4" placeholder="/Photos/2019"><?php p(implode("\n", $chosen)); ?></textarea>
			<p class="notice error" role="alert" hidden></p>
			<div>
				<button type="button" data-browse hidden>Add a folder</button>
				<button type="submit" class="primary">Show</button>
			</div>
		</form>
	</details>
<?php };
