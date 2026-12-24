# Data dictionary

Version 1.10.0, taken from the database itself. Links between tables: [database-diagram.md](database-diagram.md).

- Key: PK = primary key, UK = unique, FK = link to the table named.
- `DATE` is a Manila calendar day. `TIMESTAMP` is an exact moment, shown in Manila time. Times inside `shared_records` are UTC.
- Columns ending in `sealed` are encrypted. Never edit them by hand.

## access_attempts

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `attempt_id` | bigint(20) unsigned | no | PK |  |
| `request_ref` | varchar(24) | no |  |  |
| `ip_hash` | char(64) | no |  |  |
| `success` | tinyint(1) | no |  |  |
| `attempted_at` | timestamp | no |  |  |

## audit_log

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `audit_id` | bigint(20) unsigned | no | PK |  |
| `actor_staff_id` | int(10) unsigned | yes |  |  |
| `actor_label` | varchar(120) | yes |  | e.g. 'public:anonymous' |
| `authority` | varchar(80) | yes |  | grant/policy that authorized the action |
| `action` | varchar(80) | no |  | e.g. auth.login, resident.create |
| `record_type` | varchar(60) | yes |  |  |
| `record_id` | varchar(60) | yes |  |  |
| `scope` | varchar(120) | yes |  | field/member/subject scope |
| `decision` | varchar(40) | yes |  |  |
| `reason` | varchar(500) | yes |  |  |
| `change_detail` | longtext | yes |  | permitted before/after values (JSON) |
| `request_ref` | varchar(24) | yes |  |  |
| `outcome` | enum(success,denied,failed) | no |  |  |
| `ip_hash` | char(64) | yes |  |  |
| `prev_hash` | char(64) | yes |  |  |
| `row_hash` | char(64) | no |  |  |
| `hash_version` | tinyint(3) unsigned | no |  |  |
| `created_at` | timestamp | no |  |  |

## blotter_cases

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `case_id` | int(10) unsigned | no | PK |  |
| `case_no` | varchar(32) | no | UK |  |
| `category` | varchar(60) | no |  |  |
| `incident_date` | date | no |  |  |
| `incident_time` | time | yes |  |  |
| `purok_code` | varchar(8) | yes | FK puroks |  |
| `sealed` | longtext | no |  | location, narrative |
| `is_confidential` | tinyint(1) | no |  |  |
| `status` | varchar(32) | no |  |  |
| `assigned_to` | int(10) unsigned | yes | FK staff_accounts |  |
| `session_at` | datetime | yes |  | next scheduled mediation |
| `first_session_at` | datetime | yes |  | starts the mediation period |
| `recorded_by` | int(10) unsigned | no | FK staff_accounts |  |
| `revision` | int(10) unsigned | no |  |  |
| `created_at` | timestamp | no |  |  |
| `updated_at` | timestamp | no |  |  |

## blotter_events

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `event_id` | int(10) unsigned | no | PK |  |
| `case_id` | int(10) unsigned | no | FK blotter_cases |  |
| `action` | varchar(20) | no |  |  |
| `to_status` | varchar(32) | no |  |  |
| `sealed` | longtext | no |  | notes, reasons, earlier values |
| `staff_id` | int(10) unsigned | no | FK staff_accounts |  |
| `created_at` | timestamp | no |  |  |

## blotter_parties

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `party_id` | int(10) unsigned | no | PK |  |
| `case_id` | int(10) unsigned | no | FK blotter_cases |  |
| `party_role` | enum(complainant,respondent,witness) | no |  |  |
| `resident_id` | int(10) unsigned | yes | FK residents |  |
| `is_minor` | tinyint(1) | no |  |  |
| `sealed` | text | no |  | name, contact, address |

## businesses

Not in use yet: no program code writes to it.

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `business_id` | int(10) unsigned | no | PK |  |
| `business_ref` | char(14) | no | UK |  |
| `business_name` | varchar(200) | no |  |  |
| `owner_resident_id` | int(10) unsigned | yes | FK residents | verified owner; NULL = reported only |
| `owner_reported_name` | varchar(160) | yes |  |  |
| `status` | enum(reported,verified,closed) | no |  |  |
| `address_desc` | varchar(200) | yes |  |  |
| `purok_code` | varchar(8) | yes | FK puroks |  |
| `business_type` | varchar(80) | yes |  |  |
| `registered_at` | date | yes |  |  |
| `closed_at` | date | yes |  |  |
| `revision` | int(10) unsigned | no |  |  |
| `created_at` | timestamp | no |  |  |
| `updated_at` | timestamp | no |  |  |
| `is_deleted` | tinyint(1) | no |  |  |

