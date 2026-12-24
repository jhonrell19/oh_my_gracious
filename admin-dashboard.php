<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/db.php';requireRegularAdmin();
require_once __DIR__.'/backend/late-policy.php';runLatePolicySweep($conn); // auto-cancel bookings past the late grace period
require_once __DIR__.'/backend/technician-helper.php';runTechnicianSweep($conn); // fill schedules ahead and send technician reminders

$today=date('Y-m-d');
function countQuery(mysqli|PgMysqliConnection $conn,string $sql):int{return (int)$conn->query($sql)->fetch_assoc()['total'];}
$totalToday=countQuery($conn,"SELECT COUNT(*) total FROM bookings WHERE booking_date=CURDATE() AND status IN ('Pending','Approved','Checked-in','Completed')"); // same rows as the agenda below
$pending=countQuery($conn,"SELECT COUNT(*) total FROM bookings WHERE status='Pending'");
$approvedToday=countQuery($conn,"SELECT COUNT(*) total FROM bookings WHERE booking_date=CURDATE() AND status='Approved'");
$checkedIn=countQuery($conn,"SELECT COUNT(*) total FROM bookings WHERE booking_date=CURDATE() AND status='Checked-in'");
$completedToday=countQuery($conn,"SELECT COUNT(*) total FROM bookings WHERE booking_date=CURDATE() AND status='Completed'");
$unpaid=countQuery($conn,"SELECT COUNT(*) total FROM bookings WHERE status IN ('Approved','Checked-in','Completed') AND payment_status<>'Paid'");
$customers=countQuery($conn,"SELECT COUNT(*) total FROM users WHERE role='user' AND account_status='active'");
$agenda=$conn->query("SELECT id,full_name,service_type,booking_time,status,payment_status FROM bookings WHERE booking_date=CURDATE() AND status IN ('Pending','Approved','Checked-in','Completed') ORDER BY booking_time,id");
$upcoming=$conn->query("SELECT id,full_name,service_type,booking_date,booking_time,status,payment_status FROM bookings WHERE booking_date>CURDATE() AND status IN ('Pending','Approved','Checked-in') ORDER BY booking_date,booking_time LIMIT 8");
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Front Desk Dashboard | Oh My Gracious</title><link rel="stylesheet" href="css/style.css?v=panel1"><link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head><body><?php require __DIR__.'/includes/frontdesk-nav.php'; ?><main class="page-wrap"><div class="page-heading"><div><h1>Today, <?=h(date('l, F j'))?></h1><p>Good day, <?=h($_SESSION['full_name'])?>. Here is who is coming in.</p></div><a class="btn secondary" href="availability-management.php">Availability</a></div><?php if(!empty($_GET['error'])):?><div class="alert error"><?=h((string)$_GET['error'])?></div><?php endif;?>
<ul class="at-a-glance" aria-label="Today at a glance"><li><b><?=$totalToday?></b><span>appointments today</span></li><li><b><?=$checkedIn?></b><span>checked in</span></li><li><b><?=$completedToday?></b><span>completed</span></li><li<?=$pending>0?' class="warn"':''?>><b><?=$pending?></b><span>awaiting approval</span></li><li<?=$unpaid>0?' class="warn"':''?>><b><?=$unpaid?></b><span>need payment recorded</span></li></ul>
<div class="two-col"><section class="panel" aria-labelledby="agendaHeading"><div class="section-heading"><div><h2 id="agendaHeading">Today's appointments</h2></div><a href="admin-bookings.php?date=<?=h($today)?>">Manage today</a></div>
<?php if(!$agenda->num_rows):?><p class="agenda-empty">No appointments today. New bookings will appear here.</p><?php else:?><ol class="agenda"><?php while($a=$agenda->fetch_assoc()):?><li><time><?=h(date('g:i A',strtotime((string)$a['booking_time'])))?></time><span><span class="who"><?=h($a['full_name'])?></span><span class="what"><?=h($a['service_type'])?></span></span><?=statusPill($a['status'])?></li><?php endwhile;?></ol><?php endif;?></section>
<section class="panel" aria-labelledby="nextHeading"><div class="section-heading"><div><h2 id="nextHeading">Coming up</h2></div><a href="admin-bookings.php">All appointments</a></div>
<?php if(!$upcoming->num_rows):?><p class="agenda-empty">Nothing booked after today yet.</p><?php else:?><ol class="agenda"><?php while($b=$upcoming->fetch_assoc()):?><li><time><?=h(date('M j',strtotime($b['booking_date'])))?><br><small><?=h(date('g:i A',strtotime($b['booking_time'])))?></small></time><span><span class="who"><?=h($b['full_name'])?></span><span class="what"><?=h($b['service_type'])?></span></span><?=statusPill($b['status'])?></li><?php endwhile;?></ol><?php endif;?></section></div>
</main><script src="js/site-ui.js?v=7" defer></script><script src="js/booking-notifications.js?v=2" defer></script></body></html>
