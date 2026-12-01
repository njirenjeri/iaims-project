<?php

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/working_days.php';

// The attachment phase from the student's point of view, plus the read model the supervisor
// screens share: placements, attendance, weekly logs, clearance and recommendation letters.
// Supervisor actions (marking, reviewing, deciding) are in supervision.php.

const ATTENDANCE_STATUSES = ['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'excused' => 'Excused'];
const LOG_TEXT_MAX = 2000;
const NEVER = '1970-01-01 00:00:00';

/* ================================================================== */
/* Placements                                                          */
/* ================================================================== */

const PLACEMENT_SELECT = "SELECT p.*, d.name AS department_name, m.name AS ministry_name,
        u.email AS student_email,
        COALESCE(sp.first_name, '') AS student_first, COALESCE(sp.other_names, '') AS student_other,
        COALESCE(sp.phone_number, '') AS student_phone,
        COALESCE(sa.institution, '') AS institution, COALESCE(sa.course_name, '') AS course_name,
        COALESCE(sa.academic_qualification, '') AS academic_qualification,
        COALESCE(su.email, '') AS supervisor_email,
        COALESCE(ss.first_name, '') AS supervisor_first, COALESCE(ss.other_names, '') AS supervisor_other,
        COALESCE(ss.phone_number, '') AS supervisor_phone
    FROM placements p
    INNER JOIN departments d ON d.department_id = p.department_id
    INNER JOIN ministries m ON m.ministry_id = d.ministry_id
    INNER JOIN users u ON u.user_id = p.user_id
    LEFT JOIN student_personal sp ON sp.user_id = p.user_id
    LEFT JOIN student_academic sa ON sa.user_id = p.user_id
    LEFT JOIN users su ON su.user_id = p.supervisor_user_id
    LEFT JOIN staff_profiles ss ON ss.user_id = p.supervisor_user_id";

function hydratePlacement(array $row): array
{
    $row['student_name'] = trim($row['student_first'] . ' ' . $row['student_other']) ?: $row['student_email'];
    $row['supervisor_name'] = trim($row['supervisor_first'] . ' ' . $row['supervisor_other']) ?: $row['supervisor_email'];

    return $row;
}

// The student's current attachment: the most recent placement they have confirmed.
function getStudentPlacement(PDO $pdo, string $userId): ?array
{
    $statement = $pdo->prepare(
        PLACEMENT_SELECT . " WHERE p.user_id = :user_id AND p.status IN ('confirmed', 'completed', 'terminated')
         ORDER BY p.start_date DESC, p.placement_id DESC LIMIT 1"
    );
    $statement->execute(['user_id' => $userId]);
    $row = $statement->fetch();

    return $row ? hydratePlacement($row) : null;
}

/* ================================================================== */
/* Attendance                                                          */
/* ================================================================== */

// All attendance rows of a placement as work_date => row.
function attendanceRecords(PDO $pdo, int $placementId): array
{
    $statement = $pdo->prepare('SELECT * FROM attendance_records WHERE placement_id = :id');
    $statement->execute(['id' => $placementId]);
    $records = [];

    foreach ($statement->fetchAll() as $row) {
        $records[$row['work_date']] = $row;
    }

    return $records;
}

// Counts and the attendance percentage. Attended = present or late, out of the days the supervisor
// has marked (excused days count as marked, not attended). Days not marked yet are not held
// against the student. Change the formula here and every screen follows.
function attendanceSummary(array $records, array $schedule): array
{
    $counts = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];

    foreach ($schedule['days'] as $day) {
        if ($day <= $schedule['today'] && isset($records[$day])) {
            $counts[$records[$day]['status']]++;
        }
    }

    $marked = array_sum($counts);
    $percent = $marked > 0 ? (int) round(($counts['present'] + $counts['late']) / $marked * 100) : null;
    $dueDays = count(array_filter($schedule['days'], static fn (string $day): bool => $day <= $schedule['today']));

    return $counts + [
        'marked' => $marked,
        'unmarked' => max(0, $dueDays - $marked),
        'percent' => $percent,
        'required' => (int) ATTENDANCE_REQUIRED_PERCENT,
        'meets' => $percent === null || $percent >= (int) ATTENDANCE_REQUIRED_PERCENT,
    ];
}

