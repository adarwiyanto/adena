<?php
require_once __DIR__ . '/../../core/api_pairing.php';
pairing_auth('products.read');
try {
  $pdo=db();
  $columns=['id','name','category','price','image_path','updated_at'];
  foreach(['sku','barcode','is_active','show_on_pos','product_type'] as $c) if(pairing_column_exists('products',$c)) $columns[]=$c;
  $fields=implode(',', $columns);
  if(!isset($_GET['paged'])) {
    $rows=$pdo->query("SELECT $fields FROM products ORDER BY id DESC LIMIT 1000")->fetchAll(PDO::FETCH_ASSOC);
    pairing_ok(['data'=>$rows,'count'=>count($rows)]);exit;
  }
  $limit=max(1,min(1000,(int)($_GET['limit']??500)));
  $after=max(0,(int)($_GET['after_id']??0));
  $max=isset($_GET['max_id'])?max(0,(int)$_GET['max_id']):(int)$pdo->query('SELECT COALESCE(MAX(id),0) FROM products')->fetchColumn();
  $st=$pdo->prepare('SELECT COUNT(*) FROM products WHERE id<=?');$st->execute([$max]);$total=(int)$st->fetchColumn();
  $st=$pdo->prepare("SELECT $fields FROM products WHERE id>? AND id<=? ORDER BY id ASC LIMIT ".($limit+1));$st->execute([$after,$max]);$rows=$st->fetchAll(PDO::FETCH_ASSOC);
  $more=count($rows)>$limit;if($more)array_pop($rows);
  pairing_ok(['data'=>$rows,'count'=>count($rows),'pagination'=>['total'=>$total,'max_id'=>$max,'next_after_id'=>$rows?(int)end($rows)['id']:$after,'has_more'=>$more]]);
} catch(Throwable $e){error_log('Backoffice products: '.$e->getMessage());pairing_err('Gagal membaca master produk.',500);}
