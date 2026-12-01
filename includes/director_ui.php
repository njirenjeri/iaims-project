<?php

require_once __DIR__ . '/director_stats.php';

// Small pieces of markup the oversight pages share.

// "82%" with a colour: green at or above $good, red below $bad, otherwise amber. '-' when unknown.
function percentCell(?int $percent, int $good = 90, int $bad = 75): string
{
    if ($percent === null) {
        return '<span class="text-secondary">&ndash;</span>';
    }

    $class = $percent >= $good ? 'success' : ($percent < $bad ? 'danger' : 'warning');

    return '<span class="badge text-bg-' . $class . '">' . $percent . '%</span>';
}

function dashIfNull($value, string $suffix = ''): string
{
    return $value === null ? '<span class="text-secondary">&ndash;</span>' : escapeHtml((string) $value) . $suffix;
}

function statCard(string $label, string $value, string $hint = '', string $icon = 'bi-bar-chart'): string
{
    return '<div class="col-6 col-xl-3"><div class="card border-0 shadow-sm h-100"><div class="card-body d-flex gap-3 align-items-center">'
        . '<i class="bi ' . escapeHtml($icon) . ' fs-3 text-secondary" aria-hidden="true"></i><div>'
        . '<div class="fs-4 fw-semibold lh-1">' . $value . '</div><div class="small fw-semibold">' . escapeHtml($label) . '</div>'
        . ($hint !== '' ? '<div class="small text-secondary">' . escapeHtml($hint) . '</div>' : '')
        . '</div></div></div></div>';
}