<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/rbac.php';

function ensure_inventory_module_schema(): void {
  adena_require_schema(db(), '02a_00_inventory');
  ensure_products_inventory_columns();
}

function ensure_products_inventory_columns(): void {
  adena_require_schema(db(), '02a_00_inventory');
  static $normalized = false;
  if ($normalized) return;

  // Existing product normalization also applies to products written since migration.
  try {
    db()->exec("UPDATE products SET base_unit='pcs' WHERE (base_unit IS NULL OR TRIM(base_unit)='') AND product_type='raw_material'");
    db()->exec("UPDATE products SET purchase_unit=base_unit WHERE purchase_unit IS NULL OR TRIM(purchase_unit)=''");
    db()->exec("UPDATE products SET sale_unit=base_unit WHERE sale_unit IS NULL OR TRIM(sale_unit)=''");
    db()->exec("UPDATE products SET purchase_to_base_factor=1.000000 WHERE purchase_to_base_factor<=0 OR purchase_to_base_factor IS NULL");
    db()->exec("UPDATE products SET sale_to_base_factor=1.000000 WHERE sale_to_base_factor<=0 OR sale_to_base_factor IS NULL");
    db()->exec("UPDATE products SET show_on_pos=0, show_on_landing=0 WHERE product_type='raw_material' AND show_on_pos=1 AND show_on_landing=1");
    $normalized = true;
  } catch (Throwable $e) {
    // Keep legacy tolerance for product normalization.
  }
}

function ensure_products_reorder_level_column(): void {
  adena_require_schema(db(), '02a_00_inventory');
}

function inventory_branches(): array {
  $stmt = db()->query("SELECT id, branch_code, branch_name, is_active FROM branches WHERE is_active=1 ORDER BY branch_name ASC");
  return $stmt->fetchAll();
}

if (!function_exists('active_branch_id')) {
  function active_branch_id(): int {
    $id = (int)setting('active_branch_id', '1');
    if ($id > 0) return $id;
    return 1;
  }
}

function ensure_branch_product_prices_table(): void {
  try {
    db()->exec("CREATE TABLE IF NOT EXISTS branch_product_prices (
      id BIGINT AUTO_INCREMENT PRIMARY KEY,
      branch_id INT NOT NULL,
      product_id INT NOT NULL,
      price DECIMAL(18,2) NOT NULL DEFAULT 0,
      is_active TINYINT(1) NOT NULL DEFAULT 1,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY uq_branch_product_price (branch_id, product_id),
      KEY idx_bpp_product (product_id),
      KEY idx_bpp_active (branch_id, is_active)
    ) ENGINE=InnoDB");
  } catch (Throwable $e) {
    // no-op: halaman pemanggil akan menampilkan error bila query utamanya gagal.
  }
}

function sale_stock_base_qty(array $sale, array $product = []): float {
  $qty = (float)($sale['qty'] ?? 0);
  $factor = (float)($product['sale_to_base_factor'] ?? 1);
  if ($factor <= 0) $factor = 1.0;
  return round($qty * $factor, 4);
}

