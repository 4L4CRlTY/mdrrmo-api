<?php

header('Content-Type: application/json');

require_once dirname(__DIR__, 3) . '/src/database.php';
requireMethod('GET');
requireReadToken();

try {

   if (!isset($_GET['id'])) {

       http_response_code(400);

       echo json_encode([
           'success' => false,
           'message' => 'Incident ID is required.'
       ]);

       exit;
   }

   $id = $_GET['id'];
   if (is_string($id) && str_starts_with(strtoupper($id), 'MDR-')) {
       $id = substr($id, 4);
   }
   if (!validIncidentId($id) && (!is_string($id) || !ctype_digit($id)
       || filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false)) {
       fail(400, 'invalid_incident_id');
   }
   $pdo = getDatabaseConnection();
   $incident = findIncident($pdo, strtolower($id));

   if (!$incident) {

       http_response_code(404);

       echo json_encode([
           'success' => false,
           'message' => 'Incident not found.'
       ]);

       exit;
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

} catch (Throwable $e) {

   http_response_code(500);

   echo json_encode([
       'success' => false,
       'message' => 'Unable to retrieve this incident.'
   ]);
}
