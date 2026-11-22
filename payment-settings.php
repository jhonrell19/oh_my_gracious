<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/csrf.php';requireSuperAdmin();
require_once __DIR__.'/backend/payment-settings-helper.php';
require_once __DIR__.'/backend/payment-validation.php';

// A closure receipt is written only after PayMongo confirms an unpaid test session expired.
function omgClosureName(string $session): string {
    return 'pm_closed_' . hash('sha256', $session);
}
function omgCheckoutClosed(mysqli $conn, array $row): bool {
    $session = (string)($row['session_id'] ?? '');
    if ($session === '') return false;
    $proof = json_decode(getSetting($conn, omgClosureName($session), '{}'), true);
    return is_array($proof) && ($proof['session_id'] ?? '') === $session
        && (int)($proof['booking_id'] ?? 0) === (int)$row['booking_id']
        && ($proof['status'] ?? '') === 'expired' && ($proof['livemode'] ?? null) === false;
}
function omgOpenCheckouts(mysqli $conn): array {
    $rows = $conn->query("SELECT DISTINCT r.booking_id,r.session_id,p.status AS payment_status FROM payment_checkout_requests r JOIN payments p ON p.booking_id=r.booking_id WHERE p.status NOT IN ('Paid','Refund Required','Refunded') ORDER BY r.booking_id")->fetch_all(MYSQLI_ASSOC);
    return array_values(array_filter($rows, fn($row) => !omgCheckoutClosed($conn, $row)));
}
function omgSessionRequest(string $session, bool $expire = false): array {
    if (!preg_match('/^cs_[A-Za-z0-9]+$/', $session)) throw new RuntimeException('Missing or invalid checkout session ID. This request needs manual reconciliation.');
    $ch = curl_init('https://api.paymongo.com/v1/checkout_sessions/' . rawurlencode($session) . ($expire ? '/expire' : ''));
    if ($ch === false) throw new RuntimeException('Could not initialize the PayMongo connection.');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>15,
        CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_USERPWD=>PAYMONGO_SECRET_KEY . ':',
        CURLOPT_HTTPHEADER=>['Accept: application/json'], CURLOPT_FOLLOWLOCATION=>false]);
    if ($expire) curl_setopt($ch, CURLOPT_POST, true);
    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false) throw new RuntimeException('PayMongo connection failed (cURL ' . $errno . '). No closure was recorded.');
    if ($status !== 200) throw new RuntimeException('PayMongo returned HTTP ' . $status . '. Keep the original merchant credentials active. The session may be paid, processing, or belong to another account. No closure was recorded; retry to check its current state.');
    $json = json_decode($body, true);
    if (!is_array($json['data'] ?? null)) throw new RuntimeException('Unexpected PayMongo response. No closure was recorded.');
    return $json['data'];
}
function omgCheckUnpaidTestSession(array $session, string $id, int $booking): array {
    $a = $session['attributes'] ?? [];
    if (($session['id'] ?? '') !== $id || ($session['type'] ?? '') !== 'checkout_session'
        || ($a['reference_number'] ?? '') !== 'OMG-BOOKING-' . $booking
        || ($a['livemode'] ?? null) !== false) {
        throw new RuntimeException('Checkout identity or test mode did not match. Nothing was recorded as closed.');
    }
    if (!isset($a['payments']) || !is_array($a['payments'])) throw new RuntimeException('Payment details are missing. Manual reconciliation is required.');
    foreach ($a['payments'] as $payment) {
        // Any unknown, paid or ongoing result must be reconciled, never bypassed.
        if (!in_array($payment['attributes']['status'] ?? '', ['failed','cancelled'], true)) {
            throw new RuntimeException('Booking ' . $booking . ': provider payment status is ' . substr((string)($payment['attributes']['status'] ?? 'missing'),0,50) . '. This session cannot be closed yet. No payment status was changed.');
        }
    }
    $intent = $a['payment_intent']['attributes']['status'] ?? null;
    if ($intent !== null && !in_array($intent, ['awaiting_payment_method','awaiting_next_action','cancelled'], true)) {
        throw new RuntimeException('The payment intent is paid, processing, or unrecognized. Wait for reconciliation before switching.');
    }
    if (!in_array($a['status'] ?? '', ['active','expired'], true)) throw new RuntimeException('Unknown checkout status. No closure was recorded.');
    return $a;
}

