<?php

declare(strict_types=1);
require_once __DIR__.'/authorization.php';require_once __DIR__.'/csrf.php';require_once __DIR__.'/booking-helper.php';require_once __DIR__.'/notification-helper.php';require_once __DIR__.'/faculty.php';require_once __DIR__.'/qrph-helper.php';requireFrontDesk();verifyCsrf();
$id=(int)($_POST['booking_id']??0);$action=(string)($_POST['action']??'');$allowed=['approve','reject','check_in','complete','mark_paid','cancel','no_show','assign'];
if($id<=0||!in_array($action,$allowed,true))redirectTo('admin-bookings.php?error='.urlencode('Invalid action.'));
try{
    $conn->begin_transaction();$s=$conn->prepare('SELECT b.id,b.user_id,b.status,b.booking_date,b.booking_time,b.payment_status,b.total_duration_minutes FROM bookings b WHERE b.id=? FOR UPDATE');$s->bind_param('i',$id);$s->execute();$b=$s->get_result()->fetch_assoc();if(!$b){$conn->rollback();redirectTo('admin-bookings.php?error='.urlencode('Booking not found.'));}
    if ($action === 'mark_paid') {
        $p = $conn->prepare('SELECT gateway FROM payments WHERE booking_id=? FOR UPDATE');
        $p->bind_param('i', $id); $p->execute();
        if (($p->get_result()->fetch_assoc()['gateway'] ?? '') !== 'manual') {
            throw new RuntimeException('Online payments must be confirmed by PayMongo.');
        }
    }
    $uid=(int)$_SESSION['user_id'];$release=false;
    if($action==='complete'){
        require_once __DIR__.'/payment-integrity.php';
        $paid=facultyQuery($conn,'SELECT * FROM payments WHERE booking_id=? FOR UPDATE',[$id])[0]??[];
        $terms=bookingTerms($conn,$id);
        if(!paymentIsVerified($conn,$paid)||($terms&&(int)$terms['deposit_centavos']+(int)$terms['balance_paid_cents']<(int)$terms['total_centavos']))throw new RuntimeException('A verified full payment is required before completion.');
    }
    if(in_array($action,['mark_paid','cancel','reject','no_show'],true)&&qrphOpenClaim($conn,$id))throw new RuntimeException('Review the submitted QR payment before changing this booking.');
    if ($action==='no_show' && strtotime($b['booking_date'].' '.$b['booking_time'])>time()) {
        throw new RuntimeException('No-show cannot be recorded before the appointment starts.');
    }
    if (in_array($action,['cancel','reject'],true) && strtotime($b['booking_date'].' '.$b['booking_time'])<=time()) {
        throw new RuntimeException('Appointments that have started or passed cannot be cancelled or rejected. Use check-in, complete or no-show according to the appointment state.');
    }
    if (in_array($action,['cancel','reject'],true)) {
        $payment=$conn->prepare('SELECT gateway,status FROM payments WHERE booking_id=? FOR UPDATE');
        $payment->bind_param('i',$id);$payment->execute();$pay=$payment->get_result()->fetch_assoc();
        if ($pay && ($pay['gateway']!=='manual' || !in_array($pay['status'],['To Pay','Cancelled'],true))) {
            throw new RuntimeException('Online payment is initiated or confirmed. Review payment with the owner before changing this booking.');
        }
    }
    if(in_array($action,['reject','cancel'],true)&&$b['payment_status']==='Paid'){
        $conn->rollback();redirectTo('admin-bookings.php?error='.urlencode('Paid appointments cannot be rejected or cancelled until payment/refund handling is resolved.'));
    }
    // Reason the customer sees when the salon rejects or cancels.
    $reasonText=mb_substr(trim(preg_replace('/\s+/',' ',(string)($_POST['reason']??''))??''),0,300);
    if($action==='reject'&&$reasonText==='')throw new RuntimeException('Choose or write a reason for rejecting. The customer will see it.');
    // Approving assigns a technician when one is chosen (required only when technician scheduling is on).
    $chosenTech=(int)($_POST['technician_id']??0);
    if($action==='assign'||($action==='approve'&&(technicianSchedulingEnabled($conn)||$chosenTech>0))){
        if(!facultyReady($conn))throw new RuntimeException('Schedule setup is not available yet.');
        $tech=$chosenTech;
        if(!$tech)throw new RuntimeException('Select a technician before approval.');
        assignTechnician($conn,$id,$tech,$b['booking_date'],$b['booking_time'],max(60,(int)$b['total_duration_minutes']));
    }
    if($action==='assign'){if(!in_array($b['status'],['Pending','Approved','Checked-in'],true))throw new RuntimeException('Appointment is no longer assignable.');audit($conn,'technician_assigned','booking',$id);$conn->commit();redirectTo('admin-bookings.php?updated=1');}
    switch($action){
        case 'approve':$u=$conn->prepare("UPDATE bookings SET status='Approved',approved_by=? WHERE id=? AND status='Pending'");$u->bind_param('ii',$uid,$id);break;
        case 'reject':$u=$conn->prepare("UPDATE bookings SET status='Rejected' WHERE id=? AND status IN ('Pending','Approved')");$u->bind_param('i',$id);$release=true;break;
        case 'cancel':$u=$conn->prepare("UPDATE bookings SET status='Cancelled' WHERE id=? AND status IN ('Pending','Approved')");$u->bind_param('i',$id);$release=true;break;
        case 'no_show':$u=$conn->prepare("UPDATE bookings SET status='No-show' WHERE id=? AND status IN ('Pending','Approved')");$u->bind_param('i',$id);$release=true;break;
        case 'check_in':$u=$conn->prepare("UPDATE bookings SET status='Checked-in',checked_in_by=?,check_in_at=NOW(),approved_by=COALESCE(approved_by,?) WHERE id=? AND status IN ('Pending','Approved')");$u->bind_param('iii',$uid,$uid,$id);break;
        case 'complete':$u=$conn->prepare("UPDATE bookings SET status='Completed',completed_by=?,completed_at=NOW() WHERE id=? AND status='Checked-in'");$u->bind_param('ii',$uid,$id);break;
        case 'mark_paid':$u=$conn->prepare("UPDATE bookings SET payment_status='Paid' WHERE id=? AND payment_status<>'Paid' AND status IN ('Approved','Checked-in','Completed')");$u->bind_param('i',$id);break;
    }
    $u->execute();$changed=$u->affected_rows>0;
    if(!$changed){$conn->rollback();$why=['approve'=>'Only pending requests can be approved','check_in'=>'Only pending or approved appointments can be checked in','no_show'=>'Only pending or approved appointments can be marked as no-show','reject'=>'Only pending or approved appointments can be rejected','cancel'=>'Only pending or approved appointments can be cancelled','complete'=>'Check the customer in first','mark_paid'=>'This booking is already paid or can\'t be paid at the salon'][$action]??'That action does not fit this booking';redirectTo('admin-bookings.php?error='.urlencode($why.'. Booking #'.$id.' is '.strtolower((string)$b['status']).'.'));}
    if($release)releaseBookingCapacity($conn,$id);
    if(in_array($action,['reject','cancel'],true)&&$reasonText!==''){try{$r=$conn->prepare('UPDATE bookings SET status_reason=? WHERE id=?');$r->bind_param('si',$reasonText,$id);$r->execute();}catch(Throwable $ignored){}}
    if(in_array($action,['reject','cancel','no_show'],true)){$p=$conn->prepare("UPDATE payments SET status=CASE WHEN status='Paid' THEN status ELSE 'Cancelled' END WHERE booking_id=?");$p->bind_param('i',$id);$p->execute();if($b['payment_status']!=='Paid'){$q=$conn->prepare("UPDATE bookings SET payment_status='Cancelled' WHERE id=?");$q->bind_param('i',$id);$q->execute();}}
    if($action==='mark_paid'){$p=$conn->prepare("UPDATE payments SET status='Paid',method='Cash',paid_at=NOW(),verified_by=? WHERE booking_id=?");$p->bind_param('ii',$uid,$id);$p->execute();}
    audit($conn,'booking_'.$action,'booking',$id,$reasonText!==''?['reason'=>$reasonText]:[]);$notices = [
    'approve' => ['Booking approved', 'Your booking #' . $id . ' was approved.'],
    'reject' => ['Booking not accepted', 'Your booking #' . $id . ' could not be accepted. Reason: ' . $reasonText . ' You can book another time from your dashboard.'],
    'cancel' => ['Booking cancelled', 'Your booking #' . $id . ' was cancelled by the salon.' . ($reasonText !== '' ? ' Reason: ' . $reasonText : '')],
    'no_show' => ['Missed appointment', 'Booking #' . $id . ' was marked as no-show.'],
    'check_in' => ['Checked in', 'You have been checked in for booking #' . $id . '.'],
    'complete' => ['Booking completed', 'Your booking #' . $id . ' is completed.'],
    'mark_paid' => ['Payment confirmed', 'Payment for booking #' . $id . ' was recorded.']
];
if (isset($notices[$action])) {
    createNotification($conn, (int)$b['user_id'], $notices[$action][0], $notices[$action][1], 'booking-history.php');
}
// Text the customer about decisions on their booking.
$smsText = [
    'approve' => 'Oh My Gracious: your booking is confirmed: ' . '%s' . '. See you!',
    'reject' => 'Oh My Gracious: we could not accept your booking (' . '%s' . '). Reason: ' . $reasonText,
    'cancel' => 'Oh My Gracious: your booking (' . '%s' . ') was cancelled by the salon.' . ($reasonText !== '' ? ' Reason: ' . $reasonText : ''),
];
if (isset($smsText[$action])) {
    require_once __DIR__ . '/sms.php';
    smsBookingCustomer($conn, $id, sprintf($smsText[$action], smsBookingLine($conn, $id)), 'booking_' . $action);
}
// Tell the assigned technician about changes that affect their day.
$techNotices = ['approve' => 'Appointment confirmed', 'reject' => 'Appointment cancelled', 'cancel' => 'Appointment cancelled', 'no_show' => 'Customer did not arrive', 'check_in' => 'Customer checked in'];
if (isset($techNotices[$action])) {
    require_once __DIR__ . '/technician-helper.php';
    notifyTechnicianOfBooking($conn, $id, $techNotices[$action], bookingSummaryForTech($conn, $id) . '.');
}
$conn->commit();
$emailType=['approve'=>'approved','reject'=>'rejected','cancel'=>'cancelled_salon','complete'=>'completed','no_show'=>'no_show'][$action]??null;
if($emailType){$er=$reasonText;omgAfterResponse(function()use($conn,$id,$emailType,$er){require_once __DIR__.'/email-templates.php';sendBookingEmail($conn,$id,$emailType,$er);});}
if($action==='mark_paid'){require_once __DIR__.'/receipt-notice.php';sendPaymentReceiptNotice($conn,$id);}
redirectTo('admin-bookings.php?updated=1');
}catch(Throwable $e){try{$conn->rollback();}catch(Throwable $ignored){}error_log('Booking action: '.$e->getMessage());redirectTo('admin-bookings.php?error='.urlencode(get_class($e)===RuntimeException::class?$e->getMessage():'The appointment could not be updated. Try again.'));}
