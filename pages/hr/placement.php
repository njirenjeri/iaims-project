<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/placements.php';

$department = requireHrAccess($pdo);
$actor = hrActor($pdo);
$departmentId = (int) $department['department_id'];
$placementId = ctype_digit((string) ($_GET['id'] ?? '')) ? (int) $_GET['id'] : 0;
$placement = getHrPlacement($pdo, $placementId, $departmentId);

if ($placement === null) {
    http_response_code(404);
    exit('Placement not found.');
}

$holidays = activeHolidays($pdo);
$application = getApplicationForHr($pdo, $placement['application_id'], $departmentId);
$needsAck = false;
$posted = [];

// Dates used to count each supervisor's load: the posted or previewed ones, else sensible defaults.
$input = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$text = static fn (string $key, string $default = ''): string => is_string($input[$key] ?? null) ? trim($input[$key]) : $default;
$defaultStart = $placement['status'] === 'proposed'
    ? (($candidate = max(date('Y-m-d', strtotime('next monday')), (string) ($application['earliest_start'] ?? ''))) && $candidate !== '1970-01-01' ? $candidate : date('Y-m-d', strtotime('next monday')))
    : $placement['start_date'];
$start = preg_match('/^\d{4}-\d{2}-\d{2}$/', $text('start')) ? $text('start') : $defaultStart;
$weeks = ctype_digit($text('weeks')) ? (int) $text('weeks') : max(attachmentMinWeeks(), min(attachmentMaxWeeks(), (int) ($application['requested_weeks'] ?? attachmentMinWeeks())));
$previewEnd = $placement['status'] === 'proposed' ? placementEndDate($start, max(1, min(52, $weeks))) : $placement['end_date'];
$previewStart = $placement['status'] === 'proposed' ? $start : $placement['start_date'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $text('action');
    $result = ['success' => false, 'message' => 'Invalid request.'];

    if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
        $result['message'] = 'Your session has expired. Please refresh the page and try again.';
    } else {
        switch ($action) {
            case 'send_offer':
                $result = issueOffer($pdo, $actor, $placement, $text('supervisor'), $start, $weeks, $text('acknowledge') === '1');
                break;
            case 'change_supervisor':
                $result = reassignSupervisor($pdo, $actor, $placement, $text('supervisor'), $text('reason'), $text('acknowledge') === '1');
                break;
            case 'withdraw_offer':
                $result = withdrawOffer($pdo, $actor, $placement, $text('reason'));
                break;
            case 'end_early':
                $result = terminatePlacement($pdo, $actor, $placement, $text('last_day'), $text('reason'));
                break;
        }
    }

    // An uneven-spread warning is shown on the same page so HR keeps what they typed and can tick "assign anyway".
    if (!empty($result['needs_ack'])) {
        $needsAck = true;
        $posted = ['supervisor' => $text('supervisor'), 'reason' => $text('reason'), 'action' => $action];
        $flash = $result;
    } else {
        setFlash($result['success'] ? 'success' : 'danger', $result['message']);
        redirect('hr-placement&id=' . $placementId);
    }
}

$eligible = eligibleSupervisors($pdo, $departmentId, $previewStart, $previewEnd, in_array($placement['status'], REASSIGNABLE, true) ? $placementId : 0);
$events = getApplicationEvents($pdo, $placement['application_id']);
$status = $placement['status'];

staffPageStart('Placement', 'placements');
?>
<a class="small link-gold text-decoration-none" href="<?= escapeHtml(urlWith('hr-placements')) ?>"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to placements</a>

<div class="d-flex flex-column flex-sm-row justify-content-between gap-3 my-4">
    <div>
        <h1 class="h3 fw-bold mb-1"><?= escapeHtml($placement['student_name']) ?></h1>
        <div class="text-secondary small"><?= escapeHtml($placement['course_name']) ?> (<?= escapeHtml($placement['academic_qualification']) ?>), <?= escapeHtml($placement['institution']) ?></div>
        <?php if ($application): ?><a class="small link-gold text-decoration-none" href="<?= escapeHtml(urlWith('hr-application', ['id' => $placement['application_id']])) ?>">View the application</a><?php endif; ?>
    </div>
    <div class="text-sm-end"><?= placementStatusBadge($status) ?>
        <?php if ($status !== 'proposed'): ?><div class="small text-secondary mt-1"><?= escapeHtml(date('j M', strtotime($placement['start_date']))) ?> to <?= escapeHtml(date('j M Y', strtotime($placement['end_date']))) ?></div><?php endif; ?>
    </div>
</div>

<?= renderFlash() ?>
<?php if ($needsAck): ?>
    <div class="alert alert-warning"><strong>Uneven spread.</strong> <?= escapeHtml($flash['message']) ?> Tick "Assign anyway" below if you still want this supervisor.</div>
<?php endif; ?>

