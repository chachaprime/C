-- CHACHA v0.7: LianLian Global Acquiring hosted cashier.
-- Keep legacy COD enum values only so historical records remain readable;
-- the new checkout API and UI accept LianLian only.
ALTER TABLE payment_transactions
  ADD COLUMN merchant_transaction_id VARCHAR(64) NULL AFTER provider_reference;
CREATE UNIQUE INDEX uq_payment_merchant_transaction ON payment_transactions (merchant_transaction_id);
