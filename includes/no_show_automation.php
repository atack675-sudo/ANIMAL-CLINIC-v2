<?php
require_once __DIR__ . '/notifications.php';

function staff_no_show_grace_cutoff(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))
        ->modify('-15 minutes')
        ->format('Y-m-d H:i:s');
}

function staff_process_overdue_no_shows(PDO $pdo, ?int $groomerId = null): array
{
    if ($groomerId !== null && $groomerId < 1) {
        throw new InvalidArgumentException('Choose a valid groomer profile.');
    }

    $graceCutoff = staff_no_show_grace_cutoff();
    $groomerFilter = $groomerId === null ? '' : "
           AND EXISTS (
               SELECT 1
               FROM AppointmentServices assigned_aps
               JOIN Services assigned_service ON assigned_service.service_id = assigned_aps.service_id
               WHERE assigned_aps.appointment_id = a.appointment_id
                 AND assigned_aps.groomer_id = ?
                 AND assigned_service.service_category = 'Grooming & Hygiene'
           )";
    $result = [
        'marked' => 0,
        'transition_failures' => 0,
        'notification_failures' => 0,
    ];

    $overdueStatement = $pdo->prepare(
        "SELECT a.appointment_id
         FROM Appointments a
         JOIN Pets p ON p.pet_id = a.pet_id
         WHERE a.status = 'Scheduled'
           AND a.archived_at IS NULL AND p.archived_at IS NULL
           AND a.appointment_date <= ?
           AND EXISTS (
               SELECT 1
               FROM AppointmentServices aps
               WHERE aps.appointment_id = a.appointment_id
           )
           $groomerFilter
         ORDER BY a.appointment_date, a.appointment_id"
    );
    $overdueStatement->execute($groomerId === null ? [$graceCutoff] : [$graceCutoff, $groomerId]);
    $overdueIds = $overdueStatement->fetchAll(PDO::FETCH_COLUMN);
    $lockStatement = $pdo->prepare(
        "SELECT a.appointment_id, a.appointment_date, p.owner_id, p.pet_name
         FROM Appointments a
         JOIN Pets p ON p.pet_id = a.pet_id
         WHERE a.appointment_id = ? AND a.status = 'Scheduled'
           AND a.archived_at IS NULL AND p.archived_at IS NULL
           AND a.appointment_date <= ?
           AND EXISTS (
               SELECT 1
               FROM AppointmentServices aps
               WHERE aps.appointment_id = a.appointment_id
           )
           $groomerFilter
         FOR UPDATE"
    );

    foreach ($overdueIds as $overdueId) {
        try {
            $pdo->beginTransaction();
            $lockStatement->execute(
                $groomerId === null
                    ? [(int) $overdueId, $graceCutoff]
                    : [(int) $overdueId, $graceCutoff, $groomerId]
            );
            $appointment = $lockStatement->fetch();
            if (!$appointment) {
                $pdo->rollBack();
                continue;
            }

            $update = $pdo->prepare(
                "UPDATE Appointments SET status = 'No Show'
                 WHERE appointment_id = ? AND status = 'Scheduled'"
            );
            $update->execute([(int) $appointment['appointment_id']]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('The appointment status changed before it could be marked.');
            }

            $history = $pdo->prepare(
                "INSERT INTO AppointmentStatusHistory
                    (appointment_id, previous_status, new_status, changed_by_user_id, reason)
                 VALUES (?, 'Scheduled', 'No Show', NULL, ?)"
            );
            $history->execute([
                (int) $appointment['appointment_id'],
                'Automatically marked No Show after the 15-minute grace period.',
            ]);
            $pdo->commit();
            $result['marked']++;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log(
                'Automatic No Show status update failed for appointment ' . (int) $overdueId . ': '
                    . $exception->getMessage()
            );
            $result['transition_failures']++;
        }
    }

    $automaticNoShowsStatement = $pdo->prepare(
        "SELECT a.appointment_id, a.appointment_date, p.owner_id, p.pet_name, h.history_id
         FROM Appointments a
         JOIN Pets p ON p.pet_id = a.pet_id
         JOIN AppointmentStatusHistory h ON h.appointment_id = a.appointment_id
         WHERE a.status = 'No Show'
           AND a.archived_at IS NULL AND p.archived_at IS NULL
           AND a.appointment_date <= ?
           AND h.new_status = 'No Show' AND h.changed_by_user_id IS NULL
           AND h.reason LIKE 'Automatically marked No Show%'
           AND h.history_id = (
               SELECT MAX(latest.history_id)
               FROM AppointmentStatusHistory latest
               WHERE latest.appointment_id = a.appointment_id
                 AND latest.new_status = 'No Show'
           )
           AND EXISTS (
               SELECT 1
               FROM AppointmentServices aps
               WHERE aps.appointment_id = a.appointment_id
           )
           $groomerFilter
         ORDER BY a.appointment_date, a.appointment_id"
    );
    $automaticNoShowsStatement->execute($groomerId === null ? [$graceCutoff] : [$graceCutoff, $groomerId]);
    $automaticNoShows = $automaticNoShowsStatement->fetchAll();

    foreach ($automaticNoShows as $appointment) {
        try {
            $ownerRecipients = array_values(array_unique(array_map(
                'intval',
                notification_owner_users($pdo, (int) $appointment['owner_id'])
            )));
            if (!$ownerRecipients) {
                throw new RuntimeException('No active client account exists for the appointment owner.');
            }

            $historyId = (int) $appointment['history_id'];
            $eventKey = 'automatic_no_show_owner_' . (int) $appointment['appointment_id'] . '_' . $historyId;
            $recipientPlaceholders = implode(',', array_fill(0, count($ownerRecipients), '?'));
            $existingStatement = $pdo->prepare(
                "SELECT user_id FROM Notifications
                 WHERE user_id IN ($recipientPlaceholders) AND event_key = ?"
            );
            $existingStatement->execute(array_merge($ownerRecipients, [$eventKey]));
            $alreadyNotified = array_map('intval', $existingStatement->fetchAll(PDO::FETCH_COLUMN));
            $pendingRecipients = array_values(array_diff($ownerRecipients, $alreadyNotified));
            if (!$pendingRecipients) {
                continue;
            }

            $appointmentDate = (new DateTimeImmutable((string) $appointment['appointment_date']))->format('M j, Y g:i A');
            $sent = notification_send_users(
                $pdo,
                $pendingRecipients,
                'appointment',
                'Missed appointment: reschedule or cancel',
                'Appointment for ' . $appointment['pet_name'] . ' on ' . $appointmentDate
                    . ' was missed. Would you like to reschedule? Choose Reschedule or Cancel in Appointments.',
                'client/appointments.php#no-show-appointments',
                $eventKey
            );
            if ($sent !== count($pendingRecipients)) {
                $checkStatement = $pdo->prepare(
                    "SELECT COUNT(DISTINCT user_id) FROM Notifications
                     WHERE user_id IN (" . implode(',', array_fill(0, count($pendingRecipients), '?')) . ")
                       AND event_key = ?"
                );
                $checkStatement->execute(array_merge($pendingRecipients, [$eventKey]));
                if ((int) $checkStatement->fetchColumn() !== count($pendingRecipients)) {
                    throw new RuntimeException('The pet owner notification could not be delivered.');
                }
            }
        } catch (Throwable $exception) {
            error_log(
                'Automatic No Show notification failed for appointment ' . (int) $appointment['appointment_id'] . ': '
                    . $exception->getMessage()
            );
            $result['notification_failures']++;
        }
    }

    return $result;
}
