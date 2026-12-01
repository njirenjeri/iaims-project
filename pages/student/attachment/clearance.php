<?php
// Clearance tab: request clearance near the end, then see the supervisor's answer and the letter.
$opens = clearanceOpensOn($placement);
$isOpen = $schedule['today'] >= $opens;
$checks = clearanceChecks($placement, $schedule, $summary, $logs);
$allOk = !in_array(false, array_column($checks, 1), true);
$letter = $clearance && $clearance['status'] === 'cleared' ? getLetter($pdo, (int) $placement['placement_id'], 'released') : null;
?>
<div class="row g-4">
    <div class="col-lg-7">
        <section class="card profile-card <?= $clearance || $isOpen ? '' : 'att-dashed' ?>" aria-labelledby="clr-h">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start mb-2">
                    <h2 class="h5 mb-0" id="clr-h">Clearance</h2>
                    <?= $clearance ? clearanceBadge($clearance['status']) : '' ?>
                </div>

                <?php if (!$clearance && !$isOpen): ?>
                    <p class="text-secondary mb-0">Clearance opens on <strong><?= escapeHtml(date('l j F', strtotime($opens))) ?></strong>, a week before your last day.
                        You request it here, your supervisor responds here, and your recommendation letter appears here too.</p>
                <?php elseif ($clearance && $clearance['status'] === 'requested'): ?>
                    <p class="mb-0">Requested <?= escapeHtml(formatWhen($clearance['requested_at'])) ?>. Your supervisor will respond here.</p>
                <?php elseif ($clearance && $clearance['status'] === 'cleared'): ?>
                    <p class="mb-1">Cleared <?= escapeHtml(formatWhen($clearance['decided_at'], 'j F Y')) ?> by <?= escapeHtml($placement['supervisor_name']) ?>.</p>
                    <?php if ($clearance['response_note'] !== ''): ?><p class="small text-secondary mb-0"><?= escapeHtml($clearance['response_note']) ?></p><?php endif; ?>
                <?php else: ?>
                    <?php if ($clearance): ?>
                        <div class="alert alert-danger"><strong>Returned by your supervisor.</strong> <?= escapeHtml($clearance['response_note']) ?></div>
                    <?php endif; ?>
                    <p class="text-secondary">Before you request clearance:</p>
                    <ul class="list-group list-group-flush mb-3">
                        <?php foreach ($checks as [$label, $ok, $detail]): ?>
                            <li class="list-group-item d-flex gap-3 px-0">
                                <i class="bi <?= $ok ? 'bi-check-circle-fill text-success' : 'bi-x-circle-fill text-danger' ?>" aria-hidden="true"></i>
                                <span><?= escapeHtml($label) ?><br><span class="small text-secondary"><?= escapeHtml($detail) ?></span></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <form method="post" action="<?= escapeHtml(urlWith('attachment', ['tab' => 'clearance'])) ?>">
                        <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                        <input type="hidden" name="action" value="request_clearance">
                        <button class="btn btn-profile-save" type="submit" <?= $allOk && $placement['status'] === 'confirmed' ? '' : 'disabled' ?>>
                            <?= $clearance ? 'Request clearance again' : 'Request clearance' ?></button>
                    </form>
                <?php endif; ?>
            </div>
        </section>
    </div>

    <div class="col-lg-5">
        <section class="card profile-card" aria-labelledby="letter-h">
            <div class="card-body">
                <h2 class="h6 fw-semibold mb-3" id="letter-h">Recommendation letter</h2>
                <?php if ($letter): ?>
                    <p class="mb-1"><i class="bi bi-file-earmark-text me-2" aria-hidden="true"></i><?= escapeHtml($letter['reference']) ?></p>
                    <p class="small text-secondary">Released <?= escapeHtml(formatWhen($letter['released_at'], 'j F Y')) ?>. Verification code <strong><?= escapeHtml($letter['verification_code']) ?></strong>.</p>
                    <div class="d-flex flex-wrap gap-2">
                        <a class="btn btn-profile-save btn-sm" href="<?= escapeHtml(urlWith('attachment-letter', ['id' => $letter['letter_id']])) ?>" target="_blank" rel="noopener">View letter</a>
                        <a class="btn btn-outline-secondary btn-sm" href="<?= escapeHtml(urlWith('attachment-letter', ['id' => $letter['letter_id'], 'print' => 1])) ?>" target="_blank" rel="noopener">
                            <i class="bi bi-download me-1" aria-hidden="true"></i>Print / save as PDF</a>
                    </div>
                <?php elseif ($clearance && $clearance['status'] === 'cleared'): ?>
                    <p class="small text-secondary mb-0">Your supervisor is preparing your letter. It will appear here when it is released.</p>
                <?php else: ?>
                    <p class="small text-secondary mb-0">Your letter appears here after your supervisor clears you.</p>
                <?php endif; ?>
            </div>
        </section>
    </div>
</div>
