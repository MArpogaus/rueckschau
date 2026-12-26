<?php

declare(strict_types=1);

style('rueckschau', 'admin');
?>
<div id="rueckschau" class="section">
	<h2>Rückschau</h2>
	<h3>Protected folders</h3>
	<p>The page “Clean up” never moves a photo in these folders or below them to the trash. One folder per line, relative to the files of the user, for example <code>/Documents</code>. The line <code>/</code> protects all photos, and so does a line with <code>.</code> or <code>..</code> as a folder.</p>
	<?php if ($_['unknown'] !== []): ?>
		<p class="notice error">No user has these folders, so they protect nothing: <?php p(implode(', ', $_['unknown'])); ?>. Check the spelling.</p>
	<?php endif; ?>
	<form method="post" action="<?php p($_['protect']); ?>">
		<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
		<textarea name="folders" rows="4" cols="50" aria-label="Protected folders"><?php p($_['protected']); ?></textarea>
		<button type="submit">Save</button>
	</form>
</div>
