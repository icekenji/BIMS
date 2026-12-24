-- ============================================================
-- BIMS 1.1.0 → 1.2.0: one shared set of working records for all staff.
-- For databases created before 1.2.0 (apply 1.1.0.sql first if needed).
-- Back up first, then run once:
--   mysql -u root bims < database/migrations/1.2.0.sql
--
-- The old workspace_state and public_workspace_state tables held separate
-- private copies that cannot be merged automatically. They are kept, unused.
-- ============================================================
SET NAMES utf8mb4;

ALTER TABLE residents MODIFY resident_ref VARCHAR(40) NOT NULL;

CREATE TABLE shared_records (
  collection   VARCHAR(40)  CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  record_key   VARCHAR(80)  CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  sort_no      BIGINT       NOT NULL,
  record_json  LONGTEXT     NOT NULL,
  secret_hash  VARCHAR(255) NULL,
  updated_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (collection, record_key),
  KEY idx_shared_order (collection, sort_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('shared.revision', '0');
-- Reviewing registrations that include children needs its own grant.
INSERT IGNORE INTO permissions (perm_code, description) VALUES
  ('resident.view_minors', 'View and review records of minors and of people of unknown age'),
  ('resident.export_minors', 'Print or export records of minors');
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id FROM roles r JOIN permissions p
    ON (p.perm_code = 'resident.view_minors' AND r.role_code IN ('super_admin','barangay_admin','secretary'))
    OR (p.perm_code = 'resident.export_minors' AND r.role_code IN ('super_admin','barangay_admin'));

INSERT IGNORE INTO schema_migrations (version) VALUES ('1.2.0');
