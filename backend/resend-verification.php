<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/csrf.php';
verifyCsrf();
require_once __DIR__ . '/security.php';

try {
    securityThrottle($conn, 'mail-ip', clientIp(), 30);
    securityThrottle($conn, 'mail-email', strtolower(trim((string)($_POST['email'] ?? ''))), 5);
} catch (Throwable $e) {
    jsonResponse('error', 'Too many requests. Wait 15 minutes.', [], 429);
}

$email = strtolower(trim((string)($_POST['email'] ?? '')));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    jsonResponse('error', 'Enter a valid email.', [], 422);
}

$stmt = $conn->prepare('SELECT id,email_verified_at FROM users WHERE email=? LIMIT 1');
$stmt->bind_param('s', $email);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();

if ($user && empty($user['email_verified_at'])) {
    $userId = (int)$user['id'];
    $rawToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $rawToken);
    $expires = date('Y-m-d H:i:s', time() + 3600);

    try {
        $insert = $conn->prepare('INSERT INTO email_verification_tokens (user_id,token_hash,expires_at) VALUES (?,?,?)');
        $insert->bind_param('iss', $userId, $tokenHash, $expires);
        $insert->execute();
        $tokenId = (int)$conn->insert_id;

        $url = appUrl('backend/verify-email.php?token=' . urlencode($rawToken));
        require_once __DIR__ . '/email-templates.php';
        $nm = $conn->prepare('SELECT full_name FROM users WHERE id=?'); $nm->bind_param('i', $userId); $nm->execute();
        $sent = emailVerifyAccount($email, (string)($nm->get_result()->fetch_assoc()['full_name'] ?? ''), $url, false);

        if (!$sent) {
            // Preserve any previously emailed, still-valid verification link.
            $remove = $conn->prepare('DELETE FROM email_verification_tokens WHERE id=? AND user_id=?');
            $remove->bind_param('ii', $tokenId, $userId);
            $remove->execute();
            jsonResponse('error', 'Verification email could not be sent. Please try again later or contact the salon.', [], 503);
        }

        // Expire older links only after the new message was accepted for sending.
        $invalidate = $conn->prepare('UPDATE email_verification_tokens SET used_at=NOW() WHERE user_id=? AND id<>? AND used_at IS NULL');
        $invalidate->bind_param('ii', $userId, $tokenId);
        $invalidate->execute();
    } catch (Throwable $e) {
        error_log('Resend verification failed: ' . $e->getMessage());
        jsonResponse('error', 'Could not prepare a verification email. Please try again later.', [], 503);
    }
}

// Do not reveal whether an email address belongs to an account.
jsonResponse('success', 'If that account needs verification, check your email inbox and spam folder.');
