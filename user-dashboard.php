<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/db.php';requireCustomer();$uid=(int)$_SESSION['user_id'];
$s=$conn->prepare("SELECT COUNT(*) total FROM bookings WHERE user_id=? AND booking_date>=CURDATE() AND status IN ('Pending','Approved','Checked-in')");$s->bind_param('i',$uid);$s->execute();$upcoming=(int)$s->get_result()->fetch_assoc()['total'];$s=$conn->prepare('SELECT COUNT(*) total FROM saved_designs WHERE user_id=?');$s->bind_param('i',$uid);$s->execute();$designs=(int)$s->get_result()->fetch_assoc()['total'];$s=$conn->prepare("SELECT booking_date,booking_time,service_type,status FROM bookings WHERE user_id=? AND booking_date>=CURDATE() AND status IN ('Pending','Approved','Checked-in') ORDER BY booking_date,booking_time LIMIT 1");$s->bind_param('i',$uid);$s->execute();$next=$s->get_result()->fetch_assoc();
?>
<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width,initial-scale=1">
        <title>Customer Dashboard | Oh My Gracious</title>
        <link rel="stylesheet" href="css/style.css?v=bg2">
        <link rel="stylesheet" href="css/dashboard.css?v=6">
    <link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head>
    <body>
        <?php require __DIR__.'/includes/customer-nav.php'; ?><main class="page-wrap narrow">
<div class="page-heading"><div><h1>Good day, <?=h(strtok((string)$_SESSION['full_name'],' '))?></h1><p>Your visits, nail ideas and account.</p></div></div>
<section class="dash-hero" aria-labelledby="nextVisitHeading">
<?php if($next):?>
<p class="dash-kicker">Your next visit</p>
<h2 id="nextVisitHeading"><?=h(date('l, F j',strtotime($next['booking_date'])))?> <span>at <?=h(date('g:i A',strtotime($next['booking_time'])))?></span></h2>
<p class="dash-hero-what"><?=h($next['service_type'])?> <?=statusPill($next['status'])?></p>
<div class="button-row"><a class="btn light" href="booking-history.php">View or pay</a><a class="btn outline-light" href="booking.php">Book another visit</a><a class="btn outline-light" href="ar-3d-nails.php">Try nail shades</a></div>
<?php if($upcoming>1):?><p class="dash-hero-note"><?=$upcoming-1?> more upcoming <?=$upcoming-1===1?'visit':'visits'?> in your history.</p><?php endif;?>
<?php else:?>
<p class="dash-kicker">No visit booked yet</p>
<h2 id="nextVisitHeading">Time for a little treat?</h2>
<p class="dash-hero-what">Choose your services and a time that suits you. The salon confirms your booking.</p>
<div class="button-row"><a class="btn light" href="booking.php">Book a visit</a><a class="btn outline-light" href="ar-3d-nails.php">Try nail shades</a></div>
<?php endif;?>
</section>



<ul class="dash-links">
<li><a href="booking-history.php"><span>01</span><strong>Booking history</strong><em>Past and upcoming visits, payments and receipts</em></a></li>
<li><a href="account.php"><span>02</span><strong>My account</strong><em>Contact details, preferred technician, allergies and password</em></a></li>
</ul>
</main><script src="js/site-ui.js?v=5" defer></script><script src="js/booking-notifications.js?v=2" defer></script></body></html>
