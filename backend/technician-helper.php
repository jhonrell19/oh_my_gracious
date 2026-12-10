<?php

declare(strict_types=1);

/*
 * Technician accounts, working hours, leave and attendance.
 *
 * Working hours: a weekly pattern (technician_weekly_hours) is copied into day-by-day
 * hours (technician_work_windows) up to OMG_SCHEDULE_DAYS_AHEAD days ahead. A day that
 * staff edit by hand is marked 'manual' and is never overwritten by the pattern.
 * Bookings check day-by-day hours and approved leave (see technicianAvailable()).
 *
 * Attendance statuses for a scheduled day: Present, Not yet checked in, Absent,
 * On leave, Day off. A day with no working hours is a Day off. Absence depends only on
 * the schedule and check-in, never on whether the technician had appointments.
 */

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/notification-helper.php';

const OMG_SCHEDULE_DAYS_AHEAD = 56;
const OMG_CHECKIN_EARLY_MINUTES = 60;
const OMG_TECH_SWEEP_SECONDS = 300;

function technicianFeaturesReady(mysqli|PgMysqliConnection $conn): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try { $conn->query('SELECT 1 FROM technician_attendance LIMIT 1'); $ready = true; }
    catch (Throwable $e) { $ready = false; }
    return $ready;
}

function techRows(mysqli|PgMysqliConnection $conn, string $sql, array $args = []): array
{
    $s = $conn->prepare($sql);
    if ($args) {
        $types = '';
        foreach ($args as $a) $types .= is_int($a) ? 'i' : 's';
        $s->bind_param($types, ...$args);
    }
    $s->execute();
    $r = $s->get_result();
    return $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
}

/** The technician record linked to a login, or null. */
function technicianForUser(mysqli|PgMysqliConnection $conn, int $userId): ?array
{
    if (!technicianFeaturesReady($conn)) return null;
    return techRows($conn, 'SELECT * FROM technicians WHERE user_id=?', [$userId])[0] ?? null;
}

function isoWeekday(string $date): int { return (int)date('N', strtotime($date)); }

/** Validate one "HH:MM" pair. Returns [start,end] or throws a user-facing message. */
function parseWorkPeriod(string $start, string $end): ?array
{
    if ($start === '' && $end === '') return null;
    $ok = '/^(?:[01]\d|2[0-3]):[0-5]\d$/';
    if (!preg_match($ok, $start) || !preg_match($ok, $end) || $start >= $end) {
        throw new DomainException('Enter a start time before the end time, for example 09:00 to 18:00.');
    }
    return [$start, $end];
}

/** Do periods (["HH:MM","HH:MM"]) overlap each other? */
function periodsOverlap(array $periods): bool
{
    usort($periods, fn($a, $b) => strcmp($a[0], $b[0]));
    for ($i = 1; $i < count($periods); $i++) if ($periods[$i][0] < $periods[$i - 1][1]) return true;
    return false;
}

