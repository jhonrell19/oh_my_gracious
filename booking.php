<?php
require_once __DIR__ . '/backend/authorization.php';
require_once __DIR__ . '/backend/db.php';
require_once __DIR__ . '/backend/csrf.php';
requireCustomer();
require_once __DIR__.'/backend/late-policy.php';runLatePolicySweep($conn); // auto-cancel bookings past the late grace period
require_once __DIR__.'/backend/technician-helper.php';runTechnicianSweep($conn); // fill schedules ahead and send technician reminders


$_SESSION['booking_requests'] = array_slice($_SESSION['booking_requests'] ?? [], -20, null, true);
$requestToken=bin2hex(random_bytes(24));
$_SESSION['booking_requests'][$requestToken]=null;
require_once __DIR__.'/backend/faculty.php';
$useTechnicians=technicianSchedulingEnabled($conn);
$technicians=$useTechnicians?facultyQuery($conn,"SELECT id,full_name FROM technicians WHERE status='active' ORDER BY full_name"):[];
$depositEnabled=facultyReady($conn)&&getSetting($conn,'deposit_enabled','0')==='1';
$depositAmount=max(0,(int)getSetting($conn,'deposit_amount_centavos','50000'));
$uid = (int)$_SESSION['user_id'];
$profileStmt = $conn->prepare('SELECT phone_number,allergy_notes,phone_verified_at FROM users WHERE id=?');
$profileStmt->bind_param('i', $uid);
$profileStmt->execute();
$profile = $profileStmt->get_result()->fetch_assoc();
$profileStmt->close();
$needsProfile = empty($profile['phone_number']) || trim((string)($profile['allergy_notes'] ?? '')) === '';
// When texting is set up, the mobile number must be verified by SMS before booking.
require_once __DIR__ . '/backend/sms.php';
$needsPhoneCheck = !$needsProfile && phoneVerificationRequired($conn) && empty($profile['phone_verified_at']);

$serviceRows = $conn->query(
    "SELECT id,service_name,category,description,price,price_max,pricing_type,
            duration_minutes,booking_availability,unavailable_reason,display_order,body_area
     FROM services
     WHERE status='active'
     ORDER BY category,display_order,service_name"
)->fetch_all(MYSQLI_ASSOC);
require_once __DIR__ . '/backend/service-area.php';
foreach ($serviceRows as &$serviceRow) $serviceRow['group'] = serviceGroupLabel($serviceRow); // manicure and pedicure are listed apart
unset($serviceRow);
// List categories in the owner's menu order (the first service's position), not alphabetically.
$categoryRank = [];
foreach ($serviceRows as $i => $serviceRow) {
    $key = $serviceRow['group'];
    $categoryRank[$key] = min($categoryRank[$key] ?? PHP_INT_MAX, (int)($serviceRow['display_order'] ?? $i));
}
usort($serviceRows, static function (array $a, array $b) use ($categoryRank): int {
    $ca = $a['group']; $cb = $b['group'];
    return [$categoryRank[$ca], $ca, (int)($a['display_order'] ?? 0), $a['service_name']] <=> [$categoryRank[$cb], $cb, (int)($b['display_order'] ?? 0), $b['service_name']];
});
/** A description worth showing: skip ones that only repeat the service name or its per-nail price. */
function menuDescription(array $s): string {
    $d = trim((string)($s['description'] ?? ''));
    $norm = static fn(string $t): string => trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($t)) ?? '');
    if ($d === '' || str_starts_with($norm($d), $norm((string)$s['service_name']))) return '';
    if (in_array($norm($d), ['nail art add on priced per nail', 'nail care service from the salon menu', 'price range shown in the salon menu', 'price range shown on the salon affordable price list'], true)) return '';
    return $d;
}

$categories = [];
foreach ($serviceRows as $serviceRow) {
    $category = $serviceRow['group'];
    $categories[$category] = true;
}
$categories = array_keys($categories);

