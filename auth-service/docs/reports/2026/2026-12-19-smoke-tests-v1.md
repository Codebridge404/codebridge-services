# CodeBridge POS manual smoke tests · Version 1

19 December 2026 · Local implementation and verification

Open **Super Admin → Testing & Quality → Smoke Tests** at `/super-admin/smoke-tests`. The feature records manual observations. Readiness is informational. No release, payment, external request, job or script is triggered by a checklist step.

**Verification outcome.** All 10 workflow tests passed. The full auth-service suite passed 618 tests, skipped 2 and recorded 4,573 assertions. Frontend lint, type checking and both builds passed. The two-case simulation retained three attempts. The 60 business scenarios still require manual testing in isolated staging. No live data, staging credentials or production traffic were used to run them.

## Setup

Both repositories use the branch `feature/smoke-tests-v1`. The backend base is `origin/demo` at `2fa864d`, and the frontend base is `origin/demo` at `f91fde8`. Separate temporary stashes preserved the changes while each branch fast-forwarded. The pre-existing stash was preserved. Gateway and operations-service were left unchanged. No n8n or Version 2 handlers, schedules, browser automation, CI gates or notifications were added.

### Existing local or isolated staging installation

Use the existing Laravel and Next.js configurations. Confirm the database target and back it up before applying changes. The existing users, role and permission tables and the platform `super_admin` system role must already be present. From the workspace root, run the following in the backend checkout.

```sh
cd codebridge-services/auth-service
php artisan migrate:status
php artisan migrate --path=database/migrations/2026_12_18_000020_create_smoke_test_tables.php
php artisan db:seed --class=SmokeTestSeeder
php artisan route:list --path=smoke-tests
```

The targeted seeder preserves case edits, archived codes and explicit permission revocations. A fresh installation can use the usual full migration and demo seed process described below. The full demo seeder also updates other demo records. Keep it scoped to disposable environments. Verification used temporary databases only. The existing application database has not been migrated.

For private screenshots, provide PHP GD with WebP support and writable persistent storage at `storage/app/private/smoke-tests`. Multiple auth-service replicas need access to the same private files. Files are stored on Laravel's existing private local disk. Keep this directory outside public storage. Configure the web server and PHP to accommodate the 4 MiB file limit plus multipart overhead.

From the frontend checkout, use the existing API base ending in `/api/v1` and its normal public application key. A typical local setup uses the following commands in separate terminals after the database is ready.

```sh
# Terminal 1, from the workspace root
cd codebridge-services/auth-service
php artisan serve --host=127.0.0.1 --port=8219

# Terminal 2, from the workspace root
cd codebridgesfront
NEXT_PUBLIC_API_URL=http://127.0.0.1:8219/api/v1 npm run dev -- --hostname 127.0.0.1 --port 3000
```

Sign in as an authorized platform user. A tester can start from the default **Staging release checklist** suite or select a subset in **Checklist**. Select the environment, enter the branch and commit SHA, choose a tester and start the run. Missing dependencies should be recorded as Blocked with a reason. Mask secrets and personal information before adding any evidence.

### Disposable migration and rollback check

The following uses a new SQLite file in a separate shell. The rollback uses the exact migration path because the organization suite has a later migration. Use this command when the smoke migration belongs to the latest batch, as verified in the disposable databases. It drops all eight smoke-test tables and their data. Back up the database and private evidence together for any environment that contains records worth retaining. A schema rollback alone leaves separately seeded RBAC rows and private files in place. Reapplying a migration cannot reconstruct deleted run history.

```sh
cd codebridge-services/auth-service
export APP_ENV=testing DB_CONNECTION=sqlite DB_URL='' CACHE_STORE=array
export SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array BROADCAST_CONNECTION=null
export REVOCATION_ENABLED=false REVOCATION_CACHE_DRIVER=array
export DB_DATABASE="$(mktemp -d)/qa.sqlite"
touch "$DB_DATABASE"
php artisan migrate
php artisan db:seed
php artisan migrate
php artisan db:seed
php artisan migrate:status
php artisan migrate:rollback --path=database/migrations/2026_12_18_000020_create_smoke_test_tables.php
php artisan migrate
php artisan db:seed
```

The second migration had nothing pending. Both seeds and the reseed after rollback returned 60 distinct codes in 12 modules, 52 P0 cases, 8 P1 cases, 60 suite memberships, 5 platform grants and zero results. SQLite reported no foreign key errors and returned `ok` for its integrity check.

