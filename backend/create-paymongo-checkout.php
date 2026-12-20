<?php

declare(strict_types=1);

require_once __DIR__ . '/authorization.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/paymongo-helper.php';

requireCustomer();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
verifyCsrf();

$bookingId = (int)($_POST['booking_id'] ?? 0);
if ($bookingId <= 0) redirectTo('booking-history.php?error=' . urlencode('Invalid booking.'));

try {
    $url = createPaymongoCheckoutForBooking($conn, $bookingId, (int)$_SESSION['user_id']);
    header('Location: ' . $url);
    exit;
} catch (Throwable $e) {
    error_log('PayMongo checkout: ' . $e->getMessage());
    // Stay on the payment page so the customer can pick another method right away.
    if ($e->getMessage() === 'PAYMONGO_REFUSED') redirectTo('pay-online.php?id=' . $bookingId . '&error=' . urlencode('GCash / Maya / card through PayMongo is not available right now. Please choose another payment method below.'));
    redirectTo('pay-online.php?id=' . $bookingId . '&error=' . urlencode('PayMongo could not be opened just now. Please try again in a moment, or contact the salon. Do not make another booking to retry payment.'));
}
