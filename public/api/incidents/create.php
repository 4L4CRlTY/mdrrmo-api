<?php
declare(strict_types=1);

/**
* MDRRMO Emergency Reporting API
* POST /api/incidents/create.php
*
* Inserts an emergency report into public.emergency_incidents.
* Creates the required PostGIS geom value from longitude/latitude.
*/

require_once dirname(__DIR__, 3) . '/src/database.php';

const MAX_PHOTO_BYTES = 5 * 1024 * 1024;
const MAX_REQUEST_BYTES = 7_100_000;

function applyCreateCors(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $allowed = getenv('HATCHABLE_ORIGIN') ?: 'https://mdrrmo-constituents-nfaq.hatchable.site';
    header('Vary: Origin');
    if (is_string($allowed) && $allowed !== '' && $origin === $allowed) {
        header("Access-Control-Allow-Origin: {$allowed}");
        header('Access-Control-Allow-Methods: POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Authorization');
        header('Access-Control-Max-Age: 86400');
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

function formPhoto(): ?string
{
    $file = $_FILES['photo'] ?? null;
    if ($file === null || ($file['error'] ?? null) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])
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

function fieldsFromPreviousForm(object $data): array
{
    $category = $data->category ?? null;
    if (!is_string($category) || !isset(EMERGENCY_TYPES[$category]) || ($data->practice ?? false) !== true
        || !validText($data->location ?? null, 3, 140) || !validText($data->details ?? null, 10, 1500)
        || !validIncidentId($data->id ?? null) || !is_int($data->personsAffected ?? null)
        || !finiteNumber($data->latitude ?? null) || !finiteNumber($data->longitude ?? null)
        || (isset($data->gpsAccuracyMeters) && !finiteNumber($data->gpsAccuracyMeters))) {
        fail(400, 'invalid_report');
    }
    return [
        'emergency_type' => EMERGENCY_TYPES[$category], 'description' => $data->details,
        'persons_affected' => $data->personsAffected, 'latitude' => $data->latitude, 'longitude' => $data->longitude,
        'gps_accuracy' => $data->gpsAccuracyMeters ?? null, 'request_id' => $data->id, 'location' => $data->location,
    ];
}

applyCreateCors();
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');
    respond(405, ['success' => false, 'message' => 'Use POST to submit an emergency report.']);
}
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > MAX_REQUEST_BYTES) {
    fail(413, 'request_too_large');
}
try {
   $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
   if ($contentType === 'application/json') {
       $data = readJsonRequest();
       $fields = property_exists($data, 'emergency_type') ? (array) $data : fieldsFromPreviousForm($data);
       $photo = $data->photo ?? null;
   } elseif (in_array($contentType, ['multipart/form-data', 'application/x-www-form-urlencoded'], true)) {
       $fields = $_POST;
       $photo = formPhoto();
   } else {
       respond(415, ['success' => false, 'message' => 'Send the report as form data or JSON.']);
   }
   $emergencyType = is_string($fields['emergency_type'] ?? null) ? trim($fields['emergency_type']) : '';
   $description = is_string($fields['description'] ?? null) ? trim($fields['description']) : '';
   $personsRaw = $fields['persons_affected'] ?? null;
   $latitudeRaw = $fields['latitude'] ?? null;
   $longitudeRaw = $fields['longitude'] ?? null;
   $accuracyRaw = $fields['gps_accuracy'] ?? null;

   $allowedTypes = array_values(EMERGENCY_TYPES);

   if (!in_array($emergencyType, $allowedTypes, true)) {
       respond(422, [
           'success' => false,
           'message' => 'Please select a valid emergency type.'
       ]);
   }

   if ($description === '') {
       respond(422, [
           'success' => false,
           'message' => 'Please describe the emergency.'
       ]);
   }

   if (!validText($description, 1, 5000)) {
       respond(422, [
           'success' => false,
           'message' => 'The description must not exceed 5000 characters.'
       ]);
   }

   if (
       $personsRaw === null || is_bool($personsRaw) ||
       filter_var($personsRaw, FILTER_VALIDATE_INT) === false ||
       (int)$personsRaw < 0 || (int)$personsRaw > 2147483647
   ) {
       respond(422, [
           'success' => false,
           'message' => 'Enter a valid number of persons affected.'
       ]);
   }

   if (
       !is_numeric($latitudeRaw) ||
       !is_numeric($longitudeRaw)
   ) {
       respond(422, [
           'success' => false,
           'message' => 'Valid GPS latitude and longitude are required.'
       ]);
   }

   $latitude = (float)$latitudeRaw;
   $longitude = (float)$longitudeRaw;
   $personsAffected = (int)$personsRaw;

   if (
       !is_finite($latitude) || !is_finite($longitude) ||
       $latitude < -90 || $latitude > 90 ||
       $longitude < -180 || $longitude > 180
   ) {
       respond(422, [
           'success' => false,
           'message' => 'GPS coordinates are outside the valid range.'
       ]);
   }

   $accuracy = null;

   if ($accuracyRaw !== null && $accuracyRaw !== '') {
       if (!is_numeric($accuracyRaw) || !is_finite((float)$accuracyRaw) || (float)$accuracyRaw < 0) {
           respond(422, [
               'success' => false,
               'message' => 'GPS accuracy must be a non-negative number.'
           ]);
       }

       $accuracy = (float)$accuracyRaw;
   }

   $requestId = $fields['request_id'] ?? newRequestId();
   $location = $fields['location'] ?? '';
   if (!validIncidentId($requestId) || !validText($location, 0, 140)) {
       fail(422, 'invalid_report');
   }
   if (($fields['photo_path'] ?? '') !== '') {
       respond(422, ['success' => false, 'message' => 'Attach the photo using the photo field.']);
   }
   [$photoMime, $photoBase64] = incidentPhoto($photo);
   $report = [
       'id' => strtolower($requestId), 'category' => array_search($emergencyType, EMERGENCY_TYPES, true),
       'location' => trim($location), 'details' => $description, 'personsAffected' => $personsAffected,
       'latitude' => $latitude, 'longitude' => $longitude, 'gpsAccuracyMeters' => $accuracy,
       'photoMime' => $photoMime, 'photoBase64' => $photoBase64,
   ];
   $saved = saveIncident(getDatabaseConnection(), $report);
   if ($saved['row'] === null) {
       fail(409, 'incident_id_conflict');
   }
   $incident = $saved['row'];
   respond($saved['created'] ? 201 : 200, [
       'success' => true, 'message' => 'Emergency report submitted successfully.',
       'incident_id' => (int) $incident['incident_id'], 'reported_at' => $incident['created_at'],
       'accepted' => true, 'id' => $incident['id'], 'reference' => 'MDR-' . strtoupper($incident['id']),
       'createdAt' => $incident['created_at'], 'srid' => (int) $incident['srid'],
   ]);
} catch (Throwable $e) {
   error_log('MDRRMO create incident API error: ' . $e->getCode());
   respond(503, ['success' => false, 'error' => 'database_unavailable', 'message' => 'Unable to save the emergency report.']);
}
