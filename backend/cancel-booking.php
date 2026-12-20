<?php
declare(strict_types=1);
require_once __DIR__.'/authorization.php';
require_once __DIR__.'/csrf.php';
require_once __DIR__.'/booking-helper.php';
require_once __DIR__.'/notification-helper.php';
requireCustomer();
require_once __DIR__.'/qrph-helper.php'; verifyCsrf();
$id=(int)($_POST['booking_id']??0);$userId=(int)$_SESSION['user_id'];
try {
    if ($id<=0) throw new RuntimeException('Invalid booking.');
    $conn->begin_transaction();
    $stmt=$conn->prepare('SELECT id,status,booking_date,booking_time,payment_status,created_at FROM bookings WHERE id=? AND user_id=? FOR UPDATE');
    $stmt->bind_param('ii',$id,$userId);$stmt->execute();$booking=$stmt->get_result()->fetch_assoc();
    if (!$booking) throw new RuntimeException('Booking not found.');
    if(qrphOpenClaim($conn,$id))throw new RuntimeException('A QR payment report is awaiting verification. Contact staff.');
    if (!customerCanCancel($conn,$booking)) throw new RuntimeException('Cancellation is closed. Bookings can only be cancelled within 15 minutes after you make them. Contact the salon for help.');
    $p=$conn->prepare('SELECT status,gateway FROM payments WHERE booking_id=? FOR UPDATE');
    $p->bind_param('i',$id);$p->execute();$payment=$p->get_result()->fetch_assoc();
    if (!$payment || !in_array($payment['status'],['To Pay','Pending Online Payment','Paid'],true)) throw new RuntimeException('This payment needs the salon to review the cancellation.');
    // Paid online -> staff refund by hand. Unfinished online checkout -> if it is paid later, the payment webhook marks it Refund Required.
    $refund=$payment['status']==='Paid';
    $newPay=$refund?'Refund Required':($payment['status']==='To Pay'?'Cancelled':$payment['status']);
    $update=$conn->prepare("UPDATE bookings SET status='Cancelled',payment_status=? WHERE id=? AND status IN ('Pending','Approved')");
    $update->bind_param('si',$newPay,$id);$update->execute();
    if ($update->affected_rows!==1) throw new RuntimeException('Cancellation is no longer possible.');
    releaseBookingCapacity($conn,$id);
    $p=$conn->prepare("UPDATE payments SET status='Cancelled' WHERE booking_id=? AND status='To Pay'");$p->bind_param('i',$id);$p->execute();
    if($refund){$p=$conn->prepare("UPDATE payments SET status='Refund Required' WHERE booking_id=? AND status='Paid'");$p->bind_param('i',$id);$p->execute();}
    audit($conn,'booking_cancelled','booking',$id,['source'=>'customer','refund_required'=>$refund]);
    createNotification($conn, $userId, 'Booking cancelled', 'You cancelled booking #' . $id . '.', 'booking-history.php');
notifyActiveStaff($conn, $refund?'Refund needed':'Customer cancellation', 'Booking #' . $id . ' was cancelled by the customer'.($refund?' after paying online. Refund it in PayMongo / PayPal, then mark it refunded.':'.'), 'admin-bookings.php');
require_once __DIR__ . '/technician-helper.php'; notifyTechnicianOfBooking($conn, $id, 'Appointment cancelled', bookingSummaryForTech($conn, $id) . ' was cancelled by the customer.');
$conn->commit();omgAfterResponse(function()use($conn,$id){require_once __DIR__.'/email-templates.php';sendBookingEmail($conn,(int)$id,'cancelled_customer');});redirectTo('booking-history.php?cancelled='.($refund?'refund':'1'));
} catch(Throwable $e) {
    try{$conn->rollback();}catch(Throwable $ignored){}
    redirectTo('booking-history.php?error='.urlencode($e->getMessage()));
}
