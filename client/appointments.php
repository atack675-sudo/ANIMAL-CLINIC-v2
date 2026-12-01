<?php
// client/appointments.php - upcoming and past appointments, cancel
require_once __DIR__ . '/client_layout.php';
require_once __DIR__ . '/../includes/audit_log.php';
require_once __DIR__ . '/../includes/appointment_availability.php';
require_once __DIR__ . '/../includes/appointment_history.php';
$c = client_boot();
$pdo = $c['pdo'];

$clientAction = posted_string('action');
if (!$c['dbError'] && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $clientAction === 'cancel') {
    $id = filter_var(posted_string('appointment_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    try {
        if (!csrf_valid(posted_string('csrf')) || $id === false) {
            throw new InvalidArgumentException('Invalid appointment action.');
        }

        $pdo->beginTransaction();
        $appointmentStatement = $pdo->prepare(
            "SELECT a.appointment_id, a.vet_id, a.status, p.owner_id, p.pet_name,
                    EXISTS (
                        SELECT 1
                        FROM AppointmentServices aps
                        JOIN Services s ON s.service_id = aps.service_id
                        WHERE aps.appointment_id = a.appointment_id
                          AND COALESCE(s.service_category, '') <> 'Grooming & Hygiene'
                    ) AS has_veterinary_service
             FROM Appointments a
             JOIN Pets p ON p.pet_id = a.pet_id
             WHERE a.appointment_id = ? AND p.owner_id = ?
               AND a.status IN ('Pending','Scheduled')
             FOR UPDATE"
        );
        $appointmentStatement->execute([(int) $id, (int) $c['ownerId']]);
        $appointment = $appointmentStatement->fetch();
        if (!$appointment) {
            throw new InvalidArgumentException('That appointment cannot be cancelled.');
        }

        $pdo->prepare("UPDATE Appointments SET status = 'Cancelled' WHERE appointment_id = ?")
            ->execute([(int) $id]);
        audit_log_record($pdo, (int) $c['userId'], 'appointment.cancelled', 'appointment', (int) $id, 'Cancelled by pet owner.');
        $notice = 'Appointment #' . (int) $id . ' for ' . $appointment['pet_name'] . ' was cancelled by the pet owner.';
        $recipients = array_merge(
            notification_role_users($pdo, 'staff'),
            notification_role_users($pdo, 'admin')
        );
        notification_send_users(
            $pdo,
            $recipients,
            'appointment',
            'Appointment cancelled by client',
            $notice,
            'staff/staff/appointments.php',
            'client_cancelled_' . (int) $id
        );
        if ($appointment['status'] !== 'Pending' && (int) $appointment['has_veterinary_service'] === 1) {
            notification_send_users(
                $pdo,
                notification_vet_users($pdo, $appointment['vet_id'] ? (int) $appointment['vet_id'] : null),
                'appointment',
                'Appointment cancelled',
                $notice,
                'vet/appointments.php',
                'client_cancelled_vet_' . (int) $id
            );
        }
        notification_send_users(
            $pdo,
            notification_owner_users($pdo, (int) $c['ownerId']),
            'appointment',
            'Appointment cancelled',
            'Your appointment for ' . $appointment['pet_name'] . ' has been cancelled.',
            'client/appointments.php',
            'client_cancelled_owner_' . (int) $id
        );
        $pdo->commit();
        header('Location: appointments.php?ok=cancelled');
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Client appointment action failed: ' . $ex->getMessage());
        header('Location: appointments.php?error=cancel_failed');
    }
    exit;
}

$clientNoShowMessage = (string) ($_SESSION['client_no_show_message'] ?? '');
$clientNoShowError = (string) ($_SESSION['client_no_show_error'] ?? '');
unset($_SESSION['client_no_show_message'], $_SESSION['client_no_show_error']);

if (!$c['dbError'] && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    && in_array($clientAction, ['reschedule_no_show', 'cancel_no_show'], true)) {
    $id = filter_var(posted_string('appointment_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    try {
        if (!csrf_valid(posted_string('csrf')) || $id === false) {
            throw new InvalidArgumentException('Invalid appointment action.');
        }

        $pdo->beginTransaction();
        $ownerLock = $pdo->prepare('SELECT owner_id FROM PetOwners WHERE owner_id = ? FOR UPDATE');
        $ownerLock->execute([(int) $c['ownerId']]);
        if (!$ownerLock->fetchColumn()) {
            throw new InvalidArgumentException('Your owner account could not be verified.');
        }
        $appointmentStatement = $pdo->prepare(
            "SELECT a.appointment_id, a.pet_id, a.vet_id, a.appointment_date, a.duration_minutes, a.status,
                    p.owner_id, p.pet_name, o.full_name AS owner_name
             FROM Appointments a
             JOIN Pets p ON p.pet_id = a.pet_id
             JOIN PetOwners o ON o.owner_id = p.owner_id
             WHERE a.appointment_id = ? AND p.owner_id = ?
               AND a.status = 'No Show' AND a.archived_at IS NULL AND p.archived_at IS NULL
             FOR UPDATE"
        );
        $appointmentStatement->execute([(int) $id, (int) $c['ownerId']]);
        $appointment = $appointmentStatement->fetch();
        if (!$appointment) {
            throw new InvalidArgumentException('That No Show appointment cannot be changed.');
        }

        if ($clientAction === 'cancel_no_show') {
            $reason = 'Cancelled by pet owner after No Show.';
            $update = $pdo->prepare(
                "UPDATE Appointments
                 SET status = 'Cancelled', cancellation_reason = ?
                 WHERE appointment_id = ? AND status = 'No Show'"
            );
            $update->execute([$reason, (int) $id]);
            if ($update->rowCount() !== 1) {
                throw new InvalidArgumentException('This appointment has already changed. Refresh and try again.');
            }
            appointment_record_status_history($pdo, (int) $id, 'No Show', 'Cancelled', (int) $c['userId'], $reason);
            audit_log_record(
                $pdo,
                (int) $c['userId'],
                'appointment.cancelled',
                'appointment',
                (int) $id,
                'No Show -> Cancelled: ' . $reason
            );
            $notice = $appointment['pet_name'] . ' appointment #' . (int) $id . ' was cancelled by the pet owner after a No Show.';
            $recipients = array_merge(
                notification_role_users($pdo, 'staff'),
                notification_role_users($pdo, 'admin')
            );
            $sent = notification_send_users(
                $pdo,
                $recipients,
                'appointment',
                'No Show appointment cancelled',
                $notice,
                'staff/staff/appointments.php',
                'client_no_show_cancelled_' . (int) $id
            );
            if ($recipients && $sent !== count(array_unique(array_map('intval', $recipients)))) {
                throw new RuntimeException('Staff could not be notified about the cancellation.');
            }
            $clientNoShowMessage = 'Your appointment was cancelled.';
        } else {
            $dateTimeValue = posted_string('appointment_datetime');
            $visitAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $dateTimeValue);
            $dateErrors = DateTimeImmutable::getLastErrors();
            if (!$visitAt || $visitAt->format('Y-m-d\TH:i') !== $dateTimeValue
                || (is_array($dateErrors) && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))) {
                throw new InvalidArgumentException('Choose a valid new date and time.');
            }
            $vetId = (int) ($appointment['vet_id'] ?? 0);
            if ($vetId < 1) {
                throw new InvalidArgumentException('A veterinarian is not assigned to this appointment. Please contact the clinic.');
            }
            appointment_assert_veterinary_slot(
                $pdo,
                (int) $id,
                (int) $appointment['owner_id'],
                (int) $appointment['pet_id'],
                $vetId,
                $visitAt,
                (int) $appointment['duration_minutes']
            );

            $previousDate = (string) $appointment['appointment_date'];
            $newDate = $visitAt->format('Y-m-d H:i:s');
            $reason = 'Client requested reschedule after No Show.';
            $update = $pdo->prepare(
                "UPDATE Appointments
             SET appointment_date = ?, status = 'Pending', is_reschedule_request = 1, approved_at = NULL
                 WHERE appointment_id = ? AND status = 'No Show'"
            );
            $update->execute([$newDate, (int) $id]);
            if ($update->rowCount() !== 1) {
                throw new InvalidArgumentException('This appointment has already changed. Refresh and try again.');
            }
            $pdo->prepare(
                'INSERT INTO AppointmentReschedules
                    (appointment_id, previous_vet_id, previous_date, new_vet_id, new_date, requested_by_user_id, reason)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                (int) $id,
                $vetId,
                $previousDate,
                $vetId,
                $newDate,
                (int) $c['userId'],
                $reason,
            ]);
            appointment_record_status_history($pdo, (int) $id, 'No Show', 'Pending', (int) $c['userId'], $reason);
            audit_log_record(
                $pdo,
                (int) $c['userId'],
                'appointment.reschedule_requested',
                'appointment',
                (int) $id,
                'No Show -> Pending: ' . $previousDate . ' to ' . $newDate . '. ' . $reason
            );
            $notice = $appointment['owner_name'] . ' requested a new time for ' . $appointment['pet_name']
                . ' (appointment #' . (int) $id . ') on ' . $visitAt->format('M j, Y g:i A') . '.';
            $recipients = array_merge(
                notification_role_users($pdo, 'staff'),
                notification_role_users($pdo, 'admin')
            );
            $sent = notification_send_users(
                $pdo,
                $recipients,
                'appointment',
                'No Show reschedule requested',
                $notice,
                'staff/staff/appointments.php',
                'client_no_show_reschedule_' . (int) $id
            );
            if ($recipients && $sent !== count(array_unique(array_map('intval', $recipients)))) {
                throw new RuntimeException('Staff could not be notified about the reschedule request.');
            }
            $clientNoShowMessage = 'Your reschedule request was sent to the clinic for approval.';
        }

        $pdo->commit();
        $_SESSION['client_no_show_message'] = $clientNoShowMessage;
        header('Location: appointments.php#no-show-appointments');
        exit;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Client No Show appointment action failed: ' . $exception->getMessage());
        $_SESSION['client_no_show_error'] = $exception instanceof InvalidArgumentException
            ? $exception->getMessage()
            : 'The appointment could not be updated. Please try again.';
        header('Location: appointments.php#no-show-appointments');
        exit;
    }
}

