# Operations Service Report — Internal Omni-Search & Payment Webhook Replay

**Date:** 2026-12-09  
**Service:** `codebridge-services/operations-service`  
**Branch:** `feat/billing-security-rate-limiting-2026-12-07`

---

## 1. Summary of Changes

Added internal service-to-service endpoints in `operations-service` (explicitly authorized by the user) so `auth-service` can aggregate POS receipts and POS payment webhook delivery logs without crossing microservice database boundaries:

1. **`GET /api/v1/internal/search`**
   - Searches `sales` (`receipt_number`, `offline_id`, `customer_name`, `internal_reference`) using `SchemaGuard::escapeLike()`.
   - Returns sanitized POS invoice/receipt summaries (`id`, `invoice_number`, `amount`, `currency`, `status`, `tenant_id`, `source`).

2. **`GET /api/v1/internal/deliveries`**
   - Lists `payment_webhook_events` joined with `tenant_payment_provider_accounts` (Bakong KHQR / ABA PayWay), supporting `provider`, `status`, `event_type`, `tenant_id`, `from`, `to`, and `per_page` filters.
   - Strips sensitive keys (`signature`, `hash`, `api_key`, `secret`, `token`, `access_token`) from `verified_payload`.

3. **`POST /api/v1/internal/deliveries/{id}/replay`**
   - Locks the `payment_webhook_events` row (`lockForUpdate()`) inside `DB::transaction()`.
   - Skips already-`processed` events (`status: 'duplicate'`, `applied: false`) to prevent double settlement.
   - Rejects events missing `verified_payload` with HTTP `422` (`REPLAY_REQUIRES_MANUAL_INVESTIGATION`).

All three routes are protected by `InternalServiceAuthMiddleware` (`X-Internal-Service-Token`) and `throttle:120,1`.

---

## 2. Files Added / Modified

- `app/Http/Controllers/Internal/InternalOperationsSyncController.php`
- `routes/api.php`
- `tests/Feature/Internal/InternalOperationsSyncTest.php`

---

## 3. Verification

- **Targeted Internal Tests:** `InternalOperationsSyncTest` (**3 passed, 19 assertions**)
- **Full `operations-service` Suite (`php artisan test`):** **130 passed (768 assertions), 0 failed**
- **Code Style (`./vendor/bin/pint --test`):** **Passed**
- **Dependency Audit (`composer audit --locked`):** **0 security vulnerability advisories**
