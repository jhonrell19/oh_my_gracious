<?php
require_once __DIR__.'/backend/authorization.php';
require_once __DIR__.'/backend/db.php';
require_once __DIR__.'/backend/csrf.php';
require_once __DIR__.'/backend/booking-helper.php';
requireRegularAdmin();

$message='';$type='success';
$selectedDate=trim((string)($_GET['date']??$_POST['date']??date('Y-m-d')));
if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$selectedDate))$selectedDate=date('Y-m-d');

if($_SERVER['REQUEST_METHOD']==='POST'){
    verifyCsrf();$action=(string)($_POST['action']??'');
    try{
        if($action==='service_availability'){
            $id=(int)($_POST['service_id']??0);$availability=(string)($_POST['booking_availability']??'available');$reason=trim((string)($_POST['unavailable_reason']??''));
            if($id<=0||!in_array($availability,['available','unavailable'],true))throw new RuntimeException('Invalid service availability update.');
            if($availability==='available')$reason='';
            $s=$conn->prepare('UPDATE services SET booking_availability=?,unavailable_reason=? WHERE id=? AND status="active"');$s->bind_param('ssi',$availability,$reason,$id);$s->execute();
            audit($conn,'service_booking_availability_'.$availability,'service',$id,['reason'=>$reason]);$message='Service availability updated.';
        }elseif($action==='slot_override'){
            $time=normalizeSlotTime((string)($_POST['slot_time']??''));$status=(string)($_POST['slot_status']??'open');$reason=trim((string)($_POST['reason']??''));$capacity=max(1,min(50,(int)($_POST['capacity']??1)));
            if($time===''||!in_array($status,['open','closed'],true))throw new RuntimeException('Invalid time-slot update.');
            $conn->begin_transaction();
            ensureInventoryRowForUpdate($conn,$selectedDate,$time);
            $current=$conn->prepare('SELECT COUNT(*) total FROM booking_slots WHERE slot_date=? AND slot_time=?');$current->bind_param('ss',$selectedDate,$time);$current->execute();$reserved=(int)$current->get_result()->fetch_assoc()['total'];
            if($capacity<$reserved)throw new RuntimeException('Capacity cannot be lower than the '.$reserved.' bookings occupying this hour.');
            $u=$conn->prepare('UPDATE booking_slot_inventory SET capacity=?,status=?,reason=?,reserved_count=?,updated_by=? WHERE slot_date=? AND slot_time=?');
            $uid=(int)$_SESSION['user_id'];$u->bind_param('issiiss',$capacity,$status,$reason,$reserved,$uid,$selectedDate,$time);$u->execute();
            audit($conn,'booking_slot_override','slot',null,['date'=>$selectedDate,'time'=>$time,'capacity'=>$capacity,'status'=>$status,'reason'=>$reason]);$conn->commit();$message='Daily time-slot availability updated.';
        }
    }catch(Throwable $e){try{$conn->rollback();}catch(Throwable $ignored){}$message=$e->getMessage();$type='error';}
}
$services=$conn->query("SELECT id,service_name,category,booking_availability,unavailable_reason FROM services WHERE status='active' ORDER BY category,display_order,service_name");
$slots=effectiveSlotRows($conn,$selectedDate);
// Find open times across dates (read-only search; same rules as the customer booking page).
$searchFrom=trim((string)($_GET['find_from']??''));
$searching=$searchFrom!=='';
if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$searchFrom)||$searchFrom<date('Y-m-d'))$searchFrom=date('Y-m-d');
$searchDays=(int)($_GET['find_days']??14);if(!in_array($searchDays,[7,14,30],true))$searchDays=14;
$searchPeriod=in_array($_GET['find_period']??'',['AM','PM'],true)?(string)$_GET['find_period']:'';
$searchMin=max(1,min(10,(int)($_GET['find_min']??1)));
$durationServices=$conn->query("SELECT id,service_name,duration_minutes FROM services WHERE status='active' AND booking_availability='available' ORDER BY category,display_order,service_name")->fetch_all(MYSQLI_ASSOC);
$searchService=(int)($_GET['find_service']??0);$searchDuration=60;$searchServiceName='';
foreach($durationServices as $ds)if((int)$ds['id']===$searchService){$searchDuration=max(15,(int)$ds['duration_minutes']);$searchServiceName=(string)$ds['service_name'];}
$openResults=[];$openCount=0;
if($searching){
    foreach(openTimesInRange($conn,$searchFrom,$searchDays,$searchDuration) as $d=>$times){
        $hits=array_values(array_filter($times,fn($t)=>$t['available']&&$t['remaining']>=$searchMin&&($searchPeriod===''||$t['period']===$searchPeriod)));
        $openResults[$d]=$hits;$openCount+=count($hits);
    }
}
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Availability | Oh My Gracious</title><link rel="stylesheet" href="css/style.css"></head><body>
<header class="navbar"><div class="logo"><img src="assets/oh-my-gracious-logo.png" class="salon-logo-image" alt="" loading="eager"><span class="salon-brand-title">Oh My Gracious<small>Front Desk</small></span></div><nav><a href="admin-dashboard.php">Dashboard</a><a href="admin-bookings.php">Appointments</a><a class="active" href="availability-management.php">Availability</a><a href="customers.php">Customers</a><a href="staff-security.php">Security</a><a href="logout.php" class="logout-btn">Logout</a></nav></header>
<main class="page-wrap"><div class="page-heading"><div><p class="eyebrow">OPERATIONS CONTROL</p><h1>Service & Time Availability</h1><p>Temporarily close services when staff are unavailable, and close or limit individual booking times for a selected date.</p></div></div>
<?php if($message):?><div class="alert <?=$type?>"><?=h($message)?></div><?php endif;?>
<section class="panel"><div class="section-heading"><div><h2>Service Availability</h2><p>This does not delete or change owner pricing. It only controls whether customers can currently book the service.</p></div></div><label for="availabilityServiceSearch">Search services</label><input id="availabilityServiceSearch" type="search" placeholder="Search service name or category…" aria-label="Search services"><p class="field-help" id="availabilitySearchCount" aria-live="polite"></p><div class="table-scroll"><table id="availabilityServicesTable"><thead><tr><th>Category</th><th>Service</th><th>Booking Status</th><th>Reason</th><th>Save</th></tr></thead><tbody><?php while($s=$services->fetch_assoc()):$fid='svc-'.$s['id'];?><tr><td><?=h($s['category'])?></td><td><strong><?=h($s['service_name'])?></strong></td><td><select form="<?=$fid?>" name="booking_availability"><option value="available" <?=$s['booking_availability']==='available'?'selected':''?>>Available</option><option value="unavailable" <?=$s['booking_availability']==='unavailable'?'selected':''?>>Unavailable</option></select></td><td><input form="<?=$fid?>" name="unavailable_reason" value="<?=h($s['unavailable_reason'])?>" placeholder="e.g. Stylist unavailable"></td><td><form id="<?=$fid?>" method="POST"><?=csrfInput()?><input type="hidden" name="action" value="service_availability"><input type="hidden" name="service_id" value="<?= (int)$s['id']?>"><input type="hidden" name="date" value="<?=h($selectedDate)?>"><button class="btn secondary tiny">Save</button></form></td></tr><?php endwhile;?></tbody></table></div></section>
<section class="panel" id="find-open-times"><div class="section-heading"><div><h2>Find Open Times</h2><p>Search open booking times across several days, using the same rules customers see when booking.</p></div></div>
<form method="GET" class="filter-bar find-open-form" action="availability-management.php#find-open-times"><input type="hidden" name="date" value="<?=h($selectedDate)?>">
<label>From<input type="date" name="find_from" min="<?=h(date('Y-m-d'))?>" value="<?=h($searchFrom)?>" required></label>
<label>Next<select name="find_days"><?php foreach([7,14,30] as $nd):?><option value="<?=$nd?>" <?=$searchDays===$nd?'selected':''?>><?=$nd?> days</option><?php endforeach;?></select></label>
<label>Service length<select name="find_service"><option value="0">Any (1 hour)</option><?php foreach($durationServices as $ds):?><option value="<?=(int)$ds['id']?>" <?=$searchService===(int)$ds['id']?'selected':''?>><?=h($ds['service_name'])?> (<?=(int)$ds['duration_minutes']?> min)</option><?php endforeach;?></select></label>
<label>Time of day<select name="find_period"><option value="">Any time</option><option value="AM" <?=$searchPeriod==='AM'?'selected':''?>>Morning</option><option value="PM" <?=$searchPeriod==='PM'?'selected':''?>>Afternoon / evening</option></select></label>
<label>At least<select name="find_min"><?php foreach([1,2,3,5] as $m):?><option value="<?=$m?>" <?=$searchMin===$m?'selected':''?>><?=$m?> free spot<?=$m===1?'':'s'?></option><?php endforeach;?></select></label>
<button class="btn primary">Search</button></form>
<?php if($searching):?><p class="field-help" aria-live="polite"><?=$openCount?> open time<?=$openCount===1?'':'s'?> from <?=h(date('M j',strtotime($searchFrom)))?> over <?=$searchDays?> days<?=$searchServiceName!==''?' for '.h($searchServiceName).' ('.$searchDuration.' min)':''?>.</p>
<div class="open-days"><?php foreach($openResults as $d=>$hits):?><div class="open-day<?=$hits?'':' none'?>"><a class="open-day-date" href="availability-management.php?date=<?=h($d)?>#time-slots"><strong><?=h(date('D, M j',strtotime($d)))?></strong><small><?=$hits?count($hits).' open':'No open times'?></small></a><?php if($hits):?><div class="open-times"><?php foreach($hits as $t):?><a class="open-time" href="availability-management.php?date=<?=h($d)?>#time-slots" title="Manage <?=h(date('D, M j',strtotime($d)))?>"><?=h(date('g:i A',strtotime($t['value'])))?><span><?=(int)$t['remaining']?> left</span></a><?php endforeach;?></div><?php endif;?></div><?php endforeach;?><?php if(!$openResults):?><p>No bookable dates in this range.</p><?php endif;?></div><?php endif;?>
</section>
<section class="panel" id="time-slots"><div class="section-heading"><div><h2>Daily Time Slots</h2><p>Use this for staff shortages, events, equipment issues, or unusually busy days.</p></div><form method="GET" class="inline-form"><input type="date" name="date" value="<?=h($selectedDate)?>"><button class="btn ghost small">Load Date</button></form></div><label for="availabilityTimeSearch">Search time slots</label><input id="availabilityTimeSearch" type="search" placeholder="Search time or period (e.g., 10:00, AM)…" aria-label="Search time slots"><p id="availabilityTimeCount" class="field-help" aria-live="polite"></p><div class="table-scroll"><table id="availabilityTimeTable"><thead><tr><th>Time</th><th>Period</th><th>Booked</th><th>Capacity</th><th>Status</th><th>Reason</th><th>Save</th></tr></thead><tbody><?php foreach($slots as $slot):$fid='slot-'.str_replace(':','-',substr($slot['slot_time'],0,5));?><tr><td><strong><?=h(date('g:i A',strtotime($slot['slot_time'])))?></strong></td><td><?=h($slot['period'])?></td><td><?= (int)$slot['reserved_count']?> / <?= (int)$slot['capacity']?></td><td><input form="<?=$fid?>" type="number" name="capacity" min="1" max="50" value="<?= (int)$slot['capacity']?>"></td><td><select form="<?=$fid?>" name="slot_status"><option value="open" <?=$slot['slot_status']==='open'?'selected':''?>>Open</option><option value="closed" <?=$slot['slot_status']==='closed'?'selected':''?>>Closed</option></select></td><td><input form="<?=$fid?>" name="reason" value="<?=h($slot['reason'])?>" placeholder="Optional reason"></td><td><form id="<?=$fid?>" method="POST"><?=csrfInput()?><input type="hidden" name="action" value="slot_override"><input type="hidden" name="date" value="<?=h($selectedDate)?>"><input type="hidden" name="slot_time" value="<?=h($slot['slot_time'])?>"><button class="btn secondary tiny">Save</button></form></td></tr><?php endforeach;?></tbody></table></div></section>
</main><script>const filterEl=document.getElementById('availabilityServiceSearch');if(filterEl){const rows=[...document.querySelectorAll('#availabilityServicesTable tbody tr')], count=document.getElementById('availabilitySearchCount');function applyFilter(){const q=filterEl.value.trim().toLowerCase();let visible=0;rows.forEach(r=>{const ok=r.textContent.toLowerCase().includes(q);r.hidden=!ok;if(ok)visible++});count.textContent=visible+' service'+(visible===1?'':'s')+' found';}filterEl.addEventListener('input',applyFilter);applyFilter();}const timeSearch=document.getElementById('availabilityTimeSearch');if(timeSearch){const rows=[...document.querySelectorAll('#availabilityTimeTable tbody tr')],count=document.getElementById('availabilityTimeCount');function filterTimes(){const q=timeSearch.value.toLowerCase().trim();let visible=0;rows.forEach(r=>{const ok=r.textContent.toLowerCase().includes(q);r.hidden=!ok;if(ok)visible++;});count.textContent=visible+' time slot'+(visible===1?'':'s')+' found';}timeSearch.addEventListener('input',filterTimes);filterTimes();}</script><script src="js/site-ui.js?v=2" defer></script></body></html>
