<?php

require_once __DIR__ . '/../../core/backoffice_sales.php';

header('Cache-Control: no-store');
$connection = pairing_auth('readonly');
$now = adena_revenue_now();
$month = $_GET['month'] ?? $now->format('Y-m');
try {
  $period = adena_revenue_period('legacy_month', $month, null, $now);
} catch (InvalidArgumentException $e) {
  pairing_err($e->getMessage(), 422);
}
try {
  $branch = adena_bo_sales_branch($connection);
  $end = min($period['end'], $now->setTime(0, 0)->modify('+1 day'));
  $rows = [];
  for ($date = $period['start']; $date < $end; $date = $date->modify('+1 day')) {
    $day = $date->format('Y-m-d');
    $rows[$day] = ['date'=>$day,'net_sales'=>0.0,'transactions'=>0];
  }
  $products = [];
  $db = db();
  adena_bo_report_snapshot($db);
  $version = adena_bo_report_version($db, 'sales');
  if ($rows) {
    [$where, $params] = adena_bo_sales_query(array_replace($period, ['end'=>$end]), $branch);
    // Both aggregates belong to one consistent read of the sales ledger.

    $key = adena_bo_sales_transaction_key();
    $stmt = $db->prepare("SELECT DATE(sold_at) day, SUM(total) omzet,
      COUNT(DISTINCT branch_id IS NULL, COALESCE(branch_id,0), $key) transactions
      FROM sales WHERE $where GROUP BY DATE(sold_at)");
    $stmt->execute($params);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
      $rows[$row['day']]['net_sales'] = (float)$row['omzet'];
      $rows[$row['day']]['transactions'] = (int)$row['transactions'];
    }
    $stmt = $db->prepare("SELECT product_id,SUM(qty) qty,SUM(total) omzet
      FROM sales WHERE $where GROUP BY product_id ORDER BY product_id");
    $stmt->execute($params);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
      $products[] = ['product_id'=>(int)$row['product_id'],'qty'=>(float)$row['qty'],'omzet'=>(float)$row['omzet']];
    }
  }
  $db->commit();
  pairing_ok(['data'=>[
    'month'=>$month, 'rows'=>array_values($rows), 'products'=>$products,
    'net_sales'=>array_sum(array_column($rows,'net_sales')),
    'status'=>$now >= $period['end'] ? 'ok' : ($rows ? 'partial' : 'missing'),
    'scope'=>adena_bo_sales_scope($branch), 'timezone'=>ADENA_REVENUE_TIMEZONE,
    'as_of'=>$now->format(DATE_ATOM), 'formula_version'=>'main_total_v1',
  ] + $version]);
} catch (Throwable $e) {
  if (isset($db) && $db->inTransaction()) $db->rollBack();
  error_log('Payroll daily: '.$e->getMessage());
  pairing_err('Omset harian gagal dibaca.', 500);
}
