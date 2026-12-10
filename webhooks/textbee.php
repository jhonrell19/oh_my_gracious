<?php
declare(strict_types=1);
// Incoming texts on the salon phone, forwarded by TextBee. Only GCash "you have received" texts are kept.
define('OMG_SERVER_WEBHOOK', true);
require_once __DIR__ . '/../backend/config.php';
require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/gcash-auto.php';
header('Content-Type: application/json; charset=utf-8');
function tbRespond(int $code): never { http_response_code($code); echo json_encode(['ok' => $code < 300]); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') tbRespond(405);
$raw = file_get_contents('php://input', false, null, 0, 65537) ?: '';
if (strlen($raw) > 65536) tbRespond(413);
$secret = (string)env('TEXTBEE_WEBHOOK_SECRET', '');
if (!textbeeSignatureValid($raw, (string)($_SERVER['HTTP_X_TEXTBEE_SIGNATURE'] ?? ''), $secret, time())) tbRespond(401);
$e = json_decode($raw, true);
if (!is_array($e) || ($e['webhookEvent'] ?? '') !== 'MESSAGE_RECEIVED') tbRespond(200);
$sender = (string)($e['sender'] ?? ''); $text = (string)($e['message'] ?? '');
if (!gcashTrustedSender($sender, (string)env('GCASH_SMS_SENDERS', 'GCash'))) {
    // Personal texts are not stored. Log only the sender of payment-looking texts, to spot a renamed GCash sender.
    if (gcashParseReceived($text)) error_log('TextBee: payment-like text from untrusted sender "'.substr(preg_replace('/[^A-Za-z0-9 +_-]/', '', $sender), 0, 30).'" ignored.');
    tbRespond(200);
}
$parsed = gcashParseReceived($text);
if (!$parsed) tbRespond(200);
$key = substr((string)($e['idempotencyKey'] ?? $e['smsId'] ?? hash('sha256', $raw)), 0, 200);
$at = strtotime((string)($e['receivedAt'] ?? '')) ?: time();
try {
    $row = facultyQuery($conn, 'INSERT INTO gcash_inbound(idempotency_key,sender,message,amount_cents,reference,received_at) VALUES(?,?,?,?,?,?) ON CONFLICT DO NOTHING RETURNING id',
        [$key, $sender, mb_substr($text, 0, 1000), $parsed['amount_cents'], $parsed['reference'], date(DATE_ATOM, $at)]);
    if ($row) gcashTryMatch($conn, (int)$row[0]['id']);
} catch (Throwable $err) { error_log('TextBee webhook failed ('.get_class($err).': '.$err->getMessage().').'); tbRespond(500); }
tbRespond(200);
