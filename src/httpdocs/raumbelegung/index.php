<?php
declare(strict_types=1);

header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Raumbelegung</title>
  <link rel="stylesheet" href="./app.css?v=wochenauswahl">
  <script src="./view.js?v=wochenauswahl" defer></script>
</head>
<body>
  <main class="page">
    <header class="intro">
      <p class="site-name" id="site-name" hidden></p>
      <h1>Raumbelegung</h1>
    </header>

    <section class="panel" aria-labelledby="week">
      <div class="toolbar">
        <div>
          <h2 id="week">Diese Woche</h2>
          <p class="muted" id="timezone"></p>
        </div>
        <div class="controls">
          <button type="button" id="previous" aria-label="Vorherige Woche" disabled>‹</button>
          <button type="button" id="current" disabled>Diese Woche</button>
          <button type="button" id="choose-week" aria-haspopup="dialog" aria-controls="week-picker" disabled>Kalender</button>
          <button type="button" id="next" aria-label="Nächste Woche" disabled>›</button>
        </div>
      </div>
      <div id="calendar-status" class="calendar-status" role="status">Belegung wird geladen …</div>
      <button type="button" id="retry" hidden>Erneut laden</button>
      <div class="table-wrap" id="table-wrap" tabindex="0" aria-label="Belegungsplan" hidden>
        <table id="calendar"></table>
      </div>
    </section>

    <dialog class="week-picker" id="week-picker" aria-labelledby="week-picker-title">
      <form method="dialog" id="week-picker-form">
        <h2 class="full" id="week-picker-title">Woche auswählen</h2>
        <label class="full">Datum in der gewünschten Woche
          <input id="week-date" type="date" required autofocus>
        </label>
        <div class="full week-picker-actions">
          <button type="button" id="cancel-week">Abbrechen</button>
          <button type="submit" class="primary">Woche anzeigen</button>
        </div>
      </form>
    </dialog>

    <section class="panel request" id="anfrage" aria-labelledby="request-title" hidden>
      <div class="request-intro">
        <h2 id="request-title">Raum anfragen</h2>
        <p class="muted">Die zuständige Person prüft deine Anfrage und meldet sich bei dir.</p>
        <a id="privacy" hidden>Datenschutzhinweise</a>
      </div>
      <form id="request">
        <label class="full">Raum <select id="room" name="room" required></select></label>
        <div class="time-row full">
          <label>Datum von <input id="date" name="date" type="date" required></label>
          <label>Uhrzeit von <input name="start" type="time" required></label>
        </div>
        <div class="time-row full">
          <label>Datum bis <input id="end-date" name="endDate" type="date" required></label>
          <label>Uhrzeit bis <input name="end" type="time" required></label>
        </div>
        <label>Name <input name="name" autocomplete="name" maxlength="100" required></label>
        <label>E-Mail <input name="email" type="email" autocomplete="email" maxlength="254" required></label>
        <label class="full">Anlass <textarea name="purpose" rows="3" maxlength="500" required></textarea></label>
        <label class="bot-field" aria-hidden="true">Website <input name="website" tabindex="-1" autocomplete="off"></label>
        <button class="primary" id="send" type="submit">Anfrage senden</button>
        <p class="feedback full" id="feedback" role="status" hidden></p>
      </form>
    </section>
  </main>
</body>
</html>
