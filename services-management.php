<?php
require_once __DIR__ . '/backend/authorization.php';
require_once __DIR__ . '/backend/db.php';
require_once __DIR__ . '/backend/csrf.php';
requireSuperAdmin();

$message = '';
$type = 'success';

function normalizePricingType(string $value): string
{
    return in_array($value, ['fixed', 'per_nail', 'range'], true) ? $value : 'fixed';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save') {
        $id = (int)($_POST['service_id'] ?? 0);
        $name = trim((string)($_POST['service_name'] ?? ''));
        $category = trim((string)($_POST['category'] ?? 'General'));
        $desc = trim((string)($_POST['description'] ?? ''));
        $price = (float)($_POST['price'] ?? 0);
        $pricingType = normalizePricingType((string)($_POST['pricing_type'] ?? 'fixed'));
        $priceMaxRaw = trim((string)($_POST['price_max'] ?? ''));
        $priceMax = null;
        $duration = max(0, (int)($_POST['duration_minutes'] ?? 0));
        $area = stripos($category, 'nail') !== false && in_array($_POST['body_area'] ?? '', ['hands', 'feet'], true) ? (string)$_POST['body_area'] : null;
        $status = in_array($_POST['status'] ?? 'active', ['active', 'inactive'], true)
            ? (string)$_POST['status']
            : 'active';

        if ($pricingType === 'range') {
            $priceMax = $priceMaxRaw === '' ? null : (float)$priceMaxRaw;
        }

        if ($name === '' || mb_strlen($name)>160 || $category === '' || !is_finite($price) || $price < 0 || $duration > 720) {
            $message = 'Enter a valid category, service name, and price.';
            $type = 'error';
        } elseif ($pricingType === 'per_nail' && !preg_match('/nail|manicure|pedicure/i',$category.' '.$name)) {
            $message='Per-nail pricing is only available for nail services.';$type='error';
        } elseif ($pricingType === 'range' && ($priceMax === null || !is_finite($priceMax) || $priceMax < $price)) {
            $message = 'Range-priced services need a maximum price equal to or higher than the starting price.';
            $type = 'error';
        } else {
            try {
                if ($id > 0) {
                    $stmt = $conn->prepare(
                        'UPDATE services
                         SET service_name=?,category=?,description=?,price=?,price_max=?,pricing_type=?,duration_minutes=?,status=?,body_area=?
                         WHERE id=?'
                    );
                    $stmt->bind_param(
                        'sssddsissi',
                        $name,
                        $category,
                        $desc,
                        $price,
                        $priceMax,
                        $pricingType,
                        $duration,
                        $status,
                        $area,
                        $id
                    );
                    $stmt->execute();
                    $stmt->close();
                    audit($conn, 'service_updated', 'service', $id);
                } else {
                    $availability = 'available';
                    $stmt = $conn->prepare(
                        'INSERT INTO services(
                            service_name,category,description,price,price_max,pricing_type,
                            duration_minutes,status,booking_availability,body_area,display_order
                         ) VALUES (?,?,?,?,?,?,?,?,?,?,999)'
                    );
                    $stmt->bind_param(
                        'sssddsisss',
                        $name,
                        $category,
                        $desc,
                        $price,
                        $priceMax,
                        $pricingType,
                        $duration,
                        $status,
                        $availability,
                        $area
                    );
                    $stmt->execute();
                    $newId = (int)$conn->insert_id;
                    $stmt->close();
                    audit($conn, 'service_created', 'service', $newId);
                }

                $message = 'Service saved.';
            } catch (Throwable $e) {
                error_log('Service save: ' . $e->getMessage());
                $message = 'Service could not be saved. The service name may already exist.';
                $type = 'error';
            }
        }
    }
}

$search=trim((string)($_GET['q']??''));
$serviceQuery=$conn->prepare('SELECT * FROM services WHERE LOWER(service_name) LIKE ? OR LOWER(category) LIKE ? OR LOWER(description) LIKE ? ORDER BY category,display_order,service_name');
$like='%'.mb_strtolower($search).'%';$serviceQuery->bind_param('sss',$like,$like,$like);$serviceQuery->execute();$services=$serviceQuery->get_result();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Services & Pricing | Oh My Gracious</title>
    <link rel="stylesheet" href="css/style.css?v=panel1">
<link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head>
<body>
<?php require __DIR__.'/includes/owner-nav.php'; ?>

<main class="page-wrap">
    <div class="page-heading">
        <div>
            
            <h1>Services and prices</h1>
            <p>These prices are fully owner-managed. Use Fixed for normal services, Per Nail for nail-art charges, and Range when the final price depends on the client's condition or service requirement.</p>
        </div>
        <button class="btn primary" type="button" onclick="document.getElementById('addServiceDialog').showModal()">Add Service</button>
    </div>

    <?php if ($message): ?>
        <div class="alert <?=$type?>"><?=h($message)?></div>
    <?php endif; ?>

