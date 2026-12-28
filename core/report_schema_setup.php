<?php

function adena_setup_landing_tables(PDO $db): void {
  $db->exec("
    CREATE TABLE IF NOT EXISTS customers (
      id INT AUTO_INCREMENT PRIMARY KEY,
      name VARCHAR(160) NOT NULL,
      email VARCHAR(190) NULL,
      phone VARCHAR(30) NULL,
      password_hash VARCHAR(255) NULL,
      gender VARCHAR(20) NULL,
      birth_date DATE NULL,
      loyalty_points INT NOT NULL DEFAULT 0,
      loyalty_remainder INT NOT NULL DEFAULT 0,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB
  ");

  $db->exec("
    CREATE TABLE IF NOT EXISTS orders (
      id INT AUTO_INCREMENT PRIMARY KEY,
      order_code VARCHAR(40) NOT NULL,
      customer_id INT NOT NULL,
      status ENUM('pending','processing','completed','cancelled') NOT NULL DEFAULT 'pending',
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      completed_at TIMESTAMP NULL DEFAULT NULL,
      KEY idx_status (status),
      FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
    ) ENGINE=InnoDB
  ");

  $db->exec("
    CREATE TABLE IF NOT EXISTS order_items (
      id INT AUTO_INCREMENT PRIMARY KEY,
      order_id INT NOT NULL,
      product_id INT NOT NULL,
      qty INT NOT NULL DEFAULT 1,
      price_each DECIMAL(15,2) NOT NULL DEFAULT 0,
      subtotal DECIMAL(15,2) NOT NULL DEFAULT 0,
      FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
      FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
    ) ENGINE=InnoDB
  ");

  $db->exec("
    CREATE TABLE IF NOT EXISTS customer_sessions (
      id INT AUTO_INCREMENT PRIMARY KEY,
      customer_id INT NOT NULL,
      token_hash CHAR(64) NOT NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      last_used_at TIMESTAMP NULL DEFAULT NULL,
      expires_at TIMESTAMP NULL DEFAULT NULL,
      KEY idx_token_hash (token_hash),
      KEY idx_customer_id (customer_id),
      FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
    ) ENGINE=InnoDB
  ");

  $stmt = $db->prepare("INSERT INTO settings (`key`,`value`) VALUES (?,?) ON DUPLICATE KEY UPDATE `value`=`value`");
  $stmt->execute(['recaptcha_site_key', '']);
  $stmt->execute(['recaptcha_secret_key', '']);
  $stmt->execute(['loyalty_point_value', '0']);
  $stmt->execute(['loyalty_remainder_mode', 'discard']);
  $stmt->execute(['landing_order_enabled', '1']);
}

function adena_setup_payment_methods(PDO $db): void {
  $db->exec("
    CREATE TABLE IF NOT EXISTS payment_methods (
      id INT AUTO_INCREMENT PRIMARY KEY,
      code VARCHAR(50) NOT NULL UNIQUE,
      name VARCHAR(100) NOT NULL,
      is_system TINYINT(1) NOT NULL DEFAULT 0,
      is_active TINYINT(1) NOT NULL DEFAULT 1,
      sort_order INT NOT NULL DEFAULT 0,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  ");
  $db->exec("
    INSERT IGNORE INTO payment_methods (code, name, is_system, is_active, sort_order) VALUES
      ('cash', 'Tunai', 1, 1, 1),
      ('qris', 'QRIS', 1, 1, 2),
      ('edc', 'EDC', 1, 1, 3),
      ('transfer', 'Transfer', 1, 1, 4),
      ('credit_card', 'Kartu Kredit', 1, 1, 5)
  ");
}
