<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/schema_migrations.php';

function ensure_rbac_schema(): void {
  adena_require_schema(db(), '02a_01_rbac');
}

function role_id_by_key(string $roleKey): int {
  try {
    $stmt = db()->prepare("SELECT id FROM roles WHERE role_key=? LIMIT 1");
    $stmt->execute([$roleKey]);
    $row = $stmt->fetch();
    return (int)($row['id'] ?? 0);
  } catch (Throwable $e) {
    return 0;
  }
}

function role_by_id(int $roleId): ?array {
  try {
    $stmt = db()->prepare("SELECT * FROM roles WHERE id=? LIMIT 1");
    $stmt->execute([$roleId]);
    $row = $stmt->fetch();
    return $row ?: null;
  } catch (Throwable $e) {
    return null;
  }
}

function role_by_key(string $roleKey): ?array {
  try {
    $stmt = db()->prepare("SELECT * FROM roles WHERE role_key=? LIMIT 1");
    $stmt->execute([$roleKey]);
    $row = $stmt->fetch();
    return $row ?: null;
  } catch (Throwable $e) {
    return null;
  }
}

function resolve_user_role(array $user): array {
  ensure_rbac_schema();

  $roleId = (int)($user['role_id'] ?? 0);
  $role = $roleId > 0 ? role_by_id($roleId) : null;

  if (!$role) {
    $legacyRole = strtolower(trim((string)($user['role'] ?? '')));
    if ($legacyRole === 'superadmin') $legacyRole = 'owner';
    if ($legacyRole === 'pegawai' || $legacyRole === 'user') $legacyRole = 'kasir';
    if ($legacyRole !== '') {
      $role = role_by_key($legacyRole);
      if ($role) {
        $roleId = (int)($role['id'] ?? 0);
      }
    }
  }

  $resolvedRoleKey = strtolower(trim((string)($role['role_key'] ?? '')));
  if ($resolvedRoleKey === 'manager') $resolvedRoleKey = 'manager_cabang';
  return [
    'role_id' => $roleId,
    'role_key' => $resolvedRoleKey,
    'role_name' => match($resolvedRoleKey){ 'owner'=>'Owner', 'admin'=>'Admin Toko', 'manager_cabang'=>'Manajer Toko', default=>'Pegawai Toko' },
  ];
}

function role_menu_tree(): array {
  return [
    'dashboard' => ['label' => 'Dashboard', 'actions' => ['view', 'export']],
    'pos' => ['label' => 'POS', 'actions' => ['view', 'create', 'edit', 'delete', 'print', 'export', 'approve']],
    'pos_history' => ['label' => 'Riwayat Transaksi POS', 'actions' => ['view', 'print']],
    'sales' => ['label' => 'Penjualan', 'actions' => ['view', 'create', 'edit', 'delete', 'print', 'export', 'approve']],
    'produk' => ['label' => 'Produk', 'actions' => ['view', 'create', 'edit', 'delete', 'print', 'export']],
    'inventori' => ['label' => 'Inventori', 'actions' => ['view', 'create', 'edit', 'delete', 'print', 'export', 'approve']],
    'stok_opname' => ['label' => 'Stok Opname', 'actions' => ['view', 'create', 'edit', 'delete', 'print', 'export', 'approve']],
    'customers' => ['label' => 'Pelanggan', 'actions' => ['view', 'create', 'edit', 'delete', 'export']],
    'suppliers' => ['label' => 'Supplier', 'actions' => ['view', 'create', 'edit', 'delete', 'export']],
    'purchase' => ['label' => 'Pembelian Barang', 'actions' => ['view', 'create', 'edit', 'delete', 'print', 'export', 'approve']],
    'users' => ['label' => 'Manajemen User', 'actions' => ['view', 'create', 'edit', 'delete', 'approve']],
    'roles' => ['label' => 'Role & Permission', 'actions' => ['view', 'create', 'edit', 'delete', 'approve']],
    'shift' => ['label' => 'Buka / Tutup Shift', 'actions' => ['create', 'delete']],
    'settings' => ['label' => 'Pengaturan', 'actions' => ['view', 'create', 'edit', 'delete', 'print', 'export', 'approve']],
    'rekap_omset' => ['label' => 'Rekap Omset', 'actions' => ['view', 'export']],
  ];
}

