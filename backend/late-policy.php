<?php
declare(strict_types=1);
/** Automatic late-arrival policy (faculty requirement: cancel bookings 50 minutes late). */
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/booking-helper.php';
require_once __DIR__ . '/notification-helper.php';
require_once __DIR__ . '/qrph-helper.php';

const OMG_LATE_POLICY_DEFAULT_MINUTES = 50;
const OMG_LATE_POLICY_SWEEP_SECONDS = 300;

function latePolicyMinutes(mysqli|PgMysqliConnection $conn): int
{
    return max(0, min(240, (int)getSetting($conn, 'late_cancel_minutes', (string)OMG_LATE_POLICY_DEFAULT_MINUTES)));
}

/**
 * Close bookings whose customer is past the grace period. Safe to call on any page load:
 * runs at most every 5 minutes, re-checks each booking under a row lock, and never throws.
 * Returns how many bookings were closed.
 */
function runLatePolicySweep(mysqli|PgMysqliConnection $conn, bool $force = false): int
{
    try {
        $grace = latePolicyMinutes($conn);
        if ($grace === 0) return 0;
        $now = time();
        if (!$force && $now - (int)getSetting($conn, 'late_policy_last_run', '0') < OMG_LATE_POLICY_SWEEP_SECONDS) return 0;
        setSetting($conn, 'late_policy_last_run', (string)$now, null);

        $s = $conn->prepare("SELECT id FROM bookings WHERE status IN ('Pending','Approved') AND booking_date<=CURRENT_DATE AND booking_date>=CURRENT_DATE - INTERVAL 2 DAY ORDER BY booking_date, booking_time LIMIT 50");
        $s->execute();
        $ids = array_map(fn($r) => (int)$r['id'], $s->get_result()->fetch_all(MYSQLI_ASSOC));
        $closed = 0;
        foreach ($ids as $id) {
            $conn->begin_transaction();
            try {
                $q = $conn->prepare('SELECT id,user_id,status,booking_date,booking_time,payment_status FROM bookings WHERE id=? FOR UPDATE');
                $q->bind_param('i', $id); $q->execute();
                $b = $q->get_result()->fetch_assoc();
                $newStatus = $b ? lateBookingAutoStatus($b, $grace, time(), qrphOpenClaim($conn, $id)) : null;
                if ($newStatus === null) { $conn->rollback(); continue; }

                $u = $conn->prepare('UPDATE bookings SET status=? WHERE id=? AND status=?');
                $u->bind_param('sis', $newStatus, $id, $b['status']); $u->execute();
                if ($u->affected_rows < 1) { $conn->rollback(); continue; }
                releaseBookingCapacity($conn, $id);
                // Same payment handling as a staff cancellation / no-show: paid stays paid (no-refund policy).
                $p = $conn->prepare("UPDATE payments SET status=CASE WHEN status='Paid' THEN status ELSE 'Cancelled' END WHERE booking_id=?");
                $p->bind_param('i', $id); $p->execute();
                if ($b['payment_status'] !== 'Paid') {
                    $p = $conn->prepare("UPDATE bookings SET payment_status='Cancelled' WHERE id=?");
                    $p->bind_param('i', $id); $p->execute();
                }
                // System action: no acting user.
                $details = json_encode(['source' => 'late_policy', 'grace_minutes' => $grace, 'previous_status' => $b['status']]);
                $action = $newStatus === 'No-show' ? 'booking_auto_no_show' : 'booking_auto_cancel_late';
                $entity = 'booking'; $ip = 'system';
                $a = $conn->prepare('INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id, details, ip_address) VALUES (NULL, ?, ?, ?, ?, ?)');
                $a->bind_param('ssiss', $action, $entity, $id, $details, $ip); $a->execute();
                if ((int)$b['user_id'] > 0) {
                    createNotification($conn, (int)$b['user_id'], 'Booking cancelled',
                        'Booking #' . $id . ' was cancelled automatically because you were more than ' . $grace . ' minutes late.',
                        'booking-history.php');
                }
                require_once __DIR__ . '/sms.php';
                smsBookingCustomer($conn, $id, 'Oh My Gracious: your booking (' . smsBookingLine($conn, $id) . ') was cancelled because you were more than ' . $grace . ' minutes late. You can book again on our website.', 'booking_late_cancel');
                require_once __DIR__ . '/technician-helper.php';
                notifyTechnicianOfBooking($conn, $id, 'Appointment cancelled', bookingSummaryForTech($conn, $id) . ' was cancelled because the customer was ' . $grace . ' minutes late.');
                $conn->commit();
                $closed++;
            } catch (Throwable $e) {
                try { $conn->rollback(); } catch (Throwable $ignored) {}
                error_log('Late policy booking ' . $id . ': ' . $e->getMessage());
            }
        }
        return $closed;
    } catch (Throwable $e) {
        error_log('Late policy sweep: ' . $e->getMessage());
        return 0;
    }
}
