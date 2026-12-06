<?php
require_once __DIR__ . '/backend/authorization.php';
require_once __DIR__ . '/backend/db.php';
require_once __DIR__ . '/backend/csrf.php';
requireCustomer();
require_once __DIR__.'/backend/late-policy.php';runLatePolicySweep($conn); // auto-cancel bookings past the late grace period


$_SESSION['booking_requests'] = array_slice($_SESSION['booking_requests'] ?? [], -20, null, true);
$requestToken=bin2hex(random_bytes(24));
$_SESSION['booking_requests'][$requestToken]=null;
require_once __DIR__.'/backend/faculty.php';
$useTechnicians=technicianSchedulingEnabled($conn);
$technicians=$useTechnicians?facultyQuery($conn,"SELECT id,full_name FROM technicians WHERE status='active' ORDER BY full_name"):[];
$depositEnabled=facultyReady($conn)&&getSetting($conn,'deposit_enabled','0')==='1';
$depositAmount=max(0,(int)getSetting($conn,'deposit_amount_centavos','50000'));
$uid = (int)$_SESSION['user_id'];
$profileStmt = $conn->prepare('SELECT phone_number FROM users WHERE id=?');
$profileStmt->bind_param('i', $uid);
$profileStmt->execute();
$profile = $profileStmt->get_result()->fetch_assoc();
$profileStmt->close();
$needsProfile = empty($profile['phone_number']);

$serviceRows = $conn->query(
    "SELECT id,service_name,category,description,price,price_max,pricing_type,
            duration_minutes,booking_availability,unavailable_reason
     FROM services
     WHERE status='active'
     ORDER BY category,display_order,service_name"
)->fetch_all(MYSQLI_ASSOC);

$categories = [];
foreach ($serviceRows as $serviceRow) {
    $category = trim((string)$serviceRow['category']) ?: 'General';
    $categories[$category] = true;
}
$categories = array_keys($categories);

$designStmt = $conn->prepare(
    'SELECT id,design_name,nail_color,nail_shape,nail_finish
     FROM saved_designs
     WHERE user_id=?
     ORDER BY created_at DESC'
);
$designStmt->bind_param('i', $uid);
$designStmt->execute();
$designs = $designStmt->get_result();

$days = (int)getSetting($conn, 'booking_days_ahead', '90');
$cancelCutoff = (int)getSetting($conn, 'customer_cancel_cutoff_minutes', '15');
$prefDesign = (int)($_GET['design_id'] ?? 0);
$selectedDate = (string)($_GET['date'] ?? date('Y-m-d'));

