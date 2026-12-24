# Database diagram

Version 1.10.0. This shows the database **as it is now**, not a final design.

- The diagrams show only the key columns: PK = primary key, FK = link to another
  table, UK = must be unique. All columns are in `database/bims_schema.sql` and
  `database/bims_schema_part2.sql`.
- A table drawn without columns belongs to another diagram.

## Where each kind of record is kept

| Records | Kept in |
|---|---|
| Staff accounts, roles, sessions, two-step sign-in | their own tables |
| Blotter cases | `blotter_cases`, `blotter_parties`, `blotter_events` |
| Residents | `shared_records`, with the main details copied to `residents` |
| Document requests and files | `shared_records`, with the main details copied to `document_requests`, `request_status_history`, `evidence_files` |
| Registrations and updates waiting for review | `shared_records` only |
| Households, families, dwellings, occupancy, life events, Census, merges | `shared_records`, copied to their own tables in the same save by `RecordTables` |
| Businesses, old-record imports | `shared_records` only |

`shared_records` holds one JSON text per item, found by `collection` and
`record_key`. The database cannot check links inside that text. Where a record is
also copied to its own table, the database checks it there, and a refused row
cancels the whole save. `php scripts/check_record_tables.php` confirms that both
copies match.

## Not finished (task K-02)

- The pages still read `shared_records`. Reading from the tables, page by page,
  and then removing the copy comes with K-04 to K-08.
- The tables under "Not in use yet" exist, but no program code writes to them.

Older databases can also have `workspace_state`, `public_workspace_state` and
`request_credentials`, left from before 1.4.0. Nothing uses them.

## Tables without links

| Table | Purpose |
|---|---|
| `shared_records` | Shared staff data, one item per row |
| `settings` | Settings, the shared revision number and the head of the audit chain |
| `audit_log` | Protected log. `actor_staff_id` is deliberately not a link |
| `login_attempts`, `access_attempts` | Limits on wrong passwords and PINs |
| `schema_migrations` | Applied versions and their checksums |

## In use: staff accounts and access

```mermaid
erDiagram
  permissions ||--o{ role_permissions : "permission_id"
  roles ||--o{ role_permissions : "role_id"
  staff_accounts ||--o{ staff_backup_codes : "staff_id"
  roles ||--o{ staff_roles : "role_id"
  staff_accounts ||--o{ staff_roles : "staff_id"
  staff_accounts ||--o{ staff_sessions : "staff_id"
  staff_accounts ||--o{ staff_trusted_browsers : "staff_id"
  staff_accounts ||--o{ staff_two_step : "staff_id"
  staff_accounts {
    int staff_id PK
    varchar username UK
    varchar email UK
  }
  staff_roles {
    int staff_id PK, FK
    smallint role_id PK, FK
  }
  roles {
    smallint role_id PK
    varchar role_code UK
  }
  role_permissions {
    smallint role_id PK, FK
    smallint permission_id PK, FK
  }
  permissions {
    smallint permission_id PK
    varchar perm_code UK
  }
  staff_sessions {
    char session_id PK
    int staff_id FK
  }
  staff_two_step {
    int staff_id PK, FK
  }
  staff_backup_codes {
    int code_id PK
    int staff_id FK
  }
  staff_trusted_browsers {
    char token_hash PK
    int staff_id FK
  }
```

## In use: residents, document requests and files

```mermaid
erDiagram
  residents |o--o{ document_requests : "applicant_resident_id"
  document_types ||--o{ document_requests : "doc_type_id"
  staff_accounts |o--o{ document_requests : "issued_by, payment_recorded_by, released_by"
  document_requirements |o--o{ document_requests : "requirement_set_id"
  evidence_files ||--o{ evidence_access_log : "evidence_id"
  staff_accounts |o--o{ evidence_access_log : "staff_id"
  staff_accounts |o--o{ evidence_files : "verified_by"
  staff_accounts |o--o{ request_status_history : "changed_by"
  document_requests ||--o{ request_status_history : "request_id"
  puroks |o--o{ residents : "purok_code"
  puroks {
    varchar purok_code PK
  }
  residents {
    int resident_id PK
    varchar resident_ref UK
    varchar purok_code FK
  }
  document_types {
    smallint doc_type_id PK
    varchar type_code UK
  }
  document_requests {
    bigint request_id PK
    char request_ref UK
    varchar shared_key UK
    smallint doc_type_id FK
    int requirement_set_id FK
    int applicant_resident_id FK
    varchar control_number UK
    int issued_by FK
    int payment_recorded_by FK
    int released_by FK
  }
  request_status_history {
    bigint history_id PK
    bigint request_id FK
    int changed_by FK
  }
  evidence_files {
    bigint evidence_id PK
    int verified_by FK
  }
  evidence_access_log {
    bigint access_id PK
    bigint evidence_id FK
    int staff_id FK
  }
```

