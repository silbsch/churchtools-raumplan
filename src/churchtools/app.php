<?php
declare(strict_types=1);

require_once __DIR__ . '/churchtools.php';
require_once __DIR__ . '/storage.php';

const SECONDS_PER_DAY = 86400;
const REQUEST_HORIZON_DAYS = 90;

final class RoomInputError extends RuntimeException {}

function loadRoomConfig(): array
{
    $config = require __DIR__ . '/config.php';
    if (!is_array($config) || !is_bool($config['requestsEnabled'] ?? null) ||
        !is_string($config['token'] ?? null) || !is_string($config['churchToolsUrl'] ?? null) ||
        !is_string($config['timeZone'] ?? null) || !is_string($config['siteName'] ?? null) ||
        trim($config['siteName']) === '' || !is_string($config['privacyUrl'] ?? null) ||
        !is_array($config['rooms'] ?? null) || !$config['rooms']) {
        throw new RuntimeException('Ein Eintrag in config.php fehlt oder ist ungültig.');
    }
    if ($config['privacyUrl'] !== '' &&
        (!filter_var($config['privacyUrl'], FILTER_VALIDATE_URL) ||
        parse_url($config['privacyUrl'], PHP_URL_SCHEME) !== 'https')) {
        throw new RuntimeException('privacyUrl muss eine HTTPS-Adresse sein.');
    }
    $ids = [];
    $keys = [];
    foreach ($config['rooms'] as $room) {
        if (!is_array($room) || !is_int($room['id'] ?? null) || $room['id'] < 1 ||
            !is_string($room['key'] ?? null) || !preg_match('/^[a-z][a-z0-9-]{0,63}$/D', $room['key']) ||
            !is_string($room['name'] ?? null) || trim($room['name']) === '' ||
            !is_bool($room['requestable'] ?? null) || isset($ids[$room['id']]) || isset($keys[$room['key']])) {
            throw new RuntimeException('Die Räume müssen gültige, eindeutige IDs und Schlüssel haben.');
        }
        $ids[$room['id']] = true;
        $keys[$room['key']] = true;
    }
    return $config;
}

function utcDate(mixed $date): ?int
{
    if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
        return null;
    }
    $value = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
    return $value && $value->format('Y-m-d') === $date ? $value->getTimestamp() : null;
}

function localDate(int $timestamp, DateTimeZone $zone): string
{
    return (new DateTimeImmutable('@' . $timestamp))->setTimezone($zone)->format('Y-m-d');
}

function parseRoomLocalTime(mixed $date, mixed $time, DateTimeZone $zone): ?int
{
    $midnight = utcDate($date);
    if ($midnight === null || !is_string($time) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)) {
        return null;
    }
    $nominal = $midnight + (int) substr($time, 0, 2) * 3600 + (int) substr($time, 3) * 60;
    $transitions = $zone->getTransitions($nominal - SECONDS_PER_DAY, $nominal + SECONDS_PER_DAY);
    $offsets = $transitions !== false ? array_unique(array_column($transitions, 'offset')) :
        [$zone->getOffset(new DateTimeImmutable('@' . $nominal))];
    $matches = [];
    foreach ($offsets as $offset) {
        $candidate = new DateTimeImmutable('@' . ($nominal - $offset));
        if ($candidate->setTimezone($zone)->format('Y-m-d H:i') === $date . ' ' . $time) {
            $matches[] = $candidate->getTimestamp();
        }
    }
    return count($matches) === 1 ? $matches[0] : null;
}

function validateRooms(array $resources, array $rooms, bool $forRequests = false): void
{
    $resourcesById = array_column($resources, null, 'id');
    foreach ($rooms as $room) {
        $id = $room['id'];
        $resource = $resourcesById[$id] ?? null;
        if (!$resource) {
            throw new ChurchToolsError('Ressource ' . $id . ' für Integrationsbenutzer nicht sichtbar.');
        }
        if (!$forRequests || !$room['requestable']) {
            continue;
        }
        if (!empty($resource['needsAppointment']) || !empty($resource['doesRequireCalEntry'])) {
            throw new ChurchToolsError('Ressource ' . $id . ' benötigt einen Kalendertermin.');
        }
        foreach (['autoAccept', 'isAutoAccept', 'isAutoConfirmed', 'autoConfirm', 'isAutoConfirm'] as $flag) {
            if (!empty($resource[$flag])) {
                throw new ChurchToolsError('Automatische Bestätigung für Ressource ' . $id . ' deaktivieren.');
            }
        }
    }
}