function attendanceBadge(string $status): string
{
    $colours = ['present' => 'success', 'late' => 'warning', 'absent' => 'danger', 'excused' => 'info'];

    return sprintf(
        '<span class="badge text-bg-%s">%s</span>',
        $colours[$status] ?? 'secondary',
        escapeHtml(ATTENDANCE_STATUSES[$status] ?? ucfirst($status))
    );
}

// Open queries a student raised about a day: work_date => row.
function openAttendanceQueries(PDO $pdo, int $placementId): array
{
    $statement = $pdo->prepare("SELECT * FROM attendance_queries WHERE placement_id = :id AND status = 'open' ORDER BY query_id");
    $statement->execute(['id' => $placementId]);
    $queries = [];

    foreach ($statement->fetchAll() as $row) {
        $queries[$row['work_date']] = $row;
    }

    return $queries;
}

// The student asks the supervisor to look at a day again.
function createAttendanceQuery(PDO $pdo, array $placement, array $schedule, string $userId, string $date, string $message): array
{
    $message = trim(preg_replace('/\s+/', ' ', $message));

    if ($placement['user_id'] !== $userId || $placement['status'] !== 'confirmed') {
        return ['success' => false, 'message' => 'You cannot query this attendance.'];
    }

    if (!in_array($date, $schedule['days'], true) || $date > $schedule['today']) {
        return ['success' => false, 'message' => 'Choose a past working day of your attachment.'];
    }

    if (mb_strlen($message) < 5 || mb_strlen($message) > 500) {
        return ['success' => false, 'message' => 'Write 5 to 500 characters explaining what looks wrong.'];
    }

    $open = $pdo->prepare("SELECT COUNT(*) FROM attendance_queries WHERE placement_id = :id AND work_date = :date AND status = 'open'");
    $open->execute(['id' => $placement['placement_id'], 'date' => $date]);

    if ((int) $open->fetchColumn() > 0) {
        return ['success' => false, 'message' => 'You already have an open query for that day. Your supervisor will respond to it.'];
    }

    try {
        auditedTransaction($pdo, function (PDO $pdo) use ($placement, $date, $message, $userId) {
            $pdo->prepare(
                "INSERT INTO attendance_queries (placement_id, work_date, message, status, created_by, created_at)
                 VALUES (:placement, :date, :message, 'open', :user, :now)"
            )->execute([
                'placement' => $placement['placement_id'], 'date' => $date, 'message' => $message,
                'user' => $userId, 'now' => date('Y-m-d H:i:s'),
            ]);

            auditLog($pdo, 'attendance.queried', 'success', [
                'target_type' => 'placement',
                'target_id' => (string) $placement['placement_id'],
                'target_label' => $placement['student_name'],
                'details' => ['work_date' => $date],
            ]);
        });
    } catch (Throwable $exception) {
        error_log('IAIMS attendance query failed: ' . $exception->getMessage());

        return ['success' => false, 'message' => 'Could not send your query. Please try again.'];
    }

    return ['success' => true, 'message' => 'Your supervisor has been told. Any correction is recorded.'];
}

/* ================================================================== */
/* Weekly logs                                                         */
/* ================================================================== */

function logStatusBadge(string $status, bool $late = false): string
{
    $colours = ['draft' => 'warning', 'submitted' => 'primary', 'returned' => 'danger', 'approved' => 'success', 'not_started' => 'secondary'];
    $labels = ['not_started' => 'Not started'];
    $html = sprintf(
        '<span class="badge text-bg-%s">%s</span>',
        $colours[$status] ?? 'secondary',
        escapeHtml($labels[$status] ?? ucfirst($status))
    );

    return $late ? $html . ' <span class="badge text-bg-light border">Late</span>' : $html;
}

