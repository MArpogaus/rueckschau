<?php

declare(strict_types=1);

style('rueckschau', 'photos');
script('rueckschau', 'feed');
script('rueckschau', 'library');
$icon = include __DIR__ . '/icon.php';
$folders = include __DIR__ . '/folders.php';
$notice = $_['notice'];
$state = match (true) {
	!$_['ran'] && !$_['on'] => 'Rückschau is off. Turn it on in the settings to get your best photos each night.',
	!$_['ran'] => 'Your first results come tonight. With many photos it can take several nights.',
	$_['years'] === [] && $_['hidden'] => 'No hidden collections.',
	$_['years'] === [] => 'Nothing left to review. New results come each night.',
	default => '',
};
?>
<div id="app-content">
<div id="rueckschau-photos">
	<header class="top">
		<h1>Rückschau</h1>
		<a href="<?php p($_['settings']); ?>" class="button quiet">Settings</a>
	</header>
	<div class="notices">
		<?php if ($notice !== null): ?>
			<form method="post" action="<?php p($notice['url']); ?>" class="notice" role="status">
				<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
				<input type="hidden" name="scope" value="<?php p($_['scope']); ?>">
				<span>
					<?php if ($notice['album'] === null): ?>
						<?php p($notice['title']); ?> hidden.
					<?php else: ?>
						Saved as album “<?php p($notice['album']); ?>”.
					<?php endif; ?>
				</span>
				<?php if ($notice['memories'] !== ''): ?><a href="<?php p($notice['memories']); ?>" class="button quiet">Open in Memories</a><?php endif; ?>
				<button type="submit" name="action" value="<?php p($notice['action']); ?>" class="quiet">Undo</button>
			</form>
		<?php elseif ($_['undone'] === 'saved'): ?>
			<p class="notice" role="status">The link is gone. The album stays.</p>
		<?php elseif ($_['undone'] === 'hidden'): ?>
			<p class="notice" role="status">Back in Rückschau.</p>
		<?php endif; ?>
		<?php if ($_['error'] !== ''): ?>
			<p class="notice error" role="alert"><?php p(ucfirst($_['error'])); ?>.</p>
		<?php endif; ?>
		<?php if ($_['ran'] && !$_['on']): ?>
			<p class="notice" role="status">Rückschau is off, so these results no longer change.</p>
		<?php endif; ?>
	</div>
	<?php if (count($_['scopes']) > 1 || $_['gone']['count'] > 0): ?>
		<nav class="tabs" aria-label="Show">
			<a href="<?php p($_['all']); ?>"<?php if ($_['scope'] === '' && !$_['hidden']): ?> aria-current="page"<?php endif; ?>>All</a>
			<?php foreach ($_['scopes'] as $s): ?>
				<a href="<?php p($s['url']); ?>"<?php if ($s['name'] === $_['scope']): ?> aria-current="page"<?php endif; ?>><?php p(ucfirst($s['name'])); ?></a>
			<?php endforeach; ?>
			<?php if ($_['gone']['count'] > 0): ?>
				<a href="<?php p($_['gone']['url']); ?>"<?php if ($_['hidden']): ?> aria-current="page"<?php endif; ?>>Hidden <span class="count"><?php p($_['gone']['count']); ?></span></a>
			<?php endif; ?>
		</nav>
	<?php endif; ?>
	<?php if ($state !== ''): ?>
		<div class="state">
			<?php $icon('photos'); ?>
			<p><?php p($state); ?></p>
			<?php if (!$_['ran'] && !$_['on']): ?><a href="<?php p($_['settings']); ?>" class="button primary">Open settings</a><?php endif; ?>
		</div>
	<?php endif; ?>
	<?php foreach ($_['years'] as $year => $cards): ?>
		<section>
		<?php if ($_['headings']): ?><h2><?php p($year); ?></h2><?php endif; ?>
		<?php if ($year === 'Whole library') { $folders($_['folders'], $_['narrow']); } ?>
		<ul class="cards">
			<?php foreach ($cards as $card): ?>
				<li>
					<a<?php if (!$_['hidden']): ?> href="<?php p($card['url']); ?>"<?php endif; ?> class="card">
						<?php if ($card['thumb'] !== ''): ?>
							<img src="<?php p($card['thumb']); ?>" width="320" height="240" loading="lazy" alt="">
						<?php else: ?>
							<span class="blank"></span>
						<?php endif; ?>
						<h3><?php p($card['title']); ?></h3>
						<small><?php p($card['text']); ?></small>
						<span class="badges">
							<?php if ($card['open']): ?><span class="badge">Still growing</span><?php endif; ?>
							<?php if ($card['album_name'] !== null): ?><span class="badge">In album <?php p($card['album_name']); ?></span><?php endif; ?>
						</span>
					</a>
					<?php if ($_['hidden']): ?>
						<form method="post" action="<?php p($card['action']); ?>">
							<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
							<button type="submit" name="action" value="show" aria-label="Show <?php p($card['title']); ?>, <?php p($card['dates']); ?> again">Show again</button>
						</form>
					<?php elseif ($card['action'] !== ''): ?>
						<details class="menu">
							<summary aria-label="More for <?php p($card['title']); ?>, <?php p($card['dates']); ?>"><?php $icon('more'); ?></summary>
							<form method="post" action="<?php p($card['action']); ?>">
								<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
								<input type="hidden" name="scope" value="<?php p($_['scope']); ?>">
								<?php if ($card['album'] === null): ?>
									<button type="submit" name="action" value="save" class="quiet">Save picks as album</button>
								<?php else: ?>
									<button type="submit" name="action" value="unlink" class="quiet">Unlink album</button>
								<?php endif; ?>
								<?php if (!$card['open']): ?><button type="submit" name="action" value="hide" class="quiet">Hide collection</button><?php endif; ?>
							</form>
						</details>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
		</section>
	<?php endforeach; ?>
</div>
</div>
