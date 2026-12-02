# Staff-verified QR Ph — complete implementation files

Generated source snapshot for review. Use the live source files for future edits. No production migration is executed by this document.

## .github/workflows/php-compatibility.yml

[Open source](../.github/workflows/php-compatibility.yml)

````yaml
name: PHP syntax and PostgreSQL compatibility

on:
  push:
    branches: [master]
  pull_request:
    branches: [master]
  workflow_dispatch:

jobs:
  lint:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - name: Show PHP version
        run: php -v
      - name: Check PHP syntax
        shell: bash
        run: |
          find . -type d -name vendor -prune -o -type f -name '*.php' -print0 | xargs -0 -n1 php -l
      - name: Validate database SQL translation and result behavior
        run: php tests/pg-compatibility.php
      - name: Verify payment, scheduling and faculty rules
        run: |
          php tests/payment-validation.php
          php tests/scheduling-rules.php
          php tests/security-validation.php
          php tests/faculty-rules.php
          php tests/qrph-rules.php
      - name: Verify permanent PayMongo webhook URL
        run: php tests/payment-webhook-url.php
      - uses: actions/setup-node@v4
        with:
          node-version: '22'
      - name: Test QR Ph database invariants in isolated PostgreSQL
        run: |
          npm install --no-save --package-lock=false --ignore-scripts @electric-sql/pglite@0.3.14
          node tests/qrph-db.cjs

````

## Dockerfile

[Open source](../Dockerfile)

````dockerfile

FROM php:8.3-apache

RUN apt-get update && apt-get install -y \
    git \
    unzip \
    libcurl4-openssl-dev \
    libonig-dev \
    libpq-dev libpng-dev libjpeg62-turbo-dev libwebp-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install gd mysqli curl mbstring pdo_pgsql \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

RUN sed -i 's/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY . .

RUN composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction

RUN sed -i 's/Listen 80/Listen 10000/' /etc/apache2/ports.conf \
    && sed -i 's/:80>/:10000>/' /etc/apache2/sites-available/000-default.conf

RUN mkdir -p uploads/designs /tmp/omg-private \
    && chown -R www-data:www-data uploads /tmp/omg-private

EXPOSE 10000

CMD ["/bin/sh", "/var/www/html/deploy/render-entrypoint.sh"]

````

## admin-bookings.php

[Open source](../admin-bookings.php)

````php
<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/db.php';require_once __DIR__.'/backend/csrf.php';require_once __DIR__.'/backend/faculty.php';requireSalonStaff();
require_once __DIR__.'/backend/qrph-helper.php';
$qrCount=qrphTablesReady($conn)?(int)facultyQuery($conn,"SELECT count(*) n FROM payment_claim WHERE status='submitted'")[0]['n']:0;
$scheduleEnabled=facultyReady($conn);$technicians=$scheduleEnabled?facultyQuery($conn,"SELECT id,full_name FROM technicians WHERE status='active' ORDER BY full_name"):[];
$status=trim((string)($_GET['status']??''));$date=trim((string)($_GET['date']??''));$where=[];$params=[];$types='';
$q=mb_substr(trim((string)($_GET['q']??'')),0,120);$sort=($_GET['sort']??'desc')==='asc'?'ASC':'DESC';
if($q!==''){$where[]="(LOWER(b.full_name) LIKE ? OR LOWER(b.service_type) LIKE ? OR LOWER(b.payment_status) LIKE ?)";for($i=0;$i<3;$i++){$params[]='%'.mb_strtolower($q).'%';$types.='s';}}
$allowedStatuses=['Pending','Approved','Checked-in','Completed','Rejected','Cancelled','No-show'];
if($status!==''&&in_array($status,$allowedStatuses,true)){$where[]='b.status=?';$params[]=$status;$types.='s';}
if($date!==''){$where[]='b.booking_date=?';$params[]=$date;$types.='s';}
$sql="SELECT b.*,p.gateway p_gateway,p.method p_method,p.status p_status,p.reference_number,GROUP_CONCAT(CONCAT(bi.service_name,IF(bi.quantity>1,CONCAT(' x',bi.quantity),'')) ORDER BY bi.id SEPARATOR ', ') services FROM bookings b LEFT JOIN payments p ON p.booking_id=b.id LEFT JOIN booking_items bi ON bi.booking_id=b.id".($where?' WHERE '.implode(' AND ',$where):'')." GROUP BY b.id ORDER BY b.booking_date $sort,b.booking_time $sort";
$stmt=$conn->prepare($sql);if($params)$stmt->bind_param($types,...$params);$stmt->execute();$bookings=$stmt->get_result();
function actionForm($id,$action,$label,$class,$confirm=''){return '<form class="inline-form" method="POST" action="backend/update-booking-status.php"'.($confirm?' onsubmit="return confirm(\''.h($confirm).'\')"':'').'>'.csrfInput().'<input type="hidden" name="booking_id" value="'.(int)$id.'"><input type="hidden" name="action" value="'.h($action).'"><button type="submit" class="btn '.h($class).' tiny">'.h($label).'</button></form>';}
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Appointments | Oh My Gracious</title><link rel="stylesheet" href="css/style.css"></head><body>
<?php if(isSuperAdmin()): require __DIR__.'/includes/owner-nav.php'; else: ?><header class="navbar"><div class="logo"><img src="assets/oh-my-gracious-logo.png" class="salon-logo-image" alt="" loading="eager"><span class="salon-brand-title">Oh My Gracious<small>Front Desk</small></span></div><nav><a href="admin-dashboard.php">Dashboard</a><a class="active" href="admin-bookings.php">Appointments</a><a href="availability-management.php">Availability</a><a href="customers.php">Customers</a><a href="staff-security.php">Security</a><a href="logout.php" class="logout-btn">Logout</a></nav></header><?php endif; ?>
<main class="page-wrap"><?php if(qrphEnabled($conn)):?><a class="btn secondary" href="qrph-review.php">QR Ph payment to check <span class="status neutral"><?=$qrCount?></span></a><?php endif;?><div class="page-heading"><div><p class="eyebrow">APPOINTMENT OPERATIONS</p><h1>Manage Appointments</h1><p>Front desk handles booking approval, rescheduling, check-in, completion, no-shows, cancellations, and in-salon payment records.</p></div></div>
<?php if(!empty($_GET['error'])):?><div class="alert error"><?=h((string)$_GET['error'])?></div><?php endif;?><?php if(isset($_GET['updated'])):?><div class="alert success">Appointment updated.</div><?php endif;?>
<form class="filter-bar" method="GET"><input type="search" name="q" value="<?=h($q)?>" placeholder="Search customer, service or payment"><select name="sort"><option value="desc" <?=$sort==='DESC'?'selected':''?>>Newest appointment first</option><option value="asc" <?=$sort==='ASC'?'selected':''?>>Earliest appointment first</option></select><select name="status"><option value="">All statuses</option><?php foreach($allowedStatuses as $s):?><option <?=$status===$s?'selected':''?>><?=h($s)?></option><?php endforeach;?></select><input type="date" name="date" value="<?=h($date)?>"><button class="btn secondary small">Filter</button><a class="btn ghost small" href="admin-bookings.php">Clear</a></form>
<div class="table-card"><div class="table-scroll"><table><thead><tr><th>Customer</th><th>Services</th><th>Schedule</th><th>Total</th><th>Payment</th><th>Status</th><th>Actions</th></tr></thead><tbody>
<?php if(!$bookings->num_rows):?><tr><td colspan="7" class="empty-cell">No matching appointments.</td></tr><?php endif;?>
<?php while($b=$bookings->fetch_assoc()):$pstatus=$b['p_status']?:$b['payment_status'];$pmethod=$b['p_method']?:$b['payment_method'];$hasStarted=strtotime($b['booking_date'].' '.$b['booking_time'])<=time();$canStaffCancel=!$hasStarted&&$b['p_gateway']==='manual'&&$pstatus==='To Pay';?><tr>
<td><strong><?=h($b['full_name'])?></strong><br><small><?=h($b['phone_number']?:$b['email'])?></small><br><span class="muted"><?=h(ucwords(str_replace('_',' ',$b['booking_source']??'customer')))?></span></td>
<td><?=h($b['services']?:$b['service_type'])?><?php if((int)$b['total_duration_minutes']>0):?><br><small>Est. ~<?= (int)$b['total_duration_minutes']?> min</small><?php endif;?></td>
<td><?=h(date('M j, Y',strtotime($b['booking_date'])))?><br><small><?=h(date('g:i A',strtotime($b['booking_time'])))?></small></td>
<td><?= !empty($b['amount_is_estimate'])?'From ':''?>₱<?=number_format((float)$b['amount'],2)?></td>
<td><strong><?=h($pmethod)?></strong><br><span class="status neutral"><?=h($pstatus)?></span></td>
<td><span class="status neutral"><?=h($b['status'])?></span></td>
<td><div class="action-stack">
<?php if(!$hasStarted&&in_array($b['status'],['Pending','Approved'],true)):?><a class="btn ghost tiny" href="admin-reschedule.php?id=<?= (int)$b['id']?>">Reschedule</a><?php endif;?>
<?php if($scheduleEnabled&&in_array($b['status'],['Pending','Approved','Checked-in'],true)):?><button type="button" class="btn secondary tiny" data-approve-booking="<?=(int)$b['id']?>" data-tech="<?=assignedTechnician($conn,(int)$b['id'])?>" data-action="assign">Review & Assign</button><?php endif;?><?php if($b['status']==='Pending'):?><?php if(technicianSchedulingEnabled($conn)):?><button type="button" class="btn primary tiny" data-approve-booking="<?=(int)$b['id']?>" data-tech="<?=assignedTechnician($conn,(int)$b['id'])?>">Review & Approve</button><?php else:?><?=actionForm($b['id'],'approve','Approve','approve')?><?php endif;?><?php if($canStaffCancel):?><?=actionForm($b['id'],'reject','Reject','danger','Reject this booking?')?><?php endif;?>
<?php elseif($b['status']==='Approved'):?><?=actionForm($b['id'],'check_in','Check In','primary')?><?php if($hasStarted):?><?=actionForm($b['id'],'no_show','No-show','danger','Mark this customer as a no-show?')?><?php endif;?><?php if($canStaffCancel):?><?=actionForm($b['id'],'cancel','Cancel','danger','Cancel this appointment?')?><?php endif;?>
<?php elseif($b['status']==='Checked-in'):?><?=actionForm($b['id'],'complete','Complete','primary')?><?php endif;?>
<?php if($b['p_gateway']==='manual'&&$pstatus!=='Paid'&&in_array($b['status'],['Approved','Checked-in','Completed'],true)):?><?=actionForm($b['id'],'mark_paid','Mark Paid','approve','Confirm payment was received at the salon?')?><?php endif;?>
<?php $terms=bookingTerms($conn,(int)$b['id']);if($pstatus==='Paid'&&$terms&&(int)$terms['deposit_centavos']<(int)$terms['total_centavos']&&(int)$terms['balance_paid_cents']===0):?><form method="post" action="backend/record-balance.php" onsubmit="return confirm('Confirm the remaining cash balance was received at the salon?')"><?=csrfInput()?><input type="hidden" name="booking_id" value="<?=(int)$b['id']?>"><button class="btn secondary tiny">Record balance ₱<?=number_format(((int)$terms['total_centavos']-(int)$terms['deposit_centavos'])/100,2)?></button></form><?php endif;?><?php if($pstatus==='Paid'):?><a class="btn ghost tiny" href="receipt.php?id=<?= (int)$b['id']?>">Receipt</a><?php endif;?>
</div></td></tr><?php endwhile;?></tbody></table></div></div></main><?php if($scheduleEnabled):?><dialog id="approveBooking"><h2>Review technician assignment</h2><p id="approvalSummary"></p><form method="post" action="backend/update-booking-status.php"><?=csrfInput()?><input type="hidden" name="action" value="approve"><input type="hidden" name="booking_id"><label>Technician<select name="technician_id" required><option value="">Choose technician</option><?php foreach($technicians as $t):?><option value="<?=(int)$t['id']?>"><?=h($t['full_name'])?></option><?php endforeach;?></select></label><p>Availability is checked again when you approve. A conflicting assignment will be rejected.</p><button type="button" class="btn secondary" onclick="this.closest('dialog').close()">Back</button><button class="btn primary">Confirm assignment / approval</button></form></dialog><script>document.querySelectorAll('[data-approve-booking]').forEach(button=>button.addEventListener('click',()=>{const d=document.getElementById('approveBooking');d.querySelector('[name=action]').value=button.dataset.action||'approve';d.querySelector('[name=booking_id]').value=button.dataset.approveBooking;d.querySelector('[name=technician_id]').value=button.dataset.tech;document.getElementById('approvalSummary').textContent='Booking #'+button.dataset.approveBooking;d.showModal();}));</script><?php endif;?><script src="js/site-ui.js?v=2" defer></script></body></html>

````

## backend/cancel-booking.php

[Open source](../backend/cancel-booking.php)

````php
<?php
declare(strict_types=1);
require_once __DIR__.'/authorization.php';
require_once __DIR__.'/csrf.php';
require_once __DIR__.'/booking-helper.php';
require_once __DIR__.'/notification-helper.php';
requireCustomer();
require_once __DIR__.'/qrph-helper.php'; verifyCsrf();
$id=(int)($_POST['booking_id']??0);$userId=(int)$_SESSION['user_id'];
try {
    if ($id<=0) throw new RuntimeException('Invalid booking.');
    $conn->begin_transaction();
    $stmt=$conn->prepare('SELECT id,status,booking_date,booking_time,payment_status FROM bookings WHERE id=? AND user_id=? FOR UPDATE');
    $stmt->bind_param('ii',$id,$userId);$stmt->execute();$booking=$stmt->get_result()->fetch_assoc();
    if (!$booking) throw new RuntimeException('Booking not found.');
    if(qrphOpenClaim($conn,$id))throw new RuntimeException('A QR payment report is awaiting verification. Contact staff.');
    if (!customerCanCancel($conn,$booking)) throw new RuntimeException('Cancellation is closed: this appointment may already be ongoing, is too close to its start, has been checked in, or has a verified payment. Contact the salon for exceptions.');
    // Never allow cancellation while an online checkout session could still be paid.
    $p=$conn->prepare('SELECT status,gateway FROM payments WHERE booking_id=? FOR UPDATE');
    $p->bind_param('i',$id);$p->execute();$payment=$p->get_result()->fetch_assoc();
    if (!$payment || !in_array($payment['status'],['To Pay'],true) || $payment['gateway']!=='manual') {
        throw new RuntimeException('Online payment was initiated. Contact the salon to review cancellation and payment status.');
    }
    $update=$conn->prepare("UPDATE bookings SET status='Cancelled',payment_status='Cancelled' WHERE id=? AND status IN ('Pending','Approved')");
    $update->bind_param('i',$id);$update->execute();
    if ($update->affected_rows!==1) throw new RuntimeException('Cancellation is no longer possible.');
    releaseBookingCapacity($conn,$id);
    $p=$conn->prepare("UPDATE payments SET status='Cancelled' WHERE booking_id=? AND status='To Pay'");$p->bind_param('i',$id);$p->execute();
    audit($conn,'booking_cancelled','booking',$id,['source'=>'customer']);
    createNotification($conn, $userId, 'Booking cancelled', 'You cancelled booking #' . $id . '.', 'booking-history.php');
notifyActiveStaff($conn, 'Customer cancellation', 'Booking #' . $id . ' was cancelled by the customer.', 'admin-bookings.php');
$conn->commit();redirectTo('booking-history.php?cancelled=1');
} catch(Throwable $e) {
    try{$conn->rollback();}catch(Throwable $ignored){}
    redirectTo('booking-history.php?error='.urlencode($e->getMessage()));
}

````

## backend/faculty.php

[Open source](../backend/faculty.php)

