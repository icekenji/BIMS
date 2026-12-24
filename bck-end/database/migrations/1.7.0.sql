-- ============================================================
-- BIMS 1.6.0 → 1.7.0: plain wording in the built-in document types.
-- For databases created before 1.7.0. Back up first, then run once:
--   mysql -u root bims < database/migrations/1.7.0.sql
-- ============================================================
SET NAMES utf8mb4;

UPDATE shared_records SET record_json = REPLACE(REPLACE(REPLACE(REPLACE(record_json, 'Authorized signatory (sample designation)', 'Authorized signatory'), 'This sample records the verified information and purpose authorized for the request.', 'This document records the verified information below and the purpose of the request.'), 'Phase 7 corrections, fictional barangay configuration', 'Starting configuration, to be confirmed by the barangay'), 'Prototype seed', 'Original setup') WHERE collection = 'documentConfigurations';
UPDATE settings SET setting_value = setting_value + 1 WHERE setting_key = 'shared.revision';

INSERT IGNORE INTO schema_migrations (version) VALUES ('1.7.0');
