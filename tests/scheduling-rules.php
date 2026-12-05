<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Manila');
require_once __DIR__.'/../backend/booking-schedule-rules.php';
function expectSame($actual,$expected,$label){if($actual!==$expected)throw new RuntimeException($label.' EXPECTED '.var_export($expected,true).' RECEIVED '.var_export($actual,true));}
$hours=['09:00:00','10:00:00','11:00:00','13:00:00','14:00:00','15:00:00','16:00:00','17:00:00','18:00:00','19:00:00'];
expectSame(coveredTimesForDuration($hours,'10:00',30),['10:00:00'],'short service');
expectSame(coveredTimesForDuration($hours,'09:00',120),['09:00:00','10:00:00'],'two hour service');
expectSame(coveredTimesForDuration($hours,'10:00',90),['10:00:00','11:00:00'],'90 minute service');
expectSame(coveredTimesForDuration($hours,'11:00',120),[],'lunch gap rejected');
expectSame(coveredTimesForDuration($hours,'19:00',120),[],'closing time protected');
expectSame(coveredTimesForDuration($hours,'19:00',45),['19:00:00'],'last short service');
expectSame(coveredTimesForDuration($hours,'19:30',45),[],'non-template time rejected');
$booking=['booking_date'=>'2026-11-22','booking_time'=>'15:00:00','status'=>'Approved','payment_status'=>'To Pay'];
$start=strtotime('2026-11-22 15:00:00');
expectSame(allowedCustomerCancellation($booking,15,$start-16*60),true,'before 15min cutoff');
expectSame(allowedCustomerCancellation($booking,15,$start-15*60),false,'at cutoff');
expectSame(allowedCustomerCancellation($booking,0,$start-1),true,'zero cutoff one second before');
expectSame(allowedCustomerCancellation($booking,0,$start),false,'ongoing blocked');
expectSame(allowedCustomerCancellation(array_merge($booking,['status'=>'Checked-in']),15,$start-7200),false,'check-in protected');
expectSame(allowedCustomerCancellation(array_merge($booking,['payment_status'=>'Paid']),15,$start-7200),false,'paid protected');
expectSame(allowedCustomerCancellation(array_merge($booking,['payment_status'=>'Pending Online Payment']),15,$start-7200),false,'checkout pending protected');
expectSame(customerBookingLimitError(0,0),null,'first booking allowed');
expectSame(customerBookingLimitError(2,4),null,'under both caps allowed');
expectSame(customerBookingLimitError(3,3)!==null,true,'pending cap enforced');
expectSame(customerBookingLimitError(0,5)!==null,true,'upcoming cap enforced');
echo 'PASS: 17 scheduling / cancellation rules'.PHP_EOL;
