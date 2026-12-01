<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/directory.php';
require_once __DIR__ . '/../../includes/capacity.php';
require_once __DIR__ . '/../../includes/divisions.php'; // Include the division logic

$department = requireHrAccess($pdo);
$isAdmin = userHasRole('HR_ADMIN');
$actor = hrActor($pdo);
$departmentId = $department['department_id'];

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session has expired. Please refresh the page.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'create_division') {
            $result = createDivision($pdo, $departmentId, $_POST['division_name'] ?? '', (int)($_POST['division_capacity'] ?? 0));
            if ($result['success']) {
                setFlash('success', $result['message']);
            } else {
                setFlash('danger', $result['message']);
            }
            redirect('hr-capacity');
        } 
        elseif ($action === 'delete_division') {
            $result = deleteDivision($pdo, $departmentId, (int)($_POST['division_id'] ?? 0));
            setFlash($result['success'] ? 'success' : 'danger', $result['message']);
            redirect('hr-capacity');
        }
        elseif ($action === 'save_settings') {
            $result = saveDepartmentSettings($pdo, $actor, $_POST);
            if ($result['success']) {
                setFlash('success', $result['message']);
                redirect('hr-capacity');
            }
            $errors = $result['errors'];
        }
    }
}

// Fetch divisions and calculate the totals for the top boxes
$divisions = getDepartmentDivisions($pdo, $departmentId);
$totalCapacity = 0;
$totalInUse = 0;

foreach ($divisions as $d) {
    $totalCapacity += (int)$d['capacity'];
    $totalInUse += (int)$d['in_use'];
}
$totalFree = max(0, $totalCapacity - $totalInUse);

$queue = departmentQueueCounts($pdo, $departmentId);
$settings = getDepartmentSettings($pdo, $departmentId);

// Form defaults
$value = static fn (string $key) => (string) $settings[$key];
$accepting = (bool) $settings['accepting_applications'];

staffPageStart('Capacity and settings', 'capacity');
?>

<?= renderFlash() ?>
<?= $errors ? renderAlert('danger', implode(' ', $errors), 0) : '' ?>


<div class="profile-heading mb-4">
    <div>
        <p class="text-uppercase text-primary fw-semibold small mb-2"><?= escapeHtml($department['ministry_name']) ?></p>
        <h1 class="h2 fw-bold mb-2"><?= escapeHtml($department['department_name']) ?></h1>
        <p class="text-secondary mb-0">How many students the department can host at once, and how the queue behaves.</p>
    </div>
</div>
<!-- 1. SUMMARY CARDS -->
<div class="row g-3 mb-4">
    <?php foreach ([['Total Capacity', $totalCapacity], ['In use today', $totalInUse], ['Free Spaces', $totalFree], ['Waitlisted', $queue['waitlisted']]] as [$label, $number]): ?>
        <div class="col-6 col-lg-3">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="fs-4 fw-semibold lh-1"><?= (int) $number ?></div>
                    <div class="small text-secondary"><?= escapeHtml($label) ?></div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<!-- 2. DIVISIONS TABLE (Moved up) -->
