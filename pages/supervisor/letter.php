<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/supervision.php';
require_once __DIR__ . '/../../includes/letter_view.php';

$supervisor = requireSupervisorAccess($pdo);
$placementId = ctype_digit((string) ($_GET['id'] ?? '')) ? (int) $_GET['id'] : 0;
$placement = getSupervisorPlacement($pdo, $placementId, $supervisor['user_id']);

if ($placement === null) {
    http_response_code(404);
    exit('Attachee not found.');
}

$clearance = getClearance($pdo, $placementId);

if (!$clearance || $clearance['status'] !== 'cleared') {
    setFlash('warning', 'Clear the student before preparing a letter.');
    redirect('sup-attendee&id=' . $placementId . '&tab=clearance');
}

// A full-page preview of the draft, or of a released letter by ?view=<letter id>.
if (ctype_digit((string) ($_GET['view'] ?? ''))) {
    $letter = getLetterById($pdo, (int) $_GET['view']);

    if (!$letter || (int) $letter['placement_id'] !== $placementId) {
        http_response_code(404);
        exit('Letter not found.');
    }

    renderLetterPage($letter, $letter['status'] === 'draft');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';

    if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
        $result = ['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.'];
    } elseif ($action === 'save_draft') {
        $result = saveLetterDraft($pdo, $placement, $supervisor['user_id'], is_string($_POST['remarks'] ?? null) ? $_POST['remarks'] : '');
    } elseif ($action === 'release') {
        $result = releaseLetter($pdo, $placement, $supervisor['user_id']);
    } else {
        $result = ['success' => false, 'message' => 'Invalid request.'];
    }

    setFlash($result['success'] ? 'success' : 'danger', $result['message']);
    redirect('sup-letter&id=' . $placementId);
}

$draft = getLetter($pdo, $placementId, 'draft');
$letters = allLetters($pdo, $placementId);
$released = getLetter($pdo, $placementId, 'released');

staffPageStart('Recommendation letter', 'clearance');
?>
<a class="small link-gold text-decoration-none" href="<?= escapeHtml(urlWith('sup-attendee', ['id' => $placementId, 'tab' => 'clearance'])) ?>"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to <?= escapeHtml($placement['student_name']) ?></a>
<h1 class="h3 fw-bold my-4">Recommendation letter</h1>
<?= renderFlash() ?>

<div class="row g-4">
    <div class="col-lg-7">
        <section class="card profile-card"><div class="card-body">
            <p class="small text-secondary">The letter states the student's dates, attendance and log results from the records, and is signed in your name. Add your own remarks below.
                Once released it cannot change; a correction is a new letter that replaces it.</p>
            <form method="post" action="<?= escapeHtml(urlWith('sup-letter', ['id' => $placementId])) ?>">
                <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                <label class="form-label" for="remarks">Your remarks</label>
                <textarea class="form-control mb-3" id="remarks" name="remarks" rows="6" maxlength="1000"
                          placeholder="Describe the student's work, conduct and strengths."><?= escapeHtml($draft['remarks'] ?? '') ?></textarea>
                <button class="btn btn-outline-secondary" type="submit" name="action" value="save_draft">Save draft</button>
                <?php if ($draft): ?>
                    <a class="btn btn-outline-secondary" target="_blank" rel="noopener" href="<?= escapeHtml(urlWith('sup-letter', ['id' => $placementId, 'view' => $draft['letter_id']])) ?>">Preview</a>
                    <button class="btn btn-profile-save" type="submit" name="action" value="release" onclick="return confirm('Release this letter to the student? It cannot be changed afterwards.')">Release to student</button>
                <?php endif; ?>
            </form>
        </div></section>
    </div>
    <div class="col-lg-5">
        <section class="card profile-card"><div class="card-body">
            <h2 class="h6 fw-semibold mb-3">Letters for this student</h2>
            <?php if (!$letters): ?><p class="small text-secondary mb-0">None yet.</p><?php endif; ?>
            <?php foreach ($letters as $letter): ?>
                <div class="d-flex justify-content-between align-items-center border-bottom py-2 small">
                    <div><?= escapeHtml($letter['reference']) ?><div class="text-secondary"><?= escapeHtml($letter['verification_code']) ?></div></div>
                    <div class="text-end"><span class="badge text-bg-<?= ['draft' => 'warning', 'released' => 'success', 'superseded' => 'secondary'][$letter['status']] ?>"><?= escapeHtml(ucfirst($letter['status'])) ?></span>
                        <div><a target="_blank" rel="noopener" href="<?= escapeHtml(urlWith('sup-letter', ['id' => $placementId, 'view' => $letter['letter_id']])) ?>">View</a></div></div>
                </div>
            <?php endforeach; ?>
            <?php if ($released && $draft): ?><p class="small text-secondary mt-3 mb-0">Releasing this draft replaces the released letter.</p><?php endif; ?>
        </div></section>
    </div>
</div>
<?php staffPageEnd();
