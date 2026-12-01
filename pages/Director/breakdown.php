<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/oversight_ui.php';

$context = oversightContext($pdo);
$groups = [
    'Applications and offers' => ['application_outcomes', 'offer_responses', 'weeks_requested', 'placement_outcomes', 'by_unit_applications'],
    'Progress on attachment' => ['attendance_mix', 'log_mix', 'supervisor_load', 'by_unit_attendance'],
    'Who the students are' => ['qualification', 'gender', 'institutions', 'courses', 'counties'],
];
$charts = buildCharts($pdo, array_merge(...array_values($groups)), $context['chart']);
exportChartIfAsked($pdo, $charts);
$query = oversightQuery($context);

staffPageStart('Breakdowns', 'dirbreakdown');
?>
<div class="profile-heading mb-3">
    <?= scopeBanner($context['scope']) ?>
    <h1 class="h2 fw-bold mb-2">Breakdowns</h1>
    <p class="text-secondary mb-0">How applications, attachments and students divide up. Comparison shows two charts side by side, or two bars per label.</p>
</div>

<?= oversightFilterBar('dir-breakdown', $context, ['compare' => true]) ?>
<?= oversightSummaryLine($context) ?>

<?php foreach ($groups as $heading => $keys): $shown = array_filter($keys, static fn (string $k): bool => isset($charts[$k])); ?>
    <?php if ($shown): ?>
        <h2 class="h5 fw-semibold mt-4 mb-3"><?= escapeHtml($heading) ?></h2>
        <div class="row g-4">
            <?php foreach ($shown as $key): ?><?= renderChartCard($charts[$key], $query, 'dir-breakdown') ?><?php endforeach; ?>
        </div>
    <?php endif; ?>
<?php endforeach; ?>
<?php staffPageEnd([CHARTJS_SRC, 'oversight-charts.js']);