## census_assignments

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `assignment_id` | int(10) unsigned | no | PK |  |
| `cycle_id` | int(10) unsigned | no | FK census_cycles |  |
| `purok_code` | varchar(8) | no | FK puroks |  |
| `staff_id` | int(10) unsigned | yes | FK staff_accounts | empty for a helper without a staff account |
| `enumerator_name` | varchar(160) | no |  | the name at that time |
| `reason` | varchar(500) | no |  |  |
| `assigned_by` | int(10) unsigned | no | FK staff_accounts |  |
| `assigned_at` | timestamp | no |  |  |
| `ended_at` | timestamp | yes |  |  |
| `current_purok` | varchar(8) | yes |  | Filled in by the database; empty for ended rows |

## census_cycles

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `cycle_id` | int(10) unsigned | no | PK |  |
| `cycle_year` | smallint(5) unsigned | no | UK |  |
| `reference_date` | date | yes |  | set before the cycle opens |
| `status` | enum(draft,open,under_review,finalized,archived) | no |  |  |
| `public_start` | date | yes |  | planned collection dates |
| `public_end` | date | yes |  |  |
| `internal_start` | date | yes |  |  |
| `internal_end` | date | yes |  |  |
| `revision` | int(10) unsigned | no |  |  |
| `created_at` | timestamp | no |  |  |
| `updated_at` | timestamp | no |  |  |

## census_entries

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `entry_id` | bigint(20) unsigned | no | PK |  |
| `cycle_id` | int(10) unsigned | no | FK census_cycles |  |
| `sequence_no` | int(10) unsigned | no |  | 1, 2, 3 ... within the cycle |
| `action` | enum(included,additional_source,corrected,excluded) | no |  |  |
| `resident_id` | int(10) unsigned | no | FK residents |  |
| `request_ref` | varchar(80) | yes |  | the submission it came from |
| `visit_ref` | varchar(80) | yes |  |  |
| `period_id` | int(10) unsigned | yes | FK census_periods |  |
| `enumerated_on` | date | yes |  |  |
| `received_at` | timestamp | yes |  |  |
| `effective_on` | date | yes |  | resident here since |
| `purok_code` | varchar(8) | yes | FK puroks | values on the reference date, never updated |
| `household_id` | int(10) unsigned | yes | FK households |  |
| `dwelling_id` | int(10) unsigned | yes | FK dwellings |  |
| `age_at_reference` | tinyint(3) unsigned | yes |  |  |
| `reason` | varchar(500) | no |  |  |
| `recorded_by` | int(10) unsigned | no | FK staff_accounts |  |
| `recorded_at` | timestamp | no |  |  |

## census_events

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `census_event_id` | bigint(20) unsigned | no | PK |  |
| `cycle_id` | int(10) unsigned | no | FK census_cycles |  |
| `action` | varchar(40) | no |  |  |
| `from_status` | varchar(20) | yes |  |  |
| `to_status` | varchar(20) | yes |  |  |
| `channel` | enum(public,internal) | yes |  |  |
| `reason` | varchar(500) | yes |  |  |
| `details` | text | yes |  | JSON: earlier and new values |
| `staff_id` | int(10) unsigned | no | FK staff_accounts |  |
| `recorded_at` | timestamp | no |  |  |

## census_periods

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `period_id` | int(10) unsigned | no | PK |  |
| `period_ref` | varchar(80) | no | UK |  |
| `cycle_id` | int(10) unsigned | no | FK census_cycles |  |
| `channel` | enum(public,internal) | no |  |  |
| `starts_on` | date | no |  |  |
| `ends_on` | date | no |  |  |
| `opened_by` | int(10) unsigned | no | FK staff_accounts |  |
| `opened_at` | timestamp | no |  |  |
| `closed_by` | int(10) unsigned | yes | FK staff_accounts |  |
| `closed_at` | timestamp | yes |  |  |
| `current_channel` | varchar(24) | yes | UK | Filled in by the database; empty for ended rows |

