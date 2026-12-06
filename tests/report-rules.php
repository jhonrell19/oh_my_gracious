<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../backend/report-rules.php';
$n = 0;
function check(bool $ok, string $name): void { global $n; if (!$ok) throw new RuntimeException('FAIL: ' . $name); $n++; }
check(reportPeriodKey('2026-12-06', 'day') === '2026-12-06', 'day key');
check(reportPeriodKey('2026-12-06', 'week') === '2026-11-30', 'sunday belongs to the week starting monday');
check(reportPeriodKey('2026-12-07', 'week') === '2026-12-07', 'monday starts its week');
check(reportPeriodKey('2026-12-31', 'month') === '2026-12', 'month key');
$counts = [
    ['booking_date' => '2026-12-01', 'bookings' => 3, 'completed' => 2, 'closed' => 1],
    ['booking_date' => '2026-12-02', 'bookings' => 1, 'completed' => 0, 'closed' => 0],
    ['booking_date' => '2026-12-08', 'bookings' => 2, 'completed' => 1, 'closed' => 1],
];
$daily = ['2026-12-01' => 500.0, '2026-12-03' => 0, '2026-12-09' => 300.0];
$week = reportCountsByPeriod($counts, $daily, 'week');
check(array_keys($week) === ['2026-11-30', '2026-12-07'], 'two weeks');
check($week['2026-11-30']['bookings'] === 4 && $week['2026-11-30']['completed'] === 2 && $week['2026-11-30']['closed'] === 1, 'week 1 counts');
check($week['2026-11-30']['collections'] === 500.0 && $week['2026-12-07']['collections'] === 300.0, 'collections per week');
$month = reportCountsByPeriod($counts, $daily, 'month');
check(count($month) === 1 && $month['2026-12']['bookings'] === 6 && $month['2026-12']['collections'] === 800.0, 'month totals');
$day = reportCountsByPeriod($counts, $daily, 'day');
check(!isset($day['2026-12-03']) && isset($day['2026-12-09']) && $day['2026-12-09']['bookings'] === 0, 'zero-collection days skipped, collection-only day kept');
check(reportPeriodLabel('2026-12', 'month') === 'December 2026' && reportPeriodLabel('2026-11-30', 'week') === 'Week of Nov 30, 2026', 'labels');
echo "PASS: $n report rules\n";
