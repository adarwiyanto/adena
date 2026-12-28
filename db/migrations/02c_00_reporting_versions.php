<?php

return static function (PDO $pdo): void {
  $pdo->exec('CREATE TABLE IF NOT EXISTS reporting_versions (
    stream VARCHAR(16) PRIMARY KEY,
    generation CHAR(36) NOT NULL,
    revision BIGINT UNSIGNED NOT NULL DEFAULT 0
  ) ENGINE=InnoDB');
  $pdo->exec("INSERT IGNORE INTO reporting_versions(stream,generation)
    VALUES ('sales',UUID()),('products',UUID())");

  $engine = $pdo->prepare('SELECT ENGINE FROM information_schema.TABLES
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
  foreach (['sales'=>'sales','products'=>'products','sales_returns'=>'sales',
            'sales_return_items'=>'sales','sale_cancellations'=>'sales'] as $table=>$stream) {
    $engine->execute([$table]);
    $storage = $engine->fetchColumn();
    $engine->closeCursor();
    if ($storage === false && $table !== $stream) continue;
    if ($storage !== 'InnoDB') throw new RuntimeException("Skema $table membutuhkan InnoDB.");
    foreach (['INSERT','UPDATE','DELETE'] as $event) {
      $trigger = 'report_version_'.$table.'_'.strtolower($event);
      adena_migration_add($pdo, "CREATE TRIGGER $trigger AFTER $event ON $table FOR EACH ROW
        UPDATE reporting_versions SET revision=revision+1 WHERE stream='$stream'", 1359);
    }
  }
};
