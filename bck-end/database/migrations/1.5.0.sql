-- ============================================================
-- BIMS 1.4.0 → 1.5.0: blotter (incident and mediation records).
-- For databases created before 1.5.0. Back up first, then run once:
--   mysql -u root bims < database/migrations/1.5.0.sql
-- ============================================================
SET NAMES utf8mb4;

ALTER TABLE evidence_files
  MODIFY owner_type ENUM('submission','submission_member','household','resident','life_event','document_request','blotter_case') NOT NULL;

-- <tables>
-- Rules and access: app/Models/BlotterCase.php. "sealed" columns are encrypted
-- JSON (Security\FieldVault): names, contacts, statements and notes.
CREATE TABLE blotter_cases (
  case_id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  case_no          VARCHAR(32)  NOT NULL,
  category         VARCHAR(60)  NOT NULL,
  incident_date    DATE         NOT NULL,
  incident_time    TIME         NULL,
  purok_code       VARCHAR(8)   NULL,
  sealed           LONGTEXT     NOT NULL,          -- location, narrative
  is_confidential  TINYINT(1)   NOT NULL DEFAULT 0,
  status           VARCHAR(32)  NOT NULL,
  assigned_to      INT UNSIGNED NULL,
  session_at       DATETIME     NULL,              -- next scheduled mediation
  first_session_at DATETIME     NULL,              -- starts the mediation period
  recorded_by      INT UNSIGNED NOT NULL,
  revision         INT UNSIGNED NOT NULL DEFAULT 1,
  created_at       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (case_id),
  UNIQUE KEY uq_blotter_no (case_no),
  KEY idx_blotter_status (status),
  CONSTRAINT fk_blotter_purok    FOREIGN KEY (purok_code)  REFERENCES puroks (purok_code),
  CONSTRAINT fk_blotter_assigned FOREIGN KEY (assigned_to) REFERENCES staff_accounts (staff_id),
  CONSTRAINT fk_blotter_recorder FOREIGN KEY (recorded_by) REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE blotter_parties (
  party_id    INT UNSIGNED NOT NULL AUTO_INCREMENT,
  case_id     INT UNSIGNED NOT NULL,
  party_role  ENUM('complainant','respondent','witness') NOT NULL,
  resident_id INT UNSIGNED NULL,
  is_minor    TINYINT(1)   NOT NULL DEFAULT 0,
  sealed      TEXT         NOT NULL,               -- name, contact, address
  PRIMARY KEY (party_id),
  CONSTRAINT fk_bparty_case     FOREIGN KEY (case_id)     REFERENCES blotter_cases (case_id),
  CONSTRAINT fk_bparty_resident FOREIGN KEY (resident_id) REFERENCES residents (resident_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE blotter_events (
  event_id   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  case_id    INT UNSIGNED NOT NULL,
  action     VARCHAR(20)  NOT NULL,
  to_status  VARCHAR(32)  NOT NULL,
  sealed     LONGTEXT     NOT NULL,                -- notes, reasons, earlier values
  staff_id   INT UNSIGNED NOT NULL,
  created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (event_id),
  CONSTRAINT fk_bevent_case  FOREIGN KEY (case_id)  REFERENCES blotter_cases (case_id),
  CONSTRAINT fk_bevent_staff FOREIGN KEY (staff_id) REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('blotter.sequence', '0:0');
-- </tables>

INSERT IGNORE INTO permissions (perm_code, description) VALUES
  ('blotter.record',       'Record blotter cases; see those recorded by or assigned to oneself'),
  ('blotter.view',         'See all ordinary blotter cases'),
  ('blotter.manage',       'Assign, mediate, refer and close blotter cases'),
  ('blotter.confidential', 'See confidential blotter cases');
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id FROM roles r JOIN permissions p
    ON (p.perm_code LIKE 'blotter.%' AND r.role_code IN ('super_admin','barangay_admin','secretary'))
    OR (p.perm_code = 'blotter.record' AND r.role_code = 'staff');

INSERT IGNORE INTO schema_migrations (version) VALUES ('1.5.0');
