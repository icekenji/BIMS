# BIMS Backend — System Audit

**BIMS** (Barangay Information Management System) — security-hardened, portable
PHP backend. This document is the audit record: what the system is, what
security controls it enforces, how to install it on XAMPP (demo) and on a
cloud host (production), and how to verify it after any change.

> Target reader: the barangay system analyst / auditor running an independent
> review. Each section is written to be checked off, not just read.

---

## 1. Scope and threat model

**In scope**

- A single barangay's records: residents, households, families, properties,
  businesses, life events, submissions, documents, evidence files, census
  snapshots, and the staff that manages them.
- The API surface under `public/index.php` (JSON, Bearer/CSRF-authenticated).
- The MySQL/MariaDB database (two importable `.sql` files).

**Out of scope**

- Multi-tenant / SaaS. One barangay, one database, one deployment.
- The React frontend (shipped separately, frozen in the handoff folder).
- Physical access to the server.

**Primary threats the design answers for**

| Threat | Control | § |
|---|---|---|
| Credential stuffing / brute-force login | DB-backed rate limiting, HMAC-hashed IPs, 429 + Retry-After | 4.2 |
| Sensitive PII leakage | Sensitive columns in a separate table; gated by `resident.view_sensitive`; audit-logged on view | 4.4 |
| Document/evidence tampering or unauthorized access | Files stored **outside the web root** with random 128-bit names; served only through authorized, logged endpoints; traversal-guarded | 4.3 |
| Credential/PIN enumeration | Public request refs are 24-char (128-bit) high-entropy; sequential control numbers are only issued after all release gates pass | 4.5 |
| Audit-log tampering | Append-only, hash-chained log (prev_hash / row_hash) with a CLI + health deep-check | 4.6 |
| Session hijacking / fixation | Hardened `BIMSSID` cookie (HttpOnly, SameSite=Lax, optional Secure), server-side session registry with idle timeout | 4.1 |
| Mass-assignment / injection | Hand-rolled request layer + prepared statements only (PDO, `ATTR_EMULATE_PREPARES=false`); explicit field allow-lists | 4.7 |
| Uploaded-file webshell | `finfo` MIME sniffing + magic-byte re-check + extension block-list + storage outside docroot + `.htaccess` deny | 4.3 |
| Default-credential exposure | Bootstrap admin ships **inactive** with `must_rotate=1`; must be activated by the CLI script | 4.8 |
| Cross-origin request forgery | CSRF synchronizer (`hash_equals`), excluded only for the credential-submitting login endpoint | 4.9 |
| Information disclosure via errors | Uniform 401 on auth failure, neutral 404 (no record-existence disclosure), 500 with generic message | 4.10 |

---

## 2. Architecture

```
bck-end/
├── autoload.php            # PSR-4-lite autoloader for the Bims\ tree (no Composer)
├── .env.example            # configuration template (copy to .env; never commit .env)
├── config/
│   └── config.php          # Bims\Config\Config — env loader + typed accessors
├── app/
│   ├── Core/               # Request, Response, Router, Database, SessionManager
│   ├── Security/           # AuthManager, RBAC, RateLimiter, CSRF, Validator,
│   │                       #   FileGuard, SecurityHeaders, Crypto, SessionGuard
│   ├── Models/             # DocumentRequest, AuditLog (+ domain mappers)
│   ├── Controllers/        # AuthController, ResidentController,
│   │                       #   DocumentRequestController, HealthController
│   └── Health/             # HealthController
├── public/
│   ├── index.php           # front controller: boots config, headers, session, router
│   └── .htaccess          # routes everything to index.php; denies dotfiles
├── storage/
│   ├── uploads/           # evidence files — OUTSIDE the web root (.htaccess deny)
│   └── logs/              # app/audit logs (.htaccess deny)
├── database/
│   ├── bims_schema.sql     # part 1: core + RBAC + residents + submission
│   └── bims_schema_part2.sql # part 2: evidence, census, documents, audit
└── scripts/
    ├── create_admin.php           # CLI: activate the shipped admin account
    └── verify_audit_chain.php     # CLI: verify the hash-chained audit log
```

**Request flow**

