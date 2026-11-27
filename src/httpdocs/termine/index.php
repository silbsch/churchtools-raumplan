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
  <title>Termine</title>
  <link rel="stylesheet" href="./app.css">
  <script src="./view.js" defer></script>
</head>
<body>
  <main class="page">
    <header>
      <p id="site-name" class="site-name" hidden></p>
      <h1>Termine</h1>
      <p id="period" class="period" hidden></p>
    </header>
    <p id="status" class="status" role="status">Termine werden geladen …</p>
    <button type="button" id="retry" hidden>Erneut laden</button>
    <div id="appointments"></div>
  </main>
</body>
</html>
