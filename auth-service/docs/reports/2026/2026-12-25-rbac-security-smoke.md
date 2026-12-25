# Roles, permissions and security review

25 December 2026 · Local auth-service · Branch `fix/issues-203-215-auth-security-2026-12-25`

## Findings and changes

| Area | Risk and outcome | Implementation |
| --- | --- | --- |
| RBAC-07 | A tenant admin could read a hidden, unowned custom role and assign it to staff. Both calls returned 200 and the role granted checkout access. The same calls now return 403. Slug-only assignment returns 422. A stale assignment grants no permissions. | `UserAuthorizationService` scopes role queries and loaded models. `RolePolicy` checks both ownership columns. `UserController` checks the role before writing staff changes. `User` filters active and preloaded roles. |
| Role lists and permissions | The role matrix now reflects tenant roles and preserves roles with matching slugs. Permission IDs accept positive integers and decimal strings. Malformed IDs fail validation before mutation. | `RoleController`, `AdminController`, `UserController`, the role requests and `ValidatesBulkPermissionIds` share visibility rules and bulk validation. |
| SEC-01 and SEC-02 | Tenant administrators remain scoped to their workspace. Invalid date filters return 422. | `SecurityEventController` and `SecurityEventPolicy` distinguish platform and tenant privileges. |
| AUD-01 through AUD-04 | Missing tenant context returns 403 for non-platform users. Audit payloads are redacted. The list supports filters and pagination. | `AuditLogController::index` and `AuditLogResource::toArray` enforce scope and sanitize output. |

The RBAC-07 regression in `tests/Feature/Security/RbacRolesHardeningTest.php` covers unowned and conflicting ownership, valid tenant roles, direct access, cloning, staff assignment and stale grants. CRM, JWT and outlet-manager fixtures now give custom roles a tenant and identify global system roles explicitly. Existing success and rejection assertions were retained.

## Verification

All 12 checks in `./check_rules.sh` passed in Docker after synchronization. The local database check found no active tenant assignments with an unowned custom role or conflicting owner columns.

| Check | Evidence |
| --- | --- |
| Local PHP suite | 667 passed, 2 skipped, 5,192 assertions. The optional real MinIO avatar upload passed separately. No live Kubernetes cluster was available. |
| Focused regressions | 28 passed with 485 assertions across RBAC, security events, audit logs, rate limits and the smoke workflow. A separate temporary RBAC suite passed 29 tests with 206 assertions. These counts overlap the release checks. |
| Dependencies | The Docker volume initially had 65 advisories across 16 packages. Installing the existing lockfile synchronized 42 packages and added one. Installed and locked Composer audits returned zero advisories on the host and in Docker. The host Composer executable reported an available security update. |
| Infrastructure | All five MySQL, Redis and MinIO integration tests passed with 28 assertions. Horizon processed a temporary Redis queue job. The probe was cleared. |
| Frontend | TypeScript passed with no output files. Reviewed the clone endpoint, role updates and matrix refresh in the separate frontend checkout. No frontend changes are included in this branch. |
| Formatting | Pint passed for all changed PHP files. Git whitespace check passed. |

## Local gateway smoke results

A temporary internal gateway used the workspace Nginx configuration and the local auth and operations containers. Login, identity, role lists, role details, presets, permission list and matrix, audit logs, security events, categories, products and logout returned 200. Tenant access to the platform smoke runs returned 403. An unauthenticated identity request returned 401. Super Admin sign-in required its second factor.

| Sample | Result |
| --- | --- |
| Role lists and matrix, three simultaneous requests | 36 of 36 returned 200. Warm p95 was 40.7 ms. |
| Audit logs, security events and categories, three simultaneous requests | 30 of 30 returned 200. Warm p95 was 26.2 ms. |
| Public CSRF endpoint, four simultaneous requests | 11 returned 200 and 9 returned 429. A follow-up request after three seconds returned 200. Nginx returned HTML without Retry-After on 429. Application-level rate-limit tests separately verified JSON and Retry-After. |

The warm read measurements exclude the single login at 451.2 ms. An earlier cold category request took 214.4 ms. These are local observations and do not establish production latency.

## Recording and scope

The local auth database was backed up before applying only the Smoke Tests migration and seeding its checklist. All 60 default scenarios are staging-only. No staging scenarios were run. The dashboard requires a signed-in platform tester with two-factor authentication. No dashboard result was submitted. This report records the local observations without attributing them to a platform tester.
