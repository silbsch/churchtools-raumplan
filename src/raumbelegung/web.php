<?php
declare(strict_types=1);

require_once __DIR__ . '/app.php';

function sendJson(array $data, int $status = 200): void
{
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    http_response_code($status);
    echo $json;
}

function readRequestBody(): array
{
    $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
    if ($type !== 'application/json' || ($_SERVER['HTTP_X_ROOM_REQUEST'] ?? '') !== '1') {
        throw new RoomInputError('Bitte verwende das Anfrageformular.', 415);
    }
    $payload = file_get_contents('php://input', false, null, 0, 12001);
    if ($payload === false || strlen($payload) > 12000) {
        throw new RoomInputError('Die Anfrage ist zu lang oder konnte nicht gelesen werden.', 413);
    }
    $body = json_decode($payload, true, 16);
    if (!is_array($body) || array_is_list($body)) {
        throw new RoomInputError('Das Anfrageformular konnte nicht gelesen werden.', 400);
    }
    return $body;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

$action = $_GET['action'] ?? null;
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    if (!in_array($action, ['config', 'schedule', 'requests'], true)) {
        throw new RoomInputError('Diese Seite wurde nicht gefunden.', 404);
    }
    $expectedMethod = $action === 'requests' ? 'POST' : 'GET';
    if ($method !== $expectedMethod) {
        header('Allow: ' . $expectedMethod);
        throw new RoomInputError('Diese Aktion ist hier nicht verfügbar.', 405);
    }
    $config = loadRoomConfig();
    $zone = new DateTimeZone($config['timeZone']);
    $now = time();
    $today = localDate($now, $zone);
    $todayUtc = utcDate($today);
    $maxDate = gmdate('Y-m-d', $todayUtc + REQUEST_HORIZON_DAYS * SECONDS_PER_DAY);
    if ($action === 'config') {
        $rooms = array_map(static fn (array $room): array => [
            'key' => $room['key'],
            'name' => $room['name'],
            'requestable' => $room['requestable'] && $config['requestsEnabled'],
        ], $config['rooms']);
        sendJson([
            'rooms' => $rooms,
            'siteName' => $config['siteName'],
            'timeZone' => $config['timeZone'],
            'privacyUrl' => $config['privacyUrl'] ?: null,
            'today' => $today,
            'maxDate' => $maxDate,
        ]);
        return;
    }
    $client = new ChurchTools($config['churchToolsUrl'], $config['token']);
    if ($action === 'schedule') {
        $monday = $todayUtc - ((int) gmdate('N', $todayUtc) - 1) * SECONDS_PER_DAY;
        $week = utcDate($_GET['from'] ?? gmdate('Y-m-d', $monday));
        if ($week === null || $week < $monday || $week > utcDate($maxDate) || gmdate('N', $week) !== '1') {
            throw new RoomInputError('Bitte wähle eine gültige Kalenderwoche.', 400);
        }
        $storage = new RoomStorage(__DIR__ . '/runtime');
        sendJson(['days' => readPublicWeek($client, $storage, $config, $zone, $week)]);
        return;
    }
    if (!$config['requestsEnabled']) {
        throw new RoomInputError('Online-Anfragen sind derzeit nicht verfügbar.', 503);
    }
    $body = readRequestBody();
    $storage = new RoomStorage(__DIR__ . '/runtime');
    applyRequestLimit($storage, $_SERVER['REMOTE_ADDR'] ?? '', $config['token'], $now);
    $details = validateRequest($body, $config['rooms'], $zone, $now, $maxDate);
    sendRoomRequest($client, $storage, $details, $zone);
    sendJson(['message' => 'Deine Anfrage ist eingegangen und wartet auf Bestätigung.'], 201);
} catch (RoomInputError $error) {
    sendJson(['error' => $error->getMessage()], $error->getCode());
} catch (Throwable $error) {
    $detail = $error instanceof ChurchToolsError ? $error->getMessage() : $error::class . ' in ' . basename($error->getFile()) . ':' . $error->getLine();
    error_log('Raumbelegung: ' . $detail);
    $message = $method === 'POST'
        ? 'Anfragen sind vorübergehend nicht verfügbar. Bitte versuche es später erneut.'
        : 'Die Belegung konnte gerade nicht geladen werden.';
    sendJson(['error' => $message], 503);
}