````php
<?php
declare(strict_types=1);
/** Optional additions: the original application continues before migration. */
function facultyReady($conn): bool {
    static $ready;
    if ($ready !== null) return $ready;
    if (!($conn instanceof PgMysqliConnection)) return $ready=false;
    $r=$conn->query("SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema=current_schema() AND table_name='faculty_booking_terms'")->fetch_assoc();
    return $ready=(int)$r['n']===1;
}
function facultyQuery($conn,string $sql,array $args=[]): array {
    $s=$conn->prepare($sql);
    if($args){$types='';foreach($args as $v)$types.=is_int($v)?'i':'s';$s->bind_param($types,...$args);}
    $s->execute();return $s->get_result()->fetch_all(MYSQLI_ASSOC);
}
function requireSalonStaff(): void {
    requireLogin();
    if(!isRegularAdmin()&&!isSuperAdmin()){http_response_code(403);exit('Access denied.');}
}
function depositCents(int $total,int $configured): int { return max(0,min($total,$configured)); }
function bookingTerms($conn,int $id): ?array {
    if(!facultyReady($conn))return null;
    return facultyQuery($conn,'SELECT * FROM faculty_booking_terms WHERE booking_id=?',[$id])[0]??null;
}
function paymentMode($conn,int $id,string $gateway): string {
    $t=bookingTerms($conn,$id);
    return $t['payment_mode']??($gateway==='manual'?'live':'unknown');
}
function technicianSchedulingEnabled($conn): bool {
    return facultyReady($conn)&&getSetting($conn,'technician_scheduling_enabled','0')==='1';
}
/** Half-open intervals allow adjacent appointments but never overlaps. */
function intervalsOverlap(int $start,int $end,int $otherStart,int $otherEnd): bool {
    return $start<$otherEnd && $end>$otherStart;
}
function technicianAvailable($conn,int $tech,string $date,string $time,int $duration,int $exclude=0): bool {
    $person=facultyQuery($conn,"SELECT id FROM technicians WHERE id=? AND status='active'",[$tech]);
    if(!$person)return false;
    $start=strtotime($date.' '.$time);$end=$start+max(60,$duration)*60;
    $windows=facultyQuery($conn,'SELECT start_time,end_time FROM technician_work_windows WHERE technician_id=? AND work_date=?',[$tech,$date]);
    $covered=false;
    foreach($windows as $w){if($start>=strtotime($date.' '.$w['start_time'])&&$end<=strtotime($date.' '.$w['end_time']))$covered=true;}
    if(!$covered)return false;
    $bookings=facultyQuery($conn,"SELECT b.id,b.booking_time,b.total_duration_minutes FROM technician_assignments a JOIN bookings b ON b.id=a.booking_id WHERE a.technician_id=? AND b.booking_date=? AND b.status IN ('Pending','Approved','Checked-in') AND b.id<>?",[$tech,$date,$exclude]);
    foreach($bookings as $b){$other=strtotime($date.' '.$b['booking_time']);if(intervalsOverlap($start,$end,$other,$other+max(60,(int)$b['total_duration_minutes'])*60))return false;}
    return true;
}
/** Call within the booking transaction. All schedule writes take the same technician lock. */
function assignTechnician($conn,int $bookingId,int $tech,string $date,string $time,int $duration): void {
    facultyQuery($conn,'SELECT id FROM technicians WHERE id=? FOR UPDATE',[$tech]);
    if(!technicianAvailable($conn,$tech,$date,$time,$duration,$bookingId))throw new RuntimeException('The technician is unavailable during this appointment. Choose another time or technician.');
    $s=$conn->prepare('INSERT INTO technician_assignments(booking_id,technician_id) VALUES (?,?) ON CONFLICT (booking_id) DO UPDATE SET technician_id=EXCLUDED.technician_id');
    $s->bind_param('ii',$bookingId,$tech);$s->execute();
}
function assignedTechnician($conn,int $id): int {
    if(!facultyReady($conn))return 0;
    return (int)(facultyQuery($conn,'SELECT technician_id FROM technician_assignments WHERE booking_id=?',[$id])[0]['technician_id']??0);
}
/** Unknown historical online modes are deliberately excluded from live totals. */
function reportPaymentRows($conn,string $from,string $to,string $mode='live'): array {
    require_once __DIR__.'/payment-integrity.php';
    $join=facultyReady($conn)?' LEFT JOIN faculty_booking_terms f ON f.booking_id=b.id ':'';
    $extra=facultyReady($conn)?",f.payment_mode,f.balance_paid_cents,f.balance_paid_at":",NULL AS payment_mode,0 AS balance_paid_cents,NULL AS balance_paid_at";
    $rows=facultyQuery($conn,"SELECT p.booking_id,p.amount,p.paid_at,p.status,p.gateway,p.method,p.reference_number,p.verified_by,b.amount service_total,b.status booking_status,b.full_name".$extra." FROM payments p JOIN bookings b ON b.id=p.booking_id".$join." WHERE p.status='Paid' AND ((p.paid_at>=? AND p.paid_at<?)".(facultyReady($conn)?' OR (f.balance_paid_at>=? AND f.balance_paid_at<?))':')'),facultyReady($conn)?[$from,$to,$from,$to]:[$from,$to]);
    return array_values(array_filter($rows,fn($r)=>($r['payment_mode']??($r['gateway']==='manual'?'live':'unknown'))===$mode&&($mode==='unknown'||paymentIsVerified($conn,$r,$mode==='test'))));
}
function collectedInRange(array $r,string $from,string $to): float {
    $total=($r['paid_at']>=$from&&$r['paid_at']<$to)?(float)$r['amount']:0;
    if($r['balance_paid_at']!==null&&$r['balance_paid_at']>=$from&&$r['balance_paid_at']<$to)$total+=(int)$r['balance_paid_cents']/100;
    return $total;
}

````

## backend/notification-helper.php

[Open source](../backend/notification-helper.php)

````php
<?php
declare(strict_types=1);

function createNotification(
    mysqli|PgMysqliConnection $conn,
    int $userId,
    string $title,
    string $message,
    string $link = ''
): void {
    if ($userId <= 0) return;

    $stmt = $conn->prepare(
        'INSERT INTO notifications
         (user_id, title, message, link)
         VALUES (?, ?, ?, ?)'
    );

    $stmt->bind_param(
        'isss',
        $userId,
        $title,
        $message,
        $link
    );

    $stmt->execute();
}

function notifyActiveStaff(
    mysqli|PgMysqliConnection $conn,
    string $title,
    string $message,
    string $link = ''
): void {
    $users = $conn->query(
        "SELECT id FROM users
         WHERE role IN ('admin', 'super_admin')
         AND account_status = 'active'"
    );

    while ($user = $users->fetch_assoc()) {
        createNotification(
            $conn,
            (int)$user['id'],
            $title,
            $message,
            $link
        );
    }
}

````

## backend/payment-integrity.php

[Open source](../backend/payment-integrity.php)

````php
<?php
declare(strict_types=1);
require_once __DIR__.'/qrph-helper.php';
/** Financial/release decisions never rely on a customer's report or status alone. */
function paymentIsVerified($conn,array $p,bool $allowSandbox=false): bool {
 if(($p['status']??'')!=='Paid')return false;
 $id=(int)$p['booking_id'];$gateway=(string)($p['gateway']??'');
 if($gateway==='manual')return in_array($p['method']??'',['Cash','Pay at Salon'],true)&&(int)($p['verified_by']??0)>0;
 if($gateway==='qrph_staff')return ($p['method']??'')==='QRPH_VERIFIED'&&qrphTablesReady($conn)&&(bool)facultyQuery($conn,"SELECT id FROM payment_claim WHERE order_id=? AND status='confirmed' AND provider_reference=? AND amount_cents=?",[$id,(string)($p['reference_number']??''),(int)round((float)$p['amount']*100)]);
 if($gateway==='paymongo'){
  $mode=paymentMode($conn,$id,$gateway);
  if($mode!=='live'&&!($allowSandbox&&$mode==='test'))return false;
  return (bool)facultyQuery($conn,'SELECT event_key FROM payment_webhook_events WHERE booking_id=? AND payment_id=? AND amount_centavos=?',[$id,(string)($p['reference_number']??''),(int)round((float)$p['amount']*100)]);
 }
 return false;
}

````

## backend/paymongo-helper.php

[Open source](../backend/paymongo-helper.php)

````php
<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/payment-validation.php';
require_once __DIR__.'/faculty.php';
require_once __DIR__.'/qrph-helper.php';

function paymongoMethodTypes(): array
{
    $allowed = ['card', 'gcash', 'paymaya', 'qrph', 'grab_pay', 'shopee_pay'];
    $configured = array_map('trim', explode(',', PAYMONGO_PAYMENT_METHODS));
    $methods = array_values(array_intersect($configured, $allowed));
    if (!$methods) throw new RuntimeException('No supported payment methods configured.');
    return $methods;
}

function createPaymongoCheckoutForBooking(mysqli|PgMysqliConnection $conn, int $bookingId, int $userId): string
{
    $l=$conn->query("SELECT GET_LOCK('omg_payment_config',10) ok")->fetch_assoc();
    if((int)$l['ok']!==1)throw new RuntimeException('Payment settings are busy. Try again shortly.');
    try {
        $current=savedPaymentConfig();
        if($current && ($current['key']!==PAYMONGO_SECRET_KEY || $current['webhook']!==PAYMONGO_WEBHOOK_SECRET || !$current['enabled']))throw new RuntimeException('Payment settings changed. Reload the page.');
        return createPaymongoCheckoutLocked($conn,$bookingId,$userId);
    } finally {$conn->query("SELECT RELEASE_LOCK('omg_payment_config')");}
}
function createPaymongoCheckoutLocked(mysqli|PgMysqliConnection $conn, int $bookingId, int $userId): string
{
    if (!paymongoEnabled()) throw new RuntimeException('Online payment is not configured.');
    // Serialize checkout calls across tabs and PHP workers, including the API request.
    $lockName = 'omg-checkout-' . $bookingId;
    $lock = $conn->prepare('SELECT GET_LOCK(?, 5) acquired');
    $lock->bind_param('s', $lockName); $lock->execute();
    if ((int)$lock->get_result()->fetch_assoc()['acquired'] !== 1) {
        throw new RuntimeException('Checkout is already being prepared.');
    }
    try {
        $conn->begin_transaction();
        $s = $conn->prepare('SELECT * FROM bookings WHERE id=? AND user_id=? FOR UPDATE');
        $s->bind_param('ii', $bookingId, $userId); $s->execute();
        $b = $s->get_result()->fetch_assoc();
        if(qrphOpenClaim($conn,$bookingId))throw new RuntimeException('A QR payment report is awaiting staff verification.');
        if (!$b || !in_array($b['status'], ['Pending','Approved'], true)
            || strtotime($b['booking_date'].' '.$b['booking_time'])<=time() || !empty($b['amount_is_estimate'])) {
            throw new RuntimeException('This appointment is not eligible for online payment.');
        }
        $s = $conn->prepare('SELECT * FROM payments WHERE booking_id=? FOR UPDATE');
        $s->bind_param('i', $bookingId); $s->execute(); $p = $s->get_result()->fetch_assoc();
        if (!$p || !in_array($p['status'], ['To Pay','Pending Online Payment'], true)) {
            throw new RuntimeException('This payment cannot be collected.');
        }
        $s = $conn->prepare('SELECT *, TIMESTAMPDIFF(SECOND,created_at,NOW()) age_seconds FROM payment_checkout_requests WHERE booking_id=?');
        $s->bind_param('i', $bookingId); $s->execute(); $request = $s->get_result()->fetch_assoc();
        if ($request && $request['checkout_url']) {
            $conn->commit();
            // Never replace a payable session just because time has passed.
            return (string)$request['checkout_url'];
        }
        if ($request && (int)$request['age_seconds'] >= 23 * 3600) {
            // Provider idempotency retention is 24h. An ambiguous old request needs
            // reconciliation in the provider dashboard, not another possible charge.
            throw new RuntimeException('Checkout needs owner reconciliation before retrying.');
        }
        if (!$request) {
            $s = $conn->prepare('SELECT service_name,unit_price,quantity,line_total FROM booking_items WHERE booking_id=? ORDER BY id');
            $s->bind_param('i', $bookingId); $s->execute(); $rows = $s->get_result();
            $terms=bookingTerms($conn,$bookingId);
            $items = paymongoLineItems($rows->fetch_all(MYSQLI_ASSOC),
                (int)round((float)$b['amount']*100), (int)round((float)$b['amount']*100));
            if($terms && (int)$terms['deposit_centavos']<(int)$terms['total_centavos']){
                if((int)round((float)$p['amount']*100)!==(int)$terms['deposit_centavos'])throw new RuntimeException('Deposit amount mismatch.');
                $items=[['name'=>'Booking #'.$bookingId.' deposit (deducted from total)','quantity'=>1,'amount'=>(int)$terms['deposit_centavos'],'currency'=>'PHP']];
            }elseif((int)round((float)$p['amount']*100)!==(int)round((float)$b['amount']*100)){throw new RuntimeException('Payment amount mismatch.');}
            if(facultyReady($conn)){
                $mode=str_starts_with(PAYMONGO_SECRET_KEY,'sk_live_')?'live':'test';
                if(!$terms){$total=(int)round((float)$b['amount']*100);$st=$conn->prepare('INSERT INTO faculty_booking_terms(booking_id,total_centavos,deposit_centavos,payment_mode) VALUES (?,?,?,?)');$st->bind_param('iiis',$bookingId,$total,$total,$mode);$st->execute();}
                else{$st=$conn->prepare('UPDATE faculty_booking_terms SET payment_mode=? WHERE booking_id=?');$st->bind_param('si',$mode,$bookingId);$st->execute();}
            }
            $reference = 'OMG-BOOKING-' . $bookingId;
            $payload = ['data'=>['attributes'=>[
                'line_items'=>$items, 'payment_method_types'=>paymongoMethodTypes(),
                'success_url'=>appUrl('payment-return.php?booking_id='.$bookingId.'&result=success'),
                'cancel_url'=>appUrl('payment-return.php?booking_id='.$bookingId.'&result=cancelled'),
                'reference_number'=>$reference, 'send_email_receipt'=>true, 'pass_on_fees'=>false,
                'metadata'=>['booking_id'=>(string)$bookingId,'user_id'=>(string)$userId],
                'billing'=>['name'=>$b['full_name'],'email'=>$b['email']],
            ]]];
            $key = bin2hex(random_bytes(24));
            $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $s = $conn->prepare('INSERT INTO payment_checkout_requests(booking_id,request_key,request_json) VALUES (?,?,?)');
            $s->bind_param('iss', $bookingId, $key, $json); $s->execute();
            $request = ['request_key'=>$key,'request_json'=>$json];
            $s = $conn->prepare("UPDATE payments SET gateway='paymongo',method='PayMongo',status='Pending Online Payment',reference_number=? WHERE booking_id=?");
            $s->bind_param('si', $reference, $bookingId); $s->execute();
            $s = $conn->prepare("UPDATE bookings SET payment_method='PayMongo',payment_status='Pending Online Payment',payment_reference=? WHERE id=?");
            $s->bind_param('si', $reference, $bookingId); $s->execute();
        }
        // Persist request and key before any network call. Retry uses identical body/key.
        $conn->commit();
        $response = httpPostJson('https://api.paymongo.com/v2/checkout_sessions',
            json_decode($request['request_json'], true, 512, JSON_THROW_ON_ERROR), [],
            [PAYMONGO_SECRET_KEY, ''], $request['request_key']);
        $data = $response['data'] ?? [];
        $session = (string)($data['id'] ?? '');
        $url = (string)($data['attributes']['checkout_url'] ?? '');
        $host = parse_url($url, PHP_URL_HOST);
        if ($session === '' || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || !is_string($host) || !($host === 'paymongo.com' || str_ends_with($host, '.paymongo.com'))) {
            throw new RuntimeException('Invalid checkout response.');
        }
        $s = $conn->prepare('UPDATE payment_checkout_requests SET session_id=?,checkout_url=? WHERE booking_id=?');
        $s->bind_param('ssi', $session, $url, $bookingId); $s->execute();
        audit($conn, 'paymongo_checkout_created', 'booking', $bookingId, ['session_id'=>$session]);
        return $url;
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        throw $e;
    } finally {
        $s = $conn->prepare('SELECT RELEASE_LOCK(?)'); $s->bind_param('s', $lockName); $s->execute();
    }
}

function friendlyPaymongoMethod(string $sourceType): string
{
    return match ($sourceType) {
        'gcash'=>'GCash', 'paymaya'=>'Maya', 'card'=>'Card', 'qrph'=>'QRPh',
        'grab_pay'=>'GrabPay', 'shopee_pay','shopeepay'=>'ShopeePay', default=>'PayMongo',
    };
}

````

## backend/qrph-claim.php

[Open source](../backend/qrph-claim.php)

````php
<?php
declare(strict_types=1);
require_once __DIR__.'/authorization.php';require_once __DIR__.'/csrf.php';require_once __DIR__.'/qrph-helper.php';require_once __DIR__.'/notification-helper.php';
requireCustomer();qrphRequirePost();
try{
 if(!qrphEnabled($conn))throw new DomainException('QR payment is not available.');
 $id=(int)($_POST['booking_id']??0);$ref=qrphReference((string)($_POST['reference_number']??''));$uid=(int)$_SESSION['user_id'];
 $raw=(string)($_POST['reported_paid_at']??'');$time=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$raw,new DateTimeZone('Asia/Manila'));
 if(!$time||$time->format('Y-m-d\TH:i')!==$raw||$time->getTimestamp()>time()+300)throw new DomainException('Enter the payment time shown in your app (Philippine time).');
 $conn->begin_transaction();
 $b=facultyQuery($conn,'SELECT * FROM bookings WHERE id=? AND user_id=? FOR UPDATE',[$id,$uid])[0]??null;
 $p=facultyQuery($conn,'SELECT * FROM payments WHERE booking_id=? FOR UPDATE',[$id])[0]??null;
 if(!$b||!$p||!qrphEligible($b,$p))throw new DomainException('Only your approved, unpaid fixed-price booking can use QR payment.');
 $due=qrphDue($conn,$b,$p);
 $qr=facultyQuery($conn,'SELECT sha256 FROM payment_qr_code WHERE id=1')[0];
 if(!hash_equals($qr['sha256'],(string)($_POST['qr_sha256']??'')))throw new DomainException('The salon QR changed. Contact staff if you already paid the previous QR; do not pay again.');
 $existing=qrphLatestClaim($conn,$id);
 if($existing&&$existing['status']==='submitted'){$conn->commit();redirectTo('qrph-payment.php?id='.$id);}
 $recent=facultyQuery($conn,"SELECT count(*) n FROM payment_claim WHERE order_id=? AND submitted_at>=now()-interval '24 hours'",[$id]);
 if((int)$recent[0]['n']>=5)throw new DomainException('Maximum five reports per booking in 24 hours. Contact the salon.');
 $row=facultyQuery($conn,"INSERT INTO payment_claim(order_id,reference_number,amount_cents,submitted_by,reported_paid_at,qr_sha256) VALUES(?,?,?,?,?,?) RETURNING id",[$id,$ref,$due,$uid,$time->format(DATE_ATOM),$qr['sha256']]);
 audit($conn,'qrph_claim_submitted','payment_claim',(int)$row[0]['id'],['booking_id'=>$id,'amount_cents'=>$due]);
 notifyActiveStaff($conn,'QR Ph payment to check','Booking #'.$id.' has a payment report awaiting verification.','qrph-review.php');
 $conn->commit();redirectTo('qrph-payment.php?id='.$id);
}catch(Throwable $e){$conn->rollback();qrphFailure($e,'booking-history.php');}

