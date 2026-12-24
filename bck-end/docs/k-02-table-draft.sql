-- ============================================================
-- DRAFT (K-02), kept for the review. Built on 24 December 2026, with small changes,
-- as database/migrations/1.9.0.sql. NOT a migration: do not import this file. The reasons for each table are in k-02-table-plan.md.
--
-- After approval it is split into database/migrations files, one per stage.
--
-- Used in every table:
--   *_ref      the ID shown on the pages, for example HH-SD-...
--   revision   goes up with every change, so an outdated save is refused
--   current_*  filled in by the database. It is empty for ended rows, so the
--              UNIQUE key next to it applies to current rows only
--   *_sealed   restricted answers, encrypted by FieldVault
-- ============================================================
SET NAMES utf8mb4;

-- The old versions of these tables were never used. The real migration must
-- stop if any of them holds a row.
DROP TABLE census_records, census_cycles, life_events, family_members, families,
           household_members, households, properties;

-- ------------------------------------------------------------
-- Stage 1: households, families, dwellings, occupancy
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
  programs_sealed  TEXT         NULL,                   -- 4Ps, IPs, household income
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
-- Stage 2: life events. Created before the history tables below, because
-- those name the event that ended a membership.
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
-- Stage 1, continued: the dated history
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
-- Stage 3: Census
-- ------------------------------------------------------------
CREATE TABLE census_cycles (
  cycle_id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  cycle_year     SMALLINT UNSIGNED NOT NULL,
  reference_date DATE         NOT NULL,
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
  CONSTRAINT ck_cycle_year CHECK (cycle_year BETWEEN 2000 AND 2100)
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
  staff_id        INT UNSIGNED NOT NULL,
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

-- ------------------------------------------------------------
-- Shared by all stages: a save that is sent twice is carried out once
-- ------------------------------------------------------------
CREATE TABLE idempotency_keys (
  staff_id      INT UNSIGNED NOT NULL,
  request_key   CHAR(36)     CHARACTER SET ascii COLLATE ascii_bin NOT NULL, -- made by the page for each action
  action        VARCHAR(80)  NOT NULL,
  request_hash  CHAR(64)     CHARACTER SET ascii COLLATE ascii_bin NOT NULL, -- same key with other content is refused
  result_ref    VARCHAR(80)  NULL,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (staff_id, request_key),
  KEY idx_idempotency_age (created_at),
  CONSTRAINT fk_idempotency_staff FOREIGN KEY (staff_id) REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
