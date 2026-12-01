<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/attachment.php';
require_once __DIR__ . '/../../includes/letter_view.php';

requireRole('STUDENT');

$userId = (string) $_SESSION['user_id'];
$placement = getStudentPlacement($pdo, $userId);
$letter = $placement && ctype_digit((string) ($_GET['id'] ?? '')) ? getLetterById($pdo, (int) $_GET['id']) : null;

// Only the student's own, released letter. Anything else looks like it does not exist.
if (!$letter || (int) $letter['placement_id'] !== (int) $placement['placement_id'] || $letter['status'] !== 'released') {
    auditLogSafe($pdo, 'letter.access_denied', 'denied', ['target_type' => 'letter', 'target_id' => (string) ($_GET['id'] ?? '')]);
    http_response_code(404);
    exit('Letter not found.');
}

auditLogSafe($pdo, 'letter.viewed', 'success', [
    'target_type' => 'letter', 'target_id' => (string) $letter['letter_id'], 'target_label' => $placement['student_name'],
    'details' => ['print' => !empty($_GET['print'])],
]);

header('Cache-Control: private, no-store');
renderLetterPage($letter, false, !empty($_GET['print']));
