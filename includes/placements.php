<?php

require_once __DIR__ . '/attachment.php';
require_once __DIR__ . '/allocation.php';

// From a reserved place to a running attachment:
//
//   proposed  --HR picks supervisor and dates, sends the offer-->  offered
//   offered   --student accepts-->  confirmed      (the attachment screens open)
//   offered   --student declines, or the deadline passes-->  declined / expired
//   offered   --HR withdraws-->  withdrawn
//   confirmed --HR ends it early-->  terminated
//
// Declined, expired and withdrawn offers free the place, and allocateDepartment() hands it to the
// next waitlisted student. HR can change the supervisor while a placement is offered or confirmed.
// Every change is written with its audit entry and a note on the application's history.

const REASSIGNABLE = ['offered', 'confirmed'];

/* ================================================================== */
/* Helpers                                                             */
/* ================================================================== */

function staffNameById(PDO $pdo, string $userId, string $fallback = ''): string
{
    $statement = $pdo->prepare('SELECT first_name, other_names FROM staff_profiles WHERE user_id = :id');
    $statement->execute(['id' => $userId]);
    $row = $statement->fetch();

    return $row ? trim($row['first_name'] . ' ' . $row['other_names']) : $fallback;
}

// Last working day of a placement that starts on $start and runs for $weeks weeks.
function placementEndDate(string $start, int $weeks): string
{
    $end = new DateTimeImmutable($start . ' +' . ($weeks * 7 - 1) . ' days');

    while ((int) $end->format('N') >= 6) {
        $end = $end->modify('-1 day');
    }

    return $end->format('Y-m-d');
}

// An error message for a start date HR cannot use, or ''.
function startDateError(string $start, array $holidays): string
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || strtotime($start) === false) {
        return 'Choose a start date.';
    }

    if ($start < date('Y-m-d')) {
        return 'The start date cannot be in the past.';
    }

    if ($start > date('Y-m-d', strtotime('+1 year'))) {
        return 'The start date is more than a year away.';
    }

    if (!isWorkingDay($start, $holidays)) {
        return 'The attachment must start on a working day (not a weekend or public holiday).';
    }

    return '';
}

function placementStatusBadge(string $status): string
{
    $colours = ['proposed' => 'warning', 'offered' => 'primary', 'confirmed' => 'success', 'declined' => 'secondary', 'expired' => 'secondary',
        'withdrawn' => 'secondary', 'cancelled' => 'secondary', 'terminated' => 'danger', 'completed' => 'dark'];
    $labels = ['proposed' => 'Needs supervisor and dates', 'offered' => 'Offer sent'];

    return sprintf('<span class="badge text-bg-%s">%s</span>', $colours[$status] ?? 'secondary', escapeHtml($labels[$status] ?? ucfirst($status)));
}

/* ================================================================== */
/* HR: reading                                                         */
/* ================================================================== */

// Placements of a department by group: confirm (proposed), offered, running (confirmed), closed.
const PLACEMENT_GROUPS = [
    'confirm' => ['To confirm', ['proposed']],
    'offered' => ['Offers sent', ['offered']],
    'running' => ['Running', ['confirmed']],
    'closed' => ['Closed', ['declined', 'expired', 'withdrawn', 'cancelled', 'terminated', 'completed']],
];

function listDepartmentPlacements(PDO $pdo, int $departmentId, string $group): array
{
    $statuses = PLACEMENT_GROUPS[$group][1] ?? PLACEMENT_GROUPS['confirm'][1];
    $statement = $pdo->prepare(
        PLACEMENT_SELECT . ' WHERE p.department_id = :department AND p.status IN (' . implode(',', array_map(static fn (string $s): string => "'" . $s . "'", $statuses)) . ')
         ORDER BY p.start_date, p.placement_id'
    );
    $statement->execute(['department' => $departmentId]);

    return array_map('hydratePlacement', $statement->fetchAll());
}

function placementGroupCounts(PDO $pdo, int $departmentId): array
{
    $statement = $pdo->prepare('SELECT status, COUNT(*) AS total FROM placements WHERE department_id = :department GROUP BY status');
    $statement->execute(['department' => $departmentId]);
    $byStatus = array_column($statement->fetchAll(), 'total', 'status');
    $counts = [];

    foreach (PLACEMENT_GROUPS as $key => [$label, $statuses]) {
        $counts[$key] = array_sum(array_map(static fn (string $s): int => (int) ($byStatus[$s] ?? 0), $statuses));
    }

    return $counts;
}

