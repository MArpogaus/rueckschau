<?php

declare(strict_types=1);

style('rueckschau', 'admin');
$status = $_['status'];
?>
<div id="rueckschau" class="section">
	<h2>Rückschau</h2>
	<?php if ($status === null): ?>
		<p>No run has reported yet. The timer <code>rueckschau-feed.timer</code> starts the run each night.</p>
	<?php else: ?>
		<p>
			<strong>Feed of the users</strong>: <?php p($status['state']); ?>, <?php p($_['when']); ?><?php if ($status['detail'] !== ''): ?> (<?php p($status['detail']); ?>)<?php endif; ?>.
		</p>
		<?php if ($_['stale']): ?>
			<p>This run reported last more than 4 hours ago and counts as stale: the host stopped it without a report, for example after a power loss.</p>
		<?php elseif ($status['state'] === 'done'): ?>
			<p>The nightly run ended. The detail counts the users with a new feed, gives the minutes of the run and names the users whose run failed. It names <code>index</code> when the shared index failed and <code>bad-id</code> for a bad user id. The journal on the host holds the errors: <code>journalctl -u rueckschau-feed</code>.</p>
		<?php elseif ($status['state'] === 'failed'): ?>
			<p>The journal on the host holds the error: <code>journalctl -u rueckschau-feed</code>.</p>
		<?php endif; ?>
	<?php endif; ?>
	<h3>Protected folders</h3>
	<p>The delete view of the feed never moves a photo in these folders or below them to the trash. One folder per line, relative to the files of the user, for example <code>/Documents</code>. The line <code>/</code> protects all photos, and so does a line with <code>.</code> or <code>..</code> as a folder.</p>
	<?php if ($_['unknown'] !== []): ?>
		<p class="notice error">No user has these folders, so they protect nothing: <?php p(implode(', ', $_['unknown'])); ?>. Check the spelling.</p>
	<?php endif; ?>
	<form method="post" action="<?php p($_['protect']); ?>">
		<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
		<textarea name="folders" rows="4" cols="50" aria-label="Protected folders"><?php p($_['protected']); ?></textarea>
		<button type="submit">Save</button>
	</form>
</div>