````

## backend/qrph-helper.php

[Open source](../backend/qrph-helper.php)

````php
<?php
declare(strict_types=1);
require_once __DIR__.'/faculty.php';
require_once __DIR__.'/qrph-rules.php';
function qrphTablesReady($conn): bool {
    static $ready;
    if($ready!==null)return $ready;
    if(!($conn instanceof PgMysqliConnection)||!facultyReady($conn))return $ready=false;
    $r=facultyQuery($conn,"SELECT count(*) n FROM information_schema.tables WHERE table_schema=current_schema() AND table_name IN ('payment_claim','payment_qr_code')");
    return $ready=(int)$r[0]['n']===2;
}
function qrphEnabled($conn): bool {return qrphTablesReady($conn)&&(bool)facultyQuery($conn,'SELECT id FROM payment_qr_code WHERE id=1');}
function qrphOpenClaim($conn,int $id): bool {return qrphTablesReady($conn)&&(bool)facultyQuery($conn,"SELECT id FROM payment_claim WHERE order_id=? AND status='submitted'",[$id]);}
function qrphLatestClaim($conn,int $id): ?array {return qrphTablesReady($conn)?(facultyQuery($conn,'SELECT * FROM payment_claim WHERE order_id=? ORDER BY id DESC LIMIT 1',[$id])[0]??null):null;}
function qrphDue($conn,array $b,array $p): int {
    $total=(int)round((float)$b['amount']*100);$terms=bookingTerms($conn,(int)$b['id']);
    $due=$terms?(int)$terms['deposit_centavos']:$total;
    if($due<=0||($terms&&(int)$terms['total_centavos']!==$total)||(int)round((float)$p['amount']*100)!==$due)throw new DomainException('The fee changed. Ask the salon to reconcile it before paying.');
    return $due;
}
function qrphEligible(array $b,array $p): bool {return $b['status']==='Approved'&&empty($b['amount_is_estimate'])&&$p['status']==='To Pay'&&in_array($p['gateway'],['manual','qrph_staff'],true);}
// Single salon: active receptionist and owner accounts have salon-wide review scope.
// requireLogin rechecks current role, active state, session and staff MFA on each request.
function qrphRequireStaff(): void {requireLogin();if(!in_array($_SESSION['role']??'',['admin','super_admin'],true)){http_response_code(403);exit('Access denied.');}}
function qrphRequirePost(): void {if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){header('Allow: POST');http_response_code(405);exit;}verifyCsrf();}
function qrphFailure(Throwable $e,string $page): never {
    error_log('QR Ph action failed ('.get_class($e).').');
    $msg=$e instanceof DomainException?$e->getMessage():'The action was not saved. The claim may already be reviewed, the reference reused, or the booking changed. Refresh and check.';
    redirectTo($page.'?error='.urlencode($msg));
}

````

## backend/qrph-image.php

[Open source](../backend/qrph-image.php)

