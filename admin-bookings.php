<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/db.php';require_once __DIR__.'/backend/csrf.php';require_once __DIR__.'/backend/faculty.php';requireSalonStaff();
require_once __DIR__.'/backend/late-policy.php';runLatePolicySweep($conn); // auto-cancel bookings past the late grace period
require_once __DIR__.'/backend/technician-helper.php';runTechnicianSweep($conn); // fill schedules ahead and send technician reminders

require_once __DIR__.'/backend/qrph-helper.php';
$qrCount=qrphTablesReady($conn)?(int)facultyQuery($conn,"SELECT count(*) n FROM payment_claim WHERE status='submitted'")[0]['n']:0;
$scheduleEnabled=facultyReady($conn);$technicians=$scheduleEnabled?facultyQuery($conn,"SELECT id,full_name FROM technicians WHERE status='active' ORDER BY full_name"):[];
$status=trim((string)($_GET['status']??''));$date=trim((string)($_GET['date']??''));$where=[];$params=[];$types='';
$q=mb_substr(trim((string)($_GET['q']??'')),0,120);
// Which days to list: upcoming by default; a search or a chosen date looks across all days.
$when=(string)($_GET['when']??(($q!==''||$date!=='')?'all':'upcoming'));if(!in_array($when,['upcoming','past','all'],true))$when='upcoming';
$sort=strtolower((string)($_GET['sort']??($when==='upcoming'?'asc':'desc')))==='asc'?'ASC':'DESC';
if($when==='upcoming'&&$date===''){$where[]='b.booking_date>=?';$params[]=date('Y-m-d');$types.='s';}
if($when==='past'&&$date===''){$where[]='b.booking_date<?';$params[]=date('Y-m-d');$types.='s';}
$listLimit=300;
if($q!==''){$where[]="(LOWER(b.full_name) LIKE ? OR LOWER(b.service_type) LIKE ? OR LOWER(b.payment_status) LIKE ?)";for($i=0;$i<3;$i++){$params[]='%'.mb_strtolower($q).'%';$types.='s';}}
$allowedStatuses=['Pending','Approved','Checked-in','Completed','Rejected','Cancelled','No-show'];
if($status!==''&&in_array($status,$allowedStatuses,true)){$where[]='b.status=?';$params[]=$status;$types.='s';}
if($date!==''){$where[]='b.booking_date=?';$params[]=$date;$types.='s';}
$sql="SELECT b.*,p.gateway p_gateway,p.method p_method,p.status p_status,p.reference_number,GROUP_CONCAT(CONCAT(bi.service_name,IF(bi.quantity>1,CONCAT(' x',bi.quantity),'')) ORDER BY bi.id SEPARATOR ', ') services FROM bookings b LEFT JOIN payments p ON p.booking_id=b.id LEFT JOIN booking_items bi ON bi.booking_id=b.id".($where?' WHERE '.implode(' AND ',$where):'')." GROUP BY b.id ORDER BY b.booking_date $sort,b.booking_time $sort LIMIT ".($listLimit+1);
$ownerView=isSuperAdmin(); // the owner can see appointments; the front desk acts on them
$stmt=$conn->prepare($sql);if($params)$stmt->bind_param($types,...$params);$stmt->execute();$bookings=$stmt->get_result();
function actionForm($id,$action,$label,$class,$confirm=''){return '<form class="inline-form" method="POST" action="backend/update-booking-status.php"'.($confirm?' onsubmit="return confirm(\''.h($confirm).'\')"':'').'>'.csrfInput().'<input type="hidden" name="booking_id" value="'.(int)$id.'"><input type="hidden" name="action" value="'.h($action).'"><button type="submit" class="btn '.h($class).' tiny">'.h($label).'</button></form>';}
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Appointments | Oh My Gracious</title><link rel="stylesheet" href="css/style.css?v=panel1"><link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head><body>
<?php if(isSuperAdmin()): require __DIR__.'/includes/owner-nav.php'; else: ?><?php require __DIR__.'/includes/frontdesk-nav.php'; ?><?php endif; ?>
<main class="page-wrap"><div class="page-heading"><div><h1>Appointments</h1><p><?=$ownerView?'View-only. The front desk approves, reschedules, checks in and completes appointments.':'Approve, reschedule, check in, complete and record payments.'?></p></div><nav class="view-tabs" aria-label="Which days"><?php foreach(['upcoming'=>'Upcoming','past'=>'Past','all'=>'All'] as $k=>$label):?><a href="admin-bookings.php?when=<?=$k?>"<?=$when===$k?' aria-current="page"':''?>><?=$label?></a><?php endforeach;?></nav></div><?php if(qrphEnabled($conn)):?><?php if($qrCount>0):?><div class="notice-row" role="status"><p><strong><?= (int)$qrCount?> QR Ph payment<?=$qrCount===1?'':'s'?></strong> waiting to be checked against the salon's receiving account.</p><a class="btn primary small" href="qrph-review.php">Check payments</a></div><?php else:?><p class="sub-note">No QR Ph payments to check. <a href="qrph-review.php?status=confirmed">View checked payments</a></p><?php endif;?><?php endif;?>
<?php if(!empty($_GET['error'])):?><div class="alert error"><?=h((string)$_GET['error'])?></div><?php endif;?><?php if(isset($_GET['updated'])):?><div class="alert success">Appointment updated.</div><?php endif;?>
<form class="filter-bar" method="GET" data-auto-apply><input type="hidden" name="when" value="<?=h($when)?>"><input type="search" aria-label="Search appointments" name="q" value="<?=h($q)?>" placeholder="Search customer, service or payment"><select name="sort"><option value="desc" <?=$sort==='DESC'?'selected':''?>>Newest appointment first</option><option value="asc" <?=$sort==='ASC'?'selected':''?>>Earliest appointment first</option></select><select name="status"><option value="">All statuses</option><?php foreach($allowedStatuses as $s):?><option <?=$status===$s?'selected':''?>><?=h($s)?></option><?php endforeach;?></select><input type="date" name="date" value="<?=h($date)?>" aria-label="Appointment date"><button class="btn secondary small">Search</button><a class="btn ghost small" href="admin-bookings.php?when=<?=h($when)?>">Clear</a></form>
<div class="table-card"><div class="table-scroll"><table class="stack-on-phone"><thead><tr><th>Customer</th><th>Services</th><th>Time</th><th>Total</th><th>Payment</th><th>Status</th><th><?=$ownerView?'Receipt':'Actions'?></th></tr></thead><tbody>
<?php if(!$bookings->num_rows):?><tr><td colspan="7" class="empty-cell"><?=$when==='upcoming'&&$q===''&&$status===''&&$date===''?'No upcoming appointments. New bookings will appear here.':'No appointments match these filters. Clear them to see the full list.'?></td></tr><?php endif;?><?php $shown=0;$lastDay=null;$rowsAll=[];while($r0=$bookings->fetch_assoc())$rowsAll[]=$r0;$ids0=array_column(array_slice($rowsAll,0,$listLimit),'id');bookingTermsPrefetch($conn,$ids0);qrphLatestClaimPrefetch($conn,$ids0);?>
<?php foreach($rowsAll as $b):if(++$shown>$listLimit)break;if($b['booking_date']!==$lastDay):$lastDay=$b['booking_date'];$dayTs=strtotime($b['booking_date']);?><tr class="day-row"><th colspan="7" scope="colgroup"><?=h(date('l, F j',$dayTs))?><?php if($b['booking_date']===date('Y-m-d')):?><small>Today</small><?php endif;?></th></tr><?php endif;?><?php $pstatus=$b['p_status']?:$b['payment_status'];$pmethod=$b['p_method']?:$b['payment_method'];$hasStarted=strtotime($b['booking_date'].' '.$b['booking_time'])<=time();$canStaffCancel=!$hasStarted&&$b['p_gateway']==='manual'&&$pstatus==='To Pay';?><tr>
<td data-label="Customer"><strong><?=h($b['full_name'])?></strong><br><small><?=h($b['phone_number']?:$b['email'])?></small><?php if(($b['booking_source']??'customer')!=='customer'):?><br><span class="muted"><?=h(ucwords(str_replace('_',' ',$b['booking_source'])))?></span><?php endif;?></td>
<td data-label="Services"><?=h($b['services']?:$b['service_type'])?><?php if(!empty($b['inspiration_photo_id'])):?><br><a class="inspiration-link" href="backend/gallery-image.php?id=<?=(int)$b['inspiration_photo_id']?>" target="_blank" rel="noopener"><img src="backend/gallery-image.php?id=<?=(int)$b['inspiration_photo_id']?>&amp;thumb=1" alt="" width="40" height="40" loading="lazy"> Inspiration photo</a><?php endif;?><?php if((int)$b['total_duration_minutes']>0):?><br><small>Est. ~<?= (int)$b['total_duration_minutes']?> min</small><?php endif;?></td>
<td data-label="Time"><strong><?=h(date('g:i A',strtotime($b['booking_time'])))?></strong></td>
<td data-label="Total"><?= !empty($b['amount_is_estimate'])?'From ':''?>₱<?=number_format((float)$b['amount'],2)?></td>
<?php $qc=$pstatus==='To Pay'?qrphLatestClaim($conn,(int)$b['id']):null;[$pm,$ps]=paymentDisplay((string)$pmethod,(string)$pstatus,$qc,true);?><td data-label="Payment"><?=h($pm)?><br><?=statusPill($ps)?><?php if($qc&&$qc['status']==='submitted'):?><br><a class="btn primary tiny" href="qrph-review.php">Check payment</a><?php endif;?></td>
<td data-label="Status"><?=statusPill($b['status'])?><?php if(!empty($b['status_reason'])&&in_array($b['status'],['Rejected','Cancelled'],true)):?><p class="status-reason"><?=h($b['status_reason'])?></p><?php endif;?></td>
<td class="cell-actions"><?php if($ownerView):?><?php if($pstatus==='Paid'):?><a class="btn ghost tiny" href="receipt.php?id=<?= (int)$b['id']?>">Receipt</a><?php else:?><span class="muted">—</span><?php endif;?><?php else:?><details class="action-menu"><summary class="btn secondary tiny">Actions</summary><div class="action-stack">
<?php
 // Technicians free at this booking's time, so the pop-up can mark the rest as unavailable.
 $freeTechs=[];if($scheduleEnabled&&in_array($b['status'],['Pending','Approved'],true)){foreach($technicians as $t)if(technicianAvailable($conn,(int)$t['id'],$b['booking_date'],substr((string)$b['booking_time'],0,5),max(60,(int)$b['total_duration_minutes']),(int)$b['id']))$freeTechs[]=(int)$t['id'];}
 $who=h($b['full_name']).', '.h(date('D, M j',strtotime($b['booking_date']))).' at '.h(date('g:i A',strtotime($b['booking_time'])));