function sale_stock_row_by_id(int $saleId): ?array {
  if ($saleId <= 0) return null;
  $stmt = db()->prepare("SELECT s.*, p.track_stock, p.product_type, p.sale_to_base_factor
    FROM sales s
    LEFT JOIN products p ON p.id=s.product_id
    WHERE s.id=? LIMIT 1");
  $stmt->execute([$saleId]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  return $row ?: null;
}

function sale_stock_out_already_applied(int $saleId): bool {
  $stmt = db()->prepare("SELECT id FROM stock_ledger WHERE ref_table='sales' AND ref_id=? AND trans_type IN ('sale_stock_out','pos_sale','sale_revision_apply') LIMIT 1");
  $stmt->execute([$saleId]);
  return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
}

function sale_stock_rollback_already_applied(int $saleId): bool {
  $stmt = db()->prepare("SELECT id FROM stock_ledger WHERE ref_table='sales' AND ref_id=? AND trans_type='sale_stock_rollback' LIMIT 1");
  $stmt->execute([$saleId]);
  return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
}

function sale_stock_out_qty_from_ledger(int $saleId): float {
  $stmt = db()->prepare("SELECT COALESCE(SUM(qty_out),0) AS qty FROM stock_ledger WHERE ref_table='sales' AND ref_id=? AND trans_type='sale_stock_out'");
  $stmt->execute([$saleId]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  return (float)($row['qty'] ?? 0);
}

function apply_sale_stock_out_by_sale_id(int $saleId, int $userId = 0, string $note = 'Penjualan'): void {
  $sale = sale_stock_row_by_id($saleId);
  if (!$sale) return;
  if (sale_stock_out_already_applied($saleId)) return;

  $branchId = (int)($sale['branch_id'] ?? 0);
  $productId = (int)($sale['product_id'] ?? 0);
  if ($branchId <= 0) $branchId = active_branch_id();
  if ($productId <= 0) return;
  if ((int)($sale['track_stock'] ?? 1) !== 1) return;
  if (($sale['product_type'] ?? 'finished_good') === 'service') return;

  $qty = sale_stock_base_qty($sale, $sale);
  if ($qty <= 0) return;

  add_stock_ledger([
    'branch_id' => $branchId,
    'product_id' => $productId,
    'trans_type' => 'sale_stock_out',
    'ref_table' => 'sales',
    'ref_id' => $saleId,
    'qty_in' => 0,
    'qty_out' => $qty,
    'unit_cost' => null,
    'note' => $note,
    'created_by' => $userId > 0 ? $userId : null,
  ]);
}

function rollback_sale_stock_in_by_sale_id(int $saleId, int $userId = 0, string $note = 'Rollback stok penjualan'): void {
  $sale = sale_stock_row_by_id($saleId);
  if (!$sale) return;
  if (sale_stock_rollback_already_applied($saleId)) return;

  $qtyOut = sale_stock_out_qty_from_ledger($saleId);
  if ($qtyOut <= 0) return; // Jangan menambah stok bila penjualan lama belum pernah mengurangi stok.

  $branchId = (int)($sale['branch_id'] ?? 0);
  $productId = (int)($sale['product_id'] ?? 0);
  if ($branchId <= 0) $branchId = active_branch_id();
  if ($productId <= 0) return;

  add_stock_ledger([
    'branch_id' => $branchId,
    'product_id' => $productId,
    'trans_type' => 'sale_stock_rollback',
    'ref_table' => 'sales',
    'ref_id' => $saleId,
    'qty_in' => $qtyOut,
    'qty_out' => 0,
    'unit_cost' => null,
    'note' => $note,
    'created_by' => $userId > 0 ? $userId : null,
  ]);
}

function rollback_sale_stock_in_by_transaction_code(string $transactionCode, int $userId = 0, string $note = 'Rollback stok penjualan'): void {
  $transactionCode = trim($transactionCode);
  if ($transactionCode === '') return;
  $stmt = db()->prepare("SELECT id FROM sales WHERE transaction_code=? ORDER BY id ASC");
  $stmt->execute([$transactionCode]);
  $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
  foreach ($rows as $row) {
    rollback_sale_stock_in_by_sale_id((int)$row['id'], $userId, $note);
  }
}

function branch_stock(int $branchId, int $productId): float {
  $stmt = db()->prepare("SELECT COALESCE(SUM(qty_in - qty_out),0) AS qty FROM stock_ledger WHERE branch_id=? AND product_id=?");
  $stmt->execute([$branchId, $productId]);
  $row = $stmt->fetch();
  return (float)($row['qty'] ?? 0);
}

function add_stock_ledger(array $row): void {
  $stmt = db()->prepare("INSERT INTO stock_ledger (branch_id,product_id,trans_type,ref_table,ref_id,qty_in,qty_out,unit_cost,note,created_by)
    VALUES (?,?,?,?,?,?,?,?,?,?)");
  $stmt->execute([
    (int)$row['branch_id'],
    (int)$row['product_id'],
    (string)$row['trans_type'],
    (string)$row['ref_table'],
    (int)$row['ref_id'],
    (float)($row['qty_in'] ?? 0),
    (float)($row['qty_out'] ?? 0),
    isset($row['unit_cost']) ? (float)$row['unit_cost'] : null,
    $row['note'] ?? null,
    isset($row['created_by']) ? (int)$row['created_by'] : null,
  ]);
}

function get_active_bom_for_product(int $productId, int $branchId): ?array {
  $stmt = db()->prepare("SELECT * FROM bom_headers
    WHERE finished_product_id=? AND is_active=1 AND (branch_id IS NULL OR branch_id=?)
    ORDER BY CASE WHEN branch_id=? THEN 0 ELSE 1 END, id DESC LIMIT 1");
  $stmt->execute([$productId, $branchId, $branchId]);
  $bom = $stmt->fetch();
  return $bom ?: null;
}

function explode_bom_requirements(int $bomId, float $qtyToProduce): array {
  $stmt = db()->prepare("SELECT bi.*, p.name AS material_name, p.product_type, p.base_unit, p.purchase_unit, p.purchase_to_base_factor, p.sale_unit, p.sale_to_base_factor
    FROM bom_items bi
    JOIN products p ON p.id = bi.material_product_id
    WHERE bi.bom_id=?
    ORDER BY bi.sort_order ASC, bi.id ASC");
  $stmt->execute([$bomId]);
  $items = $stmt->fetchAll();

  $stmt = db()->prepare("SELECT yield_qty FROM bom_headers WHERE id=? LIMIT 1");
  $stmt->execute([$bomId]);
  $h = $stmt->fetch();
  $yield = max(0.0001, (float)($h['yield_qty'] ?? 1));
  $factor = $qtyToProduce / $yield;

  $out = [];
  foreach ($items as $it) {
    if (($it['product_type'] ?? '') !== 'raw_material') {
      throw new Exception('BOM item wajib produk raw material.');
    }
    $req = $factor * (float)$it['qty_per_yield'];
    $wastage = (float)$it['wastage_pct'];
    if ($wastage > 0) {
      $req *= (1 + ($wastage / 100));
    }
    $out[] = [
      'material_product_id' => (int)$it['material_product_id'],
      'required_qty' => round($req, 4),
      'actual_qty' => round($req, 4),
      'unit_cost' => null,
    ];
  }
  return $out;
}

function create_production_with_items(PDO $db, array $header, array $items): int {
  $stmt = $db->prepare("INSERT INTO production_headers
    (production_no, branch_id, bom_id, finished_product_id, production_date, qty_to_produce, status, mode_source, notes, created_by)
    VALUES (?,?,?,?,?,?,?,?,?,?)");
  $stmt->execute([
    $header['production_no'],
    (int)$header['branch_id'],
    (int)$header['bom_id'],
    (int)$header['finished_product_id'],
    $header['production_date'],
    (float)$header['qty_to_produce'],
    $header['status'] ?? 'draft',
    $header['mode_source'] ?? 'manual_menu',
    $header['notes'] ?? null,
    isset($header['created_by']) ? (int)$header['created_by'] : null,
  ]);
  $id = (int)$db->lastInsertId();

  $stmtItem = $db->prepare("INSERT INTO production_items (production_id, material_product_id, required_qty, actual_qty, unit_cost)
    VALUES (?,?,?,?,?)");
  foreach ($items as $it) {
    $stmtItem->execute([$id, (int)$it['material_product_id'], (float)$it['required_qty'], (float)$it['actual_qty'], $it['unit_cost']]);
  }
  return $id;
}

function post_production(int $productionId, int $userId, string $consumeTransType = 'production_consume', string $outputTransType = 'production_output'): void {
  $db = db();
  $stmt = $db->prepare("SELECT * FROM production_headers WHERE id=? LIMIT 1");
  $stmt->execute([$productionId]);
  $h = $stmt->fetch();
  if (!$h) throw new Exception('Dokumen produksi tidak ditemukan.');
  if ($h['status'] !== 'draft') throw new Exception('Hanya dokumen draft yang dapat diposting.');

  $stmt = $db->prepare("SELECT * FROM production_items WHERE production_id=?");
  $stmt->execute([$productionId]);
  $items = $stmt->fetchAll();
  if (empty($items)) throw new Exception('Item produksi kosong.');

  foreach ($items as $it) {
    $stock = branch_stock((int)$h['branch_id'], (int)$it['material_product_id']);
    if ($stock < (float)$it['actual_qty']) {
      throw new Exception('Stok bahan baku tidak cukup untuk posting produksi.');
    }
  }

  foreach ($items as $it) {
    add_stock_ledger([
      'branch_id' => (int)$h['branch_id'],
      'product_id' => (int)$it['material_product_id'],
      'trans_type' => $consumeTransType,
      'ref_table' => 'production_headers',
      'ref_id' => $productionId,
      'qty_in' => 0,
      'qty_out' => (float)$it['actual_qty'],
      'unit_cost' => $it['unit_cost'],
      'note' => 'Konsumsi produksi',
      'created_by' => $userId,
    ]);
  }

  add_stock_ledger([
    'branch_id' => (int)$h['branch_id'],
    'product_id' => (int)$h['finished_product_id'],
    'trans_type' => $outputTransType,
    'ref_table' => 'production_headers',
    'ref_id' => $productionId,
    'qty_in' => (float)$h['qty_to_produce'],
    'qty_out' => 0,
    'unit_cost' => null,
    'note' => 'Hasil produksi',
    'created_by' => $userId,
  ]);

  $stmt = $db->prepare("UPDATE production_headers SET status='posted', posted_by=?, posted_at=NOW() WHERE id=?");
  $stmt->execute([$userId, $productionId]);
}

function inventory_is_owner(array $user): bool {
  return ($user['role'] ?? '') === 'owner';
}

function inventory_require_stock_role(): array {
  return require_menu_access('stok_opname', 'view');
}

function stock_opname_warning_threshold(): float {
  return 10.0;
}

function stock_variance_needs_warning(float $varianceQty): bool {
  return abs($varianceQty) > stock_opname_warning_threshold();
}

function stock_variance_reason_required(float $varianceQty): bool {
  return abs($varianceQty) > 0.00001;
}

function stock_status_label(float $stockQty, float $reorderLevel): string {
  if ($stockQty <= 0) return 'Habis';
  if ($reorderLevel > 0 && $stockQty <= $reorderLevel) return 'Menipis';
  return 'Aman';
}

function generate_stock_opname_no(PDO $db): string {
  $prefix = 'SO-' . date('Ymd-His');
  for ($i = 0; $i < 10; $i++) {
    $suffix = strtoupper(bin2hex(random_bytes(2)));
    $no = $prefix . '-' . $suffix;
    $stmt = $db->prepare("SELECT id FROM stock_opname_headers WHERE opname_no=? LIMIT 1");
    $stmt->execute([$no]);
    if (!$stmt->fetch()) return $no;
  }
  return $prefix . '-' . strtoupper(bin2hex(random_bytes(4)));
}

function stock_products_for_opname(int $branchId, string $search = '', string $category = '', string $productType = ''): array {
  $params = [$branchId];
  $sql = "SELECT p.id, p.name, p.category, p.product_type, p.track_stock, p.reorder_level, p.base_unit, p.purchase_unit, p.purchase_to_base_factor, p.sale_unit, p.sale_to_base_factor,
      COALESCE(SUM(sl.qty_in - sl.qty_out),0) AS current_stock
    FROM products p
    LEFT JOIN stock_ledger sl ON sl.product_id=p.id AND sl.branch_id=?
    WHERE p.track_stock=1 AND p.product_type IN ('raw_material','finished_good')";

  if ($search !== '') {
    $sql .= " AND (p.name LIKE ? OR COALESCE(p.category,'') LIKE ? OR CAST(p.id AS CHAR) LIKE ?)";
    $term = '%' . $search . '%';
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
  }
  if ($category !== '') {
    $sql .= " AND COALESCE(p.category,'') = ?";
    $params[] = $category;
  }
  if ($productType !== '' && in_array($productType, ['raw_material', 'finished_good', 'service'], true)) {
    $sql .= " AND p.product_type = ?";
    $params[] = $productType;
  }
  $sql .= " GROUP BY p.id ORDER BY p.name ASC";

  $stmt = db()->prepare($sql);
  $stmt->execute($params);
  return $stmt->fetchAll();
}

function stock_products_for_stock_view(int $branchId, string $search = '', string $category = '', string $productType = ''): array {
  $params = [$branchId];
  $sql = "SELECT p.id, p.name, p.category, p.product_type, p.track_stock, p.reorder_level,
      p.base_unit, p.purchase_unit, p.purchase_to_base_factor, p.sale_unit, p.sale_to_base_factor,
      COALESCE(st.current_stock,0) AS current_stock
    FROM products p
    LEFT JOIN (
      SELECT product_id, SUM(qty_in - qty_out) AS current_stock
      FROM stock_ledger
      WHERE branch_id=?
      GROUP BY product_id
    ) st ON st.product_id=p.id
    WHERE 1=1";

  if ($search !== '') {
    $sql .= " AND (p.name LIKE ? OR COALESCE(p.category,'') LIKE ? OR CAST(p.id AS CHAR) LIKE ?)";
    $term = '%' . $search . '%';
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
  }
  if ($category !== '') {
    $sql .= " AND COALESCE(p.category,'') = ?";
    $params[] = $category;
  }
  if ($productType !== '' && in_array($productType, ['raw_material', 'finished_good', 'service'], true)) {
    $sql .= " AND p.product_type = ?";
    $params[] = $productType;
  }

  $sql .= " ORDER BY p.name ASC";
  $stmt = db()->prepare($sql);
  $stmt->execute($params);
  return $stmt->fetchAll();
}


function store_goods_for_purchase(int $branchId, string $search = '', string $category = ''): array {
  $params = [$branchId];
  $sql = "SELECT p.id, p.name, p.category, p.product_type, p.track_stock, p.allow_direct_purchase,
      p.base_unit, p.purchase_unit, p.purchase_to_base_factor, p.sale_unit, p.sale_to_base_factor,
      COALESCE(st.current_stock,0) AS current_stock
    FROM products p
    LEFT JOIN (
      SELECT product_id, SUM(qty_in - qty_out) AS current_stock
      FROM stock_ledger
      WHERE branch_id=?
      GROUP BY product_id
    ) st ON st.product_id=p.id
    WHERE p.product_type='finished_good'
      AND COALESCE(p.track_stock,1)=1";

  if ($search !== '') {
    $sql .= " AND (p.name LIKE ? OR COALESCE(p.category,'') LIKE ? OR CAST(p.id AS CHAR) LIKE ?)";
    $term = '%' . $search . '%';
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
  }
  if ($category !== '') {
    $sql .= " AND COALESCE(p.category,'') = ?";
    $params[] = $category;
  }

  $sql .= " ORDER BY p.name ASC";
  $stmt = db()->prepare($sql);
  $stmt->execute($params);
  return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function stock_categories(): array {
  $stmt = db()->query("SELECT DISTINCT category FROM products WHERE category IS NOT NULL AND category<>'' ORDER BY category ASC");
  return $stmt->fetchAll();
}

function create_stock_opname_draft(PDO $db, array $header, array $products): int {
  if (empty($products)) throw new Exception('Tidak ada produk untuk opname.');
  $opnameNo = generate_stock_opname_no($db);
  $stmt = $db->prepare("INSERT INTO stock_opname_headers (opname_no,branch_id,opname_date,status,notes,created_by) VALUES (?,?,?,?,?,?)");
  $stmt->execute([
    $opnameNo,
    (int)$header['branch_id'],
    (string)$header['opname_date'],
    'draft',
    $header['notes'] ?? null,
    (int)$header['created_by'],
  ]);
  $opnameId = (int)$db->lastInsertId();

  $itemStmt = $db->prepare("INSERT INTO stock_opname_items
    (opname_id,product_id,system_qty,physical_qty,variance_qty,variance_type,reason_note,line_note,warning_flag)
    VALUES (?,?,?,?,?,?,?,?,?)");
  foreach ($products as $p) {
    $systemQty = (float)($p['current_stock'] ?? 0);
    // Stok sistem boleh bernilai negatif karena berasal dari ledger.
    // Kuantitas fisik tidak boleh negatif, sehingga default fisik dibuat minimal 0.
    // Contoh: sistem -1, fisik default 0 => variance +1; bila user isi fisik 5 => variance +6 dan saldo akhir menjadi 5 saat approval.
    $physicalQty = $systemQty < 0 ? 0.0 : $systemQty;
    $variance = round($physicalQty - $systemQty, 4);
    $type = 'zero';
    if ($variance > 0) $type = 'plus';
    if ($variance < 0) $type = 'minus';
    $itemStmt->execute([
      $opnameId,
      (int)$p['id'],
      $systemQty,
      $physicalQty,
      $variance,
      $type,
      null,
      null,
      stock_variance_needs_warning($variance) ? 1 : 0,
    ]);
  }
  return $opnameId;
}

function get_stock_opname_header(int $id): ?array {
  $stmt = db()->prepare("SELECT h.*, b.branch_name, u.name AS creator_name, ua.name AS approver_name
    FROM stock_opname_headers h
    LEFT JOIN branches b ON b.id=h.branch_id
    LEFT JOIN users u ON u.id=h.created_by
    LEFT JOIN users ua ON ua.id=h.approved_by
    WHERE h.id=? LIMIT 1");
  $stmt->execute([$id]);
  $row = $stmt->fetch();
  return $row ?: null;
}

function get_stock_opname_items(int $opnameId): array {
  $stmt = db()->prepare("SELECT i.*, p.name product_name, p.category, p.product_type, p.reorder_level, p.base_unit, p.purchase_unit, p.purchase_to_base_factor, p.sale_unit, p.sale_to_base_factor
    FROM stock_opname_items i
    JOIN products p ON p.id=i.product_id
    WHERE i.opname_id=?
    ORDER BY p.name ASC");
  $stmt->execute([$opnameId]);
  return $stmt->fetchAll();
}

function save_stock_opname_items(PDO $db, int $opnameId, array $rows): void {
  $header = get_stock_opname_header($opnameId);
  if (!$header) throw new Exception('Dokumen opname tidak ditemukan.');
  if (($header['status'] ?? '') !== 'draft') throw new Exception('Hanya draft yang dapat diedit.');
  if (empty($rows)) throw new Exception('Item opname wajib ada.');

  $stmt = $db->prepare("UPDATE stock_opname_items
    SET physical_qty=?, variance_qty=?, variance_type=?, reason_note=?, line_note=?, warning_flag=?, updated_at=NOW()
    WHERE id=? AND opname_id=?");

  foreach ($rows as $row) {
    $itemId = (int)($row['id'] ?? 0);
    $physicalQty = (float)($row['physical_qty'] ?? 0);
    if ($physicalQty < 0) throw new Exception('Physical qty tidak boleh negatif.');
    $reason = trim((string)($row['reason_note'] ?? ''));
    $lineNote = trim((string)($row['line_note'] ?? ''));
    $systemQty = (float)($row['system_qty'] ?? 0);
    $variance = round($physicalQty - $systemQty, 4);
    $type = 'zero';
    if ($variance > 0) $type = 'plus';
    if ($variance < 0) $type = 'minus';
    if (stock_variance_reason_required($variance) && $reason === '') {
      throw new Exception('Alasan selisih wajib diisi untuk variance tidak nol.');
    }
    $stmt->execute([
      $physicalQty,
      $variance,
      $type,
      $reason !== '' ? $reason : null,
      $lineNote !== '' ? $lineNote : null,
      stock_variance_needs_warning($variance) ? 1 : 0,
      $itemId,
      $opnameId,
    ]);
  }
}

function submit_stock_opname(PDO $db, int $opnameId, int $userId = 0): void {
  $header = get_stock_opname_header($opnameId);
  if (!$header) throw new Exception('Dokumen opname tidak ditemukan.');
  if (($header['status'] ?? '') !== 'draft') throw new Exception('Hanya draft yang bisa disubmit.');
  $items = get_stock_opname_items($opnameId);
  if (empty($items)) throw new Exception('Item opname kosong.');
  foreach ($items as $it) {
    $physical = (float)$it['physical_qty'];
    if ($physical < 0) throw new Exception('Physical qty tidak boleh negatif.');
    $variance = (float)$it['variance_qty'];
    if (stock_variance_reason_required($variance) && trim((string)($it['reason_note'] ?? '')) === '') {
      throw new Exception('Masih ada item selisih tanpa alasan.');
    }
  }
  $stmt = $db->prepare("UPDATE stock_opname_headers SET status='waiting_approval', updated_at=NOW() WHERE id=?");
  $stmt->execute([$opnameId]);
  approve_stock_opname($db, $opnameId, $userId, 'Auto approved saat submit stok opname');
}

function approve_stock_opname(PDO $db, int $opnameId, int $userId, string $note = ''): void {
  $stmt = $db->prepare("SELECT * FROM stock_opname_headers WHERE id=? LIMIT 1 FOR UPDATE");
  $stmt->execute([$opnameId]);
  $header = $stmt->fetch();
  if (!$header) throw new Exception('Dokumen opname tidak ditemukan.');
  if (($header['status'] ?? '') !== 'waiting_approval') throw new Exception('Hanya status menunggu approval yang bisa diapprove.');

  $items = get_stock_opname_items($opnameId);
  if (empty($items)) throw new Exception('Item opname kosong.');
  foreach ($items as $it) {
    $variance = (float)$it['variance_qty'];
    if (abs($variance) < 0.00001) continue;
    $transType = $variance > 0 ? 'stock_opname_adjustment_plus' : 'stock_opname_adjustment_minus';
    $reason = trim((string)($it['reason_note'] ?? ''));
    $lineNote = trim((string)($it['line_note'] ?? ''));
    $noteParts = ['Adjustment stok opname ' . (string)$header['opname_no']];
    if ($reason !== '') $noteParts[] = 'Alasan: ' . $reason;
    if ($lineNote !== '') $noteParts[] = 'Catatan: ' . $lineNote;

    add_stock_ledger([
      'branch_id' => (int)$header['branch_id'],
      'product_id' => (int)$it['product_id'],
      'trans_type' => $transType,
      'ref_table' => 'stock_opname_headers',
      'ref_id' => $opnameId,
      'qty_in' => $variance > 0 ? abs($variance) : 0,
      'qty_out' => $variance < 0 ? abs($variance) : 0,
      'unit_cost' => null,
      'note' => implode(' | ', $noteParts),
      'created_by' => $userId,
    ]);
  }

  $stmt = $db->prepare("UPDATE stock_opname_headers
    SET status='approved', approved_by=?, approved_at=NOW(), approval_note=?, updated_at=NOW()
    WHERE id=?");
  $stmt->execute([$userId, $note !== '' ? $note : null, $opnameId]);
}

function reject_stock_opname(PDO $db, int $opnameId, int $userId, string $note = ''): void {
  if ($note === '') throw new Exception('Catatan reject wajib diisi.');
  $stmt = $db->prepare("UPDATE stock_opname_headers
    SET status='rejected', approved_by=?, approved_at=NOW(), approval_note=?, updated_at=NOW()
    WHERE id=? AND status='waiting_approval'");
  $stmt->execute([$userId, $note, $opnameId]);
  if ($stmt->rowCount() <= 0) throw new Exception('Dokumen tidak bisa direject.');
}

function cancel_stock_opname(PDO $db, int $opnameId): void {
  $stmt = $db->prepare("UPDATE stock_opname_headers SET status='cancelled', updated_at=NOW()
    WHERE id=? AND status IN ('draft','waiting_approval')");
  $stmt->execute([$opnameId]);
  if ($stmt->rowCount() <= 0) throw new Exception('Hanya draft/menunggu approval yang bisa dibatalkan.');
}

function stock_card_rows(int $branchId, int $productId, string $dateFrom = '', string $dateTo = ''): array {
  $params = [$branchId, $productId];
  $sql = "SELECT sl.*, u.name AS user_name, soh.opname_no, ph.purchase_no, pr.production_no
    FROM stock_ledger sl
    LEFT JOIN users u ON u.id=sl.created_by
    LEFT JOIN stock_opname_headers soh ON soh.id=sl.ref_id AND sl.ref_table='stock_opname_headers'
    LEFT JOIN purchase_headers ph ON ph.id=sl.ref_id AND sl.ref_table='purchase_headers'
    LEFT JOIN production_headers pr ON pr.id=sl.ref_id AND sl.ref_table='production_headers'
    WHERE sl.branch_id=? AND sl.product_id=?";
  if ($dateFrom !== '') {
    $sql .= " AND DATE(sl.created_at) >= ?";
    $params[] = $dateFrom;
  }
  if ($dateTo !== '') {
    $sql .= " AND DATE(sl.created_at) <= ?";
    $params[] = $dateTo;
  }
  $sql .= " ORDER BY sl.created_at ASC, sl.id ASC";
  $stmt = db()->prepare($sql);
  $stmt->execute($params);
  return $stmt->fetchAll();
}
