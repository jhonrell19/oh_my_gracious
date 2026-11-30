<?php
declare(strict_types=1);
require_once __DIR__.'/security.php';
function paymentWebhookUrl(): string {
    // The public Render service must use its stable HTTPS webhook endpoint.
    // A local ngrok URL can be supplied explicitly for development only.
    if ((string)env('RENDER_EXTERNAL_URL', '') !== '') {
        return rtrim((string)env('RENDER_EXTERNAL_URL'), '/') . '/webhooks/paymongo.php';
    }
    if (APP_ENV !== 'production') {
        $localWebhook = trim((string)env('PAYMONGO_WEBHOOK_URL', ''));
        if ($localWebhook !== '') return $localWebhook;
    }
    return appUrl('webhooks/paymongo.php');
}
function paymentConfigFingerprint(string $key, string $secret): string {
    return hash(
        'sha256',
        $key . "\0" . $secret . "\0" . APP_URL . "\0" . paymentWebhookUrl()
    );
}
function checkMerchantConnection(string $key,string $secret): array {
    if(!preg_match('/^sk_(test|live)_[A-Za-z0-9]+$/',$key) || !str_starts_with($secret,'whsk_'))throw new RuntimeException('Enter a valid secret API key and webhook signing secret.');
   $appScheme = strtolower((string) parse_url(APP_URL, PHP_URL_SCHEME));
$appHost = strtolower((string) parse_url(APP_URL, PHP_URL_HOST));

$localTest = str_starts_with($key, 'sk_test_')
    && $appScheme === 'http'
    && in_array($appHost, ['localhost', '127.0.0.1', '[::1]'], true);

if ($appScheme !== 'https' && !$localTest) {
    throw new RuntimeException('Use HTTPS for live payments. HTTP localhost is allowed only with test keys.');
}

if (parse_url(paymentWebhookUrl(), PHP_URL_SCHEME) !== 'https') {
    throw new RuntimeException('The PayMongo webhook must use a public HTTPS address.');
}   $ch = curl_init('https://api.paymongo.com/v1/webhooks');

if ($ch === false) {
    throw new RuntimeException('Could not initialize the PayMongo connection.');
}curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 30,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_USERPWD => $key . ':',
    CURLOPT_HTTPHEADER => ['Accept: application/json'],
    CURLOPT_FOLLOWLOCATION => false,
]);
    $body = curl_exec($ch);
$curlErrorNumber = curl_errno($ch);
$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($body === false) {
    throw new RuntimeException(
        'Could not reach PayMongo. cURL error number: '
        . $curlErrorNumber
        . '. Existing settings were kept.'
    );
}

if ($status !== 200) {
    throw new RuntimeException(
        'PayMongo returned HTTP '
        . $status
        . '. Existing settings were kept.'
    );
}

$response = json_decode($body, true);

    if(!is_array($response['data']??null))throw new RuntimeException('Unexpected response from PayMongo.');
    $live=str_starts_with($key,'sk_live_');

    foreach($response['data'] as $hook){$a=$hook['attributes']??[];
        if(($a['url']??'')!==paymentWebhookUrl() || ($a['status']??'')!=='enabled' || ($a['livemode']??null)!==$live || !in_array('checkout_session.payment.paid',$a['events']??[],true))continue;
        if(!isset($a['secret_key']) || !hash_equals($secret,(string)$a['secret_key']))continue;
        return ['hook_id'=>$hook['id'],'checked_at'=>date(DATE_ATOM),'fingerprint'=>paymentConfigFingerprint($key,$secret)];
    }
    throw new RuntimeException('No matching enabled webhook was verified. Check the exact URL, test/live mode, paid-checkout event, and signing secret in PayMongo.');
}
