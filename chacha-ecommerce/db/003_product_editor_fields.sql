-- CHACHA product editor fields (MySQL 8.4). Apply after 002.
ALTER TABLE products
  ADD COLUMN brand VARCHAR(140) NULL,
  ADD COLUMN product_type ENUM('physical','digital') NOT NULL DEFAULT 'physical',
  ADD COLUMN short_description VARCHAR(500) NULL,
  ADD COLUMN seo_title VARCHAR(180) NULL,
  ADD COLUMN meta_description VARCHAR(320) NULL,
  ADD COLUMN shipping_weight_grams INT NULL,
  ADD COLUMN package_length_mm INT NULL,
  ADD COLUMN package_width_mm INT NULL,
  ADD COLUMN package_height_mm INT NULL,
  ADD COLUMN shipping_class VARCHAR(80) NULL,
  ADD COLUMN processing_time VARCHAR(80) NULL;
