<?php
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/rbac.php';
require_once __DIR__ . '/../../lib/product_images.php';

start_secure_session();
$user = current_user();
$scope = $_GET['scope'] ?? '';
$allowed = $user && in_array($scope, ['produk', 'pos'], true)
  && (has_menu_access($user, $scope, 'view') || ($scope === 'produk' && has_menu_access($user, 'produk', 'edit')));
if (!$allowed) {
  http_response_code(403);
  header('Cache-Control: private, no-store');
  exit;
}
session_write_close();

$id = (int)($_GET['id'] ?? 0);
$sql = 'SELECT image_path FROM products WHERE id=?';
if ($scope === 'pos') $sql .= ' AND show_on_pos=1';
$stmt = db()->prepare($sql);
$stmt->execute([$id]);
$path = (string)$stmt->fetchColumn();
$name = (string)($_GET['variant'] ?? '');
if ($path !== '' && product_image_variant_name($name)
    && in_array($name, product_image_manifest($path)['files'] ?? [], true)) {
  $file = product_image_directory() . $name;
  if (is_file($file)) {
    $mime = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][pathinfo($name, PATHINFO_EXTENSION)];
    product_image_send($file, $mime, substr($name, 0, 64));
  }
}
if ($path !== '' && $name === '' && ($file = product_image_original($path))) {
  $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file);
  if (in_array($mime, ['image/jpeg', 'image/png'], true)) product_image_send($file, $mime);
}
header('Cache-Control: private, no-store');
header('Location: ' . base_url('assets/product-placeholder.svg'));
