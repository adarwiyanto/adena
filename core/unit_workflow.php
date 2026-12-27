<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/inventory.php';
require_once __DIR__ . '/schema_migrations.php';

function ensure_unit_workflow_schema(): void {
  adena_require_schema(db(), '02a_02_unit_workflow');
  ensure_inventory_module_schema();
}

function unit_rows(string $type = ''): array {
  ensure_unit_workflow_schema();
  try {
    if ($type === 'kitchen') {
      $st = db()->query("SELECT * FROM branches WHERE is_active=1 AND (unit_type='kitchen' OR is_kitchen=1) ORDER BY sort_order, branch_name");
    } elseif ($type === 'branch') {
      $st = db()->query("SELECT * FROM branches WHERE is_active=1 AND (unit_type='branch' OR unit_type IS NULL OR unit_type='') AND COALESCE(is_kitchen,0)=0 ORDER BY sort_order, branch_name");
    } else {
      $st = db()->query("SELECT * FROM branches WHERE is_active=1 ORDER BY unit_type DESC, sort_order, branch_name");
    }
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
  } catch (Throwable $e) { return []; }
}

function unit_first_id(string $type = 'branch'): int {
  $rows = unit_rows($type);
  return (int)($rows[0]['id'] ?? active_branch_id());
}

function selected_unit_id(string $type = 'branch'): int {
  $id = (int)($_GET['unit_id'] ?? $_GET['branch_id'] ?? $_POST['unit_id'] ?? $_POST['branch_id'] ?? 0);
  if ($id > 0) return $id;
  return unit_first_id($type);
}

function selected_unit_row(int $id): ?array {
  ensure_unit_workflow_schema();
  try { $st = db()->prepare("SELECT * FROM branches WHERE id=? LIMIT 1"); $st->execute([$id]); $r = $st->fetch(PDO::FETCH_ASSOC); return $r ?: null; } catch (Throwable $e) { return null; }
}

