<?php

require_once __DIR__ . '/helpers.php';

// Working days and weeks. A working day is Monday to Friday that is not an active public holiday
// (the public_holidays table, kept by the system admin). Everything about attendance and weekly
// logs is counted in working days, so this is the one place that decides what a working day is.

// Active holidays as date => name, loaded once per request. The table is small (a dozen rows a year).
function activeHolidays(PDO $pdo): array
{
    static $holidays = null;

    if ($holidays === null) {
        $holidays = [];

        foreach ($pdo->query("SELECT holiday_date, name FROM public_holidays WHERE status = 'active'")->fetchAll() as $row) {
            $holidays[$row['holiday_date']] = $row['name'];
        }
    }

    return $holidays;
}

function isWorkingDay(string $date, array $holidays): bool
{
    return (int) date('N', strtotime($date)) < 6 && !isset($holidays[$date]);
}

// Every working day from $from to $to inclusive, as 'Y-m-d' strings in order.
function workingDaysBetween(string $from, string $to, array $holidays): array
{
    $days = [];
    $day = new DateTimeImmutable($from);
    $last = new DateTimeImmutable($to);

    for (; $day <= $last; $day = $day->modify('+1 day')) {
        $date = $day->format('Y-m-d');

        if (isWorkingDay($date, $holidays)) {
            $days[] = $date;
        }
    }

    return $days;
}

// The Monday of the week a date falls in.
function weekStartOf(string $date): string
{
    $day = new DateTimeImmutable($date);

    return $day->modify('-' . ((int) $day->format('N') - 1) . ' days')->format('Y-m-d');
}

/**
 * The shape of a placement in working days. Pure: it needs the placement row and the holiday list.
 *
 *   days         every working day of the placement
 *   weeks        week_start (Monday) => that week's working days; weeks with no working day are left out
 *   total_days   count of days
 *   done_days    working days before today (today is still in progress)
 *   total_weeks  count of weeks
 *   week_no      the week today falls in (1-based); 0 before the start, total_weeks after the end
 *   started, ended, today
 */
function placementSchedule(array $placement, array $holidays, ?string $today = null): array
{
    $today = $today ?? date('Y-m-d');
    $days = workingDaysBetween($placement['start_date'], $placement['end_date'], $holidays);
    $weeks = [];

    foreach ($days as $day) {
        $weeks[weekStartOf($day)][] = $day;
    }

    ksort($weeks);
    $weekKeys = array_keys($weeks);

    $weekNo = 0;

    if ($today > $placement['end_date']) {
        $weekNo = count($weekKeys);
    } elseif ($today >= $placement['start_date']) {
        $current = weekStartOf($today);

        foreach ($weekKeys as $index => $weekStart) {
            if ($weekStart <= $current) {
                $weekNo = $index + 1;
            }
        }

        $weekNo = max(1, $weekNo);
    }

    return [
        'days' => $days,
        'weeks' => $weeks,
        'total_days' => count($days),
        'done_days' => count(array_filter($days, static fn (string $day): bool => $day < $today)),
        'total_weeks' => count($weekKeys),
        'week_no' => $weekNo,
        'started' => $today >= $placement['start_date'],
        'ended' => $today > $placement['end_date'],
        'today' => $today,
    ];
}

// The week number (1-based) of a week_start within a schedule, or 0 if it is not part of it.
function weekNumberOf(array $schedule, string $weekStart): int
{
    $index = array_search($weekStart, array_keys($schedule['weeks']), true);

    return $index === false ? 0 : $index + 1;
}

// "12 to 16 October" style range for a week's working days.
function weekRangeLabel(array $weekDays): string
{
    $first = strtotime($weekDays[0]);
    $last = strtotime($weekDays[count($weekDays) - 1]);

    if (date('Y-m', $first) === date('Y-m', $last)) {
        return date('j', $first) . ' to ' . date('j F', $last);
    }

    return date('j M', $first) . ' to ' . date('j M', $last);
}
