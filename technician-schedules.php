<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/db.php';require_once __DIR__.'/backend/csrf.php';require_once __DIR__.'/backend/faculty.php';require_once __DIR__.'/backend/technician-helper.php';requireSalonStaff();
$ready=facultyReady($conn)&&technicianFeaturesReady($conn);$message='';$error='';
$weekdays=[1=>'Monday',2=>'Tuesday',3=>'Wednesday',4=>'Thursday',5=>'Friday',6=>'Saturday',7=>'Sunday'];
$techs=facultyQuery($conn,"SELECT id,full_name FROM technicians WHERE status='active' ORDER BY full_name");
$sel=(int)($_GET['technician_id']??$_POST['technician_id']??($techs[0]['id']??0));
if($_SERVER['REQUEST_METHOD']==='POST'&&$ready){
 verifyCsrf();
 try{
  $tech=(int)($_POST['technician_id']??0);$action=(string)($_POST['action']??'');
  $conn->begin_transaction();
  if(!facultyQuery($conn,"SELECT id FROM technicians WHERE id=? AND status='active' FOR UPDATE",[$tech]))throw new DomainException('Choose an active technician.');
  if($action==='weekly'){
   $pattern=[];
   foreach($weekdays as $d=>$name){
    if(empty($_POST['works'][$d]))continue;
    for($i=0;$i<2;$i++){$p=parseWorkPeriod((string)($_POST['start'][$d][$i]??''),(string)($_POST['end'][$d][$i]??''));if($p)$pattern[$d][]=$p;}
    if(empty($pattern[$d]))throw new DomainException('Enter hours for '.$name.', or untick it to make it a day off.');
   }
   // Breaks: one lunch break and up to two 15-minute breaks, taken out of every working day.
   $breaks=[];
   $lunchStart=(string)($_POST['lunch_start']??'');$lunchMin=(int)($_POST['lunch_minutes']??0);
   if($lunchStart!==''&&$lunchMin>0){if(!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/',$lunchStart)||!in_array($lunchMin,[30,45,60,90],true))throw new DomainException('Choose a lunch start time and length.');$breaks[]=['kind'=>'lunch','start'=>$lunchStart,'minutes'=>$lunchMin];}
   foreach((array)($_POST['short_break']??[]) as $sb){$sb=(string)$sb;if($sb==='')continue;if(!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/',$sb))throw new DomainException('Enter valid 15-minute break times.');$breaks[]=['kind'=>'short','start'=>$sb,'minutes'=>OMG_SHORT_BREAK_MINUTES];}
   $mins=array_map(fn($b)=>[hm2min($b['start']),hm2min($b['start'])+$b['minutes']],$breaks);usort($mins,fn($a,$b)=>$a[0]<=>$b[0]);
   for($i=1;$i<count($mins);$i++)if($mins[$i][0]<$mins[$i-1][1])throw new DomainException('Breaks must not overlap each other.');
   if(technicianBreaksReady($conn))saveBreakRules($conn,$tech,$breaks);
   saveWeeklyPattern($conn,$tech,$pattern);
   audit($conn,'technician_weekly_hours_saved','technician',$tech);$message='Usual week and breaks saved for the next 8 weeks. Breaks are blocked from bookings. Days you edited one by one were kept.';
  }elseif($action==='day'){
   $date=(string)($_POST['date']??'');
   if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)||date('Y-m-d',strtotime($date))!==$date||$date<date('Y-m-d'))throw new DomainException('Choose today or a future date.');
   $periods=[];
   if(empty($_POST['day_off']))for($i=0;$i<2;$i++){$p=parseWorkPeriod((string)($_POST['day_start'][$i]??''),(string)($_POST['day_end'][$i]??''));if($p)$periods[]=$p;}
   if(empty($_POST['day_off'])&&!$periods)throw new DomainException('Enter working hours, or tick Day off.');
   if(periodsOverlap($periods))throw new DomainException('Working periods must not overlap.');
   $periods=applyBreaks($periods,breakRules($conn,$tech)); // usual breaks still apply on a changed day
   if(appointmentsOutside($conn,$tech,$date,$periods))throw new DomainException('This change would leave a booked appointment outside working hours. Reassign or reschedule it first.');
   setTechnicianDay($conn,$tech,$date,$periods,'manual');
   audit($conn,'technician_schedule_updated','technician',$tech,['date'=>$date]);$message='Hours for '.date('D, M j',strtotime($date)).' saved.';
  }elseif($action==='reset_day'){
   $date=(string)($_POST['date']??'');
   $pattern=weeklyPattern($conn,$tech);$periods=applyBreaks($pattern[isoWeekday($date)]??[],breakRules($conn,$tech));
   if(appointmentsOutside($conn,$tech,$date,$periods))throw new DomainException('The usual hours would leave a booked appointment outside working time.');
   setTechnicianDay($conn,$tech,$date,$periods,'pattern');$message='Day reset to the usual weekly hours.';
  }else throw new DomainException('Unknown action.');
  $conn->commit();$sel=$tech;
 }catch(DomainException $e){try{$conn->rollback();}catch(Throwable $i){}$error=$e->getMessage();}
 catch(Throwable $e){try{$conn->rollback();}catch(Throwable $i){}error_log('Schedules: '.$e->getMessage());$error='The schedule could not be saved. Try again.';}
}
$pattern=$ready&&$sel?weeklyPattern($conn,$sel):[];
$breaks=$ready&&$sel?breakRules($conn,$sel):[];$lunch=array_values(array_filter($breaks,fn($b)=>$b['kind']==='lunch'))[0]??null;$shorts=array_values(array_filter($breaks,fn($b)=>$b['kind']==='short'));
$upcoming=[];
if($ready&&$sel){$manual=array_flip(array_map(fn($r)=>substr((string)$r['work_date'],0,10),techRows($conn,"SELECT work_date FROM technician_schedule_days WHERE technician_id=? AND source='manual'",[$sel])));
 for($i=0;$i<14;$i++){$d=date('Y-m-d',strtotime("+$i days"));$upcoming[$d]=['periods'=>workPeriods($conn,$sel,$d),'leave'=>approvedLeaveOn($conn,$sel,$d),'manual'=>isset($manual[$d])];}}
$fmt=fn($t)=>date('g:i A',strtotime((string)$t));
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Technician schedules | Oh My Gracious</title><link rel="stylesheet" href="css/style.css?v=tech2"><link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head><body>
<?php if(isSuperAdmin())require __DIR__.'/includes/owner-nav.php';else require __DIR__.'/includes/frontdesk-nav.php';?>
<main class="page-wrap">
<div class="page-heading"><div><h1>Technician schedules</h1><p>Set each technician's usual week, then change single days when needed. Bookings can only be assigned inside these hours.</p></div><a class="btn secondary" href="technician-attendance.php">Attendance and leave</a></div>
<?php if(!$ready):?><div class="alert warning">Schedules need a database update first.</div><?php endif;?>
<?php if($message):?><div class="alert success" role="status"><?=h($message)?></div><?php endif;?><?php if($error):?><div class="alert error" role="alert"><?=h($error)?></div><?php endif;?>
<?php if(!$techs):?><p class="empty-state">No active technicians. Add one on the Technicians page.</p><?php else:?>
<nav class="chip-filter" aria-label="Technician"><?php foreach($techs as $t):?><a href="?technician_id=<?=(int)$t['id']?>"<?=(int)$t['id']===$sel?' aria-current="page"':''?>><?=h($t['full_name'])?></a><?php endforeach;?></nav>
<div class="two-col">
<form method="post" class="panel account-form"><?=csrfInput()?><input type="hidden" name="action" value="weekly"><input type="hidden" name="technician_id" value="<?=$sel?>">
<fieldset class="form-section"><legend>Usual week</legend>
<p class="field-help">Tick the days they work. Add a second period to leave a lunch break.</p>
<table class="week-hours"><thead><tr><th>Day</th><th>From</th><th>To</th><th>Then from</th><th>To</th></tr></thead><tbody>
<?php foreach($weekdays as $d=>$name):$p=$pattern[$d]??[];?><tr><th scope="row"><label class="check-row"><input type="checkbox" name="works[<?=$d?>]" value="1" <?=$p?'checked':''?>> <?=h($name)?></label></th>
<?php for($i=0;$i<2;$i++):?><td><input type="time" name="start[<?=$d?>][<?=$i?>]" value="<?=h($p[$i][0]??($i===0?'09:00':''))?>" aria-label="<?=h($name)?> period <?=$i+1?> start"></td><td><input type="time" name="end[<?=$d?>][<?=$i?>]" value="<?=h($p[$i][1]??($i===0?'18:00':''))?>" aria-label="<?=h($name)?> period <?=$i+1?> end"></td><?php endfor;?></tr><?php endforeach;?>
</tbody></table></fieldset>
<fieldset class="form-section"><legend>Breaks</legend>
<p class="field-help">Taken out of every working day, so no appointment can be assigned during them. Leave a box empty for no break.</p>
<div class="form-grid two">
<div class="field"><label for="lunchStart">Lunch starts</label><input id="lunchStart" type="time" name="lunch_start" value="<?=h($lunch['start']??'13:00')?>"></div>
<div class="field"><label for="lunchMin">Lunch length</label><select id="lunchMin" name="lunch_minutes"><option value="0">No lunch break</option><?php foreach([30,45,60,90] as $m):?><option value="<?=$m?>" <?=(int)($lunch['minutes']??($breaks?0:60))===$m?'selected':''?>><?=$m===90?'1 hour 30 minutes':($m===60?'1 hour':$m.' minutes')?></option><?php endforeach;?></select></div>
<div class="field"><label for="short1">15-minute break <span class="optional">morning</span></label><input id="short1" type="time" name="short_break[]" value="<?=h($shorts[0]['start']??($breaks?'':'11:30'))?>"></div>
<div class="field"><label for="short2">15-minute break <span class="optional">afternoon</span></label><input id="short2" type="time" name="short_break[]" value="<?=h($shorts[1]['start']??($breaks?'':'16:00'))?>"></div>
</div></fieldset>
<div class="form-actions"><button class="btn primary">Save usual week and breaks</button></div></form>
<section class="panel" aria-labelledby="nextHeading"><h2 id="nextHeading">Next 14 days</h2>
<ol class="week-list schedule-list"><?php foreach($upcoming as $d=>$info):?><li><div class="sched-row" data-open-dialog="day-<?=h($d)?>" tabindex="0"><span class="wl-day"><?=$d===date('Y-m-d')?'Today':h(date('D',strtotime($d)))?> <small><?=h(date('M j',strtotime($d)))?></small></span><span><?php if($info['leave']):?><?=statusPill('On leave')?><?php elseif(!$info['periods']):?><span class="muted">Day off</span><?php else:?><?=h(implode(', ',array_map(fn($p)=>$fmt($p[0]).'–'.$fmt($p[1]),$info['periods'])))?><?php endif;?><?php if($info['manual']):?> <small class="muted">changed</small><?php endif;?></span></div></li><?php endforeach;?></ol>
<p class="list-note">Select a day to change only that day.</p>
</section></div>
<?php foreach($upcoming as $d=>$info):?>
<dialog class="record-dialog" id="day-<?=h($d)?>" aria-labelledby="day-<?=h($d)?>-t"><div class="record-head"><div><h2 id="day-<?=h($d)?>-t"><?=h(date('l, F j',strtotime($d)))?></h2><p class="muted">Change this day only. The usual week stays the same.</p></div><button type="button" class="dialog-close" data-close-dialog aria-label="Close">×</button></div>
<form method="post" class="record-form"><?=csrfInput()?><input type="hidden" name="action" value="day"><input type="hidden" name="technician_id" value="<?=$sel?>"><input type="hidden" name="date" value="<?=h($d)?>">
<div class="form-section"><div class="form-grid two"><?php for($i=0;$i<2;$i++):?><div class="field"><label>Period <?=$i+1?> from<input type="time" name="day_start[]" value="<?=h($info['periods'][$i][0]??'')?>"></label></div><div class="field"><label>to<input type="time" name="day_end[]" value="<?=h($info['periods'][$i][1]??'')?>"></label></div><?php endfor;?></div>
<label class="check-row"><input type="checkbox" name="day_off" value="1" <?=!$info['periods']?'checked':''?>> Day off</label></div>
<div class="record-actions"><?php if($info['manual']):?><button class="btn ghost" name="action" value="reset_day" formnovalidate>Use usual hours</button><span class="spacer"></span><?php endif;?><button type="button" class="btn ghost" data-close-dialog>Cancel</button><button class="btn primary">Save day</button></div></form></dialog>
<?php endforeach;?>
<?php endif;?>
</main><script src="js/record-dialogs.js?v=2" defer></script><script src="js/site-ui.js?v=3" defer></script></body></html>
