<?php

declare(strict_types=1);

style('photobook', 'admin');
$status = $_['status'];
$name = $status === null ? '' : ($status['target'] === 'evaluate' ? 'Backtest' : 'Year ' . $status['target']);
?>
<div id="photobook" class="section">
	<h2>Photobook</h2>
	<?php if ($status === null): ?>
		<p>No run has reported yet.</p>
	<?php else: ?>
		<p>
			<strong><?php p($name); ?></strong>: <?php p($status['state']); ?>, <?php p($_['when']); ?>.
			<?php p($status['detail']); ?>
		</p>
		<?php if ($_['stale']): ?>
			<p>This run reported last more than 37 hours ago and counts as stale: the host stopped it without a report, for example after a power loss.</p>
		<?php elseif ($status['state'] === 'running'): ?>
			<p>The engine works on the host.</p>
		<?php elseif ($status['state'] === 'ranked'): ?>
			<p>The engine picked the suggestions; the host now sets the tag.</p>
		<?php elseif ($status['state'] === 'done' && $status['target'] !== 'evaluate'): ?>
			<p>The tag <code>photobook-<?php p($status['target']); ?></code> holds the suggestions. Review them in Memories, Tags, and mark the photos for the book as favorites.</p>
		<?php elseif ($status['state'] === 'done'): ?>
			<p>The tables below hold the result. A variant passes when its recall beats the best baseline by the margin.</p>
		<?php elseif ($status['state'] === 'failed'): ?>
			<p>The journal on the host holds the error: <code>journalctl -u nextcloud-photobook@<?php p($status['target']); ?></code>, or <code>journalctl -u photobook-backtest</code> for a backtest started by hand.</p>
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
		<p>A run embeds each year of <code>years</code> in params.yaml that is new or has new photos, 40 to 80 minutes per year. The other years take minutes.</p>
	<?php endif; ?>
	<?php foreach ($_['reports'] as $variant => $report): ?>
		<h3>Backtest of <?php p($report['when']); ?>, variant <?php p($variant); ?></h3>
		<pre><?php p($report['text']); ?></pre>
	<?php endforeach; ?>
</div>
