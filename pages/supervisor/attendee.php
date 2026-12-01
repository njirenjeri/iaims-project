<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/supervision.php';
require_once __DIR__ . '/../../includes/attachment_ui.php';

$supervisor = requireSupervisorAccess($pdo);
$placementId = ctype_digit((string) ($_GET['id'] ?? '')) ? (int) $_GET['id'] : 0;
$placement = getSupervisorPlacement($pdo, $placementId, $supervisor['user_id']);

// Unknown ids and other supervisors' students look the same.
if ($placement === null) {
    http_response_code(404);
    exit('Attachee not found.');
}

$holidays = activeHolidays($pdo);
$schedule = placementSchedule($placement, $holidays);
$tabs = ['attendance' => 'Attendance', 'logs' => 'Weekly logs', 'clearance' => 'Clearance and letter'];
$tab = is_string($_GET['tab'] ?? null) && isset($tabs[$_GET['tab']]) ? $_GET['tab'] : 'attendance';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $text = static fn (string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
    $back = ['id' => $placementId, 'tab' => $tab];

    if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
        $result = ['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.'];
    } else {
        switch ($action) {
            case 'mark_day':
                $day = $text('day');
                $back += ['day' => $day, 'month' => substr($day, 0, 7)];
                $result = markAttendanceForDay($pdo, $supervisor['user_id'], $day, [$placementId => ['status' => $text('status'), 'note' => $text('note')]]);
                break;
            case 'resolve_query':
                $result = resolveAttendanceQuery($pdo, $placement, $supervisor['user_id'], (int) $text('query_id'));
                break;
            case 'decide_clearance':
                $back['tab'] = 'clearance';
                $result = decideClearance($pdo, $placement, $supervisor['user_id'], $text('decision'), $text('note'));
                break;
            default:
                $result = ['success' => false, 'message' => 'Invalid request.'];
        }
    }

    setFlash($result['success'] ? 'success' : 'danger', $result['message']);
    header('Location: ' . urlWith('sup-attendee', $back));
    exit;
}

$records = attendanceRecords($pdo, $placementId);
$summary = attendanceSummary($records, $schedule);
$logs = weeklyLogs($pdo, $placementId);
$clearance = getClearance($pdo, $placementId);
$progress = $schedule['total_days'] ? (int) round($schedule['done_days'] / $schedule['total_days'] * 100) : 0;

staffPageStart($placement['student_name'], 'attendees');
?>
<a class="small link-gold text-decoration-none" href="<?= escapeHtml(urlWith('sup-attendees')) ?>"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to attachees</a>

<div class="d-flex flex-column flex-sm-row justify-content-between gap-3 my-4">
    <div>
        <h1 class="h3 fw-bold mb-1"><?= escapeHtml($placement['student_name']) ?></h1>
        <div class="text-secondary small"><?= escapeHtml($placement['course_name']) ?> (<?= escapeHtml($placement['academic_qualification']) ?>), <?= escapeHtml($placement['institution']) ?></div>
        <div class="text-secondary small"><i class="bi bi-telephone me-1" aria-hidden="true"></i><?= escapeHtml($placement['student_phone']) ?> &middot; <?= escapeHtml($placement['student_email']) ?></div>
    </div>
    <div class="small text-sm-end">
        <div><?= escapeHtml(date('j M', strtotime($placement['start_date']))) ?> to <?= escapeHtml(date('j M Y', strtotime($placement['end_date']))) ?> &middot; week <?= max(1, min($schedule['week_no'], $schedule['total_weeks'])) ?> of <?= (int) $schedule['total_weeks'] ?></div>
        <div class="text-secondary"><?= (int) $schedule['done_days'] ?> of <?= (int) $schedule['total_days'] ?> working days done (<?= $progress ?>%)</div>
        <div>Attendance: <strong><?= $summary['percent'] === null ? '&ndash;' : (int) $summary['percent'] . '%' ?></strong> <span class="text-secondary">(needs <?= (int) $summary['required'] ?>%)</span></div>
    </div>
</div>

<?= renderFlash() ?>

<nav class="att-tabs" aria-label="Attachee sections">
    <?php foreach ($tabs as $key => $label): ?>
        <a class="<?= $tab === $key ? 'active' : '' ?>" <?= $tab === $key ? 'aria-current="page"' : '' ?> href="<?= escapeHtml(urlWith('sup-attendee', ['id' => $placementId, 'tab' => $key])) ?>"><?= escapeHtml($label) ?></a>
    <?php endforeach; ?>
</nav>

