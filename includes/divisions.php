<?php
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/audit.php';

function createDivision(PDO $pdo, int $departmentId, string $name, int $capacity): array
{
    $name = trim(preg_replace('/\s+/', ' ', $name));
    if ($name === '') return ['success' => false, 'message' => 'Division name is required.'];
    if ($capacity < 1 || $capacity > 500) return ['success' => false, 'message' => 'Capacity must be between 1 and 500.'];

    try {
        auditedTransaction($pdo, function (PDO $pdo) use ($departmentId, $name, $capacity) {
            $pdo->prepare(
                'INSERT INTO divisions (department_id, name, capacity, is_active, created_at)
                 VALUES (:department_id, :name, :capacity, 1, :now)'
            )->execute([
                'department_id' => $departmentId,
                'name' => $name,
                'capacity' => $capacity,
                'now' => date('Y-m-d H:i:s')
            ]);

            auditLog($pdo, 'division.created', 'success', [
                'target_type' => 'division',
                'target_id' => (string) $pdo->lastInsertId(),
                'target_label' => $name,
                'details' => ['capacity' => $capacity],
            ]);
        });
    } catch (Throwable $e) {
        error_log('IAIMS division create error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Could not add the division.'];
    }
    return ['success' => true, 'message' => "Division \"{$name}\" added successfully."];
}

// Helper to get divisions and calculate how many spaces are left
function getDepartmentDivisions(PDO $pdo, int $departmentId): array
{
    $stmt = $pdo->prepare("
        SELECT d.*, 
        (SELECT COUNT(*) FROM applications a WHERE a.division_id = d.division_id AND a.status IN ('submitted', 'under_review', 'waitlisted', 'accepted')) as in_use
        FROM divisions d 
        WHERE d.department_id = ? 
        ORDER BY d.name
    ");
    $stmt->execute([$departmentId]);
    
    $divisions = $stmt->fetchAll();
    foreach ($divisions as &$div) {
        $div['spaces_left'] = max(0, (int)$div['capacity'] - (int)$div['in_use']);
    }
    return $divisions;
}
function deleteDivision(PDO $pdo, int $departmentId, int $divisionId): array
{
    // Check if there are active applications in this division
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM applications WHERE division_id = ? AND status IN ('submitted', 'under_review', 'waitlisted', 'accepted')");
    $stmt->execute([$divisionId]);
    if ((int)$stmt->fetchColumn() > 0) {
        return ['success' => false, 'message' => 'Cannot remove division. There are active students assigned to it.'];
    }

    $stmt = $pdo->prepare("DELETE FROM divisions WHERE division_id = ? AND department_id = ?");
    $stmt->execute([$divisionId, $departmentId]);
    
    return ['success' => true, 'message' => 'Division removed successfully.'];
}