1. Apache `mod_rewrite` → `public/index.php` (the only entry point; no other PHP is reachable from the web root).
2. `index.php` loads config → sends security headers → boots the session → builds the `Router`.
3. CSRF check on all mutating verbs except the login endpoint.
4. Router dispatches to a controller. Controllers call Security services, which call `Database` (PDO prepared statements only).
5. Every state change writes a `request_status_history` and/or `audit_log` row.

**Shared staff data**

- All staff pages work on one set of records in `shared_records` (one row per
  item), through `GET /api/shared/state` and `POST /api/shared/changes`.
  `app/Models/SharedState.php` lists the collections and who may read or write
  each one; the browser's own checks are only for convenience.
- A save names the revision it started from. If someone else saved first, the
  server refuses it and the page repeats the action on the newest data.
- Restricted answers (health, disability, religion, income, ID numbers ...) are
  encrypted by `FieldVault` with a key from `APP_KEY`, and opened only for staff
  holding `resident.view_sensitive` / `resident.view_health`.
  **Losing `APP_KEY` makes them unreadable: back it up with the database.**
- Saving a resident record also updates the `residents` table.
- Residents' registrations and document requests enter through
  `/api/public/registrations` and `/api/public/documents`. They can only add a
  pending submission, check its status, and answer a correction
  request after giving the PIN.
- Staff accounts are managed on the Users & Permissions page (`/api/staff`,
  rules in `app/Models/User.php`). Passwords given to staff are temporary and
  must be replaced at the first sign-in. `scripts/create_staff.php` does the
  same from the command line.
**Files from residents**

- Registrations and document requests can carry JPG, PNG or PDF files. They are
  stored in `storage/uploads` with an `evidence_files` row (`EvidenceFile`), and
  the shared record keeps only the name, type, size and file number.
- Registration files are opened through `/api/submissions/{id}/files/{document}`
  by staff who may decide on submissions. Every opening is logged. Saves that
  add, swap or remove a resident's file are refused.
- Limits per registration: 15 files, 12 MB together, 5 MB per PDF. Pictures are
  made smaller in the browser, which also removes location data.

**Minors**

- `MinorGuard` keeps minors and people of unknown age unidentifiable for staff
  without `resident.view_minors`, in every list, record, document and file. They
  receive purok, sex, birth year and status only, which keeps reports right.
- Residents are added and changed only through `SharedState`; `/api/residents`
  is read only.
- `RecordRules` checks every staff save as a whole before it is kept: who may
  approve what, households, life events, Census and merges. It mirrors the rules
  in `resident-workflow.js`; change both together.
- `RecordTables` then copies households, families, dwellings, life events, merges
  and the Census into their own tables, in the same save. The database checks the
  links there. `php scripts/check_record_tables.php` compares both copies.
- `NameGuard` gives accounts that only read reports (Officials) what the reports
  count, without names, contacts, addresses or birth dates.

**Two-step sign-in**

- After the password, staff give a code from an authenticator app (`TwoStep`).
  Until then a session has no permissions. The browser is then trusted for
  `TWO_STEP_HOURS` (12).
- New backup codes: Settings, Backup codes. A restore keeps the codes, phone and
  password of the person who restores; others get back those of the backup.
- Lost phone: a backup code, or Reset two-step on the Users page. If the last
  super administrator is locked out: `php scripts/reset_two_step.php admin`.
- The computer and the phones need the right time; one step (30 s) off is accepted.

**Excel form for imports**

- `public/app/BIMS-Import-Template.xlsx`, linked on the Record Migration page. After
  changing the puroks or the accepted answers: `php scripts/make_import_template.php`.

**Undoing an import**

- Undo import on the Record Migration page takes back one file (`ImportUndo`): open
  and linked rows are closed, and residents it created are archived if nobody
  changed or used them since. Other rows stay, with the reason. Nothing is erased.

**Virus scan of uploads**

- Every uploaded file is checked before it is kept (`VirusScan`): by Windows
  Defender on Windows, by ClamAV on Linux (`apt install clamav-daemon`, then
  `VIRUS_SCAN=clamav` in `.env`). If the scanner does not work, files are refused.
- Check it: `php scripts/check_virus_scan.php --virus` uses a harmless test file.

