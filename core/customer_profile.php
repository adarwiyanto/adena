<?php
require_once __DIR__ . '/auth_helpers.php';
require_once __DIR__ . '/email.php';

function validate_customer_identity(string $name, string $username, int $customerId = 0): void {
  if ($name === '' || mb_strlen($name) > 160) {
    throw new InvalidArgumentException('Nama wajib diisi, maksimal 160 karakter.');
  }
  if (strlen($username) > 60 || !is_valid_username_format($username)) {
    throw new InvalidArgumentException('Username maksimal 60 karakter dan hanya boleh berisi huruf, angka, titik, garis bawah, atau strip.');
  }
  if (username_exists_anywhere($username, 'customer', $customerId)) {
    throw new InvalidArgumentException('Username sudah digunakan.');
  }
}

function customer_email_exists(string $email, int $customerId = 0): bool {
  $stmt = db()->prepare('SELECT 1 FROM customers WHERE email=? AND id<>? LIMIT 1');
  $stmt->execute([$email, $customerId]);
  return (bool)$stmt->fetchColumn();
}

function validate_customer_phone(string $phone, int $customerId = 0): void {
  if (!preg_match('/^[0-9+][0-9\s-]{6,20}$/D', $phone)) {
    throw new InvalidArgumentException('Nomor telepon tidak valid.');
  }
  $digits = preg_replace('/\D/', '', $phone);
  $alternative = str_starts_with($digits, '0') ? '62' . substr($digits, 1) : $digits;
  if (str_starts_with($digits, '62')) $alternative = '0' . substr($digits, 2);
  $stmt = db()->prepare("SELECT 1 FROM customers WHERE REPLACE(REPLACE(REPLACE(phone,' ',''),'-',''),'+','') IN (?,?) AND id<>? LIMIT 1");
  $stmt->execute([$digits, $alternative, $customerId]);
  if ($stmt->fetchColumn()) {
    throw new InvalidArgumentException('Nomor telepon sudah terdaftar.');
  }
}

function send_customer_email_code(string $purpose, string $email, array $data): void {
  $rateId = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
  $emailRateId = strtolower($email);
  if (!rate_limit_check('customer_email_ip', $rateId, 5) ||
      !rate_limit_check('customer_email_address', $emailRateId, 5)) {
    throw new InvalidArgumentException('Terlalu banyak permintaan kode. Coba lagi nanti.');
  }
  rate_limit_record('customer_email_ip', $rateId);
  rate_limit_record('customer_email_address', $emailRateId);
  $code = (string)random_int(100000, 999999);
  if (!send_email_smtp($email, 'Kode verifikasi akun pelanggan', "Kode verifikasi Anda: $code. Berlaku 10 menit.")) {
    throw new InvalidArgumentException('Kode verifikasi gagal dikirim. Coba lagi nanti.');
  }
  $_SESSION[$purpose] = [
    'hash' => password_hash($code, PASSWORD_DEFAULT),
    'expires' => time() + 600,
    'attempts' => 0,
    'data' => $data,
  ];
}

function confirm_customer_email_code(string $purpose, string $code): array {
  $pending = $_SESSION[$purpose] ?? [];
  if (!$pending || $pending['expires'] < time() || $pending['attempts'] >= 5) {
    unset($_SESSION[$purpose]);
    throw new InvalidArgumentException('Kode kedaluwarsa atau percobaan habis. Minta kode baru.');
  }
  $_SESSION[$purpose]['attempts']++;
  if (!password_verify(trim($code), $pending['hash'])) {
    throw new InvalidArgumentException('Kode verifikasi salah.');
  }
  unset($_SESSION[$purpose]);
  return $pending['data'];
}
