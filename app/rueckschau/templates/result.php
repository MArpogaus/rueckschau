<?php

declare(strict_types=1);

style('rueckschau', 'photos');
script('rueckschau', 'feed');
script('rueckschau', 'library');
$icon = include __DIR__ . '/icon.php';
$shot = include __DIR__ . '/shot.php';
$folders = include __DIR__ . '/folders.php';
$label = ['picks' => 'Picks', 'best' => 'Best'];
$hint = [
	'picks' => 'Your best photos, without repeats.',
	'best' => 'The best photo of every motif.',
];
$verb = ['favorite' => 'marked as favorite', 'album' => 'added to the album', 'hide' => 'hidden'];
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
				<?php if ($_['new'] > 0): ?><button type="submit" name="action" value="add" class="primary">Add <?php p($_['new']); ?> new <?php p($_['new'] === 1 ? 'pick' : 'picks'); ?></button><?php endif; ?>
			<?php else: ?>
				<button type="submit" name="action" value="save" class="primary">Save picks as album</button>
			<?php endif; ?>
		</form>
	</header>
	<?php if ($_['folders'] !== null) { $folders($_['folders'], $_['narrow']); } ?>
	<div class="notices" role="status" tabindex="-1">
		<?php if ($_['done'] >= 0 && isset($verb[$_['act']])): ?>
			<div class="notice">
				<span>
					<?php p($_['done']); ?> <?php p($verb[$_['act']]); ?><?php if ($_['album'] !== null): ?> “<?php p($_['album']); ?>”<?php endif; ?>.
					<?php if ($_['known'] > 0): ?><?php p($_['known']); ?> already in it.<?php endif; ?>
					<?php if ($stayed > 0): ?><?php p($stayed); ?> left out: <?php p(implode(', ', array_keys($_['refused']))); ?>.<?php endif; ?>
				</span>
				<?php if ($_['memories'] !== ''): ?><a href="<?php p($_['memories']); ?>" class="button quiet">Open in Memories</a><?php endif; ?>
			</div>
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
				<button type="submit" name="action" value="favorite" form="photos" class="primary">Favorite</button>
				</div>
			</div>
		<?php endif; ?>
	</div>
	<div class="hint">
		<p><?php p($hint[$_['view']]); ?></p>
		<?php if ($_['open'] && $_['saved'] === null): ?><p>New photos can still come. After you save the picks, you can add new ones here.</p><?php endif; ?>
		<?php if ($_['saved'] !== null && $_['new'] === 0): ?><p>The album has all these picks, except the ones that you took out.</p><?php endif; ?>
	</div>
	<?php if ($_['days'] === []): ?>
		<div class="state"><?php $icon('photos'); ?><p><?php p(($_['folders'] ?? []) === [] ? 'No photo here.' : 'No photo in these folders.'); ?></p></div>
	<?php else: ?>
		<form method="post" action="<?php p($_['action']); ?>" id="photos">
			<?php foreach ($_['days'] as $day => $photos): ?>
				<section data-day="<?php p($day); ?>">
					<h2><?php p(date_create($day)->format('j M Y')); ?></h2>
					<ul class="grid">
						<?php foreach ($photos as $photo): ?>
							<li<?php if ($photo['favorite']): ?> class="favorite"<?php endif; ?>>
								<label class="pick">
									<input type="checkbox" name="ids[]" value="<?php p($photo['fileid']); ?>" aria-label="Select photo from <?php p($photo['taken']); ?>">
									<span class="circle"><?php $icon('check'); ?></span>
								</label>
								<figure>
									<?php $shot($photo, 'Photo from ' . $photo['taken']); ?>
									<span class="star" title="Favorite"><?php $icon('star'); ?></span>
								</figure>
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