````php
<?php
declare(strict_types=1);
require_once __DIR__.'/authorization.php';require_once __DIR__.'/csrf.php';require_once __DIR__.'/qrph-helper.php';
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');requireLogin();
if(!qrphTablesReady($conn)){http_response_code(404);exit;}
if($_SERVER['REQUEST_METHOD']==='GET'){
 $row=facultyQuery($conn,"SELECT mime,encode(image_bytes,'hex') image_hex FROM payment_qr_code WHERE id=1")[0]??null;
 if(!$row){http_response_code(404);exit;}
 $bytes=hex2bin($row['image_hex']);header('Content-Type: '.$row['mime']);header('Content-Length: '.strlen($bytes));
 if(isset($_GET['download'])){ $ext=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp'][$row['mime']];header('Content-Disposition: attachment; filename="salon-qr.'.$ext.'"');}
 echo $bytes;exit;
}
requireSuperAdmin();qrphRequirePost();
try{
 $file=$_FILES['qr_image']??null;
 if(!$file||$file['error']!==UPLOAD_ERR_OK||!is_uploaded_file($file['tmp_name']))throw new DomainException('Choose a PNG, JPEG or WebP image up to 2 MB.');
 $bytes=file_get_contents($file['tmp_name'],false,null,0,2097153);$mime=qrphImageMime($bytes);
 $info=getimagesizefromstring($bytes);
 if(!$info||$info['mime']!==$mime||$info[0]>4096||$info[1]>4096||$info[0]*$info[1]>12000000)throw new DomainException('Use a valid QR image up to 4096 pixels per side.');
 if(!function_exists('imagecreatefromstring'))throw new DomainException('Image processing is unavailable. Contact the owner.');
 $im=@imagecreatefromstring($bytes);if(!$im)throw new DomainException('The image could not be decoded.');
 imagealphablending($im,false);imagesavealpha($im,true);ob_start();imagepng($im);$clean=ob_get_clean();imagedestroy($im);
 if(strlen($clean)>2097152)throw new DomainException('The processed QR is larger than 2 MB. Use a smaller image.');
 $hash=hash('sha256',$clean);$conn->begin_transaction();
 facultyQuery($conn,"INSERT INTO payment_qr_code(id,mime,image_bytes,sha256,updated_by) VALUES(1,'image/png',decode(?,'hex'),?,?) ON CONFLICT(id) DO UPDATE SET mime=EXCLUDED.mime,image_bytes=EXCLUDED.image_bytes,sha256=EXCLUDED.sha256,updated_by=EXCLUDED.updated_by,updated_at=now()",[bin2hex($clean),$hash,(int)$_SESSION['user_id']]);
 audit($conn,'qrph_image_uploaded','payment_qr_code',1,['sha256'=>$hash]);$conn->commit();redirectTo('qrph-settings.php?saved=1');
}catch(Throwable $e){$conn->rollback();qrphFailure($e,'qrph-settings.php');}

````

## backend/qrph-review.php

[Open source](../backend/qrph-review.php)

````php
<?php
declare(strict_types=1);
require_once __DIR__.'/authorization.php';require_once __DIR__.'/csrf.php';require_once __DIR__.'/qrph-helper.php';require_once __DIR__.'/notification-helper.php';
qrphRequireStaff();qrphRequirePost();
try{
 if(!qrphTablesReady($conn))throw new DomainException('QR verification is unavailable.');
 $id=(int)($_POST['claim_id']??0);$action=(string)($_POST['action']??'');$note=qrphNote((string)($_POST['note']??''));$uid=(int)$_SESSION['user_id'];$role=(string)$_SESSION['role'];
 $conn->begin_transaction();
 $link=facultyQuery($conn,'SELECT order_id FROM payment_claim WHERE id=?',[$id])[0]??null;
 if(!$link)throw new DomainException('Claim not found.');$bid=(int)$link['order_id'];
 $b=facultyQuery($conn,'SELECT * FROM bookings WHERE id=? FOR UPDATE',[$bid])[0];
 $p=facultyQuery($conn,'SELECT * FROM payments WHERE booking_id=? FOR UPDATE',[$bid])[0];
 $c=facultyQuery($conn,'SELECT * FROM payment_claim WHERE id=? FOR UPDATE',[$id])[0];
 if(!qrphMayReview($role,$c['status'],$action))throw new DomainException('This claim has already been reviewed or this action is not allowed.');
 if((int)$b['user_id']!==(int)$c['submitted_by'])throw new DomainException('Booking ownership changed; escalate to the owner.');
 $due=qrphDue($conn,$b,$p);
 if((int)$c['amount_cents']!==$due)throw new DomainException('The amount changed. Reconcile the booking before reviewing this claim.');
 if($action==='confirm'){
  if(!qrphEligible($b,$p))throw new DomainException('The booking is no longer approved and unpaid.');
  $provider=qrphProviderReference((string)($_POST['provider_reference']??''));
  if(!str_contains(qrphReferenceText($note),$provider))throw new DomainException('Include the receiving dashboard transaction ID in the review note too.');
  facultyQuery($conn,"UPDATE payment_claim SET status='confirmed',reviewed_by=?,reviewed_role=?,reviewed_at=now(),review_note=?,provider_reference=? WHERE id=?",[$uid,$role,$note,$provider,$id]);
  facultyQuery($conn,"UPDATE payments SET status='Paid',method='QRPH_VERIFIED',gateway='qrph_staff',reference_number=?,paid_at=now(),verified_by=? WHERE booking_id=?",[$provider,$uid,$bid]);
  facultyQuery($conn,"UPDATE bookings SET payment_status='Paid',payment_method='QRPH_VERIFIED',payment_reference=? WHERE id=?",[$provider,$bid]);
  $total=(int)round((float)$b['amount']*100);
  facultyQuery($conn,"INSERT INTO faculty_booking_terms(booking_id,total_centavos,deposit_centavos,payment_mode) VALUES(?,?,?,'live') ON CONFLICT(booking_id) DO UPDATE SET payment_mode='live'",[$bid,$total,$due]);
  $message='Staff verified your QR Ph payment for booking #'.$bid.'. Your receipt is available.';
 }elseif($action==='reject'){
  if(!in_array($b['status'],['Pending','Approved','Checked-in','Completed','Cancelled','Rejected','No-show'],true)||$p['status']==='Paid')throw new DomainException('The booking changed. Reconcile it before rejecting.');
  facultyQuery($conn,"UPDATE payment_claim SET status='rejected',reviewed_by=?,reviewed_role=?,reviewed_at=now(),review_note=? WHERE id=?",[$uid,$role,$note,$id]);
  $message='Your QR Ph report for booking #'.$bid.' was not confirmed. See the staff note before resubmitting; do not pay again without checking.';
 }else{
  if($p['status']!=='Paid'||$p['method']!=='QRPH_VERIFIED'||$p['gateway']!=='qrph_staff'||$p['reference_number']!==$c['provider_reference'])throw new DomainException('The confirmed payment no longer matches this claim.');
  $terms=bookingTerms($conn,$bid);if((int)($terms['balance_paid_cents']??0)>0)throw new DomainException('A salon balance was collected. Reconcile that balance before reversal.');
  facultyQuery($conn,"UPDATE payment_claim SET status='reversed',reversed_by=?,reversed_at=now(),reversal_note=? WHERE id=?",[$uid,$note,$id]);
  facultyQuery($conn,"UPDATE payments SET status='To Pay',method='QRPH_REVERSED',paid_at=NULL,verified_by=NULL WHERE booking_id=?",[$bid]);
  facultyQuery($conn,"UPDATE bookings SET payment_status='To Pay',payment_method='QRPH_REVERSED' WHERE id=?",[$bid]);
  $message='The QR Ph confirmation for booking #'.$bid.' was reversed. View the staff explanation and contact the salon before paying again.';
 }
 audit($conn,'qrph_'.$action,'payment_claim',$id,['booking_id'=>$bid,'amount_cents'=>$due]);
 createNotification($conn,(int)$b['user_id'],'QR Ph payment update',$message,'qrph-payment.php?id='.$bid);
 $conn->commit();redirectTo('qrph-review.php?saved=1');
}catch(Throwable $e){$conn->rollback();qrphFailure($e,'qrph-review.php');}
function qrphReferenceText(string $note): string {return preg_replace('/[^A-Z0-9]/','',strtoupper($note));}

````

## backend/qrph-rules.php

[Open source](../backend/qrph-rules.php)

````php
<?php
declare(strict_types=1);
function qrphReference(string $value,int $min=6,int $max=40): string {
    $value=strtoupper(preg_replace('/[\s-]+/u','',trim($value))??'');
    if(!preg_match('/^[A-Z0-9]{'.$min.','.$max.'}$/D',$value))throw new DomainException('Enter a valid reference: '.$min.'–'.$max.' letters or digits.');
    return $value;
}
function qrphImageMime(string $bytes): string {
    if(strlen($bytes)<12||strlen($bytes)>2097152)throw new DomainException('Upload an image no larger than 2 MB.');
    if(str_starts_with($bytes,"\x89PNG\r\n\x1a\n"))return 'image/png';
    if(str_starts_with($bytes,"\xff\xd8\xff"))return 'image/jpeg';
    if(substr($bytes,0,4)==='RIFF'&&substr($bytes,8,4)==='WEBP')return 'image/webp';
    throw new DomainException('Only PNG, JPEG and WebP images are accepted.');
}
function qrphMayReview(string $role,string $status,string $action): bool {
    return in_array($role,['admin','super_admin'],true)&&(($status==='submitted'&&in_array($action,['confirm','reject'],true))||($status==='confirmed'&&$action==='reverse'));
}
function qrphPaymentStatus(string $action): string {
    return match($action){'confirm'=>'Paid','reverse'=>'To Pay',default=>'To Pay'};
}
function qrphNote(string $note): string {
    $note=trim($note);if(mb_strlen($note)<5||mb_strlen($note)>500)throw new DomainException('Write a review note of 5–500 characters.');return $note;
}

function qrphProviderReference(string $value): string {return qrphReference(str_replace('_','',$value),5,100);}

````

## backend/record-balance.php

[Open source](../backend/record-balance.php)

````php
<?php
require_once __DIR__.'/authorization.php';require_once __DIR__.'/db.php';require_once __DIR__.'/csrf.php';require_once __DIR__.'/faculty.php';requireSalonStaff();verifyCsrf();
$id=(int)($_POST['booking_id']??0);
try{
 if(!facultyReady($conn))throw new RuntimeException('Deposit tracking is unavailable.');
 $conn->begin_transaction();
 $b=facultyQuery($conn,'SELECT id,status FROM bookings WHERE id=? FOR UPDATE',[$id])[0]??null;
 $p=facultyQuery($conn,'SELECT * FROM payments WHERE booking_id=? FOR UPDATE',[$id])[0]??null;
 $terms=facultyQuery($conn,'SELECT * FROM faculty_booking_terms WHERE booking_id=? FOR UPDATE',[$id])[0]??null;
 require_once __DIR__.'/payment-integrity.php';
 if(!$p||!paymentIsVerified($conn,$p))throw new RuntimeException('A verified real payment is required.');
 if(!$b||!$terms||($p['status']??'')!=='Paid'||!in_array($b['status'],['Approved','Checked-in','Completed'],true))throw new RuntimeException('A verified payment and active appointment are required.');
 if((int)$terms['balance_paid_cents']>0){$conn->commit();redirectTo('admin-bookings.php?updated=1');}
 $remaining=(int)$terms['total_centavos']-(int)$terms['deposit_centavos'];if($remaining<=0)throw new RuntimeException('No balance remains.');
 $uid=(int)$_SESSION['user_id'];$s=$conn->prepare('UPDATE faculty_booking_terms SET balance_paid_cents=?,balance_paid_at=NOW(),balance_received_by=? WHERE booking_id=? AND balance_paid_cents=0');$s->bind_param('iii',$remaining,$uid,$id);$s->execute();
 audit($conn,'booking_balance_received','booking',$id,['amount_centavos'=>$remaining,'mode'=>$terms['payment_mode'],'method'=>'Cash']);$conn->commit();redirectTo('admin-bookings.php?updated=1');
}catch(Throwable $e){$conn->rollback();error_log('Balance receipt failed: '.$e->getMessage());redirectTo('admin-bookings.php?error='.urlencode('Balance could not be recorded. Check payment and appointment status.'));}

````

## backend/update-booking-status.php

[Open source](../backend/update-booking-status.php)

````php
<?php

declare(strict_types=1);
require_once __DIR__.'/authorization.php';require_once __DIR__.'/csrf.php';require_once __DIR__.'/booking-helper.php';require_once __DIR__.'/notification-helper.php';require_once __DIR__.'/faculty.php';require_once __DIR__.'/qrph-helper.php';requireSalonStaff();verifyCsrf();
$id=(int)($_POST['booking_id']??0);$action=(string)($_POST['action']??'');$allowed=['approve','reject','check_in','complete','mark_paid','cancel','no_show','assign'];
if($id<=0||!in_array($action,$allowed,true))redirectTo('admin-bookings.php?error='.urlencode('Invalid action.'));
try{
    $conn->begin_transaction();$s=$conn->prepare('SELECT b.id,b.user_id,b.status,b.booking_date,b.booking_time,b.payment_status,b.total_duration_minutes FROM bookings b WHERE b.id=? FOR UPDATE');$s->bind_param('i',$id);$s->execute();$b=$s->get_result()->fetch_assoc();if(!$b){$conn->rollback();redirectTo('admin-bookings.php?error='.urlencode('Booking not found.'));}
    if ($action === 'mark_paid') {
        $p = $conn->prepare('SELECT gateway FROM payments WHERE booking_id=? FOR UPDATE');
        $p->bind_param('i', $id); $p->execute();
        if (($p->get_result()->fetch_assoc()['gateway'] ?? '') !== 'manual') {
            throw new RuntimeException('Online payments must be confirmed by PayMongo.');
        }
    }
    $uid=(int)$_SESSION['user_id'];$release=false;
    if($action==='complete'){
        require_once __DIR__.'/payment-integrity.php';
        $paid=facultyQuery($conn,'SELECT * FROM payments WHERE booking_id=? FOR UPDATE',[$id])[0]??[];
        $terms=bookingTerms($conn,$id);
        if(!paymentIsVerified($conn,$paid)||($terms&&(int)$terms['deposit_centavos']+(int)$terms['balance_paid_cents']<(int)$terms['total_centavos']))throw new RuntimeException('A verified full payment is required before completion.');
    }
    if(in_array($action,['mark_paid','cancel','reject','no_show'],true)&&qrphOpenClaim($conn,$id))throw new RuntimeException('Review the submitted QR payment before changing this booking.');
    if ($action==='no_show' && strtotime($b['booking_date'].' '.$b['booking_time'])>time()) {
        throw new RuntimeException('No-show cannot be recorded before the appointment starts.');
    }
    if (in_array($action,['cancel','reject'],true) && strtotime($b['booking_date'].' '.$b['booking_time'])<=time()) {
        throw new RuntimeException('Appointments that have started or passed cannot be cancelled or rejected. Use check-in, complete or no-show according to the appointment state.');
    }
    if (in_array($action,['cancel','reject'],true)) {
        $payment=$conn->prepare('SELECT gateway,status FROM payments WHERE booking_id=? FOR UPDATE');
        $payment->bind_param('i',$id);$payment->execute();$pay=$payment->get_result()->fetch_assoc();
        if ($pay && ($pay['gateway']!=='manual' || !in_array($pay['status'],['To Pay','Cancelled'],true))) {
            throw new RuntimeException('Online payment is initiated or confirmed. Review payment with the owner before changing this booking.');
        }
    }
    if(in_array($action,['reject','cancel'],true)&&$b['payment_status']==='Paid'){
        $conn->rollback();redirectTo('admin-bookings.php?error='.urlencode('Paid appointments cannot be rejected or cancelled until payment/refund handling is resolved.'));
    }
    if($action==='assign'||($action==='approve'&&technicianSchedulingEnabled($conn))){
        if(!facultyReady($conn))throw new RuntimeException('Schedule setup is not available yet.');
        $tech=(int)($_POST['technician_id']??0);
        if(!$tech)throw new RuntimeException('Select a technician before approval.');
        assignTechnician($conn,$id,$tech,$b['booking_date'],$b['booking_time'],max(60,(int)$b['total_duration_minutes']));
    }
    if($action==='assign'){if(!in_array($b['status'],['Pending','Approved','Checked-in'],true))throw new RuntimeException('Appointment is no longer assignable.');audit($conn,'technician_assigned','booking',$id);$conn->commit();redirectTo('admin-bookings.php?updated=1');}
    switch($action){
        case 'approve':$u=$conn->prepare("UPDATE bookings SET status='Approved',approved_by=? WHERE id=? AND status='Pending'");$u->bind_param('ii',$uid,$id);break;
        case 'reject':$u=$conn->prepare("UPDATE bookings SET status='Rejected' WHERE id=? AND status IN ('Pending','Approved')");$u->bind_param('i',$id);$release=true;break;
        case 'cancel':$u=$conn->prepare("UPDATE bookings SET status='Cancelled' WHERE id=? AND status IN ('Pending','Approved')");$u->bind_param('i',$id);$release=true;break;
        case 'no_show':$u=$conn->prepare("UPDATE bookings SET status='No-show' WHERE id=? AND status='Approved'");$u->bind_param('i',$id);$release=true;break;
        case 'check_in':$u=$conn->prepare("UPDATE bookings SET status='Checked-in',checked_in_by=?,check_in_at=NOW() WHERE id=? AND status='Approved'");$u->bind_param('ii',$uid,$id);break;
        case 'complete':$u=$conn->prepare("UPDATE bookings SET status='Completed',completed_by=?,completed_at=NOW() WHERE id=? AND status='Checked-in'");$u->bind_param('ii',$uid,$id);break;
        case 'mark_paid':$u=$conn->prepare("UPDATE bookings SET payment_status='Paid' WHERE id=? AND payment_status<>'Paid' AND status IN ('Approved','Checked-in','Completed')");$u->bind_param('i',$id);break;
    }
    $u->execute();$changed=$u->affected_rows>0;
    if(!$changed){$conn->rollback();redirectTo('admin-bookings.php?error='.urlencode('That action is not valid for the booking\'s current status.'));}
    if($release)releaseBookingCapacity($conn,$id);
    if(in_array($action,['reject','cancel','no_show'],true)){$p=$conn->prepare("UPDATE payments SET status=CASE WHEN status='Paid' THEN status ELSE 'Cancelled' END WHERE booking_id=?");$p->bind_param('i',$id);$p->execute();if($b['payment_status']!=='Paid'){$q=$conn->prepare("UPDATE bookings SET payment_status='Cancelled' WHERE id=?");$q->bind_param('i',$id);$q->execute();}}
    if($action==='mark_paid'){$p=$conn->prepare("UPDATE payments SET status='Paid',paid_at=NOW(),verified_by=? WHERE booking_id=?");$p->bind_param('ii',$uid,$id);$p->execute();}
    audit($conn,'booking_'.$action,'booking',$id);$notices = [
    'approve' => ['Booking approved', 'Your booking #' . $id . ' was approved.'],
    'reject' => ['Booking rejected', 'Your booking #' . $id . ' was rejected.'],
    'cancel' => ['Booking cancelled', 'Your booking #' . $id . ' was cancelled.'],
    'no_show' => ['Missed appointment', 'Booking #' . $id . ' was marked as no-show.'],
    'check_in' => ['Checked in', 'You have been checked in for booking #' . $id . '.'],
    'complete' => ['Booking completed', 'Your booking #' . $id . ' is completed.'],
    'mark_paid' => ['Payment confirmed', 'Payment for booking #' . $id . ' was recorded.']
];
if (isset($notices[$action])) {
    createNotification($conn, (int)$b['user_id'], $notices[$action][0], $notices[$action][1], 'booking-history.php');
}
$conn->commit();redirectTo('admin-bookings.php?updated=1');
}catch(Throwable $e){try{$conn->rollback();}catch(Throwable $ignored){}error_log('Booking action: '.$e->getMessage());redirectTo('admin-bookings.php?error='.urlencode('Update failed.'));}

````

## booking-history.php

[Open source](../booking-history.php)

````php
<?php
require_once __DIR__.'/backend/authorization.php';
require_once __DIR__.'/backend/db.php';
require_once __DIR__.'/backend/csrf.php';
require_once __DIR__.'/backend/booking-helper.php';
requireCustomer();
require_once __DIR__.'/backend/qrph-helper.php';
$qrAvailable=qrphEnabled($conn);
$uid=(int)$_SESSION['user_id'];
$cutoff=(int)getSetting($conn,'customer_cancel_cutoff_minutes','15');
require_once __DIR__.'/backend/faculty.php';
$q=mb_substr(trim((string)($_GET['q']??'')),0,120);
$page=max(1,(int)($_GET['page']??1));$args=[$uid];
$where='b.user_id=?';
if($q!==''){$where.=" AND (LOWER(b.service_type) LIKE ? OR LOWER(b.status) LIKE ? OR LOWER(COALESCE(p.status,b.payment_status)) LIKE ? OR CAST(b.booking_date AS CHAR(10)) LIKE ? OR EXISTS (SELECT 1 FROM booking_items bi WHERE bi.booking_id=b.id AND LOWER(bi.service_name) LIKE ?))";for($i=0;$i<5;$i++)$args[]='%'.mb_strtolower($q).'%';}
$count=facultyQuery($conn,'SELECT COUNT(*) n FROM bookings b LEFT JOIN payments p ON p.booking_id=b.id WHERE '.$where,$args);
$totalRows=(int)$count[0]['n'];$pages=max(1,(int)ceil($totalRows/10));$page=min($page,$pages);$offset=($page-1)*10;
$historyRows=facultyQuery($conn,"SELECT b.*,p.method AS p_method,p.status AS p_status,p.gateway AS p_gateway,p.reference_number,b.service_type services FROM bookings b LEFT JOIN payments p ON p.booking_id=b.id WHERE ".$where." ORDER BY b.created_at DESC,b.id DESC LIMIT 10 OFFSET ".$offset,$args);

?>
<!doctype html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Booking History | Oh My Gracious</title><link rel="stylesheet" href="css/style.css"></head><body>
<header class="navbar"><div class="logo"><img src="assets/oh-my-gracious-logo.png" class="salon-logo-image" alt=""><span class="salon-brand-title">Oh My Gracious</span></div><nav><a href="user-dashboard.php">Dashboard</a><a href="booking.php">Book</a><a class="active" href="booking-history.php">History</a><a href="saved-designs.php">Saved Designs</a><a href="account.php">My Account</a><a href="logout.php" class="logout-btn">Logout</a></nav></header>
<main class="page-wrap"><div class="page-heading"><div><p class="eyebrow">MY APPOINTMENTS</p><h1>Booking History</h1><p>View payment details and manage appointments before they begin.</p></div><a class="btn primary" href="booking.php">New Booking</a></div>
<div class="alert info"><strong>Cancellation deadline:</strong> <?= (int)$cutoff ?> minutes before appointment start. Once an appointment starts, is checked in, or online checkout has begun, use salon staff support. <strong>Online payments are normally non-refundable for customer-initiated cancellations, except as required by law.</strong></div>
<?php if(isset($_GET['created'])):?><div class="alert success">Booking request submitted successfully.</div><?php endif;?>
<?php if(isset($_GET['cancelled'])):?><div class="alert success">Booking cancelled.</div><?php endif;?>
<?php if(!empty($_GET['error'])):?><div class="alert error"><?=h((string)$_GET['error'])?></div><?php endif;?>
<form class="filter-bar" method="get" action="booking-history.php" data-live-search><label for="historySearch">Search bookings</label><input id="historySearch" type="search" name="q" value="<?=h($q)?>" placeholder="Service, date, appointment or payment status"><button class="btn secondary">Search</button></form>
<div data-search-results><p role="status"><?= $totalRows ?> bookings · Page <?= $page ?> of <?= $pages ?></p><div class="table-card"><div class="table-scroll"><table><thead><tr><th>Date & Time</th><th>Services</th><th>Total</th><th>Appointment</th><th>Payment</th><th>Actions</th></tr></thead><tbody>
<?php if(!$historyRows):?><tr><td colspan="6" class="empty-cell">No bookings yet.</td></tr><?php endif;?>
<?php foreach($historyRows as $b):
$pstatus=$b['p_status']?:$b['payment_status'];$pmethod=$b['p_method']?:$b['payment_method'];
$canCancel=customerCanCancel($conn,$b)&&$pstatus==='To Pay'&&($b['p_gateway']??'manual')==='manual';
$canPay=paymongoEnabled()&&empty($b['amount_is_estimate'])&&in_array($b['status'],['Pending','Approved'],true)&&in_array($pstatus,['To Pay','Pending Online Payment'],true)&&strtotime($b['booking_date'].' '.$b['booking_time'])>time();
$qrClaim=qrphLatestClaim($conn,(int)$b['id']);
$qrPay=$qrAvailable&&$b['status']==='Approved'&&$pstatus==='To Pay'&&empty($b['amount_is_estimate'])&&in_array($b['p_gateway'],['manual','qrph_staff'],true);
if($qrAvailable&&$b['p_gateway']!=='paymongo')$canPay=false;
if($qrClaim&&$qrClaim['status']==='submitted')$canCancel=false;
$terms=bookingTerms($conn,(int)$b['id']);?><tr>
<td><strong><?=h(date('M j, Y',strtotime($b['booking_date'])))?></strong><br><span class="muted"><?=h(date('g:i A',strtotime($b['booking_time'])))?></span></td>
<td><?=h($b['services']?:$b['service_type'])?><?php if((int)$b['total_duration_minutes']>0):?><br><span class="muted">~<?= (int)$b['total_duration_minutes']?> min</span><?php endif;?></td>
<td><?=!empty($b['amount_is_estimate'])?'From ':''?>₱<?=number_format((float)$b['amount'],2)?></td>
<td><span class="status <?=h(strtolower(str_replace([' ','-'],'',$b['status'])))?>"><?=h($b['status'])?></span></td>
<td><strong><?=h($pmethod==='Cash'?'Pay at Salon':$pmethod)?></strong><br><span class="status neutral"><?=h($pstatus)?></span><?php if($terms):?><br><small>Initial payment: ₱<?=number_format((int)$terms['deposit_centavos']/100,2)?> · Balance after payment: ₱<?=number_format(max(0,(int)$terms['total_centavos']-(int)$terms['deposit_centavos']-(int)$terms['balance_paid_cents'])/100,2)?></small><?php if($terms['payment_mode']==='test'):?><br><small>Test payment</small><?php endif;?><?php endif;?><?php if($b['reference_number']):?><br><small>Reference: <?=h($b['reference_number'])?></small><?php endif;?></td>
<td><div class="action-stack">
<?php if($qrClaim):?><a class="btn secondary small" href="qrph-payment.php?id=<?=(int)$b['id']?>"><?=h($qrClaim['status']==='submitted'?'Waiting for staff verification':'QR Ph payment details')?></a><?php elseif($qrPay):?><a class="btn primary small" href="qrph-payment.php?id=<?=(int)$b['id']?>">Pay Online</a><?php endif;?>
<?php if($canPay):?><form method="post" action="backend/create-paymongo-checkout.php" data-payment-confirm><?=csrfInput()?><input type="hidden" name="booking_id" value="<?=(int)$b['id']?>"><button class="btn primary small" type="submit">Pay Online</button></form><?php endif;?>
<?php if($pstatus==='Paid'):?><a class="btn ghost small" href="receipt.php?id=<?=(int)$b['id']?>">View Receipt</a><?php endif;?>
<?php if($canCancel):?><form method="post" action="backend/cancel-booking.php" onsubmit="return confirm('Cancel this booking and release the reserved service hours?')"><?=csrfInput()?><input type="hidden" name="booking_id" value="<?=(int)$b['id']?>"><button class="btn danger small" type="submit">Cancel Booking</button></form>
<?php elseif(in_array($b['status'],['Pending','Approved','Checked-in'],true)):?><span class="field-help">Cancellation closed. Contact salon staff.</span><?php endif;?>
</div></td></tr><?php endforeach;?></tbody></table></div></div><nav aria-label="Booking history pages" class="button-row"><?php if($page>1):?><a class="btn secondary" href="?<?=h(http_build_query(['q'=>$q,'page'=>$page-1]))?>">Previous</a><?php endif;?><?php if($page<$pages):?><a class="btn secondary" href="?<?=h(http_build_query(['q'=>$q,'page'=>$page+1]))?>">Next</a><?php endif;?></nav></div></main><script src="js/site-ui.js?v=2" defer></script><style>
#paymentConfirmDialog {
    box-sizing: border-box;
    width: min(480px, calc(100vw - 32px));
    max-height: 85vh;
    overflow-y: auto;
    margin: auto;
    padding: 28px;
    border: 1px solid #d7b6bf;
    border-radius: 22px;
    background: #fffafb;
    color: #38272c;
    box-shadow: 0 24px 80px rgba(0,0,0,.25);
}
#paymentConfirmDialog::backdrop {
    background: rgba(30,20,24,.6);
}
#paymentConfirmDialog h2 {
    margin: 0 0 14px;
    color: #914759;
    font-size: 25px;
}
#paymentConfirmDialog p {
    margin: 0 0 24px;
    line-height: 1.7;
    color: #503b42;
}
#paymentConfirmDialog .payment-dialog-actions {
    display: flex;
    justify-content: flex-end;
    flex-wrap: wrap;
    gap: 12px;
}
#paymentConfirmDialog button {
    min-height: 44px;
}
@media (max-width: 480px) {
    #paymentConfirmDialog .payment-dialog-actions button {
        width: 100%;
    }
}
</style>

<dialog id="paymentConfirmDialog"
        aria-labelledby="paymentConfirmTitle"
        aria-describedby="paymentConfirmDescription">
    <h2 id="paymentConfirmTitle">Continue to payment?</h2>

    <p id="paymentConfirmDescription">
        Once paid online, customer-initiated cancellations are normally
        non-refundable, except as required by law.
        You will continue to PayMongo to complete your payment.
    </p>

    <div class="payment-dialog-actions">
        <button type="button" class="btn secondary" id="paymentGoBack">
            Go Back
        </button>
        <button type="button" class="btn primary" id="paymentContinue">
            Continue to PayMongo
        </button>
    </div>
