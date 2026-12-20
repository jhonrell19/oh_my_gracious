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
/**
 * Customers may cancel only within $windowMinutes after making the booking (panel revision: 15 minutes),
 * and never once the appointment has started or been checked in. Paid bookings may be cancelled in the
 * window; the payment is then flagged "Refund Required" for staff.
 */
function allowedCustomerCancellation(array $booking,int $windowMinutes,int $now): bool
{
    if(!in_array((string)($booking['status']??''),['Pending','Approved'],true))return false;
    if(!in_array((string)($booking['payment_status']??''),['To Pay','Pending Online Payment','Paid'],true))return false;
    $created=strtotime((string)($booking['created_at']??''));
    $start=strtotime((string)($booking['booking_date']??'').' '.(string)($booking['booking_time']??''));
    if($created===false||$start===false)return false;
    return $now < $created+max(0,$windowMinutes)*60 && $now < $start;
}
/** Unix time when the customer's cancel window closes (whichever comes first: window end or appointment start). */
function customerCancelUntil(array $booking,int $windowMinutes): int
{
    $created=strtotime((string)($booking['created_at']??''))?:0;
    $start=strtotime((string)($booking['booking_date']??'').' '.(string)($booking['booking_time']??''))?:0;
    return min($created+max(0,$windowMinutes)*60,$start);
}

/** Per-customer caps so one account cannot reserve the whole calendar. */
const OMG_MAX_PENDING_BOOKINGS_PER_CUSTOMER = 3;
const OMG_MAX_UPCOMING_BOOKINGS_PER_CUSTOMER = 5;
function customerBookingLimitError(int $upcomingPending, int $upcomingActive): ?string
{
    if ($upcomingPending >= OMG_MAX_PENDING_BOOKINGS_PER_CUSTOMER) {
        return 'You already have '.OMG_MAX_PENDING_BOOKINGS_PER_CUSTOMER.' bookings waiting for confirmation. Pay for or cancel one before booking again, or contact the salon.';
    }
    if ($upcomingActive >= OMG_MAX_UPCOMING_BOOKINGS_PER_CUSTOMER) {
        return 'You already have '.OMG_MAX_UPCOMING_BOOKINGS_PER_CUSTOMER.' upcoming bookings. Contact the salon to book more.';
    }
    return null;
}

/**
 * Late-arrival policy: a booking that has not been checked in by start + grace minutes is
 * closed automatically. Bookings with a payment in flight (PayMongo checkout or a QR claim
 * awaiting staff review) are left for staff, so no customer payment is stranded.
 * Returns the new status ('No-show' for approved bookings, 'Cancelled' for ones the salon
 * never confirmed) or null when nothing should happen.
 *
 * Never auto-cancels a PAID booking the salon never approved: the customer is not at fault,
 * and the no-refund policy would cost them their payment. Only acts within $windowHours of
 * becoming late, so turning the policy on never sweeps up old records; older ones stay for staff.
 */
const OMG_LATE_POLICY_WINDOW_HOURS = 24;
function lateBookingAutoStatus(array $booking, int $graceMinutes, int $now, bool $openPaymentClaim, int $windowHours = OMG_LATE_POLICY_WINDOW_HOURS): ?string
{
    if ($graceMinutes <= 0 || $openPaymentClaim) return null;
    $status = (string)($booking['status'] ?? '');
    if (!in_array($status, ['Pending', 'Approved'], true)) return null;
    $payment = (string)($booking['payment_status'] ?? '');
    if ($payment === 'Pending Online Payment') return null;
    if ($status === 'Pending' && $payment === 'Paid') return null;
    $start = strtotime((string)($booking['booking_date'] ?? '') . ' ' . (string)($booking['booking_time'] ?? ''));
    if ($start === false) return null;
    $lateFrom = $start + $graceMinutes * 60;
    if ($now < $lateFrom || $now > $lateFrom + $windowHours * 3600) return null;
    return $status === 'Approved' ? 'No-show' : 'Cancelled';
}

/**
 * Start-time availability for one date (pure; shared by the booking page and the staff
 * open-time search). $rows are effective slot rows for that date (template + daily override),
 * $activeTimes the active template times, $interval the grid step in minutes.
 */
function slotAvailabilityForDate(string $date, array $rows, array $activeTimes, int $interval, int $durationMinutes, int $now): array
{
    $out=[];$lookup=[];
    foreach ($rows as $r) $lookup[substr((string)$r['slot_time'],0,5)]=$r;
    foreach($rows as $row){
        $coverage=coveredTimesForDuration($activeTimes,(string)$row['slot_time'],$durationMinutes,$interval);
        $isPast=$date===date('Y-m-d') && strtotime($date.' '.$row['slot_time'])<=$now;
        $remaining=50;$reason='';
        if (!$coverage) {$reason='not_enough_time';$remaining=0;}
        foreach ($coverage as $part){
            $covered=$lookup[substr($part,0,5)]??null;
            if (!$covered || $covered['slot_status']==='closed') {$reason='closed';$remaining=0;break;}
            $left=max(0,(int)$covered['capacity']-(int)$covered['reserved_count']);
            $remaining=min($remaining,$left);
            if ($left===0) $reason='full';
        }
        if ($isPast) $reason='passed';
        $label=date('g:i A',strtotime((string)$row['slot_time']));
        if($reason==='passed')$label.=' — Time passed';
        elseif($reason==='not_enough_time')$label.=' — Not enough service time';
        elseif($reason==='closed')$label.=' — Closed during service';
        elseif($reason==='full')$label.=' — Fully booked during service';
        else $label.=' — '.$remaining.' slot'.($remaining===1?'':'s').' left';
        $out[]=[
            'value'=>substr((string)$row['slot_time'],0,5),
            'label'=>$label,'period'=>(string)$row['period'],
            'capacity'=>(int)$row['capacity'],'reserved'=>(int)$row['reserved_count'],
            'remaining'=>$remaining,'status'=>$reason?:'available',
            'reason'=>$reason,'available'=>$reason==='',
            'reserved_hours'=>count($coverage),
            'end_time'=>date('g:i A',strtotime($date.' '.$row['slot_time'].' +'.max(1,$durationMinutes).' minutes')),
        ];
    }
    return $out;
}
