<?php
declare(strict_types=1);
require_once __DIR__.'/../backend/payment-validation.php';
$checks=0;
function expect(bool $ok,string $label): void { global $checks; $checks++; if (!$ok) throw new RuntimeException('FAIL: '.$label); }
expect(paymentChargeCentavos(450000)===(PAYMENT_TEST_CHARGE_CENTAVOS>0?min(PAYMENT_TEST_CHARGE_CENTAVOS,450000):450000),'test mode charges the flat amount');
expect(paymentChargeCentavos(0)===0,'nothing due stays nothing');
// PayMongo was removed (panel revision): no page, endpoint or key may come back by accident.
$root=dirname(__DIR__);
foreach(['webhooks/paymongo.php','backend/paymongo-helper.php','backend/create-paymongo-checkout.php'] as $f)expect(!is_file($root.'/'.$f),$f.' stays removed');
foreach(array_merge(glob($root.'/*.php'),glob($root.'/*.html'),glob($root.'/backend/*.php'),glob($root.'/webhooks/*.php'),glob($root.'/js/*.js')) as $f)expect(stripos((string)file_get_contents($f),'paymongo')===false,basename($f).' does not mention PayMongo');
// Customers pay online only.
expect(!str_contains((string)file_get_contents($root.'/booking.php'),'Pay at Salon'),'booking page has no Pay at Salon choice');
echo "PASS: $checks payment validation checks\n";
