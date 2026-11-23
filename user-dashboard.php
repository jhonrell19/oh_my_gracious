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
        <link rel="stylesheet" href="css/style.css">
    </head>
    <body>
        <header class="navbar">
            <div class="logo">
                <img src="assets/oh-my-gracious-logo.png" class="salon-logo-image" alt="" loading="eager">
                <span class="salon-brand-title">Oh My Gracious</span>
            </div>
            <nav>
                <a class="active" href="user-dashboard.php">Dashboard</a>
                <a href="booking.php">Book</a>
                <a href="booking-history.php">History</a>
                <a href="ar-3d-nails.php">AR Try-On</a>
                <a href="saved-designs.php">Saved Designs</a>
                <a href="account.php">My Account</a>
                <a href="logout.php" class="logout-btn">Logout</a>
            </nav></header><main class="page-wrap">
                <section class="hero-dashboard">
                    <div><p class="eyebrow">CUSTOMER PORTAL</p>
                    <h1>Good Day, <?=h($_SESSION['full_name'])?></h1>
                    <p>Plan your salon visit, preview nail styles with AR, and keep your preferences in one account.</p>
                    <div class="button-row">
                        <a class="btn primary" href="booking.php">Book an Appointment</a>
                    </div>
                </div>
                <div class="hero-mini-card">
                    <span>Upcoming Appointments</span>
                    <strong><?=$upcoming?></strong>
                    <?php if($next):?>
                        <p>Next: <?=h(date('M j, g:i A',strtotime($next['booking_date'].' '.$next['booking_time'])))?></p>
                        <?php else:?>
                            <p>No upcoming booking.</p>
                            <?php endif;?>
                        </div>
                    </section>
                    <div class="management-grid customer-actions">
                        <a class="management-card" href="booking.php">
                            <span>01</span>
                            <h3>Book Multiple Services</h3>
                            <p>Combine any currently available salon services in one appointment.</p></a><a class="management-card" href="ar-3d-nails.php"><span>02</span><h3>AR Nail Try-On</h3><p>Preview color, shape, and finish on your hand before you decide.</p></a><a class="management-card" href="saved-designs.php"><span>03</span><h3>Saved Designs</h3><p><?=$designs?> saved design<?= $designs===1?'':'s'?> ready to attach to a booking.</p></a><a class="management-card" href="account.php"><span>04</span><h3>My Account</h3><p>Manage contact information, technician preference, allergies, and security.</p></a></div></main><script src="js/site-ui.js?v=2" defer></script><script src="js/booking-notifications.js?v=1" defer></script></body></html>
