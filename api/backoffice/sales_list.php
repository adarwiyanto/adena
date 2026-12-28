<?php

require_once __DIR__ . '/../../core/backoffice_sales.php';

header('Cache-Control: no-store');
$connection = pairing_auth('readonly');
$now = adena_revenue_now();
try {
  $period = adena_revenue_period('custom', $_GET['start_date'] ?? $now->format('Y-m-01'),
    $_GET['end_date'] ?? $now->format('Y-m-d'), $now);
} catch (InvalidArgumentException $e) {
  pairing_err($e->getMessage(), 422);
}
$limit = filter_var($_GET['limit'] ?? 100, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>200]]);
$offset = filter_var($_GET['offset'] ?? 0, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0,'max_range'=>2147483647]]);
if ($limit === false || $offset === false) pairing_err('Pagination tidak valid.', 422);

try {
  $branch = adena_bo_sales_branch($connection);
  [$where, $params] = adena_bo_sales_query($period, $branch);
  $key = adena_bo_sales_transaction_key();
  $db = db();
  adena_bo_report_snapshot($db);
  $version = adena_bo_report_version($db, 'sales');
  if (isset($_GET['data_version']) && ($version['data_version'] === null || $_GET['data_version'] !== $version['data_version'])) {
    $db->rollBack();
    pairing_err('Data penjualan berubah. Mulai ulang pagination.', 409);
  }
  $stmt = $db->prepare("SELECT COUNT(DISTINCT branch_id IS NULL, COALESCE(branch_id,0), $key) transactions,
    COALESCE(SUM(total),0) net_sales FROM sales WHERE $where");
  $stmt->execute($params);
  $summary = $stmt->fetch(PDO::FETCH_ASSOC);
  $stmt = $db->prepare("SELECT branch_id, $key tx_key, MIN(id) first_id, MIN(sold_at) occurred_at,
    SUM(total) total, SUM(COALESCE(qty*price_each,0)) gross
    FROM sales WHERE $where GROUP BY branch_id, tx_key
    ORDER BY occurred_at DESC, first_id DESC LIMIT $limit OFFSET $offset");
  $stmt->execute($params);
  $page = $stmt->fetchAll(PDO::FETCH_ASSOC);
  $rows = [];
  if ($page) {
    $marks = implode(',', array_fill(0, count($page), '?'));
    $first = $db->prepare("SELECT id,transaction_code,payment_method FROM sales WHERE id IN ($marks)");
    $first->execute(array_column($page,'first_id'));
    $headers = $first->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    $conditions = [];
    $lineParams = $params;
    foreach ($page as $tx) {
      $conditions[] = "(branch_id <=> ? AND $key = ?)";
      $lineParams[] = $tx['branch_id'];
      $lineParams[] = $tx['tx_key'];
    }
    $match = implode(' OR ', $conditions);
    $stmt = $db->prepare("SELECT id,branch_id,$key tx_key,product_id,qty,price_each,total
      FROM sales WHERE $where AND ($match) ORDER BY id");
    $stmt->execute($lineParams);
    $items = [];
    while ($line = $stmt->fetch(PDO::FETCH_ASSOC)) {
      $items[$line['branch_id'] ?? 'store'][$line['tx_key']][] = [
        'product_id'=>(int)$line['product_id'], 'qty'=>(float)$line['qty'],
        'price'=>(float)$line['price_each'], 'net'=>(float)$line['total'],
      ];
    }
    foreach ($page as $tx) {
      $head = $headers[$tx['first_id']];
      $rows[] = [
        'transaction_id'=>($tx['branch_id'] ?? 'store').':'.$tx['tx_key'],
        'transaction_no'=>$head['transaction_code'] ?: $tx['tx_key'],
        'date'=>$tx['occurred_at'], 'occurred_at'=>$tx['occurred_at'],
        'payment_method'=>$head['payment_method'], 'gross'=>(float)$tx['gross'],
        'discount'=>round((float)$tx['gross'] - (float)$tx['total'], 2),
        'total'=>(float)$tx['total'], 'status'=>'active',
        'items'=>$items[$tx['branch_id'] ?? 'store'][$tx['tx_key']] ?? [],
      ];
    }
  }
  $db->commit();
  $total = (int)$summary['transactions'];
  pairing_ok(['data'=>[
    'start_date'=>$period['start']->format('Y-m-d'),
    'end_date'=>$period['end']->modify('-1 day')->format('Y-m-d'),
    'scope'=>adena_bo_sales_scope($branch), 'timezone'=>ADENA_REVENUE_TIMEZONE,
    'as_of'=>$now->format(DATE_ATOM), 'formula_version'=>'main_total_v1', 'status'=>'ok',
    'summary'=>['transactions'=>$total, 'net_sales'=>(float)$summary['net_sales']],
    'rows'=>$rows, 'pagination'=>['offset'=>$offset,'limit'=>$limit,'total'=>$total,
      'has_more'=>$offset + count($rows) < $total],
  ] + $version]);
} catch (Throwable $e) {
  if (isset($db) && $db->inTransaction()) $db->rollBack();
  error_log('Sales list: '.$e->getMessage());
  pairing_err('Daftar penjualan gagal dibaca.', 500);
}
