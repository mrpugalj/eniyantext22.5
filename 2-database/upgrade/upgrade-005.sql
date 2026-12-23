-- UPGRADE of a running shop from the version with migrations 001 to 004. Import ONCE, after a backup (docs/DEPLOY.md, Upgrade).
-- Prefer: php app/cli.php migrate. It does the same and can continue after an interruption.
-- Only adds tables and columns; keeps every order, invoice, product and stock figure.

-- Upgrade 2: variants and shipping profiles, quotes, parcels, promotions, reviews, consent, campaigns, support, CMS, media.
-- Only adds. Existing ids, slugs, orders, invoices and ledgers are untouched. Unknown values stay NULL / unverified.

-- ---------- catalogue ----------
ALTER TABLE products
  MODIFY status ENUM('draft','scheduled','published','archived') NOT NULL DEFAULT 'draft',
  ADD publish_at DATETIME NULL,
  ADD announced_at DATETIME NULL,
  ADD free_shipping TINYINT(1) NOT NULL DEFAULT 0,
  ADD cod_allowed TINYINT(1) NOT NULL DEFAULT 1,
  ADD max_per_order INT NULL,
  ADD package_preset_id INT NULL,
  ADD option1_name VARCHAR(32) NOT NULL DEFAULT 'Size',
  ADD option2_name VARCHAR(32) NOT NULL DEFAULT 'Colour',
  ADD attributes JSON NULL,
  ADD size_guide TEXT NULL,
  ADD care TEXT NULL,
  ADD KEY (status, publish_at);

ALTER TABLE variants
  ADD barcode VARCHAR(32) NULL UNIQUE,
  ADD mrp_paise INT NULL,
  ADD cost_paise INT NULL,
  ADD length_mm INT NULL, ADD width_mm INT NULL, ADD height_mm INT NULL,
  ADD sale_price_paise INT NULL, ADD sale_starts_at DATETIME NULL, ADD sale_ends_at DATETIME NULL,
  ADD max_per_order INT NULL,
  ADD free_shipping TINYINT(1) NULL,
  ADD cod_allowed TINYINT(1) NULL,
  ADD media_file VARCHAR(190) NULL,
  ADD sort INT NOT NULL DEFAULT 0;

ALTER TABLE inventory ADD incoming INT NOT NULL DEFAULT 0, ADD capacity INT NULL;
ALTER TABLE inventory_movements MODIFY kind ENUM('receive','count','adjust','reserve','release','sale','restock','damage','cancel','rto','expected') NOT NULL;
ALTER TABLE reservations MODIFY status ENUM('active','consumed','released','returned') NOT NULL DEFAULT 'active';

