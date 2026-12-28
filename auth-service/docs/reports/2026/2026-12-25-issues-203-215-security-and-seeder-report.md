# Auth Service Daily Engineering & Security Report — 2026-12-25

- **Date / Time (When):** 2026-12-25 (15:00–15:25 ICT / UTC+7)
- **Service:** `codebridge-services/auth-service`
- **Branch:** `fix/issues-203-215-auth-security-2026-12-25`
- **Scope:** Google Sheet `ISSUe` #203–#215 remediation, review fixes, local Docker DB/Redis verification, smoke tests, and security checks.

---

## 1. Change Log — Where, When, and Why

| Issue | Where (File & Symbol / Lines) | When | Why (Problem & Reason) | What Changed |
| :--- | :--- | :--- | :--- | :--- |
| **#210** | `app/Http/Controllers/Auth/PasskeyController.php` (`testPage()`, L569–L579) | 2026-12-25 | Public debug/preview routes used inline Closures and were registered unconditionally in production, exposing debug routes in `route:list` and blocking `php artisan route:cache`. | Added `PasskeyController::testPage()` guarded by `abort_unless(app()->environment('local'), 404)`. |
| **#210** | `routes/api/auth.php` (L27–L31, L73–L76), `routes/web.php` (L38–L42) | 2026-12-25 | `GET /api/v1/auth/passkey-test`, `GET /api/v1/auth/email/template-preview`, `GET /docs/api/passkey-test`, and `GET /docs/passkey-test` were registered in production/staging routing. | Wrapped all 4 debug/preview routes in `if (app()->environment(['local', 'testing']))` and replaced Closures with `[PasskeyController::class, 'testPage']`. |
| **#211** | `app/Http/Middleware/DeprecatedRouteMiddleware.php` (`handle()`, `resolveReplacementPath()`, L1–L66) | 2026-12-25 | Legacy alias routes duplicated canonical endpoints with no deprecation headers; initial review also caught non-RFC 9745 `Deprecation: true` and unresolved `{roomId}` placeholders. | Created `DeprecatedRouteMiddleware` emitting RFC 9745 `Deprecation: @1798156800`, RFC 8594 `Sunset: Thu, 01 Apr 2027 00:00:00 GMT`, RFC 8288 `Link: <<resolved>>; rel="successor-version"`, and `X-Deprecated-Replacement`, with route-parameter resolution. |
| **#211** | `bootstrap/app.php` (L82–L85), `routes/api/auth.php` (L22–L25, L67–L70, L88–L91), `routes/api/meetings.php` (L86–L88) | 2026-12-25 | Redundant aliases (`POST /auth/two-factor/challenge`, `POST /auth/email/create-link`, `POST /auth/upload-profile`, `POST /meetings/rooms/{roomId}/issues`) needed deprecation notices without breaking existing clients. | Registered `deprecated_route` middleware alias and attached it to the 4 redundant aliases while preserving status codes and payloads. |
| **#211** | `config/cors.php` (`exposed_headers`, L38–L52) | 2026-12-25 | Browser JS could not read the new deprecation headers across origins without CORS exposure. | Added `Deprecation`, `Sunset`, `Link`, and `X-Deprecated-Replacement` to `exposed_headers`. |
| **#215** | `database/seeders/TenantSeeder.php` (`run()`, L113–L234; `syncTenantScopedRole()`, L326–L370) | 2026-12-25 | `TenantSeeder` assigned `role`/`role_id` before creating `tenant_users` memberships, saving `user_roles.tenant_id = NULL` and causing `cashier@sunnycafe.kh` to resolve to `user` instead of `cashier`. | Deferred role assignment until after `tenant_users` membership creation; added idempotent `syncTenantScopedRole()` that cleans stale `tenant_id IS NULL` rows and upserts the active tenant-scoped role. |
| **#210/#211** | `tests/Feature/Security/DebugRoutesAndAliasDeprecationTest.php` (L1–L147) | 2026-12-25 | Needed regression tests for production route omission, RFC 9745 header format, resolved parameters, CORS exposure, and canonical routes. | Added 6 feature/security tests including a fresh `APP_ENV=production php artisan route:list --json` subprocess check. |
| **#215** | `tests/Feature/TenantSeederDemoRolesTest.php` (L1–L58) | 2026-12-25 | Needed idempotent regression coverage for Sunny Cafe demo account tenant-scoped roles. | Added test running `TenantSeeder` twice and asserting `organization`/`cashier` roles, `tenant_id`, `outlet_id`, and zero `NULL`-tenant role rows. |

---

## 2. Local Environment & Infrastructure Verification (2026-12-25)

- **#203 (Local DB):** Re-ran `PlatformModuleSeeder` in `codebridge-auth-service`; verified `platform_modules.financial-management` has `href = '/financial/dashboard'`. *(Frontend `/finance` redirect in read-only `codebridgesfront/next.config.ts` remains pending authorization.)*
- **#215 (Local DB):** Re-ran `TenantSeeder` in `codebridge-auth-service`; verified:
  - `admin@sunnycafe.kh`: `active = true`, `role = organization`, `tenant_id = 6`, `outlet_id = 5`, `user_roles = [{role_id: 3, tenant_id: 6, is_active: 1}]`.
  - `cashier@sunnycafe.kh`: `active = true`, `role = cashier`, `tenant_id = 6`, `outlet_id = 5`, `user_roles = [{role_id: 5, tenant_id: 6, is_active: 1}]`.
- **#205 & #213 (Local Docker Redis):** Ran `redis-check-aof /data/appendonlydir/appendonly.aof.manifest` and `redis-cli ping` on both `codebridge-auth-redis` and `codebridge-operations-redis` — both reported `All AOF files and manifest are valid` and `PONG`, with `codebridge-auth-horizon` healthy and `codebridge-operations-horizon` running.

---

## 3. Verification & Quality Gate Results

| Check | Command | Result |
| :--- | :--- | :--- |
| Code Style (Pint) | `./vendor/bin/pint --test ...` | **Passed** |
| Dependency Security Audit | `composer audit --locked` | **0 vulnerabilities** |
| Smoke Test Suite | `php artisan test tests/Feature/Security/SmokeTestWorkflowTest.php` | **11 passed (259 assertions)** |
| Security Test Suite | `php artisan test tests/Feature/Security/` | **238 passed (2,014 assertions)** |
| Targeted New Tests | `php artisan test tests/Feature/Security/DebugRoutesAndAliasDeprecationTest.php tests/Feature/TenantSeederDemoRolesTest.php` | **7 passed (65 assertions)** |
| Full `auth-service` Test Suite | `php artisan test` | **655 passed, 2 skipped (4,999 assertions)** |

---

## 4. Remaining `Pending` Issues (Read-Only Services — Not Modified)

Per workspace `AGENTS.md` read-only boundaries, the following items remain `Pending` in Google Sheet `ISSUe` until explicitly authorized:
- **#203 (Frontend):** Add `/finance` → `/financial/dashboard` redirect in `codebridgesfront/next.config.ts`.
- **#206 (`operations-service`):** Tighten POS/refund/KDS/table mutation roles in `routes/api/sales.php`.
- **#209 (`operations-service`):** Add `throttle:20,1` on `POST /api/v1/coupons/validate`.
- **#212 (`operations-service`):** Audit and deprecate remaining duplicate operations routes.
- **#214 (`operations-service` / `gateway`):** Send `X-App-Key` alongside `X-Internal-Service-Token` for `/api/v1/internal/security-state/maintenance/global`.
