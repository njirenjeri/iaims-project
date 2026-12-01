<?php

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/attachment.php';

// Public: anyone holding a letter can check it is genuine. Shows only what is printed on the letter.

$code = is_string($_GET['code'] ?? null) ? strtoupper(trim($_GET['code'])) : '';
$found = null;
$checked = false;

if ($code !== '') {
    $checked = true;

    if (preg_match('/^[A-Z0-9]{4}-[A-Z0-9]{4}$/', $code)) {
        $statement = $pdo->prepare("SELECT * FROM recommendation_letters WHERE verification_code = :code AND status IN ('released', 'superseded') LIMIT 1");
        $statement->execute(['code' => $code]);
        $found = $statement->fetch() ?: null;
    }

    auditLogSafe($pdo, 'letter.verify_lookup', $found ? 'success' : 'failure', ['details' => ['found' => (bool) $found]]);
}

$s = $found ? (json_decode((string) $found['snapshot'], true) ?: []) : [];
require __DIR__ . '/../includes/auth_top.php';
?>
<h2 class="h5 fw-semibold text-center mb-3">Verify a recommendation letter</h2>

<form method="get" action="<?= escapeHtml(BASE_URL) ?>/" class="mb-3">
    <input type="hidden" name="page" value="verify-letter">
    <label class="form-label" for="code">Verification code</label>
    <input class="form-control mb-3" id="code" name="code" value="<?= escapeHtml($code) ?>" placeholder="ABCD-EFGH" maxlength="9" autocomplete="off">
    <button class="btn btn-primary w-100" type="submit">Check</button>
</form>

<?php if ($checked && !$found): ?>
    <div class="alert alert-danger small mb-0">No letter matches that code. Check it and try again.</div>
<?php elseif ($found): ?>
    <div class="alert alert-<?= $found['status'] === 'released' ? 'success' : 'warning' ?> small mb-0">
        <strong><?= $found['status'] === 'released' ? 'Genuine letter.' : 'This letter was replaced by a newer one. Ask the holder for the latest.' ?></strong><br>
        Reference <?= escapeHtml($found['reference']) ?><br>
        <?= escapeHtml($s['student_name'] ?? '') ?>, <?= escapeHtml($s['department_name'] ?? '') ?>, <?= escapeHtml($s['ministry_name'] ?? '') ?><br>
        <?= escapeHtml(date('j M Y', strtotime((string) ($s['start_date'] ?? 'now')))) ?> to <?= escapeHtml(date('j M Y', strtotime((string) ($s['end_date'] ?? 'now')))) ?><br>
        Released <?= escapeHtml(formatWhen($found['released_at'], 'j F Y')) ?>
    </div>
<?php endif; ?>

<p class="text-center small mt-3 mb-0"><a href="<?= escapeHtml(urlWith('login')) ?>">Back to sign in</a></p>
<?php require __DIR__ . '/../includes/auth_bottom.php'; ?>
