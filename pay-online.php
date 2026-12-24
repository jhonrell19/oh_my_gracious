<?php
declare(strict_types=1);
/*
 * Pay Online (panel revision 6): shown right after a customer books,
 * and from Booking History ("Finish payment") while that payment is unfinished.
 * One page, both online methods: PayPal and the salon's QR Ph code. Each button uses the existing,
 * server-checked flow (PayPal order, QR Ph claim), so nothing here decides a booking is paid.
 */
require_once __DIR__ . '/backend/authorization.php';
require_once __DIR__ . '/backend/db.php';
require_once __DIR__ . '/backend/csrf.php';
require_once __DIR__ . '/backend/booking-helper.php';
require_once __DIR__ . '/backend/qrph-helper.php';
require_once __DIR__ . '/backend/paypal-helper.php';
requireCustomer();
header('Cache-Control: no-store');

$id = (int)($_GET['id'] ?? 0);
$s = $conn->prepare("SELECT b.id,b.service_type,b.booking_date,b.booking_time,b.amount,b.amount_is_estimate,b.status,b.created_at,
    p.status p_status,p.method p_method,p.gateway p_gateway,p.amount p_amount
    FROM bookings b JOIN payments p ON p.booking_id=b.id WHERE b.id=? AND b.user_id=?");
$s->bind_param('ii', $id, $_SESSION['user_id']); $s->execute(); $b = $s->get_result()->fetch_assoc();
if (!$b) redirectTo('booking-history.php?error=' . urlencode('Booking not found.'));
if ($b['p_status'] === 'Paid') redirectTo('booking-history.php?paid=' . $id);

$open = in_array($b['status'], ['Pending', 'Approved'], true) && in_array($b['p_status'], ['To Pay', 'Pending Online Payment'], true)
    && strtotime($b['booking_date'] . ' ' . $b['booking_time']) > time();
$claim = qrphLatestClaim($conn, $id);
$gw = (string)$b['p_gateway'];
// Once one online method has started, only that one is offered (prevents paying twice).
$opts = [
    'paypal'   => $open && paypalEnabled($conn) && in_array($gw, ['manual', 'paypal'], true) && !$claim,
    'qrph'     => $open && qrphEnabled($conn) && in_array($gw, ['manual', 'qrph_staff'], true),
];
$due = (float)$b['p_amount'];
$estimate = !empty($b['amount_is_estimate']);
$terms = bookingTerms($conn, $id);
$cancelUntil = customerCancelDeadline($conn, $b);
?><!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Pay online | Oh My Gracious</title><link rel="stylesheet" href="css/style.css?v=panel1"><link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"></head><body>
<?php require __DIR__ . '/includes/customer-nav.php'; ?>
<main class="page-wrap narrow pay-online">
<?php if (!empty($_GET['error'])): ?><div class="alert error"><?= h((string)$_GET['error']) ?></div><?php endif; ?>
<?php if (isset($_GET['new'])): ?><div class="alert success">Booking #<?= $id ?> received. Choose how to pay below.</div><?php endif; ?>
<div class="page-heading"><div><p class="eyebrow">Pay online</p><h1>Choose a payment method</h1></div></div>
<section class="panel pay-summary">
  <dl>
    <div><dt>Booking</dt><dd>#<?= $id ?> · <?= h((string)$b['service_type']) ?></dd></div>
    <div><dt>Appointment</dt><dd><?= h(date('D, M j, Y', strtotime($b['booking_date']))) ?> at <?= h(date('g:i A', strtotime($b['booking_time']))) ?></dd></div>
    <div><dt><?= $terms && (int)$terms['deposit_centavos'] < (int)$terms['total_centavos'] ? 'Pay now (deposit)' : ($estimate ? 'Pay now (starting price)' : 'Amount to pay') ?></dt><dd class="pay-amount">₱<?= number_format($due, 2) ?></dd></div>
  </dl>
  <?php if ($estimate): ?><p class="field-help">This booking has a service with a price range, so you pay its starting price now. If the final price is higher, you settle the difference with the receptionist on the day.</p><?php endif; ?>
</section>
<?php if (!$open): ?>
  <div class="alert info">Online payment is not available for this booking. Please contact the salon.</div>
<?php elseif (!array_filter($opts)): ?>
  <div class="alert info"><?= $claim ? 'Your QR payment report is waiting for staff verification.' : 'Online payment is not available right now. Try again later from Booking History, or contact the salon.' ?></div>
<?php else: ?>
<div class="pay-methods">
  <?php if ($opts['paypal']): ?>
  <form method="post" action="backend/create-paypal-order.php" class="pay-method"><?= csrfInput() ?><input type="hidden" name="booking_id" value="<?= $id ?>">
    <button type="submit"><span class="pm-badges"><b class="pm paypal">PayPal</b><b class="pm card">Card</b></span><strong><?= $gw === 'paypal' ? 'Continue with PayPal' : 'PayPal or debit / credit card' ?></strong><small>Pay with your PayPal account or a card. Confirmed automatically.</small></button>
  </form>
  <?php endif; ?>
  <?php if ($opts['qrph']): ?>
  <a class="pay-method" href="qrph-payment.php?id=<?= $id ?>"><span class="pm-badges"><b class="pm gcash">GCash</b><b class="pm qr">QR Ph</b></span><strong>Scan the salon's QR code</strong><small>Pay from any GCash, Maya or bank app.</small></a>
  <?php endif; ?>
</div>
<?php endif; ?>
<p class="field-help pay-foot">Not ready? This booking stays in <a href="booking-history.php">Booking History</a> with a <strong>Finish payment</strong> button until it is paid.<?php if (customerCanCancel($conn, $b)): ?> You can cancel it there until <?= h(date('g:i A', $cancelUntil)) ?>.<?php endif; ?></p>
</main>
<script src="js/site-ui.js?v=7" defer></script>
</body></html>
