<?php
require_once __DIR__.'/backend/authorization.php';
require_once __DIR__.'/backend/db.php';
requireCustomer();
$uid=(int)$_SESSION['user_id'];$bid=(int)($_GET['booking_id']??0);$result=(string)($_GET['result']??'');
$s=$conn->prepare("SELECT b.id,b.service_type,b.amount,b.status,p.status payment_status FROM bookings b JOIN payments p ON p.booking_id=b.id WHERE b.id=? AND b.user_id=? LIMIT 1");$s->bind_param('ii',$bid,$uid);$s->execute();$booking=$s->get_result()->fetch_assoc();if(!$booking)redirectTo('booking-history.php');

// OMG_PAYMENT_STATUS_REFRESH
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if ($booking['payment_status'] === 'Paid') {
    header('Location: receipt.php?id=' . $bid);
    exit;
}
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Payment Status | Oh My Gracious</title><link rel="stylesheet" href="css/style.css"></head><body><header class="navbar"><div class="logo"><img src="assets/oh-my-gracious-logo.png" class="salon-logo-image" alt="" loading="eager"><span class="salon-brand-title">Oh My Gracious</span></div><nav><a href="user-dashboard.php">Dashboard</a><a href="booking.php">Book</a><a href="booking-history.php">History</a><a href="account.php">My Account</a><a href="logout.php" class="logout-btn">Logout</a></nav></header><main class="page-wrap narrow"><section class="panel center-panel"><p class="eyebrow">ONLINE PAYMENT</p><h1><?= $booking['payment_status']==='Paid'?'Payment Confirmed':'Payment Processing'?></h1><?php if($booking['payment_status']==='Paid'):?><div class="alert success">PayMongo confirmed your payment. Your appointment payment status is now Paid.</div><a class="btn primary" href="receipt.php?id=<?=$bid?>">View Receipt</a><?php elseif($booking['payment_status']==='Refund Required'):?><div class="alert warning">Payment was received after this appointment became unavailable. Please contact the salon for a refund. Your appointment has not been reopened.</div><?php elseif($result==='cancelled'):?><div class="alert warning">You left PayMongo checkout before payment was confirmed. Your appointment is still reserved. You may try payment again from Booking History.</div><?php else:?><div class="alert info">You returned from PayMongo. Payment is only marked Paid after the verified PayMongo webhook reaches the system. Refresh Booking History in a moment.</div><?php endif;?><div class="button-row"><a class="btn secondary" href="booking-history.php">Booking History</a></div></section></main><script src="js/site-ui.js?v=2" defer></script><?php if (
    in_array($booking['payment_status'], ['To Pay', 'Pending Online Payment'], true)
    && $result !== 'cancelled'
): ?>
<script>
(() => {
    const url = new URL(window.location.href);
    const value = Number(url.searchParams.get('status_check') || 0);
    const attempts = Number.isInteger(value) && value >= 0 ? value : 0;

    if (attempts < 20) {
        setTimeout(() => {
            url.searchParams.set('status_check', String(attempts + 1));
            window.location.replace(url.toString());
        }, 3000);
    } else {
        const message = document.querySelector('.alert.info');
        if (message) {
            message.textContent =
                'Payment confirmation is taking longer than expected. ' +
                'Please check Booking History or contact the salon. ' +
                'Do not pay again if your payment was already deducted.';
        }
    }
})();
</script>
<?php endif; ?>
</body></html>
