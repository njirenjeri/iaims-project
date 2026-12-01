<?php

require_once __DIR__ . '/oversight.php';

// Chart definitions and assembly for the oversight pages. A chart is built from the user's selection
// (scope plus filters), the date range and an optional comparison (previous period, or another
// department or ministry), and returned as plain data the page hands to Chart.js.

const OVERSIGHT_CHARTS = [
    // Lines over time
    'applications' => ['type' => 'line', 'title' => 'Applications received', 'fn' => 'seriesApplications', 'unit' => ''],
    'headcount' => ['type' => 'line', 'title' => 'Students on attachment', 'fn' => 'seriesHeadcount', 'unit' => ''],
    'attendance' => ['type' => 'line', 'title' => 'Attendance rate', 'fn' => 'seriesAttendance', 'unit' => '%'],
    'logs_on_time' => ['type' => 'line', 'title' => 'Weekly logs submitted on time', 'fn' => 'seriesLogsOnTime', 'unit' => '%'],
    'decision_days' => ['type' => 'line', 'title' => 'Days to first decision', 'fn' => 'seriesDecisionDays', 'unit' => ' days'],
    // Pies
    'application_outcomes' => ['type' => 'pie', 'title' => 'Application outcomes', 'fn' => 'breakApplicationOutcomes'],
    'offer_responses' => ['type' => 'pie', 'title' => 'How offers were answered', 'fn' => 'breakOfferResponses'],
    'placement_outcomes' => ['type' => 'pie', 'title' => 'Placement outcomes', 'fn' => 'breakPlacementOutcomes'],
    'attendance_mix' => ['type' => 'pie', 'title' => 'Attendance mix', 'fn' => 'breakAttendanceMix'],
    'log_mix' => ['type' => 'pie', 'title' => 'Weekly log status', 'fn' => 'breakLogMix'],
    'qualification' => ['type' => 'pie', 'title' => 'Attachees by qualification', 'fn' => 'breakQualification'],
    'gender' => ['type' => 'pie', 'title' => 'Attachees by gender', 'fn' => 'breakGender'],
    // Bars
    'institutions' => ['type' => 'bar', 'title' => 'Top institutions', 'fn' => 'breakInstitutions', 'horizontal' => true],
    'courses' => ['type' => 'bar', 'title' => 'Top courses', 'fn' => 'breakCourses', 'horizontal' => true],
    'counties' => ['type' => 'bar', 'title' => 'Attachees by home county', 'fn' => 'breakCounties', 'horizontal' => true],
    'weeks_requested' => ['type' => 'bar', 'title' => 'Weeks requested by applicants', 'fn' => 'breakWeeksRequested'],
    'supervisor_load' => ['type' => 'bar', 'title' => 'Attachees per supervisor, now', 'fn' => 'breakSupervisorLoad', 'current' => true, 'horizontal' => true],
    // One bar group per department (shown only when more than one department is in view)
    'by_unit_capacity' => ['type' => 'bar', 'title' => 'Capacity against places in use', 'fn' => 'byUnitCapacity', 'by_unit' => true],
    'by_unit_attendance' => ['type' => 'bar', 'title' => 'Attendance and log timeliness by department', 'fn' => 'byUnitAttendance', 'by_unit' => true, 'unit' => '%'],
    'by_unit_applications' => ['type' => 'bar', 'title' => 'Applications by department', 'fn' => 'byUnitApplications', 'by_unit' => true],
];

