<?php

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/working_days.php';
require_once __DIR__ . '/attachment.php';
require_once __DIR__ . '/capacity.php';
require_once __DIR__ . '/oversight.php';
require_once __DIR__ . '/attachment.php';

// Table reports for the oversight roles, each for a list of department ids (the user's scope, narrowed by
// their filters). Read-only. Only departmentStudents() returns student names, and only a department-level
// director may call it. Staff (supervisors, HR officers) are named because their workload is what is overseen.

// Writes a CSV download and stops. Cells starting with = + - @ are quoted so spreadsheets do not run them.
// Every export is recorded in the audit log. Call before any output.
function streamDirectorCsv(PDO $pdo, string $report, array $headers, array $rows): void
{
    auditLogSafe($pdo, 'report.exported', 'success', ['target_type' => 'report', 'target_id' => $report, 'details' => ['rows' => count($rows)]]);

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="iaims-' . $report . '-' . date('Ymd') . '.csv"');
    header('Cache-Control: no-store');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // so Excel reads UTF-8
    fputcsv($out, $headers);

    foreach ($rows as $row) {
        fputcsv($out, array_map(static fn ($cell): string => preg_match('/^[=+\-@\t\r]/', (string) $cell) ? "'" . $cell : (string) $cell, $row));
    }

    fclose($out);
    exit;
}

function percentOf(int|float $part, int|float $whole): ?int
{
    return $whole > 0 ? (int) round($part / $whole * 100) : null;
}

/* ================================================================== */
/* Capacity and pipeline                                               */
/* ================================================================== */

// One row per active department: capacity, places in use, the queue, and whether it is accepting.
function directorCapacityRows(PDO $pdo, array $ids): array
{
    $statement = $pdo->prepare(
        "SELECT m.ministry_id, m.name AS ministry, d.department_id, d.name AS department,
                COALESCE(ds.capacity, 0) AS capacity, COALESCE(ds.accepting_applications, 1) AS accepting,
                (SELECT COUNT(*) FROM placements p WHERE p.department_id = d.department_id
                    AND p.status IN " . OCCUPYING_STATUSES . " AND p.end_date >= :today) AS in_use,
                (SELECT COUNT(*) FROM placements p WHERE p.department_id = d.department_id AND p.status = 'confirmed'
                    AND p.start_date <= :today2 AND p.end_date >= :today3) AS running,
                (SELECT COUNT(*) FROM applications a WHERE a.preferred_department_id = d.department_id AND a.status = 'submitted') AS awaiting_review,
                (SELECT COUNT(*) FROM applications a WHERE a.preferred_department_id = d.department_id AND a.status = 'under_review') AS in_review,
                (SELECT COUNT(*) FROM applications a WHERE a.preferred_department_id = d.department_id AND a.status = 'waitlisted') AS waitlisted,
                (SELECT MIN(a.submitted_at) FROM applications a WHERE a.preferred_department_id = d.department_id AND a.status = 'submitted') AS oldest_waiting
         FROM departments d
         INNER JOIN ministries m ON m.ministry_id = d.ministry_id
         LEFT JOIN department_settings ds ON ds.department_id = d.department_id
         WHERE d.status = 'active' AND m.status = 'active' AND d.department_id IN (" . idList($ids) . ")
         ORDER BY m.name, d.name"
    );
    $statement->execute(['today' => date('Y-m-d'), 'today2' => date('Y-m-d'), 'today3' => date('Y-m-d')]);

    return array_map(static function (array $row): array {
        foreach (['capacity', 'accepting', 'in_use', 'running', 'awaiting_review', 'in_review', 'waitlisted'] as $key) {
            $row[$key] = (int) $row[$key];
        }

        $row['free'] = max(0, $row['capacity'] - $row['in_use']);
        $row['utilisation'] = percentOf($row['in_use'], $row['capacity']);
        $row['oldest_days'] = $row['oldest_waiting'] ? (int) floor((time() - strtotime($row['oldest_waiting'])) / 86400) : null;

        return $row;
    }, $statement->fetchAll());
}

/* ================================================================== */
/* Attachment performance                                              */
/* ================================================================== */

