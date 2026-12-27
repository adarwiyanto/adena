<?php

return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS api_tokens (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        token_hash VARCHAR(255) NOT NULL,
        device_code VARCHAR(40) NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        last_used_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        revoked_at DATETIME NULL,
        INDEX idx_api_tokens_active (is_active)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    adena_migration_add($pdo, 'ALTER TABLE api_tokens ADD COLUMN device_code VARCHAR(40) NULL AFTER token_hash', 1060);
    $device = $pdo->query("SHOW COLUMNS FROM api_tokens LIKE 'device_code'")->fetch(PDO::FETCH_ASSOC);
    if (strtolower($device['Type']) !== 'varchar(40)' || $device['Null'] !== 'YES') {
        $pdo->exec('ALTER TABLE api_tokens MODIFY device_code VARCHAR(40) NULL');
    }

    $columns = [
        'branch_id INT NULL AFTER device_code',
        'token_plain TEXT NULL AFTER branch_id',
        'api_type VARCHAR(50) NULL AFTER token_plain',
        'client_type VARCHAR(30) NULL AFTER api_type',
        "api_mode VARCHAR(20) NOT NULL DEFAULT 'sender' AFTER client_type",
        'unit_code VARCHAR(40) NULL AFTER api_mode',
        'remote_base_url VARCHAR(255) NULL AFTER unit_code',
        'remote_token TEXT NULL AFTER remote_base_url',
        'permissions TEXT NULL AFTER remote_token',
        'allowed_ips TEXT NULL AFTER permissions',
        'notes TEXT NULL AFTER allowed_ips',
    ];
    foreach ($columns as $definition) {
        adena_migration_add($pdo, 'ALTER TABLE api_tokens ADD COLUMN ' . $definition, 1060);
    }
    $indexes = [
        'INDEX idx_api_tokens_device (device_code)',
        'INDEX idx_api_tokens_unit (unit_code)',
        'INDEX idx_api_tokens_branch_id (branch_id)',
    ];
    foreach ($indexes as $definition) {
        adena_migration_add($pdo, 'ALTER TABLE api_tokens ADD ' . $definition, 1061);
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS api_token_permissions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        token_id INT NOT NULL,
        permission_key VARCHAR(80) NOT NULL,
        is_allowed TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_api_token_permission (token_id, permission_key),
        KEY idx_api_token_permissions_token (token_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS api_logs (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        token_id INT NULL,
        token_name VARCHAR(120) NULL,
        endpoint VARCHAR(255) NOT NULL,
        method VARCHAR(12) NOT NULL,
        permission_key VARCHAR(80) NULL,
        status_code INT NULL,
        ip_address VARCHAR(64) NULL,
        message VARCHAR(255) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_api_logs_created (created_at),
        KEY idx_api_logs_token (token_id),
        KEY idx_api_logs_endpoint (endpoint)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
