<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/db.php';require_once __DIR__.'/backend/csrf.php';require_once __DIR__.'/backend/sms.php';
requireCustomer();
$uid=(int)$_SESSION['user_id'];
$next=in_array($_GET['next']??$_POST['next']??'',['booking.php','account.php','user-dashboard.php'],true)?(string)($_GET['next']??$_POST['next']):'user-dashboard.php';
$s=$conn->prepare('SELECT phone_number,phone_verified_at FROM users WHERE id=?');$s->bind_param('i',$uid);$s->execute();$u=$s->get_result()->fetch_assoc();
$message='';$error='';$sent=false;
if($_SERVER['REQUEST_METHOD']==='POST'){
    verifyCsrf();
    try{
        if(($_POST['action']??'')==='send'){sendPhoneCode($conn,$uid,(string)$u['phone_number']);$sent=true;$message='Code sent. Check your text messages.';audit($conn,'phone_code_sent','user',$uid);}
        elseif(($_POST['action']??'')==='verify'){verifyPhoneCode($conn,$uid,(string)($_POST['code']??''));audit($conn,'phone_verified','user',$uid);redirectTo($next.(str_contains($next,'?')?'&':'?').'phone_verified=1');}
    }catch(DomainException $e){$error=$e->getMessage();$sent=($_POST['action']??'')==='verify';}
}
$masked=$u['phone_number']?preg_replace('/^(\+63)(\d{3})\d{4}(\d{3})$/','0$2 •••• $3',(string)$u['phone_number']):'';
$pending=!$sent&&$conn->query('SELECT 1')&&(function()use($conn,$uid){$q=$conn->prepare('SELECT expires_at FROM phone_verification_codes WHERE user_id=?');$q->bind_param('i',$uid);$q->execute();$r=$q->get_result()->fetch_assoc();return $r&&strtotime((string)$r['expires_at'])>time();})();
$showCode=$sent||$pending;
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Verify your mobile number | Oh My Gracious</title><link rel="stylesheet" href="css/style.css?v=dash1"><link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head><body>
<?php require __DIR__.'/includes/customer-nav.php';?>
<main class="page-wrap narrow">
<div class="page-heading"><div><h1>Verify your mobile number</h1><p>We text a 6-digit code so the salon can reach you about your appointments.</p></div></div>
<?php if($message):?><div class="alert success" role="status"><?=h($message)?></div><?php endif;?><?php if($error):?><div class="alert error" role="alert"><?=h($error)?></div><?php endif;?>
<?php if(!empty($u['phone_verified_at'])):?>
<section class="panel"><p><?=statusPill('Verified')?> Your number <?=h($masked)?> is verified.</p><a class="btn primary" href="<?=h($next)?>">Continue</a></section>
<?php elseif(!phoneVerificationRequired($conn)):?>
<section class="panel"><p>Text messages are not set up yet, so no verification is needed for now.</p><a class="btn primary" href="<?=h($next)?>">Continue</a></section>
<?php elseif(!$u['phone_number']):?>
<section class="panel"><p>Add your mobile number first.</p><a class="btn primary" href="account.php?complete=1">Go to My account</a></section>
<?php else:?>
<section class="panel account-form">
<p class="phone-line">Number: <strong><?=h($masked)?></strong> <a href="account.php">Change</a></p>
<?php if($showCode):?>
<form method="post" class="verify-code-form"><?=csrfInput()?><input type="hidden" name="action" value="verify"><input type="hidden" name="next" value="<?=h($next)?>">
<div class="field"><label for="smsCode">6-digit code</label><input id="smsCode" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required autofocus class="code-input"></div>
<div class="form-actions"><button class="btn primary">Verify number</button></div></form>
<form method="post" class="resend-form"><?=csrfInput()?><input type="hidden" name="action" value="send"><input type="hidden" name="next" value="<?=h($next)?>"><p class="muted">Didn't get it? Wait a minute, then <button class="link-button">send a new code</button>.</p></form>
<?php else:?>
<form method="post"><?=csrfInput()?><input type="hidden" name="action" value="send"><input type="hidden" name="next" value="<?=h($next)?>"><div class="form-actions"><button class="btn primary">Text me a code</button></div></form>
<?php endif;?>
</section>
<?php endif;?>
</main><script src="js/site-ui.js?v=3" defer></script></body></html>