function servicePriceText(array $service): string
{
    $price = (float)$service['price'];
    $type = (string)($service['pricing_type'] ?? 'fixed');
    $max = isset($service['price_max']) ? (float)$service['price_max'] : 0.0;

    if ($type === 'per_nail') {
        return '₱' . number_format($price, 2) . ' / nail';
    }

    if ($type === 'range' && $max > $price) {
        return '₱' . number_format($price, 2) . ' – ₱' . number_format($max, 2);
    }

    return '₱' . number_format($price, 2);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Book Appointment | Oh My Gracious</title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body>
<header class="navbar">
    <div class="logo"><img src="assets/oh-my-gracious-logo.png" class="salon-logo-image" alt="" loading="eager"><span class="salon-brand-title">Oh My Gracious</span></div>
    <nav>
        <a href="user-dashboard.php">Dashboard</a>
        <a class="active" href="booking.php">Book</a>
        <a href="booking-history.php">History</a>
        <a href="saved-designs.php">Saved Designs</a>
        <a href="account.php">My Account</a>
        <a href="logout.php" class="logout-btn">Logout</a>
    </nav>
</header>

<main class="page-wrap narrow">
    <div style="margin-bottom: 20px;">
    <button type="button" class="btn secondary" onclick="goBack()">
        ← Back
    </button>
</div>
    <div class="page-heading">
        <div>
            <p class="eyebrow">APPOINTMENTS</p>
            <h1>Book your salon visit</h1>
            <p>Select one or more available services, then choose a fixed booking time with remaining salon capacity.</p>
        </div>
    </div>

    <?php if (!empty($_GET['error'])): ?>
        <div class="alert error"><?=h((string)$_GET['error'])?></div>
    <?php endif; ?>

    <?php if ($needsProfile): ?>
        <div class="alert warning">
            <strong>Complete your contact profile first.</strong>
            Google-created accounts must add a contact number before booking.
            <a href="account.php?complete=1">Open My Account</a>.
        </div>
    <?php else: ?>
        <form id="bookingForm" action="backend/create-booking.php" method="POST" class="panel stack-lg">
            <?=csrfInput()?><input type="hidden" name="booking_request_token" value="<?=h($requestToken)?>">

            <section>
                <div class="section-heading">
                    <div>
                        <h2>1. Choose services</h2>
                        <p>Prices below are managed by the salon owner. Per-nail services let you choose 1–10 nails.</p>
                    </div>
                </div>

                <div class="service-filter-bar">
                    <input id="serviceSearch" type="search" placeholder="Search services…" autocomplete="off">
                    <select id="categoryFilter">
                        <option value="">All categories</option>
                        <?php foreach ($categories as $category): ?>
                            <option value="<?=h($category)?>"><?=h($category)?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="service-grid" id="serviceGrid">
                    <?php $lastCategory = null; ?>
                    <?php foreach ($serviceRows as $s): ?>
                        <?php
                        $category = trim((string)$s['category']) ?: 'General';
                        $available = $s['booking_availability'] === 'available';
                        $pricingType = (string)($s['pricing_type'] ?? 'fixed');
                        $searchText = strtolower($s['service_name'] . ' ' . $category . ' ' . ($s['description'] ?? ''));
                        ?>

                        <?php if ($lastCategory !== $category): $lastCategory = $category; ?>
                            <div class="service-category-label" data-category-label="<?=h($category)?>">
                                <?=h($category)?>
                            </div>
                        <?php endif; ?>

                        <div class="service-option <?=$available ? '' : 'unavailable'?>"
                             data-service-card
                             data-category="<?=h($category)?>"
                             data-search="<?=h($searchText)?>">
                            <label class="service-main">
                                <input
                                    class="service-check"
                                    type="checkbox"
                                    name="service_ids[]"
                                    value="<?= (int)$s['id']?>"
                                    data-price="<?=h((string)$s['price'])?>"
                                    data-duration="<?= (int)$s['duration_minutes']?>"
                                    data-pricing-type="<?=h($pricingType)?>"
                                    <?=$available ? '' : 'disabled'?>
                                >
                                <span>
                                    <strong><?=h($s['service_name'])?></strong>
                                    <small><?=h((string)$s['description'])?></small>
                                    <b><?=h(servicePriceText($s))?><?= (int)$s['duration_minutes'] > 0 ? ' · ~' . (int)$s['duration_minutes'] . ' min' : ''?></b>

                                    <?php if ($pricingType === 'range'): ?>
                                        <small class="range-price-note">Final price is confirmed by the salon based on the service required.</small>
                                    <?php endif; ?>

                                    <?php if (!$available): ?>
                                        <em>Unavailable<?= $s['unavailable_reason'] ? ' — ' . h($s['unavailable_reason']) : ''?></em>
                                    <?php endif; ?>
                                </span>
                            </label>

                            <?php if ($pricingType === 'per_nail' && $available): ?>
                                <div class="service-quantity">
                                    <label for="qty-<?= (int)$s['id']?>">Number of nails</label>
                                    <input
                                        id="qty-<?= (int)$s['id']?>"
                                        class="service-qty"
                                        type="number"
                                        name="service_quantities[<?= (int)$s['id']?>]"
                                        min="1"
                                        max="10"
                                        value="1"
                                        data-service-id="<?= (int)$s['id']?>"
                                        disabled
                                    >
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div id="noServiceMatches" class="empty-state compact-empty hidden">
                    No services match your search.
                </div>

                <div class="booking-summary">
                    <div>
                        <span>Estimated service time</span>
                        <strong id="durationText">0 min</strong>
                        <small>Consecutive hourly salon slots are reserved for the estimated duration. Actual service time may vary.</small>
                    </div>
                    <div>
                        <span id="totalLabel">Estimated total</span>
                        <strong id="totalText">₱0.00</strong>
                        <small id="rangeNotice" class="hidden">Range-priced services use the minimum shown price until the salon confirms the final amount.</small>
                    </div>
                </div>
            </section>

            <?php if($useTechnicians):?><section data-technician-step><h2>Choose your technician</h2><label for="bookingTechnician">Technician</label><select id="bookingTechnician" name="technician_id" required><option value="">Choose a technician</option><?php foreach($technicians as $t):?><option value="<?=(int)$t['id']?>"><?=h($t['full_name'])?></option><?php endforeach;?></select><p>Available times reflect working hours, breaks and existing appointments.</p></section><?php endif;?>
            <section>
                <h2>2. Date and booking time</h2>
                <div class="form-grid two">
                    <div class="field">
                        <label>Date</label>
                        <input id="bookingDate" name="booking_date" type="date"
                               min="<?=date('Y-m-d')?>"
                               max="<?=date('Y-m-d', strtotime('+' . $days . ' days'))?>"
                               value="<?=h($selectedDate)?>" required>
                    </div>
                    <div class="field">
                        <label>Available Time</label>
                        <select id="bookingTime" name="booking_time" required>
                            <option value="">Select services and date first</option>
                        </select>
                    </div>
                </div>
                <p class="field-help">Long services reserve all consecutive hourly slots needed. Times crossing lunch, closing time, or a full hour cannot be booked. Salon staff can adjust your schedule when needed.</p>
            </section>

            <section>
                <h2>3. Design preference</h2>
                <div class="form-grid two">
                    <div class="field">
                        <label>Saved AR Design</label>
                        <select name="selected_design_id">
                            <option value="">No saved design</option>
                            <?php while ($d = $designs->fetch_assoc()): ?>
                                <option value="<?= (int)$d['id']?>" <?=$prefDesign === (int)$d['id'] ? 'selected' : ''?>>
                                    <?=h($d['design_name'] . ' — ' . $d['nail_shape'] . ' ' . $d['nail_finish'])?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label>Notes</label>
                        <textarea name="notes" rows="3" placeholder="Length, colors, special requests, etc."></textarea>
                    </div>
                </div>
            </section>

            <section>
                <h2>4. Payment</h2>
                <input type="hidden" name="payment_method" value="Cash">
                <div class="payment-option static-payment">
                    <span>
                        <strong>Pay at Salon</strong>
                        <small>Submit your appointment first. To confirm it faster, pay a fixed-price booking online right away from Booking History; staff verify the payment and confirm your booking. Or pay at the salon. Services with estimated prices are paid at the salon after the final price is confirmed.</small>
                    </span>
                </div>
            </section>

            <div class="alert warning checkout-policy">
    <strong>Cancellation and payment policy:</strong>
    Customers may cancel until <?= (int)$cancelCutoff ?>
    minutes before their appointment.
    Ongoing appointments cannot be cancelled online.
</div>

<?php if($depositEnabled):?><p class="alert info">Online deposit: up to ₱<?=number_format($depositAmount/100,2)?>, deducted from your service total. For a lower-priced booking, pay the full total. Any remaining balance is collected at the salon. Estimated services are paid at the salon.</p><?php endif;?>
<p id="wizardProgress" role="status"></p><div class="button-row"><button type="button" class="btn secondary" id="wizardBack" hidden>Previous step</button><button type="button" class="btn primary" id="wizardNext" hidden>Continue</button><button class="btn primary full" type="submit">Review Booking</button></div>
</form>
    <?php endif; ?>
</main>
<dialog id="bookingReview" aria-labelledby="bookingReviewTitle">
    <h2 id="bookingReviewTitle">Review your booking</h2>
    <p>Please double-check your details before confirming.</p>

    <h3>Selected services</h3>
    <ul id="reviewServices"></ul>

    <dl class="review-details">
        <dt>Date</dt>
        <dd id="reviewDate"></dd>

        <dt>Time</dt>
        <dd id="reviewTime"></dd>

        <dt>Estimated duration</dt>
        <dd id="reviewDuration"></dd>

        <dt>Saved design</dt>
        <dd id="reviewDesign"></dd>

        <dt>Payment method</dt>
        <dd>Pay at Salon</dd>

        <dt>Notes</dt>
        <dd id="reviewNotes"></dd>
    </dl>

    <?php if($depositEnabled):?><p id="reviewDeposit" data-deposit-cents="<?=$depositAmount?>"></p><?php endif;?>
    <div class="review-total">
        <span id="reviewTotalLabel">Estimated total</span>
        <strong id="reviewTotal"></strong>
    </div>

    <p id="reviewPriceNote" hidden>
        This is a starting estimate. The salon will confirm the final price.
    </p>

    <p>Your appointment remains subject to salon approval.</p>

    <div class="review-actions">
        <button type="button" class="btn secondary" id="editBooking">
            Go Back & Edit
        </button>
        <button type="button" class="btn primary" id="confirmBooking">
            Confirm Booking
        </button>
    </div>
</dialog>

<style>
#bookingReview {
    width: min(560px, calc(100vw - 32px));
    max-height: 85vh;
    overflow-y: auto;
    box-sizing: border-box;
    margin: auto;
    padding: 28px;
    border: 1px solid #79575f;
    border-radius: 20px;
    background: #292123;
    color: #fff;
    box-shadow: 0 20px 70px rgba(0, 0, 0, .4);
}

