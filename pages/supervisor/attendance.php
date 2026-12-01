<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/supervision.php';

$supervisor = requireSupervisorAccess($pdo);
$holidays = activeHolidays($pdo);
$today = date('Y-m-d');

$date = is_string($_GET['date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date']) && strtotime($_GET['date']) !== false ? $_GET['date'] : $today;
$date = min($date, $today);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedDate = is_string($_POST['date'] ?? null) ? $_POST['date'] : '';

    if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
        $result = ['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.'];
    } else {
        $result = markAttendanceForDay($pdo, $supervisor['user_id'], $postedDate, is_array($_POST['mark'] ?? null) ? $_POST['mark'] : []);
    }

    setFlash($result['success'] ? 'success' : 'danger', $result['message']);
    redirect('sup-attendance&date=' . urlencode($postedDate));
}

$working = isWorkingDay($date, $holidays);
$rows = array_values(array_filter(
    listSupervisorPlacements($pdo, $supervisor['user_id']),
    static fn (array $row): bool => $row['start_date'] <= $date && $row['end_date'] >= $date
));

$marks = [];
if ($rows) {
    $statement = $pdo->prepare('SELECT placement_id, status, note FROM attendance_records WHERE work_date = :date AND placement_id IN (' . implode(',', array_map('intval', array_column($rows, 'placement_id'))) . ')');
    $statement->execute(['date' => $date]);
    foreach ($statement->fetchAll() as $mark) {
        $marks[(int) $mark['placement_id']] = $mark;
    }
}

// Previous and next working day for the arrows.
$prev = $date;
do { $prev = date('Y-m-d', strtotime($prev . ' -1 day')); } while (!isWorkingDay($prev, $holidays) && $prev > '2000-01-01');
$next = $date;
do { $next = date('Y-m-d', strtotime($next . ' +1 day')); } while (!isWorkingDay($next, $holidays) && $next <= $today);

staffPageStart('Mark attendance', 'mark');
?>
<?= renderFlash() ?>
<div class="profile-heading mb-4 d-flex flex-column flex-sm-row justify-content-between gap-3">
    <div>
        <p class="text-uppercase text-primary fw-semibold small mb-2"><?= escapeHtml($supervisor['department_name']) ?></p>
        <h1 class="h2 fw-bold mb-2">Mark attendance</h1>
        <p class="text-secondary mb-0"><?= escapeHtml(date('l j F Y', strtotime($date))) ?><?= $date === $today ? ' (today)' : '' ?></p>
    </div>
    <div class="d-flex gap-2 align-self-start">
        <a class="btn btn-outline-secondary btn-sm" href="<?= escapeHtml(urlWith('sup-attendance', ['date' => $prev])) ?>" aria-label="Previous working day"><i class="bi bi-chevron-left"></i></a>
        <a class="btn btn-outline-secondary btn-sm <?= $next > $today ? 'disabled' : '' ?>" href="<?= escapeHtml(urlWith('sup-attendance', ['date' => $next])) ?>" aria-label="Next working day"><i class="bi bi-chevron-right"></i></a>
        <?php if ($date !== $today): ?><a class="btn btn-outline-secondary btn-sm" href="<?= escapeHtml(urlWith('sup-attendance')) ?>">Today</a><?php endif; ?>
    </div>
</div>

<?php if (!$working): ?>
    <div class="alert alert-info">This is a weekend or public holiday<?= isset($holidays[$date]) ? ' (' . escapeHtml($holidays[$date]) . ')' : '' ?>. Use the arrows to move to a working day.</div>
<?php elseif (!$rows): ?>
    <div class="alert alert-secondary">None of your attachees were on attachment on this day.</div>
<?php else: ?>
<form method="post" action="<?= escapeHtml(urlWith('sup-attendance')) ?>" id="attendanceForm">
    <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
    <input type="hidden" name="date" value="<?= escapeHtml($date) ?>">
    <section class="card profile-card mb-3">
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr><th>Student</th><th>Status</th><th style="min-width: 14rem">Note (optional)</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $row): $id = (int) $row['placement_id']; $current = $marks[$id]['status'] ?? ''; ?>
                    <tr>
                        <td><a class="fw-semibold text-decoration-none" href="<?= escapeHtml(urlWith('sup-attendee', ['id' => $id, 'day' => $date])) ?>"><?= escapeHtml($row['student_name']) ?></a>
                            <?php if ($row['open_queries'] > 0): ?><i class="bi bi-flag-fill text-danger ms-1" title="Open query"></i><?php endif; ?></td>
                        <td>
                            <div class="btn-group btn-group-sm" role="group" aria-label="Status for <?= escapeHtml($row['student_name']) ?>">
                                <?php foreach (ATTENDANCE_STATUSES as $key => $label): ?>
                                    <input type="radio" class="btn-check" name="mark[<?= $id ?>][status]" id="s<?= $id . $key ?>" value="<?= $key ?>" <?= $current === $key ? 'checked' : '' ?>>
                                    <label class="btn btn-outline-secondary" for="s<?= $id . $key ?>"><?= escapeHtml($label) ?></label>
                                <?php endforeach; ?>
                            </div>
                        </td>
                        <td><input class="form-control form-control-sm" name="mark[<?= $id ?>][note]" maxlength="255" value="<?= escapeHtml($marks[$id]['note'] ?? '') ?>"></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <div class="d-flex flex-wrap gap-2 align-items-center">
        <button class="btn btn-profile-save" type="submit">Save attendance</button>
        <button class="btn btn-outline-secondary" type="button" id="markAllPresent">Mark all present</button>
        <span class="small text-secondary">Changing a day you already marked is recorded.</span>
    </div>
</form>
<?php endif; ?>
<?php staffPageEnd(['attendance-mark.js']);