## census_versions

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `version_id` | int(10) unsigned | no | PK |  |
| `cycle_id` | int(10) unsigned | no | FK census_cycles |  |
| `version_no` | smallint(5) unsigned | no |  |  |
| `reference_date` | date | no |  |  |
| `through_sequence` | int(10) unsigned | no |  | last census_entries.sequence_no included |
| `through_merge` | int(10) unsigned | no |  | last resident_merges.merge_id applied; 0 = none |
| `action` | enum(finalization,correction) | no |  |  |
| `reason` | varchar(500) | no |  |  |
| `created_by` | int(10) unsigned | no | FK staff_accounts |  |
| `created_at` | timestamp | no |  |  |

## document_requests

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `request_id` | bigint(20) unsigned | no | PK |  |
| `request_ref` | char(24) | no | UK | shown to applicant, e.g. DOC-7K4M92 |
| `shared_key` | varchar(80) | yes | UK | its shared_records key |
| `doc_type_id` | smallint(5) unsigned | no | FK document_types |  |
| `requirement_set_id` | int(10) unsigned | yes | FK document_requirements |  |
| `applicant_resident_id` | int(10) unsigned | yes | FK residents |  |
| `applicant_name` | varchar(160) | no |  | snapshot; independent verification |
| `applicant_contact` | varchar(120) | yes |  |  |
| `purpose` | varchar(200) | yes |  |  |
| `status` | enum(pending,requirements_missing,in_review,approved,ready_for_pickup,released,rejected,cancelled) | no |  |  |
| `control_number` | varchar(32) | yes | UK | issued only after all gates pass |
| `issue_snapshot` | longtext | yes |  | immutable issued projection (JSON) |
| `issued_at` | timestamp | yes |  |  |
| `issued_by` | int(10) unsigned | yes | FK staff_accounts |  |
| `payment_status` | enum(unpaid,paid,exempt) | no |  |  |
| `paid_amount` | decimal(10,2) | yes |  |  |
| `receipt_no` | varchar(60) | yes |  | official receipt |
| `paid_on` | date | yes |  |  |
| `payment_note` | varchar(255) | yes |  | exemption or correction reason |
| `payment_recorded_by` | int(10) unsigned | yes | FK staff_accounts |  |
| `released_at` | timestamp | yes |  |  |
| `released_to` | varchar(160) | yes |  |  |
| `released_by` | int(10) unsigned | yes | FK staff_accounts |  |
| `copies` | smallint(5) unsigned | no |  |  |
| `created_at` | timestamp | no |  |  |
| `updated_at` | timestamp | no |  |  |
| `revision` | int(10) unsigned | no |  |  |

## document_requirements

Not in use yet: no program code writes to it.

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `requirement_set_id` | int(10) unsigned | no | PK |  |
| `doc_type_id` | smallint(5) unsigned | no | FK document_types |  |
| `version` | smallint(5) unsigned | no |  |  |
| `requirements` | longtext | no |  | JSON array of requirement specs |
| `effective_from` | date | no |  |  |
| `effective_to` | date | yes |  |  |
| `created_by` | int(10) unsigned | yes | FK staff_accounts |  |

## document_types

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `doc_type_id` | smallint(5) unsigned | no | PK |  |
| `type_code` | varchar(40) | no | UK |  |
| `type_name` | varchar(120) | no |  |  |
| `fee_amount` | decimal(10,2) | no |  |  |
| `validity_days` | smallint(5) unsigned | yes |  |  |
| `is_active` | tinyint(1) | no |  |  |

## dwellings

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `dwelling_id` | int(10) unsigned | no | PK |  |
| `dwelling_ref` | varchar(80) | no | UK |  |
| `building_ref` | varchar(80) | yes |  | same value = same building |
| `purok_code` | varchar(8) | no | FK puroks |  |
| `label` | varchar(40) | no |  |  |
| `street` | varchar(120) | yes |  |  |
| `unit` | varchar(40) | yes |  |  |
| `address_key` | char(64) | no |  | SHA-256 of label, street and unit, made alike |
| `construction` | varchar(60) | yes |  |  |
| `construction_other` | varchar(120) | yes |  |  |
| `physical_condition` | varchar(60) | yes |  |  |
| `photo_evidence_id` | bigint(20) unsigned | yes | FK evidence_files | the one shared photo |
| `revision` | int(10) unsigned | no |  |  |
| `created_at` | timestamp | no |  |  |
| `updated_at` | timestamp | no |  |  |

