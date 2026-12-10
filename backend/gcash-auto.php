<?php
declare(strict_types=1);
/*
 * Automatic confirmation of QR Ph payments to the salon's own GCash.
 * GCash texts the salon phone "You have received PHP … Ref. No. …"; TextBee forwards that text
 * to webhooks/textbee.php. When the text's reference and amount match a customer's payment
 * report, the booking is marked paid with no staff step. Anything that does not match stays
 * with staff on the QR review page.
 */
require_once __DIR__.'/db.php';
require_once __DIR__.'/qrph-helper.php';
require_once __DIR__.'/notification-helper.php';
require_once __DIR__.'/sms.php';

function gcashAutoReady($conn): bool {
    static $ready=null;
    if($ready===null){try{$ready=(bool)facultyQuery($conn,"SELECT to_regclass('gcash_inbound') IS NOT NULL ok")[0]['ok'];}catch(Throwable){$ready=false;}}
    return $ready;
}
/** The owner account that auto-confirmations are recorded under (the database requires a salon reviewer). */
function gcashAutoReviewer($conn): ?array {
    return facultyQuery($conn,"SELECT id,role FROM users WHERE role='super_admin' AND account_status='active' ORDER BY id LIMIT 1")[0]??null;
}
/** Try to pair one unused GCash text with one open payment report. Returns the booking id confirmed, or null. */
function gcashTryMatch($conn,?int $inboundId=null,?int $claimId=null): ?int {
    if(!gcashAutoReady($conn)||!qrphTablesReady($conn))return null;
    $reviewer=gcashAutoReviewer($conn); if(!$reviewer)return null;
    $conn->begin_transaction();
    try{
        $texts=$inboundId?facultyQuery($conn,'SELECT * FROM gcash_inbound WHERE id=? AND claim_id IS NULL FOR UPDATE',[$inboundId])
            :facultyQuery($conn,"SELECT * FROM gcash_inbound WHERE claim_id IS NULL AND received_at>=now()-interval '3 days' ORDER BY id FOR UPDATE");
        $claims=$claimId?facultyQuery($conn,"SELECT * FROM payment_claim WHERE id=? AND status='submitted'",[$claimId])
            :facultyQuery($conn,"SELECT * FROM payment_claim WHERE status='submitted' ORDER BY id");
        foreach($texts as $t){foreach($claims as $c){
            if((int)$c['amount_cents']!==(int)$t['amount_cents']||!gcashReferencesMatch((string)$c['reference_number'],(string)$t['reference']))continue;
            $bid=(int)$c['order_id'];
            $b=facultyQuery($conn,'SELECT * FROM bookings WHERE id=? FOR UPDATE',[$bid])[0]??null;
            $p=facultyQuery($conn,'SELECT * FROM payments WHERE booking_id=? FOR UPDATE',[$bid])[0]??null;
            $c=facultyQuery($conn,"SELECT * FROM payment_claim WHERE id=? AND status='submitted' FOR UPDATE",[(int)$c['id']])[0]??null;
            if(!$b||!$p||!$c||!qrphEligible($b,$p)||(int)$b['user_id']!==(int)$c['submitted_by'])continue;
            $due=qrphDue($conn,$b,$p);
            if((int)$c['amount_cents']!==paymentChargeCentavos($due))continue;
            $note='Auto-confirmed from GCash text. Ref '.$t['reference'].', PHP '.number_format((int)$t['amount_cents']/100,2).', received '.$t['received_at'].'.';
            $message=qrphApplyConfirm($conn,$b,$c,(int)$reviewer['id'],(string)$reviewer['role'],$note,(string)$t['reference'],$due);
            $message=str_replace('Staff verified','The salon received',$message);
            facultyQuery($conn,'UPDATE gcash_inbound SET claim_id=? WHERE id=?',[(int)$c['id'],(int)$t['id']]);
            audit($conn,'qrph_auto_confirm','payment_claim',(int)$c['id'],['booking_id'=>$bid,'gcash_inbound_id'=>(int)$t['id'],'amount_cents'=>(int)$t['amount_cents']]);
            createNotification($conn,(int)$b['user_id'],'Payment received',$message,'receipt.php?id='.$bid);
            notifyActiveStaff($conn,'QR Ph payment confirmed automatically','Booking #'.$bid.': GCash text Ref '.$t['reference'].' matched the customer report.','admin-bookings.php');
            $conn->commit();
            if(function_exists('smsBookingCustomer'))smsBookingCustomer($conn,$bid,'Oh My Gracious: we received your payment for booking #'.$bid.'. Thank you!','payment_confirmed');
            return $bid;
        }}
        $conn->commit();
    }catch(Throwable $e){$conn->rollback();error_log('GCash auto-confirm skipped ('.get_class($e).').');}
    return null;
}
