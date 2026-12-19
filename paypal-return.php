<?php
declare(strict_types=1);
/* PayPal sends the customer back here with ?token=<order id>. The server captures and checks the payment. */
require_once __DIR__ . '/backend/authorization.php';
require_once __DIR__ . '/backend/paypal-helper.php';
requireCustomer();
header('Cache-Control: no-store');
$bid = (int)($_GET['booking_id'] ?? 0);
$token = (string)($_GET['token'] ?? '');
if ($bid <= 0 || !preg_match('/^[A-Z0-9]{5,40}$/', $token)) redirectTo('booking-history.php?error=' . urlencode('Missing PayPal details.'));
$r = paypalCaptureForBooking($conn, $bid, (int)$_SESSION['user_id'], $token);
if ($r === 'paid' || $r === 'already') redirectTo('receipt.php?id=' . $bid . '&paid=paypal');
if ($r === 'pending') redirectTo('booking-history.php?error=' . urlencode('PayPal is still processing this payment. It will be marked paid automatically. Please do not pay again.'));
redirectTo('booking-history.php?error=' . urlencode($r));
