<?php
require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/functions.php';
require_once __DIR__ . '/../core/security.php';
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/rbac.php';
require_once __DIR__ . '/../core/dashboard_charts.php';
require_once __DIR__ . '/../core/revenue_report_scope.php';

start_secure_session();
require_login();
ensure_rbac_schema();
$user = require_menu_access('dashboard', 'view');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
  $scope = adena_revenue_report_scope($user, $_GET['branch_id'] ?? null);
  session_write_close();
  $params = array_intersect_key($_GET, array_flip(['chart', 'range', 'start', 'end']));
  $params['branch_sql'] = adena_revenue_branch_sql($scope, 'branch_id', max(1, (int)setting('active_branch_id', '1')));
  echo json_encode(dashboard_chart_payload($params), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (DomainException $e) {
  http_response_code(403);
  echo json_encode(['message'=>$e->getMessage()]);
} catch (InvalidArgumentException $e) {
  http_response_code(422);
  echo json_encode(['message'=>$e->getMessage()]);
} catch (Throwable $e) {
  error_log('Adena dashboard chart: ' . $e->getMessage());
  http_response_code(503);
  echo json_encode(['message'=>'Data grafik tidak tersedia.']);
}