<?php if ($tab === 'attendance'):
    $queries = openAttendanceQueries($pdo, $placementId);
    $selected = calendarDay($_GET['day'] ?? null, $schedule);
    $month = calendarMonth($_GET['month'] ?? null, $selected !== '' ? $selected : min($schedule['today'], $placement['end_date']), $placement);
    $record = $selected !== '' ? ($records[$selected] ?? null) : null; ?>
    <div class="row g-4">
        <div class="col-lg-7">
            <section class="card profile-card"><div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="h5 mb-0"><?= escapeHtml(date('F Y', strtotime($month . '-01'))) ?></h2>
                    <?= calendarMonthNav($month, $placement, static fn (string $m): string => urlWith('sup-attendee', ['id' => $placementId, 'tab' => 'attendance', 'month' => $m])) ?>
                </div>
                <?= renderAttendanceCalendar($month, $records, $schedule, $placement, $holidays, $queries, $selected,
                    static fn (string $d): string => urlWith('sup-attendee', ['id' => $placementId, 'tab' => 'attendance', 'month' => substr($d, 0, 7), 'day' => $d])) ?>
            </div></section>
        </div>
        <div class="col-lg-5">
            <?php if ($selected !== ''): ?>
                <section class="card profile-card mb-4"><div class="card-body">
                    <h2 class="h6 fw-semibold mb-3"><?= escapeHtml(date('l j F', strtotime($selected))) ?></h2>
                    <?php if ($placement['status'] === 'confirmed'): ?>
                        <form method="post" action="<?= escapeHtml(urlWith('sup-attendee', ['id' => $placementId, 'tab' => 'attendance'])) ?>">
                            <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                            <input type="hidden" name="action" value="mark_day">
                            <input type="hidden" name="day" value="<?= escapeHtml($selected) ?>">
                            <div class="btn-group w-100 mb-3" role="group" aria-label="Status">
                                <?php foreach (ATTENDANCE_STATUSES as $key => $label): ?>
                                    <input type="radio" class="btn-check" name="status" id="st-<?= $key ?>" value="<?= $key ?>" <?= ($record['status'] ?? '') === $key ? 'checked' : '' ?> required>
                                    <label class="btn btn-outline-secondary btn-sm" for="st-<?= $key ?>"><?= escapeHtml($label) ?></label>
                                <?php endforeach; ?>
                            </div>
                            <label class="form-label small" for="note">Note (optional)</label>
                            <input class="form-control form-control-sm mb-3" id="note" name="note" maxlength="255" value="<?= escapeHtml($record['note'] ?? '') ?>">
                            <button class="btn btn-profile-save btn-sm" type="submit"><?= $record ? 'Correct this day' : 'Save' ?></button>
                            <?php if ($record): ?><span class="small text-secondary ms-2">The earlier value is kept in the record.</span><?php endif; ?>
                        </form>
                    <?php else: ?>
                        <p class="mb-0"><?= $record ? attendanceBadge($record['status']) : 'Not marked' ?></p>
                    <?php endif; ?>
                </div></section>
            <?php else: ?>
                <p class="small text-secondary">Select a day on the calendar to mark or correct it. Open queries are flagged.</p>
            <?php endif; ?>

            <?php if ($queries): ?>
                <section class="card profile-card"><div class="card-body">
                    <h2 class="h6 fw-semibold mb-3">Student queries</h2>
                    <?php foreach ($queries as $day => $query): ?>
                        <div class="border rounded p-2 mb-2 small">
                            <div class="fw-semibold"><a class="text-decoration-none" href="<?= escapeHtml(urlWith('sup-attendee', ['id' => $placementId, 'tab' => 'attendance', 'month' => substr($day, 0, 7), 'day' => $day])) ?>"><?= escapeHtml(date('D j M', strtotime($day))) ?></a>
                                <?= isset($records[$day]) ? attendanceBadge($records[$day]['status']) : '' ?></div>
                            <p class="mb-2"><?= escapeHtml($query['message']) ?></p>
                            <form method="post" action="<?= escapeHtml(urlWith('sup-attendee', ['id' => $placementId, 'tab' => 'attendance'])) ?>">
                                <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                                <input type="hidden" name="action" value="resolve_query">
                                <input type="hidden" name="query_id" value="<?= (int) $query['query_id'] ?>">
                                <button class="btn btn-outline-secondary btn-sm" type="submit">Mark as resolved</button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div></section>
            <?php endif; ?>
        </div>
    </div>