## evidence_access_log

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `access_id` | bigint(20) unsigned | no | PK |  |
| `evidence_id` | bigint(20) unsigned | no | FK evidence_files |  |
| `staff_id` | int(10) unsigned | yes | FK staff_accounts |  |
| `action` | enum(preview,download,verify,export) | no |  |  |
| `accessed_at` | timestamp | no |  |  |
| `ip_hash` | char(64) | yes |  |  |

## evidence_files

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `evidence_id` | bigint(20) unsigned | no | PK |  |
| `owner_type` | enum(submission,submission_member,household,resident,life_event,document_request,blotter_case) | no |  |  |
| `owner_id` | bigint(20) unsigned | no |  |  |
| `owner_key` | varchar(80) | yes |  | reference, for submissions |
| `purpose` | varchar(120) | no |  |  |
| `evidence_type` | varchar(60) | no |  | e.g. birth_certificate, valid_id |
| `availability` | enum(attached,declared_missing,to_follow) | no |  |  |
| `stored_path` | varchar(255) | yes |  | relative to storage/uploads, random name |
| `original_name` | varchar(255) | yes |  | shown to authorized staff only |
| `mime_type` | varchar(100) | yes |  | finfo-detected, NOT client-supplied |
| `size_bytes` | int(10) unsigned | yes |  |  |
| `sha256` | char(64) | yes |  | integrity + duplicate detection |
| `verification_status` | enum(unverified,verified,rejected) | no |  |  |
| `verification_method` | varchar(80) | yes |  |  |
| `verified_by` | int(10) unsigned | yes | FK staff_accounts |  |
| `verified_at` | timestamp | yes |  |  |
| `retention_state` | enum(active,archived,purged) | no |  |  |
| `uploaded_at` | timestamp | no |  |  |

## families

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `family_id` | int(10) unsigned | no | PK |  |
| `family_ref` | varchar(80) | no | UK |  |
| `household_id` | int(10) unsigned | no | FK households |  |
| `family_name` | varchar(160) | no |  |  |
| `revision` | int(10) unsigned | no |  |  |
| `created_at` | timestamp | no |  |  |
| `updated_at` | timestamp | no |  |  |

## family_members

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `family_member_id` | bigint(20) unsigned | no | PK |  |
| `family_id` | int(10) unsigned | no | FK families |  |
| `resident_id` | int(10) unsigned | no | FK residents |  |
| `relationship` | varchar(40) | no |  | to the reference person |
| `is_reference` | tinyint(1) | no |  |  |
| `is_primary` | tinyint(1) | no |  | the resident's main family |
| `started_on` | date | yes |  |  |
| `ended_on` | date | yes |  |  |
| `ended_by_event` | bigint(20) unsigned | yes | FK life_events |  |
| `recorded_by` | int(10) unsigned | no | FK staff_accounts |  |
| `recorded_at` | timestamp | no |  |  |
| `current_resident` | int(10) unsigned | yes |  | Filled in by the database; empty for ended rows |
| `current_reference` | int(10) unsigned | yes | UK | Filled in by the database; empty for ended rows |
| `current_primary` | int(10) unsigned | yes | UK | Filled in by the database; empty for ended rows |

## households

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `household_id` | int(10) unsigned | no | PK |  |
| `household_ref` | varchar(80) | no | UK |  |
| `purok_code` | varchar(8) | no | FK puroks |  |
| `label` | varchar(40) | no |  | household number as written |
| `label_key` | varchar(40) | no |  | the same, without case, spaces and signs |
| `street` | varchar(120) | yes |  |  |
| `head_resident_id` | int(10) unsigned | yes | FK residents |  |
| `needs_new_head` | tinyint(1) | no |  | the head died or left; never replaced automatically |
| `garbage` | varchar(60) | yes |  |  |
| `toilet` | varchar(60) | yes |  |  |
| `water` | varchar(60) | yes |  |  |
| `drainage` | varchar(60) | yes |  |  |
| `programs_sealed` | text | yes |  | JSON of encrypted answers: 4Ps, IPs, household income |
| `registered_on` | date | yes |  |  |
| `revision` | int(10) unsigned | no |  |  |
| `created_at` | timestamp | no |  |  |
| `updated_at` | timestamp | no |  |  |

