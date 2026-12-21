<?php
declare(strict_types=1);
/*
 * PayPal Checkout (Orders API v2) for booking payments.
 *
 * Rules (see docs/paypal-setup.md):
 *  - The server sets the amount and creates the order; the browser never decides a booking is paid.
 *  - Only the order saved for this booking can be captured; status, amount, currency and booking
 *    reference in PayPal's own answer are checked before the booking is marked Paid.
 *  - PayPal-Request-Id makes create/capture retries safe (no double charge).
 *  - Live mode needs PAYPAL_MODE=live AND PAYPAL_LIVE_ENABLED=YES. Sandbox payments are test money.
 *  - Keys only come from environment variables.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/payment-validation.php';
require_once __DIR__ . '/faculty.php';
require_once __DIR__ . '/qrph-helper.php';

function paypalClientId(): string { return trim((string)env('PAYPAL_CLIENT_ID', '')); }
function paypalSecret(): string { return trim((string)env('PAYPAL_CLIENT_SECRET', '')); }

/** 'sandbox' or 'live'. Live only when both switches are set. */
function paypalMode(): string
{
    $m = strtolower(trim((string)env('PAYPAL_MODE', 'sandbox')));
    return ($m === 'live' && trim((string)env('PAYPAL_LIVE_ENABLED', '')) === 'YES') ? 'live' : 'sandbox';
}

function paypalTableReady(mysqli|PgMysqliConnection $conn): bool { return omgTableExists($conn, 'paypal_orders'); }

function paypalEnabled(mysqli|PgMysqliConnection $conn): bool
{
    return paypalClientId() !== '' && paypalSecret() !== '' && paypalTableReady($conn);
}

function paypalApiBase(): string
{
    // Local testing only: point at a fake PayPal server.
    $fake = (string)env('PAYPAL_FAKE_API', '');
    if ($fake !== '' && env('APP_ENV', 'production') === 'local') return rtrim($fake, '/');
    return paypalMode() === 'live' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';
}

function paypalApproveHostOk(string $url): bool
{
    $host = (string)parse_url($url, PHP_URL_HOST);
    if (env('APP_ENV', 'production') === 'local' && (string)env('PAYPAL_FAKE_API', '') !== '') return true;
    $want = paypalMode() === 'live' ? 'www.paypal.com' : 'www.sandbox.paypal.com';
    return parse_url($url, PHP_URL_SCHEME) === 'https' && $host === $want;
}

/** Amount PayPal charges. With the defense test charge on, PayPal needs at least PHP 20 (its fixed fee is above PHP 1). */
function paypalChargeCentavos(int $realCentavos): int
{
    $test = paymentChargeCentavos($realCentavos);
    if ($test === $realCentavos) return $realCentavos;
    $min = max(100, (int)env('PAYPAL_TEST_CHARGE_CENTAVOS', '2000'));
    return min($realCentavos, max($test, $min));
}

function paypalPeso(int $cents): string { return intdiv($cents, 100) . '.' . str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT); }

/** Low-level call. $form=true for the token request. Throws on network/HTTP error. */
function paypalRequest(string $method, string $path, ?array $body = null, ?string $requestId = null, bool $tokenCall = false): array
{
    $ch = curl_init(paypalApiBase() . $path);
    $headers = ['Accept: application/json'];
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CUSTOMREQUEST => $method];
    if ($tokenCall) {
        $opts[CURLOPT_USERPWD] = paypalClientId() . ':' . paypalSecret();
        $opts[CURLOPT_POSTFIELDS] = 'grant_type=client_credentials';
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    } else {
        $headers[] = 'Authorization: Bearer ' . paypalToken();
        $headers[] = 'Content-Type: application/json';
        if ($body !== null) $opts[CURLOPT_POSTFIELDS] = json_encode($body ?: new stdClass(), JSON_UNESCAPED_SLASHES);
    }
    if ($requestId) $headers[] = 'PayPal-Request-Id: ' . $requestId;
    $opts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $data = json_decode((string)$raw, true);
    if ($raw === false || !is_array($data)) throw new RuntimeException('PayPal did not answer.');
    if ($code >= 400) {
        $e = new RuntimeException('PayPal error ' . $code . ' ' . (string)($data['name'] ?? $data['error'] ?? ''));
        throw $e;
    }
    return $data;
}