<?php elseif ($tab === 'logs'):
    $dayCounts = weeklyLogDayCounts($pdo, $placementId); ?>
    <section class="card profile-card"><div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead><tr><th>Week</th><th>Days</th><th>Status</th><th>Submitted</th><th>Rating</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($schedule['weeks'] as $weekStart => $days): $log = $logs[$weekStart] ?? null; $status = weekLogStatus($weekStart, $log, $schedule); ?>
                <tr>
                    <td>Week <?= weekNumberOf($schedule, $weekStart) ?><div class="small text-secondary"><?= escapeHtml(weekRangeLabel($days)) ?></div></td>
                    <td class="small"><?= $log ? (int) ($dayCounts[$log['log_id']] ?? 0) : 0 ?> of <?= count($days) ?></td>
                    <td><?= logStatusBadge($status, $log && $log['is_late'] && $log['status'] !== 'draft') ?></td>
                    <td class="small"><?= $log && $log['status'] !== 'draft' ? escapeHtml(formatWhen($log['submitted_at'])) : '' ?></td>
                    <td class="small"><?= $log && (int) $log['rating'] > 0 ? (int) $log['rating'] . '/5' : '' ?></td>
                    <td class="text-end"><?php if ($log && $log['status'] !== 'draft'): ?><a class="btn btn-outline-secondary btn-sm" href="<?= escapeHtml(urlWith('sup-log', ['id' => $log['log_id']])) ?>"><?= $log['status'] === 'submitted' ? 'Review' : 'View' ?></a><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div></section>

<?php else:
    $letters = allLetters($pdo, $placementId);
    $checks = clearanceChecks($placement, $schedule, $summary, $logs); ?>
    <div class="row g-4">
        <div class="col-lg-7">
            <section class="card profile-card"><div class="card-body">
                <div class="d-flex justify-content-between mb-3"><h2 class="h5 mb-0">Clearance</h2><?= $clearance ? clearanceBadge($clearance['status']) : '<span class="badge text-bg-secondary">Not requested</span>' ?></div>
                <ul class="list-group list-group-flush mb-3">
                    <?php foreach ($checks as [$label, $ok, $detail]): ?>
                        <li class="list-group-item d-flex gap-3 px-0"><i class="bi <?= $ok ? 'bi-check-circle-fill text-success' : 'bi-x-circle-fill text-danger' ?>" aria-hidden="true"></i>
                            <span><?= escapeHtml($label) ?><br><span class="small text-secondary"><?= escapeHtml($detail) ?></span></span></li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($clearance && $clearance['status'] === 'requested'): ?>
                    <p class="small text-secondary">Requested <?= escapeHtml(formatWhen($clearance['requested_at'])) ?>.</p>
                    <form method="post" action="<?= escapeHtml(urlWith('sup-attendee', ['id' => $placementId, 'tab' => 'clearance'])) ?>">
                        <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                        <input type="hidden" name="action" value="decide_clearance">
                        <label class="form-label small" for="clr-note">Note to the student (required when returning)</label>
                        <textarea class="form-control mb-3" id="clr-note" name="note" rows="3" maxlength="1000"></textarea>
                        <button class="btn btn-profile-save" type="submit" name="decision" value="clear">Clear student</button>
                        <button class="btn btn-outline-danger" type="submit" name="decision" value="return">Return with reasons</button>
                    </form>
                <?php elseif ($clearance && $clearance['status'] === 'cleared'): ?>
                    <p class="small mb-0">Cleared <?= escapeHtml(formatWhen($clearance['decided_at'], 'j F Y')) ?>.</p>
                <?php elseif ($clearance): ?>
                    <p class="small mb-0">Returned: <?= escapeHtml($clearance['response_note']) ?></p>
                <?php else: ?>
                    <p class="small text-secondary mb-0">The student requests clearance in their last week.</p>
                <?php endif; ?>
            </div></section>
        </div>
        <div class="col-lg-5">
            <section class="card profile-card"><div class="card-body">
                <h2 class="h6 fw-semibold mb-3">Recommendation letter</h2>
                <?php if ($clearance && $clearance['status'] === 'cleared'): ?>
                    <?php foreach ($letters as $letter): ?>
                        <p class="small mb-1"><?= escapeHtml($letter['reference']) ?> <span class="badge text-bg-<?= ['draft' => 'warning', 'released' => 'success', 'superseded' => 'secondary'][$letter['status']] ?>"><?= escapeHtml(ucfirst($letter['status'])) ?></span></p>
                    <?php endforeach; ?>
                    <a class="btn btn-profile-save btn-sm mt-2" href="<?= escapeHtml(urlWith('sup-letter', ['id' => $placementId])) ?>"><?= $letters ? 'Open letter' : 'Prepare letter' ?></a>
                <?php else: ?>
                    <p class="small text-secondary mb-0">Available after you clear the student.</p>
                <?php endif; ?>
            </div></section>
        </div>
    </div>
<?php endif; ?>
<?php staffPageEnd();