## In use: blotter

```mermaid
erDiagram
  staff_accounts ||--o{ blotter_cases : "assigned_to, recorded_by"
  puroks |o--o{ blotter_cases : "purok_code"
  blotter_cases ||--o{ blotter_events : "case_id"
  staff_accounts ||--o{ blotter_events : "staff_id"
  blotter_cases ||--o{ blotter_parties : "case_id"
  residents |o--o{ blotter_parties : "resident_id"
  blotter_cases {
    int case_id PK
    varchar case_no UK
    varchar purok_code FK
    int assigned_to FK
    int recorded_by FK
  }
  blotter_parties {
    int party_id PK
    int case_id FK
    int resident_id FK
  }
  blotter_events {
    int event_id PK
    int case_id FK
    int staff_id FK
  }
```

## In use: households, families and dwellings

```mermaid
erDiagram
  evidence_files |o--o{ dwellings : "photo_evidence_id"
  puroks ||--o{ dwellings : "purok_code"
  households ||--o{ families : "household_id"
  life_events |o--o{ family_members : "ended_by_event"
  families ||--o{ family_members : "family_id"
  staff_accounts ||--o{ family_members : "recorded_by"
  residents ||--o{ family_members : "resident_id"
  residents |o--o{ households : "head_resident_id"
  puroks ||--o{ households : "purok_code"
  staff_accounts ||--o{ household_head_changes : "changed_by"
  residents ||--o{ household_head_changes : "from_resident_id, to_resident_id"
  households ||--o{ household_head_changes : "household_id"
  life_events |o--o{ household_members : "ended_by_event"
  households ||--o{ household_members : "household_id"
  staff_accounts ||--o{ household_members : "recorded_by"
  residents ||--o{ household_members : "resident_id"
  dwellings ||--o{ occupancies : "dwelling_id"
  life_events |o--o{ occupancies : "ended_by_event"
  households ||--o{ occupancies : "household_id"
  staff_accounts ||--o{ occupancies : "recorded_by"
  households {
    int household_id PK
    varchar household_ref UK
    varchar purok_code FK
    int head_resident_id FK
  }
  household_members {
    bigint membership_id PK
    int household_id FK
    int resident_id FK
    bigint ended_by_event FK
    int recorded_by FK
    int current_resident UK
  }
  household_head_changes {
    int change_id PK
    int household_id FK
    int from_resident_id FK
    int to_resident_id FK
    int changed_by FK
  }
  families {
    int family_id PK
    varchar family_ref UK
    int household_id FK
  }
  family_members {
    bigint family_member_id PK
    int family_id FK
    int resident_id FK
    bigint ended_by_event FK
    int recorded_by FK
    int current_reference UK
    int current_primary UK
  }
  dwellings {
    int dwelling_id PK
    varchar dwelling_ref UK
    varchar purok_code FK
    bigint photo_evidence_id FK
  }
  occupancies {
    bigint occupancy_id PK
    varchar occupancy_ref UK
    int dwelling_id FK
    int household_id FK
    bigint ended_by_event FK
    int recorded_by FK
    int current_household UK
  }
```

## In use: life events and merges

```mermaid
erDiagram
  evidence_files |o--o{ life_events : "evidence_id"
  puroks |o--o{ life_events : "purok_at_event, purok_code"
  residents ||--o{ life_events : "resident_id"
  staff_accounts ||--o{ life_events : "submitted_by"
  staff_accounts ||--o{ life_event_decisions : "decided_by"
  life_events ||--o{ life_event_decisions : "event_id"
  life_event_decisions ||--o{ life_event_effects : "decision_id"
  residents ||--o{ resident_merges : "archived_resident_id, kept_resident_id"
  staff_accounts ||--o{ resident_merges : "merged_by"
  life_events {
    bigint event_id PK
    varchar event_ref UK
    int resident_id FK
    bigint evidence_id FK
    varchar purok_code FK
    varchar purok_at_event FK
    int submitted_by FK
    varchar current_once UK
  }
  life_event_decisions {
    bigint decision_id PK
    bigint event_id FK
    int decided_by FK
  }
  life_event_effects {
    bigint effect_id PK
    bigint decision_id FK
  }
  resident_merges {
    int merge_id PK
    int archived_resident_id FK, UK
    int kept_resident_id FK
    int merged_by FK
  }
```

