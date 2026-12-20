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


// ---- Technician logins (owner only; this page already requires the owner) ----
require_once __DIR__.'/backend/technician-helper.php';
require_once __DIR__.'/backend/password-rules.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['create_login','reset_login','suspend_login','reactivate_login','save_phone'], true) && technicianFeaturesReady($conn)) {
    $act = (string)$_POST['action']; $tid = (int)($_POST['technician_id'] ?? 0);
    try {
        require_once __DIR__.'/backend/security.php';
        if (in_array($act, ['create_login', 'reset_login'], true)) {      // password set/changed: owner's authenticator code
            try { confirmOwnerCode($conn, (int)$_SESSION['user_id'], (string)($_POST['owner_code'] ?? '')); }
            catch (Throwable $e) { throw new DomainException('Your authenticator code was wrong or already used. Wait for the next code and try again.'); }
        } else {
            try { confirmPassword($conn, (int)$_SESSION['user_id'], (string)($_POST['owner_password'] ?? '')); }
            catch (Throwable $e) { throw new DomainException('Your own password was not correct. Enter it to confirm login changes.'); }
        }
        $conn->begin_transaction();
        $t = facultyQuery($conn, 'SELECT id,full_name,user_id FROM technicians WHERE id=? FOR UPDATE', [$tid])[0] ?? null;
        if (!$t) throw new DomainException('Technician not found.');
        // Mobile number for text alerts (optional).
        $techPhoneRaw = trim((string)($_POST['phone'] ?? ''));
        $techPhone = $techPhoneRaw === '' ? null : normalizePhilippinePhone($techPhoneRaw);
        if ($techPhoneRaw !== '' && $techPhone === null) throw new DomainException('Enter the mobile number as 09XXXXXXXXX.');
        if ($techPhone !== null && facultyQuery($conn, 'SELECT id FROM users WHERE phone_number=? AND id<>?', [$techPhone, (int)$t['user_id']])) throw new DomainException('That mobile number is already used by another account.');
        if ($act === 'save_phone') {
            if ((int)$t['user_id'] <= 0) throw new DomainException('Create the login first.');
            facultyQuery($conn, "UPDATE users SET phone_number=?,phone_verified_at=NULL WHERE id=? AND role='technician'", [$techPhone, (int)$t['user_id']]);
            audit($conn, 'technician_phone_saved', 'technician', $tid);
            $message = $techPhone ? 'Mobile number saved. '.$t['full_name'].' will get text alerts.' : 'Mobile number removed. No more text alerts.';
        } elseif ($act === 'create_login') {
            if ((int)$t['user_id'] > 0) throw new DomainException($t['full_name'].' already has a login.');
            $email = strtolower(trim((string)($_POST['email'] ?? '')));
            $pass = (string)($_POST['password'] ?? '');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new DomainException('Enter a valid email address for the login.');
            if (!passwordMeetsRules($pass, passwordMinLengthForRole('technician'))) throw new DomainException('The temporary password must have '.passwordRulesSentence(passwordMinLengthForRole('technician')).'.');
            if (facultyQuery($conn, 'SELECT id FROM users WHERE LOWER(email)=?', [$email])) throw new DomainException('That email already belongs to another account. Use a different email.');
            $hash = password_hash($pass, PASSWORD_DEFAULT); $name = (string)$t['full_name'];
            $u = facultyQuery($conn, "INSERT INTO users(full_name,email,phone_number,password_hash,role,account_status,email_verified_at) VALUES (?,?,?,?,'technician','active',NOW()) RETURNING id", [$name, $email, $techPhone, $hash]);
            $newId = (int)$u[0]['id'];
            facultyQuery($conn, 'UPDATE technicians SET user_id=? WHERE id=?', [$newId, $tid]);
            facultyQuery($conn, "INSERT INTO auth_identities(user_id,provider,provider_user_id) VALUES (?,'password',?)", [$newId, $email]);
            audit($conn, 'technician_login_created', 'technician', $tid);
            $message = 'Login created for '.$name.'. Give them the email and temporary password in person. On first sign-in they set up two-factor authentication.';
        } elseif ($act === 'reset_login') {
            if ((int)$t['user_id'] <= 0) throw new DomainException('This technician has no login yet.');
            $pass = (string)($_POST['password'] ?? '');
            if (!passwordMeetsRules($pass, passwordMinLengthForRole('technician'))) throw new DomainException('The new password must have '.passwordRulesSentence(passwordMinLengthForRole('technician')).'.');
            $hash = password_hash($pass, PASSWORD_DEFAULT); $u = (int)$t['user_id'];
            facultyQuery($conn, "UPDATE users SET password_hash=? WHERE id=? AND role='technician'", [$hash, $u]);
            facultyQuery($conn, 'UPDATE user_security SET session_version=session_version+1 WHERE user_id=?', [$u]);
            audit($conn, 'technician_password_reset', 'technician', $tid);
            $message = 'New password set for '.$t['full_name'].'. Their other sessions were signed out.';
        } else {
            if ((int)$t['user_id'] <= 0) throw new DomainException('This technician has no login yet.');
            $status = $act === 'suspend_login' ? 'suspended' : 'active'; $u = (int)$t['user_id'];
            facultyQuery($conn, "UPDATE users SET account_status=? WHERE id=? AND role='technician'", [$status, $u]);
            audit($conn, 'technician_login_'.$status, 'technician', $tid);
            $message = $status === 'suspended' ? 'Login suspended. '.$t['full_name'].' can no longer sign in.' : 'Login reactivated.';
        }
        $conn->commit(); $type = 'success';
    } catch (DomainException $e) { try { $conn->rollback(); } catch (Throwable $i) {} $message = $e->getMessage(); $type = 'error'; }
    catch (Throwable $e) { try { $conn->rollback(); } catch (Throwable $i) {} error_log('Technician login: '.$e->getMessage()); $message = 'The login could not be saved. Try again.'; $type = 'error'; }
}
$loginRows = technicianFeaturesReady($conn) ? facultyQuery($conn, "SELECT t.id,t.full_name,t.status,t.user_id,u.email,u.phone_number,u.account_status,u.last_login_at FROM technicians t LEFT JOIN users u ON u.id=t.user_id WHERE t.status='active' ORDER BY t.full_name") : [];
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
    <link rel="stylesheet" href="css/style.css?v=pref1">
