<?php
declare(strict_types=1);

require_once __DIR__ . '/churchtools.php';
require_once __DIR__ . '/storage.php';

function normalizeAppointmentCalendar(mixed $value, string $setting): array
{
    if (is_int($value)) {
        $value = ['calendarId' => $value, 'resourceId' => null];
    }
    $calendarId = is_array($value) ? ($value['calendarId'] ?? null) : null;
    if (!is_int($calendarId) || $calendarId < 1) {
        throw new RuntimeException('In ' . $setting . ' eine positive Kalender-ID eintragen.');
    }
    if (!array_key_exists('resourceId', $value)) {
        throw new RuntimeException('In ' . $setting . ' resourceId mit einer Ressourcen-ID oder null angeben.');
    }
    $resourceId = $value['resourceId'];
    if ($resourceId !== null && (!is_int($resourceId) || $resourceId < 1)) {
        throw new RuntimeException('In ' . $setting . ' eine positive Ressourcen-ID oder null eintragen.');
    }
    return ['calendarId' => $calendarId, 'resourceId' => $resourceId];
}

function loadAppointmentConfig(): array
{
    $config = require __DIR__ . '/config.php';
    $settings = $config['appointments'] ?? $config['termine'] ?? [];
    $primary = $settings['primaryCalendarIds'] ?? [];
    $fallback = $settings['fallbackCalendarId'] ?? null;
    $weekday = $settings['fallbackWeekday'] ?? 7;
    $days = $settings['daysAhead'] ?? 56;

    if (($settings['resourceCalendar'] ?? null) !== null) {
        throw new RuntimeException('resourceCalendar in primaryCalendarIds oder fallbackCalendarId übernehmen und den alten Eintrag entfernen.');
    }
    if (!is_array($primary) || !array_is_list($primary) || $primary === []) {
        throw new RuntimeException('In appointments.primaryCalendarIds mindestens einen Kalender eintragen.');
    }
    if (!is_int($weekday) || $weekday < 1 || $weekday > 7) {
        throw new RuntimeException('In appointments.fallbackWeekday einen Wochentag von 1 bis 7 eintragen.');
    }
    if (!is_int($days) || $days < 1 || $days > 90) {
        throw new RuntimeException('In appointments.daysAhead einen Zeitraum von 1 bis 90 Tagen eintragen.');
    }

    $config['appointments'] = [
        'primaryCalendarIds' => array_map(
            static fn (mixed $calendar): array => normalizeAppointmentCalendar($calendar, 'appointments.primaryCalendarIds'),
            $primary,
        ),
        'fallbackCalendarId' => $fallback === null ? null : normalizeAppointmentCalendar($fallback, 'appointments.fallbackCalendarId'),
        'fallbackWeekday' => $weekday,
        'daysAhead' => $days,
    ];
    return $config;
}

function filterCalendarAppointments(array $appointments, array $calendars, array $bookingsByResource): array
{
    $resourcesByCalendar = [];
    foreach ($calendars as $calendar) {
        $resourcesByCalendar[$calendar['calendarId']][] = $calendar['resourceId'];
    }

    return array_values(array_filter($appointments, static function (array $appointment) use ($resourcesByCalendar, $bookingsByResource): bool {
        foreach ($resourcesByCalendar[$appointment['calendarId']] ?? [] as $resourceId) {
            if ($resourceId === null) {
                return true;
            }
            if ($appointment['appointmentId'] === null) {
                continue;
            }
            foreach ($bookingsByResource[$resourceId][$appointment['appointmentId']] ?? [] as $booking) {
                // Match the calculated occurrence times, including booking buffer time.
                if ($appointment['start'] === $booking['start'] ||
                    ($appointment['start'] < $booking['end'] && $appointment['end'] > $booking['start'])) {
                    return true;
                }
            }
        }
        return false;
    }));
}

