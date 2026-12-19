<?php

declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/authorization.php';require_once __DIR__ . '/csrf.php';requireCustomer();verifyCsrf();
$userId=(int)$_SESSION['user_id'];$current=(string)($_POST['current_password']??'');$new=(string)($_POST['new_password']??'');$confirm=(string)($_POST['confirm_password']??'');
require_once __DIR__ . '/password-rules.php';
if($new!==$confirm)redirectTo('account.php?error='.urlencode('The new passwords do not match.'));
if(!passwordMeetsRules($new,OMG_PASSWORD_MIN_CUSTOMER))redirectTo('account.php?error='.urlencode(passwordRulesSentence(OMG_PASSWORD_MIN_CUSTOMER)));
try{confirmPassword($conn,$userId,$current);}catch(Throwable $e){redirectTo('account.php?error='.urlencode('Current password confirmation failed or was rate limited.'));}
$s=$conn->prepare('SELECT password_hash,email FROM users WHERE id=?');$s->bind_param('i',$userId);$s->execute();$u=$s->get_result()->fetch_assoc();if(!$u||empty($u['password_hash'])||!password_verify($current,$u['password_hash']))redirectTo('account.php?error='.urlencode('Current password is incorrect.'));
// When texting is on, a code sent to the verified mobile number is also required.
require_once __DIR__ . '/sms.php';
if(phoneVerificationRequired($conn)){
    $pv=$conn->prepare('SELECT phone_verified_at FROM users WHERE id=?');$pv->bind_param('i',$userId);$pv->execute();
    if(empty($pv->get_result()->fetch_assoc()['phone_verified_at']))redirectTo('account.php?error='.urlencode('Verify your mobile number first, then change your password.').'#password');
    try{verifyPhoneCode($conn,$userId,(string)($_POST['sms_code']??''));}catch(DomainException $e){redirectTo('account.php?error='.urlencode($e->getMessage()).'#password');}
}
$hash=password_hash($new,PASSWORD_DEFAULT);$up=$conn->prepare('UPDATE users SET password_hash=? WHERE id=?');$up->bind_param('si',$hash,$userId);$up->execute();audit($conn,'password_changed','user',$userId);
$ph=$conn->prepare('SELECT phone_number FROM users WHERE id=?');$ph->bind_param('i',$userId);$ph->execute();$num=(string)($ph->get_result()->fetch_assoc()['phone_number']??'');
if($num!=='')sendSms($conn,$num,'Oh My Gracious: your password was just changed. If this was not you, contact the salon right away.','password_changed',$userId,'high');
$em=$conn->prepare('SELECT email,full_name FROM users WHERE id=?');$em->bind_param('i',$userId);$em->execute();$eu=$em->get_result()->fetch_assoc();
if($eu){omgAfterResponse(function()use($eu){require_once __DIR__.'/email-templates.php';emailPasswordChanged((string)$eu['email'],(string)$eu['full_name']);});}
redirectTo('account.php?password=1');
