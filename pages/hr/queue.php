<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/review.php';

$department = requireHrAccess($pdo);
$actor = hrActor($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
        setFlash('danger', 'Your session has expired. Please refresh the page and try again.');
        redirect('hr-queue');
    }

    $result = startNextReview($pdo, $actor);

    if ($result['success']) {
        setFlash('success', $result['message']);
        redirect('hr-application&id=' . $result['application_id']);
    }

    setFlash(!empty($result['empty']) ? 'info' : 'danger', $result['message']);
    redirect('hr-queue');
}

$status = is_string($_GET['status'] ?? null) ? $_GET['status'] : 'submitted';
$activeChip = $status;
if ($status === 'all') {
    $status = '';
}

$perPage = 25;
$page = max(1, (int) ($_GET['p'] ?? 1));

$counts = departmentQueueCounts($pdo, $department['department_id']);
$list = listDepartmentApplications($pdo, $department['department_id'], $status, $page, $perPage);
$settings = getDepartmentSettings($pdo, $department['department_id']);
$open = countOpenReviews($pdo, $actor['user_id'], $department['department_id']);
$totalPages = max(1, (int) ceil($list['total'] / $perPage));

$chips = [
    ['submitted', 'Waiting', $counts['submitted'] ?? 0],
    ['under_review', 'Under review', $counts['under_review'] ?? 0],
    ['waitlisted', 'Waitlist', $counts['waitlisted'] ?? 0],
    ['accepted', 'Accepted', $counts['accepted'] ?? 0],
    ['rejected', 'Rejected', $counts['rejected'] ?? 0],
    ['all', 'All', array_sum($counts)],
];

staffPageStart('Applications', 'applications');
?>
<?= renderFlash() ?>

<div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-3 mb-4">
    <div>
        <h1 class="h3 fw-bold mb-1">Applications</h1>
        <div class="text-secondary small"><?= escapeHtml($department['department_name']) ?> · <?= (int) $open ?> open review(s)</div>
    </div>
    <form method="post" action="<?= escapeHtml(urlWith('hr-queue')) ?>">
        <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
        <button type="submit" class="btn btn-profile-save"><i class="bi bi-play-circle me-2" aria-hidden="true"></i>Review next</button>
    </form>
</div>

<div class="d-flex flex-wrap gap-2 mb-3">
    <?php foreach ($chips as [$key, $label, $count]): ?>
        <a class="btn btn-sm <?= $activeChip === $key ? 'btn-dark' : 'btn-outline-secondary' ?>"
           href="<?= escapeHtml(urlWith('hr-queue', ['status' => $key])) ?>">
            <?= escapeHtml($label) ?> <span class="badge text-bg-light"><?= (int) $count ?></span>
        </a>
    <?php endforeach; ?>
</div>

<section class="card profile-card">
    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Student</th>
                    <th>Institution / Course</th>
                    <th>Submitted</th>
                    <th>Status</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($list['rows'] as $row): ?>
                    <tr>
                        <td><?= (int) $row['queue_no'] ?></td>
                        <td>
                            <div class="fw-semibold"><?= escapeHtml($row['student_name']) ?></div>
                            <div class="small text-secondary"><?= escapeHtml($row['student_email']) ?></div>
                        </td>
                        <td>
                            <div><?= escapeHtml($row['institution']) ?></div>
                            <div class="small text-secondary"><?= escapeHtml($row['course_name']) ?></div>
                        </td>
                        <td class="small"><?= escapeHtml(formatWhen($row['submitted_at'])) ?></td>
                        <td><?= statusBadge($row['status']) ?></td>
                        <td class="text-end">
                            <a class="btn btn-sm btn-outline-secondary"
                               href="<?= escapeHtml(urlWith('hr-application', ['id' => $row['application_id']])) ?>">Open</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$list['rows']): ?>
                    <tr><td colspan="6" class="text-center text-secondary py-4">No applications here.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<?php if ($totalPages > 1): ?>
    <nav class="d-flex justify-content-between mt-3" aria-label="Pages">
        <?php if ($page > 1): ?>
            <a class="btn btn-sm btn-outline-secondary" href="<?= escapeHtml(urlWith('hr-queue', ['status' => $activeChip, 'p' => $page - 1])) ?>">Previous</a>
        <?php else: ?><span></span><?php endif; ?>
        <span class="small text-secondary align-self-center">Page <?= $page ?> of <?= $totalPages ?></span>
        <?php if ($page < $totalPages): ?>
            <a class="btn btn-sm btn-outline-secondary" href="<?= escapeHtml(urlWith('hr-queue', ['status' => $activeChip, 'p' => $page + 1])) ?>">Next</a>
        <?php else: ?><span></span><?php endif; ?>
    </nav>
<?php endif; ?>

<?php staffPageEnd(['admin-users.js']); ?>