// Per department: attendance, logs, clearance, letters. Placements counted are the ones that have started.
function directorAttachmentRows(PDO $pdo, array $ids): array
{
    $today = date('Y-m-d');
    $filter = ' AND d.department_id IN (' . idList($ids) . ')';
    $bind = [];

    $rows = [];
    $statement = $pdo->prepare(
        "SELECT d.department_id, d.name AS department, m.name AS ministry
         FROM departments d INNER JOIN ministries m ON m.ministry_id = d.ministry_id
         WHERE d.status = 'active' AND m.status = 'active'" . $filter . ' ORDER BY m.name, d.name'
    );
    $statement->execute($bind);

    foreach ($statement->fetchAll() as $row) {
        $rows[(int) $row['department_id']] = $row + [
            'attachees' => 0, 'marked' => 0, 'attended' => 0, 'below' => 0,
            'logs_submitted' => 0, 'logs_late' => 0, 'logs_approved' => 0, 'logs_waiting' => 0, 'logs_overdue_review' => 0,
            'review_days' => null, 'clearance_requested' => 0, 'cleared' => 0, 'letters' => 0,
        ];
    }

    // Placements that have started (confirmed, completed or ended early).
    $placements = $pdo->prepare(
        "SELECT p.placement_id, p.department_id, p.status FROM placements p INNER JOIN departments d ON d.department_id = p.department_id
         WHERE p.status IN ('confirmed', 'completed', 'terminated') AND p.start_date <= :today" . $filter
    );
    $placements->execute(['today' => $today] + $bind);
    $byPlacement = [];

    foreach ($placements->fetchAll() as $placement) {
        $department = (int) $placement['department_id'];

        if (!isset($rows[$department])) {
            continue;
        }

        $byPlacement[(int) $placement['placement_id']] = $department;

        if ($placement['status'] === 'confirmed') {
            $rows[$department]['attachees']++;
        }
    }

    if ($byPlacement) {
        $ids = implode(',', array_map('intval', array_keys($byPlacement)));

        // Attendance per placement: students are "below" once they have a few days marked and sit under the line.
        foreach ($pdo->query(
            "SELECT placement_id, COUNT(*) AS marked, SUM(status IN ('present', 'late')) AS attended
             FROM attendance_records WHERE placement_id IN ($ids) GROUP BY placement_id"
        )->fetchAll() as $row) {
            $department = $byPlacement[(int) $row['placement_id']];
            $rows[$department]['marked'] += (int) $row['marked'];
            $rows[$department]['attended'] += (int) $row['attended'];

            if ((int) $row['marked'] >= 5 && percentOf((int) $row['attended'], (int) $row['marked']) < ATTENDANCE_REQUIRED_PERCENT) {
                $rows[$department]['below']++;
            }
        }

        foreach ($pdo->query(
            "SELECT placement_id, COUNT(*) AS submitted, SUM(is_late) AS late, SUM(status = 'approved') AS approved,
                    SUM(status = 'submitted') AS waiting,
                    SUM(status = 'submitted' AND submitted_at < DATE_SUB(NOW(), INTERVAL 7 DAY)) AS overdue,
                    SUM(CASE WHEN reviewed_at > '1970-01-01' THEN TIMESTAMPDIFF(HOUR, submitted_at, reviewed_at) ELSE 0 END) AS review_hours,
                    SUM(reviewed_at > '1970-01-01') AS reviewed
             FROM weekly_logs WHERE placement_id IN ($ids) AND status <> 'draft' GROUP BY placement_id"
        )->fetchAll() as $row) {
            $department = $byPlacement[(int) $row['placement_id']];
            $rows[$department]['logs_submitted'] += (int) $row['submitted'];
            $rows[$department]['logs_late'] += (int) $row['late'];
            $rows[$department]['logs_approved'] += (int) $row['approved'];
            $rows[$department]['logs_waiting'] += (int) $row['waiting'];
            $rows[$department]['logs_overdue_review'] += (int) $row['overdue'];
            $rows[$department]['_review_hours'] = ($rows[$department]['_review_hours'] ?? 0) + (int) $row['review_hours'];
            $rows[$department]['_reviewed'] = ($rows[$department]['_reviewed'] ?? 0) + (int) $row['reviewed'];
        }

        foreach ($pdo->query("SELECT placement_id, status FROM clearances WHERE placement_id IN ($ids)")->fetchAll() as $row) {
            if ($row['status'] === 'requested') {
                $rows[$byPlacement[(int) $row['placement_id']]]['clearance_requested']++;
            } elseif ($row['status'] === 'cleared') {
                $rows[$byPlacement[(int) $row['placement_id']]]['cleared']++;
            }
        }

        foreach ($pdo->query("SELECT placement_id FROM recommendation_letters WHERE placement_id IN ($ids) AND status = 'released'")->fetchAll() as $row) {
            $rows[$byPlacement[(int) $row['placement_id']]]['letters']++;
        }
    }

    foreach ($rows as &$row) {
        $row['attendance'] = percentOf($row['attended'], $row['marked']);
        $row['on_time'] = percentOf($row['logs_submitted'] - $row['logs_late'], $row['logs_submitted']);
        $row['review_days'] = !empty($row['_reviewed']) ? round($row['_review_hours'] / $row['_reviewed'] / 24, 1) : null;
    }
    unset($row);

    return array_values(array_filter($rows, static fn (array $row): bool => $row['attachees'] > 0 || $row['logs_submitted'] > 0 || $row['marked'] > 0 || $row['cleared'] > 0));
}