**Speed**

- The two large answers of a page are kept in `storage/cache`, encrypted, until
  something is saved (`AnswerCache`). The folder can be emptied at any time.
- A page gets the residents and shared records in two compressed requests, and
  copies only the collections it uses (`lazyCopy` in `bims-live.js`).
- For thousands of residents PHP needs `memory_limit` 256M or more. Turn on
  Apache's `deflate` and `filter` modules so that scripts are compressed too.

**Audit log and system status on screen**

- Audit Logs shows the protected `audit_log` (`AuditView`), and can verify that
  no entry was changed. Reasons that may be about residents are shown only to
  readers who may also see minors.
- A failed sign-in keeps the typed username only if that account exists, because
  people sometimes type a password there.
- System Status shows live checks from `SystemStatus`: database version, backups,
  errors, disk space and security settings. Add new checks there.

**Errors**

- Every server error is written to `storage/logs/bims-YYYY-MM.log` without
  submitted values. The page shows a reference that finds the entry.

**Backups**

- `php scripts/backup.php` saves the database and uploaded files as one
  encrypted ZIP in `storage/backups`, checks it, and copies it to
  `BACKUP_COPY_DIR`. The System Status page has a Back up now button and the
  choice of automatic backups. For those, run `scripts/install_backup_task.ps1`
  once on the server (cron on Linux; see that file).
  `storage/backups/status.json` shows the last success and failure.
- A super administrator can restore a backup on the System Status page
  (`app/Backup/Restore.php`). It runs `restore_backup.php`, closes the site
  meanwhile, updates an older database, and goes back if a step fails.
- `php scripts/restore_backup.php --check` proves the newest backup restores,
  in a temporary database. Do this every month.
- **The password of every backup is `APP_KEY`**, which is deliberately not in
  the backup. Keep a copy of it away from this computer.
- After losing the computer: install XAMPP and this folder, copy `.env.example`
  to `.env`, put the original `APP_KEY` in it, start MySQL, then run
  `php scripts/restore_backup.php --replace <file>`.

**Changing the database**

- Never edit an applied file in `database/migrations`. Add a new file named after
  the next version, make the same change in the two schema files, and update
  `docs/database-diagram.md`.
- `php scripts/migrate.php` shows what is waiting; `--apply` makes a backup and
  applies it. It stops if an applied file was edited (SHA-256, line endings ignored).
- A migration that stops halfway may leave part of its change: restore the backup.

**Database accounts**

- `php scripts/setup_database_users.php` creates `bims_app` for the website and
  `bims_maintenance` for the migration, backup and restore scripts, and saves both
  in `.env`. Rules: `app/Core/DatabaseUsers.php`.
- `bims_app` cannot change the structure, and can add to the logs but not edit or
  erase them. Code that needs to delete rows from another table needs a rule there.

**No outside websites**

- Fonts, icons, charts and the PDF tool are in `public/app/assets/fonts` and
  `assets/vendor`, with their licenses. Pages must not load anything from other
  sites, so they work without the internet.

**Official documents**

- Printed documents are marked DRAFT until their type is saved with the policy
  approval status "Approved policy recorded" (Documents → Document
  configurations). Requests keep the configuration they were made with.

**Outside the web root**

- `docs/` has the frontend's own notes; `dev/` has the old API console, the
  test sign-in page and scripts of pages that are no longer used. Neither may be moved into `public/`.

**Blotter**

- Kept in its own tables and API (`/api/blotter`), apart from the shared staff
  data, because every page loads that. Rules: `app/Models/BlotterCase.php`.
- Names, contacts, statements and notes are encrypted. Opening or printing a
  case is written to the audit log.
- Staff see only the cases they recorded or were assigned; `blotter.view` opens
  all ordinary cases. Cases of violence against women or children, child
  protection cases and cases involving minors need `blotter.confidential`; the
  first two cannot be mediated.
- Never shown on resident profiles and never used for clearances.

**Namespaces** (autoloader, hand-rolled — no Composer dependency, so a bare LAMP host works out of the box):

`Bims\Core`, `Bims\Security`, `Bims\Models`, `Bims\Controllers`, `Bims\Health`, `Bims\Config`.