#bookingReview::backdrop {
    background: rgba(0, 0, 0, .7);
}

#bookingReview h2 {
    margin: 0 0 12px;
    color: #f0c5cf;
}

#bookingReview p {
    line-height: 1.6;
}

#reviewServices {
    padding-left: 22px;
}

#reviewServices li {
    margin-bottom: 10px;
    overflow-wrap: anywhere;
}

#bookingReview .review-details {
    display: grid;
    grid-template-columns: 1fr 1.5fr;
    gap: 12px 16px;
    margin: 24px 0;
}

#bookingReview dt {
    color: #e4b7c2;
    font-weight: 600;
}

#bookingReview dd {
    margin: 0;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

#bookingReview .review-total {
    display: flex;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 12px;
    padding: 18px 0;
    border-top: 1px solid #79575f;
    font-size: 1.15rem;
}

#bookingReview .review-actions {
    display: flex;
    justify-content: flex-end;
    flex-wrap: wrap;
    gap: 12px;
    margin-top: 24px;
}

@media (max-width: 480px) {
    #bookingReview {
        padding: 20px;
    }

    #bookingReview .review-actions .btn {
        width: 100%;
    }
}
</style>
<?php if (!$needsProfile): ?>
<script>
const checks = [...document.querySelectorAll('.service-check')];
const quantities = [...document.querySelectorAll('.service-qty')];
const dateEl = document.getElementById('bookingDate');
const timeEl = document.getElementById('bookingTime');
const technicianEl = document.getElementById('bookingTechnician');
let availabilityRequest=0;
const totalEl = document.getElementById('totalText');
const totalLabel = document.getElementById('totalLabel');
const durationEl = document.getElementById('durationText');
const rangeNotice = document.getElementById('rangeNotice');
const searchEl = document.getElementById('serviceSearch');
const categoryEl = document.getElementById('categoryFilter');
const noMatches = document.getElementById('noServiceMatches');

