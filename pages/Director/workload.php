<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/oversight_ui.php';

$context = oversightContext($pdo);
$period = ['label' => $context['range']['label']];
$supervisors = directorSupervisorRows($pdo, $context['selection']['ids']);
$officers = directorHrRows($pdo, $context['selection']['ids'], $context['effective']['from']);

if (($_GET['export'] ?? '') === 'csv') {
    $rows = [];
    foreach ($supervisors as $r) {
        $rows[] = ['Supervisor', $r['name'], $r['ministry'], $r['department'], $r['attachees'], $r['unmarked_days'], $r['logs_waiting'], $r['oldest_log_days'] ?? '', $r['clearance_waiting'], ''];
    }
    foreach ($officers as $r) {
        $rows[] = ['HR', $r['name'], $r['ministry'], $r['department'], $r['open_reviews'] . ' of ' . $r['max_open'], '', '', $r['oldest_open_days'] ?? '', '', $r['decisions']];
    }
    streamDirectorCsv($pdo, 'staff-workload', ['Role', 'Name', 'Ministry', 'Department', 'Attachees / open reviews', 'Unmarked days', 'Logs awaiting review', 'Oldest waiting (days)', 'Clearance waiting', 'Decisions in period'], $rows);
}

staffPageStart('Staff workload', 'dirworkload');
?>
<div class="profile-heading mb-4">
    <?= scopeBanner($context['scope']) ?>
    <h1 class="h2 fw-bold mb-2">Staff workload</h1>
    <p class="text-secondary mb-0">Who is carrying the most, and where work is waiting longest.</p>
</div>

<?= oversightFilterBar('dir-workload', $context, ['period' => true, 'csv' => true]) ?>

<h2 class="h5 fw-semibold mb-3">Supervisors</h2>
<section class="card profile-card mb-5">
    <?php if (!$supervisors): ?><div class="p-4 text-secondary small text-center">No supervisors.</div><?php else: ?>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0">
        <thead><tr><th>Supervisor</th><th class="text-end">Attachees</th><th class="text-end">Unmarked days</th><th class="text-end">Logs to review</th><th class="text-end">Oldest log</th><th class="text-end">Clearance</th></tr></thead>
        <tbody>
        <?php foreach ($supervisors as $r): ?>
            <tr>
                <td><div class="fw-semibold"><?= escapeHtml($r['name']) ?><?= $r['status'] !== 'active' ? ' <span class="badge text-bg-secondary">' . escapeHtml(ucfirst($r['status'])) . '</span>' : '' ?></div>
                    <div class="small text-secondary"><?= escapeHtml($r['department']) ?></div></td>
                <td class="text-end"><?= $r['attachees'] ?></td>
                <td class="text-end"><?= $r['unmarked_days'] > 0 ? '<span class="text-danger fw-semibold">' . $r['unmarked_days'] . '</span>' : '0' ?></td>
                <td class="text-end"><?= $r['logs_waiting'] ?></td>
                <td class="text-end"><?= $r['oldest_log_days'] === null ? '<span class="text-secondary">&ndash;</span>' : '<span class="' . ($r['oldest_log_days'] > 7 ? 'text-danger fw-semibold' : '') . '">' . $r['oldest_log_days'] . ' d</span>' ?></td>
                <td class="text-end"><?= $r['clearance_waiting'] ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<h2 class="h5 fw-semibold mb-3">HR officers <span class="small text-secondary fw-normal">(decisions: <?= escapeHtml(strtolower($period['label'])) ?>)</span></h2>
<section class="card profile-card">
    <?php if (!$officers): ?><div class="p-4 text-secondary small text-center">No HR officers.</div><?php else: ?>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0">
        <thead><tr><th>Officer</th><th>Open reviews</th><th class="text-end">Oldest open</th><th class="text-end">Decisions</th></tr></thead>
        <tbody>
        <?php foreach ($officers as $r): $atLimit = $r['open_reviews'] >= $r['max_open']; ?>
            <tr>
                <td><div class="fw-semibold"><?= escapeHtml($r['name']) ?><?= $r['status'] !== 'active' ? ' <span class="badge text-bg-secondary">' . escapeHtml(ucfirst($r['status'])) . '</span>' : '' ?></div>
                    <div class="small text-secondary"><?= escapeHtml($r['department']) ?></div></td>
                <td><span class="<?= $atLimit ? 'text-danger fw-semibold' : '' ?>"><?= $r['open_reviews'] ?> of <?= $r['max_open'] ?></span><?= $atLimit ? ' <span class="small text-secondary">at limit</span>' : '' ?></td>
                <td class="text-end"><?= $r['oldest_open_days'] === null ? '<span class="text-secondary">&ndash;</span>' : '<span class="' . ($r['oldest_open_days'] > 7 ? 'text-danger fw-semibold' : '') . '">' . $r['oldest_open_days'] . ' d</span>' ?></td>
                <td class="text-end"><?= $r['decisions'] ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>
<?php staffPageEnd();
