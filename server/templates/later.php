<?php
/** @var array{name: string, commit: string} $vars */

use Botfarm\Server\Ui\Template;

?>
<main class="later">
<h1><?= Template::e($vars['name']) ?></h1>
<p>This page isn’t built yet. It comes with commit <?= Template::e($vars['commit']) ?> of the plan.</p>
<p><a href="/">Back to the overview</a></p>
</main>
