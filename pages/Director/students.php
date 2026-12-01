<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/oversight_ui.php';

$scope = requireOversight($pdo);

// Names are for the department-level director only. Everyone else in the oversight family sees aggregates.
if (!$scope['can_see_names']) {
    auditLogSafe($pdo, 'students.access_denied', 'denied', ['target_type' => 'page', 'target_id' => 'dir-students']);
    http_response_code(403);
    exit('Student names are only available to a department director.');
}

$filter = is_string($_GET['filter'] ?? null) && isset(STUDENT_FILTERS[$_GET['filter']]) ? $_GET['filter'] : 'all';
$rows = departmentStudents($pdo, $scope['department_id'], $filter);

// Looking at named records is recorded, with how many were shown.
auditLogSafe($pdo, 'director.viewed_students', 'success', [
    'target_type' => 'department', 'target_id' => (string) $scope['department_id'], 'target_label' => $scope['name'],
    'details' => ['filter' => $filter, 'rows' => count($rows)],
]);

staffPageStart('Students', 'dirstudents');
?>
<div class="profile-heading mb-3">
    <?= scopeBanner($scope) ?>
    <h1 class="h2 fw-bold mb-2">Students</h1>
    <p class="text-secondary mb-0">Names are shown because you oversee this department. Each visit to this page is recorded in the audit log.</p>
</div>

<div class="d-flex flex-wrap gap-2 mb-3">
    <?php foreach (STUDENT_FILTERS as $key => $label): ?>
        <a class="btn btn-sm <?= $filter === $key ? 'btn-primary' : 'btn-outline-secondary' ?>" href="<?= escapeHtml(urlWith('dir-students', ['filter' => $key])) ?>"><?= escapeHtml($label) ?></a>
    <?php endforeach; ?>
</div>

<section class="card profile-card">
    <?php if (!$rows): ?>
        <div class="text-center p-4 p-md-5"><h2 class="h6 fw-semibold">No students match</h2></div>
    <?php else: ?>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0">
        <thead><tr><th>Student</th><th>Placement</th><th>Supervisor</th><th>Attendance</th><th>Logs</th><th>Clearance</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $row): ?>
            <tr>
                <td><div class="fw-semibold"><?= escapeHtml($row['student_name']) ?></div><div class="small text-secondary"><?= escapeHtml($row['course_name']) ?>, <?= escapeHtml($row['institution']) ?></div></td>
                <td class="small text-nowrap"><?= placementStatusBadge($row['status']) ?><div class="text-secondary"><?= escapeHtml(date('j M', strtotime($row['start_date']))) ?> to <?= escapeHtml(date('j M Y', strtotime($row['end_date']))) ?></div></td>
                <td class="small"><?= $row['supervisor_user_id'] !== '' ? escapeHtml($row['supervisor_name']) : '<span class="text-secondary">Not assigned</span>' ?></td>
                <td><?= percentCell($row['attendance'], ATTENDANCE_REQUIRED_PERCENT, ATTENDANCE_REQUIRED_PERCENT - 10) ?><?= $row['below'] ? ' <i class="bi bi-exclamation-triangle text-danger" title="Below the line"></i>' : '' ?></td>
                <td class="small"><?= (int) $row['logs_submitted'] ?> submitted<?= (int) $row['logs_waiting'] > 0 ? ', <span class="text-danger">' . (int) $row['logs_waiting'] . ' waiting</span>' : '' ?></td>
                <td><?= $row['clearance_status'] !== '' ? clearanceBadge($row['clearance_status']) : '<span class="text-secondary">&ndash;</span>' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>
<?php staffPageEnd();
