<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/oversight_ui.php';

$context = oversightContext($pdo);
$charts = buildCharts($pdo, ['applications', 'headcount', 'attendance', 'logs_on_time', 'decision_days'], $context['chart']);
exportChartIfAsked($pdo, $charts);
$query = oversightQuery($context);

staffPageStart('Trends', 'dirtrends');
?>
<div class="profile-heading mb-3">
    <?= scopeBanner($context['scope']) ?>
    <h1 class="h2 fw-bold mb-2">Trends over time</h1>
    <p class="text-secondary mb-0">Weekly for short periods, monthly for longer ones. Use "Compare with" to lay another period or unit over each line.</p>
</div>

<?= oversightFilterBar('dir-trends', $context, ['compare' => true]) ?>
<?= oversightSummaryLine($context) ?>

<div class="row g-4">
    <?php foreach ($charts as $chart): ?><?= renderChartCard($chart, $query, 'dir-trends') ?><?php endforeach; ?>
</div>
<?php staffPageEnd([CHARTJS_SRC, 'oversight-charts.js']);