---

## 3. Data model

Diagram, and which tables are really in use: `docs/database-diagram.md`.

Two import files, in order, into a database named `bims`:

**Part 1 (`bims_schema.sql`)** — `schema_migrations`, `settings`, `puroks`,
RBAC (`roles`, `permissions`, `role_permissions`), `staff_accounts`,
`staff_roles`, `staff_sessions`, `login_attempts`, `residents`,
`residents_sensitive`, `households`, `household_members`, `families`,
`family_members`, `properties`, `businesses`, `life_events`, `submissions`,
`submission_members`, `review_decisions`.

**Part 2 (`bims_schema_part2.sql`)** — `evidence_files`,
`evidence_access_log`, `census_cycles`, `census_records`, `migration_batches`,
`migration_rows`, `document_types`, `document_requirements`,
`document_requests`, `request_status_history`,
`access_attempts`, `audit_log`, plus the roles/permissions/grants seed and the
**inactive bootstrap admin**.

**Portability choices (why this moves from XAMPP to a cloud host cleanly)**

- InnoDB + `utf8mb4` / `utf8mb4_unicode_ci` (never the MySQL-8-only `utf8mb4_0900_ai_ci`, which would break MariaDB on XAMPP and on the majority of cloud LAMP hosts).
- No stored procedures, no triggers, no engine-specific types. JSON columns are `LONGTEXT`, validated in the application layer — so the schema is identical whether the server is MariaDB 10.x (XAMPP) or MySQL 8 (cloud).
- The DSN in `config.php` is `mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4`. On XAMPP that's `127.0.0.1:3306`; on a cloud host it's whatever the provider gives you (or a Unix socket by changing the driver string) — one line in `.env`.
- **Migration path:** `mysqldump bims > bims.sql` on XAMPP → import into the cloud database. No schema conversion needed. (Supabase/Postgres and Firebase/NoSQL are *not* drop-in targets; the design deliberately stays on the MySQL family for this reason.)

**Key invariants**

- `residents_sensitive` holds the sensitive PII (national ID, health records, etc.) in a table **separate** from `residents`. Staff without `resident.view_sensitive` can never query it; a view is audit-logged with the actor's hashed IP.
- **Document requests** — one record each, in the shared `documents` collection, for online and walk-in requests alike. `app/Models/DocumentRecord.php` checks every step: who may take it, from which status, what it may change, verified requirements, full payment or exemption before release, and the next control number (`BC-2026-000001`, per type and year).
- `document_requests`, `request_status_history` and `evidence_files` — kept up to date from that record in the same transaction, for queries and unique control numbers. Never write to them directly.
- `audit_log` — append-only hash chain (§4.6).
- `staff_accounts.must_rotate` — when `1`, the session is server-side restricted to `staff.password.rotate` and `logout` only.

---

## 4. Security controls (audit checklist)

Each item: **what to verify** and **where**. Tick during review.

### 4.1 Sessions
- [ ] Cookie `BIMSSID` is `HttpOnly` and `SameSite=Lax`; `Secure` flag on when `SESSION_SECURE_COOKIES=true` (required for any HTTPS cloud deploy). → `app/Security/SessionManager.php` / `config.php`
- [ ] Idle timeout enforced server-side via the `staff_sessions` registry (`expires_at`), independent of PHP session persistence. → `auth_manager` + schema

### 4.2 Rate limiting / brute-force
- [ ] Login failures recorded per **HMAC-hash of the client IP** (never the raw IP stored) in `login_attempts` / `access_attempts`. → `app/Security/RateLimiter.php::hashIp`
- [ ] Failures count per account **and** address; an account is never locked by failed guesses, so nobody can shut out its owner. The database clock measures the window.
- [ ] Thresholds from env: `AUTH_MAX_ATTEMPTS` (default 5) within `AUTH_LOCKOUT_MINUTES` (default 15) → HTTP 429 with a real `Retry-After` integer. → `AuthController::login`
- [ ] Public request-status lookups throttled separately (`RateLimiter::accessBlocked`, 10-min window). → `DocumentRequestController::publicStatus`

