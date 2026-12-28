<?php

require_once __DIR__ . '/../../core/report_schema_setup.php';
require_once __DIR__ . '/../../core/auth_helpers.php';

return static function (PDO $pdo): void {
    adena_setup_payment_methods($pdo);
    adena_setup_landing_tables($pdo);

    $columns = [
        'phone VARCHAR(30) NULL',
        'password_hash VARCHAR(255) NULL',
        'gender VARCHAR(20) NULL',
        'birth_date DATE NULL',
        'loyalty_points INT NOT NULL DEFAULT 0',
        'loyalty_remainder INT NOT NULL DEFAULT 0',
        'username VARCHAR(60) NULL',
        'domicile VARCHAR(120) NULL',
        'instagram VARCHAR(120) NULL',
    ];
    foreach ($columns as $definition) {
        adena_migration_add($pdo, 'ALTER TABLE customers ADD COLUMN ' . $definition, 1060);
    }

    customer_backfill_usernames($pdo);

    $uniqueKeys = [
        'uniq_phone (phone)',
        'uniq_customers_username (username)',
        'uniq_customers_email (email)',
    ];
    foreach ($uniqueKeys as $definition) {
        try {
            adena_migration_add($pdo, 'ALTER TABLE customers ADD UNIQUE KEY ' . $definition, 1061);
        } catch (PDOException $error) {
            // Older installations may still contain duplicate contact details.
            if ((int)($error->errorInfo[1] ?? 0) !== 1062) throw $error;
            error_log('Adena migration skipped a legacy unique key: ' . $definition);
        }
    }
};
