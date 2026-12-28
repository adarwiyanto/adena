<?php
if (PHP_SAPI !== 'cli') {
  http_response_code(404);
  exit;
}
require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../lib/product_images.php';

$options = getopt('', ['apply', 'after-id:', 'limit:']);
$after = filter_var($options['after-id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
$limit = filter_var($options['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
if ($after === false || $limit === false || empty(getenv('ADENA_CONFIG_FILE'))) {
  fwrite(STDERR, "Gunakan ADENA_CONFIG_FILE eksplisit dan php db/backfill_product_images.php [--after-id=0] [--limit=50] [--apply]\n");
  exit(2);
}
$apply = isset($options['apply']);
$query = db()->prepare("SELECT id, image_path, show_on_landing FROM products
  WHERE id>? AND image_path IS NOT NULL AND image_path<>'' ORDER BY id LIMIT $limit");
$query->execute([$after]);
$rows = $query->fetchAll();
$errors = 0;
foreach ($rows as $row) {
  $after = (int)$row['id'];
  try {
    $path = $row['image_path'];
    $file = product_image_original($path);
    if (!$file) throw new RuntimeException('Original lokal tidak ditemukan.');
    if ($apply) {
      product_image_generate($path, $file);
      product_image_publish_for_product($after, true);
    } else {
      product_image_validate($file);
    }
    echo "$after " . ($apply ? 'processed' : 'eligible') . PHP_EOL;
  } catch (Throwable $e) {
    $errors++;
    echo "$after failed " . $e->getMessage() . PHP_EOL;
  }
}
echo json_encode(['after_id' => $after, 'processed' => count($rows), 'failed' => $errors, 'apply' => $apply]) . PHP_EOL;
exit($errors ? 1 : 0);
