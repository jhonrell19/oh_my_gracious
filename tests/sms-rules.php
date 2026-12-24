<?php
// SMS rules that need no network: off without a key, phone format, message length.
declare(strict_types=1);
putenv('TEXTBEE_API_KEY'); putenv('SMS_ENABLED');
require_once __DIR__ . '/../backend/sms.php';
$fail = 0; $n = 0;
function same($got, $want, string $what): void { global $fail, $n; $n++; if ($got !== $want) { $fail++; fwrite(STDERR, "FAIL: $what (got " . var_export($got, true) . ")\n"); } }
same(smsEnabled(), false, 'texting is off without an API key');
putenv('TEXTBEE_API_KEY=test'); same(smsEnabled(), true, 'texting is on with a key');
putenv('SMS_ENABLED=false'); same(smsEnabled(), false, 'SMS_ENABLED=false turns it off'); putenv('SMS_ENABLED');
same(normalizePhilippinePhone('0917 123 4567'), '+639171234567', 'local number becomes +63');
same(normalizePhilippinePhone('12345'), null, 'bad number refused');
same(smsTrim("Hello   \n\n  there  you"), "Hello\nthere you", 'extra spaces and blank lines collapsed');
same(strlen(phoneCodeText('123456', ' to change your password')) <= 160, true, 'code text fits in one SMS');
same((bool)preg_match('/^123456 .*\n@\S+ #123456$/s', phoneCodeText('123456')), true, 'code comes first and the last line allows autofill');
same(mb_strlen(smsTrim(str_repeat('a', 500))), 300, 'long texts are cut to 300 characters');
same(smsDailyLimit(), 45, 'default daily limit stays under the free plan');
$src = file_get_contents(__DIR__ . '/../backend/sms.php');
same(str_contains($src, "error_log('TextBee rejected an SMS, HTTP status ' . \$code)") && !preg_match('/error_log\([^)]*\$message/', $src), true, 'logs never include the message or key');
same(str_contains(file_get_contents(__DIR__ . '/../verify-phone.php'), 'requireCustomer();'), true, 'verification page is customer-only');
same(str_contains($src, 'password_hash($code'), true, 'codes are stored hashed');
if ($fail) { fwrite(STDERR, "$fail of $n SMS rules failed\n"); exit(1); }
echo "PASS: $n SMS rules\n";
