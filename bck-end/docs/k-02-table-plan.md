# K-02 table plan: households, families, life events, Census

**Status:** the tables were built on 24 December 2026 as version 1.9.0, at Kylle's request and before the
team's review. Reviews are still needed; see "What was built".
**Reviewers:** Kylle (database), Al (services), Nykko (pages).
**Tasks:** K-02, preparing K-06, K-07 and K-08.
**Draft tables:** [k-02-table-draft.sql](k-02-table-draft.sql). Built as `database/migrations/1.9.0.sql`; do not import the draft.

## What was built

| Part of this plan | State |
|---|---|
| 17 tables: households, families, dwellings, occupancy, merges, life events, Census | Built, and filled by every save (`app/Models/RecordTables.php`) |
| Rules on the server | Built (`app/Models/RecordRules.php`) |
| The database refuses wrong links, duplicates and dates | Built and tested |
| `idempotency_keys` | Not built. It belongs to the new requests |
| New requests per action, one revision per record, pages that read the tables | **Not built.** Needs Al (paths) and Nykko (pages) |

One step differs from this plan. The pages still read the shared records, and each save is copied to the tables, as
residents and document requests already are. So no page had to change, but two copies exist for now. They are saved
together or not at all, and `php scripts/check_record_tables.php` compares them.

Two changes to the draft: a Draft Census cycle may lack a reference date, and an enumerator may lack a staff account,
because the pages allow both. Decision 1 below is therefore still open. Decisions 2 and 3 follow the recommendation.
Decision 4 still follows the page: only a death can be corrected.

## What we propose

Move these records out of `shared_records` (one JSON text per item) into 18 real
tables, and move their rules from the browser to the server. Do it in three
stages, before real residents are entered.

**Why now:** on 24 December 2026 the database held no residents, households, life
events or Census records. There is nothing to convert. Once real records exist, each
stage also needs a tested conversion.

## Why the present setup is not enough

| Problem | Example |
|---|---|
| Rules run only in the browser | The Secretary role may manage the Census but not finalize it. The server checks only the first permission, so a request sent without the page could finalize it. |
| The database cannot check links | It accepts a household member who does not exist, or a resident in two households. |
| Everything is loaded at once | Every staff page downloads all shared records its account may read. |
| The unused tables do not fit | They allow 14-character IDs, but the pages make 26-character ones. Transfers, absences and address changes are missing from the life event types. |

## Decisions we need

Please answer these first. The draft follows the recommendation in each row.

| # | Question | Recommendation | Who decides |
|---|---|---|---|
| 1 | Must an enumerator have a staff account? The Census page can now add one without a login. | Yes. The guide asks for an active account with Census permission. | Kylle, Al |
| 2 | May a date be left empty when nobody knows when a person joined a household? | Yes, shown as "not known". A guessed date would look like a fact. | Barangay |
| 3 | May a household number be used again after everyone has left? | No, as the pages work today. | Barangay |
| 4 | Which life events can be corrected after approval? Today only a death can. | All events that changed a record, using the same steps. | Kylle, barangay |
| 5 | How do pages save? | One request per action, such as "transfer member", instead of sending changed records. Only then can the server check the rule. | Kylle, Al, Nykko |
| 6 | Are A06 (sensitive fields), A08 (files) and A10 (Census) approved? | The guide requires them for these modules. Confirm before each stage. | Team |

## The tables

```mermaid
erDiagram
  residents ||--o{ household_members : "is member"
  households ||--o{ household_members : "has"
  households ||--o{ household_head_changes : "head history"
  households ||--o{ families : "contains"
  families ||--o{ family_members : "has"
  residents ||--o{ family_members : "belongs to"
  households ||--o{ occupancies : "lives in"
  dwellings ||--o{ occupancies : "is home of"
  residents ||--o{ life_events : "has"
  life_events ||--o{ life_event_decisions : "decided by"
  life_event_decisions ||--o{ life_event_effects : "changed"
  life_events |o--o{ household_members : "ended"
  residents ||--o{ resident_merges : "merged"
  census_cycles ||--o{ census_periods : "opened"
  census_cycles ||--o{ census_assignments : "enumerators"
  census_cycles ||--o{ census_entries : "counted"
  census_cycles ||--o{ census_versions : "finalized"
  census_cycles ||--o{ census_events : "steps"
  residents ||--o{ census_entries : "counted as"
```