function createPublicWeek(array $bookings, array $rooms, DateTimeZone $zone, int $week): array
{
    $days = [];
    for ($i = 0; $i < 7; $i++) {
        $date = gmdate('Y-m-d', $week + $i * SECONDS_PER_DAY);
        $tomorrow = gmdate('Y-m-d', $week + ($i + 1) * SECONDS_PER_DAY);
        $dayStart = (new DateTimeImmutable($date, $zone))->getTimestamp();
        $dayEnd = (new DateTimeImmutable($tomorrow, $zone))->getTimestamp();
        $slots = [];
        foreach ($rooms as $room) {
            $intervals = [];
            foreach ($bookings as $entry) {
                $start = max($entry['start'], $dayStart);
                $end = min($entry['end'], $dayEnd);
                if ($entry['id'] === $room['id'] && $start < $end) {
                    $intervals[] = [$start, $end];
                }
            }
            sort($intervals);
            $merged = [];
            foreach ($intervals as [$start, $end]) {
                $last = array_key_last($merged);
                if ($last !== null && $start <= $merged[$last][1]) {
                    $merged[$last][1] = max($merged[$last][1], $end);
                } else {
                    $merged[] = [$start, $end];
                }
            }
            $slots[$room['key']] = array_map(static fn (array $interval): array => [
                'start' => gmdate(DATE_ATOM, $interval[0]),
                'end' => gmdate(DATE_ATOM, $interval[1]),
                'untilMidnight' => $interval[1] === $dayEnd,
                'allDay' => $interval === [$dayStart, $dayEnd],
            ], $merged);
        }
        $days[] = ['date' => $date, 'slots' => $slots];
    }
    return $days;
}

function readPublicWeek(ChurchTools $client, RoomStorage $storage, array $config, DateTimeZone $zone, int $week): array
{
    // Sixteen slots are enough for the fixed 90-day horizon and bound file growth.
    $cacheName = 'week-' . (intdiv($week, 7 * SECONDS_PER_DAY) % 16);
    $key = hash('sha256', serialize([$week, $config['churchToolsUrl'], $config['timeZone'], $config['rooms'], hash('sha256', $config['token'])]));
    $cached = $storage->read($cacheName);
    if (($cached['key'] ?? null) === $key && ($cached['expires'] ?? 0) > time() && is_array($cached['days'] ?? null)) {
        return $cached['days'];
    }
    $rooms = $config['rooms'];
    validateRooms($client->resources(), $rooms);
    $bookings = $client->bookings(
        array_column($rooms, 'id'),
        gmdate('Y-m-d', $week - SECONDS_PER_DAY),
        gmdate('Y-m-d', $week + 7 * SECONDS_PER_DAY),
        [BOOKING_CONFIRMED],
    );
    $days = createPublicWeek($bookings, $rooms, $zone, $week);
    $storage->write($cacheName, ['key' => $key, 'expires' => time() + 30, 'days' => $days]);
    return $days;
}

