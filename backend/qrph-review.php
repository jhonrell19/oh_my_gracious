<?php
declare(strict_types=1);
require_once __DIR__.'/authorization.php';require_once __DIR__.'/csrf.php';require_once __DIR__.'/qrph-helper.php';require_once __DIR__.'/notification-helper.php';
qrphRequireStaff();qrphRequirePost();
try{
 if(!qrphTablesReady($conn))throw new DomainException('QR verification is unavailable.');
 $id=(int)($_POST['claim_id']??0);$action=(string)($_POST['action']??'');$note=qrphNote((string)($_POST['note']??''));$uid=(int)$_SESSION['user_id'];$role=(string)$_SESSION['role'];
 $conn->begin_transaction();
 $link=facultyQuery($conn,'SELECT order_id FROM payment_claim WHERE id=?',[$id])[0]??null;
 if(!$link)throw new DomainException('Claim not found.');$bid=(int)$link['order_id'];
 $b=facultyQuery($conn,'SELECT * FROM bookings WHERE id=? FOR UPDATE',[$bid])[0];
 $p=facultyQuery($conn,'SELECT * FROM payments WHERE booking_id=? FOR UPDATE',[$bid])[0];
 $c=facultyQuery($conn,'SELECT * FROM payment_claim WHERE id=? FOR UPDATE',[$id])[0];
 if(!qrphMayReview($role,$c['status'],$action))throw new DomainException('This claim has already been reviewed or this action is not allowed.');
 if((int)$b['user_id']!==(int)$c['submitted_by'])throw new DomainException('Booking ownership changed; escalate to the owner.');
 $due=qrphDue($conn,$b,$p);
 if((int)$c['amount_cents']!==paymentChargeCentavos($due))throw new DomainException('The amount changed. Reconcile the booking before reviewing this claim.');
 if($action==='confirm'){
  if(!qrphEligible($b,$p))throw new DomainException('The booking is no longer pending or approved and unpaid.');
  $provider=qrphProviderReference((string)($_POST['provider_reference']??''));
  if(!str_contains(qrphReferenceText($note),$provider))throw new DomainException('Include the receiving dashboard transaction ID in the review note too.');
  facultyQuery($conn,"UPDATE payment_claim SET status='confirmed',reviewed_by=?,reviewed_role=?,reviewed_at=now(),review_note=?,provider_reference=? WHERE id=?",[$uid,$role,$note,$provider,$id]);
  facultyQuery($conn,"UPDATE payments SET status='Paid',method='QRPH_VERIFIED',gateway='qrph_staff',reference_number=?,paid_at=now(),verified_by=? WHERE booking_id=?",[$provider,$uid,$bid]);
  facultyQuery($conn,"UPDATE bookings SET payment_status='Paid',payment_method='QRPH_VERIFIED',payment_reference=? WHERE id=?",[$provider,$bid]);
  $total=(int)round((float)$b['amount']*100);
  facultyQuery($conn,"INSERT INTO faculty_booking_terms(booking_id,total_centavos,deposit_centavos,payment_mode) VALUES(?,?,?,'live') ON CONFLICT(booking_id) DO UPDATE SET payment_mode='live'",[$bid,$total,$due]);
  $message='Staff verified your QR Ph payment for booking #'.$bid.'. Your receipt is available.';
  // Pay to confirm: the verified payment also confirms a booking still awaiting approval,
  // unless the salon assigns technicians at approval time (then staff approve it as usual).
  if($b['status']==='Pending'){
   if(technicianSchedulingEnabled($conn)){
    $message.=' The salon will confirm your technician and appointment shortly.';
   }else{
    facultyQuery($conn,"UPDATE bookings SET status='Approved',approved_by=? WHERE id=? AND status='Pending'",[$uid,$bid]);
    audit($conn,'booking_approve','booking',$bid,['source'=>'qrph_payment_verified']);
    $message='Staff verified your QR Ph payment and confirmed booking #'.$bid.'. Your receipt is available.';
   }
  }
 }elseif($action==='reject'){
  if(!in_array($b['status'],['Pending','Approved','Checked-in','Completed','Cancelled','Rejected','No-show'],true)||$p['status']==='Paid')throw new DomainException('The booking changed. Reconcile it before rejecting.');
  facultyQuery($conn,"UPDATE payment_claim SET status='rejected',reviewed_by=?,reviewed_role=?,reviewed_at=now(),review_note=? WHERE id=?",[$uid,$role,$note,$id]);
  $message='Your QR Ph report for booking #'.$bid.' was not confirmed. See the staff note before resubmitting; do not pay again without checking.';
 }else{
  if($p['status']!=='Paid'||$p['method']!=='QRPH_VERIFIED'||$p['gateway']!=='qrph_staff'||$p['reference_number']!==$c['provider_reference'])throw new DomainException('The confirmed payment no longer matches this claim.');
  $terms=bookingTerms($conn,$bid);if((int)($terms['balance_paid_cents']??0)>0)throw new DomainException('A salon balance was collected. Reconcile that balance before reversal.');
  facultyQuery($conn,"UPDATE payment_claim SET status='reversed',reversed_by=?,reversed_at=now(),reversal_note=? WHERE id=?",[$uid,$note,$id]);
  facultyQuery($conn,"UPDATE payments SET status='To Pay',method='QRPH_REVERSED',paid_at=NULL,verified_by=NULL WHERE booking_id=?",[$bid]);
  facultyQuery($conn,"UPDATE bookings SET payment_status='To Pay',payment_method='QRPH_REVERSED' WHERE id=?",[$bid]);
  $message='The QR Ph confirmation for booking #'.$bid.' was reversed. View the staff explanation and contact the salon before paying again.';
 }
 audit($conn,'qrph_'.$action,'payment_claim',$id,['booking_id'=>$bid,'amount_cents'=>$due]);
 createNotification($conn,(int)$b['user_id'],'QR Ph payment update',$message,'qrph-payment.php?id='.$bid);
 $conn->commit();redirectTo('qrph-review.php?saved=1');
}catch(Throwable $e){$conn->rollback();qrphFailure($e,'qrph-review.php');}
function qrphReferenceText(string $note): string {return preg_replace('/[^A-Z0-9]/','',strtoupper($note));}