</dialog>

<script>
(() => {
    const dialog = document.getElementById('paymentConfirmDialog');
    const back = document.getElementById('paymentGoBack');
    const proceed = document.getElementById('paymentContinue');

    let pendingForm = null;
    let trigger = null;
    let submitting = false;
    let approved = false;

    document.addEventListener('submit', event => {
            const form = event.target.closest('form[data-payment-confirm]');
            if (!form) return;
            if (submitting) {
                event.preventDefault();
                return;
            }

            if (approved && pendingForm === form) {
                approved = false;
                submitting = true;
                proceed.disabled = true;
                back.disabled = true;
                proceed.textContent = 'Opening payment...';
                return;
            }

            event.preventDefault();

            if (dialog.open) return;

            pendingForm = form;
            trigger = event.submitter;
            dialog.showModal();
            back.focus();
    });

    back.addEventListener('click', () => dialog.close());

    dialog.addEventListener('cancel', event => {
        if (submitting) event.preventDefault();
    });

    dialog.addEventListener('close', () => {
        if (submitting) return;
        pendingForm = null;
        approved = false;
        trigger?.focus();
        trigger = null;
    });

    proceed.addEventListener('click', () => {
        if (!pendingForm || submitting) return;

        if (!pendingForm.reportValidity()) {
            dialog.close();
            return;
        }

        approved = true;
        pendingForm.requestSubmit();
        approved = false;
    });

    window.addEventListener('pageshow', () => {
        submitting = false;
        approved = false;
        proceed.disabled = false;
        back.disabled = false;
        proceed.textContent = 'Continue to PayMongo';
        if (dialog.open) dialog.close();
        pendingForm = null;
    });
})();
</script>
<script src="js/live-search.js" defer></script></body></html>

````

## docs/QRPH-ROLLOUT.md

[Open source](../docs/QRPH-ROLLOUT.md)

````markdown
# Staff-verified QR Ph payments

## What this implementation does

This is the existing Oh My Gracious PHP/Supabase application, not a replacement checkout provider. The customer transfers money in their own payment app; the website cannot detect the transfer automatically. An active receptionist or owner checks the salon receiving account and confirms the report. No gateway API call is made by this flow, and no real transfer was made during development.

The salon is a single-tenant application: active `admin` and `super_admin` users have salon-wide review scope. The existing session, MFA and active-account checks run on every request. Customers can see only their own booking and report. If the application later becomes multi-salon, add tenant IDs and scope predicates before sharing staff accounts across salons.

Payment confirmation is restricted to approved, unpaid fixed-price bookings. The amount is the server-stored current amount due: the full fee when deposits are disabled, or the initial deposit snapshot when enabled. Staff cannot edit the amount while reviewing. A fee or ownership change requires reconciliation before review. `To Pay` is the application's existing equivalent of Unpaid; reversal uses `To Pay` plus `QRPH_REVERSED` without reopening a completed/cancelled appointment.

Payer reference and receiving-provider transaction ID are different fields. Both are normalized and protected against reuse after confirmation **or reversal**. Staff must put the receiving ID in both its field and the verification note. This prevents confirming the same received transaction using two different payer references. It cannot prove that a staff member actually inspected the dashboard; that remains their responsibility.

## Files (complete source)

| File | Purpose |
|---|---|
| `supabase/migrations/20261202150207_staff_verified_qrph.sql` | Additive tables, RLS, constraints, partial unique indexes, immutable history trigger |
| `backend/qrph-rules.php` | Reference, image signature, note and transition validation |
| `backend/qrph-helper.php` | Feature readiness, booking amount/ownership helpers and staff guards |
| `backend/qrph-image.php` | Signed-in GET/download and owner-only POST upload |
| `backend/qrph-claim.php` | Customer POST report, no financial status update |
| `backend/qrph-review.php` | Staff POST confirm/reject/reverse in one transaction with audit and notification |
| `backend/payment-integrity.php` | Evidence checks for real collections and completion |
| `qrph-payment.php` | Customer status page and payment dialog |
| `qrph-review.php` | Staff queue, matching instructions and review controls |
| `qrph-settings.php` | Owner upload, replacement and preview |
| `tests/qrph-rules.php` | PHP rules and endpoint guard tests |
| `tests/qrph-db.cjs` | Isolated PostgreSQL migration/invariant tests; never contacts Supabase |

Integration changes are in `booking-history.php`, `admin-bookings.php`, `payment-settings.php`, `receipt.php`, `backend/cancel-booking.php`, `backend/paymongo-helper.php`, `backend/update-booking-status.php`, `backend/record-balance.php`, `backend/faculty.php`, and `backend/notification-helper.php`. The notification helper now accepts the existing PostgreSQL adapter as well as MySQL; its former MySQL-only type would throw on Supabase transactions.

All complete files can be opened from the PR branch, using GitHub's **View file** / **Raw** actions. No credentials or QR image are committed.

## Deploy and setup

1. Review this change and back up the database. The prior faculty migration is a dependency. The target is the already verified `omg_staging` schema; despite the name, this is the connected salon schema, so do not assume it is disposable.
2. Obtain separate production migration approval. Apply the migration through the established migration process. Do not run the isolated test fixture against production. The migration may be applied twice; existing claims are never reset.
3. Run the tests and review CI before merging. A master merge may automatically deploy on Render. Verify build completion before use. PostgreSQL and PHP GD are required; the existing Dockerfile installs them. This feature remains unavailable on the old MySQL path.
4. Owner: Payments > Staff-verified QR Ph setup. Upload the real receiving QR (PNG/JPEG/WebP up to 2 MB). The server checks signatures and decodes/re-encodes to PNG, rejects oversized dimensions, stores bytes/hash in the private database, and serves them only to authenticated users with `Cache-Control: private, no-store` and `nosniff`.
5. Scan the preview from another phone and verify the receiving business/account name. Ensure the provider permits this receiving QR and supports the rehearsal amount. Replacing a QR does not erase existing claims; keep access to the old receiving dashboard.
6. Customer: Booking History > approved unpaid booking > Pay Online. Save/scan QR, pay exact amount, report payer reference and payment time in Philippine time. Status stays unpaid and displays waiting for staff.
7. Staff: Appointments > QR Ph payment to check. Check the authenticated receiving transaction list. Match exact amount/time; payer reference may differ from receiving Ref Num. If ambiguous, investigate rather than confirming. Enter receiving transaction ID and a 5–500 character note containing that ID, then Confirm.
8. The customer gets an in-app update and verified receipt. Rejection shows the note and allows another report (maximum five per booking per rolling 24 hours). Reversal preserves the original confirmation and reason, reserves both references permanently, and marks the payment unpaid. **It does not execute a refund.** Reconcile any separately collected balance before reversal; this flow refuses to erase that balance silently.

## Rehearsal with an explicitly authorized real transfer

- Upload and inspect the receiving QR; verify recipient identity.
- Create a dedicated temporary test service priced at PHP 1, if the receiving provider permits that amount. Prefer this over repricing a real service. Record the original settings first. Existing booked fees are snapshots and will not change when the catalog changes.
- Make a new customer booking for that service and have staff approve it. Keep deposits disabled, or confirm that the amount shown is PHP 1.
- From another phone/account, pay PHP 1 and keep the successful app receipt. Do not assume an unregistered account has unrestricted payment capabilities; check the receiving account itself.
- Submit the reference and payment time. Verify that it is still unpaid while waiting.
- Staff locate the actual incoming PHP 1 credit, match time/amount, enter the receiving transaction ID in both field and note, and confirm.
- Verify receipt, audit log, notification, and live report. Retry the reference on another booking: confirmation must fail.
- If rehearsing reversal, first perform/verify any refund separately through the provider, then record the reason/reference. The website does not move money back.
- Restore original real service fees/settings, or deactivate the temporary PHP 1 service. Preserve the payment and audit history; never delete evidence to tidy a demonstration.

## Automated tests

Preparation results: PHP syntax/JavaScript parsing passed; existing rule suites passed; 31 QR Ph PHP checks and 30 isolated PostgreSQL checks passed. A 390px mobile headless Chromium fixture verified the QR dialog, exact amount, Save QR link and single report POST. Its submission was stubbed: no real transfer or production claim was made.

```sh
php tests/qrph-rules.php
npm install --no-save --package-lock=false --ignore-scripts @electric-sql/pglite@0.3.14
node tests/qrph-db.cjs
```

The isolated test applies the migration twice and checks duplicate submitted claims, reused payer and provider references (including after reversal), immutable fields/reviews, no DELETE, invalid transitions, reviewer/role requirements, positive/current fees, rate limits, singleton/size rules, RLS and anonymous denial. Real receiving-account matching, actual PHP/PostgreSQL integration and actual money transfer still need the rehearsal; unit/database tests cannot certify those.

## Reporting and release behavior

Live collections and appointment completion require evidence of recorded staff cash, a verified live gateway event, or a confirmed QR claim matching the payment. Completion also requires the full service balance. Sandbox receipts remain explicitly labeled TEST, and sandbox reports are separate; sandbox money cannot authorize a real completion. Historical online records with missing trusted metadata are not automatically promoted to live revenue. This is intentional: reconcile them before relying on their financial status.

## Rollback and gateway upgrade

Rollback by hiding the new UI/deploying the prior code **after reconciling submitted QR reports**. Retain the two tables and audit trigger; do not delete claims, reset references, or reinterpret QRPH_VERIFIED as an unverified manual payment. Prefer a forward fix if real QR receipts already exist.

Once the business has the provider's required registration/verification and live API keys, use the existing server-created Checkout and signed webhook flow. Keep QR Ph as an explicit fallback, with one selected payment route per booking. Never allow an open gateway checkout and a submitted manual claim to race. This branch blocks gateway/cash/cancellation actions while a QR report is submitted and only accepts QR reports when the stored payment is not an initiated gateway payment. Never derive Paid from a return URL or customer flag.

````

## payment-settings.php

[Open source](../payment-settings.php)

````php
<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/csrf.php';requireSuperAdmin();
require_once __DIR__.'/backend/payment-settings-helper.php';
require_once __DIR__.'/backend/payment-validation.php';

// A closure receipt is written only after PayMongo confirms an unpaid test session expired.
function omgClosureName(string $session): string {
    return 'pm_closed_' . hash('sha256', $session);
}
function omgCheckoutClosed(mysqli $conn, array $row): bool {
    $session = (string)($row['session_id'] ?? '');
    if ($session === '') return false;
    $proof = json_decode(getSetting($conn, omgClosureName($session), '{}'), true);
    return is_array($proof) && ($proof['session_id'] ?? '') === $session
        && (int)($proof['booking_id'] ?? 0) === (int)$row['booking_id']
        && ($proof['status'] ?? '') === 'expired' && ($proof['livemode'] ?? null) === false;
}
function omgOpenCheckouts(mysqli $conn): array {
    $rows = $conn->query("SELECT DISTINCT r.booking_id,r.session_id,p.status AS payment_status FROM payment_checkout_requests r JOIN payments p ON p.booking_id=r.booking_id WHERE p.status NOT IN ('Paid','Refund Required','Refunded') ORDER BY r.booking_id")->fetch_all(MYSQLI_ASSOC);
    return array_values(array_filter($rows, fn($row) => !omgCheckoutClosed($conn, $row)));
}
function omgSessionRequest(string $session, bool $expire = false): array {
    if (!preg_match('/^cs_[A-Za-z0-9]+$/', $session)) throw new RuntimeException('Missing or invalid checkout session ID. This request needs manual reconciliation.');
    $ch = curl_init('https://api.paymongo.com/v1/checkout_sessions/' . rawurlencode($session) . ($expire ? '/expire' : ''));
    if ($ch === false) throw new RuntimeException('Could not initialize the PayMongo connection.');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>15,
        CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_USERPWD=>PAYMONGO_SECRET_KEY . ':',
        CURLOPT_HTTPHEADER=>['Accept: application/json'], CURLOPT_FOLLOWLOCATION=>false]);
    if ($expire) curl_setopt($ch, CURLOPT_POST, true);
    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false) throw new RuntimeException('PayMongo connection failed (cURL ' . $errno . '). No closure was recorded.');
    if ($status !== 200) throw new RuntimeException('PayMongo returned HTTP ' . $status . '. Keep the original merchant credentials active. The session may be paid, processing, or belong to another account. No closure was recorded; retry to check its current state.');
    $json = json_decode($body, true);
    if (!is_array($json['data'] ?? null)) throw new RuntimeException('Unexpected PayMongo response. No closure was recorded.');
    return $json['data'];
}
function omgCheckUnpaidTestSession(array $session, string $id, int $booking): array {
    $a = $session['attributes'] ?? [];
    if (($session['id'] ?? '') !== $id || ($session['type'] ?? '') !== 'checkout_session'
        || ($a['reference_number'] ?? '') !== 'OMG-BOOKING-' . $booking
        || ($a['livemode'] ?? null) !== false) {
        throw new RuntimeException('Checkout identity or test mode did not match. Nothing was recorded as closed.');
    }
    if (!isset($a['payments']) || !is_array($a['payments'])) throw new RuntimeException('Payment details are missing. Manual reconciliation is required.');
    foreach ($a['payments'] as $payment) {
        // Any unknown, paid or ongoing result must be reconciled, never bypassed.
        if (!in_array($payment['attributes']['status'] ?? '', ['failed','cancelled'], true)) {
            throw new RuntimeException('Booking ' . $booking . ': provider payment status is ' . substr((string)($payment['attributes']['status'] ?? 'missing'),0,50) . '. This session cannot be closed yet. No payment status was changed.');
        }
    }
    $intent = $a['payment_intent']['attributes']['status'] ?? null;
    if ($intent !== null && !in_array($intent, ['awaiting_payment_method','awaiting_next_action','cancelled'], true)) {
        throw new RuntimeException('The payment intent is paid, processing, or unrecognized. Wait for reconciliation before switching.');
    }
    if (!in_array($a['status'] ?? '', ['active','expired'], true)) throw new RuntimeException('Unknown checkout status. No closure was recorded.');
    return $a;
}

// Called only with a session retrieved over authenticated TLS using the saved TEST key.
function omgRecordVerifiedTestPayment(mysqli $conn, array $session, int $booking): string {
    $a = $session['attributes'] ?? [];
    if (($session['type'] ?? '') !== 'checkout_session' || ($a['livemode'] ?? null) !== false
        || ($a['reference_number'] ?? '') !== 'OMG-BOOKING-' . $booking) {
        throw new RuntimeException('Provider session identity or test mode did not match.');
    }
    $e = parsePaidCheckout(['data'=>['type'=>'event','attributes'=>[
        'type'=>'checkout_session.payment.paid','livemode'=>false,'data'=>$session
    ]]], false);
    if (!$e || $e['booking_id'] !== $booking) throw new RuntimeException('Invalid verified payment.');
    $conn->begin_transaction();
    try {
        $q=$conn->prepare('SELECT id,status,amount FROM bookings WHERE id=? FOR UPDATE');
        $q->bind_param('i',$booking);$q->execute();$b=$q->get_result()->fetch_assoc();
        $q=$conn->prepare('SELECT * FROM payments WHERE booking_id=? FOR UPDATE');
        $q->bind_param('i',$booking);$q->execute();$p=$q->get_result()->fetch_assoc();
        $q=$conn->prepare('SELECT session_id FROM payment_checkout_requests WHERE booking_id=?');
        $q->bind_param('i',$booking);$q->execute();$r=$q->get_result()->fetch_assoc();
        if (!$b || !$p || !$r || $p['gateway'] !== 'paymongo' || $r['session_id'] !== $e['session_id']
            || (int)round((float)$b['amount']*100) !== $e['amount']
            || (int)round((float)$p['amount']*100) !== $e['amount']) {
            throw new RuntimeException('Booking, session or amount mismatch. Payment was not changed.');
        }
        $q=$conn->prepare('SELECT payment_id,booking_id,session_id FROM payment_webhook_events WHERE event_key=? OR payment_id=?');
        $q->bind_param('ss',$e['event_key'],$e['payment_id']);$q->execute();$previous=$q->get_result()->fetch_assoc();
        if ($previous) {
            if ((int)$previous['booking_id'] !== $booking || $previous['payment_id'] !== $e['payment_id']
                || $previous['session_id'] !== $e['session_id']
                || !in_array($p['status'],['Paid','Refund Required','Refunded'],true)
                || $p['reference_number'] !== $e['payment_id']) {
                throw new RuntimeException('Existing payment records disagree. Manual review is needed.');
            }
            $conn->commit();return 'Booking '.$booking.' was already reconciled.';
        }
        if (in_array($p['status'],['Paid','Refund Required','Refunded'],true)) throw new RuntimeException('Unexpected additional payment; no changes saved.');
        $q=$conn->prepare('INSERT INTO payment_webhook_events(event_key,booking_id,session_id,payment_id,amount_centavos) VALUES (?,?,?,?,?)');
        $q->bind_param('sissi',$e['event_key'],$booking,$e['session_id'],$e['payment_id'],$e['amount']);$q->execute();
        $status=in_array($b['status'],['Cancelled','Rejected','No-show'],true)?'Refund Required':'Paid';
        $method=match($e['method']) {'card'=>'Card','gcash'=>'GCash','paymaya'=>'Maya','qrph'=>'QRPh','grab_pay'=>'GrabPay','shopee_pay','shopeepay'=>'ShopeePay',default=>'PayMongo'};
        $q=$conn->prepare('UPDATE payments SET method=?,status=?,paid_at=NOW(),reference_number=? WHERE booking_id=?');
        $q->bind_param('sssi',$method,$status,$e['payment_id'],$booking);$q->execute();
        $q=$conn->prepare('UPDATE bookings SET payment_method=?,payment_status=?,payment_reference=? WHERE id=?');
        $q->bind_param('sssi',$method,$status,$e['payment_id'],$booking);$q->execute();
        audit($conn,'paymongo_test_payment_reconciled','booking',$booking,['payment_id'=>$e['payment_id'],'status'=>$status,'source'=>'authenticated_session_api']);
        $conn->commit();
        return 'Booking '.$booking.': PayMongo confirmed a TEST payment. Local status updated to '.$status.'. No new charge or refund was made.';
    } catch (Throwable $error) {
        $conn->rollback();throw $error;
    }
}

