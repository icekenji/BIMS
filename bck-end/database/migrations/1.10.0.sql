-- ============================================================
-- BIMS 1.9.0 to 1.10.0: two-step sign-in with an authenticator app.
-- Apply with: php scripts/migrate.php --apply
-- It only adds. Everyone is asked to connect an app at the next sign-in.
-- ============================================================
SET NAMES utf8mb4;

ALTER TABLE staff_sessions
  ADD COLUMN two_step_at TIMESTAMP NULL AFTER revoked_at; -- when the code was given; empty = not yet

-- Two-step sign-in (Security\TwoStep): the authenticator app of each account.
CREATE TABLE staff_two_step (
  staff_id      INT UNSIGNED    NOT NULL,
  secret_sealed VARCHAR(255)    NOT NULL,                -- encrypted key shared with the app
  confirmed_at  TIMESTAMP       NULL,                    -- empty = no app connected yet
  last_step     BIGINT UNSIGNED NOT NULL DEFAULT 0,      -- newest code used, so none works twice
  created_at    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (staff_id),
  CONSTRAINT fk_twostep_staff FOREIGN KEY (staff_id) REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE staff_backup_codes (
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
CREATE TABLE staff_trusted_browsers (
  token_hash  CHAR(64)     CHARACTER SET ascii COLLATE ascii_bin NOT NULL, -- of the cookie
  staff_id    INT UNSIGNED NOT NULL,
  user_agent  VARCHAR(255) NULL,
  verified_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revoked_at  TIMESTAMP    NULL,
  PRIMARY KEY (token_hash),
  KEY idx_trusted_staff (staff_id),
  CONSTRAINT fk_trusted_staff FOREIGN KEY (staff_id) REFERENCES staff_accounts (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO schema_migrations (version) VALUES ('1.10.0');
