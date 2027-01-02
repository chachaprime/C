-- Run once on an existing MySQL database BEFORE deploying the renamed migration files.
-- This updates Laravel migration history only; it does not alter application data or schema.
START TRANSACTION;
UPDATE migrations SET migration = '2026_12_29_000044_create_personal_access_tokens_table' WHERE migration = '2026_12_29_000003_create_personal_access_tokens_table';
UPDATE migrations SET migration = '2026_12_29_000045_add_fulfillment_status_to_order_items' WHERE migration = '2026_12_29_000004_add_fulfillment_status_to_order_items';
UPDATE migrations SET migration = '2026_12_29_000046_create_delivery_assignments_table' WHERE migration = '2026_12_29_000005_create_delivery_assignments_table';
UPDATE migrations SET migration = '2026_12_29_000047_add_delivery_proof_fields_to_delivery_assignments' WHERE migration = '2026_12_29_000006_add_delivery_proof_fields';
UPDATE migrations SET migration = '2026_12_29_000048_add_review_history_to_seller_adjustment_proposals' WHERE migration = '2026_12_29_000007_add_review_history_to_seller_adjustment_proposals';
UPDATE migrations SET migration = '2026_12_29_000049_create_payment_webhook_events_table' WHERE migration = '2026_12_29_000007_create_payment_webhook_inbox_table';
UPDATE migrations SET migration = '2026_12_29_000050_add_payment_webhook_processing_controls' WHERE migration = '2026_12_29_000008_add_payment_webhook_processing_controls';
UPDATE migrations SET migration = '2026_12_29_000051_scope_payment_webhooks_by_environment' WHERE migration = '2026_12_29_000024_scope_payment_webhooks_by_environment';
UPDATE migrations SET migration = '2026_12_29_000052_create_delivery_rate_cards_table' WHERE migration = '2026_12_29_000009_create_delivery_rate_cards_table';
UPDATE migrations SET migration = '2026_12_29_000053_add_origin_coordinates_to_delivery_rate_cards' WHERE migration = '2026_12_29_000011_add_origin_coordinates_to_delivery_rate_cards';
UPDATE migrations SET migration = '2026_12_29_000054_create_payment_provider_accounts_table' WHERE migration = '2026_12_29_000031_create_payment_provider_accounts_table';
UPDATE migrations SET migration = '2026_12_30_000073_create_production_work_order_costs_table' WHERE migration = '2026_12_30_000050_create_production_work_order_costs_table';
UPDATE migrations SET migration = '2026_12_30_000074_create_distributor_sales_targets_table' WHERE migration = '2026_12_30_000052_create_distributor_sales_targets_table';
UPDATE migrations SET migration = '2026_12_30_161000_create_supplier_purchase_returns_tables' WHERE migration = '2026_12_30_160000_create_supplier_purchase_returns_tables';
UPDATE migrations SET migration = '2026_12_30_171000_create_supplier_quality_claims_table' WHERE migration = '2026_12_30_170000_create_supplier_quality_claims_table';
UPDATE migrations SET migration = '2026_12_30_182000_create_supplier_contracts_table' WHERE migration = '2026_12_30_180000_create_supplier_contracts_table';
UPDATE migrations SET migration = '2026_12_29_000005_add_effective_to_commission_rules' WHERE migration = '2026_12_29_000005_add_effective_to_to_commission_rules';
COMMIT;
