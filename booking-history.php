<?php
require_once __DIR__.'/backend/authorization.php';
require_once __DIR__.'/backend/db.php';
require_once __DIR__.'/backend/csrf.php';
require_once __DIR__.'/backend/booking-helper.php';
requireCustomer();
$uid=(int)$_SESSION['user_id'];
$cutoff=(int)getSetting($conn,'customer_cancel_cutoff_minutes','15');
$stmt=$conn->prepare("SELECT b.*,p.method AS p_method,p.status AS p_status,p.gateway AS p_gateway,p.reference_number,GROUP_CONCAT(CONCAT(bi.service_name,IF(bi.quantity>1,CONCAT(' x',bi.quantity),'')) ORDER BY bi.id SEPARATOR ', ') services FROM bookings b LEFT JOIN payments p ON p.booking_id=b.id LEFT JOIN booking_items bi ON bi.booking_id=b.id WHERE b.user_id=? GROUP BY b.id ORDER BY b.booking_date DESC,b.booking_time DESC");
$stmt->bind_param('i',$uid);$stmt->execute();$bookings=$stmt->get_result();
?>
<!doctype html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Booking History | Oh My Gracious</title><link rel="stylesheet" href="css/style.css"></head><body>
<header class="navbar"><div class="logo"><img src="assets/oh-my-gracious-logo.png" class="salon-logo-image" alt=""><span class="salon-brand-title">Oh My Gracious</span></div><nav><a href="user-dashboard.php">Dashboard</a><a href="booking.php">Book</a><a class="active" href="booking-history.php">History</a><a href="saved-designs.php">Saved Designs</a><a href="account.php">My Account</a><a href="logout.php" class="logout-btn">Logout</a><?php include __DIR__ . '/includes/notification-bell.php'; ?></nav></header>
<main class="page-wrap"><div class="page-heading"><div><p class="eyebrow">MY APPOINTMENTS</p><h1>Booking History</h1><p>View payment details and manage appointments before they begin.</p></div><a class="btn primary" href="booking.php">New Booking</a></div>
<div class="alert info"><strong>Cancellation deadline:</strong> <?= (int)$cutoff ?> minutes before appointment start. Once an appointment starts, is checked in, or online checkout has begun, use salon staff support. <strong>Online payments are normally non-refundable for customer-initiated cancellations, except as required by law.</strong></div>
<?php if(isset($_GET['created'])):?><div class="alert success">Booking request submitted successfully.</div><?php endif;?>
<?php if(isset($_GET['cancelled'])):?><div class="alert success">Booking cancelled.</div><?php endif;?>
<?php if(!empty($_GET['error'])):?><div class="alert error"><?=h((string)$_GET['error'])?></div><?php endif;?>
<div class="table-card"><div class="table-scroll"><table><thead><tr><th>Date & Time</th><th>Services</th><th>Total</th><th>Appointment</th><th>Payment</th><th>Actions</th></tr></thead><tbody>
<?php if(!$bookings->num_rows):?><tr><td colspan="6" class="empty-cell">No bookings yet.</td></tr><?php endif;?>
<?php while($b=$bookings->fetch_assoc()):
$pstatus=$b['p_status']?:$b['payment_status'];$pmethod=$b['p_method']?:$b['payment_method'];
$canCancel=customerCanCancel($conn,$b)&&$pstatus==='To Pay'&&($b['p_gateway']??'manual')==='manual';
$canPay=paymongoEnabled()&&empty($b['amount_is_estimate'])&&in_array($b['status'],['Pending','Approved'],true)&&in_array($pstatus,['To Pay','Pending Online Payment'],true)&&strtotime($b['booking_date'].' '.$b['booking_time'])>time();
?><tr>
<td><strong><?=h(date('M j, Y',strtotime($b['booking_date'])))?></strong><br><span class="muted"><?=h(date('g:i A',strtotime($b['booking_time'])))?></span></td>
<td><?=h($b['services']?:$b['service_type'])?><?php if((int)$b['total_duration_minutes']>0):?><br><span class="muted">~<?= (int)$b['total_duration_minutes']?> min</span><?php endif;?></td>
<td><?=!empty($b['amount_is_estimate'])?'From ':''?>₱<?=number_format((float)$b['amount'],2)?></td>
<td><span class="status <?=h(strtolower(str_replace([' ','-'],'',$b['status'])))?>"><?=h($b['status'])?></span></td>
<td><strong><?=h($pmethod==='Cash'?'Pay at Salon':$pmethod)?></strong><br><span class="status neutral"><?=h($pstatus)?></span><?php if($b['reference_number']):?><br><small>Reference: <?=h($b['reference_number'])?></small><?php endif;?></td>
<td><div class="action-stack">
<?php if($canPay):?><form method="post" action="backend/create-paymongo-checkout.php" onsubmit="return confirm('Once paid online, customer-initiated cancellations are normally non-refundable except as required by law. Continue to PayMongo?')"><?=csrfInput()?><input type="hidden" name="booking_id" value="<?=(int)$b['id']?>"><button class="btn primary small" type="submit">Pay Online</button></form><?php endif;?>
<?php if($pstatus==='Paid'):?><a class="btn ghost small" href="receipt.php?id=<?=(int)$b['id']?>">View Receipt</a><?php endif;?>
<?php if($canCancel):?><form method="post" action="backend/cancel-booking.php" onsubmit="return confirm('Cancel this booking and release the reserved service hours?')"><?=csrfInput()?><input type="hidden" name="booking_id" value="<?=(int)$b['id']?>"><button class="btn danger small" type="submit">Cancel Booking</button></form>
<?php elseif(in_array($b['status'],['Pending','Approved','Checked-in'],true)):?><span class="field-help">Cancellation closed. Contact salon staff.</span><?php endif;?>
</div></td></tr><?php endwhile;?></tbody></table></div></div></main><script src="js/site-ui.js?v=2" defer></script></body></html>
