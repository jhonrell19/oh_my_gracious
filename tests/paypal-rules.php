<?php
declare(strict_types=1);
require_once __DIR__.'/../backend/paypal-helper.php';
$n=0;function checkPp(bool $ok,string $label): void {global $n;$n++;if(!$ok)throw new RuntimeException($label);}
$row=['order_id'=>'ORDER12345','amount_centavos'=>2000];
$ok=fn(array $over=[],array $cap=[])=>array_replace_recursive(['id'=>'ORDER12345','status'=>'COMPLETED','purchase_units'=>[['custom_id'=>'OMG-BOOKING-7','payments'=>['captures'=>[array_replace(['id'=>'CAP9876543','status'=>'COMPLETED','amount'=>['currency_code'=>'PHP','value'=>'20.00']],$cap)]]]]],$over);
checkPp(paypalVerifyOrder($ok(),$row,7)===['CAP9876543',null],'valid capture accepted');
checkPp(paypalVerifyOrder($ok(),$row,8)[0]===null,'other booking rejected');
checkPp(paypalVerifyOrder($ok(['id'=>'OTHER99999']),$row,7)[0]===null,'other order rejected');
checkPp(paypalVerifyOrder($ok([],['amount'=>['currency_code'=>'PHP','value'=>'5.00']]),$row,7)[0]===null,'wrong amount rejected');
checkPp(paypalVerifyOrder($ok([],['amount'=>['currency_code'=>'USD','value'=>'20.00']]),$row,7)[0]===null,'wrong currency rejected');
checkPp(paypalVerifyOrder($ok([],['status'=>'PENDING']),$row,7)===[null,'pending'],'pending not paid');
checkPp(paypalVerifyOrder($ok([],['status'=>'DECLINED']),$row,7)[0]===null,'declined rejected');
checkPp(paypalVerifyOrder($ok(['status'=>'APPROVED']),$row,7)[0]===null,'uncaptured order rejected');
checkPp(paypalVerifyOrder(['id'=>'ORDER12345','status'=>'COMPLETED','purchase_units'=>[['custom_id'=>'OMG-BOOKING-7']]],$row,7)[0]===null,'missing capture rejected');
// Capture reply (short form): custom_id only on the capture, not on the purchase unit.
$short=['id'=>'ORDER12345','status'=>'COMPLETED','purchase_units'=>[['reference_id'=>'OMG-BOOKING-7','payments'=>['captures'=>[['id'=>'CAP12345','status'=>'COMPLETED','custom_id'=>'OMG-BOOKING-7','amount'=>['currency_code'=>'PHP','value'=>$row['amount_centavos']===2000?'20.00':paypalPeso((int)$row['amount_centavos'])]]]]]]];
checkPp(paypalVerifyOrder($short,$row,7)[0]==='CAP12345','capture custom_id accepted');
checkPp(paypalVerifyOrder($short,$row,8)[0]===null,'capture custom_id for another booking rejected');
checkPp(paypalPeso(2000)==='20.00'&&paypalPeso(59905)==='599.05'&&paypalPeso(5)==='0.05','peso format');
checkPp(paypalChargeCentavos(59900)===2000,'test charge is PHP 20 for PayPal');
checkPp(paypalChargeCentavos(1500)===1500,'test charge never above the real price');
putenv('PAYPAL_MODE=live');putenv('PAYPAL_LIVE_ENABLED=');checkPp(paypalMode()==='sandbox','live needs the second switch');
putenv('PAYPAL_LIVE_ENABLED=YES');checkPp(paypalMode()==='live','live with both switches');
putenv('PAYPAL_MODE=sandbox');checkPp(paypalMode()==='sandbox','sandbox default');
echo "PASS paypal rules ($n checks)\n";