function collectAppointments(
    callable $fetch,
    array $settings,
    DateTimeImmutable $first,
    DateTimeImmutable $afterLast,
    array $bookings = [],
): array {
    $from = $first->format('Y-m-d');
    $to = $afterLast->format('Y-m-d');
    $zone = $first->getTimezone();
    $dateOfStart = static fn (array $appointment): string =>
        (new DateTimeImmutable('@' . $appointment['start']))->setTimezone($zone)->format('Y-m-d');

    $bookingsByResource = [];
    foreach ($bookings as $booking) {
        if ($booking['appointmentId'] !== null) {
            $bookingsByResource[$booking['id']][$booking['appointmentId']][] = $booking;
        }
    }

    $primary = $settings['primaryCalendarIds'];
    $primaryIds = array_values(array_unique(array_column($primary, 'calendarId')));
    $primaryByDate = [];
    foreach (filterCalendarAppointments($fetch($primaryIds, $from, $to), $primary, $bookingsByResource) as $appointment) {
        $primaryByDate[$dateOfStart($appointment)][] = $appointment;
    }

    $fallback = $settings['fallbackCalendarId'];
    $days = [];
    for ($day = $first; $day < $afterLast; $day = $tomorrow) {
        $tomorrow = $day->modify('+1 day');
        $date = $day->format('Y-m-d');
        $appointments = $primaryByDate[$date] ?? [];

        if (!$appointments && $fallback !== null && (int) $day->format('N') === $settings['fallbackWeekday']) {
            $rows = $fetch([$fallback['calendarId']], $date, $tomorrow->format('Y-m-d'));
            foreach (filterCalendarAppointments($rows, [$fallback], $bookingsByResource) as $appointment) {
                if ($dateOfStart($appointment) === $date) {
                    $appointments[] = $appointment;
                }
            }
        }
        if (!$appointments) {
            continue;
        }

        $uniqueAppointments = [];
        foreach ($appointments as $appointment) {
            $appointmentId = $appointment['appointmentId'];
            if ($appointmentId === null) {
                $uniqueAppointments[] = $appointment;
            } else {
                $key = $appointment['calendarId'] . ':' . $appointmentId . ':' . $appointment['start'];
                $uniqueAppointments[$key] ??= $appointment;
            }
        }
        usort($uniqueAppointments, static fn (array $a, array $b): int =>
            [!$a['allDay'], $a['start'], $a['title']] <=> [!$b['allDay'], $b['start'], $b['title']]);
        $days[] = [
            'date' => $date,
            'appointments' => array_map(static fn (array $item): array => [
                'title' => $item['title'],
                'start' => gmdate(DATE_ATOM, $item['start']),
                'end' => gmdate(DATE_ATOM, $item['end']),
                'allDay' => $item['allDay'],
            ], $uniqueAppointments),
        ];
    }
    return $days;
}

function readPublicAppointments(ChurchTools $client, RoomStorage $storage, array $config, DateTimeImmutable $first): array
{
    $settings = $config['appointments'];
    $key = hash('sha256', serialize([
        $first->format(DATE_ATOM), $settings, $config['churchToolsUrl'], hash('sha256', $config['token']),
    ]));
    $cached = $storage->read('appointments');
    if (($cached['key'] ?? '') === $key && ($cached['expires'] ?? 0) > time() && is_array($cached['days'] ?? null)) {
        return $cached['days'];
    }

    $calendars = $settings['primaryCalendarIds'];
    if ($settings['fallbackCalendarId'] !== null) {
        $calendars[] = $settings['fallbackCalendarId'];
    }
    $visibleCalendars = array_map('intval', array_column($client->calendars(), 'id'));
    if (array_diff(array_column($calendars, 'calendarId'), $visibleCalendars)) {
        throw new ChurchToolsError('Mindestens ein konfigurierter Kalender ist für den Integrationsbenutzer nicht sichtbar.');
    }

    $afterLast = $first->modify('+' . $settings['daysAhead'] . ' days');
    $resourceIds = array_values(array_unique(array_filter(
        array_column($calendars, 'resourceId'),
        static fn (?int $id): bool => $id !== null,
    )));
    $bookings = [];
    if ($resourceIds !== []) {
        $visibleResources = array_map('intval', array_column($client->resources(), 'id'));
        if (array_diff($resourceIds, $visibleResources)) {
            throw new ChurchToolsError('Mindestens eine konfigurierte Ressource ist für den Integrationsbenutzer nicht sichtbar.');
        }
        $bookings = $client->bookings(
            $resourceIds,
            $first->modify('-1 day')->format('Y-m-d'),
            $afterLast->format('Y-m-d'),
            [BOOKING_PENDING, BOOKING_CONFIRMED],
            includeAppointmentId: true,
        );
    }

    $days = collectAppointments($client->appointments(...), $settings, $first, $afterLast, $bookings);
    $storage->write('appointments', ['key' => $key, 'expires' => time() + 30, 'days' => $days]);
    return $days;
}
