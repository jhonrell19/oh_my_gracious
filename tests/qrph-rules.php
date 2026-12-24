<?php
declare(strict_types=1);
require_once __DIR__.'/../backend/qrph-rules.php';
$n=0;function checkQr(bool $ok,string $label): void {global $n;$n++;if(!$ok)throw new RuntimeException($label);}
checkQr(qrphReference(' ab-12 34 cd ')==='AB1234CD','reference normalization');
foreach(['abc','ab_12345','１２３４５６',str_repeat('A',41)] as $bad){$denied=false;try{qrphReference($bad);}catch(DomainException){$denied=true;}checkQr($denied,'bad reference');}
checkQr(qrphImageMime("\x89PNG\r\n\x1a\n".str_repeat('x',8))==='image/png','PNG signature');
checkQr(qrphImageMime("\xff\xd8\xff".str_repeat('x',12))==='image/jpeg','JPEG signature');
checkQr(qrphImageMime('RIFFxxxxWEBPxxxx')==='image/webp','WebP signature');
foreach(['<svg>'.str_repeat('x',20),str_repeat('x',2097153),'image.png'] as $bad){$denied=false;try{qrphImageMime($bad);}catch(DomainException){$denied=true;}checkQr($denied,'image rejected');}
checkQr(!qrphMayReview('user','submitted','confirm'),'customer cannot confirm');
checkQr(qrphMayReview('admin','submitted','confirm'),'staff confirm');
checkQr(qrphProviderReference('pay_AbCd123')==='PAYABCD123','provider ID canonicalization');
checkQr(qrphMayReview('super_admin','submitted','reject'),'owner reject');
checkQr(qrphMayReview('admin','confirmed','reverse'),'staff reverse');
checkQr(!qrphMayReview('admin','rejected','confirm'),'rejected terminal');
checkQr(!qrphMayReview('admin','reversed','confirm'),'reversed terminal');
checkQr(!qrphMayReview('admin','submitted','reverse'),'no skipped transition');
checkQr(qrphPaymentStatus('submit')==='To Pay','claim never paid');
checkQr(qrphPaymentStatus('reject')==='To Pay','reject never paid');
checkQr(qrphPaymentStatus('confirm')==='Paid','confirm paid');
checkQr(qrphPaymentStatus('reverse')==='To Pay','reverse unpaid');
checkQr(qrphNote(' Found payment ID 12345 ')==='Found payment ID 12345','note trimmed');
$claimCode=file_get_contents(__DIR__.'/../backend/qrph-claim.php');
checkQr(!preg_match('/UPDATE\s+(payments|bookings)/i',$claimCode),'customer endpoint cannot set financial status');
checkQr(str_contains($claimCode,'requireCustomer();qrphRequirePost();'),'customer endpoint guards');
$reviewCode=file_get_contents(__DIR__.'/../backend/qrph-review.php');
checkQr(str_contains($reviewCode,'qrphRequireStaff();qrphRequirePost();'),'review endpoint staff and CSRF guards');
require_once __DIR__.'/../backend/payment-integrity.php';
checkQr(paymentIsVerified(null,['booking_id'=>1,'status'=>'Paid','gateway'=>'manual','method'=>'Cash','verified_by'=>2]),'staff-recorded cash trusted');
checkQr(!paymentIsVerified(null,['booking_id'=>1,'status'=>'Paid','gateway'=>'manual','method'=>'Cash','verified_by'=>null]),'unverified cash refused');
checkQr(!paymentIsVerified(null,['booking_id'=>1,'status'=>'Paid','gateway'=>'manual','method'=>'QRPH_REVERSED','verified_by'=>2]),'reversed method refused');
checkQr(!paymentIsVerified(null,['booking_id'=>1,'status'=>'To Pay','gateway'=>'qrph_staff','method'=>'QRPH_VERIFIED']),'submitted report not paid');
// Pay to confirm: fixed-price, unpaid, manual/QR bookings are payable while Pending or Approved only.
require_once __DIR__.'/../backend/qrph-helper.php';
$pay=['status'=>'To Pay','gateway'=>'manual'];
checkQr(qrphEligible(['status'=>'Pending','amount_is_estimate'=>0],$pay),'pending booking payable');
checkQr(qrphEligible(['status'=>'Approved','amount_is_estimate'=>0],$pay),'approved booking payable');
foreach(['Cancelled','Rejected','Checked-in','Completed','No-show'] as $st)checkQr(!qrphEligible(['status'=>$st,'amount_is_estimate'=>0],$pay),$st.' booking not payable');
checkQr(qrphEligible(['status'=>'Pending','amount_is_estimate'=>1],$pay),'range-priced booking payable at its starting price');
checkQr(!qrphEligible(['status'=>'Pending','amount_is_estimate'=>0],['status'=>'Paid','gateway'=>'qrph_staff']),'paid booking not payable again');
checkQr(!qrphEligible(['status'=>'Pending','amount_is_estimate'=>0],['status'=>'Pending Online Payment','gateway'=>'paypal']),'booking with a PayPal payment in progress not payable by QR');
echo "PASS: $n QR Ph rules\n";
