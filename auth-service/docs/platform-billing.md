# CodeBridge platform billing

This workflow covers CodeBridge plans purchased by tenants. Customer expense tracking lives in the SaaS subscription tracker.

| Area | Before this update | Current behavior |
| --- | --- | --- |
| Client tiers, plans, modules and promo codes | Existing super-admin endpoints | Registration uses active tier limits. Checkout reads the active plan, module assignments, currency and price from Auth and reserves eligible promo usage. |
| Provider accounts | List and create with billing reauthentication | Admins can also rename, disable or rotate credentials with `PATCH /api/v1/super-admin/billing/providers/{uuid}`. Credentials are encrypted and omitted from responses. |
| Trial | Registration created a trial tenant and a pending subscription | Both records use `trial` and share an expiry timestamp. `BILLING_TRIAL_DAYS` defaults to 14. The data migration aligns identifiable legacy registration rows with no attached payment. |
| Checkout and callbacks | Pending checkout and generic HMAC callback | The sandbox simulator uses the same checkout and signature checks. A verified first payment applies the plan once. Duplicate receipts do not extend access. |
| Entitlements | Auth checked subscriptions. Operations could allow requests with missing metadata. | Auth supplies tenant and core modules. Operations uses authenticated Auth context or shared state. It returns `403 MODULE_NOT_SUBSCRIBED` for a confirmed exclusion, `503 MODULE_DISABLED` for a global kill switch, and `503 ENTITLEMENTS_UNAVAILABLE` when it cannot verify access. |
| Lifecycle | Existing expiration and grace jobs | Pending checkout expires after 30 minutes. Active paid subscriptions become past due at expiry, retain access for the default seven-day grace window or a later recorded extension, then lose paid entitlements. Refunds and reversals revoke applied entitlements. An administrative tenant suspension survives payment activation. |
| Renewal and trial reminders | Platform renewal radar | Billing reconciliation delivers in-app reminders to the organization role at 7, 3 and 1 days before paid renewal and at 3 and 1 days before trial expiry. The hourly trial command expires the trial subscription and moves the tenant to the free tier. |
| Delivery monitoring and replay | Inbound delivery logs and an outbound replay that only updated the log | A completed signed callback is reported as a duplicate. Pending or rejected callbacks need a fresh signed provider delivery. A failed in-app billing reminder can be retried while the same billing period is current. Unsupported outbound and unknown-status retries return `422 REPLAY_REQUIRES_MANUAL_INVESTIGATION`. |

## Simulated payments

Enable `BILLING_ALLOW_SIMULATED_PROVIDER` only on a dedicated `local`, `testing`, `staging` or `demo` deployment. Register a `simulated` provider with environment `sandbox` and a test-only signing secret. Select that account during tenant checkout. Submit a sandbox event to `POST /api/v1/billing/webhooks/{providerUuid}` with an HMAC-SHA256 over the exact JSON body and the signature in `X-Signature`. For a paid event, use the configured merchant ID, the returned merchant reference, and the server-issued amount and currency. The feature tests exercise the signed flow without calling a provider.

The simulator has no ABA connection. Live ABA checkout and signature handling require the provider’s current integration documentation and an actual provider account. This workflow enforces plan limits for outlets, registers and users. SKU quotas and external notification replay remain outside the implemented platform workflow.
