<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/db.php';requireCustomer();$uid=(int)$_SESSION['user_id'];
$s=$conn->prepare("SELECT COUNT(*) total FROM bookings WHERE user_id=? AND booking_date>=CURDATE() AND status IN ('Pending','Approved','Checked-in')");$s->bind_param('i',$uid);$s->execute();$upcoming=(int)$s->get_result()->fetch_assoc()['total'];$s=$conn->prepare('SELECT COUNT(*) total FROM saved_designs WHERE user_id=?');$s->bind_param('i',$uid);$s->execute();$designs=(int)$s->get_result()->fetch_assoc()['total'];$s=$conn->prepare("SELECT b.id,b.booking_date,b.booking_time,b.service_type,b.status,(SELECT t.full_name FROM technician_assignments a JOIN technicians t ON t.id=a.technician_id WHERE a.booking_id=b.id LIMIT 1) technician FROM bookings b WHERE b.user_id=? AND b.booking_date>=CURDATE() AND b.status IN ('Pending','Approved','Checked-in') ORDER BY b.booking_date,b.booking_time LIMIT 1");$s->bind_param('i',$uid);$s->execute();$next=$s->get_result()->fetch_assoc();
?>
<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width,initial-scale=1">
        <title>Customer Dashboard | Oh My Gracious</title>
        <link rel="stylesheet" href="css/style.css?v=bg2">
        <link rel="stylesheet" href="css/dashboard.css?v=7">
    <link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head>
    <body>
        <?php require __DIR__.'/includes/customer-nav.php'; ?><main class="page-wrap narrow">
<div class="page-heading"><div><h1>Hi, <?=h(strtok((string)$_SESSION['full_name'],' '))?></h1></div></div>
<section class="dash-hero" aria-labelledby="nextVisitHeading">
<?php if($next):$tech=trim(strtok((string)($next['technician']??''),' '));?>
<h2 id="nextVisitHeading"><?=h($next['service_type'])?><?=$tech!==''?' with '.h($tech):''?></h2>
<p class="dash-hero-when"><?=h(date('l, M j',strtotime($next['booking_date'])))?> · <?=h(date('g:i A',strtotime($next['booking_time'])))?> <?=statusPill($next['status'])?></p>
<div class="button-row"><a class="btn light" href="booking-history.php">View or pay</a><a class="btn outline-light" href="booking.php">Book another</a><a class="btn outline-light" href="ar-3d-nails.php">Try nail shades</a></div>
<?php if($upcoming>1):?><p class="dash-hero-note">You have <?=$upcoming-1?> more <?=$upcoming-1===1?'visit':'visits'?> coming up.</p><?php endif;?>
<?php else:?>
<h2 id="nextVisitHeading">First visit?</h2>
<p class="dash-hero-when">Pick a service and a time, and we'll confirm it.</p>
<div class="button-row"><a class="btn light" href="booking.php">Book a visit</a><a class="btn outline-light" href="ar-3d-nails.php">Try nail shades</a></div>
<?php endif;?>
</section>

<ul class="dash-links">
<li><a href="booking-history.php"><strong>Booking history</strong><em>Visits, payments and receipts</em></a></li>
<li><a href="account.php"><strong>My account</strong><em>Contact details, allergies and password</em></a></li>
</ul>
</main><script src="js/site-ui.js?v=5" defer></script><script src="js/booking-notifications.js?v=2" defer></script></body></html>