<div class="row g-4 mb-4">
    <div class="col-lg-12">
        <section class="card profile-card">
            <div class="card-header profile-card-header">
                <span class="section-icon"><i class="bi bi-diagram-3"></i></span>
                <div><h2 class="h5 mb-1">Divisions & Capacity</h2></div>
            </div>
            <div class="card-body p-0">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Division</th>
                            <th>Capacity</th>
                            <th>Status</th>
                            <?php if ($isAdmin): ?><th class="text-end">Actions</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($divisions as $div): ?>
                            <?php $isFull = (int)$div['in_use'] >= (int)$div['capacity']; ?>
                            <tr>
                                <td class="fw-semibold"><?= escapeHtml($div['name']) ?></td>
                                <td><?= (int)$div['capacity'] ?> places (<?= (int)$div['in_use'] ?> used)</td>
                                <td>
                                    <?php if ($isFull): ?>
                                        <span class="badge bg-danger">Full</span>
                                    <?php elseif (!$div['is_active']): ?>
                                        <span class="badge bg-secondary">Manual Pause</span>
                                    <?php else: ?>
                                        <span class="badge bg-success">Active</span>
                                    <?php endif; ?>
                                </td>
                                <?php if ($isAdmin): ?>
                                <td class="text-end">
                                    <form method="post" class="d-inline" data-confirm="Are you sure you want to remove this division?">
                                        <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                                        <input type="hidden" name="action" value="delete_division">
                                        <input type="hidden" name="division_id" value="<?= (int)$div['division_id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Remove Division">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </form>
                                </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$divisions): ?>
                            <tr><td colspan="4" class="text-center py-3 text-muted">No divisions added yet.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            
            <?php if ($isAdmin): ?>
            <!-- 3. ADD DIVISION FORM -->
            <div class="card-footer bg-light p-3">
                <form method="post" class="d-flex flex-column flex-sm-row gap-2">
                    <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                    <input type="hidden" name="action" value="create_division">
                    <input type="text" class="form-control" name="division_name" placeholder="Division Name (e.g. ICT)" required>
                    <input type="number" class="form-control" style="max-width: 150px;" name="division_capacity" placeholder="Capacity" min="1" required>
                    <button type="submit" class="btn btn-primary text-nowrap">Add Division</button>
                </form>
            </div>
            <?php endif; ?>
        </section>
    </div>
</div>

<!-- 4. SETTINGS FORM (Capacity box removed) -->
<form method="post" action="<?= escapeHtml(urlWith('hr-capacity')) ?>" class="needs-validation" novalidate>
    <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
    <input type="hidden" name="action" value="save_settings">

    <section class="card profile-card mb-4" aria-labelledby="settings-heading">
        <div class="card-header profile-card-header">
            <span class="section-icon"><i class="bi bi-sliders" aria-hidden="true"></i></span>
            <div>
                <h2 class="h5 mb-1" id="settings-heading">Queue settings</h2>
                <p class="small text-secondary mb-0"><?= $isAdmin ? 'Changes are recorded in the audit log.' : 'Your HR admin changes these.' ?></p>
            </div>
        </div>
        <div class="card-body p-3 p-md-4">
            <fieldset <?= $isAdmin ? '' : 'disabled' ?>>
                <div class="row g-3">
                    <!-- REMOVED THE CAPACITY INPUT HERE -->
                    
                    <div class="col-md-6">
                        <label for="max_open_reviews" class="form-label">Open reviews per officer <span class="text-danger">*</span></label>
                        <input type="number" class="form-control" id="max_open_reviews" name="max_open_reviews" value="<?= escapeHtml($value('max_open_reviews')) ?>" min="1" max="20" required>
                        <div class="form-text">How many applications one officer can hold at the same time.</div>
                    </div>
                    <div class="col-md-6">
                        <label for="offer_response_days" class="form-label">Days to answer an offer <span class="text-danger">*</span></label>
                        <input type="number" class="form-control" id="offer_response_days" name="offer_response_days" value="<?= escapeHtml($value('offer_response_days')) ?>" min="1" max="14" required>
                    </div>
                    <div class="col-md-6">
                        <label for="interest_check_days" class="form-label">Waitlist check-in every (days) <span class="text-danger">*</span></label>
                        <input type="number" class="form-control" id="interest_check_days" name="interest_check_days" value="<?= escapeHtml($value('interest_check_days')) ?>" min="7" max="180" required>
                    </div>
                    <div class="col-12 mt-4">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" role="switch" id="accepting_applications" name="accepting_applications" value="1" <?= $accepting ? 'checked' : '' ?>>
                            <label class="form-check-label" for="accepting_applications">Accepting applications</label>
                        </div>
                        <div class="form-text">Turn this off to pause all new applications for this department.</div>
                    </div>
                </div>
            </fieldset>
        </div>
        <?php if ($isAdmin): ?>
            <div class="card-footer bg-transparent text-end py-3">
                <button type="submit" class="btn btn-profile-save px-4"><i class="bi bi-check2-circle me-2" aria-hidden="true"></i>Save Settings</button>
            </div>
        <?php endif; ?>
    </section>
</form>

<?php staffPageEnd(['admin-users.js']); ?>