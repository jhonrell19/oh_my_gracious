<?php
declare(strict_types=1);
// Saves one fixed booking time (capacity / active). Shown on the Technicians page.
require_once __DIR__ . '/authorization.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/csrf.php';
requireRegularAdmin();   // booking times are managed by the front desk (panel revision)
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirectTo('availability-management.php');
verifyCsrf();
$back = 'availability-management.php';
try {
    $id = (int)($_POST['slot_id'] ?? 0);
    $capacity = max(1, min(50, (int)($_POST['capacity'] ?? 5)));
    $status = in_array($_POST['status'] ?? 'active', ['active', 'inactive'], true) ? (string)$_POST['status'] : 'active';
    if ($id <= 0) throw new RuntimeException('Missing slot.');
    $s = $conn->prepare('UPDATE booking_time_slots SET default_capacity=?,status=? WHERE id=?');
    $s->bind_param('isi', $capacity, $status, $id);
    $s->execute();
    audit($conn, 'slot_template_updated', 'booking_time_slot', $id, ['capacity' => $capacity, 'status' => $status]);
    redirectTo($back . '?slot_saved=1#fixed-booking-times');
} catch (Throwable $e) {
    error_log('Slot template: ' . $e->getMessage());
    redirectTo($back . '?slot_error=1#fixed-booking-times');
}