## Changes and verification

Paths below are relative to `codebridge-services/auth-service` unless marked as frontend paths. Line numbers refer to the local implementation.

### Catalog and database

**Problem and previous behavior.** The project had no manual smoke-test catalog or case history. Reusing live case definitions in old reports would let later edits change what an earlier tester saw.

**Location and change.** The migration in `database/migrations/2026_12_18_000020_create_smoke_test_tables.php` adds cases, suites, a suite membership table, runs, run items, results, comments and attachments. The seven models in `app/Models/SmokeTest/` are `SmokeCase.php`, `SmokeSuite.php`, `SmokeRun.php`, `SmokeItem.php`, `SmokeResult.php`, `SmokeComment.php` and `SmokeAttachment.php`. The membership table uses the existing Eloquent many-to-many pattern. Ordered steps and allowed environments are JSON on each case. This keeps the snapshot self-contained and avoids separate tables for two small ordered or fixed lists.

`database/seeders/SmokeTestSeeder.php` in `run()` at line 13 loads `database/seeders/smoke-tests.json`. `database/seeders/DatabaseSeeder.php` registers it at line 28. `app/Http/Controllers/SmokeTest/CatalogController.php` provides overview, environment, case and suite operations, with case editing at line 71, archiving at 86 and suite synchronization at 108.

**Reason and effect.** Codes are unique even after archive. Reseeding inserts missing codes and leaves existing records alone. The supplied cases default to staging. Custom cases can permit staging, local or both. A run accepts 1 to 200 distinct active cases. Production is unavailable. A suite uses its active members. An archived case remains visible in historical snapshots.

**Verification.** Compared all 60 codes, titles, priorities and outcomes directly with the supplied text. Tested a 60-item suite, four pages of results, snapshots, invalid environments, archive, case and suite edits, and repeated seeding. No seeded case received an automatic pass.

### Run history and readiness

**Problem and previous behavior.** There was no durable record of the selected release, who tested it, which attempt failed or whether a later retest resolved the issue.

**Location and change.** `routes/api/super_admin.php` line 24 loads `routes/api/smoke_tests.php`. `app/Http/Controllers/SmokeTest/SmokeController.php` reuses the standard response and audit helpers. `RunController.php` in that folder handles filtering, detail, paginated results, starting, recording, retrying, finalizing and exporting. `app/Services/SmokeTest/SmokeWorkflow.php` implements `create()` at line 18, `current()` at 63, `change()` at 75, `retry()` at 102 and `finalize()` at 111. `app/Services/SmokeTest/Readiness.php` computes the summary at line 11. `app/Http/Resources/SmokeTest/RunResource.php` supplies duration and summary to both list and detail views.

**Reason and effect.** Each selected case starts Pending. Its code, module, title, priority, steps, expected result, prerequisites, cleanup and environments are frozen for that run. The creator comes from authentication. A unique submission UUID prevents duplicate starts. Item versions, transaction locks and a conditional item update prevent a stale writer from silently overriding newer work. A unique item and attempt number preserves prior outcomes. Passed and Failed require observations. Blocked and Skipped require a reason. Only failed, blocked or skipped attempts can be retested. A completed outcome cannot be rewritten. Finalizing locks the entire run, including evidence. A follow-up links back to its parent.

The denominator is the number of selected cases. Only the latest attempt contributes to status counts. Empty runs have null percentages displayed as N/A and cannot be ready. Pending, In Progress and Retest are unfinished. Every P0 without a pass blocks readiness, including an unfinished P0. P1 failures, skips and blockers appear in the review list. A fully recorded run can be finalized with a blocked or review outcome. Finalizing records the decision state and stops duration tracking.

**Verification.** Tested missing observations, invalid transitions, conflicting writes from two users, version mismatches, run and item ownership, duplicate submissions, follow-ups, frozen duration, status filters, empty denominators and all P0 and P1 status combinations. Two clients read the same item version before submitting conflicting edits. The second write received HTTP 409. This exercises optimistic concurrency on SQLite. A separate pair of simultaneous requests through Nginx against MySQL also produced one HTTP 200 and one HTTP 409, with one saved update.
### Permissions, evidence and exports

**Problem and previous behavior.** The general platform role and ordinary request logging could not distinguish five QA actions or safely handle private observations and screenshots.