function omgCloseTestCheckout(mysqli $conn, int $booking, int $owner): string {
    if (!str_starts_with(PAYMONGO_SECRET_KEY, 'sk_test_')) throw new RuntimeException('This recovery action is available only for the currently saved TEST account.');
    $lock = $conn->query("SELECT GET_LOCK('omg_payment_config',10) ok")->fetch_assoc();
    if ((int)$lock['ok'] !== 1) throw new RuntimeException('Checkout is busy. Try again.');
    try {
        $latest = savedPaymentConfig();
        if ($latest && ($latest['key'] !== PAYMONGO_SECRET_KEY || $latest['webhook'] !== PAYMONGO_WEBHOOK_SECRET)) throw new RuntimeException('Settings changed. Reload this page.');
        $row = null;
        foreach (omgOpenCheckouts($conn) as $candidate) {
            if ((int)$candidate['booking_id'] === $booking) { $row = $candidate; break; }
        }
        if (!$row) throw new RuntimeException('This booking no longer needs closure. Reload the page.');
        $session = (string)$row['session_id'];
        $remote = omgSessionRequest($session);
        if (($remote['id'] ?? '') !== $session) throw new RuntimeException('Provider session ID mismatch.');
        foreach (($remote['attributes']['payments'] ?? []) as $payment) {
            if (($payment['attributes']['status'] ?? '') === 'paid') {
                return omgRecordVerifiedTestPayment($conn, $remote, $booking);
            }
        }
        $a = omgCheckUnpaidTestSession($remote, $session, $booking);
        if ($a['status'] === 'active') {
            // Provider rejects expiration if a payment wins the race or is processing.
            $a = omgCheckUnpaidTestSession(omgSessionRequest($session, true), $session, $booking);
        }
        if ($a['status'] !== 'expired') throw new RuntimeException('PayMongo did not confirm expiration. No closure was recorded.');
        setSetting($conn, omgClosureName($session), json_encode([
            'session_id'=>$session, 'booking_id'=>$booking, 'status'=>'expired',
            'livemode'=>false, 'checked_at'=>date(DATE_ATOM)
        ], JSON_THROW_ON_ERROR), $owner);
        audit($conn, 'paymongo_test_checkout_expired', 'booking', $booking, ['session_id'=>$session]);
        return 'Booking '.$booking.': unpaid TEST checkout confirmed closed by PayMongo. History preserved. Use a new booking after switching accounts.';
    } finally { $conn->query("SELECT RELEASE_LOCK('omg_payment_config')"); }
}

$message=(string)($_SESSION['payment_notice']??'');unset($_SESSION['payment_notice']);$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 verifyCsrf();
 try {
    $id=(int)$_SESSION['user_id'];confirmPassword($conn,$id,(string)($_POST['password']??''));
    if(!verifySecondFactor($conn,$id,(string)($_POST['code']??'')))throw new RuntimeException('Enter a fresh authenticator code or unused recovery code.');
    $action=(string)($_POST['action']??'verify');
    $key=trim((string)($_POST['api_key']??''));$secret=trim((string)($_POST['webhook_secret']??''));
    if($key==='')$key=PAYMONGO_SECRET_KEY;if($secret==='')$secret=PAYMONGO_WEBHOOK_SECRET;
    if($action==='close_test'){
        if(!isset($_POST['confirm_close']))throw new RuntimeException('Confirm that the selected test checkout should be closed.');
        $booking=(int)($_POST['close_booking']??0);
        $_SESSION['payment_notice']=omgCloseTestCheckout($conn,$booking,$id);
    }elseif($action==='verify'){
        $verified=checkMerchantConnection(PAYMONGO_SECRET_KEY,PAYMONGO_WEBHOOK_SECRET);
        setSetting($conn,'payment_connection_check',json_encode($verified),$id);
        audit($conn,'payment_connection_verified','settings');
        $_SESSION['payment_notice']='Connected successfully. API credentials and webhook registration verified. Complete a payment test to verify delivery; payout readiness is checked separately in PayMongo.';
    }elseif($action==='save'){
        $enabled=isset($_POST['enabled']);
        $methods=array_values(array_intersect(['card','gcash','paymaya','qrph'],(array)($_POST['methods']??[])));
        if(!$methods)throw new RuntimeException('Choose at least one account-enabled payment method.');
        if(str_starts_with($key,'sk_live_') && !isset($_POST['live_confirm']))throw new RuntimeException('Confirm owner approval and live-payment readiness before saving a live key.');
        $verified=checkMerchantConnection($key,$secret);
        $lock=$conn->query("SELECT GET_LOCK('omg_payment_config',10) ok")->fetch_assoc();
        if((int)$lock['ok']!==1)throw new RuntimeException('Checkout is busy. Try again shortly.');
        try {
            $latest=savedPaymentConfig();
            if($latest && ($latest['key']!==PAYMONGO_SECRET_KEY || $latest['webhook']!==PAYMONGO_WEBHOOK_SECRET))throw new RuntimeException('Settings changed in another session. Reload before saving.');
            if($key!==PAYMONGO_SECRET_KEY || $secret!==PAYMONGO_WEBHOOK_SECRET){
                $pending=count(omgOpenCheckouts($conn));
                if($pending>0)throw new RuntimeException('Unresolved online checkouts exist. Reconcile them with PayMongo before changing merchant credentials or mode. Do not delete payment records to bypass this check.');
            }
            audit($conn,'payment_configuration_change_requested','settings',null,['mode'=>str_starts_with($key,'sk_live_')?'live':'test','enabled'=>$enabled]);
            savePaymentConfig(['key'=>$key,'webhook'=>$secret,'methods'=>implode(',',$methods),'enabled'=>$enabled]);
            setSetting($conn,'payment_connection_check',json_encode($verified),$id);
        } finally {$conn->query("SELECT RELEASE_LOCK('omg_payment_config')");}
        $_SESSION['payment_notice']='Connected successfully. Verified payment settings saved. Payout destination and live readiness must still be confirmed in PayMongo.';
    }else throw new RuntimeException('Invalid action.');
    redirectTo('payment-settings.php');
 }catch(Throwable $e){$error=$e instanceof RuntimeException?$e->getMessage():'Settings could not be saved. Contact the administrator.';}
}
$check=json_decode(getSetting($conn,'payment_connection_check','{}'),true)?:[];
$matches=isset($check['fingerprint']) && hash_equals($check['fingerprint'],paymentConfigFingerprint(PAYMONGO_SECRET_KEY,PAYMONGO_WEBHOOK_SECRET));
$delivery=json_decode(getSetting($conn,'payment_verified_delivery','{}'),true)?:[];
$delivered=isset($delivery['fingerprint'])&&hash_equals($delivery['fingerprint'],paymentConfigFingerprint(PAYMONGO_SECRET_KEY,PAYMONGO_WEBHOOK_SECRET));
$mode=str_starts_with(PAYMONGO_SECRET_KEY,'sk_live_')?'LIVE — real payments':(str_starts_with(PAYMONGO_SECRET_KEY,'sk_test_')?'TEST — simulated card payments':'Not configured');
$openCheckouts=omgOpenCheckouts($conn);
header('Cache-Control: no-store, private');header('Referrer-Policy: no-referrer');
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Owner Payments | Oh My Gracious</title><link rel="stylesheet" href="css/style.css"></head><body><?php require __DIR__.'/includes/owner-nav.php'; ?><main class="page-wrap narrow"><p><a class="btn secondary" href="qrph-settings.php">Staff-verified QR Ph setup</a></p><h1>Online payment settings</h1><p>Connect the salon owner's PayMongo merchant account. Customer payment methods and the owner's payout destination are separate.</p>
<?php if($message):?><div class="alert success"><?=h($message)?></div><?php endif;?><?php if($error):?><div class="alert error"><?=h($error)?></div><?php endif;?>
<section class="panel"><h2>Connection status</h2><p><strong>Mode:</strong> <?=h($mode)?></p><p><strong>New online checkouts:</strong> <?=paymongoEnabled()?'Enabled':'Disabled'?></p><p><strong>API key:</strong> <?=PAYMONGO_SECRET_KEY!==''?'Stored — hidden':'Not configured'?></p><p><strong>Webhook secret:</strong> <?=PAYMONGO_WEBHOOK_SECRET!==''?'Stored — hidden':'Not configured'?></p><p><strong>Connection check:</strong> <?=$matches?'Verified at '.h($check['checked_at']):'Not verified for the current configuration'?></p><p><strong>Matching paid webhook received:</strong> <?=$delivered?h($delivery['received_at']):'Not yet recorded by Phase 3'?></p><p><strong>Owner payout readiness:</strong> Confirm in PayMongo; this application does not verify bank ownership or settlement.</p><p>Webhook URL: <code style="overflow-wrap:anywhere"><?=h(function_exists('paymentWebhookUrl') ? paymentWebhookUrl() : appUrl('webhooks/paymongo.php'))?></code></p></section>

<section class="panel"><h2>Resolve old test checkouts before switching accounts</h2>
<p>Remaining blockers: <?=count($openCheckouts)?>. Cancelled bookings can still have open online checkout links.</p>
<p>This action uses the CURRENTLY SAVED merchant key to check one session directly with PayMongo. Verified test payments are recorded locally as Paid, or Refund Required for cancelled appointments. Unpaid sessions are closed only when PayMongo confirms expiration. Processing or unknown results remain blocked. No new charges or refunds are made; no booking or payment history is deleted.</p>
<?php if($openCheckouts && str_starts_with(PAYMONGO_SECRET_KEY,'sk_test_')): ?>
<form method="post" class="stack" autocomplete="off"><?=csrfInput()?>
<label>Test booking to resolve<select name="close_booking" required>
<?php foreach($openCheckouts as $row): ?><option value="<?=(int)$row['booking_id']?>">Booking <?=(int)$row['booking_id']?> — <?=h($row['payment_status'])?></option><?php endforeach;?>
</select></label>
<label><input type="checkbox" name="confirm_close" required> Reconcile this test booking: record an existing verified payment, or permanently close its unpaid checkout. I will use a new booking to test the new account.</label>
<label>Current owner password<input type="password" name="password" autocomplete="current-password" required></label>
<label>Fresh authenticator or unused recovery code<input name="code" autocomplete="one-time-code" required></label>
<button class="btn secondary" name="action" value="close_test">Check and resolve selected TEST checkout</button>
</form>
<?php elseif($openCheckouts): ?><p>Live or unconfigured credentials: automatic test closure is unavailable. Reconcile these sessions with their original merchant account.</p>
<?php else: ?><p>No unresolved checkouts remain in this check. You can enter the new credentials below and choose Verify and save settings.</p><?php endif;?>
<p>After closing a checkout, its old payment link cannot be used again. The original booking history remains unchanged.</p>
</section>
<section class="panel"><h2>Verify or update connection</h2><p>Leave secret fields blank to keep current values. Verification makes a read-only PayMongo request and does not charge anyone. Choose only payment methods enabled for the merchant account.</p><form method="post" class="stack" autocomplete="off"><?=csrfInput()?><label>Replacement secret API key<input name="api_key" type="password" autocomplete="new-password" maxlength="255"></label><label>Replacement webhook signing secret<input name="webhook_secret" type="password" autocomplete="new-password" maxlength="255"></label>
<?php foreach(['card'=>'Card','gcash'=>'GCash','paymaya'=>'Maya','qrph'=>'QR Ph'] as $v=>$label):?><label><input type="checkbox" name="methods[]" value="<?=h($v)?>" <?=in_array($v,explode(',',PAYMONGO_PAYMENT_METHODS),true)?'checked':''?>> <?=h($label)?></label><?php endforeach;?>
<label><input type="checkbox" name="enabled" <?=paymongoEnabled()?'checked':''?>> Enable new online checkouts</label><label><input type="checkbox" name="live_confirm"> For LIVE keys: the owner approved this account, payout setup is checked, and the site is ready for an authorized live test.</label><label>Current owner password<input type="password" name="password" autocomplete="current-password" required></label><label>Fresh authenticator or recovery code<input name="code" autocomplete="one-time-code" required></label><button class="btn secondary" name="action" value="verify">Verify current connection</button><button class="btn primary" name="action" value="save">Verify and save settings</button></form><p>Changes are encrypted in private server storage. Existing pending checkouts block credential or mode changes to protect payment reconciliation.</p></section>
<section class="panel"><h2>Where payments go</h2><p>Real payments belong to the merchant account associated with the live key. Configure the owner's wallet and eligible payout destination in PayMongo. This page does not connect PayPal or transfer money.</p><a class="btn secondary" href="https://dashboard.paymongo.com" target="_blank" rel="noopener noreferrer">Open PayMongo dashboard</a><p>Keep testing with test cards. Do not pay a test QR Ph code using a real bank or wallet app.</p></section></main><script src="js/site-ui.js?v=2" defer></script></body></html>

````

## qrph-payment.php

[Open source](../qrph-payment.php)

````php
<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/csrf.php';require_once __DIR__.'/backend/qrph-helper.php';requireLogin();
$id=(int)($_GET['id']??0);$b=facultyQuery($conn,'SELECT * FROM bookings WHERE id=?',[$id])[0]??null;
if(!$b||(!isRegularAdmin()&&!isSuperAdmin()&&(int)$b['user_id']!==(int)$_SESSION['user_id'])){http_response_code(404);exit('Booking not found.');}
$p=facultyQuery($conn,'SELECT * FROM payments WHERE booking_id=?',[$id])[0]??null;
$c=qrphLatestClaim($conn,$id);$enabled=qrphEnabled($conn);$eligible=$enabled&&$p&&qrphEligible($b,$p)&&isCustomer();$due=0;
try{if($eligible)$due=qrphDue($conn,$b,$p);}catch(DomainException $e){$eligible=false;}
$qr=$enabled?facultyQuery($conn,'SELECT sha256 FROM payment_qr_code WHERE id=1')[0]:null;
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>QR Ph payment | Oh My Gracious</title><link rel="stylesheet" href="css/style.css"></head><body><main class="page-wrap narrow"><a href="booking-history.php">Back to Booking History</a><section class="panel"><h1>QR Ph payment</h1><p>Booking #<?=$id?> · <?=h($b['service_type'])?></p><p>Your payment is confirmed only after staff check the salon's receiving account, usually within one office day. A submitted reference is not proof of payment.</p>
<?php if($c):?><div class="alert info"><strong><?=h(['submitted'=>'Waiting for staff verification','confirmed'=>'Payment verified by staff','rejected'=>'Payment not found — see staff note','reversed'=>'Payment confirmation reversed'][$c['status']])?></strong><p>Reported amount: ₱<?=number_format((int)$c['amount_cents']/100,2)?> · Reference: <?=h($c['reference_number'])?></p><?php if($c['review_note']):?><p>Staff note: <?=h($c['review_note'])?></p><?php endif;?><?php if($c['reversal_note']):?><p>Reversal note: <?=h($c['reversal_note'])?></p><?php endif;?><?php if($c['status']==='confirmed'&&$p['status']==='Paid'):?><a class="btn primary" href="receipt.php?id=<?=$id?>">View Receipt</a><?php endif;?></div><?php endif;?>
<?php if($eligible&&(!$c||in_array($c['status'],['rejected','reversed'],true))):?><button class="btn primary" type="button" id="openQr">Pay Online</button><dialog id="qrPaymentDialog" aria-labelledby="qrTitle"><h2 id="qrTitle">Pay ₱<?=number_format($due/100,2)?> with QR Ph</h2><p>Amount due now. Any remaining service balance is payable at the salon.</p><img src="backend/qrph-image.php" alt="Salon receiving QR Ph code" style="display:block;width:min(100%,300px);height:auto;margin:auto"><a class="btn secondary" href="backend/qrph-image.php?download=1">Save QR image</a><ol><li>Open GCash, Maya or your banking app. Scan this code or choose Upload QR from gallery. Verify the recipient is the salon's intended account.</li><li>Pay exactly <strong>₱<?=number_format($due/100,2)?></strong>. Save the successful receipt. Do not pay again if you already submitted a payment.</li><li>Enter your app's reference and payment time below. Wait for staff verification.</li></ol><form method="post" action="backend/qrph-claim.php"><?=csrfInput()?><input type="hidden" name="booking_id" value="<?=$id?>"><input type="hidden" name="qr_sha256" value="<?=h($qr['sha256'])?>"><label>Receipt reference<input name="reference_number" minlength="6" maxlength="80" autocomplete="off" required placeholder="6–40 letters/digits; spaces and dashes allowed"></label><label>Payment time shown in your app (Philippine time)<input name="reported_paid_at" type="datetime-local" required></label><p>Submitting this report does not mark the booking paid. Staff may contact you if they cannot match it.</p><div class="button-row"><button class="btn primary" type="submit">I paid — submit for verification</button><button class="btn secondary" type="button" onclick="this.closest('dialog').close()">Close</button></div></form></dialog><script>document.getElementById('openQr').addEventListener('click',()=>document.getElementById('qrPaymentDialog').showModal());</script>
<?php elseif(!$c):?><p>QR payment is available only for an approved, unpaid fixed-price booking after the salon uploads its QR. Contact the salon if you already paid.</p><?php endif;?></section></main><script src="js/site-ui.js?v=2" defer></script></body></html>

