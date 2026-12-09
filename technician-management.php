<?php
require_once __DIR__.'/backend/authorization.php';
require_once __DIR__.'/backend/db.php';
require_once __DIR__.'/backend/csrf.php';

require_once __DIR__.'/backend/faculty.php';
require_once __DIR__.'/backend/booking-helper.php';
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

        $conn->begin_transaction();
        if($id>0)facultyQuery($conn,'SELECT id FROM technicians WHERE id=? FOR UPDATE',[$id]);
        $hasAssignments=$id>0&&facultyReady($conn)?facultyQuery($conn,"SELECT b.id FROM technician_assignments a JOIN bookings b ON b.id=a.booking_id WHERE a.technician_id=? AND b.status IN ('Pending','Approved','Checked-in') AND b.booking_date>=?",[$id,date('Y-m-d')]):[];
        if($status==='inactive'&&$hasAssignments){$message='Reschedule or reassign reserved appointments before deactivating this technician.';$type='error';}
        elseif ($name === '') {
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
        $conn->commit();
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
    <link rel="stylesheet" href="css/style.css?v=ui5">
<link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head>
<body>

<?php require __DIR__.'/includes/owner-nav.php'; ?>

<main class="page-wrap">
    <div class="page-heading">
        <div>
            <h1>Technicians</h1>
            <p>Manage technicians, their working schedules and the salon's fixed booking times.</p>
        </div>
        <button class="btn primary" type="button" onclick="document.getElementById('addTechnicianDialog').showModal()">Add Technician</button>
    </div>
    <div class="button-row sub-links"><a class="btn secondary small" href="technician-schedules.php">Working schedules</a><a class="btn secondary small" href="faculty-settings.php">Booking policies</a><a class="btn secondary small" href="system-settings.php#booking-settings">Booking settings</a></div>

    <?php if (isset($_GET['slot_saved'])) { $message = 'Fixed booking time updated.'; $type = 'success'; } elseif (isset($_GET['slot_error'])) { $message = 'Fixed booking time could not be saved.'; $type = 'error'; } ?>
    <?php if ($message): ?>
        <div class="alert <?=h($type)?>"><?=h($message)?></div>
    <?php endif; ?>

    <dialog id="addTechnicianDialog" class="record-dialog" aria-labelledby="addTechnicianTitle">
        <div class="record-head"><div><h2 id="addTechnicianTitle">Add Technician</h2><p class="muted">The new technician can be assigned to bookings right away.</p></div><button type="button" class="dialog-close" aria-label="Close" onclick="this.closest('dialog').close()">&times;</button></div>
        <form method="POST" class="record-form">
            <?=csrfInput()?>
            <input type="hidden" name="action" value="save">
            <div class="field"><label for="technician-name">Full Name</label><input id="technician-name" name="full_name" required></div>
            <div class="field"><label for="technician-specialization">Specialization</label>
                <select id="technician-specialization" name="specialization" required>
                    <option value="" disabled selected>Choose service type</option>
                    <?php foreach ($specializations as $option): ?><option value="<?=h($option)?>"><?=h($option)?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="record-actions"><button type="button" class="btn secondary" onclick="this.closest('dialog').close()">Cancel</button><button class="btn primary" type="submit">Add Technician</button></div>
        </form>
    </dialog>

    <div class="side-by-side">
    <section class="panel">
        <h2>Technician List</h2>

        <div class="table-scroll">
            <table data-bulk-save="technicians">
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
    <?php require __DIR__.'/includes/fixed-booking-times.php'; ?>
    </div>
</main>

<script src="js/site-ui.js?v=5" defer></script>
</body>
</html>
