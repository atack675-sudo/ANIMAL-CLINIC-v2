<?php
require_once __DIR__ . '/../includes/role_layout.php';
require_once __DIR__ . '/../includes/pet_photos.php';
require_role(['vet']);

const VET_NO_SHOW_GRACE_MINUTES = 15;

$pdo = db();
$userId = (int) $_SESSION['user_id'];
$vetStatement = $pdo->prepare("SELECT vet_id FROM Users WHERE user_id = ? AND `role` = 'vet' AND status = 'active'");
$vetStatement->execute([(int) $_SESSION['user_id']]);
$vetId = (int) $vetStatement->fetchColumn();
if ($vetId < 1) {
    http_response_code(403);
    exit('A veterinarian profile is required.');
}
$error = '';
$success = (string) ($_SESSION['vet_appointments_flash'] ?? '');
unset($_SESSION['vet_appointments_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = posted_string('action');
    $appointmentId = filter_var(posted_string('appointment_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    try {
        if (!csrf_valid(posted_string('csrf')) || $appointmentId === false) {
            throw new InvalidArgumentException('Your session expired or the appointment is invalid. Please try again.');
        }
        if (!in_array($action, ['mark_no_show', 'start_consultation', 'start_vaccination'], true)) {
            throw new InvalidArgumentException('Choose a valid appointment action.');
        }

        $pdo->beginTransaction();
        $appointmentStatement = $pdo->prepare(
            "SELECT a.appointment_id, a.pet_id, a.vet_id, a.appointment_date, a.duration_minutes, a.status,
                    (EXISTS (
                        SELECT 1
                        FROM AppointmentServices vaccine_aps
                        JOIN Services vaccine_service ON vaccine_service.service_id = vaccine_aps.service_id
                        WHERE vaccine_aps.appointment_id = a.appointment_id
                          AND vaccine_service.service_category = 'Vaccinations & Immunization'
                          AND LOWER(vaccine_service.service_name) LIKE '%vaccin%'
                    ) AND NOT EXISTS (
                        SELECT 1
                        FROM AppointmentServices other_aps
                        JOIN Services other_service ON other_service.service_id = other_aps.service_id
                        WHERE other_aps.appointment_id = a.appointment_id
                          AND (
                            other_service.service_category <> 'Vaccinations & Immunization'
                            OR LOWER(other_service.service_name) NOT LIKE '%vaccin%'
                          )
                    )) AS vaccination_only,
                    p.owner_id, p.pet_name, o.full_name AS owner_name
             FROM Appointments a
             JOIN Pets p ON p.pet_id = a.pet_id
             JOIN PetOwners o ON o.owner_id = p.owner_id
             WHERE a.appointment_id = ? AND a.vet_id = ?
               AND a.archived_at IS NULL AND p.archived_at IS NULL
             FOR UPDATE"
        );
        $appointmentStatement->execute([(int) $appointmentId, $vetId]);
        $appointment = $appointmentStatement->fetch();
        if (!$appointment) {
            throw new InvalidArgumentException('This appointment is not assigned to you.');
        }

        if ($action === 'mark_no_show') {
            if ($appointment['status'] !== 'Scheduled') {
                throw new InvalidArgumentException('Only scheduled appointments can be marked as No Show.');
            }
            $appointmentStart = new DateTimeImmutable((string) $appointment['appointment_date']);
            $eligibleAt = $appointmentStart->modify('+' . VET_NO_SHOW_GRACE_MINUTES . ' minutes');
            if (new DateTimeImmutable('now') <= $eligibleAt) {
                throw new InvalidArgumentException('You can mark this appointment as No Show after the 15-minute grace period.');
            }
            $reason = trim(posted_string('reason'));
            if ($reason === '' || mb_strlen($reason) > 255) {
                throw new InvalidArgumentException('Enter a reason of 1 to 255 characters.');
            }

            $update = $pdo->prepare(
                "UPDATE Appointments SET status = 'No Show'
                 WHERE appointment_id = ? AND vet_id = ? AND status = 'Scheduled'"
            );
            $update->execute([(int) $appointmentId, $vetId]);
            if ($update->rowCount() !== 1) {
                throw new InvalidArgumentException('This appointment has already changed. Refresh and try again.');
            }
            appointment_record_status_history($pdo, (int) $appointmentId, 'Scheduled', 'No Show', $userId, $reason);
            role_log(
                $pdo,
                $userId,
                'appointment.no_show',
                'appointment',
                (int) $appointmentId,
                'Scheduled -> No Show'
            );

            $appointmentDate = $appointmentStart->format('M j, Y g:i A');
            $staffRecipients = notification_frontdesk_users($pdo);
            $staffSent = notification_send_users(
                $pdo,
                $staffRecipients,
                'appointment',
                'Client did not show up',
                $appointment['pet_name'] . ' (owner: ' . $appointment['owner_name'] . ') missed the appointment on '
                    . $appointmentDate . '. Reason: ' . $reason,
                'staff/staff/no_shows.php',
                'appointment_no_show_' . (int) $appointmentId
            );
            if ($staffRecipients && $staffSent !== count(array_unique(array_map('intval', $staffRecipients)))) {
                throw new RuntimeException('The staff notification could not be delivered.');
            }

            $ownerRecipients = notification_owner_users($pdo, (int) $appointment['owner_id']);
            $ownerSent = notification_send_users(
                $pdo,
                $ownerRecipients,
                'appointment',
                'You missed an appointment',
                'You missed the appointment for ' . $appointment['pet_name'] . ' on ' . $appointmentDate
                    . '. You can request a reschedule or cancel it from your appointments.',
                'client/appointments.php',
                'appointment_no_show_owner_' . (int) $appointmentId
            );
            if (!$ownerRecipients || $ownerSent !== count(array_unique(array_map('intval', $ownerRecipients)))) {
                throw new RuntimeException('The pet owner notification could not be delivered.');
            }
            $success = 'Appointment marked as No Show.';
        } else {
            $startingVaccination = $action === 'start_vaccination';
            if ($startingVaccination && (int) $appointment['vaccination_only'] !== 1) {
                throw new InvalidArgumentException('This appointment is not a vaccination-only appointment.');
            }
            if ($startingVaccination && $appointment['status'] !== 'Check-in') {
                throw new InvalidArgumentException('Only checked-in vaccination appointments can be started.');
            }
            $appointmentDate = new DateTimeImmutable((string) $appointment['appointment_date']);
            if ($startingVaccination && $appointmentDate > new DateTimeImmutable('now')) {
                throw new InvalidArgumentException('Vaccination can only be started at or after the appointment time.');
            }
            if (!$startingVaccination && !in_array($appointment['status'], ['Waiting', 'Check-in'], true)) {
                throw new InvalidArgumentException('Only waiting or checked-in appointments can start a consultation.');
            }
            $vetLock = $pdo->prepare('SELECT vet_id FROM Veterinarians WHERE vet_id = ? FOR UPDATE');
            $vetLock->execute([$vetId]);
            if (!$vetLock->fetchColumn()) {
                throw new InvalidArgumentException('A veterinarian profile is required.');
            }
            $activeConsultation = $pdo->prepare(
                "SELECT appointment_id FROM Appointments
                 WHERE vet_id = ? AND appointment_id <> ? AND status = 'In Consultation'
                   AND archived_at IS NULL
                 LIMIT 1 FOR UPDATE"
            );
            $activeConsultation->execute([$vetId, (int) $appointmentId]);
            if ($activeConsultation->fetchColumn()) {
                throw new InvalidArgumentException('Finish the current consultation before starting another one.');
            }
            $update = $pdo->prepare(
                "UPDATE Appointments SET status = 'In Consultation'
                 WHERE appointment_id = ? AND vet_id = ? AND status IN ('Waiting', 'Check-in')"
            );
            $update->execute([(int) $appointmentId, $vetId]);
            if ($update->rowCount() !== 1) {
                throw new InvalidArgumentException('This appointment has already changed. Refresh and try again.');
            }
            appointment_record_status_history(
                $pdo,
                (int) $appointmentId,
                (string) $appointment['status'],
                'In Consultation',
                $userId,
                $startingVaccination ? 'Vaccination started by veterinarian.' : 'Consultation started by veterinarian.',
            );
            role_log(
                $pdo,
                $userId,
                $startingVaccination ? 'appointment.vaccination_started' : 'appointment.consultation_started',
                'appointment',
                (int) $appointmentId,
                $appointment['status'] . ' -> In Consultation'
            );
            role_notify_owner(
                $pdo,
                (int) $appointment['owner_id'],
                'appointment',
                $startingVaccination ? 'Vaccination started' : 'Consultation started',
                'The ' . ($startingVaccination ? 'vaccination' : 'consultation') . ' for ' . $appointment['pet_name'] . ' has started.',
                'client/appointments.php',
                ($startingVaccination ? 'vaccination_started_owner_' : 'consult_started_owner_') . (int) $appointmentId
            );
            role_notify_role(
                $pdo,
                'admin',
                'appointment',
                $startingVaccination ? 'Vaccination started' : 'Consultation started',
                'The ' . ($startingVaccination ? 'vaccination' : 'consultation') . ' for ' . $appointment['pet_name'] . ' (appointment #' . (int) $appointmentId . ') has started.',
                'admin/appointments.php',
                ($startingVaccination ? 'vaccination_started_admin_' : 'consult_started_admin_') . (int) $appointmentId
            );
            $success = $startingVaccination ? 'Vaccination started.' : 'Consultation started.';
        }

        $pdo->commit();
        $_SESSION['vet_appointments_flash'] = $success;
        header('Location: appointments.php');
        exit;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Vet appointment action: ' . $exception->getMessage());
        $error = $exception instanceof InvalidArgumentException
            ? $exception->getMessage()
            : 'The appointment action could not be completed. Please try again.';
    }
}

role_render('vet', ['appointments'], 'My Appointments', 'Appointments assigned to you', function (array $context) use ($pdo, $vetId, $error, $success): void {
    $statement = $pdo->prepare(
        "SELECT a.appointment_id, a.appointment_date, a.duration_minutes, a.status, a.client_notes,
                p.pet_id, p.pet_name, p.species, p.breed, p.photo_updated_at,
                o.full_name AS owner_name,
                (EXISTS (
                    SELECT 1
                    FROM AppointmentServices vaccine_aps
                    JOIN Services vaccine_service ON vaccine_service.service_id = vaccine_aps.service_id
                    WHERE vaccine_aps.appointment_id = a.appointment_id
                      AND vaccine_service.service_category = 'Vaccinations & Immunization'
                      AND LOWER(vaccine_service.service_name) LIKE '%vaccin%'
                ) AND NOT EXISTS (
                    SELECT 1
                    FROM AppointmentServices other_aps
                    JOIN Services other_service ON other_service.service_id = other_aps.service_id
                    WHERE other_aps.appointment_id = a.appointment_id
                      AND (
                        other_service.service_category <> 'Vaccinations & Immunization'
                        OR LOWER(other_service.service_name) NOT LIKE '%vaccin%'
                      )
                )) AS vaccination_only,
                (SELECT GROUP_CONCAT(s.service_name ORDER BY s.service_name SEPARATOR ', ')
                   FROM AppointmentServices aps
                   JOIN Services s ON s.service_id = aps.service_id
                  WHERE aps.appointment_id = a.appointment_id) AS services
         FROM Appointments a
         JOIN Pets p ON p.pet_id = a.pet_id
         JOIN PetOwners o ON o.owner_id = p.owner_id
         WHERE a.vet_id = ? AND a.archived_at IS NULL AND p.archived_at IS NULL
           AND a.approved_at IS NOT NULL
         ORDER BY (a.appointment_date >= CURRENT_DATE) DESC,
                  CASE WHEN a.appointment_date >= CURRENT_DATE THEN a.appointment_date END ASC,
                  a.appointment_date DESC"
    );
    $statement->execute([$vetId]);
    $appointments = $statement->fetchAll();

    $todayKey = date('Y-m-d');
    $tomorrowKey = date('Y-m-d', strtotime('+1 day'));
    $filters = [
        'all'       => ['label' => 'All', 'count' => 0],
        'today'     => ['label' => 'Today', 'count' => 0],
        'upcoming'  => ['label' => 'Upcoming', 'count' => 0],
        'pending'   => ['label' => 'Pending', 'count' => 0],
        'clinic'    => ['label' => 'In clinic', 'count' => 0],
        'complete'  => ['label' => 'Completed', 'count' => 0],
        'cancelled' => ['label' => 'Cancelled', 'count' => 0],
    ];
    foreach ($appointments as $index => $row) {
        $dateKey = substr((string) $row['appointment_date'], 0, 10);
        $status = (string) $row['status'];
        $groups = ['all'];
        if ($dateKey === $todayKey && $status !== 'Cancelled') {
            $groups[] = 'today';
        }
        if ($dateKey >= $tomorrowKey && in_array($status, ['Pending', 'Scheduled'], true)) {
            $groups[] = 'upcoming';
        }
        if ($status === 'Pending') {
            $groups[] = 'pending';
        }
        if (in_array($status, ['Waiting', 'Check-in', 'In Consultation'], true)) {
            $groups[] = 'clinic';
        }
        if ($status === 'Complete') {
            $groups[] = 'complete';
        }
        if ($status === 'Cancelled') {
            $groups[] = 'cancelled';
        }
        foreach ($groups as $group) {
            $filters[$group]['count']++;
        }
        $appointments[$index]['_groups'] = implode(' ', $groups);
        $appointments[$index]['_date_key'] = $dateKey;
    }
    ?>
    <style>
      .vet-appointments-panel{height:min(760px,calc(100vh - 230px));min-height:540px;display:flex;flex-direction:column;overflow:hidden}
      .vet-appointments-panel>.panel-header{flex:none}
      .vet-appointments-panel>.appt-controls{flex:none;margin:0;padding:12px 18px 10px;background:#f4f9fd;border:0;border-bottom:1px solid #d8e9f5;border-radius:0}
      .appt-filters{display:flex;flex-wrap:wrap;gap:.55rem;margin:0;padding:0 0 12px}
      .appt-filters .button{min-height:40px;padding:7px 12px;display:inline-flex;align-items:center;gap:.5rem;color:#315d7c;background:#fff;border:1px solid #d2e2ee;border-radius:999px;font-size:.8rem}
      .appt-filters .button[aria-pressed="true"]{color:#fff;background:#006a9f;border-color:#006a9f}
      .appt-filters .button:focus-visible,.appt-clear:focus-visible{outline:3px solid rgba(2,132,199,.24);outline-offset:2px}
      .appt-chip-count{min-width:1.55rem;height:1.55rem;padding:0 .4rem;display:inline-grid;place-items:center;color:#48677e;background:#e9f1f7;border-radius:999px;font-size:.74rem;font-weight:700;line-height:1}
      .appt-filters .button[aria-pressed="true"] .appt-chip-count{color:#fff;background:rgba(255,255,255,.2)}
      .appt-toolbar{display:grid;grid-template-columns:minmax(240px,1.4fr) minmax(170px,.8fr) minmax(170px,.8fr) auto;align-items:end;gap:12px}
      .appt-toolbar .field{min-width:0;max-width:none}
      .appt-clear{min-width:82px;min-height:42px}
      .appt-results-count{margin-top:8px;display:flex;justify-content:flex-end}
      body.role-app.vet .vet-appointments-panel .appt-table-wrap{flex:1;min-height:0;max-height:none;height:auto;width:auto;margin:0;overflow-x:auto;overflow-y:scroll;overscroll-behavior:contain;border:1px solid #cbdfee;border-radius:0 0 14px 14px;box-shadow:none;scrollbar-color:#8fb4cc #edf4f8;scrollbar-width:thin}
      .appt-table-wrap::-webkit-scrollbar{width:9px;height:9px}
      .appt-table-wrap::-webkit-scrollbar-track{background:#edf4f8}
      .appt-table-wrap::-webkit-scrollbar-thumb{background:#8fb4cc;border:2px solid #edf4f8;border-radius:999px}
      body.role-app.vet .vet-appointments-panel .appt-table-wrap>.records-table{width:100%;min-width:900px;table-layout:fixed}
      body.role-app.vet .vet-appointments-panel .appt-table-wrap>.records-table tbody td{padding:10px 16px}
      body.role-app.vet .vet-appointments-panel .appt-table-wrap.is-empty>.records-table{height:100%}
      body.role-app.vet .vet-appointments-panel .appt-table-wrap.is-empty>.records-table tbody,
      body.role-app.vet .vet-appointments-panel .appt-table-wrap.is-empty>.records-table .empty-row{height:100%}
      body.role-app.vet .vet-appointments-panel .appt-table-wrap.is-empty>.records-table .empty-row td{height:100%;padding:0;background:#e6f1fb}
      body.role-app.vet .vet-appointments-panel .appt-table-wrap.is-empty .empty-state-box{height:100%;min-height:0;padding:24px;background:#e6f1fb;box-sizing:border-box}
      .appt-detail-row{cursor:pointer}
      .appt-detail-row:focus-visible{outline:2px solid #1686bf;outline-offset:-2px}
      .appt-detail-row:hover td{background:#e6f1fb}
      .appt-when strong{display:block}
      .appt-when small,.appt-service small,.vet-pet-cell small{display:block;opacity:.75}
      .appt-service-preview{display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
      body.role-app.vet .vet-appointment-details-dialog{width:min(800px,calc(100vw - 32px));max-width:none;max-height:min(92dvh,740px);padding:0;overflow:hidden;color:#244661;background:#fff;border:1px solid #9fc5e1;border-radius:22px;box-shadow:0 22px 58px rgba(0,46,74,.28)}
      body.role-app.vet .vet-appointment-details-dialog::backdrop{background:rgba(0,30,55,.58);backdrop-filter:blur(2px)}
      body.role-app.vet .vet-appointment-details-shell{max-height:inherit;display:flex;flex-direction:column}
      body.role-app.vet .vet-appointment-details-header{min-height:84px;padding:14px 22px;display:flex;align-items:center;justify-content:space-between;gap:16px;color:#fff;background:linear-gradient(105deg,#015b8c,#002e4a)}
      body.role-app.vet .vet-appointment-details-title-group{min-width:0;display:flex;align-items:center;gap:14px}
      body.role-app.vet .vet-appointment-details-icon{width:44px;height:44px;flex:none;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:2}
      body.role-app.vet .vet-appointment-details-divider{width:1px;height:42px;flex:none;background:rgba(255,255,255,.42)}
      body.role-app.vet .vet-appointment-details-header h2{margin:0;color:#fff;font-size:1.35rem;line-height:1.2}
      body.role-app.vet .vet-appointment-details-header p{margin:4px 0 0;color:#e7f2fa;font-size:.9rem;line-height:1.3}
      body.role-app.vet .vet-appointment-details-close{width:40px;height:40px;flex:none;color:#fff;background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.45);border-radius:9px;font-size:1.5rem;line-height:1;cursor:pointer}
      body.role-app.vet .vet-appointment-details-body{min-height:0;flex:1 1 auto;padding:16px;overflow-y:auto;display:grid;grid-template-columns:190px minmax(0,1fr);gap:14px;background:#fff}
      body.role-app.vet .vet-appointment-details-sidebar{min-width:0;display:grid;align-content:start;gap:11px}
      body.role-app.vet .vet-appointment-photo-card{width:100%;height:174px;overflow:hidden;background:#f1f7fc;border:1.5px solid #7694af;border-radius:17px}
      body.role-app.vet .vet-appointment-photo,body.role-app.vet .vet-appointment-photo-fallback{width:100%;height:100%;display:grid;place-items:center;object-fit:cover;color:#244661;background:#e5f1f8;font-size:2rem;font-weight:400}
      body.role-app.vet .vet-appointment-photo{display:block}
      body.role-app.vet .vet-appointment-status-block{padding:0 2px;color:#244661}
      body.role-app.vet .vet-appointment-status-heading{margin:0 0 6px;padding-bottom:4px;color:#244661;border-bottom:1px solid #b5d2e7;font-size:.9rem;font-weight:700;line-height:1.25;text-transform:uppercase}
      body.role-app.vet .vet-appointment-status{min-height:34px;padding:6px 10px;display:inline-flex;align-items:center;gap:8px;color:#155c86;background:#e2f2fc;border-radius:999px;font-size:.84rem;font-weight:700;line-height:1.25}
      body.role-app.vet .vet-appointment-status svg{width:19px;height:19px;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:2}
      body.role-app.vet .vet-appointment-details-main{min-width:0;padding:18px 22px;background:#fff;border:1.5px solid #b5d2e7;border-radius:18px;box-shadow:0 4px 12px rgba(0,46,74,.05)}
      body.role-app.vet .vet-appointment-identity-list{display:grid;gap:7px}
      body.role-app.vet .vet-appointment-identity-row{display:grid;grid-template-columns:132px minmax(0,1fr);align-items:baseline;gap:8px;color:#244661;font-size:.92rem;line-height:1.35}
      body.role-app.vet .vet-appointment-identity-label{color:#244661;font-weight:700;text-transform:uppercase}
      body.role-app.vet .vet-appointment-identity-value{min-width:0;color:#244661;font-weight:600;overflow-wrap:anywhere}
      body.role-app.vet .vet-appointment-details-separator{height:1px;margin:12px 0;background:#9bbbd4;border:0}
      body.role-app.vet .vet-appointment-services-heading{margin:0 0 7px;display:flex;align-items:center;gap:10px;color:#244661;font-size:1.05rem;font-weight:700;line-height:1.3}
      body.role-app.vet .vet-appointment-services-icon{width:34px;height:34px;flex:none;display:grid;place-items:center;color:#fff;background:#0876c9;border-radius:50%}
      body.role-app.vet .vet-appointment-services-icon svg{width:22px;height:22px;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:1.8}
      body.role-app.vet .vet-appointment-services-list{margin:0;padding-left:26px;display:grid;gap:3px;color:#244661;font-size:.9rem;line-height:1.4;overflow-wrap:anywhere}
      .appt-day-tag{display:inline-block;margin-bottom:.2rem;font-size:.75rem;font-weight:700}
      .appt-notes{display:block;max-width:26ch;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
      .appt-actions{display:flex;flex-wrap:wrap;gap:.4rem}
      .appt-actions form,.vet-todays-queue form{margin:0}
      .vet-todays-queue{margin-top:16px}
      .vet-todays-queue .table-wrap{overflow-x:auto}
      .vet-todays-queue .records-table{min-width:720px}
      .status.delayed{margin-left:5px;color:#8a4b08;background:#fff0d6}
      body.role-app.vet .vet-no-show-dialog{width:min(480px,calc(100vw - 32px));max-width:none;padding:0;overflow:hidden;border:1px solid #9fc5e1;border-radius:16px;box-shadow:0 20px 50px rgba(0,46,74,.25)}
      body.role-app.vet .vet-no-show-dialog::backdrop{background:rgba(0,30,55,.55)}
      .vet-no-show-form>.panel-header{border-radius:0}
      .vet-no-show-content{padding:18px}
      .vet-no-show-content p{margin:0 0 14px}
      .vet-no-show-content textarea{width:100%;resize:vertical}
      .vet-no-show-actions{margin-top:16px;display:flex;justify-content:flex-end;gap:8px}
      .appt-pager{flex:none;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:.75rem;margin:0;padding:.65rem 1.25rem;color:#315d7c;background:#f4f9fd;border-top:1px solid #d8e9f5;border-radius:0 0 14px 14px}
      .appt-pager[hidden]{display:none}
      .appt-pager-buttons{display:flex;gap:.5rem}
      tr.appt-today td:first-child{box-shadow:inset 3px 0 0 #0284c7}
      tr.appt-cancelled{opacity:.7}
      @media (max-width:760px){.vet-appointments-panel{height:min(760px,calc(100vh - 210px));min-height:480px}.vet-appointments-panel>.appt-controls{padding:10px 12px 8px}body.role-app.vet .vet-appointments-panel .appt-table-wrap{margin:0}body.role-app.vet .vet-appointments-panel .appt-table-wrap>.records-table{min-width:0}.appt-toolbar{grid-template-columns:1fr}.appt-clear{width:100%}.appt-results-count{justify-content:flex-start}.appt-actions{margin-top:.25rem}}
      @media(max-width:700px){body.role-app.vet .vet-appointment-details-dialog{max-height:90dvh}body.role-app.vet .vet-appointment-details-header{min-height:74px;padding:10px 14px}body.role-app.vet .vet-appointment-details-icon{width:38px;height:38px}body.role-app.vet .vet-appointment-details-divider{height:38px}body.role-app.vet .vet-appointment-details-header h2{font-size:1.2rem}body.role-app.vet .vet-appointment-details-body{grid-template-columns:minmax(0,1fr);padding:13px;gap:12px}body.role-app.vet .vet-appointment-details-sidebar{grid-template-columns:145px minmax(0,1fr);align-items:center;gap:12px}body.role-app.vet .vet-appointment-photo-card{height:132px}body.role-app.vet .vet-appointment-details-main{padding:15px}body.role-app.vet .vet-appointment-identity-row{grid-template-columns:120px minmax(0,1fr);font-size:.88rem}}
      @media(max-width:480px){body.role-app.vet .vet-appointment-details-header{padding:9px 11px}body.role-app.vet .vet-appointment-details-title-group{gap:8px}body.role-app.vet .vet-appointment-details-icon{width:30px;height:30px}body.role-app.vet .vet-appointment-details-divider{height:32px}body.role-app.vet .vet-appointment-details-header h2{font-size:1.05rem}body.role-app.vet .vet-appointment-details-header p{font-size:.78rem}body.role-app.vet .vet-appointment-details-close{width:34px;height:34px}body.role-app.vet .vet-appointment-details-sidebar{grid-template-columns:105px minmax(0,1fr);gap:9px}body.role-app.vet .vet-appointment-photo-card{height:105px}body.role-app.vet .vet-appointment-status-heading{font-size:.84rem}body.role-app.vet .vet-appointment-details-main{padding:12px}body.role-app.vet .vet-appointment-identity-row{grid-template-columns:95px minmax(0,1fr);font-size:.79rem}body.role-app.vet .vet-appointment-services-list{font-size:.82rem}}
    </style>

    <section class="panel vet-appointments-panel">
      <div class="panel-header"><h2>Assigned appointments</h2><span class="data-count" id="appt-total"><?= count($appointments) ?> visit<?= count($appointments) === 1 ? '' : 's' ?></span></div>

      <div class="appt-controls">
        <div class="appt-filters" role="group" aria-label="Filter appointments">
          <?php foreach ($filters as $key => $filter): ?>
            <button type="button" class="button" data-appt-filter="<?= e($key) ?>" aria-pressed="<?= $key === 'all' ? 'true' : 'false' ?>">
              <?= e($filter['label']) ?> <span class="appt-chip-count"><?= (int) $filter['count'] ?></span>
            </button>
          <?php endforeach; ?>
        </div>
        <div class="appt-toolbar">
          <label class="field">Search appointments
            <input type="search" id="appt-search" placeholder="Pet, owner, service or status" autocomplete="off">
          </label>
          <label class="field">Status
            <select id="appt-status">
              <option value="">All statuses</option>
              <option value="Pending">Pending</option>
              <option value="Scheduled">Scheduled</option>
              <option value="Waiting">Waiting</option>
              <option value="Check-in">Check-in</option>
              <option value="In Consultation">In consultation</option>
              <option value="Complete">Completed</option>
              <option value="Cancelled">Cancelled</option>
              <option value="Rejected">Rejected</option>
              <option value="No Show">No Show</option>
            </select>
          </label>
          <label class="field">Date
            <input type="date" id="appt-date">
          </label>
          <button class="button secondary appt-clear" type="button" id="appt-clear" aria-label="Clear appointment filters">Clear</button>
        </div>
        <div class="appt-results-count"><span class="table-search-count" id="appt-count" aria-live="polite"></span></div>
      </div>

      <div class="table-wrap data-table-card appt-table-wrap<?= $appointments ? '' : ' is-empty' ?>">
        <table class="records-table" id="appt-table">
          <colgroup><col style="width:15%"><col style="width:19%"><col style="width:17%"><col style="width:23%"><col style="width:12%"><col style="width:14%"></colgroup>
          <thead><tr><th>Date &amp; time</th><th>Pet</th><th>Owner</th><th>Services</th><th>Status</th><th>Actions</th></tr></thead>
          <tbody id="appt-body">
            <?php foreach ($appointments as $appointment): ?>
              <?php
                $photoUrl = pet_photo_url($appointment['photo_updated_at'] ?? null, (int) $appointment['pet_id']);
                $timestamp = strtotime((string) $appointment['appointment_date']);
                $dateKey = $appointment['_date_key'];
                $dayTag = $dateKey === $todayKey ? 'Today' : ($dateKey === $tomorrowKey ? 'Tomorrow' : '');
                $status = (string) $appointment['status'];
                $canConsult = in_array($status, ['Check-in', 'In Consultation'], true);
                $vaccinationOnly = (int) $appointment['vaccination_only'] === 1;
                $appointmentTimeReached = $timestamp !== false && $timestamp <= time();
                $recordHref = 'medical.php?appointment=' . (int) $appointment['appointment_id']
                    . ($vaccinationOnly ? '&tab=vaccines' : '');
                $eligibleForNoShow = $status === 'Scheduled'
                    && new DateTimeImmutable('now') > (new DateTimeImmutable((string) $appointment['appointment_date']))
                        ->modify('+' . VET_NO_SHOW_GRACE_MINUTES . ' minutes');
                $petLine = trim(($appointment['species'] ?? '') . (!empty($appointment['breed']) ? ' · ' . $appointment['breed'] : ''));
                $haystack = mb_strtolower(implode(' ', [
                    $appointment['pet_name'], $appointment['owner_name'], $appointment['services'] ?? '',
                    $status, date('M j Y l g:i A', $timestamp), $petLine,
                ]));
                $rowClass = trim(($dateKey === $todayKey && $status !== 'Cancelled' ? 'appt-today ' : '') . ($status === 'Cancelled' ? 'appt-cancelled ' : '') . 'appt-detail-row');
              ?>
              <tr class="<?= e($rowClass) ?>" tabindex="0" aria-haspopup="dialog" aria-label="View details for appointment #<?= (int) $appointment['appointment_id'] ?>"
                data-appt-row data-groups="<?= e($appointment['_groups']) ?>" data-status="<?= e($status) ?>" data-date="<?= e($dateKey) ?>" data-search="<?= e($haystack) ?>"
                data-detail-id="<?= (int) $appointment['appointment_id'] ?>" data-detail-pet="<?= e($appointment['pet_name']) ?>"
                data-detail-photo="<?= e($photoUrl) ?>" data-detail-owner="<?= e($appointment['owner_name']) ?>"
                data-detail-pet-type="<?= e($petLine) ?>" data-detail-date="<?= e(date('M j, Y g:i A', $timestamp)) ?>"
                data-detail-duration="<?= !empty($appointment['duration_minutes']) ? (int) $appointment['duration_minutes'] : '' ?>"
                data-detail-status="<?= e($status) ?>" data-detail-status-class="<?= e(role_status_class($status)) ?>"
                data-detail-services="<?= e($appointment['services'] ?? '') ?>" data-detail-notes="<?= e($appointment['client_notes'] ?? '') ?>">
                <td class="appt-when" data-label="Date &amp; time">
                  <?php if ($dayTag !== ''): ?><span class="appt-day-tag"><?= e($dayTag) ?></span><?php endif; ?>
                  <strong><?= e(date('M j, Y', $timestamp)) ?></strong>
                  <small><?= e(date('g:i A', $timestamp)) ?><?= !empty($appointment['duration_minutes']) ? ' · ' . (int) $appointment['duration_minutes'] . ' min' : '' ?></small>
                </td>
                <td class="vet-pet-cell" data-label="Pet">
                  <?php if ($photoUrl !== ''): ?>
                    <img class="vet-pet-thumb" src="<?= e($photoUrl) ?>" alt="Photo of <?= e($appointment['pet_name']) ?>" loading="lazy">
                  <?php else: ?>
                    <span class="vet-pet-thumb vet-pet-thumb-empty" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($appointment['pet_name'], 0, 1))) ?></span>
                  <?php endif; ?>
                  <span><strong><?= e($appointment['pet_name']) ?></strong><?php if ($petLine !== ''): ?><small><?= e($petLine) ?></small><?php endif; ?></span>
                </td>
                <td data-label="Owner"><?= e($appointment['owner_name']) ?></td>
                <td class="appt-service" data-label="Services">
                  <span class="appt-service-preview"><?= e($appointment['services'] ?: '—') ?></span>
                  <?php if (!empty($appointment['client_notes'])): ?><small class="appt-notes" title="<?= e($appointment['client_notes']) ?>">Note: <?= e($appointment['client_notes']) ?></small><?php endif; ?>
                </td>
                <td data-label="Status"><span class="status <?= e(role_status_class($status)) ?>"><?= e($status) ?></span></td>
                <td data-label="Actions">
                  <div class="appt-actions">
                    <?php if ($canConsult && $vaccinationOnly && $appointmentTimeReached): ?>
                      <?php if ($status === 'Check-in'): ?>
                        <form method="post">
                          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                          <input type="hidden" name="appointment_id" value="<?= (int) $appointment['appointment_id'] ?>">
                          <input type="hidden" name="action" value="start_vaccination">
                          <button class="button small" type="submit">Start vaccination</button>
                        </form>
                      <?php else: ?>
                        <a class="button small" href="<?= e($recordHref) ?>">Record vaccination</a>
                      <?php endif; ?>
                    <?php elseif ($canConsult && !$vaccinationOnly): ?>
                      <a class="button small" href="<?= e($recordHref) ?>"><?= $status === 'In Consultation' ? 'Continue' : 'Start' ?></a>
                    <?php endif; ?>
                    <?php if ($status === 'In Consultation' && !$vaccinationOnly): ?>
                      <form method="post" action="medical.php">
                        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="appointment_id" value="<?= (int) $appointment['appointment_id'] ?>">
                        <input type="hidden" name="action" value="complete">
                        <button class="button small" type="submit">Complete consultation</button>
                      </form>
                    <?php endif; ?>
                    <?php if ($eligibleForNoShow): ?>
                      <button class="button secondary small" type="button" data-open-no-show="<?= (int) $appointment['appointment_id'] ?>" data-no-show-pet="<?= e($appointment['pet_name']) ?>">Mark as No Show</button>
                    <?php endif; ?>
                    <a class="button secondary small" href="medical.php?pet=<?= (int) $appointment['pet_id'] ?>">History</a>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
            <tr id="appt-empty" class="empty-row" <?= $appointments ? 'hidden' : '' ?>>
              <td colspan="6">
                <div class="empty-state-box">
                  <strong id="appt-empty-title"><?= $appointments ? 'No appointments match' : 'No assigned appointments yet' ?></strong>
                  <small id="appt-empty-text"><?= $appointments ? 'Try a different filter or search term.' : 'Visits assigned to you will appear here, and you will be notified when one is booked, rescheduled or cancelled.' ?></small>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div class="appt-pager" id="appt-pager" <?= count($appointments) > 10 ? '' : 'hidden' ?>>
        <span id="appt-range" aria-live="polite"></span>
        <div class="appt-pager-buttons">
          <button class="button secondary small" type="button" id="appt-prev">Previous</button>
          <button class="button secondary small" type="button" id="appt-next">Next</button>
        </div>
      </div>
    </section>

    <?php
    $queueStatement = $pdo->prepare(
        "SELECT a.appointment_id, a.appointment_date, a.duration_minutes, a.status, p.pet_name, o.full_name AS owner_name,
                (EXISTS (
                    SELECT 1
                    FROM AppointmentServices vaccine_aps
                    JOIN Services vaccine_service ON vaccine_service.service_id = vaccine_aps.service_id
                    WHERE vaccine_aps.appointment_id = a.appointment_id
                      AND vaccine_service.service_category = 'Vaccinations & Immunization'
                      AND LOWER(vaccine_service.service_name) LIKE '%vaccin%'
                ) AND NOT EXISTS (
                    SELECT 1
                    FROM AppointmentServices other_aps
                    JOIN Services other_service ON other_service.service_id = other_aps.service_id
                    WHERE other_aps.appointment_id = a.appointment_id
                      AND (
                        other_service.service_category <> 'Vaccinations & Immunization'
                        OR LOWER(other_service.service_name) NOT LIKE '%vaccin%'
                      )
                )) AS vaccination_only
         FROM Appointments a
         JOIN Pets p ON p.pet_id = a.pet_id
         JOIN PetOwners o ON o.owner_id = p.owner_id
         WHERE a.vet_id = ? AND a.archived_at IS NULL AND p.archived_at IS NULL
           AND a.approved_at IS NOT NULL
           AND a.appointment_date >= CURRENT_DATE
           AND a.appointment_date < DATE_ADD(CURRENT_DATE, INTERVAL 1 DAY)
           AND a.status IN ('In Consultation', 'Waiting', 'Check-in', 'Scheduled')
         ORDER BY CASE a.status
                    WHEN 'In Consultation' THEN 0
                    WHEN 'Waiting' THEN 1
                    WHEN 'Check-in' THEN 1
                    ELSE 2
                  END, a.appointment_date ASC"
    );
    $queueStatement->execute([$vetId]);
    $queueRows = $queueStatement->fetchAll();
    $consultationDelayed = false;
    $now = new DateTimeImmutable('now');
    foreach ($queueRows as $queueRow) {
        if ($queueRow['status'] === 'In Consultation'
            && (new DateTimeImmutable((string) $queueRow['appointment_date']))
                ->modify('+' . max(1, (int) $queueRow['duration_minutes']) . ' minutes') < $now) {
            $consultationDelayed = true;
            break;
        }
    }
    ?>
    <?php if ($error !== ''): ?><div class="notice error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <?php if ($success !== ''): ?><div class="notice success" role="status"><?= e($success) ?></div><?php endif; ?>
    <section class="panel vet-todays-queue" aria-labelledby="vet-todays-queue-title">
      <div class="panel-header"><h2 id="vet-todays-queue-title">Today’s Queue</h2><span class="data-count"><?= count($queueRows) ?> patient<?= count($queueRows) === 1 ? '' : 's' ?></span></div>
      <div class="table-wrap">
        <table class="records-table">
          <thead><tr><th>Queue</th><th>Time</th><th>Pet</th><th>Owner</th><th>Status</th><th>Action</th></tr></thead>
          <tbody>
            <?php if (!$queueRows): ?>
              <tr><td colspan="6"><div class="empty-state-box"><strong>No appointments in today’s queue</strong><small>Waiting, checked-in, active, and scheduled appointments for today will appear here.</small></div></td></tr>
            <?php else: ?>
              <?php foreach ($queueRows as $queueRow): ?>
                <?php
                  $queueStatus = (string) $queueRow['status'];
                  $queueLabel = $queueStatus === 'In Consultation' ? 'Now'
                      : (in_array($queueStatus, ['Waiting', 'Check-in'], true) ? 'Next' : 'Later today');
                  $queueTimestamp = strtotime((string) $queueRow['appointment_date']);
                  $queueAppointmentTimeReached = $queueTimestamp !== false && $queueTimestamp <= time();
                ?>
                <tr>
                  <td><?= e($queueLabel) ?></td>
                  <td><?= e(date('g:i A', strtotime((string) $queueRow['appointment_date']))) ?></td>
                  <td><?= e($queueRow['pet_name']) ?></td>
                  <td><?= e($queueRow['owner_name']) ?></td>
                  <td>
                    <?php if ($queueStatus === 'Scheduled'): ?>
                      <span class="status scheduled">Not arrived yet</span>
                      <?php if ($consultationDelayed): ?><span class="status delayed">Delayed</span><?php endif; ?>
                    <?php else: ?>
                      <span class="status <?= e(role_status_class($queueStatus)) ?>"><?= e($queueStatus) ?></span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?php if ((int) $queueRow['vaccination_only'] === 1
                        && $queueStatus === 'Check-in' && $queueAppointmentTimeReached): ?>
                      <form method="post">
                        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="appointment_id" value="<?= (int) $queueRow['appointment_id'] ?>">
                        <input type="hidden" name="action" value="start_vaccination">
                        <button class="button small" type="submit">Start vaccination</button>
                      </form>
                    <?php elseif ((int) $queueRow['vaccination_only'] !== 1
                        && in_array($queueStatus, ['Waiting', 'Check-in'], true)): ?>
                      <form method="post">
                        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="appointment_id" value="<?= (int) $queueRow['appointment_id'] ?>">
                        <input type="hidden" name="action" value="start_consultation">
                        <button class="button small" type="submit">Start consultation</button>
                      </form>
                    <?php elseif ($queueStatus === 'In Consultation'
                        && ((int) $queueRow['vaccination_only'] !== 1 || $queueAppointmentTimeReached)): ?>
                      <a class="button secondary small" href="medical.php?appointment=<?= (int) $queueRow['appointment_id'] ?><?= (int) $queueRow['vaccination_only'] === 1 ? '&amp;tab=vaccines' : '' ?>"><?= (int) $queueRow['vaccination_only'] === 1 ? 'Record vaccination' : 'Open record' ?></a>
                    <?php elseif ((int) $queueRow['vaccination_only'] !== 1): ?>
                      <span class="muted">—</span>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>

    <dialog class="vet-no-show-dialog" id="vet-no-show-dialog" aria-labelledby="vet-no-show-title">
      <form method="post" class="vet-no-show-form">
        <div class="panel-header"><h2 id="vet-no-show-title">Mark appointment as No Show</h2></div>
        <div class="vet-no-show-content">
          <p>Record a reason for <strong id="vet-no-show-pet"></strong>. This action will notify the owner and staff.</p>
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="appointment_id" id="vet-no-show-appointment-id">
          <input type="hidden" name="action" value="mark_no_show">
          <label class="field">Reason <textarea name="reason" maxlength="255" required rows="3"></textarea></label>
          <div class="vet-no-show-actions">
            <button class="button secondary" type="button" data-close-no-show>Keep scheduled</button>
            <button class="button" type="submit">Confirm No Show</button>
          </div>
        </div>
      </form>
    </dialog>

    <dialog class="vet-appointment-details-dialog" id="vet-appointment-details-dialog" aria-labelledby="vet-appointment-details-title" aria-describedby="vet-appointment-details-subtitle">
      <div class="vet-appointment-details-shell">
        <header class="vet-appointment-details-header">
          <div class="vet-appointment-details-title-group">
            <svg class="vet-appointment-details-icon" viewBox="0 0 48 48" aria-hidden="true">
              <path d="M10 8v7M28 8v7M7 15h24M8 11h20a3 3 0 0 1 3 3v12"></path>
              <path d="M7 15v24a3 3 0 0 0 3 3h12"></path>
              <circle cx="32" cy="31" r="10"></circle>
              <path d="M32 25v6l4 2"></path>
            </svg>
            <span class="vet-appointment-details-divider" aria-hidden="true"></span>
            <div>
              <h2 id="vet-appointment-details-title">Appointment details</h2>
              <p id="vet-appointment-details-subtitle"></p>
            </div>
          </div>
          <button class="vet-appointment-details-close" type="button" aria-label="Close appointment details" data-close-vet-appointment-details>&times;</button>
        </header>
        <div class="vet-appointment-details-body">
          <aside class="vet-appointment-details-sidebar">
            <div class="vet-appointment-photo-card" id="vet-appointment-detail-photo"></div>
            <section class="vet-appointment-status-block" aria-label="Appointment status">
              <h3 class="vet-appointment-status-heading">Status</h3>
              <span class="status vet-appointment-status" id="vet-appointment-detail-status">
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"></rect><path d="M7 3v4M17 3v4M3 10h18M8 14h.01M12 14h.01M16 14h.01M8 18h.01M12 18h.01"></path></svg>
                <span id="vet-appointment-detail-status-text"></span>
              </span>
            </section>
          </aside>
          <section class="vet-appointment-details-main" aria-label="Appointment information">
            <div class="vet-appointment-identity-list" id="vet-appointment-detail-identity"></div>
            <hr class="vet-appointment-details-separator">
            <section>
              <h3 class="vet-appointment-services-heading">
                <span class="vet-appointment-services-icon" aria-hidden="true">
                  <svg viewBox="0 0 24 24"><circle cx="6" cy="6" r="2"></circle><circle cx="12" cy="4.5" r="2"></circle><circle cx="18" cy="6" r="2"></circle><circle cx="20" cy="11" r="2"></circle><path d="M12 21c-3.5 0-7-2.8-7-6.2S7.5 9 12 9s7.5 2.4 7.5 5.8S15.5 21 12 21Z"></path></svg>
                </span>
                <span>Services</span>
              </h3>
              <ul class="vet-appointment-services-list" id="vet-appointment-detail-services"></ul>
            </section>
          </section>
        </div>
      </div>
    </dialog>

    <script>
    (function(){
      var PAGE_SIZE=10;
      var rows=Array.prototype.slice.call(document.querySelectorAll('[data-appt-row]'));
      var chips=Array.prototype.slice.call(document.querySelectorAll('[data-appt-filter]'));
      var search=document.getElementById('appt-search'),statusInput=document.getElementById('appt-status');
      var dateInput=document.getElementById('appt-date');
      var clear=document.getElementById('appt-clear'),count=document.getElementById('appt-count');
      var emptyRow=document.getElementById('appt-empty'),emptyTitle=document.getElementById('appt-empty-title'),emptyText=document.getElementById('appt-empty-text');
      var tableWrap=document.querySelector('.appt-table-wrap');
      var pager=document.getElementById('appt-pager'),range=document.getElementById('appt-range');
      var prev=document.getElementById('appt-prev'),next=document.getElementById('appt-next');
      var detailsDialog=document.getElementById('vet-appointment-details-dialog');
      var noShowDialog=document.getElementById('vet-no-show-dialog');
      var noShowAppointmentId=document.getElementById('vet-no-show-appointment-id');
      var noShowPet=document.getElementById('vet-no-show-pet');
      var detailsSubtitle=document.getElementById('vet-appointment-details-subtitle');
      var detailTargets={
        photo:document.getElementById('vet-appointment-detail-photo'),
        identity:document.getElementById('vet-appointment-detail-identity'),
        status:document.getElementById('vet-appointment-detail-status'),
        statusText:document.getElementById('vet-appointment-detail-status-text'),
        services:document.getElementById('vet-appointment-detail-services')
      };
      var filter='all',page=1;

      function appendIdentityRow(list,label,value){
        var row=document.createElement('div');
        row.className='vet-appointment-identity-row';
        var identityLabel=document.createElement('span');
        identityLabel.className='vet-appointment-identity-label';
        identityLabel.textContent=label;
        var identityValue=document.createElement('span');
        identityValue.className='vet-appointment-identity-value';
        identityValue.textContent=value||'Not recorded';
        row.append(identityLabel,identityValue);
        list.appendChild(row);
      }

      function openAppointmentDetails(row){
        var petName=row.dataset.detailPet||'Pet';
        var appointmentDate=row.dataset.detailDate||'';
        detailTargets.photo.replaceChildren();
        detailTargets.identity.replaceChildren();
        detailTargets.services.replaceChildren();
        detailsSubtitle.textContent='Appointment #'+row.dataset.detailId+' - '+appointmentDate;

        if(row.dataset.detailPhoto){
          var image=document.createElement('img');
          image.className='vet-appointment-photo';
          image.alt='Photo of '+petName;
          image.addEventListener('error',function(){
            var fallback=document.createElement('span');
            fallback.className='vet-appointment-photo-fallback';
            fallback.setAttribute('aria-hidden','true');
            fallback.textContent=Array.from(petName)[0].toLocaleUpperCase();
            image.replaceWith(fallback);
          },{once:true});
          image.src=row.dataset.detailPhoto;
          detailTargets.photo.appendChild(image);
        }else{
          var fallback=document.createElement('span');
          fallback.className='vet-appointment-photo-fallback';
          fallback.setAttribute('aria-hidden','true');
          fallback.textContent=Array.from(petName)[0].toLocaleUpperCase();
          detailTargets.photo.appendChild(fallback);
        }

        appendIdentityRow(detailTargets.identity,'Pet:',petName);
        if(row.dataset.detailPetType)appendIdentityRow(detailTargets.identity,'Pet type:',row.dataset.detailPetType);
        appendIdentityRow(detailTargets.identity,'Owner:',row.dataset.detailOwner);
        appendIdentityRow(detailTargets.identity,'Appointment ID:','#'+row.dataset.detailId);
        appendIdentityRow(detailTargets.identity,'Date & Time:',appointmentDate+(row.dataset.detailDuration?' · '+row.dataset.detailDuration+' min':''));
        if(row.dataset.detailNotes)appendIdentityRow(detailTargets.identity,'Client notes:',row.dataset.detailNotes);
        detailTargets.status.className='status vet-appointment-status '+(row.dataset.detailStatusClass||'');
        detailTargets.statusText.textContent=row.dataset.detailStatus||'Unknown';
        var services=(row.dataset.detailServices||'').split(', ').map(function(service){return service.trim()}).filter(Boolean);
        (services.length?services:['—']).forEach(function(service){
          var item=document.createElement('li');
          item.textContent=service;
          detailTargets.services.appendChild(item);
        });
        detailsDialog.showModal();
      }

      rows.forEach(function(row){
        row.addEventListener('click',function(event){
          if(event.target.closest('button,a,input,select,textarea,form'))return;
          openAppointmentDetails(row);
        });
        row.addEventListener('keydown',function(event){
          if(event.target!==row||(event.key!=='Enter'&&event.key!==' '))return;
          event.preventDefault();
          openAppointmentDetails(row);
        });
      });
      document.querySelectorAll('[data-close-vet-appointment-details]').forEach(function(button){
        button.addEventListener('click',function(){detailsDialog.close()});
      });
      document.querySelectorAll('[data-open-no-show]').forEach(function(button){
        button.addEventListener('click',function(){
          noShowAppointmentId.value=button.dataset.openNoShow;
          noShowPet.textContent=button.dataset.noShowPet||'this patient';
          noShowDialog.showModal();
        });
      });
      document.querySelectorAll('[data-close-no-show]').forEach(function(button){
        button.addEventListener('click',function(){noShowDialog.close()});
      });
      noShowDialog.addEventListener('click',function(event){
        if(event.target===noShowDialog)noShowDialog.close();
      });
      detailsDialog.addEventListener('click',function(event){
        if(event.target===detailsDialog)detailsDialog.close();
      });

      function render(){
        var term=search.value.trim().toLowerCase();
        var selectedStatus=statusInput.value;
        var selectedDate=dateInput.value;
        var matches=rows.filter(function(row){
          var inGroup=(' '+row.dataset.groups+' ').indexOf(' '+filter+' ')!==-1;
          var onStatus=!selectedStatus||row.dataset.status===selectedStatus;
          var onDate=!selectedDate||row.dataset.date===selectedDate;
          return inGroup&&onStatus&&onDate&&(!term||row.dataset.search.indexOf(term)!==-1);
        });
        var pages=Math.max(1,Math.ceil(matches.length/PAGE_SIZE));
        if(page>pages)page=pages;
        var start=(page-1)*PAGE_SIZE,end=start+PAGE_SIZE;
        rows.forEach(function(row){row.hidden=true});
        matches.slice(start,end).forEach(function(row){row.hidden=false});

        if(!rows.length){
          emptyRow.hidden=false;
          tableWrap.classList.add('is-empty');
          pager.hidden=true;
          range.textContent='';
          count.textContent='0 of 0 visits';
          return;
        }
        emptyRow.hidden=matches.length>0;
        tableWrap.classList.toggle('is-empty',matches.length===0);
        if(!matches.length){
          emptyTitle.textContent='No appointments match';
          emptyText.textContent=term?'Nothing matches "'+search.value.trim()+'". Try a different search or filter.':'There are no visits in this view.';
        }
        pager.hidden=matches.length<=PAGE_SIZE;
        range.textContent='Showing '+(matches.length?start+1:0)+'–'+Math.min(end,matches.length)+' of '+matches.length;
        prev.disabled=page<=1;next.disabled=page>=pages;
        count.textContent=matches.length+' of '+rows.length+' visit'+(rows.length===1?'':'s');
      }

      chips.forEach(function(chip){
        chip.addEventListener('click',function(){
          filter=chip.dataset.apptFilter;page=1;
          chips.forEach(function(other){
            var on=other===chip;
            other.setAttribute('aria-pressed',on?'true':'false');
            other.classList.toggle('secondary',!on);
          });
          render();
        });
      });
      search.addEventListener('input',function(){page=1;render()});
      statusInput.addEventListener('change',function(){page=1;render()});
      dateInput.addEventListener('change',function(){page=1;render()});
      clear.addEventListener('click',function(){
        search.value='';
        statusInput.value='';
        dateInput.value='';
        filter='all';
        page=1;
        chips.forEach(function(chip){
          var active=chip.dataset.apptFilter==='all';
          chip.setAttribute('aria-pressed',active?'true':'false');
        });
        render();
      });
      prev.addEventListener('click',function(){if(page>1){page--;render()}});
      next.addEventListener('click',function(){page++;render()});
      render();
    })();
    </script>
    <?php
});