<div class="row g-4">
    <div class="col-lg-7">
    <?php if ($status === 'proposed'): ?>
        <section class="card profile-card" aria-labelledby="offer-h"><div class="card-body">
            <h2 class="h5 mb-1" id="offer-h">Confirm supervisor and dates</h2>
            <?php if ($application && (int) $application['requested_weeks'] > 0): ?>
                <p class="small text-secondary">The student asked for <?= (int) $application['requested_weeks'] ?> weeks<?= $application['earliest_start'] !== '1970-01-01' ? ', starting no earlier than ' . escapeHtml(date('j F Y', strtotime($application['earliest_start']))) : '' ?>.</p>
            <?php endif; ?>
            <?php if (!$eligible): ?>
                <div class="alert alert-warning mb-0">This department has no active supervisor. Ask the system admin to invite one, then come back.</div>
            <?php else: ?>
            <form method="post" action="<?= escapeHtml(urlWith('hr-placement', ['id' => $placementId])) ?>" id="offerForm">
                <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                <input type="hidden" name="action" value="send_offer">
                <div class="row g-3 mb-3">
                    <div class="col-sm-6"><label class="form-label" for="start">Start date</label>
                        <input class="form-control" type="date" id="start" name="start" value="<?= escapeHtml($start) ?>" min="<?= date('Y-m-d') ?>" required></div>
                    <div class="col-sm-3"><label class="form-label" for="weeks">Weeks</label>
                        <select class="form-select" id="weeks" name="weeks">
                            <?php for ($w = attachmentMinWeeks(); $w <= attachmentMaxWeeks(); $w++): ?><option value="<?= $w ?>" <?= $w === $weeks ? 'selected' : '' ?>><?= $w ?></option><?php endfor; ?>
                        </select></div>
                    <div class="col-sm-3"><label class="form-label">Ends</label><div class="form-control-plaintext"><?= escapeHtml(date('D j M Y', strtotime($previewEnd))) ?></div></div>
                </div>

                <fieldset class="mb-3">
                    <legend class="form-label">Supervisor</legend>
                    <?php foreach ($eligible as $index => $supervisor):
                        $selected = $needsAck ? $posted['supervisor'] === $supervisor['user_id'] : $index === 0; ?>
                        <div class="form-check border rounded p-2 ps-4 mb-2">
                            <input class="form-check-input" type="radio" name="supervisor" id="sup-<?= $index ?>" value="<?= escapeHtml($supervisor['user_id']) ?>" <?= $selected ? 'checked' : '' ?> required>
                            <label class="form-check-label d-flex justify-content-between w-100" for="sup-<?= $index ?>">
                                <span><?= escapeHtml($supervisor['name']) ?><?= $index === 0 ? ' <span class="badge text-bg-success">Recommended</span>' : '' ?></span>
                                <span class="small text-secondary"><?= $supervisor['load_now'] ?> attachee<?= $supervisor['load_now'] === 1 ? '' : 's' ?> in this period</span>
                            </label>
                        </div>
                    <?php endforeach; ?>
                    <div class="form-text">The recommended supervisor has the fewest attachees in these dates. Changing the dates refreshes the counts.</div>
                </fieldset>

                <?php if ($needsAck): ?>
                    <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="ack" name="acknowledge" value="1"><label class="form-check-label" for="ack">Assign anyway</label></div>
                <?php endif; ?>
                <button class="btn btn-profile-save" type="submit">Send offer</button>
                <span class="small text-secondary ms-2">The student has <?= (int) getDepartmentSettings($pdo, $departmentId)['offer_response_days'] ?> days to answer.</span>
            </form>
            <?php endif; ?>
        </div></section>

    <?php elseif ($status === 'offered'): ?>
        <section class="card profile-card mb-4"><div class="card-body">
            <h2 class="h5 mb-3">Offer sent</h2>
            <dl class="row small mb-0">
                <dt class="col-4 fw-normal text-secondary">Supervisor</dt><dd class="col-8"><?= escapeHtml($placement['supervisor_name']) ?></dd>
                <dt class="col-4 fw-normal text-secondary">Reply due</dt><dd class="col-8"><?= escapeHtml(formatWhen($placement['response_deadline'])) ?></dd>
            </dl>
            <p class="small text-secondary mt-3 mb-0">If the student does not answer in time the offer expires on its own and the place goes to the next waitlisted student.</p>
        </div></section>
    <?php elseif ($status === 'confirmed'): ?>
        <section class="card profile-card mb-4"><div class="card-body">
            <h2 class="h5 mb-3">Running attachment</h2>
            <dl class="row small mb-0"><dt class="col-4 fw-normal text-secondary">Supervisor</dt><dd class="col-8"><?= escapeHtml($placement['supervisor_name']) ?></dd></dl>
        </div></section>
    <?php else: ?>
        <section class="card profile-card mb-4"><div class="card-body"><p class="mb-0 text-secondary">This placement is closed (<?= escapeHtml($status) ?>). Nothing more can be done here.</p></div></section>
    <?php endif; ?>

    <?php if (in_array($status, REASSIGNABLE, true) && count($eligible) > 0): ?>
        <section class="card profile-card mb-4"><div class="card-body">
            <h2 class="h6 fw-semibold mb-3">Change supervisor</h2>
            <form method="post" action="<?= escapeHtml(urlWith('hr-placement', ['id' => $placementId])) ?>">
                <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                <input type="hidden" name="action" value="change_supervisor">
                <label class="form-label small" for="new-sup">New supervisor</label>
                <select class="form-select mb-3" id="new-sup" name="supervisor" required>
                    <?php foreach ($eligible as $supervisor): if ($supervisor['user_id'] === $placement['supervisor_user_id']) { continue; } ?>
                        <option value="<?= escapeHtml($supervisor['user_id']) ?>" <?= ($posted['action'] ?? '') === 'change_supervisor' && $posted['supervisor'] === $supervisor['user_id'] ? 'selected' : '' ?>>
                            <?= escapeHtml($supervisor['name']) ?> (<?= $supervisor['load_now'] ?> in this period)</option>
                    <?php endforeach; ?>
                </select>
                <label class="form-label small" for="chg-reason">Reason</label>
                <input class="form-control mb-3" id="chg-reason" name="reason" maxlength="200" required value="<?= escapeHtml(($posted['action'] ?? '') === 'change_supervisor' ? $posted['reason'] : '') ?>">
                <?php if ($needsAck && ($posted['action'] ?? '') === 'change_supervisor'): ?>
                    <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="ack2" name="acknowledge" value="1"><label class="form-check-label" for="ack2">Assign anyway</label></div>
                <?php endif; ?>
                <button class="btn btn-outline-secondary btn-sm" type="submit">Change supervisor</button>
            </form>
        </div></section>
    <?php endif; ?>

    <?php if ($status === 'offered'): ?>
        <section class="card profile-card mb-4"><div class="card-body">
            <h2 class="h6 fw-semibold mb-3">Withdraw the offer</h2>
            <form method="post" action="<?= escapeHtml(urlWith('hr-placement', ['id' => $placementId])) ?>" onsubmit="return confirm('Withdraw this offer? The place goes to the next waitlisted student.')">
                <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                <input type="hidden" name="action" value="withdraw_offer">
                <label class="form-label small" for="wd-reason">Reason (the student is told)</label>
                <input class="form-control mb-3" id="wd-reason" name="reason" maxlength="200" required>
                <button class="btn btn-outline-danger btn-sm" type="submit">Withdraw offer</button>
            </form>
        </div></section>
    <?php elseif ($status === 'confirmed'): ?>
        <section class="card profile-card mb-4"><div class="card-body">
            <h2 class="h6 fw-semibold mb-3">End early</h2>
            <form method="post" action="<?= escapeHtml(urlWith('hr-placement', ['id' => $placementId])) ?>" onsubmit="return confirm('End this attachment early? This cannot be undone.')">
                <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                <input type="hidden" name="action" value="end_early">
                <div class="row g-3 mb-3">
                    <div class="col-sm-5"><label class="form-label small" for="last-day">Last day</label>
                        <input class="form-control" type="date" id="last-day" name="last_day" min="<?= escapeHtml($placement['start_date']) ?>" max="<?= escapeHtml($placement['end_date']) ?>" value="<?= escapeHtml(min(date('Y-m-d'), $placement['end_date'])) ?>" required></div>
                    <div class="col-sm-7"><label class="form-label small" for="end-reason">Reason</label><input class="form-control" id="end-reason" name="reason" maxlength="200" required></div>
                </div>
                <button class="btn btn-outline-danger btn-sm" type="submit">End attachment</button>
            </form>
        </div></section>
    <?php endif; ?>
    </div>

    <div class="col-lg-5">
        <section class="card profile-card mb-4"><div class="card-body">
            <h2 class="h6 fw-semibold mb-3">Supervisors in this department</h2>
            <?php if (!$eligible): ?><p class="small text-secondary mb-0">None active.</p><?php endif; ?>
            <?php foreach ($eligible as $supervisor): ?>
                <div class="d-flex justify-content-between small py-1 border-bottom"><span><?= escapeHtml($supervisor['name']) ?></span><span class="text-secondary"><?= $supervisor['load_now'] ?> in <?= escapeHtml(date('j M', strtotime($previewStart))) ?> to <?= escapeHtml(date('j M', strtotime($previewEnd))) ?></span></div>
            <?php endforeach; ?>
        </div></section>

        <section class="card profile-card"><div class="card-body">
            <h2 class="h6 fw-semibold mb-3">History</h2>
            <?php foreach ($events as $event): ?>
                <div class="small border-bottom py-2">
                    <div><?= escapeHtml($event['note'] !== '' ? $event['note'] : str_replace('_', ' ', $event['event_type'])) ?></div>
                    <div class="text-secondary"><?= escapeHtml($event['actor_name'] ?: 'System') ?> &middot; <?= escapeHtml(formatWhen($event['created_at'], 'j M Y, H:i')) ?><?= $event['visibility'] === 'internal' ? ' &middot; internal' : '' ?></div>
                </div>
            <?php endforeach; ?>
        </div></section>
    </div>
</div>
<?php staffPageEnd(['placement.js']);