// Called only with a session retrieved over authenticated TLS using the saved TEST key.
function omgRecordVerifiedTestPayment(mysqli $conn, array $session, int $booking): string {
    $a = $session['attributes'] ?? [];
    if (($session['type'] ?? '') !== 'checkout_session' || ($a['livemode'] ?? null) !== false
        || ($a['reference_number'] ?? '') !== 'OMG-BOOKING-' . $booking) {
        throw new RuntimeException('Provider session identity or test mode did not match.');
    }
    $e = parsePaidCheckout(['data'=>['type'=>'event','attributes'=>[
        'type'=>'checkout_session.payment.paid','livemode'=>false,'data'=>$session
    ]]], false);
    if (!$e || $e['booking_id'] !== $booking) throw new RuntimeException('Invalid verified payment.');
    $conn->begin_transaction();
    try {
        $q=$conn->prepare('SELECT id,status,amount FROM bookings WHERE id=? FOR UPDATE');
        $q->bind_param('i',$booking);$q->execute();$b=$q->get_result()->fetch_assoc();
        $q=$conn->prepare('SELECT * FROM payments WHERE booking_id=? FOR UPDATE');
        $q->bind_param('i',$booking);$q->execute();$p=$q->get_result()->fetch_assoc();
        $q=$conn->prepare('SELECT session_id FROM payment_checkout_requests WHERE booking_id=?');
        $q->bind_param('i',$booking);$q->execute();$r=$q->get_result()->fetch_assoc();
        if (!$b || !$p || !$r || $p['gateway'] !== 'paymongo' || $r['session_id'] !== $e['session_id']
            || (int)round((float)$b['amount']*100) !== $e['amount']
            || (int)round((float)$p['amount']*100) !== $e['amount']) {
            throw new RuntimeException('Booking, session or amount mismatch. Payment was not changed.');
        }
        $q=$conn->prepare('SELECT payment_id,booking_id,session_id FROM payment_webhook_events WHERE event_key=? OR payment_id=?');
        $q->bind_param('ss',$e['event_key'],$e['payment_id']);$q->execute();$previous=$q->get_result()->fetch_assoc();
        if ($previous) {
            if ((int)$previous['booking_id'] !== $booking || $previous['payment_id'] !== $e['payment_id']
                || $previous['session_id'] !== $e['session_id']
                || !in_array($p['status'],['Paid','Refund Required','Refunded'],true)
                || $p['reference_number'] !== $e['payment_id']) {
                throw new RuntimeException('Existing payment records disagree. Manual review is needed.');
            }
            $conn->commit();return 'Booking '.$booking.' was already reconciled.';
        }
        if (in_array($p['status'],['Paid','Refund Required','Refunded'],true)) throw new RuntimeException('Unexpected additional payment; no changes saved.');
        $q=$conn->prepare('INSERT INTO payment_webhook_events(event_key,booking_id,session_id,payment_id,amount_centavos) VALUES (?,?,?,?,?)');
        $q->bind_param('sissi',$e['event_key'],$booking,$e['session_id'],$e['payment_id'],$e['amount']);$q->execute();
        $status=in_array($b['status'],['Cancelled','Rejected','No-show'],true)?'Refund Required':'Paid';
        $method=match($e['method']) {'card'=>'Card','gcash'=>'GCash','paymaya'=>'Maya','qrph'=>'QRPh','grab_pay'=>'GrabPay','shopee_pay','shopeepay'=>'ShopeePay',default=>'PayMongo'};
        $q=$conn->prepare('UPDATE payments SET method=?,status=?,paid_at=NOW(),reference_number=? WHERE booking_id=?');
        $q->bind_param('sssi',$method,$status,$e['payment_id'],$booking);$q->execute();
        $q=$conn->prepare('UPDATE bookings SET payment_method=?,payment_status=?,payment_reference=? WHERE id=?');
        $q->bind_param('sssi',$method,$status,$e['payment_id'],$booking);$q->execute();
        audit($conn,'paymongo_test_payment_reconciled','booking',$booking,['payment_id'=>$e['payment_id'],'status'=>$status,'source'=>'authenticated_session_api']);
        $conn->commit();
        return 'Booking '.$booking.': PayMongo confirmed a TEST payment. Local status updated to '.$status.'. No new charge or refund was made.';
    } catch (Throwable $error) {
        $conn->rollback();throw $error;
    }
}

