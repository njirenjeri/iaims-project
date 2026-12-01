<?php

require_once __DIR__ . '/director_ui.php';
require_once __DIR__ . '/oversight_charts.php';

const CHARTJS_SRC = 'https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js';

// "Viewing: Department, State Department for Roads" line under the page title.
function scopeBanner(array $scope): string
{
    $names = ['system' => 'All ministries', 'ministry' => 'Ministry', 'department' => 'Department'];

    return '<p class="text-uppercase text-primary fw-semibold small mb-2">' . escapeHtml($scope['level'] === 'system' ? 'System oversight' : $names[$scope['level']] . ': ' . $scope['name']) . '</p>';
}

/**
 * The filters as a GET form: period (or custom dates), ministry and department within the user's scope, and
 * (when $withCompare) what to compare against. Options: period, compare, csv (an Export button), units (ministry
 * and department pickers).
 */
function oversightFilterBar(string $route, array $context, array $options = []): string
{
    $options += ['period' => true, 'compare' => false, 'csv' => false, 'units' => true];
    $scope = $context['scope'];
    $units = $context['units'];
    $selection = $context['selection'];
    $range = $context['range'];
    $compare = is_string($_GET['compare'] ?? null) ? $_GET['compare'] : 'none';
    $select = static fn (string $id, string $name, string $label, string $inner, bool $submit = true): string =>
        '<div><label class="form-label small mb-1" for="' . $id . '">' . $label . '</label><select class="form-select form-select-sm" id="' . $id . '" name="' . $name . '"'
        . ($submit ? ' onchange="this.form.submit()"' : '') . '>' . $inner . '</select></div>';

    $html = '<form method="get" action="' . escapeHtml(BASE_URL) . '/" class="oversight-filters d-flex flex-wrap gap-2 align-items-end mb-4"><input type="hidden" name="page" value="' . escapeHtml($route) . '">';

    if ($options['period']) {
        $inner = '';
        foreach (OVERSIGHT_PRESETS as $days => $label) {
            $inner .= '<option value="' . $days . '"' . ($range['preset'] === $days ? ' selected' : '') . '>' . escapeHtml($label) . '</option>';
        }
        $inner .= $range['preset'] === -1 ? '<option value="" selected>Custom range</option>' : '';
        $html .= $select('period', 'period', 'Period', $inner);
        $html .= '<div><label class="form-label small mb-1" for="from">From</label><input class="form-control form-control-sm" type="date" id="from" name="from" value="' . ($range['preset'] === -1 ? escapeHtml($range['from']) : '') . '"></div>'
            . '<div><label class="form-label small mb-1" for="to">To</label><input class="form-control form-control-sm" type="date" id="to" name="to" value="' . ($range['preset'] === -1 ? escapeHtml($range['to']) : '') . '"></div>'
            . '<div><button class="btn btn-sm btn-outline-secondary" type="submit">Apply</button></div>';
    }

    if ($options['units'] && $scope['level'] === 'system' && count($units['ministries']) > 1) {
        $inner = '<option value="0">All ministries</option>';
        foreach ($units['ministries'] as $id => $name) {
            $inner .= '<option value="' . $id . '"' . ($selection['ministry'] === $id ? ' selected' : '') . '>' . escapeHtml($name) . '</option>';
        }
        $html .= $select('ministry', 'ministry', 'Ministry', $inner);
    }

    if ($options['units'] && $scope['level'] !== 'department' && count($units['departments']) > 1) {
        $inner = '<option value="0">All departments</option>';
        foreach ($units['departments'] as $d) {
            if ($selection['ministry'] > 0 && $d['ministry_id'] !== $selection['ministry']) {
                continue;
            }
            $inner .= '<option value="' . $d['id'] . '"' . ($selection['department'] === $d['id'] ? ' selected' : '') . '>' . escapeHtml($d['name']) . '</option>';
        }
        $html .= $select('department', 'department', 'Department', $inner);
    }

    if ($options['compare']) {
        $inner = '<option value="none">No comparison</option>'
            . '<option value="previous"' . ($compare === 'previous' ? ' selected' : '') . ($range['all'] ? ' disabled' : '') . '>Previous period</option>';
        $others = '';

        if ($scope['level'] !== 'department') {
            foreach ($units['departments'] as $d) {
                if ([$d['id']] !== $selection['ids']) {
                    $others .= '<option value="dept:' . $d['id'] . '"' . ($compare === 'dept:' . $d['id'] ? ' selected' : '') . '>' . escapeHtml($d['name']) . '</option>';
                }
            }
        }
        $inner .= $others !== '' ? '<optgroup label="Another department">' . $others . '</optgroup>' : '';

        $ministries = '';
        foreach ($units['ministries'] as $id => $name) {
            if ($selection['ministry'] !== $id) {
                $ministries .= '<option value="min:' . $id . '"' . ($compare === 'min:' . $id ? ' selected' : '') . '>' . escapeHtml($name) . '</option>';
            }
        }
        $inner .= $ministries !== '' ? '<optgroup label="Another ministry">' . $ministries . '</optgroup>' : '';
        $html .= $select('compare', 'compare', 'Compare with', $inner);
    }

    if ($options['csv']) {
        $html .= '<button class="btn btn-sm btn-outline-secondary ms-auto" type="submit" name="export" value="csv"><i class="bi bi-download me-1" aria-hidden="true"></i>Export CSV</button>';
    }

    return $html . '</form>';
}

