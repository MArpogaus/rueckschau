<?php

declare(strict_types=1);

style('rueckschau', 'photos');
script('rueckschau', 'feed');
$icon = include __DIR__ . '/icon.php';
$label = ['picks' => 'Picks', 'best' => 'Best', 'delete' => 'Weak shots'];
$hint = [
	'picks' => 'Your best scenes, one photo each.',
	'best' => 'The top photo of every scene.',
	'delete' => 'The left photo goes, the right one stays.',
];
$verb = ['favorite' => 'marked as favorite', 'album' => 'added to the album', 'hide' => 'hidden', 'trash' => 'moved to the trash'];
$weak = $_['view'] === 'delete';
$shot = static function (array $photo, string $alt): void { ?>
	<a href="<?php p($photo['open']); ?>" class="shot"<?php if ($photo['file'] !== null): ?> data-fileid="<?php p($photo['fileid']); ?>" data-path="<?php p($photo['file']['path']); ?>" data-mime="<?php p($photo['file']['mime']); ?>" data-etag="<?php p($photo['file']['etag']); ?>"<?php endif; ?>>
		<img src="<?php p($photo['thumb']); ?>" width="256" height="256" loading="lazy" alt="<?php p($alt); ?>">
	</a>
<?php };
$stayed = array_sum($_['refused']);
?>
<div id="app-content">
<div id="rueckschau-photos">
	<header class="top">
		<a href="<?php p($_['back']); ?>" class="button quiet" aria-label="Back to Rückschau"><?php $icon('back'); ?></a>
		<div>
			<h1><?php p($_['title']); ?></h1>
			<small><?php p($_['dates']); ?> · <?php p(number_format($_['count'])); ?> <?php p($_['count'] === 1 ? 'photo' : 'photos'); ?></small>
			<?php if ($_['open']): ?><span class="badge">Still growing</span><?php endif; ?>
			<?php if ($_['saved'] !== null): ?><a class="badge"<?php if ($_['savedUrl'] !== ''): ?> href="<?php p($_['savedUrl']); ?>"<?php endif; ?>>In album <?php p($_['saved']); ?></a><?php endif; ?>
		</div>
		<form method="post" action="<?php p($_['decide']); ?>">
			<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
			<?php if (!$_['open']): ?><button type="submit" name="action" value="hide" class="quiet">Hide collection</button><?php endif; ?>
			<?php if ($_['saved'] !== null): ?>
				<button type="submit" name="action" value="unlink" class="quiet">Unlink album</button>
				<?php if ($_['new'] > 0 && !$weak): ?><button type="submit" name="action" value="add" class="primary">Add <?php p($_['new']); ?> new <?php p($_['new'] === 1 ? 'pick' : 'picks'); ?></button><?php endif; ?>
			<?php elseif (!$weak): ?>
				<button type="submit" name="action" value="save" class="primary">Save picks as album</button>
			<?php endif; ?>
		</form>
	</header>
	<div class="notices" role="status" tabindex="-1">
		<?php if ($_['done'] >= 0 && isset($verb[$_['act']])): ?>
			<div class="notice">
				<span>
					<?php p($_['done']); ?> <?php p($verb[$_['act']]); ?><?php if ($_['album'] !== null): ?> “<?php p($_['album']); ?>”<?php endif; ?>.
					<?php if ($_['known'] > 0): ?><?php p($_['known']); ?> already in it.<?php endif; ?>
					<?php if ($stayed > 0): ?><?php p($stayed); ?> left out: <?php p(implode(', ', array_keys($_['refused']))); ?>.<?php endif; ?>
				</span>
				<?php if ($_['act'] === 'trash' && $_['done'] > 0): ?><a href="<?php p($_['trash']); ?>" class="button quiet">Open trash</a><?php endif; ?>
				<?php if ($_['memories'] !== ''): ?><a href="<?php p($_['memories']); ?>" class="button quiet">Open in Memories</a><?php endif; ?>
			</div>
			<?php if ($_['deleted'] > 0): ?><p class="notice error" role="alert"><?php p($_['deleted']); ?> gone for good: the trash could not keep them.</p><?php endif; ?>
		<?php endif; ?>
		<?php if ($_['error'] !== ''): ?>
			<p class="notice error" role="alert"><?php p(ucfirst($_['error'])); ?>.</p>
		<?php endif; ?>
	</div>
	<div class="toolbar">
		<nav class="tabs" aria-label="View">
			<?php foreach ($_['views'] as $v): ?>
				<a href="<?php p($v['url']); ?>"<?php if ($v['name'] === $_['view']): ?> aria-current="page"<?php endif; ?>><?php p($label[$v['name']]); ?> <span class="count"><?php p(number_format($v['count'])); ?></span></a>
			<?php endforeach; ?>
		</nav>
		<?php if ($_['days'] !== []): ?>
			<button type="button" class="quiet" data-all>Select all</button>
			<div class="bar" role="group" aria-label="Selected photos">
				<button type="button" class="quiet" data-none aria-label="Clear the selection"><?php $icon('close'); ?></button>
				<span data-count aria-live="polite"></span>
				<div class="acts">
				<details class="menu">
					<summary>Add to album</summary>
					<div>
						<input type="text" name="album" form="photos" maxlength="64" list="rueckschau-albums" aria-label="Album name" placeholder="Album name">
						<datalist id="rueckschau-albums">
							<?php foreach ($_['albums'] as $name): ?><option value="<?php p($name); ?>"></option><?php endforeach; ?>
						</datalist>
						<button type="submit" name="action" value="album" form="photos">Add</button>
					</div>
				</details>
				<button type="submit" name="action" value="hide" form="photos" class="quiet">Hide</button>
				<button type="submit" name="action" value="favorite" form="photos"<?php if (!$weak): ?> class="primary"<?php endif; ?>>Favorite</button>
				<?php if ($weak): ?><button type="submit" name="action" value="trash" form="photos" class="error">Move<span data-number></span> to trash</button><?php endif; ?>
				</div>
			</div>
		<?php endif; ?>
	</div>
	<div class="hint">
		<p><?php p($hint[$_['view']]); ?></p>
		<?php if ($_['open'] && $_['saved'] === null): ?><p>New photos can still come. After you save the picks, you can add new ones here.</p><?php endif; ?>
		<?php if ($_['saved'] !== null && $_['new'] === 0): ?><p>The album has all these picks, except the ones that you took out.</p><?php endif; ?>
		<?php if ($weak): ?>
			<details>
				<summary>What happens to these photos?</summary>
				<p>Each photo here has a better shot of the same moment, or a larger copy. Nothing moves until you select it. You can restore photos from the trash of Nextcloud.</p>
				<p>Only your own files go. A favorite of any user, a photo in an album, and a file in a protected folder always stay. Nextcloud checks this again when you click.</p>
				<p>When the trash needs space, Nextcloud deletes its oldest files for good, sometimes soon after the click.</p>
			</details>
		<?php endif; ?>
	</div>
	<?php if ($_['days'] === []): ?>
		<div class="state"><?php $icon('photos'); ?><p>No photo here.</p></div>
	<?php else: ?>
		<form method="post" action="<?php p($_['action']); ?>" id="photos">
			<?php foreach ($_['days'] as $day => $photos): ?>
				<section data-day="<?php p($day); ?>">
					<h2><?php p(date_create($day)->format('D, j M Y')); ?></h2>
					<ul class="grid<?php if ($weak): ?> pairs<?php endif; ?>">
						<?php foreach ($photos as $photo): ?>
							<li<?php if ($photo['favorite']): ?> class="favorite"<?php endif; ?>>
								<label class="pick">
									<input type="checkbox" name="ids[]" value="<?php p($photo['fileid']); ?>" aria-label="<?php p($photo['why'] === null ? 'Select photo from ' . $photo['taken'] : 'Kept: ' . $_['reasons'][$photo['why']]); ?>"<?php if ($photo['why'] !== null): ?> disabled<?php endif; ?>>
									<span class="circle"><?php $icon($photo['why'] === null ? 'check' : 'lock'); ?></span>
								</label>
								<figure>
									<?php $shot($photo, 'Photo from ' . $photo['taken']); ?>
									<span class="star" title="Favorite"><?php $icon('star'); ?></span>
									<?php if ($photo['why'] !== null): ?>
										<figcaption>Kept: <?php p($_['reasons'][$photo['why']]); ?></figcaption>
									<?php elseif ($weak): ?>
										<figcaption class="goes"><?php $icon('trash'); ?>Goes</figcaption>
									<?php endif; ?>
								</figure>
								<?php if ($photo['keeper'] !== null): ?>
									<figure>
										<?php $shot($photo['keeper'], 'Better photo for ' . $photo['taken']); ?>
										<figcaption class="stays"><?php $icon('check'); ?>Stays</figcaption>
									</figure>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
				</section>
			<?php endforeach; ?>
		</form>
		<?php if ($_['more'] !== ''): ?><p class="more"><a href="<?php p($_['more']); ?>" class="button">Show more photos</a></p><?php endif; ?>
	<?php endif; ?>
</div>
</div>
