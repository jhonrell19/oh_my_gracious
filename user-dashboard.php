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
        <link rel="stylesheet" href="css/style.css?v=menu3">
    <link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head>
    <body>
        <?php require __DIR__.'/includes/customer-nav.php'; ?><main class="page-wrap narrow">
<div class="page-heading"><div><h1>Good day, <?=h(strtok((string)$_SESSION['full_name'],' '))?></h1><p>Your visits, nail ideas and account.</p></div></div>
<section class="panel next-visit" aria-labelledby="nextVisitHeading">
<?php if($next):?>
<h2 id="nextVisitHeading">Your next visit</h2>
<p class="next-visit-when"><?=h(date('l, F j',strtotime($next['booking_date'])))?> at <?=h(date('g:i A',strtotime($next['booking_time'])))?></p>
<p class="next-visit-what"><?=h($next['service_type'])?> <?=statusPill($next['status'])?></p>
<div class="button-row"><a class="btn primary" href="booking-history.php">View or pay</a><a class="btn ghost" href="booking.php">Book another visit</a></div>
<?php if($upcoming>1):?><p class="muted"><?=$upcoming-1?> more upcoming <?=$upcoming-1===1?'visit':'visits'?> in your history.</p><?php endif;?>
<?php else:?>
<h2 id="nextVisitHeading">No visit booked yet</h2>
<p>Choose your services and a time that suits you. The salon confirms your booking.</p>
<div class="button-row"><a class="btn primary" href="booking.php">Book a visit</a></div>
<?php endif;?>
</section>
<ul class="link-list customer-links">
<li><a href="ar-3d-nails.php"><strong>Try nail shades</strong><span>See colour, shape and finish on your own hand.</span></a></li>
<li><a href="gallery.php"><strong>Our work</strong><span>Photos of finished sets to inspire your next look.</span></a></li>
<li><a href="booking-history.php"><strong>Booking history</strong><span>Past and upcoming visits, payments and receipts.</span></a></li>
<li><a href="account.php"><strong>My account</strong><span>Contact details, preferred technician, allergies and password.</span></a></li>
</ul>
</main><script src="js/site-ui.js?v=4" defer></script><script src="js/booking-notifications.js?v=2" defer></script></body></html>
