<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/attachment_ui.php';
require_once __DIR__ . '/../../includes/placements.php';

requireRole('STUDENT');

$userId = (string) $_SESSION['user_id'];
$placement = getStudentPlacement($pdo, $userId);
$offer = getStudentOffer($pdo, $userId);

// Answering an offer happens before anything else, because an accepted offer turns into the attachment below.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_string($_POST['action'] ?? null) && in_array($_POST['action'], ['accept_offer', 'decline_offer'], true)) {
    $result = verifyCsrf($_POST['csrf_token'] ?? null)
        ? respondToOffer($pdo, $userId, (int) ($_POST['placement_id'] ?? 0), $_POST['action'] === 'accept_offer')
        : ['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.'];

    setFlash($result['success'] ? 'success' : 'danger', $result['message']);
    redirect('attachment');
}

if ($placement === null) {
    studentPageStart('My attachment', 'attachment');
    ?>
    <div class="profile-heading mb-4">
        <p class="text-uppercase text-primary fw-semibold small mb-2">Industrial attachment</p>
        <h1 class="h2 fw-bold mb-2">My attachment</h1>
    </div>
    <?= renderFlash() ?>
    <?php if ($offer): ?>
        <section class="card profile-card mb-4" aria-labelledby="offer-h"><div class="card-body p-4">
            <h2 class="h5 mb-3" id="offer-h">You have been offered a place</h2>
            <dl class="row mb-3">
                <dt class="col-sm-3 fw-normal text-secondary">Where</dt><dd class="col-sm-9"><?= escapeHtml($offer['department_name']) ?>, <?= escapeHtml($offer['ministry_name']) ?></dd>
                <dt class="col-sm-3 fw-normal text-secondary">Dates</dt><dd class="col-sm-9"><?= escapeHtml(date('l j F Y', strtotime($offer['start_date']))) ?> to <?= escapeHtml(date('l j F Y', strtotime($offer['end_date']))) ?></dd>
                <dt class="col-sm-3 fw-normal text-secondary">Supervisor</dt><dd class="col-sm-9"><?= escapeHtml($offer['supervisor_name']) ?></dd>
                <dt class="col-sm-3 fw-normal text-secondary">Answer by</dt><dd class="col-sm-9"><strong><?= escapeHtml(formatWhen($offer['response_deadline'])) ?></strong></dd>
            </dl>
            <p class="small text-secondary">If you do not answer by then, the place is released to the next student.</p>
            <form method="post" action="<?= escapeHtml(urlWith('attachment')) ?>" class="d-flex flex-wrap gap-2">
                <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                <input type="hidden" name="placement_id" value="<?= (int) $offer['placement_id'] ?>">
                <button class="btn btn-profile-save" type="submit" name="action" value="accept_offer">Accept the offer</button>
                <button class="btn btn-outline-danger" type="submit" name="action" value="decline_offer" onclick="return confirm('Decline this offer? The place goes to another student.')">Decline</button>
            </form>
        </div></section>
    <?php endif; ?>
    <?php if (!$offer): ?>
    <div class="card profile-card"><div class="card-body text-center p-4 p-md-5">
        <h2 class="h6 fw-semibold">No attachment yet</h2>
        <p class="text-secondary small mb-3">Your attendance, weekly logs and clearance appear here once you have accepted a placement offer.</p>
        <a class="btn btn-outline-secondary btn-sm" href="<?= escapeHtml(urlWith('applications')) ?>">View my applications</a>
    </div></div>
    <?php endif; ?>
    <?php
    studentPageEnd();
    return;
}

$holidays = activeHolidays($pdo);
$schedule = placementSchedule($placement, $holidays);
$records = attendanceRecords($pdo, (int) $placement['placement_id']);
$summary = attendanceSummary($records, $schedule);
$logs = weeklyLogs($pdo, (int) $placement['placement_id']);
$clearance = getClearance($pdo, (int) $placement['placement_id']);