## household_head_changes

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `change_id` | int(10) unsigned | no | PK |  |
| `household_id` | int(10) unsigned | no | FK households |  |
| `from_resident_id` | int(10) unsigned | yes | FK residents |  |
| `to_resident_id` | int(10) unsigned | no | FK residents |  |
| `reason` | varchar(500) | yes |  | required by the program when the new head is a minor |
| `changed_on` | date | no |  |  |
| `changed_by` | int(10) unsigned | no | FK staff_accounts |  |
| `recorded_at` | timestamp | no |  |  |

## household_members

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `membership_id` | bigint(20) unsigned | no | PK |  |
| `household_id` | int(10) unsigned | no | FK households |  |
| `resident_id` | int(10) unsigned | no | FK residents |  |
| `relationship` | varchar(40) | no |  |  |
| `started_on` | date | yes |  | empty = the date is not known |
| `ended_on` | date | yes |  | empty = still a member |
| `start_reason` | varchar(500) | yes |  |  |
| `end_reason` | varchar(500) | yes |  |  |
| `ended_by_event` | bigint(20) unsigned | yes | FK life_events |  |
| `recorded_by` | int(10) unsigned | no | FK staff_accounts |  |
| `recorded_at` | timestamp | no |  |  |
| `current_resident` | int(10) unsigned | yes | UK | Filled in by the database; empty for ended rows |

## life_events

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `event_id` | bigint(20) unsigned | no | PK |  |
| `event_ref` | varchar(80) | no | UK |  |
| `resident_id` | int(10) unsigned | no | FK residents |  |
| `event_type` | enum(birth,marriage,death,transfer,absence,absence_return,permanent_return,address_change,address_correction,civil_status,separation,other) | no |  |  |
| `event_date` | date | no |  |  |
| `supporting_reference` | varchar(200) | no |  |  |
| `evidence_id` | bigint(20) unsigned | yes | FK evidence_files |  |
| `civil_status` | varchar(20) | yes |  | only for marriage, civil status, separation |
| `purok_code` | varchar(8) | yes | FK puroks | only for address events |
| `street` | varchar(120) | yes |  |  |
| `remarks` | varchar(1000) | yes |  |  |
| `purok_at_event` | varchar(8) | yes | FK puroks | kept for yearly counts |
| `status` | enum(submitted,under_review,approved,rejected,corrected) | no |  |  |
| `submitted_by` | int(10) unsigned | no | FK staff_accounts |  |
| `submitted_at` | timestamp | no |  |  |
| `revision` | int(10) unsigned | no |  |  |
| `current_once` | varchar(20) | yes | UK | Filled in by the database; empty for ended rows |

## life_event_decisions

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `decision_id` | bigint(20) unsigned | no | PK |  |
| `event_id` | bigint(20) unsigned | no | FK life_events |  |
| `decision` | enum(approved,rejected,corrected) | no |  |  |
| `reason` | varchar(500) | no |  |  |
| `decided_by` | int(10) unsigned | no | FK staff_accounts |  |
| `decided_at` | timestamp | no |  |  |

## life_event_effects

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `effect_id` | bigint(20) unsigned | no | PK |  |
| `decision_id` | bigint(20) unsigned | no | FK life_event_decisions |  |
| `record_type` | enum(resident,household,household_member,family,family_member,occupancy) | no |  |  |
| `record_id` | bigint(20) unsigned | no |  | number in the table named by record_type |
| `field_name` | varchar(40) | no |  |  |
| `old_value` | varchar(255) | yes |  |  |
| `new_value` | varchar(255) | yes |  |  |
| `revision_after` | int(10) unsigned | yes |  | for records that have a revision |

