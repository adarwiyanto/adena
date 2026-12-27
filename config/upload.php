<?php
require_once __DIR__ . '/../core/db.php';

function adena_upload_directories(string $type): array {
  $dirs = [$type === 'doc' ? UPLOAD_DOC : UPLOAD_IMG];
  if ($type !== 'doc' && defined('ADENA_LEGACY_UPLOAD_BASE') && ADENA_LEGACY_UPLOAD_BASE !== '') {
    $dirs[] = ADENA_LEGACY_UPLOAD_BASE . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR;
  }
  return $dirs;
}

if (!defined('UPLOAD_BASE')) {
  $envBase = getenv('ADENA_UPLOAD_BASE') ?: getenv('HOPE_UPLOAD_BASE');
  if (!$envBase && is_file(app_config_path())) {
    $envBase = app_config()['uploads']['base_path'] ?? '';
  }
  $localConfig = __DIR__ . '/../config.local.php';
  if (!$envBase && is_file($localConfig)) {
    require_once $localConfig;
    $envBase = getenv('HOPE_UPLOAD_BASE') ?: (defined('HOPE_UPLOAD_BASE') ? HOPE_UPLOAD_BASE : '');
  }

  $root = realpath(__DIR__ . '/..');
  $rootPath = str_replace('\\', '/', $root ?: dirname(__DIR__));
  if (PHP_OS_FAMILY === 'Windows') {
    $parent = 'C:/xampp';
  } elseif (preg_match('~^/home/([^/]+)/public_html(?:/.*)?$~', $rootPath, $matches)) {
    $parent = '/home/' . $matches[1];
  } else {
    $parent = dirname($rootPath);
  }
  $legacyBase = $parent . '/privateuploads/hope';
  $defaultBase = $parent . '/private_uploads/hope';
  $base = $envBase ?: (is_dir($legacyBase) && !is_dir($defaultBase) ? $legacyBase : $defaultBase);

  define('UPLOAD_BASE', rtrim($base, '/\\') . DIRECTORY_SEPARATOR);
  define('UPLOAD_IMG', UPLOAD_BASE . 'images' . DIRECTORY_SEPARATOR);
  define('UPLOAD_DOC', UPLOAD_BASE . 'docs' . DIRECTORY_SEPARATOR);
  define('ADENA_LEGACY_UPLOAD_BASE', is_dir($legacyBase) && realpath($base) !== realpath($legacyBase) ? $legacyBase : '');

  foreach ([UPLOAD_BASE, UPLOAD_IMG, UPLOAD_DOC] as $dir) {
    if (!is_dir($dir)) {
      @mkdir($dir, 0750, true);
    }
  }
}
