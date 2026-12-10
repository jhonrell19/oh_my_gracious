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
if ($fail) { fwrite(STDERR, "$fail of $n technician rules failed\n"); exit(1); }
echo "PASS: $n technician rules\n";