$upcomingVeterinary = $c['dbError'] ? [] : client_upcoming($pdo, $c['ownerId'], 20, 'veterinary');
$upcomingGrooming = $c['dbError'] ? [] : client_upcoming($pdo, $c['ownerId'], 20, 'grooming');
$pastVeterinary = $c['dbError'] ? [] : client_past($pdo, $c['ownerId'], 50, 'veterinary');
$pastGrooming = $c['dbError'] ? [] : client_past($pdo, $c['ownerId'], 50, 'grooming');
$noShowAppointments = [];
if (!$c['dbError']) {
    try {
        $noShowStatement = $pdo->prepare(
            "SELECT a.appointment_id, a.appointment_date, a.duration_minutes, a.vet_id,
                    p.pet_name, v.full_name AS vet_name
             FROM Appointments a
             JOIN Pets p ON p.pet_id = a.pet_id
             LEFT JOIN Veterinarians v ON v.vet_id = a.vet_id
             WHERE p.owner_id = ? AND a.status = 'No Show'
               AND a.archived_at IS NULL AND p.archived_at IS NULL
               AND EXISTS (
                   SELECT 1 FROM AppointmentServices aps
                   JOIN Services s ON s.service_id = aps.service_id
                   WHERE aps.appointment_id = a.appointment_id
                     AND s.service_category <> 'Grooming & Hygiene'
               )
             ORDER BY a.appointment_date DESC"
        );
        $noShowStatement->execute([(int) $c['ownerId']]);
        $noShowAppointments = $noShowStatement->fetchAll();
    } catch (Throwable $exception) {
        error_log('Client No Show appointments query failed: ' . $exception->getMessage());
        $clientNoShowError = 'No-Show appointment information is temporarily unavailable.';
    }
}
$minimumRescheduleDateTime = appointment_earliest_veterinary_slot()->format('Y-m-d\TH:i');
client_header($c, 'Appointments', 'Keep upcoming visits and appointment history organized', 'appointments');
?>
    <style>
      .appointment-service-preview{display:block;max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
      .appointment-datetime-cell{white-space:normal!important;line-height:1.35}
      .appointment-datetime-date,.appointment-datetime-cell time{display:block;white-space:nowrap}
      .appointment-groomer-cell{white-space:normal;overflow-wrap:anywhere}
      .pickup-ready-services,.pickup-ready-time{display:block;margin-top:4px;line-height:1.35;white-space:normal}
      .appointment-detail-row{cursor:pointer}
      .appointment-detail-row:focus-visible{outline:2px solid #1686bf;outline-offset:-2px}
      .appointment-workspace{height:min(660px,calc(100vh - 160px));min-height:480px;padding:12px;display:flex;flex-direction:column;box-sizing:border-box}
      .appointment-tabs{flex:none;margin:0 2px;padding:12px 2px;display:flex;align-items:center;gap:8px;overflow-x:auto;scrollbar-color:#b8d2e5 #eef5fa;scrollbar-width:thin}
      .appointment-tabs button{min-height:38px;padding:9px 15px;flex:0 0 auto;color:#0b4c78;background:#e6f0f8;border:0;border-radius:999px;font:inherit;font-size:.8rem;font-weight:700;line-height:1.2;white-space:nowrap;cursor:pointer;transition:background-color .15s ease,color .15s ease}
      .appointment-tabs button[aria-selected="true"]{color:#fff;background:#015b8c}
      .appointment-tabs button:hover,.appointment-tabs button:focus-visible{color:#fff;background:#01517d}
      .appointment-tabs button:focus-visible{outline:3px solid rgba(2,132,199,.35);outline-offset:2px}
      .appointment-tabpanel{flex:1;min-height:0}
      .appointment-category-card{height:100%;min-height:0;display:flex;flex-direction:column;overflow:hidden;background:#fff;border:1px solid #cbdfee;border-radius:11px}
      .appointment-category-card>.panel-header{flex:none;border-radius:0}
      .appointment-category-tools{flex:none;padding:11px 14px 0;background:#f2f8fc;border-bottom:1px solid #cbdfee}
      .appointment-category-tools .client-search{margin:0 0 11px}
      body.client-app .appointment-workspace .appointment-table-wrap{flex:1;height:auto;min-height:0;max-height:none;margin:0;overflow-x:auto;overflow-y:scroll;overscroll-behavior:contain;border:0;border-radius:0;box-shadow:none;scrollbar-color:#8fb4cc #edf4f8;scrollbar-width:thin}
      .appointment-table-wrap::-webkit-scrollbar{width:9px;height:9px}
      .appointment-table-wrap::-webkit-scrollbar-track{background:#edf4f8}
      .appointment-table-wrap::-webkit-scrollbar-thumb{background:#8fb4cc;border:2px solid #edf4f8;border-radius:999px}
      body.client-app .appointment-workspace .appointment-table-wrap>.appointment-table{min-width:760px}
      body.client-app .appointment-details-dialog{width:min(840px,calc(100vw - 32px));max-width:none;max-height:min(92dvh,760px);padding:0;overflow:hidden;color:#244661;background:#fff;border:1px solid #9fc5e1;border-radius:22px;box-shadow:0 22px 58px rgba(0,46,74,.28)}
      body.client-app .appointment-details-dialog::backdrop{background:rgba(0,30,55,.58);backdrop-filter:blur(2px)}
      body.client-app .appointment-details-dialog-shell{max-height:inherit;display:flex;flex-direction:column}
      body.client-app .appointment-details-header{min-height:88px;padding:15px 24px;display:flex;align-items:center;justify-content:space-between;gap:16px;color:#fff;background:linear-gradient(105deg,#015b8c,#002e4a)}
      body.client-app .appointment-details-title-group{min-width:0;display:flex;align-items:center;gap:16px}
      body.client-app .appointment-details-title-icon{width:46px;height:46px;flex:none;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:2}
      body.client-app .appointment-details-title-divider{width:1px;height:44px;flex:none;background:rgba(255,255,255,.42)}
      body.client-app .appointment-details-header h2{margin:0;color:#fff;font-size:1.4rem;line-height:1.2}
      body.client-app .appointment-details-header p{margin:4px 0 0;color:#e7f2fa;font-size:.95rem;line-height:1.3}
      body.client-app .appointment-details-close{width:40px;height:40px;flex:none;color:#fff;background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.45);border-radius:9px;font-size:1.5rem;line-height:1;cursor:pointer}
      body.client-app .appointment-details-body{min-height:0;flex:1 1 auto;padding:18px;overflow-y:auto;display:grid;grid-template-columns:220px minmax(0,1fr);gap:14px;background:#fff}
      body.client-app .appointment-detail-sidebar{min-width:0;display:grid;align-content:start;gap:12px}
      body.client-app .appointment-detail-photo-card{width:100%;height:190px;overflow:hidden;background:#f1f7fc;border:1.5px solid #7694af;border-radius:18px}
      body.client-app .appointment-detail-pet-photo,body.client-app .appointment-detail-pet-fallback{width:100%;height:100%;display:grid;place-items:center;object-fit:cover;color:#244661;background:#e5f1f8;font-size:2rem;font-weight:400}
      body.client-app .appointment-detail-pet-photo{display:block}
      body.client-app .appointment-detail-status-block{padding:0 2px;color:#244661}
      body.client-app .appointment-detail-status-heading{margin:0 0 6px;padding-bottom:4px;color:#244661;border-bottom:1px solid #b5d2e7;font-size:.94rem;font-weight:700;line-height:1.25;text-transform:uppercase}
      body.client-app .appointment-detail-status{min-height:34px;padding:6px 10px;display:inline-flex;align-items:center;gap:8px;color:#155c86;background:#e2f2fc;border-radius:999px;font-size:.84rem;font-weight:700;line-height:1.25}
      body.client-app .appointment-detail-status svg{width:19px;height:19px;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:2}
      body.client-app .appointment-detail-payment-reference{max-width:100%;min-height:34px;padding:6px 10px;display:inline-flex;align-items:center;color:#155c86;background:#e2f2fc;border-radius:999px;font-size:.82rem;font-weight:700;line-height:1.3;overflow-wrap:anywhere;word-break:break-word}
      body.client-app .appointment-detail-main{min-width:0;padding:20px 24px;background:#fff;border:1.5px solid #b5d2e7;border-radius:18px;box-shadow:0 4px 12px rgba(0,46,74,.05)}
      body.client-app .appointment-detail-identity-list{display:grid;gap:7px}
      body.client-app .appointment-detail-identity-row{display:grid;grid-template-columns:140px minmax(0,1fr);align-items:baseline;gap:8px;color:#244661;font-size:.95rem;line-height:1.35}
      body.client-app .appointment-detail-identity-label{color:#244661;font-weight:700;text-transform:uppercase}
      body.client-app .appointment-detail-identity-value{min-width:0;color:#244661;font-weight:600;overflow-wrap:anywhere}
      body.client-app .appointment-detail-separator{height:1px;margin:13px 0;background:#9bbbd4;border:0}
      body.client-app .appointment-detail-section-heading{margin:0 0 7px;display:flex;align-items:center;gap:11px;color:#244661;font-size:1.08rem;font-weight:700;line-height:1.3}
      body.client-app .appointment-detail-section-icon{width:36px;height:36px;flex:none;display:grid;place-items:center;color:#fff;background:#0876c9;border-radius:50%}
      body.client-app .appointment-detail-section-icon svg{width:23px;height:23px;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:1.8}
      body.client-app .appointment-detail-list{margin:0;padding-left:27px;display:grid;gap:3px;color:#244661;font-size:.93rem;line-height:1.4;overflow-wrap:anywhere}
      .client-no-show-panel{margin-top:16px}
      .client-no-show-intro{margin:0;padding:13px 16px;color:#725319;background:#fff8e6;border-bottom:1px solid #f0dfb0}
      .client-no-show-table-wrap{overflow:auto;scrollbar-color:#8fb4cc #edf4f8;scrollbar-width:thin}
      .client-no-show-table{min-width:720px}
      .client-no-show-actions{display:flex;flex-wrap:wrap;gap:7px}
      .client-no-show-actions form{margin:0}
      body.client-app .client-no-show-dialog{width:min(500px,calc(100vw - 32px));max-width:none;padding:0;overflow:hidden;border:1px solid #9fc5e1;border-radius:17px;box-shadow:0 20px 50px rgba(0,46,74,.25)}
      body.client-app .client-no-show-dialog::backdrop{background:rgba(0,30,55,.55)}
      .client-no-show-dialog-content{padding:18px;display:grid;gap:13px}
      .client-no-show-dialog-content label{display:grid;gap:6px;color:#244661;font-size:.84rem;font-weight:700}
      .client-no-show-dialog-content input{width:100%;min-height:42px;padding:9px 11px;color:#092947;background:#fff;border:1px solid #bed4e5;border-radius:8px;font:inherit}
      .client-no-show-dialog-actions{display:flex;justify-content:flex-end;gap:8px}
      @media(max-width:760px){.appointment-workspace{height:min(660px,calc(100vh - 140px));min-height:480px}.appointment-tabs{margin:0;padding:10px 0;gap:7px}.appointment-tabs button{padding:9px 12px}}
      @media(max-width:700px){body.client-app .appointment-details-dialog{max-height:90dvh}body.client-app .appointment-details-header{min-height:76px;padding:11px 15px}body.client-app .appointment-details-title-icon{width:38px;height:38px}body.client-app .appointment-details-title-divider{height:38px}body.client-app .appointment-details-header h2{font-size:1.2rem}body.client-app .appointment-details-header p{font-size:.85rem}body.client-app .appointment-details-body{grid-template-columns:minmax(0,1fr);padding:14px;gap:14px}body.client-app .appointment-detail-sidebar{grid-template-columns:160px minmax(0,1fr);align-items:center;gap:14px}body.client-app .appointment-detail-photo-card{height:140px}body.client-app .appointment-detail-main{padding:16px}body.client-app .appointment-detail-identity-row{grid-template-columns:125px minmax(0,1fr);font-size:.9rem}body.client-app .appointment-detail-section-heading{font-size:1rem}body.client-app .appointment-detail-list{font-size:.88rem}}
      @media(max-width:480px){body.client-app .appointment-details-header{padding:10px 12px}body.client-app .appointment-details-title-group{gap:9px}body.client-app .appointment-details-title-icon{width:30px;height:30px}body.client-app .appointment-details-title-divider{height:32px}body.client-app .appointment-details-header h2{font-size:1.05rem}body.client-app .appointment-details-header p{font-size:.78rem}body.client-app .appointment-details-close{width:34px;height:34px}body.client-app .appointment-detail-sidebar{grid-template-columns:112px minmax(0,1fr);gap:10px}body.client-app .appointment-detail-photo-card{height:112px}body.client-app .appointment-detail-status-heading{font-size:.88rem}body.client-app .appointment-detail-status{min-height:34px;padding:6px 10px;font-size:.82rem}body.client-app .appointment-detail-main{padding:13px}body.client-app .appointment-detail-identity-row{grid-template-columns:100px minmax(0,1fr);font-size:.8rem}body.client-app .appointment-detail-list{font-size:.82rem}}
    </style>
        <section class="panel appointment-workspace" aria-label="Appointments">
          <div class="appointment-tabs" role="tablist" aria-label="Appointment categories">
            <button type="button" role="tab" id="tab-upcoming-vet" aria-controls="panel-upcoming-vet" aria-selected="true" tabindex="0">Upcoming veterinary appointments</button>
            <button type="button" role="tab" id="tab-upcoming-grooming" aria-controls="panel-upcoming-grooming" aria-selected="false" tabindex="-1">Upcoming grooming appointments</button>
            <button type="button" role="tab" id="tab-past-vet" aria-controls="panel-past-vet" aria-selected="false" tabindex="-1">Past veterinary appointments</button>
            <button type="button" role="tab" id="tab-past-grooming" aria-controls="panel-past-grooming" aria-selected="false" tabindex="-1">Past grooming appointments</button>
          </div>
          <section class="appointment-tabpanel" id="panel-upcoming-vet" role="tabpanel" aria-labelledby="tab-upcoming-vet">
            <div class="appointment-category-card">
              <div class="panel-header"><h2>Upcoming veterinary appointments</h2><span class="data-count"><?= count($upcomingVeterinary) ?> visits</span></div>
              <div class="appointment-category-tools"><?php client_search('upcoming-vet-search', 'Find a veterinary appointment', 'Search pet, service or status…', 'upcoming-vet-body', 'upcoming-vet-count', 'upcoming-vet-empty'); ?></div>
              <?php appt_table($upcomingVeterinary, true, 'upcoming-vet-body', 'upcoming-vet-empty', 'veterinary'); ?>
            </div>
          </section>
          <section class="appointment-tabpanel" id="panel-upcoming-grooming" role="tabpanel" aria-labelledby="tab-upcoming-grooming" hidden>
            <div class="appointment-category-card">
              <div class="panel-header"><h2>Upcoming grooming appointments</h2><span class="data-count"><?= count($upcomingGrooming) ?> visits</span></div>
              <div class="appointment-category-tools"><?php client_search('upcoming-grooming-search', 'Find a grooming appointment', 'Search pet, service or status…', 'upcoming-grooming-body', 'upcoming-grooming-count', 'upcoming-grooming-empty'); ?></div>
              <?php appt_table($upcomingGrooming, true, 'upcoming-grooming-body', 'upcoming-grooming-empty', 'grooming'); ?>
            </div>
          </section>
          <section class="appointment-tabpanel" id="panel-past-vet" role="tabpanel" aria-labelledby="tab-past-vet" hidden>
            <div class="appointment-category-card">
              <div class="panel-header"><h2>Past veterinary appointments</h2><span class="data-count"><?= count($pastVeterinary) ?> visits</span></div>
              <div class="appointment-category-tools"><?php client_search('past-vet-search', 'Find a past veterinary visit', 'Search pet, service or status…', 'past-vet-body', 'past-vet-count', 'past-vet-empty'); ?></div>
              <?php appt_table($pastVeterinary, false, 'past-vet-body', 'past-vet-empty', 'veterinary'); ?>
            </div>
          </section>
          <section class="appointment-tabpanel" id="panel-past-grooming" role="tabpanel" aria-labelledby="tab-past-grooming" hidden>
            <div class="appointment-category-card">
              <div class="panel-header"><h2>Past grooming appointments</h2><span class="data-count"><?= count($pastGrooming) ?> visits</span></div>
              <div class="appointment-category-tools"><?php client_search('past-grooming-search', 'Find a past grooming visit', 'Search pet, service or status…', 'past-grooming-body', 'past-grooming-count', 'past-grooming-empty'); ?></div>
              <?php appt_table($pastGrooming, false, 'past-grooming-body', 'past-grooming-empty', 'grooming'); ?>
            </div>
          </section>
        </section>
        <?php if ($noShowAppointments || $clientNoShowMessage !== '' || $clientNoShowError !== ''): ?>
        <section class="panel client-no-show-panel" id="no-show-appointments" aria-labelledby="client-no-show-heading">
          <div class="panel-header"><h2 id="client-no-show-heading">Appointments needing attention</h2><span class="data-count"><?= count($noShowAppointments) ?> No Show</span></div>
          <p class="client-no-show-intro">You missed these appointments. Request a new date and time for clinic approval, or cancel the appointment.</p>
          <?php if ($clientNoShowError !== ''): ?><div class="notice error" role="alert"><?= e($clientNoShowError) ?></div><?php endif; ?>
          <?php if ($clientNoShowMessage !== ''): ?><div class="notice ok" role="status"><?= e($clientNoShowMessage) ?></div><?php endif; ?>
          <div class="table-wrap client-no-show-table-wrap">
            <table class="records-table client-no-show-table">
              <thead><tr><th>Original date &amp; time</th><th>Pet</th><th>Veterinarian</th><th>Status</th><th>Actions</th></tr></thead>
              <tbody>
                <?php if (!$noShowAppointments): ?>
                  <tr><td colspan="5"><div class="empty-state-box"><strong>No appointments need attention</strong><small>Your update has been recorded.</small></div></td></tr>
                <?php endif; ?>
                <?php foreach ($noShowAppointments as $appointment): ?>
                  <tr>
                    <td><?= e(date('M j, Y g:i A', strtotime((string) $appointment['appointment_date']))) ?></td>
                    <td><?= e($appointment['pet_name']) ?></td>
                    <td><?= e($appointment['vet_name'] ?: 'Not assigned') ?></td>
                    <td><strong>You missed this appointment</strong></td>
                    <td>
                      <div class="client-no-show-actions">
                        <button class="button small" type="button" data-open-client-reschedule
                          data-appointment-id="<?= (int) $appointment['appointment_id'] ?>"
                          data-pet-name="<?= e($appointment['pet_name']) ?>">Reschedule</button>
                        <form method="post" action="appointments.php" onsubmit="return confirm('Cancel this missed appointment?')">
                          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                          <input type="hidden" name="appointment_id" value="<?= (int) $appointment['appointment_id'] ?>">
                          <input type="hidden" name="action" value="cancel_no_show">
                          <button class="button secondary small" type="submit">Cancel</button>
                        </form>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>
        <?php endif; ?>
        <dialog class="client-no-show-dialog" id="client-no-show-reschedule-dialog" aria-labelledby="client-no-show-reschedule-title">
          <form method="post" action="appointments.php">
            <div class="panel-header"><h2 id="client-no-show-reschedule-title">Request a new appointment time</h2></div>
            <div class="client-no-show-dialog-content">
              <p>Choose a new time for <strong id="client-no-show-pet"></strong>. The clinic will review and approve your request.</p>
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="appointment_id" id="client-no-show-id">
              <input type="hidden" name="action" value="reschedule_no_show">
              <label>New date and time
                <input type="datetime-local" name="appointment_datetime" min="<?= e($minimumRescheduleDateTime) ?>" required>
              </label>
              <div class="client-no-show-dialog-actions">
                <button class="button secondary" type="button" data-close-client-no-show>Keep as No Show</button>
                <button class="button" type="submit">Send request</button>
              </div>
            </div>
          </form>
        </dialog>
        <dialog class="appointment-details-dialog" id="appointment-details-dialog" aria-labelledby="appointment-details-title" aria-describedby="appointment-details-subtitle">
          <div class="appointment-details-dialog-shell">
            <header class="appointment-details-header">
              <div class="appointment-details-title-group">
                <svg class="appointment-details-title-icon" viewBox="0 0 48 48" aria-hidden="true">
                  <path d="M10 8v7M28 8v7M7 15h24M8 11h20a3 3 0 0 1 3 3v12"></path>
                  <path d="M7 15v24a3 3 0 0 0 3 3h12"></path>
                  <circle cx="32" cy="31" r="10"></circle>
                  <path d="M32 25v6l4 2"></path>
                </svg>
                <span class="appointment-details-title-divider" aria-hidden="true"></span>
                <div>
                  <h2 id="appointment-details-title">Appointment details</h2>
                  <p id="appointment-details-subtitle">Full appointment and service information.</p>
                </div>
              </div>
              <button class="appointment-details-close" type="button" aria-label="Close appointment details" data-close-appointment-details>&times;</button>
            </header>
            <div class="appointment-details-body">
              <aside class="appointment-detail-sidebar">
                <div class="appointment-detail-photo-card" id="appointment-detail-photo"></div>
                <section class="appointment-detail-status-block" aria-label="Appointment status">
                  <h3 class="appointment-detail-status-heading">Status</h3>
                  <div>
                    <span class="status appointment-detail-status" id="appointment-detail-status">
                      <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"></rect><path d="M7 3v4M17 3v4M3 10h18M8 14h.01M12 14h.01M16 14h.01M8 18h.01M12 18h.01"></path></svg>
                      <span id="appointment-detail-status-text"></span>
                    </span>
                  </div>
                </section>
                <section class="appointment-detail-status-block" aria-label="Payment reference">
                  <h3 class="appointment-detail-status-heading">Payment reference</h3>
                  <span class="appointment-detail-payment-reference" id="appointment-detail-payment-reference"></span>
                </section>
              </aside>
              <section class="appointment-detail-main" aria-label="Appointment information">
                <div class="appointment-detail-identity-list" id="appointment-detail-identity"></div>
                <hr class="appointment-detail-separator">
                <section class="appointment-detail-section">
                  <h3 class="appointment-detail-section-heading">
                    <span class="appointment-detail-section-icon" aria-hidden="true">
                      <svg viewBox="0 0 24 24"><circle cx="6" cy="6" r="2"></circle><circle cx="12" cy="4.5" r="2"></circle><circle cx="18" cy="6" r="2"></circle><circle cx="20" cy="11" r="2"></circle><path d="M12 21c-3.5 0-7-2.8-7-6.2S7.5 9 12 9s7.5 2.4 7.5 5.8S15.5 21 12 21Z"></path></svg>
                    </span>
                    <span>Services</span>
                  </h3>
                  <ul class="appointment-detail-list" id="appointment-detail-services"></ul>
                </section>
              </section>
            </div>
          </div>
        </dialog>
        <script>
          (function () {
            var tabs = Array.prototype.slice.call(document.querySelectorAll('.appointment-tabs [role="tab"]'));
            var panels = tabs.map(function (tab) {
              return document.getElementById(tab.getAttribute('aria-controls'));
            });
            function selectTab(index, moveFocus) {
              tabs.forEach(function (tab, tabIndex) {
                var selected = tabIndex === index;
                tab.setAttribute('aria-selected', selected ? 'true' : 'false');
                tab.tabIndex = selected ? 0 : -1;
                panels[tabIndex].hidden = !selected;
              });
              if (moveFocus) tabs[index].focus();
            }
            tabs.forEach(function (tab, index) {
              tab.addEventListener('click', function () { selectTab(index, false); });
              tab.addEventListener('keydown', function (event) {
                var nextIndex = index;
                if (event.key === 'ArrowRight') nextIndex = (index + 1) % tabs.length;
                else if (event.key === 'ArrowLeft') nextIndex = (index + tabs.length - 1) % tabs.length;
                else if (event.key === 'Home') nextIndex = 0;
                else if (event.key === 'End') nextIndex = tabs.length - 1;
                else return;
                event.preventDefault();
                selectTab(nextIndex, true);
              });
            });

            var detailsDialog = document.getElementById('appointment-details-dialog');
            var detailsSubtitle = document.getElementById('appointment-details-subtitle');
            var detailTargets = {
              photo: document.getElementById('appointment-detail-photo'),
              identity: document.getElementById('appointment-detail-identity'),
              status: document.getElementById('appointment-detail-status'),
              statusText: document.getElementById('appointment-detail-status-text'),
              paymentReference: document.getElementById('appointment-detail-payment-reference'),
              services: document.getElementById('appointment-detail-services')
            };

            function appendIdentityRow(list, label, value) {
              var row = document.createElement('div');
              row.className = 'appointment-detail-identity-row';
              var identityLabel = document.createElement('span');
              identityLabel.className = 'appointment-detail-identity-label';
              identityLabel.textContent = label;
              var identityValue = document.createElement('span');
              identityValue.className = 'appointment-detail-identity-value';
              identityValue.textContent = value || 'Not recorded';
              row.append(identityLabel, identityValue);
              list.appendChild(row);
            }

            function fillDetailList(list, values) {
              list.replaceChildren();
              (values.length ? values : ['Not recorded']).forEach(function (value) {
                var item = document.createElement('li');
                item.textContent = value;
                list.appendChild(item);
              });
            }

            function openAppointmentDetails(row) {
              detailTargets.photo.replaceChildren();
              detailTargets.identity.replaceChildren();
              detailTargets.services.replaceChildren();
              detailsSubtitle.textContent = 'Appointment #' + row.dataset.appointmentId + ' - ' + row.dataset.appointmentDate;

              var petName = row.dataset.petName || 'Pet';
              if (row.dataset.photoUrl) {
                var image = document.createElement('img');
                image.className = 'appointment-detail-pet-photo';
                image.alt = 'Photo of ' + petName;
                image.addEventListener('error', function () {
                  var fallback = document.createElement('span');
                  fallback.className = 'appointment-detail-pet-fallback';
                  fallback.setAttribute('aria-hidden', 'true');
                  fallback.textContent = Array.from(petName)[0].toLocaleUpperCase();
                  image.replaceWith(fallback);
                }, { once: true });
                image.src = row.dataset.photoUrl;
                detailTargets.photo.appendChild(image);
              } else {
                var fallback = document.createElement('span');
                fallback.className = 'appointment-detail-pet-fallback';
                fallback.setAttribute('aria-hidden', 'true');
                fallback.textContent = Array.from(petName)[0].toLocaleUpperCase();
                detailTargets.photo.appendChild(fallback);
              }

              appendIdentityRow(detailTargets.identity, 'Pet:', petName);
              appendIdentityRow(detailTargets.identity, 'Owner:', row.dataset.ownerName);
              appendIdentityRow(detailTargets.identity, (row.dataset.providerLabel || 'Provider') + ':', row.dataset.providerName);
              appendIdentityRow(detailTargets.identity, 'Appointment ID:', '#' + row.dataset.appointmentId);
              appendIdentityRow(detailTargets.identity, 'Date & Time:', row.dataset.appointmentDate);
              detailTargets.status.className = 'status appointment-detail-status ' + (row.dataset.statusClass || '');
              detailTargets.statusText.textContent = row.dataset.status || 'Unknown';
              detailTargets.paymentReference.textContent = row.dataset.paymentReference || 'Not recorded yet';

              var services = JSON.parse(row.dataset.detailServices || '[]');
              fillDetailList(detailTargets.services, services);
              detailsDialog.showModal();
            }

            document.querySelectorAll('.appointment-detail-row').forEach(function (row) {
              row.addEventListener('click', function (event) {
                if (event.target.closest('button, a, input, select, textarea, form')) return;
                openAppointmentDetails(row);
              });
              row.addEventListener('keydown', function (event) {
                if (event.target !== row || (event.key !== 'Enter' && event.key !== ' ')) return;
                event.preventDefault();
                openAppointmentDetails(row);
              });
            });

            document.querySelectorAll('[data-close-appointment-details]').forEach(function (button) {
              button.addEventListener('click', function () { detailsDialog.close(); });
            });
            detailsDialog.addEventListener('click', function (event) {
              if (event.target === detailsDialog) detailsDialog.close();
            });
            var noShowDialog = document.getElementById('client-no-show-reschedule-dialog');
            document.querySelectorAll('[data-open-client-reschedule]').forEach(function (button) {
              button.addEventListener('click', function () {
                document.getElementById('client-no-show-id').value = button.dataset.appointmentId;
                document.getElementById('client-no-show-pet').textContent = button.dataset.petName;
                noShowDialog.showModal();
              });
            });
            document.querySelectorAll('[data-close-client-no-show]').forEach(function (button) {
              button.addEventListener('click', function () { noShowDialog.close(); });
            });
            noShowDialog.addEventListener('click', function (event) {
              if (event.target === noShowDialog) noShowDialog.close();
            });
          })();
        </script>
<?php client_footer($c);