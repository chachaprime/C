# CHACHA payment integration architecture

**Status:** design baseline only — no gateway is connected and no payment execution is enabled.

**Scope:** provider-neutral architecture for the CHACHA marketplace using the existing Laravel API and MySQL database. This document deliberately does not assume that a candidate provider is approved for a country, legal entity, checkout method, or settlement currency.

## 1. Current repository baseline

The existing customer-order migration creates an `orders` record with `status`, `payment_status`, `payment_method`, `currency_code`, and monetary totals (`subtotal`, `shipping_total`, `tax_total`, `grand_total`). These are order-level fields. They are not a provider transaction ledger, a verified webhook inbox, or a settlement/reconciliation ledger.

Do not reinterpret historical `payment_status` values as proof of a gateway capture. Existing order and finance reporting must continue to work unchanged while payment integration is designed.

## 2. Proposed bounded components

1. **Payment orchestration** — creates an internal payment attempt against an existing order after the server revalidates the order amount, currency, order state, and customer ownership.
2. **Provider adapter** — implements one documented provider product at a time. It maps provider-specific requests/responses to CHACHA's internal contract.
3. **Webhook inbox** — authenticates the provider notification using the exact documented signing scheme over the raw request body, stores a durable event identity, and queues processing.
4. **Payment ledger** — records attempts, captures, failures, voids and refunds as separate provider-referenced financial events. Never overwrite history to make a payment appear successful.
5. **Reconciliation** — imports or fetches provider settlement data and compares gross amount, fees, net amount, refunds, currency and settlement reference against internal records.
6. **Audit and operations** — records actor, timestamps, state transitions, verification outcomes and reconciliation exceptions without logging secrets or full payment payloads.

## 3. Proposed MySQL entities (not yet migrations)

Create these only after the first provider's contract and the existing order/payment lifecycle have been reviewed.

| Entity | Purpose | Key design points |
|---|---|---|
| `payment_provider_accounts` | One merchant integration per legal entity, market and environment | Provider code, account reference, country, environment, enabled state; secret values stay in deployment secret storage, not this table |
| `payment_intents` | CHACHA's internal request to collect an order amount | Order FK, immutable amount in minor units, ISO currency, customer, expiry, idempotency key, state |
| `payment_transactions` | Provider attempt and financial outcome | Intent FK, provider transaction reference, transaction type, amount, currency, status, provider account |
| `payment_webhook_events` | Durable webhook inbox and deduplication | Provider/account scope, event ID, payload hash, signature result, received/processed timestamps, processing state; redact or minimize payload storage |
| `payment_refunds` | Refund requests and provider results | Original transaction FK, amount, currency, reason, provider refund reference, state |
| `payment_reconciliation_items` | Imported provider settlement rows and matching outcome | Provider settlement reference, transaction reference, gross, fee, net, currency, settlement date, match status |

**Money representation:** store values as integer minor units (for example, cents/fils where the currency defines them) plus an ISO 4217 currency code and the currency exponent used. Do not use JavaScript or PHP floating-point values for financial calculations. If legacy order totals remain decimal(14,2), convert with decimal-safe arithmetic and validate currency precision at the boundary. Do not silently round unsupported precision.

## 4. State model

Keep order fulfilment state, payment state, and provider settlement state independent.

- Payment intent: `created` → `requires_action` / `processing` → `succeeded`, `failed`, `cancelled`, or `expired`.
- Transaction: provider-specific authorization, capture, void, refund, and reversal events remain separate records.
- Reconciliation: `unmatched`, `matched`, `amount_mismatch`, `currency_mismatch`, `duplicate`, or `needs_review`.

A browser success/return URL is informational only. It must never mark an order paid. A payment becomes successful only after a verified server-to-server event or a server-side provider status lookup, matched to the expected order, amount, currency, merchant account and provider transaction reference.

Do not let an old `processing` callback overwrite a later `refunded` or `failed` terminal state. Use a documented provider state mapping, transaction history and atomic conditional transitions.

## 5. Webhook security requirements

