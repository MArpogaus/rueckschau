<?php

declare(strict_types=1);

style('rueckschau', 'photos');
$label = ['picks' => 'Picks', 'best' => 'Best', 'delete' => 'Delete'];
$order = ['taste' => 'Order by your taste', 'quality' => 'Order by quality'];
$count = static fn (int $n, string $word): string => $n . ' ' . $word . ($n === 1 ? '' : 's');
$notice = $_['notice'];
?>
<div id="app-content">
<div id="rueckschau-photos">
	<h2>Rückschau</h2>
	<?php if ($notice !== null): ?>
		<form method="post" action="<?php p($notice['undo']); ?>" class="notice">
			<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
			<input type="hidden" name="scope" value="<?php p($_['scope']); ?>">
			<input type="hidden" name="page" value="<?php p($_['page']); ?>">
			<?php if ($notice['kind'] === 'saved'): ?>
				<?php if ($notice['album'] !== null): ?>
					The album <strong><?php p($notice['album']); ?></strong> holds the picks of <?php p($notice['title']); ?> that you own. The run never changes it.
				<?php else: ?>
					<?php p($notice['title']); ?> is saved.
				<?php endif; ?>
			<?php else: ?>
				<?php p($notice['title']); ?> is hidden. The run keeps it hidden.
			<?php endif; ?>
			<button type="submit" name="action" value="undo">Undo</button>
		</form>
	<?php elseif ($_['undone'] === 'saved'): ?>
		<p class="notice">The result is back in the feed. The album of it stays.</p>
	<?php elseif ($_['undone'] === 'hidden'): ?>
		<p class="notice">The result is back in the feed.</p>
	<?php endif; ?>
	<?php if ($_['error'] !== ''): ?>
		<p class="notice error"><?php p(ucfirst($_['error'])); ?>.</p>
	<?php endif; ?>
	<?php if (!$_['ran']): ?>
		<?php if ($_['on']): ?>
			<p class="intro">No run has made results for you yet. The nightly run makes them; the first index of your photos can take several nights. <a href="<?php p($_['settings']); ?>">Scopes and years</a></p>
		<?php else: ?>
			<p class="intro">Rückschau is off for you. Turn it on in the <a href="<?php p($_['settings']); ?>">personal settings</a>; the nightly run then makes your results.</p>
		<?php endif; ?>
		<?php if ($_['years'] !== ''): ?><p><a href="<?php p($_['years']); ?>">Year runs</a></p><?php endif; ?>
	<?php else: ?>
		<p class="intro">
			<?php if (in_array('taste', array_column($_['cards'], 'score'), true)): ?>
				The order follows your taste: the backtest of your favorites passed.
			<?php else: ?>
				The order follows the quality of the photos. It follows your taste after the backtest of your favorites passes; the settings say what the backtest needs.
			<?php endif; ?>
			<a href="<?php p($_['settings']); ?>">Scopes and years</a>
			<?php if ($_['years'] !== ''): ?> · <a href="<?php p($_['years']); ?>">Year runs</a><?php endif; ?>
			<?php if (!$_['on']): ?><br>Rückschau is off for you: the nightly run makes no new results.<?php endif; ?>
		</p>
		<p class="slots">
			<a href="<?php p($_['all']); ?>"<?php if ($_['scope'] === ''): ?> aria-current="page"<?php endif; ?>>all</a>
			<?php foreach ($_['scopes'] as $s): ?>
				<a href="<?php p($s['url']); ?>"<?php if ($s['name'] === $_['scope']): ?> aria-current="page"<?php endif; ?>><?php p($s['name']); ?>: <?php p($s['count']); ?></a>
			<?php endforeach; ?>
		</p>
		<?php if ($_['cards'] === [] && $_['scope'] !== ''): ?>
			<p>No live result in this scope.</p>
		<?php elseif ($_['cards'] === []): ?>
			<p>No live result. <?php p($_['kept']['saved']); ?> saved as albums, <?php p($_['kept']['hidden']); ?> hidden. A year whose photos wait for the index shows up after a later night.</p>
		<?php endif; ?>
		<ul class="cards">
			<?php foreach ($_['cards'] as $card): ?>
				<li>
					<a href="<?php p($card['links']['picks']); ?>" class="cover">
						<?php if ($card['thumb'] !== ''): ?>
							<img src="<?php p($card['thumb']); ?>" width="256" height="256" loading="lazy" alt="Cover of <?php p($card['title']); ?>">
						<?php endif; ?>
					</a>
					<h3><a href="<?php p($card['links']['picks']); ?>"><?php p($card['title']); ?></a><?php if ($card['open']): ?> <span class="so-far">so far</span><?php endif; ?></h3>
					<small><?php p($card['scope']); ?> · <?php p($card['start']); ?><?php if ($card['end'] !== $card['start']): ?> to <?php p($card['end']); ?><?php endif; ?>, <?php p($count($card['photos'], 'photo')); ?>, <?php p($count($card['favorites'], 'favorite')); ?>. <?php p($order[$card['score']] ?? ''); ?></small>
					<p class="views">
						<?php foreach ($card['links'] as $view => $url): ?>
							<a href="<?php p($url); ?>"><?php p($label[$view]); ?>: <?php p($card['counts'][$view]); ?></a>
						<?php endforeach; ?>
					</p>
					<?php if (!$card['open']): ?>
						<form method="post" action="<?php p($card['action']); ?>" class="actions">
							<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
							<input type="hidden" name="scope" value="<?php p($_['scope']); ?>">
							<input type="hidden" name="page" value="<?php p($_['page']); ?>">
							<button type="submit" name="action" value="save">Save the picks as album</button>
							<button type="submit" name="action" value="hide">Hide</button>
						</form>
					<?php endif; ?>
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
