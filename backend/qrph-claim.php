<?php
declare(strict_types=1);
require_once __DIR__.'/authorization.php';require_once __DIR__.'/csrf.php';require_once __DIR__.'/qrph-helper.php';require_once __DIR__.'/notification-helper.php';
requireCustomer();qrphRequirePost();
try{
 if(!qrphEnabled($conn))throw new DomainException('QR payment is not available.');
 $id=(int)($_POST['booking_id']??0);$ref=qrphReference((string)($_POST['reference_number']??''));$uid=(int)$_SESSION['user_id'];
 $raw=(string)($_POST['reported_paid_at']??'');$time=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$raw,new DateTimeZone('Asia/Manila'));
 if(!$time||$time->format('Y-m-d\TH:i')!==$raw||$time->getTimestamp()>time()+300)throw new DomainException('Enter the payment time shown in your app (Philippine time).');
 $conn->begin_transaction();
 $b=facultyQuery($conn,'SELECT * FROM bookings WHERE id=? AND user_id=? FOR UPDATE',[$id,$uid])[0]??null;
 $p=facultyQuery($conn,'SELECT * FROM payments WHERE booking_id=? FOR UPDATE',[$id])[0]??null;
 if(!$b||!$p||!qrphEligible($b,$p))throw new DomainException('Only your unpaid, fixed-price booking that is pending or approved can use QR payment.');
 $due=qrphDue($conn,$b,$p);
 $qr=facultyQuery($conn,'SELECT sha256 FROM payment_qr_code WHERE id=1')[0];
 if(!hash_equals($qr['sha256'],(string)($_POST['qr_sha256']??'')))throw new DomainException('The salon QR changed. Contact staff if you already paid the previous QR; do not pay again.');
 $existing=qrphLatestClaim($conn,$id);
 if($existing&&$existing['status']==='submitted'){$conn->commit();redirectTo('qrph-payment.php?id='.$id);}
 $recent=facultyQuery($conn,"SELECT count(*) n FROM payment_claim WHERE order_id=? AND submitted_at>=now()-interval '24 hours'",[$id]);
 if((int)$recent[0]['n']>=5)throw new DomainException('Maximum five reports per booking in 24 hours. Contact the salon.');
 $row=facultyQuery($conn,"INSERT INTO payment_claim(order_id,reference_number,amount_cents,submitted_by,reported_paid_at,qr_sha256) VALUES(?,?,?,?,?,?) RETURNING id",[$id,$ref,paymentChargeCentavos($due),$uid,$time->format(DATE_ATOM),$qr['sha256']]);
 audit($conn,'qrph_claim_submitted','payment_claim',(int)$row[0]['id'],['booking_id'=>$id,'amount_cents'=>paymentChargeCentavos($due)]);
 notifyActiveStaff($conn,'QR Ph payment to check','Booking #'.$id.' has a payment report awaiting verification.','qrph-review.php');
 $conn->commit();
 require_once __DIR__.'/gcash-auto.php';
 gcashTryMatch($conn,null,(int)$row[0]['id']); // the salon's GCash text may already be here
 redirectTo('booking-history.php?paid='.$id);
}catch(Throwable $e){$conn->rollback();qrphFailure($e,'booking-history.php');}
