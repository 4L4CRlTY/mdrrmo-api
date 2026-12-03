# MDRRMO Part 6 PHP REST API

The classroom reporting API accepts practice reports from the MDRRMO Constituents Website. It validates the fields, saves reports and optional photos in PostgreSQL, and stores the location as a PostGIS point with SRID 4326. Successful creation returns a reference after the database commits.

## Project links

- The Sogod reporting form submits directly to the Render API. [MDRRMO Constituents Website](https://mdrrmo-constituents-nfaq.hatchable.site/emergency.html)
- [MDRRMO Command Center](https://mdrrmo-command-tu6s.hatchable.site/) reads incidents through its server-side Hatchable connection.
- [mdrrmo-api on Render](https://mdrrmo-api-xclq.onrender.com/) serves the API and connects to `mdrrmo-postgres`.

## Routes

| Method | Path | Access |
|---|---|---|
| GET | `/` | Sogod API welcome message |
| GET | `/health.php` | Public database and PostGIS status |
| POST | `/api/incidents/create.php` | Classroom submissions |
| GET | `/api/incidents/list.php?limit=25&offset=0` | Bearer token |
| GET | `/api/incidents/view.php?id=<incident_id or uuid>` | Bearer token |

Send `emergency_type`, `description`, `persons_affected`, `latitude`, and `longitude`. The form uses `multipart/form-data`, accepts an optional `gps_accuracy` in meters, and can attach a JPEG, PNG, WebP, or GIF in `photo` up to 5 MiB. Requests without a file can send the fields as JSON. Valid emergency types are Flood, Fire, Landslide, Road Accident, Medical Emergency, Storm/Typhoon, Earthquake, and Other.

The API returns the numeric `incident_id` after it saves the report. Supply a UUIDv4 in `request_id` and reuse it when retrying the same submission. A retry returns the original receipt. A changed payload with the same UUID returns HTTP 409. Earlier JSON clients can continue using their original field names, `practice: true`, and UUID references.

Use the token in the `Authorization: Bearer <INCIDENT_READ_TOKEN>` header for list and view. Keep the token server-side. View returns the location as GeoJSON. An authorized request to the saved `photo_path` returns the uploaded image. Photos and retry receipts are stored in the same Render database.

## Setup

1. In Render, connect the GitHub repository to a Docker Web Service.
2. In the service's Environment settings, set `DATABASE_URL` from the internal PostgreSQL URL and set `INCIDENT_READ_TOKEN`. For requests from the constituents site in a browser, set `HATCHABLE_ORIGIN` to `https://mdrrmo-constituents-nfaq.hatchable.site`.
3. Set the health check path to `/health.php`. The Docker container initializes PostGIS and the incident schema at startup.

For local use, set `DATABASE_URL` to a PostgreSQL database with PostGIS available and enable the PHP `pdo_pgsql` extension. Run `php test-db.php --initialize`, then `php -S 127.0.0.1:8080 -t public`. Set `INCIDENT_READ_TOKEN` in your shell environment to try the read endpoints.

## Inspect the database in pgAdmin 4

1. Open `mdrrmo-postgres` in Render and select **Connect → External**.
2. Register a server in pgAdmin 4 named **Render MDRRMO PostgreSQL**. Enter the hostname, port, database name, username, and password from the External tab.
3. Set **SSL mode** to **Require** in **Parameters**, then save the connection.
4. Open **Render MDRRMO PostgreSQL → Databases → mdrrmo → Schemas → public → Tables → emergency_incidents**. Open the Query Tool on `mdrrmo` and run this check.

```sql
SELECT current_database() AS database_name,
       current_user AS connected_user,
       postgis_version() AS postgis_version,
       to_regclass('public.emergency_incidents') AS incident_table;
```

To find the report for a receipt, replace `1` with the incident reference number shown on the form.

```sql
SELECT incident_id, emergency_type, description, persons_affected, latitude, longitude,
       gps_accuracy, photo_path, status, reported_at, updated_at, ST_AsEWKT(geom) AS geom
FROM public.emergency_incidents
WHERE incident_id = 1;
```

The Render Free PostgreSQL plan is for the activity and expires after 30 days. See the [Render free plan documentation](https://render.com/docs/free#free-postgres).
