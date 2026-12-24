<?php

declare(strict_types=1);

require_once __DIR__ . '/authorization.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/booking-helper.php';
require_once __DIR__ . '/notification-helper.php';

require_once __DIR__.'/faculty.php';
requireCustomer();
verifyCsrf();

$requestToken=(string)($_POST['booking_request_token']??'');
if(!preg_match('/^[a-f0-9]{48}$/',$requestToken)||!array_key_exists($requestToken,$_SESSION['booking_requests']??[]))redirectTo('booking.php?error='.urlencode('Please open a fresh booking form.'));
if($_SESSION['booking_requests'][$requestToken]!==null)redirectTo('pay-online.php?id='.(int)$_SESSION['booking_requests'][$requestToken]);
$userId = (int)$_SESSION['user_id'];
$date = trim((string)($_POST['booking_date'] ?? ''));
$time = normalizeSlotTime((string)($_POST['booking_time'] ?? ''));
$serviceIds = $_POST['service_ids'] ?? [];
$quantityRaw = $_POST['service_quantities'] ?? [];
$notes = trim((string)($_POST['notes'] ?? ''));
$designIdRaw = trim((string)($_POST['selected_design_id'] ?? ''));
$inspirationRaw = trim((string)($_POST['inspiration_photo_id'] ?? ''));

if (!is_array($serviceIds) || !$serviceIds || $date === '' || $time === '') {
    redirectTo('booking.php?error=' . urlencode('Complete all booking fields.'));
}

if (!is_array($quantityRaw)) {
    $quantityRaw = [];
}

if (!validBookingDate($conn, $date)) {
    redirectTo('booking.php?error=' . urlencode('Choose a valid booking date.'));
}

$stmt = $conn->prepare(
    'SELECT full_name,email,phone_number,allergy_notes,phone_verified_at
     FROM users
     WHERE id=? AND role="user" AND account_status="active"'
);
$stmt->bind_param('i', $userId);
$stmt->execute();
$profile = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$profile) {
    redirectTo('logout.php');
}

if (empty($profile['phone_number'])) {
    redirectTo(
        'account.php?complete=1&error=' .
        urlencode('Add a contact number before booking.')
    );
}
// The salon must know about allergies before any service ("N/A" when none).
require_once __DIR__ . '/sms.php';
if (phoneVerificationRequired($conn) && empty($profile['phone_verified_at'])) {
    redirectTo('verify-phone.php?next=booking.php');
}
if (trim((string)($profile['allergy_notes'] ?? '')) === '') {
    redirectTo('account.php?complete=1&error=' . urlencode('Tell the salon about any allergies before booking. Enter N/A if you have none.'));
}

$designId = null;
if ($designIdRaw !== '' && ctype_digit($designIdRaw)) {
    $candidate = (int)$designIdRaw;
    $designStmt = $conn->prepare(
        'SELECT id FROM saved_designs WHERE id=? AND user_id=?'
    );
    $designStmt->bind_param('ii', $candidate, $userId);
    $designStmt->execute();
    if ($designStmt->get_result()->num_rows === 1) {
        $designId = $candidate;
    }
    $designStmt->close();
}

$status = 'Pending';
$paymentMethod = 'Online'; // customers pay online (PayPal or QR Ph); the front desk takes cash for walk-ins only
$paymentStatus = 'To Pay';
$reference = '';
$source = 'customer';