function validateRequest(array $body, array $rooms, DateTimeZone $zone, int $now, string $lastDay): array
{
    $room = null;
    foreach ($rooms as $candidate) {
        if ($candidate['key'] === ($body['room'] ?? null) && $candidate['requestable']) {
            $room = $candidate;
            break;
        }
    }
    if ($room === null) {
        throw new RoomInputError('Dieser Raum kann online nicht angefragt werden.', 400);
    }
    if (($body['website'] ?? '') !== '') {
        throw new RoomInputError('Die Anfrage konnte nicht angenommen werden.', 400);
    }
    $start = parseRoomLocalTime($body['date'] ?? null, $body['start'] ?? null, $zone);
    $end = parseRoomLocalTime($body['endDate'] ?? null, $body['end'] ?? null, $zone);
    if ($start === null || $end === null || $start < $now || $end <= $start || $end - $start > SECONDS_PER_DAY ||
        $body['endDate'] > $lastDay) {
        throw new RoomInputError('Bitte wähle einen gültigen Zeitraum in der Zukunft von höchstens 24 Stunden.', 400);
    }

    $clean = static fn (mixed $value): string => is_string($value) ? trim($value) : '';
    $name = $clean($body['name'] ?? null);
    $email = $clean($body['email'] ?? null);
    $purpose = $clean($body['purpose'] ?? null);
    if (!preg_match('/^[^\p{C}]{1,100}$/Du', $name)) {
        throw new RoomInputError('Bitte gib deinen Namen ein.', 400);
    }
    if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new RoomInputError('Bitte gib eine gültige E-Mail-Adresse ein.', 400);
    }
    if (!preg_match('/^[\s\S]{1,500}$/Du', $purpose)) {
        throw new RoomInputError('Bitte beschreibe den Anlass in höchstens 500 Zeichen.', 400);
    }
    return ['id' => $room['id'], 'room' => $room, 'start' => $start, 'end' => $end, 'name' => $name, 'email' => $email, 'purpose' => $purpose];
}

function applyRequestLimit(RoomStorage $storage, string $remoteAddress, string $token, int $now): void
{
    // Use the address reported by the server, not arbitrary forwarding headers.
    $storage->lock('requests', static function () use ($storage, $remoteAddress, $token, $now): void {
        $state = $storage->read('requests');
        if (($state['expires'] ?? 0) <= $now) {
            $state = ['expires' => $now + 3600, 'total' => 0, 'visitors' => []];
        }
        $visitor = hash_hmac('sha256', $state['expires'] . '|' . $remoteAddress, $token);
        $attempts = $state['visitors'][$visitor] ?? 0;
        $limit = in_array($remoteAddress, ['', '127.0.0.1', '::1', '::ffff:127.0.0.1'], true) ? 30 : 6;
        if ($state['total'] >= 60 || $attempts >= $limit) {
            throw new RoomInputError('Zu viele Anfragen. Bitte versuche es später erneut.', 429);
        }
        $state['total']++;
        $state['visitors'][$visitor] = $attempts + 1;
        $storage->write('requests', $state);
    });
}

function sendRoomRequest(ChurchTools $client, RoomStorage $storage, array $details, DateTimeZone $zone): void
{
    $storage->lock('room-' . $details['id'], static function () use ($client, $details, $zone): void {
        validateRooms($client->resources(), [$details['room']], true);
        $first = utcDate(localDate($details['start'], $zone));
        $last = utcDate(localDate($details['end'], $zone));
        $bookings = $client->bookings(
            [$details['id']],
            gmdate('Y-m-d', $first - SECONDS_PER_DAY),
            gmdate('Y-m-d', $last + SECONDS_PER_DAY),
            [BOOKING_CONFIRMED, BOOKING_PENDING],
        );
        foreach ($bookings as $booking) {
            if ($booking['start'] < $details['end'] && $booking['end'] > $details['start']) {
                throw new RoomInputError('Dieser Zeitraum ist nicht verfügbar. Bitte wähle eine andere Zeit.', 409);
            }
        }
        $client->bookingFields();
        try {
            $client->createRequest($details);
        } catch (ChurchToolsError $error) {
            if ($error->getCode() === 409) {
                throw new RoomInputError('Dieser Zeitraum ist nicht verfügbar. Bitte wähle eine andere Zeit.', 409);
            }
            error_log('Raumbelegung ChurchTools-Schreibvorgang: ' . $error->getMessage());
            throw new RoomInputError(
                'Der Eingang konnte nicht bestätigt werden. Bitte frage bei der Gemeinde nach, bevor du die Anfrage erneut sendest.',
                503,
            );
        }
    }, false);
}
