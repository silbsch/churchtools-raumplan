<?php
declare(strict_types=1);

return [
    'churchToolsUrl' => 'https://gemeinde.example.org',
    'token' => '',
    'requestsEnabled' => false,
    'siteName' => 'Gemeinde',
    'timeZone' => 'Europe/Berlin',
    'privacyUrl' => '',
    'rooms' => [
        ['id' => 21, 'key' => 'hall', 'name' => 'Gemeindesaal', 'requestable' => true],
        ['id' => 22, 'key' => 'group-room', 'name' => 'Gruppenraum', 'requestable' => true],
        ['id' => 23, 'key' => 'kitchen', 'name' => 'Küche', 'requestable' => false],
    ],
    'appointments' => [
        'primaryCalendarIds' => [], // Enter the IDs of two calendars intended for the website.
        'fallbackCalendarId' => null,
        'fallbackWeekday' => 7, // 1 = Monday, 7 = Sunday.
        'daysAhead' => 56,
        'resourceCalendar' => null, // Example: ['calendarId' => 78, 'resourceId' => 90].
    ],
];
