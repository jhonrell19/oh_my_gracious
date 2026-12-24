<?php

declare(strict_types=1);

/*
 * SMS through TextBee (https://textbee.dev): an Android phone sends the texts from its own number.
 * Settings (Render environment variables):
 *   TEXTBEE_API_KEY    required; texting is off without it
 *   TEXTBEE_DEVICE_ID  optional; which phone to send from (default: the account's default device)
 *   SMS_DAILY_LIMIT    optional; default 45 (TextBee free plan allows 50 a day)
 *   SMS_ENABLED        optional; "false" turns texting off without removing the key
 * Sending never throws: a failed text must not break a booking. Every attempt is logged in sms_log
 * without the message body (it can hold codes and personal details).
 */

require_once __DIR__ . '/helpers.php';

const OMG_SMS_API = 'https://api.textbee.dev/api/v1/gateway/send-sms';

function smsEnabled(): bool
{
    return env('SMS_ENABLED', 'true') !== 'false' && (string)env('TEXTBEE_API_KEY', '') !== '';
}

function smsReady(mysqli|PgMysqliConnection $conn): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try { $ready = omgTableExists($conn, 'sms_log'); } catch (Throwable $e) { $ready = false; }
    return $ready;
}

function smsDailyLimit(): int { return max(1, (int)env('SMS_DAILY_LIMIT', '45')); }

function smsSentToday(mysqli|PgMysqliConnection $conn): int
{
    $s = $conn->prepare("SELECT COUNT(*) n FROM sms_log WHERE status='sent' AND created_at >= ?");
    $start = date('Y-m-d 00:00:00'); $s->bind_param('s', $start); $s->execute();
    return (int)($s->get_result()->fetch_assoc()['n'] ?? 0);
}

function smsLog(mysqli|PgMysqliConnection $conn, ?int $userId, string $phone, string $purpose, string $status, ?string $detail = null): void
{
    try {
        $s = $conn->prepare('INSERT INTO sms_log(user_id,phone,purpose,status,detail) VALUES (?,?,?,?,?)');
        $s->bind_param('issss', $userId, $phone, $purpose, $status, $detail); $s->execute();
    } catch (Throwable $e) { error_log('SMS log failed'); }
}

/** Pure: keep a text to one SMS where possible (160 GSM characters). */
function smsTrim(string $message, int $max = 300): string
{
    $message = trim(preg_replace(['/[^\S\n]+/u', '/ ?\n\s*/u'], [' ', "\n"], $message) ?? '');
    return mb_strlen($message) > $max ? mb_substr($message, 0, $max - 1) . '…' : $message;
}

/**
 * Send one text. $priority 'high' (verification codes) is sent even when the daily cap is reached,
 * up to the provider limit; 'normal' texts are skipped once the cap is reached.
 * Returns true when TextBee accepted the message.
 */
function sendSms(mysqli|PgMysqliConnection $conn, string $phone, string $message, string $purpose, ?int $userId = null, string $priority = 'normal'): bool
{
    $to = normalizePhilippinePhone($phone);
    if ($to === null || !smsEnabled() || !smsReady($conn)) return false;
    try {
        $sent = smsSentToday($conn);
        if ($sent >= smsDailyLimit() + ($priority === 'high' ? 4 : 0)) { smsLog($conn, $userId, $to, $purpose, 'skipped', 'daily limit reached'); return false; }
        $body = ['recipients' => [$to], 'message' => smsTrim($message)];
        $device = (string)env('TEXTBEE_DEVICE_ID', '');
        if ($device !== '') $body['deviceId'] = $device;
        $curl = curl_init((string)env('TEXTBEE_API_URL', OMG_SMS_API));
        if (!$curl) throw new RuntimeException('curl unavailable');
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['content-type: application/json', 'accept: application/json', 'x-api-key: ' . (string)env('TEXTBEE_API_KEY', '')],
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 12, CURLOPT_FOLLOWLOCATION => false,
        ]);
        $response = curl_exec($curl); $code = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE); curl_close($curl);
        if ($response === false || $code < 200 || $code >= 300) {
            // Never log the API key, the message or the provider's response body.
            error_log('TextBee rejected an SMS, HTTP status ' . $code);
            smsLog($conn, $userId, $to, $purpose, 'failed', 'HTTP ' . $code);
            return false;
        }
        smsLog($conn, $userId, $to, $purpose, 'sent');
        return true;
    } catch (Throwable $e) {
        error_log('TextBee unavailable');
        smsLog($conn, $userId, $to, $purpose, 'failed', 'unavailable');
        return false;
    }
}

