-- ============================================================
-- BIMS 1.7.0 → 1.8.0: remember the checksum of each applied migration, so an
-- applied file that was edited later is noticed.
-- Apply with: php scripts/migrate.php --apply
-- ============================================================
SET NAMES utf8mb4;

ALTER TABLE schema_migrations
  ADD COLUMN checksum CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER version;

INSERT INTO schema_migrations (version) VALUES ('1.8.0');
