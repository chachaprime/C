# CHACHA payment ledger and reconciliation design

**Status:** design baseline; not a live accounting implementation. This document defines the safe next implementation boundary for the provider-neutral payment ledger. It does not enable checkout, create financial balances, or authorize money movement.

## 1. Purpose and scope

The ledger must provide an auditable, append-only record of verified payment and refund facts across providers and merchant accounts. It must support order reconciliation, seller settlement preparation, COD reconciliation and finance review without treating a browser redirect or an unverified notification as evidence of money received.

The first implementation should be read-only with respect to provider connectivity and must not initiate charges, refunds, payouts or bank transfers.

## 2. Source-of-truth hierarchy

1. **Internal order:** records what the customer owes, in the order currency.
2. **Payment attempt:** records one attempt to collect that obligation, including provider, merchant account, amount in minor units and currency.
3. **Verified provider event / authenticated inquiry:** establishes a provider-reported financial fact only after provider-specific authentication and matching.
4. **Ledger journal:** records the accepted financial fact once, immutably, with balanced postings.
5. **Reconciliation result:** compares independent records; it never silently edits a journal or an order to make totals agree.

A VerifiedPaymentEvent must only be constructed by a provider adapter after its documented verification process succeeds. The generic ledger service must not parse raw provider callbacks or decide whether a signature is valid.

## 3. Proposed append-only journal model

Use a journal header plus postings rather than a mutable balance column.

### Journal header

Recommended fields:
- id
- journal_number (unique, internal)
- source_type (for example verified_payment_event, verified_refund_event, authenticated_inquiry, cod_handover)
- source_id (the immutable internal source record ID)
- order_id (nullable only for approved non-order accounting events)
- payment_attempt_id (nullable only where the source is not tied to an attempt)
- provider_code and merchant_account_ref (nullable for non-provider sources)
- provider_reference (nullable where not supplied)
- currency_code (ISO 4217)
- effective_at (provider/business effective time)
- recorded_at (server time)
- status (posted only for the initial scope)
- metadata (sanitized, allowlisted reconciliation context; never secrets or raw card data)

Enforce a unique key on (source_type, source_id) so a verified source can produce at most one journal.

### Journal postings

Recommended fields:
- id, journal_id
- account_code (controlled chart-of-accounts identifier)
- direction (debit or credit)
- amount_minor (strictly positive integer)
- currency_code
- created_at

Every posted journal must have at least two postings, all in one currency, and total debits must equal total credits. Do not mix currencies in a journal; FX conversion requires a separately evidenced conversion journal and explicit rate/source.

The exact account mapping (for example payment clearing, receivable, refund payable, provider fees and seller payable) must be approved by finance before posting code is enabled. Do not infer seller payable from gross customer receipts without accounting for fees, refunds, reserves, taxes, shipping and marketplace commission.

## 4. Posting eligibility and idempotency

A payment journal may be posted only when all of the following are true:
- The source is an internally stored VerifiedPaymentEvent or an authenticated server-side inquiry result produced by a provider-specific adapter.
- The provider code and merchant account match the payment attempt.
- The provider transaction reference matches the expected attempt reference using constant-time comparison where applicable.
- The amount in minor units and ISO currency exactly match the attempt and the outstanding order obligation under an explicit allocation policy.
- The source event has not already been posted and has not been quarantined as a conflicting duplicate.
- The event represents a financial state that the provider contract defines as final/settled for the selected flow. An authorization, pending, processing, browser return or generic success label must not be treated as captured funds without a documented mapping.

Perform source locking, matching, journal creation, balanced postings and source-to-journal linkage in one database transaction. A unique constraint is the final concurrency guard; application-level duplicate checks alone are insufficient.

A duplicate with the same source identity and same canonical payload is a no-op. A reused source identity with different content is a conflict and must be quarantined for finance/engineering review. Never overwrite an existing posted journal.

## 5. Refunds, reversals and chargebacks

Refunds and reversals are new source facts and must create new journals that reference the original payment journal. Never delete or mutate the original capture journal. Support partial refunds as separate positive-amount journals, and prevent cumulative accepted refunds from exceeding the captured amount. Chargebacks and disputes require distinct event types and approved account mappings; they must not be mislabeled as refunds.

Until a provider's authenticated refund/inquiry contract and finance account mapping are approved, refund records remain operational evidence only and do not change customer order payment totals or seller balances.

## 6. Order reconciliation

A reconciliation service should produce discrepancies, not repair them automatically. At minimum compare:
- order amount/currency and payment allocation;
- payment attempt amount/currency/provider/account/reference;
- verified provider event or authenticated inquiry state;
- posted journal totals by order and currency;
- refunds, reversals and chargebacks linked to the original capture;
- provider settlement reports and bank settlement evidence when available.

Suggested outcomes: matched, underpaid, overpaid, currency_mismatch, attempt_mismatch, provider_reference_mismatch, duplicate_source, refund_exceeds_capture, missing_provider_evidence, missing_settlement, needs_review.

