<?php

require_once __DIR__ . '/helpers.php';

// The recommendation letter as a printable page. It prints only what is in the letter's snapshot,
// so a released letter never changes. "Save as PDF" is the browser's print dialog (?print=1 opens it).

function letterVerifyUrl(string $code): string
{
    return APP_URL . '/?page=verify-letter&code=' . rawurlencode($code);
}

function renderLetterPage(array $letter, bool $draft = false, bool $autoPrint = false): void
{
    $s = json_decode((string) $letter['snapshot'], true) ?: [];
    $date = static fn (string $value): string => $value !== '' ? date('j F Y', strtotime($value)) : '';
    $issued = $letter['released_at'] !== '1970-01-01 00:00:00' ? $letter['released_at'] : date('Y-m-d');
    $weeks = (int) round(((int) ($s['working_days'] ?? 0)) / 5);
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Recommendation letter <?= escapeHtml($letter['reference']) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="<?= escapeHtml(BASE_URL) ?>/assets/css/attachment.css" rel="stylesheet">
</head>
<body class="bg-body-secondary">
    <div class="container no-print pt-3 text-center">
        <button class="btn btn-primary btn-sm" onclick="window.print()">Print / save as PDF</button>
        <span class="small text-secondary ms-2">In the print dialog choose "Save as PDF" as the destination.</span>
    </div>

    <article class="letter-page position-relative">
        <?php if ($draft): ?><div class="letter-draft-mark no-print">DRAFT</div><?php endif; ?>

        <div class="text-center mb-4">
            <img src="<?= escapeHtml(BASE_URL) ?>/assets/img/coat-of-arms.png" alt="" height="80" class="mb-2">
            <div class="fw-bold">REPUBLIC OF KENYA</div>
            <div class="text-uppercase"><?= escapeHtml($s['ministry_name'] ?? '') ?></div>
            <div><?= escapeHtml($s['department_name'] ?? '') ?></div>
        </div>

        <table class="letter-meta mb-4">
            <tr><td>Ref:</td><td><?= escapeHtml($letter['reference']) ?></td></tr>
            <tr><td>Date:</td><td><?= escapeHtml($date($issued)) ?></td></tr>
        </table>

        <p class="fw-bold">TO WHOM IT MAY CONCERN</p>
        <h1 class="fw-bold text-uppercase mb-3">Re: Industrial attachment recommendation &ndash; <?= escapeHtml($s['student_name'] ?? '') ?></h1>

        <p>This is to confirm that <strong><?= escapeHtml($s['student_name'] ?? '') ?></strong>, a student of <?= escapeHtml($s['institution'] ?? '') ?>
            pursuing a <?= escapeHtml($s['academic_qualification'] ?? '') ?> in <?= escapeHtml($s['course_name'] ?? '') ?>, undertook an industrial attachment
            with the <?= escapeHtml($s['department_name'] ?? '') ?>, <?= escapeHtml($s['ministry_name'] ?? '') ?>, from
            <?= escapeHtml($date((string) ($s['start_date'] ?? ''))) ?> to <?= escapeHtml($date((string) ($s['end_date'] ?? ''))) ?>
            (<?= (int) ($s['working_days'] ?? 0) ?> working days, about <?= $weeks ?> weeks).</p>

        <p>During the attachment the student's attendance was <strong><?= $s['attendance_percent'] === null ? 'not recorded' : (int) $s['attendance_percent'] . '%' ?></strong>
            (<?= (int) ($s['present'] ?? 0) ?> present, <?= (int) ($s['late'] ?? 0) ?> late, <?= (int) ($s['absent'] ?? 0) ?> absent,
            <?= (int) ($s['excused'] ?? 0) ?> excused). <?= (int) ($s['logs_approved'] ?? 0) ?> of <?= (int) ($s['logs_total'] ?? 0) ?> weekly logs were approved by the supervisor<?= !empty($s['average_rating']) ? ', with an average rating of ' . escapeHtml((string) $s['average_rating']) . ' out of 5' : '' ?>.
            The student has been cleared by the supervisor.</p>

        <?php if (trim((string) $letter['remarks']) !== ''): ?>
            <p><?= nl2br(escapeHtml($letter['remarks'])) ?></p>
        <?php endif; ?>

        <p>We recommend <?= escapeHtml($s['student_name'] ?? '') ?> for any opportunity for which they may apply.</p>

        <div class="mt-5">
            <div style="height: 3rem"></div>
            <div class="fw-bold"><?= escapeHtml($s['supervisor_name'] ?? '') ?></div>
            <div>Attachment Supervisor, <?= escapeHtml($s['department_name'] ?? '') ?></div>
        </div>

        <div class="letter-verify">
            To confirm this letter is genuine, enter code <strong><?= escapeHtml($letter['verification_code']) ?></strong> at
            <?= escapeHtml(letterVerifyUrl($letter['verification_code'])) ?>
        </div>
    </article>

    <?php if ($autoPrint): ?><script>window.addEventListener('load', () => window.print());</script><?php endif; ?>
</body>
</html>
    <?php
}
