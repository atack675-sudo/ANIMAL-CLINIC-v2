<?php
require_once __DIR__ . '/../../includes/role_layout.php';
require_once __DIR__ . '/../../includes/appointment_availability.php';
require_once __DIR__ . '/../../includes/no_show_automation.php';
require_once __DIR__ . '/../../includes/appointment_services.php';
require_role(['staff']);

$pdo = db();
$userId = (int) $_SESSION['user_id'];
$error = '';
$success = (string) ($_SESSION['staff_no_show_flash'] ?? '');
unset($_SESSION['staff_no_show_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    try {
        $sweep = staff_process_overdue_no_shows($pdo);
        if ($sweep['marked'] > 0) {
            $success = trim($success . ' Automatically marked ' . $sweep['marked']
                . ' overdue appointment' . ($sweep['marked'] === 1 ? '' : 's') . ' as No Show.');
        }
        if ($sweep['transition_failures'] > 0) {
            $error = $sweep['transition_failures'] . ' overdue appointment status'
                . ($sweep['transition_failures'] === 1 ? ' could' : 's could')
                . ' not be updated. Check the PHP error log.';
        }
        if ($sweep['notification_failures'] > 0) {
            $error = trim($error . ' ' . $sweep['notification_failures']
                . ' No Show owner notification' . ($sweep['notification_failures'] === 1 ? ' could' : 's could')
                . ' not be sent; the status is still No Show. Verify the owner has an active client account and review the PHP error log.');
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Automatic No Show scan failed: ' . $exception->getMessage());
        $error = 'Overdue appointments could not be checked. Please try again.';
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $appointmentId = filter_var(posted_string('appointment_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $action = posted_string('action');
    try {
        if (!csrf_valid(posted_string('csrf')) || $appointmentId === false) {
            throw new InvalidArgumentException('Your session expired or the appointment is invalid. Please try again.');
        }
        if (!in_array($action, ['reschedule', 'cancel'], true)) {
            throw new InvalidArgumentException('Choose a valid No Show action.');
        }

        $pdo->beginTransaction();
        $ownerLookup = $pdo->prepare(
            "SELECT p.owner_id
             FROM Appointments a
             JOIN Pets p ON p.pet_id = a.pet_id
             WHERE a.appointment_id = ? AND a.status = 'No Show'
             LIMIT 1"
        );
        $ownerLookup->execute([(int) $appointmentId]);
        $ownerId = (int) $ownerLookup->fetchColumn();
        if ($ownerId < 1) {
            throw new InvalidArgumentException('This appointment is no longer marked as No Show.');
        }
        $ownerLock = $pdo->prepare('SELECT owner_id FROM PetOwners WHERE owner_id = ? FOR UPDATE');
        $ownerLock->execute([$ownerId]);
        if (!$ownerLock->fetchColumn()) {
            throw new InvalidArgumentException('The pet owner could not be verified.');
        }
        $appointmentStatement = $pdo->prepare(
            "SELECT a.appointment_id, a.pet_id, a.vet_id, a.appointment_date, a.duration_minutes, a.status,
                    p.owner_id, p.pet_name, o.full_name AS owner_name
             FROM Appointments a
             JOIN Pets p ON p.pet_id = a.pet_id
             JOIN PetOwners o ON o.owner_id = p.owner_id
             WHERE a.appointment_id = ? AND a.status = 'No Show'
               AND a.archived_at IS NULL AND p.archived_at IS NULL
             FOR UPDATE"
        );
        $appointmentStatement->execute([(int) $appointmentId]);
        $appointment = $appointmentStatement->fetch();
        if (!$appointment) {
            throw new InvalidArgumentException('This appointment is no longer marked as No Show.');
        }

        if ($action === 'cancel') {
            $reason = trim(posted_string('reason'));
            if ($reason === '' || mb_strlen($reason) > 255) {
                throw new InvalidArgumentException('Enter a cancellation reason of 1 to 255 characters.');
            }
            $update = $pdo->prepare(
                "UPDATE Appointments SET status = 'Cancelled', cancellation_reason = ?
                 WHERE appointment_id = ? AND status = 'No Show'"
            );
            $update->execute([$reason, (int) $appointmentId]);
            if ($update->rowCount() !== 1) {
                throw new InvalidArgumentException('This appointment has already changed. Refresh and try again.');
            }
            appointment_record_status_history($pdo, (int) $appointmentId, 'No Show', 'Cancelled', $userId, $reason);
            role_log($pdo, $userId, 'appointment.cancelled', 'appointment', (int) $appointmentId, 'No Show -> Cancelled: ' . $reason);

            $recipients = notification_owner_users($pdo, (int) $appointment['owner_id']);
            $sent = notification_send_users(
                $pdo,
                $recipients,
                'appointment',
                'Appointment cancelled',
                'Your appointment for ' . $appointment['pet_name'] . ' was cancelled by the clinic.',
                'client/appointments.php',
                'no_show_cancelled_owner_' . (int) $appointmentId
            );
            if (!$recipients || $sent !== count(array_unique(array_map('intval', $recipients)))) {
                throw new RuntimeException('The pet owner notification could not be delivered.');
            }
            $success = 'No Show appointment cancelled.';
        } else {
            $groomingNamePlaceholders = implode(',', array_fill(0, count(BOOKING_GROOMING_SERVICES), '?'));
            $groomingCheck = $pdo->prepare(
                "SELECT COUNT(*)
                 FROM AppointmentServices aps
                 JOIN Services s ON s.service_id = aps.service_id
                 WHERE aps.appointment_id = ?
                   AND (s.service_category = 'Grooming & Hygiene'
                        OR s.service_name IN ($groomingNamePlaceholders))"
            );
            $groomingCheck->execute(array_merge([(int) $appointmentId], BOOKING_GROOMING_SERVICES));
            if ((int) $groomingCheck->fetchColumn() > 0) {
                throw new InvalidArgumentException('This appointment includes grooming services. The owner can request separate available times from their Appointments page.');
            }

            $dateTimeValue = posted_string('appointment_datetime');
            $visitAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $dateTimeValue);
            $dateErrors = DateTimeImmutable::getLastErrors();
            if (!$visitAt || $visitAt->format('Y-m-d\TH:i') !== $dateTimeValue
                || (is_array($dateErrors) && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))) {
                throw new InvalidArgumentException('Choose a valid new date and time.');
            }
            $postedVetId = posted_string('vet_id');
            $newVetValue = $postedVetId === ''
                ? (int) $appointment['vet_id']
                : filter_var($postedVetId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($newVetValue === false) {
                throw new InvalidArgumentException('Choose a valid veterinarian.');
            }
            $newVetId = (int) $newVetValue;
            if ($newVetId < 1) {
                throw new InvalidArgumentException('Choose a veterinarian.');
            }
            appointment_assert_veterinary_slot(
                $pdo,
                (int) $appointmentId,
                (int) $appointment['owner_id'],
                (int) $appointment['pet_id'],
                $newVetId,
                $visitAt,
                (int) $appointment['duration_minutes']
            );

            $reason = trim(posted_string('reason'));
            if ($reason === '') {
                $reason = 'Rescheduled by staff after No Show.';
            }
            if (mb_strlen($reason) > 255) {
                throw new InvalidArgumentException('The reschedule note must be 255 characters or fewer.');
            }
            $previousVetId = $appointment['vet_id'] === null ? null : (int) $appointment['vet_id'];
            $previousDate = (string) $appointment['appointment_date'];
            $newDate = $visitAt->format('Y-m-d H:i:s');
            $update = $pdo->prepare(
                "UPDATE Appointments
                 SET appointment_date = ?, vet_id = ?, status = 'Scheduled',
                     is_reschedule_request = 0, approved_at = NOW()
                 WHERE appointment_id = ? AND status = 'No Show'"
            );
            $update->execute([$newDate, $newVetId, (int) $appointmentId]);
            if ($update->rowCount() !== 1) {
                throw new InvalidArgumentException('This appointment has already changed. Refresh and try again.');
            }
            $pdo->prepare(
                'INSERT INTO AppointmentReschedules
                    (appointment_id, previous_vet_id, previous_date, new_vet_id, new_date, requested_by_user_id, reason)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                (int) $appointmentId,
                $previousVetId,
                $previousDate,
                $newVetId,
                $newDate,
                $userId,
                $reason,
            ]);
            appointment_record_status_history($pdo, (int) $appointmentId, 'No Show', 'Scheduled', $userId, $reason);
            role_log(
                $pdo,
                $userId,
                'appointment.rescheduled',
                'appointment',
                (int) $appointmentId,
                'No Show -> Scheduled: ' . $previousDate . ' to ' . $newDate . '. ' . $reason
            );

            $recipients = notification_owner_users($pdo, (int) $appointment['owner_id']);
            $sent = notification_send_users(
                $pdo,
                $recipients,
                'appointment',
                'Appointment rescheduled',
                'Your appointment for ' . $appointment['pet_name'] . ' has been rescheduled to '
                    . $visitAt->format('M j, Y g:i A') . '.',
                'client/appointments.php',
                'no_show_rescheduled_owner_' . (int) $appointmentId
            );
            if (!$recipients || $sent !== count(array_unique(array_map('intval', $recipients)))) {
                throw new RuntimeException('The pet owner notification could not be delivered.');
            }
            if ($previousVetId !== $newVetId) {
                role_notify_vet(
                    $pdo,
                    $newVetId,
                    'appointment',
                    'Appointment rescheduled',
                    $appointment['pet_name'] . ' has been assigned to you on ' . $visitAt->format('M j, Y g:i A') . '.',
                    'vet/appointments.php',
                    'no_show_rescheduled_vet_' . (int) $appointmentId
                );
            }
            $success = 'Appointment rescheduled.';
        }

        $pdo->commit();
        $_SESSION['staff_no_show_flash'] = $success;
        header('Location: no_shows.php');
        exit;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Staff No Show action: ' . $exception->getMessage());
        $error = $exception instanceof InvalidArgumentException
            ? $exception->getMessage()
            : 'The appointment could not be updated. Please try again.';
    }
}

$appointments = [];
$veterinarians = [];
try {
    $groomingNamePlaceholders = implode(',', array_fill(0, count(BOOKING_GROOMING_SERVICES), '?'));
    $appointmentsStatement = $pdo->prepare(
        "SELECT a.appointment_id, a.appointment_date, a.duration_minutes, a.vet_id,
                p.pet_name, o.full_name AS owner_name, o.phone AS owner_phone, o.email AS owner_email,
                v.full_name AS vet_name,
                (SELECT GROUP_CONCAT(DISTINCT g.full_name ORDER BY g.full_name SEPARATOR ', ')
                 FROM AppointmentServices aps
                 JOIN Groomers g ON g.groomer_id = aps.groomer_id
                 WHERE aps.appointment_id = a.appointment_id) AS groomer_name,
                EXISTS (
                    SELECT 1
                    FROM AppointmentServices aps
                    JOIN Services s ON s.service_id = aps.service_id
                    WHERE aps.appointment_id = a.appointment_id
                      AND (s.service_category = 'Grooming & Hygiene'
                           OR s.service_name IN ($groomingNamePlaceholders))
                ) AS has_grooming_service,
                (SELECT h.reason
                 FROM AppointmentStatusHistory h
                 WHERE h.appointment_id = a.appointment_id AND h.new_status = 'No Show'
                 ORDER BY h.history_id DESC LIMIT 1) AS no_show_reason,
                (SELECT CASE
                            WHEN h.changed_by_user_id IS NULL
                                 AND h.reason LIKE 'Automatically marked No Show%' THEN 'Automatic'
                            ELSE u.full_name
                        END
                 FROM AppointmentStatusHistory h
                 LEFT JOIN Users u ON u.user_id = h.changed_by_user_id
                 WHERE h.appointment_id = a.appointment_id AND h.new_status = 'No Show'
                 ORDER BY h.history_id DESC LIMIT 1) AS marked_by
         FROM Appointments a
         JOIN Pets p ON p.pet_id = a.pet_id
         JOIN PetOwners o ON o.owner_id = p.owner_id
         LEFT JOIN Veterinarians v ON v.vet_id = a.vet_id
         WHERE a.status = 'No Show' AND a.archived_at IS NULL AND p.archived_at IS NULL
           AND a.appointment_date <= ?
         ORDER BY a.appointment_date DESC, a.appointment_id DESC"
    );
    $appointmentsStatement->execute(array_merge(BOOKING_GROOMING_SERVICES, [staff_no_show_grace_cutoff()]));
    $appointments = $appointmentsStatement->fetchAll();

    $vetsStatement = $pdo->prepare(
        "SELECT v.vet_id, v.full_name
         FROM Veterinarians v
         JOIN Users u ON u.vet_id = v.vet_id AND u.`role` = 'vet' AND u.status = 'active'
         WHERE v.is_available = 1
         ORDER BY v.full_name"
    );
    $vetsStatement->execute();
    $veterinarians = $vetsStatement->fetchAll();
} catch (Throwable $exception) {
    error_log('Staff No Show query failed: ' . $exception->getMessage());
    $error = 'No-Show appointment information is temporarily unavailable.';
}
$minimumRescheduleDateTime = appointment_earliest_veterinary_slot()->format('Y-m-d\TH:i');

role_render('staff', ['no_shows'], 'No-Shows / Needs Reschedule', 'Review missed appointments and help owners choose what happens next', function (array $context) use ($appointments, $veterinarians, $error, $success): void {
    ?>
    <style>
      .no-show-panel{overflow:hidden}
      .no-show-intro{margin:0;padding:14px 18px;color:#315d7c;background:#f4f9fd;border-bottom:1px solid #d8e9f5}
      .no-show-table-wrap{overflow:auto;scrollbar-color:#8fb4cc #edf4f8;scrollbar-width:thin}
      .no-show-table-wrap::-webkit-scrollbar{width:9px;height:9px}
      .no-show-table-wrap::-webkit-scrollbar-track{background:#edf4f8}
      .no-show-table-wrap::-webkit-scrollbar-thumb{background:#8fb4cc;border:2px solid #edf4f8;border-radius:999px}
      .no-show-table{width:100%;min-width:0;table-layout:fixed}
      .no-show-table th:nth-child(3),.no-show-table td:nth-child(3),
      .no-show-table th:nth-child(4),.no-show-table td:nth-child(4),
      .no-show-table th:nth-child(6),.no-show-table td:nth-child(6),
      .no-show-table th:nth-child(7),.no-show-table td:nth-child(7){display:none}
      .no-show-detail-row{cursor:pointer}
      .no-show-detail-row:focus-visible{outline:2px solid #1686bf;outline-offset:-2px}
      body.role-app.staff .no-show-details-dialog{width:min(780px,calc(100vw - 32px));max-width:none;max-height:min(90dvh,760px);padding:0;overflow:hidden;color:#244661;background:#fff;border:1px solid #9fc5e1;border-radius:22px;box-shadow:0 22px 58px rgba(0,46,74,.28)}
      .no-show-details-dialog::backdrop{background:rgba(0,30,55,.58);backdrop-filter:blur(2px)}
      .no-show-details-shell{max-height:inherit;display:flex;flex-direction:column}
      .no-show-details-header{min-height:82px;padding:14px 22px;display:flex;align-items:center;justify-content:space-between;gap:16px;color:#fff;background:linear-gradient(105deg,#015b8c,#002e4a)}
      .no-show-details-title-group{min-width:0;display:flex;align-items:center;gap:14px}
      .no-show-details-icon{width:42px;height:42px;flex:none;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:2}
      .no-show-details-divider{width:1px;height:42px;flex:none;background:rgba(255,255,255,.42)}
      .no-show-details-header h2{margin:0;color:#fff;font-size:1.3rem;line-height:1.2}
      .no-show-details-header p{margin:4px 0 0;color:#e7f2fa;font-size:.92rem;line-height:1.3}
      .no-show-details-close{width:40px;height:40px;flex:none;color:#fff;background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.45);border-radius:9px;font-size:1.5rem;line-height:1;cursor:pointer}
      .no-show-details-body{min-height:0;padding:18px;overflow-y:auto;background:#fff}
      .no-show-details-list{margin:0;padding:12px 20px;background:#fff;border:1.5px solid #b5d2e7;border-radius:16px;box-shadow:0 4px 12px rgba(0,46,74,.05)}
      .no-show-details-row{padding:10px 0;display:grid;grid-template-columns:180px minmax(0,1fr);gap:12px;border-bottom:1px solid #e1edf6}
      .no-show-details-row:last-child{border-bottom:0}
      .no-show-details-row dt{color:#244661;font-size:.86rem;font-weight:700;text-transform:uppercase}
      .no-show-details-row dd{margin:0;color:#244661;font-size:.95rem;font-weight:600;line-height:1.4;overflow-wrap:anywhere}
      .no-show-actions{display:flex;flex-wrap:wrap;gap:7px}
      .no-show-actions form{margin:0}
      .no-show-actions small{max-width:180px;white-space:normal}
      .no-show-reason{max-width:250px;white-space:normal!important;overflow-wrap:anywhere}
      body.role-app.staff .no-show-dialog{width:min(540px,calc(100vw - 32px));max-width:none;max-height:90dvh;padding:0;overflow:auto;border:1px solid #9fc5e1;border-radius:17px;box-shadow:0 20px 50px rgba(0,46,74,.25)}
      body.role-app.staff .no-show-dialog::backdrop{background:rgba(0,30,55,.55)}
      .no-show-dialog .panel-header{position:sticky;top:0;z-index:1}
      .no-show-dialog-content{padding:18px;display:grid;gap:13px}
      .no-show-dialog-content .field{display:grid;gap:6px}
      .no-show-dialog-content input,.no-show-dialog-content select,.no-show-dialog-content textarea{width:100%;min-height:42px;padding:9px 11px;color:#092947;background:#fff;border:1px solid #bed4e5;border-radius:8px;font:inherit}
      .no-show-dialog-actions{display:flex;justify-content:flex-end;gap:8px}
      .no-show-contact small{display:block;color:#42637e;white-space:normal}
      @media(max-width:700px){body.role-app.staff .no-show-details-dialog{max-height:90dvh}.no-show-details-header{min-height:72px;padding:10px 13px}.no-show-details-icon{width:34px;height:34px}.no-show-details-divider{height:34px}.no-show-details-header h2{font-size:1.1rem}.no-show-details-header p{font-size:.82rem}.no-show-details-body{padding:12px}.no-show-details-list{padding:8px 14px}.no-show-details-row{grid-template-columns:120px minmax(0,1fr);gap:8px;padding:9px 0}}
      @media(max-width:480px){.no-show-details-header{padding:10px 12px}.no-show-details-title-group{gap:9px}.no-show-details-icon{width:30px;height:30px}.no-show-details-divider{height:32px}.no-show-details-header h2{font-size:1.05rem}.no-show-details-header p{font-size:.78rem}.no-show-details-close{width:34px;height:34px}.no-show-details-row{grid-template-columns:100px minmax(0,1fr);font-size:.8rem}}
    </style>
    <?php if ($error !== ''): ?><div class="notice error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <?php if ($success !== ''): ?><div class="notice success" role="status"><?= e($success) ?></div><?php endif; ?>
    <section class="panel no-show-panel" aria-labelledby="no-show-heading">
      <div class="panel-header"><h2 id="no-show-heading">No-Shows / Needs Reschedule</h2><span class="data-count"><?= count($appointments) ?> appointment<?= count($appointments) === 1 ? '' : 's' ?></span></div>
      <p class="no-show-intro">Overdue scheduled appointments are automatically marked No Show after the 15-minute grace period. After an owner requests a new time, review it under <a href="appointments.php?reschedule=1">Appointments &gt; Reschedule requests</a> to approve, reject, or cancel.</p>
      <div class="table-wrap no-show-table-wrap">
        <table class="records-table no-show-table">
          <thead><tr><th>Pet</th><th>Owner</th><th>Owner contact</th><th>Assigned provider</th><th>Original date &amp; time</th><th>No-show reason</th><th>Marked by</th><th>Actions</th></tr></thead>
          <tbody>
            <?php if (!$appointments): ?>
              <tr><td colspan="8"><div class="empty-state-box"><strong>No No-Show appointments</strong><small>Appointments marked as No Show will appear here for follow-up.</small></div></td></tr>
            <?php else: ?>
              <?php foreach ($appointments as $appointment): ?>
                <tr class="no-show-detail-row" tabindex="0" aria-haspopup="dialog" aria-label="View no-show appointment details">
                  <td><?= e($appointment['pet_name']) ?></td>
                  <td><?= e($appointment['owner_name']) ?></td>
                  <td class="no-show-contact">
                    <small><?= e($appointment['owner_phone'] ?: 'No phone listed') ?></small>
                    <small><?= e($appointment['owner_email'] ?: 'No email listed') ?></small>
                  </td>
                  <td><?= e($appointment['vet_name'] ?: ($appointment['groomer_name'] ?: 'Not assigned')) ?></td>
                  <td><?= e(date('M j, Y g:i A', strtotime((string) $appointment['appointment_date']))) ?></td>
                  <td class="no-show-reason"><?= e($appointment['no_show_reason'] ?: 'No reason recorded') ?></td>
                  <td><?= e($appointment['marked_by'] ?: 'Unknown') ?></td>
                  <td>
                    <div class="no-show-actions">
                      <small>Owner can request to reschedule from their Appointments page.</small>
                      <button class="button secondary small" type="button"
                        data-open-cancel
                        data-appointment-id="<?= (int) $appointment['appointment_id'] ?>"
                        data-pet-name="<?= e($appointment['pet_name']) ?>">Cancel</button>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>

    <dialog class="no-show-details-dialog" id="no-show-details-dialog" aria-labelledby="no-show-details-title" aria-describedby="no-show-details-subtitle">
      <div class="no-show-details-shell">
        <header class="no-show-details-header">
          <div class="no-show-details-title-group">
            <svg class="no-show-details-icon" viewBox="0 0 48 48" aria-hidden="true">
              <path d="M12 7h18l7 7v27H12z"></path>
              <path d="M30 7v8h7M18 23h13M18 29h13M18 35h8"></path>
            </svg>
            <span class="no-show-details-divider" aria-hidden="true"></span>
            <div>
              <h2 id="no-show-details-title">No-show appointment details</h2>
              <p id="no-show-details-subtitle"></p>
            </div>
          </div>
          <button class="no-show-details-close" type="button" aria-label="Close appointment details" data-close-no-show-details>&times;</button>
        </header>
        <div class="no-show-details-body">
          <dl class="no-show-details-list" id="no-show-details-list"></dl>
        </div>
      </div>
    </dialog>

    <dialog class="no-show-dialog" id="no-show-reschedule-dialog" aria-labelledby="no-show-reschedule-title">
      <form method="post">
        <div class="panel-header"><h2 id="no-show-reschedule-title">Reschedule appointment</h2></div>
        <div class="no-show-dialog-content">
          <p>Choose an available time for <strong id="no-show-reschedule-pet"></strong>. The clinic will check the veterinarian’s schedule, leave, breaks, holidays, qualifications, and overlapping visits.</p>
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="reschedule">
          <input type="hidden" name="appointment_id" id="no-show-reschedule-id">
          <label class="field">New date and time <input type="datetime-local" name="appointment_datetime" min="<?= e($minimumRescheduleDateTime) ?>" required></label>
          <label class="field">Veterinarian
            <select name="vet_id" id="no-show-vet-select" required>
              <?php foreach ($veterinarians as $vet): ?>
                <option value="<?= (int) $vet['vet_id'] ?>"><?= e($vet['full_name']) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label class="field">Reschedule note <input type="text" name="reason" maxlength="255" placeholder="Optional"></label>
          <div class="no-show-dialog-actions">
            <button class="button secondary" type="button" data-close-no-show-dialog>Keep as No Show</button>
            <button class="button" type="submit">Confirm reschedule</button>
          </div>
        </div>
      </form>
    </dialog>

    <dialog class="no-show-dialog" id="no-show-cancel-dialog" aria-labelledby="no-show-cancel-title">
      <form method="post">
        <div class="panel-header"><h2 id="no-show-cancel-title">Cancel appointment</h2></div>
        <div class="no-show-dialog-content">
          <p>Cancel the missed appointment for <strong id="no-show-cancel-pet"></strong>?</p>
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="cancel">
          <input type="hidden" name="appointment_id" id="no-show-cancel-id">
          <label class="field">Reason <textarea name="reason" maxlength="255" rows="3" required></textarea></label>
          <div class="no-show-dialog-actions">
            <button class="button secondary" type="button" data-close-no-show-dialog>Keep as No Show</button>
            <button class="button" type="submit">Confirm cancellation</button>
          </div>
        </div>
      </form>
    </dialog>
    <script>
      (function () {
        var detailsDialog = document.getElementById('no-show-details-dialog');
        var detailsSubtitle = document.getElementById('no-show-details-subtitle');
        var detailsList = document.getElementById('no-show-details-list');
        function openNoShowDetails(row) {
          var headers = Array.prototype.slice.call(row.closest('table').querySelectorAll('thead th'));
          var cells = Array.prototype.slice.call(row.querySelectorAll('td'));
          var petName = cells.length ? cells[0].textContent.trim() : '';
          var visitDate = cells.length > 4 ? cells[4].textContent.trim() : '';
          detailsSubtitle.textContent = [petName, visitDate].filter(Boolean).join(' · ');
          detailsList.replaceChildren();
          headers.forEach(function (header, index) {
            if (!cells[index] || header.textContent.trim().toLowerCase() === 'actions') return;
            var detailRow = document.createElement('div');
            detailRow.className = 'no-show-details-row';
            var label = document.createElement('dt');
            label.textContent = header.textContent.trim();
            var value = document.createElement('dd');
            value.textContent = cells[index].textContent.trim().replace(/\s+/g, ' ');
            detailRow.append(label, value);
            detailsList.appendChild(detailRow);
          });
          detailsDialog.showModal();
        }
        document.querySelectorAll('.no-show-detail-row').forEach(function (row) {
          row.addEventListener('click', function (event) {
            if (event.target.closest('button, a, input, select, textarea, form, label')) return;
            openNoShowDetails(row);
          });
          row.addEventListener('keydown', function (event) {
            if (event.target !== row || (event.key !== 'Enter' && event.key !== ' ')) return;
            event.preventDefault();
            openNoShowDetails(row);
          });
        });
        detailsDialog.querySelector('[data-close-no-show-details]').addEventListener('click', function () {
          detailsDialog.close();
        });
        detailsDialog.addEventListener('click', function (event) {
          if (event.target === detailsDialog) detailsDialog.close();
        });

        var rescheduleDialog = document.getElementById('no-show-reschedule-dialog');
        var cancelDialog = document.getElementById('no-show-cancel-dialog');
        document.querySelectorAll('[data-open-reschedule]').forEach(function (button) {
          button.addEventListener('click', function () {
            document.getElementById('no-show-reschedule-id').value = button.dataset.appointmentId;
            document.getElementById('no-show-vet-select').value = button.dataset.vetId;
            document.getElementById('no-show-reschedule-pet').textContent = button.dataset.petName;
            rescheduleDialog.showModal();
          });
        });
        document.querySelectorAll('[data-open-cancel]').forEach(function (button) {
          button.addEventListener('click', function () {
            document.getElementById('no-show-cancel-id').value = button.dataset.appointmentId;
            document.getElementById('no-show-cancel-pet').textContent = button.dataset.petName;
            cancelDialog.showModal();
          });
        });
        document.querySelectorAll('[data-close-no-show-dialog]').forEach(function (button) {
          button.addEventListener('click', function () {
            var dialog = button.closest('dialog');
            if (dialog) dialog.close();
          });
        });
        [rescheduleDialog, cancelDialog].forEach(function (dialog) {
          dialog.addEventListener('click', function (event) {
            if (event.target === dialog) dialog.close();
          });
        });
      })();
    </script>
    <?php
});
