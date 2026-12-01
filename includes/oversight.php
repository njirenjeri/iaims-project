<?php

require_once __DIR__ . '/guards.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/capacity.php';

// Scope, date ranges, comparison and chart data for the three read-only oversight roles:
//   DIRECTOR           one state department   (may see student names, on the Students page only)
//   MINISTRY_DIRECTOR  one ministry           (aggregates)
//   SYSTEM_DIRECTOR    everything             (aggregates)
// Every statistic takes a list of department ids, which is how scope is enforced: the ids come from
// the signed-in user's own assignment and a filter can only narrow them, never widen them.

const OVERSIGHT_PRESETS = [30 => 'Last 30 days', 90 => 'Last 90 days', 365 => 'Last 12 months', 0 => 'All time'];

function idList(array $ids): string
{
    return implode(',', array_map('intval', $ids)) ?: '0';
}

/* ================================================================== */
/* Who is looking, and at what                                         */
/* ================================================================== */

function oversightLevel(): string
{
    foreach (['SYSTEM_DIRECTOR' => 'system', 'MINISTRY_DIRECTOR' => 'ministry', 'DIRECTOR' => 'department'] as $role => $level) {
        if (userHasRole($role)) {
            return $level;
        }
    }

    return '';
}

// Start of every oversight page. Returns the user's scope:
// level, name, department_ids, ministry_id, department_id, can_see_names.
function requireOversight(PDO $pdo): array
{
    requireAnyRole($pdo, OVERSIGHT_ROLES);

    $level = oversightLevel();
    $userId = (string) $_SESSION['user_id'];
    $scope = ['level' => $level, 'name' => 'All ministries', 'department_ids' => [], 'ministry_id' => 0, 'department_id' => 0, 'can_see_names' => $level === 'department'];

    if ($level === 'department') {
        $statement = $pdo->prepare(
            'SELECT d.department_id, d.name AS department_name, d.ministry_id, m.name AS ministry_name
             FROM director_assignments da
             INNER JOIN departments d ON d.department_id = da.department_id
             INNER JOIN ministries m ON m.ministry_id = d.ministry_id
             WHERE da.user_id = :user LIMIT 1'
        );
        $statement->execute(['user' => $userId]);
        $row = $statement->fetch();

        if (!$row) {
            http_response_code(403);
            exit('Your account has no state department assigned yet. Please contact a system administrator.');
        }

        return ['name' => $row['department_name'], 'department_ids' => [(int) $row['department_id']], 'ministry_id' => (int) $row['ministry_id'],
            'department_id' => (int) $row['department_id'], 'ministry_name' => $row['ministry_name']] + $scope;
    }

    if ($level === 'ministry') {
        $statement = $pdo->prepare('SELECT m.ministry_id, m.name FROM ministry_director_assignments mda INNER JOIN ministries m ON m.ministry_id = mda.ministry_id WHERE mda.user_id = :user LIMIT 1');
        $statement->execute(['user' => $userId]);
        $row = $statement->fetch();

        if (!$row) {
            http_response_code(403);
            exit('Your account has no ministry assigned yet. Please contact a system administrator.');
        }

        $departments = $pdo->prepare('SELECT department_id FROM departments WHERE ministry_id = :ministry');
        $departments->execute(['ministry' => $row['ministry_id']]);

        return ['name' => $row['name'], 'department_ids' => array_map('intval', array_column($departments->fetchAll(), 'department_id')), 'ministry_id' => (int) $row['ministry_id']] + $scope;
    }

    return ['department_ids' => array_map('intval', $pdo->query('SELECT department_id FROM departments')->fetchAll(PDO::FETCH_COLUMN))] + $scope;
}

// The departments (and, for a system director, ministries) inside the user's scope, for filters and comparisons.
function oversightUnits(PDO $pdo, array $scope): array
{
    $statement = $pdo->query(
        'SELECT d.department_id AS id, d.name, d.ministry_id, m.name AS ministry_name, d.status
         FROM departments d INNER JOIN ministries m ON m.ministry_id = d.ministry_id
         WHERE d.department_id IN (' . idList($scope['department_ids']) . ') ORDER BY m.name, d.name'
    );
    $departments = array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => $r['name'], 'ministry_id' => (int) $r['ministry_id'], 'ministry_name' => $r['ministry_name']], $statement->fetchAll());
    $ministries = [];

    foreach ($departments as $department) {
        $ministries[$department['ministry_id']] = $department['ministry_name'];
    }

    return ['departments' => $departments, 'ministries' => $scope['level'] === 'system' ? $ministries : []];
}

