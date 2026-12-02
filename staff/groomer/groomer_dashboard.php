<?php
require_once __DIR__ . '/../../includes/role_layout.php';
require_once __DIR__ . '/../../includes/pet_photos.php';
require_once __DIR__ . '/../../includes/no_show_automation.php';
require_role(['staff']);

$pdo = db();
$userId = (int) $_SESSION['user_id'];
$staffPositionStatement = $pdo->prepare(
  "SELECT s.`role`
   FROM Users u
   JOIN Staff s ON s.staff_id = u.staff_id
   WHERE u.user_id = ? AND u.`role` = 'staff' AND u.status = 'active'"
);
$staffPositionStatement->execute([$userId]);
$isGroomerAccount = $staffPositionStatement->fetchColumn() === 'Groomer';
$groomingPageUrl = 'groomer_dashboard.php' . (auth_session_context() === 'staff' ? '?session_context=staff&' : '?');
$assignedAppointmentsUrl = 'grooming_appointments.php' . (auth_session_context() === 'staff' ? '?session_context=staff' : '');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    && $isGroomerAccount
    && posted_string('return_to') === 'assigned_appointments') {
  $returnFilter = posted_string('return_filter');
  if (!in_array($returnFilter, ['all', 'today', 'upcoming', 'completed', 'cancelled'], true)) {
    $returnFilter = 'all';
  }
  $groomingPageUrl = 'grooming_appointments.php'
    . (auth_session_context() === 'staff' ? '?session_context=staff&' : '?')
    . 'filter=' . rawurlencode($returnFilter) . '&';
}
$currentGroomerStatement = $pdo->prepare(
  "SELECT g.groomer_id, g.full_name,
      (COALESCE(s.can_manage_groomer_schedules, 0) = 1 OR s.`role` = 'Groomer') AS has_schedule_access
   FROM Groomers g
   JOIN Users u ON u.user_id = g.user_id
   LEFT JOIN Staff s ON s.staff_id = u.staff_id
   WHERE g.user_id = ? AND g.is_available = 1"
);
$currentGroomerStatement->execute([$userId]);
$currentGroomer = $currentGroomerStatement->fetch();
$currentGroomerId = (int) ($currentGroomer['groomer_id'] ?? 0);
$error = '';
$noShowSweepSucceeded = true;
if ($isGroomerAccount && $currentGroomerId > 0 && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
  try {
    $noShowSweep = staff_process_overdue_no_shows($pdo, $currentGroomerId);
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
    $noShowSweepSucceeded = false;
    error_log('Groomer dashboard No Show sweep failed: ' . $exception->getMessage());
    $error = 'Overdue grooming appointments could not be checked. Please reload or contact clinic staff.';
  }
}
$success = (($_GET['picked_up'] ?? '') === '1')
  ? 'Pickup confirmed and the grooming appointment was completed.'
  : ((($_GET['ready'] ?? '') === '1')
  ? 'The pet is ready for pickup and the owner has been notified.'
  : ((($_GET['finished'] ?? '') === '1')
    ? 'Grooming was completed. Staff can now mark the pet ready for pickup.'
    : ((($_GET['started'] ?? '') === '1')
      ? 'Grooming has started.'
      : ((($_GET['added'] ?? '') === '1') ? 'The groomer was added to the roster.' : ''))));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!csrf_valid(posted_string('csrf'))) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif (posted_string('action') === 'add_groomer') {
      $error = 'Groomer profile creation is only managed by clinic staff administration.';
    } elseif (
        ($isGroomerAccount && !in_array(posted_string('action'), ['start_grooming', 'finish_grooming', 'confirm_pickup'], true))
        || (!$isGroomerAccount && posted_string('action') !== 'mark_ready')
    ) {
        $error = 'Choose a valid grooming action.';
    } else {
        $appointmentId = filter_var(posted_string('appointment_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($appointmentId === false) {
            $error = 'Choose a valid appointment.';
        } else {
            try {
                if ($isGroomerAccount && posted_string('action') === 'start_grooming') {
                  $noShowSweep = staff_process_overdue_no_shows($pdo, $currentGroomerId);
                  if ($noShowSweep['transition_failures'] > 0) {
                    throw new InvalidArgumentException('Overdue grooming appointments could not be checked. Please reload and try again.');
                  }
                }
                $pdo->beginTransaction();
                $appointmentStatement = $pdo->prepare(
                    'SELECT a.appointment_id, a.pet_id, a.appointment_date, a.status,
                            a.pickup_ready_at, a.picked_up_at, a.grooming_completed_at,
                            p.pet_name, p.owner_id
                     FROM Appointments a
                     JOIN Pets p ON p.pet_id = a.pet_id
                     WHERE a.appointment_id = ? AND a.archived_at IS NULL AND p.archived_at IS NULL
                     FOR UPDATE'
                );
                $appointmentStatement->execute([(int) $appointmentId]);
                $appointment = $appointmentStatement->fetch();
                if (!$appointment) {
                    throw new InvalidArgumentException('Appointment not found.');
                }
                if ($isGroomerAccount && $appointment['status'] === 'Pending') {
                    throw new InvalidArgumentException('This appointment is awaiting front desk approval.');
                }
                $groomingStatement = $pdo->prepare(
                    "SELECT EXISTS(
                        SELECT 1
                        FROM AppointmentServices aps
                        JOIN Services s ON s.service_id = aps.service_id
                        WHERE aps.appointment_id = ?
                          AND s.service_category = 'Grooming & Hygiene'
                    )"
                );
                $groomingStatement->execute([(int) $appointmentId]);
                if (!(int) $groomingStatement->fetchColumn()) {
                    throw new InvalidArgumentException('This appointment does not include a grooming service.');
                }

                if ($isGroomerAccount) {
                  if ($currentGroomerId < 1) {
                    throw new InvalidArgumentException('Your groomer profile is not available. Ask clinic staff for help.');
                  }
                  $assignedStatement = $pdo->prepare(
                    "SELECT EXISTS(
                        SELECT 1
                        FROM AppointmentServices aps
                        JOIN Services s ON s.service_id = aps.service_id
                        WHERE aps.appointment_id = ?
                          AND aps.groomer_id = ?
                          AND s.service_category = 'Grooming & Hygiene'
                    )"
                  );
                  $assignedStatement->execute([(int) $appointmentId, $currentGroomerId]);
                  if (!(int) $assignedStatement->fetchColumn()) {
                    throw new InvalidArgumentException('You can only update appointments assigned to you.');
                  }
                }

                if (posted_string('action') === 'start_grooming') {
                  if ($appointment['status'] === 'No Show') {
                    throw new InvalidArgumentException('This appointment was automatically marked No Show after the 15-minute grace period.');
                  }
                  if (!$isGroomerAccount
                    || !in_array($appointment['status'], ['Scheduled', 'Check-in', 'Waiting'], true)
                    || $appointment['grooming_completed_at'] !== null
                    || $appointment['pickup_ready_at'] !== null
                    || $appointment['picked_up_at'] !== null) {
                    throw new InvalidArgumentException('This grooming appointment is not ready to start.');
                  }
                  $clinicTimezone = new DateTimeZone('Asia/Manila');
                  $now = new DateTimeImmutable('now', $clinicTimezone);
                  $appointmentStart = new DateTimeImmutable((string) $appointment['appointment_date'], $clinicTimezone);
                  if ($now < $appointmentStart) {
                    throw new InvalidArgumentException('Grooming can only start at or after the appointment time.');
                  }
                  if ($appointment['status'] === 'Scheduled'
                    && $now >= $appointmentStart->modify('+15 minutes')) {
                    throw new InvalidArgumentException('The 15-minute grace period has passed. This appointment will be marked No Show.');
                  }
                  $activeGroomingStatement = $pdo->prepare(
                    "SELECT active_appointment.appointment_id
                     FROM Appointments active_appointment
                     JOIN AppointmentServices active_aps ON active_aps.appointment_id = active_appointment.appointment_id
                     JOIN Services active_service ON active_service.service_id = active_aps.service_id
                     WHERE active_aps.groomer_id = ?
                       AND active_service.service_category = 'Grooming & Hygiene'
                       AND active_appointment.status = 'In Consultation'
                       AND active_appointment.archived_at IS NULL
                       AND active_appointment.appointment_id <> ?
                     LIMIT 1 FOR UPDATE"
                  );
                  $activeGroomingStatement->execute([$currentGroomerId, (int) $appointmentId]);
                  if ($activeGroomingStatement->fetchColumn()) {
                    throw new InvalidArgumentException('Finish your active grooming consultation before starting another appointment.');
                  }
                  $startUpdate = $pdo->prepare(
                    "UPDATE Appointments SET status = 'In Consultation'
                     WHERE appointment_id = ? AND status = ?"
                  );
                  $startUpdate->execute([(int) $appointmentId, (string) $appointment['status']]);
                  if ($startUpdate->rowCount() !== 1) {
                    throw new InvalidArgumentException('This appointment has already changed. Refresh and try again.');
                  }
                  appointment_record_status_history(
                    $pdo,
                    (int) $appointmentId,
                    (string) $appointment['status'],
                    'In Consultation',
                    $userId,
                    'Grooming started by the assigned groomer.'
                  );
                  role_log($pdo, $userId, 'grooming.started', 'appointment', (int) $appointmentId, $appointment['status'] . ' -> In Consultation');
                  role_notify_owner(
                    $pdo,
                    (int) $appointment['owner_id'],
                    'appointment',
                    'Grooming started',
                    'Grooming for ' . $appointment['pet_name'] . ' has started.',
                    'client/appointments.php',
                    'grooming_started_owner_' . (int) $appointmentId
                  );
                  role_notify_role(
                    $pdo,
                    'admin',
                    'appointment',
                    'Grooming started',
                    'Grooming for ' . $appointment['pet_name'] . ' (appointment #' . (int) $appointmentId . ') has started.',
                    'admin/appointments.php',
                    'grooming_started_admin_' . (int) $appointmentId
                  );
                  $pdo->commit();
                  header('Location: ' . $groomingPageUrl . 'started=1');
                  exit;
                }

                if (posted_string('action') === 'confirm_pickup') {
                  if (!$isGroomerAccount || $appointment['pickup_ready_at'] === null
                    || $appointment['picked_up_at'] !== null
                    || in_array($appointment['status'], ['Cancelled', 'Rejected'], true)) {
                    throw new InvalidArgumentException('This appointment is not awaiting pickup confirmation.');
                  }
                  $otherServicesStatement = $pdo->prepare(
                    "SELECT EXISTS(
                        SELECT 1
                        FROM AppointmentServices aps
                        JOIN Services s ON s.service_id = aps.service_id
                        WHERE aps.appointment_id = ?
                          AND s.service_category <> 'Grooming & Hygiene'
                    )"
                  );
                  $otherServicesStatement->execute([(int) $appointmentId]);
                  $hasOtherServices = (bool) $otherServicesStatement->fetchColumn();
                  $pickupUpdate = $hasOtherServices
                    ? $pdo->prepare(
                        'UPDATE Appointments SET picked_up_at = NOW()
                         WHERE appointment_id = ? AND pickup_ready_at IS NOT NULL AND picked_up_at IS NULL'
                    )
                    : $pdo->prepare(
                        "UPDATE Appointments SET picked_up_at = NOW(), status = 'Complete'
                         WHERE appointment_id = ? AND pickup_ready_at IS NOT NULL AND picked_up_at IS NULL"
                    );
                  $pickupUpdate->execute([(int) $appointmentId]);
                  if ($pickupUpdate->rowCount() !== 1) {
                    throw new InvalidArgumentException('Pickup was already confirmed for this appointment.');
                  }
                  role_log($pdo, $userId, 'grooming.pickup_confirmed', 'appointment', (int) $appointmentId, 'Groomer confirmed pet pickup');
                  $pdo->commit();
                  header('Location: ' . $groomingPageUrl . 'picked_up=1');
                  exit;
                }

                if (posted_string('action') === 'finish_grooming') {
                  if (!$isGroomerAccount || $appointment['status'] !== 'In Consultation'
                    || $appointment['grooming_completed_at'] !== null
                    || $appointment['pickup_ready_at'] !== null || $appointment['picked_up_at'] !== null) {
                    throw new InvalidArgumentException('Only an active grooming consultation can be finished.');
                  }
                  $finishStatement = $pdo->prepare(
                    "UPDATE Appointments
                     SET grooming_completed_at = NOW()
                     WHERE appointment_id = ? AND status = 'In Consultation'
                       AND grooming_completed_at IS NULL
                       AND pickup_ready_at IS NULL AND picked_up_at IS NULL"
                  );
                  $finishStatement->execute([(int) $appointmentId]);
                  if ($finishStatement->rowCount() !== 1) {
                    throw new InvalidArgumentException('This grooming consultation could not be finished. Refresh and try again.');
                  }
                  role_log($pdo, $userId, 'grooming.finished', 'appointment', (int) $appointmentId, 'Grooming session finished');
                  $pdo->commit();
                  header('Location: ' . $groomingPageUrl . 'finished=1');
                  exit;
                }

                if ($appointment['pickup_ready_at'] !== null || $appointment['picked_up_at'] !== null) {
                  throw new InvalidArgumentException('This pet is already marked ready for pickup.');
                }
                if (!in_array($appointment['status'], ['In Consultation', 'Complete'], true)
                  || $appointment['grooming_completed_at'] === null) {
                  throw new InvalidArgumentException('The grooming session must be completed before the pet can be marked ready for pickup.');
                }

                $pdo->prepare(
                    'UPDATE Appointments SET pickup_ready_at = NOW()
                     WHERE appointment_id = ? AND grooming_completed_at IS NOT NULL
                       AND pickup_ready_at IS NULL AND picked_up_at IS NULL'
                )->execute([(int) $appointmentId]);
                role_log($pdo, $userId, 'grooming.pickup_ready', 'appointment', (int) $appointmentId, 'Grooming completed; pet ready for pickup');
                role_notify_owner(
                    $pdo,
                    (int) $appointment['owner_id'],
                    'appointment',
                    'Pet ready for pickup',
                    $appointment['pet_name'] . ' is ready for pickup from the clinic (appointment #' . (int) $appointmentId . ').',
                    'client/appointments.php',
                    'grooming_pickup_ready_' . (int) $appointmentId
                );
                $pdo->commit();
                header('Location: ' . $groomingPageUrl . 'ready=1');
                exit;
            } catch (InvalidArgumentException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = $exception->getMessage();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Groomer pickup update failed: ' . $exception->getMessage());
                $error = 'The grooming status could not be updated. Please try again.';
            }
        }
    }
}

