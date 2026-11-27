<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/app.php';

try {
    $config = loadRoomConfig();
    $client = new ChurchTools($config['churchToolsUrl'], $config['token']);
    if (in_array('--calendars', $argv, true)) {
        foreach ($client->calendars() as $calendar) {
            printf("%s\t%s\n", $calendar['id'] ?? '?', $calendar['nameTranslated'] ?? $calendar['name'] ?? '');
        }
        exit;
    }
    $resources = $client->resources();
    if (in_array('--rooms', $argv, true)) {
        foreach ($resources as $resource) {
            printf("%s\t%s\n", $resource['id'] ?? '?', $resource['name'] ?? '');
        }
        exit;
    }
    validateRooms($resources, $config['rooms'], true);
    $zone = new DateTimeZone($config['timeZone']);
    $today = utcDate(localDate(time(), $zone));
    $bookings = $client->bookings(
        array_column($config['rooms'], 'id'),
        gmdate('Y-m-d', $today),
        gmdate('Y-m-d', $today + 7 * SECONDS_PER_DAY),
        [BOOKING_CONFIRMED, BOOKING_PENDING],
    );
    if (in_array(true, array_column($config['rooms'], 'requestable'), true)) {
        $client->bookingFields();
    }
    printf("ChurchTools erreichbar. Ressourcen geprüft. Belegungen im Testzeitraum: %d\n", count($bookings));
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
