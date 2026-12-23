<?php
/** Every cluster of failures (§10 G3). `assets/failures.js` fills every element with an id, from `/api/ui/failures`. */
?>
<header class="top">
  <h1>Failures</h1>
  <a href="/">Overview</a>
</header>
<div id="problem" class="problem" role="alert" hidden></div>
<main>
  <noscript><p class="empty">The dashboard needs JavaScript.</p></noscript>
  <div id="filters" class="filters"></div>
  <div id="clusters"><p class="empty">Loading…</p></div>
</main>
<dialog id="confirm" class="dialog" aria-labelledby="confirm-title"></dialog>
<div id="toast" class="toast" role="status" hidden></div>
