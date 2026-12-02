<?php

function appointment_earliest_veterinary_slot(): DateTimeImmutable
{
    $leadMinutes = defined('LEAD_MINUTES') ? (int) LEAD_MINUTES : 60;
    $earliest = (new DateTimeImmutable('now'))->modify('+' . $leadMinutes . ' minutes');
    if ((int) $earliest->format('s') > 0) {
        $earliest = $earliest->modify('+1 minute');
    }
    return $earliest->setTime((int) $earliest->format('H'), (int) $earliest->format('i'), 0);
}

function appointment_assert_veterinary_slot(
    PDO $pdo,
    int $appointmentId,
    int $ownerId,
    int $petId,
    int $vetId,
    DateTimeImmutable $visitAt,
    int $duration
): void {
    if (!$pdo->inTransaction()) {
        throw new LogicException('Veterinary slot validation requires an active transaction.');
    }

    $leadMinutes = defined('LEAD_MINUTES') ? (int) LEAD_MINUTES : 60;
    $slotInterval = defined('SLOT_INTERVAL_MINUTES') ? (int) SLOT_INTERVAL_MINUTES : 30;
    $minimumStart = (new DateTimeImmutable('now'))->modify('+' . $leadMinutes . ' minutes');
    $lastBookableDate = ((int) date('Y') + 1) . '-12-31';
    if ($visitAt < $minimumStart || $visitAt->format('Y-m-d') > $lastBookableDate) {
        throw new InvalidArgumentException('Choose an appointment time within the booking window.');
    }
    if ($slotInterval < 1 || $visitAt->format('s') !== '00' || $duration < 1) {
        throw new InvalidArgumentException('Choose a valid appointment slot.');
    }

    $vetStatement = $pdo->prepare(
        'SELECT is_available, max_appointments_per_day
         FROM Veterinarians
         WHERE vet_id = ?
         FOR UPDATE'
    );
    $vetStatement->execute([$vetId]);
    $vet = $vetStatement->fetch();
    if (!$vet || (int) $vet['is_available'] !== 1) {
        throw new InvalidArgumentException('The assigned veterinarian is unavailable.');
    }

    $visitEnd = $visitAt->modify('+' . $duration . ' minutes');
    $date = $visitAt->format('Y-m-d');
    $dayOfWeek = (int) $visitAt->format('N');
    $scheduleStatement = $pdo->prepare(
        'SELECT start_time, end_time
         FROM VetSchedules
         WHERE vet_id = ? AND day_of_week = ?
         FOR UPDATE'
    );
    $scheduleStatement->execute([$vetId, $dayOfWeek]);
    $schedule = $scheduleStatement->fetch();
    if (!$schedule) {
        throw new InvalidArgumentException('The veterinarian has no approved working hours on that day.');
    }
    $workStart = new DateTimeImmutable($date . ' ' . $schedule['start_time']);
    $workEnd = new DateTimeImmutable($date . ' ' . $schedule['end_time']);
    if ($visitAt < $workStart || $visitEnd > $workEnd) {
        throw new InvalidArgumentException('The appointment falls outside the veterinarian’s working hours.');
    }
    if (($visitAt->getTimestamp() - $workStart->getTimestamp()) % ($slotInterval * 60) !== 0) {
        throw new InvalidArgumentException('Choose a time offered in the veterinarian’s appointment schedule.');
    }

    $holidayStatement = $pdo->prepare('SELECT holiday_name FROM ClinicHolidays WHERE holiday_date = ? LIMIT 1');
    $holidayStatement->execute([$date]);
    if ($holidayStatement->fetchColumn()) {
        throw new InvalidArgumentException('The clinic is closed on that date.');
    }

    $leaveStatement = $pdo->prepare(
        "SELECT COUNT(*)
         FROM VetLeaves
         WHERE vet_id = ? AND status = 'Approved' AND start_date <= ? AND end_date >= ?"
    );
    $leaveStatement->execute([$vetId, $date, $date]);
    if ((int) $leaveStatement->fetchColumn() > 0) {
        throw new InvalidArgumentException('The veterinarian is on approved leave on that date.');
    }

    $breakStatement = $pdo->prepare(
        'SELECT start_time, end_time
         FROM VetScheduleBreaks
         WHERE vet_id = ? AND day_of_week = ?'
    );
    $breakStatement->execute([$vetId, $dayOfWeek]);
    foreach ($breakStatement->fetchAll() as $break) {
        $breakStart = new DateTimeImmutable($date . ' ' . $break['start_time']);
        $breakEnd = new DateTimeImmutable($date . ' ' . $break['end_time']);
        if ($visitAt < $breakEnd && $visitEnd > $breakStart) {
            throw new InvalidArgumentException('The appointment overlaps the veterinarian’s break.');
        }
    }

    $serviceStatement = $pdo->prepare(
        "SELECT COUNT(DISTINCT aps.service_id) AS requested_count,
                COUNT(DISTINCT CASE
                    WHEN s.service_category <> 'Grooming & Hygiene'
                     AND s.is_active = 1 AND vs.vet_id IS NOT NULL
                    THEN aps.service_id END) AS qualified_count,
                COUNT(DISTINCT CASE
                    WHEN s.service_category = 'Grooming & Hygiene'
                    THEN aps.service_id END) AS grooming_count
         FROM AppointmentServices aps
         JOIN Services s ON s.service_id = aps.service_id
         LEFT JOIN VetServices vs ON vs.service_id = aps.service_id AND vs.vet_id = ?
         WHERE aps.appointment_id = ?"
    );
    $serviceStatement->execute([$vetId, $appointmentId]);
    $services = $serviceStatement->fetch();
    if (!$services || (int) $services['requested_count'] < 1
        || (int) $services['requested_count'] !== (int) $services['qualified_count']
        || (int) $services['grooming_count'] > 0) {
        throw new InvalidArgumentException('The veterinarian is not qualified for all requested services.');
    }

    $capacityStatuses = ['Scheduled', 'Waiting', 'Check-in', 'In Consultation', 'Complete'];
    $capacityPlaceholders = implode(',', array_fill(0, count($capacityStatuses), '?'));
    $dailyCount = $pdo->prepare(
        "SELECT COUNT(*)
         FROM Appointments
         WHERE vet_id = ? AND DATE(appointment_date) = ? AND appointment_id <> ?
           AND status IN ($capacityPlaceholders)
         FOR UPDATE"
    );
    $dailyCount->execute(array_merge([$vetId, $date, $appointmentId], $capacityStatuses));
    if ((int) $dailyCount->fetchColumn() >= (int) $vet['max_appointments_per_day']) {
        throw new InvalidArgumentException('The veterinarian has reached the daily appointment capacity.');
    }

    $activeStatuses = ['Pending', 'Scheduled', 'Waiting', 'Check-in', 'In Consultation'];
    $statusPlaceholders = implode(',', array_fill(0, count($activeStatuses), '?'));
    $conflictStatement = $pdo->prepare(
        "SELECT appointment_id
         FROM Appointments
         WHERE vet_id = ? AND appointment_id <> ? AND archived_at IS NULL
           AND appointment_date < ?
           AND DATE_ADD(appointment_date, INTERVAL duration_minutes MINUTE) > ?
           AND status IN ($statusPlaceholders)
         LIMIT 1 FOR UPDATE"
    );
    $conflictStatement->execute(array_merge([
        $vetId,
        $appointmentId,
        $visitEnd->format('Y-m-d H:i:s'),
        $visitAt->format('Y-m-d H:i:s'),
    ], $activeStatuses));
    if ($conflictStatement->fetchColumn()) {
        throw new InvalidArgumentException('The veterinarian now has an overlapping appointment.');
    }

    $ownerConflict = $pdo->prepare(
        "SELECT a.appointment_id
         FROM Appointments a
         JOIN Pets p ON p.pet_id = a.pet_id
         WHERE p.owner_id = ? AND p.archived_at IS NULL AND a.archived_at IS NULL
           AND a.appointment_id <> ? AND a.appointment_date < ?
           AND DATE_ADD(a.appointment_date, INTERVAL a.duration_minutes MINUTE) > ?
           AND a.status IN ($statusPlaceholders)
         LIMIT 1 FOR UPDATE"
    );
    $ownerConflict->execute(array_merge([
        $ownerId,
        $appointmentId,
        $visitEnd->format('Y-m-d H:i:s'),
        $visitAt->format('Y-m-d H:i:s'),
    ], $activeStatuses));
    if ($ownerConflict->fetchColumn()) {
        throw new InvalidArgumentException('Another appointment on your account overlaps this time.');
    }

    $sameHalf = $visitAt->format('G') < 12
        ? '(HOUR(a.appointment_date) < 12)'
        : '(HOUR(a.appointment_date) >= 12)';
    $petConflict = $pdo->prepare(
        "SELECT a.appointment_id
         FROM Appointments a
         WHERE a.pet_id = ? AND a.appointment_id <> ? AND a.archived_at IS NULL
           AND DATE(a.appointment_date) = ? AND $sameHalf
           AND a.status IN ($statusPlaceholders)
           AND EXISTS (
               SELECT 1
               FROM AppointmentServices aps
               JOIN Services s ON s.service_id = aps.service_id
               WHERE aps.appointment_id = a.appointment_id
                 AND s.service_category = 'Grooming & Hygiene'
           )
         LIMIT 1 FOR UPDATE"
    );
    $petConflict->execute(array_merge([$petId, $appointmentId, $date], $activeStatuses));
    if ($petConflict->fetchColumn()) {
        throw new InvalidArgumentException('This pet already has a grooming appointment in the same half of that day.');
    }
}