/** Text the customer of a booking (uses the booking's mobile number). */
function smsBookingCustomer(mysqli|PgMysqliConnection $conn, int $bookingId, string $message, string $purpose): void
{
    try {
        if (!smsEnabled()) return;
        $s = $conn->prepare('SELECT user_id,phone_number FROM bookings WHERE id=?'); $s->bind_param('i', $bookingId); $s->execute();
        $b = $s->get_result()->fetch_assoc();
        if ($b && !empty($b['phone_number'])) sendSms($conn, (string)$b['phone_number'], $message, $purpose, $b['user_id'] !== null ? (int)$b['user_id'] : null);
    } catch (Throwable $e) { error_log('Booking SMS skipped'); }
}

/** "Gel Manicure on Sat, Dec 12, 3:00 PM" for texts. */
function smsBookingLine(mysqli|PgMysqliConnection $conn, int $bookingId): string
{
    $s = $conn->prepare('SELECT service_type,booking_date,booking_time FROM bookings WHERE id=?'); $s->bind_param('i', $bookingId); $s->execute();
    $b = $s->get_result()->fetch_assoc();
    if (!$b) return 'your booking';
    return $b['service_type'] . ' on ' . date('D, M j, g:i A', strtotime($b['booking_date'] . ' ' . $b['booking_time']));
}

/* ---------------- Mobile number verification ---------------- */

const OMG_PHONE_CODE_MINUTES = 10;
const OMG_PHONE_CODE_RESEND_SECONDS = 30;
const OMG_PHONE_CODE_MAX_SENDS = 5;
const OMG_PHONE_CODE_MAX_ATTEMPTS = 5;

function phoneVerificationRequired(mysqli|PgMysqliConnection $conn): bool
{
    return smsEnabled() && smsReady($conn);
}

/**
 * The code comes first and the text stays within one SMS (160 characters), so it arrives as a single message.
 * The last line lets Android Chrome fill the code in by itself.
 */
function phoneCodeText(string $code, string $what = ''): string
{
    $host = (string)parse_url(APP_URL, PHP_URL_HOST);
    return $code . ' is your Oh My Gracious code' . $what . '. Valid for ' . OMG_PHONE_CODE_MINUTES . " minutes. Do not share it.\n@" . $host . ' #' . $code;
}

