<?php
// Static checks that keep receptionists away from owner-only actions,
// and that the removed "sign out all sessions" action stays removed.
declare(strict_types=1);
$root = dirname(__DIR__);
$fail = 0; $n = 0;
function check(bool $ok, string $what): void { global $fail, $n; $n++; if (!$ok) { $fail++; fwrite(STDERR, "FAIL: $what\n"); } }
$src = fn(string $f): string => (string)file_get_contents($root . '/' . $f);

// Owner-only pages and endpoints.
foreach (['admin-management.php', 'gallery-management.php', 'payment-settings.php', 'system-settings.php', 'services-management.php', 'technician-management.php', 'revenue-reports.php', 'audit-logs.php'] as $f) {
    check(str_contains($src($f), 'requireSuperAdmin()'), "$f must be owner-only");
}
// Staff can only edit customer records, never owner or front desk accounts.
check(str_contains($src('customers.php'), "WHERE id=? AND role='user'"), 'customers.php may only update role=user rows');
// Password changes only ever target the signed-in user.
check((bool)preg_match("/UPDATE users SET password_hash=\? WHERE id=\?'\);\\\$s->bind_param\('si',\\\$hash,\\\$id\)/", $src('staff-security.php')), 'staff-security.php changes only the signed-in staff password');
check(str_contains($src('backend/change-password.php'), 'requireCustomer()'), 'change-password.php is for customers changing their own password');
check(str_contains($src('backend/change-password.php'), "\$userId=(int)\$_SESSION['user_id']"), 'change-password.php uses the session user');
// Owner accounts cannot be suspended or edited from the front desk account list.
check(str_contains($src('admin-management.php'), "role='admin'") || str_contains($src('admin-management.php'), 'role=\'admin\''), 'admin-management.php only manages front desk (admin) accounts');
// Sign out all sessions was removed.
check(!str_contains($src('staff-security.php'), "'revoke'") && !str_contains($src('staff-security.php'), 'Sign out all sessions'), 'sign-out-all-sessions action must stay removed');
// Allergies are required everywhere a customer profile is saved.
check(str_contains($src('backend/register.php'), "\$allergyNotes === ''"), 'register.php requires allergies');
check(str_contains($src('backend/update-account.php'), "\$allergies === ''"), 'update-account.php requires allergies');
check(str_contains($src('customers.php'), "\$allergies===''"), 'customers.php requires allergies');
check(str_contains($src('backend/create-booking.php'), "allergy_notes"), 'create-booking.php checks allergies before booking');
// Hidden gallery photos are owner-only.
check(str_contains($src('backend/gallery-image.php'), "'super_admin' && !empty(\$_SESSION['mfa_verified'])"), 'hidden gallery photos need a verified owner session');

// Technicians: own pages only; staff pages stay staff-only; owner manages technician logins.
foreach (['technician-dashboard.php', 'technician-schedule.php'] as $f) check(str_contains($src($f), 'requireTechnician();'), "$f must be technician-only");
check(str_contains($src('technician-dashboard.php'), 'WHERE a.technician_id=?') && str_contains($src('technician-dashboard.php'), "technicianForUser(\$conn,(int)\$_SESSION['user_id'])"), 'technician dashboard lists only the signed-in technician\'s assignments');
foreach (['technician-attendance.php', 'technician-schedules.php'] as $f) check(str_contains($src($f), 'requireSalonStaff();'), "$f is for owner and front desk only");
check(str_contains($src('backend/faculty.php'), "if(!isRegularAdmin()&&!isSuperAdmin())"), 'requireSalonStaff excludes technicians');
check(str_contains($src('technician-management.php'), "confirmPassword(\$conn, (int)\$_SESSION['user_id']"), 'technician login changes need the owner password');
check(str_contains($src('backend/authorization.php'), "['admin','super_admin','technician']"), 'technicians need two-factor like other staff');
check(str_contains($src('backend/google-auth.php'), "!== 'user'"), 'Google sign-in stays customer-only');
check(str_contains($src('backend/faculty.php'), 'if(leaveOverlaps($conn,$tech,$date,$startMin,$startMin+max(60,$duration)))return false;'), 'approved and emergency leave block assignments');

if ($fail) { fwrite(STDERR, "$fail of $n permission checks failed\n"); exit(1); }
echo "PASS: $n permission checks\n";
