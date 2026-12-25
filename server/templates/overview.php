<?php
/**
 * The overview (§8 F2). `assets/app.js` fills every element with an id, from `/api/ui/state`.
 */
?>
<header class="top">
  <h1>Botfarm</h1>
  <div id="totals" class="totals"></div>
  <div class="sync">
    <button type="button" data-action="go-away" disabled>I’m going offline</button>
    <button type="button" data-action="sync">Sync</button>
    <div id="sync" class="sync-result"></div>
  </div>
</header>
<div id="problem" class="problem" role="alert" hidden></div>
<div id="away" class="away" role="status" hidden></div>
<main>
  <noscript><p class="empty">The dashboard needs JavaScript.</p></noscript>
  <section aria-labelledby="clients-title">
    <h2 id="clients-title">Clients</h2>
    <div id="clients" class="clients"><p class="empty">Loading…</p></div>
  </section>
  <section aria-labelledby="runs-title">
    <div class="section-head">
      <h2 id="runs-title">Runs</h2>
      <button type="button" class="primary" data-action="new-run">New run</button>
    </div>
    <div id="runs" class="runs"></div>
  </section>
  <section aria-labelledby="clusters-title">
    <div class="section-head">
      <h2 id="clusters-title">New failures, last 24 hours</h2>
      <a href="/failures">All failures</a>
    </div>
    <div id="clusters"></div>
  </section>
</main>
<dialog id="confirm" class="dialog" aria-labelledby="confirm-title"></dialog>
<dialog id="new-run" class="dialog" aria-labelledby="new-run-title"></dialog>
<div id="toast" class="toast" role="status" hidden></div>
