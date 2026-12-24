-- ============================================================
-- BIMS 1.0.0 → 1.1.0. For databases created BEFORE 1.1.0 only; a new install
-- already has these changes from the two schema files.
-- Back up first, then run once:
--   mysql -u root bims < database/migrations/1.1.0.sql
-- ============================================================
SET NAMES utf8mb4;

ALTER TABLE residents
  MODIFY civil_status ENUM('single','married','widowed','separated','annulled','other') NULL;

ALTER TABLE document_requests
  ADD COLUMN receipt_no VARCHAR(60) NULL AFTER paid_amount,
  ADD COLUMN paid_on DATE NULL AFTER receipt_no,
  ADD COLUMN payment_note VARCHAR(255) NULL AFTER paid_on,
  ADD COLUMN payment_recorded_by INT UNSIGNED NULL AFTER payment_note,
  ADD CONSTRAINT fk_dreq_payrec FOREIGN KEY (payment_recorded_by) REFERENCES staff_accounts (staff_id);

ALTER TABLE audit_log
  ADD COLUMN hash_version TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER row_hash;

-- Continue the existing chain from its newest row.
INSERT IGNORE INTO settings (setting_key, setting_value)
VALUES ('audit.chain_head', COALESCE((SELECT row_hash FROM audit_log ORDER BY audit_id DESC LIMIT 1), ''));
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('documents.controlPrefix', 'SD');

-- Free documents never needed a payment.
UPDATE document_requests dr JOIN document_types dt ON dt.doc_type_id = dr.doc_type_id
   SET dr.payment_status = 'exempt'
 WHERE dt.fee_amount = 0 AND dr.payment_status = 'unpaid';

INSERT IGNORE INTO permissions (perm_code, description)
VALUES ('document.pay', 'Record document payments');
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id FROM roles r JOIN permissions p ON p.perm_code = 'document.pay'
 WHERE r.role_code IN ('super_admin','barangay_admin','secretary','staff');

INSERT IGNORE INTO schema_migrations (version) VALUES ('1.1.0');
