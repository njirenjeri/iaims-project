<?php

require_once __DIR__ . '/attachment.php';

// Rendering shared by the student's and the supervisor's attendance views.

// A month grid, Monday first. $dayUrl(date) gives the link for a day inside the placement.
// $queries are the open student queries (date => row), shown as a small flag.
function renderAttendanceCalendar(string $month, array $records, array $schedule, array $placement, array $holidays, array $queries, string $selected, callable $dayUrl): string
{
    $first = new DateTimeImmutable($month . '-01');
    $gridStart = $first->modify('-' . ((int) $first->format('N') - 1) . ' days');
    $last = $first->modify('last day of this month');
    $gridEnd = $last->modify('+' . (7 - (int) $last->format('N')) . ' days');
    $today = $schedule['today'];

    $html = '<div class="cal-head">';
    foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $name) {
        $html .= '<div>' . $name . '</div>';
    }
    $html .= '</div><div class="cal-grid">';

    for ($day = $gridStart; $day <= $gridEnd; $day = $day->modify('+1 day')) {
        $date = $day->format('Y-m-d');
        $inMonth = $day->format('Y-m') === $month;
        $inPlacement = $date >= $placement['start_date'] && $date <= $placement['end_date'];
        $weekend = (int) $day->format('N') >= 6;
        $label = '';
        $class = 'cal-cell';

        if (!$inMonth) {
            $class .= ' cal-out';
        }

        if ($weekend) {
            $class .= ' cal-weekend';
        } elseif (isset($holidays[$date])) {
            $class .= ' cal-holiday';
            $label = 'Holiday';
        } elseif (!$inPlacement) {
            $class .= ' cal-off';
        } elseif (isset($records[$date])) {
            $class .= ' cal-' . $records[$date]['status'];
            $label = ATTENDANCE_STATUSES[$records[$date]['status']];
        } elseif ($date > $today) {
            $class .= ' cal-future';
        } else {
            $class .= ' cal-unmarked';
            $label = 'Not marked';
        }

        if ($date === $selected) {
            $class .= ' cal-selected';
        }

        $title = isset($holidays[$date]) ? ' title="' . escapeHtml($holidays[$date]) . '"' : '';
        $flag = isset($queries[$date]) ? '<i class="bi bi-flag-fill cal-query text-danger" aria-label="Open query"></i>' : '';
        $inner = '<span class="cal-num">' . (int) $day->format('j') . '</span><span>' . escapeHtml($label) . '</span>' . $flag;
        $clickable = $inPlacement && !$weekend && $inMonth;

        $html .= $clickable
            ? '<a class="' . $class . '" href="' . escapeHtml($dayUrl($date)) . '"' . $title . '>' . $inner . '</a>'
            : '<div class="' . $class . '"' . $title . '>' . $inner . '</div>';
    }

    $html .= '</div><div class="cal-legend">'
        . '<span><i class="cal-present"></i>Present</span><span><i class="cal-late"></i>Late</span>'
        . '<span><i class="cal-absent"></i>Absent</span><span><i class="cal-excused"></i>Excused</span>'
        . '<span><i class="cal-holiday"></i>Weekend or holiday</span></div>';

    return $html;
}

// Previous and next month links for a calendar, kept inside the placement's months.
function calendarMonthNav(string $month, array $placement, callable $monthUrl): string
{
    $prev = date('Y-m', strtotime($month . '-01 -1 month'));
    $next = date('Y-m', strtotime($month . '-01 +1 month'));
    $canPrev = $prev >= date('Y-m', strtotime($placement['start_date']));
    $canNext = $next <= date('Y-m', strtotime($placement['end_date']));

    $button = static fn (bool $enabled, string $target, string $icon, string $label): string => $enabled
        ? '<a class="btn btn-outline-secondary btn-sm" href="' . escapeHtml($monthUrl($target)) . '" aria-label="' . $label . '"><i class="bi ' . $icon . '"></i></a>'
        : '<span class="btn btn-outline-secondary btn-sm disabled" aria-hidden="true"><i class="bi ' . $icon . '"></i></span>';

    return '<div class="d-flex gap-2">' . $button($canPrev, $prev, 'bi-chevron-left', 'Previous month')
        . $button($canNext, $next, 'bi-chevron-right', 'Next month') . '</div>';
}

// The month to show: a valid ?month=, else the month of the selected day, else today (kept inside the placement).
function calendarMonth($requested, string $fallbackDate, array $placement): string
{
    $month = is_string($requested) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $requested) ? $requested : substr($fallbackDate, 0, 7);
    $min = date('Y-m', strtotime($placement['start_date']));
    $max = date('Y-m', strtotime($placement['end_date']));

    return min(max($month, $min), $max);
}

// A valid ?day= inside the placement and not in the future, or ''.
function calendarDay($requested, array $schedule): string
{
    return is_string($requested) && in_array($requested, $schedule['days'], true) && $requested <= $schedule['today'] ? $requested : '';
}
