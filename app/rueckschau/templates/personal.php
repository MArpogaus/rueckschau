<?php

declare(strict_types=1);

style('rueckschau', 'admin');
script('rueckschau', 'personal');
$errors = $_['errors'];
?>
<div id="rueckschau" class="section">
	<h2>Rückschau</h2>
	<?php if ($_['saved']): ?>
		<p class="notice" role="status">Saved.<?php if ($_['on']): ?> The next night uses these settings.<?php endif; ?></p>
	<?php elseif ($errors !== []): ?>
		<p class="notice error" role="alert">Nothing is saved. Fix the marked entries.</p>
	<?php endif; ?>
	<form method="post" action="<?php p($_['action']); ?>">
		<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
		<p>
			<input id="rueckschau-on" class="checkbox" type="checkbox" name="on" value="1"<?php if ($_['on']): ?> checked<?php endif; ?>>
			<label for="rueckschau-on">Find my best photos each night</label>
		</p>
		<p><a href="<?php p($_['feed']); ?>">Open Rückschau</a></p>
		<h3>What to make</h3>
		<p>Each row makes one collection per year, trip or place. The row per people makes one per person and group that you tick below.</p>
		<details>
			<summary>How this works</summary>
			<p>A place is a town with its surroundings. When you go away for a night or to more than one place, the photos are a trip. Everyday places, with photos in at least 6 of 12 months, are never part of a trip. All other photos with a position belong to their place.</p>
			<p>A scene is a group of similar photos. A collection picks one photo from each of its best scenes: at least 10 picks when it has 10 scenes, and at most 500. For a trip, the best photo of each day goes before a second one of the same day. For people, the years take turns.</p>
			<p>A row with an empty name is left out. When you rename a row, the collections that you hid under the old name come back. The saved ones lose the link to their album. To remove a collection of people, untick it below.</p>
		</details>
		<?php if (isset($errors['scopes'])): ?><p class="error"><?php p($errors['scopes']); ?></p><?php endif; ?>
		<?php foreach ($_['rows'] as $row => $scope): ?>
			<fieldset>
				<label>Name
					<input type="text" name="name[]" value="<?php p($scope['name']); ?>" pattern="[a-z0-9_\-]+" maxlength="<?php p($_['max_name']); ?>" title="Only a-z, 0-9, _ and -, at most <?php p($_['max_name']); ?> characters">
				</label>
				<label>Per
					<select name="by[]">
						<?php foreach ($_['bys'] as $by): ?>
							<option value="<?php p($by); ?>"<?php if ($scope['by'] === $by): ?> selected<?php endif; ?>><?php p($by); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label>Fewest photos
					<input type="number" name="min_photos[]" value="<?php p($scope['min_photos']); ?>" min="1">
				</label>
				<label>Picks (% of scenes)
					<input type="number" name="share[]" value="<?php p($scope['share']); ?>" min="1" max="100">
				</label>
				<button type="button" data-remove>Remove</button>
				<?php if (isset($errors["scopes.$row"])): ?><p class="error"><?php p($errors["scopes.$row"]); ?></p><?php endif; ?>
			</fieldset>
		<?php endforeach; ?>
		<p><button type="button" data-add>Add a row</button></p>
		<h3>People</h3>
		<?php if (isset($errors['people'])): ?><p class="error"><?php p(ucfirst($errors['people'])); ?>.</p><?php endif; ?>
		<?php if ($_['people'] === []): ?>
			<p>Name people in Memories first. Then you can choose them here.</p>
		<?php else: ?>
			<p>Tick who gets a collection over all years. The number counts the photos that show the person. Below the fewest photos of the row per people, a person or group gets no collection.</p>
			<ul class="people" role="group" aria-label="People and groups">
				<?php foreach ([...$_['groups'], ...$_['people']] as $i => $group): ?>
					<li>
						<input id="rueckschau-people-<?php p($i); ?>" class="checkbox" type="checkbox" name="people[]" value="<?php p($group['value']); ?>"<?php if ($group['on']): ?> checked<?php endif; ?>>
						<label for="rueckschau-people-<?php p($i); ?>"><?php p($group['names']); ?><?php if ($group['photos'] !== null): ?> <small><?php p(number_format($group['photos'])); ?></small><?php endif; ?></label>
					</li>
				<?php endforeach; ?>
			</ul>
			<details>
				<summary>New group</summary>
				<p>Tick everyone who must be in the photo, then save. The group holds the photos that show all of them together.</p>
				<ul class="people" role="group" aria-label="People of the new group">
					<?php foreach ($_['people'] as $i => $group): ?>
						<li>
							<input id="rueckschau-group-<?php p($i); ?>" class="checkbox" type="checkbox" name="group[]" value="<?php p($group['names']); ?>">
							<label for="rueckschau-group-<?php p($i); ?>"><?php p($group['names']); ?></label>
						</li>
					<?php endforeach; ?>
				</ul>
			</details>
		<?php endif; ?>
		<h3>Your taste</h3>
		<p>Picks follow photo quality until your favorites show your taste.</p>
		<details>
			<summary>When does it use my taste?</summary>
			<p>Rückschau needs 3 years with at least 50 favorites each. Favorites that you mark in Rückschau do not count for this test, because Rückschau suggested them.</p>
			<p>It then learns from all but one of these years and tests the order on the year left out. When your taste finds clearly more of your favorites than quality does, the picks follow your taste.</p>
			<p>In a burst of shots, quality picks the shot to keep. Your taste takes over after a test on at least 100 bursts shows that it finds your favorite shot more often.</p>
		</details>
		<p><button type="submit" class="primary">Save</button></p>
	</form>
</div>
