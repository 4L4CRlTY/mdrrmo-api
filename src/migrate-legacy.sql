-- Also capture writes from a running instance of the previous API during a rolling deploy.
LOCK TABLE public.incidents IN SHARE ROW EXCLUSIVE MODE;

CREATE OR REPLACE FUNCTION public.mdrrmo_import_legacy(item public.incidents)
RETURNS void LANGUAGE plpgsql AS $$
DECLARE
    new_id bigint;
BEGIN
    PERFORM pg_advisory_xact_lock(hashtextextended(item.id::text, 0));
    IF EXISTS (SELECT 1 FROM public.incident_receipts WHERE request_id = item.id) THEN
        RETURN;
    END IF;

    INSERT INTO public.emergency_incidents
        (emergency_type, description, persons_affected, latitude, longitude, gps_accuracy,
         photo_path, reported_at, updated_at, geom)
    VALUES
        (CASE item.category WHEN 'medical' THEN 'Medical Emergency' ELSE initcap(item.category) END,
         item.details, item.persons_affected, ST_Y(item.position), ST_X(item.position), item.gps_accuracy_meters,
         CASE WHEN item.photo IS NOT NULL THEN '/api/incidents/view.php?id=' || item.id || '&photo=1' END,
         item.created_at, item.created_at, item.position)
    RETURNING incident_id INTO new_id;

    INSERT INTO public.incident_receipts (request_id, incident_id, payload_hash, location_name, photo_mime, photo)
    VALUES (item.id, new_id, item.payload_hash, item.location_name, item.photo_mime, item.photo);
END;
$$;

CREATE OR REPLACE FUNCTION public.mdrrmo_on_legacy_insert()
RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    PERFORM public.mdrrmo_import_legacy(NEW);
    RETURN NEW;
END;
$$;

CREATE OR REPLACE TRIGGER mdrrmo_copy_legacy_incident AFTER INSERT ON public.incidents
    FOR EACH ROW EXECUTE FUNCTION public.mdrrmo_on_legacy_insert();

DO $$
DECLARE
    item public.incidents;
BEGIN
    FOR item IN
        SELECT i.* FROM public.incidents i
        WHERE NOT EXISTS (SELECT 1 FROM public.incident_receipts r WHERE r.request_id = i.id)
        ORDER BY i.created_at, i.id
    LOOP
        PERFORM public.mdrrmo_import_legacy(item);
    END LOOP;
END;
$$;
