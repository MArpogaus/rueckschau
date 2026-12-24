<?php

declare(strict_types=1);

style('rueckschau', 'photos');
script('rueckschau', 'feed');
$icon = include __DIR__ . '/icon.php';
$notice = $_['notice'];
$state = match (true) {
	!$_['ran'] && !$_['on'] => 'Rückschau is off. Turn it on in the settings to get your best photos each night.',
	!$_['ran'] => 'Your first results come tonight. With many photos it can take several nights.',
	$_['cards'] === [] => 'Nothing left to review. New results come each night.',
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
			<form method="post" action="<?php p($notice['undo']); ?>" class="notice" role="status">
				<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
				<input type="hidden" name="scope" value="<?php p($_['scope']); ?>">
				<span>
					<?php if ($notice['kind'] === 'hidden'): ?>
						<?php p($notice['title']); ?> hidden.
					<?php elseif ($notice['album'] !== null): ?>
						Saved as album “<?php p($notice['album']); ?>”.
					<?php else: ?>
						<?php p($notice['title']); ?> saved.
					<?php endif; ?>
				</span>
				<?php if ($notice['memories'] !== ''): ?><a href="<?php p($notice['memories']); ?>" class="button quiet">Open in Memories</a><?php endif; ?>
				<button type="submit" name="action" value="undo" class="quiet">Undo</button>
			</form>
		<?php elseif ($_['undone'] === 'saved'): ?>
			<p class="notice" role="status">Back in Rückschau. The album stays.</p>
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
	<?php if (count($_['scopes']) > 1): ?>
		<nav class="tabs" aria-label="Show">
			<a href="<?php p($_['all']); ?>"<?php if ($_['scope'] === ''): ?> aria-current="page"<?php endif; ?>>All</a>
			<?php foreach ($_['scopes'] as $s): ?>
				<a href="<?php p($s['url']); ?>"<?php if ($s['name'] === $_['scope']): ?> aria-current="page"<?php endif; ?>><?php p(ucfirst($s['name'])); ?></a>
			<?php endforeach; ?>
		</nav>
	<?php endif; ?>
	<?php if ($state !== ''): ?>
		<div class="state">
			<?php $icon('photos'); ?>
			<p><?php p($state); ?></p>
			<?php if (!$_['ran'] && !$_['on']): ?><a href="<?php p($_['settings']); ?>" class="button primary">Open settings</a><?php endif; ?>
		</div>
	<?php endif; ?>
	<ul class="cards">
		<?php foreach ($_['cards'] as $card): ?>
			<li>
				<a href="<?php p($card['url']); ?>" class="card">
					<?php if ($card['thumb'] !== ''): ?>
						<img src="<?php p($card['thumb']); ?>" width="320" height="240" loading="lazy" alt="">
					<?php else: ?>
						<span class="blank"></span>
					<?php endif; ?>
					<h2><?php p($card['title']); ?></h2>
					<small><?php p($card['dates']); ?> · <?php p(number_format($card['photos'])); ?> <?php p($card['photos'] === 1 ? 'photo' : 'photos'); ?></small>
					<?php if ($card['open']): ?><span class="badge">Still growing</span><?php endif; ?>
				</a>
				<?php if (!$card['open']): ?>
					<details class="menu">
						<summary aria-label="More for <?php p($card['title']); ?>, <?php p($card['dates']); ?>"><?php $icon('more'); ?></summary>
						<form method="post" action="<?php p($card['action']); ?>">
							<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
							<input type="hidden" name="scope" value="<?php p($_['scope']); ?>">
							<button type="submit" name="action" value="save" class="quiet">Save picks as album</button>
							<button type="submit" name="action" value="hide" class="quiet">Hide collection</button>
						</form>
					</details>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ul>
</div>
</div>
