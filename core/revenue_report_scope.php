<?php
require_once __DIR__ . '/portal_switcher.php';

function adena_revenue_report_scope(array $user, $requested): array {
  $isCentral = adena_portal_is_admin_like($user);
  $allowed = $isCentral ? null : current_user_branch_ids();
  $branches = [];
  foreach (db()->query('SELECT id, branch_name FROM branches WHERE is_active=1 ORDER BY branch_name') as $row) {
    $id = (int)$row['id'];
    if ($allowed === null || in_array($id, $allowed, true)) $branches[$id] = $row['branch_name'];
  }
  $selected = null;
  if ($requested !== null && $requested !== '') {
    $selected = filter_var($requested, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if (!$selected || !isset($branches[$selected])) throw new DomainException('Cabang di luar cakupan akses.');
  }
  return [
    'branches'=>$branches,
    'selected'=>$selected,
    'ids'=>$selected !== null ? [$selected] : ($isCentral ? null : array_keys($branches)),
  ];
}

function adena_revenue_branch_sql(array $scope, string $column = 'branch_id', ?int $legacyBranch = null): string {
  $ids = $scope['ids'];
  if ($ids === null) return '';
  if (!$ids) return ' AND 1=0';
  $predicate = $column . ' IN (' . implode(',', $ids) . ')';
  if (in_array($legacyBranch, $ids, true)) $predicate .= ' OR ' . $column . ' IS NULL';
  return ' AND (' . $predicate . ')';
}