function omgCloseTestCheckout(mysqli $conn, int $booking, int $owner): string {
    if (!str_starts_with(PAYMONGO_SECRET_KEY, 'sk_test_')) throw new RuntimeException('This recovery action is available only for the currently saved TEST account.');
    $lock = $conn->query("SELECT GET_LOCK('omg_payment_config',10) ok")->fetch_assoc();
    if ((int)$lock['ok'] !== 1) throw new RuntimeException('Checkout is busy. Try again.');
    try {
        $latest = savedPaymentConfig();
        if ($latest && ($latest['key'] !== PAYMONGO_SECRET_KEY || $latest['webhook'] !== PAYMONGO_WEBHOOK_SECRET)) throw new RuntimeException('Settings changed. Reload this page.');
        $row = null;
        foreach (omgOpenCheckouts($conn) as $candidate) {
            if ((int)$candidate['booking_id'] === $booking) { $row = $candidate; break; }
        }
        if (!$row) throw new RuntimeException('This booking no longer needs closure. Reload the page.');
        $session = (string)$row['session_id'];
        $remote = omgSessionRequest($session);
        if (($remote['id'] ?? '') !== $session) throw new RuntimeException('Provider session ID mismatch.');
        foreach (($remote['attributes']['payments'] ?? []) as $payment) {
            if (($payment['attributes']['status'] ?? '') === 'paid') {
                return omgRecordVerifiedTestPayment($conn, $remote, $booking);
            }
        }
        $a = omgCheckUnpaidTestSession($remote, $session, $booking);
        if ($a['status'] === 'active') {
            // Provider rejects expiration if a payment wins the race or is processing.
            $a = omgCheckUnpaidTestSession(omgSessionRequest($session, true), $session, $booking);
        }
        if ($a['status'] !== 'expired') throw new RuntimeException('PayMongo did not confirm expiration. No closure was recorded.');
        setSetting($conn, omgClosureName($session), json_encode([
            'session_id'=>$session, 'booking_id'=>$booking, 'status'=>'expired',
            'livemode'=>false, 'checked_at'=>date(DATE_ATOM)
        ], JSON_THROW_ON_ERROR), $owner);
        audit($conn, 'paymongo_test_checkout_expired', 'booking', $booking, ['session_id'=>$session]);
        return 'Booking '.$booking.': unpaid TEST checkout confirmed closed by PayMongo. History preserved. Use a new booking after switching accounts.';
    } finally { $conn->query("SELECT RELEASE_LOCK('omg_payment_config')"); }
}