// A sentence saying what is being shown and compared, so a chart is never ambiguous.
function oversightSummaryLine(array $context): string
{
    $effective = $context['effective'];
    $line = escapeHtml($context['selection']['label']) . ', ' . escapeHtml(rangeLabel($effective['from'], $effective['to']));
    $compare = $context['comparison'];

    if ($compare['mode'] === 'previous') {
        $line .= '. Compared with the previous period (' . escapeHtml(rangeLabel($compare['from'], $compare['to'])) . ')';
    } elseif ($compare['mode'] === 'unit') {
        $line .= '. Compared with ' . escapeHtml($compare['label']);
    }

    return '<p class="small text-secondary mb-3">' . $line . '.</p>';
}

// One chart in a card with a "table" toggle and a CSV link. $query keeps the page's filters for the export.
function renderChartCard(array $chart, array $query, string $route, string $width = 'col-lg-6'): string
{
    $export = escapeHtml(urlWith($route, $query + ['export' => 'csv', 'chart' => $chart['id']]));
    $json = escapeHtml(json_encode($chart, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    $tall = ($chart['type'] === 'bar' && count($chart['labels']) > 6) || ($chart['type'] === 'pie' && $chart['compare']);

    $html = '<div class="' . escapeHtml($width) . '"><section class="card profile-card h-100" aria-label="' . escapeHtml($chart['title']) . '"><div class="card-body">'
        . '<div class="d-flex justify-content-between align-items-start gap-2 mb-2"><h2 class="h6 fw-semibold mb-0">' . escapeHtml($chart['title']) . '</h2>';

    if (!$chart['empty']) {
        $html .= '<div class="btn-group btn-group-sm no-print"><button class="btn btn-outline-secondary" type="button" data-chart-table aria-pressed="false">Table</button>'
            . '<a class="btn btn-outline-secondary" href="' . $export . '" title="Download CSV"><i class="bi bi-download" aria-hidden="true"></i><span class="visually-hidden">Download CSV</span></a></div>';
    }

    $html .= '</div>';

    if ($chart['empty']) {
        return $html . '<p class="text-secondary small my-4 text-center">Nothing to show for this period.</p></div></section></div>';
    }

    return $html . '<div class="chart-box' . ($tall ? ' chart-tall' : '') . '"><canvas role="img" aria-label="' . escapeHtml($chart['title']) . '. Use the Table button for the numbers." data-chart="' . $json . '"></canvas></div>'
        . '<div class="chart-table table-responsive" hidden></div></div></section></div>';
}

// The headline numbers; with a comparison each card also shows the other side's value.
function renderKpiCards(array $kpis, ?array $other, array $comparison): string
{
    $html = '';

    foreach (OVERSIGHT_KPIS as $key => [$label, $unit, $higherBetter]) {
        $value = $kpis[$key];
        $hint = '';

        if ($other !== null) {
            $b = $other[$key];
            $name = $comparison['mode'] === 'previous' ? 'previous period' : $comparison['label'];
            $hint = 'vs ' . ($b === null ? 'no data' : $b . $unit) . ' (' . $name . ')';

            if ($value !== null && $b !== null && $value != $b) {
                $up = $value > $b;
                $good = $up === $higherBetter;
                $hint = '<span class="text-' . ($good ? 'success' : 'danger') . '"><i class="bi bi-arrow-' . ($up ? 'up' : 'down') . '-short" aria-hidden="true"></i>' . escapeHtml((string) abs($value - $b)) . escapeHtml($unit) . '</span> ' . escapeHtml($hint);
            } else {
                $hint = escapeHtml($hint);
            }
        }

        $html .= '<div class="col-6 col-xl-2"><div class="card border-0 shadow-sm h-100"><div class="card-body py-3">'
            . '<div class="fs-4 fw-semibold lh-1">' . ($value === null ? '<span class="text-secondary">&ndash;</span>' : escapeHtml((string) $value) . escapeHtml($unit)) . '</div>'
            . '<div class="small fw-semibold mt-1">' . escapeHtml($label) . '</div>'
            . ($hint !== '' ? '<div class="small text-secondary">' . $hint . '</div>' : '') . '</div></div></div>';
    }

    return $html;
}

// ?export=csv&chart=KEY: streams that chart's numbers (audited) and stops. Call before any output.
function exportChartIfAsked(PDO $pdo, array $charts): void
{
    if (($_GET['export'] ?? '') !== 'csv' || !is_string($_GET['chart'] ?? null) || !isset($charts[$_GET['chart']])) {
        return;
    }

    $chart = $charts[$_GET['chart']];
    $rows = [];

    foreach ($chart['labels'] as $i => $label) {
        $rows[] = array_merge([$label], array_map(static fn (array $d) => $d['data'][$i] ?? '', $chart['datasets']));
    }

    streamDirectorCsv($pdo, 'chart-' . $chart['id'], array_merge(['Label'], array_column($chart['datasets'], 'label')), $rows);
}