?>
<p class="action-group-label">Appointment</p>
<?php /* Same choices, same order, all available at once (panel revision). Approve is hidden once the payment is confirmed. The server checks each one and explains if it can't be done. */ ?>
<?=actionForm($b['id'],'no_show','No Show','danger','Mark this customer as a no-show?')?>
<?=actionForm($b['id'],'check_in','Checked In','primary')?>
<?php if(in_array($pstatus,['Paid','Refund Required','Refunded'],true)):?><?php /* payment confirmed (QR Ph, PayPal or at the salon) = already approved: no Approve button */ ?><?php elseif($b['status']==='Pending'):?><button type="button" class="btn approve tiny" data-approve-booking="<?=(int)$b['id']?>" data-action="approve" data-tech="<?=assignedTechnician($conn,(int)$b['id'])?>" data-free="<?=h(implode(',',$freeTechs))?>" data-who="<?=$who?>">Approve</button><?php else:?><?=actionForm($b['id'],'approve','Approve','approve')?><?php endif;?>
<button type="button" class="btn danger tiny" data-reject-booking="<?=(int)$b['id']?>" data-mode="reject" data-who="<?=$who?>" data-reschedule="<?=$hasStarted?'':'admin-reschedule.php?id='.(int)$b['id']?>">Reject</button>
<a class="btn ghost tiny" href="receipt.php?id=<?= (int)$b['id']?>">Receipt</a>
<?php ob_start();?>
<?php if($b['status']==='Approved'&&!$hasStarted):?><a class="btn ghost tiny" href="admin-reschedule.php?id=<?= (int)$b['id']?>">Reschedule</a><?php endif;?>
<?php if($scheduleEnabled&&in_array($b['status'],['Approved','Checked-in'],true)):?><button type="button" class="btn secondary tiny" data-approve-booking="<?=(int)$b['id']?>" data-tech="<?=assignedTechnician($conn,(int)$b['id'])?>" data-action="assign" data-free="<?=h(implode(',',$freeTechs))?>" data-who="<?=$who?>"><?=assignedTechnician($conn,(int)$b['id'])?'Change technician':'Assign technician'?></button><?php endif;?>
<?php if($b['status']==='Approved'&&$canStaffCancel):?><button type="button" class="btn danger tiny" data-reject-booking="<?=(int)$b['id']?>" data-mode="cancel" data-who="<?=$who?>" data-reschedule="<?=$hasStarted?'':'admin-reschedule.php?id='.(int)$b['id']?>">Cancel</button><?php endif;?>
<?php if($b['status']==='Checked-in'):?><?=actionForm($b['id'],'complete','Complete','primary')?><?php endif;?>
<?php if($b['p_gateway']==='manual'&&$pstatus!=='Paid'&&in_array($b['status'],['Approved','Checked-in','Completed'],true)):?><?=actionForm($b['id'],'mark_paid','Mark Paid','approve','Confirm payment was received at the salon?')?><?php endif;?>
<?php $terms=bookingTerms($conn,(int)$b['id']);if($pstatus==='Paid'&&$terms&&(int)$terms['deposit_centavos']<(int)$terms['total_centavos']&&(int)$terms['balance_paid_cents']===0):?><form method="post" action="backend/record-balance.php" onsubmit="return confirm('Confirm the remaining cash balance was received at the salon?')"><?=csrfInput()?><input type="hidden" name="booking_id" value="<?=(int)$b['id']?>"><button class="btn secondary tiny">Record balance ₱<?=number_format(((int)$terms['total_centavos']-(int)$terms['deposit_centavos'])/100,2)?></button></form><?php endif;?>
<?php if(!empty($b['amount_is_estimate'])&&$pstatus==='Paid'&&in_array($b['status'],['Approved','Checked-in'],true)&&$terms):?><form method="post" action="backend/set-final-price.php" class="final-price-form"><?=csrfInput()?><input type="hidden" name="booking_id" value="<?=(int)$b['id']?>"><label for="final-<?=(int)$b['id']?>">Final price (₱)</label><input id="final-<?=(int)$b['id']?>" name="final_price" type="number" step="0.01" min="<?=h((string)$b['amount'])?>" value="<?=h((string)$b['amount'])?>" required><button class="btn secondary tiny">Set final price</button></form><?php endif;?>
<?php $more=trim(ob_get_clean()); if($more!==''):?><p class="action-group-label">More</p><?=$more?><?php endif;?>
</div></details><?php endif;?></td></tr><?php endforeach;?></tbody></table></div></div><?php if($shown>$listLimit):?><p class="list-note">Showing the first <?=$listLimit?>. Search or choose a date to narrow the list.</p><?php endif;?></main><?php if(!$ownerView):?>
<dialog id="approveBooking" class="record-dialog" aria-labelledby="approveTitle"><div class="record-head"><div><h2 id="approveTitle">Approve booking</h2><p class="muted" id="approvalSummary"></p></div><button type="button" class="dialog-close" data-close-dialog aria-label="Close">×</button></div>
<form method="post" action="backend/update-booking-status.php" class="record-form"><?=csrfInput()?><input type="hidden" name="action" value="approve"><input type="hidden" name="booking_id">
<div class="form-section"><div class="field"><label for="approveTech">Technician</label><select id="approveTech" name="technician_id" data-must-assign="<?=technicianSchedulingEnabled($conn)?'1':'0'?>" <?=technicianSchedulingEnabled($conn)?'required':''?>><option value=""><?=technicianSchedulingEnabled($conn)?'Choose a technician':'Assign later'?></option><?php foreach($technicians as $t):?><option value="<?=(int)$t['id']?>" data-name="<?=h($t['full_name'])?>"><?=h($t['full_name'])?></option><?php endforeach;?></select>
<p class="field-help" id="approveHelp">Only technicians working and free at this time can be chosen.</p></div></div>
<div class="record-actions"><button type="button" class="btn ghost" data-close-dialog>Back</button><button class="btn approve" id="approveSubmit">Approve booking</button></div></form></dialog>
<dialog id="rejectBooking" class="record-dialog" aria-labelledby="rejectTitle"><div class="record-head"><div><h2 id="rejectTitle">Reject booking</h2><p class="muted" id="rejectSummary"></p></div><button type="button" class="dialog-close" data-close-dialog aria-label="Close">×</button></div>
<form method="post" action="backend/update-booking-status.php" class="record-form"><?=csrfInput()?><input type="hidden" name="action" value="reject"><input type="hidden" name="booking_id">
<div class="form-section"><fieldset class="choice-list"><legend>Reason <span class="optional">the customer sees this</span></legend>
<label class="check-row"><input type="radio" name="reason_pick" value="The salon is fully booked at that time"> The salon is fully booked at that time</label><label class="check-row"><input type="radio" name="reason_pick" value="No technician is available for this service"> No technician is available for this service</label><label class="check-row"><input type="radio" name="reason_pick" value="This service is not available right now"> This service is not available right now</label><label class="check-row"><input type="radio" name="reason_pick" value="The salon is closed at that time"> The salon is closed at that time</label><label class="check-row"><input type="radio" name="reason_pick" value=""> Other</label></fieldset>
<div class="field"><label for="rejectReason">Message to the customer</label><textarea id="rejectReason" name="reason" rows="2" maxlength="300" required placeholder="Choose a reason above or write one"></textarea></div>
<div class="reject-alt" id="rejectAlt"><p>Is another time possible? Offer a new time instead of rejecting.</p><a class="btn secondary" id="rejectReschedule" href="#">Suggest a new time instead</a></div></div>
<div class="record-actions"><button type="button" class="btn ghost" data-close-dialog>Back</button><button class="btn danger" id="rejectSubmit">Reject booking</button></div></form></dialog>
<script>
(()=>{
 const ap=document.getElementById('approveBooking'),rj=document.getElementById('rejectBooking');
 document.querySelectorAll('[data-approve-booking]').forEach(btn=>btn.addEventListener('click',()=>{
  const assign=btn.dataset.action==='assign',free=(btn.dataset.free||'').split(',').filter(Boolean),sel=ap.querySelector('[name=technician_id]');
  ap.querySelector('[name=action]').value=assign?'assign':'approve';ap.querySelector('[name=booking_id]').value=btn.dataset.approveBooking;
  document.getElementById('approveTitle').textContent=assign?'Assign a technician':'Approve booking';
  document.getElementById('approveSubmit').textContent=assign?'Save technician':'Approve booking';
  document.getElementById('approvalSummary').textContent=btn.dataset.who||'';
  sel.required=assign||sel.dataset.mustAssign==='1';
  [...sel.options].forEach(o=>{if(!o.value)return;const ok=free.includes(o.value)||o.value===btn.dataset.tech;o.disabled=!ok;o.textContent=o.dataset.name+(ok?'':' (not available)');});
  sel.value=btn.dataset.tech&&btn.dataset.tech!=='0'?btn.dataset.tech:'';
  document.getElementById('approveHelp').textContent=free.length?'Only technicians working and free at this time can be chosen.':'No technician is free at this time. Approve without one and assign later, or reschedule.';
  btn.closest('details')?.removeAttribute('open');ap.showModal();
 }));
 document.querySelectorAll('[data-reject-booking]').forEach(btn=>btn.addEventListener('click',()=>{
  const cancel=btn.dataset.mode==='cancel';
  rj.querySelector('[name=action]').value=cancel?'cancel':'reject';rj.querySelector('[name=booking_id]').value=btn.dataset.rejectBooking;
  document.getElementById('rejectTitle').textContent=cancel?'Cancel appointment':'Reject booking';
  document.getElementById('rejectSubmit').textContent=cancel?'Cancel appointment':'Reject booking';
  document.getElementById('rejectSummary').textContent=btn.dataset.who||'';
  rj.querySelector('#rejectReason').value='';rj.querySelectorAll('[name=reason_pick]').forEach(r=>r.checked=false);
  const alt=document.getElementById('rejectAlt');alt.hidden=!btn.dataset.reschedule;document.getElementById('rejectReschedule').href=btn.dataset.reschedule||'#';
  btn.closest('details')?.removeAttribute('open');rj.showModal();
 }));
 rj.querySelectorAll('[name=reason_pick]').forEach(r=>r.addEventListener('change',()=>{const t=rj.querySelector('#rejectReason');t.value=r.value?r.value+'.':'';t.focus();}));
})();
</script>
<script src="js/record-dialogs.js?v=2" defer></script>
<?php endif;?><script src="js/site-ui.js?v=7" defer></script></body></html>
