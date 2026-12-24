<?php
require_once __DIR__.'/backend/authorization.php';require_once __DIR__.'/backend/csrf.php';requireSuperAdmin();
require_once __DIR__.'/backend/paypal-helper.php';
// What customers can pay with. PayPal keys live only in the server's environment settings.
$paypal=paypalEnabled($conn);$live=paypalMode()==='live';$qr=qrphEnabled($conn);
$testCharge=PAYMENT_TEST_CHARGE_CENTAVOS>0;
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Payment methods | Oh My Gracious</title><link rel="stylesheet" href="css/style.css?v=panel1"><link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head><body>
<?php require __DIR__.'/includes/owner-nav.php';?>
<main class="page-wrap narrow"><div class="page-heading"><div><h1>Payment methods</h1><p>Customers pay online after booking. Paid bookings are confirmed automatically.</p></div></div>
<?php if($testCharge):?><div class="alert warning"><strong>Test charge is on.</strong> Customers are charged ₱<?=number_format(paymentChargeCentavos(100000)/100,2)?> by QR Ph and ₱<?=number_format(paypalChargeCentavos(100000)/100,2)?> by PayPal, while receipts and reports show the real price.</div><?php endif;?>
<section class="panel"><h2>PayPal</h2><p><?=statusPill($paypal?'Active':'Not set up')?> <?=$paypal?($live?'Live: real payments.':'Sandbox: test money only.'):'Add the PayPal keys in the server settings.'?></p><p class="field-help">PayPal account, debit card or credit card.</p></section>
<section class="panel"><h2>QR Ph</h2><p><?=statusPill($qr?'Active':'Not set up')?> <?=$qr?'Customers can scan the salon\'s QR code.':'Upload the salon\'s QR code to switch this on.'?></p><p class="field-help">GCash, Maya or any bank app.</p><div class="button-row"><a class="btn primary" href="qrph-settings.php"><?=$qr?'Change QR code':'Upload QR code'?></a></div></section>
</main><script src="js/site-ui.js?v=7" defer></script></body></html>
