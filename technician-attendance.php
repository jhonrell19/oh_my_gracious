<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/db.php';require_once __DIR__.'/backend/csrf.php';require_once __DIR__.'/backend/faculty.php';require_once __DIR__.'/backend/technician-helper.php';requireSalonStaff();
$ready=technicianFeaturesReady($conn);$message='';$error='';$uid=(int)$_SESSION['user_id'];
$date=(string)($_GET['date']??$_POST['date']??date('Y-m-d'));if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)||date('Y-m-d',strtotime($date))!==$date)$date=date('Y-m-d');
$validDate=fn($d)=>preg_match('/^\d{4}-\d{2}-\d{2}$/',(string)$d)&&date('Y-m-d',strtotime((string)$d))===$d;
if($_SERVER['REQUEST_METHOD']==='POST'&&$ready){
 verifyCsrf();
 try{
  $action=(string)($_POST['action']??'');$tech=(int)($_POST['technician_id']??0);$note=mb_substr(trim((string)($_POST['note']??'')),0,240)?:null;
  $conn->begin_transaction();
  if(in_array($action,['present','absent','verify','clear'],true)){
   if($date>date('Y-m-d'))throw new DomainException('Attendance can only be recorded for today or earlier.');
   if(!facultyQuery($conn,'SELECT id FROM technicians WHERE id=? FOR UPDATE',[$tech]))throw new DomainException('Technician not found.');
   if($action==='present'){
    $in=(string)($_POST['check_in']??'');$out=(string)($_POST['check_out']??'');
    if(!preg_match('/^\d{2}:\d{2}$/',$in))throw new DomainException('Enter the check-in time.');
    if($out!==''&&(!preg_match('/^\d{2}:\d{2}$/',$out)||$out<$in))throw new DomainException('Check-out must be after check-in.');
    $inAt=$date.' '.$in.':00';$outAt=$out!==''?$date.' '.$out.':00':null;
    // Recorded by staff, so it is verified at the same time.
    $s=$conn->prepare("INSERT INTO technician_attendance(technician_id,work_date,status,check_in_at,check_out_at,recorded_by,verified_by,verified_at,note,updated_at) VALUES (?,?,'present',?,?,?,?,now(),?,now())
      ON CONFLICT (technician_id,work_date) DO UPDATE SET status='present',check_in_at=EXCLUDED.check_in_at,check_out_at=EXCLUDED.check_out_at,verified_by=EXCLUDED.verified_by,verified_at=now(),note=EXCLUDED.note,updated_at=now()");
    $s->bind_param('isssiis',$tech,$date,$inAt,$outAt,$uid,$uid,$note);$s->execute();$message='Marked present.';
   }elseif($action==='absent'){
    if(approvedLeaveOn($conn,$tech,$date))throw new DomainException('This technician is on approved leave that day, so they are not absent.');
    if(!workPeriods($conn,$tech,$date))throw new DomainException('That day is a day off for this technician, so they cannot be absent.');
    $s=$conn->prepare("INSERT INTO technician_attendance(technician_id,work_date,status,recorded_by,verified_by,verified_at,note,updated_at) VALUES (?,?,'absent',?,?,now(),?,now())
      ON CONFLICT (technician_id,work_date) DO UPDATE SET status='absent',check_in_at=NULL,check_out_at=NULL,verified_by=EXCLUDED.verified_by,verified_at=now(),note=EXCLUDED.note,updated_at=now()");
    $s->bind_param('isiis',$tech,$date,$uid,$uid,$note);$s->execute();$message='Marked absent.';
   }elseif($action==='verify'){
    $s=$conn->prepare('UPDATE technician_attendance SET verified_by=?,verified_at=now(),updated_at=now() WHERE technician_id=? AND work_date=?');
    $s->bind_param('iis',$uid,$tech,$date);$s->execute();
    if($s->affected_rows<1)throw new DomainException('There is nothing to verify yet.');$message='Attendance verified.';
   }else{
    $s=$conn->prepare('DELETE FROM technician_attendance WHERE technician_id=? AND work_date=?');$s->bind_param('is',$tech,$date);$s->execute();$message='Attendance record cleared.';
   }
   audit($conn,'technician_attendance_'.$action,'technician',$tech,['date'=>$date]);
  }elseif(in_array($action,['approve_leave','reject_leave','cancel_leave'],true)){
   $id=(int)($_POST['leave_id']??0);
   $l=facultyQuery($conn,'SELECT l.*,t.user_id,t.full_name FROM technician_leave l JOIN technicians t ON t.id=l.technician_id WHERE l.id=? FOR UPDATE',[$id])[0]??null;
   if(!$l)throw new DomainException('Leave request not found.');
   $range=date('M j',strtotime((string)$l['start_date'])).($l['end_date']!==$l['start_date']?' to '.date('M j',strtotime((string)$l['end_date'])):'');
   if($action==='approve_leave'){
    if($l['status']!=='pending')throw new DomainException('This request was already reviewed.');
    $clash=facultyQuery($conn,"SELECT b.id,b.booking_date,b.booking_time,b.full_name FROM technician_assignments a JOIN bookings b ON b.id=a.booking_id WHERE a.technician_id=? AND b.booking_date BETWEEN ? AND ? AND b.status IN ('Pending','Approved','Checked-in') ORDER BY b.booking_date,b.booking_time",[(int)$l['technician_id'],$l['start_date'],$l['end_date']]);
    if($clash)throw new DomainException($l['full_name'].' has '.count($clash).' booked '.(count($clash)===1?'appointment':'appointments').' during this leave (first: '.$clash[0]['full_name'].', '.date('M j g:i A',strtotime($clash[0]['booking_date'].' '.$clash[0]['booking_time'])).'). Reassign them on the Appointments page, then approve.');
    $s=$conn->prepare("UPDATE technician_leave SET status='approved',reviewed_by=?,reviewed_at=now(),review_note=? WHERE id=?");$s->bind_param('isi',$uid,$note,$id);$s->execute();
    if((int)$l['user_id']>0)createNotification($conn,(int)$l['user_id'],'Leave approved','Your leave '.$range.' was approved.','technician-schedule.php');
    $message='Leave approved. Those days can no longer be booked for '.$l['full_name'].'.';
   }elseif($action==='reject_leave'){
    if($l['status']!=='pending')throw new DomainException('This request was already reviewed.');
    $s=$conn->prepare("UPDATE technician_leave SET status='rejected',reviewed_by=?,reviewed_at=now(),review_note=? WHERE id=?");$s->bind_param('isi',$uid,$note,$id);$s->execute();
    if((int)$l['user_id']>0)createNotification($conn,(int)$l['user_id'],'Leave not approved','Your leave '.$range.' was not approved.'.($note?' Note: '.$note:''),'technician-schedule.php');
    $message='Leave request declined.';
   }else{
    if($l['status']!=='approved')throw new DomainException('Only approved leave can be cancelled here.');
    $s=$conn->prepare("UPDATE technician_leave SET status='cancelled',reviewed_by=?,reviewed_at=now(),review_note=? WHERE id=?");$s->bind_param('isi',$uid,$note,$id);$s->execute();
    if((int)$l['user_id']>0)createNotification($conn,(int)$l['user_id'],'Leave cancelled','Your approved leave '.$range.' was cancelled by the salon. You are scheduled as usual.','technician-schedule.php');
    $message='Leave cancelled. The technician is scheduled as usual again.';
   }
   audit($conn,'technician_'.$action,'technician_leave',$id);
  }elseif($action==='emergency'){
   if($date!==date('Y-m-d'))throw new DomainException('Emergency leave starts now, so it can only be recorded on today\'s view.');
   $affected=startEmergencyLeave($conn,$tech,$uid,(string)($_POST['duration']??''),(string)($_POST['note']??''),true);
   $message='Emergency leave recorded.'.($affected?' '.count($affected).' '.(count($affected)===1?'appointment needs':'appointments need').' another technician; see the list below.':' No appointments are affected.');
  }elseif($action==='add_leave'){
   $from=(string)($_POST['start_date']??'');$to=(string)($_POST['end_date']??'')?:$from;
   if(!$validDate($from)||!$validDate($to)||$to<$from)throw new DomainException('Choose a valid first and last day.');
   if((strtotime($to)-strtotime($from))/86400>60)throw new DomainException('Add at most 60 days at a time.');
   $t=facultyQuery($conn,'SELECT id,user_id,full_name FROM technicians WHERE id=? FOR UPDATE',[$tech])[0]??null;if(!$t)throw new DomainException('Choose a technician.');
   $clash=facultyQuery($conn,"SELECT b.id FROM technician_assignments a JOIN bookings b ON b.id=a.booking_id WHERE a.technician_id=? AND b.booking_date BETWEEN ? AND ? AND b.status IN ('Pending','Approved','Checked-in')",[$tech,$from,$to]);
   if($clash)throw new DomainException($t['full_name'].' has '.count($clash).' booked '.(count($clash)===1?'appointment':'appointments').' in those dates. Reassign them first.');
   $s=$conn->prepare("INSERT INTO technician_leave(technician_id,start_date,end_date,reason,status,requested_by,reviewed_by,reviewed_at) VALUES (?,?,?,?,'approved',?,?,now())");$s->bind_param('isssii',$tech,$from,$to,$note,$uid,$uid);$s->execute();
   if((int)$t['user_id']>0)createNotification($conn,(int)$t['user_id'],'Leave added','The salon recorded leave for you '.date('M j',strtotime($from)).($to!==$from?' to '.date('M j',strtotime($to)):'').'.','technician-schedule.php');
   audit($conn,'technician_leave_added','technician',$tech);$message='Leave added for '.$t['full_name'].'.';
  }else throw new DomainException('Unknown action.');
  $conn->commit();
 }catch(DomainException $e){try{$conn->rollback();}catch(Throwable $i){}$error=$e->getMessage();}
 catch(Throwable $e){try{$conn->rollback();}catch(Throwable $i){}error_log('Attendance: '.$e->getMessage());$error='That could not be saved. Try again.';}
}
$techs=facultyQuery($conn,"SELECT id,full_name,user_id FROM technicians WHERE status='active' ORDER BY full_name");
$rows=[];if($ready)foreach($techs as $t){$st=attendanceStatus($conn,(int)$t['id'],$date);
 // A technician whose hours were never set is not "off"; say so, so staff set them up.
 if($st['code']==='day_off'&&!weeklyPattern($conn,(int)$t['id'])&&!techRows($conn,'SELECT 1 FROM technician_schedule_days WHERE technician_id=? LIMIT 1',[(int)$t['id']]))$st['label']='No hours set';
 $rows[]=['t'=>$t,'periods'=>workPeriods($conn,(int)$t['id'],$date),'status'=>$st];}
$pending=$ready?facultyQuery($conn,"SELECT l.*,t.full_name FROM technician_leave l JOIN technicians t ON t.id=l.technician_id WHERE l.status='pending' ORDER BY l.start_date"):[];
$approved=$ready?facultyQuery($conn,"SELECT l.*,t.full_name FROM technician_leave l JOIN technicians t ON t.id=l.technician_id WHERE l.status='approved' AND l.end_date>=CURRENT_DATE ORDER BY l.start_date"):[];
$fmt=fn($t)=>date('g:i A',strtotime((string)$t));
$needsCover=$ready?appointmentsDuringLeave($conn):[];
$range=fn($l)=>date('M j',strtotime((string)$l['start_date'])).(!empty($l['start_time'])?' '.date('g:i A',strtotime((string)$l['start_time'])):'').($l['end_date']!==$l['start_date']?' – '.date('M j',strtotime((string)$l['end_date'])):'').(!empty($l['end_time'])?' – '.date('g:i A',strtotime((string)$l['end_time'])):'').(($l['kind']??'')==='emergency'?' '.statusPill('Emergency leave'):'');
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Technician attendance | Oh My Gracious</title><link rel="stylesheet" href="css/style.css?v=panel1"><link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head><body<?=$error!==''&&!empty($_POST['technician_id'])&&in_array($_POST['action']??'',['present','absent'],true)?' data-reopen="att-'.(int)$_POST['technician_id'].'"':''?>>
<?php if(isSuperAdmin())require __DIR__.'/includes/owner-nav.php';else require __DIR__.'/includes/frontdesk-nav.php';?>
<main class="page-wrap">
<div class="page-heading"><div><h1>Technician attendance</h1><p>Who is in, based on each technician's working hours. Appointments don't affect attendance.</p></div><a class="btn secondary" href="technician-schedules.php">Working hours</a></div>
<?php if(!$ready):?><div class="alert warning">Attendance needs a database update first.</div><?php endif;?>
<?php if($message):?><div class="alert success" role="status"><?=h($message)?></div><?php endif;?><?php if($error):?><div class="alert error" role="alert"><?=h($error)?></div><?php endif;?>
<?php if($pending):?><section class="panel leave-pending" aria-labelledby="pendHeading"><h2 id="pendHeading">Leave waiting for approval</h2>
<ul class="record-visits"><?php foreach($pending as $l):?><li><span><strong><?=h($l['full_name'])?></strong><br><?=h($range($l))?></span><span><?=h($l['reason']??'')?></span><form method="post" class="inline-form leave-actions"><?=csrfInput()?><input type="hidden" name="leave_id" value="<?=(int)$l['id']?>"><input name="note" maxlength="240" placeholder="Note (optional)" aria-label="Note for <?=h($l['full_name'])?>"><button class="btn ghost tiny" name="action" value="reject_leave">Decline</button><button class="btn primary tiny" name="action" value="approve_leave">Approve</button></form></li><?php endforeach;?></ul></section><?php endif;?>
<?php if($needsCover):?><section class="panel leave-pending" aria-labelledby="coverHeading"><h2 id="coverHeading">Appointments that need another technician</h2><p class="muted">Their technician is on leave or emergency leave. Open the day on Appointments and assign someone else.</p>
<ul class="record-visits"><?php foreach($needsCover as $c):?><li><span><strong><?=h(date('D, M j',strtotime((string)$c['booking_date'])))?></strong> <?=h($fmt($c['booking_time']))?></span><span><?=h($c['full_name'])?>, <?=h($c['service_type'])?><br><span class="muted">was <?=h($c['technician'])?></span></span><a class="btn secondary tiny" href="admin-bookings.php?date=<?=h(substr((string)$c['booking_date'],0,10))?>">Reassign</a></li><?php endforeach;?></ul></section><?php endif;?>
<form class="filter-bar" method="get"><label for="attDate" class="visually-hidden">Date</label><input id="attDate" type="date" name="date" value="<?=h($date)?>" max="<?=h(date('Y-m-d',strtotime('+60 days')))?>"><button class="btn secondary small">Show day</button><?php if($date!==date('Y-m-d')):?><a class="btn ghost small" href="technician-attendance.php">Today</a><?php endif;?></form>
<div class="table-card"><table class="stack-on-phone"><caption class="visually-hidden">Attendance for <?=h(date('l, F j',strtotime($date)))?></caption><thead><tr><th>Technician</th><th>Hours</th><th>Status</th><th>In / out</th><th><span class="visually-hidden">Actions</span></th></tr></thead><tbody>
<?php if(!$rows):?><tr><td colspan="5" class="empty-cell">No active technicians.</td></tr><?php endif;?>
<?php foreach($rows as $r):$t=$r['t'];$st=$r['status'];$rec=$st['record']??null;$tid=(int)$t['id'];?>
<tr data-open-dialog="att-<?=$tid?>"><td data-label="Technician"><strong><?=h($t['full_name'])?></strong><?php if(!$t['user_id']):?><br><span class="muted">No login yet</span><?php endif;?></td>
<td data-label="Hours"><?=$r['periods']?h(implode(', ',array_map(fn($p)=>$fmt($p[0]).'–'.$fmt($p[1]),$r['periods']))):'<span class="muted">—</span>'?></td>
<td data-label="Status"><?=statusPill($st['label'])?><?php if(($st['code']??'')==='on_break'):?><br><span class="muted">since <?=h($fmt($st['break']['started_at']))?></span><?php elseif(($st['code']??'')==='emergency'&&!empty($st['until'])):?><br><span class="muted">until <?=h($fmt($st['until']))?></span><?php endif;?><?php if(!empty($st['late'])):?> <span class="muted">late</span><?php endif;?><?php if(in_array($st['code'],['present','absent'],true)&&empty($rec['verified_at'])):?><br><span class="muted"><?=!empty($st['automatic'])?'No check-in recorded':'Not verified'?></span><?php endif;?></td>
<td data-label="In / out"><?=$rec&&$rec['check_in_at']?h($fmt($rec['check_in_at'])).($rec['check_out_at']?' – '.h($fmt($rec['check_out_at'])):''):'—'?></td>
<td class="cell-actions"><button type="button" class="btn secondary tiny" data-open-dialog="att-<?=$tid?>">Record</button></td></tr>
<?php endforeach;?></tbody></table></div>
<?php foreach($rows as $r):$t=$r['t'];$st=$r['status'];$rec=$st['record']??null;$tid=(int)$t['id'];?>
<dialog class="record-dialog" id="att-<?=$tid?>" aria-labelledby="att-<?=$tid?>-t"><div class="record-head"><div><h2 id="att-<?=$tid?>-t"><?=h($t['full_name'])?></h2><p class="muted"><?=h(date('l, F j',strtotime($date)))?>. Now: <?=h($st['label'])?>.</p></div><button type="button" class="dialog-close" data-close-dialog aria-label="Close">×</button></div>
<form method="post" class="record-form"><?=csrfInput()?><input type="hidden" name="technician_id" value="<?=$tid?>"><input type="hidden" name="date" value="<?=h($date)?>">
<?php if($date>date('Y-m-d')):?><p class="muted">Attendance can be recorded on the day itself.</p><?php elseif($st['code']==='on_leave'):?><p>On approved leave. Nothing to record.</p><?php else:?>
<div class="form-section"><div class="form-grid two"><div class="field"><label for="in<?=$tid?>">Checked in at</label><input id="in<?=$tid?>" type="time" name="check_in" value="<?=h($rec&&$rec['check_in_at']?date('H:i',strtotime((string)$rec['check_in_at'])):($r['periods'][0][0]??''))?>"></div>
<div class="field"><label for="out<?=$tid?>">Checked out at <span class="optional">optional</span></label><input id="out<?=$tid?>" type="time" name="check_out" value="<?=h($rec&&$rec['check_out_at']?date('H:i',strtotime((string)$rec['check_out_at'])):'')?>"></div></div>
<div class="field"><label for="note<?=$tid?>">Note <span class="optional">optional</span></label><input id="note<?=$tid?>" name="note" maxlength="240" value="<?=h($rec['note']??'')?>" placeholder="Arrived late because of traffic"></div></div>
<?php $taken=breaksTaken($conn,$tid,$date); if($taken):?><h3>Breaks taken</h3><ul class="record-visits"><?php foreach($taken as $bk):$len=$bk['ended_at']?(int)round((strtotime((string)$bk['ended_at'])-strtotime((string)$bk['started_at']))/60):null;?><li><span><?=$bk['kind']==='lunch'?'Lunch':'15-minute break'?></span><span><?=h($fmt($bk['started_at']))?><?=$bk['ended_at']?' – '.h($fmt($bk['ended_at'])):' (still on break)'?></span><span><?=$len!==null?$len.' min':''?><?=$len!==null&&$bk['kind']==='short'&&$len>OMG_SHORT_BREAK_MINUTES+5?' '.statusPill('Long'):''?></span></li><?php endforeach;?></ul><?php endif;?>
<?php if($date===date('Y-m-d')&&$r['periods']&&$st['code']!=='emergency'):?><details class="emergency-staff"><summary>Record emergency leave</summary>
<fieldset class="choice-list"><legend class="visually-hidden">How long</legend><?php foreach(OMG_EMERGENCY_DURATIONS as $k=>$label):?><label class="check-row"><input type="radio" name="duration" value="<?=h($k)?>" <?=$k==='rest'?'checked':''?>> <?=h($label)?></label><?php endforeach;?></fieldset>
<p class="field-help">Starts now and uses the note above as the reason. Their appointments in that time are listed for reassignment.</p>
<button class="btn danger" name="action" value="emergency" formnovalidate>Start emergency leave</button></details><?php endif;?>
<div class="record-actions"><?php if($rec):?><button class="btn ghost" name="action" value="clear" formnovalidate>Clear record</button><?php endif;?><span class="spacer"></span><?php if($rec&&empty($rec['verified_at'])):?><button class="btn secondary" name="action" value="verify" formnovalidate>Verify as recorded</button><?php endif;?><?php if($r['periods']):?><button class="btn danger" name="action" value="absent" formnovalidate>Mark absent</button><?php endif;?><button class="btn primary" name="action" value="present">Mark present</button></div>
<?php endif;?></form></dialog>
<?php endforeach;?>
<div class="two-col leave-cols">
<section class="panel" aria-labelledby="leaveHeading"><h2 id="leaveHeading">Upcoming approved leave</h2>
<?php if(!$approved):?><p class="muted">No leave coming up.</p><?php else:?><ul class="record-visits"><?php foreach($approved as $l):?><li><span><strong><?=h($l['full_name'])?></strong></span><span><?=strip_tags($range($l),'<span>')?><?php if($l['reason']):?> <span class="muted"><?=h($l['reason'])?></span><?php endif;?></span><form method="post" class="inline-form"><?=csrfInput()?><input type="hidden" name="leave_id" value="<?=(int)$l['id']?>"><button class="btn ghost tiny" name="action" value="cancel_leave" onclick="return confirm('Cancel this leave? The technician becomes bookable again on these days.')">Cancel leave</button></form></li><?php endforeach;?></ul><?php endif;?></section>
<form method="post" class="panel account-form"><?=csrfInput()?><input type="hidden" name="action" value="add_leave">
<fieldset class="form-section"><legend>Add leave or a day off</legend>
<div class="field"><label for="lvTech">Technician</label><select id="lvTech" name="technician_id" required><?php foreach($techs as $t):?><option value="<?=(int)$t['id']?>"><?=h($t['full_name'])?></option><?php endforeach;?></select></div>
<div class="form-grid two"><div class="field"><label for="lvFrom">First day</label><input id="lvFrom" type="date" name="start_date" required></div><div class="field"><label for="lvTo">Last day <span class="optional">optional</span></label><input id="lvTo" type="date" name="end_date"></div></div>
<div class="field"><label for="lvNote">Reason <span class="optional">optional</span></label><input id="lvNote" name="note" maxlength="240"></div></fieldset>
<div class="form-actions"><button class="btn primary">Add approved leave</button></div></form>
</div>
</main><script src="js/record-dialogs.js?v=2" defer></script><script src="js/site-ui.js?v=7" defer></script></body></html>
