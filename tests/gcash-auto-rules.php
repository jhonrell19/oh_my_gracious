<?php
declare(strict_types=1);
require __DIR__.'/../backend/qrph-rules.php';
$n=0;function ok(bool $c,string $m){global $n;if(!$c){fwrite(STDERR,"FAIL: $m\n");exit(1);}$n++;}
$g=gcashParseReceived('You have received PHP 1.00 of GCash from JU*N D. 09171234567. Your new balance is PHP 2,501.00. Ref. No. 1013 456 789012. Go to GCash app.');
ok($g===['amount_cents'=>100,'reference'=>'1013456789012'],'GCash receive text');
ok(gcashParseReceived('You have received PHP 1,250.50 via QR Ph from BDO. Ref No: 123456789')['amount_cents']===125050,'comma amount');
ok(gcashParseReceived('You have sent PHP 1.00 to JUAN. Ref. No. 1013456789012')===null,'sent text ignored');
ok(gcashParseReceived('Your OTP is 123456. Do not share.')===null,'OTP ignored');
ok(gcashParseReceived('You have received PHP 1.00')===null,'no reference');
ok(gcashReferencesMatch('1013 456 789012','1013456789012'),'spaces');
ok(gcashReferencesMatch('456789012','1013456789012'),'ending digits (9+)');
ok(!gcashReferencesMatch('9012','1013456789012'),'too short');
ok(!gcashReferencesMatch('1013456789013','1013456789012'),'different');
ok(gcashTrustedSender('GCash')&&gcashTrustedSender('gcash')&&!gcashTrustedSender('09171234567')&&!gcashTrustedSender('GCash-Promo'),'sender');
$sec=str_repeat('s',24);$raw='{"a":1}';$t=1700000000;$h='t='.$t.',v1='.hash_hmac('sha256',$t.'.'.$raw,$sec);
ok(textbeeSignatureValid($raw,$h,$sec,$t+10),'valid signature');
ok(!textbeeSignatureValid($raw.' ',$h,$sec,$t+10),'tampered body');
ok(!textbeeSignatureValid($raw,$h,$sec,$t+400),'stale');
ok(!textbeeSignatureValid($raw,$h,'short',$t),'weak secret');
echo "PASS: $n GCash auto-confirm rules\n";