- HTTPS only; accept POST only; apply request size limits and strict content-type/schema validation.
- Verify each provider's exact documented signature using the raw request bytes before trusting any event fields. Use a constant-time comparison or the provider's maintained verification library.
- Check authenticated timestamps/replay windows only when the provider's protocol supports them. Do not invent a generic signature algorithm.
- Persist event identity under a unique constraint scoped to provider and merchant account. Bind the event ID to a payload hash; if the same ID arrives with different content, flag it for investigation rather than treating it as a normal duplicate.
- Acknowledge an authenticated duplicate only after its original event is durably recorded; do not repeat side effects.
- Do not assume events arrive in order. Fetch the provider's current transaction state when the provider contract supports it.
- Rate-limit receivers, redact credentials/signature headers, and never log full card data, secrets, or unnecessary personal data.
- Keep webhook secrets in the deployment secret manager/environment, outside Git and frontend bundles. Define rotation and revocation procedures.

## 6. Idempotency and concurrency

- Generate a server-side idempotency key for each intended payment operation; do not trust a client-supplied amount or arbitrary key as authorization.
- Enforce unique database constraints for provider account + provider transaction reference and provider account + provider event ID.
- Use database transactions and row-level locks/conditional updates around payment state transitions and order payment-status synchronization.
- A repeated checkout request with the same idempotency key must return the existing intent/result, not create another charge.
- Refunds are separate idempotent operations with their own key and provider reference.
- Make fulfilment dispatch a separate idempotent effect triggered only after verified payment success (or the explicit COD policy).

## 7. Multi-country and COD rules

- Resolve the market and legal merchant entity from trusted order/account configuration, not from arbitrary browser input.
- Record presentment currency and settlement currency separately where the provider contract supports conversion; preserve provider exchange-rate and fee evidence.
- Store provider account, environment, country, and currency on every payment attempt so historical records remain interpretable after configuration changes.
- COD is not an online gateway capture. Track rider collection, cash handover, discrepancy and reconciliation as a separate cash-collection workflow.
- Do not assume PayFast, HBL, Lian Lian Pay, Alipay, WeChat Pay, PingPong or Payoneer Checkout supports every CHACHA market or merchant entity. Verify each exact product and contract before implementation.

## 8. Required test cases before sandbox approval

1. Client changes the order amount, currency, discount or shipping after checkout creation — server rejects the mismatch.
2. Browser return URL is called without a verified provider result — order remains unpaid.
3. Missing, invalid, malformed or tampered webhook signature — no financial state change.
4. Exact duplicate webhook delivered concurrently — one financial effect only.
5. Same event ID with a different payload hash — flagged/rejected, no second effect.
6. Valid event for another merchant account/order — rejected by account and order binding.
7. Events delivered out of order, including success followed by refund — ledger remains consistent.
8. Provider timeout after request submission — retry uses the same idempotency key and does not create a second charge.
9. Amount or currency differs from the internal intent — held for review, not marked paid.
10. Refund partial/full, duplicate refund request and provider refund failure — all remain auditable.
11. Settlement row has missing, duplicate, fee or net mismatch — reconciliation exception created.
12. Secrets are absent from frontend bundles, Git history, logs and error responses.

## 9. Integration gate — information required

Before building a live adapter, confirm for the selected provider:

- Exact legal merchant entity and country of registration.
- Exact provider product (online checkout, QR, wallet, collection, payout or COD service).
- Official API documentation and sandbox credentials provisioned directly in the secure deployment secret store.
- Supported presentment and settlement currencies, fees, refunds, disputes and settlement schedule.
- Signature format, webhook retry policy, event identifiers and server-side status lookup API.
- Sandbox test account and provider-approved callback URL/domain.

Start with one provider in sandbox, pass the security and reconciliation tests, then obtain explicit approval before any live credentials or production enablement.

## 10. References

