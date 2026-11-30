<?php

declare(strict_types=1);

/**
 * PostgreSQL read-only queries for the first application migration batch.
 * These functions are not wired into existing MySQL endpoints yet.
 * Use omgSupabasePdo() from pg-connection.php to obtain a PDO connection.
 */
function omgPgCustomerForLogin(PDO $pdo, string $email): ?array
{
    $stmt = $pdo->prepare(
        'SELECT id, full_name, email, phone_number, password_hash, role, account_status,
                email_verified_at FROM users WHERE email = :email LIMIT 1'
    );
    $stmt->execute(['email' => strtolower(trim($email))]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function omgPgActiveServices(PDO $pdo): array
{
    $stmt = $pdo->query(
        "SELECT id, service_name, category, description, price, price_max, pricing_type,
                duration_minutes, booking_availability, unavailable_reason
           FROM services
          WHERE status = 'active'
          ORDER BY category, display_order, service_name"
    );
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function omgPgBookingHistory(PDO $pdo, int $userId, int $limit = 10, int $offset = 0): array
{
    if ($userId <= 0) return [];
    $stmt = $pdo->prepare(
        'SELECT id, service_type, booking_date, booking_time, status, payment_status,
                amount, amount_is_estimate, created_at
           FROM bookings
          WHERE user_id = :user_id
          ORDER BY created_at DESC, id DESC
          LIMIT :limit OFFSET :offset'
    );
    $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $stmt->bindValue(':limit', max(1, min($limit, 100)), PDO::PARAM_INT);
    $stmt->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function omgPgBookingItems(PDO $pdo, int $bookingId): array
{
    if ($bookingId <= 0) return [];
    $stmt = $pdo->prepare(
        'SELECT service_id, service_name, unit_price, quantity, line_total, duration_minutes
           FROM booking_items WHERE booking_id = :booking_id ORDER BY id'
    );
    $stmt->bindValue(':booking_id', $bookingId, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function omgPgBookingSlotTemplates(PDO $pdo): array
{
    return $pdo->query(
        "SELECT id, slot_time, period, default_capacity, status, display_order
           FROM booking_time_slots WHERE status = 'active'
          ORDER BY display_order, slot_time"
    )->fetchAll(PDO::FETCH_ASSOC);
}

function omgPgSetting(PDO $pdo, string $key, string $fallback = ''): string
{
    $stmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :key LIMIT 1');
    $stmt->execute(['key' => $key]);
    $value = $stmt->fetchColumn();
    return $value === false ? $fallback : (string)$value;
}
