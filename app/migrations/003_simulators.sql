-- State for the staging payment gateway and courier simulators (unused when live providers are configured).
CREATE TABLE sim_gateway (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, kind ENUM('order','payment','refund') NOT NULL, ref VARCHAR(64) NOT NULL UNIQUE,
  amount_paise INT NOT NULL, status VARCHAR(16) NOT NULL, data JSON NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sim_courier (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, awb VARCHAR(64) NOT NULL UNIQUE, shipment_ref VARCHAR(64) NOT NULL, status VARCHAR(32) NOT NULL,
  reverse TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