- OWASP, [Third Party Payment Gateway Integration Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Third_Party_Payment_Gateway_Integration_Cheat_Sheet.html)
- OWASP, [Webhook Security Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Webhook_Security_Cheat_Sheet.html)
- OWASP Web Security Testing Guide, [Inbound Webhooks](https://owasp.org/www-project-web-security-testing-guide/latest/4-Web_Application_Security_Testing/12-API_Testing/09-Inbound_Webhooks)

This document is an implementation design, not a claim of PCI DSS compliance, provider approval, or legal/regulatory clearance.


## 11. PayFast Pakistan sandbox scaffold (current implementation)

The repository now includes a disabled-by-default Laravel configuration and a hosted-checkout request builder for the PayFast Pakistan integration documented by GoPayFast:

- Sandbox token endpoint: `https://ipguat.apps.net.pk/Ecommerce/api/Transaction/GetAccessToken`
- Sandbox hosted checkout endpoint: `https://ipguat.apps.net.pk/Ecommerce/api/Transaction/PostTransaction`
- Token request fields documented by PayFast: `MERCHANT_ID`, `SECURED_KEY`, `BASKET_ID`, `TXNAMT`, `CURRENCY_CODE`.
- Hosted checkout fields include the access token, basket/amount/currency, customer contact, return URLs and server callback URL.

Implementation files:
- `backend/config/payfast.php`
- `backend/app/Services/Payments/PayFastPakistanHostedCheckout.php`
- `backend/tests/Unit/Payments/PayFastPakistanHostedCheckoutTest.php`

Safety boundaries:
- `PAYFAST_ENABLED` defaults to false and the service accepts only `PAYFAST_MODE=sandbox`.
- Only PKR is accepted by this Pakistan-specific adapter.
- Credentials are read from server environment configuration and are never committed.
- Tests use Laravel's HTTP fake; they do not contact PayFast.
- The builder only returns the provider form action and fields. It does not expose a customer route, persist payment attempts, process callbacks, mark orders paid, or fulfil orders.
- The callback receiver URL is a required future configuration value, but the route is deliberately not registered yet.

**Integration blocker:** the published GoPayFast hosted-checkout guide documents the token and form-post steps, but the accessible guide does not fully specify a verifiable callback signature/hash algorithm or a complete server-side transaction inquiry contract. Do not implement callback success handling or enable the adapter for customers until PayFast supplies the merchant-specific current integration manual, callback verification rules, transaction inquiry endpoint, and sandbox credentials. The `SIGNATURE` field shown in the guide is described as a random value; it must not be mistaken for a cryptographic callback signature.

Official references:
- [GoPayFast merchant onboarding](https://gopayfast.com/get-started/)
- [GoPayFast published hosted checkout / Google Pay integration guide](https://gopayfast.com/wp-content/uploads/google-pay-developer-doc.pdf)

## 12. PayFast readiness diagnostics

A Super Admin-only, read-only diagnostics endpoint is available at:

- `GET /api/v1/admin/access/payments/payfast/readiness`

It reports whether the server-side sandbox settings are present, whether configured endpoints/return URLs use HTTPS, and whether the callback verification, transaction inquiry and verified callback route gates are complete. It returns boolean presence checks only; merchant IDs and secured keys are never returned.

The endpoint deliberately reports `sandbox_checkout_allowed: false` until the missing provider callback and inquiry contract is implemented and covered by tests. The admin Payment Gateway page displays this diagnostic status for Pakistan. It does not make a PayFast request, create a payment, change an order, or enable checkout.


### PayFast sandbox endpoint allowlist

Both the readiness diagnostic and the hosted-checkout service enforce that the token and hosted-checkout URLs use the documented GoPayFast sandbox host (`ipguat.apps.net.pk`) and their exact documented endpoint paths. The service rejects unexpected hosts, paths, URL credentials, nonstandard ports, query strings and fragments before making a network request. It also refuses HTTP redirects on the token request, so merchant credentials are never forwarded through a redirect chain. HTTPS alone is not sufficient: sending the merchant secured key to an arbitrary HTTPS host could disclose credentials. A custom or production endpoint must not be substituted into this sandbox adapter without a separately reviewed provider contract and implementation.

The hosted-checkout adapter also validates customer email syntax, international mobile-number format, and a restricted basket/order reference before making the token request. Invalid values fail closed and are covered by tests; this is input hygiene, not a substitute for server-side order ownership and amount validation in a future checkout controller.


## 13. Provider onboarding register

The market-by-market evidence checklist and status vocabulary are maintained in [`CHACHA-PAYMENT-PROVIDER-ONBOARDING.md`](./CHACHA-PAYMENT-PROVIDER-ONBOARDING.md). It records the exact product and outstanding evidence required for PayFast, HBL, Alipay, WeChat Pay, Lian Lian Pay, PingPong, UAE provider selection and Payoneer Checkout. Candidate names do not imply eligibility or connectivity.

## 14. Provider-neutral event integrity guards

The backend now includes two pure validation helpers; neither performs persistence, acknowledges a webhook, changes an order, or marks a payment successful:

- `App\\Services\\Payments\\PaymentEventMatcher` checks that an already-authenticated `VerifiedPaymentEvent` matches the expected provider transaction reference, integer minor-unit amount and ISO currency. A mismatch throws before a caller can consider a financial state transition.
- `App\\Services\\Payments\\WebhookEventFingerprint` classifies an incoming SHA-256 payload fingerprint as `new`, `duplicate` or `conflict` compared with the fingerprint already stored for the same provider/account/event identity. A same-ID/different-body conflict must be held for investigation; it is not a normal duplicate.

The caller must still authenticate the provider signature over the raw body before constructing a verified event, scope event identity by provider account, persist it under a database unique constraint, and process it transactionally. These helpers deliberately do not define provider signature algorithms, event ordering rules, retry behavior or state transitions. Those remain specific to each provider's official contract.

Unit coverage verifies reference, amount and currency mismatches, invalid expected context, first-seen events, exact duplicates, changed-payload conflicts and malformed hashes.


## 15. Durable webhook inbox foundation

A MySQL-compatible migration and persistence service now provide the first durable inbox boundary:

- Table: `payment_webhook_events`.
- Event identity is unique across `provider_code + merchant_account_ref + provider_event_id`, so separate merchant accounts and providers cannot collide.
- Stored metadata includes the event type, provider transaction reference, SHA-256 body fingerprint, normalized payment status, amount in minor units, currency, provider occurrence time and receipt time.
- The inbox stores no raw webhook body, card data, credentials or signature header. `signature_verified` is set only by the service after it receives a `VerifiedPaymentEvent`; callers must authenticate the exact raw provider request before constructing that value.
- New events enter `received`. Exact repeats return `duplicate` without inserting another row. Reuse of an event identity with a different body fingerprint changes the existing row to `conflict` and records `event_payload_conflict`; the conflict remains quarantined on later deliveries.
- Insert and classification run in a database transaction. A unique composite index is the final concurrency guard; row locking protects classification of an existing event.

Feature tests cover first receipt, exact duplicate delivery, changed-body conflict, provider/account scoping, and invalid identity. The inbox does not yet dispatch jobs, acknowledge HTTP callbacks, verify provider signatures, update orders, or process refunds. Those are separate steps and remain disabled until a provider-specific verifier and transactional processor are implemented and tested.


## 16. Webhook inbox processing lifecycle

The inbox now has an explicit processing lifecycle, separate from payment/order state:

- `received` → `processing` → `processed`
- `processing` → `failed` → `processing` after the retry time
- `processing` → `needs_review` for a quarantined event
- `conflict` remains quarantined and is never claimed by the processor

The processing service uses a row lock when claiming work, increments an attempt counter, records the last attempt time, and supports a bounded retry delay (up to seven days). Completion, failure and manual-review transitions are conditional on the row still being in `processing`, preventing a stale worker from completing or failing an event it no longer owns.

A follow-up migration adds `processing_attempts`, `last_attempt_at` and `available_at`; the original inbox migration is left unchanged for environments where it may already have run.

This is deliberately an inbox work-state foundation only. No queue worker is dispatched, no HTTP webhook endpoint is exposed, and no payment or order status is changed. A provider-specific authenticated handler and reconciliation with an internal payment attempt must exist before a worker can safely process financial effects.



## 17. Raw-body webhook verification boundary

A provider-neutral PaymentWebhookReceiver now orchestrates the verification-to-inbox boundary:

1. It requires a non-empty raw request body and passes the exact bytes plus headers to the selected PaymentGateway::verifyWebhook implementation.
2. It recomputes SHA-256 over those exact raw bytes and rejects the result unless the adapter-returned event fingerprint matches.
3. It obtains the provider identity from the adapter itself and records the event under that provider and the supplied merchant-account reference.

This prevents a caller from accidentally pairing a verified event with a different request body or choosing an unrelated provider code at the inbox call site. The adapter remains responsible for implementing the provider's official signature/authentication algorithm and schema validation. The receiver does not invent a generic signature format and does not itself prove that an adapter is trustworthy.

Feature tests cover the exact-body verification handoff, provider scoping, fingerprint mismatch rejection before persistence, and empty-body rejection. No HTTP route is registered, no provider-specific verifier is enabled, no queue is dispatched, and no payment/order state changes.


## 18. Internal payment attempts foundation

A new MySQL-compatible `payment_attempts` table and Eloquent model establish a durable record for each provider collection attempt without changing the existing order payment fields.

Each attempt stores:
- The owning order, provider code, merchant-account reference and sandbox/live environment.
- A server-generated idempotency key, amount in integer minor units and ISO currency.
- The provider transaction reference when one exists, normalized attempt status and optional hosted-checkout URL/expiry.
- Provider update/completion timestamps and non-secret operational metadata.

Database uniqueness prevents reusing an idempotency key for the same order and prevents a provider transaction reference from being assigned twice within the same provider account and environment. The order-to-attempt relationship is available through `Order::paymentAttempts()`; deleting an order with payment history is restricted.

The lifecycle enum includes pending, requires-action, processing, succeeded, failed, cancelled, expired and needs-review. This migration does not backfill historical orders, create checkout sessions, set an order to paid, or claim that an attempt succeeded. A future orchestration service must lock and revalidate the order, derive the amount using decimal-safe currency conversion, create/reuse the idempotent attempt, and only synchronize order payment status after an authenticated provider result is reconciled against the attempt.


## 19. Payment attempt reservation and orchestration boundary

`PaymentAttemptOrchestrator` reserves a payment attempt under a database transaction and locks the order row before making a decision. It derives the amount from the persisted order total, converts the two-decimal value to integer minor units without floating-point arithmetic, and records provider/account/environment identity plus the caller's idempotency key.

An identical replay returns the original attempt. Reusing a key with different parameters is rejected. A second attempt is blocked while another attempt is pending, requires customer action, processing, or needs review. A failed, cancelled, or expired attempt may be followed by a new attempt with a new key. Only orders whose payment status is `unpaid` can reserve a new attempt.

This is a reservation boundary only: it does not call a gateway, create a hosted checkout, expose a checkout URL, change the order payment status, or mark an order paid. Provider-specific readiness and verified checkout orchestration remain separate gates.

The current orders table stores monetary totals as `DECIMAL(14,2)`. Therefore this service explicitly rejects zero-decimal and three-decimal currencies rather than silently mis-converting them. Supporting those currencies requires a coordinated order-money precision migration before enabling their payment flows.


## 20. Authenticated customer payment-attempt API

`POST /api/v1/customer/orders/{order}/payment-attempts` is protected by Sanctum authentication and a customer ownership check. The customer may select only a registered provider code; merchant-account identity and environment are selected server-side and are never accepted from the request. The endpoint requires an `Idempotency-Key` header, applies a per-user rate limit, and returns only the reserved attempt's safe identifiers and amount fields.

For the current PayFast Pakistan sandbox scaffold, reservation is allowed only when the provider is explicitly enabled in sandbox mode and the merchant credentials are configured. This is not a checkout enablement decision: the endpoint returns `checkout_started: false` and a null checkout URL. It makes no outbound provider request, does not expose credentials, and does not modify order payment status. Ownership failures return not found to avoid disclosing another customer's order.

Feature coverage includes authentication, ownership isolation, unconfigured-provider rejection, provider allowlisting, idempotency replay, required idempotency keys, and the explicit no-checkout boundary.

## 21. Customer payment-attempt history API

`GET /api/v1/customer/orders/{order}/payment-attempts` is protected by Sanctum and verifies that the authenticated customer owns the order. It returns the order's payment attempts newest first, including only the customer-safe attempt identifier, provider code, environment, amount/currency, normalized attempt status and lifecycle timestamps.

The response deliberately omits merchant-account references, idempotency keys, provider transaction references, checkout URLs and internal metadata. An order with no attempts returns an empty `data` array. Ownership failures return 404, and unauthenticated requests are rejected.

This endpoint is a read-only view of CHACHA's internal attempt records. It does not query a provider, verify settlement, initiate checkout, or change payment/order state. Until provider-specific verification and reconciliation are implemented, an attempt status must not be represented as proof that money was received.

## 22. Customer order detail payment history

The existing `GET /api/v1/customer/orders/{order}` detail response now includes a `payment_attempts` array, ordered newest first. It uses the same customer-safe field allowlist as the dedicated history endpoint and excludes merchant-account references, idempotency keys, provider transaction references, checkout URLs and internal metadata. Orders without attempts return an empty array. The existing customer ownership check remains in force before any relations are loaded. This is a read-only presentation of internal attempt state and does not imply provider confirmation, settlement or funds received.

## 13. Webhook isolation by environment

The webhook inbox now stores the provider environment (`sandbox` or `live`) as part of the event identity. Deduplication is scoped by provider, merchant account, environment and provider event ID. Settlement matching also requires the same environment as the internal payment attempt, in addition to provider, merchant account and provider transaction reference.

This prevents a sandbox notification from being matched to a live payment attempt (or vice versa) if a provider reuses transaction-reference values across environments. Existing inbox rows are migrated with the historical default `sandbox`; no payment is settled by the migration.