function selectedIds() {
    return checks.filter(c => c.checked).map(c => c.value);
}

function quantityFor(check) {
    if (check.dataset.pricingType !== 'per_nail') return 1;
    const input = document.querySelector('.service-qty[data-service-id="' + check.value + '"]');
    if (!input) return 1;
    return Math.max(1, Math.min(10, Number(input.value) || 1));
}

function updateSummary() {
    let total = 0;
    let duration = 0;
    let hasRange = false;

    checks.forEach(check => {
        const qty = document.querySelector('.service-qty[data-service-id="' + check.value + '"]');
        if (qty) qty.disabled = !check.checked;

        if (check.checked) {
            total += Number(check.dataset.price) * quantityFor(check);
            duration += Number(check.dataset.duration) * (check.dataset.pricingType === 'per_nail' ? quantityFor(check) : 1);
            if (check.dataset.pricingType === 'range') hasRange = true;
        }
    });

    totalEl.textContent = (hasRange ? 'From ' : '') + '₱' + total.toFixed(2);
    totalLabel.textContent = hasRange ? 'Estimated starting total' : 'Estimated total';
    rangeNotice.classList.toggle('hidden', !hasRange);
    durationEl.textContent = duration > 0 ? '~' + duration + ' min' : 'Varies';
    loadTimes();
}

