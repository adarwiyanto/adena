<?php

return static function (PDO $pdo): void {
  $pdo->exec("CREATE TABLE IF NOT EXISTS branches (
      id INT AUTO_INCREMENT PRIMARY KEY,
      branch_code VARCHAR(40) NOT NULL,
      branch_name VARCHAR(120) NOT NULL,
      is_active TINYINT(1) NOT NULL DEFAULT 1,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY uniq_branch_code (branch_code)
    ) ENGINE=InnoDB");
  $pdo->exec("INSERT INTO branches (branch_code, branch_name, is_active)
    SELECT 'MAIN','Cabang Utama',1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM branches)");

  $alter = [
    "ALTER TABLE products ADD COLUMN product_type ENUM('finished_good','raw_material','service') NOT NULL DEFAULT 'finished_good' AFTER price",
    "ALTER TABLE products ADD COLUMN track_stock TINYINT(1) NOT NULL DEFAULT 1 AFTER product_type",
    "ALTER TABLE products ADD COLUMN allow_direct_purchase TINYINT(1) NOT NULL DEFAULT 0 AFTER track_stock",
    "ALTER TABLE products ADD COLUMN allow_bom TINYINT(1) NOT NULL DEFAULT 0 AFTER allow_direct_purchase",
    "ALTER TABLE products ADD COLUMN show_on_pos TINYINT(1) NOT NULL DEFAULT 1 AFTER allow_bom",
    "ALTER TABLE products ADD COLUMN show_on_landing TINYINT(1) NOT NULL DEFAULT 1 AFTER show_on_pos",
    "ALTER TABLE products ADD KEY idx_product_type (product_type)",
    "ALTER TABLE products ADD COLUMN base_unit VARCHAR(50) NULL AFTER allow_bom",
    "ALTER TABLE products ADD COLUMN purchase_unit VARCHAR(50) NULL AFTER base_unit",
    "ALTER TABLE products ADD COLUMN purchase_to_base_factor DECIMAL(18,6) NOT NULL DEFAULT 1.000000 AFTER purchase_unit",
    "ALTER TABLE products ADD COLUMN sale_unit VARCHAR(50) NULL AFTER purchase_to_base_factor",
    "ALTER TABLE products ADD COLUMN sale_to_base_factor DECIMAL(18,6) NOT NULL DEFAULT 1.000000 AFTER sale_unit",
    "ALTER TABLE sales ADD COLUMN branch_id INT NULL AFTER product_id",
    "ALTER TABLE products ADD COLUMN reorder_level DECIMAL(18,4) NOT NULL DEFAULT 0 AFTER track_stock",
  ];
  foreach ($alter as $sql) {
    adena_migration_add($pdo, $sql, str_contains($sql, ' ADD COLUMN ') ? 1060 : 1061);
  }

  $pdo->exec("CREATE TABLE IF NOT EXISTS suppliers (
      id INT AUTO_INCREMENT PRIMARY KEY,
      supplier_code VARCHAR(40) NOT NULL,
      supplier_name VARCHAR(160) NOT NULL,
      phone VARCHAR(40) NULL,
      email VARCHAR(190) NULL,
      address TEXT NULL,
      is_active TINYINT(1) NOT NULL DEFAULT 1,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY uniq_supplier_code (supplier_code)
    ) ENGINE=InnoDB");

  $pdo->exec("CREATE TABLE IF NOT EXISTS purchase_headers (
      id INT AUTO_INCREMENT PRIMARY KEY,
      branch_id INT NOT NULL,
      supplier_id INT NOT NULL,
      purchase_no VARCHAR(50) NOT NULL,
      purchase_date DATE NOT NULL,
      status ENUM('draft','posted','cancelled') NOT NULL DEFAULT 'draft',
      subtotal DECIMAL(18,2) NOT NULL DEFAULT 0,
      discount_amount DECIMAL(18,2) NOT NULL DEFAULT 0,
      tax_amount DECIMAL(18,2) NOT NULL DEFAULT 0,
      grand_total DECIMAL(18,2) NOT NULL DEFAULT 0,
      notes TEXT NULL,
      created_by INT NULL,
      posted_by INT NULL,
      posted_at TIMESTAMP NULL DEFAULT NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY uniq_purchase_no (purchase_no),
      KEY idx_purchase_branch_status_date (branch_id,status,purchase_date),
      KEY idx_purchase_supplier (supplier_id)
    ) ENGINE=InnoDB");

  $pdo->exec("CREATE TABLE IF NOT EXISTS purchase_items (
      id INT AUTO_INCREMENT PRIMARY KEY,
      purchase_id INT NOT NULL,
      product_id INT NOT NULL,
      qty DECIMAL(18,4) NOT NULL,
      unit_cost DECIMAL(18,2) NOT NULL,
      line_total DECIMAL(18,2) NOT NULL,
      notes VARCHAR(255) NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
      KEY idx_purchase_items_purchase (purchase_id),
      KEY idx_purchase_items_product (product_id),
      CONSTRAINT fk_purchase_items_purchase FOREIGN KEY (purchase_id) REFERENCES purchase_headers(id) ON DELETE CASCADE,
      CONSTRAINT fk_purchase_items_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB");

  $pdo->exec("CREATE TABLE IF NOT EXISTS purchase_revision_audit (
      id BIGINT AUTO_INCREMENT PRIMARY KEY,
      purchase_id INT NOT NULL,
      purchase_no VARCHAR(50) NOT NULL,
      edited_by INT NULL,
      edited_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      edit_reason TEXT NULL,
      snapshot_before LONGTEXT NULL,
      snapshot_after LONGTEXT NULL,
      change_summary LONGTEXT NULL,
      KEY idx_purchase_revision_purchase (purchase_id, edited_at),
      KEY idx_purchase_revision_no (purchase_no)
    ) ENGINE=InnoDB");

  $pdo->exec("CREATE TABLE IF NOT EXISTS bom_headers (
      id INT AUTO_INCREMENT PRIMARY KEY,
      branch_id INT NULL,
      finished_product_id INT NOT NULL,
      bom_code VARCHAR(50) NOT NULL,
      bom_name VARCHAR(160) NOT NULL,
      yield_qty DECIMAL(18,4) NOT NULL DEFAULT 1,
      is_active TINYINT(1) NOT NULL DEFAULT 1,
      notes TEXT NULL,
      created_by INT NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY uniq_bom_code (bom_code),
      KEY idx_bom_finished_active (finished_product_id,is_active)
    ) ENGINE=InnoDB");

  $pdo->exec("CREATE TABLE IF NOT EXISTS bom_items (
      id INT AUTO_INCREMENT PRIMARY KEY,
      bom_id INT NOT NULL,
      material_product_id INT NOT NULL,
      qty_per_yield DECIMAL(18,4) NOT NULL,
      unit_note VARCHAR(120) NULL,
      wastage_pct DECIMAL(8,4) NOT NULL DEFAULT 0,
      sort_order INT NOT NULL DEFAULT 0,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY uniq_bom_material (bom_id, material_product_id),
      KEY idx_bom_items_lookup (bom_id,material_product_id),
      CONSTRAINT fk_bom_items_header FOREIGN KEY (bom_id) REFERENCES bom_headers(id) ON DELETE CASCADE,
      CONSTRAINT fk_bom_items_material FOREIGN KEY (material_product_id) REFERENCES products(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB");

  $pdo->exec("CREATE TABLE IF NOT EXISTS production_headers (
      id INT AUTO_INCREMENT PRIMARY KEY,
      production_no VARCHAR(50) NOT NULL,
      branch_id INT NOT NULL,
      bom_id INT NOT NULL,
      finished_product_id INT NOT NULL,
      production_date DATE NOT NULL,
      qty_to_produce DECIMAL(18,4) NOT NULL,
      status ENUM('draft','posted','cancelled') NOT NULL DEFAULT 'draft',
      mode_source ENUM('manual_menu','pos_auto') NOT NULL DEFAULT 'manual_menu',
      notes TEXT NULL,
      created_by INT NULL,
      posted_by INT NULL,
      posted_at TIMESTAMP NULL DEFAULT NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY uniq_production_no (production_no),
      KEY idx_production_branch_status_date (branch_id,status,production_date)
    ) ENGINE=InnoDB");

  $pdo->exec("CREATE TABLE IF NOT EXISTS production_items (
      id INT AUTO_INCREMENT PRIMARY KEY,
      production_id INT NOT NULL,
      material_product_id INT NOT NULL,
      required_qty DECIMAL(18,4) NOT NULL,
      actual_qty DECIMAL(18,4) NOT NULL,
      unit_cost DECIMAL(18,2) NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
      KEY idx_production_items_prod (production_id),
      KEY idx_production_items_material (material_product_id),
      CONSTRAINT fk_production_items_header FOREIGN KEY (production_id) REFERENCES production_headers(id) ON DELETE CASCADE,
      CONSTRAINT fk_production_items_material FOREIGN KEY (material_product_id) REFERENCES products(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB");

  $pdo->exec("CREATE TABLE IF NOT EXISTS stock_ledger (
      id BIGINT AUTO_INCREMENT PRIMARY KEY,
      branch_id INT NOT NULL,
      product_id INT NOT NULL,
      trans_type VARCHAR(60) NOT NULL,
      ref_table VARCHAR(60) NOT NULL,
      ref_id BIGINT NOT NULL,
      qty_in DECIMAL(18,4) NOT NULL DEFAULT 0,
      qty_out DECIMAL(18,4) NOT NULL DEFAULT 0,
      unit_cost DECIMAL(18,2) NULL,
      note VARCHAR(255) NULL,
      created_by INT NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      KEY idx_stock_ledger_main (branch_id,product_id,created_at),
      KEY idx_stock_ledger_ref (ref_table,ref_id)
    ) ENGINE=InnoDB");

  $pdo->exec("CREATE TABLE IF NOT EXISTS stock_opname_headers (
      id BIGINT AUTO_INCREMENT PRIMARY KEY,
      opname_no VARCHAR(80) NOT NULL,
      branch_id INT NOT NULL,
      opname_date DATE NOT NULL,
      status ENUM('draft','waiting_approval','approved','rejected','cancelled') NOT NULL DEFAULT 'draft',
      notes TEXT NULL,
      approval_note TEXT NULL,
      created_by INT NOT NULL,
      approved_by INT NULL,
      approved_at TIMESTAMP NULL DEFAULT NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY uniq_stock_opname_no (opname_no),
      KEY idx_stock_opname_branch_status_date (branch_id,status,opname_date),
      KEY idx_stock_opname_created_by (created_by),
      KEY idx_stock_opname_approved_by (approved_by)
    ) ENGINE=InnoDB");

  $pdo->exec("CREATE TABLE IF NOT EXISTS stock_opname_items (
      id BIGINT AUTO_INCREMENT PRIMARY KEY,
      opname_id BIGINT NOT NULL,
      product_id INT NOT NULL,
      system_qty DECIMAL(18,4) NOT NULL DEFAULT 0,
      physical_qty DECIMAL(18,4) NOT NULL DEFAULT 0,
      variance_qty DECIMAL(18,4) NOT NULL DEFAULT 0,
      variance_type ENUM('plus','minus','zero') NOT NULL DEFAULT 'zero',
      reason_note VARCHAR(255) NULL,
      line_note VARCHAR(255) NULL,
      warning_flag TINYINT(1) NOT NULL DEFAULT 0,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY uniq_stock_opname_item (opname_id,product_id),
      KEY idx_stock_opname_item_product (product_id),
      CONSTRAINT fk_stock_opname_items_header FOREIGN KEY (opname_id) REFERENCES stock_opname_headers(id) ON DELETE CASCADE,
      CONSTRAINT fk_stock_opname_items_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB");

  $pdo->exec("CREATE TABLE IF NOT EXISTS sales_production_links (
      id BIGINT AUTO_INCREMENT PRIMARY KEY,
      transaction_code VARCHAR(40) NOT NULL,
      production_id INT NOT NULL,
      branch_id INT NOT NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      KEY idx_sales_prod_tx (transaction_code),
      KEY idx_sales_prod_prod (production_id)
    ) ENGINE=InnoDB");

  $defaults = [
    'production_mode' => 'auto',
    'pos_autoproduction_enabled' => '1',
    'pos_autoproduction_allow_negative' => '0',
    'bom_require_exact_material_stock' => '1',
    'purchase_raw_material_only' => '1',
    'active_branch_id' => '1',
    'number_decimal_places_qty' => '2',
    'number_decimal_places_money' => '2',
    'number_decimal_separator' => '.',
    'number_thousand_separator' => ',',
    'number_trim_trailing_zero' => '0',
    'number_show_unit_after_qty' => '1',
  ];
  $insert = $pdo->prepare('INSERT INTO settings (`key`, `value`) VALUES (?, ?)
    ON DUPLICATE KEY UPDATE `key`=VALUES(`key`)');
  foreach ($defaults as $key => $value) {
    $insert->execute([$key, $value]);
  }
};
