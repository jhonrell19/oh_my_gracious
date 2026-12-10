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
    $today = date('Y-m-d');
    $manual = array_column(techRows($conn, "SELECT work_date FROM technician_schedule_days WHERE technician_id=? AND source='manual' AND work_date>=?", [$tech, $today]), 'work_date');
    $manual = array_flip(array_map(fn($d) => substr((string)$d, 0, 10), $manual));
    $conflicts = [];
    for ($i = 0; $i <= OMG_SCHEDULE_DAYS_AHEAD; $i++) {
        $date = date('Y-m-d', strtotime("+$i days", strtotime($today)));
        if (isset($manual[$date])) continue;
        if (appointmentsOutside($conn, $tech, $date, $pattern[isoWeekday($date)] ?? [])) $conflicts[] = date('M j', strtotime($date));
    }
    if ($conflicts) throw new DomainException('These hours would leave booked appointments outside working time on ' . implode(', ', array_slice($conflicts, 0, 5)) . (count($conflicts) > 5 ? ' and more' : '') . '. Reassign or reschedule them first, or edit those days one by one.');
    $d = $conn->prepare('DELETE FROM technician_weekly_hours WHERE technician_id=?'); $d->bind_param('i', $tech); $d->execute();
    foreach ($pattern as $day => $periods) foreach ($periods as [$start, $end]) {
        $s = $conn->prepare('INSERT INTO technician_weekly_hours(technician_id,weekday,start_time,end_time) VALUES (?,?,?,?)');
        $s->bind_param('iiss', $tech, $day, $start, $end); $s->execute();
    }
    for ($i = 0; $i <= OMG_SCHEDULE_DAYS_AHEAD; $i++) {
        $date = date('Y-m-d', strtotime("+$i days", strtotime($today)));
        if (!isset($manual[$date])) setTechnicianDay($conn, $tech, $date, $pattern[isoWeekday($date)] ?? [], 'pattern');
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
        $known = array_flip(array_map(fn($r) => substr((string)$r['work_date'], 0, 10), techRows($conn, 'SELECT work_date FROM technician_schedule_days WHERE technician_id=? AND work_date>=?', [$tech, $today])));
        for ($i = 0; $i <= OMG_SCHEDULE_DAYS_AHEAD; $i++) {
            $date = date('Y-m-d', strtotime("+$i days", strtotime($today)));
            if (!isset($known[$date])) setTechnicianDay($conn, $tech, $date, $pattern[isoWeekday($date)] ?? [], 'pattern');
        }
    }
}

function workPeriods(mysqli|PgMysqliConnection $conn, int $tech, string $date): array
{
    return array_map(fn($r) => [substr((string)$r['start_time'], 0, 5), substr((string)$r['end_time'], 0, 5)],
        techRows($conn, 'SELECT start_time,end_time FROM technician_work_windows WHERE technician_id=? AND work_date=? ORDER BY start_time', [$tech, $date]));
}

function approvedLeaveOn(mysqli|PgMysqliConnection $conn, int $tech, string $date): ?array
{
    if (!technicianFeaturesReady($conn)) return null;
    return techRows($conn, "SELECT * FROM technician_leave WHERE technician_id=? AND status='approved' AND start_date<=? AND end_date>=? LIMIT 1", [$tech, $date, $date])[0] ?? null;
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
        if ($row && (int)$row['user_id'] > 0) createNotification($conn, (int)$row['user_id'], $title, $message, 'technician-dashboard.php');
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
