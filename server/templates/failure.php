<?php
/**
 * The failure viewer (§10 G3). `assets/failure.js` fills every element with an id, from `/api/ui/failures/<id>`.
 *
 * @var array{id: string} $vars
 */

use Botfarm\Server\Ui\Template;

?>
<header class="top">
  <h1>Failure <?= Template::e($vars['id']) ?></h1>
  <a href="/failures">All failures</a>
  <a href="/">Overview</a>
</header>
<div id="problem" class="problem" role="alert" hidden></div>
<main data-failure="<?= Template::e($vars['id']) ?>">
  <noscript><p class="empty">The dashboard needs JavaScript.</p></noscript>
  <div id="details" hidden>
    <section id="facts" class="summary" aria-label="Summary"></section>
    <section aria-labelledby="replay-title">
      <h2 id="replay-title">Play it again</h2>
      <div id="replay"></div>
    </section>
    <section aria-labelledby="text-title">
      <h2 id="text-title">What happened</h2>
      <form id="search" class="search" role="search">
        <input id="query" type="search" placeholder="Search in the text" aria-label="Search in the text" autocomplete="off" spellcheck="false">
        <button type="button" data-step="-1" disabled>Previous</button>
        <button type="button" data-step="1" disabled>Next</button>
        <small id="place" role="status"></small>
      </form>
      <div id="text" class="viewer"></div>
    </section>
  </div>
</main>
<dialog id="confirm" class="dialog" aria-labelledby="confirm-title"></dialog>
<div id="toast" class="toast" role="status" hidden></div>
