<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/supervision.php';

$supervisor = requireSupervisorAccess($pdo);
$logId = ctype_digit((string) ($_GET['id'] ?? '')) ? (int) $_GET['id'] : 0;
$log = getLogForSupervisor($pdo, $logId, $supervisor['user_id']);

// A draft is the student's private working copy: supervisors see a week once it is submitted.
if ($log === null || $log['status'] === 'draft') {
    http_response_code(404);
    exit('Log not found.');
}

$placement = getSupervisorPlacement($pdo, (int) $log['placement_id'], $supervisor['user_id']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $text = static fn (string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';

    $result = verifyCsrf($_POST['csrf_token'] ?? null)
        ? reviewWeeklyLog($pdo, $placement, $supervisor['user_id'], $logId, $text('decision'), $text('comment'), (int) $text('rating'))
        : ['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.'];

    setFlash($result['success'] ? 'success' : 'danger', $result['message']);
    redirect($result['success'] ? 'sup-logs' : 'sup-log&id=' . $logId);
}

$schedule = placementSchedule($placement, activeHolidays($pdo));
$days = $schedule['weeks'][$log['week_start']] ?? [];
$entries = weeklyLogDays($pdo, $logId);
$reviewable = $log['status'] === 'submitted';

staffPageStart('Weekly log', 'logs');
?>
<a class="small link-gold text-decoration-none" href="<?= escapeHtml(urlWith('sup-logs')) ?>"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to weekly logs</a>
<div class="d-flex justify-content-between gap-3 my-4">
    <div>
        <h1 class="h3 fw-bold mb-1"><?= escapeHtml($placement['student_name']) ?></h1>
        <div class="text-secondary small">Week <?= weekNumberOf($schedule, $log['week_start']) ?> &middot; <?= $days ? escapeHtml(weekRangeLabel($days)) : '' ?></div>
    </div>
    <div><?= logStatusBadge($log['status'], (bool) $log['is_late']) ?></div>
</div>
<?= renderFlash() ?>

<div class="row g-4">
    <div class="col-lg-8">
        <?php foreach ($days as $day): ?>
            <section class="card profile-card mb-3"><div class="card-body">
                <h2 class="h6 fw-semibold"><?= escapeHtml(date('l j F', strtotime($day))) ?></h2>
                <p class="mb-0"><?= isset($entries[$day]) ? nl2br(escapeHtml($entries[$day])) : '<span class="text-secondary">No entry.</span>' ?></p>
            </div></section>
        <?php endforeach; ?>
        <div class="row g-3">
            <?php foreach (['skills' => 'Skills gained', 'challenges' => 'Challenges'] as $field => $label): ?>
                <div class="col-md-6"><section class="card profile-card h-100"><div class="card-body">
                    <h2 class="h6 fw-semibold"><?= $label ?></h2><p class="mb-0"><?= nl2br(escapeHtml($log[$field])) ?></p>
                </div></section></div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="col-lg-4">
        <section class="card profile-card"><div class="card-body">
            <h2 class="h6 fw-semibold mb-3">Your review</h2>
            <?php if ($reviewable): ?>
                <form method="post" action="<?= escapeHtml(urlWith('sup-log', ['id' => $logId])) ?>">
                    <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                    <label class="form-label small" for="rating">Rating (needed to approve)</label>
                    <select class="form-select form-select-sm mb-3" id="rating" name="rating">
                        <option value="">Choose</option>
                        <?php foreach ([5 => 'Excellent', 4 => 'Good', 3 => 'Satisfactory', 2 => 'Needs improvement', 1 => 'Poor'] as $value => $label): ?>
                            <option value="<?= $value ?>"><?= $value ?> &ndash; <?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label class="form-label small" for="comment">Comment (needed to return)</label>
                    <textarea class="form-control mb-3" id="comment" name="comment" rows="4" maxlength="1000"></textarea>
                    <button class="btn btn-profile-save" type="submit" name="decision" value="approve">Approve</button>
                    <button class="btn btn-outline-danger" type="submit" name="decision" value="return">Return</button>
                </form>
            <?php else: ?>
                <p class="small mb-1"><?= logStatusBadge($log['status']) ?> <?= (int) $log['rating'] > 0 ? ' &middot; ' . (int) $log['rating'] . '/5' : '' ?></p>
                <?php if ($log['supervisor_comment'] !== ''): ?><p class="small mb-0"><?= escapeHtml($log['supervisor_comment']) ?></p><?php endif; ?>
                <?php if ($log['status'] === 'draft'): ?><p class="small text-secondary mb-0">The student has not submitted this week.</p><?php endif; ?>
            <?php endif; ?>
        </div></section>
    </div>
</div>
<?php staffPageEnd();
