<?php
declare(strict_types=1);
/*
 * PayPal webhook (backup when the customer closes the page before returning).
 * The message is only a hint: its signature is checked with PayPal, then the order is read again
 * from PayPal and verified before anything changes.
 */
define('OMG_SERVER_WEBHOOK', true);
require_once __DIR__ . '/../backend/paypal-helper.php';
header('Content-Type: application/json; charset=utf-8');
function out(int $c): never { http_response_code($c); echo json_encode(['ok' => $c < 300]); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(405);
$raw = file_get_contents('php://input', false, null, 0, 262145) ?: '';
if (strlen($raw) > 262144) out(413);
$headers = array_change_key_case(function_exists('getallheaders') ? (getallheaders() ?: []) : [], CASE_LOWER);
if (!paypalEnabled($conn) || !paypalWebhookValid($raw, $headers)) out(401);
$e = json_decode($raw, true);
$type = (string)($e['event_type'] ?? '');
$res = (array)($e['resource'] ?? []);
$orderId = match ($type) {
    'CHECKOUT.ORDER.APPROVED', 'CHECKOUT.ORDER.COMPLETED' => (string)($res['id'] ?? ''),
    'PAYMENT.CAPTURE.COMPLETED' => (string)($res['supplementary_data']['related_ids']['order_id'] ?? ''),
    default => '',
};
if ($orderId === '' || !preg_match('/^[A-Z0-9]{5,40}$/', $orderId)) out(200);
$s = $conn->prepare('SELECT booking_id FROM paypal_orders WHERE order_id=?');
$s->bind_param('s', $orderId); $s->execute(); $row = $s->get_result()->fetch_assoc();
if (!$row) out(200);
$r = paypalCaptureForBooking($conn, (int)$row['booking_id'], null, $orderId);
out(in_array($r, ['paid', 'already', 'pending'], true) ? 200 : 503);
