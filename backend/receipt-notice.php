<?php
declare(strict_types=1);
/*
 * Tells the customer their payment was received and where the receipt is:
 * a website notification linking to the receipt, a text (when texting is on) and an email.
 * Call after the payment change is committed. Never throws.
 */
require_once __DIR__ . '/notification-helper.php';
require_once __DIR__ . '/sms.php';
require_once __DIR__ . '/mailer.php';

function sendPaymentReceiptNotice(mysqli|PgMysqliConnection $conn, int $bookingId): void
{
    try {
        $s = $conn->prepare('SELECT b.user_id,b.service_type,b.booking_date,b.booking_time,b.amount,p.amount paid,p.reference_number,u.email,u.full_name FROM bookings b JOIN payments p ON p.booking_id=b.id JOIN users u ON u.id=b.user_id WHERE b.id=?');
        $s->bind_param('i', $bookingId); $s->execute();
        $b = $s->get_result()->fetch_assoc();
        if (!$b) return;
        $url = rtrim((string)env('APP_URL', ''), '/') . '/receipt.php?id=' . $bookingId;
        $when = date('D, M j, g:i A', strtotime($b['booking_date'] . ' ' . $b['booking_time']));
        $price = 'PHP ' . number_format((float)$b['amount'], 2);
        createNotification($conn, (int)$b['user_id'], 'Payment received', 'Payment for booking #' . $bookingId . ' is confirmed. Your receipt is ready.', 'receipt.php?id=' . $bookingId);
        if (function_exists('smsBookingCustomer')) {
            smsBookingCustomer($conn, $bookingId, 'Oh My Gracious: payment received for ' . $b['service_type'] . ' on ' . $when . '. Receipt: ' . $url, 'payment_confirmed');
        }
        if (!empty($b['email'])) {
            $name = strtok((string)$b['full_name'], ' ') ?: 'there';
            $body = "Hi $name,\n\nWe received your payment. Here are the details:\n\n"
                . "Booking: #$bookingId\nService: {$b['service_type']}\nAppointment: $when\nPrice: $price\n"
                . ($b['reference_number'] ? "Reference: {$b['reference_number']}\n" : '')
                . "\nView or print your receipt:\n$url\n\nSee you soon,\nOh My Gracious Beauty Lounge & Wellness\n9027 Antero Soriano Hwy, Tanza, Cavite · 0962 815 7801\n";
            sendAppMail((string)$b['email'], 'Your Oh My Gracious receipt (booking #' . $bookingId . ')', $body);
        }
    } catch (Throwable $e) {
        error_log('Receipt notice skipped (' . get_class($e) . ').');
    }
}