**Location and change.** `app/Policies/SmokeTestPolicy.php` checks platform membership and role grants in `abilities()` at line 14. `app/Http/Requests/SmokeTest/SmokeRequest.php` maps each request to the necessary actions and validates submitted fields. `database/seeders/RolePermissionSeeder.php` at line 34 keeps smoke grants separate during general role synchronization. `app/Http/Middleware/LogRequestActivity.php` at lines 89, 192 and 257 excludes smoke-test bodies and query values from activity records. `app/Http/Controllers/SmokeTest/EvidenceController.php` handles attempt ownership, comments, uploads and downloads at lines 17, 26, 37 and 65. `app/Services/SmokeTest/RunCsv.php` at line 9 writes one row per attempt.

**Reason and effect.** All endpoints require active platform Super Admin membership and `smoke-tests.view`. The other grants use the same prefix. `manage` controls the catalog, `execute` controls runs and evidence, `assign` controls developer assignment and selection of another tester, and `export` controls CSV. A combined edit requires both applicable grants. The initial system Super Admin role receives all five. Staff choices are limited to active platform Super Admin users, including developer assignees.

The server rejects recognizable credential, token, email, long phone or card number and script patterns. It suppresses submitted payloads in request logs and records action metadata through the existing audit system. The CSV quotes fields and prefixes spreadsheet formula triggers. The UI renders instructions as plain text. Request links use a fixed internal destination. Uploaded PNG or JPEG files must be reviewed, no larger than 4 MiB and no wider or taller than 4,096 pixels. The image service re-encodes them as WebP under randomized private names. Downloads require authorization. Duplicate images on the same attempt are rejected.

**Verification.** Tested view-only, execute-only and assign-only restrictions, tenant denial, explicit grant revocation, invalid images, file size, missing review, private downloads, image history after retest, log exclusion, audit entries, trace lookup and spreadsheet formula protection. Pattern checks cannot identify every unlabelled secret or personal detail. The tester must redact screenshots manually. No OCR or automated pixel masking is included.

### Super Admin experience

**Problem and previous behavior.** Super Admin had no release checklist or report workspace. Request-log search supported request IDs but lacked a trace-ID lookup from a test result.

**Location and change.** In `codebridgesfront`, `components/sidebars/SuperAdminSidebar.tsx` line 91 and `components/super-admin/SuperAdminCommandPalette.tsx` line 41 open `app/super-admin/smoke-tests/page.tsx`. The page uses `lib/api/smokeTests.ts` and the existing authenticated API client. The following components live under `components/super-admin/smoke-tests/`.

| File | Responsibility |
| --- | --- |
| `SmokeTests.tsx` line 24 | Dashboard, Checklist, Suites, Run Tests, History, Failed Tests and Reports |
| `Editors.tsx` line 21 | Case form, suite membership, release metadata and optional original run ID |
| `RunDetail.tsx` lines 50, 100 and 321 | Evidence history, result entry, retest, finalization and read-only reports |
| `Shared.tsx` lines 5, 77 and 156 | Data loading, search filters, pagination, status labels and readiness metrics |

The frontend `components/telemetry/ApiRequestLogsStudioView.tsx` line 50 opens the linked search. The backend `app/Http/Controllers/Security/ApiRequestLogController.php` around line 99 adds trace ID to its existing scoped search.

**Reason and effect.** The screens reuse the existing layout, tabs, modal, form inputs, badges, buttons and cards. Checkboxes only select cases. Search and filters narrow the list while summary percentages continue to use the complete run. The Failed Tests view uses latest outcomes. Starting a retest clears the failed-only filter and keeps the selected case open. Reports are read-only.

**Verification.** A temporary React test mounted the actual components using jsdom and sent authenticated requests to a loopback Laravel server backed by disposable SQLite. It exercised case creation and editing, suite membership and edits, filtered search, creating a run, changing outcomes, adding a comment, retesting through Failed Tests, retaining evidence, finalizing, viewing reports, P1 review, follow-up creation and history. The built page also returned HTTP 200. No browser was connected and macOS denied native control, so a visual browser walkthrough, responsive layout, browser file picker and download behavior remain unverified. The DOM test harness was temporary and introduced no project dependencies.

## API reference

The common prefix is `/api/v1/super-admin/smoke-tests`. All 20 routes use the existing authenticated Super Admin group. JSON responses follow the existing success envelope. Downloads return private file streams.

