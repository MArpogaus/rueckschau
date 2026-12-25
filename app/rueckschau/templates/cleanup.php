<?php

declare(strict_types=1);

style('rueckschau', 'photos');
script('rueckschau', 'feed');
script('rueckschau', 'library');
$icon = include __DIR__ . '/icon.php';
$shot = include __DIR__ . '/shot.php';
$folders = include __DIR__ . '/folders.php';
$state = match (true) {
	$_['scenes'] !== [] => '',
	$_['more'] !== '' => 'All shots of these scenes stay: favorites, photos in albums or changed files.',
	!$_['first'] => 'That was the last scene.',
	$_['folders'] !== [] => 'No weak shots in these folders.',
	default => 'Nothing to clean up. New weak shots come with the next nights.',
};
?>
<div id="app-content">
<div id="rueckschau-photos">
	<header class="top">
		<a href="<?php p($_['back']); ?>" class="button quiet" aria-label="Back to Rückschau"><?php $icon('back'); ?></a>
		<div>
			<h1>Clean up</h1>
			<small><?php p($_['summary']); ?></small>
		</div>
	</header>
	<?php $folders($_['folders'], $_['narrow']); ?>
	<div class="hint">
		<p>Each scene has several shots of one moment. The best one stays. Uncheck a shot to keep it too.</p>
		<details>
			<summary>What happens to these photos?</summary>
			<p>Nothing moves until you click. Weak shots go to the trash of Nextcloud, and you can restore them there. A scene that you finished does not come back.</p>
			<p>Only your own files go. A favorite of any user, a photo in an album, and a file in a protected folder always stay. Nextcloud checks this again when you click.</p>
			<p>When the trash needs space, Nextcloud deletes its oldest files for good, sometimes soon after the click.</p>
			<p>Is another shot better? Mark it as favorite in its folder. After the next night it stays, and the others are the weak shots.</p>
			<p><a href="<?php p($_['trash']); ?>" class="button">Open trash</a></p>
		</details>
	</div>
	<p class="hidden-visually" aria-live="polite" data-said></p>
	<div id="scenes" data-time="<?php p($_['time']); ?>" data-undo="<?php p($_['undo']); ?>">
		<?php foreach ($_['scenes'] as $n => $scene): ?>
			<form method="post" action="<?php p($_['action']); ?>" class="scene" data-keeper="<?php p($scene['keeper']['fileid']); ?>" aria-labelledby="scene-<?php p($n); ?>">
				<header>
					<h2 id="scene-<?php p($n); ?>" tabindex="-1"><?php p($scene['day']); ?></h2>
					<button type="submit" value="trash" class="error" data-trash>Trash <?php p($scene['going']); ?> weak <?php p($scene['going'] === 1 ? 'shot' : 'shots'); ?></button>
					<button type="submit" value="keep">Keep all</button>
				</header>
				<ul class="shots">
					<li>
						<figure>
							<?php $shot($scene['keeper'], 'The photo that stays, ' . $scene['day']); ?>
							<figcaption class="stays"><?php $icon('check'); ?>Stays</figcaption>
						</figure>
					</li>
					<?php foreach ($scene['shots'] as $photo): ?>
						<li>
							<label class="pick">
								<input type="checkbox" autocomplete="off" value="<?php p($photo['fileid']); ?>" aria-label="<?php p($photo['why'] === null ? 'Move the photo from ' . $photo['taken'] . ' to the trash' : 'Kept: ' . $_['reasons'][$photo['why']]); ?>"<?php if ($photo['why'] === null): ?> checked<?php else: ?> disabled<?php endif; ?>>
								<span class="circle"><?php $icon($photo['why'] === null ? 'check' : 'lock'); ?></span>
							</label>
							<figure>
								<?php $shot($photo, 'Weak shot from ' . $photo['taken']); ?>
								<?php if ($photo['why'] === null): ?>
									<figcaption class="goes"><?php $icon('trash'); ?>To trash</figcaption>
									<figcaption class="stays"><?php $icon('check'); ?>Stays</figcaption>
								<?php else: ?>
									<figcaption class="why">Kept: <?php p($_['reasons'][$photo['why']]); ?></figcaption>
								<?php endif; ?>
							</figure>
						</li>
					<?php endforeach; ?>
				</ul>
			</form>
		<?php endforeach; ?>
	</div>
	<?php if ($state !== ''): ?>
		<div class="state">
			<?php $icon('photos'); ?>
			<p><?php p($state); ?></p>
			<?php if (!$_['first']): ?><a href="<?php p($_['start']); ?>" class="button">Back to the first scenes</a><?php endif; ?>
		</div>
	<?php endif; ?>
	<?php if ($_['more'] !== ''): ?>
		<p class="next"><a href="<?php p($_['more']); ?>" class="button">Show the next scenes</a></p>
	<?php endif; ?>
</div>
</div>