require_once __DIR__ . '/backend/gallery-helper.php';
$inspirations = galleryPublished($conn, 60);

require_once __DIR__ . '/backend/paypal-helper.php';
$paypalOn = paypalEnabled($conn); $qrOn = qrphEnabled($conn);
$days = (int)getSetting($conn, 'booking_days_ahead', '90');
$cancelCutoff = (int)getSetting($conn, 'customer_cancel_cutoff_minutes', '15');
$prefInspiration = (int)($_GET['inspiration'] ?? 0);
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
    <link rel="stylesheet" href="css/style.css?v=panel1">
<link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head>
<body>
<?php require __DIR__.'/includes/customer-nav.php'; ?>

<main class="page-wrap narrow">
    <div class="page-heading">
        <div>
            <h1>Book a visit</h1>
            <p>Pick your services, choose a time, then pay online to confirm.</p>
        </div>
    </div>

    <?php if (!empty($_GET['error'])): ?>
        <div class="alert error"><?=h((string)$_GET['error'])?></div>
    <?php endif; ?>

    <?php if ($needsPhoneCheck): ?>
        <div class="alert warning">
            <strong>Verify your mobile number to book.</strong>
            We text you a 6-digit code so the salon can reach you about your appointment.
            <form method="post" action="verify-phone.php" class="inline-form" data-sms-send><?=csrfInput()?><input type="hidden" name="action" value="send"><input type="hidden" name="next" value="booking.php"><button class="btn primary small">Text me the code</button></form>
        </div>
    <?php elseif ($needsProfile): ?>
        <div class="alert warning">
            <strong>One more step before booking.</strong>
            Add your mobile number and any allergies (enter N/A if none) so the salon can prepare safely.
            <a href="account.php?complete=1">Complete my account</a>
        </div>
    <?php else: ?>
        <form id="bookingForm" action="backend/create-booking.php" method="POST" class="panel stack-lg">
            <?=csrfInput()?><input type="hidden" name="booking_request_token" value="<?=h($requestToken)?>">

            <section>
                <div class="section-heading">
                    <div>
                        <h2>1. Choose services</h2>
                        <p>Choose one or more. Manicures and pedicures are listed separately. For nail art, removal and repairs, say if it is for your hands or feet.</p>
                    </div>
                </div>

                <div class="service-filter-bar">
                    <input id="serviceSearch" type="search" placeholder="Search services" aria-label="Search services" autocomplete="off">
                    <select id="categoryFilter" aria-label="Category">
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
                        $category = $s['group'];
                        $area = serviceArea($s);
                        $available = $s['booking_availability'] === 'available';
                        $pricingType = (string)($s['pricing_type'] ?? 'fixed');
                        $searchText = strtolower($s['service_name'] . ' ' . $category . ' ' . $s['category'] . ' ' . ($s['description'] ?? ''));
                        ?>

                        <?php if ($lastCategory !== $category): $lastCategory = $category; ?>
                            <h3 class="service-category-label" data-category-label="<?=h($category)?>">
                                <span class="tip" aria-hidden="true"></span><?=h($category)?>
                            </h3>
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
                                    data-area="<?=h($area)?>"
                                    <?=$available ? '' : 'disabled'?>
                                >
                                <span class="service-text">
                                    <strong><?=h($s['service_name'])?></strong>
                                    <?php if (($menuDesc = menuDescription($s)) !== ''): ?><small><?=h($menuDesc)?></small><?php endif; ?>
                                    <?php if ((int)$s['duration_minutes'] > 0): ?><small>About <?= (int)$s['duration_minutes']?> min</small><?php endif; ?>

                                    <?php if ($pricingType === 'range'): ?>
                                        <small class="range-price-note">You pay the starting price now. The salon confirms the final price on the day.</small>
                                    <?php endif; ?>

                                    <?php if (!$available): ?>
                                        <em>Unavailable<?= $s['unavailable_reason'] ? ': ' . h($s['unavailable_reason']) : ''?></em>
                                    <?php endif; ?>
                                </span>
                                <b class="service-price"><?=h(servicePriceText($s))?></b>
                            </label>

                            <?php if ($area === 'either' && $available): ?>
                                <fieldset class="service-area" data-area-for="<?= (int)$s['id']?>" hidden disabled>
                                    <legend>Where?</legend>
                                    <label><input type="radio" name="service_areas[<?= (int)$s['id']?>]" value="hands" required> Hands</label>
                                    <label><input type="radio" name="service_areas[<?= (int)$s['id']?>]" value="feet"> Feet</label>
                                </fieldset>
                            <?php endif; ?>
                            <?php if ($pricingType === 'per_nail' && $available): ?>
                                <div class="service-quantity">
                                    <label for="qty-<?= (int)$s['id']?>">Nails</label>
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
                    <div hidden>
                        <span>Estimated service time</span>
                        <strong id="durationText">0 min</strong>
                        <small>Consecutive hourly salon slots are reserved for the estimated duration. Actual service time may vary.</small>
                    </div>
                    <div>
                        <span id="totalLabel">No services chosen yet</span>
                        <strong id="totalText">₱0.00</strong>
                        <small id="rangeNotice" class="hidden">For services with a price range, you pay the starting price now.</small>
                    </div>
                </div>
            </section>

            <?php if($useTechnicians):?><section data-technician-step><h2>Choose your technician</h2><label for="bookingTechnician">Technician</label><select id="bookingTechnician" name="technician_id" required><option value="">Choose a technician</option><?php foreach($technicians as $t):?><option value="<?=(int)$t['id']?>"><?=h($t['full_name'])?></option><?php endforeach;?></select><p>Available times reflect working hours, breaks and existing appointments.</p></section><?php endif;?>
            <section>
                <h2>2. Date and booking time</h2>
                <div class="form-grid two">
                    <div class="field">
                        <label for="bookingDate">Date</label>
                        <input id="bookingDate" name="booking_date" type="date"
                               min="<?=date('Y-m-d')?>"
                               max="<?=date('Y-m-d', strtotime('+' . $days . ' days'))?>"
                               value="<?=h($selectedDate)?>" required>
                    </div>
                    <div class="field">
                        <label for="bookingTime">Time</label>
                        <select id="bookingTime" name="booking_time" required>
                            <option value="">Select services and date first</option>
                        </select>
                    </div>
                </div>
                <p class="field-help">Long services reserve all consecutive hourly slots needed. Times crossing lunch, closing time, or a full hour cannot be booked. Salon staff can adjust your schedule when needed.</p>
            </section>

            <section>
                <h2>3. Preferences</h2>
                <p class="field-help">Optional. Pick a photo of our work to show your technician, and add any details.</p>
                <?php if ($inspirations): ?>
                <fieldset class="inspiration-picker"><legend class="visually-hidden">Inspiration photo</legend>
                    <label class="inspiration-none"><input type="radio" name="inspiration_photo_id" value="" <?=$prefInspiration === 0 ? 'checked' : ''?>><span>No photo</span></label>
                    <?php foreach ($inspirations as $ip): $ipid = (int)$ip['id']; ?>
                    <label class="inspiration-option"><input type="radio" name="inspiration_photo_id" value="<?=$ipid?>" data-title="<?=h($ip['title'])?>" <?=$prefInspiration === $ipid ? 'checked' : ''?>><img src="backend/gallery-image.php?id=<?=$ipid?>&amp;thumb=1" alt="" loading="lazy"><span><?=h($ip['title'])?></span></label>
                    <?php endforeach; ?>
                </fieldset>
                <?php endif; ?>
                <div class="field">
                    <label for="bookingNotes">Notes for your technician</label>
                    <textarea id="bookingNotes" name="notes" rows="3" placeholder="Length, shape, colours or anything to change from the photo"></textarea>
                </div>
            </section>

            <section>
                <h2>4. Payment</h2>
                <p>Pay online right after booking. Your booking is confirmed as soon as the payment is received.</p>
                <ul class="pay-methods-info">
                    <?php if ($paypalOn): ?><li><span class="pm-badges"><b class="pm paypal">PayPal</b><b class="pm card">Card</b></span> PayPal account, debit card or credit card</li><?php endif; ?>
                    <?php if ($qrOn): ?><li><span class="pm-badges"><b class="pm gcash">GCash</b><b class="pm qr">QR Ph</b></span> Scan the salon's QR code with GCash, Maya or a bank app</li><?php endif; ?>
                </ul>
                <?php if (!$paypalOn && !$qrOn): ?><p class="alert warning">Online payment is not available right now. You can still book; the salon will contact you about payment.</p><?php endif; ?>
                <p class="field-help" id="payRangeNote" hidden>One of your services has a price range. You pay its starting price now and settle any difference with the receptionist on the day.</p>
            <div class="alert info checkout-policy">
    <strong>Cancellation and payment policy:</strong>
    You can cancel within <?= (int)$cancelCutoff ?> minutes after booking, as long as it is not paid yet.
    After that, contact the salon.