| Method | Relative path | Use |
| --- | --- | --- |
| GET | `overview`, `environments` | Counts, staff, permissions, modules and allowed environments |
| GET, POST | `cases`, `suites` | List or create cases and suites |
| PATCH, DELETE | `cases/{case}` | Edit or archive a case |
| PATCH | `suites/{suite}` | Rename or replace active membership |
| GET, POST | `runs` | Find runs or create one from a suite or selected case IDs |
| GET | `runs/{run}`, `runs/{run}/results` | Full snapshot with history or paginated results |
| PATCH | `runs/{run}/items/{item}` | Update the current attempt or assign a developer |
| POST | `runs/{run}/items/{item}/attempts` | Start a new retest attempt |
| POST | `results/{result}/comments`, `results/{result}/attachments` | Add a note or reviewed screenshot |
| GET | `attachments/{attachment}` | Download an authorized screenshot |
| POST | `runs/{run}/finalize` | Lock a completed run |
| GET | `runs/{run}/export` | Export all attempts as CSV |

On creation send a fresh `submission_id` UUID, `branch`, `commit_sha`, `environment` and exactly one of `case_ids` or `suite_id`. Optional `tester_id` defaults to the creator. `parent_id` links a follow-up. Mutations use the applicable case, suite, item or run `version`. Comments and uploads use the owning item's version. Refresh after mutations. On HTTP 409 reload the current state and reconcile the edit. Validation errors use HTTP 422.

## Verification record

| Check | Observed result |
| --- | --- |
| `php artisan route:list --path=smoke-tests` | 20 routes registered |
| `php artisan test --filter=SmokeTestWorkflowTest` | 10 passed, 243 assertions in `tests/Feature/Security/SmokeTestWorkflowTest.php` |
| `php artisan test` | 618 passed, 2 skipped, 4,573 assertions in 16.26 seconds |
| `./vendor/bin/pint --test` scoped to all changed PHP paths | Passed |
| `./vendor/bin/pint --test` across auth-service | Failed on 269 unchanged files. No unrelated formatting sweep was applied |
| `composer audit --no-cache --no-interaction` | No dependency vulnerability advisories. Packagist warned that the installed Composer client is outdated |
| `npm run lint` | Passed |
| `./node_modules/.bin/tsc --noEmit --incremental false` | Passed |
| `npm run build:next` and `npm run build` | Next.js and OpenNext production builds passed with a local API base. The existing Google font required network access |
| `git diff --check` in both checkouts | Passed |

### Integration checks after pulling both repositories

The local Docker project used an isolated network with disposable storage, a copy of the pulled source, Nginx, both PHP services, MySQL 8.4, Redis, Horizon and MinIO. No live systems were targeted.

| Check | Observed result |
| --- | --- |
| MySQL migrations, repeat seed and targeted smoke rollback | Reapplied successfully with 60 cases across 12 modules and zero seeded results |
| Redis and Horizon | Redis cache and session round trips passed. A queued probe wrote the matching completion marker |
| MinIO | The separately enabled `test_real_minio_s3_avatar_upload_end_to_end` passed all 3 assertions against the isolated bucket |
| Gateway with an organization account | Sign-in, profile and operations product list returned 200. Smoke overview correctly returned 403 |
| Gateway with a platform account | Created the two-case simulation, recorded results, retested, finalized and downloaded CSV |
| Concurrent writes to the same MySQL item | One HTTP 200 and one 409. Item version advanced once |
| 20 warm overview and detail reads | 16.5 ms p95 and 18.7 ms maximum, measured locally |
| 100 overview requests with concurrency 12 | 88 HTTP 200 and 12 HTTP 429. The limiter remained active at two seconds. After waiting for Retry-After, the overview and saved run both returned 200. All six containers remained running |

### Acceptance simulation

| Stage | Selected | Attempts | Passed | Failed | Readiness |
| --- | ---: | ---: | ---: | ---: | --- |
| SM-001 and SM-006 selected | 2 | 2 | 0% | 0% | Blocked and incomplete |
| SM-001 passed and SM-006 failed | 2 | 2 | 50% | 50% | Blocked |
| SM-006 retested successfully | 2 | 3 | 100% | 0% | Ready |

These were synthetic workflow outcomes on a disposable database. **No conclusion about actual POS release readiness follows from this simulation.** The default suite skipped the optional MinIO and live Kubernetes checks. MinIO passed separately. Live Kubernetes and real browser rendering remain unverified. The latency and burst results describe this bounded local exercise only. No deployment was requested or performed.