// All weekly logs of a placement as week_start => row.
function weeklyLogs(PDO $pdo, int $placementId): array
{
    $statement = $pdo->prepare('SELECT * FROM weekly_logs WHERE placement_id = :id ORDER BY week_start');
    $statement->execute(['id' => $placementId]);
    $logs = [];

    foreach ($statement->fetchAll() as $row) {
        $logs[$row['week_start']] = $row;
    }

    return $logs;
}

// work_date => entry for one log.
function weeklyLogDays(PDO $pdo, int $logId): array
{
    $statement = $pdo->prepare('SELECT work_date, entry FROM weekly_log_days WHERE log_id = :id');
    $statement->execute(['id' => $logId]);

    return array_column($statement->fetchAll(), 'entry', 'work_date');
}

// Entries written per log: log_id => count.
function weeklyLogDayCounts(PDO $pdo, int $placementId): array
{
    $statement = $pdo->prepare(
        'SELECT d.log_id, COUNT(*) AS total FROM weekly_log_days d
         INNER JOIN weekly_logs l ON l.log_id = d.log_id WHERE l.placement_id = :id GROUP BY d.log_id'
    );
    $statement->execute(['id' => $placementId]);

    return array_map('intval', array_column($statement->fetchAll(), 'total', 'log_id'));
}

// Friday 17:00 of the week (the time is LOG_DEADLINE_TIME).
function logDeadline(string $weekStart): DateTimeImmutable
{
    return new DateTimeImmutable($weekStart . ' +4 days ' . LOG_DEADLINE_TIME);
}

function logEditable(?array $log): bool
{
    return $log === null || in_array($log['status'], ['draft', 'returned'], true);
}

/**
 * Saves the days the student wrote and the week's summary as a draft. $entries is date => text for
 * the days posted; a blank text removes that day's entry. A submitted or approved week is locked.
 * There is exactly one weekly_logs row per placement and week (unique key), so saving again
 * only updates it.
 */
function saveWeeklyLogDraft(PDO $pdo, array $placement, array $schedule, string $userId, string $weekStart, array $entries, string $skills, string $challenges): array
{
    $weekDays = $schedule['weeks'][$weekStart] ?? null;

    if ($placement['user_id'] !== $userId || $placement['status'] !== 'confirmed' || $weekDays === null) {
        return ['success' => false, 'message' => 'That week is not part of your attachment.'];
    }

    if ($weekDays[0] > $schedule['today']) {
        return ['success' => false, 'message' => 'You can start this week\'s log on its first working day.'];
    }

    $skills = trim($skills);
    $challenges = trim($challenges);
    $clean = [];

    foreach ($weekDays as $day) {
        if ($day > $schedule['today'] || !array_key_exists($day, $entries)) {
            continue;
        }

        $text = is_string($entries[$day]) ? trim($entries[$day]) : '';

        if (mb_strlen($text) > LOG_TEXT_MAX) {
            return ['success' => false, 'message' => date('l j M', strtotime($day)) . ' is longer than ' . LOG_TEXT_MAX . ' characters.'];
        }

        $clean[$day] = $text;
    }

    foreach (['Skills gained' => $skills, 'Challenges' => $challenges] as $label => $value) {
        if (mb_strlen($value) > LOG_TEXT_MAX) {
            return ['success' => false, 'message' => $label . ' is longer than ' . LOG_TEXT_MAX . ' characters.'];
        }
    }

    try {
        $pdo->beginTransaction();
        $log = lockWeeklyLog($pdo, (int) $placement['placement_id'], $weekStart);

        if (!logEditable($log)) {
            $pdo->rollBack();

            return ['success' => false, 'message' => 'This week has been submitted and is locked.'];
        }

        $now = date('Y-m-d H:i:s');
        $upsert = $pdo->prepare(
            'INSERT INTO weekly_log_days (log_id, work_date, entry, updated_at) VALUES (:log, :date, :entry, :now)
             ON DUPLICATE KEY UPDATE entry = VALUES(entry), updated_at = VALUES(updated_at)'
        );
        $remove = $pdo->prepare('DELETE FROM weekly_log_days WHERE log_id = :log AND work_date = :date');

        foreach ($clean as $day => $text) {
            if ($text === '') {
                $remove->execute(['log' => $log['log_id'], 'date' => $day]);
            } else {
                $upsert->execute(['log' => $log['log_id'], 'date' => $day, 'entry' => $text, 'now' => $now]);
            }
        }

        $pdo->prepare('UPDATE weekly_logs SET skills = :skills, challenges = :challenges, updated_at = :now WHERE log_id = :log')
            ->execute(['skills' => $skills, 'challenges' => $challenges, 'now' => $now, 'log' => $log['log_id']]);

        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('IAIMS weekly log save failed: ' . $exception->getMessage());

        return ['success' => false, 'message' => 'Could not save your log. Please try again.'];
    }

    return ['success' => true, 'message' => 'Draft saved.'];
}

