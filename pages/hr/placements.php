<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/placements.php';

$department = requireHrAccess($pdo);
$departmentId = (int) $department['department_id'];

$group = is_string($_GET['group'] ?? null) && isset(PLACEMENT_GROUPS[$_GET['group']]) ? $_GET['group'] : 'confirm';
$counts = placementGroupCounts($pdo, $departmentId);
$rows = listDepartmentPlacements($pdo, $departmentId, $group);

staffPageStart('Placements', 'placements');
?>
<?= renderFlash() ?>
<div class="profile-heading mb-4">
    <p class="text-uppercase text-primary fw-semibold small mb-2"><?= escapeHtml($department['ministry_name']) ?></p>
    <h1 class="h2 fw-bold mb-2">Placements</h1>
    <p class="text-secondary mb-0"><?= escapeHtml($department['department_name']) ?>: choose each student's supervisor and dates, send the offer, and follow the reply.</p>
</div>

<nav class="att-tabs" aria-label="Placement groups">
    <?php foreach (PLACEMENT_GROUPS as $key => [$label]): ?>
        <a class="<?= $group === $key ? 'active' : '' ?>" <?= $group === $key ? 'aria-current="page"' : '' ?> href="<?= escapeHtml(urlWith('hr-placements', ['group' => $key])) ?>">
            <?= escapeHtml($label) ?> <span class="badge text-bg-light border"><?= (int) $counts[$key] ?></span></a>
    <?php endforeach; ?>
</nav>

<section class="card profile-card">
    <?php if (!$rows): ?>
        <div class="text-center p-4 p-md-5"><h2 class="h6 fw-semibold">Nothing here</h2>
            <p class="text-secondary small mb-0"><?= $group === 'confirm' ? 'When a place is reserved for an accepted student it appears here.' : 'No placements in this group.' ?></p></div>
    <?php else: ?>
        <div class="table-responsive"><table class="table table-hover align-middle mb-0">
            <thead><tr><th>Student</th><th>Status</th><th>Dates</th><th>Supervisor</th><th>Reply due</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td><div class="fw-semibold"><?= escapeHtml($row['student_name']) ?></div><div class="small text-secondary"><?= escapeHtml($row['course_name']) ?>, <?= escapeHtml($row['institution']) ?></div></td>
                    <td><?= placementStatusBadge($row['status']) ?></td>
                    <td class="small text-nowrap"><?= $row['status'] === 'proposed' ? '<span class="text-secondary">Not set</span>' : escapeHtml(date('j M', strtotime($row['start_date']))) . ' to ' . escapeHtml(date('j M Y', strtotime($row['end_date']))) ?></td>
                    <td class="small"><?= $row['supervisor_user_id'] !== '' ? escapeHtml($row['supervisor_name']) : '<span class="text-secondary">Not assigned</span>' ?></td>
                    <td class="small text-nowrap"><?= $row['status'] === 'offered' ? escapeHtml(formatWhen($row['response_deadline'])) : '' ?></td>
                    <td class="text-end"><a class="btn btn-outline-secondary btn-sm" href="<?= escapeHtml(urlWith('hr-placement', ['id' => $row['placement_id']])) ?>"><?= $row['status'] === 'proposed' ? 'Confirm' : 'Open' ?></a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</section>
<?php staffPageEnd();