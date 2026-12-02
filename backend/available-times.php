<?php

declare(strict_types=1);
require_once __DIR__ . '/authorization.php';
require_once __DIR__ . '/booking-helper.php';
require_once __DIR__.'/faculty.php';
requireLogin();
if (!isCustomer() && !isRegularAdmin() && !isSuperAdmin()) jsonResponse('error','Access denied.',[],403);

$date=trim((string)($_GET['date']??''));
$idsRaw=(string)($_GET['service_ids']??'');
$ids=array_filter(explode(',',$idsRaw),fn($v)=>ctype_digit($v));
if(!$date||!validBookingDate($conn,$date)||!$ids)jsonResponse('error','Choose a valid date and at least one service.',[],422);
$services=loadServicesByIds($conn,$ids);
if(count($services)!==count(array_unique(array_map('intval',$ids))))jsonResponse('error','One or more selected services no longer exist.',[],422);
if(!selectedServicesAreBookable($services))jsonResponse('error','One or more selected services are temporarily unavailable.',[],409);
$rawQuantities=$_GET['service_quantities']??[];
$quantities=normalizeServiceQuantities($services,is_array($rawQuantities)?$rawQuantities:[]);
$totals=bookingTotals($services,$quantities);
$adminBookingId=(int)($_GET['booking_id']??0);
if($adminBookingId>0 && isRegularAdmin()) {
    $st=$conn->prepare('SELECT total_duration_minutes FROM bookings WHERE id=?');
    $st->bind_param('i',$adminBookingId);$st->execute();$existing=$st->get_result()->fetch_assoc();
    if(!$existing)jsonResponse('error','Appointment not found.',[],404);
    $totals['duration']=(int)$existing['total_duration_minutes'];
}
$times=candidateStartTimes($conn,$date,(int)$totals['duration']);
if(technicianSchedulingEnabled($conn)){
    $tech=(int)($_GET['technician_id']??0);
    if(!$tech&&$adminBookingId&&(isRegularAdmin()||isSuperAdmin()))$tech=assignedTechnician($conn,$adminBookingId);
    foreach($times as &$slot){if(!$tech||!technicianAvailable($conn,$tech,$date,$slot['value'],max(60,(int)$totals['duration']),$adminBookingId)){ $slot['available']=false;$slot['label'].=' — Technician unavailable'; }}unset($slot);
}
jsonResponse('success','Availability loaded.',[
    'times'=>$times,
    'total_amount'=>$totals['amount'],
    'estimated_duration'=>$totals['duration'],
    'duration_is_informational'=>false,
]);