$appointmentFilter = '';
$appointmentVisibilityFilter = '';
$appointmentTodayFilter = '';
$appointmentParameters = [];
if ($isGroomerAccount) {
  $appointmentVisibilityFilter = "AND a.status <> 'Pending'";
  $appointmentTodayFilter = 'AND a.appointment_date >= CURRENT_DATE AND a.appointment_date < DATE_ADD(CURRENT_DATE, INTERVAL 1 DAY)';
  if ($currentGroomerId > 0) {
    $appointmentFilter = "AND EXISTS (
        SELECT 1
        FROM AppointmentServices assigned_aps
        JOIN Services assigned_service ON assigned_service.service_id = assigned_aps.service_id
        WHERE assigned_aps.appointment_id = a.appointment_id
          AND assigned_aps.groomer_id = ?
          AND assigned_service.service_category = 'Grooming & Hygiene'
    )";
    $appointmentParameters[] = $currentGroomerId;
  } else {
    $appointmentFilter = 'AND 1 = 0';
  }
}

$appointmentStatement = $pdo->prepare(
    "SELECT a.appointment_id, a.appointment_date, a.duration_minutes, a.status, a.pickup_ready_at, a.picked_up_at,
            a.grooming_completed_at,
            p.pet_id, p.pet_name, p.species, p.breed, p.photo_updated_at,
            o.full_name AS owner_name,
            (SELECT GROUP_CONCAT(DISTINCT g.full_name ORDER BY g.full_name SEPARATOR ', ')
               FROM AppointmentServices aps
               JOIN Services s ON s.service_id = aps.service_id
               JOIN Groomers g ON g.groomer_id = aps.groomer_id
              WHERE aps.appointment_id = a.appointment_id
              AND s.service_category = 'Grooming & Hygiene') AS groomer_names,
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
       AND a.status NOT IN ('Cancelled', 'Rejected')
       $appointmentVisibilityFilter
       $appointmentTodayFilter
       $appointmentFilter
       AND EXISTS (
           SELECT 1
           FROM AppointmentServices aps
           JOIN Services s ON s.service_id = aps.service_id
           JOIN Groomers g ON g.groomer_id = aps.groomer_id
           WHERE aps.appointment_id = a.appointment_id
             AND s.service_category = 'Grooming & Hygiene'
             AND aps.groomer_id IS NOT NULL
       )
     ORDER BY (a.appointment_date >= CURRENT_DATE) DESC,
              CASE WHEN a.appointment_date >= CURRENT_DATE THEN a.appointment_date END ASC,
              a.appointment_date DESC"
);
$appointmentStatement->execute($appointmentParameters);
$appointments = $appointmentStatement->fetchAll();
$readyCount = 0;
$waitingCount = 0;
foreach ($appointments as $appointment) {
    if ($appointment['picked_up_at'] !== null) {
        continue;
    } elseif ($appointment['pickup_ready_at'] !== null) {
        $readyCount++;
    } else {
        $waitingCount++;
    }
}

