<?php

declare(strict_types=1);

// Public, read-only summary of the salon menu for the home page: each category
// with its lowest bookable full-service price. No customer data is read here.
require_once __DIR__ . '/db.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=300');

try {
    $rows = $conn->query(
        "SELECT category, MIN(CASE WHEN pricing_type<>'per_nail' THEN price END) AS from_price, MIN(price) AS any_price, COUNT(*) AS service_count, MIN(display_order) AS first_order
         FROM services
         WHERE status='active' AND booking_availability='available'
         GROUP BY category
         ORDER BY first_order, category"
    )->fetch_all(MYSQLI_ASSOC);
    $menu = array_map(static fn(array $r): array => [
        'category' => trim((string)$r['category']) ?: 'General',
        // Per-nail add-ons would make a category look cheaper than any full service.
        'from' => (float)($r['from_price'] ?? $r['any_price']),
        'per_nail' => $r['from_price'] === null,
        'count' => (int)$r['service_count'],
    ], $rows);
    echo json_encode(['status' => 'success', 'menu' => $menu]);
} catch (Throwable $e) {
    error_log('Public menu unavailable: ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['status' => 'error', 'menu' => []]);
}
