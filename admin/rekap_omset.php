<?php
require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/functions.php';
require_once __DIR__ . '/../core/security.php';
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/rbac.php';

require_once __DIR__ . '/../core/revenue_periods.php';
require_once __DIR__ . '/../core/revenue_report_scope.php';

date_default_timezone_set(ADENA_REVENUE_TIMEZONE);
start_secure_session();
require_admin();
ensure_rbac_schema();
$me = require_menu_access('rekap_omset', 'view');
adena_require_schema(db(), '02b_00_report_schema');

$periodOptions = [
  'today'=>'Hari Ini', 'yesterday'=>'Kemarin', 'two_days_ago'=>'Dua Hari Lalu',
  '7days'=>'7 Hari', 'month'=>'Bulan Ini', 'last_month'=>'Bulan Lalu', 'custom'=>'Custom',
];
$period = $_GET['period'] ?? 'today';
if (!is_string($period) || !isset($periodOptions[$period])) $period = 'today';
try {
  $resolved = adena_revenue_period($period, $_GET['from'] ?? null, $_GET['to'] ?? null);
  $branchScope = adena_revenue_report_scope($me, $_GET['branch_id'] ?? null);
} catch (InvalidArgumentException $e) {
  http_response_code(422);
  exit(e($e->getMessage()));
} catch (DomainException $e) {
  http_response_code(403);
  exit(e($e->getMessage()));
}
adena_revenue_wib_session(db());
[$tsFrom, $tsTill] = adena_revenue_sql_bounds($resolved, new DateTimeZone('+07:00'));
$dateFrom = $resolved['start']->format('Y-m-d');
$dateTo = $resolved['end']->modify('-1 day')->format('Y-m-d');
$branchSql = adena_revenue_branch_sql($branchScope, 's.branch_id', max(1, (int)setting('active_branch_id', '1')));

// --- Export CSV ---
$exportCsv = isset($_GET['export']) && $_GET['export'] === 'csv' && has_menu_access($me, 'rekap_omset', 'export');

