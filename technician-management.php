<?php
require_once __DIR__.'/backend/authorization.php';
require_once __DIR__.'/backend/db.php';
require_once __DIR__.'/backend/csrf.php';

requireSuperAdmin();

$message = '';
$type = 'success';
$specializations = ['Nail Services', 'Salon Services'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save') {
        $id = (int)($_POST['technician_id'] ?? 0);
        $name = trim((string)($_POST['full_name'] ?? ''));
        $special = trim((string)($_POST['specialization'] ?? ''));

        // New technicians always start as Active.
        $status = $id > 0
            ? (string)($_POST['status'] ?? 'active')
            : 'active';

        if ($name === '') {
            $message = 'Technician name is required.';
            $type = 'error';
        } elseif (!in_array($special, $specializations, true)) {
            $message = 'Choose Nail Services or Salon Services.';
            $type = 'error';
        } elseif (!in_array($status, ['active', 'inactive'], true)) {
            $message = 'Choose a valid technician status.';
            $type = 'error';
        } elseif ($id < 0) {
            $message = 'Invalid technician.';
            $type = 'error';
        } else {
            if ($id > 0) {
                $s = $conn->prepare(
                    'UPDATE technicians
                     SET full_name=?, specialization=?, status=?
                     WHERE id=?'
                );
                $s->bind_param('sssi', $name, $special, $status, $id);
                $s->execute();

                audit($conn, 'technician_updated', 'technician', $id);
            } else {
                $s = $conn->prepare(
                    'INSERT INTO technicians
                     (full_name, specialization, status)
                     VALUES (?, ?, ?)'
                );
                $s->bind_param('sss', $name, $special, $status);
                $s->execute();

                audit(
                    $conn,
                    'technician_created',
                    'technician',
                    (int)$conn->insert_id
                );
            }

            $message = 'Technician saved.';
        }
    }
}

$techs = $conn->query(
    'SELECT * FROM technicians ORDER BY status DESC, full_name'
);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Technicians | Oh My Gracious</title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body>

<header class="navbar">
    <div class="logo">
        <img
            src="assets/oh-my-gracious-logo.png"
            class="salon-logo-image"
            alt=""
            loading="eager"
        >
        <span class="salon-brand-title">
            Oh My Gracious
            <small>Owner Console</small>
        </span>
    </div>

    <nav>
        <a href="super-admin-dashboard.php">Dashboard</a>
        <a href="revenue-reports.php">Revenue</a>
        <a href="services-management.php">Services</a>
        <a class="active" href="technician-management.php">Technicians</a>
        <a href="admin-management.php">Staff Admins</a>
        <a href="system-settings.php">Settings</a>
        <a href="audit-logs.php">Activity</a>
        <a href="payment-settings.php">Payments</a>
        <a href="staff-security.php">Security</a>
        <a href="logout.php" class="logout-btn">Logout</a>
    </nav>
</header>

<main class="page-wrap">
    <div class="page-heading">
        <div>
            <p class="eyebrow">STAFF PREFERENCES</p>
            <h1>Technicians</h1>
            <p>
                Maintain the technicians customers may select as a preference.
            </p>
        </div>
    </div>

    <?php if ($message): ?>
        <div class="alert <?=h($type)?>">
            <?=h($message)?>
        </div>
    <?php endif; ?>

    <section class="panel">
        <h2>Add Technician</h2>

        <form method="POST" class="form-grid two">
            <?=csrfInput()?>
            <input type="hidden" name="action" value="save">

            <div class="field">
                <label for="technician-name">Full Name</label>
                <input
                    id="technician-name"
                    name="full_name"
                    required
                >
            </div>

            <div class="field">
                <label for="technician-specialization">Specialization</label>
                <select
                    id="technician-specialization"
                    name="specialization"
                    required
                >
                    <option value="" disabled selected>
                        Choose service type
                    </option>
                    <?php foreach ($specializations as $option): ?>
                        <option value="<?=h($option)?>">
                            <?=h($option)?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div style="grid-column: 1 / -1;">
                <button class="btn primary" type="submit">
                    Add Technician
                </button>
            </div>
        </form>
    </section>

    <section class="panel">
        <h2>Technician List</h2>

        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Specialization</th>
                        <th>Status</th>
                        <th>Update</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$techs->num_rows): ?>
                        <tr>
                            <td colspan="4">No technicians added yet.</td>
                        </tr>
                    <?php endif; ?>

                    <?php while ($t = $techs->fetch_assoc()): ?>
                        <?php
                        $formId = 'tech-form-'.(int)$t['id'];
                        $currentSpecial = (string)$t['specialization'];
                        $knownSpecial = in_array(
                            $currentSpecial,
                            $specializations,
                            true
                        );
                        ?>

                        <tr>
                            <td>
                                <input
                                    form="<?=h($formId)?>"
                                    name="full_name"
                                    value="<?=h($t['full_name'])?>"
                                    aria-label="Technician full name"
                                    required
                                >
                            </td>

                            <td>
                                <select
                                    form="<?=h($formId)?>"
                                    name="specialization"
                                    aria-label="Technician specialization"
                                    required
                                >
                                    <?php if (!$knownSpecial): ?>
                                        <option value="" selected disabled>
                                            Choose service type
                                        </option>
                                    <?php endif; ?>

                                    <?php foreach ($specializations as $option): ?>
                                        <option
                                            value="<?=h($option)?>"
                                            <?=$currentSpecial === $option
                                                ? 'selected' : ''?>
                                        >
                                            <?=h($option)?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>

                                <?php if (!$knownSpecial && $currentSpecial !== ''): ?>
                                    <small>
                                        Previously: <?=h($currentSpecial)?>
                                    </small>
                                <?php endif; ?>
                            </td>

                            <td>
                                <select
                                    form="<?=h($formId)?>"
                                    name="status"
                                    aria-label="Technician status"
                                >
                                    <option
                                        value="active"
                                        <?=$t['status'] === 'active'
                                            ? 'selected' : ''?>
                                    >
                                        Active
                                    </option>
                                    <option
                                        value="inactive"
                                        <?=$t['status'] === 'inactive'
                                            ? 'selected' : ''?>
                                    >
                                        Inactive
                                    </option>
                                </select>
                            </td>

                            <td>
                                <form id="<?=h($formId)?>" method="POST">
                                    <?=csrfInput()?>
                                    <input
                                        type="hidden"
                                        name="action"
                                        value="save"
                                    >
                                    <input
                                        type="hidden"
                                        name="technician_id"
                                        value="<?=(int)$t['id']?>"
                                    >
                                    <button
                                        class="btn secondary tiny"
                                        type="submit"
                                    >
                                        Save
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>

<script src="js/site-ui.js?v=2" defer></script>
</body>
</html>