<?php
/**
 * Every page's frame.
 *
 * @var array{title: string, script: string, content: string} $vars `content` is HTML already
 */

use Botfarm\Server\Ui\Template;

?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<title><?= Template::e($vars['title']) ?></title>
<link rel="icon" href="/assets/icon.svg" type="image/svg+xml">
<link rel="stylesheet" href="/assets/app.css">
<?php if ($vars['script'] !== '') { ?>
<script type="module" src="/assets/<?= Template::e($vars['script']) ?>"></script>
<?php } ?>
</head>
<body>
<?= $vars['content'] ?>
</body>
</html>