// One placement, only if it belongs to the HR user's department. Anything else looks like it does not exist.
function getHrPlacement(PDO $pdo, int $placementId, int $departmentId): ?array
{
    $statement = $pdo->prepare(PLACEMENT_SELECT . ' WHERE p.placement_id = :id AND p.department_id = :department LIMIT 1');
    $statement->execute(['id' => $placementId, 'department' => $departmentId]);
    $row = $statement->fetch();

    if (!$row) {
        auditLogSafe($pdo, 'placement.access_denied', 'denied', ['target_type' => 'placement', 'target_id' => (string) $placementId, 'details' => ['reason' => 'other_department_or_missing']]);

        return null;
    }

    return hydratePlacement($row);
}

/* ================================================================== */
/* HR: choosing a supervisor evenly                                    */
/* ================================================================== */

/**
 * The department's active supervisors with how many offered or confirmed placements each already has that
 * overlaps $start to $end, least loaded first (ties: whoever was assigned longest ago). The first row is
 * the recommended choice. $excludePlacementId keeps a placement out of its own count when reassigning.
 */
function eligibleSupervisors(PDO $pdo, int $departmentId, string $start, string $end, int $excludePlacementId = 0): array
{
    $statement = $pdo->prepare(
        "SELECT u.user_id, u.email, COALESCE(sp.first_name, '') AS first_name, COALESCE(sp.other_names, '') AS other_names,
                (SELECT COUNT(*) FROM placements p WHERE p.supervisor_user_id = u.user_id AND p.status IN ('offered', 'confirmed')
                    AND p.start_date <= :end AND p.end_date >= :start AND p.placement_id <> :exclude) AS load_now,
                (SELECT MAX(p.status_changed_at) FROM placements p WHERE p.supervisor_user_id = u.user_id
                    AND p.status IN ('offered', 'confirmed', 'completed', 'terminated')) AS last_assigned
         FROM supervisor_assignments sa
         INNER JOIN users u ON u.user_id = sa.user_id
         LEFT JOIN staff_profiles sp ON sp.user_id = u.user_id
         WHERE sa.department_id = :department AND u.status = 'active'
           AND EXISTS (SELECT 1 FROM user_roles ur INNER JOIN roles r ON r.role_id = ur.role_id WHERE ur.user_id = u.user_id AND r.name = 'SUPERVISOR')
         ORDER BY load_now ASC, last_assigned ASC, sp.first_name ASC"
    );
    $statement->execute(['end' => $end, 'start' => $start, 'exclude' => $excludePlacementId, 'department' => $departmentId]);

    return array_map(static function (array $row): array {
        $row['name'] = trim($row['first_name'] . ' ' . $row['other_names']) ?: $row['email'];
        $row['load_now'] = (int) $row['load_now'];

        return $row;
    }, $statement->fetchAll());
}

/**
 * Checks a supervisor choice against the department's list. Returns [error, warning]: an error blocks the
 * choice (not a supervisor of this department); a warning (the choice has more attachees in that period than
 * another supervisor) can be overridden by HR ticking "assign anyway". The point is an even spread.
 */
function checkSupervisorChoice(array $eligible, string $chosenId): array
{
    $chosen = null;

    foreach ($eligible as $supervisor) {
        if ($supervisor['user_id'] === $chosenId) {
            $chosen = $supervisor;
        }
    }

    if ($chosen === null) {
        return ['Choose one of this department\'s active supervisors.', ''];
    }

    $least = $eligible[0];

    if ($chosen['load_now'] > $least['load_now']) {
        return ['', $chosen['name'] . ' already has ' . $chosen['load_now'] . ' attachee' . ($chosen['load_now'] === 1 ? '' : 's') . ' in this period, while '
            . $least['name'] . ' has ' . $least['load_now'] . '. Spread students evenly if you can.'];
    }

    return ['', ''];
}

/* ================================================================== */
/* HR: sending the offer, changing supervisor, withdrawing, ending     */
/* ================================================================== */

function placementEvent(PDO $pdo, array $placement, array $actor, string $type, string $note, string $visibility, string $to = ''): void
{
    recordApplicationEvent($pdo, [
        'application_id' => $placement['application_id'], 'type' => $type, 'to' => $to, 'note' => $note, 'visibility' => $visibility,
        'actor_id' => (string) ($actor['user_id'] ?? ''), 'actor_name' => (string) ($actor['name'] ?? $actor['email'] ?? 'System'),
    ]);
}

