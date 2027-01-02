-- CHACHA v0.9: store CMS settings, promotional banners and coupon definitions.
CREATE TABLE IF NOT EXISTS store_settings (
 setting_key VARCHAR(80) PRIMARY KEY,
 setting_value TEXT NOT NULL,
 is_public BOOLEAN NOT NULL DEFAULT FALSE,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS storefront_banners (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 title VARCHAR(160) NOT NULL,
 subtitle VARCHAR(240) NULL,
 image_url TEXT NOT NULL,
 link_url TEXT NULL,
 button_text VARCHAR(40) NOT NULL DEFAULT 'Shop now',
 placement ENUM('home_hero','home_promo','category') NOT NULL DEFAULT 'home_hero',
 sort_order INT NOT NULL DEFAULT 0,
 starts_at DATETIME NULL,
 ends_at DATETIME NULL,
 active BOOLEAN NOT NULL DEFAULT TRUE,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 INDEX idx_banner_live (active,placement,starts_at,ends_at,sort_order)
);
CREATE TABLE IF NOT EXISTS coupons (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 code VARCHAR(40) NOT NULL UNIQUE,
 discount_type ENUM('percentage','fixed') NOT NULL,
 discount_value DECIMAL(12,2) NOT NULL,
 min_order_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
 max_discount_amount DECIMAL(12,2) NULL,
 usage_limit INT NULL,
 used_count INT NOT NULL DEFAULT 0,
 starts_at DATETIME NULL,
 ends_at DATETIME NULL,
 active BOOLEAN NOT NULL DEFAULT TRUE,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 INDEX idx_coupon_live (code,active,starts_at,ends_at)
);
INSERT IGNORE INTO store_settings (setting_key,setting_value,is_public) VALUES
 ('store_name','CHACHA',1),('store_tagline','Everything You Need, All in One Place',1),('default_currency','USD',1);
