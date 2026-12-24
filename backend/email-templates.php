<?php
declare(strict_types=1);
/*
 * Branded Oh My Gracious emails: one card layout, a detailed message per email type.
 * Every email has a plain-text version too (for mail apps that don't show HTML).
 * Table-based markup with inline styles so it looks right in Gmail, Outlook and phone mail apps.
 */
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/mailer.php';

const OMG_SALON_NAME = 'Oh My Gracious Beauty Lounge & Wellness';
const OMG_SALON_ADDRESS = '9027 Antero Soriano Hwy, Brgy. 4 Poblacion, Tanza, Cavite';
const OMG_SALON_PHONE = '0962 815 7801';

function omgEmailEsc(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

/**
 * Build one email. Options:
 *  preheader  short preview line shown in the inbox list
 *  badge      status shown above the title (e.g. "Booking confirmed"); badgeTone: ok|warn|bad|info
 *  title      big heading
 *  greeting   "Hi Ana,"
 *  intro      array of paragraphs
 *  visit      appointment card: ts (unix time), service, technician (optional), muted (true = cancelled look)
 *  details    [label => value] shown as plain rows
 *  total      [label, value] shown as the last, larger row
 *  note       extra information; noteTitle optional
 *  button     [label, url]
 *  after      array of paragraphs after the button
 *  small      fine print (e.g. "didn't request this? ignore it")
 *  where      true = show the salon address with a map link
 * Returns [plainText, html].
 */
function omgEmailRender(array $o): array
{
    $logo = appUrl('assets/oh-my-gracious-logo.png');
    $tones = ['ok' => ['#e3f1e7', '#1f5a36'], 'warn' => ['#fbefd9', '#6f4b0c'], 'bad' => ['#f9e1e1', '#842222'], 'info' => ['#f7e6eb', '#5c2a3c']];
    [$badgeBg, $badgeFg] = $tones[$o['badgeTone'] ?? 'info'] ?? $tones['info'];
    $sans = 'font-family:Helvetica,Arial,sans-serif;'; $serif = "font-family:Georgia,'Times New Roman',serif;";
    $p = fn(string $t) => '<p style="margin:0 0 16px;font-size:16px;line-height:1.6;color:#3b2a30;">' . nl2br(omgEmailEsc($t)) . '</p>';
    $table = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"';

    $h = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<meta name="color-scheme" content="light"><title>' . omgEmailEsc((string)($o['title'] ?? 'Oh My Gracious')) . '</title></head>'
       . '<body style="margin:0;padding:0;background:#f6efeb;' . $sans . '">'
       . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;">' . omgEmailEsc((string)($o['preheader'] ?? '')) . '</div>'
       . $table . ' style="background:#f6efeb;"><tr><td align="center" style="padding:24px 12px 32px;">'
       . $table . ' style="max-width:560px;background:#ffffff;border-radius:16px;overflow:hidden;">'
       // plum header: logo, status and title together, so the message is clear before scrolling
       . '<tr><td align="center" style="background:#5c2a3c;padding:26px 28px 32px;">'
       . '<img src="' . omgEmailEsc($logo) . '" width="132" alt="Oh My Gracious" style="display:block;margin:0 auto 18px;border:0;height:auto;color:#ffffff;font-size:20px;">';
    if (!empty($o['badge'])) $h .= '<span style="display:inline-block;background:' . $badgeBg . ';color:' . $badgeFg . ';font-size:13px;font-weight:bold;padding:6px 14px;border-radius:999px;">' . omgEmailEsc((string)$o['badge']) . '</span>';
    $h .= '<h1 style="margin:14px 0 0;' . $serif . 'font-size:28px;line-height:1.25;font-weight:normal;color:#ffffff;">' . omgEmailEsc((string)($o['title'] ?? '')) . '</h1></td></tr>'
        . '<tr><td style="padding:28px 28px 8px;">';
    if (!empty($o['greeting'])) $h .= $p((string)$o['greeting']);
    foreach ((array)($o['intro'] ?? []) as $para) $h .= $p((string)$para);

    if (!empty($o['visit'])) {
        $v = $o['visit']; $ts = (int)$v['ts']; $off = !empty($v['muted']);
        $tile = $off ? '#8a767c' : '#8e4b5f'; $line = $off ? 'text-decoration:line-through;color:#7a6168;' : 'color:#2b1d22;';
        $h .= $table . ' style="margin:4px 0 20px;background:#fbf4f1;border-radius:12px;"><tr>'
            . '<td width="84" valign="top" style="padding:18px 0 18px 18px;">'
            . '<table role="presentation" width="76" cellpadding="0" cellspacing="0" border="0" style="background:#ffffff;border-radius:10px;overflow:hidden;border:1px solid #e9d9d3;">'
            . '<tr><td align="center" style="background:' . $tile . ';color:#ffffff;font-size:13px;font-weight:bold;padding:5px 0;">' . date('M', $ts) . '</td></tr>'
            . '<tr><td align="center" style="' . $serif . 'font-size:32px;line-height:1;color:#2b1d22;padding:9px 0 3px;">' . date('j', $ts) . '</td></tr>'
            . '<tr><td align="center" style="font-size:12px;color:#7a6168;padding:0 0 8px;">' . date('D', $ts) . '</td></tr></table></td>'
            . '<td valign="middle" style="padding:18px;">'
            . '<div style="font-size:22px;line-height:1.25;font-weight:bold;' . $line . '">' . date('g:i A', $ts) . '</div>'
            . '<div style="font-size:14px;line-height:1.5;color:#7a6168;">' . date('l, F j, Y', $ts) . '</div>'
            . '<div style="margin-top:6px;font-size:16px;line-height:1.45;color:#2b1d22;">' . omgEmailEsc((string)$v['service']) . '</div>'
            . (!empty($v['technician']) ? '<div style="font-size:14px;line-height:1.5;color:#7a6168;">with ' . omgEmailEsc((string)$v['technician']) . '</div>' : '')
            . '</td></tr></table>';
    }
    if (!empty($o['details']) || !empty($o['total'])) {
        $h .= $table . ' style="margin:0 0 22px;">';
        foreach ((array)($o['details'] ?? []) as $label => $value) {
            $h .= '<tr><td valign="top" style="padding:9px 12px 9px 0;font-size:14px;line-height:1.5;color:#7a6168;border-bottom:1px solid #f0e5e0;">' . omgEmailEsc((string)$label) . '</td>'
                . '<td valign="top" align="right" style="padding:9px 0;font-size:14px;line-height:1.5;color:#2b1d22;border-bottom:1px solid #f0e5e0;word-break:break-word;">' . nl2br(omgEmailEsc((string)$value)) . '</td></tr>';
        }
        if (!empty($o['total'])) $h .= '<tr><td style="padding:14px 12px 0 0;font-size:16px;font-weight:bold;color:#2b1d22;">' . omgEmailEsc((string)$o['total'][0]) . '</td>'
            . '<td align="right" style="padding:14px 0 0;font-size:20px;font-weight:bold;color:#5c2a3c;white-space:nowrap;">' . omgEmailEsc((string)$o['total'][1]) . '</td></tr>';
        $h .= '</table>';
    }
    if (!empty($o['button'])) {
        [$bl, $bu] = $o['button'];
        $h .= $table . ' style="margin:0 0 24px;"><tr><td align="center" style="background:#8e4b5f;border-radius:10px;">'
            . '<a href="' . omgEmailEsc((string)$bu) . '" style="display:block;padding:15px 20px;color:#ffffff;font-size:16px;font-weight:bold;text-decoration:none;">' . omgEmailEsc((string)$bl) . '</a></td></tr></table>';
    }
    if (!empty($o['note'])) {
        $h .= $table . ' style="margin:0 0 20px;"><tr><td style="background:' . $badgeBg . ';border-radius:10px;padding:14px 18px;font-size:15px;line-height:1.6;color:#2b1d22;">'
            . (!empty($o['noteTitle']) ? '<strong style="color:' . $badgeFg . ';">' . omgEmailEsc((string)$o['noteTitle']) . '</strong><br>' : '')
            . nl2br(omgEmailEsc((string)$o['note'])) . '</td></tr></table>';
    }
    foreach ((array)($o['after'] ?? []) as $para) $h .= $p((string)$para);
    $map = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode(OMG_SALON_NAME . ', ' . OMG_SALON_ADDRESS);
    if (!empty($o['where'])) $h .= '<p style="margin:0 0 20px;font-size:15px;line-height:1.6;color:#3b2a30;"><strong>Where to go</strong><br>' . omgEmailEsc(OMG_SALON_ADDRESS) . '<br><a href="' . omgEmailEsc($map) . '" style="color:#8e4b5f;">Open in Google Maps</a></p>';
    if (!empty($o['small'])) $h .= '<p style="margin:0 0 20px;font-size:13px;line-height:1.55;color:#7a6168;word-break:break-word;">' . nl2br(omgEmailEsc((string)$o['small'])) . '</p>';
    $h .= '</td></tr>'
       // footer
       . '<tr><td align="center" style="background:#fbf4f1;padding:20px 28px;font-size:13px;line-height:1.65;color:#7a6168;">'
       . '<strong style="color:#5c2a3c;">' . omgEmailEsc(OMG_SALON_NAME) . '</strong><br>'
       . omgEmailEsc(OMG_SALON_ADDRESS) . '<br>' . omgEmailEsc(OMG_SALON_PHONE) . '<br>'
       . '<a href="' . omgEmailEsc(appUrl('')) . '" style="color:#8e4b5f;">Visit our website</a>'
       . '</td></tr></table>'
       . '<p style="margin:14px 0 0;font-size:12px;line-height:1.5;color:#7a6168;">You received this because of activity on your Oh My Gracious account.</p>'
       . '</td></tr></table></body></html>';

    // plain-text version
    $t = strtoupper((string)($o['title'] ?? '')) . "\n\n";
    if (!empty($o['greeting'])) $t .= $o['greeting'] . "\n\n";
    foreach ((array)($o['intro'] ?? []) as $para) $t .= $para . "\n\n";
    if (!empty($o['visit'])) {
        $ts = (int)$o['visit']['ts'];
        $t .= date('l, F j, Y', $ts) . ' at ' . date('g:i A', $ts) . "\n" . $o['visit']['service'] . (!empty($o['visit']['technician']) ? ' with ' . $o['visit']['technician'] : '') . "\n\n";
    }
    foreach ((array)($o['details'] ?? []) as $label => $value) $t .= $label . ': ' . $value . "\n";
    if (!empty($o['total'])) $t .= $o['total'][0] . ': ' . $o['total'][1] . "\n";
    if (!empty($o['details']) || !empty($o['total'])) $t .= "\n";
    if (!empty($o['note'])) $t .= (!empty($o['noteTitle']) ? $o['noteTitle'] . ': ' : '') . $o['note'] . "\n\n";
    if (!empty($o['button'])) $t .= $o['button'][0] . ': ' . $o['button'][1] . "\n\n";
    foreach ((array)($o['after'] ?? []) as $para) $t .= $para . "\n\n";
    if (!empty($o['small'])) $t .= $o['small'] . "\n\n";
    $t .= OMG_SALON_NAME . "\n" . OMG_SALON_ADDRESS . "\n" . OMG_SALON_PHONE . "\n";
    return [$t, $h];
}

function omgSendEmail(string $to, string $subject, array $options): bool
{
    [$text, $html] = omgEmailRender($options);
    return sendAppMail($to, $subject, $text, $html);
}

function omgFirstName(?string $full): string { $f = trim((string)strtok((string)$full, ' ')); return $f !== '' ? $f : 'there'; }

/* ---------------- account emails ---------------- */

function omgVerifyEmailContent(string $to, string $name, string $url, bool $welcome): array
{
    return [$welcome ? 'Welcome to Oh My Gracious! Please verify your email' : 'Verify your Oh My Gracious email', [
        'preheader' => 'One tap to activate your account. The link works for 1 hour.',
        'badge' => 'One last step', 'badgeTone' => 'info',
        'title' => $welcome ? 'Welcome to Oh My Gracious' : 'Verify your email address',
        'greeting' => 'Hi ' . omgFirstName($name) . ',',
        'intro' => [$welcome ? 'Thank you for creating an account. Tap the button to confirm that ' . $to . ' is your email, then sign in and book your first visit.' : 'Here is a new link to confirm that ' . $to . ' is your email address.'],
        'button' => ['Verify my email', $url],
        'note' => $welcome ? "Try nail colors and designs on your own hand with your camera.\nBook a visit and pay online with PayPal or QR Ph.\nSee your bookings and receipts in one place." : '',
        'noteTitle' => 'What you can do with your account',
        'small' => "The link works for 1 hour. If the button does not work, copy this link into your browser:\n$url\n\nDid not create an account? You can ignore this email.",
    ]];
}

function emailVerifyAccount(string $to, string $name, string $url, bool $welcome = true): bool
{
    return omgSendEmail($to, ...omgVerifyEmailContent($to, $name, $url, $welcome));
}

function emailPasswordReset(string $to, string $name, string $url): bool
{
    return omgSendEmail($to, 'Reset your Oh My Gracious password', [
        'preheader' => 'Use this link within 1 hour to choose a new password.',
        'badge' => 'Password reset', 'badgeTone' => 'warn',
        'title' => 'Reset your password',
        'greeting' => 'Hi ' . omgFirstName($name) . ',',
        'intro' => ['We received a request to reset the password for your Oh My Gracious account. Choose a new password using the button below.'],
        'button' => ['Choose a new password', $url],
        'details' => ['Account email' => $to, 'Requested' => date('M j, Y, g:i A'), 'Link expires' => 'in 1 hour, after one use'],
        'note' => 'If you did not ask for this, ignore this email and your password stays the same. If it keeps happening, contact the salon.',
        'noteTitle' => 'Not you?',
        'small' => "Button not working? Copy this link into your browser:\n$url",
    ]);
}

function emailPasswordChanged(string $to, string $name): bool
{
    return omgSendEmail($to, 'Your Oh My Gracious password was changed', [
        'preheader' => 'A quick security notice about your account.',
        'badge' => 'Security notice', 'badgeTone' => 'warn',
        'title' => 'Your password was changed',
        'greeting' => 'Hi ' . omgFirstName($name) . ',',
        'intro' => ['The password for your Oh My Gracious account was just changed. You will need the new password the next time you sign in.'],
        'details' => ['Account email' => $to, 'Changed' => date('M j, Y, g:i A')],
        'note' => 'If you did not make this change, reset your password right away from the sign-in page and call the salon at ' . OMG_SALON_PHONE . '.',
        'noteTitle' => 'Not you?',
        'button' => ['Go to sign in', appUrl('login.html')],
    ]);
}

/* ---------------- booking emails ---------------- */

/** Everything a booking email shows, in one query. */
function omgBookingForEmail(mysqli|PgMysqliConnection $conn, int $bookingId): ?array
{
    $s = $conn->prepare("SELECT b.id,b.user_id,b.service_type,b.booking_date,b.booking_time,b.amount,b.amount_is_estimate,b.status,b.notes,b.status_reason,
        u.email,u.full_name,p.status pay_status,p.method pay_method,p.amount pay_amount,p.reference_number,
        (SELECT t.full_name FROM technician_assignments a JOIN technicians t ON t.id=a.technician_id WHERE a.booking_id=b.id LIMIT 1) technician
        FROM bookings b JOIN users u ON u.id=b.user_id LEFT JOIN payments p ON p.booking_id=b.id WHERE b.id=?");
    $s->bind_param('i', $bookingId); $s->execute();
    $row = $s->get_result()->fetch_assoc();
    return $row ?: null;
}

function omgPaymentLabel(array $b): string
{
    $m = ['QRPH_VERIFIED' => 'QR Ph (GCash/Maya)', 'Online' => 'Pay online', 'Cash' => 'Cash at the salon', 'GCash' => 'GCash (online)', 'PayMaya' => 'Maya (online)', 'Card' => 'Card (online)', 'PayPal' => 'PayPal (online)'];
    $method = $m[(string)($b['pay_method'] ?? '')] ?? (string)($b['pay_method'] ?? 'Pay online');
    $status = (string)($b['pay_status'] ?? 'To Pay');
    return $method . ' · ' . ($status === 'To Pay' ? 'Not paid yet' : $status);
}

function omgBookingVisit(array $b, bool $muted = false): array
{
    return ['ts' => (int)strtotime($b['booking_date'] . ' ' . $b['booking_time']), 'service' => (string)$b['service_type'], 'technician' => (string)($b['technician'] ?? ''), 'muted' => $muted];
}

function omgBookingDetails(array $b, bool $withPayment = true): array
{
    $d = ['Booking' => '#' . $b['id']];
    if ($withPayment) $d['Payment'] = omgPaymentLabel($b);
    if (!empty($b['notes'])) $d['Your notes'] = mb_strimwidth((string)$b['notes'], 0, 180, '…');
    return $d;
}

function omgPeso(float $n): string { return '₱' . number_format($n, 2); }

/**
 * Subject and content of a booking email (pure, so it can be previewed and tested). $type: received | approved |
 * rejected | cancelled_salon | cancelled_customer | reminder | completed | no_show. Null for an unknown type.
 */
function omgBookingEmailContent(array $b, string $type, string $reason = '', int $cancelMinutes = 15): ?array
{
    $ts = (int)strtotime($b['booking_date'] . ' ' . $b['booking_time']);
    $when = date('D, M j', $ts) . ' at ' . date('g:i A', $ts);
    $history = appUrl('booking-history.php'); $book = appUrl('booking.php');
    $estimate = !empty($b['amount_is_estimate']);
    $paid = ($b['pay_status'] ?? '') === 'Paid';
    $unpaid = in_array((string)($b['pay_status'] ?? 'To Pay'), ['To Pay', 'Pending Online Payment'], true);
    $total = [$estimate ? 'Starting price' : 'Total', omgPeso((float)$b['amount'])];
    $payUrl = appUrl('pay-online.php?id=' . (int)$b['id']);
    $rangeNote = $estimate ? "\nThe final price is confirmed at the salon. If it is higher than the starting price, you settle the difference with the receptionist." : '';
    $c = match ($type) {
        'received' => ['We got your booking for ' . $when, [
            'preheader' => $unpaid ? 'Pay online to confirm it.' : 'We will email you once it is confirmed.',
            'badge' => $unpaid ? 'Waiting for payment' : 'Request received', 'badgeTone' => 'warn', 'title' => $unpaid ? 'Pay online to confirm your visit' : 'We got your booking',
            'intro' => [$unpaid ? 'Your time slot is reserved. Your booking is confirmed as soon as we receive your payment.' : 'We received your booking and will confirm it shortly.'],
            'visit' => omgBookingVisit($b), 'details' => omgBookingDetails($b), 'total' => $total,
            'button' => $unpaid ? ['Pay now', $payUrl] : ['View my booking', $history],
            'note' => 'Already paid? You can ignore the payment part of this email.' . "\nYou can cancel in Booking History within " . $cancelMinutes . ' minutes after booking, as long as it is not paid yet.' . $rangeNote,
            'noteTitle' => 'Good to know',
        ]],
        'approved' => ['Your booking is confirmed for ' . $when, [
            'preheader' => 'See you on ' . $when . '.',
            'badge' => 'Booking confirmed', 'badgeTone' => 'ok', 'title' => 'See you on ' . date('F j', $ts),
            'intro' => ['Your appointment is confirmed.'],
            'visit' => omgBookingVisit($b), 'details' => omgBookingDetails($b), 'total' => $total,
            'button' => $unpaid ? ['Pay now', $payUrl] : ['View my booking', $history],
            'note' => 'Please arrive 5 to 10 minutes early. We may release your slot if you have not checked in 50 minutes after the start time.' . "\nNeed to change something? Call us at " . OMG_SALON_PHONE . '.' . $rangeNote,
            'noteTitle' => 'Before your visit', 'where' => true,
        ]],
        'rejected' => ['We could not accept your booking for ' . $when, [
            'preheader' => 'Please choose another time.',
            'badge' => 'Not accepted', 'badgeTone' => 'bad', 'title' => 'We could not accept this booking',
            'intro' => ['We are sorry, the salon could not accept the booking below.'],
            'visit' => omgBookingVisit($b, true),
            'note' => $reason !== '' ? $reason : 'The requested time is no longer available.', 'noteTitle' => 'Reason from the salon',
            'button' => ['Choose another time', $book],
            'after' => $paid ? ['You already paid for this booking. The salon will contact you about your refund.'] : [],
        ]],
        'cancelled_salon' => ['Your booking for ' . $when . ' was cancelled', [
            'preheader' => 'The salon cancelled this appointment.',
            'badge' => 'Cancelled by the salon', 'badgeTone' => 'bad', 'title' => 'Your appointment was cancelled',
            'intro' => ['We are sorry, the salon had to cancel the appointment below.'],
            'visit' => omgBookingVisit($b, true),
            'note' => $reason !== '' ? $reason : 'Please contact the salon for details.', 'noteTitle' => 'Reason from the salon',
            'button' => ['Book a new time', $book],
            'after' => $paid ? ['You already paid for this booking. The salon will contact you about your refund.'] : [],
        ]],
        'cancelled_customer' => ['You cancelled your booking for ' . $when, [
            'preheader' => 'Your time slot has been released.',
            'badge' => 'Cancelled', 'badgeTone' => 'warn', 'title' => 'Your booking is cancelled',
            'intro' => ['We cancelled the appointment below, as you asked.'],
            'visit' => omgBookingVisit($b, true),
            'button' => ['Book another visit', $book],
            'small' => 'Did not cancel this yourself? Call the salon right away at ' . OMG_SALON_PHONE . '.',
        ]],
        'reminder' => ['Reminder: your appointment is tomorrow at ' . date('g:i A', $ts), [
            'preheader' => $b['service_type'] . ', ' . $when . '.',
            'badge' => 'Tomorrow at ' . date('g:i A', $ts), 'badgeTone' => 'info', 'title' => 'See you tomorrow',
            'intro' => ['This is a reminder of your visit.'],
            'visit' => omgBookingVisit($b), 'details' => omgBookingDetails($b), 'total' => $total,
            'button' => $unpaid ? ['Pay now', $payUrl] : ['View my booking', $history],
            'note' => 'Arrive 5 to 10 minutes early.' . "\nCannot make it? Call us at " . OMG_SALON_PHONE . ' so someone else can take the slot.',
            'noteTitle' => 'Before your visit', 'where' => true,
        ]],
        'completed' => ['Thank you for visiting Oh My Gracious', [
            'preheader' => 'We hope you love the results.',
            'badge' => 'Visit completed', 'badgeTone' => 'ok', 'title' => 'Thank you for your visit',
            'intro' => ['We hope you love the results. Here is a summary of your visit.'],
            'visit' => omgBookingVisit($b), 'details' => omgBookingDetails($b), 'total' => $total,
            'button' => ['Book your next visit', $book],
            'after' => ['Want a new color next time? Try shades and designs on your own hand on our website before you book.'],
        ]],
        'no_show' => ['We missed you on ' . date('D, M j', $ts), [
            'preheader' => 'Your appointment was marked as missed.',
            'badge' => 'Missed appointment', 'badgeTone' => 'warn', 'title' => 'We missed you',
            'intro' => ['You were not checked in for the appointment below, so it was marked as missed and the slot was released.'],
            'visit' => omgBookingVisit($b, true),
            'button' => ['Book a new time', $book],
        ]],
        default => null,
    };
    if ($c) $c[1]['greeting'] = 'Hi ' . omgFirstName((string)$b['full_name']) . ',';
    return $c;
}

/** Send the email for a booking event (types above). Never throws; returns whether it was sent. */
function sendBookingEmail(mysqli|PgMysqliConnection $conn, int $bookingId, string $type, string $reason = ''): bool
{
    try {
        $b = omgBookingForEmail($conn, $bookingId);
        if (!$b || !filter_var((string)$b['email'], FILTER_VALIDATE_EMAIL)) return false;
        $c = omgBookingEmailContent($b, $type, trim($reason !== '' ? $reason : (string)($b['status_reason'] ?? '')), (int)getSetting($conn, 'customer_cancel_cutoff_minutes', '15'));
        return $c ? omgSendEmail((string)$b['email'], $c[0], $c[1]) : false;
    } catch (Throwable $e) {
        error_log('Booking email skipped (' . get_class($e) . ').');
        return false;
    }
}

/** Subject and content of the receipt email. */
function omgReceiptEmailContent(array $b): array
{
    $d = ['Booking' => '#' . $b['id'], 'Service' => (string)$b['service_type'], 'Appointment' => date('M j, Y, g:i A', strtotime($b['booking_date'] . ' ' . $b['booking_time']))];
    $d['Paid with'] = explode(' · ', omgPaymentLabel($b))[0];
    if (!empty($b['reference_number'])) $d['Reference'] = (string)$b['reference_number'];
    $d['Date paid'] = date('M j, Y, g:i A');
    $paid = (float)($b['pay_amount'] ?? $b['amount']);
    if ($paid < (float)$b['amount']) $d['Service total'] = omgPeso((float)$b['amount']);
    return ['Your receipt for booking #' . $b['id'], [
        'preheader' => 'We received ' . omgPeso($paid) . ' for ' . $b['service_type'] . '.',
        'badge' => 'Paid', 'badgeTone' => 'ok', 'title' => 'Thank you for your payment',
        'greeting' => 'Hi ' . omgFirstName((string)$b['full_name']) . ',',
        'intro' => ['We received your payment. Keep this email as your receipt.'],
        'details' => $d, 'total' => ['Amount paid', omgPeso($paid)],
        'button' => ['View or print receipt', appUrl('receipt.php?id=' . $b['id'])],
        'note' => !empty($b['amount_is_estimate']) ? 'You paid the starting price. If the final price is higher, you settle the difference with the receptionist on the day.' : '',
        'small' => 'Online payments are normally non-refundable if you cancel, except as required by law.',
    ]];
}

/** Receipt email with the full payment breakdown. */
function sendReceiptEmail(mysqli|PgMysqliConnection $conn, int $bookingId): bool
{
    try {
        $b = omgBookingForEmail($conn, $bookingId);
        if (!$b || !filter_var((string)$b['email'], FILTER_VALIDATE_EMAIL)) return false;
        return omgSendEmail((string)$b['email'], ...omgReceiptEmailContent($b));
    } catch (Throwable $e) {
        error_log('Receipt email skipped (' . get_class($e) . ').');
        return false;
    }
}
