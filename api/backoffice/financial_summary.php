<?php
require_once __DIR__ . '/../../core/api_pairing.php';
require_once __DIR__ . '/../../core/store_kpi_finance.php';
require_once __DIR__ . '/../../core/revenue_periods.php';
require_once __DIR__ . '/../../core/backoffice_versions.php';
pairing_auth('financial.read');
$month = $_GET['month'] ?? adena_revenue_now()->format('Y-m');
try {
  $period = adena_revenue_period('legacy_month', $month);
} catch (InvalidArgumentException $e) {
  $period = adena_revenue_period('current_month');
  $month = $period['start']->format('Y-m');
}
$start = $period['start']->format('Y-m-d');
$end = $period['end']->format('Y-m-d');
$includeRows = (int)($_GET['include_rows'] ?? 1) === 1;
$data=['month'=>$month,'system'=>adena_store_identity(),'sales_revenue'=>0.0,'purchase_total'=>0.0,'purchase_external'=>0.0,'purchase_internal'=>0.0,'expense_total'=>0.0,'payment_request_pending'=>0.0,'payment_request_paid'=>0.0,'estimated_cash_profit'=>0.0,'purchases'=>[],'expenses'=>[],'payment_requests'=>[]];
try{
  adena_revenue_wib_session(db());
  adena_bo_report_snapshot(db());
  $data += adena_bo_report_version(db(), 'sales') + ['formula_version'=>'main_total_v1',
    'scope'=>['type'=>'store','branch_id'=>null], 'as_of'=>adena_revenue_now()->format(DATE_ATOM)];
  $data['sales_status'] = 'missing';
  if(adena_module_table_exists('sales')){$filter='';if(adena_module_column_exists('sales','return_reason'))$filter.=" AND (return_reason IS NULL OR return_reason='')";if(adena_module_column_exists('sales','is_active_revision'))$filter.=' AND COALESCE(is_active_revision,1)=1';if(adena_module_column_exists('sales','include_in_sales_report'))$filter.=' AND COALESCE(include_in_sales_report,1)=1';$st=db()->prepare("SELECT COALESCE(SUM(total),0) FROM sales WHERE sold_at>=? AND sold_at<? $filter");$st->execute([$start,$end]);$data['sales_revenue']=(float)$st->fetchColumn();$data['sales_status']='ok';}
  db()->commit();
  if(adena_module_table_exists('purchase_headers')){$st=db()->prepare("SELECT ph.id,ph.purchase_no,ph.purchase_date,ph.purchase_type,ph.status,ph.grand_total,ph.notes,s.supplier_name FROM purchase_headers ph LEFT JOIN suppliers s ON s.id=ph.supplier_id WHERE ph.purchase_date>=? AND ph.purchase_date<? AND ph.status<>'cancelled' ORDER BY ph.id DESC");$st->execute([$start,$end]);while($r=$st->fetch(PDO::FETCH_ASSOC)){$amount=(float)$r['grand_total'];$internal=false;$notes=strtolower((string)($r['notes']??''));if(str_contains($notes,'dapur')||str_contains($notes,'internal transfer'))$internal=true;if(($r['status']??'')==='posted'){$data['purchase_total']+=$amount;if($internal)$data['purchase_internal']+=$amount;else$data['purchase_external']+=$amount;}if($includeRows)$data['purchases'][]=['external_id'=>(string)$r['id'],'transaction_no'=>$r['purchase_no'],'date'=>$r['purchase_date'],'supplier'=>$r['supplier_name']??'','purchase_type'=>$r['purchase_type']??'','status'=>$r['status'],'amount'=>$amount,'is_internal'=>$internal];}}
  if(adena_module_table_exists('expenses')){$st=db()->prepare("SELECT id,record_uuid,expense_no,expense_date,category_name_snapshot,title,status,amount,vendor_name FROM expenses WHERE expense_date>=? AND expense_date<? AND deleted_at IS NULL ORDER BY id DESC");$st->execute([$start,$end]);while($r=$st->fetch(PDO::FETCH_ASSOC)){if(in_array($r['status'],['approved','paid'],true))$data['expense_total']+=(float)$r['amount'];if($includeRows)$data['expenses'][]=['external_id'=>(string)$r['id'],'record_uuid'=>$r['record_uuid'],'transaction_no'=>$r['expense_no'],'date'=>$r['expense_date'],'category'=>$r['category_name_snapshot'],'description'=>$r['title'],'status'=>$r['status'],'amount'=>(float)$r['amount'],'vendor'=>$r['vendor_name']];}}
  if(adena_module_table_exists('payment_requests')){$st=db()->prepare("SELECT id,record_uuid,request_no,request_date,due_date,category_name_snapshot,title,status,amount,vendor_name FROM payment_requests WHERE request_date>=? AND request_date<? AND deleted_at IS NULL ORDER BY id DESC");$st->execute([$start,$end]);while($r=$st->fetch(PDO::FETCH_ASSOC)){if(in_array($r['status'],['draft','submitted','approved'],true))$data['payment_request_pending']+=(float)$r['amount'];if($r['status']==='paid')$data['payment_request_paid']+=(float)$r['amount'];if($includeRows)$data['payment_requests'][]=['external_id'=>(string)$r['id'],'record_uuid'=>$r['record_uuid'],'transaction_no'=>$r['request_no'],'date'=>$r['request_date'],'due_date'=>$r['due_date'],'category'=>$r['category_name_snapshot'],'description'=>$r['title'],'status'=>$r['status'],'amount'=>(float)$r['amount'],'vendor'=>$r['vendor_name']];}}
}catch(Throwable $e){pairing_err('Gagal membaca ringkasan keuangan toko: '.$e->getMessage(),500);}
$data['estimated_cash_profit']=$data['sales_revenue']-$data['purchase_external']-$data['expense_total'];
pairing_ok(['data'=>$data]);
