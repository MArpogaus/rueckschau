<?php

declare(strict_types=1);

style('photobook', 'admin');
$status = $_['status'];
?>
<div id="photobook" class="section">
	<h2>Photobook</h2>
	<?php if ($status === null): ?>
		<p>No run has reported yet.</p>
	<?php else: ?>
		<p>
			Last run: <strong><?php p($status['target']); ?></strong>,
			<?php p($status['state']); ?>,
			<?php p($_['when']); ?>.
			<?php p($status['detail']); ?>
		</p>
		<?php if ($status['state'] === 'failed'): ?>
			<p>The host journal holds the error: <code>journalctl -u nextcloud-photobook@<?php p($status['target']); ?></code>.</p>
		<?php endif; ?>
	<?php endif; ?>
	<?php if ($_['pending'] !== null): ?>
		<p>Requested: <strong><?php p($_['pending']); ?></strong>. The host starts the run when it reads the request. If the request stays here, the host does not watch for it: <code>systemctl status nextcloud-photobook-request.path</code>.</p>
	<?php elseif (!$_['busy']): ?>
		<form method="post" action="<?php p($_['action']); ?>">
			<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
			<label for="photobook-year">Year</label>
			<input id="photobook-year" name="target" type="text" inputmode="numeric"
				pattern="[0-9]{4}" maxlength="4" required value="<?php p($_['year']); ?>">
			<button type="submit">Suggest photos</button>
		</form>
		<form method="post" action="<?php p($_['action']); ?>">
			<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
			<input type="hidden" name="target" value="evaluate">
			<button type="submit">Run the backtest</button>
		</form>
	<?php endif; ?>
	<?php foreach ($_['reports'] as $variant => $text): ?>
		<h3>Backtest, variant <?php p($variant); ?></h3>
		<pre><?php p($text); ?></pre>
	<?php endforeach; ?>
</div>
