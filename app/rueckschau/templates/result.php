<?php

declare(strict_types=1);

style('rueckschau', 'photos');
$label = ['picks' => 'Picks', 'best' => 'Best', 'delete' => 'Delete'];
$verb = ['favorite' => 'marked as favorite', 'album' => 'added to the album', 'hide' => 'hidden', 'trash' => 'moved to the trash'];
$delete = $_['view'] === 'delete';
?>
<div id="app-content">
<div id="rueckschau-photos">
	<h2><a href="<?php p($_['back']); ?>">Rückschau</a>: <?php p($_['title']); ?></h2>
	<form method="post" action="<?php p($_['decide']); ?>" class="actions">
		<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
		<button type="submit" name="action" value="save">Save the picks as album</button>
		<button type="submit" name="action" value="hide">Hide the result</button>
	</form>
	<p class="slots">
		<?php foreach ($_['views'] as $v): ?>
			<a href="<?php p($v['url']); ?>"<?php if ($v['name'] === $_['view']): ?> aria-current="page"<?php endif; ?>><?php p($label[$v['name']]); ?>: <?php p($v['count']); ?></a>
		<?php endforeach; ?>
	</p>
	<?php if ($_['done'] >= 0 && isset($verb[$_['act']])): ?>
		<?php $refused = array_sum($_['refused']); ?>
		<?php $list = array_map(static fn (string $why, int $count): string => "$count $why", array_keys($_['refused']), $_['refused']); ?>
		<p class="notice"><?php p($_['done']); ?> <?php p($verb[$_['act']]); ?>, <?php p($refused); ?> refused<?php p($refused > 0 ? ': ' . implode(', ', $list) : ''); ?>.</p>
	<?php endif; ?>
	<?php if ($delete): ?>
		<p>Each photo here has a better shot of the same motive. Only your own files go to the trash, never a favorite and never a file in a protected folder. The checks run again when you click.</p>
	<?php endif; ?>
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
								<input type="checkbox" name="ids[]" value="<?php p($photo['fileid']); ?>"<?php if ($delete && $photo['why'] !== null): ?> disabled<?php endif; ?>>
								<?php if ($photo['favorite']): ?><span class="star" title="Favorite">★</span><?php endif; ?>
							</span>
						</label>
						<?php if ($delete && $photo['why'] !== null): ?><small>Not offered: <?php p($_['reasons'][$photo['why']]); ?></small><?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<p class="actions">
				<span class="album">
					<input type="text" name="album" maxlength="64" aria-label="Album name" placeholder="Album name">
					<button type="submit" name="action" value="album">Add to album</button>
				</span>
				<button type="submit" name="action" value="favorite">Favorite</button>
				<button type="submit" name="action" value="hide">Hide</button>
				<?php if ($delete): ?><button type="submit" name="action" value="trash">Move to trash</button><?php endif; ?>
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