## login_attempts

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `attempt_id` | bigint(20) unsigned | no | PK |  |
| `identifier` | varchar(190) | no |  | username or public ref attempted |
| `ip_hash` | char(64) | no |  |  |
| `attempted_at` | timestamp | no |  |  |
| `success` | tinyint(1) | no |  |  |

## migration_batches

Not in use yet: no program code writes to it.

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `batch_id` | int(10) unsigned | no | PK |  |
| `batch_ref` | char(16) | no | UK |  |
| `mapping_profile` | varchar(80) | no |  |  |
| `mapping_version` | varchar(16) | no |  |  |
| `source_kind` | enum(csv,xlsx,legacy_export) | no |  |  |
| `status` | enum(staged,validated,approved,imported,failed,rolled_back) | no |  |  |
| `row_count` | int(10) unsigned | no |  |  |
| `imported_by` | int(10) unsigned | yes | FK staff_accounts |  |
| `imported_at` | timestamp | yes |  |  |
| `created_at` | timestamp | no |  |  |

## migration_rows

Not in use yet: no program code writes to it.

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `row_id` | bigint(20) unsigned | no | PK |  |
| `batch_id` | int(10) unsigned | no | FK migration_batches |  |
| `sheet_name` | varchar(80) | yes |  |  |
| `row_key` | varchar(120) | no |  |  |
| `original_row` | longtext | no |  | raw source row preserved (JSON) |
| `source_record_id` | varchar(120) | yes |  |  |
| `source_year` | smallint(5) unsigned | yes |  |  |
| `effective_date` | date | yes |  | date-only source value |
| `intake_meta` | longtext | yes |  | intake metadata kept distinct |
| `linked_resident_id` | int(10) unsigned | yes | FK residents |  |
| `status` | enum(pending,linked,created,failed) | no |  |  |
| `error_note` | varchar(255) | yes |  |  |

## occupancies

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `occupancy_id` | bigint(20) unsigned | no | PK |  |
| `occupancy_ref` | varchar(80) | no | UK |  |
| `dwelling_id` | int(10) unsigned | no | FK dwellings |  |
| `household_id` | int(10) unsigned | no | FK households |  |
| `started_on` | date | yes |  |  |
| `ended_on` | date | yes |  |  |
| `tenure` | varchar(40) | no |  |  |
| `tenure_other` | varchar(120) | yes |  |  |
| `landlord_status` | varchar(40) | yes |  |  |
| `landlord_sealed` | text | yes |  |  |
| `rental_arrangement` | varchar(40) | yes |  |  |
| `rental_arrangement_other` | varchar(120) | yes |  |  |
| `rental_unit` | varchar(40) | yes |  |  |
| `living_arrangement` | varchar(40) | yes |  |  |
| `ended_by_event` | bigint(20) unsigned | yes | FK life_events |  |
| `recorded_by` | int(10) unsigned | no | FK staff_accounts |  |
| `recorded_at` | timestamp | no |  |  |
| `current_household` | int(10) unsigned | yes | UK | Filled in by the database; empty for ended rows |

## permissions

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `permission_id` | smallint(5) unsigned | no | PK |  |
| `perm_code` | varchar(80) | no | UK |  |
| `description` | varchar(255) | yes |  |  |

## puroks

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `purok_code` | varchar(8) | no | PK |  |
| `purok_label` | varchar(40) | no |  |  |
| `is_active` | tinyint(1) | no |  |  |

## request_status_history

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `history_id` | bigint(20) unsigned | no | PK |  |
| `request_id` | bigint(20) unsigned | no | FK document_requests |  |
| `from_status` | varchar(32) | yes |  |  |
| `to_status` | varchar(32) | no |  |  |
| `changed_by` | int(10) unsigned | yes | FK staff_accounts |  |
| `reason` | varchar(255) | yes |  |  |
| `changed_at` | timestamp | no |  |  |