$tabs = ['overview' => 'Overview', 'attendance' => 'Attendance', 'log' => 'Weekly log', 'clearance' => 'Clearance'];
$tab = is_string($_GET['tab'] ?? null) && isset($tabs[$_GET['tab']]) ? $_GET['tab'] : 'overview';

// The week shown on the Weekly log tab: ?week= if it is one of the placement's weeks, else the current one.
$currentWeekStart = $schedule['started'] && $schedule['weeks']
    ? array_keys($schedule['weeks'])[max(0, min($schedule['week_no'], $schedule['total_weeks']) - 1)]
    : (string) array_key_first($schedule['weeks']);
$week = is_string($_GET['week'] ?? null) && isset($schedule['weeks'][$_GET['week']]) ? $_GET['week'] : $currentWeekStart;

/* ---------- Actions ---------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $text = static fn (string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
    $back = ['tab' => $tab];

    if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
        $result = ['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.'];
    } else {
        switch ($action) {
            case 'save_log':
            case 'submit_log':
                $tab = 'log';
                $postedWeek = $text('week');
                $week = isset($schedule['weeks'][$postedWeek]) ? $postedWeek : $week;
                $back = ['tab' => 'log', 'week' => $week];
                $entries = is_array($_POST['entries'] ?? null) ? $_POST['entries'] : [];

                $result = saveWeeklyLogDraft($pdo, $placement, $schedule, $userId, $week, $entries, $text('skills'), $text('challenges'));

                if ($result['success'] && $action === 'submit_log') {
                    $result = submitWeeklyLog($pdo, $placement, $schedule, $userId, $week);
                }
                break;
            case 'request_clearance':
                $back = ['tab' => 'clearance'];
                $result = requestClearance($pdo, $placement, $schedule, $summary, $logs, $userId);
                break;
            case 'query_day':
                $day = $text('day');
                $back = ['tab' => 'attendance', 'day' => $day, 'month' => substr($day, 0, 7)];
                $result = createAttendanceQuery($pdo, $placement, $schedule, $userId, $day, $text('message'));
                break;
            default:
                $result = ['success' => false, 'message' => 'Invalid request.'];
        }
    }

    setFlash($result['success'] ? 'success' : 'danger', $result['message']);
    header('Location: ' . urlWith('attachment', $back));
    exit;
}

$page = ['placement' => $placement, 'schedule' => $schedule, 'records' => $records, 'summary' => $summary, 'logs' => $logs, 'clearance' => $clearance];

studentPageStart('My attachment', 'attachment');
?>
<div class="mb-3">
    <p class="text-uppercase text-primary fw-semibold small mb-2">Industrial attachment</p>
    <h1 class="h3 fw-bold mb-1 text-capitalize">My attachment</h1>
    <p class="text-secondary mb-0"><?= escapeHtml($placement['department_name']) ?> &middot; <?= escapeHtml($placement['ministry_name']) ?></p>
</div>

<?= renderFlash() ?>

<?php if (!$schedule['started']): ?>
    <div class="alert alert-info">Your attachment starts on <strong><?= escapeHtml(date('l j F Y', strtotime($placement['start_date']))) ?></strong>. Attendance and weekly logs open that day.</div>
<?php elseif ($placement['status'] === 'terminated'): ?>
    <div class="alert alert-secondary">This attachment ended early on <?= escapeHtml(date('j F Y', strtotime($placement['end_date']))) ?>.</div>
<?php endif; ?>

<nav class="att-tabs" aria-label="Attachment sections">
    <?php foreach ($tabs as $key => $label): ?>
        <a class="<?= $tab === $key ? 'active' : '' ?>" <?= $tab === $key ? 'aria-current="page"' : '' ?>
           href="<?= escapeHtml(urlWith('attachment', ['tab' => $key])) ?>"><?= escapeHtml($label) ?></a>
    <?php endforeach; ?>
</nav>

<?php
extract($page + ['holidays' => $holidays, 'week' => $week, 'currentWeekStart' => $currentWeekStart, 'userId' => $userId]);
require __DIR__ . '/attachment/' . $tab . '.php';

studentPageEnd(['weekly-log.js']);