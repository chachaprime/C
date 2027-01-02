-- CHACHA advanced catalogue and fulfilment extension (MySQL 8+)
CREATE TABLE IF NOT EXISTS attribute_groups (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(100) NOT NULL UNIQUE,
 code VARCHAR(80) NOT NULL UNIQUE,
 display_type ENUM('text','color','image','button') NOT NULL DEFAULT 'button',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS attribute_values (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 group_id BIGINT UNSIGNED NOT NULL,
 value_name VARCHAR(100) NOT NULL,
 value_code VARCHAR(100) NOT NULL,
 swatch_hex CHAR(7) NULL,
 image_url TEXT NULL,
 sort_order INT NOT NULL DEFAULT 0,
 active BOOLEAN NOT NULL DEFAULT TRUE,
 UNIQUE KEY uq_attribute_value (group_id,value_code),
 FOREIGN KEY (group_id) REFERENCES attribute_groups(id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS product_variants (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 product_id BIGINT UNSIGNED NOT NULL,
 sku VARCHAR(100) NOT NULL UNIQUE,
 barcode VARCHAR(100) NULL,
 option_summary VARCHAR(255) NOT NULL,
 price DECIMAL(12,2) NOT NULL,
 compare_at_price DECIMAL(12,2) NULL,
 cost DECIMAL(12,2) NULL,
 stock_qty INT NOT NULL DEFAULT 0,
 weight_grams INT NULL,
 active BOOLEAN NOT NULL DEFAULT TRUE,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
 INDEX idx_variant_product (product_id)
);
CREATE TABLE IF NOT EXISTS product_variant_values (
 variant_id BIGINT UNSIGNED NOT NULL,
 attribute_value_id BIGINT UNSIGNED NOT NULL,
 PRIMARY KEY (variant_id,attribute_value_id),
 FOREIGN KEY (variant_id) REFERENCES product_variants(id) ON DELETE CASCADE,
 FOREIGN KEY (attribute_value_id) REFERENCES attribute_values(id) ON DELETE RESTRICT
);
CREATE TABLE IF NOT EXISTS product_sourcing (
 product_id BIGINT UNSIGNED PRIMARY KEY,
 supplier_name VARCHAR(190) NULL,
 supplier_sku VARCHAR(120) NULL,
 manufacturer VARCHAR(190) NULL,
 origin_country CHAR(2) NULL,
 hs_code VARCHAR(30) NULL,
 model_number VARCHAR(120) NULL,
 purchase_cost DECIMAL(12,2) NULL,
 internal_notes TEXT NULL,
 FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS product_specifications (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 product_id BIGINT UNSIGNED NOT NULL,
 spec_group VARCHAR(100) NOT NULL DEFAULT 'General',
 spec_name VARCHAR(120) NOT NULL,
 spec_value VARCHAR(500) NOT NULL,
 display_order INT NOT NULL DEFAULT 0,
 is_public BOOLEAN NOT NULL DEFAULT TRUE,
 FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
 INDEX idx_product_specs (product_id,display_order)
);
CREATE TABLE IF NOT EXISTS order_shipments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 order_id BIGINT UNSIGNED NOT NULL,
 carrier_name VARCHAR(120) NOT NULL,
 service_name VARCHAR(120) NULL,
 tracking_number VARCHAR(160) NOT NULL,
 tracking_url TEXT NULL,
 shipment_status ENUM('label_created','picked_up','in_transit','out_for_delivery','delivered','exception','returned') NOT NULL DEFAULT 'label_created',
 shipped_at DATETIME NULL,
 delivered_at DATETIME NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
 INDEX idx_shipment_tracking (tracking_number)
);
-- Seed reusable attribute libraries; safe to run once on an empty attribute catalogue.
INSERT IGNORE INTO attribute_groups (name,code,display_type) VALUES
 ('Color','color','color'),('Size','size','button'),('Material','material','button'),('Pattern','pattern','button');
INSERT IGNORE INTO attribute_values (group_id,value_name,value_code,swatch_hex,sort_order)
 SELECT g.id,v.name,v.code,v.hex,v.sort_order FROM attribute_groups g
 JOIN (SELECT 'Black' name,'black' code,'#252525' hex,1 sort_order UNION ALL SELECT 'Ivory','ivory','#EEE9DC',2 UNION ALL SELECT 'Red','red','#D94A4A',3 UNION ALL SELECT 'Ocean Blue','ocean-blue','#3976B9',4 UNION ALL SELECT 'Sage','sage','#8BA58B',5 UNION ALL SELECT 'Rose','rose','#D98DA3',6 UNION ALL SELECT 'Sand','sand','#C9AE8A',7 UNION ALL SELECT 'Charcoal','charcoal','#62666C',8) v
 WHERE g.code='color';
INSERT IGNORE INTO attribute_values (group_id,value_name,value_code,sort_order)
 SELECT g.id,v.name,v.code,v.sort_order FROM attribute_groups g
 JOIN (SELECT 'XS' name,'xs' code,1 sort_order UNION ALL SELECT 'S','s',2 UNION ALL SELECT 'M','m',3 UNION ALL SELECT 'L','l',4 UNION ALL SELECT 'XL','xl',5 UNION ALL SELECT 'XXL','xxl',6) v
 WHERE g.code='size';
