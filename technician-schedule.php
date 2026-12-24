<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/db.php';require_once __DIR__.'/backend/csrf.php';require_once __DIR__.'/backend/technician-helper.php';
requireTechnician();
$me=technicianForUser($conn,(int)$_SESSION['user_id']);
$message='';$error='';
if($me&&$_SERVER['REQUEST_METHOD']==='POST'){
    verifyCsrf();$tid=(int)$me['id'];$uid=(int)$_SESSION['user_id'];
    try{
        $action=(string)($_POST['action']??'');
        if($action==='request_leave'){
            $from=(string)($_POST['start_date']??'');$to=(string)($_POST['end_date']??'')?:$from;
            $reason=mb_substr(trim((string)($_POST['reason']??'')),0,240);
            foreach([$from,$to] as $d)if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$d)||date('Y-m-d',strtotime($d))!==$d)throw new DomainException('Choose valid dates.');
            if($from<date('Y-m-d'))throw new DomainException('Leave can only be requested for today or later.');
            if($to<$from)throw new DomainException('The last day must be on or after the first day.');
            if((strtotime($to)-strtotime($from))/86400>60)throw new DomainException('Request at most 60 days at a time.');
            $r=$reason!==''?$reason:null;
            $s=$conn->prepare("INSERT INTO technician_leave(technician_id,start_date,end_date,reason,requested_by) VALUES (?,?,?,?,?)");
            $s->bind_param('isssi',$tid,$from,$to,$r,$uid);$s->execute();
            audit($conn,'technician_leave_requested','technician',$tid,['from'=>$from,'to'=>$to]);
            notifyActiveStaff($conn,'Leave request',$me['full_name'].' asked for leave '.date('M j',strtotime($from)).($to!==$from?' to '.date('M j',strtotime($to)):'').'.','technician-attendance.php');
            $message='Leave request sent. You will be notified when it is reviewed.';
        }elseif($action==='cancel_leave'){
            $id=(int)($_POST['leave_id']??0);
            $s=$conn->prepare("UPDATE technician_leave SET status='cancelled' WHERE id=? AND technician_id=? AND status='pending'");
            $s->bind_param('ii',$id,$tid);$s->execute();
            if($s->affected_rows<1)throw new DomainException('Only pending requests can be withdrawn. Ask the front desk to change approved leave.');
            $message='Leave request withdrawn.';
        }
    }catch(DomainException $e){$error=$e->getMessage();}
}
$days=[];$leave=[];
if($me){
    $tid=(int)$me['id'];
    $leave=techRows($conn,"SELECT * FROM technician_leave WHERE technician_id=? AND end_date>=? AND status IN ('pending','approved','rejected') ORDER BY start_date",[$tid,date('Y-m-d',strtotime('-30 days'))]);
    for($i=0;$i<21;$i++){$d=date('Y-m-d',strtotime("+$i days"));$days[$d]=['periods'=>workPeriods($conn,$tid,$d),'leave'=>approvedLeaveOn($conn,$tid,$d)];}
    $pattern=weeklyPattern($conn,$tid);
}
$fmt=fn($t)=>date('g:i A',strtotime((string)$t));
$weekdays=[1=>'Monday',2=>'Tuesday',3=>'Wednesday',4=>'Thursday',5=>'Friday',6=>'Saturday',7=>'Sunday'];
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Schedule and leave | Oh My Gracious</title><link rel="stylesheet" href="css/style.css?v=panel1"><link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head><body>
<?php require __DIR__.'/includes/technician-nav.php';?>
<main class="page-wrap">
<div class="page-heading"><div><h1>Schedule and leave</h1><p>Your working hours for the next three weeks. The front desk sets your hours and approves leave.</p></div></div>
<?php if($message):?><div class="alert success" role="status"><?=h($message)?></div><?php endif;?><?php if($error):?><div class="alert error" role="alert"><?=h($error)?></div><?php endif;?>
<?php if(!$me):?><p class="empty-state">This login is not linked to a technician profile yet. Ask the owner.</p><?php else:?>
<div class="two-col">
<section class="panel" aria-labelledby="hoursHeading"><h2 id="hoursHeading">Next 21 days</h2>
<ol class="week-list schedule-list"><?php foreach($days as $d=>$info):?><li><div class="sched-row"><span class="wl-day"><?=$d===date('Y-m-d')?'Today':h(date('D',strtotime($d)))?> <small><?=h(date('M j',strtotime($d)))?></small></span><span><?php if($info['leave']):?><?=statusPill('On leave')?><?php elseif(!$info['periods']):?><span class="muted">Day off</span><?php else:?><?=h(implode(', ',array_map(fn($p)=>$fmt($p[0]).'–'.$fmt($p[1]),$info['periods'])))?><?php endif;?></span></div></li><?php endforeach;?></ol>
</section>
<div>
<form method="post" class="panel account-form"><?=csrfInput()?><input type="hidden" name="action" value="request_leave">
<fieldset class="form-section"><legend>Request leave</legend>
<div class="form-grid two"><div class="field"><label for="lvFrom">First day</label><input id="lvFrom" type="date" name="start_date" min="<?=h(date('Y-m-d'))?>" required></div>
<div class="field"><label for="lvTo">Last day <span class="optional">same day if empty</span></label><input id="lvTo" type="date" name="end_date" min="<?=h(date('Y-m-d'))?>"></div></div>
<div class="field"><label for="lvReason">Reason <span class="optional">optional</span></label><input id="lvReason" name="reason" maxlength="240" placeholder="Family event, medical appointment"></div>
</fieldset><div class="form-actions"><button class="btn primary">Send request</button></div></form>
<section class="panel" aria-labelledby="leaveHeading"><h2 id="leaveHeading">My leave</h2>
<?php if(!$leave):?><p class="muted">No leave requests.</p><?php else:?><ul class="record-visits"><?php foreach($leave as $l):?><li><span><?=h(date('M j',strtotime((string)$l['start_date'])))?><?=$l['end_date']!==$l['start_date']?' – '.h(date('M j',strtotime((string)$l['end_date']))):''?><?=($l['kind']??'')==='emergency'?' '.statusPill('Emergency leave'):''?></span><span><?=h($l['reason']??'')?><?php if($l['review_note']):?> <span class="muted">(<?=h($l['review_note'])?>)</span><?php endif;?></span><span><?=statusPill(ucfirst($l['status']))?><?php if($l['status']==='pending'):?> <form method="post" class="inline-form"><?=csrfInput()?><input type="hidden" name="action" value="cancel_leave"><input type="hidden" name="leave_id" value="<?=(int)$l['id']?>"><button class="btn ghost tiny">Withdraw</button></form><?php endif;?></span></li><?php endforeach;?></ul><?php endif;?>
</section>
</div></div>
<?php if(!empty($pattern)):?><p class="list-note">Usual week: <?=h(implode('; ',array_map(fn($d)=>$weekdays[$d].' '.implode(', ',array_map(fn($p)=>$fmt($p[0]).'–'.$fmt($p[1]),$pattern[$d])),array_keys($pattern))))?>.</p><?php endif;?>
<?php endif;?>
</main><script src="js/site-ui.js?v=7" defer></script></body></html>
