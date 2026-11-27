<?php
declare(strict_types=1);

ini_set('display_errors', '0');

$privateDir = dirname(__DIR__, 2) . '/churchtools';
$entry = $privateDir . '/appointments-web.php';

if (!is_file($entry) || !is_readable($entry)) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo '{"error":"Die Terminliste wird gerade eingerichtet."}';
    exit;
}

require $entry;
