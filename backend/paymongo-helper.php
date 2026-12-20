<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/payment-validation.php';
require_once __DIR__.'/faculty.php';
require_once __DIR__.'/qrph-helper.php';

function paymongoMethodTypes(): array
{
    $allowed = ['card', 'gcash', 'paymaya', 'qrph', 'grab_pay', 'shopee_pay'];
    $configured = array_map('trim', explode(',', PAYMONGO_PAYMENT_METHODS));
    $methods = array_values(array_intersect($configured, $allowed));
    if (!$methods) throw new RuntimeException('No supported payment methods configured.');
    return $methods;
}

function createPaymongoCheckoutForBooking(mysqli|PgMysqliConnection $conn, int $bookingId, int $userId): string
{
    $l=$conn->query("SELECT GET_LOCK('omg_payment_config',10) ok")->fetch_assoc();
    if((int)$l['ok']!==1)throw new RuntimeException('Payment settings are busy. Try again shortly.');
    try {
        $current=savedPaymentConfig();
        if($current && ($current['key']!==PAYMONGO_SECRET_KEY || $current['webhook']!==PAYMONGO_WEBHOOK_SECRET || !$current['enabled']))throw new RuntimeException('Payment settings changed. Reload the page.');
        return createPaymongoCheckoutLocked($conn,$bookingId,$userId);
    } finally {$conn->query("SELECT RELEASE_LOCK('omg_payment_config')");}
}
function createPaymongoCheckoutLocked(mysqli|PgMysqliConnection $conn, int $bookingId, int $userId): string
{
    if (!paymongoEnabled()) throw new RuntimeException('Online payment is not configured.');
    // Serialize checkout calls across tabs and PHP workers, including the API request.
    $lockName = 'omg-checkout-' . $bookingId;
    $lock = $conn->prepare('SELECT GET_LOCK(?, 5) acquired');
    $lock->bind_param('s', $lockName); $lock->execute();
    if ((int)$lock->get_result()->fetch_assoc()['acquired'] !== 1) {
        throw new RuntimeException('Checkout is already being prepared.');
    }
    try {
        $conn->begin_transaction();
        $s = $conn->prepare('SELECT * FROM bookings WHERE id=? AND user_id=? FOR UPDATE');
        $s->bind_param('ii', $bookingId, $userId); $s->execute();
        $b = $s->get_result()->fetch_assoc();
        if(qrphOpenClaim($conn,$bookingId))throw new RuntimeException('A QR payment report is awaiting staff verification.');
        if (!$b || !in_array($b['status'], ['Pending','Approved'], true)
            || strtotime($b['booking_date'].' '.$b['booking_time'])<=time() || !empty($b['amount_is_estimate'])) {
            throw new RuntimeException('This appointment is not eligible for online payment.');
        }
        $s = $conn->prepare('SELECT * FROM payments WHERE booking_id=? FOR UPDATE');
        $s->bind_param('i', $bookingId); $s->execute(); $p = $s->get_result()->fetch_assoc();
        if (!$p || !in_array($p['status'], ['To Pay','Pending Online Payment'], true)) {
            throw new RuntimeException('This payment cannot be collected.');
        }
        if (($p['gateway'] ?? '') === 'paypal') {
            throw new RuntimeException('A PayPal checkout is already open for this booking.');
        }
        $s = $conn->prepare('SELECT *, TIMESTAMPDIFF(SECOND,created_at,NOW()) age_seconds FROM payment_checkout_requests WHERE booking_id=?');
        $s->bind_param('i', $bookingId); $s->execute(); $request = $s->get_result()->fetch_assoc();
        if ($request && $request['checkout_url']) {
            $conn->commit();
            // Never replace a payable session just because time has passed.
            return (string)$request['checkout_url'];
        }
        if ($request && (int)$request['age_seconds'] >= 23 * 3600) {
            // Provider idempotency retention is 24h. An ambiguous old request needs
            // reconciliation in the provider dashboard, not another possible charge.
            throw new RuntimeException('Checkout needs owner reconciliation before retrying.');
        }
        if (!$request) {
            $s = $conn->prepare('SELECT service_name,unit_price,quantity,line_total FROM booking_items WHERE booking_id=? ORDER BY id');
            $s->bind_param('i', $bookingId); $s->execute(); $rows = $s->get_result();
            $terms=bookingTerms($conn,$bookingId);
            $items = paymongoLineItems($rows->fetch_all(MYSQLI_ASSOC),
                (int)round((float)$b['amount']*100), (int)round((float)$b['amount']*100));
            if($terms && (int)$terms['deposit_centavos']<(int)$terms['total_centavos']){
                if((int)round((float)$p['amount']*100)!==(int)$terms['deposit_centavos'])throw new RuntimeException('Deposit amount mismatch.');
                $items=[['name'=>'Booking #'.$bookingId.' deposit (deducted from total)','quantity'=>1,'amount'=>(int)$terms['deposit_centavos'],'currency'=>'PHP']];
            }elseif((int)round((float)$p['amount']*100)!==(int)round((float)$b['amount']*100)){throw new RuntimeException('Payment amount mismatch.');}
            // Test mode: charge a flat amount. The booking/receipt keep the real price.
            $realDue=(int)round((float)$p['amount']*100);
            $charge=paymentChargeCentavos($realDue);
            if($charge!==$realDue){
                $items=[['name'=>'Booking #'.$bookingId.' (test payment, real price PHP '.number_format($realDue/100,2).')','quantity'=>1,'amount'=>$charge,'currency'=>'PHP']];
            }
            if(facultyReady($conn)){
                $mode=str_starts_with(PAYMONGO_SECRET_KEY,'sk_live_')?'live':'test';
                if(!$terms){$total=(int)round((float)$b['amount']*100);$st=$conn->prepare('INSERT INTO faculty_booking_terms(booking_id,total_centavos,deposit_centavos,payment_mode) VALUES (?,?,?,?)');$st->bind_param('iiis',$bookingId,$total,$total,$mode);$st->execute();}
                else{$st=$conn->prepare('UPDATE faculty_booking_terms SET payment_mode=? WHERE booking_id=?');$st->bind_param('si',$mode,$bookingId);$st->execute();}
            }
            $reference = 'OMG-BOOKING-' . $bookingId;
            $payload = ['data'=>['attributes'=>[
                'line_items'=>$items, 'payment_method_types'=>paymongoMethodTypes(),
                'success_url'=>appUrl('payment-return.php?booking_id='.$bookingId.'&result=success'),
                'cancel_url'=>appUrl('payment-return.php?booking_id='.$bookingId.'&result=cancelled'),
                'reference_number'=>$reference, 'send_email_receipt'=>true, 'pass_on_fees'=>false,
                'metadata'=>['booking_id'=>(string)$bookingId,'user_id'=>(string)$userId],
                'billing'=>['name'=>$b['full_name'],'email'=>$b['email']],
            ]]];
            $key = bin2hex(random_bytes(24));
            $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $s = $conn->prepare('INSERT INTO payment_checkout_requests(booking_id,request_key,request_json) VALUES (?,?,?)');
            $s->bind_param('iss', $bookingId, $key, $json); $s->execute();
            $request = ['request_key'=>$key,'request_json'=>$json];
            $s = $conn->prepare("UPDATE payments SET gateway='paymongo',method='PayMongo',status='Pending Online Payment',reference_number=? WHERE booking_id=?");
            $s->bind_param('si', $reference, $bookingId); $s->execute();
            $s = $conn->prepare("UPDATE bookings SET payment_method='PayMongo',payment_status='Pending Online Payment',payment_reference=? WHERE id=?");
            $s->bind_param('si', $reference, $bookingId); $s->execute();
        }
        // Persist request and key before any network call. Retry uses identical body/key.
        $conn->commit();
        $body = json_decode($request['request_json'], true, 512, JSON_THROW_ON_ERROR);
        try {
            $response = httpPostJson('https://api.paymongo.com/v2/checkout_sessions', $body, [], [PAYMONGO_SECRET_KEY, ''], $request['request_key']);
        } catch (RuntimeException $v2) {
            // Some PayMongo accounts are not on Checkout v2 yet: retry once on v1 (same body, same idempotency key).
            if ($v2->getCode() < 400 || $v2->getCode() >= 500) throw $v2;
            error_log('PayMongo v2 refused (' . $v2->getCode() . ': ' . $v2->getMessage() . '); trying v1. Methods: ' . implode(',', paymongoMethodTypes()));
            try {
                $response = httpPostJson('https://api.paymongo.com/v1/checkout_sessions', $body, [], [PAYMONGO_SECRET_KEY, ''], $request['request_key'] . '-v1');
            } catch (RuntimeException $v1) {
                if ($v1->getCode() >= 400 && $v1->getCode() < 500) {
                    // PayMongo definitely refused (no checkout exists): release the booking so PayPal / QR Ph stay available.
                    error_log('PayMongo v1 refused (' . $v1->getCode() . ': ' . $v1->getMessage() . ').');
                    $conn->begin_transaction();
                    $s = $conn->prepare('DELETE FROM payment_checkout_requests WHERE booking_id=? AND checkout_url IS NULL'); $s->bind_param('i', $bookingId); $s->execute();
                    $s = $conn->prepare("UPDATE payments SET gateway='manual',method='Online',status='To Pay',reference_number=NULL WHERE booking_id=? AND gateway='paymongo' AND status='Pending Online Payment'"); $s->bind_param('i', $bookingId); $s->execute();
                    $s = $conn->prepare("UPDATE bookings SET payment_method='Online',payment_status='To Pay',payment_reference=NULL WHERE id=? AND payment_status='Pending Online Payment'"); $s->bind_param('i', $bookingId); $s->execute();
                    $conn->commit();
                    throw new RuntimeException('PAYMONGO_REFUSED', 0, $v1);
                }
                throw $v1;
            }
        }
        $data = $response['data'] ?? [];
        $session = (string)($data['id'] ?? '');
        $url = (string)($data['attributes']['checkout_url'] ?? '');
        $host = parse_url($url, PHP_URL_HOST);
        if ($session === '' || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || !is_string($host) || !($host === 'paymongo.com' || str_ends_with($host, '.paymongo.com'))) {
            throw new RuntimeException('Invalid checkout response.');
        }
        $s = $conn->prepare('UPDATE payment_checkout_requests SET session_id=?,checkout_url=? WHERE booking_id=?');
        $s->bind_param('ssi', $session, $url, $bookingId); $s->execute();
        audit($conn, 'paymongo_checkout_created', 'booking', $bookingId, ['session_id'=>$session]);
        return $url;
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        throw $e;
    } finally {
        $s = $conn->prepare('SELECT RELEASE_LOCK(?)'); $s->bind_param('s', $lockName); $s->execute();
    }
}

function friendlyPaymongoMethod(string $sourceType): string
{
    return match ($sourceType) {
        'gcash'=>'GCash', 'paymaya'=>'Maya', 'card'=>'Card', 'qrph'=>'QRPh',
        'grab_pay'=>'GrabPay', 'shopee_pay','shopeepay'=>'ShopeePay', default=>'PayMongo',
    };
}
