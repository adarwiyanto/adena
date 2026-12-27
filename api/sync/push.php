<?php
/**
 * POST /api/sync/push.php
 * Upload transaksi, shift, dan cash movements dari POS Desktop ke server.
 */
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../../core/single_branch.php';
require_once __DIR__ . '/../../core/inventory.php';
require_once __DIR__ . '/../../core/sale_cancellation.php';

function ensure_pos_customer_sales_columns(PDO $pdo): void {
    try { $pdo->exec("ALTER TABLE sales ADD COLUMN customer_name VARCHAR(150) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE sales ADD COLUMN customer_phone VARCHAR(50) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE sales ADD COLUMN customer_id BIGINT NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE sales ADD KEY idx_sales_customer_name (customer_name)"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE sales ADD KEY idx_sales_customer_phone (customer_phone)"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE sales ADD KEY idx_sales_customer_id (customer_id)"); } catch (Throwable $e) {}
}

function pos_customer_sync_upsert(PDO $pdo, string $name, string $phone): ?int {
    $name = trim($name);
    $phone = trim($phone);
    if ($name === '' && $phone === '') return null;

    $customer = null;
    if ($phone !== '') {
        $stmt = $pdo->prepare("SELECT id, name FROM customers WHERE phone = ? LIMIT 1");
        $stmt->execute([$phone]);
        $customer = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    if (!$customer && $name !== '' && $phone === '') {
        $stmt = $pdo->prepare("SELECT id, name FROM customers WHERE name = ? AND (phone IS NULL OR phone = '') LIMIT 1");
        $stmt->execute([$name]);
        $customer = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    if ($customer) {
        $customerId = (int)$customer['id'];
        if ($name !== '') {
            $pdo->prepare("UPDATE customers SET name = ? WHERE id = ?")->execute([$name, $customerId]);
        }
        if ($phone !== '') {
            try { $pdo->prepare("UPDATE customers SET phone = ? WHERE id = ?")->execute([$phone, $customerId]); } catch (Throwable $e) {}
        }
        return $customerId;
    }

    $insertName = $name !== '' ? $name : $phone;
    try {
        $pdo->prepare("INSERT INTO customers (name, phone) VALUES (?, ?)")->execute([$insertName, $phone !== '' ? $phone : null]);
        return (int)$pdo->lastInsertId();
    } catch (Throwable $e) {
        if ($phone !== '') {
            $stmt = $pdo->prepare("SELECT id FROM customers WHERE phone = ? LIMIT 1");
            $stmt->execute([$phone]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ? (int)$row['id'] : null;
        }
    }

    return null;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') api_err('Method tidak diizinkan.', 405);

$user = api_verify_token();
$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) api_err('Body JSON tidak valid.');

$pdo = db();
ensure_pos_customer_sales_columns($pdo);
$safeExec = static function (string $sql) use ($pdo): void {
    try { $pdo->exec($sql); } catch (Throwable $_) {}
};
$safeExec("ALTER TABLE sales ADD COLUMN local_device_id VARCHAR(120) NULL");
$safeExec("ALTER TABLE sales ADD COLUMN local_transaction_id VARCHAR(120) NULL");
$safeExec("ALTER TABLE sales ADD COLUMN payment_channel_id BIGINT NULL");
$safeExec("ALTER TABLE sales ADD COLUMN payment_channel_name VARCHAR(120) NULL");
$safeExec("ALTER TABLE sales ADD COLUMN guide_id BIGINT NULL");
$safeExec("ALTER TABLE sales ADD KEY idx_sales_device_local (local_device_id, local_transaction_id)");

$debugMode = (($_GET['debug'] ?? '0') === '1') || (($_SERVER['HTTP_X_DEBUG_SYNC'] ?? '0') === '1');
$incomingShifts = (array)($body['shifts'] ?? []);
$incomingMovements = (array)($body['cash_movements'] ?? []);
$incomingTransactions = (array)($body['transactions'] ?? []);
$branchId = adena_normalize_branch_id($user['branch_id'] ?? ($body['branch_id'] ?? null));
ensure_inventory_module_schema();
ensure_sale_cancellation_schema($pdo);

if (count($incomingShifts) === 0 && count($incomingMovements) === 0 && count($incomingTransactions) === 0) {
    api_json([
        'ok' => false,
        'message' => 'Payload sync kosong. Tidak ada shifts/cash_movements/transactions.',
        'received_transactions' => 0,
        'inserted_transactions' => 0,
        'duplicate_transactions' => 0,
        'failed_transactions' => 0,
        'errors' => ['payload_empty'],
    ], 422);
}

$results = ['shifts' => [], 'cash_movements' => [], 'transactions' => []];
$summary = ['received' => count($incomingTransactions), 'inserted' => 0, 'failed' => 0, 'exists' => 0];
$debug = [
    'received' => [
        'shifts' => count($incomingShifts),
        'cash_movements' => count($incomingMovements),
        'transactions' => count($incomingTransactions),
    ],
    'offline_uuids' => array_values(array_filter(array_map(static fn($tx) => trim((string)($tx['offline_uuid'] ?? '')), $incomingTransactions))),
    'table' => 'sales',
    'insert_results' => [],
    'validation_errors' => [],
];

$pdo->beginTransaction();

try {
    // ── 1. Shifts ─────────────────────────────────────────────────────────────
    foreach ($incomingShifts as $sh) {
        $uuid = trim((string)($sh['offline_uuid'] ?? ''));
        if ($uuid === '') continue;

        $existing = $pdo->prepare("SELECT id FROM pos_shifts WHERE offline_open_uuid = ? LIMIT 1");
        $existing->execute([$uuid]);
        $existRow = $existing->fetch(PDO::FETCH_ASSOC);

        if ($existRow) {
            if (($sh['status'] ?? '') === 'closed' && !empty($sh['offline_close_uuid'])) {
                $pdo->prepare("
                    UPDATE pos_shifts
                    SET status = 'closed',
                        closed_at = ?,
                        closed_by = ?,
                        counted_cash_total = ?,
                        notes = ?,
                        offline_close_uuid = ?,
                        sync_status = 'synced'
                    WHERE id = ?
                ")->execute([
                    $sh['closed_at'] ?? date('Y-m-d H:i:s'),
                    $user['id'],
                    $sh['counted_cash_total'] ?? 0,
                    $sh['notes'] ?? '',
                    $sh['offline_close_uuid'] ?? null,
                    $existRow['id'],
                ]);
            }
            $results['shifts'][$uuid] = (int)$existRow['id'];
            continue;
        }

        $shiftCode = 'SHIFT-' . date('Ymd-His') . '-' . strtoupper(substr($uuid, 0, 6));
        $pdo->prepare("
            INSERT INTO pos_shifts
                (shift_code, status, opened_at, opened_by,
                 opening_cash_actual, offline_open_uuid, sync_status)
            VALUES (?, ?, ?, ?, ?, ?, 'synced')
        ")->execute([
            $shiftCode,
            $sh['status'] ?? 'open',
            $sh['opened_at'] ?? date('Y-m-d H:i:s'),
            $user['id'],
            $sh['opening_cash_actual'] ?? 0,
            $uuid,
        ]);
        $results['shifts'][$uuid] = (int)$pdo->lastInsertId();
    }

    // ── 2. Cash movements ─────────────────────────────────────────────────────
    foreach ($incomingMovements as $cm) {
        $uuid = trim((string)($cm['offline_uuid'] ?? ''));
        if ($uuid === '') continue;

        $existing = $pdo->prepare("SELECT id FROM pos_cash_movements WHERE offline_uuid = ? LIMIT 1");
        $existing->execute([$uuid]);
        if ($existing->fetch()) {
            $results['cash_movements'][$uuid] = 'exists';
            continue;
        }

        $shiftServerId = null;
        $shiftUuid = (string)($cm['shift_offline_uuid'] ?? '');
        if ($shiftUuid !== '') {
            $shiftServerId = $results['shifts'][$shiftUuid] ?? null;
            if (!$shiftServerId) {
                $s = $pdo->prepare("SELECT id FROM pos_shifts WHERE offline_open_uuid = ?");
                $s->execute([$shiftUuid]); $row = $s->fetch(PDO::FETCH_ASSOC);
                $shiftServerId = $row ? (int)$row['id'] : null;
            }
        }

        $pdo->prepare("
            INSERT INTO pos_cash_movements
                (shift_id, movement_type, amount, reason, notes,
                 created_by, offline_uuid, sync_status, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'synced', ?)
        ")->execute([
            $shiftServerId,
            $cm['movement_type'] ?? 'in',
            $cm['amount'] ?? 0,
            $cm['reason'] ?? '',
            $cm['notes'] ?? '',
            $user['id'],
            $uuid,
            $cm['created_at'] ?? date('Y-m-d H:i:s'),
        ]);
        $results['cash_movements'][$uuid] = (int)$pdo->lastInsertId();
    }

    // ── 3. Transactions ───────────────────────────────────────────────────────
    foreach ($incomingTransactions as $tx) {
        $txUuid = trim((string)($tx['offline_uuid'] ?? ''));
        $deviceId = trim((string)($tx['local_device_id'] ?? ''));
        $localTxId = trim((string)($tx['local_transaction_id'] ?? $txUuid));
        $validationErrors = [];

        if ($txUuid === '') {
            $validationErrors[] = 'offline_uuid wajib ada';
        }

        $items = (array)($tx['items'] ?? []);
        if (empty($items)) {
            $validationErrors[] = 'items kosong';
        }

        $cashierId  = !empty($tx['user_id']) ? (int)$tx['user_id'] : (int)$user['id'];
        if ($cashierId <= 0) $validationErrors[] = 'user_id/kasir_id wajib ada';

        $payMethod = trim((string)($tx['payment_method'] ?? ''));
        if ($payMethod === '') $validationErrors[] = 'payment_method wajib ada';

        foreach ($items as $idx => $item) {
            $missing = [];
            if (empty($item['product_id'])) $missing[] = 'product_id';
            if (!isset($item['qty'])) $missing[] = 'qty';
            if (!isset($item['price_each']) && !isset($item['price'])) $missing[] = 'price_each/price';
            if (!isset($item['total']) && !isset($item['subtotal'])) $missing[] = 'total/subtotal';
            if ($missing) {
                $validationErrors[] = 'item #' . ($idx + 1) . ' missing: ' . implode(', ', $missing);
            }
        }

        if (!empty($validationErrors)) {
            $key = $txUuid !== '' ? $txUuid : ('missing_uuid_' . uniqid('', true));
            $message = implode('; ', $validationErrors);
            $results['transactions'][$key] = ['status' => 'failed', 'message' => $message];
            $summary['failed']++;
            $debug['validation_errors'][$key] = $validationErrors;
            continue;
        }

        $cancelled = $pdo->prepare("SELECT 1 FROM sale_cancellations WHERE offline_uuid=?
            OR (local_device_id=? AND local_transaction_id=? AND local_device_id<>'' AND local_transaction_id<>'') LIMIT 1");
        $cancelled->execute([$txUuid, $deviceId, $localTxId]);
        if ($cancelled->fetchColumn()) {
            $results['transactions'][$txUuid] = ['status' => 'exists', 'message' => 'Transaksi sudah dibatalkan oleh owner'];
            $summary['exists']++;
            continue;
        }
        $existing = $pdo->prepare("SELECT id FROM sales WHERE offline_uuid = ? LIMIT 1");
        $existing->execute([$txUuid]);
        if ($existing->fetch(PDO::FETCH_ASSOC)) {
            $rows = $pdo->prepare("SELECT id FROM sales WHERE is_active_revision=1 AND (offline_uuid=? OR (local_device_id=? AND local_transaction_id=? AND local_transaction_id<>''))");
            $rows->execute([$txUuid, $deviceId, $localTxId]);
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
                apply_sale_stock_out_by_sale_id((int)$r['id'], (int)$user['id'], 'Backfill stok penjualan POS Desktop');
            }
            $results['transactions'][$txUuid] = ['status' => 'exists', 'message' => 'offline_uuid sudah ada'];
            $summary['exists']++;
            continue;
        }

        if ($deviceId !== '' && $localTxId !== '') {
            $dup = $pdo->prepare("SELECT id FROM sales WHERE local_device_id = ? AND local_transaction_id = ? LIMIT 1");
            $dup->execute([$deviceId, $localTxId]);
            if ($dup->fetch(PDO::FETCH_ASSOC)) {
                $rows = $pdo->prepare("SELECT id FROM sales WHERE local_device_id = ? AND local_transaction_id = ? AND is_active_revision=1");
                $rows->execute([$deviceId, $localTxId]);
                foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    apply_sale_stock_out_by_sale_id((int)$r['id'], (int)$user['id'], 'Backfill stok penjualan POS Desktop');
                }
                $results['transactions'][$txUuid] = ['status' => 'exists', 'message' => 'local_transaction_id sudah ada'];
                $summary['exists']++;
                continue;
            }
        }

        $shiftServerId = null;
        $shiftUuid = (string)($tx['shift_offline_uuid'] ?? '');
        if ($shiftUuid !== '') {
            $shiftServerId = $results['shifts'][$shiftUuid] ?? null;
            if (!$shiftServerId) {
                $s = $pdo->prepare("SELECT id FROM pos_shifts WHERE offline_open_uuid = ?");
                $s->execute([$shiftUuid]); $row = $s->fetch(PDO::FETCH_ASSOC);
                $shiftServerId = $row ? (int)$row['id'] : null;
            }
        }

$txCode = trim((string)($tx['transaction_code'] ?? ''));
        if ($txCode === '') {
            $txCode = 'TRX-' . date('YmdHis') . '-' . strtoupper(substr($txUuid, 0, 6));
        }
        $txGroupUuid = (string)($tx['transaction_group_uuid'] ?? $txUuid);
        $soldAt = (string)($tx['sold_at'] ?? date('Y-m-d H:i:s'));
        $payBank = (string)($tx['payment_bank'] ?? '');
        $payChannelId = !empty($tx['payment_channel_id']) ? (int)$tx['payment_channel_id'] : null;
        $payChannelName = (string)($tx['payment_channel_name'] ?? $payBank);
        $guideName = (string)($tx['guide_name'] ?? '');
        $guideId = !empty($tx['guide_id']) ? (int)$tx['guide_id'] : null;
        $customerName = trim((string)($tx['customer_name'] ?? ''));
        $customerPhone = trim((string)($tx['customer_phone'] ?? ''));
        $customerId = !empty($tx['customer_id']) ? (int)$tx['customer_id'] : null;
        $txDiscAmt = (float)($tx['tx_discount_amount'] ?? 0);
        $txDiscType = (string)($tx['tx_discount_type'] ?? 'fixed');

        $firstId = null;
        $pdo->exec('SAVEPOINT sync_sale');
        try {
            if (!$customerId) $customerId = pos_customer_sync_upsert($pdo, $customerName, $customerPhone);
            foreach ($items as $idx => $item) {
                $itemUuid = $idx === 0 ? $txUuid : null;
                $priceEach = isset($item['price_each']) ? (float)$item['price_each'] : (float)($item['price'] ?? 0);
                $itemTotal = isset($item['total']) ? (float)$item['total'] : (float)($item['subtotal'] ?? 0);

                $pdo->prepare("
                    INSERT INTO sales
                        (transaction_code, transaction_group_uuid, offline_uuid,
                         product_id, qty, price_each, total,
                         discount_amount, discount_type,
                         tx_discount_amount, tx_discount_type,
                         payment_method, payment_bank, payment_channel_id, payment_channel_name, guide_id, guide_name,
                         customer_id, customer_name, customer_phone,
                         local_device_id, local_transaction_id,
                         created_by, branch_id, shift_id, sold_at,
                         sync_status, original_sale_id,
                         is_active_revision, revision_no, revision_status,
                         base_sale_code)
                    VALUES
                        (?, ?, ?,
                         ?, ?, ?, ?,
                         ?, ?,
                         ?, ?,
                         ?, ?, ?, ?, ?, ?,
                         ?, ?, ?,
                         ?, ?, ?, ?, ?, ?,
                         'synced', ?,
                         1, 0, 'active',
                         ?)
                ")->execute([
                    $txCode, $txGroupUuid, $itemUuid,
                    (int)($item['product_id'] ?? 0),
                    (int)($item['qty'] ?? 1),
                    $priceEach,
                    $itemTotal,
                    (float)($item['discount_amount'] ?? 0),
                    (string)($item['discount_type'] ?? 'fixed'),
                    $txDiscAmt, $txDiscType,
                    $payMethod, $payBank, $payChannelId, $payChannelName, $guideId, $guideName,
                    $customerId ?: null, $customerName !== '' ? $customerName : null, $customerPhone !== '' ? $customerPhone : null,
                    $deviceId ?: null, $localTxId ?: $txUuid,
                    $cashierId, $branchId, $shiftServerId, $soldAt,
                    $firstId,
                    $txCode,
                ]);

                $newId = (int)$pdo->lastInsertId();
                if ($firstId === null) {
                    $firstId = $newId;
                    $pdo->prepare("UPDATE sales SET original_sale_id = ? WHERE id = ?")->execute([$newId, $newId]);
                }
                apply_sale_stock_out_by_sale_id($newId, (int)$user['id'], 'Penjualan POS Desktop sync');
            }

            $pts = 0;
            if ($customerId && $txDiscAmt >= 0) {
                $loyaltyVal = (float)setting('loyalty_point_value', '0');
                if ($loyaltyVal > 0) {
                    $total = (float)($tx['total'] ?? 0);
                    $pts = max(0, (int)floor($total / $loyaltyVal));
                    if ($pts > 0) {
                        $pdo->prepare("UPDATE customers SET loyalty_points = loyalty_points + ? WHERE id = ?")
                            ->execute([$pts, $customerId]);
                    }
                }
            }
            record_sale_loyalty($pdo, $txCode, $customerId ?: null, null, $pts, 0);
            $pdo->exec('RELEASE SAVEPOINT sync_sale');

            $results['transactions'][$txUuid] = ['status' => 'inserted', 'transaction_code' => $txCode];
            $summary['inserted']++;
            $debug['insert_results'][$txUuid] = [
                'status' => 'inserted',
                'transaction_code' => $txCode,
                'items_count' => count($items),
            ];
        } catch (Throwable $eTx) {
            if (!$pdo->inTransaction()) throw $eTx;
            $pdo->exec('ROLLBACK TO SAVEPOINT sync_sale');
            $pdo->exec('RELEASE SAVEPOINT sync_sale');
            $results['transactions'][$txUuid] = ['status' => 'failed', 'message' => $eTx->getMessage()];
            $summary['failed']++;
            $debug['insert_results'][$txUuid] = [
                'status' => 'failed',
                'error' => $eTx->getMessage(),
                'step' => 'insert_sales',
            ];
            if ($debugMode) {
                $debug['sql_exception'] = $eTx->getMessage();
            }
        }
    }

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $payload = [
        'ok' => false,
        'message' => 'Server error: ' . $e->getMessage(),
    ];
    if ($debugMode) {
        $payload['debug'] = [
            'step' => 'push_main',
            'transaction_count' => count($incomingTransactions),
            'table' => 'sales',
            'sql_exception' => $e->getMessage(),
            'offline_uuids' => $debug['offline_uuids'],
        ];
    }
    api_json($payload, 500);
}

$response = [
    'ok' => true,
    'results' => $results,
    'summary' => $summary,
    'received_transactions' => (int)$summary['received'],
    'inserted_transactions' => (int)$summary['inserted'],
    'duplicate_transactions' => (int)$summary['exists'],
    'failed_transactions' => (int)$summary['failed'],
    'errors' => array_values(array_filter(array_map(
        static fn($row) => is_array($row) ? ($row['message'] ?? null) : null,
        $results['transactions']
    ))),
];
if ($debugMode) {
    $response['debug'] = $debug;
}
api_json($response);
