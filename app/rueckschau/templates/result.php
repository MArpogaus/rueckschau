<?php

declare(strict_types=1);

style('rueckschau', 'photos');
$label = ['picks' => 'Picks', 'best' => 'Best', 'delete' => 'Delete'];
$verb = ['favorite' => 'marked as favorite', 'album' => 'added to the album', 'hide' => 'hidden', 'trash' => 'moved to the trash'];
$about = [
	'picks' => 'Your favorites of this result, then the best photo of one motive after the other, up to the size of the scope. With more favorites than the size, the picks come from your favorites only.',
	'best' => 'The top photo of each motive: a motive is a group of photos of one event that look alike.',
	'delete' => 'Each photo here has a better own shot of the same motive and moment, or a larger copy of the same photo; a better photo that others share does not count. Beside each photo is the shot that stays. Only your own files go, never a favorite of any user, a photo in an album or a file in a folder that the admin protects. Nextcloud moves them to the trash, and you can restore them there. When the trash needs space, Nextcloud deletes the oldest files in the trash for good, sometimes soon after the click. The checks run again when you click.',
];
$delete = $_['view'] === 'delete';
?>
<div id="app-content">
<div id="rueckschau-photos">
	<h2><a href="<?php p($_['back']); ?>">Rückschau</a>: <?php p($_['title']); ?><?php if ($_['open']): ?> <span class="so-far">so far</span><?php endif; ?></h2>
	<?php if ($_['open']): ?>
		<p>A later night still adds photos: the period has not ended, or the index lacks photos of the year. Save and hide come when the result is complete.</p>
	<?php else: ?>
		<form method="post" action="<?php p($_['decide']); ?>" class="actions">
			<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
			<button type="submit" name="action" value="save">Save the picks as album</button>
			<button type="submit" name="action" value="hide">Hide the result</button>
		</form>
	<?php endif; ?>
	<p class="slots">
		<?php foreach ($_['views'] as $v): ?>
			<a href="<?php p($v['url']); ?>"<?php if ($v['name'] === $_['view']): ?> aria-current="page"<?php endif; ?>><?php p($label[$v['name']]); ?>: <?php p($v['count']); ?></a>
		<?php endforeach; ?>
	</p>
	<?php if ($_['done'] >= 0 && isset($verb[$_['act']])): ?>
		<?php $refused = array_sum($_['refused']); ?>
		<?php $list = array_map(static fn (string $why, int $count): string => "$count $why", array_keys($_['refused']), $_['refused']); ?>
		<p class="notice"><?php p($_['done']); ?> <?php p($verb[$_['act']]); ?><?php if ($_['album'] !== null): ?> <strong><?php p($_['album']); ?></strong><?php endif; ?>, <?php p($refused); ?> refused<?php p($refused > 0 ? ': ' . implode(', ', $list) : ''); ?>.</p>
		<?php if ($_['deleted'] > 0): ?><p class="notice error"><?php p($_['deleted']); ?> deleted for good: the trash did not keep them.</p><?php endif; ?>
	<?php endif; ?>
	<?php if ($_['error'] !== ''): ?>
		<p class="notice error"><?php p(ucfirst($_['error'])); ?>.</p>
	<?php endif; ?>
	<p><?php p($about[$_['view']]); ?></p>
	<?php if ($_['photos'] === []): ?>
		<p>No photo in this view.</p>
	<?php else: ?>
		<form method="post" action="<?php p($_['action']); ?>">
			<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
			<input type="hidden" name="page" value="<?php p($_['page']); ?>">
			<ul class="photos">
				<?php foreach ($_['photos'] as $photo): ?>
					<li>
						<label>
							<img src="<?php p($photo['thumb']); ?>" width="256" height="256" loading="lazy" alt="Photo <?php p($photo['fileid']); ?>">
							<span class="head">
								<input type="checkbox" name="ids[]" value="<?php p($photo['fileid']); ?>">
								<?php if ($photo['favorite']): ?><span class="star" title="Favorite">★</span><?php endif; ?>
							</span>
						</label>
						<a href="<?php p($photo['open']); ?>" class="open">Open</a>
						<?php if ($delete && $photo['keeper'] !== null): ?><a href="<?php p($photo['keeper']['open']); ?>" class="keeper"><img src="<?php p($photo['keeper']['thumb']); ?>" width="48" height="48" loading="lazy" alt="Keeper of photo <?php p($photo['fileid']); ?>"> Stays</a><?php endif; ?>
						<?php if ($delete && $photo['why'] !== null): ?><small>Not for the trash: <?php p($_['reasons'][$photo['why']]); ?></small><?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<p class="actions">
				<span class="album">
					<input type="text" name="album" maxlength="64" aria-label="Album name" placeholder="Album name" required>
					<button type="submit" name="action" value="album">Add to album</button>
				</span>
				<button type="submit" name="action" value="favorite" formnovalidate>Favorite</button>
				<button type="submit" name="action" value="hide" formnovalidate>Hide the photos</button>
				<?php if ($delete): ?><button type="submit" name="action" value="trash" formnovalidate>Move to trash</button><?php endif; ?>
			</p>
		</form>
		<?php if ($_['pages'] > 1): ?>
			<p class="pages">
				<?php if ($_['previous'] !== ''): ?><a href="<?php p($_['previous']); ?>">Previous</a><?php endif; ?>
				<span>Page <?php p($_['page']); ?> of <?php p($_['pages']); ?></span>
				<?php if ($_['next'] !== ''): ?><a href="<?php p($_['next']); ?>">Next</a><?php endif; ?>
			</p>
		<?php endif; ?>
	<?php endif; ?>
</div>
</div>