$groomerMenuActive = $isGroomerAccount ? ['dashboard'] : ['grooming'];
$pageTitle = $isGroomerAccount ? 'Dashboard' : 'Grooming';
$pageSubtitle = $isGroomerAccount ? "Today's assigned grooming appointments" : 'View grooming appointments and pickup status';
role_render('staff', $groomerMenuActive, $pageTitle, $pageSubtitle, function (array $context) use ($appointments, $currentGroomer, $currentGroomerId, $readyCount, $waitingCount, $error, $success, $isGroomerAccount, $assignedAppointmentsUrl, $noShowSweepSucceeded): void {
    ?>
    <style>
      .groomer-pet-cell{min-width:150px;white-space:nowrap}
      .groomer-pet-thumb{width:38px;height:38px;margin-right:8px;display:inline-block;vertical-align:middle;object-fit:cover;border:1px solid #d7e8f5;border-radius:50%}
      .groomer-pet-copy{max-width:calc(100% - 54px);display:inline-block;vertical-align:middle;white-space:normal}
      .groomer-pet-copy small{display:block;opacity:.75}
      .grooming-appointments-table .groomer-pickup-time{display:block;margin-top:4px;white-space:normal;overflow-wrap:anywhere;line-height:1.3}
      .groomer-roster-form{max-width:760px;display:grid;grid-template-columns:minmax(180px,1fr) auto;align-items:end;gap:12px}
      .groomer-roster-list{margin:12px 0 0;padding:0;display:flex;flex-wrap:wrap;gap:8px;list-style:none}
      .groomer-roster-list li{padding:6px 10px;color:#315d7c;background:#eef6fc;border:1px solid #d7e8f5;border-radius:8px;font-size:.82rem}
      @media(max-width:700px){.groomer-roster-form{grid-template-columns:1fr}.groomer-roster-form .button{width:100%}}
    </style>
    <?php if ($error !== ''): ?><div class="notice error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <?php if ($success !== ''): ?><div class="notice success" role="status"><?= e($success) ?></div><?php endif; ?>

    <section class="stat-grid" aria-label="Grooming summaries">
      <article class="stat-card" style="--accent:#0284c7"><span class="stat-label">Appointments</span><strong class="stat-value"><?= count($appointments) ?></strong></article>
      <article class="stat-card" style="--accent:#b67815"><span class="stat-label">Awaiting pickup-ready update</span><strong class="stat-value"><?= $waitingCount ?></strong></article>
      <article class="stat-card" style="--accent:#008b78"><span class="stat-label">Ready for pickup</span><strong class="stat-value"><?= $readyCount ?></strong></article>
    </section>

    <?php if ($isGroomerAccount && !$currentGroomer): ?>
      <div class="notice error" role="alert">Your groomer profile is not linked or available. Ask clinic staff for help.</div>
    <?php elseif (!$isGroomerAccount && $currentGroomer): ?>
      <div id="my-grooming-schedule">
        <?php $GLOBALS['groomer_schedule_embedded'] = true; require __DIR__ . '/groomer_schedule.php'; unset($GLOBALS['groomer_schedule_embedded']); ?>
      </div>
    <?php endif; ?>

    <section class="panel">
      <div class="panel-header">
        <h2><?= $isGroomerAccount ? "Today's grooming appointments" : 'Grooming appointments' ?></h2>
        <span class="data-count"><?= count($appointments) ?> visits</span>
        <?php if ($isGroomerAccount): ?>
          <a class="button secondary small" href="<?= e($assignedAppointmentsUrl) ?>">All assigned appointments</a>
        <?php endif; ?>
      </div>
      <?php if ($isGroomerAccount): ?>
        <div class="panel-body table-search-toolbar">
          <label class="field">Search grooming visits
            <input type="search" id="groomer-appointment-search" placeholder="Pet, owner, service or status" autocomplete="off">
          </label>
          <span class="table-search-count" id="groomer-appointment-search-count" aria-live="polite"></span>
        </div>
        <div class="table-wrap data-table-card">
          <table class="records-table groomer-appointments-table">
            <colgroup><col style="width:15%"><col style="width:19%"><col style="width:17%"><col style="width:23%"><col style="width:12%"><col style="width:14%"></colgroup>
            <thead><tr><th>Date &amp; time</th><th>Pet</th><th>Owner</th><th>Services</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody id="groomer-appointment-rows">
              <?php foreach ($appointments as $appointment): ?>
                <?php
                  $timestamp = strtotime((string) $appointment['appointment_date']);
                  $dateKey = date('Y-m-d', $timestamp);
                  $todayKey = date('Y-m-d');
                  $tomorrowKey = date('Y-m-d', strtotime('+1 day'));
                  $dayTag = $dateKey === $todayKey ? 'Today' : ($dateKey === $tomorrowKey ? 'Tomorrow' : '');
                  $status = (string) $appointment['status'];
                  $pickedUp = $appointment['picked_up_at'] !== null;
                  $pickupReady = $appointment['pickup_ready_at'] !== null && !$pickedUp;
                  $canFinishGrooming = $isGroomerAccount && !$pickupReady && !$pickedUp
                      && $status === 'In Consultation'
                      && $appointment['grooming_completed_at'] === null;
                  $canOfferStart = $isGroomerAccount && !$pickupReady && !$pickedUp
                      && in_array($status, ['Scheduled', 'Check-in', 'Waiting'], true);
                  $appointmentStart = $timestamp === false ? 0 : $timestamp;
                  $noShowAt = $appointmentStart + (15 * 60);
                  $canStartGrooming = $canOfferStart
                      && $timestamp !== false
                      && $appointmentStart <= time()
                      && ($status !== 'Scheduled' || time() < $noShowAt);
                  $petLine = trim((string) $appointment['species'] . (!empty($appointment['breed']) ? ' · ' . $appointment['breed'] : ''));
                  $photoUrl = pet_photo_url($appointment['photo_updated_at'] ?? null, (int) $appointment['pet_id']);
                ?>
                <tr data-groomer-appointment>
                  <td class="groomer-appt-when" data-label="Date &amp; time">
                    <?php if ($dayTag !== ''): ?><span class="groomer-appt-day"><?= e($dayTag) ?></span><?php endif; ?>
                    <strong><?= e(date('M j, Y', $timestamp)) ?></strong>
                    <small><?= e(date('g:i A', $timestamp)) ?> · <?= (int) $appointment['duration_minutes'] ?> min</small>
                  </td>
                  <td class="groomer-pet-cell" data-label="Pet">
                    <?php if ($photoUrl !== ''): ?>
                      <img class="groomer-pet-thumb" src="<?= e($photoUrl) ?>" alt="Photo of <?= e($appointment['pet_name']) ?>" loading="lazy">
                    <?php else: ?>
                      <span class="groomer-pet-thumb" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($appointment['pet_name'], 0, 1))) ?></span>
                    <?php endif; ?>
                    <span class="groomer-pet-copy"><strong><?= e($appointment['pet_name']) ?></strong><?php if ($petLine !== ''): ?><small><?= e($petLine) ?></small><?php endif; ?></span>
                  </td>
                  <td data-label="Owner"><?= e($appointment['owner_name']) ?></td>
                  <td class="groomer-service-cell" data-label="Services">
                    <span class="groomer-service-preview"><?= e($appointment['service_names'] ?: '—') ?></span>
                    <button class="button secondary small groomer-service-view-all" type="button" data-view-services="<?= e($appointment['service_names'] ?: '—') ?>">View all</button>
                  </td>
                  <td data-label="Status"><span class="status <?= e(role_status_class($status)) ?>"><?= e($status) ?></span></td>
                  <td data-label="Actions">
                    <div class="groomer-appt-actions">
                      <a class="button secondary small" href="../staff/pets.php?pet=<?= (int) $appointment['pet_id'] ?>">History</a>
                      <?php if ($pickedUp): ?>
                        <span class="status complete">Picked up</span>
                        <small><?= e(date('M j, g:i A', strtotime((string) $appointment['picked_up_at']))) ?></small>
                      <?php elseif ($pickupReady): ?>
                        <form method="post">
                          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                          <input type="hidden" name="action" value="confirm_pickup">
                          <input type="hidden" name="appointment_id" value="<?= (int) $appointment['appointment_id'] ?>">
                          <button class="button secondary small" type="submit">Confirm pickup</button>
                        </form>
                      <?php elseif ($canOfferStart): ?>
                        <form method="post" data-start-grooming-form
                          data-appointment-start="<?= $appointmentStart ?>"
                          data-no-show-at="<?= $noShowAt ?>"
                          data-appointment-status="<?= e($status) ?>"
                          <?= $canStartGrooming ? '' : 'hidden' ?>>
                          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                          <input type="hidden" name="action" value="start_grooming">
                          <input type="hidden" name="appointment_id" value="<?= (int) $appointment['appointment_id'] ?>">
                          <button class="button small" type="submit">Start grooming</button>
                        </form>
                        <?php if (!$canStartGrooming): ?>
                          <small data-start-note>Starts at <?= e(date('g:i A', $timestamp)) ?></small>
                        <?php endif; ?>
                      <?php elseif ($canFinishGrooming): ?>
                        <form method="post">
                          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                          <input type="hidden" name="action" value="finish_grooming">
                          <input type="hidden" name="appointment_id" value="<?= (int) $appointment['appointment_id'] ?>">
                          <button class="button small" type="submit">Finish grooming</button>
                        </form>
                      <?php endif; ?>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
              <tr class="empty-row" id="groomer-appointment-empty" <?= $appointments ? 'hidden' : '' ?>>
                <td colspan="6">
                  <div class="empty-state-box">
                    <strong><?= $appointments ? 'No appointments match' : 'No grooming appointments today' ?></strong>
                    <small><?= $appointments ? 'Try a different search term.' : 'Your approved appointments assigned for today will appear here.' ?></small>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <dialog class="groomer-services-dialog" id="groomer-services-dialog" aria-labelledby="groomer-services-title">
          <h2 id="groomer-services-title">Grooming services</h2>
          <p id="groomer-services-content"></p>
          <form method="dialog"><button class="button secondary" type="submit">Close</button></form>
        </dialog>
      <?php else: ?>
        <div class="panel-body table-search-toolbar">
          <label class="field">Search grooming visits
            <input type="search" data-table-search placeholder="Pet, owner, service or status" autocomplete="off">
          </label>
          <span class="table-search-count" data-table-search-count aria-live="polite"></span>
        </div>
        <div class="table-wrap data-table-card">
          <table class="records-table grooming-appointments-table">
            <thead><tr><th>Date &amp; time</th><th>Pet</th><th>Owner</th><th>Services</th><th>Groomer</th><th>Status</th><th>Pickup</th></tr></thead>
            <tbody>
              <?php foreach ($appointments as $appointment): ?>
                <?php
                  $timestamp = strtotime((string) $appointment['appointment_date']);
                  $status = (string) $appointment['status'];
                  $pickedUp = $appointment['picked_up_at'] !== null;
                  $pickupReady = $appointment['pickup_ready_at'] !== null && !$pickedUp;
                  $canMarkReady = !$pickupReady && !$pickedUp
                      && in_array($status, ['In Consultation', 'Complete'], true)
                      && $appointment['grooming_completed_at'] !== null;
                  $petLine = trim((string) $appointment['species'] . (!empty($appointment['breed']) ? ' · ' . $appointment['breed'] : ''));
                  $searchText = mb_strtolower(implode(' ', [
                      $appointment['pet_name'], $appointment['owner_name'], $appointment['service_names'] ?? '',
                      $status, date('M j Y g:i A', $timestamp), $petLine,
                  ]));
                  $photoUrl = pet_photo_url($appointment['photo_updated_at'] ?? null, (int) $appointment['pet_id']);
                ?>
                <tr data-search-item data-search="<?= e($searchText) ?>">
                  <td data-label="Date &amp; time"><strong><?= e(date('M j, Y', $timestamp)) ?></strong><small><?= e(date('g:i A', $timestamp)) ?></small></td>
                  <td class="groomer-pet-cell" data-label="Pet">
                    <?php if ($photoUrl !== ''): ?>
                      <img class="groomer-pet-thumb" src="<?= e($photoUrl) ?>" alt="Photo of <?= e($appointment['pet_name']) ?>" loading="lazy">
                    <?php else: ?>
                      <span class="groomer-pet-thumb" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($appointment['pet_name'], 0, 1))) ?></span>
                    <?php endif; ?>
                    <span class="groomer-pet-copy"><strong><?= e($appointment['pet_name']) ?></strong><?php if ($petLine !== ''): ?><small><?= e($petLine) ?></small><?php endif; ?></span>
                  </td>
                  <td data-label="Owner"><?= e($appointment['owner_name']) ?></td>
                  <td data-label="Services"><?= e($appointment['service_names'] ?: '—') ?></td>
                  <td data-label="Groomer">
                    <?php if (!empty($appointment['groomer_names'])): ?><strong><?= e($appointment['groomer_names']) ?></strong><?php else: ?><span class="hint">Not assigned</span><?php endif; ?>
                    <?php if (empty($appointment['groomer_names'])): ?><small class="hint">Client bookings use the groomer assigned to the selected schedule.</small><?php endif; ?>
                  </td>
                  <td data-label="Status"><span class="status <?= e(role_status_class($status)) ?>"><?= e($status) ?></span></td>
                  <td data-label="Pickup">
                    <?php if ($pickedUp): ?>
                      <span class="status complete">Picked up</span>
                      <small class="groomer-pickup-time"><?= e(date('M j, Y · g:i A', strtotime((string) $appointment['picked_up_at']))) ?></small>
                    <?php elseif ($pickupReady): ?>
                      <span class="status pickup-ready-status">Ready for pickup</span>
                      <small class="groomer-pickup-time"><?= e(date('M j, Y · g:i A', strtotime((string) $appointment['pickup_ready_at']))) ?></small>
                    <?php elseif ($canMarkReady): ?>
                      <form method="post">
                        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="mark_ready">
                        <input type="hidden" name="appointment_id" value="<?= (int) $appointment['appointment_id'] ?>">
                        <button class="button small" type="submit">Mark ready</button>
                      </form>
                    <?php else: ?>
                      <span class="hint">Not ready</span>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$appointments): ?>
                <tr class="empty-row"><td colspan="7"><div class="empty-state-box"><strong>No grooming appointments yet</strong><small>Appointments containing an active grooming service will appear here.</small></div></td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>
    <?php if ($isGroomerAccount): ?>
      <style>
        .groomer-appointments-table{min-width:880px;table-layout:fixed}
        .groomer-appt-when strong,.groomer-appt-when small{display:block}
        .groomer-appt-day{display:inline-block;margin-bottom:.2rem;font-size:.75rem;font-weight:700}
        .groomer-service-preview{display:block;max-width:30ch;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
        .groomer-service-view-all{margin-top:4px}
        .groomer-appt-actions{display:flex;flex-wrap:wrap;align-items:center;gap:.4rem}
        .groomer-appt-actions form{margin:0}
        .groomer-services-dialog{width:min(36rem,calc(100vw - 2rem));max-height:80vh;padding:1.25rem;color:var(--ink);border:1px solid var(--line);border-radius:14px;box-shadow:0 18px 50px rgba(0,46,74,.25)}
        .groomer-services-dialog::backdrop{background:rgba(0,28,46,.55)}
        .groomer-services-dialog h2{margin:0 0 .75rem;font-size:1.1rem}
        .groomer-services-dialog p{max-height:55vh;margin:0 0 1rem;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere}
        .groomer-services-dialog form{display:flex;justify-content:flex-end}
      </style>
      <script>
        (function () {
          var search = document.getElementById('groomer-appointment-search');
          var rows = Array.prototype.slice.call(document.querySelectorAll('[data-groomer-appointment]'));
          var count = document.getElementById('groomer-appointment-search-count');
          var emptyRow = document.getElementById('groomer-appointment-empty');
          var servicesDialog = document.getElementById('groomer-services-dialog');
          var servicesContent = document.getElementById('groomer-services-content');
          var emptyTitle = emptyRow.querySelector('strong');
          var emptyText = emptyRow.querySelector('small');
          var noShowSweepSucceeded = <?= $noShowSweepSucceeded ? 'true' : 'false' ?>;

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

          search.addEventListener('input', function () {
            var query = search.value.trim().toLocaleLowerCase();
            var visible = 0;
            rows.forEach(function (row) {
              var matches = !query || row.textContent.toLocaleLowerCase().indexOf(query) !== -1;
              row.hidden = !matches;
              if (matches) visible++;
            });
            emptyRow.hidden = rows.length > 0 && visible > 0;
            emptyTitle.textContent = rows.length > 0 ? 'No appointments match' : 'No grooming appointments today';
            emptyText.textContent = rows.length > 0
              ? 'Try a different search term.'
              : 'Your approved appointments assigned for today will appear here.';
            count.textContent = query ? visible + ' matching visits' : '';
          });

          document.querySelectorAll('[data-view-services]').forEach(function (button) {
            button.addEventListener('click', function () {
              servicesContent.textContent = button.dataset.viewServices || '—';
              servicesDialog.showModal();
            });
          });
        })();
      </script>
    <?php endif; ?>
    <?php
});