// What the filters select within the scope: ['ids' => department ids, 'label' => ..., 'ministry' => id, 'department' => id].
function oversightSelection(array $scope, array $units, array $get): array
{
    $int = static fn (string $key): int => isset($get[$key]) && is_scalar($get[$key]) && ctype_digit((string) $get[$key]) ? (int) $get[$key] : 0;
    $selection = ['ids' => $scope['department_ids'], 'label' => $scope['name'], 'ministry' => 0, 'department' => 0];

    if ($scope['level'] === 'department') {
        return $selection;
    }

    $ministry = $scope['level'] === 'system' && isset($units['ministries'][$int('ministry')]) ? $int('ministry') : 0;
    $department = $int('department');
    $inMinistry = static fn (array $d): bool => $ministry === 0 || $d['ministry_id'] === $ministry;

    if ($ministry > 0) {
        $selection['ids'] = array_values(array_map(static fn (array $d): int => $d['id'], array_filter($units['departments'], $inMinistry)));
        $selection['label'] = $units['ministries'][$ministry];
        $selection['ministry'] = $ministry;
    }

    foreach ($units['departments'] as $d) {
        if ($d['id'] === $department && $inMinistry($d)) {
            $selection['ids'] = [$d['id']];
            $selection['label'] = $d['name'];
            $selection['department'] = $d['id'];
        }
    }

    return $selection;
}

/* ================================================================== */
/* Date range and comparison                                           */
/* ================================================================== */

// ['from', 'to' (Y-m-d), 'preset' (30|90|365|0|-1 for custom), 'label', 'all'].
function oversightRange(array $get): array
{
    $today = date('Y-m-d');
    $valid = static fn ($v): bool => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) !== false;

    if ($valid($get['from'] ?? null) && $valid($get['to'] ?? null) && $get['from'] <= $get['to']
        && strtotime($get['to']) - strtotime($get['from']) <= 5 * 366 * 86400) {
        return ['from' => $get['from'], 'to' => min($get['to'], $today), 'preset' => -1, 'all' => false,
            'label' => date('j M Y', strtotime($get['from'])) . ' to ' . date('j M Y', strtotime($get['to']))];
    }

    $preset = isset($get['period']) && is_scalar($get['period']) && ctype_digit((string) $get['period']) && isset(OVERSIGHT_PRESETS[(int) $get['period']]) ? (int) $get['period'] : 90;

    return [
        'from' => $preset > 0 ? date('Y-m-d', strtotime('-' . ($preset - 1) . ' days')) : '2000-01-01',
        'to' => $today, 'preset' => $preset, 'all' => $preset === 0, 'label' => OVERSIGHT_PRESETS[$preset],
    ];
}

// "All time" starts at the first application or placement in scope (capped at 5 years) so charts are not mostly empty.
function oversightEffectiveRange(PDO $pdo, array $ids, array $range): array
{
    if (!$range['all']) {
        return $range;
    }

    $first = $pdo->query('SELECT MIN(DATE(submitted_at)) FROM applications WHERE preferred_department_id IN (' . idList($ids) . ')')->fetchColumn();
    $range['from'] = max($first ?: date('Y-m-d', strtotime('-364 days')), date('Y-m-d', strtotime('-5 years')));

    return $range;
}

function rangeLabel(string $from, string $to): string
{
    return date('j M Y', strtotime($from)) . ' to ' . date('j M Y', strtotime($to));
}