function unit_dashboard_metrics(int $unitId, string $type, ?array $selected = null): array {
  require_once __DIR__ . '/revenue_periods.php';
  ensure_unit_workflow_schema();
  $out = ['today_sales'=>0,'month_sales'=>0,'today_tx'=>0,'month_tx'=>0,'open_shift'=>null,'stock_low'=>0,'dead_stock'=>[],'payment'=>[],'transfer_pending'=>0,'production_month'=>0,'transfer_month'=>0,'legacy_sales'=>0];
  $clock = adena_revenue_now();
  $today = adena_revenue_period('today', null, null, $clock);
  $month = adena_revenue_period('current_month', null, null, $clock);
  $selected ??= $today;
  $zone = new DateTimeZone('+07:00');
  $summaries = [];
  $summary = static function (array $period) use ($unitId, $zone, &$summaries): array {
    $params = adena_revenue_sql_bounds($period, $zone);
    $key = implode('/', $params);
    if (isset($summaries[$key])) return $summaries[$key];
    try {
      adena_revenue_wib_session(db());
      $st = db()->prepare("SELECT COALESCE(SUM(total),0) total,
        COUNT(DISTINCT COALESCE(transaction_group_uuid, transaction_code, id)) tx
        FROM sales WHERE branch_id=? AND sold_at>=? AND sold_at<? AND include_in_sales_report=1
        AND (return_reason IS NULL OR return_reason='')");
      $st->execute([$unitId, ...$params]);
      $row = $st->fetch(PDO::FETCH_ASSOC);
      return $summaries[$key] = ['total'=>(float)$row['total'], 'tx'=>(int)$row['tx'], 'status'=>'ok'];
    } catch (Throwable $e) {
      error_log('Adena branch revenue: '.$e->getMessage());
      return $summaries[$key] = ['total'=>0.0, 'tx'=>0, 'status'=>'error'];
    }
  };
  $todaySummary = $summary($today);
  $monthSummary = $summary($month);
  $out['today_sales'] = $todaySummary['total'];
  $out['today_tx'] = $todaySummary['tx'];
  $out['month_sales'] = $monthSummary['total'];
  $out['month_tx'] = $monthSummary['tx'];
  $out['month_status'] = $monthSummary['status'];
  $out['period_sales'] = $summary($selected);
  try { $st=db()->prepare("SELECT * FROM pos_shifts WHERE branch_id=? AND status='open' ORDER BY id DESC LIMIT 1"); $st->execute([$unitId]); $out['open_shift']=$st->fetch(PDO::FETCH_ASSOC)?:null; } catch(Throwable $e) {}
  try {
    adena_revenue_wib_session(db());
    $st = db()->prepare("SELECT payment_method, COALESCE(payment_bank,payment_channel_name,'') bank,
      COALESCE(SUM(total),0) total FROM sales WHERE branch_id=? AND sold_at>=? AND sold_at<?
      AND include_in_sales_report=1 GROUP BY payment_method, bank ORDER BY total DESC");
    $st->execute([$unitId, ...adena_revenue_sql_bounds($selected, $zone)]);
    $out['payment'] = $st->fetchAll(PDO::FETCH_ASSOC);
    $out['payment_status'] = 'ok';
  } catch (Throwable $e) {
    error_log('Adena branch payment breakdown: '.$e->getMessage());
    $out['payment_status'] = 'error';
  }
  try { $st=db()->prepare("SELECT COUNT(*) c FROM stock_transfers WHERE to_location_id=? AND status IN ('sent','draft')"); $st->execute([$unitId]); $out['transfer_pending']=(int)($st->fetch(PDO::FETCH_ASSOC)['c']??0); } catch(Throwable $e) {}
  try { $st=db()->prepare("SELECT COALESCE(SUM(qty_to_produce),0) q FROM production_headers WHERE branch_id=? AND status='posted' AND production_date>=DATE_FORMAT(CURDATE(),'%Y-%m-01')"); $st->execute([$unitId]); $out['production_month']=(float)($st->fetch(PDO::FETCH_ASSOC)['q']??0); } catch(Throwable $e) {}
  try { $st=db()->prepare("SELECT COUNT(*) c FROM stock_transfers WHERE from_location_id=? AND created_at>=DATE_FORMAT(CURDATE(),'%Y-%m-01')"); $st->execute([$unitId]); $out['transfer_month']=(int)($st->fetch(PDO::FETCH_ASSOC)['c']??0); } catch(Throwable $e) {}
  try { $st=db()->prepare("SELECT COUNT(*) c FROM sales WHERE branch_id IS NULL OR branch_id=0"); $st->execute(); $out['legacy_sales']=(int)($st->fetch(PDO::FETCH_ASSOC)['c']??0); } catch(Throwable $e) {}
  try {
    $st=db()->prepare("SELECT p.id,p.name,COALESCE(SUM(sl.qty_in-sl.qty_out),0) stock, COALESCE(p.reorder_level,0) reorder_level FROM products p LEFT JOIN stock_ledger sl ON sl.product_id=p.id AND sl.branch_id=? WHERE COALESCE(p.track_stock,1)=1 GROUP BY p.id,p.name,p.reorder_level HAVING reorder_level>0 AND stock<=reorder_level LIMIT 20"); $st->execute([$unitId]); $rows=$st->fetchAll(PDO::FETCH_ASSOC)?:[]; $out['stock_low']=count($rows);
  } catch(Throwable $e) {}
  try {
    $st=db()->prepare("SELECT p.name, COALESCE(SUM(s.qty),0) qty FROM products p LEFT JOIN sales s ON s.product_id=p.id AND s.branch_id=? AND s.sold_at>=DATE_SUB(CURDATE(), INTERVAL 30 DAY) WHERE COALESCE(p.show_on_pos,1)=1 GROUP BY p.id,p.name HAVING qty<=0 ORDER BY p.name LIMIT 10"); $st->execute([$unitId]); $out['dead_stock']=$st->fetchAll(PDO::FETCH_ASSOC)?:[];
  } catch(Throwable $e) {}
  return $out;
}

function unit_url(string $section, int $id, string $page = 'index.php'): string {
  $base = $section === 'dapur' ? 'dapur/' : 'cabang/';
  return base_url($base . $page . '?unit_id=' . $id);
}
