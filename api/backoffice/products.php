<?php
require_once __DIR__ . '/../../core/api_pairing.php';
require_once __DIR__ . '/../../core/backoffice_versions.php';
require_once __DIR__ . '/../../core/revenue_periods.php';
header('Cache-Control: no-store');
pairing_auth('products.read');
$paged = isset($_GET['paged']);
$after = filter_var($_GET['after_id'] ?? 0, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
$max = filter_var($_GET['max_id'] ?? 0, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
$limit = filter_var($_GET['limit'] ?? 500, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>500]]);
if ($paged && ($after === false || $max === false || $limit === false)) pairing_err('Pagination tidak valid.', 422);
$asOf = adena_revenue_now()->format(DATE_ATOM);
$db = db();
try {
  adena_bo_report_snapshot($db);
  $version = adena_bo_report_version($db, 'products');
  $available = $db->query('SHOW COLUMNS FROM products')->fetchAll(PDO::FETCH_COLUMN);
  $fields = ['id','name','category','price'];
  foreach (['sku','barcode','image_path','updated_at','is_active'] as $field) {
    $fields[] = in_array($field, $available, true) ? $field : "NULL AS $field";
  }
  $columns = implode(',', $fields);
  $pagination = [];
  if ($paged) {
    if (isset($_GET['data_version']) && ($version['data_version'] === null || $_GET['data_version'] !== $version['data_version'])) {
      $db->rollBack();
      pairing_err('Katalog berubah. Mulai ulang pagination.', 409);
    }
    if (!isset($_GET['max_id'])) $max = (int)$db->query('SELECT COALESCE(MAX(id),0) FROM products')->fetchColumn();
    $total = (int)$db->query("SELECT COUNT(*) FROM products WHERE id<=$max")->fetchColumn();
    $probe = $limit + 1;
    $rows = $db->query("SELECT $columns FROM products WHERE id>$after AND id<=$max
      ORDER BY id LIMIT $probe")->fetchAll(PDO::FETCH_ASSOC);
    $more = count($rows) > $limit;
    if ($more) array_pop($rows);
    $pagination = ['pagination'=>['total'=>$total,'max_id'=>$max,
      'next_after_id'=>$rows ? (int)$rows[array_key_last($rows)]['id'] : $after,'has_more'=>$more]];
  } else {
    $rows = $db->query("SELECT $columns FROM products ORDER BY id DESC LIMIT 1000")->fetchAll(PDO::FETCH_ASSOC);
  }
  $db->commit();
  pairing_ok(['data'=>$rows,'count'=>count($rows),'status'=>'ok','as_of'=>$asOf] + $pagination + $version);
} catch (Throwable $e) {
  if ($db->inTransaction()) $db->rollBack();
  error_log('Backoffice products: '.$e->getMessage());
  pairing_err('Katalog produk gagal dibaca.', 500);
}