$message=(string)($_SESSION['payment_notice']??'');unset($_SESSION['payment_notice']);$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 verifyCsrf();
 try {
    $id=(int)$_SESSION['user_id'];confirmPassword($conn,$id,(string)($_POST['password']??''));
    if(!verifySecondFactor($conn,$id,(string)($_POST['code']??'')))throw new RuntimeException('Enter a fresh authenticator code or unused recovery code.');
    $action=(string)($_POST['action']??'verify');
    $key=trim((string)($_POST['api_key']??''));$secret=trim((string)($_POST['webhook_secret']??''));
    if($key==='')$key=PAYMONGO_SECRET_KEY;if($secret==='')$secret=PAYMONGO_WEBHOOK_SECRET;
    if($action==='close_test'){
        if(!isset($_POST['confirm_close']))throw new RuntimeException('Confirm that the selected test checkout should be closed.');
        $booking=(int)($_POST['close_booking']??0);
        $_SESSION['payment_notice']=omgCloseTestCheckout($conn,$booking,$id);
    }elseif($action==='verify'){
        $verified=checkMerchantConnection(PAYMONGO_SECRET_KEY,PAYMONGO_WEBHOOK_SECRET);
        setSetting($conn,'payment_connection_check',json_encode($verified),$id);
        audit($conn,'payment_connection_verified','settings');
        $_SESSION['payment_notice']='Connected successfully. API credentials and webhook registration verified. Complete a payment test to verify delivery; payout readiness is checked separately in PayMongo.';
    }elseif($action==='save'){
        $enabled=isset($_POST['enabled']);
        $methods=array_values(array_intersect(['card','gcash','paymaya','qrph'],(array)($_POST['methods']??[])));
        if(!$methods)throw new RuntimeException('Choose at least one account-enabled payment method.');
        if(str_starts_with($key,'sk_live_') && !isset($_POST['live_confirm']))throw new RuntimeException('Confirm owner approval and live-payment readiness before saving a live key.');
        $verified=checkMerchantConnection($key,$secret);
        $lock=$conn->query("SELECT GET_LOCK('omg_payment_config',10) ok")->fetch_assoc();
        if((int)$lock['ok']!==1)throw new RuntimeException('Checkout is busy. Try again shortly.');
        try {
            $latest=savedPaymentConfig();
            if($latest && ($latest['key']!==PAYMONGO_SECRET_KEY || $latest['webhook']!==PAYMONGO_WEBHOOK_SECRET))throw new RuntimeException('Settings changed in another session. Reload before saving.');
            if($key!==PAYMONGO_SECRET_KEY || $secret!==PAYMONGO_WEBHOOK_SECRET){
                $pending=count(omgOpenCheckouts($conn));
                if($pending>0)throw new RuntimeException('Unresolved online checkouts exist. Reconcile them with PayMongo before changing merchant credentials or mode. Do not delete payment records to bypass this check.');
            }
            audit($conn,'payment_configuration_change_requested','settings',null,['mode'=>str_starts_with($key,'sk_live_')?'live':'test','enabled'=>$enabled]);
            savePaymentConfig(['key'=>$key,'webhook'=>$secret,'methods'=>implode(',',$methods),'enabled'=>$enabled]);
            setSetting($conn,'payment_connection_check',json_encode($verified),$id);
        } finally {$conn->query("SELECT RELEASE_LOCK('omg_payment_config')");}
        $_SESSION['payment_notice']='Connected successfully. Verified payment settings saved. Payout destination and live readiness must still be confirmed in PayMongo.';
    }else throw new RuntimeException('Invalid action.');
    redirectTo('payment-settings.php');
 }catch(Throwable $e){$error=$e instanceof RuntimeException?$e->getMessage():'Settings could not be saved. Contact the administrator.';}
}
$check=json_decode(getSetting($conn,'payment_connection_check','{}'),true)?:[];
$matches=isset($check['fingerprint']) && hash_equals($check['fingerprint'],paymentConfigFingerprint(PAYMONGO_SECRET_KEY,PAYMONGO_WEBHOOK_SECRET));
$delivery=json_decode(getSetting($conn,'payment_verified_delivery','{}'),true)?:[];
$delivered=isset($delivery['fingerprint'])&&hash_equals($delivery['fingerprint'],paymentConfigFingerprint(PAYMONGO_SECRET_KEY,PAYMONGO_WEBHOOK_SECRET));
$mode=str_starts_with(PAYMONGO_SECRET_KEY,'sk_live_')?'LIVE — real payments':(str_starts_with(PAYMONGO_SECRET_KEY,'sk_test_')?'TEST — simulated card payments':'Not configured');
$openCheckouts=omgOpenCheckouts($conn);
header('Cache-Control: no-store, private');header('Referrer-Policy: no-referrer');
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Owner Payments | Oh My Gracious</title><link rel="stylesheet" href="css/style.css"></head><body><header class="navbar"><div class="logo"><img src="assets/oh-my-gracious-logo.png" class="salon-logo-image" alt="" loading="eager"><span class="salon-brand-title">Oh My Gracious<small>Owner Console</small></span></div><nav><a href="super-admin-dashboard.php">Dashboard</a><a href="revenue-reports.php">Revenue</a><a href="staff-security.php">Security</a><a href="logout.php">Sign out</a><?php include __DIR__ . '/includes/notification-bell.php'; ?></nav></header><main class="page-wrap narrow"><h1>Online payment settings</h1><p>Connect the salon owner's PayMongo merchant account. Customer payment methods and the owner's payout destination are separate.</p>
<?php if($message):?><div class="alert success"><?=h($message)?></div><?php endif;?><?php if($error):?><div class="alert error"><?=h($error)?></div><?php endif;?>
<section class="panel"><h2>Connection status</h2><p><strong>Mode:</strong> <?=h($mode)?></p><p><strong>New online checkouts:</strong> <?=paymongoEnabled()?'Enabled':'Disabled'?></p><p><strong>API key:</strong> <?=PAYMONGO_SECRET_KEY!==''?'Stored — hidden':'Not configured'?></p><p><strong>Webhook secret:</strong> <?=PAYMONGO_WEBHOOK_SECRET!==''?'Stored — hidden':'Not configured'?></p><p><strong>Connection check:</strong> <?=$matches?'Verified at '.h($check['checked_at']):'Not verified for the current configuration'?></p><p><strong>Matching paid webhook received:</strong> <?=$delivered?h($delivery['received_at']):'Not yet recorded by Phase 3'?></p><p><strong>Owner payout readiness:</strong> Confirm in PayMongo; this application does not verify bank ownership or settlement.</p><p>Webhook URL: <code style="overflow-wrap:anywhere"><?=h(function_exists('paymentWebhookUrl') ? paymentWebhookUrl() : appUrl('webhooks/paymongo.php'))?></code></p></section>

