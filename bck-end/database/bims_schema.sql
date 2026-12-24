-- ============================================================
-- BIMS Backend Database Schema v1.0
-- Barangay Information Management System
-- Barangay Southern Davao, Panabo City
--
-- Portability target: MySQL 5.7+/8.x AND MariaDB 10.3+ (XAMPP ships MariaDB).
--   - utf8mb4_unicode_ci collation (valid on both engines)
--   - InnoDB, LONGTEXT instead of native JSON (validated at app layer)
--   - No engine-specific features; dump via mysqldump imports into
--     MySQL-compatible cloud hosts (RDS, Cloud SQL, Azure MySQL, cPanel).
--
-- Import (XAMPP):      mysql -u root bims < bims_schema.sql
-- Import (phpMyAdmin): create empty DB `bims`, Import tab, select this file.
-- ============================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ------------------------------------------------------------
-- 0. Migration tracking
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS schema_migrations (
  version     VARCHAR(32)  NOT NULL,
  checksum    CHAR(64)     CHARACTER SET ascii COLLATE ascii_bin NULL, -- of the migration file; filled by scripts/migrate.php
  applied_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO schema_migrations (version) VALUES ('1.0.0'), ('1.1.0'), ('1.2.0'), ('1.3.0'), ('1.4.0'), ('1.5.0'), ('1.6.0'), ('1.7.0'), ('1.8.0'), ('1.9.0'), ('1.10.0');

-- ------------------------------------------------------------
-- 1. Deployment settings (key/value; secrets NEVER stored here)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS settings (
  setting_key   VARCHAR(100) NOT NULL,
  setting_value TEXT         NOT NULL,
  updated_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (setting_key, setting_value) VALUES
  ('barangay.name',        'Southern Davao'),
  ('barangay.code',        'SD'),
  ('barangay.city',        'Panabo City'),
  ('barangay.province',    'Davao del Norte'),
  ('barangay.region',      'Region XI'),
  ('barangay.zip',         '8105'),
  ('demo.dataLabel',       'SAMPLE DATA — NOT OFFICIAL BARANGAY RECORDS'),
  ('demo.phase',           'xampp-demo'),
  ('documents.controlPrefix', 'SD')
ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value);

-- Newest audit row_hash; written and locked by AuditLog. Never edit by hand.
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('audit.chain_head', '');
-- Goes up with every save of shared_records.
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('shared.revision', '0');

-- ------------------------------------------------------------
-- 2. Puroks — exact IDs from frontend config.js (frozen master list)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS puroks (
  purok_code  VARCHAR(8)  NOT NULL,
  purok_label VARCHAR(40) NOT NULL,
  is_active   TINYINT(1)  NOT NULL DEFAULT 1,
  PRIMARY KEY (purok_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO puroks (purok_code, purok_label) VALUES
  ('PRK1','Purok 1'),   ('PRK2','Purok 2'),   ('PRK3','Purok 3'),
  ('PRK3A','Purok 3A'), ('PRK4','Purok 4'),   ('PRK4A','Purok 4A'),
  ('PRK5','Purok 5'),   ('PRK5A','Purok 5A'), ('PRK5B','Purok 5B'),
  ('PRK5C','Purok 5C'), ('PRK5D','Purok 5D'), ('PRK6','Purok 6'),
  ('PRK7','Purok 7'),   ('PRK7A','Purok 7A'), ('PRK7B','Purok 7B'),
  ('PRK8','Purok 8'),   ('PRK8A','Purok 8A'), ('PRK9','Purok 9'),
  ('PRK10','Purok 10');

-- ------------------------------------------------------------
-- 3. RBAC: roles, permissions, grants, staff accounts
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS roles (
  role_id     SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  role_code   VARCHAR(40)  NOT NULL,
  role_name   VARCHAR(80)  NOT NULL,
  description VARCHAR(255) NULL,
  PRIMARY KEY (role_id),
  UNIQUE KEY uq_roles_code (role_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS permissions (
  permission_id  SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  perm_code      VARCHAR(80)  NOT NULL,
  description    VARCHAR(255) NULL,
  PRIMARY KEY (permission_id),
  UNIQUE KEY uq_permissions_code (perm_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS role_permissions (
  role_id       SMALLINT UNSIGNED NOT NULL,
  permission_id SMALLINT UNSIGNED NOT NULL,
  PRIMARY KEY (role_id, permission_id),
  CONSTRAINT fk_rp_role FOREIGN KEY (role_id) REFERENCES roles (role_id),
  CONSTRAINT fk_rp_perm FOREIGN KEY (permission_id) REFERENCES permissions (permission_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staff_accounts (
  staff_id         INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  username         VARCHAR(64)      NOT NULL,
  email            VARCHAR(190)     NULL,
  -- password verifier ONLY (Argon2id/bcrypt via password_hash). Never plaintext.
  password_hash    VARCHAR(255)     NOT NULL,
  full_name        VARCHAR(160)     NOT NULL,
  account_status   ENUM('active','inactive','locked','retired') NOT NULL DEFAULT 'inactive',
  must_rotate      TINYINT(1)       NOT NULL DEFAULT 1,
  password_set_at  TIMESTAMP        NULL,
  created_at       TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (staff_id),
  UNIQUE KEY uq_staff_username (username),
  UNIQUE KEY uq_staff_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staff_roles (
  staff_id  INT UNSIGNED       NOT NULL,
  role_id   SMALLINT UNSIGNED  NOT NULL,
  granted_by INT UNSIGNED      NULL,
  granted_at TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (staff_id, role_id),
  CONSTRAINT fk_sr_staff FOREIGN KEY (staff_id) REFERENCES staff_accounts (staff_id) ON DELETE CASCADE,
  CONSTRAINT fk_sr_role  FOREIGN KEY (role_id)  REFERENCES roles (role_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Server-side session registry (revocation + expiry independent of PHP sessions)
CREATE TABLE IF NOT EXISTS staff_sessions (
  session_id     CHAR(64)     NOT NULL,           -- sha256 of the session token
  staff_id       INT UNSIGNED NOT NULL,
  issued_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revoked_at     TIMESTAMP    NULL,
  two_step_at    TIMESTAMP    NULL,               -- when the code was given; empty = not yet
  ip_hash        CHAR(64)     NULL,               -- hashed, not raw IP
  user_agent     VARCHAR(255) NULL,
  PRIMARY KEY (session_id),
  KEY idx_ss_staff (staff_id, expires_at),
  CONSTRAINT fk_ss_staff FOREIGN KEY (staff_id) REFERENCES staff_accounts (staff_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Two-step sign-in (Security\TwoStep): the authenticator app of each account.
CREATE TABLE IF NOT EXISTS staff_two_step (
  staff_id      INT UNSIGNED    NOT NULL,
  secret_sealed VARCHAR(255)    NOT NULL,                -- encrypted key shared with the app
  confirmed_at  TIMESTAMP       NULL,                    -- empty = no app connected yet
  last_step     BIGINT UNSIGNED NOT NULL DEFAULT 0,      -- newest code used, so none works twice
  created_at    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (staff_id),
  CONSTRAINT fk_twostep_staff FOREIGN KEY (staff_id) REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staff_backup_codes (
  code_id    INT UNSIGNED NOT NULL AUTO_INCREMENT,
  staff_id   INT UNSIGNED NOT NULL,
  code_hash  CHAR(64)     CHARACTER SET ascii COLLATE ascii_bin NOT NULL, -- keyed hash; the code is shown once
  used_at    TIMESTAMP    NULL,
  created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (code_id),
  KEY idx_backupcode_staff (staff_id, used_at),
  CONSTRAINT fk_backupcode_staff FOREIGN KEY (staff_id) REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Browsers that gave a right code; asked again after TWO_STEP_HOURS.
CREATE TABLE IF NOT EXISTS staff_trusted_browsers (
  token_hash  CHAR(64)     CHARACTER SET ascii COLLATE ascii_bin NOT NULL, -- of the cookie
  staff_id    INT UNSIGNED NOT NULL,
  user_agent  VARCHAR(255) NULL,
  verified_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revoked_at  TIMESTAMP    NULL,
  PRIMARY KEY (token_hash),
  KEY idx_trusted_staff (staff_id),
  CONSTRAINT fk_trusted_staff FOREIGN KEY (staff_id) REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Login throttle (rate limiting) — see Security\RateLimiter
CREATE TABLE IF NOT EXISTS login_attempts (
  attempt_id   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  identifier   VARCHAR(190) NOT NULL,            -- username or public ref attempted
  ip_hash      CHAR(64)     NOT NULL,
  attempted_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  success      TINYINT(1)   NOT NULL DEFAULT 0,
  PRIMARY KEY (attempt_id),
  KEY idx_la_lookup (identifier, attempted_at),
  KEY idx_la_ip (ip_hash, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 4. Residents (canonical record; sensitive fields isolated)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS residents (
  resident_id      INT UNSIGNED NOT NULL AUTO_INCREMENT,
  resident_ref     VARCHAR(40)  NOT NULL,          -- public permanent ID e.g. RES-000001
  last_name        VARCHAR(80)  NOT NULL,
  first_name       VARCHAR(80)  NOT NULL,
  middle_name      VARCHAR(80)  NULL,
  name_suffix      VARCHAR(16)  NULL,
  alias_name       VARCHAR(160) NULL,              -- preserved aliases
  birth_date       DATE         NULL,              -- NULL = unknown age (doc 07)
  birth_place      VARCHAR(160) NULL,
  sex              ENUM('male','female','other') NULL,
  civil_status     ENUM('single','married','widowed','separated','annulled','other') NULL,
  citizenship      VARCHAR(60)  NOT NULL DEFAULT 'Filipino',
  house_no         VARCHAR(40)  NULL,
  street           VARCHAR(120) NULL,
  sitio            VARCHAR(120) NULL,
  purok_code       VARCHAR(8)   NULL,
  mobile_number    VARCHAR(24)  NULL,              -- normalized +63...
  email            VARCHAR(190) NULL,
  verification_status ENUM('unverified','pending','verified') NOT NULL DEFAULT 'unverified',
  record_status    ENUM('active','transferred','deceased') NOT NULL DEFAULT 'active',
  revision         INT UNSIGNED NOT NULL DEFAULT 1, -- optimistic locking / doc 03
  created_by       INT UNSIGNED NULL,
  created_at       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  is_deleted       TINYINT(1)   NOT NULL DEFAULT 0,
  PRIMARY KEY (resident_id),
  UNIQUE KEY uq_residents_ref (resident_ref),
  KEY idx_res_name (last_name, first_name),
  KEY idx_res_purok (purok_code),
  CONSTRAINT fk_res_purok FOREIGN KEY (purok_code) REFERENCES puroks (purok_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Restricted demographic/health/program fields (doc 07: explicit access control).
-- Lives in a separate table so ordinary queries can never leak them.
CREATE TABLE IF NOT EXISTS residents_sensitive (
  resident_id    INT UNSIGNED NOT NULL,
  field_group    ENUM('health','family_planning','program','disability') NOT NULL,
  field_key      VARCHAR(60)  NOT NULL,
  field_value    VARCHAR(255) NOT NULL,
  recorded_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  recorded_by    INT UNSIGNED NULL,
  PRIMARY KEY (resident_id, field_group, field_key),
  CONSTRAINT fk_rs_resident FOREIGN KEY (resident_id) REFERENCES residents (resident_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Households, families, dwellings, occupancy: in bims_schema_part2.sql

-- ------------------------------------------------------------
-- 6. Businesses
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS businesses (
  business_id   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  business_ref  CHAR(14)     NOT NULL,
  business_name VARCHAR(200) NOT NULL,
  owner_resident_id INT UNSIGNED NULL,           -- verified owner; NULL = reported only
  owner_reported_name VARCHAR(160) NULL,
  status        ENUM('reported','verified','closed') NOT NULL DEFAULT 'reported',
  address_desc  VARCHAR(200) NULL,
  purok_code    VARCHAR(8)   NULL,
  business_type VARCHAR(80)  NULL,
  registered_at DATE         NULL,
  closed_at     DATE         NULL,
  revision      INT UNSIGNED NOT NULL DEFAULT 1,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  is_deleted    TINYINT(1)   NOT NULL DEFAULT 0,
  PRIMARY KEY (business_id),
  UNIQUE KEY uq_businesses_ref (business_ref),
  CONSTRAINT fk_biz_owner FOREIGN KEY (owner_resident_id) REFERENCES residents (resident_id),
  CONSTRAINT fk_biz_purok FOREIGN KEY (purok_code) REFERENCES puroks (purok_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Life events: in bims_schema_part2.sql

-- ------------------------------------------------------------
-- 8. Public submissions (registration / update intake, idempotent)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS submissions (
  submission_id   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  reference       CHAR(24)     NOT NULL,          -- high-entropy server-issued
  intent_id       CHAR(64)     NOT NULL,          -- idempotency key (doc 03)
  submission_type ENUM('registration','update','document_intake') NOT NULL,
  subject_resident_id INT UNSIGNED NULL,          -- linked after review
  submitter_name  VARCHAR(160) NOT NULL,
  submitter_contact VARCHAR(120) NULL,
  contact_person  VARCHAR(160) NULL,
  trusted_submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  draft_payload   LONGTEXT     NULL,              -- original member answers (JSON, app-validated)
  update_proposal LONGTEXT     NULL,              -- source.updateProposal incl. explicit clears
  status          ENUM('pending','in_review','approved','partially_approved','rejected','withdrawn') NOT NULL DEFAULT 'pending',
  linked_resident_id INT UNSIGNED NULL,
  received_ip_hash CHAR(64)    NULL,
  revision        INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (submission_id),
  UNIQUE KEY uq_submissions_ref (reference),
  UNIQUE KEY uq_submissions_intent (intent_id),
  KEY idx_sub_status (status, trusted_submitted_at),
  CONSTRAINT fk_sub_subject FOREIGN KEY (subject_resident_id) REFERENCES residents (resident_id),
  CONSTRAINT fk_sub_linked  FOREIGN KEY (linked_resident_id)  REFERENCES residents (resident_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS submission_members (
  member_id       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  submission_id   BIGINT UNSIGNED NOT NULL,
  draft_member_id CHAR(64)     NOT NULL,          -- stable draftMemberId (doc 02)
  member_data     LONGTEXT     NOT NULL,
  outcome         ENUM('pending','linked','created','rejected') NOT NULL DEFAULT 'pending',
  linked_resident_id INT UNSIGNED NULL,
  decided_by      INT UNSIGNED NULL,
  decided_at      TIMESTAMP    NULL,
  PRIMARY KEY (member_id),
  UNIQUE KEY uq_submember_draft (submission_id, draft_member_id),
  CONSTRAINT fk_sm_sub  FOREIGN KEY (submission_id) REFERENCES submissions (submission_id) ON DELETE CASCADE,
  CONSTRAINT fk_sm_res  FOREIGN KEY (linked_resident_id) REFERENCES residents (resident_id),
  CONSTRAINT fk_sm_user FOREIGN KEY (decided_by) REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Review decisions (attributable; before/approved values preserved)
CREATE TABLE IF NOT EXISTS review_decisions (
  decision_id    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  submission_id  BIGINT UNSIGNED NOT NULL,
  decided_by     INT UNSIGNED NOT NULL,
  decision       ENUM('approve','partial','reject','request_changes') NOT NULL,
  decision_scope LONGTEXT     NULL,               -- reviewed field/member scope (JSON)
  reason         VARCHAR(500) NOT NULL,
  before_values  LONGTEXT     NULL,
  approved_values LONGTEXT    NULL,
  internal_notes TEXT         NULL,               -- kept separate from applicant-facing text
  applicant_note VARCHAR(500) NULL,
  revision_at_decision INT UNSIGNED NOT NULL,
  decided_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (decision_id),
  KEY idx_rd_submission (submission_id),
  CONSTRAINT fk_rd_sub  FOREIGN KEY (submission_id) REFERENCES submissions (submission_id),
  CONSTRAINT fk_rd_user FOREIGN KEY (decided_by) REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
-- Part 2 (evidence, census, migration, documents, audit log) is appended
-- in bims_schema_part2.sql to keep individual files manageable.
