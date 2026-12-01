<?php
// Sidebar for staff screens. Included by staffPageStart(), which provides $current:
// 'dashboard', 'applications', 'placements', 'capacity', 'users', 'ministries', 'holidays', 'audit',
// for directors 'dirtrends', 'dirbreakdown', 'dircapacity', 'dirattachment', 'dirworkload' or 'dirstudents',
// or for supervisors 'attendees', 'mark', 'logs' or 'clearance'.
$navItems = ['dashboard' => ['Dashboard', 'bi-speedometer2', 'dashboard']];

if (userHasRole('HR') || userHasRole('HR_ADMIN')) {
    $navItems['applications'] = ['Applications', 'bi-inboxes', 'hr-queue'];
    $navItems['placements'] = ['Placements', 'bi-person-check', 'hr-placements'];
    $navItems['capacity'] = ['Capacity and settings', 'bi-diagram-3', 'hr-capacity'];
}

if (array_intersect(OVERSIGHT_ROLES, (array) ($_SESSION['user_roles'] ?? []))) {
    $navItems['dirtrends'] = ['Trends', 'bi-graph-up', 'dir-trends'];
    $navItems['dirbreakdown'] = ['Breakdowns', 'bi-pie-chart', 'dir-breakdown'];
    $navItems['dircapacity'] = ['Capacity and pipeline', 'bi-diagram-3', 'dir-capacity'];
    $navItems['dirattachment'] = ['Attachment performance', 'bi-clipboard-data', 'dir-attachment'];
    $navItems['dirworkload'] = ['Staff workload', 'bi-person-lines-fill', 'dir-workload'];

    if (userHasRole('DIRECTOR') && !userHasRole('SYSTEM_DIRECTOR') && !userHasRole('MINISTRY_DIRECTOR')) {
        $navItems['dirstudents'] = ['Students', 'bi-people', 'dir-students']; // names: department level only
    }
}

if (userHasRole('SUPERVISOR')) {
    $navItems['attendees'] = ['My attachees', 'bi-people', 'sup-attendees'];
    $navItems['mark'] = ['Mark attendance', 'bi-calendar-check', 'sup-attendance'];
    $navItems['logs'] = ['Weekly logs', 'bi-journal-text', 'sup-logs'];
    $navItems['clearance'] = ['Clearance and letters', 'bi-patch-check', 'sup-clearance'];
}

if (userHasRole('ADMIN') || userHasRole('HR_ADMIN')) {
    $navItems['users'] = ['Users', 'bi-people', 'users'];
}

if (userHasRole('ADMIN')) {
    $navItems['ministries'] = ['Ministries and departments', 'bi-building', 'ministries'];
    $navItems['holidays'] = ['Public holidays', 'bi-calendar-event', 'holidays'];
    $navItems['audit'] = ['Audit log', 'bi-journal-check', 'audit-log'];
}

$portalLabel = STAFF_ROLES[staffRoleKey((array) ($_SESSION['user_roles'] ?? []))] ?? 'Staff';
$sidebarEmail = (string) ($_SESSION['user_email'] ?? '');
?>
<header class="student-topbar d-lg-none">
    <button class="btn btn-menu" type="button" data-bs-toggle="offcanvas"
            data-bs-target="#staffSidebar" aria-controls="staffSidebar" aria-label="Open navigation">
        <i class="bi bi-list fs-5" aria-hidden="true"></i>
    </button>
    <span class="fw-semibold">IAIMS <span class="fw-normal text-white-50"><?= escapeHtml($portalLabel) ?></span></span>
</header>

<aside class="offcanvas-lg offcanvas-start student-sidebar" tabindex="-1" id="staffSidebar" aria-label="Staff navigation">
    <div class="offcanvas-header">
        <span class="offcanvas-title fw-semibold text-white">IAIMS <span class="fw-normal text-white-50"><?= escapeHtml($portalLabel) ?></span></span>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas"
                data-bs-target="#staffSidebar" aria-label="Close navigation"></button>
    </div>

    <div class="offcanvas-body">
        <div class="sidebar-inner">
            <a class="sidebar-brand d-none d-lg-flex" href="<?= escapeHtml(BASE_URL) ?>/?page=dashboard">
                <span class="sidebar-brand-mark"><i class="bi bi-mortarboard-fill" aria-hidden="true"></i></span>
                <span>IAIMS <small><?= escapeHtml($portalLabel) ?></small></span>
            </a>

            <nav aria-label="Main">
                <ul class="sidebar-nav">
                    <?php foreach ($navItems as $key => [$label, $icon, $route]): ?>
                        <li>
                            <a class="sidebar-link<?= $current === $key ? ' active' : '' ?>"
                               <?= $current === $key ? 'aria-current="page"' : '' ?>
                               href="<?= escapeHtml(BASE_URL) ?>/?page=<?= escapeHtml($route) ?>">
                                <i class="bi <?= escapeHtml($icon) ?>" aria-hidden="true"></i>
                                <span><?= escapeHtml($label) ?></span>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </nav>

            <div class="sidebar-footer">
                <?php if ($sidebarEmail !== ''): ?>
                    <p class="small text-white-50 text-truncate mb-2" title="<?= escapeHtml($sidebarEmail) ?>">
                        <?= escapeHtml($sidebarEmail) ?>
                    </p>
                <?php endif; ?>

                <form method="post" action="<?= escapeHtml(BASE_URL) ?>/?page=logout">
                    <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                    <button type="submit" class="sidebar-signout">
                        <i class="bi bi-box-arrow-right" aria-hidden="true"></i>Sign out
                    </button>
                </form>
            </div>
        </div>
    </div>
</aside>