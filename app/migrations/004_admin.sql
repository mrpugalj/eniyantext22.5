-- Layer 8: work-queue ownership. Items themselves are computed live from orders, payments, jobs and shipments;
-- this table only records who took an item and when it was resolved (with the note).
CREATE TABLE queue_claims (
  item_key VARCHAR(80) PRIMARY KEY,
  assignee_id INT NULL,
  resolved_at DATETIME NULL,
  resolved_by INT NULL,
  note VARCHAR(500) NOT NULL DEFAULT '',
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
