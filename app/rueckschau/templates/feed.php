<?php

declare(strict_types=1);

style('rueckschau', 'photos');
$label = ['picks' => 'Picks', 'best' => 'Best', 'delete' => 'Delete'];
?>
<div id="app-content">
<div id="rueckschau-photos">
	<h2>Rückschau</h2>
	<?php if ($_['saved'] !== ''): ?>
		<p class="notice">The album <strong><?php p($_['saved']); ?></strong> holds the picks of the result. The run never changes it.</p>
	<?php elseif ($_['hid']): ?>
		<p class="notice">The result is hidden. The run keeps it hidden.</p>
	<?php endif; ?>
	<?php if (!$_['ran']): ?>
		<p class="intro">No run has made results for you yet. Turn Rückschau on in the <a href="<?php p($_['settings']); ?>">personal settings</a>. The nightly run then makes your results.</p>
	<?php else: ?>
		<p class="intro">
			<?php p($_['taste'] ? 'The order follows your favorites.' : 'The order follows the quality of the photos, until your favorites are enough to learn from.'); ?>
			<a href="<?php p($_['settings']); ?>">Scopes</a>
			<?php if ($_['years'] !== ''): ?> · <a href="<?php p($_['years']); ?>">Year runs</a><?php endif; ?>
		</p>
		<p class="slots">
			<a href="<?php p($_['all']); ?>"<?php if ($_['scope'] === ''): ?> aria-current="page"<?php endif; ?>>all</a>
			<?php foreach ($_['scopes'] as $s): ?>
				<a href="<?php p($s['url']); ?>"<?php if ($s['name'] === $_['scope']): ?> aria-current="page"<?php endif; ?>><?php p($s['name']); ?>: <?php p($s['count']); ?></a>
			<?php endforeach; ?>
		</p>
		<?php if ($_['cards'] === []): ?>
			<p>No live result. <?php p($_['kept']['saved']); ?> saved as albums, <?php p($_['kept']['hidden']); ?> hidden.</p>
		<?php endif; ?>
		<ul class="cards">
			<?php foreach ($_['cards'] as $card): ?>
				<li>
					<a href="<?php p($card['links']['picks']); ?>" class="cover">
						<?php if ($card['thumb'] !== ''): ?>
							<img src="<?php p($card['thumb']); ?>" width="256" height="256" loading="lazy" alt="Cover of <?php p($card['title']); ?>">
						<?php endif; ?>
					</a>
					<h3><a href="<?php p($card['links']['picks']); ?>"><?php p($card['title']); ?></a></h3>
					<small><?php p($card['start']); ?><?php if ($card['end'] !== $card['start']): ?> to <?php p($card['end']); ?><?php endif; ?>, <?php p($card['photos']); ?> photos, <?php p($card['favorites']); ?> favorites, scope <?php p($card['scope']); ?></small>
					<p class="views">
						<?php foreach ($card['links'] as $view => $url): ?>
							<a href="<?php p($url); ?>"><?php p($label[$view]); ?>: <?php p($card['views'][$view]); ?></a>
						<?php endforeach; ?>
					</p>
					<form method="post" action="<?php p($card['action']); ?>" class="actions">
						<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
						<button type="submit" name="action" value="save">Save as album</button>
						<button type="submit" name="action" value="hide">Hide</button>
					</form>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php if ($_['pages'] > 1): ?>
			<p class="pages">
				<?php if ($_['previous'] !== ''): ?><a href="<?php p($_['previous']); ?>">Newer</a><?php endif; ?>
				<span>Page <?php p($_['page']); ?> of <?php p($_['pages']); ?></span>
				<?php if ($_['next'] !== ''): ?><a href="<?php p($_['next']); ?>">Older</a><?php endif; ?>
			</p>
		<?php endif; ?>
	<?php endif; ?>
</div>
</div>
