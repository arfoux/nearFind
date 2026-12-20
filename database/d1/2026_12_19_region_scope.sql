-- The D1 companion to database/migrations/2026_12_19_065303_add_region_scope_for_contributions.php.
-- Creates the visit history table used to scope support votes. The two
-- `region` columns are added by the deploy workflow only when missing because
-- SQLite has no `ALTER TABLE ... ADD COLUMN IF NOT EXISTS`; this file itself
-- stays safe to re-run via CREATE ... IF NOT EXISTS.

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