// The comparison asked for with ?compare= : none, previous (the period just before), dept:ID or min:ID.
// Returns ['mode' => none|previous|unit, 'label', 'ids', 'from', 'to'].
function oversightComparison(array $get, array $scope, array $units, array $selection, array $range): array
{
    $none = ['mode' => 'none', 'label' => '', 'ids' => $selection['ids'], 'from' => $range['from'], 'to' => $range['to']];
    $compare = is_string($get['compare'] ?? null) ? $get['compare'] : 'none';

    if ($compare === 'previous' && !$range['all']) {
        $length = (int) round((strtotime($range['to']) - strtotime($range['from'])) / 86400) + 1;
        $to = date('Y-m-d', strtotime($range['from'] . ' -1 day'));
        $from = date('Y-m-d', strtotime($to . ' -' . ($length - 1) . ' days'));

        return ['mode' => 'previous', 'label' => 'Previous period', 'ids' => $selection['ids'], 'from' => $from, 'to' => $to];
    }

    if (preg_match('/^(dept|min):(\d+)$/', $compare, $m)) {
        $id = (int) $m[2];

        foreach ($units['departments'] as $d) {
            if ($m[1] === 'dept' && $d['id'] === $id && [$id] !== $selection['ids']) {
                return ['mode' => 'unit', 'label' => $d['name'], 'ids' => [$id]] + $none;
            }
        }

        if ($m[1] === 'min' && isset($units['ministries'][$id]) && $selection['ministry'] !== $id) {
            $ids = array_values(array_map(static fn (array $d): int => $d['id'], array_filter($units['departments'], static fn (array $d): bool => $d['ministry_id'] === $id)));

            return ['mode' => 'unit', 'label' => $units['ministries'][$id], 'ids' => $ids] + $none;
        }
    }

    return $none;
}

/* ================================================================== */
/* Time buckets                                                        */
/* ================================================================== */

// Weeks (Monday to Sunday) for ranges up to about 14 weeks, otherwise calendar months.
// Each bucket: start, end (Y-m-d), label.
function chartBuckets(string $from, string $to): array
{
    $buckets = [];
    $span = (int) round((strtotime($to) - strtotime($from)) / 86400) + 1;

    if ($span <= 100) {
        $day = new DateTimeImmutable($from);
        $day = $day->modify('-' . ((int) $day->format('N') - 1) . ' days');

        for ($last = new DateTimeImmutable($to); $day <= $last; $day = $day->modify('+7 days')) {
            $start = max($day->format('Y-m-d'), $from);
            $end = min($day->modify('+6 days')->format('Y-m-d'), $to);
            $buckets[] = ['start' => $start, 'end' => $end, 'label' => date('j M', strtotime($start))];
        }

        return $buckets;
    }

    $month = new DateTimeImmutable(substr($from, 0, 7) . '-01');

    for ($last = new DateTimeImmutable($to); $month <= $last; $month = $month->modify('+1 month')) {
        $start = max($month->format('Y-m-d'), $from);
        $end = min($month->modify('last day of this month')->format('Y-m-d'), $to);
        $buckets[] = ['start' => $start, 'end' => $end, 'label' => date('M Y', strtotime($start))];
    }

    return $buckets;
}

function bucketIndex(array $buckets, string $date): int
{
    foreach ($buckets as $index => $bucket) {
        if ($date >= $bucket['start'] && $date <= $bucket['end']) {
            return $index;
        }
    }

    return -1;
}

/* ================================================================== */
/* Series for line charts: one value (or null) per bucket              */
/* ================================================================== */

function seriesApplications(PDO $pdo, array $ids, array $buckets): array
{
    $values = array_fill(0, count($buckets), 0);
    $statement = $pdo->prepare('SELECT DATE(submitted_at) AS d, COUNT(*) AS n FROM applications WHERE preferred_department_id IN (' . idList($ids) . ') AND submitted_at >= :from AND submitted_at < :to GROUP BY d');
    $statement->execute(['from' => $buckets[0]['start'], 'to' => date('Y-m-d', strtotime(end($buckets)['end'] . ' +1 day'))]);

    foreach ($statement->fetchAll() as $row) {
        if (($index = bucketIndex($buckets, $row['d'])) >= 0) {
            $values[$index] += (int) $row['n'];
        }
    }

    return $values;
}

function seriesHeadcount(PDO $pdo, array $ids, array $buckets): array
{
    $statement = $pdo->prepare(
        "SELECT start_date, end_date FROM placements WHERE department_id IN (" . idList($ids) . ")
         AND status IN ('confirmed', 'completed', 'terminated') AND start_date <= :to AND end_date >= :from"
    );
    $statement->execute(['from' => $buckets[0]['start'], 'to' => end($buckets)['end']]);
    $placements = $statement->fetchAll();
    $values = [];

    foreach ($buckets as $bucket) {
        $values[] = count(array_filter($placements, static fn (array $p): bool => $p['start_date'] <= $bucket['end'] && $p['end_date'] >= $bucket['start']));
    }

    return $values;
}

function percentSeries(array $buckets, array $parts, array $wholes): array
{
    $values = [];

    foreach (array_keys($buckets) as $i) {
        $values[] = ($wholes[$i] ?? 0) > 0 ? round($parts[$i] / $wholes[$i] * 100, 1) : null;
    }

    return $values;
}