function paypalToken(): string
{
    static $tok = null, $exp = 0;
    if ($tok && $exp > time() + 60) return $tok;
    $file = sys_get_temp_dir() . '/omg-paypal-' . md5(paypalApiBase() . paypalClientId()) . '.json';
    $c = @json_decode((string)@file_get_contents($file), true);
    if (is_array($c) && ($c['exp'] ?? 0) > time() + 60) { [$tok, $exp] = [$c['tok'], $c['exp']]; return $tok; }
    $r = paypalRequest('POST', '/v1/oauth2/token', null, null, true);
    $tok = (string)($r['access_token'] ?? ''); $exp = time() + (int)($r['expires_in'] ?? 300);
    if ($tok === '') throw new RuntimeException('PayPal sign-in failed.');
    @file_put_contents($file, json_encode(['tok' => $tok, 'exp' => $exp]), LOCK_EX); @chmod($file, 0600);
    return $tok;
}

function paypalOrderRow(mysqli|PgMysqliConnection $conn, int $bookingId): ?array
{
    if (!paypalTableReady($conn)) return null;
    $s = $conn->prepare('SELECT * FROM paypal_orders WHERE booking_id=?');
    $s->bind_param('i', $bookingId); $s->execute();
    return $s->get_result()->fetch_assoc() ?: null;
}

/** Real amount still due online for the booking (deposit when terms say so). */
function paypalRealDue(mysqli|PgMysqliConnection $conn, array $b, array $p): int
{
    $terms = bookingTerms($conn, (int)$b['id']);
    $due = (int)round((float)$p['amount'] * 100);
    if ($terms && (int)$terms['deposit_centavos'] < (int)$terms['total_centavos']) {
        if ($due !== (int)$terms['deposit_centavos']) throw new RuntimeException('Deposit amount mismatch.');
    } elseif ($due !== (int)round((float)$b['amount'] * 100)) {
        throw new RuntimeException('Payment amount mismatch.');
    }
    return $due;
}

