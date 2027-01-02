-- CHACHA v0.10: customer account order discounts and coupon redemption ledger (MySQL 8+).
-- This script is run once by the MySQL container on first database initialization.
ALTER TABLE orders
  ADD COLUMN discount_total DECIMAL(12,2) NOT NULL DEFAULT 0,
  ADD COLUMN coupon_id BIGINT UNSIGNED NULL;
ALTER TABLE customer_addresses
  ADD COLUMN country VARCHAR(100) NULL AFTER country_code;
ALTER TABLE orders
  ADD CONSTRAINT fk_orders_coupon FOREIGN KEY (coupon_id) REFERENCES coupons(id) ON DELETE SET NULL;
CREATE TABLE IF NOT EXISTS coupon_redemptions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 coupon_id BIGINT UNSIGNED NOT NULL,
 order_id BIGINT UNSIGNED NOT NULL,
 customer_id BIGINT UNSIGNED NOT NULL,
 discount_amount DECIMAL(12,2) NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_coupon_order (order_id),
 INDEX idx_coupon_customer (coupon_id,customer_id),
 CONSTRAINT fk_redemption_coupon FOREIGN KEY (coupon_id) REFERENCES coupons(id) ON DELETE RESTRICT,
 CONSTRAINT fk_redemption_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
 CONSTRAINT fk_redemption_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
);