function placementActor(PDO $pdo, array $actor): array
{
    $actor['name'] = staffNameById($pdo, (string) $actor['user_id'], (string) ($actor['email'] ?? ''));

    return $actor;
}

// Locks and re-reads a placement inside a transaction, only if it is in one of $statuses.
function lockPlacement(PDO $pdo, int $placementId, array $statuses): ?array
{
    $statement = $pdo->prepare('SELECT * FROM placements WHERE placement_id = :id FOR UPDATE');
    $statement->execute(['id' => $placementId]);
    $row = $statement->fetch();

    return $row && in_array($row['status'], $statuses, true) ? $row : null;
}

// proposed -> offered. $acknowledge is HR's "assign anyway" after an uneven-spread warning.
// Returns success, message, and 'needs_ack' when only the warning stands in the way.
function issueOffer(PDO $pdo, array $actor, array $placement, string $supervisorId, string $start, int $weeks, bool $acknowledge): array
{
    $actor = placementActor($pdo, $actor);

    if ($placement['status'] !== 'proposed') {
        return ['success' => false, 'message' => 'This placement is not waiting for an offer.'];
    }

    if (($error = startDateError($start, activeHolidays($pdo))) !== '') {
        return ['success' => false, 'message' => $error];
    }

    if ($weeks < attachmentMinWeeks() || $weeks > attachmentMaxWeeks()) {
        return ['success' => false, 'message' => 'The attachment must run between ' . attachmentMinWeeks() . ' and ' . attachmentMaxWeeks() . ' weeks.'];
    }

    $end = placementEndDate($start, $weeks);
    $eligible = eligibleSupervisors($pdo, (int) $placement['department_id'], $start, $end);

    if (!$eligible) {
        return ['success' => false, 'message' => 'This department has no active supervisor yet. Ask the system admin to invite one.'];
    }

    [$error, $warning] = checkSupervisorChoice($eligible, $supervisorId);

    if ($error !== '') {
        return ['success' => false, 'message' => $error];
    }

    if ($warning !== '' && !$acknowledge) {
        return ['success' => false, 'message' => $warning, 'needs_ack' => true];
    }

    $settings = getDepartmentSettings($pdo, (int) $placement['department_id']);

    try {
        $result = auditedTransaction($pdo, function (PDO $pdo) use ($actor, $placement, $supervisorId, $start, $end, $settings, $warning) {
            $locked = lockPlacement($pdo, (int) $placement['placement_id'], ['proposed']);

            if ($locked === null) {
                return ['success' => false, 'message' => 'This placement changed while you were working. Reload and try again.'];
            }

            $now = new DateTimeImmutable('now');
            $deadline = $now->modify('+' . (int) $settings['offer_response_days'] . ' days');

            $pdo->prepare(
                "UPDATE placements SET supervisor_user_id = :supervisor, start_date = :start, end_date = :end, status = 'offered',
                        response_deadline = :deadline, status_changed_at = :now WHERE placement_id = :id"
            )->execute([
                'supervisor' => $supervisorId, 'start' => $start, 'end' => $end, 'deadline' => $deadline->format('Y-m-d H:i:s'),
                'now' => $now->format('Y-m-d H:i:s'), 'id' => $placement['placement_id'],
            ]);

            placementEvent($pdo, $placement, $actor, 'offer_issued',
                'You have been offered a place at ' . $placement['department_name'] . ', ' . $placement['ministry_name'] . ', from '
                . date('j F Y', strtotime($start)) . ' to ' . date('j F Y', strtotime($end)) . '. Please accept or decline by '
                . $deadline->format('j F Y, g:i a') . ', or the place goes to the next student.', 'student', 'offered');

            auditLog($pdo, 'placement.offered', 'success', [
                'target_type' => 'placement', 'target_id' => (string) $placement['placement_id'], 'target_label' => $placement['student_name'],
                'details' => ['supervisor' => $supervisorId, 'start' => $start, 'end' => $end, 'uneven_spread_acknowledged' => $warning !== ''],
            ]);

            return ['success' => true, 'message' => 'Offer sent. ' . $placement['student_name'] . ' has until ' . $deadline->format('j M, g:i a') . ' to respond.'];
        });
    } catch (Throwable $exception) {
        error_log('IAIMS offer failed: ' . $exception->getMessage());

        return ['success' => false, 'message' => 'Could not send the offer. Nothing was changed.'];
    }

    return $result;
}

