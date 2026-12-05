<?php
declare(strict_types=1);
if (!defined('MYSQLI_ASSOC')) define('MYSQLI_ASSOC', 1);
if (!defined('MYSQLI_NUM')) define('MYSQLI_NUM', 2);
require_once dirname(__DIR__) . '/backend/pg-mysqli-compat.php';
$cases = [
    ['SELECT id FROM users WHERE role="user" AND account_status="active"', "role='user' AND account_status='active'"],
    ['SELECT GET_LOCK(?,5) ok', 'pg_try_advisory_lock(hashtext(?))'],
    ['SELECT RELEASE_LOCK(?)', 'pg_advisory_unlock(hashtext(?))'],
    ['SELECT COUNT(*) FROM security_attempts WHERE created_at>NOW()-INTERVAL 15 MINUTE', "NOW() - INTERVAL '15 minutes'"],
    ["INSERT IGNORE INTO user_security(user_id) VALUES (?)", 'ON CONFLICT DO NOTHING'],
    ["INSERT INTO system_settings(setting_key,setting_value,updated_by) VALUES (?,?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)", 'ON CONFLICT (setting_key) DO UPDATE SET setting_value=EXCLUDED.setting_value'],
    ["INSERT INTO auth_identities(user_id,provider,provider_user_id) VALUES (?,'password',?) ON DUPLICATE KEY UPDATE provider_user_id=VALUES(provider_user_id)", 'ON CONFLICT (user_id, provider) DO UPDATE SET provider_user_id=EXCLUDED.provider_user_id'],
    ["SELECT b.*,GROUP_CONCAT(bi.service_name ORDER BY bi.id SEPARATOR ', ') services FROM bookings b LEFT JOIN booking_items bi ON bi.booking_id=b.id GROUP BY b.id", 'STRING_AGG(bi.service_name'],
    ["SELECT b.*,p.method,GROUP_CONCAT(CONCAT(bi.service_name,IF(bi.quantity>1,CONCAT(' x',bi.quantity),'')) ORDER BY bi.id SEPARATOR ', ') services FROM bookings b LEFT JOIN payments p ON p.booking_id=b.id LEFT JOIN booking_items bi ON bi.booking_id=b.id GROUP BY b.id", 'GROUP BY b.id, p.id'],
    ["SELECT TIMESTAMPDIFF(SECOND,created_at,NOW()) age_seconds FROM payment_checkout_requests", 'EXTRACT(EPOCH FROM (NOW() - created_at))::integer'],
    ["INSERT INTO bookings(user_id,full_name) VALUES (?,?)", 'RETURNING id'],
    ['DELETE FROM security_attempts WHERE created_at<NOW()-INTERVAL 1 DAY', "INTERVAL '1 days'"],
    ["SELECT COUNT(*) total FROM bookings WHERE booking_date=CURDATE()", "booking_date=CURRENT_DATE"],
    ["SELECT COALESCE(SUM(amount),0) FROM payments WHERE YEARWEEK(paid_at,1)=YEARWEEK(CURDATE(),1)", "DATE_TRUNC('week', paid_at)"],
    ["SELECT COALESCE(SUM(amount),0) FROM payments WHERE YEAR(paid_at)=YEAR(CURDATE()) AND MONTH(paid_at)=MONTH(CURDATE())", "DATE_TRUNC('month', paid_at)"],
];
foreach ($cases as $i => [$sql, $expected]) {
    $translated = PgMysqliConnection::translateSql($sql);
    if (!str_contains($translated, $expected)) {
        throw new RuntimeException("Translation assertion failed at case $i");
    }
}
foreach ([
    'INSERT INTO payment_checkout_requests(booking_id,request_key,request_json) VALUES (?,?,?)',
    'INSERT INTO payment_webhook_events(event_key,booking_id,session_id,payment_id,amount_centavos) VALUES (?,?,?,?,?)',
] as $noIdInsert) {
    if (str_contains(PgMysqliConnection::translateSql($noIdInsert), 'RETURNING id')) {
        throw new RuntimeException('RETURNING id must not be added for tables keyed without an id column.');
    }
}
$lockSql=PgMysqliConnection::translateSql("SELECT GET_LOCK('omg_payment_config',10) ok");
if (!str_contains($lockSql,"hashtext('omg_payment_config')")) {
    throw new RuntimeException('Literal PayMongo lock name was not preserved.');
}
$boundLockSql=PgMysqliConnection::translateSql('SELECT GET_LOCK(?,5) acquired');
if (!str_contains($boundLockSql,'hashtext(?)') || str_contains($boundLockSql,'$1')) {
    throw new RuntimeException('PDO lock placeholder was not preserved.');
}
$unlockSql=PgMysqliConnection::translateSql('SELECT RELEASE_LOCK(?)');
if (!str_contains($unlockSql,'hashtext(?)') || str_contains($unlockSql,'$1')) {
    throw new RuntimeException('PDO unlock placeholder was not preserved.');
}

$failed = false;
try {
    PgMysqliConnection::translateSql('INSERT INTO mystery_table(x) VALUES (1) ON DUPLICATE KEY UPDATE x=VALUES(x)');
} catch (RuntimeException $e) {
    $failed = true;
}
if (!$failed) throw new RuntimeException('Unsafe SQL was not rejected.');
$buffer = new PgMysqliResult([['id'=>1],['id'=>2]]);
if ($buffer->num_rows !== 2 || $buffer->fetch_assoc()['id'] !== 1 || count($buffer->fetch_all()) !== 1) {
    throw new RuntimeException('Result-buffer contract failed.');
}
// Guard: no app code may require a raw mysqli connection, or the Supabase driver crashes (HTTP 500).
$root = dirname(__DIR__);
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    $path = $file->getPathname();
    if (!str_ends_with($path, '.php') || preg_match('#/(vendor|tests|\.git)/#', $path)) continue;
    if (preg_match('/[(,]\s*\??\\\\?mysqli\s+\$/', (string)file_get_contents($path))) {
        throw new RuntimeException('mysqli-only parameter type in ' . substr($path, strlen($root) + 1) . '; use mysqli|PgMysqliConnection.');
    }
}
echo "PASS: PostgreSQL SQL translator and result buffer smoke tests\n";
