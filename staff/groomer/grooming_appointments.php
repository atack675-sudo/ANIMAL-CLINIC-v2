<?php
require_once __DIR__ . '/../../includes/role_layout.php';
require_once __DIR__ . '/../../includes/pet_photos.php';
require_once __DIR__ . '/../../includes/no_show_automation.php';
require_role(['staff']);

$pdo = db();
$userId = (int) $_SESSION['user_id'];
$profileStatement = $pdo->prepare(
    "SELECT g.groomer_id, s.`role` AS staff_role
     FROM Users u
     JOIN Staff s ON s.staff_id = u.staff_id
     JOIN Groomers g ON g.user_id = u.user_id
     WHERE u.user_id = ? AND u.`role` = 'staff'
       AND u.status = 'active' AND g.is_available = 1"
);
$profileStatement->execute([$userId]);
$profile = $profileStatement->fetch();
if (!$profile || $profile['staff_role'] !== 'Groomer') {
    http_response_code(403);
    exit('A linked, active groomer profile is required.');
}

$groomerId = (int) $profile['groomer_id'];
$error = '';
$noShowSweepSucceeded = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET';
if ($noShowSweepSucceeded) {
    try {
        $noShowSweep = staff_process_overdue_no_shows($pdo, $groomerId);
        if ($noShowSweep['transition_failures'] > 0) {
            $noShowSweepSucceeded = false;
            $error = $noShowSweep['transition_failures'] . ' overdue grooming appointment status'
                . ($noShowSweep['transition_failures'] === 1 ? ' could' : 'es could')
                . ' not be updated. Reload the page or contact clinic staff.';
        }
        if ($noShowSweep['notification_failures'] > 0) {
            $error = trim($error . ' ' . $noShowSweep['notification_failures']
                . ' No Show owner notification' . ($noShowSweep['notification_failures'] === 1 ? ' could' : 's could')
                . ' not be sent; review the PHP error log.');
        }
    } catch (Throwable $exception) {
        error_log('Groomer appointments No Show sweep failed: ' . $exception->getMessage());
        $error = 'Overdue grooming appointments could not be checked. Please reload or contact clinic staff.';
        $noShowSweepSucceeded = false;
    }
}
$filterOptions = ['all', 'today', 'upcoming', 'completed', 'cancelled'];
$requestedFilter = $_GET['filter'] ?? 'all';
$filter = is_string($requestedFilter) && in_array($requestedFilter, $filterOptions, true)
    ? $requestedFilter
    : 'all';
$today = date('Y-m-d');
$statement = $pdo->prepare(
    "SELECT a.appointment_id, a.appointment_date, a.duration_minutes, a.status,
            a.pickup_ready_at, a.picked_up_at, a.grooming_completed_at,
            p.pet_id, p.pet_name, p.species, p.breed, p.photo_updated_at,
            o.full_name AS owner_name,
            (SELECT GROUP_CONCAT(s.service_name ORDER BY s.service_name SEPARATOR ', ')
               FROM AppointmentServices aps
               JOIN Services s ON s.service_id = aps.service_id
              WHERE aps.appointment_id = a.appointment_id
                AND s.service_category = 'Grooming & Hygiene') AS service_names
     FROM Appointments a
     JOIN Pets p ON p.pet_id = a.pet_id
     JOIN PetOwners o ON o.owner_id = p.owner_id
     WHERE a.archived_at IS NULL
       AND p.archived_at IS NULL
       AND a.status <> 'Pending'
       AND EXISTS (
           SELECT 1
           FROM AppointmentServices assigned_aps
           JOIN Services assigned_service ON assigned_service.service_id = assigned_aps.service_id
           WHERE assigned_aps.appointment_id = a.appointment_id
             AND assigned_aps.groomer_id = ?
             AND assigned_service.service_category = 'Grooming & Hygiene'
       )
     ORDER BY " . appointment_priority_case('a') . ",
              (a.appointment_date >= CURRENT_DATE) DESC,
              CASE WHEN a.appointment_date >= CURRENT_DATE THEN a.appointment_date END ASC,
              a.appointment_date DESC"
);
$statement->execute([$groomerId]);
$appointments = $statement->fetchAll();

$filterCounts = ['all' => count($appointments), 'today' => 0, 'upcoming' => 0, 'completed' => 0, 'cancelled' => 0];
foreach ($appointments as $appointment) {
    $dateKey = substr((string) $appointment['appointment_date'], 0, 10);
    $status = (string) $appointment['status'];
    if ($dateKey === $today) {
        $filterCounts['today']++;
    }
    if ($dateKey > $today && !in_array($status, ['Complete', 'Cancelled', 'Rejected'], true)) {
        $filterCounts['upcoming']++;
    }
    if ($status === 'Complete') {
        $filterCounts['completed']++;
    }
    if ($status === 'Cancelled') {
        $filterCounts['cancelled']++;
    }
}

