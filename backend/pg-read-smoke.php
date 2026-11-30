<?php

declare(strict_types=1);

/** CLI-only, read-only SQL smoke test. Never publicly expose account details. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/pg-connection.php';
require_once __DIR__ . '/pg-read-model.php';

try {
    $pdo = omgSupabasePdo();
    $catalog = omgPgActiveServices($pdo);
    $slots = omgPgBookingSlotTemplates($pdo);
    $days = omgPgSetting($pdo, 'booking_days_ahead', '90');
    if (!$catalog || !$slots || !ctype_digit($days)) {
        throw new RuntimeException('Required catalog, slots, or setting is invalid.');
    }

    $id = (int)$pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
    if ($id <= 0) throw new RuntimeException('No user records found.');
    $history = omgPgBookingHistory($pdo, $id, 10);
    if ($history) omgPgBookingItems($pdo, (int)$history[0]['id']);

    echo "PASS: services, booking slots, settings, and booking history SQL executed on Supabase.\n";
    echo "Reminder: login, booking writes, payment writes, and notifications are NOT yet ported.\n";
} catch (Throwable $e) {
    error_log('PG read smoke test failed: ' . $e->getMessage());
    fwrite(STDERR, "FAIL: Supabase read-model test. Check private connection settings and schema.\n");
    exit(1);
}
