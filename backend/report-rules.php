<?php
declare(strict_types=1);
/** Pure helpers for the owner's revenue report (no database). */

/** Period label for a Y-m-d date: the day itself, the Monday of its ISO week, or Y-m. */
function reportPeriodKey(string $date, string $group): string
{
    $ts = strtotime($date);
    if ($ts === false) return $date;
    return match ($group) {
        'week' => date('Y-m-d', strtotime('monday this week', $ts)),
        'month' => date('Y-m', $ts),
        default => date('Y-m-d', $ts),
    };
}

function reportPeriodLabel(string $key, string $group): string
{
    return match ($group) {
        'week' => 'Week of ' . date('M j, Y', strtotime($key)),
        'month' => date('F Y', strtotime($key . '-01')),
        default => date('M j, Y (D)', strtotime($key)),
    };
}

/**
 * Combine per-day booking counts and per-day collections into one row per period.
 * $counts rows: booking_date, bookings, completed, closed (cancelled/rejected/no-show).
 * $dailyCollections: [Y-m-d => amount].
 */
function reportCountsByPeriod(array $counts, array $dailyCollections, string $group): array
{
    $rows = [];
    $blank = ['bookings' => 0, 'completed' => 0, 'closed' => 0, 'collections' => 0.0];
    foreach ($counts as $c) {
        $k = reportPeriodKey((string)$c['booking_date'], $group);
        $rows[$k] ??= $blank;
        $rows[$k]['bookings'] += (int)$c['bookings'];
        $rows[$k]['completed'] += (int)$c['completed'];
        $rows[$k]['closed'] += (int)($c['closed'] ?? 0);
    }
    foreach ($dailyCollections as $date => $amount) {
        if ((float)$amount == 0.0) continue;
        $k = reportPeriodKey((string)$date, $group);
        $rows[$k] ??= $blank;
        $rows[$k]['collections'] += (float)$amount;
    }
    ksort($rows);
    return $rows;
}
