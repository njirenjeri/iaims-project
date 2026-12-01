<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/working_days.php';

// Public holidays count against working days, so changing them changes attendance and week
// counts for every attachment. System admin only; nothing is deleted, a wrong entry is "removed".

requireAnyRole($pdo, ['ADMIN']);

$year = isset($_GET['year']) && ctype_digit((string) $_GET['year']) ? max(2020, min(2100, (int) $_GET['year'])) : (int) date('Y');
$userId = (string) $_SESSION['user_id'];
$fixed = ['01-01' => "New Year's Day", '05-01' => 'Labour Day', '06-01' => 'Madaraka Day', '10-20' => 'Mashujaa Day', '12-12' => 'Jamhuri Day', '12-25' => 'Christmas Day', '12-26' => 'Boxing Day'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $date = is_string($_POST['date'] ?? null) ? $_POST['date'] : '';
    $name = is_string($_POST['name'] ?? null) ? trim(preg_replace('/\s+/', ' ', $_POST['name'])) : '';
    $result = ['success' => false, 'message' => 'Invalid request.'];
    $valid = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date) !== false;

    if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
        $result['message'] = 'Your session has expired. Please refresh the page and try again.';
    } elseif ($action === 'add' && (!$valid || $name === '' || mb_strlen($name) > 100)) {
        $result['message'] = 'Enter a date and a name of up to 100 characters.';
    } elseif (in_array($action, ['add', 'remove', 'restore'], true) && $valid || $action === 'seed_fixed') {
        try {
            auditedTransaction($pdo, function (PDO $pdo) use ($action, $date, $name, $year, $fixed, $userId, &$result) {
                $now = date('Y-m-d H:i:s');

                if ($action === 'seed_fixed') {
                    $insert = $pdo->prepare("INSERT IGNORE INTO public_holidays (holiday_date, name, status, created_by, created_at) VALUES (:d, :n, 'active', :u, :now)");
                    $added = 0;

                    foreach ($fixed as $monthDay => $label) {
                        $insert->execute(['d' => $year . '-' . $monthDay, 'n' => $label, 'u' => $userId, 'now' => $now]);
                        $added += $insert->rowCount();
                    }

                    auditLog($pdo, 'holiday.fixed_added', 'success', ['target_type' => 'holiday', 'target_id' => (string) $year, 'details' => ['added' => $added]]);
                    $result = ['success' => true, 'message' => $added . ' fixed-date holidays added for ' . $year . '.'];

                    return;
                }

                $existing = $pdo->prepare('SELECT * FROM public_holidays WHERE holiday_date = :d FOR UPDATE');
                $existing->execute(['d' => $date]);
                $row = $existing->fetch();

                if ($action === 'add') {
                    if ($row && $row['status'] === 'active') {
                        $result = ['success' => false, 'message' => 'That date is already a holiday.'];

                        return;
                    }

                    if ($row) {
                        $pdo->prepare("UPDATE public_holidays SET name = :n, status = 'active' WHERE holiday_date = :d")->execute(['n' => $name, 'd' => $date]);
                    } else {
                        $pdo->prepare("INSERT INTO public_holidays (holiday_date, name, status, created_by, created_at) VALUES (:d, :n, 'active', :u, :now)")
                            ->execute(['d' => $date, 'n' => $name, 'u' => $userId, 'now' => $now]);
                    }

                    $label = $name;
                    $result = ['success' => true, 'message' => 'Holiday added.'];
                } else {
                    if (!$row) {
                        $result = ['success' => false, 'message' => 'Holiday not found.'];

                        return;
                    }

                    $pdo->prepare('UPDATE public_holidays SET status = :s WHERE holiday_date = :d')->execute(['s' => $action === 'remove' ? 'removed' : 'active', 'd' => $date]);
                    $label = $row['name'];
                    $result = ['success' => true, 'message' => $action === 'remove' ? 'Holiday removed.' : 'Holiday restored.'];
                }

                auditLog($pdo, 'holiday.' . ($action === 'add' ? 'added' : $action . 'd'), 'success', ['target_type' => 'holiday', 'target_id' => $date, 'target_label' => $label]);
            });
        } catch (Throwable $exception) {
            error_log('IAIMS holiday change failed: ' . $exception->getMessage());
            $result = ['success' => false, 'message' => 'Could not save the change.'];
        }
    }

    setFlash($result['success'] ? 'success' : 'danger', $result['message']);
    redirect('holidays&year=' . (isset($date) && $valid ? substr($date, 0, 4) : $year));
}