// Offered or confirmed: swap the supervisor. Attendance already marked keeps its original marker.
function reassignSupervisor(PDO $pdo, array $actor, array $placement, string $supervisorId, string $reason, bool $acknowledge): array
{
    $actor = placementActor($pdo, $actor);
    $reason = trim(preg_replace('/\s+/', ' ', $reason));

    if (!in_array($placement['status'], REASSIGNABLE, true)) {
        return ['success' => false, 'message' => 'The supervisor can only be changed on an offered or running placement.'];
    }

    if ($supervisorId === $placement['supervisor_user_id']) {
        return ['success' => false, 'message' => 'That supervisor is already assigned.'];
    }

    if (mb_strlen($reason) < 5 || mb_strlen($reason) > 200) {
        return ['success' => false, 'message' => 'Give a short reason (5 to 200 characters).'];
    }

    $eligible = eligibleSupervisors($pdo, (int) $placement['department_id'], $placement['start_date'], $placement['end_date'], (int) $placement['placement_id']);
    [$error, $warning] = checkSupervisorChoice($eligible, $supervisorId);

    if ($error !== '') {
        return ['success' => false, 'message' => $error];
    }

    if ($warning !== '' && !$acknowledge) {
        return ['success' => false, 'message' => $warning, 'needs_ack' => true];
    }

    try {
        $result = auditedTransaction($pdo, function (PDO $pdo) use ($actor, $placement, $supervisorId, $reason, $eligible, $warning) {
            $locked = lockPlacement($pdo, (int) $placement['placement_id'], REASSIGNABLE);

            if ($locked === null) {
                return ['success' => false, 'message' => 'This placement changed while you were working. Reload and try again.'];
            }

            $pdo->prepare('UPDATE placements SET supervisor_user_id = :supervisor WHERE placement_id = :id')
                ->execute(['supervisor' => $supervisorId, 'id' => $placement['placement_id']]);

            $newName = '';
            foreach ($eligible as $supervisor) {
                $newName = $supervisor['user_id'] === $supervisorId ? $supervisor['name'] : $newName;
            }

            placementEvent($pdo, $placement, $actor, 'supervisor_changed', 'Supervisor changed to ' . $newName . '. Reason: ' . $reason, 'internal');

            if ($placement['status'] === 'confirmed') {
                placementEvent($pdo, $placement, $actor, 'supervisor_changed', 'Your supervisor is now ' . $newName . '.', 'student');
            }

            auditLog($pdo, 'placement.supervisor_changed', 'success', [
                'target_type' => 'placement', 'target_id' => (string) $placement['placement_id'], 'target_label' => $placement['student_name'],
                'details' => ['from' => $placement['supervisor_user_id'], 'to' => $supervisorId, 'reason' => $reason, 'uneven_spread_acknowledged' => $warning !== ''],
            ]);

            return ['success' => true, 'message' => 'Supervisor changed to ' . $newName . '.'];
        });
    } catch (Throwable $exception) {
        error_log('IAIMS reassign failed: ' . $exception->getMessage());

        return ['success' => false, 'message' => 'Could not change the supervisor.'];
    }

    return $result;
}

// Frees a place that was proposed or offered, closes the student's application as withdrawn, and
// hands the place to the next waitlisted student. Used by decline, expiry and HR withdrawal. Call inside auditedTransaction().
function releasePlace(PDO $pdo, array $actor, array $placement, string $newStatus, string $studentNote, string $auditAction, array $details = []): void
{
    $now = date('Y-m-d H:i:s');

    $pdo->prepare('UPDATE placements SET status = :status, status_changed_at = :now WHERE placement_id = :id')
        ->execute(['status' => $newStatus, 'now' => $now, 'id' => $placement['placement_id']]);

    $pdo->prepare("UPDATE applications SET status = 'withdrawn', updated_at = :now WHERE application_id = :id AND status = 'accepted'")
        ->execute(['now' => $now, 'id' => $placement['application_id']]);

    placementEvent($pdo, $placement, $actor, 'offer_' . $newStatus, $studentNote, 'student', 'withdrawn');

    auditLog($pdo, $auditAction, 'success', [
        'actor' => ['user_id' => (string) ($actor['user_id'] ?? ''), 'email' => (string) ($actor['email'] ?? ''), 'roles' => is_array($actor['roles'] ?? null) ? implode(',', $actor['roles']) : (string) ($actor['roles'] ?? '')],
        'target_type' => 'placement', 'target_id' => (string) $placement['placement_id'], 'target_label' => $placement['student_name'] ?? '',
        'details' => $details,
    ]);

    allocateDepartment($pdo, (int) $placement['department_id'], $actor);
}

