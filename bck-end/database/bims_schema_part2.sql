-- ============================================================
-- BIMS Backend Database Schema v1.0 — Part 2
-- Evidence, census, migration, documents, private credentials, audit log.
-- Import AFTER bims_schema.sql into the same database.
-- ============================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ------------------------------------------------------------
-- 9. Evidence files (private object store metadata — doc 07)
--    Actual bytes live in storage/uploads/ OUTSIDE the web root,
--    served only through authorized download endpoints.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS evidence_files (
  evidence_id     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  owner_type      ENUM('submission','submission_member','household','resident','life_event','document_request','blotter_case') NOT NULL,
  owner_id        BIGINT UNSIGNED NOT NULL,
  owner_key       VARCHAR(80)  CHARACTER SET ascii COLLATE ascii_bin NULL, -- reference, for submissions
  purpose         VARCHAR(120) NOT NULL,
  evidence_type   VARCHAR(60)  NOT NULL,           -- e.g. birth_certificate, valid_id
  availability    ENUM('attached','declared_missing','to_follow') NOT NULL DEFAULT 'attached',
  stored_path     VARCHAR(255) NULL,               -- relative to storage/uploads, random name
  original_name   VARCHAR(255) NULL,               -- shown to authorized staff only
  mime_type       VARCHAR(100) NULL,               -- finfo-detected, NOT client-supplied
  size_bytes      INT UNSIGNED NULL,
  sha256          CHAR(64)     NULL,               -- integrity + duplicate detection
  verification_status ENUM('unverified','verified','rejected') NOT NULL DEFAULT 'unverified',
  verification_method VARCHAR(80) NULL,
  verified_by     INT UNSIGNED NULL,
  verified_at     TIMESTAMP    NULL,
  retention_state ENUM('active','archived','purged') NOT NULL DEFAULT 'active',
  uploaded_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (evidence_id),
  KEY idx_ev_owner (owner_type, owner_id),
  KEY idx_ev_owner_key (owner_key),
  KEY idx_ev_sha (sha256),
  CONSTRAINT fk_ev_verifier FOREIGN KEY (verified_by) REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Evidence access log (doc 07: access logging for every retrieval)
CREATE TABLE IF NOT EXISTS evidence_access_log (
  access_id    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  evidence_id  BIGINT UNSIGNED NOT NULL,
  staff_id     INT UNSIGNED NULL,
  action       ENUM('preview','download','verify','export') NOT NULL,
  accessed_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ip_hash      CHAR(64) NULL,
  PRIMARY KEY (access_id),
  KEY idx_eal_evidence (evidence_id, accessed_at),
  CONSTRAINT fk_eal_ev  FOREIGN KEY (evidence_id) REFERENCES evidence_files (evidence_id) ON DELETE CASCADE,
  CONSTRAINT fk_eal_usr FOREIGN KEY (staff_id) REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. Households, life events and Census: section 14

-- ------------------------------------------------------------
-- 11. Migration batches and source rows
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS migration_batches (
  batch_id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  batch_ref       CHAR(16)     NOT NULL,
  mapping_profile VARCHAR(80)  NOT NULL,
  mapping_version VARCHAR(16)  NOT NULL,
  source_kind     ENUM('csv','xlsx','legacy_export') NOT NULL DEFAULT 'csv',
  status          ENUM('staged','validated','approved','imported','failed','rolled_back') NOT NULL DEFAULT 'staged',
  row_count       INT UNSIGNED NOT NULL DEFAULT 0,
  imported_by     INT UNSIGNED NULL,
  imported_at     TIMESTAMP    NULL,
  created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (batch_id),
  UNIQUE KEY uq_mb_ref (batch_ref),
  CONSTRAINT fk_mb_user FOREIGN KEY (imported_by) REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS migration_rows (
  row_id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  batch_id       INT UNSIGNED NOT NULL,
  sheet_name     VARCHAR(80)  NULL,
  row_key        VARCHAR(120) NOT NULL,
  original_row   LONGTEXT     NOT NULL,           -- raw source row preserved (JSON)
  source_record_id VARCHAR(120) NULL,
  source_year    SMALLINT UNSIGNED NULL,
  effective_date DATE NULL,                       -- date-only source value
  intake_meta    LONGTEXT NULL,                   -- intake metadata kept distinct
  linked_resident_id INT UNSIGNED NULL,
  status         ENUM('pending','linked','created','failed') NOT NULL DEFAULT 'pending',
  error_note     VARCHAR(255) NULL,
  PRIMARY KEY (row_id),
  UNIQUE KEY uq_mrow_key (batch_id, row_key),
  CONSTRAINT fk_mrow_batch FOREIGN KEY (batch_id) REFERENCES migration_batches (batch_id) ON DELETE CASCADE,
  CONSTRAINT fk_mrow_res   FOREIGN KEY (linked_resident_id) REFERENCES residents (resident_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 12. Barangay documents: types, versioned requirements, requests
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS document_types (
  doc_type_id   SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  type_code     VARCHAR(40)  NOT NULL,
  type_name     VARCHAR(120) NOT NULL,
  fee_amount    DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  validity_days SMALLINT UNSIGNED NULL,
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  PRIMARY KEY (doc_type_id),
  UNIQUE KEY uq_dt_code (type_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO document_types (type_code, type_name, fee_amount, validity_days) VALUES
  ('BARANGAY_CLEARANCE',   'Barangay Clearance',        50.00, 365),
  ('CERT_OF_RESIDENCY',    'Certificate of Residency',  50.00, 365),
  ('CERT_OF_INDIGENCY',    'Certificate of Indigency',   0.00, 180),
  ('BARANGAY_ID',          'Barangay Identification',   75.00, 1095),
  ('FIRST_TIME_JOB_SEEKER','First Time Job Seeker Cert', 0.00, 180),
  ('BUSINESS_CLEARANCE',   'Barangay Business Clearance',150.00, 365);

-- Versioned requirement sets (doc 06: every issuance gate is versioned)
CREATE TABLE IF NOT EXISTS document_requirements (
  requirement_set_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  doc_type_id    SMALLINT UNSIGNED NOT NULL,
  version        SMALLINT UNSIGNED NOT NULL,
  requirements   LONGTEXT     NOT NULL,           -- JSON array of requirement specs
  effective_from DATE         NOT NULL,
  effective_to   DATE         NULL,
  created_by     INT UNSIGNED NULL,
  PRIMARY KEY (requirement_set_id),
  UNIQUE KEY uq_dr_version (doc_type_id, version),
  CONSTRAINT fk_dr_type FOREIGN KEY (doc_type_id) REFERENCES document_types (doc_type_id),
  CONSTRAINT fk_dr_user FOREIGN KEY (created_by) REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Main columns of each request, copied from shared_records by DocumentRecord.
CREATE TABLE IF NOT EXISTS document_requests (
  request_id        BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  request_ref       CHAR(24)     NOT NULL,          -- shown to applicant, e.g. DOC-7K4M92
  shared_key        VARCHAR(80)  CHARACTER SET ascii COLLATE ascii_bin NULL, -- its shared_records key
  doc_type_id       SMALLINT UNSIGNED NOT NULL,
  requirement_set_id INT UNSIGNED NULL,
  applicant_resident_id INT UNSIGNED NULL,
  applicant_name    VARCHAR(160) NOT NULL,          -- snapshot; independent verification
  applicant_contact VARCHAR(120) NULL,
  purpose           VARCHAR(200) NULL,
  status            ENUM('pending','requirements_missing','in_review','approved','ready_for_pickup','released','rejected','cancelled') NOT NULL DEFAULT 'pending',
  control_number    VARCHAR(32)  NULL,              -- issued only after all gates pass
  issue_snapshot    LONGTEXT     NULL,              -- immutable issued projection (JSON)
  issued_at         TIMESTAMP    NULL,
  issued_by         INT UNSIGNED NULL,
  payment_status    ENUM('unpaid','paid','exempt') NOT NULL DEFAULT 'unpaid',
  paid_amount       DECIMAL(10,2) NULL,
  receipt_no        VARCHAR(60)  NULL,              -- official receipt
  paid_on           DATE         NULL,
  payment_note      VARCHAR(255) NULL,              -- exemption or correction reason
  payment_recorded_by INT UNSIGNED NULL,
  released_at       TIMESTAMP    NULL,
  released_to       VARCHAR(160) NULL,
  released_by       INT UNSIGNED NULL,
  copies            SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  created_at        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  revision          INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (request_id),
  UNIQUE KEY uq_dreq_ref (request_ref),
  UNIQUE KEY uq_dreq_shared (shared_key),
  UNIQUE KEY uq_dreq_control (control_number),
  KEY idx_dreq_status (status, created_at),
  CONSTRAINT fk_dreq_type     FOREIGN KEY (doc_type_id) REFERENCES document_types (doc_type_id),
  CONSTRAINT fk_dreq_reqset   FOREIGN KEY (requirement_set_id) REFERENCES document_requirements (requirement_set_id),
  CONSTRAINT fk_dreq_resident FOREIGN KEY (applicant_resident_id) REFERENCES residents (resident_id),
  CONSTRAINT fk_dreq_issuer   FOREIGN KEY (issued_by) REFERENCES staff_accounts (staff_id),
  CONSTRAINT fk_dreq_payrec   FOREIGN KEY (payment_recorded_by) REFERENCES staff_accounts (staff_id),
  CONSTRAINT fk_dreq_releaser FOREIGN KEY (released_by) REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS request_status_history (
  history_id   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  request_id   BIGINT UNSIGNED NOT NULL,
  from_status  VARCHAR(32) NULL,
  to_status    VARCHAR(32) NOT NULL,
  changed_by   INT UNSIGNED NULL,
  reason       VARCHAR(255) NULL,
  changed_at   TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (history_id),
  KEY idx_rsh_request (request_id, changed_at),
  CONSTRAINT fk_rsh_req  FOREIGN KEY (request_id) REFERENCES document_requests (request_id) ON DELETE CASCADE,
  CONSTRAINT fk_rsh_user FOREIGN KEY (changed_by) REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Working records shared by all staff pages, one row per item. Restricted
-- answers inside record_json are encrypted (Security\FieldVault); PINs exist
-- only as secret_hash.
CREATE TABLE IF NOT EXISTS shared_records (
  collection   VARCHAR(40)  CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  record_key   VARCHAR(80)  CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  sort_no      BIGINT       NOT NULL,
  record_json  LONGTEXT     NOT NULL,
  secret_hash  VARCHAR(255) NULL,
  updated_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (collection, record_key),
  KEY idx_shared_order (collection, sort_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The built-in document types with their requirements and fees.
INSERT IGNORE INTO shared_records (collection, record_key, sort_no, record_json) VALUES
  ('documentConfigurations', 'clearance', 0, '[{"id":"clearance","name":"Barangay Clearance","description":"Request a barangay clearance for the declared purpose.","eligibility":"Verified resident","approval":"Ordinary approval","active":true,"channels":["Online","Walk-in"],"fee":50,"exemptions":["Approved barangay exemption"],"validityDays":null,"processing":"Staff will check the requirements and confirm the processing time.","pickup":"Bring your request reference and applicable original requirements to the barangay hall.","prefix":"BC","signatory":"Authorized signatory","templateText":"This document records the verified information below and the purpose of the request.","allowedFields":["first","middle","last","suffix","dob","contact","purok","purpose"],"requiredFields":["first","last","dob","purpose"],"requirements":[{"id":"identity","label":"Identity evidence","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Always","methods":["Upload","Camera","Present Later","Staff assistance","Declared","Existing verified record"]},{"id":"authority","label":"Representative authority","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Representative","methods":["Upload","Camera","Present Later","Staff assistance","Declared"]},{"id":"ctc","label":"Community tax certificate","kind":"Evidence","mandatory":true,"stage":"Release","condition":"Always","methods":["Upload","Camera","Present Later","Staff assistance","Declared"]}],"version":1,"changedAt":null,"changedBy":"Original setup","reason":"Provisional configuration"},{"id":"clearance","name":"Barangay Clearance","description":"Request a barangay clearance for the declared purpose.","eligibility":"Verified resident","approval":"Ordinary approval","active":true,"channels":["Online","Walk-in"],"fee":50,"exemptions":["Approved barangay exemption"],"validityDays":null,"processing":"Staff will check the requirements and confirm the processing time.","pickup":"Bring your request reference and applicable original requirements to the barangay hall.","prefix":"BC","signatory":"Authorized signatory","templateText":"This document records the verified information below and the purpose of the request.","allowedFields":["first","middle","last","suffix","dob","contact","purok","purpose","address"],"requiredFields":["first","last","dob","purpose"],"requirements":[{"id":"identity","label":"Accepted identification","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Always","methods":["Upload","Camera","Present Later","Staff assistance","Declared","Existing verified record"],"acceptedEvidence":["National ID","Driver’s License","Passport","Postal ID","Voter ID or certification","School ID","Other locally accepted identification"],"allowRecord":true},{"id":"authority","label":"Proof you may request for this person","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Representative","methods":["Upload","Camera","Present Later","Staff assistance","Declared"],"acceptedEvidence":["Authorization letter","Proof of guardianship","Other authority accepted by staff"]},{"id":"residency","label":"Evidence of residency","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Always","methods":["Upload","Camera","Present Later","Staff assistance","Declared","Existing verified record"],"acceptedEvidence":["Verified resident record","Prior barangay record","Proof of address","Other residence evidence accepted by staff"],"allowRecord":true}],"version":2,"changedAt":null,"changedBy":"Original setup","reason":"Document-specific provisional requirements","policySource":"Starting configuration, to be confirmed by the barangay","approvalStatus":"Provisional","effectiveDate":"2026-12-20"}]'),
  ('documentConfigurations', 'residency', 1, '[{"id":"residency","name":"Certificate of Residency","description":"Request a certificate of residency for the declared purpose.","eligibility":"Verified resident","approval":"Ordinary approval","active":true,"channels":["Online","Walk-in"],"fee":30,"exemptions":["Approved barangay exemption"],"validityDays":null,"processing":"Staff will check the requirements and confirm the processing time.","pickup":"Bring your request reference and applicable original requirements to the barangay hall.","prefix":"CR","signatory":"Authorized signatory","templateText":"This document records the verified information below and the purpose of the request.","allowedFields":["first","middle","last","suffix","dob","contact","purok","purpose"],"requiredFields":["first","last","dob","purpose"],"requirements":[{"id":"identity","label":"Identity evidence","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Always","methods":["Upload","Camera","Present Later","Staff assistance","Declared","Existing verified record"]},{"id":"authority","label":"Representative authority","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Representative","methods":["Upload","Camera","Present Later","Staff assistance","Declared"]},{"id":"residency","label":"Proof of residency","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Newly registered","methods":["Upload","Camera","Present Later","Staff assistance","Declared","Existing verified record"]}],"version":1,"changedAt":null,"changedBy":"Original setup","reason":"Provisional configuration"},{"id":"residency","name":"Certificate of Residency","description":"Request a certificate of residency for the declared purpose.","eligibility":"Verified resident","approval":"Ordinary approval","active":true,"channels":["Online","Walk-in"],"fee":30,"exemptions":["Approved barangay exemption"],"validityDays":null,"processing":"Staff will check the requirements and confirm the processing time.","pickup":"Bring your request reference and applicable original requirements to the barangay hall.","prefix":"CR","signatory":"Authorized signatory","templateText":"This document records the verified information below and the purpose of the request.","allowedFields":["first","middle","last","suffix","dob","contact","purok","purpose","address"],"requiredFields":["first","last","dob","purpose"],"requirements":[{"id":"identity","label":"Accepted identification","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Always","methods":["Upload","Camera","Present Later","Staff assistance","Declared","Existing verified record"],"acceptedEvidence":["National ID","Driver’s License","Passport","Postal ID","Voter ID or certification","School ID","Other locally accepted identification"],"allowRecord":true},{"id":"authority","label":"Proof you may request for this person","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Representative","methods":["Upload","Camera","Present Later","Staff assistance","Declared"],"acceptedEvidence":["Authorization letter","Proof of guardianship","Other authority accepted by staff"]},{"id":"residency","label":"Evidence of residency","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Always","methods":["Upload","Camera","Present Later","Staff assistance","Declared","Existing verified record"],"acceptedEvidence":["Verified resident record","Prior barangay record","Proof of address","Other residence evidence accepted by staff"],"allowRecord":true}],"version":2,"changedAt":null,"changedBy":"Original setup","reason":"Document-specific provisional requirements","policySource":"Starting configuration, to be confirmed by the barangay","approvalStatus":"Provisional","effectiveDate":"2026-12-20"}]'),
  ('documentConfigurations', 'indigency', 2, '[{"id":"indigency","name":"Certificate of Indigency","description":"Request a certificate of indigency for the declared purpose.","eligibility":"Verified resident","approval":"Ordinary approval","active":true,"channels":["Online","Walk-in"],"fee":0,"exemptions":[],"validityDays":null,"processing":"Staff will check the requirements and confirm the processing time.","pickup":"Bring your request reference and applicable original requirements to the barangay hall.","prefix":"CI","signatory":"Authorized signatory","templateText":"This document records the verified information below and the purpose of the request.","allowedFields":["first","middle","last","suffix","dob","contact","purok","purpose"],"requiredFields":["first","last","dob","purpose"],"requirements":[{"id":"identity","label":"Identity evidence","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Always","methods":["Upload","Camera","Present Later","Staff assistance","Declared","Existing verified record"]},{"id":"authority","label":"Representative authority","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Representative","methods":["Upload","Camera","Present Later","Staff assistance","Declared"]}],"version":1,"changedAt":null,"changedBy":"Original setup","reason":"Provisional configuration"},{"id":"indigency","name":"Certificate of Indigency","description":"Request a certificate of indigency for the declared purpose.","eligibility":"Verified resident","approval":"Ordinary approval","active":true,"channels":["Online","Walk-in"],"fee":0,"exemptions":[],"validityDays":null,"processing":"Staff will check the requirements and confirm the processing time.","pickup":"Bring your request reference and applicable original requirements to the barangay hall.","prefix":"CI","signatory":"Authorized signatory","templateText":"This document records the verified information below and the purpose of the request.","allowedFields":["first","middle","last","suffix","dob","contact","purok","purpose","address"],"requiredFields":["first","last","dob","purpose"],"requirements":[{"id":"identity","label":"Accepted identification","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Always","methods":["Upload","Camera","Present Later","Staff assistance","Declared","Existing verified record"],"acceptedEvidence":["National ID","Driver’s License","Passport","Postal ID","Voter ID or certification","School ID","Other locally accepted identification"],"allowRecord":true},{"id":"authority","label":"Proof you may request for this person","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Representative","methods":["Upload","Camera","Present Later","Staff assistance","Declared"],"acceptedEvidence":["Authorization letter","Proof of guardianship","Other authority accepted by staff"]},{"id":"residency","label":"Evidence of residency","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Always","methods":["Upload","Camera","Present Later","Staff assistance","Declared","Existing verified record"],"acceptedEvidence":["Verified resident record","Prior barangay record","Proof of address","Other residence evidence accepted by staff"],"allowRecord":true},{"id":"circumstances","label":"Staff assessment of circumstances","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Always","methods":["Staff assistance","Present Later"],"acceptedEvidence":["Staff assessment at the barangay hall"]},{"id":"medical-purpose","label":"Evidence for medical assistance","kind":"Evidence","mandatory":false,"stage":"Approval","condition":"Selected purpose","methods":["Upload","Camera","Present Later","Staff assistance","Declared"],"acceptedEvidence":["Medical referral","Hospital or pharmacy estimate","Other evidence accepted by staff"],"purposes":["Medical assistance"]},{"id":"education-purpose","label":"Evidence for educational assistance","kind":"Evidence","mandatory":false,"stage":"Approval","condition":"Selected purpose","methods":["Upload","Camera","Present Later","Staff assistance","Declared"],"acceptedEvidence":["Enrollment confirmation","School fee assessment","Other evidence accepted by staff"],"purposes":["Educational assistance"]}],"version":2,"changedAt":null,"changedBy":"Original setup","reason":"Document-specific provisional requirements","policySource":"Starting configuration, to be confirmed by the barangay","approvalStatus":"Provisional","effectiveDate":"2026-12-20"}]'),
  ('documentConfigurations', 'business-clearance', 3, '[{"id":"business-clearance","name":"Barangay Business Clearance","description":"Request a barangay business clearance for the declared purpose.","eligibility":"Verified resident","approval":"Ordinary approval","active":true,"channels":["Online","Walk-in"],"fee":300,"exemptions":["Approved barangay exemption"],"validityDays":null,"processing":"Staff will check the requirements and confirm the processing time.","pickup":"Bring your request reference and applicable original requirements to the barangay hall.","prefix":"BBC","signatory":"Authorized signatory","templateText":"This document records the verified information below and the purpose of the request.","allowedFields":["first","middle","last","suffix","dob","contact","purok","purpose","business"],"requiredFields":["first","last","dob","purpose","business"],"requirements":[{"id":"identity","label":"Identity evidence","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Always","methods":["Upload","Camera","Present Later","Staff assistance","Declared","Existing verified record"]},{"id":"authority","label":"Representative authority","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Representative","methods":["Upload","Camera","Present Later","Staff assistance","Declared"]},{"id":"business-registration","label":"Business registration","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Always","methods":["Upload","Camera","Present Later","Staff assistance","Declared"]},{"id":"lease","label":"Proof of lease","kind":"Evidence","mandatory":true,"stage":"Release","condition":"Rented business","methods":["Upload","Camera","Present Later","Staff assistance","Declared"]}],"version":1,"changedAt":null,"changedBy":"Original setup","reason":"Provisional configuration"},{"id":"business-clearance","name":"Barangay Business Clearance","description":"Request a barangay business clearance for the declared purpose.","eligibility":"Verified resident","approval":"Ordinary approval","active":true,"channels":["Online","Walk-in"],"fee":300,"exemptions":["Approved barangay exemption"],"validityDays":null,"processing":"Staff will check the requirements and confirm the processing time.","pickup":"Bring your request reference and applicable original requirements to the barangay hall.","prefix":"BBC","signatory":"Authorized signatory","templateText":"This document records the verified information below and the purpose of the request.","allowedFields":["first","middle","last","suffix","dob","contact","purok","purpose","business","address","businessNature","businessLocation"],"requiredFields":["first","last","dob","purpose","business","businessNature","businessLocation"],"requirements":[{"id":"identity","label":"Accepted identification","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Always","methods":["Upload","Camera","Present Later","Staff assistance","Declared","Existing verified record"],"acceptedEvidence":["National ID","Driver’s License","Passport","Postal ID","Voter ID or certification","School ID","Other locally accepted identification"],"allowRecord":true},{"id":"authority","label":"Proof you may request for this person","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Representative","methods":["Upload","Camera","Present Later","Staff assistance","Declared"],"acceptedEvidence":["Authorization letter","Proof of guardianship","Other authority accepted by staff"]},{"id":"business-registration","label":"Business registration","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Always","methods":["Upload","Camera","Present Later","Staff assistance","Declared"],"acceptedEvidence":["DTI registration","SEC registration","CDA registration","Other registration evidence accepted by staff"]},{"id":"lease","label":"Evidence of rented business premises","kind":"Evidence","mandatory":true,"stage":"Release","condition":"Rented business","methods":["Upload","Camera","Present Later","Staff assistance","Declared"],"acceptedEvidence":["Lease agreement","Permission from the property owner","Other premises evidence accepted by staff"]},{"id":"previous-clearance","label":"Previous business clearance","kind":"Evidence","mandatory":false,"stage":"Approval","condition":"Selected purpose","methods":["Upload","Camera","Present Later","Staff assistance","Declared"],"acceptedEvidence":["Previous barangay business clearance","Other renewal evidence accepted by staff"],"purposes":["Business renewal"]}],"version":2,"changedAt":null,"changedBy":"Original setup","reason":"Document-specific provisional requirements","policySource":"Starting configuration, to be confirmed by the barangay","approvalStatus":"Provisional","effectiveDate":"2026-12-20"}]'),
  ('documentConfigurations', 'good-moral', 4, '[{"id":"good-moral","name":"Certificate of Good Moral Character","description":"Request a certificate of good moral character for the declared purpose.","eligibility":"Verified resident","approval":"Ordinary approval","active":true,"channels":["Online","Walk-in"],"fee":50,"exemptions":["Approved barangay exemption"],"validityDays":null,"processing":"Staff will check the requirements and confirm the processing time.","pickup":"Bring your request reference and applicable original requirements to the barangay hall.","prefix":"CGMC","signatory":"Authorized signatory","templateText":"This document records the verified information below and the purpose of the request.","allowedFields":["first","middle","last","suffix","dob","contact","purok","purpose"],"requiredFields":["first","last","dob","purpose"],"requirements":[{"id":"identity","label":"Identity evidence","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Always","methods":["Upload","Camera","Present Later","Staff assistance","Declared","Existing verified record"]},{"id":"authority","label":"Representative authority","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Representative","methods":["Upload","Camera","Present Later","Staff assistance","Declared"]}],"version":1,"changedAt":null,"changedBy":"Original setup","reason":"Provisional configuration"},{"id":"good-moral","name":"Certificate of Good Moral Character","description":"Request a certificate of good moral character for the declared purpose.","eligibility":"Verified resident","approval":"Ordinary approval","active":true,"channels":["Online","Walk-in"],"fee":50,"exemptions":["Approved barangay exemption"],"validityDays":null,"processing":"Staff will check the requirements and confirm the processing time.","pickup":"Bring your request reference and applicable original requirements to the barangay hall.","prefix":"CGMC","signatory":"Authorized signatory","templateText":"This document records the verified information below and the purpose of the request.","allowedFields":["first","middle","last","suffix","dob","contact","purok","purpose","address"],"requiredFields":["first","last","dob","purpose"],"requirements":[{"id":"identity","label":"Accepted identification","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Always","methods":["Upload","Camera","Present Later","Staff assistance","Declared","Existing verified record"],"acceptedEvidence":["National ID","Driver’s License","Passport","Postal ID","Voter ID or certification","School ID","Other locally accepted identification"],"allowRecord":true},{"id":"authority","label":"Proof you may request for this person","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Representative","methods":["Upload","Camera","Present Later","Staff assistance","Declared"],"acceptedEvidence":["Authorization letter","Proof of guardianship","Other authority accepted by staff"]},{"id":"residency","label":"Evidence of residency","kind":"Evidence","mandatory":true,"stage":"Approval","condition":"Always","methods":["Upload","Camera","Present Later","Staff assistance","Declared","Existing verified record"],"acceptedEvidence":["Verified resident record","Prior barangay record","Proof of address","Other residence evidence accepted by staff"],"allowRecord":true},{"id":"endorsement","label":"Endorsement or staff assessment","kind":"Evidence","mandatory":false,"stage":"Approval","condition":"Always","methods":["Upload","Camera","Present Later","Staff assistance","Declared"],"acceptedEvidence":["Purok endorsement","Authorized staff assessment"]}],"version":2,"changedAt":null,"changedBy":"Original setup","reason":"Document-specific provisional requirements","policySource":"Starting configuration, to be confirmed by the barangay","approvalStatus":"Provisional","effectiveDate":"2026-12-20"}]');

-- Rules and access: app/Models/BlotterCase.php. "sealed" columns are encrypted
-- JSON (Security\FieldVault): names, contacts, statements and notes.
CREATE TABLE IF NOT EXISTS blotter_cases (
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

CREATE TABLE IF NOT EXISTS blotter_parties (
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

CREATE TABLE IF NOT EXISTS blotter_events (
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

-- Throttle for private lookup/PIN attempts
CREATE TABLE IF NOT EXISTS access_attempts (
  attempt_id   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  request_ref  VARCHAR(24) NOT NULL,
  ip_hash      CHAR(64)    NOT NULL,
  success      TINYINT(1)  NOT NULL DEFAULT 0,
  attempted_at TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (attempt_id),
  KEY idx_aa_lookup (request_ref, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 13. Audit log — append-only with tamper-evident hash chain
--     row_hash = keyed hash of prev_hash + every column (see AuditLog)
--     App layer computes; DB user for app has NO UPDATE/DELETE here.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS audit_log (
  audit_id      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  actor_staff_id INT UNSIGNED NULL,
  actor_label   VARCHAR(120) NULL,               -- e.g. 'public:anonymous'
  authority     VARCHAR(80)  NULL,               -- grant/policy that authorized the action
  action        VARCHAR(80)  NOT NULL,           -- e.g. auth.login, resident.create
  record_type   VARCHAR(60)  NULL,
  record_id     VARCHAR(60)  NULL,
  scope         VARCHAR(120) NULL,               -- field/member/subject scope
  decision      VARCHAR(40)  NULL,
  reason        VARCHAR(500) NULL,
  change_detail LONGTEXT     NULL,               -- permitted before/after values (JSON)
  request_ref   VARCHAR(24)  NULL,
  outcome       ENUM('success','denied','failed') NOT NULL DEFAULT 'success',
  ip_hash       CHAR(64)     NULL,
  prev_hash     CHAR(64)     NULL,
  row_hash      CHAR(64)     NOT NULL,
  hash_version  TINYINT UNSIGNED NOT NULL DEFAULT 1,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (audit_id),
  KEY idx_audit_action (action, created_at),
  KEY idx_audit_record (record_type, record_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 14. Households, life events and Census
-- ------------------------------------------------------------
-- *_ref = the ID shown on the pages. *_sealed = encrypted by FieldVault. current_* is filled in by
-- the database and empty for ended rows, so the UNIQUE key next to it covers current rows only.
-- app/Models/RecordTables.php fills these tables in the same save as shared_records.

-- ------------------------------------------------------------
-- Households, families, dwellings, occupancy
-- ------------------------------------------------------------

-- Two records of one person that were merged. Never deleted or changed.
CREATE TABLE resident_merges (
  merge_id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  archived_resident_id INT UNSIGNED NOT NULL,
  kept_resident_id     INT UNSIGNED NOT NULL,
  reason               VARCHAR(500) NOT NULL,
  merged_by            INT UNSIGNED NOT NULL,
  merged_at            TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (merge_id),
  UNIQUE KEY uq_merge_archived (archived_resident_id),
  KEY idx_merge_kept (kept_resident_id),
  CONSTRAINT fk_merge_archived FOREIGN KEY (archived_resident_id) REFERENCES residents (resident_id),
  CONSTRAINT fk_merge_kept     FOREIGN KEY (kept_resident_id)     REFERENCES residents (resident_id),
  CONSTRAINT fk_merge_staff    FOREIGN KEY (merged_by)            REFERENCES staff_accounts (staff_id),
  CONSTRAINT ck_merge_two      CHECK (archived_resident_id <> kept_resident_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE households (
  household_id     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  household_ref    VARCHAR(80)  CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  purok_code       VARCHAR(8)   NOT NULL,
  label            VARCHAR(40)  NOT NULL,               -- household number as written
  label_key        VARCHAR(40)  NOT NULL,               -- the same, without case, spaces and signs
  street           VARCHAR(120) NULL,
  head_resident_id INT UNSIGNED NULL,
  needs_new_head   TINYINT(1)   NOT NULL DEFAULT 0,     -- the head died or left; never replaced automatically
  garbage          VARCHAR(60)  NULL,
  toilet           VARCHAR(60)  NULL,
  water            VARCHAR(60)  NULL,
  drainage         VARCHAR(60)  NULL,
  programs_sealed  TEXT         NULL,                   -- JSON of encrypted answers: 4Ps, IPs, household income
  registered_on    DATE         NULL,
  revision         INT UNSIGNED NOT NULL DEFAULT 1,
  created_at       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (household_id),
  UNIQUE KEY uq_household_ref (household_ref),
  UNIQUE KEY uq_household_label (purok_code, label_key),
  KEY idx_household_head (head_resident_id),
  CONSTRAINT fk_household_purok FOREIGN KEY (purok_code)       REFERENCES puroks (purok_code),
  CONSTRAINT fk_household_head  FOREIGN KEY (head_resident_id) REFERENCES residents (resident_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE household_head_changes (
  change_id    INT UNSIGNED NOT NULL AUTO_INCREMENT,
  household_id INT UNSIGNED NOT NULL,
  from_resident_id INT UNSIGNED NULL,
  to_resident_id   INT UNSIGNED NOT NULL,
  reason       VARCHAR(500) NULL,                       -- required by the program when the new head is a minor
  changed_on   DATE         NOT NULL,
  changed_by   INT UNSIGNED NOT NULL,
  recorded_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (change_id),
  CONSTRAINT fk_headchange_household FOREIGN KEY (household_id)     REFERENCES households (household_id),
  CONSTRAINT fk_headchange_from      FOREIGN KEY (from_resident_id) REFERENCES residents (resident_id),
  CONSTRAINT fk_headchange_to        FOREIGN KEY (to_resident_id)   REFERENCES residents (resident_id),
  CONSTRAINT fk_headchange_staff     FOREIGN KEY (changed_by)       REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE families (
  family_id    INT UNSIGNED NOT NULL AUTO_INCREMENT,
  family_ref   VARCHAR(80)  CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  household_id INT UNSIGNED NOT NULL,
  family_name  VARCHAR(160) NOT NULL,
  revision     INT UNSIGNED NOT NULL DEFAULT 1,
  created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (family_id),
  UNIQUE KEY uq_family_ref (family_ref),
  CONSTRAINT fk_family_household FOREIGN KEY (household_id) REFERENCES households (household_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE dwellings (
  dwelling_id  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  dwelling_ref VARCHAR(80)  CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  building_ref VARCHAR(80)  CHARACTER SET ascii COLLATE ascii_bin NULL, -- same value = same building
  purok_code   VARCHAR(8)   NOT NULL,
  label        VARCHAR(40)  NOT NULL,
  street       VARCHAR(120) NULL,
  unit         VARCHAR(40)  NULL,
  address_key  CHAR(64)     CHARACTER SET ascii COLLATE ascii_bin NOT NULL, -- SHA-256 of label, street and unit, made alike
  construction VARCHAR(60)  NULL,
  construction_other VARCHAR(120) NULL,
  physical_condition VARCHAR(60)  NULL,
  photo_evidence_id  BIGINT UNSIGNED NULL,              -- the one shared photo
  revision     INT UNSIGNED NOT NULL DEFAULT 1,
  created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (dwelling_id),
  UNIQUE KEY uq_dwelling_ref (dwelling_ref),
  UNIQUE KEY uq_dwelling_address (purok_code, address_key),
  KEY idx_dwelling_building (building_ref),
  CONSTRAINT fk_dwelling_purok FOREIGN KEY (purok_code)        REFERENCES puroks (purok_code),
  CONSTRAINT fk_dwelling_photo FOREIGN KEY (photo_evidence_id) REFERENCES evidence_files (evidence_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Life events. Created before the history tables below, because those name
-- the event that ended a membership.
-- ------------------------------------------------------------
CREATE TABLE life_events (
  event_id      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  event_ref     VARCHAR(80)  CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  resident_id   INT UNSIGNED NOT NULL,
  event_type    ENUM('birth','marriage','death','transfer','absence','absence_return','permanent_return',
                     'address_change','address_correction','civil_status','separation','other') NOT NULL,
  event_date    DATE         NOT NULL,
  supporting_reference VARCHAR(200) NOT NULL,
  evidence_id   BIGINT UNSIGNED NULL,
  civil_status  VARCHAR(20)  NULL,                      -- only for marriage, civil status, separation
  purok_code    VARCHAR(8)   NULL,                      -- only for address events
  street        VARCHAR(120) NULL,
  remarks       VARCHAR(1000) NULL,
  purok_at_event VARCHAR(8)  NULL,                      -- kept for yearly counts
  status        ENUM('submitted','under_review','approved','rejected','corrected') NOT NULL DEFAULT 'submitted',
  submitted_by  INT UNSIGNED NOT NULL,
  submitted_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revision      INT UNSIGNED NOT NULL DEFAULT 1,
  -- One active birth and one active death per resident.
  current_once  VARCHAR(20)  GENERATED ALWAYS AS (
                  IF(event_type IN ('birth','death') AND status IN ('submitted','under_review','approved'),
                     CONCAT(event_type, ':', resident_id), NULL)) STORED,
  PRIMARY KEY (event_id),
  UNIQUE KEY uq_event_ref (event_ref),
  UNIQUE KEY uq_event_once (current_once),
  KEY idx_event_resident (resident_id, event_date),
  KEY idx_event_counts (status, event_type, event_date),
  CONSTRAINT fk_event_resident FOREIGN KEY (resident_id)    REFERENCES residents (resident_id),
  CONSTRAINT fk_event_evidence FOREIGN KEY (evidence_id)    REFERENCES evidence_files (evidence_id),
  CONSTRAINT fk_event_purok    FOREIGN KEY (purok_code)     REFERENCES puroks (purok_code),
  CONSTRAINT fk_event_purok_at FOREIGN KEY (purok_at_event) REFERENCES puroks (purok_code),
  CONSTRAINT fk_event_staff    FOREIGN KEY (submitted_by)   REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE life_event_decisions (
  decision_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  event_id    BIGINT UNSIGNED NOT NULL,
  decision    ENUM('approved','rejected','corrected') NOT NULL,
  reason      VARCHAR(500) NOT NULL,
  decided_by  INT UNSIGNED NOT NULL,
  decided_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (decision_id),
  UNIQUE KEY uq_event_decision (event_id, decision),    -- a second approval of one event is refused
  CONSTRAINT fk_eventdecision_event FOREIGN KEY (event_id)   REFERENCES life_events (event_id),
  CONSTRAINT fk_eventdecision_staff FOREIGN KEY (decided_by) REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Exactly what an approval changed. A correction reads this to put things back,
-- and stops if a listed record has changed since.
CREATE TABLE life_event_effects (
  effect_id   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  decision_id BIGINT UNSIGNED NOT NULL,
  record_type ENUM('resident','household','household_member','family','family_member','occupancy') NOT NULL,
  record_id   BIGINT UNSIGNED NOT NULL,                 -- number in the table named by record_type
  field_name  VARCHAR(40)  CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  old_value   VARCHAR(255) NULL,
  new_value   VARCHAR(255) NULL,
  revision_after INT UNSIGNED NULL,                     -- for records that have a revision
  PRIMARY KEY (effect_id),
  UNIQUE KEY uq_effect (decision_id, record_type, record_id, field_name),
  CONSTRAINT fk_effect_decision FOREIGN KEY (decision_id) REFERENCES life_event_decisions (decision_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- The dated history of households, families and occupancy
-- ------------------------------------------------------------
CREATE TABLE household_members (
  membership_id  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  household_id   INT UNSIGNED NOT NULL,
  resident_id    INT UNSIGNED NOT NULL,
  relationship   VARCHAR(40)  NOT NULL,
  started_on     DATE         NULL,                     -- empty = the date is not known
  ended_on       DATE         NULL,                     -- empty = still a member
  start_reason   VARCHAR(500) NULL,
  end_reason     VARCHAR(500) NULL,
  ended_by_event BIGINT UNSIGNED NULL,
  recorded_by    INT UNSIGNED NOT NULL,
  recorded_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  current_resident INT UNSIGNED GENERATED ALWAYS AS (IF(ended_on IS NULL, resident_id, NULL)) STORED,
  PRIMARY KEY (membership_id),
  UNIQUE KEY uq_member_current (current_resident),      -- one current household per resident
  KEY idx_member_household (household_id, ended_on),
  KEY idx_member_resident (resident_id, started_on),
  CONSTRAINT fk_member_household FOREIGN KEY (household_id)   REFERENCES households (household_id),
  CONSTRAINT fk_member_resident  FOREIGN KEY (resident_id)    REFERENCES residents (resident_id),
  CONSTRAINT fk_member_event     FOREIGN KEY (ended_by_event) REFERENCES life_events (event_id),
  CONSTRAINT fk_member_staff     FOREIGN KEY (recorded_by)    REFERENCES staff_accounts (staff_id),
  CONSTRAINT ck_member_dates     CHECK (ended_on IS NULL OR started_on IS NULL OR ended_on >= started_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE family_members (
  family_member_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  family_id      INT UNSIGNED NOT NULL,
  resident_id    INT UNSIGNED NOT NULL,
  relationship   VARCHAR(40)  NOT NULL,                 -- to the reference person
  is_reference   TINYINT(1)   NOT NULL DEFAULT 0,
  is_primary     TINYINT(1)   NOT NULL DEFAULT 0,       -- the resident's main family
  started_on     DATE         NULL,
  ended_on       DATE         NULL,
  ended_by_event BIGINT UNSIGNED NULL,
  recorded_by    INT UNSIGNED NOT NULL,
  recorded_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  current_resident  INT UNSIGNED GENERATED ALWAYS AS (IF(ended_on IS NULL, resident_id, NULL)) STORED,
  current_reference INT UNSIGNED GENERATED ALWAYS AS (IF(ended_on IS NULL AND is_reference = 1, family_id, NULL)) STORED,
  current_primary   INT UNSIGNED GENERATED ALWAYS AS (IF(ended_on IS NULL AND is_primary = 1, resident_id, NULL)) STORED,
  PRIMARY KEY (family_member_id),
  UNIQUE KEY uq_fmember_current (family_id, current_resident), -- listed once per family
  UNIQUE KEY uq_fmember_reference (current_reference),         -- one reference person per family
  UNIQUE KEY uq_fmember_primary (current_primary),             -- one main family per resident
  KEY idx_fmember_resident (resident_id),
  CONSTRAINT fk_fmember_family   FOREIGN KEY (family_id)      REFERENCES families (family_id),
  CONSTRAINT fk_fmember_resident FOREIGN KEY (resident_id)    REFERENCES residents (resident_id),
  CONSTRAINT fk_fmember_event    FOREIGN KEY (ended_by_event) REFERENCES life_events (event_id),
  CONSTRAINT fk_fmember_staff    FOREIGN KEY (recorded_by)    REFERENCES staff_accounts (staff_id),
  CONSTRAINT ck_fmember_dates    CHECK (ended_on IS NULL OR started_on IS NULL OR ended_on >= started_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE occupancies (
  occupancy_id   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  occupancy_ref  VARCHAR(80)  CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  dwelling_id    INT UNSIGNED NOT NULL,
  household_id   INT UNSIGNED NOT NULL,
  started_on     DATE         NULL,
  ended_on       DATE         NULL,
  tenure         VARCHAR(40)  NOT NULL,
  tenure_other   VARCHAR(120) NULL,
  landlord_status VARCHAR(40) NULL,
  landlord_sealed TEXT        NULL,
  rental_arrangement       VARCHAR(40)  NULL,
  rental_arrangement_other VARCHAR(120) NULL,
  rental_unit    VARCHAR(40)  NULL,
  living_arrangement VARCHAR(40) NULL,
  ended_by_event BIGINT UNSIGNED NULL,
  recorded_by    INT UNSIGNED NOT NULL,
  recorded_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  current_household INT UNSIGNED GENERATED ALWAYS AS (IF(ended_on IS NULL, household_id, NULL)) STORED,
  PRIMARY KEY (occupancy_id),
  UNIQUE KEY uq_occupancy_ref (occupancy_ref),
  UNIQUE KEY uq_occupancy_current (current_household),  -- one current home per household; a home may have several households
  KEY idx_occupancy_dwelling (dwelling_id, ended_on),
  KEY idx_occupancy_household (household_id, started_on),
  CONSTRAINT fk_occupancy_dwelling  FOREIGN KEY (dwelling_id)    REFERENCES dwellings (dwelling_id),
  CONSTRAINT fk_occupancy_household FOREIGN KEY (household_id)   REFERENCES households (household_id),
  CONSTRAINT fk_occupancy_event     FOREIGN KEY (ended_by_event) REFERENCES life_events (event_id),
  CONSTRAINT fk_occupancy_staff     FOREIGN KEY (recorded_by)    REFERENCES staff_accounts (staff_id),
  CONSTRAINT ck_occupancy_dates     CHECK (ended_on IS NULL OR started_on IS NULL OR ended_on >= started_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Census
-- ------------------------------------------------------------
CREATE TABLE census_cycles (
  cycle_id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  cycle_year     SMALLINT UNSIGNED NOT NULL,
  reference_date DATE         NULL,                     -- set before the cycle opens
  status         ENUM('draft','open','under_review','finalized','archived') NOT NULL DEFAULT 'draft',
  public_start   DATE         NULL,                     -- planned collection dates
  public_end     DATE         NULL,
  internal_start DATE         NULL,
  internal_end   DATE         NULL,
  revision       INT UNSIGNED NOT NULL DEFAULT 1,
  created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (cycle_id),
  UNIQUE KEY uq_cycle_year (cycle_year),
  CONSTRAINT ck_cycle_year CHECK (cycle_year BETWEEN 2000 AND 2100),
  CONSTRAINT ck_cycle_reference CHECK (status = 'draft' OR reference_date IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row each time collection is opened.
CREATE TABLE census_periods (
  period_id  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  period_ref VARCHAR(80)  CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  cycle_id   INT UNSIGNED NOT NULL,
  channel    ENUM('public','internal') NOT NULL,
  starts_on  DATE         NOT NULL,
  ends_on    DATE         NOT NULL,
  opened_by  INT UNSIGNED NOT NULL,
  opened_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  closed_by  INT UNSIGNED NULL,
  closed_at  TIMESTAMP    NULL,
  current_channel VARCHAR(24) GENERATED ALWAYS AS (
                    IF(closed_at IS NULL, IF(channel = 'public', 'public', CONCAT('internal:', cycle_id)), NULL)) STORED,
  PRIMARY KEY (period_id),
  UNIQUE KEY uq_period_ref (period_ref),
  UNIQUE KEY uq_period_open (current_channel),          -- public collection is open in one cycle only
  CONSTRAINT fk_period_cycle  FOREIGN KEY (cycle_id)  REFERENCES census_cycles (cycle_id),
  CONSTRAINT fk_period_opener FOREIGN KEY (opened_by) REFERENCES staff_accounts (staff_id),
  CONSTRAINT fk_period_closer FOREIGN KEY (closed_by) REFERENCES staff_accounts (staff_id),
  CONSTRAINT ck_period_dates  CHECK (ends_on >= starts_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE census_assignments (
  assignment_id   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  cycle_id        INT UNSIGNED NOT NULL,
  purok_code      VARCHAR(8)   NOT NULL,
  staff_id        INT UNSIGNED NULL,                    -- empty for a helper without a staff account
  enumerator_name VARCHAR(160) NOT NULL,                -- the name at that time
  reason          VARCHAR(500) NOT NULL,
  assigned_by     INT UNSIGNED NOT NULL,
  assigned_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ended_at        TIMESTAMP    NULL,
  current_purok   VARCHAR(8)   GENERATED ALWAYS AS (IF(ended_at IS NULL, purok_code, NULL)) STORED,
  PRIMARY KEY (assignment_id),
  UNIQUE KEY uq_assignment_current (cycle_id, current_purok),
  CONSTRAINT fk_assignment_cycle  FOREIGN KEY (cycle_id)    REFERENCES census_cycles (cycle_id),
  CONSTRAINT fk_assignment_purok  FOREIGN KEY (purok_code)  REFERENCES puroks (purok_code),
  CONSTRAINT fk_assignment_staff  FOREIGN KEY (staff_id)    REFERENCES staff_accounts (staff_id),
  CONSTRAINT fk_assignment_actor  FOREIGN KEY (assigned_by) REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who was counted. Rows are only added; a correction is a new row.
CREATE TABLE census_entries (
  entry_id     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  cycle_id     INT UNSIGNED NOT NULL,
  sequence_no  INT UNSIGNED NOT NULL,                   -- 1, 2, 3 ... within the cycle
  action       ENUM('included','additional_source','corrected','excluded') NOT NULL,
  resident_id  INT UNSIGNED NOT NULL,
  request_ref  VARCHAR(80)  CHARACTER SET ascii COLLATE ascii_bin NULL, -- the submission it came from
  visit_ref    VARCHAR(80)  CHARACTER SET ascii COLLATE ascii_bin NULL,
  period_id    INT UNSIGNED NULL,
  enumerated_on DATE        NULL,
  received_at  TIMESTAMP    NULL,
  effective_on DATE         NULL,                       -- resident here since
  purok_code   VARCHAR(8)   NULL,                       -- values on the reference date, never updated
  household_id INT UNSIGNED NULL,
  dwelling_id  INT UNSIGNED NULL,
  age_at_reference TINYINT UNSIGNED NULL,
  reason       VARCHAR(500) NOT NULL,
  recorded_by  INT UNSIGNED NOT NULL,
  recorded_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (entry_id),
  UNIQUE KEY uq_entry_sequence (cycle_id, sequence_no),
  UNIQUE KEY uq_entry_source (cycle_id, request_ref),   -- one submission is counted once
  KEY idx_entry_resident (resident_id, cycle_id),
  CONSTRAINT fk_entry_cycle     FOREIGN KEY (cycle_id)     REFERENCES census_cycles (cycle_id),
  CONSTRAINT fk_entry_resident  FOREIGN KEY (resident_id)  REFERENCES residents (resident_id),
  CONSTRAINT fk_entry_period    FOREIGN KEY (period_id)    REFERENCES census_periods (period_id),
  CONSTRAINT fk_entry_purok     FOREIGN KEY (purok_code)   REFERENCES puroks (purok_code),
  CONSTRAINT fk_entry_household FOREIGN KEY (household_id) REFERENCES households (household_id),
  CONSTRAINT fk_entry_dwelling  FOREIGN KEY (dwelling_id)  REFERENCES dwellings (dwelling_id),
  CONSTRAINT fk_entry_staff     FOREIGN KEY (recorded_by)  REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A finalized result = the entries and merges that existed at that moment.
CREATE TABLE census_versions (
  version_id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  cycle_id         INT UNSIGNED NOT NULL,
  version_no       SMALLINT UNSIGNED NOT NULL,
  reference_date   DATE         NOT NULL,
  through_sequence INT UNSIGNED NOT NULL,               -- last census_entries.sequence_no included
  through_merge    INT UNSIGNED NOT NULL,               -- last resident_merges.merge_id applied; 0 = none
  action           ENUM('finalization','correction') NOT NULL,
  reason           VARCHAR(500) NOT NULL,
  created_by       INT UNSIGNED NOT NULL,
  created_at       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (version_id),
  UNIQUE KEY uq_version_no (cycle_id, version_no),
  CONSTRAINT fk_version_cycle FOREIGN KEY (cycle_id)   REFERENCES census_cycles (cycle_id),
  CONSTRAINT fk_version_staff FOREIGN KEY (created_by) REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Steps of a cycle: opened, closed, finalized, reopened, archived.
CREATE TABLE census_events (
  census_event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  cycle_id     INT UNSIGNED NOT NULL,
  action       VARCHAR(40)  NOT NULL,
  from_status  VARCHAR(20)  NULL,
  to_status    VARCHAR(20)  NULL,
  channel      ENUM('public','internal') NULL,
  reason       VARCHAR(500) NULL,
  details      TEXT         NULL,                       -- JSON: earlier and new values
  staff_id     INT UNSIGNED NOT NULL,
  recorded_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (census_event_id),
  KEY idx_censusevent_cycle (cycle_id, census_event_id),
  CONSTRAINT fk_censusevent_cycle FOREIGN KEY (cycle_id) REFERENCES census_cycles (cycle_id),
  CONSTRAINT fk_censusevent_staff FOREIGN KEY (staff_id) REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- ============================================================
-- Seed: roles + core permissions + grants + bootstrap admin
-- Roles follow doc 07 (staff, barangay admin, system admin,
-- Secretary, official).
-- ============================================================
INSERT INTO roles (role_code, role_name, description) VALUES
  ('super_admin',     'Super Administrator',   'Full system control, grant management, audit access'),
  ('system_admin',    'System Administrator',  'Accounts, settings, schema migrations'),
  ('barangay_admin',  'Barangay Administrator','All modules within barangay policy'),
  ('secretary',       'Secretary',             'Verification, sensitive decisions, document issuance gates'),
  ('official',        'Barangay Official',     'Read access to reports and official projections'),
  ('staff',           'Staff',                 'Day-to-day records and intake operations');

INSERT INTO permissions (perm_code, description) VALUES
  ('resident.view',                'View resident records (non-sensitive fields)'),
  ('resident.view_sensitive',      'View sensitive resident data (separate gated table)'),
  ('resident.view_health',         'View resident health-related sensitive fields'),
  ('resident.view_minors',         'View and review records of minors and of people of unknown age'),
  ('resident.export_minors',       'Print or export records of minors'),
  ('resident.create',              'Register new residents'),
  ('resident.update',              'Edit resident records'),
  ('resident.delete',              'Soft-delete resident records'),
  ('household.manage',             'Create and edit households'),
  ('family.manage',                'Create and edit families'),
  ('property.manage',              'Manage property records'),
  ('business.manage',              'Manage business records'),
  ('business.verify',              'Verify business records and clearances'),
  ('lifeevent.manage',             'Record births, deaths, marriages and other life events'),
  ('submission.review',            'Review incoming census submissions'),
  ('submission.decide',            'Approve or reject submissions'),
  ('evidence.view',                'List and preview evidence files'),
  ('evidence.download',            'Download evidence files (audited)'),
  ('evidence.verify',              'Mark evidence as verified or rejected'),
  ('evidence.delete',              'Purge or archive evidence files'),
  ('document.request.view',        'View document requests'),
  ('document.approve',             'Approve or reject document requests'),
  ('document.pay',                 'Record document payments'),
  ('document.issue',               'Issue control numbers for released documents'),
  ('document.release',             'Release documents for pickup (final gate)'),
  ('document.requirements.manage', 'Manage per-document requirement sets'),
  ('blotter.record',               'Record blotter cases; see those recorded by or assigned to oneself'),
  ('blotter.view',                 'See all ordinary blotter cases'),
  ('blotter.manage',               'Assign, mediate, refer and close blotter cases'),
  ('blotter.confidential',         'See confidential blotter cases'),
  ('census.manage',                'Create and operate census cycles'),
  ('census.finalize',              'Finalize census cycles (locks snapshots)'),
  ('migration.stage',              'Stage legacy data import batches'),
  ('migration.approve',            'Approve staged migration batches'),
  ('migration.import',             'Execute approved migration batches'),
  ('report.view',                  'View reports and dashboards'),
  ('report.export',                'Export reports (CSV/PDF)'),
  ('audit.view',                   'View the audit trail'),
  ('audit.view_detail',            'View audit detail and run chain verification'),
  ('user.manage',                  'Create and manage staff accounts'),
  ('role.grant',                   'Assign roles to staff'),
  ('settings.manage',              'Change system settings'),
  ('staff.password.rotate',        'Rotate own password');

-- super_admin: everything
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id FROM roles r CROSS JOIN permissions p WHERE r.role_code='super_admin';

-- system_admin: user/role/settings/audit + report
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id FROM roles r JOIN permissions p
  ON p.perm_code IN ('user.manage','role.grant','settings.manage','audit.view','audit.view_detail','report.view')
WHERE r.role_code='system_admin';

-- barangay_admin: everything except settings (accounts only below its own role,
-- see app/Models/User.php)
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id FROM roles r JOIN permissions p
  ON p.perm_code <> 'settings.manage'
WHERE r.role_code='barangay_admin';

-- secretary: verification/decisions/sensitive views/issuance
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id FROM roles r JOIN permissions p
  ON p.perm_code IN ('resident.view','resident.view_sensitive','resident.view_health','resident.view_minors','resident.update',
                     'submission.review','submission.decide','evidence.view','evidence.verify',
                     'document.request.view','document.approve','document.pay','document.issue','document.release',
                     'blotter.record','blotter.view','blotter.manage','blotter.confidential',
                     'census.manage','report.view','audit.view')
WHERE r.role_code='secretary';

-- official: read-only reports
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id FROM roles r JOIN permissions p
  ON p.perm_code IN ('report.view','resident.view')
WHERE r.role_code='official';

-- staff: records + intake + evidence handling
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id FROM roles r JOIN permissions p
  ON p.perm_code IN ('resident.view','resident.create','resident.update','household.manage',
                     'family.manage','property.manage','business.manage','lifeevent.manage',
                     'submission.review','evidence.view','evidence.download',
                     'document.request.view','document.pay','blotter.record','report.view','staff.password.rotate')
WHERE r.role_code='staff';

-- Bootstrap admin — password is 'ChangeMe#2026'; account_status='inactive' and
-- must_rotate=1 mean it CANNOT be used until an administrator activates it and
-- sets a new password (see scripts/create_admin.php). This is deliberate:
-- no default active account ships with the schema.
INSERT INTO staff_accounts (username, email, password_hash, full_name, account_status, must_rotate, password_set_at)
VALUES ('admin', NULL,
  '$2y$10$Y0b8Yv0mQ6ZqzV1sDq0A4.mL0BCU7Cw0W7sBz6mU3x5j1Vv1Yz3Xe',
  'System Administrator', 'inactive', 1, NULL);

INSERT INTO staff_roles (staff_id, role_id)
SELECT s.staff_id, r.role_id FROM staff_accounts s, roles r
WHERE s.username='admin' AND r.role_code='super_admin';

-- ============================================================
-- PORTABILITY NOTES FOR CLOUD MIGRATION
-- 1. Export: mysqldump --single-transaction --routines --triggers bims > bims.sql
-- 2. Import into any MySQL-compatible host (RDS, Cloud SQL, Azure Database
--    for MySQL, cPanel/Cloudways MySQL). NOT directly into Supabase (Postgres)
--    or Firebase (NoSQL) — convert first if those providers are chosen.
-- 3. utf8mb4_unicode_ci works on both MySQL and MariaDB; do not change to
--    utf8mb4_0900_ai_ci (MySQL 8 only) — it breaks MariaDB/XAMPP restores.
-- 4. Audit-log integrity: after import, verify hash chain with
--    scripts/verify_audit_chain.php.
-- ============================================================
