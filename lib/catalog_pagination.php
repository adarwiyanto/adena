<?php

function catalog_page(string $where, string $order): array {
  $size = 24;
  $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
  if ($page > 1) {
    $count = (int)db()->query("SELECT COUNT(*) FROM products $where")->fetchColumn();
    $page = min($page, max(1, (int)ceil($count / $size)));
  }
  $offset = ($page - 1) * $size;
  $limit = $size + 1;
  $rows = db()->query("SELECT * FROM products $where ORDER BY $order LIMIT $limit OFFSET $offset")->fetchAll();
  return [array_slice($rows, 0, $size), $page, count($rows) > $size];
}

function catalog_page_links(string $path, int $page, bool $hasNext): void {
  if ($page === 1 && !$hasNext) return;
  echo '<nav class="row" aria-label="Halaman produk">';
  if ($page > 1) echo '<a class="btn" href="' . e(base_url($path . '?page=' . ($page - 1))) . '">Sebelumnya</a> ';
  echo '<span aria-current="page">Halaman ' . $page . '</span>';
  if ($hasNext) echo ' <a class="btn" href="' . e(base_url($path . '?page=' . ($page + 1))) . '">Berikutnya</a>';
  echo '</nav>';
}
