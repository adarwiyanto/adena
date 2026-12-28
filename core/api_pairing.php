<?php
/** Automatic API Pairing Helper
 * Aman untuk XAMPP/hosting. Tidak mengubah POS Desktop maupun API web lain.
 */
require_once __DIR__ . '/db.php';
if (is_file(__DIR__ . '/functions.php')) require_once __DIR__ . '/functions.php';

define('PAIRING_DEFAULT_EXP_HOURS', 48);

function pairing_table_exists(string $table): bool {
  try { $st=db()->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?'); $st->execute([$table]); return (int)$st->fetchColumn()>0; } catch(Throwable $e){ return false; }
}
function pairing_column_exists(string $table,string $col): bool {
  try { $st=db()->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?'); $st->execute([$table,$col]); return (int)$st->fetchColumn()>0; } catch(Throwable $e){ return false; }
}
function ensure_api_pairing_schema(): void {
  require_once __DIR__ . '/schema_migrations.php';
  try {
    adena_require_schema(db(), '02a_04_api_support');
  } catch (RuntimeException $error) {
    pairing_err($error->getMessage(), 503);
  }
}
function pairing_json(array $data,int $code=200): void { http_response_code($code); header('Content-Type: application/json; charset=utf-8'); header('X-Content-Type-Options: nosniff'); echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }
function pairing_ok(array $data=[]): void { pairing_json(array_merge(['ok'=>true],$data)); }
function pairing_err(string $msg,int $code=400,array $extra=[]): void { pairing_json(array_merge(['ok'=>false,'message'=>$msg],$extra),$code); }
function pairing_input(): array { $raw=file_get_contents('php://input')?:''; $j=json_decode($raw,true); return is_array($j)?$j:($_POST?:[]); }
function pairing_bearer_token(): string { $h=$_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''; if($h==='' && function_exists('apache_request_headers')){ foreach(apache_request_headers() as $k=>$v){ if(strtolower((string)$k)==='authorization'){ $h=(string)$v; break; } } } return preg_match('/^Bearer\s+(.+)$/i',trim($h),$m)?trim($m[1]):''; }
function pairing_normalize_url(string $url): string { $url=trim($url); $url=preg_replace('~\s+~','',$url) ?: $url; if($url!=='' && !preg_match('~^https?://~i',$url)) $url='https://'.$url; return rtrim($url,'/'); }
function pairing_request_code(string $prefix='PAIR'): string { return $prefix.'-'.date('Ymd-His').'-'.strtoupper(bin2hex(random_bytes(3))); }
function pairing_secret(): string { return bin2hex(random_bytes(32)); }
function pairing_secret_key(): string {
  $cfg=app_config();
  $db=$cfg['db'] ?? [];
  $seed=($cfg['app']['base_url'] ?? '').'|'.($db['name'] ?? '').'|'.($db['pass'] ?? '');
  return hash('sha256',$seed,true);
}
function pairing_encrypt_secret(string $plain): string {
  if($plain==='') return '';
  if(!function_exists('openssl_encrypt')) pairing_err('OpenSSL dibutuhkan untuk menyimpan token API terenkripsi.',500);
  $iv=random_bytes(16);
  $cipher=openssl_encrypt($plain,'AES-256-CBC',pairing_secret_key(),OPENSSL_RAW_DATA,$iv);
  if($cipher===false) pairing_err('Gagal mengenkripsi token API.',500);
  return 'v1:'.base64_encode($iv.$cipher);
}
function pairing_decrypt_secret(?string $stored): string {
  $stored=(string)$stored;
  if($stored==='' || !str_starts_with($stored,'v1:') || !function_exists('openssl_decrypt')) return '';
  $raw=base64_decode(substr($stored,3),true);
  if(!is_string($raw) || strlen($raw)<=16) return '';
  $plain=openssl_decrypt(substr($raw,16),'AES-256-CBC',pairing_secret_key(),OPENSSL_RAW_DATA,substr($raw,0,16));
  return is_string($plain)?$plain:'';
}
function pairing_scope_for(string $requesterType,string $targetType=''): string {
  $r=strtolower($requesterType); $t=strtolower($targetType);
  if($r==='backoffice') return 'backoffice_backup';
  if($r==='dapur') return 'dapur_stock_sender';
  if($r==='adena_store' || $r==='toko' || $r==='store') return 'store_product_readonly';
  if($r==='web_external' || $r==='external') return 'web_readonly';
  return 'readonly';
}
function pairing_scope_allows(string $have,string $need): bool {
  if($have==='backoffice_backup' && in_array($need,['readonly','employees.read','users.view','backup.read','api.test','products.read','products.view','stocks.view','sales.view','kpi.read','purchases.read','expenses.read','payment_requests.read','financial.read'],true)) return true;
  if($need==='' || $need==='readonly') return true;
  if($have===$need) return true;
  if($have==='dapur_stock_sender' && in_array($need,['products.read','stock_transfer.write','dapur_stock_sender'],true)) return true;
  if($have==='store_product_readonly' && in_array($need,['products.read','categories.read','images.read','store_product_readonly'],true)) return true;
  if($have==='web_readonly' && in_array($need,['products.read','categories.read','images.read','web_readonly'],true)) return true;
  return false;
}
function pairing_auth(string $need='', bool $coalesceDashboardUse=false): array {
  ensure_api_pairing_schema(); $token=pairing_bearer_token(); if($token==='' || strlen($token)<20) pairing_err('Token pairing kosong/tidak valid.',401);
  $hash=hash('sha256',$token);
  $recent = 'last_used_at >= NOW() - INTERVAL 30 SECOND';
  $columns = $coalesceDashboardUse ? "*, ($recent) AS dashboard_use_recent" : '*';
  $st=db()->prepare("SELECT $columns FROM api_connections WHERE status='active' AND token_hash=? ORDER BY id DESC LIMIT 1"); $st->execute([$hash]); $row=$st->fetch(PDO::FETCH_ASSOC);
  if(!$row) pairing_err('Token pairing tidak dikenal.',401);
  if(!pairing_scope_allows((string)$row['access_scope'],$need)) pairing_err('Scope koneksi tidak mencukupi: '.$need,403);
  if (!$coalesceDashboardUse || empty($row['dashboard_use_recent'])) {
    $guard = $coalesceDashboardUse ? " AND (last_used_at IS NULL OR NOT ($recent))" : '';
    db()->prepare('UPDATE api_connections SET last_used_at=NOW() WHERE id=?' . $guard)->execute([(int)$row['id']]);
  }
  unset($row['dashboard_use_recent']);
  return $row;
}
function pairing_remote_json(string $baseUrl,string $path,array $payload=[],string $method='POST',string $token='',int $timeout=18): array {
  $url=pairing_normalize_url($baseUrl).'/'.ltrim($path,'/');
  if($method==='GET' && $payload) $url.=(str_contains($url,'?')?'&':'?').http_build_query($payload);
  $headers=['Accept: application/json','Content-Type: application/json','User-Agent: Adena-Pairing/1.0'];
  if($token!=='') $headers[]='Authorization: Bearer '.$token;
  $ch=curl_init($url);
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>$timeout,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_HTTPHEADER=>$headers,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>3]);
  if($method!=='GET'){ curl_setopt($ch,CURLOPT_CUSTOMREQUEST,$method); curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)); }
  $body=curl_exec($ch); $err=curl_error($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
  $json=is_string($body)?json_decode($body,true):null;
  if(!is_array($json)) $json=['ok'=>false,'message'=>$err!==''?$err:'Respons bukan JSON','raw'=>(string)$body];
  $json['_http_code']=$code; $json['_error']=$err; return $json;
}
function pairing_pending_count(): int { ensure_api_pairing_schema(); return (int)db()->query("SELECT COUNT(*) FROM api_pairing_requests WHERE direction='incoming' AND status='pending'")->fetchColumn(); }
function pairing_latest_notifications(int $limit=8): array { ensure_api_pairing_schema(); $st=db()->prepare("SELECT request_code,requester_name,requester_type,status,created_at,updated_at FROM api_pairing_requests WHERE direction='incoming' ORDER BY FIELD(status,'pending','approved','rejected'), id DESC LIMIT ?"); $st->bindValue(1,$limit,PDO::PARAM_INT); $st->execute(); return $st->fetchAll(PDO::FETCH_ASSOC) ?: []; }
