<?php
declare(strict_types=1);

require_once __DIR__ . '/appointments.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    echo '{"error":"Diese Aktion ist hier nicht verfügbar."}';
    return;
}

try {
    $config = loadAppointmentConfig();
    $zone = new DateTimeZone($config['timeZone']);
    $first = new DateTimeImmutable('today', $zone);
    $last = $first->modify('+' . ($config['appointments']['daysAhead'] - 1) . ' days');
    $client = new ChurchTools($config['churchToolsUrl'], $config['token']);
    $storage = new RoomStorage(__DIR__ . '/runtime');
    echo json_encode([
        'siteName' => $config['siteName'],
        'timeZone' => $zone->getName(),
        'from' => $first->format('Y-m-d'),
        'to' => $last->format('Y-m-d'),
        'days' => readPublicAppointments($client, $storage, $config, $first),
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    error_log('Termine: ' . $error->getMessage());
    http_response_code(503);
    echo '{"error":"Die Termine konnten gerade nicht geladen werden."}';
}
