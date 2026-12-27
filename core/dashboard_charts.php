<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/revenue_periods.php';

function dashboard_tx_expr(): string {
  return "COALESCE(NULLIF(transaction_code, ''), CONCAT('LEGACY-', id))";
}

function dashboard_chart_resolve_range(array $params = [], string $mode = 'standard'): array {
  $range = $params['range'] ?? ($mode === 'weekday' ? 'weekly' : 'today');
  if (!is_string($range)) throw new InvalidArgumentException('Periode tidak valid.');
  if ($range !== 'all_time') {
    return adena_revenue_period($range, $params['start'] ?? null, $params['end'] ?? null, $params['clock'] ?? null);
  }
  $branchSql = $params['branch_sql'] ?? '';
  $today = adena_revenue_now()->setTime(0, 0);
  $first = db()->query("SELECT MIN(sold_at) FROM sales WHERE sold_at IS NOT NULL $branchSql")->fetchColumn();
  $period = adena_revenue_period('custom', $first ? substr($first, 0, 10) : $today->format('Y-m-d'), $today->format('Y-m-d'));
  return array_replace($period, ['range'=>'all_time', 'label'=>'All time']);
}

function dashboard_hourly_payload(array $params = []): array {
  adena_revenue_wib_session(db());
  $resolved = dashboard_chart_resolve_range($params, 'standard');
  [$startStr, $endStr] = adena_revenue_sql_bounds($resolved, new DateTimeZone('+07:00'));
  $branchSql = $params['branch_sql'] ?? '';
  $days = (int)$resolved['days'];
  $txExpr = dashboard_tx_expr();

  $hourlyCounts = array_fill(0, 24, 0);
  $stmt = db()->prepare("\n    SELECT HOUR(tx_time) h, COUNT(*) c\n    FROM (\n      SELECT {$txExpr} AS tx_code, MIN(sold_at) AS tx_time\n      FROM sales\n      WHERE return_reason IS NULL\n        AND is_active_revision=1\n        AND sold_at >= ?\n        AND sold_at < ? $branchSql\n      GROUP BY {$txExpr}\n    ) t\n    GROUP BY HOUR(tx_time)\n    ORDER BY h ASC\n  ");
  $stmt->execute([$startStr, $endStr]);
  foreach ($stmt->fetchAll() as $row) {
    $hour = (int)($row['h'] ?? 0);
    if ($hour >= 0 && $hour <= 23) $hourlyCounts[$hour] = (int)($row['c'] ?? 0);
  }

  $hourly = [];
  $maxHourly = 0.0;
  foreach ($hourlyCounts as $hour => $count) {
    $avg = $days > 0 ? $count / $days : 0;
    if ($avg > $maxHourly) $maxHourly = $avg;
    $hourly[] = [
      'hour' => $hour,
      'label' => str_pad((string)$hour, 2, '0', STR_PAD_LEFT) . ':00',
      'count' => $count,
      'avg' => $avg,
      'formatted' => format_number_custom($avg, 1, ['decimal_separator' => '.', 'thousand_separator' => ',', 'trim_trailing_zero' => true]),
    ];
  }

  return [
    'chart' => 'hourly',
    'range' => $resolved['range'],
    'label' => $resolved['label'],
    'start' => $resolved['start']->format('Y-m-d'),
    'end' => $resolved['end']->modify('-1 day')->format('Y-m-d'),
    'days' => $days,
    'hourly' => $hourly,
    'max_hourly' => $maxHourly,
  ];
}

function dashboard_weekday_occurrences(DateTimeImmutable $start, DateTimeImmutable $end): array {
  $days = (int)$start->diff($end)->days;
  $occurrences = array_fill(1, 7, intdiv($days, 7));
  $firstWeekday = (int)$start->format('w');
  for ($i = 0; $i < $days % 7; $i++) {
    $occurrences[($firstWeekday + $i) % 7 + 1]++;
  }
  return $occurrences;
}

function dashboard_weekday_payload(array $params = []): array {
  adena_revenue_wib_session(db());
  $resolved = dashboard_chart_resolve_range($params, 'weekday');
  [$startStr, $endStr] = adena_revenue_sql_bounds($resolved, new DateTimeZone('+07:00'));
  $branchSql = $params['branch_sql'] ?? '';
  $txExpr = dashboard_tx_expr();

  $weekdayLabels = [1 => 'Minggu', 2 => 'Senin', 3 => 'Selasa', 4 => 'Rabu', 5 => 'Kamis', 6 => 'Jumat', 7 => 'Sabtu'];
  $counts = array_fill(1, 7, 0);
  $occurrences = dashboard_weekday_occurrences($resolved['start'], $resolved['end']);

  $stmt = db()->prepare("\n    SELECT DAYOFWEEK(tx_time) weekday_no, COUNT(*) c\n    FROM (\n      SELECT {$txExpr} AS tx_code, MIN(sold_at) AS tx_time\n      FROM sales\n      WHERE return_reason IS NULL\n        AND is_active_revision=1\n        AND sold_at >= ?\n        AND sold_at < ? $branchSql\n      GROUP BY {$txExpr}\n    ) t\n    GROUP BY DAYOFWEEK(tx_time)\n    ORDER BY weekday_no ASC\n  ");
  $stmt->execute([$startStr, $endStr]);
  foreach ($stmt->fetchAll() as $row) {
    $dayNo = (int)($row['weekday_no'] ?? 0);
    if ($dayNo >= 1 && $dayNo <= 7) $counts[$dayNo] = (int)($row['c'] ?? 0);
  }

  $weekday = [];
  $maxWeekday = 0.0;
  foreach ($weekdayLabels as $dayNo => $label) {
    $count = (int)$counts[$dayNo];
    $avg = $occurrences[$dayNo] > 0 ? $count / $occurrences[$dayNo] : 0;
    if ($avg > $maxWeekday) $maxWeekday = $avg;
    $weekday[] = [
      'weekday' => $dayNo,
      'label' => $label,
      'count' => $count,
      'occurrences' => (int)$occurrences[$dayNo],
      'avg' => $avg,
      'formatted' => format_number_custom($avg, 1, ['decimal_separator' => '.', 'thousand_separator' => ',', 'trim_trailing_zero' => true]),
    ];
  }

  return [
    'chart' => 'weekday',
    'range' => $resolved['range'],
    'label' => $resolved['label'],
    'start' => $resolved['start']->format('Y-m-d'),
    'end' => $resolved['end']->modify('-1 day')->format('Y-m-d'),
    'days' => (int)$resolved['days'],
    'weekday' => $weekday,
    'max_weekday' => $maxWeekday,
  ];
}

function dashboard_chart_payload(array $params = []): array {
  $chart = (string)($params['chart'] ?? 'all');
  if ($chart === 'hourly') return dashboard_hourly_payload($params);
  if ($chart === 'weekday') return dashboard_weekday_payload($params);
  $hourly = dashboard_hourly_payload($params);
  $weekday = dashboard_weekday_payload($params + ['range' => 'weekly']);
  return array_merge($hourly, [
    'weekday' => $weekday['weekday'],
    'max_weekday' => $weekday['max_weekday'],
    'weekday_label' => $weekday['label'],
    'weekday_days' => $weekday['days'],
  ]);
}
