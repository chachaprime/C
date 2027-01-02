-- CHACHA order operations, audit timeline and shareable tracking links (MySQL 8+).
ALTER TABLE orders ADD COLUMN IF NOT EXISTS public_tracking_token CHAR(48) NULL;
CREATE UNIQUE INDEX uq_orders_public_tracking_token ON orders(public_tracking_token);
CREATE TABLE IF NOT EXISTS order_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 order_id BIGINT UNSIGNED NOT NULL,
 event_type ENUM('status_change','shipment','payment','note') NOT NULL,
 title VARCHAR(160) NOT NULL,
 description VARCHAR(500) NULL,
 created_by_admin_id BIGINT UNSIGNED NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
 FOREIGN KEY (created_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL,
 INDEX idx_order_events_order_created (order_id,created_at)
);