### 4.3 File / evidence integrity
- [ ] Evidence bytes live in `storage/uploads/` **outside the document root**; `storage/uploads/.htaccess` denies all access as defense-in-depth (misconfigured docroot can't reach them).
- [ ] `FileGuard::store` rejects on: size limit, script-extension lookalikes, client-MIME spoofing (uses `finfo` magic sniffing, not the client-supplied MIME), magic-byte mismatch, and double-extensions. Stored under a random 128-bit name; original name is DB metadata only.
- [ ] `FileGuard::resolve` (used by download endpoints) runs a `realpath` + prefix check so `../` traversal returns `null`.
- [ ] `ANTIVIRUS HOOK` in `FileGuard::store` is a marked integration point — enable ClamAV before the cloud phase. **(Known limitation, §6.)**

### 4.4 PII / sensitive-data gating
- [ ] Sensitive fields served **only** when the staff session carries `resident.view_sensitive`; the view is audit-logged with the actor's hashed IP. → `ResidentController::show`
- [ ] Public endpoints (`document_types`, request status) never include PII.

### 4.5 Document requests
- [ ] Every step goes through `DocumentRecord::checkAction`; a refused step changes nothing.
- [ ] A control number is issued once, inside the same transaction, after approval and issuance requirements are verified.
- [ ] Tracking PINs exist only as hashes (`shared_records.secret_hash`); resetting one ends earlier private sessions.

### 4.6 Audit integrity
- [ ] `audit_log` rows are hash-chained with a key derived from `APP_KEY`, covering every column including the actor and the time. Any edit/insert/delete breaks the chain, and `settings('audit.chain_head')` reveals removal of the newest rows. **Changing `APP_KEY` makes existing rows unverifiable: back it up.** Rows with `hash_version = 1` predate 1.1.0 and do not protect actor or time.
- [ ] Verify with `php scripts/verify_audit_chain.php` (exit 0 = intact), or `GET /api/health?deep=1` (admin only). → `AuditLog::verify`, `HealthController::status`
- [ ] Corrections are new rows (`decision='reversal'`), never in-place edits.

### 4.7 Injection / mass-assignment
- [ ] All SQL is prepared via `Database::run/one/all/insert/transaction` (PDO, real prepares). Search the tree for string-built SQL with `?` — there is none; `$_GET`/`$_POST` are only read through `Request` accessors.
- [ ] Controllers write explicit column allow-lists; user input is never interpolated into the SQL text.

### 4.8 Default credentials
- [ ] The seeded `admin` row is `account_status='inactive'`, `must_rotate=1`, with a placeholder password. It **cannot log in** until `scripts/create_admin.php` runs. → `bims_schema_part2.sql` seed + `scripts/create_admin.php`
- [ ] `create_admin.php` enforces a ≥12-char mixed-class password, uses Argon2id (or bcrypt), and logs the activation to the audit chain.

### 4.9 CSRF
- [ ] Synchronizer token (`CSRF::token`) required on POST/PUT/PATCH/DELETE. Login is exempt (it's the credential endpoint, and the session cookie is not yet established). → `public/index.php`, `app/Security/CSRF.php`
- [ ] Token validated with `hash_equals` (timing-safe).

### 4.10 Error handling / disclosure
- [ ] Uniform 401 on bad credentials (no user-vs-password distinction → no enumeration). Neutral 404 on missing records. 500 with a generic message; the exception is logged, not echoed. → `Response::serverError`
- [ ] `SecurityHeaders` sends CSP `default-src 'none'`, X-Frame-Options, X-Content-Type-Options, Referrer-Policy, HSTS (on HTTPS).

---

## 5. Installation

### 5.1 XAMPP (demo)

1. Start Apache and MariaDB from the XAMPP Control Panel.
2. Create the database: in phpMyAdmin (or `mysql -u root`), run
   `CREATE DATABASE bims CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;`
3. Import, **in order**, into `bims`:
   - `database/bims_schema.sql`
   - `database/bims_schema_part2.sql`
   Upgrading an existing database? Do not import them again. Finish step 5,
   then run `php scripts/migrate.php --apply`.
4. Point Apache's document root (or a vhost) at `bck-end/public`.
5. Copy the config and set the key:
   ```
   copy .env.example .env
   # generate a 32-byte key, paste into APP_KEY in .env:
   php -r "echo base64_encode(random_bytes(32));"
   ```
   XAMPP defaults: `DB_HOST=127.0.0.1`, `DB_USER=root`, `DB_PASS=` (empty).
   `SESSION_SECURE_COOKIES=false` is correct for the local demo (no TLS yet).
   Then record the migration checksums, and give the website its own limited
   database account:
   ```
   php scripts/migrate.php --apply
   php scripts/setup_database_users.php
   ```
6. Activate the admin account (replaces the inactive placeholder):
   ```
   php scripts/create_admin.php admin
   ```
   Log in at `/api/auth/login`; the account's `must_rotate` is cleared by the script,
   so it is immediately usable.
7. Confirm health: `GET /api/health` (liveness) and `?deep=1` (audit chain).

### 5.2 Cloud LAMP host (production, after barangay approval)

1. Provision a MySQL-family host (MySQL 8 or MariaDB 10.x/11). **Do not** use
   Postgres-only or NoSQL-only products without a migration project.
2. **Migrate data** from the demo by dumping it:
   ```
   mysqldump --routines --triggers bims > bims_export.sql
   ```
   Import `bims_export.sql` into the new database. Schema needs no conversion
   (see §3 portability notes).
3. Place the code so only `public/` is the document root; `storage/` and
   `database/` must be **outside** it.
4. Configure `.env` (or your secrets manager / real environment variables,
   which override the file) with the cloud DSN. Set:
   - `SESSION_SECURE_COOKIES=true`
   - `APP_ENV=production`
   - a fresh `APP_KEY`
5. Terminate TLS in front of Apache; HSTS is then sent by `SecurityHeaders`.
6. Re-verify: `php scripts/verify_audit_chain.php` against the production DB,
   and confirm `GET /api/health?deep=1` returns 200.
7. **Before enabling uploads**, wire ClamAV into the `ANTIVIRUS HOOK` in
   `FileGuard` (§4.3).

---

## 6. Known limitations & follow-ups

1. **Antivirus not yet integrated.** `FileGuard` has a marked hook; ClamAV must
   be installed and called before the cloud phase. (Demo: acceptable, no public
   uploads exposed.)
2. **Hand-rolled autoloader / no Composer.** Chosen for XAMPP + bare-cloud
   portability. If the cloud host allows Composer, dependencies can be
   formalized; nothing here is a hard blocker.
3. **No PHPUnit suite in this deliverable.** `scripts/demo_smoke_test.php`
   verifies the XAMPP configuration, database schema, public path handling and
   audit chain; a PHPUnit pass is recommended for the cloud phase.
4. **Census `census_records` and `issue_snapshot` JSON** are app-layer
   validated (`LONGTEXT`), not DB-validated JSON. Correct on both engines, but
   a malformed write is caught at read time — add a DB-level check only if a
   future engine supports `JSON` type uniformly.
5. **Raw `$_SERVER['REMOTE_ADDR']`** is the IP source. If this sits behind a
   reverse proxy / LB in production, replace with the trusted `X-Forwarded-For`
   (validate the proxy first). `Request::clientIp()` is the single place to do it.
6. **Bootstrap admin password** is a documented placeholder; it must not be
   used after `create_admin.php`. Rotate again if the account has been exposed.

---

## 7. Verification checklist (run at every change)

- [ ] `php -l` on every file you touched.
- [ ] `powershell -ExecutionPolicy Bypass -File tests\run.ps1` â†’ 0 failed. It uses its own
      temporary database, never the real one.
- [ ] `GET /api/health` → 200 (DB liveness).
- [ ] `GET /api/health?deep=1` → 200 (audit chain intact).
- [ ] `php scripts/verify_audit_chain.php` → exit 0.
- [ ] No user input reaches SQL except through `Database::*` prepared statements.
- [ ] Any new endpoint with a state change writes an `audit_log` row.
- [ ] `.env` is not committed; `APP_KEY` is real (not the placeholder).
- [ ] Sensitive PII endpoints are permission-gated and audit-logged.

*End of audit document. Generated for the BIMS backend; re-run the §7 checklist
after any code or schema change before re-issuing this file.*
