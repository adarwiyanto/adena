<?php
require_once __DIR__ . '/inventory.php';

function ensure_sale_cancellation_schema(PDO $db): void {
  $db->exec("CREATE TABLE IF NOT EXISTS sale_loyalty_effects (
    transaction_code VARCHAR(80) PRIMARY KEY,
    customer_id BIGINT NULL,
    order_id BIGINT NULL,
    points_earned INT NOT NULL DEFAULT 0,
    points_spent INT NULL,
    carry_value INT NOT NULL DEFAULT 0,
    remainder_before INT NULL,
    remainder_after INT NULL
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $db->exec("CREATE TABLE IF NOT EXISTS sale_cancellations (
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
}

function record_sale_loyalty(PDO $db, string $code, ?int $customerId, ?int $orderId, int $earned, ?int $spent, int $carryValue = 0, ?int $before = null, ?int $after = null): void {
  $stmt = $db->prepare('INSERT INTO sale_loyalty_effects VALUES (?,?,?,?,?,?,?,?)');
  $stmt->execute([$code, $customerId, $orderId, $earned, $spent, $carryValue, $before, $after]);
}

function reverse_sale_loyalty(PDO $db, array $effect): bool {
  $review = $effect['points_spent'] === null;
  if ($effect['order_id']) {
    $stmt = $db->prepare("UPDATE orders SET status='cancelled' WHERE id=? AND status='completed'");
    $stmt->execute([(int)$effect['order_id']]);
  }
  if (!$effect['customer_id']) return $review;
  $stmt = $db->prepare('SELECT loyalty_remainder FROM customers WHERE id=? FOR UPDATE');
  $stmt->execute([(int)$effect['customer_id']]);
  $current = $stmt->fetchColumn();
  if ($current === false) return true;
  $delta = (int)$effect['points_spent'] - (int)$effect['points_earned'];
  $carryValue = (int)$effect['carry_value'];
  if ($carryValue > 0) {
    if ((string)setting('loyalty_remainder_mode', 'discard') !== 'carry' ||
        (int)setting('loyalty_point_value', '0') !== $carryValue) {
      $review = true;
    } else {
      $remainder = (int)$current + (int)$effect['remainder_before'] - (int)$effect['remainder_after'];
      if ($remainder < 0) {
        $remainder += $carryValue;
        $delta--;
      } elseif ($remainder >= $carryValue) {
        $remainder -= $carryValue;
        $delta++;
      }
      $stmt = $db->prepare('UPDATE customers SET loyalty_remainder=? WHERE id=?');
      $stmt->execute([$remainder, (int)$effect['customer_id']]);
    }
  }
  $stmt = $db->prepare('UPDATE customers SET loyalty_points=loyalty_points+? WHERE id=?');
  $stmt->execute([$delta, (int)$effect['customer_id']]);
  return $review;
}

function cancel_owner_sale(PDO $db, string $code, int $legacyId, int $actorId): array {
  $coded = $code !== '' && strpos($code, 'LEGACY-') !== 0;
  $db->beginTransaction();
  try {
    $where = $coded ? 'transaction_code=?' : 'id=?';
    $key = $coded ? $code : $legacyId;
    $stmt = $db->prepare("SELECT * FROM sales WHERE $where AND is_active_revision=1 ORDER BY id FOR UPDATE");
    $stmt->execute([$key]);
    $sales = $stmt->fetchAll();
    if (!$sales) throw new RuntimeException('Transaksi aktif tidak ditemukan.');
    $baseCode = (string)($sales[0]['base_sale_code'] ?: ($coded ? $code : 'LEGACY-' . $legacyId));
    $stmt = $db->prepare('SELECT * FROM sale_loyalty_effects WHERE transaction_code=?');
    $stmt->execute([$baseCode]);
    $effect = $stmt->fetch();

    $moves = $db->prepare("SELECT branch_id, product_id, SUM(qty_out-qty_in) AS quantity
      FROM stock_ledger WHERE ref_table='sales' AND ref_id=?
      AND trans_type IN ('sale_stock_out','pos_sale','sale_revision_apply','sale_stock_rollback','sale_revision_rollback')
      GROUP BY branch_id, product_id HAVING quantity<>0");
    $productions = $db->prepare("SELECT DISTINCT production_id FROM sales_production_links WHERE transaction_code IN (?,?) ORDER BY production_id");
    $productions->execute([$baseCode, $code]);
    $productionIds = $productions->fetchAll(PDO::FETCH_COLUMN);
    foreach ($sales as $sale) {
      $moves->execute([(int)$sale['id']]);
      foreach ($moves->fetchAll() as $move) {
        $quantity = (float)$move['quantity'];
        add_stock_ledger([
          'branch_id' => $move['branch_id'], 'product_id' => $move['product_id'],
          'ref_table' => 'sales', 'ref_id' => $sale['id'], 'trans_type' => 'sale_cancel_stock',
          'qty_in' => max(0, $quantity), 'qty_out' => max(0, -$quantity),
          'note' => 'Pembatalan penjualan ' . $baseCode, 'created_by' => $actorId,
        ]);
      }
    }
    foreach ($productionIds as $productionId) {
      $stmt = $db->prepare("SELECT status FROM production_headers WHERE id=? AND mode_source='pos_auto' FOR UPDATE");
      $stmt->execute([$productionId]);
      if ($stmt->fetchColumn() !== 'posted') continue;
      $stmt = $db->prepare("SELECT * FROM stock_ledger WHERE ref_table='production_headers' AND ref_id=?
        AND trans_type IN ('pos_sale_autoproduction_consume','pos_sale_autoproduction_output') ORDER BY id");
      $stmt->execute([$productionId]);
      $productionMoves = $stmt->fetchAll();
      if (!$productionMoves) throw new RuntimeException('Mutasi stok produksi otomatis tidak ditemukan.');
      foreach ($productionMoves as $move) {
        if ((float)$move['qty_in'] > 0 && branch_stock((int)$move['branch_id'], (int)$move['product_id']) < (float)$move['qty_in']) {
          throw new RuntimeException('Stok barang jadi tidak cukup untuk membatalkan produksi otomatis.');
        }
        add_stock_ledger([
          'branch_id' => $move['branch_id'], 'product_id' => $move['product_id'],
          'ref_table' => 'production_headers', 'ref_id' => $productionId, 'trans_type' => 'sale_cancel_production',
          'qty_in' => $move['qty_out'], 'qty_out' => $move['qty_in'], 'unit_cost' => $move['unit_cost'],
          'note' => 'Pembatalan produksi otomatis ' . $baseCode, 'created_by' => $actorId,
        ]);
      }
      $db->prepare("UPDATE production_headers SET status='cancelled' WHERE id=?")->execute([$productionId]);
    }

    $review = $effect ? reverse_sale_loyalty($db, $effect) : true;
    $stmt = $db->prepare("SELECT offline_uuid, local_device_id, local_transaction_id FROM sales
      WHERE base_sale_code=? AND (offline_uuid IS NOT NULL OR local_transaction_id IS NOT NULL)
      ORDER BY revision_no, offline_uuid IS NULL, id LIMIT 1");
    $stmt->execute([$baseCode]);
    $syncIdentity = $stmt->fetch() ?: $sales[0];
    $stmt = $db->prepare('INSERT INTO sale_cancellations (transaction_code,offline_uuid,local_device_id,local_transaction_id,actor_id,needs_points_review) VALUES (?,?,?,?,?,?)');
    $stmt->execute([
      $baseCode, $syncIdentity['offline_uuid'] ?? null, $syncIdentity['local_device_id'] ?? null,
      $syncIdentity['local_transaction_id'] ?? null, $actorId, (int)$review,
    ]);
    $db->prepare("DELETE FROM sales WHERE $where AND is_active_revision=1")->execute([$key]);
    $db->commit();
    return [
      'code' => $baseCode,
      'review' => $review,
      'paths' => array_values(array_unique(array_filter(array_column($sales, 'payment_proof_path')))),
    ];
  } catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    throw $e;
  }
}