/* ================================================================== */
/* Staff workload                                                      */
/* ================================================================== */

function directorSupervisorRows(PDO $pdo, array $ids): array
{
    $today = date('Y-m-d');
    $holidays = activeHolidays($pdo);

    $statement = $pdo->prepare(
        "SELECT u.user_id, u.email, u.status, COALESCE(sp.first_name, '') AS first_name, COALESCE(sp.other_names, '') AS other_names,
                d.name AS department, m.name AS ministry
         FROM supervisor_assignments sa
         INNER JOIN users u ON u.user_id = sa.user_id
         LEFT JOIN staff_profiles sp ON sp.user_id = u.user_id
         INNER JOIN departments d ON d.department_id = sa.department_id
         INNER JOIN ministries m ON m.ministry_id = d.ministry_id
         WHERE u.status IN ('active', 'invited', 'suspended') AND sa.department_id IN (" . idList($ids) . ")
         ORDER BY m.name, d.name, sp.first_name"
    );
    $statement->execute();
    $rows = [];

    foreach ($statement->fetchAll() as $row) {
        $row['name'] = trim($row['first_name'] . ' ' . $row['other_names']) ?: $row['email'];
        $row += ['attachees' => 0, 'unmarked_days' => 0, 'logs_waiting' => 0, 'oldest_log_days' => null, 'clearance_waiting' => 0];
        $rows[$row['user_id']] = $row;
    }

    if (!$rows) {
        return [];
    }

    $placements = $pdo->query("SELECT placement_id, supervisor_user_id, start_date, end_date FROM placements WHERE status = 'confirmed' AND start_date <= '$today'")->fetchAll();

    foreach ($placements as $placement) {
        if (!isset($rows[$placement['supervisor_user_id']])) {
            continue;
        }

        $schedule = placementSchedule($placement, $holidays, $today);
        $marked = $pdo->prepare('SELECT COUNT(*) FROM attendance_records WHERE placement_id = :id AND work_date < :today');
        $marked->execute(['id' => $placement['placement_id'], 'today' => $today]);

        $row = &$rows[$placement['supervisor_user_id']];
        $row['unmarked_days'] += max(0, $schedule['done_days'] - (int) $marked->fetchColumn());

        if ($placement['end_date'] >= $today) {
            $row['attachees']++;
        }
        unset($row);
    }

    foreach ($pdo->query(
        "SELECT p.supervisor_user_id, COUNT(*) AS waiting, MIN(l.submitted_at) AS oldest
         FROM weekly_logs l INNER JOIN placements p ON p.placement_id = l.placement_id
         WHERE l.status = 'submitted' GROUP BY p.supervisor_user_id"
    )->fetchAll() as $row) {
        if (isset($rows[$row['supervisor_user_id']])) {
            $rows[$row['supervisor_user_id']]['logs_waiting'] = (int) $row['waiting'];
            $rows[$row['supervisor_user_id']]['oldest_log_days'] = (int) floor((time() - strtotime($row['oldest'])) / 86400);
        }
    }

    foreach ($pdo->query(
        "SELECT p.supervisor_user_id, COUNT(*) AS waiting FROM clearances c INNER JOIN placements p ON p.placement_id = c.placement_id
         WHERE c.status = 'requested' GROUP BY p.supervisor_user_id"
    )->fetchAll() as $row) {
        if (isset($rows[$row['supervisor_user_id']])) {
            $rows[$row['supervisor_user_id']]['clearance_waiting'] = (int) $row['waiting'];
        }
    }

    return array_values($rows);
}

