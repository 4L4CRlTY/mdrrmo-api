<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../src/database.php';

const MAX_PHOTO_BYTES = 5 * 1024 * 1024;
const MAX_REQUEST_BYTES = 7_100_000;

function applyCreateCors(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $allowed = getenv('HATCHABLE_ORIGIN');
    header('Vary: Origin');
    if (is_string($allowed) && $allowed !== '' && $origin === $allowed) {
        header("Access-Control-Allow-Origin: {$allowed}");
        header('Access-Control-Allow-Methods: POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type');
        return;
    }
    if ($origin !== '') {
        fail(403, 'origin_not_allowed');
    }
}

function readJsonRequest(): object
{
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        fail(415, 'expected_json');
    }
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > MAX_REQUEST_BYTES) {
        fail(413, 'request_too_large');
    }
    $raw = file_get_contents('php://input', false, null, 0, MAX_REQUEST_BYTES + 1);
    if ($raw === false || strlen($raw) > MAX_REQUEST_BYTES) {
        fail(413, 'request_too_large');
    }
    try {
        $value = json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        fail(400, 'invalid_json');
    }
    if (!is_object($value)) {
        fail(400, 'invalid_report');
    }
    return $value;
}

function validText(mixed $value, int $min, int $max): bool
{
    if (!is_string($value) || str_contains($value, "\0")) {
        return false;
    }
    $length = preg_match_all('/./us', trim($value));
    return $length !== false && $length >= $min && $length <= $max;
}

function finiteNumber(mixed $value): bool
{
    return (is_int($value) || is_float($value)) && is_finite((float) $value);
}

function incidentPhoto(mixed $photo): array
{
    if ($photo === null) {
        return [null, null];
    }
    if (!is_string($photo)) {
        fail(400, 'invalid_photo');
    }
    $parts = explode(',', $photo, 2);
    $formats = [
        'data:image/jpeg;base64' => 'image/jpeg',
        'data:image/png;base64' => 'image/png',
        'data:image/webp;base64' => 'image/webp',
        'data:image/gif;base64' => 'image/gif',
    ];
    if (count($parts) !== 2 || !isset($formats[$parts[0]]) || strlen($parts[1]) % 4 !== 0) {
        fail(400, 'invalid_photo');
    }
    $bytes = base64_decode($parts[1], true);
    if ($bytes === false || strlen($bytes) > MAX_PHOTO_BYTES || base64_encode($bytes) !== $parts[1]) {
        fail(400, 'invalid_photo');
    }
    $image = @getimagesizefromstring($bytes);
    if (($image['mime'] ?? null) !== $formats[$parts[0]]) {
        fail(400, 'invalid_photo');
    }
    return [$formats[$parts[0]], $parts[1]];
}

function formNumber(mixed $value): ?float
{
    return is_numeric($value) ? (float) $value : null;
}

function formPhoto(): ?string
{
    $file = $_FILES['photo'] ?? null;
    if ($file === null || ($file['error'] ?? null) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])
        || $file['size'] < 1 || $file['size'] > MAX_PHOTO_BYTES) {
        fail(422, 'invalid_photo');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
        fail(422, 'invalid_photo');
    }
    return 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($file['tmp_name']));
}

function newRequestId(): string
{
    $id = random_bytes(16);
    $id[6] = chr((ord($id[6]) & 0x0f) | 0x40);
    $id[8] = chr((ord($id[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($id), 4));
}

function guideRequest(array $fields, ?string $photo): object
{
    $accuracy = formNumber($fields['gps_accuracy'] ?? null);
    if (isset($fields['gps_accuracy']) && $fields['gps_accuracy'] !== '' && $accuracy === null) {
        fail(422, 'invalid_location');
    }
    if (($fields['photo_path'] ?? '') !== '') {
        fail(422, 'invalid_photo');
    }
    return (object) [
        'id' => $fields['request_id'] ?? newRequestId(),
        'category' => array_search($fields['emergency_type'] ?? '', EMERGENCY_TYPES, true),
        'details' => $fields['description'] ?? '',
        'personsAffected' => is_bool($fields['persons_affected'] ?? null) ? null
            : filter_var($fields['persons_affected'] ?? null, FILTER_VALIDATE_INT),
        'location' => $fields['location'] ?? '',
        'latitude' => formNumber($fields['latitude'] ?? null), 'longitude' => formNumber($fields['longitude'] ?? null),
        'gpsAccuracyMeters' => $accuracy,
        'photo' => $photo,
    ];
}

function incidentFromRequest(object $input, bool $fromForm): array
{
    $id = is_string($input->id ?? null) ? strtolower(trim($input->id)) : '';
    $category = is_string($input->category ?? null) ? trim($input->category) : '';
    if (!validIncidentId($id) || !isset(EMERGENCY_TYPES[$category])
        || !validText($input->location ?? null, $fromForm ? 0 : 3, 140)
        || !validText($input->details ?? null, $fromForm ? 1 : 10, $fromForm ? 5000 : 1500)
        || (!$fromForm && ($input->practice ?? false) !== true)) {
        fail(400, 'invalid_report');
    }

    $persons = $input->personsAffected ?? null;
    if (!is_int($persons) || $persons < 0 || $persons > 2147483647) {
        fail(400, 'invalid_people');
    }
    $latitude = $input->latitude ?? null;
    $longitude = $input->longitude ?? null;
    $accuracy = $input->gpsAccuracyMeters ?? null;
    if (!finiteNumber($latitude) || abs($latitude) > 90 || !finiteNumber($longitude) || abs($longitude) > 180
        || ($accuracy !== null && (!finiteNumber($accuracy) || $accuracy < 0))) {
        fail(400, 'invalid_location');
    }
    [$mime, $base64] = incidentPhoto($input->photo ?? null);
    return [
        'id' => $id, 'category' => $category, 'location' => trim($input->location), 'details' => trim($input->details),
        'personsAffected' => $persons, 'latitude' => (float) $latitude, 'longitude' => (float) $longitude,
        'gpsAccuracyMeters' => $accuracy === null ? null : (float) $accuracy,
        'photoMime' => $mime, 'photoBase64' => $base64,
    ];
}

applyCreateCors();
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}
requireMethod('POST');

if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > MAX_REQUEST_BYTES) {
    fail(413, 'request_too_large');
}
$contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
$guideFields = in_array($contentType, ['multipart/form-data', 'application/x-www-form-urlencoded'], true);
if ($guideFields) {
    $input = guideRequest($_POST, formPhoto());
} else {
    $input = readJsonRequest();
    if (property_exists($input, 'emergency_type')) {
        $guideFields = true;
        if (isset($input->photo) && !is_string($input->photo)) {
            fail(422, 'invalid_photo');
        }
        $input = guideRequest((array) $input, $input->photo ?? null);
    }
}
$report = incidentFromRequest($input, $guideFields);
try {
    $saved = saveIncident(databaseConnection(), $report);
} catch (Throwable $error) {
    error_log('MDRRMO create failed (' . $error->getCode() . ')');
    fail(503, 'database_unavailable');
}

if ($saved['row'] === null) {
    fail(409, 'incident_id_conflict');
}
$row = $saved['row'];
respond($saved['created'] ? 201 : 200, [
    'success' => true,
    'accepted' => true,
    'message' => 'Emergency report submitted successfully.',
    'incident_id' => $row['incident_id'],
    'reported_at' => $row['created_at'],
    'id' => $row['id'],
    'reference' => 'MDR-' . strtoupper($row['id']),
    'createdAt' => $row['created_at'],
    'srid' => (int) $row['srid'],
]);