// --- Query ringkasan per metode pembayaran ---
$summaryStmt = db()->prepare("
  SELECT
    s.payment_method,
    COALESCE(pm.name, s.payment_method) AS payment_method_name,
    COUNT(DISTINCT s.transaction_code) AS total_transaksi,
    COALESCE(SUM(s.total),0) AS total_omset
  FROM sales s
  LEFT JOIN payment_methods pm ON pm.code = s.payment_method
  WHERE s.is_active_revision = 1
    AND s.sold_at >= ? AND s.sold_at < ? $branchSql
  GROUP BY s.payment_method, pm.name
  ORDER BY total_omset DESC
");
$summaryStmt->execute([$tsFrom, $tsTill]);
$summaryRows = $summaryStmt->fetchAll(PDO::FETCH_ASSOC);

$grandTotal = 0;
foreach ($summaryRows as $r) {
  $grandTotal += (float)$r['total_omset'];
}

// --- Query detail transaksi ---
$detailStmt = db()->prepare("
  SELECT
    s.transaction_code,
    MIN(s.sold_at) AS sold_at,
    s.payment_method,
    COALESCE(pm.name, s.payment_method) AS payment_method_name,
    s.payment_bank,
    COALESCE(SUM(s.total),0) AS total,
    u.name AS cashier
  FROM sales s
  LEFT JOIN payment_methods pm ON pm.code = s.payment_method
  LEFT JOIN users u ON u.id = s.created_by
  WHERE s.is_active_revision = 1
    AND s.sold_at >= ? AND s.sold_at < ? $branchSql
  GROUP BY s.transaction_code, s.payment_method, pm.name, s.payment_bank, s.created_by, u.name
  ORDER BY sold_at ASC
");
$detailStmt->execute([$tsFrom, $tsTill]);
$detailRows = $detailStmt->fetchAll(PDO::FETCH_ASSOC);
$grandTx = count(array_unique(array_filter(array_column($detailRows, 'transaction_code'), static fn($code) => $code !== null)));

// --- Export CSV ---
if ($exportCsv) {
  $label = match ($period) {
    'yesterday' => 'kemarin',
    'two_days_ago' => 'dua_hari_lalu',
    'last_month' => 'bulan_lalu',
    '7days'     => '7hari',
    'month'     => 'bulanini',
    'custom'    => $dateFrom . '_sd_' . $dateTo,
    default     => 'hari_ini',
  };
  $filename = 'rekap_omset_' . $label . '.csv';
  header('Content-Type: text/csv; charset=UTF-8');
  header('Content-Disposition: attachment; filename="' . $filename . '"');
  echo "\xEF\xBB\xBF"; // BOM for Excel UTF-8
  $out = fopen('php://output', 'w');

  fputcsv($out, ['REKAP OMSET'], ';');
  fputcsv($out, ['Periode', $dateFrom . ' s/d ' . $dateTo], ';');
  fputcsv($out, [], ';');

  // Ringkasan
  fputcsv($out, ['Ringkasan per Metode Pembayaran'], ';');
  fputcsv($out, ['Metode Pembayaran', 'Jumlah Transaksi', 'Total Omset'], ';');
  foreach ($summaryRows as $r) {
    fputcsv($out, [
      $r['payment_method_name'],
      (int)$r['total_transaksi'],
      number_format((float)$r['total_omset'], 2, ',', '.'),
    ], ';');
  }
  fputcsv($out, ['TOTAL', $grandTx, number_format($grandTotal, 2, ',', '.')], ';');
  fputcsv($out, [], ';');

  // Detail
  fputcsv($out, ['Detail Transaksi'], ';');
  fputcsv($out, ['Waktu', 'Kode Transaksi', 'Metode Pembayaran', 'Bank/Akun', 'Kasir', 'Total'], ';');
  foreach ($detailRows as $r) {
    fputcsv($out, [
      $r['sold_at'],
      $r['transaction_code'],
      $r['payment_method_name'],
      $r['payment_bank'] ?? '-',
      $r['cashier'] ?? '-',
      number_format((float)$r['total'], 2, ',', '.'),
    ], ';');
  }
  fclose($out);
  exit;
}

// --- Label periode ---
$periodLabel = $resolved['label'] . ' (' . $dateFrom . ($dateTo === $dateFrom ? '' : ' – ' . $dateTo) . ')';

$canExport = has_menu_access($me, 'rekap_omset', 'export');
$customCss = setting('custom_css', '');

// URL helper untuk filter
function rekapMoney(float $amount): string {
  return 'Rp' . format_number_id($amount, floor($amount) === $amount ? 0 : 2);
}

function rekapUrl(array $params): string {
  global $branchScope;
  $base = ['period'=>'today', 'branch_id'=>$branchScope['selected']];
  $merged = array_merge($base, $params);
  return 'rekap_omset.php?' . http_build_query($merged);
}
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Rekap Omset</title>
  <link rel="icon" href="<?php echo e(favicon_url()); ?>">
  <link rel="stylesheet" href="<?php echo e(asset_url('assets/app.css')); ?>">
  <style>
    <?php echo $customCss; ?>
    @media print { .no-print { display: none !important; } }
    .period-tabs { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 12px; }
    .period-tabs a { padding: 6px 14px; border-radius: 6px; border: 1px solid var(--border, #ccc); text-decoration: none; font-size: .875rem; color: inherit; }
    .period-tabs a.active { background: var(--primary, #0d6efd); color: #fff; border-color: var(--primary, #0d6efd); }
    .summary-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 10px; margin-bottom: 16px; }
    .summary-card { background: var(--card-bg, #fff); border: 1px solid var(--border, #dee2e6); border-radius: 8px; padding: 12px 16px; }
    .summary-card .label { font-size: .75rem; color: var(--muted, #6c757d); margin-bottom: 4px; }
    .summary-card .value { font-size: 1.1rem; font-weight: 600; }
    .summary-card .sub { font-size: .75rem; color: var(--muted, #6c757d); margin-top: 2px; }
    .total-card { border-color: var(--primary, #0d6efd); background: var(--primary-bg, #e7f1ff); }
    tfoot td { font-weight: 600; }
  </style>
</head>
<body>
<div class="container">
  <?php include __DIR__ . '/partials_sidebar.php'; ?>
  <div class="main">
    <div class="topbar no-print"><button class="btn" data-toggle-sidebar type="button">Menu</button></div>
    <div class="content">

      <div class="card no-print" style="margin-bottom:12px">
        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px">
          <h3 style="margin:0">Rekap Omset</h3>
          <div style="display:flex;gap:6px;flex-wrap:wrap">
            <?php if ($canExport): ?>
            <a class="btn" href="rekap_omset.php?<?php echo e(http_build_query(array_merge($_GET, ['export' => 'csv']))); ?>">Export CSV</a>
            <?php endif; ?>
            <button class="btn" type="button" onclick="window.print()">Print / PDF</button>
          </div>
        </div>
      </div>

      <div class="card no-print" style="margin-bottom:12px">
        <form method="get">
          <input type="hidden" name="period" value="<?=e($period)?>">
          <?php if ($period === 'custom'): ?>
            <input type="hidden" name="from" value="<?=e($dateFrom)?>">
            <input type="hidden" name="to" value="<?=e($dateTo)?>">
          <?php endif; ?>
          <label for="rekap-branch">Cabang</label>
          <select id="rekap-branch" name="branch_id">
            <option value="">Semua cabang yang dapat diakses</option>
            <?php foreach ($branchScope['branches'] as $id => $name): ?>
              <option value="<?=e((string)$id)?>" <?=$id === $branchScope['selected'] ? 'selected' : ''?>><?=e($name)?></option>
            <?php endforeach; ?>
          </select>
          <button class="btn" type="submit">Terapkan</button>
        </form>
        <div class="period-tabs">
          <?php foreach ($periodOptions as $key => $label): ?>
            <?php $link = ['period'=>$key] + ($key === 'custom' ? ['from'=>$dateFrom, 'to'=>$dateTo] : []); ?>
            <a href="<?=e(rekapUrl($link))?>" class="<?=$period === $key ? 'active' : ''?>"><?=e($label)?></a>
          <?php endforeach; ?>
        </div>

        <?php if ($period === 'custom'): ?>
        <form method="get" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
          <input type="hidden" name="period" value="custom">
          <input type="hidden" name="branch_id" value="<?=e((string)$branchScope['selected'])?>">
          <label style="font-size:.875rem">Dari: <input type="date" name="from" value="<?php echo e($dateFrom); ?>" style="padding:4px 8px;border-radius:4px;border:1px solid var(--border,#ccc)"></label>
          <label style="font-size:.875rem">S/d: <input type="date" name="to" value="<?php echo e($dateTo); ?>" style="padding:4px 8px;border-radius:4px;border:1px solid var(--border,#ccc)"></label>
          <button class="btn" type="submit">Tampilkan</button>
        </form>
        <?php endif; ?>
      </div>

      <!-- Print header -->
      <div style="display:none" class="print-only">
        <h2 style="margin:0 0 4px"><?php echo e(setting('store_name', 'Rekap Omset')); ?></h2>
        <p style="margin:0 0 12px;color:#666">Rekap Omset &mdash; <?php echo e($periodLabel); ?></p>
      </div>
      <style>@media screen{.print-only{display:none!important}}@media print{.print-only{display:block!important}}</style>

      <div class="card" style="margin-bottom:12px">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;flex-wrap:wrap;gap:4px">
          <h4 style="margin:0">Ringkasan &mdash; <?php echo e($periodLabel); ?></h4>
        </div>

        <div class="summary-grid">
          <?php foreach ($summaryRows as $r): ?>
          <div class="summary-card">
            <div class="label"><?php echo e($r['payment_method_name']); ?></div>
            <div class="value"><?php echo e(rekapMoney((float)$r['total_omset'])); ?></div>
            <div class="sub"><?php echo (int)$r['total_transaksi']; ?> transaksi</div>
          </div>
          <?php endforeach; ?>
          <?php if (empty($summaryRows)): ?>
          <div class="summary-card"><div class="label">Tidak ada data</div></div>
          <?php endif; ?>
        </div>

        <div class="summary-card total-card" style="margin-top:4px">
          <div class="label">Total Omset</div>
          <div class="value"><?php echo e(rekapMoney($grandTotal)); ?></div>
          <div class="sub"><?php echo $grandTx; ?> transaksi</div>
        </div>
      </div>

      <div class="card">
        <h4 style="margin-top:0;margin-bottom:10px">Detail Transaksi</h4>
        <div style="overflow-x:auto">
          <table>
            <thead>
              <tr>
                <th>Waktu</th>
                <th>Kode Transaksi</th>
                <th>Metode Pembayaran</th>
                <th>Bank / Akun</th>
                <th>Kasir</th>
                <th style="text-align:right">Total</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($detailRows)): ?>
              <tr><td colspan="6" style="text-align:center;color:var(--muted,#6c757d);padding:24px">Tidak ada transaksi pada periode ini.</td></tr>
              <?php else: foreach ($detailRows as $r): ?>
              <tr>
                <td><?php echo e(date('d/m/Y H:i', strtotime($r['sold_at']))); ?></td>
                <td><?php echo e($r['transaction_code']); ?></td>
                <td><?php echo e($r['payment_method_name']); ?></td>
                <td><?php echo e($r['payment_bank'] ?? '-'); ?></td>
                <td><?php echo e($r['cashier'] ?? '-'); ?></td>
                <td style="text-align:right"><?php echo e(rekapMoney((float)$r['total'])); ?></td>
              </tr>
              <?php endforeach; endif; ?>
            </tbody>
            <?php if (!empty($detailRows)): ?>
            <tfoot>
              <tr>
                <td colspan="5">Total (<?php echo $grandTx; ?> transaksi)</td>
                <td style="text-align:right"><?php echo e(rekapMoney($grandTotal)); ?></td>
              </tr>
            </tfoot>
            <?php endif; ?>
          </table>
        </div>
      </div>

    </div>
  </div>
</div>
<script defer src="<?php echo e(asset_url('assets/app.js')); ?>"></script>
</body>
</html>