function withdrawOffer(PDO $pdo, array $actor, array $placement, string $reason): array
{
    $actor = placementActor($pdo, $actor);
    $reason = trim(preg_replace('/\s+/', ' ', $reason));

    if (mb_strlen($reason) < 5 || mb_strlen($reason) > 200) {
        return ['success' => false, 'message' => 'Give a short reason (5 to 200 characters).'];
    }

    try {
        $result = auditedTransaction($pdo, function (PDO $pdo) use ($actor, $placement, $reason) {
            if (lockPlacement($pdo, (int) $placement['placement_id'], ['offered']) === null) {
                return ['success' => false, 'message' => 'This offer is no longer open.'];
            }

            releasePlace($pdo, $actor, $placement, 'withdrawn',
                'The department withdrew your offer. Reason: ' . $reason . '. Please contact HR if you have questions.', 'placement.offer_withdrawn', ['reason' => $reason]);

            return ['success' => true, 'message' => 'Offer withdrawn. The place goes to the next waitlisted student.'];
        });
    } catch (Throwable $exception) {
        error_log('IAIMS withdraw failed: ' . $exception->getMessage());

        return ['success' => false, 'message' => 'Could not withdraw the offer.'];
    }

    return $result;
}

// A running placement ends early: the end date moves to the student's last day.
function terminatePlacement(PDO $pdo, array $actor, array $placement, string $lastDay, string $reason): array
{
    $actor = placementActor($pdo, $actor);
    $reason = trim(preg_replace('/\s+/', ' ', $reason));

    if ($placement['status'] !== 'confirmed') {
        return ['success' => false, 'message' => 'Only a running placement can be ended early.'];
    }

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $lastDay) || strtotime($lastDay) === false || $lastDay < $placement['start_date'] || $lastDay > $placement['end_date']) {
        return ['success' => false, 'message' => 'The last day must be between the start and end dates.'];
    }

    if (mb_strlen($reason) < 5 || mb_strlen($reason) > 200) {
        return ['success' => false, 'message' => 'Give a short reason (5 to 200 characters).'];
    }

    try {
        $result = auditedTransaction($pdo, function (PDO $pdo) use ($actor, $placement, $lastDay, $reason) {
            if (lockPlacement($pdo, (int) $placement['placement_id'], ['confirmed']) === null) {
                return ['success' => false, 'message' => 'This placement changed while you were working. Reload and try again.'];
            }

            $pdo->prepare("UPDATE placements SET status = 'terminated', end_date = :last, status_changed_at = :now WHERE placement_id = :id")
                ->execute(['last' => $lastDay, 'now' => date('Y-m-d H:i:s'), 'id' => $placement['placement_id']]);

            placementEvent($pdo, $placement, $actor, 'placement_ended', 'Attachment ended early. Last day: ' . date('j F Y', strtotime($lastDay)) . '. Reason: ' . $reason, 'internal');
            placementEvent($pdo, $placement, $actor, 'placement_ended', 'Your attachment ended early. Your last day was ' . date('j F Y', strtotime($lastDay)) . '.', 'student');

            auditLog($pdo, 'placement.terminated', 'success', [
                'target_type' => 'placement', 'target_id' => (string) $placement['placement_id'], 'target_label' => $placement['student_name'],
                'details' => ['last_day' => $lastDay, 'reason' => $reason],
            ]);

            allocateDepartment($pdo, (int) $placement['department_id'], $actor);

            return ['success' => true, 'message' => 'Placement ended. The place opens the day after the last day.'];
        });
    } catch (Throwable $exception) {
        error_log('IAIMS terminate failed: ' . $exception->getMessage());

        return ['success' => false, 'message' => 'Could not end the placement.'];
    }

    return $result;
}

/* ================================================================== */
/* Student: the offer                                                  */
/* ================================================================== */

function getStudentOffer(PDO $pdo, string $userId): ?array
{
    $statement = $pdo->prepare(PLACEMENT_SELECT . " WHERE p.user_id = :user AND p.status = 'offered' ORDER BY p.placement_id DESC LIMIT 1");
    $statement->execute(['user' => $userId]);
    $row = $statement->fetch();

    return $row ? hydratePlacement($row) : null;
}

