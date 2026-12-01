<?php

// Scheduled job: expires placement offers the student did not answer in time, releases the place
// and offers it to the next waitlisted student. Run it from cron or Task Scheduler, for example every 15 minutes:
//
//     */15 * * * * /opt/lampp/bin/php /opt/lampp/htdocs/iaims-project/bin/expire-offers.php >> /var/log/iaims-expire-offers.log 2>&1
//
// It is safe to run often and safe to run twice at once (a database lock stops overlapping runs).
// An offer past its deadline can no longer be accepted even before this job runs, so the job only decides how
// soon the place is freed for the next student.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$_SESSION = [];
$_SERVER['REMOTE_ADDR'] = '';
$_SERVER['REQUEST_METHOD'] = 'CLI';
$_SERVER['REQUEST_URI'] = 'bin/expire-offers.php';

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/placements.php';


$lock = $pdo->query("SELECT GET_LOCK('iaims_expire_offers', 0)")->fetchColumn();

if ((int) $lock !== 1) {
    echo date('c') . " another run is in progress, skipping\n";
    exit(0);
}

try {
    $result = expireOverdueOffers($pdo);
    echo date('c') . ' expired ' . $result['expired'] . ', failed ' . $result['failed'] . "\n";
    exit($result['failed'] > 0 ? 1 : 0);
} finally {
    $pdo->query("SELECT RELEASE_LOCK('iaims_expire_offers')");
}