-- ============================================================
-- BIMS 1.5.0 → 1.6.0: real files with resident registrations.
-- For databases created before 1.6.0. Back up first, then run once:
--   mysql -u root bims < database/migrations/1.6.0.sql
-- ============================================================
SET NAMES utf8mb4;

ALTER TABLE evidence_files
  ADD COLUMN owner_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER owner_id,
  ADD KEY idx_ev_owner_key (owner_key);

INSERT IGNORE INTO schema_migrations (version) VALUES ('1.6.0');
