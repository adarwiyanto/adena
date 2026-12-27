<?php
/**
 * Shared helper untuk semua API endpoint Adena POS Desktop / cabang.
 */

require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/functions.php';

function api_json($data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function api_ok(array $data = []): void { api_json(array_merge(['ok' => true], $data)); }
function api_err(string $message, int $status = 400): void { api_json(['ok' => false, 'message' => $message], $status); }
function api_table_exists_schema(string $table): bool {
    try {
        $stmt = db()->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $stmt->execute([$table]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (Throwable $e) { return false; }
}
function ensure_api_tokens_table(): void {
    require_once __DIR__ . '/../core/schema_migrations.php';
    adena_require_schema(db(), '02a_05_api_tokens');
}

function api_get_bearer_token(): ?string {
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ($h === '' && function_exists('getallheaders')) {
        $headers = getallheaders();
        $h = $headers['Authorization'] ?? $headers['authorization'] ?? '';
    }
    if (preg_match('/^Bearer\s+(.+)$/i', trim((string)$h), $m)) return trim($m[1]);
    return null;
}
function api_client_ip(): string {
    foreach (['HTTP_CF_CONNECTING_IP','HTTP_X_FORWARDED_FOR','REMOTE_ADDR'] as $k) {
        $v = trim((string)($_SERVER[$k] ?? ''));
        if ($v !== '') return trim(explode(',', $v)[0]);
    }
    return '';
}
function api_log(?array $token, ?string $permissionKey, int $statusCode, string $message = ''): void {
    try {
        ensure_api_tokens_table();
        db()->prepare('INSERT INTO api_logs (token_id, token_name, endpoint, method, permission_key, status_code, ip_address, message, created_at) VALUES (?,?,?,?,?,?,?,?,NOW())')
            ->execute([$token['id'] ?? null, $token['name'] ?? null, substr((string)($_SERVER['REQUEST_URI'] ?? ''),0,255), substr((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'),0,12), $permissionKey, $statusCode, api_client_ip(), substr($message,0,255)]);
    } catch (Throwable $e) {}
}
function api_allowed_ip(?string $allowedIps): bool {
    $allowedIps = trim((string)$allowedIps);
    if ($allowedIps === '') return true;
    $ip = api_client_ip();
    $items = preg_split('/[\r\n,]+/', $allowedIps) ?: [];
    foreach ($items as $item) if (trim($item) !== '' && trim($item) === $ip) return true;
    return false;
}
function api_token_has_permission(int $tokenId, string $permissionKey, ?string $permissionsRaw = null): bool {
    if ($permissionKey === '') return true;
    try {
        $stmt = db()->prepare('SELECT COUNT(*) FROM api_token_permissions WHERE token_id=?');
        $stmt->execute([$tokenId]);
        $hasRows = (int)$stmt->fetchColumn() > 0;
        if ($hasRows) {
            $stmt = db()->prepare('SELECT is_allowed FROM api_token_permissions WHERE token_id=? AND permission_key IN (?, ?) ORDER BY permission_key = ? DESC LIMIT 1');
            $stmt->execute([$tokenId, $permissionKey, '*', $permissionKey]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row && (int)$row['is_allowed'] === 1;
        }
    } catch (Throwable $e) {}

    $raw = trim((string)$permissionsRaw);
    if ($raw !== '') {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) $decoded = array_map('trim', explode(',', $raw));
        $decoded = array_map(static fn($v) => strtolower(trim((string)$v)), $decoded);
        $map = array_flip($decoded);
        return isset($map['*']) || isset($map[strtolower($permissionKey)]);
    }

    // Legacy token lama tanpa permission eksplisit tetap diizinkan agar API/POS existing tidak rusak.
    return true;
}
function require_api_token(?string $permissionKey = null): array {
    try {
        ensure_api_tokens_table();
    } catch (RuntimeException $error) {
        api_err($error->getMessage(), 503);
    }
    $input = api_get_bearer_token();
    if (!$input || strlen($input) < 20) { api_log(null, $permissionKey, 401, 'Token kosong/tidak valid'); api_err('API token tidak valid', 401); }
    $rows = db()->query('SELECT id, name, token_hash, device_code, branch_id, api_type, client_type, api_mode, unit_code, remote_base_url, permissions, allowed_ips FROM api_tokens WHERE is_active = 1 ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        if (password_verify($input, (string)$row['token_hash'])) {
            $token = ['id'=>(int)$row['id'], 'name'=>(string)$row['name'], 'device_code'=>strtoupper(trim((string)($row['device_code'] ?? ''))), 'branch_id'=>isset($row['branch_id'])?(int)$row['branch_id']:null, 'api_type'=>(string)($row['api_type'] ?? ''), 'client_type'=>(string)($row['client_type'] ?? ''), 'api_mode'=>(string)($row['api_mode'] ?? ''), 'remote_base_url'=>(string)($row['remote_base_url'] ?? ''), 'unit_code'=>strtoupper(trim((string)($row['unit_code'] ?? '')))];
            if (!api_allowed_ip($row['allowed_ips'] ?? null)) { api_log($token, $permissionKey, 403, 'IP tidak diizinkan'); api_err('IP tidak diizinkan', 403); }
            if ($permissionKey && !api_token_has_permission((int)$row['id'], $permissionKey, $row['permissions'] ?? null)) { api_log($token, $permissionKey, 403, 'Permission ditolak'); api_err('Permission API ditolak', 403); }
            db()->prepare('UPDATE api_tokens SET last_used_at = NOW() WHERE id = ?')->execute([(int)$row['id']]);
            api_log($token, $permissionKey, 200, 'OK');
            return $token;
        }
    }
    api_log(null, $permissionKey, 401, 'Token tidak cocok');
    api_err('API token tidak valid', 401);
}
function api_verify_token(?string $permissionKey = null): array { return require_api_token($permissionKey); }

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Debug-Sync');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') { http_response_code(204); exit; }
