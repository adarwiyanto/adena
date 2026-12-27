<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../core/revenue_periods.php';

function check_revenue_period(string $key, string $clock, array $expected, ?string $from = null, ?string $to = null): void {
  $period = adena_revenue_period($key, $from, $to, new DateTimeImmutable($clock));
  $actual = [$period['start']->format('Y-m-d'), $period['end']->format('Y-m-d')];
  if ($actual !== $expected) throw new RuntimeException($key . ': ' . json_encode($actual));
}

$clock = '2026-12-27T08:24:20Z';
check_revenue_period('today', $clock, ['2026-12-27','2026-12-28']);
check_revenue_period('yesterday', $clock, ['2026-12-26','2026-12-27']);
check_revenue_period('two_days_ago', $clock, ['2026-12-25','2026-12-26']);
check_revenue_period('current_month', $clock, ['2026-12-01','2027-01-01']);
check_revenue_period('previous_month', $clock, ['2026-11-01','2026-12-01']);
check_revenue_period('custom', $clock, ['2026-12-25','2026-12-27'], '2026-12-25', '2026-12-26');
check_revenue_period('legacy_month', $clock, ['2027-01-01','2027-02-01'], '2027-01');
check_revenue_period('current_month', '2026-12-31T17:00:00Z', ['2027-01-01','2027-02-01']);
check_revenue_period('today', '2026-12-31T16:59:59Z', ['2026-12-31','2027-01-01']);
check_revenue_period('yesterday', '2026-12-31T17:00:00Z', ['2026-12-31','2027-01-01']);
check_revenue_period('previous_month', '2026-12-31T17:00:00Z', ['2026-12-01','2027-01-01']);
check_revenue_period('previous_month', '2028-03-01T00:00:00+07:00', ['2028-02-01','2028-03-01']);
check_revenue_period('custom', $clock, ['2028-02-29','2028-03-01'], '2028-02-29', '2028-02-29');

$period = adena_revenue_period('today', null, null, new DateTimeImmutable($clock));
if (adena_revenue_sql_bounds($period, new DateTimeZone('UTC')) !== ['2026-12-26 17:00:00', '2026-12-27 17:00:00']) {
  throw new RuntimeException('UTC query bounds');
}

foreach ([
  ['2027-02-29','2027-03-01'],
  ['2026-12-27','2026-12-26'],
  ['2026-13-01','2026-12-27'],
  ['2026-12-25',null],
  [['2026-12-25'],'2026-12-27'],
] as [$from,$to]) {
  try {
    adena_revenue_period('custom', $from, $to);
    throw new RuntimeException('Invalid range accepted.');
  } catch (InvalidArgumentException $e) {
    continue;
  }
}
echo "PASS: six periods, custom validation, leap day, January and UTC/WIB boundaries\n";
