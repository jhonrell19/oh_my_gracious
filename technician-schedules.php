<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/db.php';require_once __DIR__.'/backend/csrf.php';require_once __DIR__.'/backend/faculty.php';requireSalonStaff();
$ready=facultyReady($conn);$message='';$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 verifyCsrf();
 try{
  if(!$ready)throw new RuntimeException('The reviewed database migration must be applied first.');
  $tech=(int)($_POST['technician_id']??0);$date=(string)($_POST['date']??'');
  if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)||date('Y-m-d',strtotime($date))!==$date||$date<date('Y-m-d'))throw new RuntimeException('Choose today or a future date.');
  $windows=[];
  if(empty($_POST['day_off']))for($i=0;$i<2;$i++){
   $start=(string)($_POST['start'][$i]??'');$end=(string)($_POST['end'][$i]??'');
   if($start===''&&$end==='')continue;
   if(!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/',$start)||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/',$end)||$start>=$end||$end>'23:59')throw new RuntimeException('Enter valid working hours; split the day around breaks.');
   $windows[]=[$start,$end];
  }
  if(count($windows)===2&&intervalsOverlap(strtotime($windows[0][0]),strtotime($windows[0][1]),strtotime($windows[1][0]),strtotime($windows[1][1])))throw new RuntimeException('Working periods must not overlap.');
  $conn->begin_transaction();
  if(!facultyQuery($conn,'SELECT id FROM technicians WHERE id=? FOR UPDATE',[$tech]))throw new RuntimeException('Technician not found.');
  $reserved=facultyQuery($conn,"SELECT b.booking_time,b.total_duration_minutes FROM technician_assignments a JOIN bookings b ON b.id=a.booking_id WHERE a.technician_id=? AND b.booking_date=? AND b.status IN ('Pending','Approved','Checked-in')",[$tech,$date]);
  foreach($reserved as $b){$start=strtotime($date.' '.$b['booking_time']);$end=$start+max(60,(int)$b['total_duration_minutes'])*60;$covered=false;foreach($windows as $w)if($start>=strtotime($date.' '.$w[0])&&$end<=strtotime($date.' '.$w[1]))$covered=true;if(!$covered)throw new RuntimeException('This change conflicts with a reserved appointment. Reschedule it first.');}
  $s=$conn->prepare('DELETE FROM technician_work_windows WHERE technician_id=? AND work_date=?');$s->bind_param('is',$tech,$date);$s->execute();
  foreach($windows as [$start,$end]){$s=$conn->prepare('INSERT INTO technician_work_windows(technician_id,work_date,start_time,end_time) VALUES (?,?,?,?)');$s->bind_param('isss',$tech,$date,$start,$end);$s->execute();}
  audit($conn,'technician_schedule_updated','technician',$tech,['date'=>$date]);$conn->commit();$message='Working schedule saved.';
 }catch(Throwable $e){$conn->rollback();$error=get_class($e)===RuntimeException::class?$e->getMessage():'Schedule could not be saved.';}
}
$techs=facultyQuery($conn,"SELECT id,full_name FROM technicians WHERE status='active' ORDER BY full_name");
$date=(string)($_GET['date']??date('Y-m-d'));if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)||date('Y-m-d',strtotime($date))!==$date)$date=date('Y-m-d');
$rows=$ready?facultyQuery($conn,'SELECT w.*,t.full_name FROM technician_work_windows w JOIN technicians t ON t.id=w.technician_id WHERE work_date=? ORDER BY t.full_name,w.start_time',[$date]):[];
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Working schedules</title><link rel="stylesheet" href="css/style.css?v=menu3"><link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head><body>
<?php if(isSuperAdmin()):require __DIR__.'/includes/owner-nav.php';else: ?><header class="navbar"><a href="admin-dashboard.php">Front Desk</a><a href="admin-bookings.php">Appointments</a></header><?php endif; ?>
<main class="page-wrap"><h1>Technician working schedules</h1><p>Enter working periods for a date. Use two periods for a lunch break. No periods means a day off. Salon operating hours still apply.</p>
<?php if(!$ready):?><p class="alert warning">Schedule setup is waiting for the database migration.</p><?php endif;?>
<?php if($message):?><p class="alert success"><?=h($message)?></p><?php endif;?><?php if($error):?><p class="alert error"><?=h($error)?></p><?php endif;?>
<form method="post" class="panel"><?=csrfInput()?><fieldset <?=!$ready?'disabled':''?>><legend>Set a working day</legend><div class="form-grid two"><label>Technician<select name="technician_id" required><?php foreach($techs as $t):?><option value="<?=(int)$t['id']?>"><?=h($t['full_name'])?></option><?php endforeach;?></select></label><label>Date<input type="date" name="date" min="<?=date('Y-m-d')?>" value="<?=h($date)?>" required></label><?php for($i=0;$i<2;$i++):?><label>Period <?=$i+1?> start<input type="time" name="start[]"></label><label>Period <?=$i+1?> end<input type="time" name="end[]"></label><?php endfor;?></div><label class="check-row"><input type="checkbox" name="day_off" value="1">Day off</label><button class="btn primary">Save working day</button></fieldset></form>
<form class="filter-bar"><label>View date<input type="date" name="date" value="<?=h($date)?>"></label><button class="btn secondary">View</button></form><section class="panel"><h2>Scheduled working periods</h2><?php if(!$rows):?><p>No working periods configured for this date.</p><?php endif;?><?php foreach($rows as $r):?><p><strong><?=h($r['full_name'])?></strong> · <?=h(substr($r['start_time'],0,5))?>–<?=h(substr($r['end_time'],0,5))?></p><?php endforeach;?></section></main><script src="js/site-ui.js?v=4" defer></script></body></html>
