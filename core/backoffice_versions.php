<?php

function adena_bo_report_snapshot(PDO $pdo): void {
  $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
  $pdo->beginTransaction();
}

function adena_bo_report_version(PDO $pdo, string $stream): array {
  try {
    $ready = $pdo->query("SELECT 1 FROM schema_migrations WHERE version='02c_00_reporting_versions'");
    if ($ready->fetchColumn()) {
      $stmt = $pdo->prepare("SELECT CONCAT(generation,':',revision) FROM reporting_versions WHERE stream=?");
      $stmt->execute([$stream]);
      $version = $stmt->fetchColumn();
      if (is_string($version)) return ['version_status'=>'ok','data_version'=>$version,'version_scope'=>$stream];
    }
  } catch (PDOException $e) {
    if (($e->errorInfo[0] ?? '') !== '42S02') throw $e;
  }
  return ['version_status'=>'missing','data_version'=>null,'version_scope'=>$stream];
}
