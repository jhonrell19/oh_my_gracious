<?php
// Attendance rules without a database: schedule-based, never appointment-based.
declare(strict_types=1);
require_once __DIR__ . '/../backend/technician-helper.php';
date_default_timezone_set('Asia/Manila');
$fail = 0; $n = 0;
function same($got, $want, string $what): void { global $fail, $n; $n++; if ($got !== $want) { $fail++; fwrite(STDERR, "FAIL: $what (got " . var_export($got, true) . ")\n"); } }
$day = '2026-12-14'; $shift = [['09:00', '18:00']]; $at = fn(string $t) => strtotime("$day $t");
same(attendanceStatusFor($day, [], null, false, $at('12:00'))['code'], 'day_off', 'no working hours is a day off');
same(attendanceStatusFor($day, $shift, null, true, $at('12:00'))['code'], 'on_leave', 'approved leave wins');
same(attendanceStatusFor($day, $shift, null, false, $at('08:30'))['code'], 'not_checked_in', 'before the shift: not yet checked in');
same(attendanceStatusFor($day, $shift, null, false, $at('09:10'))['late'] ?? null, false, 'within 15 minutes is not late');
same(attendanceStatusFor($day, $shift, null, false, $at('10:00'))['late'] ?? null, true, 'after 15 minutes is late');
same(attendanceStatusFor($day, $shift, null, false, $at('18:30'))['code'], 'absent', 'whole shift passed without check-in: absent');
same(attendanceStatusFor($day, $shift, null, false, $at('18:30'))['verified'] ?? null, false, 'automatic absence is unverified');
same(attendanceStatusFor($day, $shift, ['status' => 'present', 'verified_at' => null], false, $at('18:30'))['code'], 'present', 'check-in makes present');
same(attendanceStatusFor($day, $shift, null, false, strtotime('2026-12-13 12:00'))['code'], 'scheduled', 'future working day is scheduled');
same(attendanceStatusFor($day, [], null, false, $at('20:00'))['code'], 'day_off', 'a day off is never absent');
same(periodsOverlap([['09:00', '13:00'], ['12:00', '18:00']]), true, 'overlapping periods detected');
same(periodsOverlap([['09:00', '12:00'], ['13:00', '18:00']]), false, 'lunch break periods are fine');
try { parseWorkPeriod('18:00', '09:00'); same(true, false, 'end before start is refused'); } catch (DomainException $e) { same(true, true, 'end before start is refused'); }
same(parseWorkPeriod('', ''), null, 'empty period ignored');
same(isoWeekday('2026-12-14'), 1, 'Dec 14 2026 is a Monday');
// Breaks are cut out of working periods.
same(applyBreaks([['10:00', '19:00']], [['kind' => 'lunch', 'start' => '13:00', 'minutes' => 60]]), [['10:00', '13:00'], ['14:00', '19:00']], 'lunch splits the day');
same(applyBreaks([['10:00', '19:00']], [['kind' => 'short', 'start' => '11:30', 'minutes' => 15], ['kind' => 'lunch', 'start' => '13:00', 'minutes' => 60], ['kind' => 'short', 'start' => '16:00', 'minutes' => 15]]),
    [['10:00', '11:30'], ['11:45', '13:00'], ['14:00', '16:00'], ['16:15', '19:00']], 'two 15-minute breaks and lunch');
same(applyBreaks([['10:00', '19:00']], [['kind' => 'short', 'start' => '20:00', 'minutes' => 15]]), [['10:00', '19:00']], 'break outside hours changes nothing');
same(applyBreaks([], [['kind' => 'lunch', 'start' => '13:00', 'minutes' => 60]]), [], 'day off stays a day off');
same(applyBreaks([['10:00', '19:00']], [['kind' => 'short', 'start' => '09:50', 'minutes' => 15]]), [['10:05', '19:00']], 'break overlapping the start trims it');
// Emergency leave end times.
$t = strtotime('2026-12-14 14:20');
same(emergencyEnd('30m', $t), ['2026-12-14', '14:50'], '30 minutes');
same(emergencyEnd('2h', $t), ['2026-12-14', '16:20'], '2 hours');
same(emergencyEnd('rest', $t), ['2026-12-14', null], 'rest of today');
same(emergencyEnd('days2', $t), ['2026-12-15', null], 'today and tomorrow');
same(emergencyEnd('2h', strtotime('2026-12-14 23:00')), ['2026-12-14', null], 'past midnight becomes rest of today');
try { emergencyEnd('forever', $t); same(true, false, 'unknown duration refused'); } catch (DomainException $e) { same(true, true, 'unknown duration refused'); }

if ($fail) { fwrite(STDERR, "$fail of $n technician rules failed\n"); exit(1); }
echo "PASS: $n technician rules\n";
