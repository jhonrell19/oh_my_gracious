<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/db.php';require_once __DIR__.'/backend/csrf.php';require_once __DIR__.'/backend/booking-helper.php';requireSuperAdmin();
$message='';$type='success';
if($_SERVER['REQUEST_METHOD']==='POST'){
    verifyCsrf();$action=(string)($_POST['action']??'settings');
    try{
        if($action==='settings'){
            $settings=[
                'salon_name'=>trim((string)($_POST['salon_name']??'Oh My Gracious')),
                'booking_days_ahead'=>(string)max(1,min(365,(int)($_POST['booking_days_ahead']??90))),
                'default_slot_capacity'=>(string)max(1,min(50,(int)($_POST['default_slot_capacity']??5))),
                'customer_cancel_cutoff_minutes'=>(string)max(0,min(10080,(int)($_POST['customer_cancel_cutoff_minutes']??15))),
            ];
            if($settings['salon_name']==='')$settings['salon_name']='Oh My Gracious';
            foreach($settings as $k=>$v)setSetting($conn,$k,$v,(int)$_SESSION['user_id']);
            $newDefault=(int)$settings['default_slot_capacity'];
            $u=$conn->prepare('UPDATE booking_time_slots SET default_capacity=?');$u->bind_param('i',$newDefault);$u->execute();
            audit($conn,'system_settings_updated','settings',null,array_keys($settings));$message='Salon booking settings updated.';
        }
    }catch(Throwable $e){$message='Settings could not be saved.';$type='error';error_log($e->getMessage());}
}
$salonName=getSetting($conn,'salon_name','Oh My Gracious');$days=getSetting($conn,'booking_days_ahead','90');$defaultCapacity=getSetting($conn,'default_slot_capacity','5');$cancelCutoff=getSetting($conn,'customer_cancel_cutoff_minutes','15');
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Salon Settings | Oh My Gracious</title><link rel="stylesheet" href="css/style.css?v=menu2"><link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head><body>
<?php require __DIR__.'/includes/owner-nav.php'; ?>
<main class="page-wrap narrow"><div class="page-heading"><div><h1>Salon settings</h1><p>The scheduler reserves every consecutive hourly slot needed for service duration. Service bookings cannot cross an inactive or missing hour.</p></div></div>
<?php if($message):?><div class="alert <?=$type?>"><?=h($message)?></div><?php endif;?>
<section class="panel" id="booking-settings"><h2>General Booking Rules</h2><form method="POST" class="form-grid two"><?=csrfInput()?><input type="hidden" name="action" value="settings"><div class="field span-2"><label>Salon Name</label><input name="salon_name" maxlength="120" value="<?=h($salonName)?>"></div><div class="field"><label>Maximum Days Ahead</label><input type="number" min="1" max="365" name="booking_days_ahead" value="<?=h($days)?>"></div><div class="field"><label>Default Customers per Time Slot</label><input type="number" min="1" max="50" name="default_slot_capacity" value="<?=h($defaultCapacity)?>"><small>Front desk can override a specific date/time without changing this default.</small></div><div class="field span-2"><label>Customer Cancellation Cutoff (minutes before appointment)</label><input type="number" min="0" max="10080" name="customer_cancel_cutoff_minutes" value="<?=h($cancelCutoff)?>"><small>Default: 15 minutes before the scheduled start. Customers cannot cancel after the appointment starts, after check-in, or once online payment is initiated. Staff handle exceptional requests. Confirm a late cancellation policy with the owner before introducing fees.</small></div><div class="span-2"><button class="btn primary">Save Settings</button></div></form></section>
<section class="panel"><h2>Fixed Booking Times</h2><p class="muted">Fixed booking times are now managed with your technicians.</p><a class="btn secondary" href="technician-management.php#fixed-booking-times">Open Technicians</a></section>
<section class="panel"><h2>Payment Integration</h2><p>Manage PayMongo connection and verification in the owner payment settings.</p><a class="btn primary" href="payment-settings.php">Open payment settings</a></section>
<section class="panel"><h2>Google Sign-In</h2><p><strong>Status:</strong> <?=GOOGLE_CLIENT_ID!==''?'✅ Configured':'○ Not configured'?></p><p class="muted">The Google Client ID is stored in <code>.env</code>, never in this dashboard or GitHub.</p></section>
<section class="panel"><h2>Administration</h2><div class="button-row"><a href="admin-management.php">Staff accounts</a><a href="audit-logs.php">Activity logs</a><a href="staff-security.php">Account security</a><a href="faculty-settings.php">Scheduling & deposit policy</a></div></section></main><script src="js/site-ui.js?v=3" defer></script></body></html>
