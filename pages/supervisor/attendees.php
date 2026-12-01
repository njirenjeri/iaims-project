<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/supervision.php';

$supervisor = requireSupervisorAccess($pdo);
$past = ($_GET['show'] ?? '') === 'past';
$rows = listSupervisorPlacements($pdo, $supervisor['user_id'], $past);
$holidays = activeHolidays($pdo);

staffPageStart('My attachees', 'attendees');
?>
<?= renderFlash() ?>
<div class="profile-heading mb-4 d-flex flex-column flex-sm-row justify-content-between gap-3">
    <div>
        <p class="text-uppercase text-primary fw-semibold small mb-2"><?= escapeHtml($supervisor['department_name']) ?></p>
        <h1 class="h2 fw-bold mb-2">My attachees</h1>
        <p class="text-secondary mb-0">Students placed under you.</p>
    </div>
    <div class="btn-group align-self-start" role="group" aria-label="Show">
        <a class="btn btn-sm <?= $past ? 'btn-outline-secondary' : 'btn-primary' ?>" href="<?= escapeHtml(urlWith('sup-attendees')) ?>">Current</a>
        <a class="btn btn-sm <?= $past ? 'btn-primary' : 'btn-outline-secondary' ?>" href="<?= escapeHtml(urlWith('sup-attendees', ['show' => 'past'])) ?>">Past</a>
    </div>
</div>

<section class="card profile-card">
    <?php if (!$rows): ?>
        <div class="text-center p-4 p-md-5"><h2 class="h6 fw-semibold">No attachees</h2>
            <p class="text-secondary small mb-0"><?= $past ? 'No finished attachments yet.' : 'Students appear here once HR confirms their placement under you.' ?></p></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead><tr><th>Student</th><th>Attachment</th><th>Progress</th><th>Today</th><th>Needs you</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $row):
                    $schedule = placementSchedule($row, $holidays);
                    $percent = $schedule['total_days'] ? (int) round($schedule['done_days'] / $schedule['total_days'] * 100) : 0; ?>
                    <tr>
                        <td>
                            <a class="fw-semibold text-decoration-none" href="<?= escapeHtml(urlWith('sup-attendee', ['id' => $row['placement_id']])) ?>"><?= escapeHtml($row['student_name']) ?></a>
                            <div class="small text-secondary"><?= escapeHtml($row['course_name']) ?>, <?= escapeHtml($row['institution']) ?></div>
                        </td>
                        <td class="small text-nowrap"><?= escapeHtml(date('j M', strtotime($row['start_date']))) ?> to <?= escapeHtml(date('j M Y', strtotime($row['end_date']))) ?></td>
                        <td style="min-width: 8rem">
                            <div class="progress" style="height: 6px" role="progressbar" aria-label="Progress" aria-valuenow="<?= $percent ?>" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar" style="width: <?= $percent ?>%"></div></div>
                            <div class="small text-secondary mt-1">Week <?= max(1, min($schedule['week_no'], $schedule['total_weeks'])) ?> of <?= (int) $schedule['total_weeks'] ?></div>
                        </td>
                        <td><?php if ($past): ?>&ndash;<?php elseif (!isWorkingDay(date('Y-m-d'), $holidays)): ?><span class="small text-secondary">Off day</span><?php elseif ($row['today_status']): ?><?= attendanceBadge($row['today_status']) ?><?php else: ?><span class="badge text-bg-light border">Not marked</span><?php endif; ?></td>
                        <td class="small">
                            <?php if ($row['logs_waiting'] > 0): ?><div><?= (int) $row['logs_waiting'] ?> log<?= $row['logs_waiting'] > 1 ? 's' : '' ?> to review</div><?php endif; ?>
                            <?php if ($row['open_queries'] > 0): ?><div class="text-danger"><?= (int) $row['open_queries'] ?> attendance quer<?= $row['open_queries'] > 1 ? 'ies' : 'y' ?></div><?php endif; ?>
                            <?php if ($row['clearance_status'] === 'requested'): ?><div>Clearance requested</div><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php staffPageEnd();