function seriesAttendance(PDO $pdo, array $ids, array $buckets): array
{
    $statement = $pdo->prepare(
        "SELECT ar.work_date AS d, SUM(ar.status IN ('present', 'late')) AS attended, COUNT(*) AS marked
         FROM attendance_records ar INNER JOIN placements p ON p.placement_id = ar.placement_id
         WHERE p.department_id IN (" . idList($ids) . ') AND ar.work_date BETWEEN :from AND :to GROUP BY ar.work_date'
    );
    $statement->execute(['from' => $buckets[0]['start'], 'to' => end($buckets)['end']]);
    $parts = $wholes = array_fill(0, count($buckets), 0);

    foreach ($statement->fetchAll() as $row) {
        if (($index = bucketIndex($buckets, $row['d'])) >= 0) {
            $parts[$index] += (int) $row['attended'];
            $wholes[$index] += (int) $row['marked'];
        }
    }

    return percentSeries($buckets, $parts, $wholes);
}

function seriesLogsOnTime(PDO $pdo, array $ids, array $buckets): array
{
    $statement = $pdo->prepare(
        "SELECT l.week_start AS d, COUNT(*) AS n, SUM(l.is_late) AS late
         FROM weekly_logs l INNER JOIN placements p ON p.placement_id = l.placement_id
         WHERE p.department_id IN (" . idList($ids) . ") AND l.status <> 'draft' AND l.week_start BETWEEN :from AND :to GROUP BY l.week_start"
    );
    $statement->execute(['from' => $buckets[0]['start'], 'to' => end($buckets)['end']]);
    $parts = $wholes = array_fill(0, count($buckets), 0);

    foreach ($statement->fetchAll() as $row) {
        if (($index = bucketIndex($buckets, $row['d'])) >= 0) {
            $parts[$index] += (int) $row['n'] - (int) $row['late'];
            $wholes[$index] += (int) $row['n'];
        }
    }

    return percentSeries($buckets, $parts, $wholes);
}

// Average days from submission to the first decision, for applications submitted in each bucket.
function seriesDecisionDays(PDO $pdo, array $ids, array $buckets): array
{
    $statement = $pdo->prepare(
        "SELECT DATE(s.created_at) AS d, COUNT(*) AS n, SUM(TIMESTAMPDIFF(HOUR, s.created_at, f.first_at)) AS hours
         FROM application_events s
         INNER JOIN applications a ON a.application_id = s.application_id
         INNER JOIN (SELECT application_id, MIN(created_at) AS first_at FROM application_events
                     WHERE to_status IN ('accepted', 'rejected', 'waitlisted') GROUP BY application_id) f ON f.application_id = s.application_id
         WHERE s.event_type = 'submitted' AND a.preferred_department_id IN (" . idList($ids) . ')
           AND s.created_at >= :from AND s.created_at < :to GROUP BY d'
    );
    $statement->execute(['from' => $buckets[0]['start'], 'to' => date('Y-m-d', strtotime(end($buckets)['end'] . ' +1 day'))]);
    $hours = $counts = array_fill(0, count($buckets), 0);

    foreach ($statement->fetchAll() as $row) {
        if (($index = bucketIndex($buckets, $row['d'])) >= 0) {
            $hours[$index] += (int) $row['hours'];
            $counts[$index] += (int) $row['n'];
        }
    }

    return array_map(static fn ($h, $n) => $n > 0 ? round($h / $n / 24, 1) : null, $hours, $counts);
}

/* ================================================================== */
/* Breakdowns for bar and pie charts: [labels, values]                 */
/* ================================================================== */

// Turns rows of [label, number] into ['labels' => [...], 'values' => [...]], optionally in a fixed label order.
function breakdown(array $rows, array $order = [], int $top = 0): array
{
    $map = [];

    foreach ($rows as [$label, $number]) {
        $map[$label] = ($map[$label] ?? 0) + (int) $number;
    }

    if ($order) {
        $ordered = [];

        foreach ($order as $label) {
            if (($map[$label] ?? 0) > 0) {
                $ordered[$label] = $map[$label];
            }
        }

        $map = $ordered;
    } else {
        arsort($map);

        if ($top > 0) {
            $map = array_slice($map, 0, $top, true);
        }
    }

    return ['labels' => array_keys($map), 'values' => array_values($map)];
}

function fetchRows(PDO $pdo, string $sql, array $params): array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return array_map('array_values', $statement->fetchAll(PDO::FETCH_ASSOC));
}

function breakApplicationOutcomes(PDO $pdo, array $ids, string $from, string $to): array
{
    $names = ['submitted' => 'Awaiting review', 'under_review' => 'Under review', 'waitlisted' => 'Waitlisted', 'accepted' => 'Accepted', 'completed' => 'Completed', 'rejected' => 'Rejected', 'withdrawn' => 'Withdrawn'];
    $rows = fetchRows($pdo, 'SELECT status, COUNT(*) FROM applications WHERE preferred_department_id IN (' . idList($ids) . ') AND submitted_at >= :from AND submitted_at < :to GROUP BY status',
        ['from' => $from, 'to' => date('Y-m-d', strtotime($to . ' +1 day'))]);

    return breakdown(array_map(static fn (array $r): array => [$names[$r[0]] ?? $r[0], $r[1]], $rows), array_values($names));
}

function breakOfferResponses(PDO $pdo, array $ids, string $from, string $to): array
{
    $map = ['confirmed' => 'Accepted', 'completed' => 'Accepted', 'terminated' => 'Accepted', 'declined' => 'Declined', 'expired' => 'Expired', 'withdrawn' => 'Withdrawn by HR', 'offered' => 'Awaiting reply'];
    $rows = fetchRows($pdo, 'SELECT status, COUNT(*) FROM placements WHERE department_id IN (' . idList($ids) . ') AND created_at >= :from AND created_at < :to GROUP BY status',
        ['from' => $from, 'to' => date('Y-m-d', strtotime($to . ' +1 day'))]);

    return breakdown(array_filter(array_map(static fn (array $r): ?array => isset($map[$r[0]]) ? [$map[$r[0]], $r[1]] : null, $rows)), ['Accepted', 'Declined', 'Expired', 'Withdrawn by HR', 'Awaiting reply']);
}

function breakAttendanceMix(PDO $pdo, array $ids, string $from, string $to): array
{
    $rows = fetchRows($pdo, 'SELECT ar.status, COUNT(*) FROM attendance_records ar INNER JOIN placements p ON p.placement_id = ar.placement_id
        WHERE p.department_id IN (' . idList($ids) . ') AND ar.work_date BETWEEN :from AND :to GROUP BY ar.status', ['from' => $from, 'to' => $to]);

    return breakdown(array_map(static fn (array $r): array => [ATTENDANCE_STATUSES[$r[0]] ?? $r[0], $r[1]], $rows), array_values(ATTENDANCE_STATUSES));
}

function breakLogMix(PDO $pdo, array $ids, string $from, string $to): array
{
    $rows = fetchRows($pdo, "SELECT CASE WHEN l.status = 'submitted' AND l.is_late = 1 THEN 'Submitted late' ELSE l.status END, COUNT(*)
        FROM weekly_logs l INNER JOIN placements p ON p.placement_id = l.placement_id
        WHERE p.department_id IN (" . idList($ids) . ') AND l.week_start BETWEEN :from AND :to GROUP BY 1', ['from' => $from, 'to' => $to]);
    $names = ['approved' => 'Approved', 'Submitted late' => 'Submitted late', 'submitted' => 'Awaiting review', 'returned' => 'Returned', 'draft' => 'Draft'];

    return breakdown(array_map(static fn (array $r): array => [$names[$r[0]] ?? $r[0], $r[1]], $rows), array_values($names));
}

function breakPlacementOutcomes(PDO $pdo, array $ids, string $from, string $to): array
{
    $names = ['confirmed' => 'Running', 'completed' => 'Completed', 'terminated' => 'Ended early', 'declined' => 'Declined', 'expired' => 'Expired', 'withdrawn' => 'Withdrawn by HR'];
    $rows = fetchRows($pdo, 'SELECT status, COUNT(*) FROM placements WHERE department_id IN (' . idList($ids) . ') AND created_at >= :from AND created_at < :to GROUP BY status',
        ['from' => $from, 'to' => date('Y-m-d', strtotime($to . ' +1 day'))]);

    return breakdown(array_filter(array_map(static fn (array $r): ?array => isset($names[$r[0]]) ? [$names[$r[0]], $r[1]] : null, $rows)), array_values($names));
}

// Students whose placement started in the period, grouped by an academic or residence field.
function breakStarted(PDO $pdo, array $ids, string $from, string $to, string $column, array $order = [], int $top = 0): array
{
    $source = ['academic_qualification' => 'student_academic', 'institution' => 'student_academic', 'course_name' => 'student_academic', 'gender' => 'student_personal', 'county' => 'student_residence'][$column];
    $rows = fetchRows($pdo, "SELECT COALESCE(NULLIF(t.$column, ''), 'Not stated'), COUNT(*)
        FROM placements p INNER JOIN $source t ON t.user_id = p.user_id
        WHERE p.department_id IN (" . idList($ids) . ") AND p.status IN ('confirmed', 'completed', 'terminated') AND p.start_date BETWEEN :from AND :to GROUP BY 1",
        ['from' => $from, 'to' => $to]);

    return breakdown($rows, $order, $top);
}

function breakQualification(PDO $pdo, array $ids, string $from, string $to): array { return breakStarted($pdo, $ids, $from, $to, 'academic_qualification', ['Degree', 'Diploma', 'Certificate']); }
function breakGender(PDO $pdo, array $ids, string $from, string $to): array { return breakStarted($pdo, $ids, $from, $to, 'gender', ['Female', 'Male']); }
function breakInstitutions(PDO $pdo, array $ids, string $from, string $to): array { return breakStarted($pdo, $ids, $from, $to, 'institution', [], 10); }
function breakCourses(PDO $pdo, array $ids, string $from, string $to): array { return breakStarted($pdo, $ids, $from, $to, 'course_name', [], 10); }
function breakCounties(PDO $pdo, array $ids, string $from, string $to): array { return breakStarted($pdo, $ids, $from, $to, 'county', [], 10); }

function breakWeeksRequested(PDO $pdo, array $ids, string $from, string $to): array
{
    $rows = fetchRows($pdo, "SELECT CONCAT(requested_weeks, ' weeks'), COUNT(*) FROM applications WHERE preferred_department_id IN (" . idList($ids) . ')
        AND requested_weeks > 0 AND submitted_at >= :from AND submitted_at < :to GROUP BY requested_weeks ORDER BY requested_weeks',
        ['from' => $from, 'to' => date('Y-m-d', strtotime($to . ' +1 day'))]);

    return ['labels' => array_column($rows, 0), 'values' => array_map('intval', array_column($rows, 1))];
}

// Current attachees per supervisor (running now): a check on whether students are spread evenly.
function breakSupervisorLoad(PDO $pdo, array $ids, string $from, string $to): array
{
    $rows = fetchRows($pdo, "SELECT COALESCE(NULLIF(TRIM(CONCAT(sp.first_name, ' ', sp.other_names)), ''), u.email), COUNT(p.placement_id)
        FROM supervisor_assignments sa INNER JOIN users u ON u.user_id = sa.user_id AND u.status = 'active'
        LEFT JOIN staff_profiles sp ON sp.user_id = u.user_id
        LEFT JOIN placements p ON p.supervisor_user_id = u.user_id AND p.status IN ('offered', 'confirmed') AND p.end_date >= CURDATE()
        WHERE sa.department_id IN (" . idList($ids) . ') GROUP BY u.user_id, 1', []);

    return breakdown($rows, [], 15);
}

/* ================================================================== */
/* By-unit comparisons (several departments in one chart)              */
/* ================================================================== */

// Returns ['labels' => department names, 'series' => [name => values]] for the departments in $ids.
function unitNames(PDO $pdo, array $ids): array
{
    return array_column($pdo->query('SELECT department_id, name FROM departments WHERE department_id IN (' . idList($ids) . ') ORDER BY name')->fetchAll(), 'name', 'department_id');
}

function byUnitCapacity(PDO $pdo, array $ids, string $from, string $to): array
{
    $names = unitNames($pdo, $ids);
    $today = date('Y-m-d');
    $capacity = array_column($pdo->query('SELECT department_id, capacity FROM department_settings WHERE department_id IN (' . idList($ids) . ')')->fetchAll(), 'capacity', 'department_id');
    $use = array_column(fetchRowsAssoc($pdo, 'SELECT department_id, COUNT(*) AS n FROM placements WHERE department_id IN (' . idList($ids) . ') AND status IN ' . OCCUPYING_STATUSES . ' AND end_date >= :t GROUP BY department_id', ['t' => $today]), 'n', 'department_id');
    $labels = array_values($names);
    $series = ['Capacity' => [], 'Places in use' => []];

    foreach (array_keys($names) as $id) {
        $series['Capacity'][] = (int) ($capacity[$id] ?? 0);
        $series['Places in use'][] = (int) ($use[$id] ?? 0);
    }

    return ['labels' => $labels, 'series' => $series];
}

function fetchRowsAssoc(PDO $pdo, string $sql, array $params): array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function byUnitAttendance(PDO $pdo, array $ids, string $from, string $to): array
{
    $names = unitNames($pdo, $ids);
    $attendance = [];
    foreach (fetchRowsAssoc($pdo, "SELECT p.department_id, SUM(ar.status IN ('present', 'late')) AS a, COUNT(*) AS n FROM attendance_records ar
        INNER JOIN placements p ON p.placement_id = ar.placement_id WHERE p.department_id IN (" . idList($ids) . ') AND ar.work_date BETWEEN :from AND :to GROUP BY p.department_id', ['from' => $from, 'to' => $to]) as $r) {
        $attendance[$r['department_id']] = $r['n'] > 0 ? round($r['a'] / $r['n'] * 100, 1) : null;
    }
    $logs = [];
    foreach (fetchRowsAssoc($pdo, "SELECT p.department_id, COUNT(*) - SUM(l.is_late) AS ontime, COUNT(*) AS n FROM weekly_logs l
        INNER JOIN placements p ON p.placement_id = l.placement_id WHERE p.department_id IN (" . idList($ids) . ") AND l.status <> 'draft' AND l.week_start BETWEEN :from AND :to GROUP BY p.department_id", ['from' => $from, 'to' => $to]) as $r) {
        $logs[$r['department_id']] = $r['n'] > 0 ? round($r['ontime'] / $r['n'] * 100, 1) : null;
    }
    $series = ['Attendance %' => [], 'Logs on time %' => []];

    foreach (array_keys($names) as $id) {
        $series['Attendance %'][] = $attendance[$id] ?? null;
        $series['Logs on time %'][] = $logs[$id] ?? null;
    }

    return ['labels' => array_values($names), 'series' => $series];
}

function byUnitApplications(PDO $pdo, array $ids, string $from, string $to): array
{
    $names = unitNames($pdo, $ids);
    $rows = array_column(fetchRowsAssoc($pdo, 'SELECT preferred_department_id AS d, COUNT(*) AS n FROM applications WHERE preferred_department_id IN (' . idList($ids) . ') AND submitted_at >= :from AND submitted_at < :to GROUP BY d',
        ['from' => $from, 'to' => date('Y-m-d', strtotime($to . ' +1 day'))]), 'n', 'd');
    $series = ['Applications' => []];

    foreach (array_keys($names) as $id) {
        $series['Applications'][] = (int) ($rows[$id] ?? 0);
    }

    return ['labels' => array_values($names), 'series' => $series];
}

/* ================================================================== */
/* One call per page                                                   */
/* ================================================================== */

// Scope, filters, range and comparison for the current request, plus the 'chart' context buildChart() wants.
function oversightContext(PDO $pdo): array
{
    $scope = requireOversight($pdo);
    $units = oversightUnits($pdo, $scope);
    $selection = oversightSelection($scope, $units, $_GET);
    $range = oversightRange($_GET);
    $effective = oversightEffectiveRange($pdo, $selection['ids'], $range);
    $comparison = oversightComparison($_GET, $scope, $units, $selection, $effective);

    return [
        'scope' => $scope, 'units' => $units, 'selection' => $selection, 'range' => $range, 'effective' => $effective, 'comparison' => $comparison,
        'chart' => ['selection' => $selection, 'range' => $effective, 'comparison' => $comparison],
    ];
}

// The filters as query parameters, so links and exports keep them. Only values that were accepted are included.
function oversightQuery(array $context, array $extra = []): array
{
    $query = [];

    if ($context['range']['preset'] === -1) {
        $query['from'] = $context['range']['from'];
        $query['to'] = $context['range']['to'];
    } else {
        $query['period'] = $context['range']['preset'];
    }

    foreach (['ministry', 'department'] as $key) {
        if ($context['selection'][$key] > 0) {
            $query[$key] = $context['selection'][$key];
        }
    }

    if ($context['comparison']['mode'] !== 'none' && is_string($_GET['compare'] ?? null)) {
        $query['compare'] = $_GET['compare'];
    }

    return $extra + $query;
}