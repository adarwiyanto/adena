<?php
require_once __DIR__.'/../../core/api_pairing.php';
require_once __DIR__.'/../../core/store_accounting.php';
pairing_auth('readonly');
$start=trim((string)($_GET['start_date']??date('Y-m-01')));$end=trim((string)($_GET['end_date']??date('Y-m-d')));if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$start))$start=date('Y-m-01');if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$end))$end=date('Y-m-d');if($end<$start){$t=$start;$start=$end;$end=$t;}$endEx=date('Y-m-d',strtotime($end.' +1 day'));$limit=max(1,min(500,(int)($_GET['limit']??200)));
$metrics=store_acc_sales_metrics($start,$endEx);
$offset=isset($_GET['paged'])?max(0,(int)($_GET['offset']??0)):0;
$rows=[];foreach(array_slice($metrics['_transactions']??[],$offset,$limit) as $tx){$items=[];foreach($tx['rows']??[] as $line)$items[]=['product_id'=>(int)($line['product_id']??0),'product_name'=>(string)($line['product_name']??''),'qty'=>(float)($line['qty']??0),'price'=>(float)($line['price_each']??0),'net'=>(float)($line['_line_net']??$line['total']??0)];$first=$tx['rows'][0]??[];$rows[]=['transaction_no'=>(string)($first['transaction_code']??$tx['key']??''),'date'=>(string)($tx['sold_at']??''),'customer'=>(string)($first['customer_name']??''),'guide'=>(string)($first['guide_name']??''),'payment_method'=>(string)($tx['payment_method']??''),'payment_bank'=>(string)($tx['payment_bank']??''),'gross'=>(float)($tx['gross']??0),'discount'=>(float)(($tx['item_discount']??0)+($tx['transaction_discount']??0)),'total'=>(float)($tx['net_before_return']??0),'status'=>'active','items'=>$items];}
$payload=['start_date'=>$start,'end_date'=>$end,'summary'=>['transactions'=>(int)$metrics['transactions'],'gross'=>(float)$metrics['gross_sales'],'discount'=>(float)$metrics['discount_total'],'net_sales'=>(float)$metrics['net_sales']],'rows'=>$rows];
if(isset($_GET['paged']))$payload['pagination']=['offset'=>$offset,'total'=>count($metrics['_transactions']??[]),'has_more'=>$offset+count($rows)<count($metrics['_transactions']??[])];
pairing_ok(['data'=>$payload]);