// The student accepts (confirmed) or declines (declined, place freed). An offer past its deadline can no
// longer be accepted, even if the scheduled job has not run yet: it is expired on the spot.
function respondToOffer(PDO $pdo, string $userId, int $placementId, bool $accept): array
{
    $offer = getStudentOffer($pdo, $userId);

    if (!$offer || (int) $offer['placement_id'] !== $placementId) {
        return ['success' => false, 'message' => 'There is no open offer to answer.'];
    }

    $actor = ['user_id' => $userId, 'email' => (string) ($_SESSION['user_email'] ?? ''), 'roles' => ['STUDENT'], 'name' => $offer['student_name']];
    $late = strtotime($offer['response_deadline']) < time();

    try {
        $result = auditedTransaction($pdo, function (PDO $pdo) use ($actor, $offer, $accept, $late) {
            if (lockPlacement($pdo, (int) $offer['placement_id'], ['offered']) === null) {
                return ['success' => false, 'message' => 'This offer is no longer open.'];
            }

            if ($late) {
                releasePlace($pdo, $actor, $offer, 'expired', 'The time to answer your offer ran out, so the place was released. Contact HR if this is a mistake.', 'placement.offer_expired', ['noticed_by' => 'student_response']);

                return ['success' => false, 'message' => 'Sorry, the time to answer this offer has passed and the place was released. Contact HR if this is a mistake.'];
            }

            if (!$accept) {
                releasePlace($pdo, $actor, $offer, 'declined', 'You declined the offer. The place goes to the next student.', 'placement.offer_declined');

                return ['success' => true, 'message' => 'You declined the offer.'];
            }

            $pdo->prepare("UPDATE placements SET status = 'confirmed', status_changed_at = :now WHERE placement_id = :id")
                ->execute(['now' => date('Y-m-d H:i:s'), 'id' => $offer['placement_id']]);

            placementEvent($pdo, $offer, $actor, 'offer_accepted', 'You accepted the offer. Your attachment starts on ' . date('j F Y', strtotime($offer['start_date'])) . '.', 'student', 'confirmed');

            auditLog($pdo, 'placement.confirmed', 'success', [
                'target_type' => 'placement', 'target_id' => (string) $offer['placement_id'], 'target_label' => $offer['student_name'],
                'details' => ['supervisor' => $offer['supervisor_user_id']],
            ]);

            return ['success' => true, 'message' => 'Offer accepted. Your attachment starts on ' . date('l j F Y', strtotime($offer['start_date'])) . '.'];
        });
    } catch (Throwable $exception) {
        error_log('IAIMS offer response failed: ' . $exception->getMessage());

        return ['success' => false, 'message' => 'Could not save your answer. Please try again.'];
    }

    return $result;
}

/* ================================================================== */
/* Scheduled job                                                       */
/* ================================================================== */

// Expires every offer whose deadline has passed, frees its place and offers it to the next waitlisted
// student. Safe to run as often as you like; each offer is handled in its own transaction.
// Returns ['expired' => n, 'failed' => n].
function expireOverdueOffers(PDO $pdo): array
{
    $actor = ['user_id' => '', 'email' => 'system@iaims', 'roles' => 'SYSTEM', 'name' => 'System'];
    $due = $pdo->query(PLACEMENT_SELECT . " WHERE p.status = 'offered' AND p.response_deadline < NOW() ORDER BY p.response_deadline LIMIT 500")->fetchAll();
    $tally = ['expired' => 0, 'failed' => 0];

    foreach ($due as $row) {
        $offer = hydratePlacement($row);

        try {
            $done = auditedTransaction($pdo, function (PDO $pdo) use ($actor, $offer) {
                $locked = lockPlacement($pdo, (int) $offer['placement_id'], ['offered']);

                if ($locked === null || strtotime($locked['response_deadline']) >= time()) {
                    return false;
                }

                releasePlace($pdo, $actor, $offer, 'expired', 'You did not answer your offer in time, so the place was released. Contact HR if this is a mistake.',
                    'placement.offer_expired', ['noticed_by' => 'scheduled_job', 'deadline' => $locked['response_deadline']]);

                return true;
            });

            $tally['expired'] += $done ? 1 : 0;
        } catch (Throwable $exception) {
            $tally['failed']++;
            error_log('IAIMS expire offer ' . $offer['placement_id'] . ' failed: ' . $exception->getMessage());
        }
    }

    return $tally;
}