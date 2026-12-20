-- The D1 companion to database/migrations/2026_12_20_003841_create_regions_table.php.
-- Creates the administrative region table (city/regency boundaries cached from
-- OSM/Nominatim) plus the two default Bandung/Cimahi rows for the seeded
-- dummy needs, and backfills legacy needs inside those city bounds.
--
-- Idempotent: CREATE TABLE IF NOT EXISTS, INSERT OR IGNORE, and the backfills
-- only touch rows that still have no region.

CREATE TABLE IF NOT EXISTS regions (
  id varchar PRIMARY KEY NOT NULL,
  label varchar NOT NULL,
  osm_type varchar,
  osm_id varchar,
  boundary text,
  created_at datetime,
  updated_at datetime
);

INSERT OR IGNORE INTO regions (id, label, osm_type, osm_id, boundary, created_at, updated_at)
VALUES
  ('kota-bandung', 'Kota Bandung', 'relation', '13290062', NULL, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
  ('kota-cimahi', 'Kota Cimahi', 'relation', '14935961', NULL, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);

UPDATE needs SET region = 'kota-bandung'
WHERE region IS NULL
  AND latitude BETWEEN -6.99 AND -6.82
  AND longitude BETWEEN 107.57 AND 107.76;

UPDATE needs SET region = 'kota-cimahi'
WHERE region IS NULL
  AND latitude BETWEEN -6.95 AND -6.80
  AND longitude BETWEEN 107.48 AND 107.57;