// Creates the week's row if it does not exist yet and returns it locked for this transaction.
function lockWeeklyLog(PDO $pdo, int $placementId, string $weekStart): array
{
    $now = date('Y-m-d H:i:s');

    $pdo->prepare(
        "INSERT INTO weekly_logs (placement_id, week_start, status, skills, challenges, supervisor_comment, created_at, updated_at)
         VALUES (:placement, :week, 'draft', '', '', '', :now, :now2)
         ON DUPLICATE KEY UPDATE log_id = log_id"
    )->execute(['placement' => $placementId, 'week' => $weekStart, 'now' => $now, 'now2' => $now]);

    $select = $pdo->prepare('SELECT * FROM weekly_logs WHERE placement_id = :placement AND week_start = :week FOR UPDATE');
    $select->execute(['placement' => $placementId, 'week' => $weekStart]);

    return $select->fetch();
}

// Submits the week once. Needs the week to be over, every working day written, and both summaries.
// A late submission is still accepted and flagged. The first time sets is_late; a resubmission after
// the supervisor returned it keeps the original flag.
function submitWeeklyLog(PDO $pdo, array $placement, array $schedule, string $userId, string $weekStart): array
{
    $weekDays = $schedule['weeks'][$weekStart] ?? null;

    if ($placement['user_id'] !== $userId || $placement['status'] !== 'confirmed' || $weekDays === null) {
        return ['success' => false, 'message' => 'That week is not part of your attachment.'];
    }

    $lastDay = $weekDays[count($weekDays) - 1];

    if ($lastDay > $schedule['today']) {
        return ['success' => false, 'message' => 'You can submit once the week\'s last working day (' . date('D j M', strtotime($lastDay)) . ') has arrived.'];
    }

    try {
        $result = auditedTransaction($pdo, function (PDO $pdo) use ($placement, $weekStart, $weekDays, $userId) {
            $log = lockWeeklyLog($pdo, (int) $placement['placement_id'], $weekStart);

            if (!logEditable($log)) {
                return ['success' => false, 'message' => 'This week has already been submitted.'];
            }

            $written = weeklyLogDays($pdo, (int) $log['log_id']);
            $missing = array_values(array_filter($weekDays, static fn (string $day): bool => trim((string) ($written[$day] ?? '')) === ''));

            if ($missing) {
                return ['success' => false, 'message' => 'Write an entry for every working day first. Missing: '
                    . implode(', ', array_map(static fn (string $day): string => date('D j M', strtotime($day)), $missing)) . '.'];
            }

            if (trim($log['skills']) === '' || trim($log['challenges']) === '') {
                return ['success' => false, 'message' => 'Fill in both "Skills gained" and "Challenges" before submitting.'];
            }

            $now = new DateTimeImmutable('now');
            $late = $log['status'] === 'draft' ? (int) ($now > logDeadline($weekStart)) : (int) $log['is_late'];

            $pdo->prepare(
                "UPDATE weekly_logs SET status = 'submitted', submitted_at = :now, is_late = :late, updated_at = :now2 WHERE log_id = :log"
            )->execute(['now' => $now->format('Y-m-d H:i:s'), 'late' => $late, 'now2' => $now->format('Y-m-d H:i:s'), 'log' => $log['log_id']]);

            auditLog($pdo, 'log.submitted', 'success', [
                'target_type' => 'weekly_log',
                'target_id' => (string) $log['log_id'],
                'target_label' => $placement['student_name'] . ' - week of ' . $weekStart,
                'details' => ['placement_id' => (int) $placement['placement_id'], 'week_start' => $weekStart, 'late' => $late, 'resubmitted' => $log['status'] === 'returned'],
            ]);

            return ['success' => true, 'message' => 'Week submitted. Your supervisor will review it.'];
        });
    } catch (Throwable $exception) {
        error_log('IAIMS weekly log submit failed: ' . $exception->getMessage());

        return ['success' => false, 'message' => 'Could not submit your log. Please try again.'];
    }

    return $result;
}

