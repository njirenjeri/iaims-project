<?php
// Weekly log tab. Days are written one at a time and saved as a draft; the week is submitted once.
$weekDays = $schedule['weeks'][$week] ?? [];

if (!$weekDays || !$schedule['started']) {
    echo '<div class="card profile-card"><div class="card-body text-secondary">Weekly logs open on your first day.</div></div>';
    return;
}

$log = $logs[$week] ?? null;
$status = weekLogStatus($week, $log, $schedule);
$entries = $log ? weeklyLogDays($pdo, (int) $log['log_id']) : [];
$editable = $placement['status'] === 'confirmed' && logEditable($log) && $status !== 'not_started';
$lastDay = $weekDays[count($weekDays) - 1];
$canSubmit = $editable && $lastDay <= $schedule['today'];
$weekNo = weekNumberOf($schedule, $week);
?>
<section class="card profile-card mb-4" aria-label="Weeks">
    <div class="card-body">
        <div class="week-chips">
            <?php foreach ($schedule['weeks'] as $weekStart => $days): $chipStatus = weekLogStatus($weekStart, $logs[$weekStart] ?? null, $schedule); ?>
                <a class="week-chip s-<?= escapeHtml($chipStatus) ?><?= $weekStart === $week ? ' active' : '' ?>"
                   href="<?= escapeHtml(urlWith('attachment', ['tab' => 'log', 'week' => $weekStart])) ?>">
                    Wk <?= weekNumberOf($schedule, $weekStart) ?><small><?= escapeHtml(ucfirst(str_replace('_', ' ', $chipStatus))) ?></small>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<form method="post" action="<?= escapeHtml(urlWith('attachment', ['tab' => 'log', 'week' => $week])) ?>" id="weeklyLogForm" data-can-submit="<?= $canSubmit ? '1' : '0' ?>">
    <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
    <input type="hidden" name="week" value="<?= escapeHtml($week) ?>">

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <h2 class="h5 mb-1">Week <?= $weekNo ?> &middot; <?= escapeHtml(weekRangeLabel($weekDays)) ?></h2>
            <div class="small text-secondary">
                <?php if ($editable): ?>Due <?= escapeHtml(logDeadline($week)->format('D j M, g:i a')) ?>. Write each day as you go; you submit the week once.
                <?php elseif ($status === 'not_started'): ?>This week has not started yet.
                <?php else: ?>This week is locked.<?php endif; ?>
            </div>
        </div>
        <div><?= logStatusBadge($status, $log && $log['is_late'] && $status !== 'draft') ?></div>
    </div>

    <?php if ($log && $log['status'] === 'returned'): ?>
        <div class="alert alert-danger"><strong>Returned by your supervisor.</strong> <?= escapeHtml($log['supervisor_comment']) ?><br><span class="small">Fix it and submit the week again.</span></div>
    <?php elseif ($log && $log['status'] === 'approved'): ?>
        <div class="alert alert-success"><strong>Approved</strong> &middot; rating <?= (int) $log['rating'] ?>/5<?= $log['supervisor_comment'] !== '' ? '. ' . escapeHtml($log['supervisor_comment']) : '' ?></div>
    <?php elseif ($log && $log['status'] === 'submitted'): ?>
        <div class="alert alert-primary">Submitted <?= escapeHtml(formatWhen($log['submitted_at'])) ?>. Waiting for your supervisor.</div>
    <?php endif; ?>

    <div class="row g-3 mb-4">
        <?php foreach ($weekDays as $day):
            $future = $day > $schedule['today'];
            $text = $entries[$day] ?? ''; ?>
            <div class="col-12 log-day">
                <div class="card profile-card"><div class="card-body">
                    <label class="form-label fw-semibold" for="entry-<?= escapeHtml($day) ?>">
                        <?= escapeHtml(date('l j F', strtotime($day))) ?>
                        <?php if ($text !== ''): ?><i class="bi bi-check-circle-fill text-success ms-1" aria-label="Written"></i><?php endif; ?>
                        <?php if ($day === $schedule['today']): ?><span class="badge text-bg-light border ms-1">Today</span><?php endif; ?>
                    </label>
                    <?php if ($future): ?>
                        <p class="small text-secondary mb-0">This day has not arrived yet.</p>
                    <?php else: ?>
                        <textarea class="form-control" id="entry-<?= escapeHtml($day) ?>" name="entries[<?= escapeHtml($day) ?>]"
                                  maxlength="<?= LOG_TEXT_MAX ?>" <?= $editable ? '' : 'readonly' ?>
                                  placeholder="What did you work on today?"><?= escapeHtml($text) ?></textarea>
                    <?php endif; ?>
                </div></div>
            </div>
        <?php endforeach; ?>

        <?php foreach (['skills' => ['Skills gained this week', 'What did you learn or practise?'], 'challenges' => ['Challenges', 'What was difficult, and how did you handle it?']] as $field => [$label, $hint]): ?>
            <div class="col-md-6">
                <div class="card profile-card h-100"><div class="card-body">
                    <label class="form-label fw-semibold" for="<?= $field ?>"><?= escapeHtml($label) ?></label>
                    <textarea class="form-control" id="<?= $field ?>" name="<?= $field ?>" maxlength="<?= LOG_TEXT_MAX ?>" rows="4"
                              <?= $editable ? '' : 'readonly' ?> placeholder="<?= escapeHtml($hint) ?>"><?= escapeHtml($log[$field] ?? '') ?></textarea>
                </div></div>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($editable): ?>
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <button class="btn btn-outline-secondary" type="submit" name="action" value="save_log">Save draft</button>
            <button class="btn btn-profile-save" type="submit" name="action" value="submit_log" <?= $canSubmit ? '' : 'disabled' ?>>Submit week</button>
            <?php if (!$canSubmit): ?>
                <span class="small text-secondary">You can submit from <?= escapeHtml(date('D j M', strtotime($lastDay))) ?>, once every day is written.</span>
            <?php else: ?>
                <span class="small text-secondary">Submitting locks the week unless your supervisor returns it.</span>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</form>