$filterLabels = [
    'all' => 'All',
    'today' => 'Today',
    'upcoming' => 'Upcoming',
    'completed' => 'Completed',
    'cancelled' => 'Cancelled',
];
$statusOptions = array_values(array_unique(array_map(
    static fn(array $appointment): string => (string) $appointment['status'],
    $appointments
)));
sort($statusOptions, SORT_NATURAL | SORT_FLAG_CASE);
$filterBaseUrl = 'grooming_appointments.php' . (auth_session_context() === 'staff' ? '?session_context=staff&' : '?');
$success = (($_GET['picked_up'] ?? '') === '1')
    ? 'Pickup confirmed and the grooming appointment was completed.'
    : ((($_GET['ready'] ?? '') === '1')
        ? 'The pet is ready for pickup and the owner has been notified.'
        : ((($_GET['finished'] ?? '') === '1')
            ? 'Grooming was completed.'
            : ((($_GET['started'] ?? '') === '1') ? 'Grooming has started.' : '')));

role_render('staff', ['appointments'], 'Assigned Appointments', 'Your grooming appointments and their status', function (array $context) use ($appointments, $filter, $filterLabels, $filterCounts, $filterBaseUrl, $statusOptions, $today, $success, $error, $noShowSweepSucceeded): void {
    ?>
    <style>
      .assigned-groomer-panel{height:min(760px,calc(100vh - 230px));min-height:540px;display:flex;flex-direction:column;overflow:hidden}
      .assigned-groomer-panel>.panel-header{flex:none}
      .assigned-groomer-controls{flex:none;margin:0;padding:12px 18px 10px;background:#f4f9fd;border:0;border-bottom:1px solid #d8e9f5;border-radius:0}
      .assigned-groomer-filters{display:flex;flex-wrap:wrap;gap:.55rem;margin:0;padding:0 0 12px}
      .assigned-groomer-filters .button{min-height:40px;padding:7px 12px;display:inline-flex;align-items:center;gap:.5rem;color:#315d7c;background:#fff;border:1px solid #d2e2ee;border-radius:999px;font-size:.8rem}
      .assigned-groomer-filters .button[aria-current="page"]{color:#fff;background:#006a9f;border-color:#006a9f}
      .assigned-groomer-filters .button:focus-visible,.assigned-groomer-clear:focus-visible{outline:3px solid rgba(2,132,199,.24);outline-offset:2px}
      .assigned-groomer-chip-count{min-width:1.55rem;height:1.55rem;padding:0 .4rem;display:inline-grid;place-items:center;color:#48677e;background:#e9f1f7;border-radius:999px;font-size:.74rem;font-weight:700;line-height:1}
      .assigned-groomer-filters .button[aria-current="page"] .assigned-groomer-chip-count{color:#fff;background:rgba(255,255,255,.2)}
      .assigned-groomer-toolbar{display:grid;grid-template-columns:minmax(240px,1.4fr) minmax(170px,.8fr) minmax(170px,.8fr) auto;align-items:end;gap:12px}
      .assigned-groomer-toolbar .field{min-width:0;max-width:none}
      .assigned-groomer-clear{min-width:82px;min-height:42px}
      .assigned-groomer-result-count{margin-top:8px;display:flex;justify-content:flex-end}
      body.role-app.staff .assigned-groomer-panel .assigned-groomer-table-wrap{flex:1;min-height:0;max-height:none;height:auto;width:auto;margin:0;overflow-x:auto;overflow-y:scroll;overscroll-behavior:contain;border:1px solid #cbdfee;border-radius:0 0 14px 14px;box-shadow:none;scrollbar-color:#8fb4cc #edf4f8;scrollbar-width:thin}
      .assigned-groomer-table-wrap::-webkit-scrollbar{width:9px;height:9px}
      .assigned-groomer-table-wrap::-webkit-scrollbar-track{background:#edf4f8}
      .assigned-groomer-table-wrap::-webkit-scrollbar-thumb{background:#8fb4cc;border:2px solid #edf4f8;border-radius:999px}
      body.role-app.staff .assigned-groomer-panel .assigned-groomer-table-wrap>.records-table{width:100%;min-width:900px;table-layout:fixed}
      body.role-app.staff .assigned-groomer-panel .assigned-groomer-table-wrap>.records-table tbody td{padding:10px 16px}
      body.role-app.staff .assigned-groomer-panel .assigned-groomer-table-wrap.is-empty>.records-table{height:100%}
      body.role-app.staff .assigned-groomer-panel .assigned-groomer-table-wrap.is-empty>.records-table tbody,
      body.role-app.staff .assigned-groomer-panel .assigned-groomer-table-wrap.is-empty>.records-table .empty-row{height:100%}
      body.role-app.staff .assigned-groomer-panel .assigned-groomer-table-wrap.is-empty>.records-table .empty-row td{height:100%;padding:0;background:#e6f1fb}
      body.role-app.staff .assigned-groomer-panel .assigned-groomer-table-wrap.is-empty .empty-state-box{height:100%;min-height:0;padding:24px;background:#e6f1fb;box-sizing:border-box}
      .assigned-groomer-pet{min-width:150px;white-space:nowrap}
      .assigned-groomer-pet img,.assigned-groomer-avatar{width:38px;height:38px;margin-right:8px;display:inline-block;vertical-align:middle;object-fit:cover;border:1px solid #d7e8f5;border-radius:50%}
      .assigned-groomer-pet-copy{max-width:calc(100% - 54px);display:inline-block;vertical-align:middle;white-space:normal}
      .assigned-groomer-pet-copy small{display:block;opacity:.75}
      .assigned-groomer-actions{display:flex;flex-wrap:wrap;align-items:center;gap:6px}
      .assigned-groomer-actions form{margin:0}
      .assigned-groomer-table td:first-child strong,.assigned-groomer-table td:first-child small{display:block}
      .assigned-groomer-detail-row{cursor:pointer}
      .assigned-groomer-detail-row:focus-visible{outline:2px solid #1686bf;outline-offset:-2px}
      .assigned-groomer-detail-row:hover td{background:#e6f1fb}
      body.role-app.staff .assigned-groomer-details-dialog{width:min(800px,calc(100vw - 32px));max-width:none;max-height:min(92dvh,740px);padding:0;overflow:hidden;color:#244661;background:#fff;border:1px solid #9fc5e1;border-radius:22px;box-shadow:0 22px 58px rgba(0,46,74,.28)}
      body.role-app.staff .assigned-groomer-details-dialog::backdrop{background:rgba(0,30,55,.58);backdrop-filter:blur(2px)}
      body.role-app.staff .assigned-groomer-details-shell{max-height:inherit;display:flex;flex-direction:column}
      body.role-app.staff .assigned-groomer-details-header{min-height:84px;padding:14px 22px;display:flex;align-items:center;justify-content:space-between;gap:16px;color:#fff;background:linear-gradient(105deg,#015b8c,#002e4a)}
      body.role-app.staff .assigned-groomer-details-title-group{min-width:0;display:flex;align-items:center;gap:14px}
      body.role-app.staff .assigned-groomer-details-icon{width:44px;height:44px;flex:none;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:2}
      body.role-app.staff .assigned-groomer-details-divider{width:1px;height:42px;flex:none;background:rgba(255,255,255,.42)}
      body.role-app.staff .assigned-groomer-details-header h2{margin:0;color:#fff;font-size:1.35rem;line-height:1.2}
      body.role-app.staff .assigned-groomer-details-header p{margin:4px 0 0;color:#e7f2fa;font-size:.9rem;line-height:1.3}
      body.role-app.staff .assigned-groomer-details-close{width:40px;height:40px;flex:none;color:#fff;background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.45);border-radius:9px;font-size:1.5rem;line-height:1;cursor:pointer}
      body.role-app.staff .assigned-groomer-details-body{min-height:0;flex:1 1 auto;padding:16px;overflow-y:auto;display:grid;grid-template-columns:190px minmax(0,1fr);gap:14px;background:#fff}
      body.role-app.staff .assigned-groomer-details-sidebar{min-width:0;display:grid;align-content:start;gap:11px}
      body.role-app.staff .assigned-groomer-photo-card{width:100%;height:174px;overflow:hidden;background:#f1f7fc;border:1.5px solid #7694af;border-radius:17px}
      body.role-app.staff .assigned-groomer-photo,body.role-app.staff .assigned-groomer-photo-fallback{width:100%;height:100%;display:grid;place-items:center;object-fit:cover;color:#244661;background:#e5f1f8;font-size:2rem;font-weight:400}
      body.role-app.staff .assigned-groomer-photo{display:block}
      body.role-app.staff .assigned-groomer-status-block{padding:0 2px;color:#244661}
      body.role-app.staff .assigned-groomer-status-heading{margin:0 0 6px;padding-bottom:4px;color:#244661;border-bottom:1px solid #b5d2e7;font-size:.9rem;font-weight:700;line-height:1.25;text-transform:uppercase}
      body.role-app.staff .assigned-groomer-details-status{min-height:34px;padding:6px 10px;display:inline-flex;align-items:center;gap:8px;color:#155c86;background:#e2f2fc;border-radius:999px;font-size:.84rem;font-weight:700;line-height:1.25}
      body.role-app.staff .assigned-groomer-details-status svg{width:19px;height:19px;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:2}
      body.role-app.staff .assigned-groomer-details-main{min-width:0;padding:18px 22px;background:#fff;border:1.5px solid #b5d2e7;border-radius:18px;box-shadow:0 4px 12px rgba(0,46,74,.05)}
      body.role-app.staff .assigned-groomer-identity-list{display:grid;gap:7px}
      body.role-app.staff .assigned-groomer-identity-row{display:grid;grid-template-columns:132px minmax(0,1fr);align-items:baseline;gap:8px;color:#244661;font-size:.92rem;line-height:1.35}
      body.role-app.staff .assigned-groomer-identity-label{color:#244661;font-weight:700;text-transform:uppercase}
      body.role-app.staff .assigned-groomer-identity-value{min-width:0;color:#244661;font-weight:600;overflow-wrap:anywhere}
      body.role-app.staff .assigned-groomer-details-separator{height:1px;margin:12px 0;background:#9bbbd4;border:0}
      body.role-app.staff .assigned-groomer-services-heading{margin:0 0 7px;display:flex;align-items:center;gap:10px;color:#244661;font-size:1.05rem;font-weight:700;line-height:1.3}
      body.role-app.staff .assigned-groomer-services-icon{width:34px;height:34px;flex:none;display:grid;place-items:center;color:#fff;background:#0876c9;border-radius:50%}
      body.role-app.staff .assigned-groomer-services-icon svg{width:22px;height:22px;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:1.8}
      body.role-app.staff .assigned-groomer-services-list{margin:0;padding-left:26px;display:grid;gap:3px;color:#244661;font-size:.9rem;line-height:1.4;overflow-wrap:anywhere}
      @media(max-width:700px){body.role-app.staff .assigned-groomer-details-dialog{max-height:90dvh}body.role-app.staff .assigned-groomer-details-header{min-height:74px;padding:10px 14px}body.role-app.staff .assigned-groomer-details-icon{width:38px;height:38px}body.role-app.staff .assigned-groomer-details-divider{height:38px}body.role-app.staff .assigned-groomer-details-header h2{font-size:1.2rem}body.role-app.staff .assigned-groomer-details-body{grid-template-columns:minmax(0,1fr);padding:13px;gap:12px}body.role-app.staff .assigned-groomer-photo-card{height:132px}body.role-app.staff .assigned-groomer-details-sidebar{grid-template-columns:145px minmax(0,1fr);align-items:center;gap:12px}body.role-app.staff .assigned-groomer-details-main{padding:15px}body.role-app.staff .assigned-groomer-identity-row{grid-template-columns:120px minmax(0,1fr);font-size:.88rem}}
      @media(max-width:480px){body.role-app.staff .assigned-groomer-details-header{padding:9px 11px}body.role-app.staff .assigned-groomer-details-title-group{gap:8px}body.role-app.staff .assigned-groomer-details-icon{width:30px;height:30px}body.role-app.staff .assigned-groomer-details-divider{height:32px}body.role-app.staff .assigned-groomer-details-header h2{font-size:1.05rem}body.role-app.staff .assigned-groomer-details-header p{font-size:.78rem}body.role-app.staff .assigned-groomer-details-close{width:34px;height:34px}body.role-app.staff .assigned-groomer-details-sidebar{grid-template-columns:105px minmax(0,1fr);gap:9px}body.role-app.staff .assigned-groomer-photo-card{height:105px}body.role-app.staff .assigned-groomer-status-heading{font-size:.84rem}body.role-app.staff .assigned-groomer-details-main{padding:12px}body.role-app.staff .assigned-groomer-identity-row{grid-template-columns:95px minmax(0,1fr);font-size:.79rem}body.role-app.staff .assigned-groomer-services-list{font-size:.82rem}}
      @media(max-width:760px){.assigned-groomer-panel{height:min(760px,calc(100vh - 210px));min-height:480px}.assigned-groomer-panel>.assigned-groomer-controls{padding:10px 12px 8px}body.role-app.staff .assigned-groomer-panel .assigned-groomer-table-wrap{margin:0}body.role-app.staff .assigned-groomer-panel .assigned-groomer-table-wrap>.records-table{min-width:0}.assigned-groomer-toolbar{grid-template-columns:1fr}.assigned-groomer-clear{width:100%}.assigned-groomer-result-count{justify-content:flex-start}}
    </style>
    <?php if ($error !== ''): ?><div class="notice error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <?php if ($success !== ''): ?><div class="notice success" role="status"><?= e($success) ?></div><?php endif; ?>

    <section class="panel assigned-groomer-panel">
      <div class="panel-header">
        <h2>Assigned appointments</h2>
        <span class="data-count"><?= count($appointments) ?> visits</span>
      </div>
      <div class="assigned-groomer-controls">
      <nav class="assigned-groomer-filters" aria-label="Filter assigned appointments">
      <?php foreach ($filterLabels as $key => $label): ?>
        <a class="button" href="<?= e($filterBaseUrl . 'filter=' . rawurlencode($key)) ?>"<?= $filter === $key ? ' aria-current="page"' : '' ?>>
          <?= e($label) ?> <span class="assigned-groomer-chip-count"><?= (int) $filterCounts[$key] ?></span>
        </a>
      <?php endforeach; ?>
      </nav>
      <div class="assigned-groomer-toolbar">
        <label class="field">Search appointments
          <input type="search" id="assigned-groomer-search" placeholder="Pet, owner, service or status" autocomplete="off">
        </label>
        <label class="field">Status
          <select id="assigned-groomer-status">
            <option value="">All statuses</option>
            <?php foreach ($statusOptions as $statusOption): ?>
              <option value="<?= e($statusOption) ?>"><?= e($statusOption) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="field">Date
          <input type="date" id="assigned-groomer-date">
        </label>
        <a class="button secondary assigned-groomer-clear" href="<?= e($filterBaseUrl . 'filter=all') ?>">Clear</a>
      </div>
      <div class="assigned-groomer-result-count"><span class="table-search-count" id="assigned-groomer-search-count" aria-live="polite"></span></div>
      </div>
      <div class="table-wrap data-table-card assigned-groomer-table-wrap<?= $filterCounts[$filter] > 0 ? '' : ' is-empty' ?>">
        <table class="records-table assigned-groomer-table">
          <colgroup><col style="width:15%"><col style="width:19%"><col style="width:17%"><col style="width:23%"><col style="width:12%"><col style="width:14%"></colgroup>
          <thead><tr><th>Date &amp; time</th><th>Pet</th><th>Owner</th><th>Services</th><th>Status</th><th>Actions</th></tr></thead>
          <tbody>
            <?php foreach ($appointments as $appointment): ?>
              <?php
                $timestamp = strtotime((string) $appointment['appointment_date']);
                $dateKey = substr((string) $appointment['appointment_date'], 0, 10);
                $status = (string) $appointment['status'];
                $pickedUp = $appointment['picked_up_at'] !== null;
                $pickupReady = $appointment['pickup_ready_at'] !== null && !$pickedUp;
                $canFinishGrooming = !$pickupReady && !$pickedUp
                    && $status === 'In Consultation'
                    && $appointment['grooming_completed_at'] === null;
                $canOfferStart = !$pickupReady && !$pickedUp
                    && in_array($status, ['Scheduled', 'Check-in', 'Waiting'], true);
                $appointmentStart = $timestamp === false ? 0 : $timestamp;
                $noShowAt = $appointmentStart + (15 * 60);
                $canStartGrooming = $canOfferStart
                    && $timestamp !== false
                    && $appointmentStart <= time()
                    && ($status !== 'Scheduled' || time() < $noShowAt);
                $petLine = trim((string) $appointment['species'] . (!empty($appointment['breed']) ? ' - ' . $appointment['breed'] : ''));
                $photoUrl = pet_photo_url($appointment['photo_updated_at'] ?? null, (int) $appointment['pet_id']);
                $displayStatus = $pickedUp ? 'Picked up' : ($pickupReady ? 'Ready for pickup' : $status);
                $searchText = mb_strtolower(implode(' ', [
                    (string) $appointment['pet_name'],
                    (string) $appointment['owner_name'],
                    (string) ($appointment['service_names'] ?? ''),
                    $status,
                    $dateKey,
                    $petLine,
                ]));
                $matchesFilter = $filter === 'all'
                    || ($filter === 'today' && $dateKey === $today)
                    || ($filter === 'upcoming' && $dateKey > $today && !in_array($status, ['Complete', 'Cancelled', 'Rejected'], true))
                    || ($filter === 'completed' && $status === 'Complete')
                    || ($filter === 'cancelled' && $status === 'Cancelled');
              ?>
              <tr class="assigned-groomer-detail-row" tabindex="0" aria-haspopup="dialog"
                  aria-label="View details for appointment #<?= (int) $appointment['appointment_id'] ?>"
                  data-assigned-groomer-row data-status="<?= e($status) ?>" data-date="<?= e($dateKey) ?>" data-search="<?= e($searchText) ?>"
                  data-detail-id="<?= (int) $appointment['appointment_id'] ?>" data-detail-pet="<?= e($appointment['pet_name']) ?>"
                  data-detail-photo="<?= e($photoUrl) ?>" data-detail-owner="<?= e($appointment['owner_name']) ?>"
                  data-detail-pet-type="<?= e($petLine) ?>" data-detail-date="<?= e(date('M j, Y g:i A', $timestamp)) ?>"
                  data-detail-duration="<?= (int) $appointment['duration_minutes'] ?>"
                  data-detail-status="<?= e($displayStatus) ?>" data-detail-status-class="<?= e(role_status_class($displayStatus)) ?>"
                  data-detail-services="<?= e($appointment['service_names'] ?? '') ?>"<?= $matchesFilter ? '' : ' hidden' ?>>
                <td data-label="Date &amp; time">
                  <strong><?= e(date('M j, Y', $timestamp)) ?></strong>
                  <small><?= e(date('g:i A', $timestamp)) ?> - <?= (int) $appointment['duration_minutes'] ?> min</small>
                </td>
                <td class="assigned-groomer-pet" data-label="Pet">
                  <?php if ($photoUrl !== ''): ?>
                    <img src="<?= e($photoUrl) ?>" alt="Photo of <?= e($appointment['pet_name']) ?>" loading="lazy">
                  <?php else: ?>
                    <span class="assigned-groomer-avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($appointment['pet_name'], 0, 1))) ?></span>
                  <?php endif; ?>
                  <span class="assigned-groomer-pet-copy"><strong><?= e($appointment['pet_name']) ?></strong><?php if ($petLine !== ''): ?><small><?= e($petLine) ?></small><?php endif; ?></span>
                </td>
                <td data-label="Owner"><?= e($appointment['owner_name']) ?></td>
                <td data-label="Services"><?= e($appointment['service_names'] ?: '-') ?></td>
                <td data-label="Status"><span class="status <?= e(role_status_class($displayStatus)) ?>"><?= e($displayStatus) ?></span></td>
                <td data-label="Actions">
                  <div class="assigned-groomer-actions">
                    <?php if ($pickedUp): ?>
                      <small><?= e(date('M j, g:i A', strtotime((string) $appointment['picked_up_at']))) ?></small>
                    <?php elseif ($pickupReady): ?>
                      <form method="post" action="groomer_dashboard.php">
                        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="confirm_pickup">
                        <input type="hidden" name="appointment_id" value="<?= (int) $appointment['appointment_id'] ?>">
                        <input type="hidden" name="return_to" value="assigned_appointments">
                        <input type="hidden" name="return_filter" value="<?= e($filter) ?>">
                        <button class="button secondary small" type="submit">Confirm pickup</button>
                      </form>
                    <?php elseif ($canOfferStart): ?>
                      <form method="post" action="groomer_dashboard.php" data-start-grooming-form
                        data-appointment-start="<?= $appointmentStart ?>"
                        data-no-show-at="<?= $noShowAt ?>"
                        data-appointment-status="<?= e($status) ?>"
                        <?= $canStartGrooming ? '' : 'hidden' ?>>
                        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="start_grooming">
                        <input type="hidden" name="appointment_id" value="<?= (int) $appointment['appointment_id'] ?>">
                        <input type="hidden" name="return_to" value="assigned_appointments">
                        <input type="hidden" name="return_filter" value="<?= e($filter) ?>">
                        <button class="button small" type="submit">Start grooming</button>
                      </form>
                      <?php if (!$canStartGrooming): ?>
                        <small data-start-note>Starts at <?= e(date('g:i A', $timestamp)) ?></small>
                      <?php endif; ?>
                    <?php elseif ($canFinishGrooming): ?>
                      <form method="post" action="groomer_dashboard.php">
                        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="finish_grooming">
                        <input type="hidden" name="appointment_id" value="<?= (int) $appointment['appointment_id'] ?>">
                        <input type="hidden" name="return_to" value="assigned_appointments">
                        <input type="hidden" name="return_filter" value="<?= e($filter) ?>">
                        <button class="button small" type="submit">Finish grooming</button>
                      </form>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
            <tr id="assigned-groomer-empty" <?= $filterCounts[$filter] > 0 ? 'hidden' : '' ?>>
              <td colspan="6">
                <div class="empty-state-box">
                  <strong id="assigned-groomer-empty-title"><?= $appointments ? 'No appointments match' : 'No assigned appointments' ?></strong>
                  <small id="assigned-groomer-empty-text"><?= $appointments ? 'Try another search or filter.' : 'Appointments assigned to you will appear here after front-desk approval.' ?></small>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
    <dialog class="assigned-groomer-details-dialog" id="assigned-groomer-details-dialog"
      aria-labelledby="assigned-groomer-details-title" aria-describedby="assigned-groomer-details-subtitle">
      <div class="assigned-groomer-details-shell">
        <header class="assigned-groomer-details-header">
          <div class="assigned-groomer-details-title-group">
            <svg class="assigned-groomer-details-icon" viewBox="0 0 48 48" aria-hidden="true">
              <path d="M10 8v7M28 8v7M7 15h24M8 11h20a3 3 0 0 1 3 3v12"></path>
              <path d="M7 15v24a3 3 0 0 0 3 3h12"></path>
              <circle cx="32" cy="31" r="10"></circle>
              <path d="M32 25v6l4 2"></path>
            </svg>
            <span class="assigned-groomer-details-divider" aria-hidden="true"></span>
            <div>
              <h2 id="assigned-groomer-details-title">Appointment details</h2>
              <p id="assigned-groomer-details-subtitle"></p>
            </div>
          </div>
          <button class="assigned-groomer-details-close" type="button" aria-label="Close appointment details" data-close-assigned-groomer-details>&times;</button>
        </header>
        <div class="assigned-groomer-details-body">
          <aside class="assigned-groomer-details-sidebar">
            <div class="assigned-groomer-photo-card" id="assigned-groomer-detail-photo"></div>
            <section class="assigned-groomer-status-block" aria-label="Appointment status">
              <h3 class="assigned-groomer-status-heading">Status</h3>
              <span class="status assigned-groomer-details-status" id="assigned-groomer-detail-status">
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"></rect><path d="M7 3v4M17 3v4M3 10h18M8 14h.01M12 14h.01M16 14h.01M8 18h.01M12 18h.01"></path></svg>
                <span id="assigned-groomer-detail-status-text"></span>
              </span>
            </section>
          </aside>
          <section class="assigned-groomer-details-main" aria-label="Appointment information">
            <div class="assigned-groomer-identity-list" id="assigned-groomer-detail-identity"></div>
            <hr class="assigned-groomer-details-separator">
            <section>
              <h3 class="assigned-groomer-services-heading">
                <span class="assigned-groomer-services-icon" aria-hidden="true">
                  <svg viewBox="0 0 24 24"><circle cx="6" cy="6" r="2"></circle><circle cx="12" cy="4.5" r="2"></circle><circle cx="18" cy="6" r="2"></circle><circle cx="20" cy="11" r="2"></circle><path d="M12 21c-3.5 0-7-2.8-7-6.2S7.5 9 12 9s7.5 2.4 7.5 5.8S15.5 21 12 21Z"></path></svg>
                </span>
                <span>Services</span>
              </h3>
              <ul class="assigned-groomer-services-list" id="assigned-groomer-detail-services"></ul>
            </section>
          </section>
        </div>
      </div>
    </dialog>
    <script>
      (function () {
        var search = document.getElementById('assigned-groomer-search');
        var rows = Array.prototype.slice.call(document.querySelectorAll('[data-assigned-groomer-row]'));
        var statusInput = document.getElementById('assigned-groomer-status');
        var dateInput = document.getElementById('assigned-groomer-date');
        var count = document.getElementById('assigned-groomer-search-count');
        var emptyRow = document.getElementById('assigned-groomer-empty');
        var emptyTitle = document.getElementById('assigned-groomer-empty-title');
        var emptyText = document.getElementById('assigned-groomer-empty-text');
        var tableWrap = document.querySelector('.assigned-groomer-table-wrap');
        var detailsDialog = document.getElementById('assigned-groomer-details-dialog');
        var detailsSubtitle = document.getElementById('assigned-groomer-details-subtitle');
        var detailTargets = {
          photo: document.getElementById('assigned-groomer-detail-photo'),
          identity: document.getElementById('assigned-groomer-detail-identity'),
          status: document.getElementById('assigned-groomer-detail-status'),
          statusText: document.getElementById('assigned-groomer-detail-status-text'),
          services: document.getElementById('assigned-groomer-detail-services')
        };
        var filter = <?= json_encode($filter) ?>;
        var today = <?= json_encode($today) ?>;
        var noShowSweepSucceeded = <?= $noShowSweepSucceeded ? 'true' : 'false' ?>;
        function appendIdentityRow(list, label, value) {
          var row = document.createElement('div');
          row.className = 'assigned-groomer-identity-row';
          var identityLabel = document.createElement('span');
          identityLabel.className = 'assigned-groomer-identity-label';
          identityLabel.textContent = label;
          var identityValue = document.createElement('span');
          identityValue.className = 'assigned-groomer-identity-value';
          identityValue.textContent = value || 'Not recorded';
          row.append(identityLabel, identityValue);
          list.appendChild(row);
        }
        function openAppointmentDetails(row) {
          var petName = row.dataset.detailPet || 'Pet';
          var appointmentDate = row.dataset.detailDate || '';
          detailTargets.photo.replaceChildren();
          detailTargets.identity.replaceChildren();
          detailTargets.services.replaceChildren();
          detailsSubtitle.textContent = 'Appointment #' + row.dataset.detailId + ' - ' + appointmentDate;

          if (row.dataset.detailPhoto) {
            var image = document.createElement('img');
            image.className = 'assigned-groomer-photo';
            image.alt = 'Photo of ' + petName;
            image.addEventListener('error', function () {
              var fallback = document.createElement('span');
              fallback.className = 'assigned-groomer-photo-fallback';
              fallback.setAttribute('aria-hidden', 'true');
              fallback.textContent = Array.from(petName)[0].toLocaleUpperCase();
              image.replaceWith(fallback);
            }, { once: true });
            image.src = row.dataset.detailPhoto;
            detailTargets.photo.appendChild(image);
          } else {
            var fallback = document.createElement('span');
            fallback.className = 'assigned-groomer-photo-fallback';
            fallback.setAttribute('aria-hidden', 'true');
            fallback.textContent = Array.from(petName)[0].toLocaleUpperCase();
            detailTargets.photo.appendChild(fallback);
          }

          appendIdentityRow(detailTargets.identity, 'Pet:', petName);
          if (row.dataset.detailPetType) {
            appendIdentityRow(detailTargets.identity, 'Pet type:', row.dataset.detailPetType);
          }
          appendIdentityRow(detailTargets.identity, 'Owner:', row.dataset.detailOwner);
          appendIdentityRow(detailTargets.identity, 'Appointment ID:', '#' + row.dataset.detailId);
          appendIdentityRow(
            detailTargets.identity,
            'Date & Time:',
            appointmentDate + (row.dataset.detailDuration ? ' · ' + row.dataset.detailDuration + ' min' : '')
          );
          detailTargets.status.className = 'status assigned-groomer-details-status ' + (row.dataset.detailStatusClass || '');
          detailTargets.statusText.textContent = row.dataset.detailStatus || 'Unknown';
          var services = (row.dataset.detailServices || '').split(', ').map(function (service) {
            return service.trim();
          }).filter(Boolean);
          (services.length ? services : ['—']).forEach(function (service) {
            var item = document.createElement('li');
            item.textContent = service;
            detailTargets.services.appendChild(item);
          });
          detailsDialog.showModal();
        }
        function render() {
          var query = search.value.trim().toLocaleLowerCase();
          var selectedStatus = statusInput.value;
          var selectedDate = dateInput.value;
          var matches = rows.filter(function (row) {
            var status = row.dataset.status;
            var date = row.dataset.date;
            var inFilter = filter === 'all'
              || (filter === 'today' && date === today)
              || (filter === 'upcoming' && date > today && ['Complete', 'Cancelled', 'Rejected'].indexOf(status) === -1)
              || (filter === 'completed' && status === 'Complete')
              || (filter === 'cancelled' && status === 'Cancelled');
            var matchesStatus = !selectedStatus || status === selectedStatus;
            var matchesDate = !selectedDate || date === selectedDate;
            var matchesSearch = !query || row.dataset.search.indexOf(query) !== -1;
            return inFilter && matchesStatus && matchesDate && matchesSearch;
          });
          rows.forEach(function (row) {
            row.hidden = matches.indexOf(row) === -1;
          });
          emptyRow.hidden = matches.length > 0;
          tableWrap.classList.toggle('is-empty', matches.length === 0);
          if (rows.length > 0 && matches.length === 0) {
            emptyTitle.textContent = 'No appointments match';
            emptyText.textContent = query
              ? 'Nothing matches "' + search.value.trim() + '". Try a different search or filter.'
              : 'There are no visits in this view.';
          }
          count.textContent = matches.length + ' of ' + rows.length + ' visit' + (rows.length === 1 ? '' : 's');
        }
        rows.forEach(function (row) {
          row.addEventListener('click', function (event) {
            if (event.target.closest('button,a,input,select,textarea,form')) return;
            openAppointmentDetails(row);
          });
          row.addEventListener('keydown', function (event) {
            if (event.target !== row || (event.key !== 'Enter' && event.key !== ' ')) return;
            event.preventDefault();
            openAppointmentDetails(row);
          });
        });
        document.querySelectorAll('[data-close-assigned-groomer-details]').forEach(function (button) {
          button.addEventListener('click', function () {
            detailsDialog.close();
          });
        });
        function updateStartActions() {
          var now = Math.floor(Date.now() / 1000);
          var shouldReloadForNoShow = false;
          rows.forEach(function (row) {
            var form = row.querySelector('[data-start-grooming-form]');
            if (!form) return;
            var startAt = Number(form.dataset.appointmentStart);
            var noShowAt = Number(form.dataset.noShowAt);
            var status = form.dataset.appointmentStatus;
            if (status === 'Scheduled' && now >= noShowAt && noShowSweepSucceeded) {
              shouldReloadForNoShow = true;
              return;
            }
            form.hidden = now < startAt || (status === 'Scheduled' && now >= noShowAt);
            var startNote = row.querySelector('[data-start-note]');
            if (startNote) startNote.hidden = !form.hidden;
          });
          if (shouldReloadForNoShow) window.location.reload();
        }
        updateStartActions();
        window.setInterval(updateStartActions, 15000);
        search.addEventListener('input', render);
        statusInput.addEventListener('change', render);
        dateInput.addEventListener('change', render);
        render();
      })();
    </script>
    <?php
});