// $context: selection (ids, label), range (from, to; already effective), comparison.
// Returns the chart as data, or null when it does not apply (a by-department chart with one department).
function buildChart(PDO $pdo, string $key, array $context): ?array
{
    $definition = OVERSIGHT_CHARTS[$key] ?? null;

    if ($definition === null) {
        return null;
    }

    $ids = $context['selection']['ids'];
    $range = $context['range'];
    $compare = $context['comparison'];
    $fn = $definition['fn'];
    $byUnit = !empty($definition['by_unit']);
    $comparing = $compare['mode'] !== 'none' && !$byUnit && empty($definition['current']);
    $chart = ['id' => $key, 'type' => $definition['type'], 'title' => $definition['title'], 'unit' => $definition['unit'] ?? '',
        'horizontal' => !empty($definition['horizontal']), 'compare' => $comparing, 'labels' => [], 'datasets' => []];

    $nameA = $comparing ? ($compare['mode'] === 'previous' ? 'This period' : $context['selection']['label']) : $context['selection']['label'];
    $nameB = $comparing ? ($compare['mode'] === 'previous' ? 'Previous period' : $compare['label']) : '';

    if ($byUnit) {
        if (count($ids) < 2) {
            return null;
        }

        $data = $fn($pdo, $ids, $range['from'], $range['to']);
        $chart['labels'] = $data['labels'];

        foreach ($data['series'] as $name => $values) {
            $chart['datasets'][] = ['label' => $name, 'data' => $values];
        }
    } elseif ($definition['type'] === 'line') {
        $buckets = chartBuckets($range['from'], $range['to']);
        $chart['labels'] = array_column($buckets, 'label');
        $chart['datasets'][] = ['label' => $nameA, 'data' => $fn($pdo, $ids, $buckets)];

        if ($comparing) {
            // Previous period: its own buckets, lined up with this period's by position. Another unit: the same buckets.
            $otherBuckets = $compare['mode'] === 'previous' ? chartBuckets($compare['from'], $compare['to']) : $buckets;
            $values = array_slice(array_pad($fn($pdo, $compare['ids'], $otherBuckets), count($buckets), null), 0, count($buckets));
            $chart['datasets'][] = ['label' => $nameB, 'data' => $values];
        }
    } else {
        $a = $fn($pdo, $ids, $range['from'], $range['to']);
        $chart['labels'] = $a['labels'];
        $chart['datasets'][] = ['label' => $nameA, 'data' => $a['values']];

        if ($comparing) {
            $b = $fn($pdo, $compare['ids'], $compare['from'], $compare['to']);
            $labels = $a['labels'];

            foreach ($b['labels'] as $label) {
                if (!in_array($label, $labels, true)) {
                    $labels[] = $label;
                }
            }

            $align = static fn (array $d): array => array_map(static fn (string $l) => ($i = array_search($l, $d['labels'], true)) === false ? 0 : $d['values'][$i], $labels);
            $chart['labels'] = $labels;
            $chart['datasets'] = [['label' => $nameA, 'data' => $align($a)], ['label' => $nameB, 'data' => $align($b)]];
        }
    }

    $chart['empty'] = true;

    foreach ($chart['datasets'] as $dataset) {
        foreach ($dataset['data'] as $value) {
            if ($value !== null && $value != 0) {
                $chart['empty'] = false;
            }
        }
    }

    return $chart;
}

// A whole page's worth of charts.
function buildCharts(PDO $pdo, array $keys, array $context): array
{
    $charts = [];

    foreach ($keys as $key) {
        if (($chart = buildChart($pdo, $key, $context)) !== null) {
            $charts[$key] = $chart;
        }
    }

    return $charts;
}

/* ================================================================== */
/* Headline numbers                                                    */
/* ================================================================== */

const OVERSIGHT_KPIS = [
    'applications' => ['Applications', '', true],
    'acceptance' => ['Acceptance rate', '%', true],
    'offer_rate' => ['Offers accepted', '%', true],
    'decision_days' => ['Days to first decision', ' days', false],
    'attendance' => ['Attendance', '%', true],
    'logs_on_time' => ['Logs on time', '%', true],
];