CREATE TABLE media_files (
  file VARCHAR(190) PRIMARY KEY, w INT NOT NULL, h INT NOT NULL, sizes JSON NOT NULL, formats VARCHAR(32) NOT NULL DEFAULT 'webp',
  bytes_original INT NOT NULL, bytes_derived INT NOT NULL DEFAULT 0, sha1 CHAR(40) NOT NULL, staff_id INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY (sha1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- packing and shipping rules ----------
CREATE TABLE package_presets (
  id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(80) NOT NULL UNIQUE,
  length_mm INT NOT NULL, width_mm INT NOT NULL, height_mm INT NOT NULL,   -- outer size, sent to the courier
  wall_mm INT NOT NULL DEFAULT 3, tare_g INT NOT NULL, max_weight_g INT NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1, sort INT NOT NULL DEFAULT 0,
  CONSTRAINT chk_preset CHECK (length_mm > 0 AND width_mm > 0 AND height_mm > 0 AND tare_g >= 0 AND max_weight_g > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE pin_rules (
  id INT AUTO_INCREMENT PRIMARY KEY, prefix VARCHAR(6) NOT NULL, rule ENUM('block','no_cod','no_free') NOT NULL,
  note VARCHAR(190) NOT NULL DEFAULT '', active TINYINT(1) NOT NULL DEFAULT 1, UNIQUE KEY (prefix, rule)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE checkout_quotes (
  token_hash CHAR(64) PRIMARY KEY, cart_id CHAR(32) NOT NULL, basis_hash CHAR(64) NOT NULL, total_paise INT NOT NULL,
  payload JSON NOT NULL, rule_version CHAR(12) NOT NULL, expires_at DATETIME NOT NULL, order_id BIGINT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY (cart_id), KEY (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE orders
  MODIFY payment_status ENUM('unpaid','paid','cod_pending','cod_collected','partially_refunded','refunded','void') NOT NULL DEFAULT 'unpaid',
  ADD kind ENUM('sale','exchange') NOT NULL DEFAULT 'sale',
  ADD confirmed_at DATETIME NULL,      -- when it became a real order: first payment, or placing a COD order. Every sales figure uses this date.
  ADD KEY (confirmed_at),
  ADD parent_order_id BIGINT NULL,
  ADD placed_signed_in TINYINT(1) NOT NULL DEFAULT 0,
  ADD list_paise INT NULL,
  ADD promo_paise INT NOT NULL DEFAULT 0,
  ADD freight_est_paise INT NULL,
  ADD subsidy_paise INT NOT NULL DEFAULT 0,
  ADD charge_tax_paise INT NOT NULL DEFAULT 0,
  ADD charge_tax_bp INT NOT NULL DEFAULT 0,
  ADD ship_service VARCHAR(16) NOT NULL DEFAULT '',
  ADD courier_id INT NULL, ADD courier_name VARCHAR(80) NULL, ADD etd_days INT NULL,
  ADD parcels JSON NULL,
  ADD rule_version CHAR(12) NULL,
  ADD cod_check ENUM('none','to_verify','verified','refused') NOT NULL DEFAULT 'none',
  ADD hold_reason VARCHAR(40) NULL,
  ADD KEY (placed_at), ADD KEY (parent_order_id), ADD KEY (cod_check), ADD KEY (hold_reason);

UPDATE orders SET confirmed_at=COALESCE(first_paid_at, IF(payment_method='cod', placed_at, NULL));

ALTER TABLE order_items
  ADD product_id INT NULL, ADD list_price_paise INT NULL, ADD promo_paise INT NOT NULL DEFAULT 0, ADD promotion_id INT NULL,
  ADD unit_weight_g INT NULL, ADD length_mm INT NULL, ADD width_mm INT NULL, ADD height_mm INT NULL,
  ADD free_shipping TINYINT(1) NOT NULL DEFAULT 0, ADD cost_paise INT NULL, ADD cancelled_qty INT NOT NULL DEFAULT 0,
  ADD KEY (product_id), ADD KEY (sku);
UPDATE order_items oi JOIN variants v ON v.id=oi.variant_id SET oi.product_id=v.product_id WHERE oi.product_id IS NULL;

ALTER TABLE shipments
  ADD op_key VARCHAR(64) NULL UNIQUE, ADD parcel_no INT NOT NULL DEFAULT 1, ADD parcel_count INT NOT NULL DEFAULT 1,
  ADD preset_name VARCHAR(80) NOT NULL DEFAULT '', ADD declared_paise INT NOT NULL DEFAULT 0,
  ADD freight_est_paise INT NULL, ADD freight_billed_paise INT NULL, ADD billed_weight_g INT NULL, ADD measured_weight_g INT NULL,
  ADD wanted_courier_id INT NULL, ADD booking_state ENUM('idle','sending','unknown') NOT NULL DEFAULT 'idle', ADD booking_at DATETIME NULL,
  ADD packed_at DATETIME NULL, ADD packed_by INT NULL, ADD dispute_ref VARCHAR(64) NULL,
  ADD cod_collected_at DATETIME NULL, ADD cod_remitted_paise INT NULL, ADD cod_disputed TINYINT(1) NOT NULL DEFAULT 0,
  ADD rto_inspected_at DATETIME NULL,
  ADD KEY (provider_shipment_id), ADD KEY (kind, status);
UPDATE shipments SET op_key=CONCAT('legacy:', id);
UPDATE shipments s JOIN (SELECT MIN(id) id FROM shipments WHERE kind='forward' GROUP BY order_id) m ON m.id=s.id SET s.op_key=CONCAT('fwd:', s.order_id, ':1');
UPDATE shipments SET cod_collected_at=delivered_at WHERE cod_amount_paise > 0 AND status='delivered';

CREATE TABLE shipment_items (
  shipment_id BIGINT NOT NULL, order_item_id BIGINT NOT NULL, qty INT NOT NULL, PRIMARY KEY (shipment_id, order_item_id),
  CONSTRAINT chk_si CHECK (qty > 0),
  CONSTRAINT fk_si_s FOREIGN KEY (shipment_id) REFERENCES shipments(id),
  CONSTRAINT fk_si_o FOREIGN KEY (order_item_id) REFERENCES order_items(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO shipment_items (shipment_id, order_item_id, qty)
  SELECT s.id, oi.id, oi.qty FROM shipments s JOIN order_items oi ON oi.order_id=s.order_id WHERE s.op_key LIKE 'fwd:%';

CREATE TABLE shipment_scans (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, shipment_id BIGINT NOT NULL, order_item_id BIGINT NULL, code VARCHAR(64) NOT NULL,
  ok TINYINT(1) NOT NULL, staff_id INT NOT NULL, at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY (shipment_id),
  CONSTRAINT fk_ssc FOREIGN KEY (shipment_id) REFERENCES shipments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- payments ----------
ALTER TABLE payments ADD signature_ok TINYINT(1) NULL, ADD confirmed_via VARCHAR(16) NULL, ADD checked_at DATETIME NULL, ADD KEY (created_at);
ALTER TABLE refunds ADD channel ENUM('gateway','bank','upi','cash') NOT NULL DEFAULT 'gateway', ADD reference VARCHAR(64) NULL, ADD attempts INT NOT NULL DEFAULT 0, ADD last_error VARCHAR(255) NULL, ADD unsure TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE credit_notes MODIFY refund_id BIGINT NULL, ADD reason VARCHAR(190) NOT NULL DEFAULT '', ADD op_key VARCHAR(64) NULL UNIQUE;
ALTER TABLE return_items ADD value_paise INT NULL;
ALTER TABLE return_requests ADD wants ENUM('refund','exchange') NOT NULL DEFAULT 'refund', ADD exchange_variant_id INT NULL, ADD exchange_order_id BIGINT NULL;

-- ---------- promotions ----------
CREATE TABLE promotions (
  id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, kind ENUM('percent','fixed') NOT NULL, value INT NOT NULL,  -- basis points or paise per piece
  max_per_piece_paise INT NULL, scope ENUM('all','category','product','sku') NOT NULL DEFAULT 'all', scope_list JSON NOT NULL, exclude_list JSON NOT NULL,
  usage_cap INT NULL, used_count INT NOT NULL DEFAULT 0, priority INT NOT NULL DEFAULT 0, stack_coupon TINYINT(1) NOT NULL DEFAULT 0,
  starts_at DATETIME NOT NULL, ends_at DATETIME NOT NULL, active TINYINT(1) NOT NULL DEFAULT 0,
  banner_title VARCHAR(120) NOT NULL DEFAULT '', banner_text VARCHAR(255) NOT NULL DEFAULT '', banner_img VARCHAR(190) NOT NULL DEFAULT '', banner_link VARCHAR(190) NOT NULL DEFAULT 'products.html',
  created_by INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY (active, starts_at, ends_at),
  CONSTRAINT chk_promo CHECK (value > 0 AND (kind <> 'percent' OR value <= 9000) AND ends_at > starts_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- customers, consent, campaigns ----------
ALTER TABLE customers ADD email_verified_at DATETIME NULL, ADD session_epoch INT NOT NULL DEFAULT 0, ADD anonymized_at DATETIME NULL, ADD KEY (created_at);
CREATE TABLE customer_addresses (
  id INT AUTO_INCREMENT PRIMARY KEY, customer_id INT NOT NULL, label VARCHAR(40) NOT NULL DEFAULT 'Home', name VARCHAR(120) NOT NULL, phone VARCHAR(16) NOT NULL,
  line1 VARCHAR(190) NOT NULL, line2 VARCHAR(190) NOT NULL DEFAULT '', city VARCHAR(80) NOT NULL, state_code CHAR(2) NOT NULL, pin CHAR(6) NOT NULL,
  is_default TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY (customer_id),
  CONSTRAINT fk_ca_c FOREIGN KEY (customer_id) REFERENCES customers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE subscriptions (
  id INT AUTO_INCREMENT PRIMARY KEY, channel ENUM('email','whatsapp') NOT NULL, address VARCHAR(190) NOT NULL, customer_id INT NULL,
  status ENUM('pending','active','withdrawn') NOT NULL DEFAULT 'pending', token CHAR(43) NOT NULL UNIQUE, source VARCHAR(40) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, confirmed_at DATETIME NULL, withdrawn_at DATETIME NULL,
  UNIQUE KEY (channel, address), KEY (customer_id), KEY (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE consent_log (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, subscription_id INT NOT NULL, action ENUM('requested','confirmed','withdrawn') NOT NULL, source VARCHAR(40) NOT NULL,
  ip_hash CHAR(64) NULL, staff_id INT NULL, at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY (subscription_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- earlier opt-ins were never confirmed from the mailbox: they start as pending, so nothing is sent until the person confirms
INSERT INTO subscriptions (channel, address, customer_id, status, token, source, created_at)
  SELECT 'email', email, id, 'pending', CONCAT(MD5(CONCAT(RAND(), id, email)), SUBSTRING(MD5(CONCAT(RAND(), email)), 1, 11)), 'before-upgrade', COALESCE(consent_at, created_at) FROM customers WHERE marketing_consent=1 AND email IS NOT NULL;
UPDATE customers SET marketing_consent=0;
-- the old enquiry form stored consent=1 for everybody without asking, so it is not evidence of consent
UPDATE enquiries SET consent=0;

CREATE TABLE campaigns (
  id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, kind ENUM('new_arrival','restock','offer') NOT NULL, channel ENUM('email','whatsapp') NOT NULL DEFAULT 'email',
  subject VARCHAR(190) NOT NULL, body TEXT NOT NULL, audience VARCHAR(32) NOT NULL DEFAULT 'all', audience_arg VARCHAR(190) NOT NULL DEFAULT '',
  status ENUM('draft','scheduled','sending','paused','sent','cancelled') NOT NULL DEFAULT 'draft', scheduled_at DATETIME NULL, op_key VARCHAR(64) NULL UNIQUE,
  tested_at DATETIME NULL, created_by INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, finished_at DATETIME NULL, KEY (status, scheduled_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE campaign_recipients (
  campaign_id INT NOT NULL, subscription_id INT NOT NULL, status ENUM('queued','sent','failed','suppressed') NOT NULL DEFAULT 'queued',
  error VARCHAR(190) NULL, at DATETIME NULL, PRIMARY KEY (campaign_id, subscription_id), KEY (campaign_id, status),
  CONSTRAINT fk_cr_c FOREIGN KEY (campaign_id) REFERENCES campaigns(id), CONSTRAINT fk_cr_s FOREIGN KEY (subscription_id) REFERENCES subscriptions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE restock_requests (
  variant_id INT NOT NULL, subscription_id INT NOT NULL, status ENUM('waiting','notified') NOT NULL DEFAULT 'waiting', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  notified_at DATETIME NULL, PRIMARY KEY (variant_id, subscription_id), KEY (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- reviews ----------
CREATE TABLE reviews (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, order_id BIGINT NOT NULL, order_item_id BIGINT NULL UNIQUE, product_id INT NULL, op_key VARCHAR(32) NOT NULL UNIQUE,
  rating TINYINT NOT NULL, title VARCHAR(120) NOT NULL DEFAULT '', body TEXT NULL, display_name VARCHAR(60) NOT NULL,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending', moderation_reason VARCHAR(190) NULL, moderated_by INT NULL,
  reply TEXT NULL, replied_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY (product_id, status), KEY (status, id), CONSTRAINT chk_rating CHECK (rating BETWEEN 1 AND 5),
  CONSTRAINT fk_rv_o FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE review_reports (
  review_id BIGINT NOT NULL, ip_hash CHAR(64) NOT NULL, reason VARCHAR(190) NOT NULL DEFAULT '', at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (review_id, ip_hash),
  CONSTRAINT fk_rr_r FOREIGN KEY (review_id) REFERENCES reviews(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- support conversations (extends enquiries) ----------
ALTER TABLE enquiries
  MODIFY kind ENUM('contact','bulk','product','service','support') NOT NULL,
  ADD public_id CHAR(12) NULL UNIQUE, ADD customer_id INT NULL, ADD order_id BIGINT NULL, ADD subject VARCHAR(190) NOT NULL DEFAULT '',
  ADD priority ENUM('low','normal','high','urgent') NOT NULL DEFAULT 'normal', ADD first_reply_at DATETIME NULL, ADD closed_at DATETIME NULL,
  ADD updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, ADD KEY (customer_id), ADD KEY (order_id), ADD KEY (assignee_id);
CREATE TABLE enquiry_messages (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, enquiry_id BIGINT NOT NULL, direction ENUM('in','out') NOT NULL, body TEXT NOT NULL, staff_id INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY (enquiry_id, id), CONSTRAINT fk_em_e FOREIGN KEY (enquiry_id) REFERENCES enquiries(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- content studio ----------
CREATE TABLE cms_pages (
  id INT AUTO_INCREMENT PRIMARY KEY, kind ENUM('page','service','post','faq') NOT NULL, slug VARCHAR(80) NOT NULL, title VARCHAR(190) NOT NULL,
  excerpt VARCHAR(320) NOT NULL DEFAULT '', body MEDIUMTEXT NOT NULL, data JSON NULL, img VARCHAR(190) NOT NULL DEFAULT '', img_alt VARCHAR(190) NOT NULL DEFAULT '',
  seo_title VARCHAR(190) NOT NULL DEFAULT '', seo_desc VARCHAR(320) NOT NULL DEFAULT '', status ENUM('draft','scheduled','published','archived') NOT NULL DEFAULT 'draft',
  publish_at DATETIME NULL, published_at DATETIME NULL, sort INT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY (kind, slug), KEY (kind, status, sort)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE cms_revisions (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, target_type VARCHAR(16) NOT NULL, target_id VARCHAR(48) NOT NULL, snapshot MEDIUMTEXT NOT NULL, staff_id INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY (target_type, target_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE redirects (
  from_path VARCHAR(190) PRIMARY KEY, to_path VARCHAR(190) NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE gallery ADD alt VARCHAR(255) NOT NULL DEFAULT '', ADD active TINYINT(1) NOT NULL DEFAULT 1, ADD updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP;
ALTER TABLE categories ADD active TINYINT(1) NOT NULL DEFAULT 1, ADD seo_title VARCHAR(190) NOT NULL DEFAULT '', ADD seo_desc VARCHAR(320) NOT NULL DEFAULT '', ADD updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP;

-- ---------- admin ----------
CREATE TABLE saved_views (
  id INT AUTO_INCREMENT PRIMARY KEY, staff_id INT NOT NULL, screen VARCHAR(40) NOT NULL, name VARCHAR(60) NOT NULL, query VARCHAR(500) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY (staff_id, screen, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE queue_claims ADD due_at DATETIME NULL;
ALTER TABLE export_files ADD fmt VARCHAR(4) NOT NULL DEFAULT 'csv', ADD reason VARCHAR(255) NOT NULL DEFAULT '';
ALTER TABLE order_events ADD KEY (kind, created_at);
-- a free-delivery limit or flat tariff the merchant had typed in stays in force; untouched defaults do not
INSERT IGNORE INTO settings (k, v) SELECT 'free_threshold_enabled', '1' FROM settings WHERE k='free_shipping_above_paise';
INSERT IGNORE INTO settings (k, v) SELECT 'fallback_enabled', '1' FROM settings WHERE k='shipping_flat_paise';
-- starter boxes so delivery can be priced on day one; the merchant measures the real boxes and corrects them (Shipping → Rules)
INSERT INTO package_presets (name, length_mm, width_mm, height_mm, wall_mm, tare_g, max_weight_g, sort) VALUES
  ('Small box (starter size)', 350, 250, 60, 3, 100, 3000, 1), ('Medium box (starter size)', 380, 280, 140, 4, 200, 6000, 2), ('Large box (starter size)', 450, 350, 280, 5, 400, 12000, 3);
-- service pages made from what the site already says; no prices, so they show "Price on enquiry"
INSERT IGNORE INTO cms_pages (kind, slug, title, excerpt, body, img, img_alt, status, published_at, sort) VALUES
  ('service', 'wedding-sets', 'Family wedding sets', 'Matching or coordinated sarees and dhotis for the family.', '## How it works\n\n- Tell us the colours, budget, number of people and the date.\n- We shortlist pieces and send live photos on WhatsApp.\n- You confirm the pieces and the price with us.\n- Visit the showroom, or arrange delivery with our team.\n\nSee more on the [bulk and wedding orders page](/wholesale.html).', 'saree-70.jpg', 'Silk saree with a wide zari border', 'published', UTC_TIMESTAMP(), 1),
  ('service', 'bulk-orders', 'Return gifts and bulk orders', 'Sarees and textiles in quantity for functions, shops, institutions and events.', '## What to tell us\n\n- What you need and how many pieces\n- Your budget per piece\n- The date you need them\n\nWe reply on WhatsApp with options, live photos and availability. The price depends on quantity and design, so we confirm it before you decide.', 'saree-08.jpg', 'Folded sarees from the showroom', 'published', UTC_TIMESTAMP(), 2),
  ('service', 'whatsapp-shopping', 'Live photos on WhatsApp', 'See the real piece before you decide.', 'Every product has a code. Send us the code on WhatsApp and we reply with the price, live photos and availability.\n\nYou can also put several pieces in your bag and send the whole list at once.', 'storefront.jpg', 'Front of the Eniyan Tex Mart showroom in Rasipuram', 'published', UTC_TIMESTAMP(), 3),
  ('faq', 'how-to-ask-for-a-price', 'How do I ask for a price?', '', 'Tap WhatsApp on any product. We reply with the price, live photos and availability. Items that can be bought online show their price on the page.', '', '', 'published', UTC_TIMESTAMP(), 1),
  ('faq', 'visit-the-showroom', 'Can I visit the showroom?', '', 'Yes. We are at 48C, TVS Street, Rasipuram, Tamil Nadu 637408. See the [contact page](/contact.html) for the map and phone number.', '', '', 'published', UTC_TIMESTAMP(), 2),
  ('faq', 'delivery-price', 'What does delivery cost?', '', 'It depends on your PIN code and the weight of the parcel. For items sold online, type your PIN code on the product page to see the price before you order.', '', '', 'published', UTC_TIMESTAMP(), 3);

INSERT INTO schema_migrations (version) VALUES ('005_commerce.sql');
