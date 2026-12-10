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
        <link rel="stylesheet" href="css/style.css?v=dash1">
        <link rel="stylesheet" href="css/dashboard.css?v=2">
    <link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head>
    <body>
        <?php require __DIR__.'/includes/customer-nav.php'; ?><main class="page-wrap narrow">
<div class="page-heading"><div><h1>Good day, <?=h(strtok((string)$_SESSION['full_name'],' '))?></h1><p>Your visits, nail ideas and account.</p></div></div>
<section class="dash-hero" aria-labelledby="nextVisitHeading">
<?php if($next):?>
<p class="dash-kicker">Your next visit</p>
<h2 id="nextVisitHeading"><?=h(date('l, F j',strtotime($next['booking_date'])))?> <span>at <?=h(date('g:i A',strtotime($next['booking_time'])))?></span></h2>
<p class="dash-hero-what"><?=h($next['service_type'])?> <?=statusPill($next['status'])?></p>
<div class="button-row"><a class="btn light" href="booking-history.php">View or pay</a><a class="btn outline-light" href="booking.php">Book another visit</a></div>
<?php if($upcoming>1):?><p class="dash-hero-note"><?=$upcoming-1?> more upcoming <?=$upcoming-1===1?'visit':'visits'?> in your history.</p><?php endif;?>
<?php else:?>
<p class="dash-kicker">No visit booked yet</p>
<h2 id="nextVisitHeading">Time for a little treat?</h2>
<p class="dash-hero-what">Choose your services and a time that suits you. The salon confirms your booking.</p>
<div class="button-row"><a class="btn light" href="booking.php">Book a visit</a></div>
<?php endif;?>
</section>

<div class="dash-grid">
<a class="dash-card dash-try" href="ar-3d-nails.php">
  <p class="dash-kicker">Try nail shades</p>
  <ul class="dash-tips" aria-hidden="true"><li style="--shade:#d98a9b"></li><li style="--shade:#c8102e"></li><li style="--shade:#a8715a"></li><li style="--shade:#9bb09a"></li><li style="--shade:#c3aedb"></li><li style="--shade:#1b1b22"></li></ul>
  <p>See colour, shape and finish on your own hand<?=$designs>0?' · '.$designs.' saved '.($designs===1?'look':'looks'):''?>.</p>
  <span class="dash-arrow" aria-hidden="true">&rarr;</span>
</a>
<section class="dash-card dash-visit" aria-labelledby="visitHeading">
  <p class="dash-kicker" id="visitHeading">Visit the salon</p>
  <dl>
    <div><dt>Hours</dt><dd>Mon–Sat, 10 AM–7 PM</dd></div>
    <div><dt>Address</dt><dd>9027 Antero Soriano Hwy, Tanza, Cavite · <a href="https://maps.app.goo.gl/FhUaK2oGCuxwSgKh6" target="_blank" rel="noopener noreferrer">Map</a></dd></div>
    <div><dt>Phone</dt><dd><a href="tel:+639628157801">0962 815 7801</a></dd></div>
  </dl>
</section>
</div>

<section class="dash-work" aria-labelledby="workHeading">
  <div class="dash-work-head"><h2 id="workHeading">Recent work</h2><a href="gallery.php">See all photos &rarr;</a></div>
  <ul>
    <?php foreach([['lash-wispy','Wispy lashes'],['cat-eye-nails','Cat-eye nails'],['nano-perfect','Nano Perfect'],['bob-balayage','Balayage bob']] as [$f,$c]):?>
    <li><a href="gallery.php"><picture><source srcset="assets/slides/<?=$f?>.webp" type="image/webp"><img src="assets/slides/<?=$f?>.jpg" alt="<?=$c?>" loading="lazy" width="300" height="375"></picture><span><?=$c?></span></a></li>
    <?php endforeach;?>
  </ul>
</section>

<ul class="dash-links">
<li><a href="booking-history.php"><span>01</span><strong>Booking history</strong><em>Past and upcoming visits, payments and receipts</em></a></li>
<li><a href="account.php"><span>02</span><strong>My account</strong><em>Contact details, preferred technician, allergies and password</em></a></li>
</ul>
</main><script src="js/site-ui.js?v=5" defer></script><script src="js/booking-notifications.js?v=2" defer></script></body></html>
