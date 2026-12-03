<?php

declare(strict_types=1);

require_once __DIR__ . '/db_connection.php';

const EMERGENCY_TYPES = [
    'flood' => 'Flood', 'fire' => 'Fire', 'landslide' => 'Landslide', 'road_accident' => 'Road Accident',
    'medical' => 'Medical Emergency', 'storm' => 'Storm/Typhoon', 'earthquake' => 'Earthquake', 'other' => 'Other',
];

const INCIDENT_FIELDS = "e.incident_id, e.emergency_type, e.description, e.persons_affected, e.latitude,
    e.longitude, e.gps_accuracy, e.photo_path, e.status, e.reported_at, e.updated_at, ST_SRID(e.geom) AS srid,
    COALESCE(r.request_id::text, e.incident_id::text) AS id, r.location_name AS location, r.photo_mime";

const INCIDENT_SOURCE = ' FROM public.emergency_incidents e LEFT JOIN public.incident_receipts r USING (incident_id) ';

function initializeDatabase(PDO $db): void
{
    $db->beginTransaction();
    try {
        $db->query('SELECT pg_advisory_xact_lock(681922317)');
        $db->exec(file_get_contents(__DIR__ . '/schema.sql'));
        if ($db->query("SELECT to_regclass('public.incidents')")->fetchColumn()) {
            $db->exec(file_get_contents(__DIR__ . '/migrate-legacy.sql'));
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

function databaseStatus(PDO $db): array
{
    $version = $db->query("SELECT current_setting('server_version') AS postgresql, postgis_lib_version() AS postgis
        FROM public.geometry_columns WHERE f_table_schema = 'public' AND f_table_name = 'emergency_incidents'
        AND f_geometry_column = 'geom' AND type = 'POINT' AND srid = 4326
        AND to_regclass('public.incident_receipts') IS NOT NULL")->fetch();
    if (!$version) {
        throw new RuntimeException('Incident schema is missing.');
    }
    $columns = $db->query("SELECT column_name FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'emergency_incidents' ORDER BY ordinal_position")->fetchAll(PDO::FETCH_COLUMN);
    return [...$version, 'table' => 'public.emergency_incidents', 'columns' => $columns,
        'geometry_type' => 'POINT', 'srid' => 4326];
}

function saveIncident(PDO $db, array $report): array
{
    $payloadHash = hash('sha256', json_encode($report, JSON_THROW_ON_ERROR));
    $db->beginTransaction();
    try {
        $lock = $db->prepare('SELECT pg_advisory_xact_lock(hashtextextended(CAST(:id AS text), 0))');
        $lock->execute(['id' => $report['id']]);
        $existing = $db->prepare('SELECT r.request_id AS id, r.incident_id, r.payload_hash, e.reported_at AS created_at,
            ST_SRID(e.geom) AS srid FROM public.incident_receipts r JOIN public.emergency_incidents e USING (incident_id)
            WHERE r.request_id = :id');
        $existing->execute(['id' => $report['id']]);
        $row = $existing->fetch();
        if ($row !== false) {
            $db->commit();
            return ['row' => hash_equals($row['payload_hash'], $payloadHash) ? $row : null, 'created' => false];
        }

        $sql = "
            INSERT INTO public.emergency_incidents (
                emergency_type,
                latitude,
                longitude,
                gps_accuracy,
                geom,
                photo_path,
                description,
                persons_affected,
                status,
                reported_at,
                updated_at
            )
            VALUES (
                :emergency_type,
                :latitude,
                :longitude,
                :gps_accuracy,
                ST_SetSRID(
                    ST_MakePoint(:geom_longitude, :geom_latitude),
                    4326
                ),
                :photo_path,
                :description,
                :persons_affected,
                'reported',
                CURRENT_TIMESTAMP,
                CURRENT_TIMESTAMP
            )
            RETURNING incident_id, reported_at AS created_at, ST_SRID(geom) AS srid
        ";

        $stmt = $db->prepare($sql);

        $stmt->execute([
            ':emergency_type' => EMERGENCY_TYPES[$report['category']],
            ':latitude' => $report['latitude'],
            ':longitude' => $report['longitude'],
            ':gps_accuracy' => $report['gpsAccuracyMeters'],
            ':geom_longitude' => $report['longitude'],
            ':geom_latitude' => $report['latitude'],
            ':photo_path' => $report['photoMime'] === null ? null : '/api/incidents/view.php?id=' . $report['id'] . '&photo=1',
            ':description' => $report['details'],
            ':persons_affected' => $report['personsAffected']
        ]);
        $row = $stmt->fetch();
        $receipt = $db->prepare("INSERT INTO public.incident_receipts
            (request_id, incident_id, payload_hash, location_name, photo_mime, photo)
            VALUES (:id, :incident_id, :hash, :location, :mime, decode(:photo, 'base64'))");
        $receipt->execute([
            'id' => $report['id'], 'incident_id' => $row['incident_id'], 'hash' => $payloadHash,
            'location' => $report['location'], 'mime' => $report['photoMime'], 'photo' => $report['photoBase64'],
        ]);
        $db->commit();
        return ['row' => ['id' => $report['id'], ...$row], 'created' => true];
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

// Retain aliases used by existing Command Center clients and saved UUID references.
function incidentForClient(array $row): array
{
    $row['incident_id'] = (int) $row['incident_id'];
    $row['persons_affected'] = (int) $row['persons_affected'];
    foreach (['latitude', 'longitude', 'gps_accuracy'] as $field) {
        if ($row[$field] !== null) {
            $row[$field] = (float) $row[$field];
        }
    }
    $row['category'] = array_search($row['emergency_type'], EMERGENCY_TYPES, true) ?: 'other';
    $row['details'] = $row['description'];
    $row['gps_accuracy_meters'] = $row['gps_accuracy'];
    $row['created_at'] = $row['reported_at'];
    return $row;
}

function findIncident(PDO $db, string $id): array|false
{
    $filter = validIncidentId($id) ? 'r.request_id = :id' : 'e.incident_id = :id';
    $query = $db->prepare("SELECT " . INCIDENT_FIELDS . ", ST_AsGeoJSON(e.geom)::json AS geometry,
        replace(encode(r.photo, 'base64'), chr(10), '') AS photo_base64" . INCIDENT_SOURCE . ' WHERE ' . $filter);
    $query->execute(['id' => $id]);
    $row = $query->fetch();
    if ($row === false) {
        return false;
    }
    $row['geometry'] = json_decode($row['geometry'], true, flags: JSON_THROW_ON_ERROR);
    return incidentForClient($row);
}

function respond(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($body, JSON_THROW_ON_ERROR);
    exit;
}

function fail(int $status, string $code): never
{
    respond($status, ['success' => false, 'error' => $code]);
}

function requireMethod(string $method): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $method) {
        header("Allow: {$method}");
        fail(405, 'method_not_allowed');
    }
}

function requireReadToken(): void
{
    $token = getenv('INCIDENT_READ_TOKEN');
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!$token || !preg_match('/^Bearer (\S+)$/iD', $header, $match) || !hash_equals($token, $match[1])) {
        header('WWW-Authenticate: Bearer');
        fail(401, 'unauthorized');
    }
}

function validIncidentId(mixed $value): bool
{
    return is_string($value) &&
        preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $value) === 1;
}
