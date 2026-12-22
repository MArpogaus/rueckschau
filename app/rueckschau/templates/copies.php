<?php

declare(strict_types=1);

style('rueckschau', 'photos');
$first = $_['first'];
?>
<div id="app-content">
<div id="rueckschau-photos">
	<h2>Rückschau</h2>
	<p class="years"><a href="<?php p($_['back']); ?>">Year <?php p($_['year']); ?></a> <a href="" aria-current="page">Copies</a></p>
	<?php if ($_['stale']): ?>
		<p class="notice">That group is not in the file any more.</p>
	<?php elseif ($_['trashed'] >= 0): ?>
		<?php $refused = array_sum($_['refused']); ?>
		<?php if ($_['trashed'] === 0 && $refused === 0 && $_['deleted'] === 0): ?>
			<p class="notice">Nothing selected.</p>
		<?php else: ?>
			<?php $list = array_map(static fn (string $why, int $count): string => "$count $why", array_keys($_['refused']), $_['refused']); ?>
			<p class="notice"><?php p($_['trashed']); ?> moved to the trash, <?php p($refused); ?> refused<?php p($refused > 0 ? ': ' . implode(', ', $list) : ''); ?>.</p>
			<?php if ($_['deleted'] > 0): ?><p class="notice error"><?php p($_['deleted']); ?> deleted for good: the trash did not keep them.</p><?php endif; ?>
		<?php endif; ?>
	<?php endif; ?>
	<p>Groups left: <?php p($_['groups']); ?>. Photos that can go to the trash: <?php p($_['offered']); ?>. The checks run again when you click.</p>
	<?php if ($first === null): ?>
		<p>No group is left to review.</p>
	<?php else: ?>
		<form method="post" action="<?php p($_['action']); ?>">
			<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
			<h3>Keep</h3>
			<ul class="photos">
				<li>
					<img src="<?php p($_['thumb']($first['group']['keeper']['fileid'])); ?>" width="256" height="256" loading="lazy" alt="Photo <?php p($first['group']['keeper']['fileid']); ?>">
					<small><?php p($first['group']['keeper']['w']); ?> x <?php p($first['group']['keeper']['h']); ?></small>
				</li>
			</ul>
			<h3>Move to the trash</h3>
			<ul class="photos">
				<?php foreach ($first['group']['members'] as $member): ?>
					<?php $why = $first['verdicts'][$member['fileid']]; ?>
					<li>
						<img src="<?php p($_['thumb']($member['fileid'])); ?>" width="256" height="256" loading="lazy" alt="Photo <?php p($member['fileid']); ?>">
						<label>
							<input type="checkbox" name="ids[]" value="<?php p($member['fileid']); ?>"<?php if ($why === null): ?> checked<?php else: ?> disabled<?php endif; ?>>
							<?php p($member['w']); ?> x <?php p($member['h']); ?>, cos <?php p(number_format($member['cos'], 4, '.', '')); ?>
						</label>
						<?php if ($why !== null): ?><small>Not offered: <?php p($_['reasons'][$why]); ?></small><?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<p class="actions">
				<button type="submit" name="action" value="skip">Skip group</button>
				<button type="submit" name="action" value="trash">Move to trash</button>
			</p>
		</form>
	<?php endif; ?>
</div>
</div>
