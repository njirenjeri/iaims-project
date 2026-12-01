<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/supervision.php';

$supervisor = requireSupervisorAccess($pdo);

$statement = $pdo->prepare(
    "SELECT c.status, c.requested_at, c.decided_at, p.placement_id, p.end_date,
            COALESCE(NULLIF(TRIM(CONCAT(sp.first_name, ' ', sp.other_names)), ''), u.email) AS student_name,
            (SELECT status FROM recommendation_letters r WHERE r.placement_id = p.placement_id ORDER BY r.letter_id DESC LIMIT 1) AS letter_status
     FROM clearances c
     INNER JOIN placements p ON p.placement_id = c.placement_id
     INNER JOIN users u ON u.user_id = p.user_id
     LEFT JOIN student_personal sp ON sp.user_id = p.user_id
     WHERE p.supervisor_user_id = :supervisor
     ORDER BY FIELD(c.status, 'requested', 'cleared', 'returned'), c.requested_at"
);
$statement->execute(['supervisor' => $supervisor['user_id']]);
$rows = $statement->fetchAll();

staffPageStart('Clearance and letters', 'clearance');
?>
<?= renderFlash() ?>
<div class="profile-heading mb-4 d-flex flex-column justify-content-between gap-1">
    <p class="text-uppercase text-primary fw-semibold small mb-2"><?= escapeHtml($supervisor['department_name']) ?></p>
    <h1 class="h2 fw-bold mb-2 text-capitalize">Clearance & letters</h1>
    <!-- <p class="text-secondary mb-0">Students ask for clearance in their last week. Clear them, then prepare their recommendation letter.</p> -->
</div>
<section class="card profile-card">
    <?php if (!$rows): ?>
        <div class="text-center p-4 p-md-5"><h2 class="h6 fw-semibold">No requests yet</h2></div>
    <?php else: ?>
        <div class="table-responsive"><table class="table table-hover align-middle mb-0">
            <thead><tr><th>Student</th><th>Requested</th><th>Clearance</th><th>Letter</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td class="fw-semibold"><?= escapeHtml($row['student_name']) ?></td>
                    <td class="small"><?= escapeHtml(formatWhen($row['requested_at'])) ?></td>
                    <td><?= clearanceBadge($row['status']) ?></td>
                    <td class="small"><?= $row['status'] !== 'cleared' ? '' : escapeHtml(['released' => 'Released', 'draft' => 'Draft', 'superseded' => 'Released'][$row['letter_status'] ?? ''] ?? 'To prepare') ?></td>
                    <td class="text-end"><a class="btn btn-outline-secondary btn-sm" href="<?= escapeHtml(urlWith('sup-attendee', ['id' => $row['placement_id'], 'tab' => 'clearance'])) ?>">Open</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</section>
<?php staffPageEnd();
