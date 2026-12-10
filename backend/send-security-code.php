<?php

declare(strict_types=1);
// Texts a one-time code that the customer must enter to change their password.
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/authorization.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/sms.php';
requireCustomer();
verifyCsrf();
$userId = (int)$_SESSION['user_id'];
$s = $conn->prepare('SELECT phone_number,phone_verified_at FROM users WHERE id=?');
$s->bind_param('i', $userId); $s->execute(); $u = $s->get_result()->fetch_assoc();
try {
    if (empty($u['phone_verified_at'])) throw new DomainException('Verify your mobile number first, then change your password.');
    sendPhoneCode($conn, $userId, (string)$u['phone_number'], 'change your password');
    audit($conn, 'security_code_sent', 'user', $userId);
    redirectTo('account.php?code_sent=1#password');
} catch (DomainException $e) {
    redirectTo('account.php?error=' . urlencode($e->getMessage()) . '#password');
}