/** Create (or reuse) the PayPal order for a customer's booking. Returns the PayPal approval URL. */
function paypalStartForBooking(mysqli|PgMysqliConnection $conn, int $bookingId, int $userId): string
{
    if (!paypalEnabled($conn)) throw new RuntimeException('PayPal is not set up.');
    $lockName = 'omg-checkout-' . $bookingId;
    $l = $conn->prepare('SELECT GET_LOCK(?, 5) ok'); $l->bind_param('s', $lockName); $l->execute();
    if ((int)$l->get_result()->fetch_assoc()['ok'] !== 1) throw new RuntimeException('Checkout is already being prepared.');
    try {
        $s = $conn->prepare('SELECT * FROM bookings WHERE id=? AND user_id=?');
        $s->bind_param('ii', $bookingId, $userId); $s->execute(); $b = $s->get_result()->fetch_assoc();
        if (!$b || !in_array($b['status'], ['Pending', 'Approved'], true) || !empty($b['amount_is_estimate'])
            || strtotime($b['booking_date'] . ' ' . $b['booking_time']) <= time()) {
            throw new RuntimeException('This appointment is not eligible for online payment.');
        }
        if (qrphOpenClaim($conn, $bookingId)) throw new RuntimeException('A QR payment report is awaiting staff verification.');
        $s = $conn->prepare('SELECT * FROM payments WHERE booking_id=?');
        $s->bind_param('i', $bookingId); $s->execute(); $p = $s->get_result()->fetch_assoc();
        if (!$p || !in_array($p['status'], ['To Pay', 'Pending Online Payment'], true)) throw new RuntimeException('This payment cannot be collected.');
        // One online checkout per booking: never open PayPal next to a PayMongo checkout (double payment).
        $s = $conn->prepare('SELECT checkout_url FROM payment_checkout_requests WHERE booking_id=? AND checkout_url IS NOT NULL');
        $s->bind_param('i', $bookingId); $s->execute();
        if ($s->get_result()->fetch_assoc() || $p['gateway'] === 'paymongo') {
            throw new RuntimeException('A PayMongo checkout is already open for this booking. Finish it there, or ask the salon to reset it.');
        }
        $real = paypalRealDue($conn, $b, $p);
        $charge = paypalChargeCentavos($real);
        $mode = paypalMode();
        $row = paypalOrderRow($conn, $bookingId);
        if ($row) {
            if ($row['status'] === 'COMPLETED') throw new RuntimeException('This booking is already paid.');
            // Reuse an unfinished order only if it is the same amount and mode and less than 3 hours old.
            if ((int)$row['amount_centavos'] === $charge && $row['mode'] === $mode && strtotime((string)$row['created_at']) > time() - 3 * 3600) {
                return (string)$row['approve_url'];
            }
            // Old order: check it was never paid before replacing it.
            $o = paypalRequest('GET', '/v2/checkout/orders/' . rawurlencode((string)$row['order_id']));
            if (in_array($o['status'] ?? '', ['COMPLETED', 'APPROVED'], true)) {
                return appUrl('paypal-return.php?booking_id=' . $bookingId . '&token=' . rawurlencode((string)$row['order_id']));
            }
        }
        $ref = 'OMG-BOOKING-' . $bookingId;
        $label = 'Booking #' . $bookingId . ' · ' . mb_strimwidth((string)$b['service_type'], 0, 90, '…')
               . ($charge !== $real ? ' (test payment, real price PHP ' . number_format($real / 100, 2) . ')' : '');
        $order = paypalRequest('POST', '/v2/checkout/orders', [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'reference_id' => $ref, 'custom_id' => $ref, 'invoice_id' => $ref . '-' . time(),
                'description' => $label,
                'amount' => ['currency_code' => 'PHP', 'value' => paypalPeso($charge)],
            ]],
            'payment_source' => ['paypal' => ['experience_context' => [
                'brand_name' => 'Oh My Gracious', 'shipping_preference' => 'NO_SHIPPING', 'user_action' => 'PAY_NOW',
                'landing_page' => 'NO_PREFERENCE',
                'return_url' => appUrl('paypal-return.php?booking_id=' . $bookingId),
                'cancel_url' => appUrl('booking-history.php?error=' . rawurlencode('PayPal payment was cancelled. You were not charged.')),
            ]]],
        ], 'omg-order-' . $bookingId . '-' . bin2hex(random_bytes(6)));
        $orderId = (string)($order['id'] ?? '');
        $approve = '';
        foreach ((array)($order['links'] ?? []) as $lnk) if (in_array($lnk['rel'] ?? '', ['payer-action', 'approve'], true)) $approve = (string)$lnk['href'];
        if (!preg_match('/^[A-Z0-9]{5,40}$/', $orderId) || !paypalApproveHostOk($approve)) throw new RuntimeException('Invalid PayPal response.');

        $conn->begin_transaction();
        if ($row) { $s = $conn->prepare("UPDATE paypal_orders SET order_id=?,mode=?,amount_centavos=?,status='CREATED',approve_url=?,capture_id=NULL,created_at=NOW(),updated_at=NOW() WHERE booking_id=?"); $s->bind_param('ssisi', $orderId, $mode, $charge, $approve, $bookingId); }
        else { $s = $conn->prepare('INSERT INTO paypal_orders(booking_id,order_id,mode,amount_centavos,approve_url) VALUES (?,?,?,?,?)'); $s->bind_param('issis', $bookingId, $orderId, $mode, $charge, $approve); }
        $s->execute();
        $s = $conn->prepare("UPDATE payments SET gateway='paypal',method='PayPal',status='Pending Online Payment',reference_number=? WHERE booking_id=?");
        $s->bind_param('si', $orderId, $bookingId); $s->execute();
        $s = $conn->prepare("UPDATE bookings SET payment_method='PayPal',payment_status='Pending Online Payment',payment_reference=? WHERE id=?");
        $s->bind_param('si', $orderId, $bookingId); $s->execute();
        if (facultyReady($conn)) {
            $pm = $mode === 'live' ? 'live' : 'test';
            if (!bookingTerms($conn, $bookingId)) { $t = (int)round((float)$b['amount'] * 100); $st = $conn->prepare('INSERT INTO faculty_booking_terms(booking_id,total_centavos,deposit_centavos,payment_mode) VALUES (?,?,?,?)'); $st->bind_param('iiis', $bookingId, $t, $t, $pm); }
            else { $st = $conn->prepare('UPDATE faculty_booking_terms SET payment_mode=? WHERE booking_id=?'); $st->bind_param('si', $pm, $bookingId); }
            $st->execute();
        }
        audit($conn, 'paypal_order_created', 'booking', $bookingId, ['order_id' => $orderId, 'mode' => $mode, 'amount_centavos' => $charge]);
        $conn->commit();
        return $approve;
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        throw $e;
    } finally {
        $r = $conn->prepare('SELECT RELEASE_LOCK(?)'); $r->bind_param('s', $lockName); $r->execute();
    }
}