</div>

<?php if($depositEnabled):?><p class="alert info">Online deposit: up to ₱<?=number_format($depositAmount/100,2)?>, deducted from your service total. For a lower-priced booking, pay the full total. Any remaining balance is collected at the salon.</p><?php endif;?>
            </section>

<p id="wizardError" class="alert error" role="alert" hidden></p><div class="wizard-bar"><p id="wizardProgress" role="status"></p><div class="button-row"><button type="button" class="btn secondary" id="wizardBack" hidden>Back</button><button type="button" class="btn primary" id="wizardNext" hidden>Continue</button><button class="btn primary" type="submit">Review booking</button></div></div>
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

        <dt>Inspiration</dt>
        <dd id="reviewDesign"></dd>

        <dt>Payment</dt>
        <dd id="reviewPayment">Online: <?=h(implode(' or ', array_filter([$paypalOn ? 'PayPal' : '', $qrOn ? 'QR Ph (GCash, Maya, banks)' : ''])) ?: 'the salon will contact you')?></dd>

        <dt>Notes</dt>
        <dd id="reviewNotes"></dd>
    </dl>

    <?php if($depositEnabled):?><p id="reviewDeposit" data-deposit-cents="<?=$depositAmount?>"></p><?php endif;?>
    <div class="review-total">
        <span id="reviewTotalLabel">Estimated total</span>
        <strong id="reviewTotal"></strong>
    </div>

    <p id="reviewPriceNote" hidden>
        You pay this starting price now. If the final price is higher, you settle the difference with the receptionist on the day.
    </p>

    <div class="review-actions">
        <button type="button" class="btn secondary" id="editBooking">
            Edit booking
        </button>
        <button type="button" class="btn primary" id="confirmBooking">
            Confirm and pay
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
    border: 1px solid #eadcd6;
    border-radius: 20px;
    background: #fffaf8;
    color: #2b1d22;
    box-shadow: 0 20px 60px rgba(92, 42, 60, .18);
}

