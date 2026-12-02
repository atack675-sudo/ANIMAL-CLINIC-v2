<?php
// client/appointments.php - upcoming and past appointments, cancel
require_once __DIR__ . '/client_layout.php';
require_once __DIR__ . '/../includes/audit_log.php';
require_once __DIR__ . '/../includes/appointment_availability.php';
require_once __DIR__ . '/../includes/appointment_history.php';
require_once __DIR__ . '/../includes/appointment_services.php';
$c = client_boot();
$pdo = $c['pdo'];

function client_no_show_parse_datetime(string $value, string $message): DateTimeImmutable
{
    $visitAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if (!$visitAt || $visitAt->format('Y-m-d\TH:i') !== $value
        || (is_array($dateErrors) && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))) {
        throw new InvalidArgumentException($message);
    }

    return $visitAt;
}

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
                    a.client_notes, a.payment_timing_preference, a.preferred_payment_method,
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
            $serviceStatement = $pdo->prepare(
                'SELECT aps.service_id, aps.groomer_id, aps.charged_price, s.service_category, s.duration_minutes, s.is_active
                 FROM AppointmentServices aps
                 JOIN Services s ON s.service_id = aps.service_id
                 WHERE aps.appointment_id = ?
                 ORDER BY aps.service_id
                 FOR UPDATE'
            );
            $serviceStatement->execute([(int) $id]);
            $veterinaryServices = [];
            $groomingServices = [];
            foreach ($serviceStatement->fetchAll() as $service) {
                if ((int) $service['is_active'] !== 1) {
                    throw new InvalidArgumentException('One of this appointment’s services is no longer available. Please contact the clinic.');
                }
                if ((string) $service['service_category'] === 'Grooming & Hygiene') {
                    $groomingServices[] = $service;
                } else {
                    $veterinaryServices[] = $service;
                }
            }
            $hasVeterinaryServices = (bool) $veterinaryServices;
            $hasGroomingServices = (bool) $groomingServices;
            if (!$hasVeterinaryServices && !$hasGroomingServices) {
                throw new InvalidArgumentException('This appointment has no valid services for online rescheduling.');
            }
            $requestedServiceType = posted_string('reschedule_service_type');
            if (!in_array($requestedServiceType, ['veterinary', 'grooming'], true)
                || ($requestedServiceType === 'veterinary' && !$hasVeterinaryServices)
                || ($requestedServiceType === 'grooming' && !$hasGroomingServices)) {
                throw new InvalidArgumentException('Choose a service type included in this missed appointment.');
            }
            if ($hasVeterinaryServices && $hasGroomingServices) {
                $appointmentServiceType = $appointment['vet_id'] === null ? 'grooming' : 'veterinary';
                if ($requestedServiceType !== $appointmentServiceType) {
                    throw new InvalidArgumentException('Choose the appointment type assigned to this missed visit.');
                }
            }
            $remainingServices = $requestedServiceType === 'veterinary'
                ? $groomingServices
                : $veterinaryServices;
            $hasVeterinaryServices = $requestedServiceType === 'veterinary';
            $hasGroomingServices = $requestedServiceType === 'grooming';

            $visitAt = null;
            $vetId = null;
            $vetDuration = 0;
            if ($hasVeterinaryServices) {
                $visitAt = client_no_show_parse_datetime(
                    posted_string('appointment_datetime'),
                    'Choose a valid new veterinary date and time.'
                );
                $vetIdInput = filter_var(posted_string('vet_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($vetIdInput === false) {
                    throw new InvalidArgumentException('Choose an available veterinarian time.');
                }
                $vetId = (int) $vetIdInput;
                $vetDuration = array_sum(array_map(static function (array $service): int {
                    return (int) $service['duration_minutes'];
                }, $veterinaryServices));
                if ($vetDuration < 1 || $vetDuration > 65535) {
                    throw new InvalidArgumentException('The veterinary appointment duration is invalid.');
                }
            }

            $groomingVisitAt = null;
            $groomerId = null;
            $groomingDuration = 0;
            if ($hasGroomingServices) {
                $groomingVisitAt = client_no_show_parse_datetime(
                    posted_string('grooming_datetime'),
                    'Choose a valid new grooming date and time.'
                );
                $groomerInput = filter_var(posted_string('groomer_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($groomerInput === false) {
                    throw new InvalidArgumentException('Choose an available groomer time.');
                }
                $groomerId = (int) $groomerInput;
                $groomingDuration = array_sum(array_map(static function (array $service): int {
                    return (int) $service['duration_minutes'];
                }, $groomingServices));
                if ($groomingDuration < 1 || $groomingDuration > 65535) {
                    throw new InvalidArgumentException('The grooming appointment duration is invalid.');
                }
            }
            $previousDate = (string) $appointment['appointment_date'];
            $previousVetId = $appointment['vet_id'] === null ? null : (int) $appointment['vet_id'];
            $remainingAppointmentId = null;
            if ($remainingServices) {
                $remainingDuration = array_sum(array_map(static function (array $service): int {
                    return (int) $service['duration_minutes'];
                }, $remainingServices));
                if ($remainingDuration < 1 || $remainingDuration > 65535) {
                    throw new InvalidArgumentException('The remaining appointment duration is invalid.');
                }
                $remainingIsVeterinary = $requestedServiceType === 'grooming';
                $remainingVetId = $remainingIsVeterinary ? $previousVetId : null;
                $insertRemaining = $pdo->prepare(
                    "INSERT INTO Appointments
                        (pet_id, vet_id, appointment_date, duration_minutes, status, client_notes,
                         payment_timing_preference, preferred_payment_method)
                     VALUES (?, ?, ?, ?, 'No Show', ?, ?, ?)"
                );
                $insertRemaining->execute([
                    (int) $appointment['pet_id'],
                    $remainingVetId,
                    $previousDate,
                    $remainingDuration,
                    $appointment['client_notes'],
                    $appointment['payment_timing_preference'],
                    $appointment['preferred_payment_method'],
                ]);
                $remainingAppointmentId = (int) $pdo->lastInsertId();
                $insertRemainingService = $pdo->prepare(
                    'INSERT INTO AppointmentServices (appointment_id, service_id, groomer_id, charged_price)
                     VALUES (?, ?, ?, ?)'
                );
                foreach ($remainingServices as $service) {
                    $insertRemainingService->execute([
                        $remainingAppointmentId,
                        (int) $service['service_id'],
                        $service['groomer_id'] === null ? null : (int) $service['groomer_id'],
                        (float) $service['charged_price'],
                    ]);
                }
                $remainingServiceIds = array_map(static function (array $service): int {
                    return (int) $service['service_id'];
                }, $remainingServices);
                $placeholders = implode(',', array_fill(0, count($remainingServiceIds), '?'));
                $deleteRemainingServices = $pdo->prepare(
                    "DELETE FROM AppointmentServices
                     WHERE appointment_id = ? AND service_id IN ($placeholders)"
                );
                $deleteRemainingServices->execute(array_merge([(int) $id], $remainingServiceIds));
                if ($deleteRemainingServices->rowCount() !== count($remainingServices)) {
                    throw new InvalidArgumentException('The appointment services changed. Refresh and try again.');
                }
                appointment_record_status_history(
                    $pdo,
                    $remainingAppointmentId,
                    null,
                    'No Show',
                    (int) $c['userId'],
                    'Unselected service type retained separately from No Show appointment #' . (int) $id . '.'
                );
                audit_log_record(
                    $pdo,
                    (int) $c['userId'],
                    'appointment.no_show_services_split',
                    'appointment',
                    $remainingAppointmentId,
                    'Remaining services retained as No Show appointment #' . $remainingAppointmentId
                        . ' after reschedule request from appointment #' . (int) $id . '.'
                );
            }

            if ($hasVeterinaryServices && $visitAt instanceof DateTimeImmutable && $vetId !== null) {
                appointment_assert_veterinary_slot(
                    $pdo,
                    (int) $id,
                    (int) $appointment['owner_id'],
                    (int) $appointment['pet_id'],
                    $vetId,
                    $visitAt,
                    $vetDuration
                );

                $newDate = $visitAt->format('Y-m-d H:i:s');
                $reason = 'Client requested veterinary reschedule after No Show.'
                    . ($remainingAppointmentId !== null
                        ? ' Grooming services remain as No Show appointment #' . $remainingAppointmentId . '.'
                        : '');
                $updateVeterinary = $pdo->prepare(
                    "UPDATE Appointments
                     SET appointment_date = ?, vet_id = ?, duration_minutes = ?, status = 'Pending',
                         is_reschedule_request = 1, approved_at = NULL
                     WHERE appointment_id = ? AND status = 'No Show'"
                );
                $updateVeterinary->execute([$newDate, $vetId, $vetDuration, (int) $id]);
                if ($updateVeterinary->rowCount() !== 1) {
                    throw new InvalidArgumentException('This appointment has already changed. Refresh and try again.');
                }
                $pdo->prepare(
                    'INSERT INTO AppointmentReschedules
                        (appointment_id, previous_vet_id, previous_date, new_vet_id, new_date, requested_by_user_id, reason)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    (int) $id,
                    $previousVetId,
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
            }

            $groomingAppointmentId = null;
            if ($hasGroomingServices && $groomingVisitAt instanceof DateTimeImmutable && $groomerId !== null) {
                $groomingDate = $groomingVisitAt->format('Y-m-d H:i:s');
                $updateGrooming = $pdo->prepare(
                    "UPDATE Appointments
                     SET appointment_date = ?, vet_id = NULL, duration_minutes = ?, status = 'Pending',
                         is_reschedule_request = 1, approved_at = NULL
                     WHERE appointment_id = ? AND status = 'No Show'"
                );
                $updateGrooming->execute([$groomingDate, $groomingDuration, (int) $id]);
                if ($updateGrooming->rowCount() !== 1) {
                    throw new InvalidArgumentException('This appointment has already changed. Refresh and try again.');
                }
                $groomingAppointmentId = (int) $id;
                $updateGroomingServices = $pdo->prepare(
                    'UPDATE AppointmentServices SET groomer_id = ? WHERE appointment_id = ?'
                );
                $updateGroomingServices->execute([$groomerId, $groomingAppointmentId]);
                appointment_assert_grooming_slot(
                    $pdo,
                    $groomingAppointmentId,
                    (int) $appointment['owner_id'],
                    (int) $appointment['pet_id'],
                    $groomerId,
                    $groomingVisitAt,
                    $groomingDuration
                );
                $groomingReason = 'Client requested grooming reschedule after No Show.'
                    . ($remainingAppointmentId !== null
                        ? ' Veterinary services remain as No Show appointment #' . $remainingAppointmentId . '.'
                        : '');
                $pdo->prepare(
                    'INSERT INTO AppointmentReschedules
                        (appointment_id, previous_vet_id, previous_date, new_vet_id, new_date, requested_by_user_id, reason)
                        VALUES (?, ?, ?, NULL, ?, ?, ?)'
                )->execute([
                    $groomingAppointmentId,
                    $hasVeterinaryServices ? $previousVetId : null,
                    $previousDate,
                    $groomingDate,
                    (int) $c['userId'],
                    $groomingReason,
                ]);
                appointment_record_status_history(
                    $pdo,
                    $groomingAppointmentId,
                    'No Show',
                    'Pending',
                    (int) $c['userId'],
                    $groomingReason
                );
                audit_log_record(
                    $pdo,
                    (int) $c['userId'],
                    'appointment.reschedule_requested',
                    'appointment',
                    $groomingAppointmentId,
                    $groomingReason . ' ' . $previousDate . ' to ' . $groomingDate . '.'
                );
            }

            $requestedTimes = [];
            if ($visitAt instanceof DateTimeImmutable && $hasVeterinaryServices) {
                $requestedTimes[] = 'veterinary appointment #' . (int) $id . ' on ' . $visitAt->format('M j, Y g:i A');
            }
            if ($groomingAppointmentId !== null && $groomingVisitAt instanceof DateTimeImmutable) {
                $groomingLabel = $hasVeterinaryServices ? 'separate grooming appointment #' : 'grooming appointment #';
                $requestedTimes[] = $groomingLabel . $groomingAppointmentId . ' on '
                    . $groomingVisitAt->format('M j, Y g:i A');
            }
            $notice = $appointment['owner_name'] . ' requested a new time for ' . $appointment['pet_name']
                . ': ' . implode('; ', $requestedTimes) . '.';
            if ($remainingAppointmentId !== null) {
                $notice .= ' The remaining services are still listed as No Show appointment #' . $remainingAppointmentId . '.';
            }
            $recipients = array_merge(
                notification_role_users($pdo, 'staff'),
                notification_role_users($pdo, 'admin')
            );
            $sent = notification_send_users(
                $pdo,
                $recipients,
                'appointment',
                $remainingAppointmentId !== null
                    ? 'No Show services separated for rescheduling'
                    : 'No Show reschedule requested',
                $notice,
                'staff/staff/appointments.php',
                'client_no_show_reschedule_' . (int) $id
            );
            if ($recipients && $sent !== count(array_unique(array_map('intval', $recipients)))) {
                throw new RuntimeException('Staff could not be notified about the reschedule request.');
            }
            if ($groomingAppointmentId !== null && $groomerId !== null) {
                $groomerUserStatement = $pdo->prepare(
                    "SELECT u.user_id
                     FROM Groomers g
                     JOIN Users u ON u.user_id = g.user_id AND u.status = 'active'
                     WHERE g.groomer_id = ?
                     LIMIT 1"
                );
                $groomerUserStatement->execute([$groomerId]);
                $groomerUserId = (int) $groomerUserStatement->fetchColumn();
                if ($groomerUserId < 1) {
                    throw new RuntimeException('The assigned groomer could not be notified about the reschedule request.');
                }
                $groomerNotice = $appointment['owner_name'] . ' requested grooming for ' . $appointment['pet_name']
                    . ' (appointment #' . $groomingAppointmentId . ') on '
                    . $groomingVisitAt->format('M j, Y g:i A') . '.';
                if (notification_send_users(
                    $pdo,
                    [$groomerUserId],
                    'appointment',
                    'Grooming reschedule request',
                    $groomerNotice,
                    'staff/staff/appointments.php',
                    'client_no_show_grooming_reschedule_' . $groomingAppointmentId
                ) !== 1) {
                    throw new RuntimeException('The assigned groomer could not be notified about the reschedule request.');
                }
            }
            $requestedServiceLabel = $hasVeterinaryServices ? 'veterinary' : 'grooming';
            $clientNoShowMessage = 'Your ' . $requestedServiceLabel . ' reschedule request was sent to the clinic for approval.';
            if ($remainingAppointmentId !== null) {
                $remainingServiceLabel = $hasVeterinaryServices ? 'grooming' : 'veterinary';
                $clientNoShowMessage .= ' The ' . $remainingServiceLabel . ' services remain as a separate No Show appointment.';
            }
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
                    p.pet_id, p.pet_name, v.full_name AS vet_name,
                    (SELECT GROUP_CONCAT(DISTINCT g.full_name ORDER BY g.full_name SEPARATOR ', ')
                     FROM AppointmentServices aps
                     JOIN Groomers g ON g.groomer_id = aps.groomer_id
                     WHERE aps.appointment_id = a.appointment_id) AS groomer_name,
                    (SELECT GROUP_CONCAT(aps.service_id ORDER BY aps.service_id SEPARATOR ',')
                     FROM AppointmentServices aps
                     JOIN Services s ON s.service_id = aps.service_id
                     WHERE aps.appointment_id = a.appointment_id
                       AND COALESCE(s.service_category, '') <> 'Grooming & Hygiene') AS veterinary_service_ids,
                    (SELECT GROUP_CONCAT(aps.service_id ORDER BY aps.service_id SEPARATOR ',')
                     FROM AppointmentServices aps
                     JOIN Services s ON s.service_id = aps.service_id
                     WHERE aps.appointment_id = a.appointment_id
                       AND s.service_category = 'Grooming & Hygiene') AS grooming_service_ids
             FROM Appointments a
             JOIN Pets p ON p.pet_id = a.pet_id
             LEFT JOIN Veterinarians v ON v.vet_id = a.vet_id
             WHERE p.owner_id = ? AND a.status = 'No Show'
               AND a.archived_at IS NULL AND p.archived_at IS NULL
               AND EXISTS (
                   SELECT 1 FROM AppointmentServices aps
                   WHERE aps.appointment_id = a.appointment_id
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
      body.client-app .client-no-show-dialog{width:min(500px,calc(100vw - 32px));max-width:none;max-height:min(92vh,720px);max-height:min(92dvh,720px);padding:0;overflow:hidden;border:1px solid #9fc5e1;border-radius:17px;box-shadow:0 20px 50px rgba(0,46,74,.25)}
      body.client-app .client-no-show-dialog::backdrop{background:rgba(0,30,55,.55)}
      body.client-app .client-no-show-dialog>form{max-height:inherit;min-height:0;margin:0;display:flex;flex-direction:column}
      body.client-app .client-no-show-dialog>form>.panel-header{flex:none}
      .client-no-show-dialog-content{min-height:0;flex:1 1 auto;padding:18px;display:grid;gap:13px;overflow-y:auto;overscroll-behavior:contain;scrollbar-color:#8fb4cc #edf4f8;scrollbar-width:thin}
      .client-no-show-dialog-content::-webkit-scrollbar{width:9px}
      .client-no-show-dialog-content::-webkit-scrollbar-track{background:#edf4f8}
      .client-no-show-dialog-content::-webkit-scrollbar-thumb{background:#8fb4cc;border:2px solid #edf4f8;border-radius:999px}
      .client-no-show-dialog-content label{display:grid;gap:6px;color:#244661;font-size:.84rem;font-weight:700}
      .client-no-show-dialog-content input,.client-no-show-dialog-content select{width:100%;min-height:42px;padding:9px 11px;color:#092947;background:#fff;border:1px solid #bed4e5;border-radius:8px;font:inherit}
      .reschedule-service-group{display:grid;gap:12px;padding:13px;border:1px solid #d5e4ef;border-radius:10px}
      .reschedule-service-group[hidden]{display:none}
      .reschedule-service-group h3{margin:0;color:#092947;font-size:.98rem}
      .reschedule-month-nav{display:flex;align-items:center;justify-content:space-between;gap:8px}
      .reschedule-month-nav strong{color:#092947;text-align:center}
      .reschedule-availability-message{margin:0;color:#42637e;font-size:.84rem}
      .reschedule-availability-message.error{color:#a12727}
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
          <p class="client-no-show-intro">You missed these appointments. Choose available veterinarian and grooming times as needed for clinic approval, or cancel the appointment.</p>
          <?php if ($clientNoShowError !== ''): ?><div class="notice error" role="alert"><?= e($clientNoShowError) ?></div><?php endif; ?>
          <?php if ($clientNoShowMessage !== ''): ?><div class="notice ok" role="status"><?= e($clientNoShowMessage) ?></div><?php endif; ?>
          <div class="table-wrap client-no-show-table-wrap">
            <table class="records-table client-no-show-table">
              <thead><tr><th>Original date &amp; time</th><th>Pet</th><th>Assigned provider</th><th>Status</th><th>Actions</th></tr></thead>
              <tbody>
                <?php if (!$noShowAppointments): ?>
                  <tr><td colspan="5"><div class="empty-state-box"><strong>No appointments need attention</strong><small>Your update has been recorded.</small></div></td></tr>
                <?php endif; ?>
                <?php foreach ($noShowAppointments as $appointment): ?>
                  <tr>
                    <td><?= e(date('M j, Y g:i A', strtotime((string) $appointment['appointment_date']))) ?></td>
                    <td><?= e($appointment['pet_name']) ?></td>
                    <td><?= e($appointment['vet_name'] ?: ($appointment['groomer_name'] ?: 'Not assigned')) ?></td>
                    <td><strong>You missed this appointment</strong></td>
                    <td>
                      <div class="client-no-show-actions">
                        <button class="button small" type="button" data-open-client-reschedule
                          data-appointment-id="<?= (int) $appointment['appointment_id'] ?>"
                          data-pet-id="<?= (int) $appointment['pet_id'] ?>"
                          data-vet-id="<?= (int) ($appointment['vet_id'] ?? 0) ?>"
                          data-veterinary-service-ids="<?= e((string) $appointment['veterinary_service_ids']) ?>"
                          data-grooming-service-ids="<?= e((string) $appointment['grooming_service_ids']) ?>"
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
              <p>Choose available times for <strong id="client-no-show-pet"></strong>. The clinic will review and approve your request.</p>
              <p id="client-no-show-split-note" class="reschedule-availability-message" hidden></p>
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="appointment_id" id="client-no-show-id">
              <input type="hidden" name="action" value="reschedule_no_show">
              <input type="hidden" name="reschedule_service_type" id="client-no-show-service-type">
              <input type="hidden" name="appointment_datetime" id="client-no-show-datetime">
              <input type="hidden" name="vet_id" id="client-no-show-vet-id">
              <input type="hidden" name="grooming_datetime" id="client-no-show-grooming-datetime">
              <input type="hidden" name="groomer_id" id="client-no-show-groomer-id">
              <div class="reschedule-month-nav">
                <button class="button secondary small" type="button" id="client-no-show-prev-month">Previous month</button>
                <strong id="client-no-show-month" aria-live="polite"></strong>
                <button class="button secondary small" type="button" id="client-no-show-next-month">Next month</button>
              </div>
              <section class="reschedule-service-group" id="client-no-show-veterinary-group" aria-labelledby="client-no-show-veterinary-heading">
                <h3 id="client-no-show-veterinary-heading">Veterinary appointment</h3>
                <label for="client-no-show-date">Available date
                  <select id="client-no-show-date" disabled><option value="">Choose a month</option></select>
                </label>
                <label for="client-no-show-time">Available time and veterinarian
                  <select id="client-no-show-time" disabled><option value="">Choose an available date first</option></select>
                </label>
                <p class="reschedule-availability-message" id="client-no-show-availability-message" role="status" aria-live="polite">Checking available dates…</p>
              </section>
              <section class="reschedule-service-group" id="client-no-show-grooming-group" aria-labelledby="client-no-show-grooming-heading" hidden>
                <h3 id="client-no-show-grooming-heading">Grooming appointment</h3>
                <label for="client-no-show-grooming-date">Available date
                  <select id="client-no-show-grooming-date" disabled><option value="">Choose a month</option></select>
                </label>
                <label for="client-no-show-grooming-time">Available time and groomer
                  <select id="client-no-show-grooming-time" disabled><option value="">Choose an available date first</option></select>
                </label>
                <p class="reschedule-availability-message" id="client-no-show-grooming-message" role="status" aria-live="polite">Checking available grooming dates…</p>
              </section>
              <div class="client-no-show-dialog-actions">
                <button class="button secondary" type="button" data-close-client-no-show>Keep as No Show</button>
                <button class="button" type="submit" id="client-no-show-submit" disabled>Send request</button>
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
            var noShowSubmit = document.getElementById('client-no-show-submit');
            var noShowSplitNote = document.getElementById('client-no-show-split-note');
            var noShowServiceTypeInput = document.getElementById('client-no-show-service-type');
            var noShowMonthLabel = document.getElementById('client-no-show-month');
            var noShowPreviousMonth = document.getElementById('client-no-show-prev-month');
            var noShowNextMonth = document.getElementById('client-no-show-next-month');
            var noShowMonth = new Date();
            noShowMonth.setDate(1);
            noShowMonth.setHours(0, 0, 0, 0);
            var activeNoShowAppointment = null;
            var noShowGroups = {
              veterinary: {
                type: 'veterinary',
                section: document.getElementById('client-no-show-veterinary-group'),
                dateSelect: document.getElementById('client-no-show-date'),
                timeSelect: document.getElementById('client-no-show-time'),
                dateTimeInput: document.getElementById('client-no-show-datetime'),
                providerInput: document.getElementById('client-no-show-vet-id'),
                message: document.getElementById('client-no-show-availability-message'),
                availabilityRequest: 0,
                slotsRequest: 0,
                previewRequest: 0
              },
              grooming: {
                type: 'grooming',
                section: document.getElementById('client-no-show-grooming-group'),
                dateSelect: document.getElementById('client-no-show-grooming-date'),
                timeSelect: document.getElementById('client-no-show-grooming-time'),
                dateTimeInput: document.getElementById('client-no-show-grooming-datetime'),
                providerInput: document.getElementById('client-no-show-groomer-id'),
                message: document.getElementById('client-no-show-grooming-message'),
                availabilityRequest: 0,
                slotsRequest: 0,
                previewRequest: 0
              }
            };

            function noShowOption(value, label) {
              var option = document.createElement('option');
              option.value = value;
              option.textContent = label;
              return option;
            }

            function noShowMonthKey() {
              return noShowMonth.getFullYear() + '-' + String(noShowMonth.getMonth() + 1).padStart(2, '0');
            }

            function updateNoShowMonthControls() {
              noShowMonthLabel.textContent = noShowMonth.toLocaleDateString(undefined, { month: 'long', year: 'numeric' });
              var currentMonth = new Date();
              currentMonth.setDate(1);
              currentMonth.setHours(0, 0, 0, 0);
              noShowPreviousMonth.disabled = noShowMonth <= currentMonth;
              noShowNextMonth.disabled = noShowMonth >= new Date(currentMonth.getFullYear() + 1, 11, 1);
            }

            function groupHasServices(group) {
              return !!(activeNoShowAppointment && activeNoShowAppointment.serviceIds[group.type].length);
            }

            function groupIsSelected(group) {
              return groupHasServices(group) && activeNoShowAppointment.selectedType === group.type;
            }

            function resetNoShowGroup(group, message, isError) {
              group.availabilityRequest++;
              group.slotsRequest++;
              group.previewRequest++;
              group.dateTimeInput.value = '';
              group.providerInput.value = '';
              group.dateSelect.replaceChildren(noShowOption('', 'Choose a month'));
              group.dateSelect.disabled = true;
              group.timeSelect.replaceChildren(noShowOption('', 'Choose an available date first'));
              group.timeSelect.disabled = true;
              group.message.textContent = message;
              group.message.classList.toggle('error', !!isError);
              refreshNoShowSubmit();
            }

            function refreshNoShowSubmit() {
              var veterinary = noShowGroups.veterinary;
              var grooming = noShowGroups.grooming;
              var veterinaryRequired = groupIsSelected(veterinary);
              var veterinaryReady = !!(veterinary.dateTimeInput.value && veterinary.providerInput.value);
              var groomingRequired = groupIsSelected(grooming);
              var groomingReady = !!(grooming.dateTimeInput.value && grooming.providerInput.value);
              noShowSubmit.disabled = !activeNoShowAppointment.selectedType
                || (!veterinaryRequired && !groomingRequired)
                || (veterinaryRequired && !veterinaryReady)
                || (groomingRequired && !groomingReady);
            }

            function selectNoShowServiceType(type) {
              var group = noShowGroups[type];
              if (!activeNoShowAppointment || !group || !groupHasServices(group)) return;
              activeNoShowAppointment.selectedType = type;
              noShowServiceTypeInput.value = type;
              Object.keys(noShowGroups).forEach(function (key) {
                var currentGroup = noShowGroups[key];
                var selected = currentGroup === group;
                currentGroup.section.hidden = !selected;
                currentGroup.dateSelect.required = selected;
                currentGroup.timeSelect.required = selected;
                if (!selected) {
                  resetNoShowGroup(currentGroup, 'Choose this appointment type to load its availability.');
                }
              });
              updateNoShowMonthControls();
              loadNoShowAvailableDatesForGroup(group);
              refreshNoShowSubmit();
            }

            async function noShowAvailabilityJson(values) {
              var query = new URLSearchParams();
              Object.keys(values).forEach(function (key) {
                var value = values[key];
                if (Array.isArray(value)) {
                  value.forEach(function (item) { query.append(key + '[]', item); });
                } else {
                  query.append(key, String(value));
                }
              });
              var response = await fetch('book_appointment.php?' + query.toString(), {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'application/json' }
              });
              var data = await response.json();
              if (!response.ok) throw new Error(data.error || 'Could not load appointment availability.');
              return data;
            }

            async function loadNoShowAvailableDatesForGroup(group) {
              var appointment = activeNoShowAppointment;
              if (!appointment || !groupIsSelected(group)) return;
              var request = ++group.availabilityRequest;
              group.slotsRequest++;
              group.previewRequest++;
              group.dateTimeInput.value = '';
              group.providerInput.value = '';
              noShowSubmit.disabled = true;
              group.dateSelect.replaceChildren(noShowOption('', 'Checking available dates…'));
              group.dateSelect.disabled = true;
              group.timeSelect.replaceChildren(noShowOption('', 'Choose an available date first'));
              group.timeSelect.disabled = true;
              group.message.textContent = 'Checking available ' + group.type + ' dates…';
              group.message.classList.remove('error');
              try {
                var data = await noShowAvailabilityJson({
                  availability: 1,
                  month: noShowMonthKey(),
                  pet_id: appointment.petId,
                  service_ids: appointment.serviceIds[group.type],
                  reschedule_service_type: group.type
                });
                if (request !== group.availabilityRequest || appointment !== activeNoShowAppointment) return;
                if (data.service_type !== group.type) {
                  throw new Error('These services cannot be rescheduled together online. Please contact the clinic.');
                }
                var dates = Object.keys(data.days || {}).filter(function (date) {
                  return data.days[date].available;
                }).sort();
                group.dateSelect.replaceChildren(noShowOption('', dates.length ? 'Choose an available date' : 'No available dates this month'));
                dates.forEach(function (date) {
                  var dateOption = noShowOption(
                    date,
                    new Date(date + 'T12:00:00').toLocaleDateString(undefined, {
                      weekday: 'short',
                      month: 'short',
                      day: 'numeric',
                      year: 'numeric'
                    })
                  );
                  group.dateSelect.appendChild(dateOption);
                });
                group.dateSelect.disabled = dates.length === 0;
                group.message.textContent = dates.length
                  ? 'Only dates with available ' + (group.type === 'grooming' ? 'groomer' : 'veterinarian') + ' appointments are listed.'
                  : 'No ' + group.type + ' appointments are available this month. Try another month.';
              } catch (error) {
                if (request !== group.availabilityRequest || appointment !== activeNoShowAppointment) return;
                group.dateSelect.replaceChildren(noShowOption('', 'Availability unavailable'));
                group.message.textContent = error.message || 'Could not load appointment availability.';
                group.message.classList.add('error');
              }
            }

            async function loadNoShowAvailableDates() {
              updateNoShowMonthControls();
              var selectedType = activeNoShowAppointment && activeNoShowAppointment.selectedType;
              if (selectedType) return loadNoShowAvailableDatesForGroup(noShowGroups[selectedType]);
              refreshNoShowSubmit();
            }

            async function loadNoShowAvailableTimes(group, date) {
              var appointment = activeNoShowAppointment;
              if (!appointment || !groupIsSelected(group) || !date) return;
              var request = ++group.slotsRequest;
              group.previewRequest++;
              group.dateTimeInput.value = '';
              group.providerInput.value = '';
              noShowSubmit.disabled = true;
              group.timeSelect.replaceChildren(noShowOption('', 'Checking available times…'));
              group.timeSelect.disabled = true;
              group.message.textContent = 'Checking available ' + group.type + ' times…';
              group.message.classList.remove('error');
              try {
                var data = await noShowAvailabilityJson({
                  slots: 1,
                  date: date,
                  pet_id: appointment.petId,
                  service_ids: appointment.serviceIds[group.type],
                  reschedule_service_type: group.type
                });
                if (request !== group.slotsRequest || appointment !== activeNoShowAppointment || date !== group.dateSelect.value) return;
                if (data.service_type !== group.type) {
                  throw new Error('These services cannot be rescheduled together online. Please contact the clinic.');
                }
                var slots = data.slots || [];
                group.timeSelect.replaceChildren(noShowOption('', slots.length ? 'Choose an available time' : 'No available times on this date'));
                slots.forEach(function (slot) {
                  group.timeSelect.appendChild(noShowOption(
                    slot.time,
                    slot.label + (slot.provider_name ? ' — ' + slot.provider_name : '')
                  ));
                });
                group.timeSelect.disabled = slots.length === 0;
                group.message.textContent = slots.length
                  ? 'Only available times are listed, with the assigned ' + (group.type === 'grooming' ? 'groomer.' : 'veterinarian.')
                  : (data.message || 'No available times remain on this date. Choose another date.');
              } catch (error) {
                if (request !== group.slotsRequest || appointment !== activeNoShowAppointment) return;
                group.timeSelect.replaceChildren(noShowOption('', 'Availability unavailable'));
                group.message.textContent = error.message || 'Could not load appointment availability.';
                group.message.classList.add('error');
              }
            }

            async function selectNoShowAvailableTime(group) {
              var appointment = activeNoShowAppointment;
              if (!appointment || !groupIsSelected(group)) return;
              var date = group.dateSelect.value;
              var time = group.timeSelect.value;
              var request = ++group.previewRequest;
              group.dateTimeInput.value = '';
              group.providerInput.value = '';
              noShowSubmit.disabled = true;
              if (!appointment || !date || !time) {
                group.message.textContent = 'Choose an available date and time.';
                refreshNoShowSubmit();
                return;
              }
              group.message.textContent = 'Confirming the available ' + (group.type === 'grooming' ? 'groomer…' : 'veterinarian…');
              group.message.classList.remove('error');
              try {
                var data = await noShowAvailabilityJson({
                  preview: 1,
                  date: date,
                  time: time,
                  pet_id: appointment.petId,
                  service_ids: appointment.serviceIds[group.type],
                  reschedule_service_type: group.type
                });
                if (request !== group.previewRequest || appointment !== activeNoShowAppointment
                    || date !== group.dateSelect.value || time !== group.timeSelect.value) return;
                var providerId = group.type === 'grooming' ? data.groomer_id : data.vet_id;
                var providerName = group.type === 'grooming' ? data.groomer_name : data.vet_name;
                if (data.service_type !== group.type || !providerId) {
                  throw new Error('No available ' + (group.type === 'grooming' ? 'groomer' : 'qualified veterinarian') + ' is available for these services.');
                }
                group.dateTimeInput.value = date + 'T' + time;
                group.providerInput.value = String(providerId);
                group.message.textContent = 'Available with ' + providerName + ' on '
                  + data.date_label + ' at ' + data.time_label + '.';
                refreshNoShowSubmit();
              } catch (error) {
                if (request !== group.previewRequest || appointment !== activeNoShowAppointment) return;
                group.message.textContent = error.message || 'Could not confirm this appointment time.';
                group.message.classList.add('error');
                refreshNoShowSubmit();
              }
            }

            Object.keys(noShowGroups).forEach(function (key) {
              var group = noShowGroups[key];
              group.dateSelect.addEventListener('change', function () {
                group.dateTimeInput.value = '';
                group.providerInput.value = '';
                group.timeSelect.replaceChildren(noShowOption('', 'Choose an available date first'));
                group.timeSelect.disabled = true;
                if (group.dateSelect.value) {
                  loadNoShowAvailableTimes(group, group.dateSelect.value);
                } else {
                  group.message.textContent = 'Choose an available date and time.';
                  group.message.classList.remove('error');
                  refreshNoShowSubmit();
                }
              });
              group.timeSelect.addEventListener('change', function () {
                selectNoShowAvailableTime(group);
              });
            });
            noShowDialog.querySelector('form').addEventListener('submit', function (event) {
              refreshNoShowSubmit();
              if (noShowSubmit.disabled) event.preventDefault();
            });

            document.querySelectorAll('[data-open-client-reschedule]').forEach(function (button) {
              button.addEventListener('click', function () {
                activeNoShowAppointment = {
                  id: button.dataset.appointmentId,
                  petId: button.dataset.petId,
                  selectedType: '',
                  serviceIds: {
                    veterinary: (button.dataset.veterinaryServiceIds || '').split(',').filter(function (serviceId) {
                      return /^\d+$/.test(serviceId);
                    }),
                    grooming: (button.dataset.groomingServiceIds || '').split(',').filter(function (serviceId) {
                      return /^\d+$/.test(serviceId);
                    })
                  }
                };
                document.getElementById('client-no-show-id').value = button.dataset.appointmentId;
                document.getElementById('client-no-show-pet').textContent = button.dataset.petName;
                var hasVeterinaryServices = !!activeNoShowAppointment.serviceIds.veterinary.length;
                var hasGroomingServices = !!activeNoShowAppointment.serviceIds.grooming.length;
                var hasMixedServices = hasVeterinaryServices && hasGroomingServices;
                activeNoShowAppointment.selectedType = hasMixedServices
                  ? (Number(button.dataset.vetId) > 0 ? 'veterinary' : 'grooming')
                  : (hasVeterinaryServices ? 'veterinary' : (hasGroomingServices ? 'grooming' : ''));
                noShowServiceTypeInput.value = activeNoShowAppointment.selectedType;
                noShowGroups.veterinary.section.hidden = true;
                noShowGroups.grooming.section.hidden = true;
                noShowGroups.veterinary.dateSelect.required = false;
                noShowGroups.veterinary.timeSelect.required = false;
                noShowGroups.grooming.dateSelect.required = false;
                noShowGroups.grooming.timeSelect.required = false;
                Object.keys(noShowGroups).forEach(function (key) {
                  resetNoShowGroup(noShowGroups[key], 'Choose an appointment type to load availability.');
                });
                noShowSplitNote.hidden = !hasMixedServices;
                if (hasMixedServices) {
                  var selectedLabel = activeNoShowAppointment.selectedType === 'veterinary' ? 'veterinary' : 'grooming';
                  var remainingLabel = activeNoShowAppointment.selectedType === 'veterinary' ? 'grooming' : 'veterinary';
                  noShowSplitNote.textContent = 'This missed appointment includes both service types. Your '
                    + selectedLabel + ' appointment will be rescheduled; the ' + remainingLabel
                    + ' services will remain as a separate No Show appointment.';
                }
                document.getElementById('client-no-show-grooming-heading').textContent = 'Grooming appointment';
                noShowMonth = new Date();
                noShowMonth.setDate(1);
                noShowMonth.setHours(0, 0, 0, 0);
                noShowDialog.showModal();
                if (!activeNoShowAppointment.petId || (!hasVeterinaryServices && !hasGroomingServices)) {
                  resetNoShowGroup(noShowGroups.veterinary, 'This appointment has no valid services for online rescheduling. Please contact the clinic.', true);
                  return;
                }
                selectNoShowServiceType(activeNoShowAppointment.selectedType);
              });
            });
            noShowPreviousMonth.addEventListener('click', function () {
              noShowMonth.setMonth(noShowMonth.getMonth() - 1);
              loadNoShowAvailableDates();
            });
            noShowNextMonth.addEventListener('click', function () {
              noShowMonth.setMonth(noShowMonth.getMonth() + 1);
              loadNoShowAvailableDates();
            });
            document.querySelectorAll('[data-close-client-no-show]').forEach(function (button) {
              button.addEventListener('click', function () { noShowDialog.close(); });
            });
            noShowDialog.addEventListener('click', function (event) {
              if (event.target === noShowDialog) noShowDialog.close();
            });
            noShowDialog.addEventListener('close', function () {
              Object.keys(noShowGroups).forEach(function (key) {
                var group = noShowGroups[key];
                group.availabilityRequest++;
                group.slotsRequest++;
                group.previewRequest++;
              });
              activeNoShowAppointment = null;
            });
          })();
        </script>
<?php client_footer($c);