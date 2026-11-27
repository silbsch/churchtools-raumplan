<?php
declare(strict_types=1);

ini_set('display_errors', '0');

// The private directory sits next to the Document Root.
$privateDir = dirname(__DIR__, 2) . '/churchtools';
$entry = $privateDir . '/web.php';

if (!is_file($entry) || !is_readable($entry)) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo '{"error":"Die Raumbelegung wird gerade eingerichtet."}';
    exit;
}

require $entry;
