-- Panel revisions (final defense, 2026-12-21). Additive: safe to run before the new code is live.
SET search_path = omg_staging;

-- Separate name fields. full_name stays and is still what every page shows.
ALTER TABLE users ADD COLUMN IF NOT EXISTS first_name varchar(60);
ALTER TABLE users ADD COLUMN IF NOT EXISTS middle_name varchar(60);
ALTER TABLE users ADD COLUMN IF NOT EXISTS last_name varchar(60);
ALTER TABLE users ADD COLUMN IF NOT EXISTS name_suffix varchar(10);

-- Manicure (hands) or pedicure (feet). NULL = can be done on either, so the customer chooses.
ALTER TABLE services ADD COLUMN IF NOT EXISTS body_area varchar(10);
ALTER TABLE services DROP CONSTRAINT IF EXISTS services_body_area_check;
ALTER TABLE services ADD CONSTRAINT services_body_area_check CHECK (body_area IN ('hands','feet'));
UPDATE services SET body_area='feet'  WHERE body_area IS NULL AND category='Nails' AND (service_name ILIKE '%pedicure%' OR service_name ILIKE 'foot %');
UPDATE services SET body_area='hands' WHERE body_area IS NULL AND category='Nails' AND (service_name ILIKE '%manicure%' OR service_name ILIKE 'hand spa%' OR service_name ILIKE 'poly gel%');
