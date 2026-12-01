<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/oversight_ui.php';

$context = oversightContext($pdo);
$rows = directorCapacityRows($pdo, $context['selection']['ids']);

if (($_GET['export'] ?? '') === 'csv') {
    streamDirectorCsv($pdo, 'capacity-pipeline', ['Ministry', 'Department', 'Capacity', 'In use', 'Free', 'Utilisation %', 'Running now', 'Awaiting review', 'Under review', 'Waitlisted', 'Oldest waiting (days)', 'Accepting applications'],
        array_map(static fn (array $r): array => [$r['ministry'], $r['department'], $r['capacity'], $r['in_use'], $r['free'], $r['utilisation'] ?? '', $r['running'],
            $r['awaiting_review'], $r['in_review'], $r['waitlisted'], $r['oldest_days'] ?? '', $r['accepting'] ? 'Yes' : 'No'], $rows));
}

$totals = ['capacity' => 0, 'in_use' => 0, 'waitlisted' => 0, 'awaiting_review' => 0];
foreach ($rows as $row) {
    foreach (array_keys($totals) as $key) {
        $totals[$key] += $row[$key];
    }
}

staffPageStart('Capacity and pipeline', 'dircapacity');
?>
<div class="profile-heading mb-4">
    <?= scopeBanner($context['scope']) ?>
    <h1 class="h2 fw-bold mb-2">Capacity and pipeline</h1>
    <p class="text-secondary mb-0">How full each department is, and how long its queue has been waiting.</p>
</div>

<?= oversightFilterBar('dir-capacity', $context, ['period' => false, 'csv' => true]) ?>

<section class="card profile-card">
    <?php if (!$rows): ?>
        <div class="text-center p-4 p-md-5"><h2 class="h6 fw-semibold">No departments</h2></div>
    <?php else: ?>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0">
        <thead><tr><th>Department</th><th class="text-end">Capacity</th><th style="min-width: 9rem">Used</th><th class="text-end">Running</th>
            <th class="text-end">Awaiting review</th><th class="text-end">Waitlist</th><th class="text-end">Oldest waiting</th><th>Applications</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $row): $full = $row['capacity'] > 0 && $row['in_use'] >= $row['capacity']; ?>
            <tr>
                <td><div class="fw-semibold"><?= escapeHtml($row['department']) ?></div><div class="small text-secondary"><?= escapeHtml($row['ministry']) ?></div></td>
                <td class="text-end"><?= $row['capacity'] ?: '<span class="text-secondary">Not set</span>' ?></td>
                <td>
                    <?php if ($row['capacity'] > 0): ?>
                        <div class="progress" style="height: 6px" role="progressbar" aria-label="Utilisation" aria-valuenow="<?= (int) $row['utilisation'] ?>" aria-valuemin="0" aria-valuemax="100">
                            <div class="progress-bar <?= $full ? 'bg-danger' : '' ?>" style="width: <?= min(100, (int) $row['utilisation']) ?>%"></div></div>
                        <div class="small text-secondary mt-1"><?= $row['in_use'] ?> of <?= $row['capacity'] ?><?= $full ? ' (full)' : '' ?></div>
                    <?php else: ?><span class="small text-secondary"><?= $row['in_use'] ?> in use</span><?php endif; ?>
                </td>
                <td class="text-end"><?= $row['running'] ?></td>
                <td class="text-end"><?= $row['awaiting_review'] ?></td>
                <td class="text-end"><?= $row['waitlisted'] ?><?= $full && $row['waitlisted'] > 0 ? ' <i class="bi bi-exclamation-triangle text-warning" title="Full with a waitlist"></i>' : '' ?></td>
                <td class="text-end"><?= $row['oldest_days'] === null ? '<span class="text-secondary">&ndash;</span>' : $row['oldest_days'] . ' d' ?>
                    <?= $row['oldest_days'] !== null && $row['oldest_days'] > 14 ? '<i class="bi bi-exclamation-triangle text-danger" title="Waiting over 14 days"></i>' : '' ?></td>
                <td><?= $row['accepting'] ? '<span class="badge text-bg-success">Open</span>' : '<span class="badge text-bg-secondary">Paused</span>' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr class="fw-semibold"><td>Total</td><td class="text-end"><?= $totals['capacity'] ?></td><td><?= $totals['in_use'] ?> in use</td><td></td>
            <td class="text-end"><?= $totals['awaiting_review'] ?></td><td class="text-end"><?= $totals['waitlisted'] ?></td><td></td><td></td></tr></tfoot>
    </table></div>
    <?php endif; ?>
</section>
<?php staffPageEnd();