Every reconciliation run should record its time, input source/version, result, discrepancy codes and reviewer resolution. Manual adjustments must be separate, permission-controlled journals with reason, actor and audit trail; never edit source transactions.

## 7. Order status boundary

The ledger and order fulfillment state are separate concerns. A posted payment journal may be an input to a later order-payment projection, but only after an explicit allocation policy is implemented and tested. Do not mark an order paid from a raw callback, browser return, payment-attempt status alone, or a journal that has not passed reconciliation policy.

For the initial release, keep the existing order state unchanged and expose ledger/reconciliation data to authorized finance roles only.

## 8. Required tests before implementation is enabled

- balanced journal accepted; unbalanced, single-line and mixed-currency journals rejected;
- duplicate source under concurrent requests produces one journal;
- same source ID with changed payload is quarantined;
- wrong provider, merchant account, reference, amount or currency produces no journal;
- pending/processing/authorization events produce no capture journal;
- partial refunds post independently; cumulative refund above capture is rejected;
- original journals remain immutable;
- transaction rollback leaves no partial journal/posting/source link;
- unauthorized users cannot inspect or export finance data;
- reconciliation detects missing, duplicate, mismatched and unsettled records without mutating them;
- COD handover and seller settlement are separate workflows and cannot be inferred from online payment capture.

## 9. Rollout gates

1. Inspect and document the existing database migrations, order money precision, payment-attempt uniqueness and current finance authorization policies.
2. Obtain finance approval for chart-of-accounts and posting mappings.
3. Implement migrations and model-level invariants with tests; do not backfill or mutate historical orders automatically.
4. Implement a provider-neutral posting service that accepts only trusted internal verified-source records.
5. Run tests with synthetic fixtures and reconciliation-only data; no live provider credentials are required.
6. Add read-only finance views and audit exports with role checks.
7. Enable provider adapters only after each provider's verification and inquiry contracts are confirmed and sandbox tests pass.
8. Require explicit production approval before any payment or refund flow is enabled.

**Current blocker:** PayFast's public materials reviewed so far do not define the cryptographic IPN verification algorithm or authenticated inquiry contract. Keep PAYFAST_ENABLED=false and customer checkout disabled until PayFast supplies the merchant-specific technical specification and the provider adapter passes verification tests.

## 10. Repository schema audit (29 December 2026)

The existing Laravel migrations and models were inspected on the current main branch. This audit is a repository review only; no database connection or production schema was queried.

### Existing structures confirmed

- `orders` stores `subtotal`, `shipping_total`, `tax_total` and `grand_total` as `DECIMAL(14,2)`, with a three-character `currency_code`. Its initial `payment_status` default is `unpaid`.
- `payment_attempts` stores `amount_minor` as an unsigned big integer and `currency_code` as three characters. It already has a per-order idempotency unique key and a provider/account/environment/reference unique key.
- `payment_webhook_events` already has provider/account/event identity uniqueness, payload SHA-256, amount/currency, signature-verified marker, processing state, retry timestamps and conflict handling.
- `VerifiedPaymentEvent` validates non-empty event/type/transaction references, non-negative minor-unit amount, uppercase three-letter currency and a SHA-256 payload hash.
- `orders` and `payment_attempts` are separate models; no ledger journal or posting model/table was found in the reviewed migrations.
- The identity seeder currently defines broad `payments.view` and `payments.manage` permissions. It does not yet define separate ledger-view, reconciliation-view, journal-adjustment or refund-review permissions. Existing role grants should not be broadened implicitly.

### Design consequences

1. **Money conversion must be explicit.** Do not multiply a DECIMAL(14,2) order amount by 100 for every currency. Currency exponent/rounding rules must be represented by an approved currency policy, and the conversion must reject values that cannot be represented exactly in the order currency's minor unit.
2. **Do not change the order schema in the ledger foundation migration.** Preserve current order columns and payment status. Link ledger journals to existing order and payment-attempt IDs using nullable foreign keys only where non-order sources are genuinely allowed.
3. **Reuse current idempotency boundaries.** The existing payment attempt and webhook event unique keys are useful, but the journal must independently enforce unique source identity. A webhook inbox row is not automatically a posted financial source.
4. **Keep permissions least-privilege.** Add dedicated permissions only after the finance roles and approval workflow are defined. Do not grant journal adjustment or refund approval to ordinary sellers, suppliers or riders.
5. **Keep the first migration additive.** No historical backfill, order status update, payment attempt rewrite, checkout activation or payout execution is part of the journal foundation.

### Implementation prerequisite

The backend repository's `backend/AGENTS.md` currently requires Laravel Boost setup and a refreshed agent-guidance read before application changes. That setup and a runnable backend environment were not available in this GitHub-only session. Therefore this turn records the schema audit and does not introduce unverified Laravel migrations, models or tests. The next coding session must complete the repository's setup instructions, then add the additive journal schema and tests against the actual configured database drivers.
