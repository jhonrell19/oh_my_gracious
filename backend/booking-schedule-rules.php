<?php
declare(strict_types=1);
/** Pure duration/guardrail functions, independently testable without database. */
function coveredTimesForDuration(array $activeSlots,string $start,int $durationMinutes,int $intervalMinutes=60): array
{
    if (!preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/',trim($start),$m)) return [];
    $h=(int)$m[1];$minute=(int)$m[2];
    if($h>23||$minute>59||$intervalMinutes<15||$intervalMinutes>120)return [];
    $blockCount=max(1,(int)ceil(max(1,$durationMinutes)/$intervalMinutes));
    if($blockCount>24)return [];
    $active=[];
    foreach($activeSlots as $slot)$active[substr((string)$slot,0,5)]=true;
    $times=[];$startMinute=$h*60+$minute;
    for($i=0;$i<$blockCount;$i++){
        $target=$startMinute+$i*$intervalMinutes;
        if($target>=1440)return [];
        $time=sprintf('%02d:%02d',intdiv($target,60),$target%60);
        if(!isset($active[$time]))return [];
        $times[]=$time.':00';
    }
    return $times;
}
function allowedCustomerCancellation(array $booking,int $cutoffMinutes,int $now): bool
{
    if(!in_array((string)($booking['status']??''),['Pending','Approved'],true))return false;
    if(!in_array((string)($booking['payment_status']??''),['To Pay'],true))return false;
    $start=strtotime((string)($booking['booking_date']??'').' '.(string)($booking['booking_time']??''));
    return $start!==false && $now < $start-max(0,$cutoffMinutes)*60;
}
