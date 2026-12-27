<?php

return static function (PDO $pdo): void {
  $pdo->exec("CREATE TABLE IF NOT EXISTS api_pairing_requests (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    direction VARCHAR(20) NOT NULL DEFAULT 'incoming',
    request_code VARCHAR(90) NOT NULL,
    request_secret_hash VARCHAR(255) NULL,
    requester_name VARCHAR(180) NOT NULL,
    requester_type VARCHAR(50) NOT NULL,
    requester_base_url VARCHAR(255) NOT NULL,
    target_name VARCHAR(180) NULL,
    target_type VARCHAR(50) NOT NULL,
    target_base_url VARCHAR(255) NULL,
    requested_scope VARCHAR(80) NOT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'pending',
    callback_url VARCHAR(255) NULL,
    access_token_encrypted LONGTEXT NULL,
    local_secret_encrypted LONGTEXT NULL,
    token_hash VARCHAR(255) NULL,
    reject_reason TEXT NULL,
    approved_by BIGINT NULL,
    approved_at DATETIME NULL,
    rejected_by BIGINT NULL,
    rejected_at DATETIME NULL,
    expires_at DATETIME NULL,
    last_checked_at DATETIME NULL,
    last_message TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_api_pairing_code (request_code),
    KEY idx_api_pairing_status (status),
    KEY idx_api_pairing_direction (direction)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
  $pdo->exec("CREATE TABLE IF NOT EXISTS api_connections (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    connection_name VARCHAR(180) NOT NULL,
    connection_type VARCHAR(50) NOT NULL,
    remote_base_url VARCHAR(255) NOT NULL,
    remote_system_type VARCHAR(50) NOT NULL,
    access_scope VARCHAR(80) NOT NULL,
    token_hash VARCHAR(255) NULL,
    token_encrypted LONGTEXT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'active',
    paired_from_request_code VARCHAR(90) NULL,
    paired_by BIGINT NULL,
    paired_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revoked_by BIGINT NULL,
    revoked_at DATETIME NULL,
    last_used_at DATETIME NULL,
    last_test_at DATETIME NULL,
    last_test_status VARCHAR(30) NULL,
    last_test_message TEXT NULL,
    notes TEXT NULL,
    KEY idx_api_conn_status (status),
    KEY idx_api_conn_scope (access_scope),
    KEY idx_api_conn_type (connection_type)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
  adena_migration_add($pdo, 'ALTER TABLE api_pairing_requests ADD COLUMN access_token_encrypted LONGTEXT NULL AFTER callback_url', 1060);
  adena_migration_add($pdo, 'ALTER TABLE api_pairing_requests ADD COLUMN local_secret_encrypted LONGTEXT NULL AFTER access_token_encrypted', 1060);
  adena_migration_add($pdo, 'ALTER TABLE api_connections ADD COLUMN token_encrypted LONGTEXT NULL AFTER token_hash', 1060);
  $pdo->exec("CREATE TABLE IF NOT EXISTS sale_loyalty_effects (
    transaction_code VARCHAR(80) PRIMARY KEY,
    customer_id BIGINT NULL,
    order_id BIGINT NULL,
    points_earned INT NOT NULL DEFAULT 0,
    points_spent INT NULL,
    carry_value INT NOT NULL DEFAULT 0,
    remainder_before INT NULL,
    remainder_after INT NULL
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("CREATE TABLE IF NOT EXISTS sale_cancellations (
    transaction_code VARCHAR(80) PRIMARY KEY,
    offline_uuid VARCHAR(80) NULL,
    local_device_id VARCHAR(120) NULL,
    local_transaction_id VARCHAR(120) NULL,
    actor_id INT NOT NULL,
    needs_points_review TINYINT(1) NOT NULL,
    cancelled_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_cancelled_offline (offline_uuid),
    KEY idx_cancelled_local (local_device_id, local_transaction_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
};