/** Check PayPal's order answer against what we saved. Returns [captureId|null, problem|null]. */
function paypalVerifyOrder(array $order, array $row, int $bookingId): array
{
    $unit = $order['purchase_units'][0] ?? [];
    if (($order['id'] ?? '') !== $row['order_id']) return [null, 'Order does not match this booking.'];
    $caps = $unit['payments']['captures'] ?? [];
    $cap = $caps ? $caps[count($caps) - 1] : [];
    // The capture reply carries custom_id on the capture, not on the purchase unit; a full order GET has both.
    if (($unit['custom_id'] ?? ($cap['custom_id'] ?? '')) !== 'OMG-BOOKING-' . $bookingId) return [null, 'Order belongs to another booking.'];
    $amt = $cap['amount'] ?? [];
    if (($amt['currency_code'] ?? '') !== 'PHP' || ($amt['value'] ?? '') !== paypalPeso((int)$row['amount_centavos'])) return [null, 'Amount does not match.'];
    if (($cap['status'] ?? '') === 'PENDING') return [null, 'pending'];
    if (($cap['status'] ?? '') !== 'COMPLETED' || ($order['status'] ?? '') !== 'COMPLETED') return [null, 'Payment not completed.'];
    $id = (string)($cap['id'] ?? '');
    return preg_match('/^[A-Z0-9]{5,40}$/', $id) ? [$id, null] : [null, 'Invalid capture.'];
}

/**
 * Capture the saved order for a booking and mark it paid if PayPal confirms.
 * $userId null = called by the webhook. Returns 'paid' | 'already' | 'pending' | error message.
 */