## residents

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `resident_id` | int(10) unsigned | no | PK |  |
| `resident_ref` | varchar(40) | no | UK | public permanent ID e.g. RES-000001 |
| `last_name` | varchar(80) | no |  |  |
| `first_name` | varchar(80) | no |  |  |
| `middle_name` | varchar(80) | yes |  |  |
| `name_suffix` | varchar(16) | yes |  |  |
| `alias_name` | varchar(160) | yes |  | preserved aliases |
| `birth_date` | date | yes |  | NULL = unknown age (doc 07) |
| `birth_place` | varchar(160) | yes |  |  |
| `sex` | enum(male,female,other) | yes |  |  |
| `civil_status` | enum(single,married,widowed,separated,annulled,other) | yes |  |  |
| `citizenship` | varchar(60) | no |  |  |
| `house_no` | varchar(40) | yes |  |  |
| `street` | varchar(120) | yes |  |  |
| `sitio` | varchar(120) | yes |  |  |
| `purok_code` | varchar(8) | yes | FK puroks |  |
| `mobile_number` | varchar(24) | yes |  | normalized +63... |
| `email` | varchar(190) | yes |  |  |
| `verification_status` | enum(unverified,pending,verified) | no |  |  |
| `record_status` | enum(active,transferred,deceased) | no |  |  |
| `revision` | int(10) unsigned | no |  | optimistic locking / doc 03 |
| `created_by` | int(10) unsigned | yes |  |  |
| `created_at` | timestamp | no |  |  |
| `updated_at` | timestamp | no |  |  |
| `is_deleted` | tinyint(1) | no |  |  |

## residents_sensitive

Not in use yet: no program code writes to it.

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `resident_id` | int(10) unsigned | no | PK, FK residents |  |
| `field_group` | enum(health,family_planning,program,disability) | no | PK |  |
| `field_key` | varchar(60) | no | PK |  |
| `field_value` | varchar(255) | no |  |  |
| `recorded_at` | timestamp | no |  |  |
| `recorded_by` | int(10) unsigned | yes |  |  |

## resident_merges

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `merge_id` | int(10) unsigned | no | PK |  |
| `archived_resident_id` | int(10) unsigned | no | UK, FK residents |  |
| `kept_resident_id` | int(10) unsigned | no | FK residents |  |
| `reason` | varchar(500) | no |  |  |
| `merged_by` | int(10) unsigned | no | FK staff_accounts |  |
| `merged_at` | timestamp | no |  |  |

## review_decisions

Not in use yet: no program code writes to it.

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `decision_id` | bigint(20) unsigned | no | PK |  |
| `submission_id` | bigint(20) unsigned | no | FK submissions |  |
| `decided_by` | int(10) unsigned | no | FK staff_accounts |  |
| `decision` | enum(approve,partial,reject,request_changes) | no |  |  |
| `decision_scope` | longtext | yes |  | reviewed field/member scope (JSON) |
| `reason` | varchar(500) | no |  |  |
| `before_values` | longtext | yes |  |  |
| `approved_values` | longtext | yes |  |  |
| `internal_notes` | text | yes |  | kept separate from applicant-facing text |
| `applicant_note` | varchar(500) | yes |  |  |
| `revision_at_decision` | int(10) unsigned | no |  |  |
| `decided_at` | timestamp | no |  |  |

## roles

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `role_id` | smallint(5) unsigned | no | PK |  |
| `role_code` | varchar(40) | no | UK |  |
| `role_name` | varchar(80) | no |  |  |
| `description` | varchar(255) | yes |  |  |

## role_permissions

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `role_id` | smallint(5) unsigned | no | PK, FK roles |  |
| `permission_id` | smallint(5) unsigned | no | PK, FK permissions |  |

## schema_migrations

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `version` | varchar(32) | no | PK |  |
| `checksum` | char(64) | yes |  | of the migration file; filled by scripts/migrate.php |
| `applied_at` | timestamp | no |  |  |

## settings

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `setting_key` | varchar(100) | no | PK |  |
| `setting_value` | text | no |  |  |
| `updated_at` | timestamp | no |  |  |

## shared_records

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `collection` | varchar(40) | no | PK |  |
| `record_key` | varchar(80) | no | PK |  |
| `sort_no` | bigint(20) | no |  |  |
| `record_json` | longtext | no |  |  |
| `secret_hash` | varchar(255) | yes |  |  |
| `updated_at` | timestamp | no |  |  |