| Table | Holds | Rule the database itself enforces |
|---|---|---|
| `households` | Label, purok, head, facilities | A label is used once per purok |
| `household_members` | Who belonged where, from when to when | One current household per resident |
| `household_head_changes` | Earlier heads and the reason | |
| `families` | Family name and household | |
| `family_members` | Family membership with dates | One reference person per family, one main family per resident |
| `dwellings` | The physical house and its one photo | An address is used once per purok |
| `occupancies` | Which household lived where, and the rental details | One current home per household. A home may have several households. |
| `life_events` | The report and its status | One active birth and one active death per resident |
| `life_event_decisions` | Approval, rejection, correction | An event cannot be approved twice |
| `life_event_effects` | Each value an approval changed: old and new | |
| `resident_merges` | Duplicates that were merged | A record is merged away only once |
| `census_cycles` | Year, reference date, status | One cycle per year |
| `census_periods` | Each time collection was opened | Public collection is open in one cycle only |
| `census_assignments` | Enumerator of each purok | One current enumerator per purok in a cycle |
| `census_entries` | Who was counted, and corrections | A submission is counted once per cycle |
| `census_versions` | Each finalized result | |
| `census_events` | Steps of a cycle | |
| `idempotency_keys` | Saves already carried out | The same save cannot run twice |

They replace eight tables that no code uses: `households`, `household_members`,
`families`, `family_members`, `properties`, `life_events`, `census_cycles` and
`census_records`. The migration stops if any of them holds a row.

### Three choices to review

1. **History is kept as dated rows.** Moving a person ends one row and starts
   another. Nothing is overwritten.
2. **Finalized Census results never change.** `census_entries` only grows. A version
   remembers the last entry and the last merge that existed when it was made, so later
   corrections and merges do not affect it.
3. **A correction does not undo newer work.** `life_event_effects` records what an
   approval changed. If one of those records has changed since, the correction stops
   and staff must settle it first.

The website account will be able to add rows to the decision, effect, merge, head
change, Census entry, version and event tables, but not edit or delete them.
Restricted answers (4Ps, IPs, income, landlord name) stay encrypted.

## Rules the server must check

These are in `resident-workflow.js` today. The page may keep its checks for quick
feedback, but the server's answer counts.

| Action | Main rules | Page function |
|---|---|---|
| Save household | The head is a verified member. A minor head needs a reviewer and a reason. An occupied address changes only by moving. | `saveHouseholdHead` |
| Transfer member | Reason and date. Not the current head, and not while in a family of the old household. The date is not before the current membership. | `transferHouseholdMember` |
| Save family | Members are verified and in that household. | `saveFamilyGroup` |
| Save dwelling | An occupied address cannot be changed. | `saveDwelling` |
| Move in, move out | No overlap with earlier dates. Members' addresses follow the household. | `moveIn`, `moveOut` |
| Report event | The date fits the birth date and earlier events. | `recordLifeEvent` |
| Decide event | **A different person** from the one who reported it. All effects are saved together or not at all. The head is flagged, never replaced. | `reviewLifeEvent` |
| Correct event | Stops if a listed record changed later. | `correctDeath` |
| Change cycle status | Separate permissions to manage, finalize and reopen. Not final before the reference date. | `transitionCensus`, `reopenCensus` |
| Open, close collection | Valid dates and a reason. | `setCensusChannel` |
| Count a resident | An approved submission received while collection was open. Age on the reference date. | `confirmCensusEligibility` |
| Correct Census | Adds an entry and a version. | `correctCensus` |
| Merge duplicates | Same household and status. Ends the archived record's current memberships. | `mergeResidents` |

