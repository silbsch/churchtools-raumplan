<?php
declare(strict_types=1);

const BOOKING_PENDING = 1;
const BOOKING_CONFIRMED = 2;

final class ChurchToolsError extends RuntimeException {}

final class ChurchTools
{
    private string $baseUrl;
    private float $deadline;
    private ?array $createFields = null;

    public function __construct(string $baseUrl, private readonly string $token)
    {
        $url = parse_url($baseUrl);
        if (!is_array($url) || ($url['scheme'] ?? null) !== 'https' || empty($url['host']) ||
            array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($url)) ||
            preg_match('/[\x00-\x20\x7f]/', $baseUrl)) {
            throw new ChurchToolsError('In config.php wird eine HTTPS-Basisadresse erwartet.');
        }
        $this->baseUrl = rtrim($baseUrl, '/') . '/';
        $this->deadline = microtime(true) + 20;
    }

    private function request(string $path, ?array $body = null, string $query = ''): array
    {
        if ($this->token === '' || preg_match('/[\x00-\x1f\x7f]/', $this->token)) {
            throw new ChurchToolsError('ChurchTools-Token fehlt oder ist ungültig.');
        }
        if (!function_exists('curl_init')) {
            throw new ChurchToolsError('Die PHP-Erweiterung cURL fehlt.');
        }
        $remaining = (int) (($this->deadline - microtime(true)) * 1000);
        if ($remaining < 50) {
            throw new ChurchToolsError('Zeitlimit für ChurchTools-Aufrufe erreicht.');
        }
        $handle = curl_init($this->baseUrl . $path . $query);
        if ($handle === false) {
            throw new ChurchToolsError('cURL konnte nicht initialisiert werden.');
        }
        $headers = ['Accept: application/json', 'Authorization: Login ' . $this->token];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($handle, CURLOPT_POST, true);
            curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        }
        $response = '';
        curl_setopt_array($handle, [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT_MS => min(2000, $remaining),
            CURLOPT_TIMEOUT_MS => min(6000, $remaining),
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response): int {
                if (strlen($response) + strlen($chunk) > 16 * 1024 * 1024) {
                    return 0;
                }
                $response .= $chunk;
                return strlen($chunk);
            },
        ]);
        $success = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        unset($handle);
        if ($success === false) {
            throw new ChurchToolsError('ChurchTools nicht erreichbar oder Antwort zu groß.');
        }
        if ($status < 200 || $status >= 300) {
            throw new ChurchToolsError('ChurchTools HTTP ' . $status, $status);
        }
        try {
            $decoded = json_decode($response, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ChurchToolsError('ChurchTools hat ungültiges JSON geliefert.');
        }
        if (!is_array($decoded)) {
            throw new ChurchToolsError('ChurchTools hat ein unerwartetes Antwortformat geliefert.');
        }
        return $decoded;
    }

    public function resources(): array
    {
        $result = $this->request('api/resource/masterdata');
        $resources = $result['data']['resources'] ?? null;
        if (!is_array($resources)) {
            throw new ChurchToolsError('Unerwartete Daten in GET /resource/masterdata.');
        }
        return $resources;
    }

    public function bookings(array $resourceIds, string $from, string $to, array $statuses): array
    {
        $bookings = [];
        $filters = '';
        foreach ($resourceIds as $id) {
            $filters .= '&resource_ids%5B%5D=' . $id;
        }
        foreach ($statuses as $id) {
            $filters .= '&status_ids%5B%5D=' . $id;
        }
        for ($page = 1; $page <= 20; $page++) {
            $query = '?' . http_build_query(['from' => $from, 'to' => $to, 'page' => $page, 'limit' => 100]);
            $result = $this->request('api/bookings', query: $query . $filters);
            $rows = $result['data'] ?? null;
            if (!is_array($rows) || !array_is_list($rows)) {
                throw new ChurchToolsError('Unerwartete Daten in GET /bookings.');
            }
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    throw new ChurchToolsError('Unerwarteter Eintrag in GET /bookings.');
                }
                $id = self::positiveId($row['resourceId'] ?? null) ?? self::referenceId($row['resource'] ?? null);
                $status = self::statusId($row);
                if ($status !== null && in_array($status, [BOOKING_PENDING, BOOKING_CONFIRMED, 3, 99], true) &&
                    !in_array($status, $statuses, true)) {
                    continue;
                }
                if ($id !== null && !in_array($id, $resourceIds, true)) {
                    continue;
                }
                if ($id === null || !in_array($status, $statuses, true)) {
                    $problem = $id === null ? 'Ressourcen-ID nicht erkannt' : 'Anfragestatus nicht erkannt';
                    throw new ChurchToolsError('GET /bookings: ' . $problem . '. Antwortfelder: ' . self::fieldTypes($row));
                }
                // Bei einer Serie haben die konkreten Belegungszeiten Vorrang.
                $start = self::bookingTime($row['calculatedStartDate'] ?? $row['startDate'] ?? null);
                $end = self::bookingTime($row['calculatedEndDate'] ?? $row['endDate'] ?? null);
                if ($end < $start) {
                    throw new ChurchToolsError('Ungültiger Zeitraum in GET /bookings.');
                }
                $bookings[] = ['id' => $id, 'start' => $start, 'end' => $end];
            }
            $pagination = $result['meta']['pagination'] ?? [];
            $last = $pagination['totalPages'] ?? $pagination['lastPage'] ?? null;
            if ($last === null || $last === true) {
                return $bookings;
            }
            if ($last === false) {
                continue;
            }
            $last = filter_var($last, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($last === false) {
                throw new ChurchToolsError('Ungültige Seitennummern in GET /bookings.');
            }
            if ($page >= $last) {
                return $bookings;
            }
        }
        throw new ChurchToolsError('Zu viele Ergebnisse in GET /bookings.');
    }

    private static function bookingTime(mixed $date): int
    {
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $date)) {
            throw new ChurchToolsError('Ungültiges Datum in GET /bookings.');
        }
        $timestamp = strtotime($date);
        if ($timestamp === false) {
            throw new ChurchToolsError('Ungültiges Datum in GET /bookings.');
        }
        return $timestamp;
    }

    private static function positiveId(mixed $value): ?int
    {
        if (!is_int($value) && (!is_string($value) || !preg_match('/^[0-9]+$/D', $value))) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? null : $id;
    }

    private static function referenceId(mixed $reference): ?int
    {
        if (!is_array($reference)) {
            return self::positiveId($reference);
        }
        return self::positiveId($reference['id'] ?? null)
            ?? self::positiveId($reference['identifier'] ?? null)
            ?? self::positiveId($reference['domainIdentifier'] ?? null);
    }

    private static function statusId(array $row): ?int
    {
        return self::positiveId($row['statusId'] ?? null)
            ?? self::positiveId($row['bookingStatusId'] ?? null)
            ?? self::referenceId($row['status'] ?? null)
            ?? self::referenceId($row['bookingStatus'] ?? null);
    }

    private static function fieldTypes(array $row, bool $includeReferences = true): string
    {
        $fields = [];
        foreach (array_slice($row, 0, 35, true) as $key => $value) {
            if (!is_string($key) || !preg_match('/^[A-Za-z_][A-Za-z_0-9]{0,47}$/D', $key)) {
                continue;
            }
            $type = get_debug_type($value);
            if ($includeReferences && is_array($value) && in_array($key, ['resource', 'status', 'bookingStatus'], true)) {
                $type .= '(' . self::fieldTypes($value, false) . ')';
            }
            $fields[] = $key . ':' . $type;
        }
        return implode(', ', $fields);
    }

    public function bookingFields(): array
    {
        if ($this->createFields !== null) {
            return $this->createFields;
        }
        $spec = $this->request('system/runtime/swagger/openapi.json');
        $resolve = static function (?array $schema) use ($spec): array {
            if (!isset($schema['$ref'])) {
                return $schema ?? [];
            }
            $ref = $schema['$ref'];
            if (!str_starts_with($ref, '#/')) {
                return [];
            }
            $node = $spec;
            foreach (explode('/', substr($ref, 2)) as $part) {
                $node = $node[str_replace(['~1', '~0'], ['/', '~'], $part)] ?? null;
            }
            return is_array($node) ? $node : [];
        };

        $operations = $spec['paths']['/bookings'] ?? $spec['paths']['/api/bookings'] ?? [];
        $body = $resolve($operations['post']['requestBody'] ?? null);
        $schema = $resolve($body['content']['application/json']['schema'] ?? null);
        $parts = [$schema, ...array_map($resolve, $schema['allOf'] ?? [])];
        $properties = array_replace(...array_map(static fn(array $part): array => $part['properties'] ?? [], $parts));
        $required = array_merge(...array_map(static fn(array $part): array => $part['required'] ?? [], $parts));

        $title = isset($properties['caption']) ? 'caption' : 'title';
        $status = isset($properties['statusId']) ? 'statusId' : 'bookingStatusId';
        $fields = [$title, $status, 'resourceId', 'startDate', 'endDate', 'description'];
        if (array_diff($fields, array_keys($properties))) {
            throw new ChurchToolsError('POST /bookings fehlt oder verwendet ein anderes Format.');
        }
        $statusSchema = $resolve($properties[$status]);
        if (!$statusSchema ||
            (isset($statusSchema['enum']) && !in_array(BOOKING_PENDING, array_map('intval', $statusSchema['enum']), true))) {
            throw new ChurchToolsError('POST /bookings unterstützt den offenen Anfragestatus nicht.');
        }

        $defaults = array_intersect_key(['allDay' => false, 'repeatId' => 0, 'isInternal' => true], $properties);
        foreach (array_diff($required, $fields, array_keys($defaults)) as $field) {
            $fieldSchema = $resolve($properties[$field] ?? null);
            if (array_key_exists('default', $fieldSchema)) {
                $defaults[$field] = $fieldSchema['default'];
            } elseif (($fieldSchema['nullable'] ?? false) === true) {
                $defaults[$field] = null;
            } else {
                throw new ChurchToolsError('POST /bookings erwartet zusätzlich das Feld ' . $field . '.');
            }
        }

        return $this->createFields = [
            'title' => $title,
            'status' => $status,
            'stringStatus' => ($statusSchema['type'] ?? null) === 'string',
            'defaults' => $defaults,
        ];
    }

    public function createRequest(array $details): void
    {
        $fields = $this->bookingFields();
        $result = $this->request('api/bookings', [
            ...$fields['defaults'],
            $fields['title'] => 'Raumanfrage über die Website',
            $fields['status'] => $fields['stringStatus'] ? (string) BOOKING_PENDING : BOOKING_PENDING,
            'resourceId' => $details['id'],
            'startDate' => gmdate('Y-m-d\TH:i:s\Z', $details['start']),
            'endDate' => gmdate('Y-m-d\TH:i:s\Z', $details['end']),
            'description' => "Name: {$details['name']}\nE-Mail: {$details['email']}\nAnlass: {$details['purpose']}",
        ]);
        if (!is_array($result['data'] ?? null) || self::statusId($result['data']) !== BOOKING_PENDING) {
            throw new ChurchToolsError('Anfragestatus nach POST /bookings konnte nicht bestätigt werden.');
        }
    }
}