// Where a week stands for the student: not_started, or the log's own status.
function weekLogStatus(string $weekStart, ?array $log, array $schedule): string
{
    if ($log) {
        return $log['status'];
    }

    return $schedule['weeks'][$weekStart][0] > $schedule['today'] ? 'not_started' : 'draft';
}

/* ================================================================== */
/* Clearance                                                           */
/* ================================================================== */

function getClearance(PDO $pdo, int $placementId): ?array
{
    $statement = $pdo->prepare('SELECT * FROM clearances WHERE placement_id = :id LIMIT 1');
    $statement->execute(['id' => $placementId]);
    $row = $statement->fetch();

    return $row ?: null;
}

function clearanceBadge(string $status): string
{
    $colours = ['requested' => 'primary', 'returned' => 'danger', 'cleared' => 'success'];

    return sprintf('<span class="badge text-bg-%s">%s</span>', $colours[$status] ?? 'secondary', escapeHtml(ucfirst($status)));
}

// The date the student can first request clearance.
function clearanceOpensOn(array $placement): string
{
    return date('Y-m-d', strtotime($placement['end_date'] . ' -' . (int) CLEARANCE_OPENS_DAYS_BEFORE_END . ' days'));
}

// What has to be true before clearance can be requested: a list of [label, ok, detail].
function clearanceChecks(array $placement, array $schedule, array $summary, array $logs): array
{
    $overdue = [];

    foreach ($schedule['weeks'] as $weekStart => $days) {
        $lastDay = $days[count($days) - 1];

        if ($lastDay < $schedule['today'] && !in_array($logs[$weekStart]['status'] ?? 'none', ['submitted', 'approved'], true)) {
            $overdue[] = weekNumberOf($schedule, $weekStart);
        }
    }

    return [
        [
            'Attendance of at least ' . $summary['required'] . '%',
            $summary['meets'],
            $summary['percent'] === null ? 'Nothing marked yet' : 'You are at ' . $summary['percent'] . '%',
        ],
        [
            'Every finished week\'s log submitted',
            $overdue === [],
            $overdue === [] ? 'All up to date' : 'Still to submit: week ' . implode(', ', $overdue),
        ],
    ];
}