For every action:

- The page sends the `revision` it opened. If it is outdated, the server answers 409
  and changes nothing. The guide's 412 needs approval A04 first.
- The page sends a new request key. A repeated key returns the first result.
- The server locks `shared.revision` first, then residents, households, families,
  dwellings and occupancies, each in ID order, so two saves cannot block each other.
- The record, its history and the audit entry are saved in one transaction.
- `MinorGuard` and `FieldVault` apply to every answer sent to a page.

## Proposed requests

Paths follow the guide's cards. They start with `/api` now, and `/api/v1` after A04.

| Stage | Requests |
|---|---|
| 1 | `GET`, `POST /households`, `/families`, `/dwellings`; `PATCH` for each ID; `POST /households/{id}/transfers`; `POST /dwellings/{id}/occupancy-changes`; `POST /duplicate-cases/{id}/decisions` |
| 2 | `GET`, `POST /life-events`; `POST /life-events/{id}/decisions` |
| 3 | `GET`, `POST /census/cycles`; `PATCH /census/cycles/{id}`; `POST` for period actions, assignments, decisions and corrections; `GET` a saved version |

The present router already supports these. Al owns the list of paths, so please
confirm the names with Al.

## Stages

Each stage is finished, tested and reviewed before the next one starts.

| Stage | Work | Finished when |
|---|---|---|
| 1. Households | All tables of stages 1 and 2, since memberships name the event that ended them. Households, families, dwellings, occupancy and merges on the server. | Two staff transferring the same person at once: one succeeds, one is refused, nothing is half saved. Moving out and in keeps the history. |
| 2. Life events | Report, decide and correct on the server. | The reporter cannot approve. A wrong date changes nothing. Correcting a death after a later move does not undo that move. |
| 3. Census | Cycles, collection, assignments, counting, versions. | A Secretary account cannot finalize. A finalized result stays the same after a correction, a merge or a household move. Midnight and birthday cases pass. |

For every stage:

1. Kylle reserves the migration number and Al reviews the tables.
2. A new database and an upgraded one must be identical.
3. **No page may show two versions of the truth.** The old collection is removed from
   `SharedState` in the same stage. Until K-05 adds paging, the server gives pages the
   same data shape they read today.
4. Nykko agrees the changes to `resident-workflow.js` and the pages, and checks them.
   The design and the credits stay as they are.
5. Backup, restore and the tests of earlier stages are run again.

## Who does what

| Person | Please review |
|---|---|
| Kylle | Tables, migration order, decisions 1, 4 and 5 |
| Al | Paths, the dwelling photo as an `evidence_files` row, event counts for reports, purok links |
| Nykko | The page functions above, error messages, how pages behave after a refused save |
| Barangay | Decisions 2, 3 and 4 |

## Not in this plan

- **Submissions and Census visits** stay in `shared_records` and move with K-04. Until
  then `census_entries` keeps their IDs as text, which the database cannot check.
- **Full resident records and paging** (K-05). `residents` keeps its main details.
- **Businesses:** Al's area.
- **Old-record imports** (K-09).
- Whether the blotter page stays, the PHP and MariaDB versions, and the database name.

## What was tested

The draft was imported on MariaDB 10.4.32, the version now in use, after the
present 1.8.0 tables. All 45 checks passed. They cover the database rules in the
table above, several transfers on one day, and a finalized Census that stayed the
same after a correction, an exclusion and a merge. It was not tested on MariaDB
10.11, the version the guide proposes. The server rules and page changes are not
written, so they are not tested.

## Review

| Reviewer | Decision | Date | Remarks |
|---|---|---|---|
| Kylle | | | |
| Al | | | |
| Nykko | | | |