async function loadTimes() {
    const request=++availabilityRequest;
    const ids = selectedIds();
    timeEl.innerHTML = '<option value="">Loading availability…</option>';

    if (!ids.length || !dateEl.value || (technicianEl && !technicianEl.value)) {
        timeEl.innerHTML = '<option value="">Select services and date first</option>';
        return;
    }

    const selectedServices = ids.join(',');
    try {
        const response = await fetch(
            'backend/available-times.php?date=' + encodeURIComponent(dateEl.value) +
            '&technician_id=' + encodeURIComponent(technicianEl?.value || '') +
            '&service_ids=' + ids.join(',') +
            checks.filter(c => c.checked && c.dataset.pricingType === 'per_nail').map(c => '&service_quantities[' + encodeURIComponent(c.value) + ']=' + quantityFor(c)).join('')
        );
        const data = await response.json();
        if(request!==availabilityRequest)return;
        timeEl.innerHTML = '';

        if (data.status !== 'success') {
            timeEl.innerHTML = '<option value="">' + (data.message || 'Availability unavailable') + '</option>';
            return;
        }

        timeEl.append(new Option('Select booking time', ''));
        data.times.forEach(slot => {
            const option = new Option(slot.available ? slot.label + ' (ends ' + slot.end_time + ')' : slot.label, slot.value);
            option.disabled = !slot.available;
            timeEl.append(option);
        });
    } catch (error) {
        if(request!==availabilityRequest)return;
        timeEl.innerHTML = '<option value="">Availability unavailable</option>';
    }
}

function filterServices() {
    const query = searchEl.value.trim().toLowerCase();
    const category = categoryEl.value;
    const cards = [...document.querySelectorAll('[data-service-card]')];
    let visible = 0;

    cards.forEach(card => {
        const matchesText = !query || card.dataset.search.includes(query);
        const matchesCategory = !category || card.dataset.category === category;
        const show = matchesText && matchesCategory;
        card.classList.toggle('hidden', !show);
        if (show) visible++;
    });

    document.querySelectorAll('[data-category-label]').forEach(label => {
        const categoryName = label.dataset.categoryLabel;
        const anyVisible = cards.some(card =>
            !card.classList.contains('hidden') && card.dataset.category === categoryName
        );
        label.classList.toggle('hidden', !anyVisible);
    });

    noMatches.classList.toggle('hidden', visible !== 0);
}

checks.forEach(check => check.addEventListener('change', updateSummary));
quantities.forEach(input => input.addEventListener('input', updateSummary));
dateEl.addEventListener('change', loadTimes);
technicianEl?.addEventListener('change',loadTimes);
searchEl.addEventListener('input', filterServices);
categoryEl.addEventListener('change', filterServices);

const bookingForm = document.getElementById('bookingForm');
const reviewDialog = document.getElementById('bookingReview');
const editBookingButton = document.getElementById('editBooking');
const confirmBookingButton = document.getElementById('confirmBooking');
const reviewButton = bookingForm.querySelector('button[type="submit"]');

let bookingConfirmed = false;
let bookingSubmitting = false;

function reviewText(id, value) {
    document.getElementById(id).textContent = value;
}

