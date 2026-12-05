<?php
require_once __DIR__.'/../../core/api_pairing.php';
require_once __DIR__.'/../../core/store_accounting.php';
pairing_auth('readonly');
$month=(string)($_GET['month']??date('Y-m'));
if(!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/',$month)) pairing_err('Periode tidak valid.',400);
try {
 $end=date('Y-m-d',strtotime($month.'-01 +1 month'));$rows=[];
 $m=store_acc_sales_metrics($month.'-01',$end);$counts=[];
 foreach($m['details'] as $event)if($event['event_type']==='sale'){$d=substr($event['event_at'],0,10);$counts[$d]=($counts[$d]??0)+1;}
 for($d=$month.'-01';$d<$end;$d=date('Y-m-d',strtotime($d.' +1 day'))){
  $rows[]=['date'=>$d,'net_sales'=>(float)($m['daily'][$d]??0),'transactions'=>(int)($counts[$d]??0)];
 }
 pairing_ok(['data'=>['month'=>$month,'rows'=>$rows,'products'=>$m['products'],'net_sales'=>$m['net_sales']]]);
} catch(Throwable $e){error_log('Payroll daily: '.$e->getMessage());pairing_err('Omset harian gagal dibaca.',500);}