#bookingReview::backdrop {
    background: rgba(43, 29, 34, .45);
}

#bookingReview h2 {
    margin: 0 0 12px;
    color: #5c2a3c;
}

#bookingReview p {
    line-height: 1.6;
    color: #5a4249;
}

#bookingReview .review-details {
    background: #fff;
    border: 1px solid #f1e7e3;
    border-radius: 14px;
    padding: 16px;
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
    color: #8e4b5f;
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
    border-top: 1px solid #eadcd6;
    font-size: 1.15rem;
    color: #5c2a3c;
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
<?php if (!$needsProfile && !$needsPhoneCheck): ?>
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
    const picked = checks.filter(c => c.checked && !c.disabled).length;
    totalLabel.textContent = picked === 0 ? 'No services chosen yet' : (hasRange ? 'Estimated starting total' : 'Estimated total') + ' for ' + picked + (picked === 1 ? ' service' : ' services');
    rangeNotice.classList.toggle('hidden', !hasRange);
    durationEl.textContent = duration > 0 ? '~' + duration + ' min' : 'Varies';
    durationEl.closest('div').hidden = duration === 0; // nothing useful to say until services carry durations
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
            const option = new Option(slot.available && data.estimated_duration > 0 ? slot.label + ' (ends ' + slot.end_time + ')' : slot.label, slot.value);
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
// Nail art, removal and repairs: ask hands or feet, and pick it for the customer when only one is booked.
const areaSets = [...document.querySelectorAll('.service-area')];
function syncAreas() {
    const booked = new Set(checks.filter(c => c.checked && ['hands', 'feet'].includes(c.dataset.area)).map(c => c.dataset.area));
    const only = booked.size === 1 ? [...booked][0] : '';
    areaSets.forEach(set => {
        const check = checks.find(c => c.value === set.dataset.areaFor), on = check.checked && !check.disabled;
        set.hidden = !on; set.disabled = !on;
        if (!on) { set.querySelectorAll('input').forEach(r => { r.checked = false; }); delete set.dataset.touched; return; }
        if (!set.dataset.touched) set.querySelectorAll('input').forEach(r => { r.checked = r.value === only; });
    });
    document.getElementById('payRangeNote').hidden = !checks.some(c => c.checked && c.dataset.pricingType === 'range');
}
areaSets.forEach(set => set.addEventListener('change', () => { set.dataset.touched = '1'; }));
checks.forEach(check => check.addEventListener('change', syncAreas)); syncAreas();
function areaOf(check) {
    if (check.dataset.area !== 'either') return check.dataset.area;
    return document.querySelector('.service-area[data-area-for="' + check.value + '"] input:checked')?.value || '';
}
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

        const area = areaOf(check);

        item.textContent =
            (area ? (area === 'hands' ? 'Hands: ' : 'Feet: ') : '') + name +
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

    reviewText('reviewTime', timeEl.selectedOptions[0].textContent.split(' — ')[0]);
    reviewText('reviewDuration', durationEl.textContent);

    const inspiration = bookingForm.querySelector('[name="inspiration_photo_id"]:checked');
    reviewText('reviewDesign', inspiration && inspiration.value ? inspiration.dataset.title : 'None');

    const notes = bookingForm.querySelector('[name="notes"]').value.trim();
    reviewText('reviewNotes', notes || 'None');
    confirmBookingButton.textContent = 'Confirm and pay';

    reviewText('reviewTotalLabel', totalLabel.textContent);
    reviewText('reviewTotal', totalEl.textContent);
    const deposit=document.getElementById('reviewDeposit');
    if(deposit){const range=checks.some(c=>c.checked&&c.dataset.pricingType==='range');const total=checks.filter(c=>c.checked).reduce((sum,c)=>sum+Math.round(Number(c.dataset.price)*100)*quantityFor(c),0);const due=Math.min(total,Number(deposit.dataset.depositCents));deposit.textContent=range?'You pay the starting price now.':'Initial payment: ₱'+(due/100).toFixed(2)+' · Remaining at salon: ₱'+((total-due)/100).toFixed(2);}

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
    confirmBookingButton.textContent = 'Confirm and pay';
    editBookingButton.disabled = false;
    reviewButton.disabled = false;

    if (reviewDialog.open) reviewDialog.close();
});

filterServices();
updateSummary();
</script>
<?php endif; ?>
<script src="js/site-ui.js?v=7" defer></script><script src="js/booking-wizard.js?v=2" defer></script><?php if ($needsPhoneCheck): ?><script src="js/sms-code.js?v=1" defer></script><?php endif; ?></body><script>
function goBack() {
    if (window.history.length > 1) {
        window.history.back();
    } else {
        window.location.href = 'user-dashboard.php';
    }
}
</script>
</html>