try {
    $conn->begin_transaction();

    // Serialize this customer's bookings, then enforce per-customer caps so one account
    // (or a script) cannot reserve every slot in the calendar.
    $lockUser = $conn->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');
    $lockUser->bind_param('i', $userId); $lockUser->execute(); $lockUser->get_result();
    $capStmt = $conn->prepare("SELECT
            COALESCE(SUM(CASE WHEN status='Pending' THEN 1 ELSE 0 END),0) pending_n,
            COUNT(*) active_n
        FROM bookings
        WHERE user_id=? AND booking_date>=CURRENT_DATE AND status IN ('Pending','Approved','Checked-in')");
    $capStmt->bind_param('i', $userId); $capStmt->execute();
    $cap = $capStmt->get_result()->fetch_assoc();
    $capError = customerBookingLimitError((int)$cap['pending_n'], (int)$cap['active_n']);
    if ($capError !== null) throw new RuntimeException($capError);

    $services = loadServicesByIds($conn, $serviceIds, true);
    $uniqueIds = array_values(array_unique(array_map('intval', $serviceIds)));

    if (
        count($services) !== count($uniqueIds) ||
        !selectedServicesAreBookable($services)
    ) {
        throw new RuntimeException('One or more selected services are unavailable.');
    }

    // Nail art, removal and similar: the customer says hands or feet, and the booking shows it.
    $services = applyServiceAreas($services, is_array($_POST['service_areas'] ?? null) ? $_POST['service_areas'] : []);
    $quantities = normalizeServiceQuantities($services, $quantityRaw);
    $totals = bookingTotals($services, $quantities);
    $summary = bookingServiceSummary($services, $quantities);

    $duration = (int)$totals['duration'];
    $amount = (float)$totals['amount'];
    $amountIsEstimate = !empty($totals['estimated']) ? 1 : 0;

    $bookingStmt = $conn->prepare(
        'INSERT INTO bookings(
            user_id,full_name,email,phone_number,service_type,
            booking_date,booking_time,total_duration_minutes,amount,
            amount_is_estimate,payment_method,payment_status,payment_reference,
            notes,selected_design_id,status,booking_source
        ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    );

    $bookingStmt->bind_param(
        'issssssidissssiss',
        $userId,
        $profile['full_name'],
        $profile['email'],
        $profile['phone_number'],
        $summary,
        $date,
        $time,
        $duration,
        $amount,
        $amountIsEstimate,
        $paymentMethod,
        $paymentStatus,
        $reference,
        $notes,
        $designId,
        $status,
        $source
    );
    $bookingStmt->execute();
    $bookingId = (int)$conn->insert_id;
    // Gallery photo chosen as inspiration (published photos only).
    if ($inspirationRaw !== '' && ctype_digit($inspirationRaw)) {
        require_once __DIR__ . '/gallery-helper.php';
        if (galleryReady($conn)) {
            $inspirationId = (int)$inspirationRaw;
            $insp = $conn->prepare('UPDATE bookings SET inspiration_photo_id=(SELECT id FROM gallery_photos WHERE id=? AND is_published=true) WHERE id=?');
            $insp->bind_param('ii', $inspirationId, $bookingId);
            $insp->execute();
        }
    }
    $bookingStmt->close();

    foreach ($services as $service) {
        $serviceId = (int)$service['id'];
        $price = (float)$service['price'];
        $quantity = (int)($quantities[$serviceId] ?? 1);
        $lineTotal = $price * $quantity;
        $serviceDuration = (int)$service['duration_minutes'];

        $itemStmt = $conn->prepare(
            'INSERT INTO booking_items(
                booking_id,service_id,service_name,unit_price,quantity,line_total,duration_minutes
             ) VALUES (?,?,?,?,?,?,?)'
        );
        $itemStmt->bind_param(
            'iisdidi',
            $bookingId,
            $serviceId,
            $service['service_name'],
            $price,
            $quantity,
            $lineTotal,
            $serviceDuration
        );
        $itemStmt->execute();
        $itemStmt->close();
    }

    reserveCapacitySlot($conn, $date, $time, $bookingId, $duration);
    if(technicianSchedulingEnabled($conn)){
        $tech=(int)($_POST['technician_id']??0);
        if($tech<=0)throw new RuntimeException('Choose an available technician.');
        assignTechnician($conn,$bookingId,$tech,$date,$time,max(60,$duration));
    }
    $collectionAmount=$amount;
    if(facultyReady($conn)){
        $totalCents=(int)round($amount*100);
        $deposit=(getSetting($conn,'deposit_enabled','0')==='1'&&!$amountIsEstimate)?depositCents($totalCents,(int)getSetting($conn,'deposit_amount_centavos','50000')):$totalCents;
        $collectionAmount=$deposit/100;
        $terms=$conn->prepare("INSERT INTO faculty_booking_terms(booking_id,total_centavos,deposit_centavos,payment_mode) VALUES (?,?,?,'live')");
        $terms->bind_param('iii',$bookingId,$totalCents,$deposit);$terms->execute();
    }

    $paymentStmt = $conn->prepare(
        "INSERT INTO payments(booking_id,method,status,amount,reference_number,gateway)
         VALUES (?,?,'To Pay',?,?,'manual')"
    );
    $paymentStmt->bind_param('isds', $bookingId, $paymentMethod, $collectionAmount, $reference);
    $paymentStmt->execute();
    $paymentStmt->close();

    audit(
        $conn,
        'booking_created',
        'booking',
        $bookingId,
        [
            'services' => $summary,
            'date' => $date,
            'time' => $time,
            'source' => $source,
            'estimated_amount' => $amountIsEstimate === 1,
        ]
    );

    createNotification($conn, $userId, 'Booking request received', 'Your booking #' . $bookingId . ' is pending approval.', 'booking-history.php');
    notifyActiveStaff($conn, 'New booking request', 'Booking #' . $bookingId . ' is awaiting approval.', 'admin-bookings.php');
    $conn->commit();
    omgAfterResponse(function () use ($conn, $bookingId) { require_once __DIR__ . '/email-templates.php'; sendBookingEmail($conn, (int)$bookingId, 'received'); });
    $_SESSION['booking_requests'][$requestToken]=$bookingId;
    redirectTo('pay-online.php?id=' . (int)$bookingId . '&new=1');
} catch (Throwable $e) {
    try {
        $conn->rollback();
    } catch (Throwable $ignored) {
    }

    error_log('Booking create: ' . $e->getMessage());

    $lower = strtolower($e->getMessage());
    $message = (
        $e instanceof DomainException ||
        str_contains($lower, 'fully booked') ||
        str_contains($lower, 'closed') ||
        str_contains($lower, 'waiting for confirmation') ||
        str_contains($lower, 'upcoming bookings')
    )
        ? $e->getMessage()
        : 'Booking could not be created.';

    redirectTo(
        'booking.php?date=' . urlencode($date) .
        '&error=' . urlencode($message)
    );
}
