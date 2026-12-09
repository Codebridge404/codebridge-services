# Auth Service Report — Super Admin Omni-Search, Renewal Radar, Promo Codes & Delivery Replay

**Date:** 2026-12-09  
**Service:** `codebridge-services/auth-service`  
**Branch:** `feat/billing-security-rate-limiting-2026-12-07`

---

## 1. Summary of Changes

Implemented and hardened three Super Admin operational modules in `auth-service`, plus shared internal HTTP aggregation with `operations-service`:

1. **Global Super Admin Omni-Search (`GET /api/v1/super-admin/search`)**
   - Unified low-latency search across `tenants`, `users`, `outlets`, `store_credit_invoices`, `api_clients`, and POS `sales` (via `operations-service` internal HTTP).
   - Enforces `role:super_admin`, `UserAuthorizationService::hasPlatformSuperAdminRole()`, per-type permissions (`platform.search.*`), `throttle:60,1`, and `LIKE` wildcard escaping.
   - Redacts `q` in `LogRequestActivity` so PII search terms are not stored in `api_request_logs`. Never returns `password`, `pin_code`, or `client_key`.

2. **Subscription Renewal Radar, Grace Period & SaaS Promo Codes**
   - `GET /api/v1/super-admin/subscriptions/expiring?within_days=7|14|30`: inclusive expiring window plus separate `overdue` array.
   - `POST /api/v1/super-admin/subscriptions/{id}/extend-grace-period`: requires `reason`, records `AuditLog` and `SubscriptionBillingEvent`, and never marks unpaid `SubscriptionPayment` rows as `paid`.
   - `GET/POST/PATCH/DELETE /api/v1/super-admin/promo-codes`: platform promo code management with atomic checkout reservation (`lockForUpdate()` in `PlatformSubscriptionPaymentService::initiateCheckout()`), decimal/cent discount calculation, usage limits (`max_total_uses`, `max_uses_per_tenant`, `applies_to_renewals`), and pending-payment safety (`reserved` -> `redeemed` only on verified payment).

3. **Webhook & Notification Delivery Log & Replay**
   - `GET /api/v1/super-admin/deliveries`, `GET /api/v1/super-admin/deliveries/{id}`, `POST /api/v1/super-admin/deliveries/{id}/replay`.
   - Automatically records sanitized inbound platform billing webhook attempts in `platform_delivery_logs`.
   - Replays inbound webhooks through `PlatformSubscriptionPaymentService::processWebhookEvent()` idempotently (cannot double-settle); forwards `ops-{id}` replays to `operations-service`; warns (`duplicate_risk_warning: true`) when replaying `unknown`-status outbound deliveries; audits all replays.

4. **Deduplication & Cleanup**
   - Removed duplicate `monitoring:auth:scheduler:heartbeat` entry in `routes/console.php`.
   - Extracted shared `App\Services\InternalOperationsService` for `operations-service` internal HTTP calls.
   - Extracted `PlatformSubscriptionRadarController::fetchRadarSubscriptions()` for expiring/overdue queries.

---

## 2. Files Added / Modified

- `database/migrations/2026_12_09_000001_add_super_admin_operations_tables.php`
- `app/Models/Billing/PlatformPromoCode.php`
- `app/Models/Billing/PlatformPromoRedemption.php`
- `app/Models/System/PlatformDeliveryLog.php`
- `app/Models/Organization/TenantSubscription.php`
- `app/Services/InternalOperationsService.php`
- `app/Services/Billing/PlatformSubscriptionPaymentService.php`
- `app/Http/Controllers/System/SuperAdminSearchController.php`
- `app/Http/Controllers/System/PlatformDeliveryController.php`
- `app/Http/Controllers/Billing/PlatformSubscriptionRadarController.php`
- `app/Http/Controllers/Billing/PlatformPromoCodeController.php`
- `app/Http/Controllers/Billing/PlatformBillingController.php`
- `app/Http/Middleware/LogRequestActivity.php`
- `routes/api/super_admin.php`
- `routes/console.php`
- `tests/Feature/Security/SuperAdminOperationsApiTest.php`

---

## 3. Verification

- **Targeted Security & Feature Tests:** `SuperAdminOperationsApiTest` (**6 passed, 69 assertions**)
- **Full `auth-service` Suite (`php artisan test`):** **581 passed, 2 skipped (4,022 assertions), 0 failed**
- **Code Style (`./vendor/bin/pint --test`):** **Passed**
- **Dependency Audit (`composer audit --locked`):** **0 security vulnerability advisories**
