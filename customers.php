<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/person-rules.php';require_once __DIR__.'/backend/db.php';require_once __DIR__.'/backend/csrf.php';require_once __DIR__.'/backend/faculty.php';requireRegularAdmin();   // customer list: front desk only (panel revision)
$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
    verifyCsrf();
    $id=(int)($_POST['user_id']??0);
    $phone=normalizePhilippinePhone((string)($_POST['phone_number']??''));
    $prefs=trim((string)($_POST['nail_preferences']??''));
    $allergies=trim((string)($_POST['allergy_notes']??''));
    $tech=($_POST['preferred_technician_id']??'')!==''?(int)$_POST['preferred_technician_id']:null;
    $back=(string)($_POST['return']??'');$back=preg_match('/^[a-z0-9=&%+._-]*$/i',$back)?$back:'';
    $phoneProblem=mobileNumberProblem((string)($_POST['phone_number']??''));
    if($id<=0||!$phone||$phoneProblem!==null)$error='Mobile number: '.($phoneProblem??'Enter all 11 digits.');
    elseif($allergies==='')$error='Allergies are required. Enter N/A if the customer has none.';
    else{
        // role='user' keeps staff from editing owner or front desk accounts here.
        $u=$conn->prepare("UPDATE users SET phone_number=?,preferred_technician_id=?,nail_preferences=?,allergy_notes=? WHERE id=? AND role='user'");
        $u->bind_param('sissi',$phone,$tech,$prefs,$allergies,$id);$u->execute();
        audit($conn,'customer_profile_updated','user',$id);
        redirectTo('customers.php?saved=1'.($back!==''?'&'.$back:''));
    }
}
$q=mb_substr(trim((string)($_GET['q']??'')),0,120);
$perPage=8;$page=max(1,(int)($_GET['page']??1));
$where="u.role='user'";$args=[];
if($q!==''){$where.=" AND (LOWER(u.full_name) LIKE ? OR LOWER(u.email) LIKE ? OR u.phone_number LIKE ?)";$like='%'.mb_strtolower($q).'%';$args=[$like,$like,'%'.$q.'%'];}
$total=(int)facultyQuery($conn,"SELECT COUNT(*) n FROM users u WHERE $where",$args)[0]['n'];
$pages=max(1,(int)ceil($total/$perPage));$page=min($page,$pages);
$customers=facultyQuery($conn,"SELECT u.id,u.full_name,u.email,u.phone_number,u.account_status,u.preferred_technician_id,u.nail_preferences,u.allergy_notes,u.created_at,t.full_name technician_name,
    (SELECT COUNT(*) FROM bookings b WHERE b.user_id=u.id AND b.status='Completed') completed_count,
    (SELECT MAX(b.booking_date) FROM bookings b WHERE b.user_id=u.id AND b.status='Completed') last_visit
    FROM users u LEFT JOIN technicians t ON t.id=u.preferred_technician_id WHERE $where ORDER BY u.full_name LIMIT $perPage OFFSET ".(($page-1)*$perPage),$args);
// Recent bookings for the customers on this page, for the pop-up.
$recent=[];
if($customers){$ids=array_map(fn($c)=>(int)$c['id'],$customers);
  foreach(facultyQuery($conn,'SELECT user_id,service_type,booking_date,booking_time,status FROM bookings WHERE user_id IN ('.implode(',',$ids).') ORDER BY booking_date DESC,booking_time DESC') as $b){$k=(int)$b['user_id'];if(count($recent[$k]??[])<5)$recent[$k][]=$b;}}
$techs=$conn->query("SELECT id,full_name FROM technicians WHERE status='active' ORDER BY full_name")->fetch_all(MYSQLI_ASSOC);
$keep=http_build_query(array_filter(['q'=>$q,'page'=>$page>1?$page:null]));
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Customers | Oh My Gracious</title><link rel="stylesheet" href="css/style.css?v=panel1"><link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head><body<?=$error!==''&&!empty($_POST['user_id'])?' data-reopen="customer-'.(int)$_POST['user_id'].'"':''?>>
<?php if(isSuperAdmin())require __DIR__.'/includes/owner-nav.php';else require __DIR__.'/includes/frontdesk-nav.php';?>
<main class="page-wrap">
<div class="page-heading"><div><h1>Customers</h1><p>Select a customer to see their details, allergies and recent visits.</p></div></div>
<?php if(isset($_GET['saved'])):?><div class="alert success" role="status">Customer details saved.</div><?php endif;?>
<?php if($error!==''):?><div class="alert error" role="alert"><?=h($error)?></div><?php endif;?>
<form class="filter-bar" method="get"><input type="search" name="q" aria-label="Search customers" placeholder="Search name, email or phone" value="<?=h($q)?>"><button class="btn secondary small">Search</button><?php if($q!==''):?><a class="btn ghost small" href="customers.php">Clear</a><?php endif;?></form>
<div class="table-card"><table class="stack-on-phone customer-table"><thead><tr><th>Name</th><th>Contact</th><th>Allergies</th><th>Visits</th><th>Last visit</th><th><span class="visually-hidden">Details</span></th></tr></thead><tbody>
<?php if(!$customers):?><tr><td colspan="6" class="empty-cell"><?=$q!==''?'No customers match that search.':'No customer accounts yet.'?></td></tr><?php endif;?>
<?php foreach($customers as $c):$cid=(int)$c['id'];$allergy=trim((string)$c['allergy_notes']);?>
<tr data-open-dialog="customer-<?=$cid?>">
<td data-label="Name"><strong><?=h($c['full_name'])?></strong><?php if($c['account_status']!=='active'):?> <?=statusPill(ucwords(str_replace('_',' ',$c['account_status'])))?><?php endif;?></td>
<td data-label="Contact"><?=h($c['phone_number']?:'—')?><br><span class="muted"><?=h($c['email'])?></span></td>
<td data-label="Allergies"><?php if($allergy===''):?><span class="muted">Not recorded</span><?php elseif(strcasecmp($allergy,'N/A')===0||strcasecmp($allergy,'none')===0):?>None<?php else:?><span class="allergy-flag"><?=h(mb_strimwidth($allergy,0,40,'…'))?></span><?php endif;?></td>
<td data-label="Visits"><?=(int)$c['completed_count']?></td>
<td data-label="Last visit"><?=$c['last_visit']?h(date('M j, Y',strtotime((string)$c['last_visit']))):'—'?></td>
<td class="cell-actions"><button type="button" class="btn secondary tiny" data-open-dialog="customer-<?=$cid?>">Details</button></td>
</tr>
<?php endforeach;?>
</tbody></table></div>
<?php if($pages>1):?><nav class="pager" aria-label="Customer pages"><?php if($page>1):?><a class="btn secondary small" href="?<?=h(http_build_query(array_filter(['q'=>$q,'page'=>$page-1])))?>">Previous</a><?php endif;?><span>Page <?=$page?> of <?=$pages?> <span class="muted">(<?=$total?> customers)</span></span><?php if($page<$pages):?><a class="btn secondary small" href="?<?=h(http_build_query(array_filter(['q'=>$q,'page'=>$page+1])))?>">Next</a><?php endif;?></nav><?php else:?><p class="list-note"><?=$total?> <?=$total===1?'customer':'customers'?></p><?php endif;?>

<?php foreach($customers as $c):$cid=(int)$c['id'];?>
<dialog class="record-dialog" id="customer-<?=$cid?>" aria-labelledby="customer-<?=$cid?>-title">
<div class="record-head"><div><h2 id="customer-<?=$cid?>-title"><?=h($c['full_name'])?></h2><p class="muted"><?=h($c['email'])?><br>Customer since <?=h(date('F Y',strtotime((string)$c['created_at'])))?>. <?=(int)$c['completed_count']?> completed <?=(int)$c['completed_count']===1?'visit':'visits'?>.</p></div><button type="button" class="dialog-close" data-close-dialog aria-label="Close">×</button></div>
<form method="post" class="record-form"><?php if($error!==''&&(int)($_POST['user_id']??0)===$cid):?><p class="alert error" role="alert"><?=h($error)?></p><?php endif;?><?=csrfInput()?><input type="hidden" name="user_id" value="<?=$cid?>"><input type="hidden" name="return" value="<?=h($keep)?>">
<div class="form-grid two">
<div class="field"><label for="phone-<?=$cid?>">Mobile number</label><input id="phone-<?=$cid?>" name="phone_number" inputmode="numeric" maxlength="17" data-ph-mobile required value="<?=h(localPhone($c['phone_number']))?>"></div>
<div class="field"><label for="tech-<?=$cid?>">Preferred technician</label><select id="tech-<?=$cid?>" name="preferred_technician_id"><option value="">No preference</option><?php foreach($techs as $t):?><option value="<?=(int)$t['id']?>" <?=(int)$c['preferred_technician_id']===(int)$t['id']?'selected':''?>><?=h($t['full_name'])?></option><?php endforeach;?></select></div>
<div class="field span-2"><label for="allergy-<?=$cid?>">Allergies or sensitivities</label><textarea id="allergy-<?=$cid?>" name="allergy_notes" rows="2" required placeholder="Enter N/A if none"><?=h($c['allergy_notes'])?></textarea></div>
<div class="field span-2"><label for="prefs-<?=$cid?>">Nail preferences</label><textarea id="prefs-<?=$cid?>" name="nail_preferences" rows="2"><?=h($c['nail_preferences'])?></textarea></div>
</div>
<h3>Recent visits</h3>
<?php if(empty($recent[$cid])):?><p class="muted">No bookings yet.</p><?php else:?><ul class="record-visits"><?php foreach($recent[$cid] as $b):?><li><span><?=h(date('M j, Y',strtotime((string)$b['booking_date'])))?> <span class="muted"><?=h(date('g:i A',strtotime((string)$b['booking_time'])))?></span></span><span><?=h($b['service_type'])?></span><?=statusPill($b['status'])?></li><?php endforeach;?></ul><?php endif;?>
<p><a href="customer-history.php?id=<?=$cid?>">All bookings and receipts</a></p>
<div class="record-actions"><button type="button" class="btn ghost" data-close-dialog>Cancel</button><button class="btn primary">Save changes</button></div>
</form>
</dialog>
<?php endforeach;?>
</main>
<script src="js/record-dialogs.js?v=2" defer></script><script src="js/phone-field.js?v=1" defer></script><script src="js/site-ui.js?v=7" defer></script></body></html>
