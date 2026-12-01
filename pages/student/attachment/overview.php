<?php
// Overview tab. Variables come from pages/student/attachment.php.
$progress = $schedule['total_days'] > 0 ? (int) round($schedule['done_days'] / $schedule['total_days'] * 100) : 0;
$weekNo = max(1, min($schedule['week_no'], $schedule['total_weeks']));
$thisWeek = $schedule['started'] && isset($schedule['weeks'][$currentWeekStart]) ? $currentWeekStart : '';
$thisLog = $thisWeek !== '' ? ($logs[$thisWeek] ?? null) : null;
$weekDays = $thisWeek !== '' ? $schedule['weeks'][$thisWeek] : [];
$written = $thisLog ? count(weeklyLogDays($pdo, (int) $thisLog['log_id'])) : 0;
$logStatus = $thisWeek !== '' ? weekLogStatus($thisWeek, $thisLog, $schedule) : 'not_started';
$opens = clearanceOpensOn($placement);
?>
<div class="row g-4">
    <div class="col-lg-7">
        <section class="card profile-card h-100" aria-labelledby="progress-h">
            <div class="card-body">
                <h2 class="h6 fw-semibold mb-3" id="progress-h">Progress</h2>
                <div><span class="att-big">Week <?= $schedule['started'] ? $weekNo : 0 ?></span> <span class="text-secondary">of <?= (int) $schedule['total_weeks'] ?></span></div>
                <div class="progress my-3" role="progressbar" aria-label="Attachment progress" aria-valuenow="<?= $progress ?>" aria-valuemin="0" aria-valuemax="100" style="height: 8px">
                    <div class="progress-bar" style="width: <?= $progress ?>%"></div>
                </div>
                <p class="small text-secondary mb-3"><?= (int) $schedule['done_days'] ?> of <?= (int) $schedule['total_days'] ?> working days done &middot;
                    <?= escapeHtml(date('j M', strtotime($placement['start_date']))) ?> to <?= escapeHtml(date('j M Y', strtotime($placement['end_date']))) ?></p>
                <dl class="row small mb-0 border-top pt-3">
                    <dt class="col-4 fw-normal text-secondary">Supervisor</dt>
                    <dd class="col-8 text-end"><?= $placement['supervisor_name'] !== '' ? escapeHtml($placement['supervisor_name']) : '<span class="text-secondary">Not assigned yet</span>' ?></dd>
                    <dt class="col-4 fw-normal text-secondary">Contact</dt>
                    <dd class="col-8 text-end text-break"><?= escapeHtml($placement['supervisor_email']) ?></dd>
                </dl>
            </div>
        </section>
    </div>

    <div class="col-lg-5">
        <section class="card profile-card h-100" aria-labelledby="att-h">
            <div class="card-body">
                <h2 class="h6 fw-semibold mb-3" id="att-h">Attendance</h2>
                <div><span class="att-big"><?= $summary['percent'] === null ? '&ndash;' : (int) $summary['percent'] . '%' ?></span> <span class="text-secondary">so far</span></div>
                <ul class="list-unstyled small my-3">
                    <?php foreach (ATTENDANCE_STATUSES as $key => $label): ?>
                        <li class="d-flex justify-content-between py-1"><span class="text-secondary"><?= escapeHtml($label) ?></span><span><?= (int) $summary[$key] ?></span></li>
                    <?php endforeach; ?>
                </ul>
                <a class="small link-gold text-decoration-none" href="<?= escapeHtml(urlWith('attachment', ['tab' => 'attendance'])) ?>">View attendance</a>
            </div>
        </section>
    </div>

    <div class="col-lg-7">
        <section class="card profile-card h-100" aria-labelledby="log-h">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start mb-2">
                    <h2 class="h6 fw-semibold mb-0" id="log-h">This week's log</h2>
                    <?= logStatusBadge($logStatus, $thisLog && $thisLog['is_late'] && $thisLog['status'] !== 'draft') ?>
                </div>
                <?php if ($thisWeek === '' || $placement['status'] !== 'confirmed'): ?>
                    <p class="small text-secondary mb-0">Weekly logs open on your first day.</p>
                <?php else: ?>
                    <?php $due = count(array_filter($weekDays, static fn (string $d): bool => $d <= $schedule['today'])); ?>
                    <p class="mb-2">Week <?= $weekNo ?> &middot; <?= escapeHtml(weekRangeLabel($weekDays)) ?></p>
                    <div class="progress mb-2" role="progressbar" aria-label="Days written" style="height: 6px">
                        <div class="progress-bar" style="width: <?= (int) round($written / max(1, count($weekDays)) * 100) ?>%"></div>
                    </div>
                    <p class="small text-secondary mb-3"><?= $written ?> of <?= count($weekDays) ?> days written.
                        <?php if (in_array($logStatus, ['draft', 'returned'], true)): ?>Submit by <?= escapeHtml(logDeadline($thisWeek)->format('D j M, g:i a')) ?>.<?php endif; ?></p>
                    <?php if ($logStatus === 'returned'): ?><p class="small text-danger">Your supervisor returned this week: open it to see why.</p><?php endif; ?>
                    <a class="btn btn-outline-secondary btn-sm" href="<?= escapeHtml(urlWith('attachment', ['tab' => 'log', 'week' => $thisWeek])) ?>">
                        <?= in_array($logStatus, ['draft', 'returned'], true) ? 'Continue this week\'s log' : 'View this week\'s log' ?></a>
                <?php endif; ?>
            </div>
        </section>
    </div>

    <div class="col-lg-5">
        <section class="card profile-card h-100 <?= $clearance ? '' : 'att-dashed' ?>" aria-labelledby="clr-h">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start mb-2">
                    <h2 class="h6 fw-semibold mb-0" id="clr-h">Clearance</h2>
                    <?= $clearance ? clearanceBadge($clearance['status']) : '' ?>
                </div>
                <?php if ($clearance): ?>
                    <p class="small text-secondary mb-3"><?= [
                        'requested' => 'Waiting for your supervisor.', 'returned' => 'Returned: open it to see what to put right.',
                        'cleared' => 'You are cleared. Your recommendation letter is on the Clearance tab.',
                    ][$clearance['status']] ?></p>
                    <a class="small link-gold text-decoration-none" href="<?= escapeHtml(urlWith('attachment', ['tab' => 'clearance'])) ?>">Open clearance</a>
                <?php elseif ($schedule['today'] >= $opens): ?>
                    <p class="small text-secondary mb-3">Clearance is open. Request it when your attendance and logs are in order.</p>
                    <a class="btn btn-outline-secondary btn-sm" href="<?= escapeHtml(urlWith('attachment', ['tab' => 'clearance'])) ?>">Go to clearance</a>
                <?php else: ?>
                    <p class="small text-secondary mb-0">Opens on <?= escapeHtml(date('j F', strtotime($opens))) ?>, a week before your last day.
                        You will request it here, and your recommendation letter appears here too.</p>
                <?php endif; ?>
            </div>
        </section>
    </div>
</div>
