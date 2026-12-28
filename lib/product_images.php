<?php

const PRODUCT_IMAGE_SIZES = [64, 128, 320, 640];
const PRODUCT_IMAGE_MAX_BYTES = 2 * 1024 * 1024;

function product_image_original(string $path): ?string {
  $localPath = str_replace('\\', '/', $path);
  if (preg_match('~^/?(?:private_uploads|privateuploads)/[a-z0-9_-]+/images/([^/]+)$~iD', $localPath, $matches)) {
    $localPath = $matches[1];
  }
  if (!preg_match('~^(?:(?:uploads|assets/uploads)/)?[a-z0-9_. -]+\.(?:jpe?g|png)$~iD', $localPath)) return null;
  require_once __DIR__ . '/../config/upload.php';
  $dirs = str_contains($localPath, '/') ? [dirname(__DIR__) . '/' . dirname($localPath)] : adena_upload_directories('image');
  foreach ($dirs as $dir) {
    $root = realpath($dir);
    $file = realpath($dir . '/' . basename($localPath));
    if ($root && $file && dirname($file) === $root && is_file($file) && is_readable($file)) return $file;
  }
  return null;
}

function product_image_directory(): string {
  require_once __DIR__ . '/../config/upload.php';
  return UPLOAD_BASE . 'product-variants/';
}

function product_image_manifest_path(string $path): string {
  return product_image_directory() . hash('sha256', $path) . '.json';
}

function product_image_manifest(string $path): array {
  $file = product_image_manifest_path($path);
  clearstatcache(true, $file);
  return is_file($file) ? (json_decode((string)@file_get_contents($file), true) ?: []) : [];
}

function product_image_public_directory(): string {
  return dirname(__DIR__) . '/assets/product-thumbnails/';
}

function product_image_atomic(string $destination, string $bytes, int $mode = 0640): void {
  $temporary = dirname($destination) . '/.tmp-' . bin2hex(random_bytes(12));
  try {
    if (@file_put_contents($temporary, $bytes) !== strlen($bytes)
        || !@chmod($temporary, $mode) || !@rename($temporary, $destination)) {
      throw new RuntimeException('Gagal memublikasikan file gambar.');
    }
  } finally {
    if (is_file($temporary)) @unlink($temporary);
  }
}

function product_image_validate(string $file, ?string $raw = null): array {
  $bytes = $raw === null ? @filesize($file) : strlen($raw);
  if (!$bytes || $bytes > PRODUCT_IMAGE_MAX_BYTES) throw new RuntimeException('Batas ukuran foto 2 MiB.');
  $detector = new finfo(FILEINFO_MIME_TYPE);
  $info = $raw === null ? @getimagesize($file) : @getimagesizefromstring($raw);
  $mime = $raw === null ? $detector->file($file) : $detector->buffer($raw);
  if (!$info || !in_array($mime, ['image/jpeg', 'image/png'], true) || $info['mime'] !== $mime) {
    throw new RuntimeException('Foto JPEG/PNG tidak valid.');
  }
  [$width, $height] = $info;
  $pixels = $width * $height;
  $memory = trim((string)ini_get('memory_limit'));
  $unit = strtolower(substr($memory, -1));
  $limit = (int)$memory * (['k' => 1024, 'm' => 1048576, 'g' => 1073741824][$unit] ?? 1);
  if ($width < 1 || $height < 1 || $width > 6000 || $height > 6000 || $pixels > 12000000
      || ($limit > 0 && memory_get_usage(true) + $pixels * 12 + 12 * 1024 * 1024 > $limit)) {
    throw new RuntimeException('Dimensi foto melebihi batas pemrosesan.');
  }
  return $info;
}

function product_image_orient(GdImage $image, string $file, int $type): GdImage {
  if ($type !== IMAGETYPE_JPEG) return $image;
  if (!function_exists('exif_read_data')) throw new RuntimeException('Ekstensi EXIF diperlukan untuk foto JPEG.');
  $orientation = (int)(@exif_read_data($file)['Orientation'] ?? 1);
  if (in_array($orientation, [2, 4, 5, 7], true)) {
    imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
  }
  $angle = match ($orientation) { 3 => 180, 5, 8 => 90, 6, 7 => -90, default => 0 };
  if (!$angle) return $image;
  $rotated = imagerotate($image, $angle, 0);
  if (!$rotated) throw new RuntimeException('Orientasi foto gagal diproses.');
  return $rotated;
}

