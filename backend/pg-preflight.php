<?php

declare(strict_types=1);

/** CLI-only read-only Supabase staging snapshot checker. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/pg-connection.php';

$expected = [
    'audit_logs' => 42,
    'auth_identities' => 7,
    'bookings' => 4,
    'booking_items' => 5,
    'booking_slots' => 4,
    'booking_slot_inventory' => 4,
    'booking_time_slots' => 10,
    'email_verification_tokens' => 3,
    'login_attempts' => 25,
    'password_reset_tokens' => 0,
    'payments' => 4,
    'payment_checkout_requests' => 3,
    'payment_webhook_events' => 1,
    'saved_designs' => 0,
    'security_attempts' => 62,
    'services' => 93,
    'system_settings' => 7,
    'technicians' => 2,
    'users' => 7,
    'user_security' => 4,
];

try {
    $pdo = omgSupabasePdo();
    if ($pdo->query('SELECT current_schema()')->fetchColumn() !==
        (string)env('SUPABASE_DB_SCHEMA', 'omg_staging')) {
        throw new RuntimeException('Target schema not accessible.');
    }

    $failed = 0;
    foreach ($expected as $table => $count) {
        // Identifiers are from the static allowlist above, not user input.
        $found = (int)$pdo->query('SELECT COUNT(*) FROM "' . $table . '"')->fetchColumn();
        $pass = $found === $count;
        printf("%s %-29s source=%-5d imported=%d\n", $pass ? 'PASS' : 'FAIL', $table, $count, $found);
        if (!$pass) $failed++;
    }

    $unvalidated = (int)$pdo->query(
        "SELECT COUNT(*) FROM pg_catalog.pg_constraint c
          JOIN pg_catalog.pg_namespace n ON n.oid = c.connamespace
         WHERE n.nspname = current_schema()
           AND c.contype='f' AND NOT c.convalidated"
    )->fetchColumn();
    if ($unvalidated > 0) {
        echo "FAIL Unvalidated foreign-key constraints\n";
        $failed++;
    }

    echo $failed === 0
        ? "PASS Supabase staging snapshot checked. PHP application conversion is still required.\n"
        : "FAIL Staging snapshot differs from export; do not switch Render.\n";
    exit($failed === 0 ? 0 : 2);
} catch (Throwable $e) {
    error_log('Supabase preflight: ' . $e->getMessage());
    fwrite(STDERR, "FAIL Supabase connection or staging verification. Check your private credentials and TLS settings.\n");
    exit(1);
}
