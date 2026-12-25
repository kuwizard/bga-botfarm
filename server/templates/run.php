<?php
/**
 * One run's page (§8 F3). `assets/run.js` fills every element with an id, from `/api/ui/runs/<id>`.
 *
 * @var array{id: string} $vars
 */

use Botfarm\Server\Ui\Template;

?>
<header class="top">
  <h1><?= Template::e($vars['id']) ?></h1>
  <a href="/">Overview</a>
</header>
<div id="problem" class="problem" role="alert" hidden></div>
<main data-run="<?= Template::e($vars['id']) ?>">
  <noscript><p class="empty">The dashboard needs JavaScript.</p></noscript>
  <section id="run" class="runs" aria-label="Status"></section>
  <div id="details" hidden>
    <section aria-labelledby="clients-title">
      <h2 id="clients-title">Clients</h2>
      <div id="players"></div>
      <div id="clients"></div>
    </section>
    <section aria-labelledby="tallies-title">
      <h2 id="tallies-title">How the games went</h2>
      <div id="tallies"></div>
    </section>
    <section aria-labelledby="failures-title">
      <h2 id="failures-title">Failures</h2>
      <div id="failures" class="groups"></div>
    </section>
    <section aria-labelledby="errors-title">
      <h2 id="errors-title">Job errors</h2>
      <div id="errors" class="groups"></div>
    </section>
    <section aria-labelledby="durations-title">
      <h2 id="durations-title">Game length</h2>
      <div id="durations"></div>
    </section>
    <section aria-labelledby="settings-title">
      <h2 id="settings-title">Settings</h2>
      <div id="settings"></div>
    </section>
  </div>
</main>
<dialog id="confirm" class="dialog" aria-labelledby="confirm-title"></dialog>
<div id="toast" class="toast" role="status" hidden></div>