function current_user_role_key(): string {
  start_secure_session();
  $u = $_SESSION['user'] ?? [];
  $resolved = resolve_user_role(is_array($u) ? $u : []);
  return (string)($resolved['role_key'] ?? '');
}

function current_user_is_owner(): bool {
  return current_user_role_key() === 'owner';
}

function has_role_permission(int $roleId, string $menuKey, string $action = 'view'): bool {
  $allowedActions = ['view', 'create', 'edit', 'delete', 'print', 'export', 'approve'];
  if (!in_array($action, $allowedActions, true)) $action = 'view';
  $col = 'can_' . $action;
  try {
    $stmt = db()->prepare("SELECT MAX({$col}) AS allowed FROM role_permissions WHERE role_id=? AND menu_key=?");
    $stmt->execute([$roleId, $menuKey]);
    $row = $stmt->fetch();
    return (int)($row['allowed'] ?? 0) === 1;
  } catch (Throwable $e) {
    return false;
  }
}

function has_menu_access(array $user, string $menuKey, string $action = 'view'): bool {
  ensure_rbac_schema();
  $resolved = resolve_user_role($user);
  $roleKey = (string)($resolved['role_key'] ?? '');
  if ($roleKey === 'owner') return true;

  $aliasMap = [
    'admin' => 'dashboard',
  ];
  $menuKey = $aliasMap[$menuKey] ?? $menuKey;

  $roleId = (int)($resolved['role_id'] ?? 0);
  if ($roleId <= 0) return false;

  if (has_role_permission($roleId, $menuKey, $action)) {
    return true;
  }

  $fallbackMenu = [
    'dashboard' => ['sales', 'produk', 'inventori', 'stok_opname', 'users', 'settings'],
    'settings' => ['users', 'roles'],
    'sales' => ['dashboard'],
  ];
  foreach ($fallbackMenu[$menuKey] ?? [] as $candidate) {
    if (has_role_permission($roleId, $candidate, $action)) return true;
  }
  return false;
}

function get_menu_landing_order(): array {
  return [
    ['menu' => 'dashboard', 'url' => base_url('admin/dashboard.php')],
    ['menu' => 'pos', 'url' => base_url('pos/index.php')],
    ['menu' => 'sales', 'url' => base_url('admin/sales.php')],
    ['menu' => 'produk', 'url' => base_url('admin/products.php')],
    ['menu' => 'inventori', 'url' => base_url('admin/stocks.php')],
    ['menu' => 'stok_opname', 'url' => base_url('admin/stock_opname.php')],
    ['menu' => 'users', 'url' => base_url('admin/users.php')],
    ['menu' => 'roles', 'url' => base_url('admin/roles.php')],
    ['menu' => 'settings', 'url' => base_url('admin/store.php')],
  ];
}

function resolve_default_landing_page_for_user(array $user): string {
  if (has_menu_access($user, 'dashboard')) {
    return base_url('admin/dashboard.php');
  }

  $resolved = resolve_user_role($user);
  $roleKey = (string)($resolved['role_key'] ?? '');
  if ($roleKey === 'kasir' && has_menu_access($user, 'pos')) {
    return base_url('pos/index.php');
  }

  foreach (get_menu_landing_order() as $item) {
    if (has_menu_access($user, $item['menu'])) {
      return $item['url'];
    }
  }

  if ($roleKey === 'kasir') {
    return base_url('pos/index.php');
  }
  return base_url('admin/access_unconfigured.php');
}

function redirect_to_best_allowed_page(array $user, string $reason = 'forbidden'): void {
  $target = resolve_default_landing_page_for_user($user);
  if (strpos($target, 'access_unconfigured.php') !== false) {
    redirect(base_url('admin/access_unconfigured.php?reason=' . urlencode($reason)));
  }
  redirect($target);
}

function require_menu_access(string $menuKey, string $action = 'view'): array {
  require_once __DIR__ . '/auth.php';
  require_admin();
  $u = current_user() ?? [];
  if (!has_menu_access($u, $menuKey, $action)) {
    redirect_to_best_allowed_page($u, 'menu:' . $menuKey . ':' . $action);
  }
  return $u;
}

function require_action_access(string $menuKey, string $action): array {
  return require_menu_access($menuKey, $action);
}
