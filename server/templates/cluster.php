<?php
/**
 * One cluster's page (§10 G3). `assets/cluster.js` fills every element with an id, from `/api/ui/clusters/<id>`.
 *
 * @var array{id: string} $vars
 */

use Botfarm\Server\Ui\Template;

?>
<header class="top">
  <h1>Cluster <?= Template::e($vars['id']) ?></h1>
  <a href="/failures">All failures</a>
  <a href="/">Overview</a>
</header>
<div id="problem" class="problem" role="alert" hidden></div>
<main data-cluster="<?= Template::e($vars['id']) ?>">
  <noscript><p class="empty">The dashboard needs JavaScript.</p></noscript>
  <div id="details" hidden>
    <section id="header" class="summary" aria-label="Summary"></section>
    <div class="columns">
      <section aria-labelledby="triage-title">
        <h2 id="triage-title">Triage</h2>
        <div class="triage">
          <form id="status" class="panel"></form>
          <div class="panel triage">
            <div id="links"></div>
            <form id="link" class="triage">
              <div class="link-fields">
                <label>Link to<select name="kind">
                  <option value="commit">commit</option>
                  <option value="bug">BGA bug</option>
                  <option value="cluster">cluster</option>
                </select></label>
                <label>Its hash or number<input name="ref" required autocomplete="off" spellcheck="false"></label>
                <button>Add link</button>
              </div>
              <p class="error" role="alert" hidden></p>
            </form>
          </div>
          <form id="merge" class="panel"></form>
        </div>
      </section>
      <section aria-labelledby="notes-title">
        <h2 id="notes-title">Notes</h2>
        <form id="note" class="panel">
          <label>New note<textarea name="body" required aria-describedby="note-help"></textarea>
            <small id="note-help">Markdown. A note can’t be edited later, only deleted.</small></label>
          <div id="preview" class="markdown preview" aria-label="Preview" hidden></div>
          <p class="error" role="alert" hidden></p>
          <div class="buttons"><button class="primary">Add note</button></div>
        </form>
        <div id="notes" class="notes"></div>
      </section>
    </div>
    <section aria-labelledby="replays-title">
      <div class="section-head">
        <h2 id="replays-title">Replays</h2>
        <button type="button" id="replay" class="primary" data-action="replay">Replay on current code</button>
      </div>
      <div id="replays"></div>
    </section>
    <section aria-labelledby="codes-title">
      <h2 id="codes-title">Games per code</h2>
      <div id="codes" class="panel"></div>
    </section>
    <section aria-labelledby="members-title">
      <div class="section-head">
        <h2 id="members-title">Failures</h2>
        <div class="buttons">
          <button type="button" id="replay-picked" data-action="replay-picked" hidden></button>
          <button type="button" id="split" data-action="split" disabled></button>
        </div>
      </div>
      <div id="members"></div>
    </section>
  </div>
</main>
<dialog id="confirm" class="dialog" aria-labelledby="confirm-title"></dialog>
<dialog id="fixed" class="dialog" aria-labelledby="fixed-title"></dialog>
<div id="toast" class="toast" role="status" hidden></div>
