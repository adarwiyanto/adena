<?php
require_once __DIR__ . '/../../core/api_pairing.php';
require_once __DIR__ . '/../../core/store_kpi_finance.php';

pairing_auth('financial.read');
$datePattern = '/^\d{4}-\d{2}-\d{2}$/D';
$start = (string)($_GET['start_date'] ?? '');
$end = (string)($_GET['end_date'] ?? '');
$validDate = static function (string $date) use ($datePattern): bool {
  if (!preg_match($datePattern, $date)) return false;
  [$year, $month, $day] = array_map('intval', explode('-', $date));
  return $year >= 1000 && checkdate($month, $day, $year);
};
if (!$validDate($start) || !$validDate($end) || $start > $end) {
  pairing_err('Periode pengeluaran tidak valid.', 400);
}

try {
  $stmt = db()->prepare("SELECT e.expense_no AS transaction_no, e.expense_date AS date,
      CASE WHEN c.category_code = 'GUIDE_PAYMENT' THEN 'guide' ELSE 'expense' END AS type,
      e.category_name_snapshot AS category, e.vendor_name AS recipient, e.amount, e.status,
      e.payment_method, e.reference_no, e.title AS description, e.description AS notes
    FROM expenses e LEFT JOIN expense_categories c ON c.id = e.category_id
    WHERE e.expense_date >= ? AND e.expense_date <= ? AND e.deleted_at IS NULL
    ORDER BY e.expense_date DESC, e.id DESC");
  $stmt->execute([$start, $end]);
  pairing_ok(['data' => ['system' => adena_store_identity(), 'rows' => $stmt->fetchAll(PDO::FETCH_ASSOC)]]);
} catch (Throwable $error) {
  pairing_err('Gagal membaca pengeluaran toko.', 500);
}
