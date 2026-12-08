<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
putenv('APP_ENV=local');putenv('PRIVATE_STORAGE_DIR=');putenv('APP_KEY='.base64_encode(str_repeat('k',32)));
require __DIR__.'/../backend/security.php';
$n=0;
function expect(bool $ok,string $name):void{global $n;if(!$ok)throw new RuntimeException('FAIL: '.$name);$n++;}
// RFC 6238 SHA-1 vectors, truncated to six digits as configured for this app.
$key=base32Encode('12345678901234567890');
foreach([59=>'287082',1111111109=>'081804',1111111111=>'050471',1234567890=>'005924',2000000000=>'279037',20000000000=>'353130'] as $time=>$code){expect(totpCode($key,intdiv($time,30))===$code,'RFC TOTP vector '.$time);}
expect(base32Decode($key)==='12345678901234567890','base32 round trip');
$step=matchingTotpStep($key,'287082',-1,59);expect($step===1,'matching step');
expect(matchingTotpStep($key,'287082',1,59)===null,'TOTP replay rejected');
expect(matchingTotpStep($key,'287082',-1,180)===null,'expired TOTP rejected');
expect(matchingTotpStep($key,'ABCDEF',-1,59)===null,'malformed code rejected');
$sealed=sealSecret('sensitive payload','totp:12');expect(openSecret($sealed,'totp:12')==='sensitive payload','encrypted round trip');
try{openSecret($sealed,'totp:13');expect(false,'context binding');}catch(RuntimeException $e){expect(true,'context binding');}
$raw=base64_decode($sealed);$raw[28]=chr(ord($raw[28])^1);
try{openSecret(base64_encode($raw),'totp:12');expect(false,'tamper rejection');}catch(RuntimeException $e){expect(true,'tamper rejection');}
$_ENV['APP_KEY']=base64_encode(str_repeat('x',32));
try{openSecret($sealed,'totp:12');expect(false,'wrong key');}catch(RuntimeException $e){expect(true,'wrong key');}
// Client IP behind Render's proxy: only the LAST X-Forwarded-For entry (appended by the proxy) is trusted.
expect(clientIpFrom(['REMOTE_ADDR'=>'::1','HTTP_X_FORWARDED_FOR'=>'203.0.113.7'])==='203.0.113.7','render proxy client ip');
expect(clientIpFrom(['REMOTE_ADDR'=>'::1','HTTP_X_FORWARDED_FOR'=>'1.2.3.4, 203.0.113.7'])==='203.0.113.7','forged leading xff ignored');
expect(clientIpFrom(['REMOTE_ADDR'=>'10.0.0.5','HTTP_X_FORWARDED_FOR'=>'198.51.100.9'])==='198.51.100.9','private proxy hop');
expect(clientIpFrom(['REMOTE_ADDR'=>'198.51.100.20','HTTP_X_FORWARDED_FOR'=>'1.2.3.4'])==='198.51.100.20','direct public client cannot spoof');
expect(clientIpFrom(['REMOTE_ADDR'=>'::1','HTTP_X_FORWARDED_FOR'=>'not-an-ip'])==='::1','garbage xff falls back');
expect(clientIpFrom(['REMOTE_ADDR'=>'::1'])==='::1','no xff falls back');
expect(clientIpFrom(['REMOTE_ADDR'=>'::1','HTTP_X_FORWARDED_FOR'=>'2001:db8::1'])==='2001:db8::1','ipv6 client');
// One password policy: customers 8+, staff 12+, max 72, upper/lower/number/special.
require_once __DIR__.'/../backend/password-rules.php';
expect(passwordMinLengthForRole('user')===8 && passwordMinLengthForRole('admin')===12 && passwordMinLengthForRole('super_admin')===12 && passwordMinLengthForRole(null)===8,'min length by role');
expect(passwordMeetsRules('Salon#2026',8),'valid customer password');
expect(!passwordMeetsRules('Salon#2026',12),'same password too short for staff');
expect(passwordMeetsRules('Gracious#Nails2026',12),'valid staff password');
expect(passwordRuleFailures('salon123',8)===['upper','special'],'reports exactly the missing rules');
expect(passwordRuleFailures(str_repeat('Aa1!',19),8)===['max'],'over 72 characters rejected');
expect(passwordRuleFailures('',8)===['length','upper','lower','number','special'],'empty fails everything');
echo "PASS: $n security checks\n";