````

## qrph-review.php

[Open source](../qrph-review.php)

````php
<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/csrf.php';require_once __DIR__.'/backend/qrph-helper.php';qrphRequireStaff();
$ready=qrphTablesReady($conn);$status=in_array($_GET['status']??'submitted',['submitted','confirmed','rejected','reversed'],true)?($_GET['status']??'submitted'):'submitted';
$page=max(1,(int)($_GET['page']??1));$rows=$ready?facultyQuery($conn,'SELECT c.*,b.full_name,b.status booking_status,b.service_type,b.amount service_total FROM payment_claim c JOIN bookings b ON b.id=c.order_id WHERE c.status=? ORDER BY c.submitted_at DESC,c.id DESC LIMIT 21 OFFSET '.(($page-1)*20),[$status]):[];$more=count($rows)>20;$rows=array_slice($rows,0,20);
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>QR Ph verification queue</title><link rel="stylesheet" href="css/style.css"></head><body><?php if(isSuperAdmin()):require __DIR__.'/includes/owner-nav.php';else:?><header class="navbar"><a href="admin-bookings.php">Appointments</a><a href="admin-dashboard.php">Front Desk</a></header><?php endif;?><main class="page-wrap"><h1>QR Ph payment to check</h1><p>Only confirm a successful credit visible in the salon's receiving account. Never confirm from a customer's screenshot or reference alone.</p><?php if(isset($_GET['saved'])):?><p class="alert success">Review saved.</p><?php endif;?><?php if(!empty($_GET['error'])):?><p class="alert error"><?=h((string)$_GET['error'])?></p><?php endif;?><form class="filter-bar"><label>Claim status<select name="status"><?php foreach(['submitted','confirmed','rejected','reversed'] as $v):?><option value="<?=$v?>" <?=$status===$v?'selected':''?>><?=ucfirst($v)?></option><?php endforeach;?></select></label><button class="btn secondary">View</button></form>
<?php if(!$rows):?><p>No claims in this queue.</p><?php endif;?><?php foreach($rows as $c):?><details class="panel"><summary><strong>Booking #<?=(int)$c['order_id']?> · <?=h($c['full_name'])?> · ₱<?=number_format((int)$c['amount_cents']/100,2)?></strong> <span class="status neutral"><?=h($c['status'])?></span></summary><p><?=h($c['service_type'])?> · Appointment: <?=h($c['booking_status'])?></p><p>Payer reference: <strong><?=h($c['reference_number'])?></strong><br>Reported payment time: <?=h($c['reported_paid_at'])?><br>Report submitted: <?=h($c['submitted_at'])?></p><ol><li>Open the business's PayMongo Payments dashboard, or receiving provider's authenticated transaction history. An official receiving SMS can help locate the transaction.</li><li>Match the <strong>exact amount and payment time</strong>. The payer's app reference may differ from PayMongo's Ref Num. If multiple transactions match, investigate before confirming.</li><li>Verify successful receipt, then copy the receiving payment ID/Ref Num into both the transaction field and note. Record the amount/time checked. Do not use an unverified customer screenshot as proof.</li></ol>
<?php if($c['review_note']):?><p>Review: <?=h($c['review_note'])?> · Provider ID: <?=h($c['provider_reference']??'')?></p><?php endif;?><?php if($c['reversal_note']):?><p>Reversal: <?=h($c['reversal_note'])?></p><?php endif;?>
<?php if(in_array($c['status'],['submitted','confirmed'],true)):?><form method="post" action="backend/qrph-review.php" class="qr-review-form"><?=csrfInput()?><input type="hidden" name="claim_id" value="<?=(int)$c['id']?>"><?php if($c['status']==='submitted'):?><label>Receiving payment ID / Ref Num (required to confirm)<input name="provider_reference" maxlength="120" autocomplete="off"></label><?php endif;?><label><?= $c['status']==='confirmed'?'Reason for reversal and refund/mistake details':'Verification or rejection note (include receiving payment ID when confirming)'?><textarea name="note" minlength="5" maxlength="500" required></textarea></label><div class="button-row"><?php if($c['status']==='submitted'):?><button class="btn primary" name="action" value="confirm">Confirm payment</button><button class="btn danger" name="action" value="reject">Not found — reject</button><?php else:?><p>Reversal changes the booking to unpaid. It does not send a refund. Complete any actual refund through the provider and record its reference in the note. A collected salon balance must be reconciled first.</p><button class="btn danger" name="action" value="reverse">Reverse confirmation</button><?php endif;?></div></form><?php endif;?></details><?php endforeach;?>
<nav class="button-row"><?php if($page>1):?><a href="?<?=h(http_build_query(['status'=>$status,'page'=>$page-1]))?>">Previous</a><?php endif;?><?php if($more):?><a href="?<?=h(http_build_query(['status'=>$status,'page'=>$page+1]))?>">Next</a><?php endif;?></nav></main><script>document.querySelectorAll('.qr-review-form').forEach(f=>f.addEventListener('submit',e=>{const action=e.submitter?.value;if(!action||!confirm(action==='confirm'?'Confirm you verified this exact payment in the receiving account?':action==='reverse'?'Reverse this confirmation and mark the payment unpaid? This does not issue a refund.':'Reject this report and show your note to the customer?'))e.preventDefault();}));</script><script src="js/site-ui.js?v=2" defer></script></body></html>

````

## qrph-settings.php

[Open source](../qrph-settings.php)

````php
<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/csrf.php';require_once __DIR__.'/backend/qrph-helper.php';requireSuperAdmin();$ready=qrphTablesReady($conn);$enabled=qrphEnabled($conn);
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>QR Ph setup</title><link rel="stylesheet" href="css/style.css"></head><body><?php require __DIR__.'/includes/owner-nav.php';?><main class="page-wrap narrow"><h1>Staff-verified QR Ph</h1><p>Upload the salon's receiving QR from its provider. Staff must verify incoming transactions manually. This does not enable PayMongo API checkout.</p><?php if(isset($_GET['saved'])):?><p class="alert success">QR saved. Eligible customers can now submit payment reports.</p><?php endif;?><?php if(!empty($_GET['error'])):?><p class="alert error"><?=h((string)$_GET['error'])?></p><?php endif;?><?php if(!$ready):?><p class="alert warning">Apply the reviewed QR Ph migration before setup.</p><?php else:?><section class="panel"><?php if($enabled):?><img src="backend/qrph-image.php" alt="Current salon QR" style="max-width:300px;width:100%;height:auto"><?php endif;?><form action="backend/qrph-image.php" method="post" enctype="multipart/form-data"><?=csrfInput()?><label>Receiving QR image (PNG, JPEG or WebP, maximum 2 MB)<input type="file" name="qr_image" accept="image/png,image/jpeg,image/webp" required></label><p>Verify the displayed recipient using another phone before sharing it. Replacing the QR does not remove earlier payment claims. Keep access to the previous receiving account to verify those claims.</p><button class="btn primary">Upload / replace QR</button></form></section><?php endif;?><a class="btn secondary" href="qrph-review.php">Open verification queue</a></main><script src="js/site-ui.js?v=2" defer></script></body></html>

````

## receipt.php

[Open source](../receipt.php)

````php
<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/db.php';require_once __DIR__.'/backend/faculty.php';requireLogin();$id=(int)($_GET['id']??0);if($id<=0)redirectTo(roleRedirect((string)$_SESSION['role']));
if(isCustomer()){$s=$conn->prepare("SELECT b.*,p.method,p.status payment_record_status,p.reference_number,p.paid_at,p.amount collected_amount,p.gateway,p.verified_by FROM bookings b JOIN payments p ON p.booking_id=b.id WHERE b.id=? AND b.user_id=? AND p.status='Paid' LIMIT 1");$uid=(int)$_SESSION['user_id'];$s->bind_param('ii',$id,$uid);}elseif(isRegularAdmin()||isSuperAdmin()){$s=$conn->prepare("SELECT b.*,p.method,p.status payment_record_status,p.reference_number,p.paid_at,p.amount collected_amount,p.gateway,p.verified_by FROM bookings b JOIN payments p ON p.booking_id=b.id WHERE b.id=? AND p.status='Paid' LIMIT 1");$s->bind_param('i',$id);}else exit('Access denied.');$s->execute();$b=$s->get_result()->fetch_assoc();if(!$b)exit('Paid receipt not found.');$items=$conn->prepare('SELECT service_name,unit_price,quantity,line_total,duration_minutes FROM booking_items WHERE booking_id=? ORDER BY id');$items->bind_param('i',$id);$items->execute();$rows=$items->get_result();
require_once __DIR__.'/backend/payment-integrity.php';
$proof=['booking_id'=>$id,'status'=>$b['payment_record_status'],'amount'=>$b['collected_amount'],'gateway'=>$b['gateway'],'method'=>$b['method'],'verified_by'=>$b['verified_by'],'reference_number'=>$b['reference_number']];
if(!paymentIsVerified($conn,$proof,true)){http_response_code(409);exit('Verified payment evidence is required for this receipt. Please contact the salon.');}
$terms=bookingTerms($conn,$id);$balancePaid=(int)($terms['balance_paid_cents']??0)/100;$paid=(float)$b['collected_amount']+$balancePaid;$remaining=max(0,(float)$b['amount']-$paid);$mode=$terms['payment_mode']??($b['gateway']==='manual'?'live':'unknown');
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Receipt #<?= (int)$id?> | Oh My Gracious</title><link rel="stylesheet" href="css/style.css"><style>@media print{.no-print{display:none!important}.receipt{box-shadow:none;border:0}.navbar{display:none}body{background:#fff}}</style></head><body><header class="navbar no-print"><div class="logo"><img src="assets/oh-my-gracious-logo.png" class="salon-logo-image" alt="" loading="eager"><span class="salon-brand-title">Oh My Gracious</span></div><nav><a href="javascript:history.back()">Back</a><button class="btn primary small" onclick="print()">Print Receipt</button></nav></header><main class="page-wrap narrow"><section class="panel receipt"><div class="section-heading"><div><p class="eyebrow">PAYMENT RECEIPT</p><div class="receipt-salon-brand"><img src="assets/oh-my-gracious-logo.png" alt="Oh My Gracious salon logo"><h1>Oh My Gracious</h1></div><p>Receipt #<?= (int)$id?></p></div><div><strong><?= $remaining>0?'DEPOSIT PAID':'PAID' ?></strong><br><small><?=h($b['paid_at']?:$b['completed_at']?:$b['created_at'])?></small></div></div><?php if($mode!=='live'):?><p class="alert warning"><?= $mode==='test'?'TEST PAYMENT — no real funds collected.':'Historical payment mode not classified. Verify with the owner.' ?></p><?php endif;?><p>Service total: ₱<?=number_format((float)$b['amount'],2)?> · Initial payment: ₱<?=number_format((float)$b['collected_amount'],2)?> · Balance paid: ₱<?=number_format($balancePaid,2)?> · Remaining: ₱<?=number_format($remaining,2)?></p><?php if($balancePaid>0):?><p>Balance received at salon: <?=h($terms['balance_paid_at'])?></p><?php endif;?><hr><div class="form-grid two"><p><strong>Customer</strong><br><?=h($b['full_name'])?><br><?=h($b['email'])?></p><p><strong>Appointment</strong><br><?=h(date('M j, Y',strtotime($b['booking_date'])))?><br><?=h(date('g:i A',strtotime($b['booking_time'])))?></p></div><div class="table-scroll"><table><thead><tr><th>Service</th><th>Qty</th><th>Duration</th><th>Amount</th></tr></thead><tbody><?php while($i=$rows->fetch_assoc()):?><tr><td><?=h($i['service_name'])?></td><td><?= (int)$i['quantity']?></td><td><?= (int)$i['duration_minutes']>0?(int)$i['duration_minutes'].' min':'Varies'?></td><td>₱<?=number_format((float)$i['line_total'],2)?></td></tr><?php endwhile;?></tbody></table></div><div class="booking-summary" style="margin-top:18px"><div><span>Payment Method</span><strong><?=h($b['method'])?></strong></div><div><span>Total Paid</span><strong>₱<?=number_format($paid,2)?></strong></div></div><?php if($b['reference_number']):?><p><strong><?=($b['method']==='GCash'?'GCash via PayMongo payment reference':'Payment reference')?>:</strong> <?=h($b['reference_number'])?></p><?php endif;?><p class="field-help">For GCash transactions this is the verified PayMongo payment identifier, not necessarily the reference displayed inside the GCash app. Use it when contacting salon support. Online payments are normally non-refundable for customer-initiated cancellations, except as required by law.</p><p class="field-help">This system-generated receipt records payment captured by Oh My Gracious.</p></section></main><script src="js/site-ui.js?v=2" defer></script></body></html>

````

## supabase/migrations/20261202150207_staff_verified_qrph.sql

[Open source](../supabase/migrations/20261202150207_staff_verified_qrph.sql)