## In use: Census

```mermaid
erDiagram
  staff_accounts ||--o{ census_assignments : "assigned_by, staff_id"
  census_cycles ||--o{ census_assignments : "cycle_id"
  puroks ||--o{ census_assignments : "purok_code"
  census_cycles ||--o{ census_entries : "cycle_id"
  dwellings |o--o{ census_entries : "dwelling_id"
  households |o--o{ census_entries : "household_id"
  census_periods |o--o{ census_entries : "period_id"
  puroks |o--o{ census_entries : "purok_code"
  staff_accounts ||--o{ census_entries : "recorded_by"
  residents ||--o{ census_entries : "resident_id"
  census_cycles ||--o{ census_events : "cycle_id"
  staff_accounts ||--o{ census_events : "staff_id"
  staff_accounts ||--o{ census_periods : "closed_by, opened_by"
  census_cycles ||--o{ census_periods : "cycle_id"
  staff_accounts ||--o{ census_versions : "created_by"
  census_cycles ||--o{ census_versions : "cycle_id"
  census_cycles {
    int cycle_id PK
    smallint cycle_year UK
  }
  census_periods {
    int period_id PK
    varchar period_ref UK
    int cycle_id FK
    int opened_by FK
    int closed_by FK
    varchar current_channel UK
  }
  census_assignments {
    int assignment_id PK
    int cycle_id FK
    varchar purok_code FK
    int staff_id FK
    int assigned_by FK
  }
  census_entries {
    bigint entry_id PK
    int cycle_id FK
    int resident_id FK
    int period_id FK
    varchar purok_code FK
    int household_id FK
    int dwelling_id FK
    int recorded_by FK
  }
  census_versions {
    int version_id PK
    int cycle_id FK
    int created_by FK
  }
  census_events {
    bigint census_event_id PK
    int cycle_id FK
    int staff_id FK
  }
```

## Not in use yet

```mermaid
erDiagram
  residents |o--o{ businesses : "owner_resident_id"
  puroks |o--o{ businesses : "purok_code"
  staff_accounts |o--o{ document_requirements : "created_by"
  document_types ||--o{ document_requirements : "doc_type_id"
  staff_accounts |o--o{ migration_batches : "imported_by"
  migration_batches ||--o{ migration_rows : "batch_id"
  residents |o--o{ migration_rows : "linked_resident_id"
  residents ||--o{ residents_sensitive : "resident_id"
  staff_accounts ||--o{ review_decisions : "decided_by"
  submissions ||--o{ review_decisions : "submission_id"
  residents |o--o{ submissions : "linked_resident_id, subject_resident_id"
  staff_accounts |o--o{ submission_members : "decided_by"
  residents |o--o{ submission_members : "linked_resident_id"
  submissions ||--o{ submission_members : "submission_id"
  businesses {
    int business_id PK
    char business_ref UK
    int owner_resident_id FK
    varchar purok_code FK
  }
  residents_sensitive {
    int resident_id PK, FK
    enum field_group PK
    varchar field_key PK
  }
  submissions {
    bigint submission_id PK
    char reference UK
    char intent_id UK
    int subject_resident_id FK
    int linked_resident_id FK
  }
  submission_members {
    bigint member_id PK
    bigint submission_id FK
    int linked_resident_id FK
    int decided_by FK
  }
  review_decisions {
    bigint decision_id PK
    bigint submission_id FK
    int decided_by FK
  }
  migration_batches {
    int batch_id PK
    char batch_ref UK
    int imported_by FK
  }
  migration_rows {
    bigint row_id PK
    int batch_id FK
    int linked_resident_id FK
  }
  document_requirements {
    int requirement_set_id PK
    smallint doc_type_id FK
    int created_by FK
  }
```
