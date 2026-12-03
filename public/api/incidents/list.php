<?php
declare(strict_types=1);

/**
* MDRRMO Response Emergency System
* Command Center - Incident List API
*
* Endpoint:
* GET /api/incidents/list.php
*
* Optional query parameters:
* ?status=reported
* ?type=Flood
* ?limit=100
*/

header('Content-Type: application/json; charset=utf-8');
header('Vary: Origin');
if (($_SERVER['HTTP_ORIGIN'] ?? '') === 'https://mdrrmo-command-tu6s.hatchable.site') {
   header('Access-Control-Allow-Origin: https://mdrrmo-command-tu6s.hatchable.site');
}
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

/**
* Send a JSON response without conflicting with other API files.
*/
function mdrrmoIncidentListResponse(
   int $statusCode,
   array $payload
): void {
   http_response_code($statusCode);

   echo json_encode(
       $payload,
       JSON_UNESCAPED_SLASHES |
       JSON_INVALID_UTF8_SUBSTITUTE
   );

   exit;
}

/**
* Handle CORS preflight requests.
*/
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
   http_response_code(204);
   exit;
}

/**
* Only GET requests are allowed.
*/
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
   header('Allow: GET, OPTIONS');

   mdrrmoIncidentListResponse(405, [
       'success' => false,
       'message' => 'Method not allowed. Use GET to retrieve incidents.'
   ]);
}

require_once dirname(__DIR__, 3) . '/src/database.php';
requireReadToken();

try {
   $pdo = getDatabaseConnection();
   $sql = 'SELECT ' . INCIDENT_FIELDS . INCIDENT_SOURCE . ' WHERE 1 = 1';
   $params = [];
   foreach (['type', 'status'] as $key) {
       if (isset($_GET[$key]) && (!is_string($_GET[$key]) || strlen($_GET[$key]) > 100)) {
           fail(400, 'invalid_filter');
       }
   }

   /**
    * Optional status filter.
    * Example: ?status=reported
    */
   if (
       isset($_GET['status']) &&
       trim((string) $_GET['status']) !== ''
   ) {
       $sql .= ' AND LOWER(e.status) = LOWER(:status)';
       $params['status'] = trim((string) $_GET['status']);
   }

   /**
    * Optional emergency type filter.
    * Example: ?type=Flood
    */
   if (
       isset($_GET['type']) &&
       trim((string) $_GET['type']) !== ''
   ) {
       $sql .= ' AND LOWER(e.emergency_type) = LOWER(:type)';
       $params['type'] = trim((string) $_GET['type']);
   }

   /**
    * Validate the requested limit.
    * Default: 100; minimum: 1; maximum: 500.
    */
   $requestedLimit = filter_input(
       INPUT_GET,
       'limit',
       FILTER_VALIDATE_INT
   );

   if ($requestedLimit === false || $requestedLimit === null) {
       $requestedLimit = 100;
   }

   $limit = max(1, min(500, $requestedLimit));

   $offset = filter_var($_GET['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 10000]]);
   if ($offset === false) {
       fail(400, 'invalid_pagination');
   }
   $sql .= ' ORDER BY e.reported_at DESC NULLS LAST, e.incident_id DESC LIMIT ' . $limit . ' OFFSET ' . $offset;

   /**
    * Execute the query.
    */
   $stmt = $pdo->prepare($sql);
   $stmt->execute($params);

   $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

   $incidents = array_map('incidentForClient', $incidents);

   mdrrmoIncidentListResponse(200, [
       'success' => true,
       'message' => 'Emergency reports retrieved successfully.',
       'count' => count($incidents),
       'data' => $incidents,
       'incidents' => $incidents,
       'limit' => $limit,
       'offset' => $offset
   ]);

} catch (Throwable $e) {
   /**
    * Log technical details on the server only.
    */
   error_log(
       'MDRRMO incident list API error: ' .
       $e->getMessage()
   );

   mdrrmoIncidentListResponse(500, [
       'success' => false,
       'message' => 'Unable to retrieve incident reports. Check the Render server logs.'
   ]);
}
