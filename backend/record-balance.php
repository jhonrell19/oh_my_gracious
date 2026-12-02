<?php
require_once __DIR__.'/authorization.php';require_once __DIR__.'/db.php';require_once __DIR__.'/csrf.php';require_once __DIR__.'/faculty.php';requireSalonStaff();verifyCsrf();
$id=(int)($_POST['booking_id']??0);
try{
 if(!facultyReady($conn))throw new RuntimeException('Deposit tracking is unavailable.');
 $conn->begin_transaction();
 $b=facultyQuery($conn,'SELECT id,status FROM bookings WHERE id=? FOR UPDATE',[$id])[0]??null;
 $p=facultyQuery($conn,'SELECT * FROM payments WHERE booking_id=? FOR UPDATE',[$id])[0]??null;
 $terms=facultyQuery($conn,'SELECT * FROM faculty_booking_terms WHERE booking_id=? FOR UPDATE',[$id])[0]??null;
 require_once __DIR__.'/payment-integrity.php';
 if(!$p||!paymentIsVerified($conn,$p))throw new RuntimeException('A verified real payment is required.');
 if(!$b||!$terms||($p['status']??'')!=='Paid'||!in_array($b['status'],['Approved','Checked-in','Completed'],true))throw new RuntimeException('A verified payment and active appointment are required.');
 if((int)$terms['balance_paid_cents']>0){$conn->commit();redirectTo('admin-bookings.php?updated=1');}
 $remaining=(int)$terms['total_centavos']-(int)$terms['deposit_centavos'];if($remaining<=0)throw new RuntimeException('No balance remains.');
 $uid=(int)$_SESSION['user_id'];$s=$conn->prepare('UPDATE faculty_booking_terms SET balance_paid_cents=?,balance_paid_at=NOW(),balance_received_by=? WHERE booking_id=? AND balance_paid_cents=0');$s->bind_param('iii',$remaining,$uid,$id);$s->execute();
 audit($conn,'booking_balance_received','booking',$id,['amount_centavos'=>$remaining,'mode'=>$terms['payment_mode'],'method'=>'Cash']);$conn->commit();redirectTo('admin-bookings.php?updated=1');
}catch(Throwable $e){$conn->rollback();error_log('Balance receipt failed: '.$e->getMessage());redirectTo('admin-bookings.php?error='.urlencode('Balance could not be recorded. Check payment and appointment status.'));}
