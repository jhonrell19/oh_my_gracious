<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/db.php';requireSuperAdmin();
require_once __DIR__.'/backend/late-policy.php';runLatePolicySweep($conn); // auto-cancel bookings past the late grace period
require_once __DIR__.'/backend/technician-helper.php';runTechnicianSweep($conn); // fill schedules ahead and send technician reminders

require_once __DIR__.'/backend/faculty.php';
require_once __DIR__.'/backend/report-rules.php';
function metric($c,string $sql){return $c->query($sql)->fetch_assoc()['total'];}
function liveMetric($c,string $from,string $to): float {$total=0;foreach(reportPaymentRows($c,$from,$to,'live') as $p)$total+=collectedInRange($p,$from,$to);return $total;}
$tomorrow=date('Y-m-d',strtotime('+1 day'));
$today=liveMetric($conn,date('Y-m-d'),$tomorrow);$month=liveMetric($conn,date('Y-m-01'),$tomorrow);$total=liveMetric($conn,'1970-01-01',$tomorrow);
$customers=metric($conn,"SELECT COUNT(*) total FROM users WHERE role='user'");
$admins=metric($conn,"SELECT COUNT(*) total FROM users WHERE role='admin' AND account_status='active'");
$services=metric($conn,"SELECT COUNT(*) total FROM services WHERE status='active'");
$unavailable=metric($conn,"SELECT COUNT(*) total FROM services WHERE status='active' AND booking_availability='unavailable'");
// Last 30 days (incl. today): appointments per day and live collections per day, as two charts.
$chartFrom=date('Y-m-d',strtotime('-29 days'));
$collectionSeries=dailyCollectionsFromPayments(reportPaymentRows($conn,$chartFrom,$tomorrow,'live'),$chartFrom,$tomorrow);
$bookingSeries=dailyCountSeries(facultyQuery($conn,"SELECT booking_date AS day,COUNT(*) AS n FROM bookings WHERE booking_date>=? AND booking_date<? AND status NOT IN ('Cancelled','Rejected') GROUP BY booking_date",[$chartFrom,$tomorrow]),$chartFrom,$tomorrow);
$bookings30=array_sum($bookingSeries);$collections30=array_sum($collectionSeries);
// Next 7 days at a glance.
$weekEnd=date('Y-m-d',strtotime('+7 days'));$upcoming=[];
foreach(facultyQuery($conn,"SELECT booking_date AS day,COUNT(*) AS n,SUM(CASE WHEN status='Pending' THEN 1 ELSE 0 END) AS pending FROM bookings WHERE booking_date>=? AND booking_date<? AND status IN ('Pending','Approved','Checked-in') GROUP BY booking_date",[date('Y-m-d'),$weekEnd]) as $r)$upcoming[substr((string)$r['day'],0,10)]=['n'=>(int)$r['n'],'pending'=>(int)$r['pending']];
// Today's agenda and pending count.
$agenda=facultyQuery($conn,"SELECT id,full_name,service_type,booking_time,status FROM bookings WHERE booking_date=? AND status IN ('Pending','Approved','Checked-in','Completed') ORDER BY booking_time,id",[date('Y-m-d')]);
$awaiting=(int)metric($conn,"SELECT COUNT(*) total FROM bookings WHERE status='Pending' AND booking_date>=CURRENT_DATE");
$jsonFlags=JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT;
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Owner Dashboard | Oh My Gracious</title><link rel="stylesheet" href="css/style.css?v=dash1"><link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head><body><?php require __DIR__.'/includes/owner-nav.php'; ?><main class="page-wrap">
<div class="page-heading"><div><h1>Today, <?=h(date('l, F j'))?></h1><p>Appointments, collections and the week ahead.</p></div><a class="btn secondary" href="owner-calendar.php">Open calendar</a></div>
<ul class="at-a-glance" aria-label="Today at a glance">
<li><b>₱<?=number_format((float)$today,2)?></b><span>collected today</span></li>
<li><b>₱<?=number_format((float)$month,2)?></b><span>this month</span></li>
<li><b><?=count($agenda)?></b><span>appointments today</span></li>
<li<?=$awaiting>0?' class="warn"':''?>><b><?=$awaiting?></b><span>awaiting approval</span></li>
<?php if((int)$unavailable>0):?><li class="warn"><b><?=(int)$unavailable?></b><span>services paused</span></li><?php endif;?>
</ul>
<div class="two-col">
<section class="panel" aria-labelledby="agendaHeading"><div class="section-heading"><div><h2 id="agendaHeading">Today's appointments</h2></div><a href="admin-bookings.php?date=<?=h(date('Y-m-d'))?>">Manage today</a></div>
<?php if(!$agenda):?><p class="agenda-empty">No appointments today. New bookings will appear here.</p><?php else:?><ol class="agenda"><?php foreach($agenda as $a):?><li><time datetime="<?=h(substr((string)$a['booking_time'],0,5))?>"><?=h(date('g:i A',strtotime((string)$a['booking_time'])))?></time><span><span class="who"><?=h($a['full_name'])?></span><span class="what"><?=h($a['service_type'])?></span></span><?=statusPill($a['status'])?></li><?php endforeach;?></ol><?php endif;?>
</section>
<section class="panel" aria-labelledby="weekHeading"><div class="section-heading"><div><h2 id="weekHeading">Next 7 days</h2></div></div>
<ol class="week-list"><?php for($i=0;$i<7;$i++):$d=date('Y-m-d',strtotime("+$i days"));$u=$upcoming[$d]??['n'=>0,'pending'=>0];?><li><a href="admin-bookings.php?date=<?=h($d)?>"<?=$i===0?' aria-current="date"':''?>><span class="wl-day"><?=$i===0?'Today':h(date('D',strtotime($d)))?> <small><?=h(date('M j',strtotime($d)))?></small></span><span class="wl-count"><b><?=$u['n']?></b> <?=$u['n']===1?'appointment':'appointments'?></span><?php if($u['pending']>0):?><span class="wl-pending"><?=$u['pending']?> awaiting approval</span><?php endif;?></a></li><?php endfor;?></ol>
</section>
</div>
<section class="panel" aria-labelledby="trendHeading"><div class="section-heading"><div><h2 id="trendHeading">Last 30 days</h2><p>Hover or use the arrow keys on a chart to see each day.</p></div><a href="revenue-reports.php">Full reports</a></div>
<div class="wave-pair">
<figure class="wave-chart" data-format="count" data-label="Appointments per day" data-summary="Appointments per day over the last 30 days, <?=(int)$bookings30?> in total"><figcaption><span>Appointments per day</span><strong><?=(int)$bookings30?></strong><small>by appointment date, excluding cancelled and rejected</small></figcaption><div class="wave-plot"></div><script type="application/json"><?=json_encode($bookingSeries,$jsonFlags)?></script></figure>
<figure class="wave-chart" data-format="peso" data-label="Collections per day" data-summary="Live collections per day over the last 30 days, ₱<?=number_format($collections30,2)?> in total"><figcaption><span>Collections per day</span><strong>₱<?=number_format($collections30,2)?></strong><small>verified live payments by payment date. All time: ₱<?=number_format((float)$total,2)?></small></figcaption><div class="wave-plot"></div><script type="application/json"><?=json_encode($collectionSeries,$jsonFlags)?></script></figure>
</div>
<details class="chart-table"><summary>View as table</summary><div class="table-scroll"><table><thead><tr><th>Date</th><th>Appointments</th><th>Collections</th></tr></thead><tbody><?php foreach(array_reverse(array_keys($bookingSeries)) as $d):?><tr><td><?=h(date('D, M j',strtotime($d)))?></td><td><?=(int)$bookingSeries[$d]?></td><td>₱<?=number_format((float)($collectionSeries[$d]??0),2)?></td></tr><?php endforeach;?></tbody></table></div></details>
</section>
<section class="manage-section" aria-labelledby="manageHeading"><h2 id="manageHeading">Manage the salon</h2>
<ul class="link-list">
<li><a href="revenue-reports.php"><strong>Sales and revenue</strong><span>Collections and booking counts by day, week or month.</span></a></li>
<li><a href="services-management.php"><strong>Services and prices</strong><span><?= (int)$services?> active services, categories and prices.</span></a></li>
<li><a href="technician-management.php"><strong>Technicians and booking times</strong><span>Working schedules, fixed times and customers per time slot.</span></a></li>
<li><a href="customers.php"><strong>Customers</strong><span><?= (int)$customers?> customer accounts and their booking history.</span></a></li>
<li><a href="admin-management.php"><strong>Front desk accounts</strong><span><?= (int)$admins?> active. Create, suspend or reactivate.</span></a></li>
<li><a href="audit-logs.php"><strong>Activity log</strong><span>Staff and system changes, for accountability.</span></a></li>
</ul></section>
</main><script src="js/site-ui.js?v=5" defer></script><script src="js/booking-notifications.js?v=2" defer></script><script src="js/wave-chart.js?v=2" defer></script></body></html>
