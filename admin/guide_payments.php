<?php
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/csrf.php';
require_once __DIR__ . '/../core/guide_payments.php';

require_admin();
if (!adena_can_record_guide_payment(current_user_role_key())) {
  http_response_code(403);
  exit('Akses Pembayaran Guide tidak tersedia.');
}
$today = (new DateTimeImmutable('today', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d');
$month = (string)($_GET['month'] ?? substr($today, 0, 7));
if (!preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $month)) $month = substr($today, 0, 7);
[$month, $start, $end] = adena_period_bounds($month);
$ready = adena_module_table_exists('expenses') && adena_module_table_exists('expense_categories');
$input = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : [];
$error = '';
if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
  csrf_check();
  try {
    adena_record_guide_payment($input, (int)current_user()['id']);
    $_SESSION['guide_payment_saved'] = true;
    redirect(base_url('admin/guide_payments.php?month=' . substr($input['expense_date'], 0, 7)));
  } catch (DomainException $exception) {
    $error = $exception->getMessage();
  } catch (Throwable $exception) {
    error_log('Guide payment: ' . get_class($exception));
    $error = 'Pembayaran belum dapat disimpan. Silakan coba lagi.';
  }
}
$saved = !empty($_SESSION['guide_payment_saved']);
unset($_SESSION['guide_payment_saved']);

$guides = $ready ? get_active_guides() : [];
$history = [];
if ($ready) {
  $query = db()->prepare("SELECT e.expense_date, e.vendor_name, e.payment_method, e.amount
    FROM expenses e JOIN expense_categories c ON c.id = e.category_id
    WHERE c.category_code = 'GUIDE_PAYMENT' AND e.status = 'paid' AND e.deleted_at IS NULL
      AND e.expense_date >= ? AND e.expense_date < ? ORDER BY e.expense_date DESC, e.id DESC");
  $query->execute([$start, $end]);
  $history = $query->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!doctype html>
<html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Pembayaran Guide</title>
<link rel="stylesheet" href="<?=e(asset_url('assets/app.css'))?>">
<style>
<?=setting('custom_css', '')?>
.guide-fields {display: grid; gap: 1rem; grid-template-columns: repeat(auto-fit, minmax(min(100%, 32ch), 1fr));}
.guide-picker {position: relative;}
.guide-picker input, .guide-picker select {box-sizing: border-box; font: inherit; inline-size: 32ch; max-inline-size: 100%;}
.guide-picker select {position: absolute; top: 100%; left: 0; z-index: 2;}
.guide-picker select:focus {outline-color: var(--primary);}
.guide-period {display: flex; align-items: end; flex-wrap: wrap; gap: .5rem;}
.guide-history {overflow-x: auto;}
</style></head><body>
<div class="container"><?php include __DIR__ . '/partials_sidebar.php'; ?>
<div class="main">
<div class="topbar"><button class="btn" data-toggle-sidebar type="button">Menu</button><strong>Keuangan</strong></div>
<div class="content">
<h1>Pembayaran Guide</h1>
<?php if (!$ready): ?>
<div class="alert danger">Tabel keuangan belum tersedia.</div>
<?php else: ?>
<?php if ($saved): ?><div class="alert success" role="status">Pembayaran guide tersimpan di Pengeluaran.</div><?php endif; ?>
<?php if ($error): ?><div class="alert danger" role="alert"><?=e($error)?></div><?php endif; ?>
<div class="card">
<h2>Catat Pembayaran</h2>
<form method="post">
<input type="hidden" name="_csrf" value="<?=e(csrf_token())?>">
<input type="hidden" name="payment_uuid" value="<?=e((string)($input['payment_uuid'] ?? adena_uuid_v4()))?>">
<div class="guide-fields">
<label>Tanggal pembayaran<input type="date" name="expense_date" value="<?=e((string)($input['expense_date'] ?? $today))?>" required></label>
<label>Nominal (Rp)<input type="number" name="amount" min="0.01" step="0.01" value="<?=e((string)($input['amount'] ?? ''))?>" required></label>
<div>
<label for="guide-name">Nama guide</label>
<div class="guide-picker">
<input id="guide-name" name="guide_name" autocomplete="off" maxlength="100" aria-controls="guide-options" aria-describedby="guide-note" value="<?=e((string)($input['guide_name'] ?? ''))?>" required>
<select id="guide-options" size="5" aria-label="Saran nama guide" hidden></select>
</div>
<small id="guide-note" hidden>Nama baru akan disimpan bersama pembayaran.</small>
</div>
<label>Metode pembayaran<select name="payment_method" required>
<option value="">Pilih metode</option>
<?php foreach (['Tunai', 'Transfer'] as $method): ?>
<option<?=($input['payment_method'] ?? '') === $method ? ' selected' : ''?>><?=e($method)?></option>
<?php endforeach; ?>
</select></label>
</div>
<label>Catatan (opsional)<textarea name="notes"><?=e((string)($input['notes'] ?? ''))?></textarea></label>
<button class="btn">Simpan Pembayaran</button>
</form>
</div>
<div class="card guide-history">
<h2>Riwayat Pembayaran</h2>
<form class="guide-period" method="get"><label>Periode<input type="month" name="month" value="<?=e($month)?>" required></label><button class="btn btn-light">Tampilkan</button></form>
<p><strong>Total periode Rp <?=number_format(array_sum(array_column($history, 'amount')), 2, ',', '.')?></strong></p>
<table class="table">
<thead><tr><th>Tanggal</th><th>Nama guide</th><th>Metode</th><th>Nominal</th><th>Status</th></tr></thead>
<tbody>
<?php foreach ($history as $row): ?>
<tr><td><?=e($row['expense_date'])?></td><td><?=e($row['vendor_name'])?></td><td><?=e($row['payment_method'])?></td><td>Rp <?=number_format((float)$row['amount'], 2, ',', '.')?></td><td>Dibayar</td></tr>
<?php endforeach; ?>
<?php if (!$history): ?><tr><td colspan="5">Belum ada pembayaran guide pada periode ini.</td></tr><?php endif; ?>
</tbody></table>
</div>
<script type="application/json" id="guide-names"><?=json_encode(array_column($guides, 'name'), JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE)?></script>
<script src="<?=e(asset_url('assets/guide_payments.js'))?>"></script>
<?php endif; ?>
</div></div></div>
<script src="<?=e(asset_url('assets/app.js'))?>"></script>
</body></html>
