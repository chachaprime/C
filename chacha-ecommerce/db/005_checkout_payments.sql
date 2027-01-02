-- CHACHA checkout and payment foundation (MySQL 8+). Apply after 004_order_operations.sql.
-- This script is run once by the MySQL container on first database initialization.
ALTER TABLE orders
  ADD COLUMN payment_method ENUM('lianlian','cod') NULL,
  ADD COLUMN payment_status ENUM('unpaid','pending','paid','failed','refunded') NOT NULL DEFAULT 'unpaid';
ALTER TABLE order_items
  ADD COLUMN variant_id BIGINT UNSIGNED NULL,
  ADD CONSTRAINT fk_order_items_variant FOREIGN KEY (variant_id) REFERENCES product_variants(id) ON DELETE SET NULL;
CREATE TABLE IF NOT EXISTS payment_transactions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 order_id BIGINT UNSIGNED NOT NULL,
 provider ENUM('lianlian','cod') NOT NULL,
 provider_reference VARCHAR(190) NULL,
 amount DECIMAL(12,2) NOT NULL,
 currency CHAR(3) NOT NULL,
 status ENUM('created','pending','succeeded','failed','refunded') NOT NULL DEFAULT 'created',
 provider_payload JSON NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
 UNIQUE KEY uq_payment_provider_reference (provider,provider_reference),
 INDEX idx_payment_order (order_id,created_at)
);
CREATE TABLE IF NOT EXISTS customer_addresses (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 customer_id BIGINT UNSIGNED NOT NULL,
 label VARCHAR(80) NULL, recipient_name VARCHAR(120) NOT NULL, phone VARCHAR(40) NOT NULL,
 country_code CHAR(2) NOT NULL, state_region VARCHAR(120) NULL, city VARCHAR(120) NOT NULL,
 postal_code VARCHAR(30) NULL, address_line1 VARCHAR(255) NOT NULL, address_line2 VARCHAR(255) NULL,
 is_default BOOLEAN NOT NULL DEFAULT FALSE, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
 INDEX idx_customer_addresses (customer_id,is_default)
);
