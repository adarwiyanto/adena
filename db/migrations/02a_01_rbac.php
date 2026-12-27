<?php
require_once __DIR__ . '/../../core/rbac.php';

return static function (PDO $pdo): void {
  $column = $pdo->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch(PDO::FETCH_ASSOC);
  $type = $column['Type'] ?? '';
  if (!preg_match("/^enum\\('[a-z_]+(?:','[a-z_]+)*'\\)$/i", $type)) {
    throw new RuntimeException('Definisi users.role tidak didukung. Periksa schema legacy.');
  }
  $pdo->exec("CREATE TABLE IF NOT EXISTS roles (
      id INT AUTO_INCREMENT PRIMARY KEY,
      role_key VARCHAR(50) NOT NULL,
      role_name VARCHAR(100) NOT NULL,
      is_system TINYINT(1) NOT NULL DEFAULT 0,
      is_active TINYINT(1) NOT NULL DEFAULT 1,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY uniq_role_key (role_key)
    ) ENGINE=InnoDB");
  $pdo->exec("CREATE TABLE IF NOT EXISTS role_permissions (
      id BIGINT AUTO_INCREMENT PRIMARY KEY,
      role_id INT NOT NULL,
      menu_key VARCHAR(80) NOT NULL,
      can_view TINYINT(1) NOT NULL DEFAULT 0,
      can_create TINYINT(1) NOT NULL DEFAULT 0,
      can_edit TINYINT(1) NOT NULL DEFAULT 0,
      can_delete TINYINT(1) NOT NULL DEFAULT 0,
      can_print TINYINT(1) NOT NULL DEFAULT 0,
      can_export TINYINT(1) NOT NULL DEFAULT 0,
      can_approve TINYINT(1) NOT NULL DEFAULT 0,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY uniq_role_menu (role_id, menu_key),
      KEY idx_menu (menu_key),
      CONSTRAINT fk_role_permissions_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");
  $legacyRoles = explode("','", substr($type, 6, -2));
  $requiredRoles = ['owner','admin','manager_cabang','manager','pegawai_cabang','kasir','gudang','user','pegawai'];
  $roles = array_values(array_unique(array_merge($legacyRoles, $requiredRoles)));
  if ($roles !== $legacyRoles) {
    $pdo->exec("ALTER TABLE users MODIFY role ENUM('" . implode("','", $roles) . "') NOT NULL DEFAULT 'admin'");
  }
  adena_migration_add($pdo, 'ALTER TABLE users ADD COLUMN role_id INT NULL AFTER role', 1060);
  adena_migration_add($pdo, 'ALTER TABLE users ADD KEY idx_role_id (role_id)', 1061);

  if (!$pdo->query("SHOW INDEX FROM role_permissions WHERE Key_name='uniq_role_menu'")->fetch()) {
    $pdo->exec('DELETE newer FROM role_permissions newer JOIN role_permissions older
      ON newer.role_id=older.role_id AND newer.menu_key=older.menu_key AND newer.id>older.id');
    $pdo->exec('ALTER TABLE role_permissions ADD UNIQUE KEY uniq_role_menu (role_id, menu_key)');
  }
  $foreignKey = $pdo->query("SELECT 1 FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='role_id'
      AND REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='roles' AND REFERENCED_COLUMN_NAME='id'")->fetchColumn();

  $pdo->beginTransaction();
  try {
    $insert = $pdo->prepare('INSERT INTO roles (role_key,role_name,is_system,is_active) VALUES (?,?,?,?)
      ON DUPLICATE KEY UPDATE id=id');
    foreach ([
      ['owner','Owner',1,1], ['admin','Admin Toko',1,1],
      ['manager_cabang','Manajer Toko',1,1], ['manager','Manager (nonaktif)',0,0],
      ['kasir','Pegawai Toko',1,1], ['gudang','Pegawai Toko',1,1],
    ] as $role) {
      $insert->execute($role);
    }

    // Keep explicit custom assignments authoritative.
    $pdo->exec("UPDATE users u
      LEFT JOIN roles assigned ON assigned.id=u.role_id
      JOIN roles mapped ON mapped.role_key=CASE LOWER(TRIM(u.role))
        WHEN 'superadmin' THEN 'owner' WHEN 'manager' THEN 'manager_cabang'
        WHEN 'pegawai' THEN 'kasir' WHEN 'user' THEN 'kasir' WHEN '' THEN 'kasir'
        ELSE LOWER(TRIM(u.role)) END
      SET u.role_id=mapped.id
      WHERE assigned.id IS NULL");
    $pdo->exec("UPDATE users u JOIN roles old_role ON old_role.id=u.role_id AND old_role.role_key='manager'
      JOIN roles new_role ON new_role.role_key='manager_cabang'
      SET u.role_id=new_role.id, u.role='manager_cabang'");
    $pdo->exec("UPDATE users u JOIN roles r ON r.id=u.role_id
      SET u.role=r.role_key
      WHERE r.role_key IN ('owner','admin','manager_cabang','kasir','gudang') AND u.role<>r.role_key");
    $pdo->exec("UPDATE roles SET is_active=0 WHERE role_key='manager' AND is_active<>0");

    $menuDefaults = [
      'owner' => array_keys(role_menu_tree()),
      'admin' => ['dashboard', 'pos', 'pos_history', 'sales', 'produk', 'inventori', 'stok_opname', 'customers', 'suppliers', 'purchase', 'users', 'settings', 'shift', 'rekap_omset'],
      'manager_cabang' => ['dashboard', 'pos_history', 'sales', 'inventori', 'stok_opname', 'customers', 'purchase', 'rekap_omset'],
      'kasir' => ['pos', 'pos_history', 'shift'],
      'gudang' => ['inventori', 'stok_opname', 'purchase'],
    ];
    $insertPermission = $pdo->prepare('INSERT INTO role_permissions
      (role_id,menu_key,can_view,can_create,can_edit,can_delete,can_print,can_export,can_approve)
      SELECT id,?,?,?,?,?,?,?,? FROM roles WHERE role_key=?
      ON DUPLICATE KEY UPDATE role_permissions.id=role_permissions.id');
    foreach ($menuDefaults as $roleKey => $allowedMenus) {
      foreach (array_keys(role_menu_tree()) as $menu) {
        $allow = (int)in_array($menu, $allowedMenus, true);
        $insertPermission->execute([$menu,$allow,$allow,$allow,$allow,$allow,$allow,$allow,$roleKey]);
      }
    }
    $pdo->commit();
  } catch (Throwable $error) {
    $pdo->rollBack();
    throw $error;
  }

  if (!$foreignKey) {
    $pdo->exec('ALTER TABLE users ADD CONSTRAINT fk_users_role_id FOREIGN KEY (role_id)
      REFERENCES roles(id) ON DELETE RESTRICT ON UPDATE CASCADE');
  }
};