````sql
-- Additive migration for the existing private salon schema. No existing payment is changed.
BEGIN;
SET LOCAL search_path TO omg_staging, pg_catalog;
CREATE TABLE IF NOT EXISTS payment_qr_code (
 id smallint PRIMARY KEY CHECK(id=1),
 mime text NOT NULL CHECK(mime IN ('image/png','image/jpeg','image/webp')),
 image_bytes bytea NOT NULL CHECK(octet_length(image_bytes) BETWEEN 1 AND 2097152),
 sha256 text NOT NULL CHECK(sha256 ~ '^[a-f0-9]{64}$'),
 updated_by integer NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
 updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE IF NOT EXISTS payment_claim (
 id bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
 order_id integer NOT NULL REFERENCES bookings(id) ON DELETE RESTRICT,
 reference_number text NOT NULL CHECK(reference_number ~ '^[A-Z0-9]{6,40}$'),
 amount_cents bigint NOT NULL CHECK(amount_cents>0),
 submitted_by integer NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
 submitted_at timestamptz NOT NULL DEFAULT now(),
 reported_paid_at timestamptz NOT NULL,
 qr_sha256 text NOT NULL CHECK(qr_sha256 ~ '^[a-f0-9]{64}$'),
 status text NOT NULL DEFAULT 'submitted' CHECK(status IN ('submitted','confirmed','rejected','reversed')),
 reviewed_by integer REFERENCES users(id) ON DELETE RESTRICT,
 reviewed_role text CHECK(reviewed_role IN ('admin','super_admin')),
 reviewed_at timestamptz,
 review_note text,
 provider_reference text CHECK(provider_reference ~ '^[A-Z0-9]{5,100}$'),
 reversed_by integer REFERENCES users(id) ON DELETE RESTRICT,
 reversed_at timestamptz,
 reversal_note text,
 CHECK((status='submitted' AND reviewed_by IS NULL AND reviewed_role IS NULL AND reviewed_at IS NULL AND review_note IS NULL AND provider_reference IS NULL)
    OR(status<>'submitted' AND reviewed_by IS NOT NULL AND reviewed_role IS NOT NULL AND reviewed_at IS NOT NULL AND review_note IS NOT NULL AND char_length(btrim(review_note)) BETWEEN 5 AND 500)),
 CHECK(status NOT IN ('confirmed','reversed') OR provider_reference IS NOT NULL),
 CHECK((status='reversed' AND reversed_by IS NOT NULL AND reversed_at IS NOT NULL AND reversal_note IS NOT NULL AND char_length(btrim(reversal_note)) BETWEEN 5 AND 500)
    OR(status<>'reversed' AND reversed_by IS NULL AND reversed_at IS NULL AND reversal_note IS NULL))
);
CREATE UNIQUE INDEX IF NOT EXISTS payment_claim_one_submitted ON payment_claim(order_id) WHERE status='submitted';
CREATE UNIQUE INDEX IF NOT EXISTS payment_claim_reference_once ON payment_claim(reference_number) WHERE status IN ('confirmed','reversed');
CREATE UNIQUE INDEX IF NOT EXISTS payment_claim_provider_once ON payment_claim(provider_reference) WHERE status IN ('confirmed','reversed');
CREATE INDEX IF NOT EXISTS payment_claim_order_history ON payment_claim(order_id,submitted_at DESC,id DESC);
CREATE INDEX IF NOT EXISTS payment_claim_queue ON payment_claim(status,submitted_at);
CREATE OR REPLACE FUNCTION qrph_claim_guard() RETURNS trigger LANGUAGE plpgsql SET search_path=omg_staging,pg_catalog AS $$
DECLARE b record; p record; actor record; expected bigint;
BEGIN
 IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Payment claims cannot be deleted'; END IF;
 SELECT * INTO b FROM bookings WHERE id=NEW.order_id FOR UPDATE;
 SELECT * INTO p FROM payments WHERE booking_id=NEW.order_id FOR UPDATE;
 IF b.id IS NULL OR p.id IS NULL THEN RAISE EXCEPTION 'Booking/payment not found'; END IF;
 SELECT COALESCE((SELECT deposit_centavos FROM faculty_booking_terms WHERE booking_id=b.id),round(b.amount*100)::bigint) INTO expected;
 IF TG_OP='INSERT' THEN
  IF NEW.status<>'submitted' THEN RAISE EXCEPTION 'New claim must be submitted'; END IF;
  IF b.user_id<>NEW.submitted_by OR NOT EXISTS(SELECT 1 FROM users WHERE id=NEW.submitted_by AND role='user' AND account_status='active') THEN RAISE EXCEPTION 'Claim ownership denied'; END IF;
  IF NOT EXISTS(SELECT 1 FROM payment_qr_code WHERE id=1 AND sha256=NEW.qr_sha256) THEN RAISE EXCEPTION 'QR configuration changed'; END IF;
  IF NEW.reported_paid_at>now()+interval '5 minutes' THEN RAISE EXCEPTION 'Payment time is in the future'; END IF;
  NEW.submitted_at=clock_timestamp();
  IF (SELECT count(*) FROM payment_claim WHERE order_id=NEW.order_id AND submitted_at>=now()-interval '24 hours')>=5 THEN RAISE EXCEPTION 'Claim limit reached'; END IF;
 ELSE
  IF ROW(NEW.id,NEW.order_id,NEW.reference_number,NEW.amount_cents,NEW.submitted_by,NEW.submitted_at,NEW.reported_paid_at,NEW.qr_sha256)
     IS DISTINCT FROM ROW(OLD.id,OLD.order_id,OLD.reference_number,OLD.amount_cents,OLD.submitted_by,OLD.submitted_at,OLD.reported_paid_at,OLD.qr_sha256) THEN RAISE EXCEPTION 'Claim core fields are immutable'; END IF;
  IF NOT ((OLD.status='submitted' AND NEW.status IN ('confirmed','rejected')) OR(OLD.status='confirmed' AND NEW.status='reversed')) THEN RAISE EXCEPTION 'Invalid claim transition'; END IF;
  IF NEW.status='reversed' THEN
   IF ROW(NEW.reviewed_by,NEW.reviewed_role,NEW.reviewed_at,NEW.review_note,NEW.provider_reference) IS DISTINCT FROM ROW(OLD.reviewed_by,OLD.reviewed_role,OLD.reviewed_at,OLD.review_note,OLD.provider_reference) THEN RAISE EXCEPTION 'Original review is immutable'; END IF;
   SELECT * INTO actor FROM users WHERE id=NEW.reversed_by;
   NEW.reversed_at=clock_timestamp();
  ELSE
   SELECT * INTO actor FROM users WHERE id=NEW.reviewed_by;
   IF NEW.reviewed_role IS DISTINCT FROM actor.role THEN RAISE EXCEPTION 'Reviewer role mismatch'; END IF;
   NEW.reviewed_at=clock_timestamp();
  END IF;
  IF actor.id IS NULL OR actor.role NOT IN ('admin','super_admin') OR actor.account_status<>'active' THEN RAISE EXCEPTION 'Only active salon staff may review'; END IF;
 END IF;
 -- Every action rechecks the current fee; changed fees require reconciliation first.
 IF (NEW.amount_cents<>expected OR round(p.amount*100)::bigint<>expected OR
    EXISTS(SELECT 1 FROM faculty_booking_terms WHERE booking_id=b.id AND total_centavos<>round(b.amount*100)::bigint)) THEN RAISE EXCEPTION 'Current fee differs from claim'; END IF;
 IF NEW.status IN ('submitted','confirmed') AND (b.status<>'Approved' OR b.amount_is_estimate<>0 OR p.status<>'To Pay' OR p.gateway NOT IN ('manual','qrph_staff')) THEN RAISE EXCEPTION 'Booking not eligible for QR payment'; END IF;
 IF NEW.status='reversed' AND (p.status<>'Paid' OR p.method<>'QRPH_VERIFIED' OR p.gateway<>'qrph_staff' OR p.reference_number<>NEW.provider_reference OR EXISTS(SELECT 1 FROM faculty_booking_terms WHERE booking_id=b.id AND balance_paid_cents>0)) THEN RAISE EXCEPTION 'Reconcile current payment/balance before reversal'; END IF;
 RETURN NEW;
END $$;
REVOKE ALL ON FUNCTION qrph_claim_guard() FROM PUBLIC,anon,authenticated;
DROP TRIGGER IF EXISTS qrph_claim_guard_trigger ON payment_claim;
CREATE TRIGGER qrph_claim_guard_trigger BEFORE INSERT OR UPDATE OR DELETE ON payment_claim FOR EACH ROW EXECUTE FUNCTION qrph_claim_guard();
ALTER TABLE payment_claim ENABLE ROW LEVEL SECURITY;
ALTER TABLE payment_qr_code ENABLE ROW LEVEL SECURITY;
REVOKE ALL ON payment_claim,payment_qr_code FROM PUBLIC,anon,authenticated;
REVOKE ALL ON SEQUENCE payment_claim_id_seq FROM PUBLIC,anon,authenticated;
COMMIT;
-- Rollback: deploy the prior UI while retaining these audit tables and trigger.
-- Do not drop claims or reuse reversed references. Reconcile submitted claims first.

````

## tests/qrph-db.cjs

[Open source](../tests/qrph-db.cjs)

````javascript
// Isolated PostgreSQL engine only. Never connects to Supabase or a live database.
const {PGlite}=require('@electric-sql/pglite');
const fs=require('fs'),path=require('path'),assert=require('node:assert/strict');
(async()=>{
 const db=new PGlite();let checks=0;
 const ok=(v)=>{assert(v);checks++};
 async function reject(sql){let denied=false;try{await db.exec(sql)}catch{denied=true}ok(denied)}
 await db.exec(`CREATE ROLE anon;CREATE ROLE authenticated;CREATE SCHEMA omg_staging;SET search_path=omg_staging,pg_catalog;
 CREATE TABLE users(id integer PRIMARY KEY,role text,account_status text);
 CREATE TABLE bookings(id integer PRIMARY KEY,user_id integer REFERENCES users(id),status text,amount numeric,amount_is_estimate integer);
 CREATE TABLE payments(id integer PRIMARY KEY,booking_id integer UNIQUE REFERENCES bookings(id),status text,method text,gateway text,amount numeric,reference_number text);
 CREATE TABLE faculty_booking_terms(booking_id integer PRIMARY KEY,total_centavos bigint,deposit_centavos bigint,balance_paid_cents bigint DEFAULT 0);
 INSERT INTO users VALUES(1,'user','active'),(2,'admin','active'),(3,'super_admin','active'),(4,'admin','suspended');
 INSERT INTO bookings SELECT n,1,'Approved',1,0 FROM generate_series(1,12) n;
 INSERT INTO payments SELECT n,n,'To Pay','Cash','manual',1,NULL FROM generate_series(1,12) n;`);
 const sql=fs.readFileSync(path.join(__dirname,'../supabase/migrations/20261202150207_staff_verified_qrph.sql'),'utf8');
 await db.exec(sql);await db.exec(sql);checks+=2;
 await db.exec("INSERT INTO payment_qr_code VALUES(1,'image/png',decode('89504e470d0a1a0a','hex'),repeat('a',64),3,now())");
 const claim=(id,ref)=>`INSERT INTO payment_claim(order_id,reference_number,amount_cents,submitted_by,reported_paid_at,qr_sha256) VALUES(${id},'${ref}',100,1,now(),repeat('a',64))`;
 const confirm=(id,provider)=>`UPDATE payment_claim SET status='confirmed',reviewed_by=2,reviewed_role='admin',reviewed_at=now(),review_note='Matched exact amount and time: ${provider}',provider_reference='${provider}' WHERE order_id=${id} AND status='submitted'`;
 await reject("INSERT INTO payment_claim(order_id,reference_number,amount_cents,submitted_by,reported_paid_at,qr_sha256) VALUES(8,'BADAMOUNT',0,1,now(),repeat('a',64))");
 await reject("INSERT INTO payment_claim(order_id,reference_number,amount_cents,submitted_by,reported_paid_at,qr_sha256) VALUES(8,'BADOWNER',100,2,now(),repeat('a',64))");
 await reject("INSERT INTO payment_claim(order_id,reference_number,amount_cents,submitted_by,reported_paid_at,qr_sha256) VALUES(8,'BADTIME1',100,1,now()+interval '1 day',repeat('a',64))");
 await db.exec(claim(1,'PAYER123'));ok((await db.query('SELECT status FROM payments WHERE booking_id=1')).rows[0].status==='To Pay');
 await reject(claim(1,'OTHER123'));
 await reject("UPDATE payment_claim SET reference_number='EDIT123' WHERE order_id=1");
 await reject("UPDATE payment_claim SET amount_cents=101 WHERE order_id=1");
 await reject('DELETE FROM payment_claim WHERE order_id=1');
 await reject("UPDATE payment_claim SET status='reversed' WHERE order_id=1");
 await reject("UPDATE payment_claim SET status='confirmed' WHERE order_id=1");
 await reject("UPDATE payment_claim SET status='confirmed',reviewed_by=1,reviewed_role='admin',reviewed_at=now(),review_note='Bad reviewer',provider_reference='BAD123' WHERE order_id=1");
 await reject("UPDATE payment_claim SET status='confirmed',reviewed_by=4,reviewed_role='admin',reviewed_at=now(),review_note='Suspended actor',provider_reference='BAD123' WHERE order_id=1");
 await reject("UPDATE payment_claim SET status='confirmed',reviewed_by=2,reviewed_role='admin',reviewed_at=now(),review_note=NULL,provider_reference='BAD123' WHERE order_id=1");
 await db.exec(confirm(1,'RECEIVED123'));
 await reject("UPDATE payment_claim SET review_note='Tampered review' WHERE order_id=1");
 await db.exec(claim(2,'PAYER123'));await reject(confirm(2,'RECEIVED456'));
 await db.exec(claim(3,'DIFFERENT123'));await reject(confirm(3,'RECEIVED123'));
 await db.exec("UPDATE payments SET status='Paid',gateway='qrph_staff',method='QRPH_VERIFIED',reference_number='RECEIVED123' WHERE booking_id=1");
 await db.exec("UPDATE payment_claim SET status='reversed',reversed_by=3,reversed_at=now(),reversal_note='Refunded through provider: refund123' WHERE order_id=1");
 await reject(confirm(2,'RECEIVED456'));await reject(confirm(3,'RECEIVED123'));
 await reject("UPDATE payment_claim SET status='confirmed' WHERE order_id=1");
 await db.exec(claim(4,'REJECT123'));
 await db.exec("UPDATE payment_claim SET status='rejected',reviewed_by=2,reviewed_role='admin',reviewed_at=now(),review_note='No matching receipt found' WHERE order_id=4");
 await db.exec(claim(4,'RETRY123'));checks++;
 for(let i=0;i<5;i++){await db.exec(claim(5,'RATE000'+i));await db.exec("UPDATE payment_claim SET status='rejected',reviewed_by=2,reviewed_role='admin',reviewed_at=now(),review_note='Not found in dashboard' WHERE order_id=5 AND status='submitted'");}
 await reject(claim(5,'RATE006'));
 await db.exec("UPDATE bookings SET status='Pending' WHERE id=6");await reject(claim(6,'PENDING123'));
 await db.exec(claim(7,'CHANGED123'));await db.exec('UPDATE bookings SET amount=2 WHERE id=7');await reject(confirm(7,'CHANGEDPAY123'));
 await reject("INSERT INTO payment_qr_code VALUES(2,'image/png',decode('ff','hex'),repeat('a',64),3,now())");
 await reject("UPDATE payment_qr_code SET image_bytes=decode(repeat('00',2097153),'hex') WHERE id=1");
 const r=await db.query("SELECT relrowsecurity FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname='omg_staging' AND relname IN ('payment_claim','payment_qr_code')");ok(r.rows.length===2&&r.rows.every(x=>x.relrowsecurity));
 await db.exec('SET ROLE anon');await reject('SELECT * FROM omg_staging.payment_claim');await reject('SELECT * FROM omg_staging.payment_qr_code');await db.exec('RESET ROLE');
 await db.close();console.log(`PASS: ${checks} isolated PostgreSQL migration/integrity checks`);
})().catch(e=>{console.error(e);process.exit(1)});

````

## tests/qrph-rules.php

[Open source](../tests/qrph-rules.php)

````php
<?php
declare(strict_types=1);
require_once __DIR__.'/../backend/qrph-rules.php';
$n=0;function checkQr(bool $ok,string $label): void {global $n;$n++;if(!$ok)throw new RuntimeException($label);}
checkQr(qrphReference(' ab-12 34 cd ')==='AB1234CD','reference normalization');
foreach(['abc','ab_12345','１２３４５６',str_repeat('A',41)] as $bad){$denied=false;try{qrphReference($bad);}catch(DomainException){$denied=true;}checkQr($denied,'bad reference');}
checkQr(qrphImageMime("\x89PNG\r\n\x1a\n".str_repeat('x',8))==='image/png','PNG signature');
checkQr(qrphImageMime("\xff\xd8\xff".str_repeat('x',12))==='image/jpeg','JPEG signature');
checkQr(qrphImageMime('RIFFxxxxWEBPxxxx')==='image/webp','WebP signature');
foreach(['<svg>'.str_repeat('x',20),str_repeat('x',2097153),'image.png'] as $bad){$denied=false;try{qrphImageMime($bad);}catch(DomainException){$denied=true;}checkQr($denied,'image rejected');}
checkQr(!qrphMayReview('user','submitted','confirm'),'customer cannot confirm');
checkQr(qrphMayReview('admin','submitted','confirm'),'staff confirm');
checkQr(qrphProviderReference('pay_AbCd123')==='PAYABCD123','provider ID canonicalization');
checkQr(qrphMayReview('super_admin','submitted','reject'),'owner reject');
checkQr(qrphMayReview('admin','confirmed','reverse'),'staff reverse');
checkQr(!qrphMayReview('admin','rejected','confirm'),'rejected terminal');
checkQr(!qrphMayReview('admin','reversed','confirm'),'reversed terminal');
checkQr(!qrphMayReview('admin','submitted','reverse'),'no skipped transition');
checkQr(qrphPaymentStatus('submit')==='To Pay','claim never paid');
checkQr(qrphPaymentStatus('reject')==='To Pay','reject never paid');
checkQr(qrphPaymentStatus('confirm')==='Paid','confirm paid');
checkQr(qrphPaymentStatus('reverse')==='To Pay','reverse unpaid');
checkQr(qrphNote(' Found payment ID 12345 ')==='Found payment ID 12345','note trimmed');
$claimCode=file_get_contents(__DIR__.'/../backend/qrph-claim.php');
checkQr(!preg_match('/UPDATE\s+(payments|bookings)/i',$claimCode),'customer endpoint cannot set financial status');
checkQr(str_contains($claimCode,'requireCustomer();qrphRequirePost();'),'customer endpoint guards');
$reviewCode=file_get_contents(__DIR__.'/../backend/qrph-review.php');
checkQr(str_contains($reviewCode,'qrphRequireStaff();qrphRequirePost();'),'review endpoint staff and CSRF guards');
require_once __DIR__.'/../backend/payment-integrity.php';
checkQr(paymentIsVerified(null,['booking_id'=>1,'status'=>'Paid','gateway'=>'manual','method'=>'Cash','verified_by'=>2]),'staff-recorded cash trusted');
checkQr(!paymentIsVerified(null,['booking_id'=>1,'status'=>'Paid','gateway'=>'manual','method'=>'Cash','verified_by'=>null]),'unverified cash refused');
checkQr(!paymentIsVerified(null,['booking_id'=>1,'status'=>'Paid','gateway'=>'manual','method'=>'QRPH_REVERSED','verified_by'=>2]),'reversed method refused');
checkQr(!paymentIsVerified(null,['booking_id'=>1,'status'=>'To Pay','gateway'=>'qrph_staff','method'=>'QRPH_VERIFIED']),'submitted report not paid');
echo "PASS: $n QR Ph rules\n";

````
