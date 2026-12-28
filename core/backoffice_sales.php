<?php

require_once __DIR__ . '/api_pairing.php';
require_once __DIR__ . '/backoffice_versions.php';
require_once __DIR__ . '/revenue_periods.php';
require_once __DIR__ . '/single_branch.php';

function adena_bo_sales_branch(array $connection): ?int {
  if (!array_key_exists('branch_id', $_GET)) return null;
  $id = filter_var($_GET['branch_id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
  if (!$id || !pairing_scope_allows((string)$connection['access_scope'], 'sales.view')
      || $id !== adena_single_branch_id()) {
    pairing_err('Cabang di luar cakupan koneksi.', 403);
  }
  $stmt = db()->prepare('SELECT id FROM branches WHERE id=? AND is_active=1');
  $stmt->execute([$id]);
  if (!$stmt->fetchColumn()) pairing_err('Cabang di luar cakupan koneksi.', 403);
  return $id;
}

function adena_bo_sales_columns(): array {
  static $columns = null;
  return $columns ??= db()->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='sales'")->fetchAll(PDO::FETCH_COLUMN);
}

function adena_bo_sales_filter_sql(): string {
  $columns = adena_bo_sales_columns();
  $where = [];
  if (in_array('return_reason', $columns, true)) $where[] = "(return_reason IS NULL OR return_reason='')";
  if (in_array('is_active_revision', $columns, true)) $where[] = 'COALESCE(is_active_revision,1)=1';
  if (in_array('include_in_sales_report', $columns, true)) $where[] = 'COALESCE(include_in_sales_report,1)=1';
  return $where ? ' AND '.implode(' AND ', $where) : '';
}

function adena_bo_sales_query(array $period, ?int $branchId): array {
  if (!adena_bo_sales_columns()) pairing_err('Sumber penjualan belum tersedia.', 503);
  adena_revenue_wib_session(db());
  $params = adena_revenue_sql_bounds($period, new DateTimeZone('+07:00'));
  $where = 'sold_at>=? AND sold_at<?' . adena_bo_sales_filter_sql();
  if ($branchId !== null) {
    $where .= ' AND branch_id=?';
    $params[] = $branchId;
  }
  return [$where, $params];
}

function adena_bo_sales_transaction_key(): string {
  $group = in_array('transaction_group_uuid', adena_bo_sales_columns(), true)
    ? "CONCAT('g:', NULLIF(transaction_group_uuid,''))," : '';
  return "CAST(COALESCE({$group}CONCAT('c:',NULLIF(transaction_code,'')),CONCAT('i:',id)) AS BINARY)";
}

function adena_bo_sales_scope(?int $branchId): array {
  return ['type'=>$branchId === null ? 'store' : 'branch', 'branch_id'=>$branchId];
}
