<?php

require_once __DIR__ . '/guards.php';
require_once __DIR__ . '/attachment.php';

// The supervisor's side of the attachment phase. A supervisor sees and changes only the placements
// where they are the named supervisor; anything else looks like it does not exist and is logged.
// Every change is written together with its audit entry (auditedTransaction).

/* ================================================================== */
/* Access                                                              */
/* ================================================================== */

// Start of every supervisor page. Returns ['user_id', 'department_id', 'department_name', 'ministry_name'].
function requireSupervisorAccess(PDO $pdo): array
{
    requireAnyRole($pdo, ['SUPERVISOR']);

    $statement = $pdo->prepare(
        'SELECT d.department_id, d.name AS department_name, m.name AS ministry_name
         FROM supervisor_assignments sa
         INNER JOIN departments d ON d.department_id = sa.department_id
         INNER JOIN ministries m ON m.ministry_id = d.ministry_id
         WHERE sa.user_id = :user_id LIMIT 1'
    );
    $statement->execute(['user_id' => (string) $_SESSION['user_id']]);
    $row = $statement->fetch();

    if (!$row) {
        http_response_code(403);
        exit('Your account has no department assigned. Please contact your HR administrator.');
    }

    return ['user_id' => (string) $_SESSION['user_id']] + $row;
}

// One placement, but only if this supervisor supervises it. Unknown ids and other supervisors'
// placements look the same to the page (null).
function getSupervisorPlacement(PDO $pdo, int $placementId, string $supervisorId): ?array
{
    $statement = $pdo->prepare(PLACEMENT_SELECT . ' WHERE p.placement_id = :id AND p.supervisor_user_id = :supervisor LIMIT 1');
    $statement->execute(['id' => $placementId, 'supervisor' => $supervisorId]);
    $row = $statement->fetch();

    if (!$row) {
        auditLogSafe($pdo, 'placement.access_denied', 'denied', [
            'target_type' => 'placement', 'target_id' => (string) $placementId,
            'details' => ['reason' => 'not_supervisor_or_missing'],
        ]);

        return null;
    }

    return hydratePlacement($row);
}

// The placements a supervisor looks after. $past = false: current (confirmed); true: ended ones.
// Each row also carries today's mark, logs waiting for review, open queries and the clearance state.
function listSupervisorPlacements(PDO $pdo, string $supervisorId, bool $past = false): array
{
    $extra = ",
         ar.status AS today_status,
         (SELECT COUNT(*) FROM weekly_logs wl WHERE wl.placement_id = p.placement_id AND wl.status = 'submitted') AS logs_waiting,
         (SELECT COUNT(*) FROM attendance_queries aq WHERE aq.placement_id = p.placement_id AND aq.status = 'open') AS open_queries,
         COALESCE(cl.status, '') AS clearance_status";

    // The extra columns go into the select list, the extra joins after PLACEMENT_SELECT's own.
    $statement = $pdo->prepare(
        str_replace('FROM placements p', $extra . ' FROM placements p', PLACEMENT_SELECT)
        . ' LEFT JOIN attendance_records ar ON ar.placement_id = p.placement_id AND ar.work_date = :today
            LEFT JOIN clearances cl ON cl.placement_id = p.placement_id
            WHERE p.supervisor_user_id = :supervisor AND '
        . ($past ? "p.status IN ('completed', 'terminated')" : "p.status = 'confirmed'")
        . ' ORDER BY p.start_date, student_first'
    );
    $statement->execute(['today' => date('Y-m-d'), 'supervisor' => $supervisorId]);

    return array_map('hydratePlacement', $statement->fetchAll());
}