<link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head>
<body<?=($type??'')==='error'&&in_array($_POST['action']??'',['create_login','reset_login','suspend_login','reactivate_login'],true)?' data-reopen="login-'.(int)($_POST['technician_id']??0).'"':''?>>

<?php require __DIR__.'/includes/owner-nav.php'; ?>

<main class="page-wrap">
    <div class="page-heading">
        <div>
            <h1>Technicians</h1>
            <p>Manage technicians, their working schedules and the salon's fixed booking times.</p>
        </div>
        <button class="btn primary" type="button" onclick="document.getElementById('addTechnicianDialog').showModal()">Add Technician</button>
    </div>
    <div class="button-row sub-links"><a class="btn secondary small" href="technician-schedules.php">Working schedules</a><a class="btn secondary small" href="technician-attendance.php">Attendance and leave</a><a class="btn secondary small" href="faculty-settings.php">Booking policies</a><a class="btn secondary small" href="system-settings.php#booking-settings">Booking settings</a></div>

    <?php if (isset($_GET['slot_saved'])) { $message = 'Fixed booking time updated.'; $type = 'success'; } elseif (isset($_GET['slot_error'])) { $message = 'Fixed booking time could not be saved.'; $type = 'error'; } ?>
    <?php if ($message): ?>
        <div class="alert <?=h($type)?>"><?=h($message)?></div>
    <?php endif; ?>


    <section class="panel tech-logins" aria-labelledby="loginsHeading">
        <div class="section-heading"><div><h2 id="loginsHeading">Technician logins</h2><p>Each technician signs in to see only their own appointments, hours and attendance.</p></div><a href="technician-attendance.php">Attendance and leave</a></div>
        <?php if (!$loginRows): ?><p class="muted">Logins need a database update first.</p><?php else: ?>
        <ul class="record-visits"><?php foreach ($loginRows as $lr): $lid=(int)$lr['id']; ?>
            <li><span><strong><?=h($lr['full_name'])?></strong></span>
            <span><?php if ($lr['user_id']): ?><?=h($lr['email'])?> <?=statusPill($lr['account_status']==='active'?'Active':'Suspended')?><br><span class="muted"><?=$lr['last_login_at']?'Last signed in '.h(date('M j, g:i A',strtotime((string)$lr['last_login_at']))):'Has not signed in yet'?></span><?php else: ?><span class="muted">No login yet</span><?php endif; ?></span>
            <button type="button" class="btn secondary tiny" data-open-dialog="login-<?=$lid?>"><?=$lr['user_id']?'Manage login':'Create login'?></button></li>
        <?php endforeach; ?></ul>
        <?php foreach ($loginRows as $lr): $lid=(int)$lr['id']; ?>
        <dialog class="record-dialog" id="login-<?=$lid?>" aria-labelledby="login-<?=$lid?>-t"><div class="record-head"><div><h2 id="login-<?=$lid?>-t"><?=h($lr['full_name'])?></h2><p class="muted"><?=$lr['user_id']?h($lr['email']):'Create a login for this technician.'?></p></div><button type="button" class="dialog-close" data-close-dialog aria-label="Close">×</button></div>
        <form method="POST" class="record-form"><?=csrfInput()?><input type="hidden" name="technician_id" value="<?=$lid?>"><?php if(($type??'')==='error'&&(int)($_POST['technician_id']??0)===$lid):?><p class="alert error" role="alert"><?=h($message)?></p><?php endif;?>
        <div class="form-section">
        <?php if (!$lr['user_id']): ?>
            <div class="field"><label for="le<?=$lid?>">Email for signing in</label><input id="le<?=$lid?>" type="email" name="email" required autocomplete="off"></div>
        <?php endif; ?>
            <div class="field"><label for="lm<?=$lid?>">Mobile number <span class="optional">for text alerts</span></label><input id="lm<?=$lid?>" type="tel" name="phone" inputmode="numeric" placeholder="09XXXXXXXXX" value="<?=h($lr['phone_number']?preg_replace('/^\+63/','0',(string)$lr['phone_number']):'')?>"></div>
            <div class="field"><label for="lp<?=$lid?>"><?=$lr['user_id']?'New password':'Temporary password'?></label><input id="lp<?=$lid?>" type="password" name="password" <?=$lr['user_id']?'':'required'?> autocomplete="new-password" data-password-rules data-min="12"><p class="field-help">Give it to them in person. They cannot change it themselves; the owner sets staff passwords.</p></div>
            <div class="field"><label for="lc<?=$lid?>">Your authenticator code <span class="optional">to set a password</span></label><input id="lc<?=$lid?>" name="owner_code" inputmode="numeric" maxlength="32" autocomplete="one-time-code" placeholder="6-digit code"></div>
            <?php if ($lr['user_id']): ?><div class="field"><label for="lo<?=$lid?>">Your password <span class="optional">to save the number, suspend or reactivate</span></label><input id="lo<?=$lid?>" type="password" name="owner_password" autocomplete="current-password"></div><?php endif; ?>
        </div>
        <div class="record-actions">
        <?php if ($lr['user_id']): ?>
            <?php if ($lr['account_status']==='active'): ?><button class="btn danger" name="action" value="suspend_login" formnovalidate>Suspend login</button><?php else: ?><button class="btn secondary" name="action" value="reactivate_login" formnovalidate>Reactivate login</button><?php endif; ?>
            <span class="spacer"></span><button class="btn secondary" name="action" value="save_phone" formnovalidate>Save mobile number</button><button class="btn primary" name="action" value="reset_login">Set new password</button>
        <?php else: ?>
            <span class="spacer"></span><button type="button" class="btn ghost" data-close-dialog>Cancel</button><button class="btn primary" name="action" value="create_login">Create login</button>
        <?php endif; ?>
        </div></form></dialog>
        <?php endforeach; ?>
        <?php endif; ?>
    </section>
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

<script src="js/site-ui.js?v=6" defer></script>
<script src="js/record-dialogs.js?v=2" defer></script><script src="js/password-strength.js?v=1" defer></script>
</body>
</html>