/** Send a fresh 6-digit code. Throws DomainException with a user-facing reason. */
function sendPhoneCode(mysqli|PgMysqliConnection $conn, int $userId, string $phone, string $usedFor = ''): void
{
    if (!phoneVerificationRequired($conn)) throw new DomainException('Text messages are not set up yet. Ask the salon.');
    if (normalizePhilippinePhone($phone) === null) throw new DomainException('Add a valid mobile number on My account first.');
    $s = $conn->prepare('SELECT * FROM phone_verification_codes WHERE user_id=?'); $s->bind_param('i', $userId); $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $sends = 0;
    if ($row) {
        $last = strtotime((string)$row['last_sent_at']);
        if (time() - $last < OMG_PHONE_CODE_RESEND_SECONDS) throw new DomainException('Wait ' . OMG_PHONE_CODE_RESEND_SECONDS . ' seconds before asking for another code.');
        $sends = date('Y-m-d', $last) === date('Y-m-d') ? (int)$row['sends_today'] : 0;
        if ($sends >= OMG_PHONE_CODE_MAX_SENDS) throw new DomainException('Too many codes today. Try again tomorrow, or ask the salon to help.');
    }
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $hash = password_hash($code, PASSWORD_DEFAULT);
    $expires = date('Y-m-d H:i:s', time() + OMG_PHONE_CODE_MINUTES * 60); $sends++;
    $u = $conn->prepare('INSERT INTO phone_verification_codes(user_id,phone,code_hash,expires_at,attempts,sends_today,last_sent_at) VALUES (?,?,?,?,0,?,now())
        ON CONFLICT (user_id) DO UPDATE SET phone=EXCLUDED.phone,code_hash=EXCLUDED.code_hash,expires_at=EXCLUDED.expires_at,attempts=0,sends_today=EXCLUDED.sends_today,last_sent_at=now()');
    $u->bind_param('isssi', $userId, $phone, $hash, $expires, $sends); $u->execute();
    $what = $usedFor !== '' ? ' to ' . $usedFor : '';
    if (!sendSms($conn, $phone, phoneCodeText($code, $what), $usedFor !== '' ? 'security_code' : 'phone_code', $userId, 'high')) {
        throw new DomainException('The text could not be sent right now. Try again in a few minutes.');
    }
}

/** Check a code; on success mark the user's phone verified. Throws DomainException. */
function verifyPhoneCode(mysqli|PgMysqliConnection $conn, int $userId, string $code): void
{
    $code = preg_replace('/\D/', '', $code) ?? '';
    $s = $conn->prepare('SELECT * FROM phone_verification_codes WHERE user_id=?'); $s->bind_param('i', $userId); $s->execute();
    $row = $s->get_result()->fetch_assoc();
    if (!$row) throw new DomainException('Ask for a code first.');
    if (strtotime((string)$row['expires_at']) < time()) throw new DomainException('That code has expired. Send a new one.');
    if ((int)$row['attempts'] >= OMG_PHONE_CODE_MAX_ATTEMPTS) throw new DomainException('Too many wrong tries. Send a new code.');
    $u = $conn->prepare('UPDATE phone_verification_codes SET attempts=attempts+1 WHERE user_id=?'); $u->bind_param('i', $userId); $u->execute();
    if (strlen($code) !== 6 || !password_verify($code, (string)$row['code_hash'])) throw new DomainException('That code is not right. Check the text and try again.');
    // Only the number the code was sent to is verified.
    $phone = (string)$row['phone'];
    $v = $conn->prepare('UPDATE users SET phone_verified_at=now() WHERE id=? AND phone_number=?'); $v->bind_param('is', $userId, $phone); $v->execute();
    if ($v->affected_rows < 1) throw new DomainException('Your mobile number changed after the code was sent. Send a new code.');
    $d = $conn->prepare('DELETE FROM phone_verification_codes WHERE user_id=?'); $d->bind_param('i', $userId); $d->execute();
}

/* ---------------- Day-before reminders to customers ---------------- */

/** Text customers about tomorrow's appointments, once each, between 8 AM and 8 PM. Never throws. */
function runCustomerReminderSweep(mysqli|PgMysqliConnection $conn): void
{
    try {
        if (!smsReady($conn)) return; // customer_reminders table
        $hour = (int)date('G');
        if ($hour < 8 || $hour >= 20) return; // no reminders at night
        $rows = $conn->query("SELECT b.id FROM bookings b WHERE b.status='Approved' AND b.booking_date=CURRENT_DATE + 1
            AND NOT EXISTS (SELECT 1 FROM customer_reminders r WHERE r.booking_id=b.id) ORDER BY b.booking_time LIMIT 20")->fetch_all(MYSQLI_ASSOC);
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $ins = $conn->prepare('INSERT INTO customer_reminders(booking_id) VALUES (?) ON CONFLICT DO NOTHING RETURNING booking_id');
            $ins->bind_param('i', $id); $ins->execute(); $res = $ins->get_result();
            if (!$res || !$res->fetch_assoc()) continue;
            if (smsEnabled()) smsBookingCustomer($conn, $id, 'Oh My Gracious reminder: ' . smsBookingLine($conn, $id) . ' (tomorrow). Need to change it? Open Booking history on our website.', 'reminder');
            omgAfterResponse(function () use ($conn, $id) { require_once __DIR__ . '/email-templates.php'; sendBookingEmail($conn, $id, 'reminder'); });
        }
    } catch (Throwable $e) { error_log('Customer reminder sweep failed'); }
}
