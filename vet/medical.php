<?php
require_once __DIR__ . '/../includes/role_layout.php';
require_once __DIR__ . '/../includes/pet_photos.php';
require_role(['vet']);

function vm_entity_id($value): int
{
    if (!is_scalar($value)) {
        return 0;
    }

    $id = filter_var((string) $value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $id === false ? 0 : (int) $id;
}

function vm_date(?string $value, string $format = 'M j, Y'): string
{
    if ($value === null || $value === '') {
        return '—';
    }

    $timestamp = strtotime($value);
    return $timestamp === false ? '—' : date($format, $timestamp);
}

function vm_age(?string $birthDate): string
{
    if (!$birthDate) {
        return 'Age not listed';
    }

    try {
        $birth = new DateTimeImmutable($birthDate);
        $age = $birth->diff(new DateTimeImmutable('today'));
    } catch (Exception $exception) {
        return 'Age not listed';
    }

    if ($age->y > 0) {
        return $age->y . ($age->y === 1 ? ' year' : ' years');
    }

    return max(0, $age->m) . ($age->m === 1 ? ' month' : ' months');
}

$pdo = db();
$userId = (int) $_SESSION['user_id'];
$vetStatement = $pdo->prepare(
    "SELECT vet_id FROM Users WHERE user_id = ? AND `role` = 'vet' AND status = 'active'"
);
$vetStatement->execute([$userId]);
$vetId = (int) $vetStatement->fetchColumn();
if ($vetId < 1) {
    http_response_code(403);
    exit('A veterinarian profile is required.');
}

$error = '';
$reopen = null;
$flash = $_SESSION['vet_medical_flash'] ?? '';
unset($_SESSION['vet_medical_flash']);
$requestedPetId = vm_entity_id($_GET['pet'] ?? null);
$requestedAppointmentId = vm_entity_id($_GET['appointment'] ?? null);
$requestedTab = is_scalar($_GET['tab'] ?? null) && $_GET['tab'] === 'vaccines' ? 'vaccines' : 'records';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = posted_string('action');
    if ($action === '' && isset($_POST['vaccination_name'])) {
        $action = 'save_vaccine';
    }

    if (!csrf_valid(posted_string('csrf'))) {
        $error = 'Your session expired. Please try again.';
    } else {
        try {
            if ($action === 'save_record') {
                $appointmentId = vm_entity_id(posted_string('appointment_id'));
                if ($appointmentId < 1) {
                    throw new InvalidArgumentException('Choose a valid appointment.');
                }

                $pdo->beginTransaction();
                $appointmentStatement = $pdo->prepare(
                    'SELECT a.appointment_id, a.pet_id, a.appointment_date, a.status, p.owner_id, p.pet_name
                     FROM Appointments a
                     JOIN Pets p ON p.pet_id = a.pet_id
                     WHERE a.appointment_id = ? AND a.vet_id = ?
                     FOR UPDATE'
                );
                $appointmentStatement->execute([$appointmentId, $vetId]);
                $appointment = $appointmentStatement->fetch();
                if (!$appointment) {
                    throw new InvalidArgumentException('This appointment is not assigned to you.');
                }
                if ($appointment['status'] !== 'In Consultation') {
                    throw new InvalidArgumentException('Staff must start the consultation before you can record medical findings.');
                }
                if (new DateTimeImmutable((string) $appointment['appointment_date']) > new DateTimeImmutable('now')) {
                    throw new InvalidArgumentException('Medical findings can only be recorded at or after the appointment time.');
                }

                $values = [
                    'symptoms' => trim(posted_string('symptoms')),
                    'examination' => trim(posted_string('examination')),
                    'diagnosis' => trim(posted_string('diagnosis')),
                    'treatment' => trim(posted_string('treatment')),
                    'recommendations' => trim(posted_string('notes')),
                    'follow_up_date' => trim(posted_string('follow_up_date')),
                ];
                foreach (['symptoms', 'examination', 'diagnosis', 'treatment', 'recommendations'] as $field) {
                    if (mb_strlen($values[$field]) > 6000) {
                        throw new InvalidArgumentException('Medical record fields must be 6,000 characters or fewer.');
                    }
                }
                if ($values['diagnosis'] === '') {
                    throw new InvalidArgumentException('Enter a diagnosis.');
                }
                if ($values['follow_up_date'] !== '') {
                    $followUp = DateTimeImmutable::createFromFormat('!Y-m-d', $values['follow_up_date']);
                    if (!$followUp || $followUp->format('Y-m-d') !== $values['follow_up_date']) {
                        throw new InvalidArgumentException('Enter a valid follow-up date.');
                    }
                }

                $recordStatement = $pdo->prepare(
                    'SELECT record_id FROM MedicalRecords WHERE appointment_id = ? FOR UPDATE'
                );
                $recordStatement->execute([$appointmentId]);
                if ($recordStatement->fetchColumn()) {
                    $pdo->prepare(
                        'UPDATE MedicalRecords
                         SET symptoms = ?, examination = ?, diagnosis = ?, treatment = ?, recommendations = ?,
                             follow_up_date = ?, created_by_user_id = ?, is_finalized = 1, finalized_at = NOW()
                         WHERE appointment_id = ?'
                    )->execute([
                        $values['symptoms'] ?: null,
                        $values['examination'] ?: null,
                        $values['diagnosis'],
                        $values['treatment'] ?: null,
                        $values['recommendations'] ?: null,
                        $values['follow_up_date'] ?: null,
                        $userId,
                        $appointmentId,
                    ]);
                } else {
                    $pdo->prepare(
                        'INSERT INTO MedicalRecords
                         (appointment_id, created_by_user_id, symptoms, examination, diagnosis, treatment,
                          recommendations, follow_up_date, is_finalized, finalized_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, NOW())'
                    )->execute([
                        $appointmentId,
                        $userId,
                        $values['symptoms'] ?: null,
                        $values['examination'] ?: null,
                        $values['diagnosis'],
                        $values['treatment'] ?: null,
                        $values['recommendations'] ?: null,
                        $values['follow_up_date'] ?: null,
                    ]);
                }

                role_log($pdo, $userId, 'medical_record.saved', 'appointment', $appointmentId, 'Diagnosis and treatment recorded');
                role_notify_owner(
                    $pdo,
                    (int) $appointment['owner_id'],
                    'medical',
                    'Medical record updated',
                    'The medical record for ' . $appointment['pet_name'] . ' is available in your account.',
                    'client/medical_records.php',
                    'medical_record_updated_' . $appointmentId . '_' . date('YmdHis')
                );
                $pdo->commit();
                $_SESSION['vet_medical_flash'] = 'Medical record saved.';
                header('Location: medical.php?pet=' . (int) $appointment['pet_id'] . '&tab=records');
                exit;
            }

            if ($action === 'complete') {
                $appointmentId = vm_entity_id(posted_string('appointment_id'));
                if ($appointmentId < 1) {
                    throw new InvalidArgumentException('Choose a valid appointment.');
                }

                $pdo->beginTransaction();
                $appointmentStatement = $pdo->prepare(
                    'SELECT a.appointment_id, a.pet_id, a.appointment_date, a.status, p.owner_id
                     FROM Appointments a
                     JOIN Pets p ON p.pet_id = a.pet_id
                     WHERE a.appointment_id = ? AND a.vet_id = ?
                     FOR UPDATE'
                );
                $appointmentStatement->execute([$appointmentId, $vetId]);
                $appointment = $appointmentStatement->fetch();
                if (!$appointment) {
                    throw new InvalidArgumentException('This appointment is not assigned to you.');
                }
                if ($appointment['status'] !== 'In Consultation') {
                    throw new InvalidArgumentException('Only an appointment in consultation can be completed.');
                }
                if (new DateTimeImmutable((string) $appointment['appointment_date']) > new DateTimeImmutable('now')) {
                    throw new InvalidArgumentException('Consultation can only be completed at or after the appointment time.');
                }
                $recordStatement = $pdo->prepare(
                    'SELECT 1 FROM MedicalRecords WHERE appointment_id = ?'
                );
                $recordStatement->execute([$appointmentId]);
                if (!$recordStatement->fetchColumn()) {
                    throw new InvalidArgumentException('Save the medical record before completing the consultation.');
                }

                $completeStatement = $pdo->prepare(
                    "UPDATE Appointments SET status = 'Complete'
                     WHERE appointment_id = ? AND vet_id = ? AND status = 'In Consultation'"
                );
                $completeStatement->execute([$appointmentId, $vetId]);
                if ($completeStatement->rowCount() !== 1) {
                    throw new InvalidArgumentException('This appointment has already changed. Refresh and try again.');
                }
                appointment_record_status_history(
                    $pdo,
                    $appointmentId,
                    'In Consultation',
                    'Complete',
                    $userId,
                    'Consultation completed.'
                );
                role_log($pdo, $userId, 'appointment.completed', 'appointment', $appointmentId, 'Consultation completed');
                role_notify_role(
                    $pdo,
                    'staff',
                    'billing',
                    'Consultation complete',
                    'Appointment #' . $appointmentId . ' is ready for billing.',
                    'staff/staff/billing.php',
                    'consult_complete_' . $appointmentId
                );
                role_notify_owner(
                    $pdo,
                    (int) $appointment['owner_id'],
                    'billing',
                    'Consultation complete',
                    'Your consultation for appointment #' . $appointmentId . ' is complete and ready for billing.',
                    'client/billing.php',
                    'consult_complete_owner_' . $appointmentId
                );
                role_notify_role(
                    $pdo,
                    'admin',
                    'billing',
                    'Consultation complete',
                    'Appointment #' . $appointmentId . ' is complete.',
                    'admin/appointments.php',
                    'consult_complete_' . $appointmentId
                );

                $pdo->commit();
                $_SESSION['vet_medical_flash'] = 'Consultation completed; billing can proceed.';
                header('Location: medical.php?pet=' . (int) $appointment['pet_id'] . '&tab=records');
                exit;
            }

            if ($action === 'save_vaccine') {
                $petId = vm_entity_id(posted_string('pet_id'));
                $appointmentValue = posted_string('appointment_id');
                $appointmentId = $appointmentValue === ''
                    ? 0
                    : filter_var($appointmentValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                $name = trim(posted_string('vaccination_name'));
                $given = posted_string('vaccination_date');
                $due = posted_string('next_due_date');
                $notes = trim(posted_string('notes'));
                $givenDate = DateTimeImmutable::createFromFormat('!Y-m-d', $given);
                $dueDate = $due === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $due);

                if ($petId < 1 || $appointmentId === false || $name === '' || mb_strlen($name) > 100) {
                    throw new InvalidArgumentException('Choose an assigned pet and enter a valid vaccine name.');
                }
                if (mb_strlen($notes) > 255) {
                    throw new InvalidArgumentException('Vaccination notes must be 255 characters or fewer.');
                }
                if (!$givenDate || $givenDate->format('Y-m-d') !== $given || $givenDate > new DateTimeImmutable('today')) {
                    throw new InvalidArgumentException('Enter a valid vaccination date that is not in the future.');
                }
                if (
                    $due !== ''
                    && (!$dueDate || $dueDate->format('Y-m-d') !== $due || $dueDate < $givenDate)
                ) {
                    throw new InvalidArgumentException('The next due date must be valid and on or after the vaccination date.');
                }

                $pdo->beginTransaction();
                $petStatement = $pdo->prepare('SELECT owner_id, pet_name FROM Pets WHERE pet_id = ? FOR UPDATE');
                $petStatement->execute([$petId]);
                $pet = $petStatement->fetch();
                if (!$pet) {
                    throw new InvalidArgumentException('That pet is not available.');
                }

                $linkedAppointment = null;
                if ((int) $appointmentId > 0) {
                    $appointmentStatement = $pdo->prepare(
                        "SELECT a.appointment_id, a.appointment_date, a.status,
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
                         WHERE a.appointment_id = ? AND a.vet_id = ? AND a.pet_id = ?
                           AND a.status IN ('Scheduled', 'Waiting', 'Check-in', 'In Consultation', 'Complete')
                         FOR UPDATE"
                    );
                    $appointmentStatement->execute([(int) $appointmentId, $vetId, $petId]);
                    $linkedAppointment = $appointmentStatement->fetch();
                    if (!$linkedAppointment) {
                        throw new InvalidArgumentException('Choose an appointment assigned to you for this pet.');
                    }
                    if ($linkedAppointment['status'] !== 'In Consultation') {
                        throw new InvalidArgumentException('Staff must start the consultation before you can record an appointment-linked vaccination.');
                    }
                    if (new DateTimeImmutable((string) $linkedAppointment['appointment_date']) > new DateTimeImmutable('now')) {
                        throw new InvalidArgumentException('Vaccination can only be recorded at or after the appointment time.');
                    }
                } else {
                    $assignmentStatement = $pdo->prepare(
                        'SELECT appointment_id
                         FROM Appointments
                         WHERE vet_id = ? AND pet_id = ?
                         LIMIT 1
                         FOR UPDATE'
                    );
                    $assignmentStatement->execute([$vetId, $petId]);
                    if (!$assignmentStatement->fetchColumn()) {
                        throw new InvalidArgumentException('You can only record vaccinations for pets assigned to you.');
                    }
                }

                $pdo->prepare(
                    'INSERT INTO Vaccinations
                     (pet_id, appointment_id, administered_by_user_id, vaccination_name, vaccination_date, next_due_date, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    $petId,
                    (int) $appointmentId > 0 ? (int) $appointmentId : null,
                    $userId,
                    $name,
                    $given,
                    $due !== '' ? $due : null,
                    $notes !== '' ? $notes : null,
                ]);
                $vaccinationId = (int) $pdo->lastInsertId();
                role_log(
                    $pdo,
                    $userId,
                    'vaccination.recorded',
                    'vaccination',
                    $vaccinationId,
                    $name . ' given to pet #' . $petId
                );
                role_notify_owner(
                    $pdo,
                    (int) $pet['owner_id'],
                    'medical',
                    'Vaccination recorded',
                    $name . ' was recorded for ' . $pet['pet_name'] . '.',
                    'client/vaccinations.php',
                    'vaccination_recorded_' . $vaccinationId
                );

                $completeVaccinationAppointment = is_array($linkedAppointment)
                    && (int) $linkedAppointment['vaccination_only'] === 1
                    && $linkedAppointment['status'] !== 'Complete';
                if ($completeVaccinationAppointment) {
                    $completeAppointment = $pdo->prepare(
                        "UPDATE Appointments
                         SET status = 'Complete'
                         WHERE appointment_id = ? AND vet_id = ? AND status = ?"
                    );
                    $completeAppointment->execute([
                        (int) $appointmentId,
                        $vetId,
                        (string) $linkedAppointment['status'],
                    ]);
                    if ($completeAppointment->rowCount() !== 1) {
                        throw new InvalidArgumentException('This vaccination appointment has already changed. Refresh and try again.');
                    }
                    appointment_record_status_history(
                        $pdo,
                        (int) $appointmentId,
                        (string) $linkedAppointment['status'],
                        'Complete',
                        $userId,
                        'Vaccination recorded.'
                    );
                    role_log(
                        $pdo,
                        $userId,
                        'appointment.completed',
                        'appointment',
                        (int) $appointmentId,
                        'Vaccination appointment completed'
                    );
                    role_notify_role(
                        $pdo,
                        'staff',
                        'billing',
                        'Vaccination appointment complete',
                        'Appointment #' . (int) $appointmentId . ' is ready for billing.',
                        'staff/staff/billing.php',
                        'vaccination_appointment_complete_' . (int) $appointmentId
                    );
                    role_notify_role(
                        $pdo,
                        'admin',
                        'billing',
                        'Vaccination appointment complete',
                        'Appointment #' . (int) $appointmentId . ' is complete.',
                        'admin/appointments.php',
                        'vaccination_appointment_complete_' . (int) $appointmentId
                    );
                }

                $pdo->commit();
                $_SESSION['vet_medical_flash'] = $completeVaccinationAppointment
                    ? 'Vaccination recorded and appointment completed.'
                    : 'Vaccination record saved.';
                header('Location: medical.php?pet=' . $petId . '&tab=vaccines');
                exit;
            }

            throw new InvalidArgumentException('Choose a valid medical-record action.');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $exception instanceof InvalidArgumentException
                ? $exception->getMessage()
                : 'The requested medical update could not be saved.';
            error_log('Vet medical action: ' . $exception->getMessage());

            if ($action === 'save_vaccine' && vm_entity_id($_POST['pet_id'] ?? null) > 0) {
                $reopen = [
                    'type' => 'vaccine',
                    'pet_id' => vm_entity_id($_POST['pet_id'] ?? null),
                    'appointment_id' => posted_string('appointment_id'),
                    'vaccination_name' => posted_string('vaccination_name'),
                    'vaccination_date' => posted_string('vaccination_date'),
                    'next_due_date' => posted_string('next_due_date'),
                    'notes' => posted_string('notes'),
                ];
            } elseif ($action === 'save_record' && vm_entity_id($_POST['appointment_id'] ?? null) > 0) {
                $reopen = [
                    'type' => 'record',
                    'appointment_id' => vm_entity_id($_POST['appointment_id'] ?? null),
                    'symptoms' => posted_string('symptoms'),
                    'examination' => posted_string('examination'),
                    'diagnosis' => posted_string('diagnosis'),
                    'treatment' => posted_string('treatment'),
                    'notes' => posted_string('notes'),
                    'follow_up_date' => posted_string('follow_up_date'),
                ];
            }
        }
    }
}