## staff_accounts

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `staff_id` | int(10) unsigned | no | PK |  |
| `username` | varchar(64) | no | UK |  |
| `email` | varchar(190) | yes | UK |  |
| `password_hash` | varchar(255) | no |  |  |
| `full_name` | varchar(160) | no |  |  |
| `account_status` | enum(active,inactive,locked,retired) | no |  |  |
| `must_rotate` | tinyint(1) | no |  |  |
| `password_set_at` | timestamp | yes |  |  |
| `created_at` | timestamp | no |  |  |
| `updated_at` | timestamp | no |  |  |

## staff_backup_codes

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `code_id` | int(10) unsigned | no | PK |  |
| `staff_id` | int(10) unsigned | no | FK staff_accounts |  |
| `code_hash` | char(64) | no |  | keyed hash; the code is shown once |
| `used_at` | timestamp | yes |  |  |
| `created_at` | timestamp | no |  |  |

## staff_roles

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `staff_id` | int(10) unsigned | no | PK, FK staff_accounts |  |
| `role_id` | smallint(5) unsigned | no | PK, FK roles |  |
| `granted_by` | int(10) unsigned | yes |  |  |
| `granted_at` | timestamp | no |  |  |

## staff_sessions

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `session_id` | char(64) | no | PK | sha256 of the session token |
| `staff_id` | int(10) unsigned | no | FK staff_accounts |  |
| `issued_at` | timestamp | no |  |  |
| `expires_at` | timestamp | no |  |  |
| `revoked_at` | timestamp | yes |  |  |
| `two_step_at` | timestamp | yes |  | when the code was given; empty = not yet |
| `ip_hash` | char(64) | yes |  | hashed, not raw IP |
| `user_agent` | varchar(255) | yes |  |  |

## staff_trusted_browsers

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `token_hash` | char(64) | no | PK | of the cookie |
| `staff_id` | int(10) unsigned | no | FK staff_accounts |  |
| `user_agent` | varchar(255) | yes |  |  |
| `verified_at` | timestamp | no |  |  |
| `revoked_at` | timestamp | yes |  |  |

## staff_two_step

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `staff_id` | int(10) unsigned | no | PK, FK staff_accounts |  |
| `secret_sealed` | varchar(255) | no |  | encrypted key shared with the app |
| `confirmed_at` | timestamp | yes |  | empty = no app connected yet |
| `last_step` | bigint(20) unsigned | no |  | newest code used, so none works twice |
| `created_at` | timestamp | no |  |  |

## submissions

Not in use yet: no program code writes to it.

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `submission_id` | bigint(20) unsigned | no | PK |  |
| `reference` | char(24) | no | UK | high-entropy server-issued |
| `intent_id` | char(64) | no | UK | idempotency key (doc 03) |
| `submission_type` | enum(registration,update,document_intake) | no |  |  |
| `subject_resident_id` | int(10) unsigned | yes | FK residents | linked after review |
| `submitter_name` | varchar(160) | no |  |  |
| `submitter_contact` | varchar(120) | yes |  |  |
| `contact_person` | varchar(160) | yes |  |  |
| `trusted_submitted_at` | timestamp | no |  |  |
| `draft_payload` | longtext | yes |  | original member answers (JSON, app-validated) |
| `update_proposal` | longtext | yes |  | source.updateProposal incl. explicit clears |
| `status` | enum(pending,in_review,approved,partially_approved,rejected,withdrawn) | no |  |  |
| `linked_resident_id` | int(10) unsigned | yes | FK residents |  |
| `received_ip_hash` | char(64) | yes |  |  |
| `revision` | int(10) unsigned | no |  |  |

## submission_members

Not in use yet: no program code writes to it.

| Column | Type | Empty allowed | Key | Meaning |
|---|---|---|---|---|
| `member_id` | bigint(20) unsigned | no | PK |  |
| `submission_id` | bigint(20) unsigned | no | FK submissions |  |
| `draft_member_id` | char(64) | no |  | stable draftMemberId (doc 02) |
| `member_data` | longtext | no |  |  |
| `outcome` | enum(pending,linked,created,rejected) | no |  |  |
| `linked_resident_id` | int(10) unsigned | yes | FK residents |  |
| `decided_by` | int(10) unsigned | yes | FK staff_accounts |  |
| `decided_at` | timestamp | yes |  |  |

