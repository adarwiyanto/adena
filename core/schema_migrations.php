<?php

function adena_require_schema(PDO $pdo, string $version): void {
    static $verified;
    $verified ??= new WeakMap();
    if (isset($verified[$pdo][$version])) return;

    $message = 'Skema database belum siap untuk ' . $version . '. Jalankan php db/migrate.php.';
    try {
        $stmt = $pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = ?');
        $stmt->execute([$version]);
        $ready = $stmt->fetchColumn();
    } catch (PDOException $error) {
        http_response_code(503);
        throw new RuntimeException($message, 0, $error);
    }
    if (!$ready) {
        http_response_code(503);
        throw new RuntimeException($message);
    }
    $versions = $verified[$pdo] ?? [];
    $versions[$version] = true;
    $verified[$pdo] = $versions;
}

function adena_run_schema_migrations(PDO $pdo): void {
    if ($pdo->inTransaction()) {
        throw new LogicException('Migrasi skema memerlukan koneksi tanpa transaksi aktif.');
    }
    $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
    if (!$database) throw new RuntimeException('Pilih database instalasi sebelum migrasi.');
    $lock = 'adena-schema:' . substr(hash('sha256', strtolower($database)), 0, 48);
    $stmt = $pdo->prepare('SELECT GET_LOCK(?, 30)');
    $stmt->execute([$lock]);
    if ((int)$stmt->fetchColumn() !== 1) throw new RuntimeException('Gagal memperoleh kunci migrasi.');

    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
            version VARCHAR(64) NOT NULL PRIMARY KEY,
            applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB');
        $directory = __DIR__ . '/../db/migrations/';
        $versions = [
            '02a_00_inventory',
            '02a_01_rbac',
            '02a_02_unit_workflow',
            '02a_03_pos_sync',
            '02a_04_api_support',
            '02a_05_api_tokens',
            '02b_00_report_schema',
            '02c_00_reporting_versions',
        ];
        $applied = $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
        $record = $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)');
        foreach ($versions as $version) {
            if (in_array($version, $applied, true)) continue;
            try {
                $migration = require $directory . $version . '.php';
                $migration($pdo);
                $record->execute([$version]);
            } catch (Throwable $error) {
                throw new RuntimeException('Migrasi ' . $version . ' gagal: ' . $error->getMessage(), 0, $error);
            }
        }
    } finally {
        $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $stmt->execute([$lock]);
    }
}

function adena_migration_add(PDO $pdo, string $sql, int $duplicateCode): void {
    try {
        $pdo->exec($sql);
    } catch (PDOException $error) {
        if ((int)($error->errorInfo[1] ?? 0) !== $duplicateCode) throw $error;
    }
}