<section class="panel"><h2>Resolve old test checkouts before switching accounts</h2>
<p>Remaining blockers: <?=count($openCheckouts)?>. Cancelled bookings can still have open online checkout links.</p>
<p>This action uses the CURRENTLY SAVED merchant key to check one session directly with PayMongo. Verified test payments are recorded locally as Paid, or Refund Required for cancelled appointments. Unpaid sessions are closed only when PayMongo confirms expiration. Processing or unknown results remain blocked. No new charges or refunds are made; no booking or payment history is deleted.</p>
<?php if($openCheckouts && str_starts_with(PAYMONGO_SECRET_KEY,'sk_test_')): ?>
<form method="post" class="stack" autocomplete="off"><?=csrfInput()?>
<label>Test booking to resolve<select name="close_booking" required>
<?php foreach($openCheckouts as $row): ?><option value="<?=(int)$row['booking_id']?>">Booking <?=(int)$row['booking_id']?> — <?=h($row['payment_status'])?></option><?php endforeach;?>
</select></label>
<label><input type="checkbox" name="confirm_close" required> Reconcile this test booking: record an existing verified payment, or permanently close its unpaid checkout. I will use a new booking to test the new account.</label>
<label>Current owner password<input type="password" name="password" autocomplete="current-password" required></label>
<label>Fresh authenticator or unused recovery code<input name="code" autocomplete="one-time-code" required></label>
<button class="btn secondary" name="action" value="close_test">Check and resolve selected TEST checkout</button>
</form>
<?php elseif($openCheckouts): ?><p>Live or unconfigured credentials: automatic test closure is unavailable. Reconcile these sessions with their original merchant account.</p>
<?php else: ?><p>No unresolved checkouts remain in this check. You can enter the new credentials below and choose Verify and save settings.</p><?php endif;?>
<p>After closing a checkout, its old payment link cannot be used again. The original booking history remains unchanged.</p>
</section>
<section class="panel"><h2>Verify or update connection</h2><p>Leave secret fields blank to keep current values. Verification makes a read-only PayMongo request and does not charge anyone. Choose only payment methods enabled for the merchant account.</p><form method="post" class="stack" autocomplete="off"><?=csrfInput()?><label>Replacement secret API key<input name="api_key" type="password" autocomplete="new-password" maxlength="255"></label><label>Replacement webhook signing secret<input name="webhook_secret" type="password" autocomplete="new-password" maxlength="255"></label>
<?php foreach(['card'=>'Card','gcash'=>'GCash','paymaya'=>'Maya','qrph'=>'QR Ph'] as $v=>$label):?><label><input type="checkbox" name="methods[]" value="<?=h($v)?>" <?=in_array($v,explode(',',PAYMONGO_PAYMENT_METHODS),true)?'checked':''?>> <?=h($label)?></label><?php endforeach;?>
<label><input type="checkbox" name="enabled" <?=paymongoEnabled()?'checked':''?>> Enable new online checkouts</label><label><input type="checkbox" name="live_confirm"> For LIVE keys: the owner approved this account, payout setup is checked, and the site is ready for an authorized live test.</label><label>Current owner password<input type="password" name="password" autocomplete="current-password" required></label><label>Fresh authenticator or recovery code<input name="code" autocomplete="one-time-code" required></label><button class="btn secondary" name="action" value="verify">Verify current connection</button><button class="btn primary" name="action" value="save">Verify and save settings</button></form><p>Changes are encrypted in private server storage. Existing pending checkouts block credential or mode changes to protect payment reconciliation.</p></section>
<section class="panel"><h2>Where payments go</h2><p>Real payments belong to the merchant account associated with the live key. Configure the owner's wallet and eligible payout destination in PayMongo. This page does not connect PayPal or transfer money.</p><a class="btn secondary" href="https://dashboard.paymongo.com" target="_blank" rel="noopener noreferrer">Open PayMongo dashboard</a><p>Keep testing with test cards. Do not pay a test QR Ph code using a real bank or wallet app.</p></section></main><script src="js/site-ui.js?v=2" defer></script></body></html>
