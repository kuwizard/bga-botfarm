<?php
/**
 * One client's page (§8 F4). `assets/client.js` fills every element with an id, from `/api/ui/clients/<id>`
 * and its `/metrics`.
 *
 * @var array{id: string} $vars
 */

use Botfarm\Server\Ui\Template;

?>
<header class="top">
  <h1 id="name">Client <?= Template::e($vars['id']) ?></h1>
  <a href="/">Overview</a>
</header>
<div id="problem" class="problem" role="alert" hidden></div>
<main data-client="<?= Template::e($vars['id']) ?>">
  <noscript><p class="empty">The dashboard needs JavaScript.</p></noscript>
  <section id="client" aria-label="Status"></section>
  <div id="details" hidden>
    <section aria-labelledby="charts-title">
      <h2 id="charts-title">Last 24 hours</h2>
      <div id="charts" class="charts"><p class="empty">Loading…</p></div>
      <details class="hourly"><summary>The same by the hour, as a table</summary><div id="hourly"></div></details>
    </section>
    <section aria-labelledby="running-title">
      <h2 id="running-title">Games being played</h2>
      <div id="running"></div>
    </section>
    <div class="columns">
      <section aria-labelledby="settings-title">
        <h2 id="settings-title">Settings</h2>
        <form id="settings" class="panel"></form>
      </section>
      <section aria-labelledby="commands-title">
        <h2 id="commands-title">Commands</h2>
        <div id="buttons" class="commands"></div>
        <form id="power" class="commands power"></form>
        <div id="power-note"></div>
        <div id="commands"></div>
      </section>
    </div>
    <section aria-labelledby="events-title">
      <div class="section-head">
        <h2 id="events-title">Events</h2>
        <label class="filter">Show
          <select id="level">
            <option value="info">everything</option>
            <option value="warn">warnings and errors</option>
            <option value="error">errors only</option>
          </select>
        </label>
      </div>
      <div id="events"></div>
    </section>
    <section aria-labelledby="computer-title">
      <h2 id="computer-title">Computer</h2>
      <div id="computer"></div>
    </section>
  </div>
</main>
<dialog id="confirm" class="dialog" aria-labelledby="confirm-title"></dialog>
<div id="toast" class="toast" role="status" hidden></div>