function requestClearance(PDO $pdo, array $placement, array $schedule, array $summary, array $logs, string $userId): array
{
    if ($placement['user_id'] !== $userId || $placement['status'] !== 'confirmed') {
        return ['success' => false, 'message' => 'You cannot request clearance for this attachment.'];
    }

    if ($schedule['today'] < clearanceOpensOn($placement)) {
        return ['success' => false, 'message' => 'Clearance opens on ' . date('j F', strtotime(clearanceOpensOn($placement))) . '.'];
    }

    foreach (clearanceChecks($placement, $schedule, $summary, $logs) as [$label, $ok, $detail]) {
        if (!$ok) {
            return ['success' => false, 'message' => $label . ' is not met yet. ' . $detail . '.'];
        }
    }

    try {
        $result = auditedTransaction($pdo, function (PDO $pdo) use ($placement) {
            $select = $pdo->prepare('SELECT * FROM clearances WHERE placement_id = :id FOR UPDATE');
            $select->execute(['id' => $placement['placement_id']]);
            $existing = $select->fetch();
            $now = date('Y-m-d H:i:s');

            if ($existing && $existing['status'] !== 'returned') {
                return ['success' => false, 'message' => $existing['status'] === 'cleared' ? 'You are already cleared.' : 'Your request is already with your supervisor.'];
            }

            if ($existing) {
                $pdo->prepare("UPDATE clearances SET status = 'requested', requested_at = :now, response_note = '', updated_at = :now2 WHERE clearance_id = :id")
                    ->execute(['now' => $now, 'now2' => $now, 'id' => $existing['clearance_id']]);
            } else {
                $pdo->prepare(
                    "INSERT INTO clearances (placement_id, status, requested_at, response_note, updated_at)
                     VALUES (:placement, 'requested', :now, '', :now2)"
                )->execute(['placement' => $placement['placement_id'], 'now' => $now, 'now2' => $now]);
            }

            auditLog($pdo, 'clearance.requested', 'success', [
                'target_type' => 'placement',
                'target_id' => (string) $placement['placement_id'],
                'target_label' => $placement['student_name'],
                'details' => ['again' => (bool) $existing],
            ]);

            return ['success' => true, 'message' => 'Clearance requested. Your supervisor will respond here.'];
        });
    } catch (Throwable $exception) {
        error_log('IAIMS clearance request failed: ' . $exception->getMessage());

        return ['success' => false, 'message' => 'Could not send your request. Please try again.'];
    }

    return $result;
}

/* ================================================================== */
/* Recommendation letters                                              */
/* ================================================================== */

// The newest letter in a given status for a placement, or null.
function getLetter(PDO $pdo, int $placementId, string $status): ?array
{
    $statement = $pdo->prepare('SELECT * FROM recommendation_letters WHERE placement_id = :id AND status = :status ORDER BY letter_id DESC LIMIT 1');
    $statement->execute(['id' => $placementId, 'status' => $status]);
    $row = $statement->fetch();

    return $row ?: null;
}

function getLetterById(PDO $pdo, int $letterId): ?array
{
    $statement = $pdo->prepare('SELECT * FROM recommendation_letters WHERE letter_id = :id LIMIT 1');
    $statement->execute(['id' => $letterId]);
    $row = $statement->fetch();

    return $row ?: null;
}

function allLetters(PDO $pdo, int $placementId): array
{
    $statement = $pdo->prepare('SELECT * FROM recommendation_letters WHERE placement_id = :id ORDER BY letter_id DESC');
    $statement->execute(['id' => $placementId]);

    return $statement->fetchAll();
}

// The facts printed on a letter, taken at the moment it is released and then never changed.
function buildLetterSnapshot(PDO $pdo, array $placement): array
{
    $schedule = placementSchedule($placement, activeHolidays($pdo));
    $summary = attendanceSummary(attendanceRecords($pdo, (int) $placement['placement_id']), $schedule);
    $logs = weeklyLogs($pdo, (int) $placement['placement_id']);
    $rated = array_filter($logs, static fn (array $log): bool => $log['status'] === 'approved' && (int) $log['rating'] > 0);

    return [
        'student_name' => $placement['student_name'],
        'institution' => $placement['institution'],
        'course_name' => $placement['course_name'],
        'academic_qualification' => $placement['academic_qualification'],
        'department_name' => $placement['department_name'],
        'ministry_name' => $placement['ministry_name'],
        'start_date' => $placement['start_date'],
        'end_date' => $placement['end_date'],
        'working_days' => $schedule['total_days'],
        'attendance_percent' => $summary['percent'],
        'present' => $summary['present'],
        'late' => $summary['late'],
        'absent' => $summary['absent'],
        'excused' => $summary['excused'],
        'logs_approved' => count(array_filter($logs, static fn (array $log): bool => $log['status'] === 'approved')),
        'logs_total' => $schedule['total_weeks'],
        'average_rating' => $rated ? round(array_sum(array_column($rated, 'rating')) / count($rated), 1) : null,
        'supervisor_name' => $placement['supervisor_name'],
    ];
}
