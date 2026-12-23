-- Eniyan Tex Mart platform schema. Money is stored as integer paise. Times are UTC.
-- Layers: 1 foundation · 2 catalogue · 3 inventory · 4 cart/checkout · 5 payments · 6 shipping · 7 customers/returns · 8 admin · 10 ops

CREATE TABLE settings (
  k VARCHAR(64) PRIMARY KEY,
  v TEXT NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  updated_by INT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sequences (name VARCHAR(32) PRIMARY KEY, value BIGINT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- people ----------
CREATE TABLE staff_users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(190) NOT NULL UNIQUE,
  name VARCHAR(120) NOT NULL,
  role ENUM('owner','manager','catalog','fulfilment','support','finance') NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  must_rotate TINYINT(1) NOT NULL DEFAULT 1,
  mfa_secret_enc VARCHAR(255) NULL,
  mfa_enabled TINYINT(1) NOT NULL DEFAULT 0,
  recovery_codes TEXT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  last_login_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE staff_sessions (
  id CHAR(64) PRIMARY KEY,
  staff_id INT NOT NULL,
  mfa_passed TINYINT(1) NOT NULL DEFAULT 0,
  ip_hash CHAR(64) NULL,
  user_agent VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revoked_at DATETIME NULL,
  KEY (staff_id),
  CONSTRAINT fk_ss_staff FOREIGN KEY (staff_id) REFERENCES staff_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE customers (
  id INT AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(190) NULL UNIQUE,
  phone VARCHAR(16) NULL,
  name VARCHAR(120) NOT NULL,
  password_hash VARCHAR(255) NULL,
  marketing_consent TINYINT(1) NOT NULL DEFAULT 0,
  consent_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE password_resets (
  id INT AUTO_INCREMENT PRIMARY KEY,
  kind ENUM('staff','customer') NOT NULL,
  user_id INT NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  key_hash CHAR(64) NOT NULL,
  at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY (key_hash, at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- catalogue ----------
CREATE TABLE departments (
  id INT AUTO_INCREMENT PRIMARY KEY, slug VARCHAR(64) NOT NULL UNIQUE, name VARCHAR(120) NOT NULL,
  sub VARCHAR(255) NOT NULL DEFAULT '', icon VARCHAR(32) NOT NULL DEFAULT 'store', img VARCHAR(190) NOT NULL DEFAULT '',
  sort INT NOT NULL DEFAULT 0, active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE categories (
  id INT AUTO_INCREMENT PRIMARY KEY, slug VARCHAR(64) NOT NULL UNIQUE, department_id INT NOT NULL, name VARCHAR(120) NOT NULL,
  sub VARCHAR(255) NOT NULL DEFAULT '', img VARCHAR(190) NOT NULL DEFAULT '', sort INT NOT NULL DEFAULT 0,
  CONSTRAINT fk_cat_dept FOREIGN KEY (department_id) REFERENCES departments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE occasions (
  id INT AUTO_INCREMENT PRIMARY KEY, slug VARCHAR(64) NOT NULL UNIQUE, name VARCHAR(120) NOT NULL,
  sub VARCHAR(255) NOT NULL DEFAULT '', img VARCHAR(190) NOT NULL DEFAULT '', sort INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GST classes. rate_bp = basis points (500 = 5%). If threshold_paise is set, unit values above it use rate_above_bp.
CREATE TABLE tax_classes (
  id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(32) NOT NULL UNIQUE, name VARCHAR(120) NOT NULL,
  hsn VARCHAR(16) NOT NULL DEFAULT '', rate_bp INT NOT NULL, threshold_paise INT NULL, rate_above_bp INT NULL,
  confirmed TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE products (
  id INT AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(32) NOT NULL UNIQUE,
  slug VARCHAR(80) NOT NULL UNIQUE,
  name VARCHAR(190) NOT NULL,
  category_id INT NOT NULL,
  colour VARCHAR(120) NOT NULL DEFAULT '',
  design VARCHAR(120) NOT NULL DEFAULT '',
  fabric VARCHAR(120) NOT NULL DEFAULT '',
  description TEXT NULL,
  status ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
  listing_verified TINYINT(1) NOT NULL DEFAULT 0,   -- only verified listings can be bought online; others stay enquiry-only
  featured TINYINT(1) NOT NULL DEFAULT 0,
  is_new TINYINT(1) NOT NULL DEFAULT 0,
  sort INT NOT NULL DEFAULT 0,
  seo_title VARCHAR(190) NOT NULL DEFAULT '',
  seo_desc VARCHAR(320) NOT NULL DEFAULT '',
  tax_class_id INT NULL,
  hsn_override VARCHAR(16) NOT NULL DEFAULT '',
  weight_g INT NULL, length_mm INT NULL, width_mm INT NULL, height_mm INT NULL,
  published_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY (status, sort), KEY (category_id),
  CONSTRAINT fk_p_cat FOREIGN KEY (category_id) REFERENCES categories(id),
  CONSTRAINT fk_p_tax FOREIGN KEY (tax_class_id) REFERENCES tax_classes(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE product_occasions (
  product_id INT NOT NULL, occasion_id INT NOT NULL, PRIMARY KEY (product_id, occasion_id),
  CONSTRAINT fk_po_p FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
  CONSTRAINT fk_po_o FOREIGN KEY (occasion_id) REFERENCES occasions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE product_media (
  id INT AUTO_INCREMENT PRIMARY KEY, product_id INT NOT NULL, file VARCHAR(190) NOT NULL,
  alt VARCHAR(255) NOT NULL DEFAULT '', sort INT NOT NULL DEFAULT 0, KEY (product_id, sort),
  CONSTRAINT fk_pm_p FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE collections (
  id INT AUTO_INCREMENT PRIMARY KEY, slug VARCHAR(64) NOT NULL UNIQUE, name VARCHAR(120) NOT NULL,
  description TEXT NULL, sort INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE collection_products (
  collection_id INT NOT NULL, product_id INT NOT NULL, sort INT NOT NULL DEFAULT 0, PRIMARY KEY (collection_id, product_id),
  CONSTRAINT fk_cp_c FOREIGN KEY (collection_id) REFERENCES collections(id) ON DELETE CASCADE,
  CONSTRAINT fk_cp_p FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- sellable unit. option1/option2 form the variant matrix (e.g. Size × Colour). A plain saree has one "Standard" variant.
CREATE TABLE variants (
  id INT AUTO_INCREMENT PRIMARY KEY,
  product_id INT NOT NULL,
  sku VARCHAR(64) NOT NULL UNIQUE,
  option1 VARCHAR(64) NOT NULL DEFAULT 'Standard',
  option2 VARCHAR(64) NOT NULL DEFAULT '',
  price_paise INT NULL,
  compare_at_paise INT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  weight_g INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT chk_price CHECK (price_paise IS NULL OR price_paise > 0),
  CONSTRAINT fk_v_p FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE price_history (
  id INT AUTO_INCREMENT PRIMARY KEY, variant_id INT NOT NULL, price_paise INT NOT NULL,
  started_at DATETIME NOT NULL, ended_at DATETIME NULL, KEY (variant_id, started_at),
  CONSTRAINT fk_ph_v FOREIGN KEY (variant_id) REFERENCES variants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- inventory ----------
CREATE TABLE inventory (
  variant_id INT PRIMARY KEY,
  on_hand INT NOT NULL DEFAULT 0,
  reserved INT NOT NULL DEFAULT 0,
  sold INT NOT NULL DEFAULT 0,
  returned INT NOT NULL DEFAULT 0,
  damaged INT NOT NULL DEFAULT 0,
  low_stock_threshold INT NOT NULL DEFAULT 1,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT chk_inv CHECK (on_hand >= 0 AND reserved >= 0 AND reserved <= on_hand),
  CONSTRAINT fk_inv_v FOREIGN KEY (variant_id) REFERENCES variants(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- append-only ledger (the app never UPDATEs or DELETEs; triggers in 002 enforce it where the host allows)
CREATE TABLE inventory_movements (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  variant_id INT NOT NULL,
  kind ENUM('receive','count','adjust','reserve','release','sale','restock','damage') NOT NULL,
  on_hand_delta INT NOT NULL DEFAULT 0,
  reserved_delta INT NOT NULL DEFAULT 0,
  on_hand_after INT NOT NULL,
  reason VARCHAR(255) NOT NULL DEFAULT '',
  ref_type VARCHAR(32) NULL, ref_id BIGINT NULL,
  staff_id INT NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  KEY (variant_id, id), KEY (ref_type, ref_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE reservations (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  variant_id INT NOT NULL, order_id BIGINT NOT NULL, qty INT NOT NULL,
  status ENUM('active','consumed','released') NOT NULL DEFAULT 'active',
  expires_at DATETIME NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY (status, expires_at), KEY (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- cart / coupons ----------
CREATE TABLE carts (
  id CHAR(32) PRIMARY KEY, customer_id INT NULL, coupon_code VARCHAR(40) NULL, pin VARCHAR(6) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE cart_items (
  cart_id CHAR(32) NOT NULL, variant_id INT NOT NULL, qty INT NOT NULL, PRIMARY KEY (cart_id, variant_id),
  CONSTRAINT chk_cart_qty CHECK (qty BETWEEN 1 AND 20),
  CONSTRAINT fk_ci_c FOREIGN KEY (cart_id) REFERENCES carts(id) ON DELETE CASCADE,
  CONSTRAINT fk_ci_v FOREIGN KEY (variant_id) REFERENCES variants(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE coupons (
  id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(40) NOT NULL UNIQUE,
  kind ENUM('percent','fixed') NOT NULL, value INT NOT NULL,           -- percent: basis points; fixed: paise
  min_spend_paise INT NOT NULL DEFAULT 0, max_discount_paise INT NULL,
  starts_at DATETIME NULL, ends_at DATETIME NULL,
  usage_cap INT NULL, per_customer_cap INT NULL, used_count INT NOT NULL DEFAULT 0,
  stackable TINYINT(1) NOT NULL DEFAULT 0, active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT chk_coupon CHECK (value > 0 AND (kind <> 'percent' OR value <= 9000))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE coupon_redemptions (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, coupon_id INT NOT NULL, order_id BIGINT NOT NULL, customer_key CHAR(64) NOT NULL,
  amount_paise INT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY (coupon_id, order_id), KEY (coupon_id, customer_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- orders ----------
CREATE TABLE orders (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  public_id CHAR(12) NOT NULL UNIQUE,
  number INT NOT NULL UNIQUE,
  customer_id INT NULL,
  name VARCHAR(120) NOT NULL, email VARCHAR(190) NOT NULL, phone VARCHAR(16) NOT NULL,
  ship_line1 VARCHAR(190) NOT NULL, ship_line2 VARCHAR(190) NOT NULL DEFAULT '', ship_city VARCHAR(80) NOT NULL,
  ship_state VARCHAR(80) NOT NULL, ship_state_code CHAR(2) NOT NULL, ship_pin CHAR(6) NOT NULL,
  status ENUM('pending_payment','paid','confirmed','packing','shipped','delivered','cancelled','expired','rto','closed') NOT NULL DEFAULT 'pending_payment',
  payment_method ENUM('prepaid','cod') NOT NULL DEFAULT 'prepaid',
  payment_status ENUM('unpaid','paid','cod_pending','cod_collected','partially_refunded','refunded') NOT NULL DEFAULT 'unpaid',
  currency CHAR(3) NOT NULL DEFAULT 'INR',
  subtotal_paise INT NOT NULL, discount_paise INT NOT NULL DEFAULT 0, shipping_paise INT NOT NULL DEFAULT 0,
  cod_fee_paise INT NOT NULL DEFAULT 0, tax_paise INT NOT NULL DEFAULT 0, total_paise INT NOT NULL,
  refunded_paise INT NOT NULL DEFAULT 0,
  coupon_codes VARCHAR(120) NOT NULL DEFAULT '',
  access_token_hash CHAR(64) NOT NULL,
  idempotency_key CHAR(64) NOT NULL UNIQUE,
  notes TEXT NULL,
  marketing_consent TINYINT(1) NOT NULL DEFAULT 0,
  placed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  first_paid_at DATETIME NULL,
  hold_expires_at DATETIME NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY (status, placed_at), KEY (customer_id), KEY (first_paid_at), KEY (email),
  CONSTRAINT chk_total CHECK (total_paise >= 0 AND refunded_paise >= 0 AND refunded_paise <= total_paise),
  CONSTRAINT fk_o_c FOREIGN KEY (customer_id) REFERENCES customers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_items (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, order_id BIGINT NOT NULL, variant_id INT NOT NULL,
  sku VARCHAR(64) NOT NULL, name VARCHAR(190) NOT NULL, snapshot JSON NOT NULL,
  qty INT NOT NULL, unit_price_paise INT NOT NULL, discount_paise INT NOT NULL DEFAULT 0,
  tax_rate_bp INT NOT NULL, tax_paise INT NOT NULL, line_total_paise INT NOT NULL, hsn VARCHAR(16) NOT NULL DEFAULT '',
  returned_qty INT NOT NULL DEFAULT 0,
  KEY (order_id), KEY (variant_id),
  CONSTRAINT chk_oi CHECK (qty > 0 AND returned_qty >= 0 AND returned_qty <= qty),
  CONSTRAINT fk_oi_o FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_events (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, order_id BIGINT NOT NULL, kind VARCHAR(40) NOT NULL,
  from_status VARCHAR(32) NULL, to_status VARCHAR(32) NULL, note TEXT NULL,
  actor_type ENUM('system','staff','customer','provider') NOT NULL, actor_id INT NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3), KEY (order_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- payments ----------
CREATE TABLE payments (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, order_id BIGINT NOT NULL, provider VARCHAR(16) NOT NULL,
  provider_order_id VARCHAR(64) NOT NULL UNIQUE, provider_payment_id VARCHAR(64) NULL UNIQUE,
  amount_paise INT NOT NULL, status ENUM('created','authorized','captured','failed') NOT NULL DEFAULT 'created',
  method VARCHAR(32) NULL, error_reason VARCHAR(255) NULL, captured_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY (order_id), KEY (status, captured_at),
  CONSTRAINT fk_pay_o FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE refunds (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, order_id BIGINT NOT NULL, payment_id BIGINT NULL,
  provider_refund_id VARCHAR(64) NULL UNIQUE, idempotency_key CHAR(64) NOT NULL UNIQUE,
  amount_paise INT NOT NULL, reason VARCHAR(255) NOT NULL, status ENUM('pending','processed','failed') NOT NULL DEFAULT 'pending',
  return_id BIGINT NULL, staff_id INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, processed_at DATETIME NULL,
  KEY (order_id), KEY (status, processed_at),
  CONSTRAINT chk_refund CHECK (amount_paise > 0),
  CONSTRAINT fk_r_o FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- every inbound provider notification, stored once (replays are recognised by event_key)
CREATE TABLE provider_events (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, provider VARCHAR(16) NOT NULL, event_key VARCHAR(128) NOT NULL,
  event_type VARCHAR(64) NOT NULL, signature_ok TINYINT(1) NOT NULL, payload_redacted JSON NOT NULL,
  received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, processed_at DATETIME NULL, error VARCHAR(255) NULL,
  attempts INT NOT NULL DEFAULT 0,
  UNIQUE KEY (provider, event_key), KEY (processed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE settlements (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, provider_settlement_id VARCHAR(64) NOT NULL, provider_payment_id VARCHAR(64) NOT NULL,
  amount_paise INT NOT NULL, fee_paise INT NOT NULL DEFAULT 0, tax_paise INT NOT NULL DEFAULT 0, utr VARCHAR(64) NULL,
  settled_at DATETIME NULL, imported_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY (provider_settlement_id, provider_payment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE recon_mismatches (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, kind VARCHAR(40) NOT NULL, ref VARCHAR(128) NOT NULL,
  expected_paise INT NULL, actual_paise INT NULL, detail VARCHAR(255) NOT NULL DEFAULT '',
  status ENUM('open','resolved') NOT NULL DEFAULT 'open', resolution_note TEXT NULL, resolved_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY (kind, ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE disputes (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, provider_dispute_id VARCHAR(64) NOT NULL UNIQUE, provider_payment_id VARCHAR(64) NOT NULL,
  amount_paise INT NOT NULL, reason VARCHAR(190) NOT NULL DEFAULT '', status VARCHAR(32) NOT NULL, respond_by DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE invoices (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, order_id BIGINT NOT NULL UNIQUE, number VARCHAR(24) NOT NULL UNIQUE,
  issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, totals JSON NOT NULL,
  CONSTRAINT fk_inv_o FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE credit_notes (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, order_id BIGINT NOT NULL, refund_id BIGINT NOT NULL UNIQUE, number VARCHAR(24) NOT NULL UNIQUE,
  amount_paise INT NOT NULL, issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_cn_o FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- shipping ----------
CREATE TABLE shipments (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, order_id BIGINT NOT NULL, kind ENUM('forward','reverse') NOT NULL DEFAULT 'forward',
  return_id BIGINT NULL,
  status ENUM('pending','booked','awb_assigned','pickup_scheduled','in_transit','out_for_delivery','delivered','ndr','rto_initiated','rto_delivered','cancelled','failed') NOT NULL DEFAULT 'pending',
  provider VARCHAR(16) NOT NULL, provider_order_id VARCHAR(64) NULL, provider_shipment_id VARCHAR(64) NULL,
  awb VARCHAR(64) NULL UNIQUE, courier VARCHAR(80) NULL, courier_id INT NULL, rate_paise INT NULL,
  weight_g INT NULL, length_mm INT NULL, width_mm INT NULL, height_mm INT NULL,
  label_url VARCHAR(255) NULL, manifest_url VARCHAR(255) NULL,
  cod_amount_paise INT NOT NULL DEFAULT 0, cod_remitted_at DATETIME NULL, cod_utr VARCHAR(64) NULL,
  ndr_reason VARCHAR(190) NULL, ndr_deadline DATETIME NULL,
  pickup_at DATETIME NULL, delivered_at DATETIME NULL, last_tracking_at DATETIME NULL,
  failed_step VARCHAR(32) NULL, last_error VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY (order_id), KEY (status),
  CONSTRAINT fk_sh_o FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE shipment_events (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, shipment_id BIGINT NOT NULL, status VARCHAR(40) NOT NULL,
  location VARCHAR(120) NOT NULL DEFAULT '', note VARCHAR(255) NOT NULL DEFAULT '', at DATETIME NOT NULL,
  UNIQUE KEY (shipment_id, status, at),
  CONSTRAINT fk_se_s FOREIGN KEY (shipment_id) REFERENCES shipments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- returns ----------
CREATE TABLE return_requests (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, public_id CHAR(12) NOT NULL UNIQUE, order_id BIGINT NOT NULL,
  status ENUM('requested','approved','rejected','pickup_scheduled','received','inspected','refunded','closed') NOT NULL DEFAULT 'requested',
  reason VARCHAR(64) NOT NULL, customer_note TEXT NULL, staff_note TEXT NULL, refund_id BIGINT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY (order_id), KEY (status),
  CONSTRAINT fk_ret_o FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE return_items (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, return_id BIGINT NOT NULL, order_item_id BIGINT NOT NULL, qty INT NOT NULL,
  outcome ENUM('pending','restock','damaged') NOT NULL DEFAULT 'pending',
  CONSTRAINT chk_ri CHECK (qty > 0),
  CONSTRAINT fk_ri_r FOREIGN KEY (return_id) REFERENCES return_requests(id) ON DELETE CASCADE,
  CONSTRAINT fk_ri_oi FOREIGN KEY (order_item_id) REFERENCES order_items(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE return_evidence (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, return_id BIGINT NOT NULL, path VARCHAR(190) NOT NULL, mime VARCHAR(32) NOT NULL,
  bytes INT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_re_r FOREIGN KEY (return_id) REFERENCES return_requests(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- leads & content ----------
CREATE TABLE enquiries (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, kind ENUM('contact','bulk','product') NOT NULL,
  name VARCHAR(120) NOT NULL, phone VARCHAR(16) NOT NULL, email VARCHAR(190) NOT NULL DEFAULT '',
  business VARCHAR(190) NOT NULL DEFAULT '', category VARCHAR(120) NOT NULL DEFAULT '', quantity VARCHAR(64) NOT NULL DEFAULT '',
  needed_by DATE NULL, message TEXT NULL, page VARCHAR(255) NOT NULL DEFAULT '',
  status ENUM('new','in_progress','won','lost','closed') NOT NULL DEFAULT 'new', assignee_id INT NULL, follow_up_at DATETIME NULL,
  consent TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE notes (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, target_type VARCHAR(24) NOT NULL, target_id BIGINT NOT NULL, staff_id INT NOT NULL,
  body TEXT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY (target_type, target_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE content_blocks (
  k VARCHAR(48) PRIMARY KEY, v JSON NOT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, updated_by INT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE gallery (
  id INT AUTO_INCREMENT PRIMARY KEY, img VARCHAR(190) NOT NULL, title VARCHAR(190) NOT NULL, section VARCHAR(64) NOT NULL, sort INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE policies (
  id INT AUTO_INCREMENT PRIMARY KEY, kind ENUM('privacy','shipping','returns','terms') NOT NULL, version INT NOT NULL,
  body MEDIUMTEXT NOT NULL, published_at DATETIME NULL, published_by INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY (kind, version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- operations ----------
CREATE TABLE audit_log (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, actor_type ENUM('staff','system','customer') NOT NULL, actor_id INT NULL,
  action VARCHAR(64) NOT NULL, target_type VARCHAR(32) NOT NULL, target_id VARCHAR(64) NOT NULL,
  changes JSON NULL, reason VARCHAR(255) NOT NULL DEFAULT '', request_id CHAR(16) NOT NULL, ip_hash CHAR(64) NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3), KEY (target_type, target_id), KEY (actor_id, created_at), KEY (action)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE jobs (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, type VARCHAR(48) NOT NULL, payload JSON NOT NULL,
  status ENUM('queued','running','done','failed','dead') NOT NULL DEFAULT 'queued',
  attempts INT NOT NULL DEFAULT 0, max_attempts INT NOT NULL DEFAULT 5, run_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  locked_by VARCHAR(64) NULL, locked_until DATETIME NULL, last_error VARCHAR(500) NULL, unique_key VARCHAR(128) NULL UNIQUE,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, finished_at DATETIME NULL, KEY (status, run_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE heartbeats (name VARCHAR(48) PRIMARY KEY, at DATETIME NOT NULL, info VARCHAR(255) NOT NULL DEFAULT '') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE alerts (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, kind VARCHAR(48) NOT NULL UNIQUE, message VARCHAR(255) NOT NULL,
  status ENUM('open','resolved') NOT NULL DEFAULT 'open', count INT NOT NULL DEFAULT 1,
  first_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, last_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, notified_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE export_files (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, token_hash CHAR(64) NOT NULL UNIQUE, staff_id INT NOT NULL, file VARCHAR(190) NOT NULL,
  label VARCHAR(120) NOT NULL, rows_count INT NOT NULL, expires_at DATETIME NOT NULL, downloaded_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
