<?php

declare(strict_types=1);

require_once __DIR__ . '/../backend/db.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Robots-Tag: noindex, nofollow');

$repairToken = (string)env('DB_REPAIR_TOKEN', '');
$message = '';
$success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = (string)($_POST['repair_token'] ?? '');

    if (strlen($repairToken) < 32 || !hash_equals($repairToken, $submittedToken)) {
        http_response_code(403);
        $message = 'Access denied. Check the repair token configured in Render.';
    } else {
        try {
            $conn->query("CREATE TABLE IF NOT EXISTS technicians (
                id INT AUTO_INCREMENT PRIMARY KEY,
                full_name VARCHAR(150) NOT NULL,
                specialization VARCHAR(150) NULL,
                status ENUM('active','inactive') NOT NULL DEFAULT 'active',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $conn->query("CREATE TABLE IF NOT EXISTS users (
                id INT AUTO_INCREMENT PRIMARY KEY,
                full_name VARCHAR(150) NOT NULL,
                email VARCHAR(190) NULL,
                phone_number VARCHAR(25) NULL,
                password_hash VARCHAR(255) NULL,
                date_of_birth DATE NULL,
                preferred_technician_id INT NULL,
                nail_preferences TEXT NULL,
                allergy_notes TEXT NULL,
                role ENUM('user','admin','super_admin') NOT NULL DEFAULT 'user',
                account_status ENUM('pending_verification','active','suspended') NOT NULL DEFAULT 'pending_verification',
                email_verified_at DATETIME NULL,
                phone_verified_at DATETIME NULL,
                last_login_at DATETIME NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_users_email (email),
                UNIQUE KEY uq_users_phone (phone_number),
                KEY idx_users_role_status (role, account_status),
                CONSTRAINT fk_users_preferred_technician
                    FOREIGN KEY (preferred_technician_id) REFERENCES technicians(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $conn->query("CREATE TABLE IF NOT EXISTS audit_logs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                actor_user_id INT NULL,
                action VARCHAR(120) NOT NULL,
                entity_type VARCHAR(80) NULL,
                entity_id INT NULL,
                details TEXT NULL,
                ip_address VARCHAR(64) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_audit_created (created_at),
                KEY idx_audit_actor (actor_user_id, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $conn->query("CREATE TABLE IF NOT EXISTS user_security (
                user_id INT PRIMARY KEY,
                session_version INT NOT NULL DEFAULT 1,
                totp_secret TEXT NULL,
                last_totp_step BIGINT NOT NULL DEFAULT -1,
                recovery_hashes TEXT NULL,
                CONSTRAINT fk_user_security_user
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $conn->query("CREATE TABLE IF NOT EXISTS security_attempts (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                bucket VARCHAR(64) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY security_bucket_time (bucket, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $check = $conn->query("SELECT COUNT(*) AS total FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('users','technicians','audit_logs','user_security','security_attempts')");
            $count = (int)$check->fetch_assoc()['total'];
            if ($count !== 5) {
                throw new RuntimeException('The required tables could not be verified.');
            }

            $success = true;
            $message = 'Repair completed. The users, technicians, audit_logs, user_security, and security_attempts tables are present. No existing records were changed or deleted.';
        } catch (Throwable $e) {
            error_log('Render users-table repair failed: ' . $e->getMessage());
            http_response_code(500);
            $message = 'Repair failed. Check the Render logs for the database error.';
        }
    }
} elseif (strlen($repairToken) < 32) {
    http_response_code(503);
    $message = 'Repair is locked. Configure DB_REPAIR_TOKEN in Render before using this page.';
} else {
    $message = 'Enter the one-time repair token configured in Render. This repair only creates missing tables.';
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Database Repair</title>
</head>
<body>
<main>
<h1>Database Repair</h1>
<p><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
<?php if (!$success && $_SERVER['REQUEST_METHOD'] !== 'POST' && strlen($repairToken) >= 32): ?>
<form method="post">
<label for="repair_token">One-time repair token</label>
<input id="repair_token" name="repair_token" type="password" minlength="32" required autocomplete="off">
<button type="submit">Run safe repair</button>
</form>
<?php endif; ?>
</main>
</body>
</html>
