<?php
// Attendance tab: a month calendar marked by the supervisor, and a way to query a day.
$queries = openAttendanceQueries($pdo, (int) $placement['placement_id']);
$selected = calendarDay($_GET['day'] ?? null, $schedule);
$month = calendarMonth($_GET['month'] ?? null, $selected !== '' ? $selected : min($schedule['today'], $placement['end_date']), $placement);
$record = $selected !== '' ? ($records[$selected] ?? null) : null;
?>
<div class="row g-4">
    <div class="col-lg-7">
        <section class="card profile-card" aria-labelledby="cal-h">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="h5 mb-0" id="cal-h"><?= escapeHtml(date('F Y', strtotime($month . '-01'))) ?></h2>
                    <?= calendarMonthNav($month, $placement, static fn (string $m): string => urlWith('attachment', ['tab' => 'attendance', 'month' => $m])) ?>
                </div>
                <?= renderAttendanceCalendar($month, $records, $schedule, $placement, $holidays, $queries, $selected,
                    static fn (string $d): string => urlWith('attachment', ['tab' => 'attendance', 'month' => substr($d, 0, 7), 'day' => $d])) ?>
            </div>
        </section>
    </div>

    <div class="col-lg-5">
        <section class="card profile-card mb-4" aria-labelledby="mine-h">
            <div class="card-body">
                <h2 class="h6 fw-semibold mb-3" id="mine-h">Your attendance</h2>
                <div><span class="att-big"><?= $summary['percent'] === null ? '&ndash;' : (int) $summary['percent'] . '%' ?></span>
                    <span class="text-secondary small ms-2">needed: <?= (int) $summary['required'] ?>%</span></div>
                <div class="progress my-3" role="progressbar" aria-label="Attendance" aria-valuenow="<?= (int) $summary['percent'] ?>" aria-valuemin="0" aria-valuemax="100" style="height: 8px">
                    <div class="progress-bar <?= $summary['meets'] ? '' : 'bg-danger' ?>" style="width: <?= (int) $summary['percent'] ?>%"></div>
                </div>
                <dl class="row small mb-0">
                    <dt class="col-6 fw-normal text-secondary">Marked by</dt><dd class="col-6 text-end"><?= escapeHtml($placement['supervisor_name']) ?></dd>
                    <dt class="col-6 fw-normal text-secondary">Working days so far</dt><dd class="col-6 text-end"><?= (int) $schedule['done_days'] ?></dd>
                    <?php if ($summary['unmarked'] > 0): ?>
                        <dt class="col-6 fw-normal text-secondary">Not marked yet</dt><dd class="col-6 text-end"><?= (int) $summary['unmarked'] ?></dd>
                    <?php endif; ?>
                </dl>
            </div>
        </section>

        <?php if ($selected !== ''): ?>
            <section class="card profile-card" aria-labelledby="day-h">
                <div class="card-body">
                    <h2 class="h6 fw-semibold mb-2" id="day-h"><?= escapeHtml(date('D j F', strtotime($selected))) ?></h2>
                    <?php if ($record): ?>
                        <p class="mb-2"><?= attendanceBadge($record['status']) ?></p>
                        <?php if ($record['note'] !== ''): ?><p class="small mb-3">Supervisor's note: <?= escapeHtml($record['note']) ?></p><?php endif; ?>
                    <?php else: ?>
                        <p class="small text-secondary">Not marked yet.</p>
                    <?php endif; ?>

                    <?php if (isset($queries[$selected])): ?>
                        <div class="alert alert-info small mb-0">You queried this day: "<?= escapeHtml($queries[$selected]['message']) ?>". Your supervisor will respond.</div>
                    <?php elseif ($placement['status'] === 'confirmed'): ?>
                        <details>
                            <summary class="link-gold">Query this day</summary>
                            <form method="post" class="mt-2" action="<?= escapeHtml(urlWith('attachment', ['tab' => 'attendance'])) ?>">
                                <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                                <input type="hidden" name="action" value="query_day">
                                <input type="hidden" name="day" value="<?= escapeHtml($selected) ?>">
                                <p class="small text-secondary">Think it is wrong? Your supervisor gets your message and can correct it. Corrections are recorded.</p>
                                <label class="form-label small" for="query-message">What looks wrong?</label>
                                <textarea class="form-control mb-2" id="query-message" name="message" rows="3" maxlength="500" required></textarea>
                                <button class="btn btn-profile-save btn-sm" type="submit">Send to supervisor</button>
                            </form>
                        </details>
                    <?php endif; ?>
                </div>
            </section>
        <?php else: ?>
            <p class="small text-secondary">Select a day to see your supervisor's note or query it.</p>
        <?php endif; ?>
    </div>
</div>
