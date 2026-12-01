<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/oversight_ui.php';

$context = oversightContext($pdo);
$rows = directorAttachmentRows($pdo, $context['selection']['ids']);

if (($_GET['export'] ?? '') === 'csv') {
    streamDirectorCsv($pdo, 'attachment-performance', ['Ministry', 'Department', 'Attachees now', 'Attendance %', 'Students below ' . ATTENDANCE_REQUIRED_PERCENT . '%', 'Logs submitted', 'Logs on time %',
        'Logs approved', 'Logs awaiting review', 'Awaiting review over 7 days', 'Avg days to review', 'Clearance requested', 'Cleared', 'Letters released'],
        array_map(static fn (array $r): array => [$r['ministry'], $r['department'], $r['attachees'], $r['attendance'] ?? '', $r['below'], $r['logs_submitted'], $r['on_time'] ?? '',
            $r['logs_approved'], $r['logs_waiting'], $r['logs_overdue_review'], $r['review_days'] ?? '', $r['clearance_requested'], $r['cleared'], $r['letters']], $rows));
}

staffPageStart('Attachment performance', 'dirattachment');
?>
<div class="profile-heading mb-4">
    <?= scopeBanner($context['scope']) ?>
    <h1 class="h2 fw-bold mb-2">Attachment performance</h1>
    <p class="text-secondary mb-0">Attendance, weekly logs and clearance for placements that have started. "Below" counts students under <?= (int) ATTENDANCE_REQUIRED_PERCENT ?>% with at least 5 days marked.</p>
</div>

<?= oversightFilterBar('dir-attachment', $context, ['period' => false, 'csv' => true]) ?>

<section class="card profile-card">
    <?php if (!$rows): ?>
        <div class="text-center p-4 p-md-5"><h2 class="h6 fw-semibold">No attachment activity yet</h2><p class="text-secondary small mb-0">Figures appear once placements start.</p></div>
    <?php else: ?>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0">
        <thead><tr><th>Department</th><th class="text-end">Attachees</th><th>Attendance</th><th class="text-end">Below</th>
            <th>Logs on time</th><th class="text-end">Awaiting review</th><th class="text-end">Avg review</th><th class="text-end">Clearance</th><th class="text-end">Letters</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $row): ?>
            <tr>
                <td><div class="fw-semibold"><?= escapeHtml($row['department']) ?></div><div class="small text-secondary"><?= escapeHtml($row['ministry']) ?></div></td>
                <td class="text-end"><?= $row['attachees'] ?></td>
                <td><?= percentCell($row['attendance'], ATTENDANCE_REQUIRED_PERCENT, ATTENDANCE_REQUIRED_PERCENT - 10) ?></td>
                <td class="text-end"><?= $row['below'] > 0 ? '<span class="text-danger fw-semibold">' . $row['below'] . '</span>' : '0' ?></td>
                <td><?= percentCell($row['on_time'], 90, 70) ?> <span class="small text-secondary"><?= $row['logs_submitted'] ?> logs</span></td>
                <td class="text-end"><?= $row['logs_waiting'] ?><?= $row['logs_overdue_review'] > 0 ? ' <span class="badge text-bg-danger" title="Waiting over 7 days">' . $row['logs_overdue_review'] . ' overdue</span>' : '' ?></td>
                <td class="text-end"><?= dashIfNull($row['review_days'], ' d') ?></td>
                <td class="text-end small"><?= $row['clearance_requested'] ?> asked, <?= $row['cleared'] ?> cleared</td>
                <td class="text-end"><?= $row['letters'] ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>
<?php staffPageEnd();
