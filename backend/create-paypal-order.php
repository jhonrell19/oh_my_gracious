<?php
declare(strict_types=1);
require_once __DIR__ . '/authorization.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/paypal-helper.php';

requireCustomer();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
verifyCsrf();
$bookingId = (int)($_POST['booking_id'] ?? 0);
if ($bookingId <= 0) redirectTo('booking-history.php?error=' . urlencode('Invalid booking.'));
try {
    $url = paypalStartForBooking($conn, $bookingId, (int)$_SESSION['user_id']);
    header('Location: ' . $url);
    exit;
} catch (Throwable $e) {
    error_log('PayPal order: ' . $e->getMessage());
    $safe = $e instanceof RuntimeException && !str_starts_with($e->getMessage(), 'PayPal error') ? $e->getMessage() : 'PayPal could not be opened. Please try again in a moment.';
    redirectTo('booking-history.php?error=' . urlencode($safe));
}
