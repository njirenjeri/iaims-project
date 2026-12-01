<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/supervision.php';

$supervisor = requireSupervisorAccess($pdo);
$counts = supervisorCounts($pdo, $supervisor['user_id']);

$cards = [
    ['Attachees', $counts['running'], 'bi-people', urlWith('sup-attendees'), 'Running attachments'],
    ['To mark today', $counts['unmarked_today'], 'bi-calendar-check', urlWith('sup-attendance'), $counts['working_today'] ? 'Not marked yet today' : 'Today is not a working day'],
    ['Logs to review', $counts['logs_waiting'], 'bi-journal-text', urlWith('sup-logs'), 'Submitted weeks waiting'],
    ['Clearance requests', $counts['clearances_waiting'], 'bi-patch-check', urlWith('sup-clearance'), 'Waiting for your decision'],
    ['Attendance queries', $counts['open_queries'], 'bi-flag', urlWith('sup-attendees'), 'Students asking for a second look'],
];

staffPageStart('Dashboard', 'dashboard');
?>
<?= renderFlash() ?>
<div class="profile-heading mb-4 d-flex flex-column justify-content-center gap-1">
    <p class="text-uppercase text-primary fw-semibold small mb-2"><?= escapeHtml($supervisor['department_name']) ?></p>
    <h1 class="h2 fw-bold mb-2 text-capitalize">Supervisor dashboard</h1>
    <p class="text-secondary mb-0">Mark attendance, review weekly logs and clear your attachees.</p>
</div>

<div class="row g-3">
    <?php foreach ($cards as [$label, $value, $icon, $url, $hint]): ?>
        <div class="col-6 col-xl-4">
            <a class="card border-0 shadow-sm h-100 text-decoration-none text-body" href="<?= escapeHtml($url) ?>">
                <div class="card-body d-flex align-items-center gap-3">
                    <i class="bi <?= $icon ?> fs-3 text-secondary" aria-hidden="true"></i>
                    <div>
                        <div class="fs-4 fw-semibold lh-1"><?= (int) $value ?></div>
                        <div class="small fw-semibold"><?= escapeHtml($label) ?></div>
                        <div class="small text-secondary"><?= escapeHtml($hint) ?></div>
                    </div>
                </div>
            </a>
        </div>
    <?php endforeach; ?>
</div>
<?php staffPageEnd();
