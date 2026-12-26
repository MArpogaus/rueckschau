<?php

declare(strict_types=1);

style('rueckschau', 'photoswipe');
style('rueckschau', 'photos');
script('rueckschau', 'main');
?>
<div id="app-content">
	<main id="rueckschau" data-on="<?php p($_['on'] ? '1' : ''); ?>"></main>
	<div id="rueckschau-toast" role="status"></div>
</div>