$statement = $pdo->prepare('SELECT * FROM public_holidays WHERE holiday_date BETWEEN :a AND :b ORDER BY holiday_date');
$statement->execute(['a' => $year . '-01-01', 'b' => $year . '-12-31']);
$rows = $statement->fetchAll();

staffPageStart('Public holidays', 'holidays');
?>
<?= renderFlash() ?>
<div class="profile-heading mb-4">
    <h1 class="h2 fw-bold mb-2">Public holidays</h1>
    <p class="text-secondary mb-0">Weekends and these days are not working days, so they are skipped in attendance and weekly logs. Dates that move each year (Good Friday, Easter Monday, Eid) and any gazetted extra days must be added by hand.
        When a holiday falls on a Sunday, add the Monday too if it is gazetted.</p>
</div>

<div class="d-flex flex-wrap gap-2 align-items-center mb-3">
    <a class="btn btn-sm btn-outline-secondary" href="<?= escapeHtml(urlWith('holidays', ['year' => $year - 1])) ?>"><i class="bi bi-chevron-left"></i></a>
    <strong><?= $year ?></strong>
    <a class="btn btn-sm btn-outline-secondary" href="<?= escapeHtml(urlWith('holidays', ['year' => $year + 1])) ?>"><i class="bi bi-chevron-right"></i></a>
    <form method="post" class="ms-auto" action="<?= escapeHtml(urlWith('holidays', ['year' => $year])) ?>">
        <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
        <button class="btn btn-sm btn-outline-secondary" name="action" value="seed_fixed" type="submit">Add the fixed-date holidays for <?= $year ?></button>
    </form>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <section class="card profile-card"><div class="table-responsive"><table class="table align-middle mb-0">
            <thead><tr><th>Date</th><th>Name</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php if (!$rows): ?><tr><td colspan="4" class="text-secondary text-center py-4">No holidays for <?= $year ?> yet.</td></tr><?php endif; ?>
            <?php foreach ($rows as $row): ?>
                <tr class="<?= $row['status'] === 'removed' ? 'text-secondary' : '' ?>">
                    <td class="text-nowrap"><?= escapeHtml(date('D j M', strtotime($row['holiday_date']))) ?></td>
                    <td><?= escapeHtml($row['name']) ?></td>
                    <td><span class="badge text-bg-<?= $row['status'] === 'active' ? 'success' : 'secondary' ?>"><?= escapeHtml(ucfirst($row['status'])) ?></span></td>
                    <td class="text-end">
                        <form method="post" action="<?= escapeHtml(urlWith('holidays', ['year' => $year])) ?>">
                            <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                            <input type="hidden" name="date" value="<?= escapeHtml($row['holiday_date']) ?>">
                            <button class="btn btn-outline-secondary btn-sm" name="action" value="<?= $row['status'] === 'active' ? 'remove' : 'restore' ?>" type="submit"><?= $row['status'] === 'active' ? 'Remove' : 'Restore' ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div></section>
    </div>
    <div class="col-lg-4">
        <section class="card profile-card"><div class="card-body">
            <h2 class="h6 fw-semibold mb-3">Add a holiday</h2>
            <form method="post" action="<?= escapeHtml(urlWith('holidays', ['year' => $year])) ?>">
                <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                <input type="hidden" name="action" value="add">
                <label class="form-label small" for="date">Date</label>
                <input class="form-control mb-3" type="date" id="date" name="date" required>
                <label class="form-label small" for="name">Name</label>
                <input class="form-control mb-3" id="name" name="name" maxlength="100" required placeholder="e.g. Good Friday">
                <button class="btn btn-profile-save" type="submit">Add</button>
            </form>
        </div></section>
    </div>
</div>
<?php staffPageEnd();
