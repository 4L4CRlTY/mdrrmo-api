<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../src/database.php';

requireMethod('GET');
requireReadToken();
$id = $_GET['id'] ?? '';
if (!validIncidentId($id) && (!is_string($id) || !ctype_digit($id)
        || filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false)) {
    fail(400, 'invalid_incident_id');
}
try {
    $incident = findIncident(databaseConnection(), strtolower($id));
} catch (Throwable $error) {
    error_log('MDRRMO view failed (' . $error->getCode() . ')');
    fail(503, 'database_unavailable');
}
if ($incident === false) {
    fail(404, 'incident_not_found');
}
if (($_GET['photo'] ?? '') === '1') {
    if ($incident['photo_base64'] === null || $incident['photo_mime'] === null) {
        fail(404, 'photo_not_found');
    }
    header('Content-Type: ' . $incident['photo_mime']);
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo base64_decode($incident['photo_base64']);
    exit;
}
$details = $incident;
unset($details['photo_base64']);
respond(200, ['success' => true, 'data' => $details, 'incident' => $incident]);