// Numbers for the supervisor's dashboard.
function supervisorCounts(PDO $pdo, string $supervisorId): array
{
    $today = date('Y-m-d');
    $holidays = activeHolidays($pdo);
    $running = 0;
    $unmarked = 0;

    foreach (listSupervisorPlacements($pdo, $supervisorId) as $placement) {
        if ($placement['start_date'] <= $today && $placement['end_date'] >= $today) {
            $running++;

            if (isWorkingDay($today, $holidays) && $placement['today_status'] === null) {
                $unmarked++;
            }
        }
    }

    $count = static function (string $sql) use ($pdo, $supervisorId): int {
        $statement = $pdo->prepare($sql);
        $statement->execute(['supervisor' => $supervisorId]);

        return (int) $statement->fetchColumn();
    };

    return [
        'running' => $running,
        'unmarked_today' => $unmarked,
        'working_today' => isWorkingDay($today, $holidays),
        'logs_waiting' => $count("SELECT COUNT(*) FROM weekly_logs wl INNER JOIN placements p ON p.placement_id = wl.placement_id
                                  WHERE p.supervisor_user_id = :supervisor AND p.status = 'confirmed' AND wl.status = 'submitted'"),
        'clearances_waiting' => $count("SELECT COUNT(*) FROM clearances c INNER JOIN placements p ON p.placement_id = c.placement_id
                                        WHERE p.supervisor_user_id = :supervisor AND p.status = 'confirmed' AND c.status = 'requested'"),
        'open_queries' => $count("SELECT COUNT(*) FROM attendance_queries q INNER JOIN placements p ON p.placement_id = q.placement_id
                                  WHERE p.supervisor_user_id = :supervisor AND p.status = 'confirmed' AND q.status = 'open'"),
    ];
}

function cleanText($value, int $max): string
{
    return is_string($value) ? mb_substr(trim(preg_replace('/[ \t]+/', ' ', $value)), 0, $max) : '';
}

/* ================================================================== */
/* Attendance                                                          */
/* ================================================================== */

// Marks or corrects one day. Call inside auditedTransaction(). Returns 'marked', 'changed' or 'same'.
// A correction writes the old values to attendance_changes first, so nothing is silently overwritten.
function applyAttendanceMark(PDO $pdo, array $placement, string $date, string $status, string $note, string $supervisorId): string
{
    $select = $pdo->prepare('SELECT * FROM attendance_records WHERE placement_id = :placement AND work_date = :date FOR UPDATE');
    $select->execute(['placement' => $placement['placement_id'], 'date' => $date]);
    $existing = $select->fetch();
    $now = date('Y-m-d H:i:s');

    if (!$existing) {
        $pdo->prepare(
            'INSERT INTO attendance_records (placement_id, work_date, status, note, marked_by, marked_at)
             VALUES (:placement, :date, :status, :note, :by, :now)'
        )->execute(['placement' => $placement['placement_id'], 'date' => $date, 'status' => $status, 'note' => $note, 'by' => $supervisorId, 'now' => $now]);

        auditLog($pdo, 'attendance.marked', 'success', [
            'target_type' => 'placement', 'target_id' => (string) $placement['placement_id'], 'target_label' => $placement['student_name'],
            'details' => ['work_date' => $date, 'status' => $status],
        ]);

        return 'marked';
    }

    if ($existing['status'] === $status && $existing['note'] === $note) {
        return 'same';
    }

    $pdo->prepare(
        'INSERT INTO attendance_changes (attendance_id, old_status, new_status, old_note, new_note, changed_by, changed_at)
         VALUES (:id, :old, :new, :old_note, :new_note, :by, :now)'
    )->execute([
        'id' => $existing['attendance_id'], 'old' => $existing['status'], 'new' => $status,
        'old_note' => $existing['note'], 'new_note' => $note, 'by' => $supervisorId, 'now' => $now,
    ]);

    $pdo->prepare('UPDATE attendance_records SET status = :status, note = :note, marked_by = :by, marked_at = :now WHERE attendance_id = :id')
        ->execute(['status' => $status, 'note' => $note, 'by' => $supervisorId, 'now' => $now, 'id' => $existing['attendance_id']]);

    auditLog($pdo, 'attendance.changed', 'success', [
        'target_type' => 'placement', 'target_id' => (string) $placement['placement_id'], 'target_label' => $placement['student_name'],
        'details' => ['work_date' => $date, 'from' => $existing['status'], 'to' => $status],
    ]);

    return 'changed';
}

// Checks that a day can be marked for a placement. Returns an error message or ''.
function attendanceDateError(array $placement, string $date, array $holidays): string
{
    if ($placement['status'] !== 'confirmed') {
        return 'Attendance can only be marked for a running attachment.';
    }

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
        return 'Choose a valid date.';
    }

    if ($date > date('Y-m-d')) {
        return 'You cannot mark a day that has not happened yet.';
    }

    if ($date < $placement['start_date'] || $date > $placement['end_date']) {
        return 'That day is outside the attachment.';
    }

    if (!isWorkingDay($date, $holidays)) {
        return 'That day is a weekend or public holiday.';
    }

    return '';
}

/**
 * Marks several students for one day. $marks is placement_id => ['status' => , 'note' => ];
 * rows with no status are skipped. All or nothing: one bad row stops the whole save.
 */
function markAttendanceForDay(PDO $pdo, string $supervisorId, string $date, array $marks): array
{
    $holidays = activeHolidays($pdo);
    $jobs = [];

    foreach ($marks as $placementId => $mark) {
        $status = is_array($mark) && is_string($mark['status'] ?? null) ? $mark['status'] : '';

        if ($status === '') {
            continue;
        }

        $placement = ctype_digit((string) $placementId) ? getSupervisorPlacement($pdo, (int) $placementId, $supervisorId) : null;

        if ($placement === null) {
            return ['success' => false, 'message' => 'One of the students is not on your list.'];
        }

        if (!isset(ATTENDANCE_STATUSES[$status])) {
            return ['success' => false, 'message' => 'Choose Present, Late, Absent or Excused for ' . $placement['student_name'] . '.'];
        }

        if (($error = attendanceDateError($placement, $date, $holidays)) !== '') {
            return ['success' => false, 'message' => $placement['student_name'] . ': ' . $error];
        }

        $jobs[] = [$placement, $status, cleanText($mark['note'] ?? '', 255)];
    }

    if (!$jobs) {
        return ['success' => false, 'message' => 'Select a status for at least one student.'];
    }

    $tally = ['marked' => 0, 'changed' => 0, 'same' => 0];

    try {
        auditedTransaction($pdo, function (PDO $pdo) use ($jobs, $date, $supervisorId, &$tally) {
            foreach ($jobs as [$placement, $status, $note]) {
                $tally[applyAttendanceMark($pdo, $placement, $date, $status, $note, $supervisorId)]++;
            }
        });
    } catch (Throwable $exception) {
        error_log('IAIMS attendance save failed: ' . $exception->getMessage());

        return ['success' => false, 'message' => 'Could not save attendance. Nothing was changed.'];
    }

    return ['success' => true, 'message' => 'Attendance for ' . date('D j M', strtotime($date)) . ' saved ('
        . $tally['marked'] . ' marked, ' . $tally['changed'] . ' corrected).'];
}

// A student's query about a day is answered (optionally after a correction) and closed.
function resolveAttendanceQuery(PDO $pdo, array $placement, string $supervisorId, int $queryId): array
{
    try {
        $result = auditedTransaction($pdo, function (PDO $pdo) use ($placement, $queryId) {
            $select = $pdo->prepare("SELECT * FROM attendance_queries WHERE query_id = :id AND placement_id = :placement AND status = 'open' FOR UPDATE");
            $select->execute(['id' => $queryId, 'placement' => $placement['placement_id']]);
            $query = $select->fetch();

            if (!$query) {
                return ['success' => false, 'message' => 'That query is already closed.'];
            }

            $pdo->prepare("UPDATE attendance_queries SET status = 'resolved' WHERE query_id = :id")->execute(['id' => $queryId]);

            auditLog($pdo, 'attendance.query_resolved', 'success', [
                'target_type' => 'placement', 'target_id' => (string) $placement['placement_id'], 'target_label' => $placement['student_name'],
                'details' => ['work_date' => $query['work_date']],
            ]);

            return ['success' => true, 'message' => 'Query closed.'];
        });
    } catch (Throwable $exception) {
        error_log('IAIMS query resolve failed: ' . $exception->getMessage());

        return ['success' => false, 'message' => 'Could not close the query.'];
    }

    return $result;
}

/* ================================================================== */
/* Weekly logs                                                         */
/* ================================================================== */

// One submitted log for the review screen, only if it belongs to this supervisor's placement.
function getLogForSupervisor(PDO $pdo, int $logId, string $supervisorId): ?array
{
    $statement = $pdo->prepare(
        'SELECT l.* FROM weekly_logs l INNER JOIN placements p ON p.placement_id = l.placement_id
         WHERE l.log_id = :id AND p.supervisor_user_id = :supervisor LIMIT 1'
    );
    $statement->execute(['id' => $logId, 'supervisor' => $supervisorId]);
    $row = $statement->fetch();

    if (!$row) {
        auditLogSafe($pdo, 'log.access_denied', 'denied', ['target_type' => 'weekly_log', 'target_id' => (string) $logId]);
    }

    return $row ?: null;
}

// Approve (rating 1 to 5, comment optional) or return (comment required) a submitted week.
function reviewWeeklyLog(PDO $pdo, array $placement, string $supervisorId, int $logId, string $decision, string $comment, int $rating): array
{
    $comment = cleanText($comment, 1000);

    if (!in_array($decision, ['approve', 'return'], true)) {
        return ['success' => false, 'message' => 'Invalid request.'];
    }

    if ($decision === 'return' && mb_strlen($comment) < 5) {
        return ['success' => false, 'message' => 'Tell the student what to fix before returning the log.'];
    }

    if ($decision === 'approve' && ($rating < 1 || $rating > 5)) {
        return ['success' => false, 'message' => 'Give the week a rating from 1 to 5.'];
    }

    try {
        $result = auditedTransaction($pdo, function (PDO $pdo) use ($placement, $supervisorId, $logId, $decision, $comment, $rating) {
            $select = $pdo->prepare("SELECT * FROM weekly_logs WHERE log_id = :id AND placement_id = :placement AND status = 'submitted' FOR UPDATE");
            $select->execute(['id' => $logId, 'placement' => $placement['placement_id']]);
            $log = $select->fetch();

            if (!$log) {
                return ['success' => false, 'message' => 'This log is not waiting for review.'];
            }

            $now = date('Y-m-d H:i:s');
            $approve = $decision === 'approve';

            $pdo->prepare(
                'UPDATE weekly_logs SET status = :status, supervisor_comment = :comment, rating = :rating,
                        reviewed_by = :by, reviewed_at = :now, updated_at = :now2 WHERE log_id = :id'
            )->execute([
                'status' => $approve ? 'approved' : 'returned', 'comment' => $comment, 'rating' => $approve ? $rating : 0,
                'by' => $supervisorId, 'now' => $now, 'now2' => $now, 'id' => $logId,
            ]);

            auditLog($pdo, $approve ? 'log.approved' : 'log.returned', 'success', [
                'target_type' => 'weekly_log', 'target_id' => (string) $logId,
                'target_label' => $placement['student_name'] . ' - week of ' . $log['week_start'],
                'details' => ['placement_id' => (int) $placement['placement_id'], 'rating' => $approve ? $rating : 0, 'comment' => $comment],
            ]);

            return ['success' => true, 'message' => $approve ? 'Log approved.' : 'Log returned to the student.'];
        });
    } catch (Throwable $exception) {
        error_log('IAIMS log review failed: ' . $exception->getMessage());

        return ['success' => false, 'message' => 'Could not save your review.'];
    }

    return $result;
}

/* ================================================================== */
/* Clearance and letters                                               */
/* ================================================================== */

function decideClearance(PDO $pdo, array $placement, string $supervisorId, string $decision, string $note): array
{
    $note = cleanText($note, 1000);

    if (!in_array($decision, ['clear', 'return'], true)) {
        return ['success' => false, 'message' => 'Invalid request.'];
    }

    if ($decision === 'return' && mb_strlen($note) < 5) {
        return ['success' => false, 'message' => 'Give the reasons so the student knows what to put right.'];
    }

    try {
        $result = auditedTransaction($pdo, function (PDO $pdo) use ($placement, $supervisorId, $decision, $note) {
            $select = $pdo->prepare("SELECT * FROM clearances WHERE placement_id = :id AND status = 'requested' FOR UPDATE");
            $select->execute(['id' => $placement['placement_id']]);
            $clearance = $select->fetch();

            if (!$clearance) {
                return ['success' => false, 'message' => 'There is no open clearance request.'];
            }

            $clear = $decision === 'clear';

            if ($clear) {
                $waiting = $pdo->prepare("SELECT COUNT(*) FROM weekly_logs WHERE placement_id = :id AND status = 'submitted'");
                $waiting->execute(['id' => $placement['placement_id']]);

                if ((int) $waiting->fetchColumn() > 0) {
                    return ['success' => false, 'message' => 'Review the submitted weekly logs first (approve or return them), then clear the student.'];
                }
            }

            $now = date('Y-m-d H:i:s');

            $pdo->prepare('UPDATE clearances SET status = :status, response_note = :note, decided_by = :by, decided_at = :now, updated_at = :now2 WHERE clearance_id = :id')
                ->execute(['status' => $clear ? 'cleared' : 'returned', 'note' => $note, 'by' => $supervisorId, 'now' => $now, 'now2' => $now, 'id' => $clearance['clearance_id']]);

            auditLog($pdo, $clear ? 'clearance.cleared' : 'clearance.returned', 'success', [
                'target_type' => 'placement', 'target_id' => (string) $placement['placement_id'], 'target_label' => $placement['student_name'],
                'details' => ['note' => $note],
            ]);

            return ['success' => true, 'message' => $clear ? 'Student cleared. You can now prepare the recommendation letter.' : 'Clearance returned to the student.'];
        });
    } catch (Throwable $exception) {
        error_log('IAIMS clearance decision failed: ' . $exception->getMessage());

        return ['success' => false, 'message' => 'Could not save your decision.'];
    }

    return $result;
}

function newLetterCodes(): array
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no 0, O, 1, I
    $code = '';

    for ($i = 0; $i < 8; $i++) {
        $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }

    return [
        'reference' => 'IAIMS/' . date('Y') . '/' . strtoupper(bin2hex(random_bytes(3))),
        'code' => substr($code, 0, 4) . '-' . substr($code, 4),
    ];
}

// Writes or updates the single draft letter for a cleared student.
function saveLetterDraft(PDO $pdo, array $placement, string $supervisorId, string $remarks): array
{
    $remarks = cleanText($remarks, 1000);
    $clearance = getClearance($pdo, (int) $placement['placement_id']);

    if (!$clearance || $clearance['status'] !== 'cleared') {
        return ['success' => false, 'message' => 'Clear the student before preparing a letter.'];
    }

    try {
        $result = auditedTransaction($pdo, function (PDO $pdo) use ($placement, $supervisorId, $remarks) {
            $snapshot = json_encode(buildLetterSnapshot($pdo, $placement), JSON_UNESCAPED_UNICODE);
            $draft = getLetter($pdo, (int) $placement['placement_id'], 'draft');

            if ($draft) {
                $pdo->prepare('UPDATE recommendation_letters SET remarks = :remarks, snapshot = :snapshot WHERE letter_id = :id')
                    ->execute(['remarks' => $remarks, 'snapshot' => $snapshot, 'id' => $draft['letter_id']]);
                $letterId = (int) $draft['letter_id'];
            } else {
                for ($attempt = 0; ; $attempt++) {
                    $codes = newLetterCodes();

                    try {
                        $pdo->prepare(
                            "INSERT INTO recommendation_letters (placement_id, reference, verification_code, status, remarks, snapshot, created_by, created_at)
                             VALUES (:placement, :reference, :code, 'draft', :remarks, :snapshot, :by, :now)"
                        )->execute(['placement' => $placement['placement_id'], 'reference' => $codes['reference'], 'code' => $codes['code'],
                            'remarks' => $remarks, 'snapshot' => $snapshot, 'by' => $supervisorId, 'now' => date('Y-m-d H:i:s')]);
                        $letterId = (int) $pdo->lastInsertId();
                        break;
                    } catch (PDOException $exception) {
                        if ((int) ($exception->errorInfo[1] ?? 0) !== 1062 || $attempt >= 4) {
                            throw $exception;
                        }
                    }
                }
            }

            auditLog($pdo, 'letter.drafted', 'success', [
                'target_type' => 'letter', 'target_id' => (string) $letterId, 'target_label' => $placement['student_name'],
            ]);

            return ['success' => true, 'message' => 'Draft saved. Check the preview, then release it.'];
        });
    } catch (Throwable $exception) {
        error_log('IAIMS letter draft failed: ' . $exception->getMessage());

        return ['success' => false, 'message' => 'Could not save the draft.'];
    }

    return $result;
}

// Releases the draft: the facts are re-taken now and frozen. An earlier released letter becomes superseded.
function releaseLetter(PDO $pdo, array $placement, string $supervisorId): array
{
    try {
        $result = auditedTransaction($pdo, function (PDO $pdo) use ($placement) {
            $select = $pdo->prepare("SELECT * FROM recommendation_letters WHERE placement_id = :id AND status = 'draft' FOR UPDATE");
            $select->execute(['id' => $placement['placement_id']]);
            $draft = $select->fetch();

            if (!$draft) {
                return ['success' => false, 'message' => 'There is no draft to release.'];
            }

            $clearance = getClearance($pdo, (int) $placement['placement_id']);

            if (!$clearance || $clearance['status'] !== 'cleared') {
                return ['success' => false, 'message' => 'The student is not cleared.'];
            }

            $now = date('Y-m-d H:i:s');
            $superseded = $pdo->prepare("UPDATE recommendation_letters SET status = 'superseded' WHERE placement_id = :id AND status = 'released'");
            $superseded->execute(['id' => $placement['placement_id']]);

            $pdo->prepare("UPDATE recommendation_letters SET status = 'released', released_at = :now, snapshot = :snapshot WHERE letter_id = :id")
                ->execute(['now' => $now, 'snapshot' => json_encode(buildLetterSnapshot($pdo, $placement), JSON_UNESCAPED_UNICODE), 'id' => $draft['letter_id']]);

            auditLog($pdo, 'letter.released', 'success', [
                'target_type' => 'letter', 'target_id' => (string) $draft['letter_id'], 'target_label' => $placement['student_name'],
                'details' => ['reference' => $draft['reference'], 'superseded_previous' => $superseded->rowCount() > 0],
            ]);

            return ['success' => true, 'message' => 'Letter released. The student can now view and download it.'];
        });
    } catch (Throwable $exception) {
        error_log('IAIMS letter release failed: ' . $exception->getMessage());

        return ['success' => false, 'message' => 'Could not release the letter.'];
    }

    return $result;
}
