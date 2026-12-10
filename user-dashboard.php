<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/db.php';requireCustomer();$uid=(int)$_SESSION['user_id'];
$s=$conn->prepare("SELECT COUNT(*) total FROM bookings WHERE user_id=? AND booking_date>=CURDATE() AND status IN ('Pending','Approved','Checked-in')");$s->bind_param('i',$uid);$s->execute();$upcoming=(int)$s->get_result()->fetch_assoc()['total'];$s=$conn->prepare('SELECT COUNT(*) total FROM saved_designs WHERE user_id=?');$s->bind_param('i',$uid);$s->execute();$designs=(int)$s->get_result()->fetch_assoc()['total'];$s=$conn->prepare("SELECT b.id,b.booking_date,b.booking_time,b.service_type,b.status,(SELECT t.full_name FROM technician_assignments a JOIN technicians t ON t.id=a.technician_id WHERE a.booking_id=b.id LIMIT 1) technician FROM bookings b WHERE b.user_id=? AND b.booking_date>=CURDATE() AND b.status IN ('Pending','Approved','Checked-in') ORDER BY b.booking_date,b.booking_time LIMIT 1");$s->bind_param('i',$uid);$s->execute();$next=$s->get_result()->fetch_assoc();
$shades=[['Rose Quartz','#d98a9b','Soft, milky pink. Goes with everything.'],['Classic Cherry','#c8102e','The red that never goes out of style.'],['Mocha Silk','#a8715a','Warm nude with a hint of cocoa.'],['Sage','#9bb09a','Calm, earthy green for short nails.'],['Lilac','#c3aedb','Pale purple with a cool sheen.'],['Ink','#1b1b22','Glossy near-black for a sharp look.']];
$pick=$shades[(int)date('W')%count($shades)];
$s=$conn->prepare("SELECT booking_date,service_type,status FROM bookings WHERE user_id=? AND (booking_date<CURDATE() OR status IN ('Completed','Cancelled','Rejected','No-show')) ORDER BY booking_date DESC,booking_time DESC LIMIT 3");$s->bind_param('i',$uid);$s->execute();$r=$s->get_result();$recent=[];while($row=$r->fetch_assoc())$recent[]=$row;
$popular=[];if(!$recent){$r=$conn->query("SELECT s.service_name,s.price,s.price_max,s.pricing_type,(SELECT COUNT(*) FROM bookings b WHERE b.service_type LIKE '%'||s.service_name||'%' AND b.booking_date>=CURRENT_DATE-90) n FROM services s WHERE s.status='active' AND s.booking_availability='available' ORDER BY n DESC,s.display_order LIMIT 4");while($row=$r->fetch_assoc())$popular[]=$row;}
?>
<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width,initial-scale=1">
        <title>Customer Dashboard | Oh My Gracious</title>
        <link rel="stylesheet" href="css/style.css?v=bg3">
        <link rel="stylesheet" href="css/dashboard.css?v=9">
    <link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head>
    <body>
        <?php require __DIR__.'/includes/customer-nav.php'; ?><main class="page-wrap dash-page">
<div class="page-heading"><div><h1>Hi, <?=h(strtok((string)$_SESSION['full_name'],' '))?></h1></div></div>
<div class="dash-layout">
<div class="dash-main">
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
<?php if($recent):?>
<section class="dash-list" aria-labelledby="recentHeading"><h2 id="recentHeading">Recent visits</h2><ul>
<?php foreach($recent as $v):?><li><span class="dash-list-date"><?=h(date('M j',strtotime($v['booking_date'])))?></span><span class="dash-list-name"><?=h($v['service_type'])?></span><?=statusPill($v['status'])?></li><?php endforeach;?>
</ul><a href="booking-history.php">All visits &rarr;</a></section>
<?php elseif($popular):?>
<section class="dash-list" aria-labelledby="popularHeading"><h2 id="popularHeading">Popular at the salon</h2><ul>
<?php foreach($popular as $sv):$pr='₱'.number_format((float)$sv['price']).($sv['price_max']?'–'.number_format((float)$sv['price_max']):'');?><li><span class="dash-list-name"><?=h($sv['service_name'])?></span><span class="dash-list-price"><?=$sv['pricing_type']==='fixed'||!$sv['price_max']?'':'from '?><?=h($pr)?></span></li><?php endforeach;?>
</ul><a href="booking.php">See the full menu &rarr;</a></section>
<?php endif;?>
</div>
<aside class="dash-shade" style="--shade:<?=h($pick[1])?>" aria-labelledby="shadeHeading">
  <p class="dash-shade-label">Shade of the week</p>
  <div class="dash-shade-nail" aria-hidden="true"></div>
  <h2 id="shadeHeading"><?=h($pick[0])?></h2>
  <p><?=h($pick[2])?></p>
  <ul class="dash-shade-rack" aria-hidden="true"><?php foreach($shades as $sh):?><li style="--shade:<?=h($sh[1])?>"<?=$sh[0]===$pick[0]?' class="on"':''?>></li><?php endforeach;?></ul>
  <a class="btn primary" href="ar-3d-nails.php">Try it on your hand</a>
</aside>
</div>
</main><script src="js/site-ui.js?v=5" defer></script><script src="js/booking-notifications.js?v=2" defer></script></body></html>