role_render(
    'vet',
    ['medical'],
    'Patients & Medical Records',
    'Consultation history and vaccinations for pets assigned to you',
    function (array $context) use ($pdo, $vetId, $error, $flash, $reopen, $requestedPetId, $requestedAppointmentId, $requestedTab): void {
        $patientStatement = $pdo->prepare(
            "SELECT p.pet_id, p.pet_name, p.species, p.breed, p.gender, p.birth_date, p.photo_updated_at,
                    o.full_name AS owner_name,
                    COUNT(*) AS visit_count,
                    MAX(a.appointment_date) AS last_visit,
                    0 AS active_visits
             FROM Appointments a
             JOIN Pets p ON p.pet_id = a.pet_id
             JOIN PetOwners o ON o.owner_id = p.owner_id
             WHERE a.vet_id = ? AND (
                 a.status = 'Complete'
                 OR (
                     a.appointment_id = ?
                     AND NOT (
                         EXISTS (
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
                         )
                     )
                 )
             )
             GROUP BY p.pet_id, p.pet_name, p.species, p.breed, p.gender, p.birth_date,
                      p.photo_updated_at, o.full_name
             ORDER BY active_visits DESC, last_visit DESC, p.pet_name"
        );
        $patientStatement->execute([$vetId, $requestedAppointmentId]);
        $patients = $patientStatement->fetchAll();

        $visitsByPet = [];
        $petByAppointment = [];
        $visitByAppointment = [];
        $visitStatement = $pdo->prepare(
            "SELECT a.appointment_id, a.pet_id, a.appointment_date, a.status,
                    m.symptoms, m.examination, m.diagnosis, m.treatment, m.recommendations,
                    m.follow_up_date, m.is_finalized
             FROM Appointments a
             LEFT JOIN MedicalRecords m ON m.appointment_id = a.appointment_id
             WHERE a.vet_id = ? AND a.status IN ('In Consultation', 'Complete')
               AND (
                   a.status = 'Complete'
                   OR NOT (
                       EXISTS (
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
                       )
                   )
               )
             ORDER BY a.appointment_date DESC"
        );
        $visitStatement->execute([$vetId]);
        foreach ($visitStatement->fetchAll() as $visit) {
            $petId = (int) $visit['pet_id'];
            $visitsByPet[$petId][] = $visit;
            $petByAppointment[(int) $visit['appointment_id']] = $petId;
            $visitByAppointment[(int) $visit['appointment_id']] = $visit;
        }

        $appointmentsStatement = $pdo->prepare(
            "SELECT a.appointment_id, a.appointment_date, a.pet_id, p.pet_name, a.status,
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
                    (SELECT GROUP_CONCAT(DISTINCT vaccine_service.service_name ORDER BY vaccine_service.service_name SEPARATOR ', ')
                     FROM AppointmentServices vaccine_aps
                     JOIN Services vaccine_service ON vaccine_service.service_id = vaccine_aps.service_id
                     WHERE vaccine_aps.appointment_id = a.appointment_id
                       AND vaccine_service.service_category = 'Vaccinations & Immunization'
                       AND LOWER(vaccine_service.service_name) LIKE '%vaccin%'
                    ) AS vaccination_names
             FROM Appointments a
             JOIN Pets p ON p.pet_id = a.pet_id
             WHERE a.vet_id = ?
               AND a.status IN ('Scheduled', 'Waiting', 'Check-in', 'In Consultation', 'Complete')
             ORDER BY a.appointment_date DESC"
        );
        $appointmentsStatement->execute([$vetId]);
        $appointments = $appointmentsStatement->fetchAll();

        $vaccinesByPet = [];
        $vaccineLoadError = false;
        if ($patients) {
            $petIds = array_map(static function (array $patient): int {
                return (int) $patient['pet_id'];
            }, $patients);
            $placeholders = implode(',', array_fill(0, count($petIds), '?'));
            try {
                $vaccineStatement = $pdo->prepare(
                    'SELECT vaccination_id, pet_id, vaccination_name, vaccination_date, next_due_date, notes
                     FROM Vaccinations
                     WHERE pet_id IN (' . $placeholders . ')
                     ORDER BY vaccination_date DESC'
                );
                $vaccineStatement->execute($petIds);
                foreach ($vaccineStatement->fetchAll() as $vaccine) {
                    $vaccinesByPet[(int) $vaccine['pet_id']][] = $vaccine;
                }
            } catch (Throwable $exception) {
                error_log('Vet medical vaccination list: ' . $exception->getMessage());
                $vaccineLoadError = true;
            }
        }

        $today = new DateTimeImmutable('today');
        $dueSoon = $today->modify('+30 days');
        $recordJson = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
        ?>
        <style>
          /* Patient cards, dialogs and tabs follow the client "My pets" visual style. */
          .pet-workspace{height:min(660px,calc(100vh - 160px));min-height:480px;display:flex;flex-direction:column;box-sizing:border-box}
          .pet-workspace>.panel-header{flex:none;padding:14px 18px}
          .pet-workspace>.panel-header .hint{margin-top:4px;color:#dcebf6;font-size:.82rem;line-height:1.4}
          .pet-workspace>.panel-body{flex:1;min-height:0;padding:16px;display:flex;flex-direction:column;overflow:hidden;border:1px solid #d5e7f4;border-top:0;border-radius:0 0 10px 10px}
          .vm-toolbar{flex:none;display:block;margin:0 0 14px;padding:14px 16px;background:linear-gradient(110deg,var(--blue-50),#fff);border:1px solid var(--line);border-radius:12px}
          .vm-toolbar .pet-search-box{min-width:0}
          .vm-toolbar .pet-search-box>label{display:block;margin:0 0 5px;color:var(--blue-900);font-size:.73rem;font-weight:700}
          .vm-toolbar .pet-search-controls{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:center;gap:10px}
          .vm-toolbar .pet-search-controls input[type=search]{width:100%;min-width:0;max-width:none;min-height:41px;padding:9px 11px;color:var(--ink);background:#fff;border:1px solid #bed4e5;border-radius:8px}
          .vm-toolbar .pet-search-controls input[type=search]:focus{outline:3px solid rgba(2,132,199,.16);border-color:var(--blue-500)}
          .vm-toolbar .search-count{color:var(--muted);font-size:.78rem;white-space:nowrap}
          .vm-list-scroll{flex:1;min-width:0;min-height:0;padding:2px 8px 6px 0;overflow-x:hidden;overflow-y:scroll;overscroll-behavior:contain;scrollbar-width:thin;scrollbar-color:#8fb4cc #edf4f8}
          .vm-list-scroll::-webkit-scrollbar{width:9px}
          .vm-list-scroll::-webkit-scrollbar-track{background:#edf4f8;border-radius:999px}
          .vm-list-scroll::-webkit-scrollbar-thumb{background:#8fb4cc;border:2px solid #edf4f8;border-radius:999px}
          .vm-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,280px),1fr));gap:14px}
          .vm-list-scroll>.vm-grid{padding:2px}
          .vm-card{position:relative;display:grid;gap:12px;min-width:0;padding:18px;border:1px solid #cbdfee;border-top:4px solid var(--blue-500);border-radius:14px;background:#fff;box-shadow:0 4px 14px rgba(0,46,74,.07);transition:transform .18s ease,box-shadow .18s ease}
          .vm-card:hover{transform:translateY(-2px);box-shadow:0 9px 22px rgba(0,46,74,.12)}
          .vm-card[hidden]{display:none}
          .vm-card-head{display:flex;align-items:center;gap:13px;min-width:0}
          .vm-card-head>div{min-width:0}
          .vm-photo{width:66px;height:66px;flex:0 0 66px;display:grid;place-items:center;overflow:hidden;border-radius:16px;background:linear-gradient(135deg,var(--blue-50),var(--blue-100));color:var(--blue-700);font-size:1.35rem;font-weight:700}
          .vm-photo img{width:100%;height:100%;object-fit:cover}
          .vm-card h3{margin:0;color:var(--blue-900);font-size:1.05rem;overflow-wrap:anywhere}
          .vm-subtitle{display:block;margin-top:3px;color:var(--muted);font-size:.84rem;line-height:1.4}
          .vm-card-facts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px 14px;margin:0}
          .vm-card-facts div{min-width:0}
          .vm-card-facts dt{color:var(--muted);font-size:.72rem;font-weight:700;letter-spacing:.05em;text-transform:uppercase}
          .vm-card-facts dd{margin:2px 0 0;color:var(--blue-900);font-size:.86rem;font-weight:600;line-height:1.4;overflow-wrap:anywhere}
          .vm-card-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:2px}
          .vm-card-actions .button{justify-content:center;text-align:center}

          .vm-modal{width:min(900px,calc(100vw - 28px));max-width:900px;max-height:min(88vh,900px);padding:0;overflow:auto;overscroll-behavior:contain;border:1px solid var(--line);border-radius:16px;box-shadow:0 22px 70px rgba(3,34,57,.28);color:var(--ink);scrollbar-width:thin;scrollbar-color:#8fb4cc #edf4f8}
          .vm-modal::backdrop{background:rgba(6,30,49,.55);backdrop-filter:blur(2px)}
          .vm-modal::-webkit-scrollbar{width:9px}
          .vm-modal::-webkit-scrollbar-track{background:#edf4f8}
          .vm-modal::-webkit-scrollbar-thumb{background:#8fb4cc;border:2px solid #edf4f8;border-radius:999px}
          .vm-modal[open]{animation:vm-pop .18s ease-out}
          @keyframes vm-pop{from{opacity:0;transform:translateY(8px) scale(.985)}to{opacity:1;transform:none}}
          .vm-modal-head{position:sticky;top:0;z-index:2;display:flex;align-items:center;justify-content:space-between;gap:14px;padding:16px 20px;border-radius:0;color:#fff;background:linear-gradient(100deg,var(--blue-700),var(--blue-900));border-bottom:0}
          .vm-modal-head h2{margin:0;color:#fff;font-size:1.1rem}
          .vm-modal-head p{margin:4px 0 0;color:#dcebf6;font-size:.82rem;line-height:1.4}
          .vm-modal-body{padding:18px 20px 20px;background:#fff}

          .vm-tabs{display:flex;gap:6px;margin:0 0 16px;padding:4px;border-radius:10px;background:#e8f1f8}
          .vm-tab{flex:1;padding:10px 12px;border:0;border-radius:9px;background:transparent;color:var(--muted);font:inherit;font-weight:700;cursor:pointer;transition:background .15s,color .15s}
          .vm-tab:hover{color:var(--blue-700)}
          .vm-tab[aria-selected=true]{background:#fff;color:var(--blue-700);box-shadow:0 2px 8px rgba(13,54,86,.1)}

          .vm-section-title{display:flex;align-items:center;justify-content:space-between;gap:12px;margin:0 0 12px}
          .vm-section-title h3{margin:0;color:var(--blue-900);font-size:1rem}
          .vm-list{display:grid;gap:14px}
          .vm-visit{padding:16px;border:1px solid #cbdfee;border-left:4px solid #c5dbea;border-radius:12px;background:#fff;box-shadow:0 3px 10px rgba(0,46,74,.04)}
          .vm-visit.is-open{border-left-color:var(--blue-700)}
          .vm-visit.is-done{border-left-color:#3aa57a}
          .vm-visit-top{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
          .vm-visit-top strong{color:var(--blue-900)}
          .vm-visit-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin:14px 0 0}
          .vm-visit-grid div{padding:11px 12px;border:1px solid #e4eef5;border-radius:10px;background:#f7fafc;min-width:0}
          .vm-visit-grid dt{color:var(--muted);font-size:.7rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em}
          .vm-visit-grid dd{margin:4px 0 0;overflow-wrap:anywhere;white-space:pre-line}
          .vm-visit-actions{display:flex;justify-content:flex-end;gap:8px;margin-top:12px}

          .vm-empty{padding:28px 20px;border:1px dashed #b8d2e5;border-radius:12px;background:#f8fbfd;text-align:center;color:var(--muted);line-height:1.5}
          .vm-list-scroll>.vm-empty{height:100%;min-height:100%;box-sizing:border-box;display:flex;align-items:center;justify-content:center;flex-direction:column}
          .vm-empty strong{display:block;margin-bottom:4px;color:var(--blue-900)}
          .vm-table-wrap{overflow-x:auto;border:1px solid var(--line);border-radius:12px}
          .vm-vaccine-table{width:100%;border-collapse:collapse;table-layout:fixed}
          .vm-vaccine-table th,.vm-vaccine-table td{padding:11px 12px;border-bottom:1px solid #e8f0f6;text-align:left;vertical-align:top;overflow-wrap:anywhere}
          .vm-vaccine-table th{background:#f5f9fc;color:var(--muted);font-size:.72rem;text-transform:uppercase;letter-spacing:.04em}
          .vm-vaccine-table tbody tr:hover td{background:#fafcfe}
          .vm-vaccine-table tr:last-child td{border-bottom:0}
          .vm-status{display:inline-flex;padding:4px 9px;border-radius:999px;font-size:.72rem;font-weight:800;white-space:nowrap}
          .vm-status.overdue{background:#fff0f0;color:#a93232}.vm-status.soon{background:#fff6e5;color:#8a5900}.vm-status.ok{background:#e8f6ef;color:#226343}

          .vm-dialog-form{width:min(600px,calc(100vw - 28px))}
          .vm-dialog-form .form-grid{padding:20px}
          .vm-dialog-form .actions{display:flex;justify-content:flex-end;gap:10px;padding:0 20px 20px}
          .vm-complete{margin:0 20px 20px;padding-top:16px;border-top:1px solid var(--line);display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
          .vm-complete p{margin:0;color:var(--muted);font-size:.82rem}
          .vm-error{margin:14px 22px 0}
          .vm-close{min-width:36px}

          @media(max-width:680px){
            .pet-workspace{height:min(660px,calc(100vh - 140px));min-height:440px}
            .pet-workspace>.panel-header{align-items:flex-start}
            .vm-toolbar{padding:12px}
            .vm-toolbar .pet-search-controls{grid-template-columns:minmax(0,1fr)}
            .vm-toolbar .search-count{min-height:0}
            .vm-modal-head,.vm-modal-body{padding-left:15px;padding-right:15px}
            .vm-visit-grid{grid-template-columns:1fr}
            .vm-dialog-form .form-grid{padding:16px 15px}
            .vm-dialog-form .actions{padding:0 15px 16px}
            .vm-complete{margin:0 15px 16px}
            .vm-vaccine-table thead{display:none}
            .vm-vaccine-table,.vm-vaccine-table tbody,.vm-vaccine-table tr,.vm-vaccine-table td{display:block;width:100%}
            .vm-vaccine-table tr{padding:10px 12px;border-bottom:1px solid #e8f0f6}
            .vm-vaccine-table tr:last-child{border-bottom:0}
            .vm-vaccine-table td{display:flex;justify-content:space-between;gap:14px;padding:5px 0;border:0;font-size:.82rem}
            .vm-vaccine-table td::before{content:attr(data-label);flex:0 0 38%;color:var(--muted);font-size:.7rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em}
          }
          @media(prefers-reduced-motion:reduce){.vm-card,.vm-tab,.vm-modal[open]{transition:none;animation:none}.vm-card:hover{transform:none}}
        </style>

        <?php if ($error !== ''): ?><div class="notice error" role="alert"><?= e($error) ?></div><?php endif; ?>
        <?php if ($flash !== ''): ?><div class="notice success flash-toast" role="status"><?= e($flash) ?></div><?php endif; ?>

        <section class="panel pet-workspace">
          <div class="panel-header">
            <div><h2>Your patients</h2><p class="hint">Open a patient to review their medical records and vaccination history.</p></div>
            <span class="data-count"><?= count($patients) ?> patients</span>
          </div>
          <div class="panel-body">
            <div class="vm-toolbar pet-toolbar pet-toolbar-with-search">
              <div class="pet-search-box" role="search">
                <label for="vm-search">Search patients</label>
                <div class="pet-search-controls">
                  <input type="search" id="vm-search" placeholder="Pet, owner or species" autocomplete="off">
                  <span class="search-count table-search-count" id="vm-search-count" aria-live="polite"></span>
                </div>
              </div>
            </div>
            <div class="vm-list-scroll pet-list-scroll">
            <?php if ($patients): ?>
              <div class="vm-grid pet-grid" id="vm-patient-grid">
                <?php foreach ($patients as $patient): ?>
                  <?php
                    $petId = (int) $patient['pet_id'];
                    $photo = pet_photo_url($patient['photo_updated_at'] ?? null, $petId);
                    $initial = mb_strtoupper(mb_substr((string) $patient['pet_name'], 0, 1));
                    $petDescription = trim(
                        (string) $patient['species']
                        . (!empty($patient['breed']) ? ' · ' . $patient['breed'] : '')
                        . (!empty($patient['gender']) ? ' · ' . $patient['gender'] : '')
                    );
                    $searchText = mb_strtolower(
                        (string) $patient['pet_name'] . ' ' . (string) $patient['owner_name'] . ' '
                        . (string) $patient['species'] . ' ' . (string) $patient['breed']
                    );
                    $vaccineRows = $vaccinesByPet[$petId] ?? [];
                  ?>
                  <article class="vm-card pet-card" data-patient-card data-search="<?= e($searchText) ?>">
                    <div class="vm-card-head pet-top">
                      <span class="vm-photo pet-photo" aria-hidden="true"><?php if ($photo !== ''): ?><img src="<?= e($photo) ?>" alt="" loading="lazy" decoding="async"><?php else: ?><?= e($initial) ?><?php endif; ?></span>
                      <div><h3><?= e($patient['pet_name']) ?></h3><span class="vm-subtitle"><?= e($petDescription) ?></span></div>
                    </div>
                    <dl class="vm-card-facts pet-facts">
                      <div><dt>Owner</dt><dd><?= e($patient['owner_name']) ?></dd></div>
                      <div><dt>Age</dt><dd><?= e(vm_age($patient['birth_date'] ?? null)) ?></dd></div>
                      <div><dt>Visits</dt><dd><?= (int) $patient['visit_count'] ?></dd></div>
                      <div><dt>Last visit</dt><dd><?= e(vm_date($patient['last_visit'] ?? null)) ?></dd></div>
                    </dl>
                    <div class="vm-card-actions pet-actions">
                      <button class="button small vm-open-patient" type="button" data-pet="<?= $petId ?>" data-pet-name="<?= e($patient['pet_name']) ?>" data-owner="<?= e($patient['owner_name']) ?>" data-photo="<?= e($photo) ?>" data-description="<?= e($petDescription) ?>">View records</button>
                      <button class="button secondary small vm-open-patient" type="button" data-pet="<?= $petId ?>" data-pet-name="<?= e($patient['pet_name']) ?>" data-owner="<?= e($patient['owner_name']) ?>" data-photo="<?= e($photo) ?>" data-description="<?= e($petDescription) ?>" data-tab="vaccines">Vaccinations</button>
                    </div>
                    <template id="vm-patient-<?= $petId ?>">
                      <section class="vm-pane" data-pane="records">
                        <div class="vm-section-title"><h3>Consultation history</h3><?php if (!empty($visitsByPet[$petId])): ?><span class="data-count"><?= count($visitsByPet[$petId]) ?> visits</span><?php endif; ?></div>
                        <?php if (!empty($visitsByPet[$petId])): ?>
                          <div class="vm-list">
                            <?php foreach ($visitsByPet[$petId] as $visit): ?>
                              <article class="vm-visit <?= $visit['status'] === 'Complete' ? 'is-done' : 'is-open' ?>">
                                <div class="vm-visit-top">
                                  <strong><?= e(vm_date($visit['appointment_date'], 'D, M j, Y · g:i A')) ?></strong>
                                  <span class="status <?= e(role_status_class($visit['status'])) ?>"><?= e($visit['status']) ?></span>
                                </div>
                                <dl class="vm-visit-grid">
                                  <div><dt>Diagnosis</dt><dd><?= e($visit['diagnosis'] ?: 'Not recorded') ?></dd></div>
                                  <div><dt>Treatment</dt><dd><?= e($visit['treatment'] ?: 'Not recorded') ?></dd></div>
                                  <div><dt>Symptoms</dt><dd><?= e($visit['symptoms'] ?: 'Not recorded') ?></dd></div>
                                  <div><dt>Examination</dt><dd><?= e($visit['examination'] ?: 'Not recorded') ?></dd></div>
                                  <div><dt>Recommendations</dt><dd><?= e($visit['recommendations'] ?: 'Not recorded') ?></dd></div>
                                  <div><dt>Follow-up</dt><dd><?= e(vm_date($visit['follow_up_date'] ?? null)) ?></dd></div>
                                </dl>
                                <?php if ($visit['status'] === 'In Consultation'
                                    && new DateTimeImmutable((string) $visit['appointment_date']) <= new DateTimeImmutable('now')): ?>
                                  <div class="vm-visit-actions actions">
                                    <button
                                      class="button small vm-record-btn"
                                      type="button"
                                      data-id="<?= (int) $visit['appointment_id'] ?>"
                                      data-symptoms="<?= e($visit['symptoms'] ?: '') ?>"
                                      data-examination="<?= e($visit['examination'] ?: '') ?>"
                                      data-diagnosis="<?= e($visit['diagnosis'] ?: '') ?>"
                                      data-treatment="<?= e($visit['treatment'] ?: '') ?>"
                                      data-notes="<?= e($visit['recommendations'] ?: '') ?>"
                                      data-follow-up="<?= e($visit['follow_up_date'] ?: '') ?>"
                                      data-finalized="<?= (int) $visit['is_finalized'] ?>"
                                    ><?= !empty($visit['is_finalized']) ? 'Edit findings' : 'Record findings' ?></button>
                                  </div>
                                <?php endif; ?>
                              </article>
                            <?php endforeach; ?>
                          </div>
                        <?php else: ?>
                          <div class="vm-empty"><strong>No consultation records yet</strong>Medical records will appear here after a consultation is documented.</div>
                        <?php endif; ?>
                      </section>
                      <section class="vm-pane" data-pane="vaccines" hidden>
                        <div class="vm-section-title">
                          <h3>Vaccination history</h3>
                          <button class="button small vm-add-vaccine" type="button" data-pet="<?= $petId ?>">+ Record vaccination</button>
                        </div>
                        <?php if ($vaccineLoadError): ?>
                          <div class="notice error">Vaccination history could not be loaded. Please try again later.</div>
                        <?php elseif ($vaccineRows): ?>
                          <div class="vm-table-wrap">
                            <table class="vm-vaccine-table">
                              <thead><tr><th>Vaccine</th><th>Date given</th><th>Next due</th><th>Status</th><th>Notes</th></tr></thead>
                              <tbody>
                                <?php foreach ($vaccineRows as $vaccine): ?>
                                  <?php
                                    $vaccineDue = $vaccine['next_due_date'] ?: null;
                                    $vaccineStatus = 'Up to date';
                                    $vaccineClass = 'ok';
                                    if ($vaccineDue !== null && new DateTimeImmutable($vaccineDue) < $today) {
                                        $vaccineStatus = 'Overdue';
                                        $vaccineClass = 'overdue';
                                    } elseif ($vaccineDue !== null && new DateTimeImmutable($vaccineDue) <= $dueSoon) {
                                        $vaccineStatus = 'Due soon';
                                        $vaccineClass = 'soon';
                                    }
                                  ?>
                                  <tr>
                                    <td data-label="Vaccine"><strong><?= e($vaccine['vaccination_name']) ?></strong></td>
                                    <td data-label="Date given"><?= e(vm_date($vaccine['vaccination_date'])) ?></td>
                                    <td data-label="Next due"><?= e(vm_date($vaccineDue)) ?></td>
                                    <td data-label="Status"><span class="vm-status <?= e($vaccineClass) ?>"><?= e($vaccineStatus) ?></span></td>
                                    <td data-label="Notes"><?= e($vaccine['notes'] ?: '—') ?></td>
                                  </tr>
                                <?php endforeach; ?>
                              </tbody>
                            </table>
                          </div>
                        <?php else: ?>
                          <div class="vm-empty"><strong>No vaccination records yet</strong>Record a vaccine to keep this pet's care history up to date.</div>
                        <?php endif; ?>
                      </section>
                    </template>
                  </article>
                <?php endforeach; ?>
              </div>
            <?php else: ?>
              <div class="vm-empty empty"><strong>No assigned patients yet</strong>Patients will appear here when appointments are assigned to you.</div>
            <?php endif; ?>
            <div class="vm-empty empty" id="vm-no-results" hidden><strong>No matching patients</strong>Try a different pet, owner or species name.</div>
            </div>
          </div>
        </section>

        <dialog class="vm-modal" id="vm-patient-dialog" aria-labelledby="vm-dialog-title">
          <div class="vm-modal-head panel-header">
            <div class="vm-card-head">
              <span class="vm-photo" id="vm-dialog-photo" aria-hidden="true"></span>
              <div><h2 id="vm-dialog-title">Patient records</h2><p id="vm-dialog-subtitle"></p></div>
            </div>
            <button class="button ghost small vm-close" type="button" data-close-patient aria-label="Close">✕</button>
          </div>
          <div class="vm-modal-body">
            <div class="vm-tabs pet-view-tabs" role="tablist" aria-label="Patient information">
              <button class="vm-tab" type="button" role="tab" data-tab="records" aria-selected="true">Medical records</button>
              <button class="vm-tab" type="button" role="tab" data-tab="vaccines" aria-selected="false">Vaccinations</button>
            </div>
            <div id="vm-patient-content"></div>
          </div>
        </dialog>

        <dialog class="vm-modal vm-dialog-form" id="vm-record-dialog" aria-labelledby="vm-record-title">
          <div class="vm-modal-head panel-header"><h2 id="vm-record-title">Medical record</h2><button class="button ghost small vm-close" type="button" data-close-record aria-label="Close">✕</button></div>
          <?php if ($error !== '' && ($reopen['type'] ?? '') === 'record'): ?><div class="notice error vm-error" role="alert"><?= e($error) ?></div><?php endif; ?>
          <form class="dlg-form" method="post" id="vm-record-form">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="appointment_id" id="vm-record-id">
            <input type="hidden" name="action" value="save_record">
            <div class="form-grid">
              <label class="field full">Symptoms<textarea name="symptoms" id="vm-record-symptoms" maxlength="6000" rows="3"></textarea></label>
              <label class="field full">Examination findings<textarea name="examination" id="vm-record-examination" maxlength="6000" rows="3"></textarea></label>
              <label class="field full">Diagnosis<textarea name="diagnosis" id="vm-record-diagnosis" required maxlength="6000" rows="3"></textarea></label>
              <label class="field full">Treatment<textarea name="treatment" id="vm-record-treatment" maxlength="6000" rows="3"></textarea></label>
              <label class="field full">Recommendations<textarea name="notes" id="vm-record-notes" maxlength="6000" rows="3"></textarea></label>
              <label class="field full">Follow-up date<input type="date" name="follow_up_date" id="vm-record-follow-up"></label>
            </div>
            <div class="actions"><button class="button" type="submit">Save and finalize record</button></div>
          </form>
          <form method="post" id="vm-complete-form" class="dialog-form vm-complete">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="appointment_id" id="vm-complete-id">
            <input type="hidden" name="action" value="complete">
            <button class="button secondary" type="submit">Complete consultation</button>
          </form>
        </dialog>

        <dialog class="vm-modal vm-dialog-form" id="vm-vaccine-dialog" aria-labelledby="vm-vaccine-title">
          <div class="vm-modal-head panel-header"><div><h2 id="vm-vaccine-title">Record vaccination</h2><p id="vm-vaccine-subtitle"></p></div><button class="button ghost small vm-close" type="button" data-close-vaccine aria-label="Close">✕</button></div>
          <?php if ($error !== '' && ($reopen['type'] ?? '') === 'vaccine'): ?><div class="notice error vm-error" role="alert"><?= e($error) ?></div><?php endif; ?>
          <form class="dlg-form" method="post" id="vm-vaccine-form">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_vaccine">
            <input type="hidden" name="pet_id" id="vm-vaccine-pet">
            <div class="form-grid">
              <label class="field full">Related appointment (optional)
                <select name="appointment_id" id="vm-vaccine-appointment">
                  <option value="0">No appointment</option>
                  <?php foreach ($appointments as $appointment): ?>
                    <?php if ($appointment['status'] === 'In Consultation'
                        && new DateTimeImmutable((string) $appointment['appointment_date']) <= new DateTimeImmutable('now')): ?>
                      <option value="<?= (int) $appointment['appointment_id'] ?>" data-pet-id="<?= (int) $appointment['pet_id'] ?>">
                        <?= e($appointment['pet_name'] . ' · ' . vm_date($appointment['appointment_date'], 'M j, Y')) ?>
                      </option>
                    <?php endif; ?>
                  <?php endforeach; ?>
                </select>
              </label>
              <label class="field full">Vaccine name<input name="vaccination_name" id="vm-vaccine-name" maxlength="100" required></label>
              <label class="field">Date given<input type="date" name="vaccination_date" id="vm-vaccine-date" max="<?= date('Y-m-d') ?>" required></label>
              <label class="field">Next due date<input type="date" name="next_due_date" id="vm-vaccine-due"></label>
              <label class="field full">Notes<textarea name="notes" id="vm-vaccine-notes" maxlength="255" rows="3"></textarea></label>
            </div>
            <div class="actions"><button class="button secondary" type="button" data-close-vaccine>Cancel</button><button class="button" type="submit">Save vaccination</button></div>
          </form>
        </dialog>

        <?php
        $initial = $reopen;
        if ($initial !== null && $initial['type'] === 'record' && empty($initial['pet_id'])) {
            $initial['pet_id'] = $petByAppointment[(int) $initial['appointment_id']] ?? 0;
        }
        $vaccineAppointmentId = $initial !== null && ($initial['type'] ?? '') === 'vaccine'
            ? vm_entity_id($initial['appointment_id'] ?? null)
            : $requestedAppointmentId;
        $requestedVaccinationAppointment = null;
        foreach ($appointments as $appointment) {
            if ((int) $appointment['appointment_id'] === $vaccineAppointmentId
                && (int) $appointment['vaccination_only'] === 1
                && $appointment['status'] === 'In Consultation'
                && new DateTimeImmutable((string) $appointment['appointment_date']) <= new DateTimeImmutable('now')) {
                $requestedVaccinationAppointment = $appointment;
                break;
            }
        }
        if ($initial === null && $requestedVaccinationAppointment !== null) {
            $initial = [
                'type' => 'vaccine',
                'pet_id' => (int) $requestedVaccinationAppointment['pet_id'],
                'appointment_id' => $requestedAppointmentId,
                'pet_name' => (string) $requestedVaccinationAppointment['pet_name'],
                'vaccination_name' => (string) $requestedVaccinationAppointment['vaccination_names'],
                'vaccination_date' => date('Y-m-d'),
            ];
        } elseif ($initial !== null && ($initial['type'] ?? '') === 'vaccine'
            && $requestedVaccinationAppointment !== null) {
            $initial['pet_name'] = (string) $requestedVaccinationAppointment['pet_name'];
        } elseif ($initial === null && $requestedAppointmentId > 0 && isset($visitByAppointment[$requestedAppointmentId])) {
            $visit = $visitByAppointment[$requestedAppointmentId];
            $initial = [
                'type' => 'record-open',
                'pet_id' => $petByAppointment[$requestedAppointmentId],
                'appointment_id' => $requestedAppointmentId,
                'symptoms' => $visit['symptoms'] ?? '',
                'examination' => $visit['examination'] ?? '',
                'diagnosis' => $visit['diagnosis'] ?? '',
                'treatment' => $visit['treatment'] ?? '',
                'notes' => $visit['recommendations'] ?? '',
                'follow_up_date' => $visit['follow_up_date'] ?? '',
            ];
        } elseif ($initial === null && $requestedPetId > 0) {
            $patientIds = array_map(static function (array $patient): int {
                return (int) $patient['pet_id'];
            }, $patients);
            if (in_array($requestedPetId, $patientIds, true)) {
                $initial = ['type' => 'patient', 'pet_id' => $requestedPetId, 'tab' => $requestedTab];
            }
        }
        ?>
        <script>
          (function () {
            const patientDialog = document.getElementById('vm-patient-dialog');
            const recordDialog = document.getElementById('vm-record-dialog');
            const vaccineDialog = document.getElementById('vm-vaccine-dialog');
            const content = document.getElementById('vm-patient-content');
            const search = document.getElementById('vm-search');
            const patientCards = Array.from(document.querySelectorAll('[data-patient-card]'));
            const recordForm = document.getElementById('vm-record-form');
            const recordFields = Array.from(recordForm.querySelectorAll('textarea,input:not([type="hidden"])'));
            const completeForm = document.getElementById('vm-complete-form');
            const vaccineForm = document.getElementById('vm-vaccine-form');
            const appointmentSelect = document.getElementById('vm-vaccine-appointment');
            let recordValues = [];
            let vaccineDirty = false;
            let currentPetId = 0;
            let currentPetName = '';

            function setTab(tab) {
              document.querySelectorAll('.vm-tab').forEach(function (button) {
                button.setAttribute('aria-selected', button.dataset.tab === tab ? 'true' : 'false');
              });
              content.querySelectorAll('[data-pane]').forEach(function (pane) {
                pane.hidden = pane.dataset.pane !== tab;
              });
            }

            function openPatient(button, tab) {
              currentPetId = Number(button.dataset.pet);
              currentPetName = button.dataset.petName;
              const template = document.getElementById('vm-patient-' + currentPetId);
              if (!template) return;
              document.getElementById('vm-dialog-title').textContent = button.dataset.petName;
              document.getElementById('vm-dialog-subtitle').textContent =
                [button.dataset.description, 'Owner: ' + button.dataset.owner].filter(Boolean).join(' · ');
              const photo = document.getElementById('vm-dialog-photo');
              if (button.dataset.photo) {
                photo.innerHTML = '';
                const image = document.createElement('img');
                image.src = button.dataset.photo;
                image.alt = '';
                image.loading = 'lazy';
                photo.appendChild(image);
              } else {
                photo.textContent = button.dataset.petName.trim().charAt(0).toUpperCase();
              }
              content.replaceChildren(template.content.cloneNode(true));
              setTab(tab || button.dataset.tab || 'records');
              if (!patientDialog.open) patientDialog.showModal();
            }

            function recordChanged() {
              return recordFields.some(function (field, index) {
                return field.value !== recordValues[index];
              });
            }

            function closeRecord() {
              if (recordChanged() && !window.confirm('Discard your unsaved medical record changes?')) return;
              recordDialog.close();
            }

            function openRecord(button, values) {
              const data = values || button.dataset;
              document.getElementById('vm-record-id').value = data.id || data.appointment_id || '';
              document.getElementById('vm-complete-id').value = data.id || data.appointment_id || '';
              document.getElementById('vm-record-symptoms').value = data.symptoms || '';
              document.getElementById('vm-record-examination').value = data.examination || '';
              document.getElementById('vm-record-diagnosis').value = data.diagnosis || '';
              document.getElementById('vm-record-treatment').value = data.treatment || '';
              document.getElementById('vm-record-notes').value = data.notes || '';
              document.getElementById('vm-record-follow-up').value = data.followUp || data.follow_up_date || '';
              recordValues = recordFields.map(function (field) { return field.value; });
              if (values) recordValues = recordFields.map(function () { return ''; });
              recordDialog.showModal();
            }

            function filterAppointments() {
              const petId = document.getElementById('vm-vaccine-pet').value;
              Array.from(appointmentSelect.options).forEach(function (option) {
                if (option.value === '0') return;
                option.hidden = option.dataset.petId !== petId;
              });
              const selected = appointmentSelect.selectedOptions[0];
              if (selected && selected.value !== '0' && selected.dataset.petId !== petId) {
                appointmentSelect.value = '0';
              }
            }

            function openVaccine(petId, values) {
              vaccineForm.reset();
              document.getElementById('vm-vaccine-pet').value = String(petId || currentPetId);
              document.getElementById('vm-vaccine-subtitle').textContent = currentPetName ? 'For ' + currentPetName : '';
              filterAppointments();
              if (values) {
                appointmentSelect.value = values.appointment_id || '0';
                document.getElementById('vm-vaccine-name').value = values.vaccination_name || '';
                document.getElementById('vm-vaccine-date').value = values.vaccination_date || '';
                document.getElementById('vm-vaccine-due').value = values.next_due_date || '';
                document.getElementById('vm-vaccine-notes').value = values.notes || '';
                filterAppointments();
              }
              vaccineDirty = Boolean(values && serverError);
              vaccineDialog.showModal();
            }

            function closeVaccine() {
              if (vaccineDirty && !window.confirm('Discard your unsaved vaccination details?')) return;
              vaccineDialog.close();
              vaccineForm.reset();
              vaccineDirty = false;
            }

            if (search) {
              search.addEventListener('input', function () {
                const query = search.value.trim().toLocaleLowerCase();
                let visible = 0;
                patientCards.forEach(function (card) {
                  const matches = !query || card.dataset.search.indexOf(query) !== -1;
                  card.hidden = !matches;
                  if (matches) visible++;
                });
                document.getElementById('vm-no-results').hidden = visible !== 0;
                document.getElementById('vm-search-count').textContent = query ? visible + ' matching patients' : '';
              });
            }

            document.addEventListener('click', function (event) {
              const target = event.target;
              const patientButton = target.closest('.vm-open-patient');
              if (patientButton) {
                openPatient(patientButton, patientButton.dataset.tab);
                return;
              }
              if (target.closest('[data-close-patient]')) {
                patientDialog.close();
                return;
              }
              const tabButton = target.closest('.vm-tab');
              if (tabButton) {
                setTab(tabButton.dataset.tab);
                return;
              }
              const recordButton = target.closest('.vm-record-btn');
              if (recordButton) {
                openRecord(recordButton, null);
                return;
              }
              if (target.closest('[data-close-record]')) {
                closeRecord();
                return;
              }
              const vaccineButton = target.closest('.vm-add-vaccine');
              if (vaccineButton) {
                openVaccine(vaccineButton.dataset.pet);
                return;
              }
              if (target.closest('[data-close-vaccine]')) closeVaccine();
            });

            recordDialog.addEventListener('cancel', function (event) {
              if (recordChanged() && !window.confirm('Discard your unsaved medical record changes?')) event.preventDefault();
            });
            completeForm.addEventListener('submit', function (event) {
              if (recordChanged() && !window.confirm('Complete this consultation without saving your unsaved medical record changes?')) event.preventDefault();
            });
            vaccineForm.addEventListener('input', function () { vaccineDirty = true; });
            vaccineForm.addEventListener('change', function () { vaccineDirty = true; });
            vaccineForm.addEventListener('submit', function () {
              vaccineDirty = false;
              vaccineForm.querySelector('button[type="submit"]').disabled = true;
            });
            vaccineDialog.addEventListener('cancel', function (event) {
              if (vaccineDirty && !window.confirm('Discard your unsaved vaccination details?')) event.preventDefault();
              else vaccineDirty = false;
            });
            appointmentSelect.addEventListener('change', filterAppointments);

            const initial = <?= json_encode($initial, $recordJson) ?: 'null' ?>;
            const serverError = <?= json_encode($error, $recordJson) ?: '""' ?>;
            if (initial) {
              const card = patientCards.find(function (item) {
                return Number(item.querySelector('.vm-open-patient').dataset.pet) === Number(initial.pet_id);
              });
              const button = card && card.querySelector('.vm-open-patient');
              if (button) {
                openPatient(button, initial.tab || (initial.type === 'vaccine' ? 'vaccines' : 'records'));
                if (initial.type === 'record') {
                  openRecord(null, initial);
                  if (serverError) recordValues = recordFields.map(function () { return ''; });
                } else if (initial.type === 'vaccine') {
                  openVaccine(initial.pet_id, initial);
                } else if (initial.type === 'record-open') {
                  const recordButton = content.querySelector('.vm-record-btn[data-id="' + initial.appointment_id + '"]');
                  if (recordButton) openRecord(recordButton, null);
                }
              } else if (initial.type === 'record' || initial.type === 'record-open') {
                openRecord(null, initial);
                if (serverError) recordValues = recordFields.map(function () { return ''; });
              } else if (initial.type === 'vaccine') {
                currentPetId = Number(initial.pet_id);
                currentPetName = initial.pet_name || '';
                openVaccine(initial.pet_id, initial);
              }
            }
          }());
        </script>
        <?php
    }
);