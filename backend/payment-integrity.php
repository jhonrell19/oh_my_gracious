<?php
declare(strict_types=1);
require_once __DIR__.'/qrph-helper.php';
require_once __DIR__.'/payment-validation.php';
/** Financial/release decisions never rely on a customer's report or status alone. */
function paymentIsVerified($conn,array $p,bool $allowSandbox=false): bool {
 if(($p['status']??'')!=='Paid')return false;
 $id=(int)$p['booking_id'];$gateway=(string)($p['gateway']??'');
 if($gateway==='manual')return in_array($p['method']??'',['Cash','Pay at Salon'],true)&&(int)($p['verified_by']??0)>0;
 if($gateway==='qrph_staff')return ($p['method']??'')==='QRPH_VERIFIED'&&qrphTablesReady($conn)&&(bool)facultyQuery($conn,"SELECT id FROM payment_claim WHERE order_id=? AND status='confirmed' AND provider_reference=? AND amount_cents IN (?,?)",[$id,(string)($p['reference_number']??''),(int)round((float)$p['amount']*100),paymentChargeCentavos((int)round((float)$p['amount']*100))]);
 if($gateway==='paymongo'){
  $mode=paymentMode($conn,$id,$gateway);
  if($mode!=='live'&&!($allowSandbox&&$mode==='test'))return false;
  return (bool)facultyQuery($conn,'SELECT event_key FROM payment_webhook_events WHERE booking_id=? AND payment_id=? AND amount_centavos IN (?,?)',[$id,(string)($p['reference_number']??''),(int)round((float)$p['amount']*100),paymentChargeCentavos((int)round((float)$p['amount']*100))]);
 }
 if($gateway==='paypal'){
  if(!omgTableExists($conn,'paypal_orders'))return false;
  $o=facultyQuery($conn,"SELECT mode,amount_centavos FROM paypal_orders WHERE booking_id=? AND status='COMPLETED' AND capture_id=?",[$id,(string)($p['reference_number']??'')]);
  if(!$o)return false;
  $o=$o[0];
  if($o['mode']!=='live'&&!$allowSandbox)return false;
  $due=(int)round((float)$p['amount']*100);
  // Test charges: the current PayPal test amount (PHP 10), and PHP 20 for orders paid before it changed.
  $test=fn(int $c)=>max(paymentChargeCentavos($due),min($due,$c));
  return in_array((int)$o['amount_centavos'],[$due,paymentChargeCentavos($due),$test(max(100,(int)env('PAYPAL_TEST_CHARGE_CENTAVOS','1000'))),$test(2000)],true);
 }
 return false;
}