function paypalCaptureForBooking(mysqli|PgMysqliConnection $conn, int $bookingId, ?int $userId, string $orderId): string
{
    $lockName = 'omg-checkout-' . $bookingId;
    $l = $conn->prepare('SELECT GET_LOCK(?, 10) ok'); $l->bind_param('s', $lockName); $l->execute();
    if ((int)$l->get_result()->fetch_assoc()['ok'] !== 1) return 'Payment is being checked. Refresh in a moment.';
    try {
        $row = paypalOrderRow($conn, $bookingId);
        if (!$row || !hash_equals((string)$row['order_id'], $orderId)) return 'This PayPal order does not belong to this booking.';
        if ($userId !== null) {
            $s = $conn->prepare('SELECT id FROM bookings WHERE id=? AND user_id=?'); $s->bind_param('ii', $bookingId, $userId); $s->execute();
            if (!$s->get_result()->fetch_assoc()) return 'Booking not found.';
        }
        if ($row['status'] === 'COMPLETED') return 'already';
        $order = paypalRequest('GET', '/v2/checkout/orders/' . rawurlencode($orderId));
        if (($order['status'] ?? '') === 'APPROVED') {
            try { paypalRequest('POST', '/v2/checkout/orders/' . rawurlencode($orderId) . '/capture', [], 'omg-capture-' . $orderId); }
            catch (Throwable $e) {} // e.g. already captured
            // Re-read the full order: the capture reply is a short form without the purchase unit's custom_id.
            $order = paypalRequest('GET', '/v2/checkout/orders/' . rawurlencode($orderId));
        }
        [$captureId, $problem] = paypalVerifyOrder($order, $row, $bookingId);
        if ($problem === 'pending') return 'pending';
        if ($problem !== null) { audit($conn, 'paypal_capture_rejected', 'booking', $bookingId, ['order_id' => $orderId, 'reason' => $problem]); return $problem; }

        $conn->begin_transaction();
        $s = $conn->prepare('SELECT status FROM bookings WHERE id=? FOR UPDATE'); $s->bind_param('i', $bookingId); $s->execute(); $b = $s->get_result()->fetch_assoc();
        $s = $conn->prepare('SELECT status,gateway FROM payments WHERE booking_id=? FOR UPDATE'); $s->bind_param('i', $bookingId); $s->execute(); $p = $s->get_result()->fetch_assoc();
        if (!$p || $p['gateway'] !== 'paypal' || in_array($p['status'], ['Paid', 'Refund Required', 'Refunded'], true)) {
            $conn->rollback(); audit($conn, 'paypal_capture_unexpected', 'booking', $bookingId, ['capture_id' => $captureId]);
            return 'This payment needs the salon to check it. Please do not pay again.';
        }
        $s = $conn->prepare("UPDATE paypal_orders SET status='COMPLETED',capture_id=?,updated_at=NOW() WHERE booking_id=?"); $s->bind_param('si', $captureId, $bookingId); $s->execute();
        $status = in_array($b['status'] ?? '', ['Cancelled', 'Rejected', 'No-show'], true) ? 'Refund Required' : 'Paid';
        $s = $conn->prepare("UPDATE payments SET method='PayPal',status=?,paid_at=NOW(),reference_number=? WHERE booking_id=?"); $s->bind_param('ssi', $status, $captureId, $bookingId); $s->execute();
        $s = $conn->prepare("UPDATE bookings SET payment_method='PayPal',payment_status=?,payment_reference=? WHERE id=?"); $s->bind_param('ssi', $status, $captureId, $bookingId); $s->execute();
        // A confirmed online payment approves the booking automatically (panel revision): no separate Approve step.
        if ($status === 'Paid') { $s = $conn->prepare("UPDATE bookings SET status='Approved' WHERE id=? AND status='Pending'"); $s->bind_param('i', $bookingId); $s->execute(); }
        audit($conn, 'paypal_payment_confirmed', 'booking', $bookingId, ['order_id' => $orderId, 'capture_id' => $captureId, 'mode' => $row['mode'], 'status' => $status]);
        $conn->commit();
        if ($status === 'Paid') {
            require_once __DIR__ . '/receipt-notice.php'; sendPaymentReceiptNotice($conn, $bookingId);
            require_once __DIR__ . '/notification-helper.php';
            notifyActiveStaff($conn, 'PayPal payment received', 'Booking #' . $bookingId . ' was paid with PayPal (' . $captureId . ').', 'admin-bookings.php');
        }
        return 'paid';
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        error_log('PayPal capture: ' . get_class($e) . ' ' . $e->getMessage());
        return 'We could not confirm the payment yet. Please do not pay again — refresh Booking History in a minute.';
    } finally {
        $r = $conn->prepare('SELECT RELEASE_LOCK(?)'); $r->bind_param('s', $lockName); $r->execute();
    }
}

/** Webhook signature check with PayPal itself. */
function paypalWebhookValid(string $raw, array $headers): bool
{
    $hookId = trim((string)env('PAYPAL_WEBHOOK_ID', ''));
    if ($hookId === '') return false;
    $h = fn(string $k) => (string)($headers[$k] ?? '');
    try {
        $r = paypalRequest('POST', '/v1/notifications/verify-webhook-signature', [
            'auth_algo' => $h('paypal-auth-algo'), 'cert_url' => $h('paypal-cert-url'),
            'transmission_id' => $h('paypal-transmission-id'), 'transmission_sig' => $h('paypal-transmission-sig'),
            'transmission_time' => $h('paypal-transmission-time'), 'webhook_id' => $hookId,
            'webhook_event' => json_decode($raw, true),
        ]);
        return ($r['verification_status'] ?? '') === 'SUCCESS';
    } catch (Throwable $e) { return false; }
}
