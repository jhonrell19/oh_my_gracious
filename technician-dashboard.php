<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/db.php';require_once __DIR__.'/backend/csrf.php';require_once __DIR__.'/backend/technician-helper.php';
requireTechnician();
runTechnicianSweep($conn);
$me=technicianForUser($conn,(int)$_SESSION['user_id']);
$message='';$error='';
if($me&&$_SERVER['REQUEST_METHOD']==='POST'){
    verifyCsrf();$tid=(int)$me['id'];$today=date('Y-m-d');$uid=(int)$_SESSION['user_id'];
    try{
        if(($_POST['action']??'')==='check_in'){
            if(($problem=selfCheckInProblem($conn,$tid))!=='')throw new DomainException($problem);
            $s=$conn->prepare("INSERT INTO technician_attendance(technician_id,work_date,status,check_in_at,recorded_by) VALUES (?,?,'present',now(),?) ON CONFLICT (technician_id,work_date) DO NOTHING");
            $s->bind_param('isi',$tid,$today,$uid);$s->execute();
            if($s->affected_rows<1)throw new DomainException('Your attendance for today is already recorded.');
            audit($conn,'technician_checked_in','technician',$tid);$message='Checked in at '.date('g:i A').'. The front desk will verify it.';
        }elseif(($_POST['action']??'')==='check_out'){
            $s=$conn->prepare("UPDATE technician_attendance SET check_out_at=now(),updated_at=now() WHERE technician_id=? AND work_date=? AND status='present' AND check_out_at IS NULL");
            $s->bind_param('is',$tid,$today);$s->execute();
            if($s->affected_rows<1)throw new DomainException('Check in first, or you have already checked out.');
            audit($conn,'technician_checked_out','technician',$tid);$message='Checked out at '.date('g:i A').'.';
        }
    }catch(DomainException $e){$error=$e->getMessage();}
}
$today=date('Y-m-d');
$attendance=$me?attendanceStatus($conn,(int)$me['id'],$today):null;
$periods=$me?workPeriods($conn,(int)$me['id'],$today):[];
$appointments=$me?techRows($conn,"SELECT b.id,b.full_name,b.phone_number,b.service_type,b.booking_date,b.booking_time,b.total_duration_minutes,b.status,b.notes,b.inspiration_photo_id,u.allergy_notes,u.nail_preferences
    FROM technician_assignments a JOIN bookings b ON b.id=a.booking_id LEFT JOIN users u ON u.id=b.user_id
    WHERE a.technician_id=? AND b.booking_date BETWEEN ? AND ? AND b.status IN ('Pending','Approved','Checked-in','Completed')
    ORDER BY b.booking_date,b.booking_time",[(int)$me['id'],$today,date('Y-m-d',strtotime('+14 days'))]):[];
$byDay=[];foreach($appointments as $a)$byDay[substr((string)$a['booking_date'],0,10)][]=$a;
$fmt=fn($t)=>date('g:i A',strtotime((string)$t));
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>My appointments | Oh My Gracious</title><link rel="stylesheet" href="css/style.css?v=tech1"><link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head><body>
<?php require __DIR__.'/includes/technician-nav.php';?>
<main class="page-wrap">
<?php if(!$me):?>
<div class="page-heading"><div><h1>Your account isn't linked yet</h1><p>Ask the owner to link this login to your technician profile.</p></div></div>
<?php else:?>
<div class="page-heading"><div><h1>Today, <?=h(date('l, F j'))?></h1><p>Good day, <?=h(strtok((string)$me['full_name'],' '))?>. These are the appointments assigned to you.</p></div></div>
<?php if($message):?><div class="alert success" role="status"><?=h($message)?></div><?php endif;?><?php if($error):?><div class="alert error" role="alert"><?=h($error)?></div><?php endif;?>
<section class="panel attendance-today" aria-labelledby="attHeading">
<div><h2 id="attHeading">Attendance</h2>
<p class="att-line"><?=statusPill($attendance['label'])?>
<?php if($periods):?><span>Working <?=h(implode(' and ',array_map(fn($p)=>$fmt($p[0]).'–'.$fmt($p[1]),$periods)))?></span><?php endif;?></p>
<?php $rec=$attendance['record']??null; if($rec&&$rec['check_in_at']):?><p class="muted">Checked in <?=h($fmt($rec['check_in_at']))?><?=$rec['check_out_at']?', checked out '.h($fmt($rec['check_out_at'])):''?>. <?=$rec['verified_at']?'Verified by the front desk.':'Waiting for front desk verification.'?></p><?php endif;?>
</div>
<form method="post" class="att-actions"><?=csrfInput()?>
<?php if(!$rec&&$attendance['code']==='not_checked_in'):?><button class="btn primary" name="action" value="check_in">Check in</button>
<?php elseif($rec&&$rec['status']==='present'&&!$rec['check_out_at']):?><button class="btn secondary" name="action" value="check_out">Check out</button><?php endif;?>
</form>
</section>
<?php if(!$byDay):?><p class="empty-state">No appointments assigned to you in the next two weeks. New ones will pop up here.</p><?php endif;?>
<?php foreach($byDay as $day=>$rows):?>
<section class="panel tech-day" aria-labelledby="d<?=h($day)?>"><h2 id="d<?=h($day)?>"><?=$day===$today?'Today':h(date('l, F j',strtotime($day)))?> <small><?=count($rows)?> <?=count($rows)===1?'appointment':'appointments'?></small></h2>
<ol class="agenda"><?php foreach($rows as $a):$aid=(int)$a['id'];$allergy=trim((string)$a['allergy_notes']);?>
<li data-open-dialog="appt-<?=$aid?>" tabindex="0" class="agenda-clickable"><time><?=h($fmt($a['booking_time']))?></time><span><span class="who"><?=h($a['full_name'])?></span><span class="what"><?=h($a['service_type'])?></span><?php if($allergy!==''&&strcasecmp($allergy,'N/A')!==0&&strcasecmp($allergy,'none')!==0):?><span class="allergy-flag">Allergy: <?=h(mb_strimwidth($allergy,0,40,'…'))?></span><?php endif;?></span><?=statusPill($a['status'])?></li>
<?php endforeach;?></ol></section>
<?php foreach($rows as $a):$aid=(int)$a['id'];?>
<dialog class="record-dialog" id="appt-<?=$aid?>" aria-labelledby="appt-<?=$aid?>-t"><div class="record-head"><div><h2 id="appt-<?=$aid?>-t"><?=h($a['full_name'])?></h2><p class="muted"><?=h(date('l, F j',strtotime((string)$a['booking_date'])))?> at <?=h($fmt($a['booking_time']))?></p></div><button type="button" class="dialog-close" data-close-dialog aria-label="Close">×</button></div>
<div class="record-form"><dl class="detail-list">
<div><dt>Services</dt><dd><?=h($a['service_type'])?></dd></div>
<div><dt>Status</dt><dd><?=statusPill($a['status'])?></dd></div>
<div><dt>Mobile</dt><dd><?=$a['phone_number']?'<a href="tel:'.h($a['phone_number']).'">'.h($a['phone_number']).'</a>':'—'?></dd></div>
<div><dt>Allergies</dt><dd><?=h(trim((string)$a['allergy_notes'])?:'Not recorded')?></dd></div>
<div><dt>Nail preferences</dt><dd><?=h(trim((string)$a['nail_preferences'])?:'—')?></dd></div>
<div><dt>Booking notes</dt><dd><?=h(trim((string)$a['notes'])?:'—')?></dd></div>
</dl>
<?php if(!empty($a['inspiration_photo_id'])):?><h3>Inspiration photo</h3><img class="dialog-photo" src="backend/gallery-image.php?id=<?=(int)$a['inspiration_photo_id']?>" alt="Customer's chosen inspiration" loading="lazy"><?php endif;?>
<div class="record-actions"><button type="button" class="btn ghost" data-close-dialog>Close</button></div></div></dialog>
<?php endforeach;?>
<?php endforeach;?>
<?php endif;?>
</main>
<script src="js/record-dialogs.js?v=2" defer></script><script src="js/site-ui.js?v=3" defer></script></body></html>