/** Appointments reserved for a technician on a date that would fall outside $periods. */
function appointmentsOutside(mysqli|PgMysqliConnection $conn, int $tech, string $date, array $periods): array
{
    $rows = techRows($conn, "SELECT b.id,b.booking_time,b.total_duration_minutes FROM technician_assignments a JOIN bookings b ON b.id=a.booking_id
        WHERE a.technician_id=? AND b.booking_date=? AND b.status IN ('Pending','Approved','Checked-in')", [$tech, $date]);
    $out = [];
    foreach ($rows as $b) {
        $start = strtotime($date . ' ' . $b['booking_time']);
        $end = $start + max(60, (int)$b['total_duration_minutes']) * 60;
        $covered = false;
        foreach ($periods as [$ps, $pe]) if ($start >= strtotime("$date $ps") && $end <= strtotime("$date $pe")) $covered = true;
        if (!$covered) $out[] = $b;
    }
    return $out;
}

/** Replace one day's hours. $periods = [] makes it a day off. Marks the day 'manual'. */
function setTechnicianDay(mysqli|PgMysqliConnection $conn, int $tech, string $date, array $periods, string $source = 'manual'): void
{
    $d = $conn->prepare('DELETE FROM technician_work_windows WHERE technician_id=? AND work_date=?');
    $d->bind_param('is', $tech, $date); $d->execute();
    foreach ($periods as [$start, $end]) {
        $s = $conn->prepare('INSERT INTO technician_work_windows(technician_id,work_date,start_time,end_time) VALUES (?,?,?,?)');
        $s->bind_param('isss', $tech, $date, $start, $end); $s->execute();
    }
    $m = $conn->prepare('INSERT INTO technician_schedule_days(technician_id,work_date,source) VALUES (?,?,?) ON CONFLICT (technician_id,work_date) DO UPDATE SET source=EXCLUDED.source');
    $m->bind_param('iss', $tech, $date, $source); $m->execute();
}

/** Weekly pattern as [weekday => [[start,end],...]]. */
function weeklyPattern(mysqli|PgMysqliConnection $conn, int $tech): array
{
    $out = [];
    foreach (techRows($conn, 'SELECT weekday,start_time,end_time FROM technician_weekly_hours WHERE technician_id=? ORDER BY weekday,start_time', [$tech]) as $r) {
        $out[(int)$r['weekday']][] = [substr((string)$r['start_time'], 0, 5), substr((string)$r['end_time'], 0, 5)];
    }
    return $out;
}

/**
 * Save a weekly pattern and apply it to every future day that has not been edited by hand.
 * Refuses (DomainException) if a reserved appointment would end up outside the new hours.
 * Call inside a transaction.
 */
function saveWeeklyPattern(mysqli|PgMysqliConnection $conn, int $tech, array $pattern): void
{
    foreach ($pattern as $day => $periods) if (periodsOverlap($periods)) throw new DomainException('Working periods on the same day must not overlap.');
    $breaks = breakRules($conn, $tech);
    $today = date('Y-m-d');
    $manual = array_column(techRows($conn, "SELECT work_date FROM technician_schedule_days WHERE technician_id=? AND source='manual' AND work_date>=?", [$tech, $today]), 'work_date');
    $manual = array_flip(array_map(fn($d) => substr((string)$d, 0, 10), $manual));
    $conflicts = [];
    for ($i = 0; $i <= OMG_SCHEDULE_DAYS_AHEAD; $i++) {
        $date = date('Y-m-d', strtotime("+$i days", strtotime($today)));
        if (isset($manual[$date])) continue;
        if (appointmentsOutside($conn, $tech, $date, applyBreaks($pattern[isoWeekday($date)] ?? [], $breaks))) $conflicts[] = date('M j', strtotime($date));
    }
    if ($conflicts) throw new DomainException('These hours or breaks would leave booked appointments outside working time on ' . implode(', ', array_slice($conflicts, 0, 5)) . (count($conflicts) > 5 ? ' and more' : '') . '. Reassign or reschedule them first, or edit those days one by one.');
    $d = $conn->prepare('DELETE FROM technician_weekly_hours WHERE technician_id=?'); $d->bind_param('i', $tech); $d->execute();
    foreach ($pattern as $day => $periods) foreach ($periods as [$start, $end]) {
        $s = $conn->prepare('INSERT INTO technician_weekly_hours(technician_id,weekday,start_time,end_time) VALUES (?,?,?,?)');
        $s->bind_param('iiss', $tech, $day, $start, $end); $s->execute();
    }
    for ($i = 0; $i <= OMG_SCHEDULE_DAYS_AHEAD; $i++) {
        $date = date('Y-m-d', strtotime("+$i days", strtotime($today)));
        if (!isset($manual[$date])) setTechnicianDay($conn, $tech, $date, applyBreaks($pattern[isoWeekday($date)] ?? [], $breaks), 'pattern');
    }
}

/** Keep pattern-based days filled in up to OMG_SCHEDULE_DAYS_AHEAD days ahead (new days only). */
function extendTechnicianSchedules(mysqli|PgMysqliConnection $conn): void
{
    $techs = techRows($conn, "SELECT DISTINCT w.technician_id FROM technician_weekly_hours w JOIN technicians t ON t.id=w.technician_id WHERE t.status='active'");
    $today = date('Y-m-d');
    foreach ($techs as $t) {
        $tech = (int)$t['technician_id'];
        $pattern = weeklyPattern($conn, $tech);
        $breaks = breakRules($conn, $tech);
        $known = array_flip(array_map(fn($r) => substr((string)$r['work_date'], 0, 10), techRows($conn, 'SELECT work_date FROM technician_schedule_days WHERE technician_id=? AND work_date>=?', [$tech, $today])));
        for ($i = 0; $i <= OMG_SCHEDULE_DAYS_AHEAD; $i++) {
            $date = date('Y-m-d', strtotime("+$i days", strtotime($today)));
            if (!isset($known[$date])) setTechnicianDay($conn, $tech, $date, applyBreaks($pattern[isoWeekday($date)] ?? [], $breaks), 'pattern');
        }
    }
}

function workPeriods(mysqli|PgMysqliConnection $conn, int $tech, string $date): array
{
    return array_map(fn($r) => [substr((string)$r['start_time'], 0, 5), substr((string)$r['end_time'], 0, 5)],
        techRows($conn, 'SELECT start_time,end_time FROM technician_work_windows WHERE technician_id=? AND work_date=? ORDER BY start_time', [$tech, $date]));
}

/** Approved leave that covers the whole day (partial emergency leave does not count here). */
function approvedLeaveOn(mysqli|PgMysqliConnection $conn, int $tech, string $date): ?array
{
    if (!technicianFeaturesReady($conn)) return null;
    foreach (leaveBlocksOn($conn, $tech, $date) as [$f, $t]) if ($f === 0 && $t === 1440) return ['whole_day' => true];
    return null;
}

/**
 * Pure attendance rule, so it can be tested without a database.
 * $periods: [[start,end],...] for the day; $record: attendance row or null.
 */
function attendanceStatusFor(string $date, array $periods, ?array $record, bool $onLeave, int $now): array
{
    if ($onLeave) return ['code' => 'on_leave', 'label' => 'On leave'];
    if ($record && $record['status'] === 'present') return ['code' => 'present', 'label' => 'Present'];
    if ($record && $record['status'] === 'absent') return ['code' => 'absent', 'label' => 'Absent', 'verified' => !empty($record['verified_at'])];
    if (!$periods) return ['code' => 'day_off', 'label' => 'Day off'];
    $first = strtotime($date . ' ' . $periods[0][0]);
    $last = strtotime($date . ' ' . end($periods)[1]);
    if ($date > date('Y-m-d', $now)) return ['code' => 'scheduled', 'label' => 'Scheduled'];
    // Not checked in while the shift is still running (or about to start).
    if ($now < $last) return ['code' => 'not_checked_in', 'label' => 'Not yet checked in', 'late' => $now > $first + 15 * 60];
    // The whole shift passed with no check-in: absent until staff record otherwise.
    return ['code' => 'absent', 'label' => 'Absent', 'verified' => false, 'automatic' => true];
}

function attendanceStatus(mysqli|PgMysqliConnection $conn, int $tech, string $date, ?int $now = null): array
{
    $now ??= time();
    $record = techRows($conn, 'SELECT * FROM technician_attendance WHERE technician_id=? AND work_date=?', [$tech, $date])[0] ?? null;
    $status = attendanceStatusFor($date, workPeriods($conn, $tech, $date), $record, approvedLeaveOn($conn, $tech, $date) !== null, $now);
    $status['record'] = $record;
    if ($date === date('Y-m-d', $now) && technicianBreaksReady($conn)) {
        $nowMin = hm2min(date('H:i', $now));
        foreach (leaveBlocksOn($conn, $tech, $date) as [$f, $t]) {
            if ($nowMin >= $f && $nowMin < $t && !($f === 0 && $t === 1440)) { $status['code'] = 'emergency'; $status['label'] = 'Emergency leave'; $status['until'] = $t < 1440 ? min2hm($t) : null; }
        }
        if ($status['code'] === 'present' && ($open = openBreak($conn, $tech))) {
            $status['code'] = 'on_break'; $status['label'] = $open['kind'] === 'lunch' ? 'On lunch break' : 'On a short break'; $status['break'] = $open;
        }
    }
    return $status;
}

/** Can the technician check themselves in right now? Returns an error message or ''. */
function selfCheckInProblem(mysqli|PgMysqliConnection $conn, int $tech, ?int $now = null): string
{
    $now ??= time();
    $date = date('Y-m-d', $now);
    if (approvedLeaveOn($conn, $tech, $date)) return 'You are on approved leave today.';
    $periods = workPeriods($conn, $tech, $date);
    if (!$periods) return 'Today is not one of your working days.';
    if ($now < strtotime("$date {$periods[0][0]}") - OMG_CHECKIN_EARLY_MINUTES * 60) return 'Check-in opens one hour before your shift starts.';
    if ($now > strtotime($date . ' ' . end($periods)[1])) return 'Your shift has ended. Ask the front desk to record your attendance.';
    return '';
}

/** Send a notification to the technician assigned to a booking (if they have a login). */
function notifyTechnicianOfBooking(mysqli|PgMysqliConnection $conn, int $bookingId, string $title, string $message, ?int $technicianId = null): void
{
    try {
        if (!technicianFeaturesReady($conn)) return;
        $sql = $technicianId !== null
            ? 'SELECT t.user_id FROM technicians t WHERE t.id=?'
            : 'SELECT t.user_id FROM technician_assignments a JOIN technicians t ON t.id=a.technician_id WHERE a.booking_id=?';
        $row = techRows($conn, $sql, [$technicianId ?? $bookingId])[0] ?? null;
        if ($row && (int)$row['user_id'] > 0) {
            createNotification($conn, (int)$row['user_id'], $title, $message, 'technician-dashboard.php');
            // Texts only for changes a technician must act on (not confirmations or reminders).
            if (in_array($title, ['New appointment assigned', 'Appointment moved to another technician', 'Appointment cancelled', 'Appointment rescheduled', 'Customer did not arrive'], true)) {
                require_once __DIR__ . '/sms.php';
                $p = techRows($conn, 'SELECT phone_number FROM users WHERE id=?', [(int)$row['user_id']])[0]['phone_number'] ?? null;
                if ($p) sendSms($conn, (string)$p, 'Oh My Gracious: ' . $title . '. ' . $message, 'technician_alert', (int)$row['user_id']);
            }
        }
    } catch (Throwable $e) {
        error_log('Technician notification failed: ' . $e->getMessage());
    }
}

/** "Gel Manicure for Andrea Santos on Wed, Dec 16 at 9:00 AM" */
function bookingSummaryForTech(mysqli|PgMysqliConnection $conn, int $bookingId): string
{
    $b = techRows($conn, 'SELECT full_name,service_type,booking_date,booking_time FROM bookings WHERE id=?', [$bookingId])[0] ?? null;
    if (!$b) return 'Booking #' . $bookingId;
    return $b['service_type'] . ' for ' . $b['full_name'] . ' on ' . date('D, M j', strtotime((string)$b['booking_date'])) . ' at ' . date('g:i A', strtotime((string)$b['booking_time']));
}

/** Background upkeep: extend schedules and send appointment reminders. Never throws. */
function runTechnicianSweep(mysqli|PgMysqliConnection $conn, bool $force = false): void
{
    try {
        if (!technicianFeaturesReady($conn)) return;
        $now = time();
        if (!$force && $now - (int)getSetting($conn, 'technician_sweep_last_run', '0') < OMG_TECH_SWEEP_SECONDS) return;
        setSetting($conn, 'technician_sweep_last_run', (string)$now, null);
        if (date('Y-m-d', (int)getSetting($conn, 'technician_schedule_extended', '0')) !== date('Y-m-d', $now)) {
            extendTechnicianSchedules($conn);
            setSetting($conn, 'technician_schedule_extended', (string)$now, null);
        }
        require_once __DIR__ . '/sms.php';
        runCustomerReminderSweep($conn);
        $rows = techRows($conn, "SELECT b.id,b.booking_date,b.booking_time FROM technician_assignments a JOIN bookings b ON b.id=a.booking_id JOIN technicians t ON t.id=a.technician_id
            WHERE t.user_id IS NOT NULL AND b.status IN ('Pending','Approved') AND b.booking_date BETWEEN ? AND ?", [date('Y-m-d', $now), date('Y-m-d', $now + 86400)]);
        foreach ($rows as $b) {
            $starts = strtotime($b['booking_date'] . ' ' . $b['booking_time']);
            $minutes = ($starts - $now) / 60;
            $kind = $minutes > 0 && $minutes <= 60 ? 'hour_before' : ($minutes > 60 && $minutes <= 24 * 60 ? 'day_before' : null);
            if ($kind === null) continue;
            $id = (int)$b['id'];
            $ins = $conn->prepare('INSERT INTO technician_reminders(booking_id,kind) VALUES (?,?) ON CONFLICT DO NOTHING RETURNING booking_id');
            $ins->bind_param('is', $id, $kind); $ins->execute();
            $res = $ins->get_result();
            if (!$res || !$res->fetch_assoc()) continue; // already reminded
            notifyTechnicianOfBooking($conn, $id, $kind === 'hour_before' ? 'Appointment within the hour' : 'Appointment tomorrow',
                'Reminder: ' . bookingSummaryForTech($conn, $id) . '.');
        }
    } catch (Throwable $e) {
        error_log('Technician sweep failed: ' . $e->getMessage());
    }
}

/* ======================================================================
 * Breaks and emergency leave
 * ====================================================================== */

const OMG_SHORT_BREAK_MINUTES = 15;
const OMG_EMERGENCY_DURATIONS = ['30m' => '30 minutes', '1h' => '1 hour', '2h' => '2 hours', 'rest' => 'Rest of today', 'days2' => 'Today and tomorrow', 'days3' => '3 days'];

function hm2min(string $hm): int { [$h, $m] = array_map('intval', explode(':', substr($hm, 0, 5))); return $h * 60 + $m; }
function min2hm(int $min): string { $min = max(0, min(1439, $min)); return sprintf('%02d:%02d', intdiv($min, 60), $min % 60); }

/**
 * Pure: remove break intervals from working periods.
 * $periods [["09:00","18:00"],...]; $breaks [["kind"=>..,"start"=>"13:00","minutes"=>60],...].
 * A break outside working time changes nothing; pieces shorter than 1 minute are dropped.
 */
function applyBreaks(array $periods, array $breaks): array
{
    $out = array_map(fn($p) => [hm2min($p[0]), hm2min($p[1])], $periods);
    foreach ($breaks as $b) {
        $bs = hm2min((string)$b['start']); $be = $bs + (int)$b['minutes'];
        $next = [];
        foreach ($out as [$s, $e]) {
            if ($be <= $s || $bs >= $e) { $next[] = [$s, $e]; continue; }
            if ($bs > $s) $next[] = [$s, $bs];
            if ($be < $e) $next[] = [$be, $e];
        }
        $out = $next;
    }
    usort($out, fn($a, $b) => $a[0] <=> $b[0]);
    return array_values(array_map(fn($p) => [min2hm($p[0]), min2hm($p[1])], array_filter($out, fn($p) => $p[1] - $p[0] >= 1)));
}

function breakRules(mysqli|PgMysqliConnection $conn, int $tech): array
{
    if (!technicianBreaksReady($conn)) return [];
    return array_map(fn($r) => ['kind' => $r['kind'], 'start' => substr((string)$r['start_time'], 0, 5), 'minutes' => (int)$r['minutes']],
        techRows($conn, 'SELECT kind,start_time,minutes FROM technician_breaks WHERE technician_id=? ORDER BY start_time', [$tech]));
}

function technicianBreaksReady(mysqli|PgMysqliConnection $conn): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try { $conn->query('SELECT 1 FROM technician_break_log LIMIT 1'); $ready = true; } catch (Throwable $e) { $ready = false; }
    return $ready;
}

/** Replace a technician's scheduled breaks. */
function saveBreakRules(mysqli|PgMysqliConnection $conn, int $tech, array $breaks): void
{
    $d = $conn->prepare('DELETE FROM technician_breaks WHERE technician_id=?'); $d->bind_param('i', $tech); $d->execute();
    foreach ($breaks as $b) {
        $s = $conn->prepare('INSERT INTO technician_breaks(technician_id,kind,start_time,minutes) VALUES (?,?,?,?)');
        $kind = $b['kind']; $start = $b['start']; $min = (int)$b['minutes'];
        $s->bind_param('issi', $tech, $kind, $start, $min); $s->execute();
    }
}

/**
 * Approved leave on a date as blocked minute ranges [[from,to],...] (0..1440).
 * Emergency leave can start or end part-way through a day.
 */
function leaveBlocksOn(mysqli|PgMysqliConnection $conn, int $tech, string $date): array
{
    if (!technicianFeaturesReady($conn)) return [];
    $hasTimes = technicianBreaksReady($conn);
    $cols = $hasTimes ? 'start_date,end_date,start_time,end_time' : 'start_date,end_date';
    $out = [];
    foreach (techRows($conn, "SELECT $cols FROM technician_leave WHERE technician_id=? AND status='approved' AND start_date<=? AND end_date>=?", [$tech, $date, $date]) as $l) {
        $from = ($hasTimes && $l['start_time'] !== null && substr((string)$l['start_date'], 0, 10) === $date) ? hm2min((string)$l['start_time']) : 0;
        $to = ($hasTimes && $l['end_time'] !== null && substr((string)$l['end_date'], 0, 10) === $date) ? hm2min((string)$l['end_time']) : 1440;
        if ($to > $from) $out[] = [$from, $to];
    }
    return $out;
}

/** True when approved leave blocks any part of [$startMin,$endMin) on $date. */
function leaveOverlaps(mysqli|PgMysqliConnection $conn, int $tech, string $date, int $startMin, int $endMin): bool
{
    foreach (leaveBlocksOn($conn, $tech, $date) as [$f, $t]) if ($startMin < $t && $endMin > $f) return true;
    return false;
}

function openBreak(mysqli|PgMysqliConnection $conn, int $tech): ?array
{
    if (!technicianBreaksReady($conn)) return null;
    return techRows($conn, 'SELECT * FROM technician_break_log WHERE technician_id=? AND ended_at IS NULL LIMIT 1', [$tech])[0] ?? null;
}

/** Start a break now. Throws DomainException with a user-facing reason. */
function startBreak(mysqli|PgMysqliConnection $conn, int $tech, string $kind): void
{
    if (!in_array($kind, ['short', 'lunch'], true)) throw new DomainException('Choose a break type.');
    $today = date('Y-m-d');
    $att = techRows($conn, "SELECT check_out_at FROM technician_attendance WHERE technician_id=? AND work_date=? AND status='present'", [$tech, $today])[0] ?? null;
    if (!$att || $att['check_out_at']) throw new DomainException('Check in first. Breaks are for while you are at work.');
    if (openBreak($conn, $tech)) throw new DomainException('You are already on a break. End it first.');
    if ($kind === 'lunch' && techRows($conn, "SELECT 1 FROM technician_break_log WHERE technician_id=? AND work_date=? AND kind='lunch'", [$tech, $today])) throw new DomainException('You have already taken lunch today.');
    $s = $conn->prepare('INSERT INTO technician_break_log(technician_id,work_date,kind) VALUES (?,?,?)');
    $s->bind_param('iss', $tech, $today, $kind); $s->execute();
}

function endBreak(mysqli|PgMysqliConnection $conn, int $tech): ?array
{
    $open = openBreak($conn, $tech);
    if (!$open) throw new DomainException('You are not on a break.');
    $id = (int)$open['id'];
    $s = $conn->prepare('UPDATE technician_break_log SET ended_at=now() WHERE id=? AND ended_at IS NULL'); $s->bind_param('i', $id); $s->execute();
    return $open;
}

/** Breaks taken on a day, for staff: [['kind','started_at','ended_at'],...]. */
function breaksTaken(mysqli|PgMysqliConnection $conn, int $tech, string $date): array
{
    if (!technicianBreaksReady($conn)) return [];
    return techRows($conn, 'SELECT kind,started_at,ended_at FROM technician_break_log WHERE technician_id=? AND work_date=? ORDER BY started_at', [$tech, $date]);
}

/** Pure: when does an emergency leave of $duration starting at $now end? Returns [end_date, end_time|null]. */
function emergencyEnd(string $duration, int $now): array
{
    $today = date('Y-m-d', $now);
    $mins = ['30m' => 30, '1h' => 60, '2h' => 120][$duration] ?? null;
    if ($mins !== null) {
        $end = $now + $mins * 60;
        // Past midnight: block the rest of today instead.
        return date('Y-m-d', $end) === $today ? [$today, date('H:i', $end)] : [$today, null];
    }
    if ($duration === 'rest') return [$today, null];
    if ($duration === 'days2') return [date('Y-m-d', strtotime('+1 day', $now)), null];
    if ($duration === 'days3') return [date('Y-m-d', strtotime('+2 days', $now)), null];
    throw new DomainException('Choose how long the emergency leave lasts.');
}

/**
 * Record emergency leave from now. No approval needed. Returns the appointments that now
 * need another technician, and alerts staff (and the technician when staff recorded it).
 * Call inside a transaction.
 */
function startEmergencyLeave(mysqli|PgMysqliConnection $conn, int $tech, int $byUser, string $duration, string $reason, bool $byStaff): array
{
    if (!technicianBreaksReady($conn)) throw new DomainException('Emergency leave needs a database update first.');
    $t = techRows($conn, 'SELECT id,full_name,user_id FROM technicians WHERE id=? FOR UPDATE', [$tech])[0] ?? null;
    if (!$t) throw new DomainException('Technician not found.');
    $now = time(); $today = date('Y-m-d', $now); $startHm = date('H:i', $now);
    [$endDate, $endHm] = emergencyEnd($duration, $now);
    $reason = mb_substr(trim($reason), 0, 240); $r = $reason !== '' ? $reason : null;
    $s = $conn->prepare("INSERT INTO technician_leave(technician_id,start_date,end_date,start_time,end_time,reason,status,kind,requested_by,reviewed_by,reviewed_at) VALUES (?,?,?,?,?,?,'approved','emergency',?,?,now())");
    $s->bind_param('isssssii', $tech, $today, $endDate, $startHm, $endHm, $r, $byUser, $byUser); $s->execute();
    // Leaving for the rest of the day ends any break and checks them out.
    if ($endHm === null) {
        if ($open = openBreak($conn, $tech)) { $id = (int)$open['id']; $e = $conn->prepare('UPDATE technician_break_log SET ended_at=now() WHERE id=?'); $e->bind_param('i', $id); $e->execute(); }
        $c = $conn->prepare("UPDATE technician_attendance SET check_out_at=now(),note=COALESCE(note,'Left early: emergency'),updated_at=now() WHERE technician_id=? AND work_date=? AND status='present' AND check_out_at IS NULL");
        $c->bind_param('is', $tech, $today); $c->execute();
    }
    // Appointments inside the emergency window.
    $rows = techRows($conn, "SELECT b.id,b.full_name,b.service_type,b.booking_date,b.booking_time,b.total_duration_minutes FROM technician_assignments a JOIN bookings b ON b.id=a.booking_id
        WHERE a.technician_id=? AND b.booking_date BETWEEN ? AND ? AND b.status IN ('Pending','Approved','Checked-in') ORDER BY b.booking_date,b.booking_time", [$tech, $today, $endDate]);
    $affected = [];
    foreach ($rows as $b) {
        $d = substr((string)$b['booking_date'], 0, 10); $bs = hm2min((string)$b['booking_time']); $be = $bs + max(60, (int)$b['total_duration_minutes']);
        $from = $d === $today ? hm2min($startHm) : 0; $to = ($d === $endDate && $endHm !== null) ? hm2min($endHm) : 1440;
        if ($bs < $to && $be > $from) $affected[] = $b;
    }
    $until = $endHm !== null ? 'until ' . date('g:i A', strtotime("$endDate $endHm")) : ($endDate === $today ? 'for the rest of today' : 'until the end of ' . date('D, M j', strtotime($endDate)));
    $msg = $t['full_name'] . ' is on emergency leave ' . $until . '.' . ($affected ? ' ' . count($affected) . ' ' . (count($affected) === 1 ? 'appointment needs' : 'appointments need') . ' another technician.' : ' No appointments are affected.');
    notifyActiveStaff($conn, 'Emergency leave', $msg, 'technician-attendance.php');
    if ($byStaff && (int)$t['user_id'] > 0) {
        createNotification($conn, (int)$t['user_id'], 'Emergency leave recorded', 'The salon recorded emergency leave for you ' . $until . '.', 'technician-schedule.php');
        require_once __DIR__ . '/sms.php';
        $p = techRows($conn, 'SELECT phone_number FROM users WHERE id=?', [(int)$t['user_id']])[0]['phone_number'] ?? null;
        if ($p) sendSms($conn, (string)$p, 'Oh My Gracious: emergency leave recorded for you ' . $until . '. Take care.', 'technician_alert', (int)$t['user_id']);
    }
    audit($conn, 'technician_emergency_leave', 'technician', $tech, ['until' => $endDate . ' ' . ($endHm ?? 'end of day'), 'affected' => count($affected)]);
    return $affected;
}

/** Appointments assigned to a technician that fall inside their approved leave (from today). */
function appointmentsDuringLeave(mysqli|PgMysqliConnection $conn): array
{
    if (!technicianFeaturesReady($conn)) return [];
    $rows = techRows($conn, "SELECT b.id,b.full_name,b.service_type,b.booking_date,b.booking_time,b.total_duration_minutes,t.id technician_id,t.full_name technician
        FROM technician_assignments a JOIN bookings b ON b.id=a.booking_id JOIN technicians t ON t.id=a.technician_id
        WHERE b.booking_date>=? AND b.status IN ('Pending','Approved','Checked-in')
          AND EXISTS (SELECT 1 FROM technician_leave l WHERE l.technician_id=a.technician_id AND l.status='approved' AND l.start_date<=b.booking_date AND l.end_date>=b.booking_date)
        ORDER BY b.booking_date,b.booking_time", [date('Y-m-d')]);
    return array_values(array_filter($rows, function ($b) use ($conn) {
        $s = hm2min((string)$b['booking_time']);
        return leaveOverlaps($conn, (int)$b['technician_id'], substr((string)$b['booking_date'], 0, 10), $s, $s + max(60, (int)$b['total_duration_minutes']));
    }));
}
