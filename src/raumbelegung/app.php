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