function product_image_generate(string $path, string $file): array {
  if (!function_exists('imagecreatefromstring')) throw new RuntimeException('Ekstensi GD diperlukan untuk foto produk.');
  $raw = file_get_contents($file, false, null, 0, PRODUCT_IMAGE_MAX_BYTES + 1);
  if ($raw === false || strlen($raw) > PRODUCT_IMAGE_MAX_BYTES) throw new RuntimeException('Foto tidak dapat dibaca.');
  $info = product_image_validate($file, $raw);
  $source = hash('sha256', $raw);
  $dir = product_image_directory();
  if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('Direktori varian tidak tersedia.');
  $lock = fopen($dir . 'generate.lock', 'c');
  if (!$lock) throw new RuntimeException('Lock varian tidak tersedia.');
  try {
    if (!flock($lock, LOCK_EX)) throw new RuntimeException('Lock varian gagal.');
    $profile = 'v2-' . (function_exists('imagewebp') ? 'webp' : 'legacy');
    $cached = $dir . $profile . '-' . $source . '.json';
    $manifest = is_file($cached) ? json_decode((string)file_get_contents($cached), true) : null;
    if (!$manifest || array_filter($manifest['files'], static fn($name) => !is_file($dir . $name))) {
      set_error_handler(static function (): never {
        throw new RuntimeException('Foto rusak.');
      });
      try {
        $image = imagecreatefromstring($raw);
      } finally {
        restore_error_handler();
      }
      if (!$image) throw new RuntimeException('Foto rusak.');
      $image = product_image_orient($image, $file, $info[2]);
      $width = imagesx($image);
      $height = imagesy($image);
      $alpha = $info[2] === IMAGETYPE_PNG;
      $files = [];
      foreach (PRODUCT_IMAGE_SIZES as $size) {
        $scale = min(1, $size / max($width, $height));
        $w = max(1, (int)round($width * $scale));
        $h = max(1, (int)round($height * $scale));
        $variant = imagecreatetruecolor($w, $h);
        imagealphablending($variant, false);
        imagesavealpha($variant, true);
        imagecopyresampled($variant, $image, 0, 0, 0, 0, $w, $h, $width, $height);
        $formats = [$alpha ? 'png' : 'jpg'];
        if (function_exists('imagewebp')) $formats[] = 'webp';
        foreach ($formats as $format) {
          ob_start();
          try {
            $ok = match ($format) {
              'webp' => imagewebp($variant, null, 82),
              'png' => imagepng($variant, null, 6),
              'jpg' => imagejpeg($variant, null, 85),
            };
            $encoded = ob_get_contents();
          } finally {
            ob_end_clean();
          }
          if (!$ok || !$encoded) throw new RuntimeException('Enkode foto produk gagal.');
          $name = hash('sha256', $source . $encoded) . "-$size.$format";
          if (!is_file($dir . $name)) product_image_atomic($dir . $name, $encoded);
          $files["$size.$format"] = $name;
        }
      }
      $manifest = ['source' => $source, 'files' => $files];
      product_image_atomic($cached, json_encode($manifest, JSON_THROW_ON_ERROR));
    }
    if (hash_file('sha256', $file) !== $source) throw new RuntimeException('Original berubah selama pemrosesan. Ulangi batch.');
    if (product_image_manifest($path) !== $manifest) {
      product_image_atomic(product_image_manifest_path($path), json_encode($manifest, JSON_THROW_ON_ERROR));
    }
    return $manifest;
  } finally {
    fclose($lock);
  }
}

function product_image_publish(string $path): void {
  if ($path === '') return;
  $manifest = product_image_manifest($path);
  foreach ($manifest['files'] ?? [] as $name) {
    if (!product_image_variant_name($name)) continue;
    $target = product_image_public_directory() . $name;
    if (is_file($target)) continue;
    $bytes = file_get_contents(product_image_directory() . $name);
    if ($bytes === false) throw new RuntimeException('Varian foto tidak tersedia.');
    product_image_atomic($target, $bytes, 0644);
  }
}