<dialog id="addServiceDialog" aria-labelledby="addServiceTitle"><h2 id="addServiceTitle">Add Service</h2><button type="button" class="btn secondary" onclick="this.closest('dialog').close()">Close</button>
        <form method="POST" class="form-grid four">
            <?=csrfInput()?>
            <input type="hidden" name="action" value="save">

            <div class="field">
                <label>Category</label>
                <input name="category" value="General" required>
            </div>

            <div class="field">
                <label>Name</label>
                <input name="service_name" required>
            </div>

            <div class="field">
                <label>Hands or feet</label>
                <select name="body_area"><option value="">Either / not a nail service</option><option value="hands">Hands (manicure)</option><option value="feet">Feet (pedicure)</option></select>
                <small>For nail services only.</small>
            </div>

            <div class="field">
                <label>Pricing Type</label>
                <select name="pricing_type" class="pricing-type-select">
                    <option value="fixed">Fixed</option>
                    <option value="per_nail">Per Nail</option>
                    <option value="range">Price Range</option>
                </select>
            </div>

            <div class="field">
                <label>Price / Starting Price (PHP)</label>
                <input name="price" type="number" min="0" step="0.01" required>
            </div>

            <div class="field">
                <label>Maximum Price (PHP)</label>
                <input name="price_max" type="number" min="0" step="0.01" placeholder="Only for ranges">
            </div>

            <div class="field">
                <label>Estimated Minutes</label>
                <input name="duration_minutes" type="number" min="0" step="15" value="0">
                <small>Optional only. 0 = varies.</small>
            </div>

            <div class="field">
                <label>Catalog Status</label>
                <select name="status">
                    <option value="active">Active</option>
                    <option value="inactive">Inactive</option>
                </select>
            </div>

            <div class="field">
                <label>Description</label>
                <input name="description">
            </div>

            <div class="span-4">
                <button class="btn primary">Add Service</button>
            </div>
        </form>
    </dialog>

    <section class="panel">
        <div class="section-heading">
            <div>
                <h2>Current Services</h2>
                <p class="muted">Price changes apply to future bookings only. Existing bookings keep the price they were made with.</p>
            </div>
        </div>
        <form method="get" class="list-toolbar" role="search">
            <label class="search-field"><span class="sr-only">Search services</span><input type="search" name="q" value="<?=h($search)?>" placeholder="Search service or category" data-filter-table="#servicesTable" data-filter-count="#servicesCount" data-filter-noun="service"></label>
            <p class="list-count" id="servicesCount" aria-live="polite"></p>
        </form>

        <div class="table-scroll">
            <table id="servicesTable" data-bulk-save="services">
                <thead>
                <tr>
                    <th>Category</th>
                    <th>Service</th>
                    <th>Hands or feet</th>
                    <th>Description</th>
                    <th>Pricing</th>
                    <th>Price</th>
                    <th>Max</th>
                    <th>Est. Time</th>
                    <th class="hidden">Catalog</th>
                    <th>Booking Availability</th>
                    <th>Update</th>
                </tr>
                </thead>
                <tbody>
                <?php while ($s = $services->fetch_assoc()): ?>
                    <?php $formId = 'service-form-' . (int)$s['id']; ?>
                    <tr>
                        <td><input form="<?=$formId?>" name="category" value="<?=h($s['category'])?>"></td>
                        <td><input form="<?=$formId?>" name="service_name" value="<?=h($s['service_name'])?>"></td>
                        <td><?php if (stripos((string)$s['category'], 'nail') !== false): ?><select form="<?=$formId?>" name="body_area" aria-label="Hands or feet"><?php foreach (['' => 'Either', 'hands' => 'Hands', 'feet' => 'Feet'] as $av => $al): ?><option value="<?=$av?>" <?=(string)($s['body_area'] ?? '') === $av ? 'selected' : ''?>><?=$al?></option><?php endforeach; ?></select><?php else: ?><span class="muted">—</span><?php endif; ?></td>
                        <td><input form="<?=$formId?>" name="description" value="<?=h((string)$s['description'])?>"></td>
                        <td>
                            <select form="<?=$formId?>" name="pricing_type">
                                <option value="fixed" <?=$s['pricing_type'] === 'fixed' ? 'selected' : ''?>>Fixed</option>
                                <option value="per_nail" <?=$s['pricing_type'] === 'per_nail' ? 'selected' : ''?>>Per Nail</option>
                                <option value="range" <?=$s['pricing_type'] === 'range' ? 'selected' : ''?>>Range</option>
                            </select>
                        </td>
                        <td><input form="<?=$formId?>" name="price" type="number" min="0" step="0.01" value="<?=h($s['price'])?>"></td>
                        <td><input form="<?=$formId?>" name="price_max" type="number" min="0" step="0.01" value="<?=h((string)($s['price_max'] ?? ''))?>" placeholder="—"></td>
                        <td><input form="<?=$formId?>" name="duration_minutes" type="number" min="0" step="15" value="<?= (int)$s['duration_minutes']?>"></td>
                        <td class="hidden">
                            <select form="<?=$formId?>" name="status">
                                <option value="active" <?=$s['status'] === 'active' ? 'selected' : ''?>>Active</option>
                                <option value="inactive" <?=$s['status'] === 'inactive' ? 'selected' : ''?>>Inactive</option>
                            </select>
                        </td>
                        <td>
                            <span class="status <?=$s['booking_availability'] === 'available' ? 'approved' : 'neutral'?>">
                                <?=h(ucfirst($s['booking_availability']))?>
                            </span>
                            <?php if ($s['unavailable_reason']): ?>
                                <br><small><?=h($s['unavailable_reason'])?></small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <form id="<?=$formId?>" method="POST">
                                <?=csrfInput()?>
                                <input type="hidden" name="action" value="save">
                                <input type="hidden" name="service_id" value="<?= (int)$s['id']?>">
                                <button class="btn secondary tiny">Save</button>
                            </form>
                        </td>
                    </tr>
                <?php endwhile; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>
<script src="js/site-ui.js?v=7" defer></script></body>
</html>
