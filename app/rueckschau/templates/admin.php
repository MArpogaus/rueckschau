<?php

declare(strict_types=1);

style('rueckschau', 'admin');
$label = static fn (string $target): string => match ($target) {
	'evaluate' => 'Backtest',
	'feed' => 'Feed of the users',
	default => 'Year ' . $target,
};
?>
<div id="rueckschau" class="section">
	<h2>Rückschau</h2>
	<?php if ($_['statuses'] === []): ?>
		<p>No run has reported yet.</p>
	<?php endif; ?>
	<?php foreach ($_['statuses'] as $entry): ?>
		<?php $status = $entry['status']; ?>
		<p>
			<strong><?php p($label($status['target'])); ?></strong>: <?php p($status['state']); ?>, <?php p($entry['when']); ?><?php if ($status['detail'] !== ''): ?> (<?php p($status['detail']); ?>)<?php endif; ?>.
		</p>
		<?php if ($entry['stale']): ?>
			<p>This run reported last more than 37 hours ago and counts as stale: the host stopped it without a report, for example after a power loss.</p>
		<?php elseif ($status['state'] === 'running'): ?>
			<p>The engine works on the host. Runs are offered again when this one ends.</p>
		<?php elseif ($status['state'] === 'ranked'): ?>
			<p>The engine picked the suggestions; the host now sets the tag and the albums. Runs are offered again when this one ends.</p>
		<?php elseif ($status['state'] === 'done' && $status['target'] === 'feed'): ?>
			<p>The nightly run made the feed of each user who turned the feed on. The detail counts the users, gives the minutes of the run and names the users whose run failed. It names <code>index</code> when the shared index failed and <code>bad-id</code> for a bad user id. The journal on the host holds the errors: <code>journalctl -u rueckschau@feed</code>.</p>
		<?php elseif ($status['state'] === 'done' && $status['target'] !== 'evaluate'): ?>
			<p>The tag <code>rueckschau-<?php p($status['target']); ?></code> and the album <code>Rückschau <?php p($status['target']); ?></code> hold the suggestions of the year. Each album <code>Reise &lt;start&gt; bis &lt;end&gt;</code> holds the suggestions of one trip. Each run resets these albums: copy the photos that you keep into an album of your own. Mark the photos that you like as favorites.</p>
		<?php elseif ($status['state'] === 'done'): ?>
			<p>The tables below hold the result. The yearly run follows a pass of variant <code>moment</code>.</p>
		<?php elseif ($status['state'] === 'failed'): ?>
			<p>The journal on the host holds the error: <code>journalctl -u rueckschau@<?php p($status['target']); ?></code>, or <code>journalctl -u rueckschau-backtest</code> for a backtest started by hand.</p>
		<?php endif; ?>
	<?php endforeach; ?>
	<?php if ($_['pending'] !== null): ?>
		<p>Requested: <strong><?php p($label($_['pending'])); ?></strong>. The host starts the run when no other run is active. If the request stays here while no run is active, the host does not watch for it: <code>systemctl status rueckschau-request.path</code>.</p>
		<form method="post" action="<?php p($_['withdraw']); ?>">
			<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
			<button type="submit">Withdraw the request</button>
		</form>
	<?php elseif (!$_['busy']): ?>
		<form method="post" action="<?php p($_['action']); ?>">
			<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
			<label for="rueckschau-year">Year</label>
			<input id="rueckschau-year" name="target" type="text" inputmode="numeric"
				pattern="[0-9]{4}" maxlength="4" required value="<?php p($_['year']); ?>">
			<button type="submit">Suggest photos</button>
		</form>
		<form method="post" action="<?php p($_['action']); ?>">
			<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
			<input type="hidden" name="target" value="evaluate">
			<button type="submit">Run the backtest</button>
		</form>
		<p>The year must be listed in <code>years</code> in params.yaml. A run first indexes the new or changed photos of all years in <code>years</code>. The first index of a year takes 40 to 80 minutes. The backtest uses the book years of params.yaml; the feed runs its own backtest for each user.</p>
	<?php endif; ?>
	<h3>Protected folders</h3>
	<p>The copies review and the delete view of the feed never move a photo in these folders or below them to the trash. One folder per line, relative to the files of the user, for example <code>/Documents</code>.</p>
	<form method="post" action="<?php p($_['protect']); ?>">
		<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
		<textarea name="folders" rows="4" cols="50" aria-label="Protected folders"><?php p($_['protected']); ?></textarea>
		<button type="submit">Save</button>
	</form>
	<?php foreach ($_['trips'] as $year => $trips): ?>
		<h3>Trips in <?php p($year); ?>, from the run of <?php p($trips['when']); ?></h3>
		<pre><?php p($trips['text']); ?></pre>
	<?php endforeach; ?>
	<?php foreach ($_['reports'] as $variant => $report): ?>
		<h3>Backtest of <?php p($report['when']); ?>, variant <?php p($variant); ?></h3>
		<pre><?php p($report['text']); ?></pre>
	<?php endforeach; ?>
</div>
