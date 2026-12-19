-- The D1 companion to database/migrations/2026_12_19_065303_add_region_scope_for_contributions.php.
-- Adds the region columns and the visit history table used to scope need
-- submissions and support votes to the warga's home/visited region.
--
-- Idempotent by convention: SQLite has no `ADD COLUMN IF NOT EXISTS`, so the
-- ALTERs are written to fail harmlessly when the column already exists (the
-- deploy step keeps going). CREATE statements use IF NOT EXISTS.

ALTER TABLE profiles ADD COLUMN region varchar;
ALTER TABLE needs ADD COLUMN region varchar;

CREATE INDEX IF NOT EXISTS needs_region_index ON needs (region);

CREATE TABLE IF NOT EXISTS profile_visits (
  id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
  profile_id INTEGER NOT NULL,
  region varchar NOT NULL,
  created_at datetime,
  updated_at datetime,
  FOREIGN KEY(profile_id) REFERENCES profiles(id) ON DELETE CASCADE
);

CREATE UNIQUE INDEX IF NOT EXISTS profile_visits_profile_id_region_unique
  ON profile_visits (profile_id, region);
