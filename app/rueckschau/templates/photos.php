<?php

declare(strict_types=1);

style('rueckschau', 'photos');
?>
<div id="app-content">
<div id="rueckschau-photos">
	<h2>Rückschau</h2>
	<?php if ($_['year'] === ''): ?>
		<p>No year has reported its photos yet. Run a year in the administration settings.</p>
	<?php else: ?>
		<p class="years">
			<?php foreach ($_['years'] as $y): ?>
				<a href="<?php p($y['url']); ?>"<?php if ($y['year'] === $_['year']): ?> aria-current="page"<?php endif; ?>><?php p($y['year']); ?></a>
			<?php endforeach; ?>
		</p>
		<?php if ($_['copies'] !== ''): ?>
			<p><a href="<?php p($_['copies']); ?>">Copies</a></p>
		<?php endif; ?>
		<p class="slots">
			<a href="<?php p($_['all']); ?>"<?php if ($_['slot'] === ''): ?> aria-current="page"<?php endif; ?>>all</a>
			<?php foreach ($_['slots'] as $s): ?>
				<a href="<?php p($s['url']); ?>"<?php if ($s['name'] === $_['slot']): ?> aria-current="page"<?php endif; ?>><?php p($s['name']); ?>: <?php p($s['count']); ?></a>
			<?php endforeach; ?>
		</p>
		<?php if ($_['groups'] === []): ?>
			<p>No photo has the slot <code><?php p($_['slot']); ?></code>.</p>
		<?php endif; ?>
		<?php foreach ($_['groups'] as $motive => $photos): ?>
			<h3><?php p($motive === '' ? 'No motive' : 'Motive ' . $motive); ?> (<?php p(count($photos)); ?>)</h3>
			<ul class="photos">
				<?php foreach ($photos as $photo): ?>
					<li>
						<img src="<?php p($photo['thumb']); ?>" width="256" height="256" loading="lazy" alt="Photo <?php p($photo['fileid']); ?>">
						<div class="head">
							<span class="slot slot-<?php p($photo['slot']); ?>"><?php p($photo['slot']); ?></span>
							<strong><?php p(number_format($photo['score'], 2, '.', '')); ?></strong>
						</div>
						<span class="reason"><?php p($photo['reason']); ?></span>
						<small>event <?php p($photo['event']); ?>, trip <?php p($photo['trip']); ?>, moment <?php p($photo['moment']); ?>, scene <?php p($photo['scene']); ?></small>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endforeach; ?>
	<?php endif; ?>
</div>
</div>