function fillBookingReview() {
    const serviceList = document.getElementById('reviewServices');
    serviceList.replaceChildren();

    checks.filter(check => check.checked && !check.disabled).forEach(check => {
        const card = check.closest('[data-service-card]');
        const name = card.querySelector('.service-main strong').textContent.trim();
        const quantity = quantityFor(check);
        const amount = Number(check.dataset.price) * quantity;
        const isRange = check.dataset.pricingType === 'range';
        const isPerNail = check.dataset.pricingType === 'per_nail';

        const item = document.createElement('li');

        item.textContent =
            name +
            (isPerNail ? ' — ' + quantity + ' nail(s)' : '') +
            ' — ' +
            (isRange ? 'From ' : '') +
            '₱' + amount.toLocaleString('en-PH', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            });

        serviceList.append(item);
    });

    // Build a local date so timezone conversion cannot change the day.
    const [year, month, day] = dateEl.value.split('-').map(Number);
    const date = new Date(year, month - 1, day);

    reviewText('reviewDate', date.toLocaleDateString('en-PH', {
        weekday: 'long',
        year: 'numeric',
        month: 'long',
        day: 'numeric'
    }));

    reviewText('reviewTime', timeEl.selectedOptions[0].textContent);
    reviewText('reviewDuration', durationEl.textContent);

    const design = bookingForm.querySelector('[name="selected_design_id"]');
    reviewText('reviewDesign', design.selectedOptions[0].textContent.trim());

    const notes = bookingForm.querySelector('[name="notes"]').value.trim();
    reviewText('reviewNotes', notes || 'None');

    reviewText('reviewTotalLabel', totalLabel.textContent);
    reviewText('reviewTotal', totalEl.textContent);
    const deposit=document.getElementById('reviewDeposit');
    if(deposit){const range=checks.some(c=>c.checked&&c.dataset.pricingType==='range');const total=checks.filter(c=>c.checked).reduce((sum,c)=>sum+Math.round(Number(c.dataset.price)*100)*quantityFor(c),0);const due=Math.min(total,Number(deposit.dataset.depositCents));deposit.textContent=range?'Estimated-price services: pay at the salon.':'Initial payment: ₱'+(due/100).toFixed(2)+' · Remaining at salon: ₱'+((total-due)/100).toFixed(2);}

    document.getElementById('reviewPriceNote').hidden =
        !checks.some(check =>
            check.checked && check.dataset.pricingType === 'range'
        );
}

bookingForm.addEventListener('submit', event => {
    if (bookingSubmitting) {
        event.preventDefault();
        return;
    }

    if (!checks.some(check => check.checked && !check.disabled)) {
        event.preventDefault();
        bookingConfirmed = false;
        alert('Select at least one available service.');
        return;
    }

    if (!timeEl.value || timeEl.selectedOptions[0]?.disabled) {
        event.preventDefault();
        bookingConfirmed = false;
        alert('Please select an available booking time.');
        return;
    }

    if (!bookingConfirmed) {
        event.preventDefault();
        fillBookingReview();

        if (!reviewDialog.open) {
            reviewDialog.showModal();
            editBookingButton.focus();
        }

        return;
    }

    // Allow the normal POST with the existing CSRF token and form fields.
    bookingSubmitting = true;
    confirmBookingButton.disabled = true;
    confirmBookingButton.textContent = 'Submitting…';
    editBookingButton.disabled = true;
    reviewButton.disabled = true;
});

editBookingButton.addEventListener('click', () => {
    reviewDialog.close();
});

reviewDialog.addEventListener('close', () => {
    if (!bookingSubmitting) {
        bookingConfirmed = false;
        reviewButton.focus();
    }
});

confirmBookingButton.addEventListener('click', () => {
    if (bookingSubmitting) return;

    if (!bookingForm.reportValidity()) {
        reviewDialog.close();
        return;
    }

    bookingConfirmed = true;
    bookingForm.requestSubmit();
});

// Restore usable buttons if the customer returns with browser Back.
window.addEventListener('pageshow', () => {
    bookingConfirmed = false;
    bookingSubmitting = false;
    confirmBookingButton.disabled = false;
    confirmBookingButton.textContent = 'Confirm Booking';
    editBookingButton.disabled = false;
    reviewButton.disabled = false;

    if (reviewDialog.open) reviewDialog.close();
});

filterServices();
updateSummary();
</script>
<?php endif; ?>
<script src="js/site-ui.js?v=2" defer></script><script src="js/booking-wizard.js" defer></script></body><script>
function goBack() {
    if (window.history.length > 1) {
        window.history.back();
    } else {
        window.location.href = 'user-dashboard.php';
    }
}
</script>
</html>
