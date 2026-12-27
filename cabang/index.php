<?php
require_once __DIR__ . '/_boot.php';
require_once __DIR__ . '/../core/revenue_periods.php';
require_once __DIR__ . '/../core/revenue_report_scope.php';

$periodOptions = [
  'today'=>'Hari Ini', 'yesterday'=>'Kemarin', 'two_days_ago'=>'Dua Hari Lalu',
  'current_month'=>'Bulan Ini', 'previous_month'=>'Bulan Lalu', 'custom'=>'Custom',
];
$periodKey = $_GET['period'] ?? 'today';
if (!is_string($periodKey) || !isset($periodOptions[$periodKey])) $periodKey = 'today';
try {
  $requested = $_GET['unit_id'] ?? $_GET['branch_id'] ?? null;
  $scope = adena_revenue_report_scope($u, $requested);
  $units = array_values(array_filter($units, static fn($branch) => isset($scope['branches'][(int)$branch['id']])));
  $unitIds = array_map('intval', array_column($units, 'id'));
  $unitId = $scope['selected'] ?? ($unitIds[0] ?? 0);
  if (!in_array($unitId, $unitIds, true)) throw new DomainException('Cabang di luar cakupan akses.');
  $unit = selected_unit_row($unitId);
  $period = adena_revenue_period($periodKey, $_GET['from'] ?? null, $_GET['to'] ?? null);
} catch (DomainException $e) {
  http_response_code(403);
  exit(e($e->getMessage()));
} catch (InvalidArgumentException $e) {
  http_response_code(422);
  exit(e($e->getMessage()));
}
$m = unit_dashboard_metrics($unitId, 'branch', $period);
?>
<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Dashboard Cabang</title><link rel="icon" href="<?php echo e(favicon_url()); ?>"><link rel="stylesheet" href="<?php echo e(asset_url('assets/app.css')); ?>"><style><?php echo $customCss; ?></style></head><body><div class="container"><?php include __DIR__ . '/_sidebar.php'; ?><div class="main"><div class="topbar"><button class="btn" data-toggle-sidebar type="button">Menu</button><strong><?php echo e($unit['branch_name'] ?? 'Cabang'); ?></strong></div><div class="content">
<div class="card"><h2>Dashboard Cabang</h2><p>Rekapitulasi perkembangan operasional cabang. Semua transaksi baru diarahkan ke alur cabang ini; data lama tetap bisa dilihat di menu Data Lama.</p></div>
<form class="card" method="get">
  <input type="hidden" name="unit_id" value="<?=e((string)$unitId)?>">
  <label for="unit-revenue-period">Periode Omset</label>
  <select name="period" id="unit-revenue-period">
    <?php foreach ($periodOptions as $key=>$label): ?>
      <option value="<?=e($key)?>" <?=$periodKey === $key ? 'selected' : ''?>><?=e($label)?></option>
    <?php endforeach; ?>
  </select>
  <label>Dari <input name="from" type="date" value="<?=e($period['start']->format('Y-m-d'))?>"></label>
  <label>Sampai <input name="to" type="date" value="<?=e($period['end']->modify('-1 day')->format('Y-m-d'))?>"></label>
  <button type="submit" class="btn">Tampilkan</button>
</form>
<?php if ($m['period_sales']['status'] === 'error' || $m['month_status'] === 'error'): ?>
  <div class="card" role="alert">Sebagian data omset cabang tidak tersedia.</div>
<?php endif; ?>
<div class="grid cols-4"><div class="card"><small>Omset <?=e($period['label'])?></small><h3><?=e('Rp'.format_money($m['period_sales']['total'], ['decimals'=>2]))?></h3></div><div class="card"><small>Transaksi <?=e($period['label'])?></small><h3><?=e((string)$m['period_sales']['tx'])?></h3></div><div class="card"><small>Omset Bulan Ini</small><h3><?php echo e('Rp'.format_money($m['month_sales'], ['decimals'=>2])); ?></h3></div><div class="card"><small>Shift Aktif</small><h3><?php echo $m['open_shift'] ? e($m['open_shift']['shift_code']) : 'Tidak ada'; ?></h3></div></div>
<div class="grid cols-3"><div class="card"><h3>Breakdown Pembayaran <?=e($period['label'])?></h3><table class="table"><thead><tr><th>Metode</th><th>Bank/Channel</th><th>Total</th></tr></thead><tbody><?php foreach($m['payment'] as $p): ?><tr><td><?php echo e($p['payment_method']); ?></td><td><?php echo e($p['bank']); ?></td><td><?php echo e('Rp'.format_money($p['total'], ['decimals'=>2])); ?></td></tr><?php endforeach; if(empty($m['payment'])): ?><tr><td colspan="3"><?=$m['payment_status'] === 'error' ? 'Data pembayaran tidak tersedia.' : 'Belum ada transaksi.'?></td></tr><?php endif; ?></tbody></table></div><div class="card"><h3>Kontrol Stok</h3><p>Stok rendah: <strong><?php echo e((string)$m['stock_low']); ?></strong></p><p>Transfer pending masuk: <strong><?php echo e((string)$m['transfer_pending']); ?></strong></p></div><div class="card"><h3>Dead Stock / Kurang Laris</h3><table class="table"><tbody><?php foreach($m['dead_stock'] as $d): ?><tr><td><?php echo e($d['name']); ?></td><td><?php echo e((string)$d['qty']); ?></td></tr><?php endforeach; if(empty($m['dead_stock'])): ?><tr><td>Aman atau data belum cukup.</td></tr><?php endif; ?></tbody></table></div></div>
</div></div></div><script src="<?php echo e(asset_url('assets/app.js')); ?>"></script></body></html>