function product_image_publish_for_product(int $id, bool $strict = false): void {
  try {
    $query = db()->prepare("SELECT image_path FROM products WHERE id=? AND show_on_landing=1 AND NOT (product_type='raw_material' AND show_on_pos=1)");
    $query->execute([$id]);
    $path = $query->fetchColumn();
    if ($path) product_image_publish($path);
  } catch (Throwable $e) {
    if ($strict) throw $e;
    error_log('Publikasi varian produk ' . $id . ': ' . $e->getMessage());
  }
}

function product_image_pos_variant(string $path): ?string {
  if ($path === '') return null;
  $files = product_image_manifest($path)['files'] ?? [];
  foreach (['320.webp', '320.jpg', '320.png'] as $key) {
    $name = $files[$key] ?? '';
    if (product_image_variant_name($name) && is_file(product_image_directory() . $name)) return $name;
  }
  return null;
}

function product_image_variant_name(string $name): bool {
  return preg_match('/^[a-f0-9]{64}-(64|128|320|640)\.(jpg|png|webp)$/D', $name) === 1;
}

function product_image_markup(array $product, string $scope, int $size = 54, string $alt = ''): string {
  $path = (string)($product['image_path'] ?? '');
  $manifest = $path !== '' ? product_image_manifest($path) : [];
  $sizes = $size === 54 ? [64, 128] : [320, 640];
  $cssSize = $size === 54 ? '54px' : '(max-width: 600px) 50vw, 320px';
  $sources = [];
  foreach ($sizes as $width) {
    foreach (['jpg', 'png', 'webp'] as $format) {
      $name = $manifest['files']["$width.$format"] ?? '';
      if (!product_image_variant_name($name)) continue;
      if ($scope === 'public') {
        if (!is_file(product_image_public_directory() . $name)) continue;
        $url = base_url('assets/product-thumbnails/' . $name);
      } else {
        if (!is_file(product_image_directory() . $name)) continue;
        $url = base_url('api/media/catalog-thumbnail.php?' . http_build_query([
          'id' => (int)$product['id'], 'scope' => $scope, 'variant' => $name,
        ]));
      }
      $sources[$format][$width] = $url;
    }
  }
  $fallback = $sources['jpg'] ?? $sources['png'] ?? [];
  $src = reset($fallback) ?: ($scope === 'public' || $path === ''
    ? base_url('assets/product-placeholder.svg')
    : base_url('api/media/catalog-thumbnail.php?' . http_build_query(['id' => (int)$product['id'], 'scope' => $scope])));
  $srcset = static function (array $urls): string {
    $items = [];
    foreach ($urls as $width => $url) $items[] = $url . ' ' . $width . 'w';
    return e(implode(', ', $items));
  };
  $img = '<img' . ($size === 54 ? ' class="thumb"' : '') . ' src="' . e($src) . '" width="' . $size . '" height="' . $size
    . '" loading="lazy" decoding="async" alt="' . e($alt) . '"';
  if ($fallback) $img .= ' srcset="' . $srcset($fallback) . '" sizes="' . $cssSize . '"';
  $img .= '>';
  if (empty($sources['webp'])) return $img;
  return '<picture><source type="image/webp" srcset="' . $srcset($sources['webp']) . '" sizes="' . $cssSize . '">' . $img . '</picture>';
}

function product_image_send(string $file, string $mime, ?string $version = null): never {
  $version ??= hash_file('sha256', $file);
  if (!$version) {
    http_response_code(404);
    exit;
  }
  $etag = '"' . $version . '"';
  header('Content-Type: ' . $mime);
  header('X-Content-Type-Options: nosniff');
  header('Cache-Control: private, no-cache');
  header('ETag: ' . $etag);
  foreach (explode(',', $_SERVER['HTTP_IF_NONE_MATCH'] ?? '') as $tag) {
    $tag = trim($tag);
    if ($tag === '*' || $tag === $etag || $tag === 'W/' . $etag) {
      http_response_code(304);
      exit;
    }
  }
  header('Content-Length: ' . filesize($file));
  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') readfile($file);
  exit;
}