function directorHrRows(PDO $pdo, array $ids, string $from): array
{
    $statement = $pdo->prepare(
        "SELECT u.user_id, u.email, u.status, COALESCE(sp.first_name, '') AS first_name, COALESCE(sp.other_names, '') AS other_names,
                d.department_id, d.name AS department, m.name AS ministry, COALESCE(ds.max_open_reviews, 5) AS max_open,
                (SELECT COUNT(*) FROM applications a WHERE a.reviewer_user_id = u.user_id AND a.status = 'under_review') AS open_reviews,
                (SELECT MIN(a.updated_at) FROM applications a WHERE a.reviewer_user_id = u.user_id AND a.status = 'under_review') AS oldest_open,
                (SELECT COUNT(*) FROM application_events e WHERE e.actor_user_id = u.user_id AND e.created_at >= :from
                    AND e.to_status IN ('accepted', 'rejected', 'waitlisted')) AS decisions
         FROM hr_assignments ha
         INNER JOIN users u ON u.user_id = ha.user_id
         LEFT JOIN staff_profiles sp ON sp.user_id = u.user_id
         INNER JOIN departments d ON d.department_id = ha.department_id
         INNER JOIN ministries m ON m.ministry_id = d.ministry_id
         LEFT JOIN department_settings ds ON ds.department_id = d.department_id
         WHERE u.status IN ('active', 'invited', 'suspended') AND ha.department_id IN (" . idList($ids) . ")
         ORDER BY m.name, d.name, sp.first_name"
    );
    $statement->execute(['from' => $from . ' 00:00:00']);

    return array_map(static function (array $row): array {
        $row['name'] = trim($row['first_name'] . ' ' . $row['other_names']) ?: $row['email'];
        $row['open_reviews'] = (int) $row['open_reviews'];
        $row['max_open'] = (int) $row['max_open'];
        $row['decisions'] = (int) $row['decisions'];
        $row['oldest_open_days'] = $row['oldest_open'] ? (int) floor((time() - strtotime($row['oldest_open'])) / 86400) : null;

        return $row;
    }, $statement->fetchAll());
}

/* ================================================================== */
/* Students (department-level directors only)                          */
/* ================================================================== */

const STUDENT_FILTERS = ['all' => 'All students', 'running' => 'On attachment now', 'below' => 'Below the attendance line', 'logs' => 'Logs waiting for review',
    'offered' => 'Offered, awaiting reply', 'ended' => 'Finished or ended early'];

// The department's students with their placement and progress. Returns named rows, so the caller must
// have checked $scope['can_see_names'] and must audit the view.
function departmentStudents(PDO $pdo, int $departmentId, string $filter): array
{
    $extra = ",
         (SELECT COUNT(*) FROM attendance_records ar WHERE ar.placement_id = p.placement_id) AS marked,
         (SELECT COUNT(*) FROM attendance_records ar WHERE ar.placement_id = p.placement_id AND ar.status IN ('present', 'late')) AS attended,
         (SELECT COUNT(*) FROM weekly_logs l WHERE l.placement_id = p.placement_id AND l.status = 'submitted') AS logs_waiting,
         (SELECT COUNT(*) FROM weekly_logs l WHERE l.placement_id = p.placement_id AND l.status <> 'draft') AS logs_submitted,
         COALESCE((SELECT c.status FROM clearances c WHERE c.placement_id = p.placement_id LIMIT 1), '') AS clearance_status";

    // The extra columns go into PLACEMENT_SELECT's select list, ahead of its FROM clause.
    $statement = $pdo->prepare(
        str_replace('FROM placements p', $extra . ' FROM placements p', PLACEMENT_SELECT)
        . " WHERE p.department_id = :department AND p.status IN ('offered', 'confirmed', 'completed', 'terminated') ORDER BY p.start_date DESC, student_first"
    );
    $statement->execute(['department' => $departmentId]);
    $rows = [];

    foreach ($statement->fetchAll() as $row) {
        $row = hydratePlacement($row);
        $row['attendance'] = percentOf((int) $row['attended'], (int) $row['marked']);
        $below = (int) $row['marked'] >= 5 && $row['attendance'] !== null && $row['attendance'] < ATTENDANCE_REQUIRED_PERCENT;
        $keep = match ($filter) {
            'running' => $row['status'] === 'confirmed' && $row['start_date'] <= date('Y-m-d') && $row['end_date'] >= date('Y-m-d'),
            'below' => $below,
            'logs' => (int) $row['logs_waiting'] > 0,
            'offered' => $row['status'] === 'offered',
            'ended' => in_array($row['status'], ['completed', 'terminated'], true) || ($row['status'] === 'confirmed' && $row['end_date'] < date('Y-m-d')),
            default => true,
        };

        if ($keep) {
            $row['below'] = $below;
            $rows[] = $row;
        }
    }

    return $rows;
}