<?php
declare(strict_types=1);
// Read-only regression test. Never calls PayMongo and never charges anyone.
putenv('APP_ENV=production');
putenv('RENDER_EXTERNAL_URL=https://oh-my-gracious.onrender.com/');
putenv('PAYMONGO_WEBHOOK_URL=https://outdated-ngrok.example/webhooks/paymongo.php');
require_once dirname(__DIR__).'/backend/payment-settings-helper.php';

$expected='https://oh-my-gracious.onrender.com/webhooks/paymongo.php';
if (paymentWebhookUrl() !== $expected) {
    throw new RuntimeException('Production webhook does not point at the permanent Render service.');
}
if (str_contains(paymentWebhookUrl(), 'ngrok')) {
    throw new RuntimeException('Production webhook must not use a temporary ngrok domain.');
}
echo "PASS: production webhook URL resolves to the stable HTTPS Render endpoint.\n";
