<?php

const ADENA_REVENUE_TIMEZONE = 'Asia/Jakarta';

function adena_revenue_now(): DateTimeImmutable {
  return new DateTimeImmutable('now', new DateTimeZone(ADENA_REVENUE_TIMEZONE));
}

function adena_revenue_date($value): DateTimeImmutable {
  if (!is_string($value) || !preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/D', $value)) {
    throw new InvalidArgumentException('Tanggal harus berformat YYYY-MM-DD.');
  }
  $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone(ADENA_REVENUE_TIMEZONE));
  if (!$date || $date->format('Y-m-d') !== $value) {
    throw new InvalidArgumentException('Tanggal kalender tidak valid.');
  }
  return $date;
}

function adena_revenue_period(string $key, $from = null, $to = null, ?DateTimeImmutable $now = null): array {
  $today = ($now ?? adena_revenue_now())->setTimezone(new DateTimeZone(ADENA_REVENUE_TIMEZONE))->setTime(0, 0);
  $month = $today->modify('first day of this month');
  [$start, $end, $label] = match ($key) {
    'today' => [$today, $today->modify('+1 day'), 'Hari Ini'],
    'yesterday' => [$today->modify('-1 day'), $today, 'Kemarin'],
    'two_days_ago' => [$today->modify('-2 days'), $today->modify('-1 day'), 'Dua Hari Lalu'],
    'last7', 'weekly', '7days' => [$today->modify('-6 days'), $today->modify('+1 day'), '7 Hari Terakhir'],
    'current_month', 'this_month', 'month', 'monthly' => [$month, $month->modify('+1 month'), 'Bulan Ini'],
    'previous_month', 'last_month' => [$month->modify('-1 month'), $month, 'Bulan Lalu'],
    'legacy_month' => [$start = adena_revenue_date(is_string($from) ? $from . '-01' : null), $start->modify('+1 month'), 'Bulan Pilihan'],
    'yoy' => [$today->modify('-12 months'), $today->modify('+1 day'), 'YoY'],
    'custom' => [adena_revenue_date($from), adena_revenue_date($to)->modify('+1 day'), 'Custom'],
    default => throw new InvalidArgumentException('Periode tidak valid.'),
  };
  if ($start >= $end || strlen($end->format('Y-m-d')) !== 10) {
    throw new InvalidArgumentException('Rentang tanggal tidak valid.');
  }
  return ['range'=>$key, 'start'=>$start, 'end'=>$end, 'label'=>$label, 'days'=>(int)$start->diff($end)->days];
}

// Apply only on reporting routes. The TIMESTAMP column and the bound values
// then share a session timezone, including the SQL chart buckets.
function adena_revenue_wib_session(PDO $pdo): void {
  static $sessions = null;
  $sessions ??= new WeakMap();
  if (!isset($sessions[$pdo])) {
    $pdo->exec("SET SESSION time_zone = '+07:00'");
    $sessions[$pdo] = true;
  }
}

function adena_revenue_sql_bounds(array $period, DateTimeZone $sessionZone): array {
  return [
    $period['start']->setTimezone($sessionZone)->format('Y-m-d H:i:s'),
    $period['end']->setTimezone($sessionZone)->format('Y-m-d H:i:s'),
  ];
}
