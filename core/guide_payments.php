<?php
require_once __DIR__ . '/store_kpi_finance.php';

function adena_can_record_guide_payment(string $role): bool {
  $host = strtolower((string)parse_url(base_url(''), PHP_URL_HOST));
  return in_array($host, ['adena.co.id', 'www.adena.co.id'], true)
    && in_array($role, ['manager_cabang', 'admin', 'owner'], true);
}

function adena_record_guide_payment(array $input, int $userId): void {
  $uuid = (string)($input['payment_uuid'] ?? '');
  $date = (string)($input['expense_date'] ?? '');
  $name = trim(preg_replace('/\s+/u', ' ', (string)($input['guide_name'] ?? '')) ?? '');
  $amount = (string)($input['amount'] ?? '');
  $method = (string)($input['payment_method'] ?? '');
  $notes = trim((string)($input['notes'] ?? ''));
  if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $uuid)) {
    throw new DomainException('Muat ulang formulir pembayaran.');
  }
  if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
      || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]) || (int)$parts[1] < 1000) {
    throw new DomainException('Tanggal pembayaran tidak valid.');
  }
  if ($name === '' || !preg_match('/^.{1,100}$/usD', $name)) {
    throw new DomainException('Nama guide wajib diisi, maksimal 100 karakter.');
  }
  if (!preg_match('/^\d{1,16}(?:\.\d{1,2})?$/D', $amount) || (float)$amount <= 0) {
    throw new DomainException('Nominal harus lebih dari nol, dengan maksimal dua angka desimal.');
  }
  if (!in_array($method, ['Tunai', 'Transfer'], true)) {
    throw new DomainException('Pilih metode pembayaran.');
  }

  ensure_guides_table();
  $db = db();
  $db->beginTransaction();
  try {
    // Lock the category row to serialize guide registrations and form retries.
    $db->prepare("INSERT INTO expense_categories (record_uuid, category_code, category_name, created_by)
      VALUES (?, 'GUIDE_PAYMENT', 'Pembayaran Guide', ?) ON DUPLICATE KEY UPDATE id = id")
      ->execute([adena_uuid_v4(), $userId]);
    $category = $db->query("SELECT id FROM expense_categories WHERE category_code = 'GUIDE_PAYMENT'")->fetchColumn();
    $existing = $db->prepare('SELECT id FROM expenses WHERE record_uuid = ?');
    $existing->execute([$uuid]);
    if (!$existing->fetchColumn()) {
      $normalized = static fn(string $value): string => trim(preg_replace('/\s+/u', ' ', $value) ?? '');
      $guides = $db->query('SELECT name FROM guides ORDER BY is_active DESC, id');
      $matched = false;
      foreach ($guides as $guide) {
        $savedName = $normalized($guide['name']);
        $sameName = function_exists('mb_strtolower')
          ? mb_strtolower($savedName, 'UTF-8') === mb_strtolower($name, 'UTF-8')
          : preg_match('/^' . preg_quote($name, '/') . '$/iuD', $savedName) === 1;
        if ($sameName) {
          $name = $guide['name'];
          $matched = true;
          break;
        }
      }
      $guides->closeCursor();
      if (!$matched) {
        $db->prepare('INSERT INTO guides (name, is_active) VALUES (?, 1) ON DUPLICATE KEY UPDATE id = id')
          ->execute([$name]);
        $guide = $db->prepare('SELECT name FROM guides WHERE name = ?');
        $guide->execute([$name]);
        $name = (string)$guide->fetchColumn();
      }

      $number = 'EXP-GUIDE-' . $uuid;
      $now = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');
      $db->prepare("INSERT INTO expenses (record_uuid, expense_no, expense_date, category_id,
        category_name_snapshot, title, description, amount, vendor_name, payment_method, status,
        approved_by, approved_at, paid_by, paid_at, created_by)
        VALUES (?, ?, ?, ?, 'Pembayaran Guide', 'Pembayaran Guide', ?, ?, ?, ?, 'paid', ?, ?, ?, ?, ?)")
        ->execute([$uuid, $number, $date, $category, $notes, $amount, $name, $method, $userId, $now, $userId, $now, $userId]);
      $id = (int)$db->lastInsertId();
      adena_finance_audit('expense', $id, 'created', ['status'=>'paid', 'amount'=>$amount], $userId);
      adena_finance_outbox('expense', (string)$id, 'created', ['expense_no'=>$number, 'status'=>'paid', 'amount'=>$amount]);
    }
    $db->commit();
  } catch (Throwable $error) {
    if ($db->inTransaction()) {
      $db->rollBack();
    }
    throw $error;
  }
}
