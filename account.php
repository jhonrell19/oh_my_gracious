<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/db.php';require_once __DIR__.'/backend/csrf.php';requireCustomer();$uid=(int)$_SESSION['user_id'];$s=$conn->prepare('SELECT u.*,phone_verified_at FROM users u WHERE u.id=?');$s->bind_param('i',$uid);$s->execute();$user=$s->get_result()->fetch_assoc();$ids=$conn->prepare("SELECT provider FROM auth_identities WHERE user_id=? AND provider IN ('password','google') ORDER BY provider");$ids->bind_param('i',$uid);$ids->execute();$providers=array_column($ids->get_result()->fetch_all(MYSQLI_ASSOC),'provider');
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>My Account | Oh My Gracious</title><link rel="stylesheet" href="css/style.css?v=panel1"><link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head> <body class="account-page"><?php require __DIR__.'/includes/customer-nav.php'; ?><main class="page-wrap narrow">
<div class="page-heading"><div><h1>My account</h1><p>Your contact details and what the salon should know before your visit.</p></div></div>
<?php $missingAllergies=trim((string)$user['allergy_notes'])==='';$missingPhone=empty($user['phone_number']);?>
<?php if(isset($_GET['complete'])&&($missingAllergies||$missingPhone)):?><div class="alert warning">Before booking, add <?=$missingPhone&&$missingAllergies?'your mobile number and any allergies':($missingPhone?'your mobile number':'any allergies (enter N/A if none)')?>.</div><?php endif;?>
<?php if(isset($_GET['phone_verified'])):?><div class="alert success" role="status">Mobile number verified.</div><?php endif;?><?php if(isset($_GET['saved'])):?><div class="alert success" role="status">Details saved.</div><?php endif;?>
<?php if(isset($_GET['password'])):?><div class="alert success" role="status">Password changed.</div><?php endif;?>
<?php if(!empty($_GET['error'])):?><div class="alert error" role="alert"><?=h((string)$_GET['error'])?></div><?php endif;?>
<form action="backend/update-account.php" method="POST" class="panel account-form"><?=csrfInput()?>
<fieldset class="form-section"><legend>Contact details</legend>
<div class="form-grid two">
<?php require_once __DIR__.'/backend/person-rules.php';$np=namePartsOf($user);?><div class="field"><label for="accFirst">First name</label><input id="accFirst" name="first_name" autocomplete="given-name" maxlength="60" value="<?=h($np['first'])?>" required></div>
<div class="field"><label for="accMiddle">Middle name <span class="optional">leave blank if none</span></label><input id="accMiddle" name="middle_name" autocomplete="additional-name" maxlength="60" value="<?=h($np['middle'])?>"></div>
<div class="field"><label for="accLast">Last name</label><input id="accLast" name="last_name" autocomplete="family-name" maxlength="60" value="<?=h($np['last'])?>" required></div>
<div class="field"><label for="accSuffix">Suffix <span class="optional">optional</span></label><select id="accSuffix" name="name_suffix" autocomplete="honorific-suffix"><option value="">None</option><?php foreach(OMG_NAME_SUFFIXES as $sx):?><option <?=$np['suffix']===$sx?'selected':''?>><?=h($sx)?></option><?php endforeach;?></select></div>
<div class="field"><label for="accEmail">Email</label><input id="accEmail" value="<?=h($user['email'])?>" readonly aria-describedby="accEmailHelp"><p class="field-help" id="accEmailHelp"><?= $user['email_verified_at']?'Verified. Contact the salon to change it.':'Not verified yet. Check your inbox for the link.'?></p></div>
<div class="field"><label for="accPhone">Mobile number</label><input id="accPhone" name="phone_number" type="tel" inputmode="numeric" maxlength="17" autocomplete="tel" value="<?=h(localPhone($user['phone_number']))?>" data-ph-mobile required aria-describedby="accPhoneHelp"><p class="field-help" id="accPhoneHelp"><?php require_once __DIR__.'/backend/sms.php'; if(!phoneVerificationRequired($conn)):?>Used for appointment updates.<?php elseif(!empty($user['phone_verified_at'])):?>Verified. Changing it means verifying the new number.<?php else:?>Not verified yet. <a href="verify-phone.php?next=account.php">Verify by text</a><?php endif;?></p></div>
</div></fieldset>
<fieldset class="form-section"><legend>For your appointments</legend>
<div class="field"><label for="accAllergies">Allergies or sensitivities</label><textarea id="accAllergies" name="allergy_notes" rows="2" required placeholder="For example: latex, acetone. Enter N/A if none." aria-describedby="accAllergyHelp"><?=h($user['allergy_notes'])?></textarea><p class="field-help" id="accAllergyHelp">Required. Only salon staff see this. Enter N/A if you have none.</p></div>
<div class="form-grid two">
<div class="field"><label for="accPrefs">Nail preferences <span class="optional">optional</span></label><textarea id="accPrefs" name="nail_preferences" rows="2" placeholder="Short almond, gel, neutral colours"><?=h($user['nail_preferences'])?></textarea></div>
<div class="field"><label for="accDob">Date of birth <span class="optional">optional</span></label><input id="accDob" type="date" name="date_of_birth" value="<?=h($user['date_of_birth'])?>"></div>
</div></fieldset>
<div class="form-actions"><button class="btn primary" type="submit">Save details</button></div>
</form>
<?php if(in_array('password',$providers,true)):?>
<?php require_once __DIR__.'/backend/sms.php'; $needCode=phoneVerificationRequired($conn); $phoneOk=!empty($user['phone_verified_at']);?>
<section class="panel account-form" id="password">
<h2 class="form-section-title-lg">Change password</h2>
<?php if(isset($_GET['code_sent'])):?><div class="alert success" role="status">Code sent by text. Enter it below with your new password.</div><?php endif;?>
<?php if($needCode&&!$phoneOk):?><p class="security-code-step"><span>To change your password, first verify your mobile number.</span><a class="btn secondary small" href="verify-phone.php?next=account.php">Verify by text</a></p>
<?php else:?>
<?php if($needCode):?><form action="backend/send-security-code.php" method="POST" class="security-code-step"><?=csrfInput()?><p>We text a code to your verified number to make sure it's you.</p><button class="btn secondary small"><?=isset($_GET['code_sent'])?'Send a new code':'Text me a code'?></button></form><?php endif;?>
<form action="backend/change-password.php" method="POST"><?=csrfInput()?>
<fieldset class="form-section"><legend class="visually-hidden">Change password</legend>
<div class="field"><label for="accCurrent">Current password</label><input id="accCurrent" type="password" name="current_password" autocomplete="current-password" required></div>
<div class="form-grid two">
<div class="field"><label for="accountNewPassword">New password</label><input type="password" name="new_password" id="accountNewPassword" autocomplete="new-password" required data-password-rules data-min="8"></div>
<div class="field"><label for="accConfirm">Confirm new password</label><input id="accConfirm" type="password" name="confirm_password" autocomplete="new-password" required data-password-match="#accountNewPassword"></div>
</div>
<?php if($needCode):?><div class="field"><label for="accSmsCode">Code from the text</label><input id="accSmsCode" name="sms_code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required class="code-input"></div><?php endif;?>
</fieldset>
<div class="form-actions"><button class="btn primary">Change password</button></div>
</form>
<?php endif;?>
</section>
<?php endif;?>
<p class="list-note">Signed in with <?=h(implode(' and ',array_map(fn($p)=>$p==='google'?'Google':'email and password',$providers?:['password'])))?>.</p>
</main>
<script src="js/phone-field.js?v=1" defer></script><script src="js/password-strength.js?v=2" defer></script><script src="js/site-ui.js?v=7" defer></script></body></html>
