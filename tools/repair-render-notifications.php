<?php
declare(strict_types=1);
require_once __DIR__ . '/../backend/db.php';

$expected = (string)(getenv('DB_REPAIR_TOKEN') ?: '');
if ($expected === '') {
    http_response_code(503);
    exit('DB_REPAIR_TOKEN is not configured.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $provided = (string)($_POST['token'] ?? '');
    if (!hash_equals($expected, $provided)) {
        http_response_code(403);
        exit('Invalid token.');
    }
    if (($_POST['confirm'] ?? '') !== 'CREATE_NOTIFICATIONS_TABLE') {
        http_response_code(400);
        exit('Confirmation missing.');
    }
    try {
        $database = (string)$conn->query('SELECT DATABASE() AS db')->fetch_assoc()['db'];
        if ($database !== 'main') {
            http_response_code(500);
            exit('Stopped: connected database is not main.');
        }

        // Add only the missing notifications table. Existing records and tables are untouched.
        $conn->query("CREATE TABLE IF NOT EXISTS notifications (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT NOT NULL,
            title VARCHAR(255) NOT NULL,
            message TEXT NOT NULL,
            link VARCHAR(500) NOT NULL DEFAULT '',
            is_read TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_notifications_user_created (user_id, created_at),
            KEY idx_notifications_user_unread (user_id, is_read)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        echo 'Notifications table is ready. No existing data was changed or deleted.';
        exit;
    } catch (Throwable $e) {
        error_log('Notifications table repair failed: ' . $e->getMessage());
        http_response_code(500);
        exit('Repair failed. Check Render logs for Notifications table repair failed.');
    }
}
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Repair notifications</title></head>
<body style="font-family:Arial;max-width:560px;margin:40px auto;padding:20px">
<h2>Oh My Gracious — notifications table repair</h2>
<p>This creates only the missing <code>notifications</code> table in the existing <code>main</code> database. It does not delete or modify existing bookings, users, payments, or history.</p>
<form method="post">
<label>DB repair token<br><input type="password" name="token" required style="width:100%;padding:10px"></label>
<input type="hidden" name="confirm" value="CREATE_NOTIFICATIONS_TABLE">
<p><button type="submit" style="padding:12px 18px">Create missing table</button></p>
</form>
</body></html>
