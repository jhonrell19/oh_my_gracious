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
const OMG_SALON_HOURS = 'Mon–Sat, 10:00 AM – 7:00 PM';

function omgEmailEsc(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

/**
 * Build one email. Options:
 *  preheader  short preview line shown in the inbox list
 *  badge      small pill above the title (e.g. "Booking confirmed"); badgeTone: ok|warn|bad|info
 *  title      big heading
 *  greeting   "Hi Ana,"
 *  intro      array of paragraphs
 *  details    [label => value] shown as a receipt-style table
 *  note       highlighted box (reason, warning, tip); noteTitle optional
 *  button     [label, url]
 *  after      array of paragraphs after the button
 *  small      fine print (e.g. "didn't request this? ignore it")
 * Returns [plainText, html].
 */
function omgEmailRender(array $o): array
{
    $logo = appUrl('assets/oh-my-gracious-logo.png');
    $tones = ['ok' => ['#e6f2ea', '#24613b'], 'warn' => ['#fbf0dc', '#7a5410'], 'bad' => ['#f8e3e3', '#8a2626'], 'info' => ['#f1e7ec', '#5c2a3c']];
    [$badgeBg, $badgeFg] = $tones[$o['badgeTone'] ?? 'info'] ?? $tones['info'];
    $p = fn(string $t) => '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#3b2a30;">' . nl2br(omgEmailEsc($t)) . '</p>';

    $h = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<meta name="color-scheme" content="light"><title>' . omgEmailEsc((string)($o['title'] ?? 'Oh My Gracious')) . '</title></head>'
       . '<body style="margin:0;padding:0;background:#f3ebe6;font-family:Helvetica,Arial,sans-serif;">'
       . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;">' . omgEmailEsc((string)($o['preheader'] ?? '')) . '</div>'
       . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3ebe6;"><tr><td align="center" style="padding:28px 12px;">'
       . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:18px;overflow:hidden;border:1px solid #e7d8d2;">'
       // header band
       . '<tr><td style="background:#5c2a3c;padding:22px 28px;" align="left">'
       . '<table role="presentation" cellpadding="0" cellspacing="0"><tr>'
       . '<td style="padding:0;"><img src="' . omgEmailEsc($logo) . '" width="72" alt="Oh My Gracious" style="display:block;border:0;height:auto;"></td>'
       . '<td style="padding-left:14px;color:#ffffff;font-size:18px;font-weight:bold;letter-spacing:.2px;">Oh My Gracious<br><span style="font-size:12px;font-weight:normal;color:#ecd3da;letter-spacing:1.5px;text-transform:uppercase;">Beauty Lounge &amp; Wellness</span></td>'
       . '</tr></table></td></tr>'
       // decorative polish stripe
       . '<tr><td style="height:6px;line-height:6px;font-size:0;background:linear-gradient(90deg,#d98a9b,#c8102e,#a8715a,#9bb09a,#c3aedb);background-color:#d98a9b;">&nbsp;</td></tr>'
       . '<tr><td style="padding:30px 28px 8px;">';
    if (!empty($o['badge'])) $h .= '<span style="display:inline-block;background:' . $badgeBg . ';color:' . $badgeFg . ';font-size:12px;font-weight:bold;padding:5px 12px;border-radius:999px;letter-spacing:.3px;">' . omgEmailEsc((string)$o['badge']) . '</span>';
    $h .= '<h1 style="margin:14px 0 16px;font-size:24px;line-height:1.25;color:#2b1d22;">' . omgEmailEsc((string)($o['title'] ?? '')) . '</h1>';
    if (!empty($o['greeting'])) $h .= $p((string)$o['greeting']);
    foreach ((array)($o['intro'] ?? []) as $para) $h .= $p((string)$para);
    if (!empty($o['details'])) {
        $h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:6px 0 18px;background:#faf5f2;border:1px solid #eadcd6;border-radius:12px;">';
        $i = 0; $n = count($o['details']);
        foreach ($o['details'] as $label => $value) {
            $border = ++$i < $n ? 'border-bottom:1px solid #eadcd6;' : '';
            $h .= '<tr><td style="padding:11px 16px;font-size:13px;color:#7a6168;width:38%;vertical-align:top;' . $border . '">' . omgEmailEsc((string)$label) . '</td>'
                . '<td style="padding:11px 16px;font-size:14px;color:#2b1d22;font-weight:bold;vertical-align:top;' . $border . '">' . nl2br(omgEmailEsc((string)$value)) . '</td></tr>';
        }
        $h .= '</table>';
    }
    if (!empty($o['note'])) {
        $h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 18px;"><tr><td style="background:' . $badgeBg . ';border-left:4px solid ' . $badgeFg . ';border-radius:8px;padding:12px 16px;font-size:14px;line-height:1.55;color:#2b1d22;">'
            . (!empty($o['noteTitle']) ? '<strong style="color:' . $badgeFg . ';">' . omgEmailEsc((string)$o['noteTitle']) . '</strong><br>' : '')
            . nl2br(omgEmailEsc((string)$o['note'])) . '</td></tr></table>';
    }
    if (!empty($o['button'])) {
        [$bl, $bu] = $o['button'];
        $h .= '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:4px 0 22px;"><tr><td style="background:#8e4b5f;border-radius:10px;">'
            . '<a href="' . omgEmailEsc((string)$bu) . '" style="display:inline-block;padding:13px 26px;color:#ffffff;font-size:15px;font-weight:bold;text-decoration:none;">' . omgEmailEsc((string)$bl) . '</a></td></tr></table>';
    }
    foreach ((array)($o['after'] ?? []) as $para) $h .= $p((string)$para);
    if (!empty($o['small'])) $h .= '<p style="margin:0 0 18px;font-size:12px;line-height:1.5;color:#8a767c;">' . nl2br(omgEmailEsc((string)$o['small'])) . '</p>';
    $h .= '<p style="margin:8px 0 22px;font-size:15px;color:#3b2a30;">See you soon,<br><strong>The Oh My Gracious team</strong></p></td></tr>'
       // footer
       . '<tr><td style="background:#faf5f2;border-top:1px solid #eadcd6;padding:18px 28px;font-size:12px;line-height:1.6;color:#7a6168;">'
       . '<strong style="color:#5c2a3c;">' . omgEmailEsc(OMG_SALON_NAME) . '</strong><br>'
       . omgEmailEsc(OMG_SALON_ADDRESS) . '<br>' . omgEmailEsc(OMG_SALON_PHONE) . ' · ' . omgEmailEsc(OMG_SALON_HOURS) . '<br>'
       . '<a href="' . omgEmailEsc(appUrl('')) . '" style="color:#8e4b5f;">Visit our website</a> · Facebook &amp; TikTok @oh.my.gracious'
       . '</td></tr></table>'
       . '<p style="margin:14px 0 0;font-size:11px;color:#9a878c;">This email was sent because of activity on your Oh My Gracious account.</p>'
       . '</td></tr></table></body></html>';

    // plain-text version
    $t = strtoupper((string)($o['title'] ?? '')) . "\n\n";
    if (!empty($o['greeting'])) $t .= $o['greeting'] . "\n\n";
    foreach ((array)($o['intro'] ?? []) as $para) $t .= $para . "\n\n";
    foreach ((array)($o['details'] ?? []) as $label => $value) $t .= $label . ': ' . $value . "\n";
    if (!empty($o['details'])) $t .= "\n";
    if (!empty($o['note'])) $t .= (!empty($o['noteTitle']) ? $o['noteTitle'] . ': ' : '') . $o['note'] . "\n\n";
    if (!empty($o['button'])) $t .= $o['button'][0] . ': ' . $o['button'][1] . "\n\n";
    foreach ((array)($o['after'] ?? []) as $para) $t .= $para . "\n\n";
    if (!empty($o['small'])) $t .= $o['small'] . "\n\n";
    $t .= "See you soon,\nThe Oh My Gracious team\n" . OMG_SALON_NAME . "\n" . OMG_SALON_ADDRESS . "\n" . OMG_SALON_PHONE . ' · ' . OMG_SALON_HOURS . "\n";
    return [$t, $h];
}

function omgSendEmail(string $to, string $subject, array $options): bool
{
    [$text, $html] = omgEmailRender($options);
    return sendAppMail($to, $subject, $text, $html);
}

function omgFirstName(?string $full): string { $f = trim((string)strtok((string)$full, ' ')); return $f !== '' ? $f : 'there'; }

/* ---------------- account emails ---------------- */

function emailVerifyAccount(string $to, string $name, string $url, bool $welcome = true): bool
{
    return omgSendEmail($to, $welcome ? 'Welcome to Oh My Gracious — please verify your email' : 'Verify your Oh My Gracious email', [
        'preheader' => 'One tap to activate your account.',
        'badge' => 'Verify your email', 'badgeTone' => 'info',
        'title' => $welcome ? 'Welcome to Oh My Gracious!' : 'Verify your email address',
        'greeting' => 'Hi ' . omgFirstName($name) . ',',
        'intro' => [$welcome ? 'Thank you for creating an account. Please confirm this email address so you can sign in, book appointments and save your nail designs.' : 'Here is a new link to confirm your email address.'],
        'button' => ['Verify my email', $url],
        'details' => ['Account email' => $to, 'Link expires' => 'in 1 hour'],
        'after' => ['Once verified you can book services online, try nail shades on your own hand, and keep track of your visits and receipts.'],
        'small' => "Button not working? Copy this link into your browser:\n$url\n\nDidn't create an account? You can ignore this email.",
    ]);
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
        'note' => 'If you did not ask for this, ignore this email — your password stays the same. If it keeps happening, contact the salon.',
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
    $m = ['QRPH_VERIFIED' => 'QR Ph (GCash/Maya)', 'Cash' => 'Pay at the salon', 'GCash' => 'GCash (online)', 'PayMaya' => 'Maya (online)', 'Card' => 'Card (online)', 'PayPal' => 'PayPal (online)'];
    $method = $m[(string)($b['pay_method'] ?? '')] ?? (string)($b['pay_method'] ?? 'Pay at the salon');
    $status = (string)($b['pay_status'] ?? 'To Pay');
    return $method . ' · ' . ($status === 'To Pay' ? 'Not paid yet' : $status);
}

function omgBookingDetails(array $b, bool $withPayment = true): array
{
    $d = [
        'Booking no.' => '#' . $b['id'],
        'Service' => (string)$b['service_type'],
        'Date' => date('l, F j, Y', strtotime((string)$b['booking_date'])),
        'Time' => date('g:i A', strtotime((string)$b['booking_time'])),
    ];
    if (!empty($b['technician'])) $d['Technician'] = (string)$b['technician'];
    $d['Price'] = ($b['amount_is_estimate'] ? 'From ' : '') . 'PHP ' . number_format((float)$b['amount'], 2) . ($b['amount_is_estimate'] ? ' (final price confirmed at the salon)' : '');
    if ($withPayment) $d['Payment'] = omgPaymentLabel($b);
    if (!empty($b['notes'])) $d['Your notes'] = mb_strimwidth((string)$b['notes'], 0, 180, '…');
    $d['Where'] = OMG_SALON_ADDRESS;
    return $d;
}

/**
 * Send the email for a booking event. $type: received | approved | rejected | cancelled_salon |
 * cancelled_customer | reminder | completed | no_show. Never throws; returns whether it was sent.
 */
function sendBookingEmail(mysqli|PgMysqliConnection $conn, int $bookingId, string $type, string $reason = ''): bool
{
    try {
        $b = omgBookingForEmail($conn, $bookingId);
        if (!$b || !filter_var((string)$b['email'], FILTER_VALIDATE_EMAIL)) return false;
        $hi = 'Hi ' . omgFirstName((string)$b['full_name']) . ',';
        $when = date('D, M j', strtotime((string)$b['booking_date'])) . ' at ' . date('g:i A', strtotime((string)$b['booking_time']));
        $history = appUrl('booking-history.php');
        $reason = trim($reason !== '' ? $reason : (string)($b['status_reason'] ?? ''));
        $c = match ($type) {
            'received' => ['We got your booking request — #' . $b['id'], [
                'preheader' => 'Your request for ' . $when . ' is waiting for the salon to confirm.',
                'badge' => 'Request received', 'badgeTone' => 'info', 'title' => 'Thanks for booking with us!',
                'intro' => ['We received your booking request. The salon will review it and confirm shortly — you will get another email and a text once it is approved.'],
                'details' => omgBookingDetails($b),
                'note' => 'To confirm faster, you can pay online from Booking History. You may cancel free of charge until shortly before your appointment.',
                'noteTitle' => 'What happens next',
                'button' => ['View my booking', $history],
                'after' => ['Please tell us about any allergies or nail concerns before your visit by replying to the salon or updating your account.'],
            ]],
            'approved' => ['Your booking is confirmed — ' . $when, [
                'preheader' => 'See you on ' . $when . '.',
                'badge' => 'Booking confirmed', 'badgeTone' => 'ok', 'title' => 'Your appointment is confirmed',
                'intro' => ['Great news — the salon has confirmed your appointment. Here are the details:'],
                'details' => omgBookingDetails($b),
                'note' => "Please arrive 5–10 minutes early. Appointments not checked in 50 minutes after the start time may be released.\nNeed to change something? Open Booking History or call us.",
                'noteTitle' => 'Before your visit',
                'button' => ['View or pay for my booking', $history],
            ]],
            'rejected' => ['We could not accept your booking — #' . $b['id'], [
                'preheader' => 'Please choose another time.',
                'badge' => 'Not accepted', 'badgeTone' => 'bad', 'title' => 'We could not accept this booking',
                'intro' => ['We are sorry — the salon was not able to accept your booking request below.'],
                'details' => omgBookingDetails($b, false),
                'note' => $reason !== '' ? $reason : 'The requested time is no longer available.',
                'noteTitle' => 'Reason from the salon',
                'button' => ['Book another time', appUrl('booking.php')],
                'after' => ['If you already paid online for this booking, the salon will contact you about it.'],
            ]],
            'cancelled_salon' => ['Your booking was cancelled — #' . $b['id'], [
                'preheader' => 'The salon cancelled your appointment on ' . $when . '.',
                'badge' => 'Cancelled by the salon', 'badgeTone' => 'bad', 'title' => 'Your appointment was cancelled',
                'intro' => ['We are sorry — the salon had to cancel the appointment below.'],
                'details' => omgBookingDetails($b),
                'note' => $reason !== '' ? $reason : 'Please contact the salon for details.',
                'noteTitle' => 'Reason from the salon',
                'button' => ['Book a new time', appUrl('booking.php')],
                'after' => ['If you paid online, the salon will contact you about your payment.'],
            ]],
            'cancelled_customer' => ['You cancelled booking #' . $b['id'], [
                'preheader' => 'Your appointment on ' . $when . ' is cancelled.',
                'badge' => 'Cancelled', 'badgeTone' => 'warn', 'title' => 'Your booking is cancelled',
                'intro' => ['As requested, we cancelled the appointment below. The time slot has been released.'],
                'details' => omgBookingDetails($b, false),
                'button' => ['Book another visit', appUrl('booking.php')],
                'small' => 'Did not cancel this yourself? Contact the salon right away at ' . OMG_SALON_PHONE . '.',
            ]],
            'reminder' => ['Reminder: your appointment tomorrow — ' . $when, [
                'preheader' => 'See you tomorrow at ' . date('g:i A', strtotime((string)$b['booking_time'])) . '.',
                'badge' => 'Appointment tomorrow', 'badgeTone' => 'info', 'title' => 'See you tomorrow!',
                'intro' => ['This is a friendly reminder about your appointment at Oh My Gracious.'],
                'details' => omgBookingDetails($b),
                'note' => "Arrive 5–10 minutes early.\nFor nail services, come with clean nails if you can.\nCan't make it? Cancel from Booking History so someone else can take the slot.",
                'noteTitle' => 'Tips for your visit',
                'button' => ['View my booking', $history],
            ]],
            'completed' => ['Thank you for visiting Oh My Gracious!', [
                'preheader' => 'We hope you love your new look.',
                'badge' => 'Visit completed', 'badgeTone' => 'ok', 'title' => 'Thank you for your visit!',
                'intro' => ['We hope you love the results. Here is a summary of your visit:'],
                'details' => omgBookingDetails($b),
                'button' => ['Book your next visit', appUrl('booking.php')],
                'after' => ['Want to try a new colour next time? Use the AR try-on on our website to see shades on your own hand before booking.'],
            ]],
            'no_show' => ['We missed you today — booking #' . $b['id'], [
                'preheader' => 'Your appointment was marked as missed.',
                'badge' => 'Missed appointment', 'badgeTone' => 'warn', 'title' => 'We missed you today',
                'intro' => ['Your appointment below was not checked in, so it was marked as missed and the slot was released.'],
                'details' => omgBookingDetails($b, false),
                'button' => ['Book a new time', appUrl('booking.php')],
            ]],
            default => null,
        };
        if (!$c) return false;
        $c[1]['greeting'] = $hi;
        return omgSendEmail((string)$b['email'], $c[0], $c[1]);
    } catch (Throwable $e) {
        error_log('Booking email skipped (' . get_class($e) . ').');
        return false;
    }
}

/** Receipt email with the full payment breakdown. */
function sendReceiptEmail(mysqli|PgMysqliConnection $conn, int $bookingId): bool
{
    try {
        $b = omgBookingForEmail($conn, $bookingId);
        if (!$b || !filter_var((string)$b['email'], FILTER_VALIDATE_EMAIL)) return false;
        $d = omgBookingDetails($b, false);
        unset($d['Where'], $d['Your notes'], $d['Price']);
        $d['Service total'] = 'PHP ' . number_format((float)$b['amount'], 2);
        $d['Paid'] = 'PHP ' . number_format((float)($b['pay_amount'] ?? $b['amount']), 2);
        $d['Payment method'] = explode(' · ', omgPaymentLabel($b))[0];
        if (!empty($b['reference_number'])) $d['Reference no.'] = (string)$b['reference_number'];
        $d['Paid on'] = date('M j, Y, g:i A');
        return omgSendEmail((string)$b['email'], 'Your Oh My Gracious receipt — booking #' . $bookingId, [
            'preheader' => 'Payment received for ' . $b['service_type'] . '.',
            'badge' => 'Payment received', 'badgeTone' => 'ok', 'title' => 'Payment received — thank you!',
            'greeting' => 'Hi ' . omgFirstName((string)$b['full_name']) . ',',
            'intro' => ['We received your payment. Here is your receipt for your records:'],
            'details' => $d,
            'button' => ['View or print receipt', appUrl('receipt.php?id=' . $bookingId)],
            'small' => 'Online payments are normally non-refundable for customer-initiated cancellations, except as required by law. Keep this email as proof of payment.',
        ]);
    } catch (Throwable $e) {
        error_log('Receipt email skipped (' . get_class($e) . ').');
        return false;
    }
}
