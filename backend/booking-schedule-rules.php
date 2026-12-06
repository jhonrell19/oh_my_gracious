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