// Numbers for a set of departments and a date range. null means there is nothing to compute from.
function oversightKpis(PDO $pdo, array $ids, string $from, string $to): array
{
    $list = idList($ids);
    $end = date('Y-m-d', strtotime($to . ' +1 day'));
    $bind = ['from' => $from, 'to' => $end];

    $apps = array_column(fetchRowsAssoc($pdo, "SELECT status, COUNT(*) AS n FROM applications WHERE preferred_department_id IN ($list) AND submitted_at >= :from AND submitted_at < :to GROUP BY status", $bind), 'n', 'status');
    $decided = (int) ($apps['accepted'] ?? 0) + (int) ($apps['completed'] ?? 0) + (int) ($apps['rejected'] ?? 0);

    $offers = array_column(fetchRowsAssoc($pdo, "SELECT status, COUNT(*) AS n FROM placements WHERE department_id IN ($list) AND created_at >= :from AND created_at < :to GROUP BY status", $bind), 'n', 'status');
    $accepted = (int) ($offers['confirmed'] ?? 0) + (int) ($offers['completed'] ?? 0) + (int) ($offers['terminated'] ?? 0);
    $answered = $accepted + (int) ($offers['declined'] ?? 0) + (int) ($offers['expired'] ?? 0) + (int) ($offers['withdrawn'] ?? 0);

    $buckets = [['start' => $from, 'end' => $to, 'label' => '']];

    return [
        'applications' => array_sum(array_map('intval', $apps)),
        'acceptance' => $decided > 0 ? round(((int) ($apps['accepted'] ?? 0) + (int) ($apps['completed'] ?? 0)) / $decided * 100) : null,
        'offer_rate' => $answered > 0 ? round($accepted / $answered * 100) : null,
        'decision_days' => seriesDecisionDays($pdo, $ids, $buckets)[0],
        'attendance' => ($v = seriesAttendance($pdo, $ids, $buckets)[0]) === null ? null : round($v),
        'logs_on_time' => ($v = seriesLogsOnTime($pdo, $ids, $buckets)[0]) === null ? null : round($v),
    ];
}

// How things stand today, whatever the date range.
function oversightNow(PDO $pdo, array $ids): array
{
    $list = idList($ids);
    $today = date('Y-m-d');
    $one = static fn (string $sql, array $params = []): mixed => (fetchRows($pdo, $sql, $params)[0][0] ?? null);

    $capacity = (int) $one("SELECT COALESCE(SUM(capacity), 0) FROM department_settings WHERE department_id IN ($list)");
    $inUse = (int) $one('SELECT COUNT(*) FROM placements WHERE department_id IN (' . $list . ') AND status IN ' . OCCUPYING_STATUSES . ' AND end_date >= :t', ['t' => $today]);
    $oldest = $one("SELECT MIN(submitted_at) FROM applications WHERE preferred_department_id IN ($list) AND status = 'submitted'");

    return [
        'running' => (int) $one("SELECT COUNT(*) FROM placements WHERE department_id IN ($list) AND status = 'confirmed' AND start_date <= :t AND end_date >= :t2", ['t' => $today, 't2' => $today]),
        'starting_soon' => (int) $one("SELECT COUNT(*) FROM placements WHERE department_id IN ($list) AND status = 'confirmed' AND start_date > :t AND start_date <= :soon", ['t' => $today, 'soon' => date('Y-m-d', strtotime('+30 days'))]),
        'ending_soon' => (int) $one("SELECT COUNT(*) FROM placements WHERE department_id IN ($list) AND status = 'confirmed' AND end_date >= :t AND end_date <= :soon", ['t' => $today, 'soon' => date('Y-m-d', strtotime('+30 days'))]),
        'capacity' => $capacity,
        'in_use' => $inUse,
        'utilisation' => $capacity > 0 ? (int) round($inUse / $capacity * 100) : null,
        'waitlisted' => (int) $one("SELECT COUNT(*) FROM applications WHERE preferred_department_id IN ($list) AND status = 'waitlisted'"),
        'awaiting_review' => (int) $one("SELECT COUNT(*) FROM applications WHERE preferred_department_id IN ($list) AND status IN ('submitted', 'under_review')"),
        'oldest_waiting_days' => $oldest ? (int) floor((time() - strtotime((string) $oldest)) / 86400) : null,
    ];
}