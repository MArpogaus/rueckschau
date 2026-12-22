<?php

declare(strict_types=1);

style('rueckschau', 'admin');
script('rueckschau', 'personal');
$errors = $_['errors'];
$last = count($_['rows']) - 1;
?>
<div id="rueckschau" class="section">
	<h2>Rückschau</h2>
	<?php if ($_['saved']): ?>
		<p class="notice">Saved.<?php if ($_['on']): ?> The next nightly run uses these scopes.<?php endif; ?></p>
	<?php elseif ($errors !== []): ?>
		<p class="notice error">Nothing is saved. Fix the marked entries.</p>
	<?php endif; ?>
	<?php if (isset($errors['file'])): ?><p class="error"><?php p($errors['file']); ?></p><?php endif; ?>
	<form method="post" action="<?php p($_['action']); ?>">
		<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
		<p>
			<input id="rueckschau-on" class="checkbox" type="checkbox" name="on" value="1"<?php if ($_['on']): ?> checked<?php endif; ?>>
			<label for="rueckschau-on">Make my <a href="<?php p($_['feed']); ?>">Rückschau feed</a> each night</label>
		</p>
		<h3>Scopes</h3>
		<p>A scope groups your photos by year, trip, month or place. Each group with at least the minimum of photos becomes a result. The size is the number of its picks. The spread <code>days</code> spreads the picks over the days; <code>top</code> takes the best. A row with an empty name is left out. The name is part of each result: a new name brings back the results that you saved or hid under the old name. Rückschau stores the rows only when they differ from the defaults, so an update can bring you new defaults.</p>
		<?php if (isset($errors['scopes'])): ?><p class="error"><?php p($errors['scopes']); ?></p><?php endif; ?>
		<div class="scroll">
		<table class="scopes">
			<thead>
				<tr><th>Name</th><th>Grouping</th><th>Minimum of photos</th><th>Size</th><th>Spread</th><th></th></tr>
			</thead>
			<tbody>
				<?php foreach ($_['rows'] as $row => $scope): ?>
					<tr<?php if ($row === $last): ?> data-blank<?php endif; ?>>
						<td><input type="text" name="name[]" value="<?php p($scope['name']); ?>" pattern="[a-z0-9_\-]+" maxlength="<?php p($_['max_name']); ?>" title="Only a-z, 0-9, _ and -, at most <?php p($_['max_name']); ?> characters" aria-label="Name"></td>
						<td>
							<select name="by[]" aria-label="Grouping">
								<?php foreach ($_['bys'] as $by): ?>
									<option value="<?php p($by); ?>"<?php if ($scope['by'] === $by): ?> selected<?php endif; ?>><?php p($by); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
						<td><input type="number" name="min_photos[]" value="<?php p($scope['min_photos']); ?>" min="1" aria-label="Minimum of photos"></td>
						<td><input type="number" name="size[]" value="<?php p($scope['size']); ?>" min="1" max="<?php p($_['max_size']); ?>" aria-label="Size"></td>
						<td>
							<select name="spread[]" aria-label="Spread">
								<?php foreach ($_['spreads'] as $spread): ?>
									<option value="<?php p($spread); ?>"<?php if ($scope['spread'] === $spread): ?> selected<?php endif; ?>><?php p($spread); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
						<td><button type="button" data-remove hidden>Remove</button></td>
					</tr>
					<?php if (isset($errors["scopes.$row"])): ?>
						<tr class="error"><td colspan="6"><?php p($errors["scopes.$row"]); ?></td></tr>
					<?php endif; ?>
				<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<p><button type="button" data-add hidden>Add a scope</button></p>
		<h3>Years</h3>
		<p>A favorite is a photo that you like. A book year is a year with complete favorites: you marked every photo of the year that you like. An assisted year is a book year whose favorites came partly from Rückschau. The backtest tests the order on each book year that is not assisted, and needs at least 2 of them. Each of them learns from 2 other book years; an assisted year counts only for the years after it. When the backtest passes, the order follows your taste; else it follows the quality of the photos. Separate the years with commas.</p>
		<p>
			<label for="rueckschau-book">Book years</label>
			<input id="rueckschau-book" type="text" name="book_years" value="<?php p($_['book_years']); ?>" placeholder="2021, 2022">
		</p>
		<?php if (isset($errors['book_years'])): ?><p class="error"><?php p($errors['book_years']); ?></p><?php endif; ?>
		<p>
			<label for="rueckschau-assisted">Assisted years</label>
			<input id="rueckschau-assisted" type="text" name="assisted_years" value="<?php p($_['assisted_years']); ?>">
		</p>
		<?php if (isset($errors['assisted_years'])): ?><p class="error"><?php p($errors['assisted_years']); ?></p><?php endif; ?>
		<button type="submit" class="primary">Save</button>
	</form>
</div>
