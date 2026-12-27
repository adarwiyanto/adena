<?php

return static function (PDO $pdo): void {
    $columns = [
        'customer_name VARCHAR(150) NULL',
        'customer_phone VARCHAR(50) NULL',
        'customer_id BIGINT NULL',
        'local_device_id VARCHAR(120) NULL',
        'local_transaction_id VARCHAR(120) NULL',
        'payment_channel_id BIGINT NULL',
        'payment_channel_name VARCHAR(120) NULL',
        'guide_id BIGINT NULL',
    ];
    foreach ($columns as $definition) {
        adena_migration_add($pdo, 'ALTER TABLE sales ADD COLUMN ' . $definition, 1060);
    }
    $indexes = [
        'idx_sales_customer_name (customer_name)',
        'idx_sales_customer_phone (customer_phone)',
        'idx_sales_customer_id (customer_id)',
        'idx_sales_device_local (local_device_id, local_transaction_id)',
    ];
    foreach ($indexes as $definition) {
        adena_migration_add($pdo, 'ALTER TABLE sales ADD KEY ' . $definition, 1061);
    }
};