function appointment_assert_grooming_slot(
    PDO $pdo,
    int $appointmentId,
    int $ownerId,
    int $petId,
    int $groomerId,
    DateTimeImmutable $visitAt,
    int $duration
): void {
    if (!$pdo->inTransaction()) {
        throw new LogicException('Grooming slot validation requires an active transaction.');
    }

    $leadMinutes = defined('LEAD_MINUTES') ? (int) LEAD_MINUTES : 60;
    $slotInterval = defined('SLOT_INTERVAL_MINUTES') ? (int) SLOT_INTERVAL_MINUTES : 30;
    $minimumStart = (new DateTimeImmutable('now'))->modify('+' . $leadMinutes . ' minutes');
    $lastBookableDate = ((int) date('Y') + 1) . '-12-31';
    if ($visitAt < $minimumStart || $visitAt->format('Y-m-d') > $lastBookableDate) {
        throw new InvalidArgumentException('Choose a grooming appointment time within the booking window.');
    }
    if ($slotInterval < 1 || $visitAt->format('s') !== '00' || $duration < 1) {
        throw new InvalidArgumentException('Choose a valid grooming appointment slot.');
    }

    $groomerStatement = $pdo->prepare(
        "SELECT g.is_available
         FROM Groomers g
         JOIN Users u ON u.user_id = g.user_id AND u.status = 'active'
         JOIN Staff st ON st.staff_id = u.staff_id
           AND (st.can_manage_groomer_schedules = 1 OR st.`role` = 'Groomer')
         WHERE g.groomer_id = ?
         FOR UPDATE"
    );
    $groomerStatement->execute([$groomerId]);
    if ((int) $groomerStatement->fetchColumn() !== 1) {
        throw new InvalidArgumentException('The assigned groomer is unavailable.');
    }

    $groomingPlaceholders = implode(',', array_fill(0, count(BOOKING_GROOMING_SERVICES), '?'));
    $serviceStatement = $pdo->prepare(
        "SELECT COUNT(DISTINCT aps.service_id) AS service_count,
                COUNT(DISTINCT CASE
                    WHEN s.is_active = 1
                     AND s.service_name IN ($groomingPlaceholders)
                     AND aps.groomer_id = ?
                    THEN aps.service_id END) AS assigned_count,
                COUNT(DISTINCT aps.groomer_id) AS groomer_count,
                MIN(aps.groomer_id) AS min_groomer_id,
                MAX(aps.groomer_id) AS max_groomer_id
         FROM AppointmentServices aps
         JOIN Services s ON s.service_id = aps.service_id
         WHERE aps.appointment_id = ?"
    );
    $serviceStatement->execute(array_merge(BOOKING_GROOMING_SERVICES, [$groomerId, $appointmentId]));
    $services = $serviceStatement->fetch();
    if (!$services || (int) $services['service_count'] < 1
        || (int) $services['service_count'] !== (int) $services['assigned_count']
        || (int) $services['groomer_count'] !== 1
        || (int) $services['min_groomer_id'] !== $groomerId
        || (int) $services['max_groomer_id'] !== $groomerId) {
        throw new InvalidArgumentException('Assign one available groomer to every grooming service.');
    }

    $date = $visitAt->format('Y-m-d');
    $dayOfWeek = (int) $visitAt->format('N');
    $scheduleStatement = $pdo->prepare(
        'SELECT start_time, end_time
         FROM GroomerSchedules
         WHERE groomer_id = ? AND day_of_week = ?
         FOR UPDATE'
    );
    $scheduleStatement->execute([$groomerId, $dayOfWeek]);
    $schedule = $scheduleStatement->fetch();
    if (!$schedule) {
        throw new InvalidArgumentException('The assigned groomer has no approved working hours on that day.');
    }
    $workStart = new DateTimeImmutable($date . ' ' . $schedule['start_time']);
    $workEnd = new DateTimeImmutable($date . ' ' . $schedule['end_time']);
    $visitEnd = $visitAt->modify('+' . $duration . ' minutes');
    if ($visitAt < $workStart || $visitEnd > $workEnd
        || (($visitAt->getTimestamp() - $workStart->getTimestamp()) % ($slotInterval * 60)) !== 0) {
        throw new InvalidArgumentException('Choose a time offered in the groomer’s approved schedule.');
    }

    $holidayStatement = $pdo->prepare('SELECT holiday_name FROM ClinicHolidays WHERE holiday_date = ? LIMIT 1');
    $holidayStatement->execute([$date]);
    if ($holidayStatement->fetchColumn()) {
        throw new InvalidArgumentException('The clinic is closed on that date.');
    }

    $leaveStatement = $pdo->prepare(
        "SELECT COUNT(*)
         FROM GroomerLeaves
         WHERE groomer_id = ? AND status = 'Approved' AND start_date <= ? AND end_date >= ?"
    );
    $leaveStatement->execute([$groomerId, $date, $date]);
    if ((int) $leaveStatement->fetchColumn() > 0) {
        throw new InvalidArgumentException('The assigned groomer is on approved leave on that date.');
    }

    $breakStatement = $pdo->prepare(
        'SELECT start_time, end_time
         FROM GroomerScheduleBreaks
         WHERE groomer_id = ? AND day_of_week = ?'
    );
    $breakStatement->execute([$groomerId, $dayOfWeek]);
    foreach ($breakStatement->fetchAll() as $break) {
        $breakStart = new DateTimeImmutable($date . ' ' . $break['start_time']);
        $breakEnd = new DateTimeImmutable($date . ' ' . $break['end_time']);
        if ($visitAt < $breakEnd && $visitEnd > $breakStart) {
            throw new InvalidArgumentException('The grooming appointment overlaps the assigned groomer’s break.');
        }
    }

    $activeStatuses = ['Pending', 'Scheduled', 'Waiting', 'Check-in', 'In Consultation'];
    $statusPlaceholders = implode(',', array_fill(0, count($activeStatuses), '?'));
    $conflictStatement = $pdo->prepare(
        "SELECT a.appointment_id
         FROM Appointments a
         JOIN AppointmentServices aps ON aps.appointment_id = a.appointment_id
         WHERE aps.groomer_id = ? AND a.appointment_id <> ? AND a.archived_at IS NULL
           AND a.appointment_date < ?
           AND DATE_ADD(a.appointment_date, INTERVAL a.duration_minutes MINUTE) > ?
           AND a.status IN ($statusPlaceholders)
         LIMIT 1 FOR UPDATE"
    );
    $conflictStatement->execute(array_merge([
        $groomerId,
        $appointmentId,
        $visitEnd->format('Y-m-d H:i:s'),
        $visitAt->format('Y-m-d H:i:s'),
    ], $activeStatuses));
    if ($conflictStatement->fetchColumn()) {
        throw new InvalidArgumentException('The assigned groomer now has an overlapping appointment.');
    }

    $ownerConflict = $pdo->prepare(
        "SELECT a.appointment_id
         FROM Appointments a
         JOIN Pets p ON p.pet_id = a.pet_id
         WHERE p.owner_id = ? AND p.archived_at IS NULL AND a.archived_at IS NULL
           AND a.appointment_id <> ? AND a.appointment_date < ?
           AND DATE_ADD(a.appointment_date, INTERVAL a.duration_minutes MINUTE) > ?
           AND a.status IN ($statusPlaceholders)
         LIMIT 1 FOR UPDATE"
    );
    $ownerConflict->execute(array_merge([
        $ownerId,
        $appointmentId,
        $visitEnd->format('Y-m-d H:i:s'),
        $visitAt->format('Y-m-d H:i:s'),
    ], $activeStatuses));
    if ($ownerConflict->fetchColumn()) {
        throw new InvalidArgumentException('Another appointment on your account overlaps this grooming time.');
    }

    $otherCategoryCondition = "s.service_category <> 'Grooming & Hygiene'";
    $halfDayCondition = (int) $visitAt->format('G') < 12
        ? 'HOUR(a.appointment_date) < 12'
        : 'HOUR(a.appointment_date) >= 12';
    $petConflict = $pdo->prepare(
        "SELECT a.appointment_id
         FROM Appointments a
         WHERE a.pet_id = ? AND a.appointment_id <> ? AND a.archived_at IS NULL
           AND DATE(a.appointment_date) = ? AND $halfDayCondition
           AND a.status IN ($statusPlaceholders)
           AND EXISTS (
               SELECT 1
               FROM AppointmentServices aps
               JOIN Services s ON s.service_id = aps.service_id
               WHERE aps.appointment_id = a.appointment_id
                 AND $otherCategoryCondition
           )
         LIMIT 1 FOR UPDATE"
    );
    $petConflict->execute(array_merge([$petId, $appointmentId, $date], $activeStatuses));
    if ($petConflict->fetchColumn()) {
        throw new InvalidArgumentException('Veterinary and grooming appointments must be booked in opposite halves of the day.');
    }
}
