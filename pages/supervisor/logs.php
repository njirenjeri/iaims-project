<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/supervision.php';

$supervisor = requireSupervisorAccess($pdo);
$statuses = ['submitted' => 'To review', 'returned' => 'Returned', 'approved' => 'Approved'];
$status = is_string($_GET['status'] ?? null) && isset($statuses[$_GET['status']]) ? $_GET['status'] : 'submitted';

$statement = $pdo->prepare(
    "SELECT l.log_id, l.week_start, l.status, l.is_late, l.submitted_at, l.rating, p.placement_id,
            COALESCE(NULLIF(TRIM(CONCAT(sp.first_name, ' ', sp.other_names)), ''), u.email) AS student_name
     FROM weekly_logs l
     INNER JOIN placements p ON p.placement_id = l.placement_id
     INNER JOIN users u ON u.user_id = p.user_id
     LEFT JOIN student_personal sp ON sp.user_id = p.user_id
     WHERE p.supervisor_user_id = :supervisor AND l.status = :status
     ORDER BY l.submitted_at ASC, l.log_id ASC LIMIT 200"
);
$statement->execute(['supervisor' => $supervisor['user_id'], 'status' => $status]);
$rows = $statement->fetchAll();

staffPageStart('Weekly logs', 'logs');
?>
<?= renderFlash() ?>
<div class="profile-heading mb-4 d-flex flex-column justify-content-center gap-1">
    <p class="text-uppercase text-primary fw-semibold small mb-2"><?= escapeHtml($supervisor['department_name']) ?></p>
    <h1 class="h2 fw-bold mb-2 text-capitalize">Weekly logs</h1>
    <p class="text-secondary mb-0">Oldest submission first.</p>
</div>
<div class="d-flex gap-2 mb-3">
    <?php foreach ($statuses as $key => $label): ?>
        <a class="btn btn-sm <?= $status === $key ? 'btn-primary' : 'btn-outline-secondary' ?>" href="<?= escapeHtml(urlWith('sup-logs', ['status' => $key])) ?>"><?= escapeHtml($label) ?></a>
    <?php endforeach; ?>
</div>
<section class="card profile-card">
    <?php if (!$rows): ?>
        <div class="text-center p-4 p-md-5"><h2 class="h6 fw-semibold">Nothing here</h2><p class="text-secondary small mb-0">No logs in this list.</p></div>
    <?php else: ?>
        <div class="table-responsive"><table class="table table-hover align-middle mb-0">
            <thead><tr><th>Student</th><th>Week of</th><th>Submitted</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td class="fw-semibold"><?= escapeHtml($row['student_name']) ?></td>
                    <td class="small"><?= escapeHtml(date('j M Y', strtotime($row['week_start']))) ?></td>
                    <td class="small"><?= escapeHtml(formatWhen($row['submitted_at'])) ?></td>
                    <td><?= logStatusBadge($row['status'], (bool) $row['is_late']) ?></td>
                    <td class="text-end"><a class="btn btn-outline-secondary btn-sm" href="<?= escapeHtml(urlWith('sup-log', ['id' => $row['log_id']])) ?>"><?= $row['status'] === 'submitted' ? 'Review' : 'View' ?></a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</section>
<?php staffPageEnd();
