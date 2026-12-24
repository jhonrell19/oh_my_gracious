<?php
declare(strict_types=1);
require_once __DIR__.'/faculty.php';
require_once __DIR__.'/qrph-rules.php';
require_once __DIR__.'/payment-validation.php';
function qrphTablesReady($conn): bool {
    static $ready;
    if($ready!==null)return $ready;
    if(!($conn instanceof PgMysqliConnection)||!facultyReady($conn))return $ready=false;
    return $ready=omgTableExists($conn,'payment_claim')&&omgTableExists($conn,'payment_qr_code');
}
function qrphEnabled($conn): bool {return qrphTablesReady($conn)&&(bool)facultyQuery($conn,'SELECT id FROM payment_qr_code WHERE id=1');}
function qrphOpenClaim($conn,int $id): bool {return qrphTablesReady($conn)&&(bool)facultyQuery($conn,"SELECT id FROM payment_claim WHERE order_id=? AND status='submitted'",[$id]);}
function &qrphClaimCache(): array { static $c = []; return $c; }
/** Latest claim per booking for a list of bookings (one query instead of one per row). */
function qrphLatestClaimPrefetch($conn,array $ids): void {
    $ids=array_values(array_unique(array_map('intval',$ids))); if(!$ids||!qrphTablesReady($conn))return;
    $c=&qrphClaimCache(); foreach($ids as $i)$c[$i]=null;
    foreach(facultyQuery($conn,'SELECT DISTINCT ON (order_id) * FROM payment_claim WHERE order_id IN ('.implode(',',array_fill(0,count($ids),'?')).') ORDER BY order_id, id DESC',$ids) as $r)$c[(int)$r['order_id']]=$r;
}
function qrphLatestClaim($conn,int $id): ?array {$c=&qrphClaimCache(); if(array_key_exists($id,$c))return $c[$id]; return qrphTablesReady($conn)?(facultyQuery($conn,'SELECT * FROM payment_claim WHERE order_id=? ORDER BY id DESC LIMIT 1',[$id])[0]??null):null;}
function qrphDue($conn,array $b,array $p): int {
    $total=(int)round((float)$b['amount']*100);$terms=bookingTerms($conn,(int)$b['id']);
    $due=$terms?(int)$terms['deposit_centavos']:$total;
    if($due<=0||($terms&&(int)$terms['total_centavos']!==$total)||(int)round((float)$p['amount']*100)!==$due)throw new DomainException('The fee changed. Ask the salon to reconcile it before paying.');
    return $due;
}
// Pay to confirm: a booking can be paid while Pending (awaiting approval) or Approved. Services with a price
// range are paid at their starting price; the front desk records any difference (backend/set-final-price.php).
function qrphEligible(array $b,array $p): bool {return in_array($b['status'],['Pending','Approved'],true)&&$p['status']==='To Pay'&&in_array($p['gateway'],['manual','qrph_staff'],true);}
// Single salon: active receptionist and owner accounts have salon-wide review scope.
// requireLogin rechecks current role, active state, session and staff MFA on each request.
function qrphRequireStaff(): void {requireLogin();if(!in_array($_SESSION['role']??'',['admin','super_admin'],true)){http_response_code(403);exit('Access denied.');}}
function qrphRequirePost(): void {if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){header('Allow: POST');http_response_code(405);exit;}verifyCsrf();}
function qrphFailure(Throwable $e,string $page): never {
    error_log('QR Ph action failed ('.get_class($e).').');
    $msg=$e instanceof DomainException?$e->getMessage():'The action was not saved. The claim may already be reviewed, the reference reused, or the booking changed. Refresh and check.';
    redirectTo($page.'?error='.urlencode($msg));
}

/**
 * Plain payment label for booking lists: [method, status].
 * A customer's QR payment report is shown as sent/waiting instead of a bare "To Pay".
 */
function paymentDisplay(string $method, string $status, ?array $claim, bool $staff): array
{
    $m = $method === 'Cash' ? 'Cash at salon' : ($method === 'QRPH_VERIFIED' ? 'QR Ph' : ($method === 'Online' ? 'Pay online' : $method));
    if ($status === 'To Pay' && $claim) {
        if ($claim['status'] === 'submitted') return ['QR Ph', $staff ? 'Paid by customer, to check' : 'Sent, waiting for salon check'];
        if ($claim['status'] === 'rejected') return ['QR Ph', $staff ? 'Payment not found' : 'Payment not found, see note'];
    }
    return [$m, $status];
}

/**
 * Marks a submitted QR Ph claim paid. Caller holds row locks on the booking, payment and claim
 * inside a transaction. Used by staff review and by the GCash-text auto-confirm.
 */
function qrphApplyConfirm($conn,array $b,array $c,int $uid,string $role,string $note,string $provider,int $due): string {
 $bid=(int)$b['id'];
  facultyQuery($conn,"UPDATE payment_claim SET status='confirmed',reviewed_by=?,reviewed_role=?,reviewed_at=now(),review_note=?,provider_reference=? WHERE id=?",[$uid,$role,$note,$provider,$c['id']]);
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
 return $message;
}
