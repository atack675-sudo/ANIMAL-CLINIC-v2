<?php
require_once __DIR__ . '/../includes/role_layout.php';
require_role(['admin']);

$pdo = db();
$error = '';
$success = '';

function admin_groomer_schedule_time(string $value): ?string
{
    return preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $value) ? $value . ':00' : null;
}

function admin_groomer_schedule_request_days(): array
{
    $rawDays = $_POST['work_days'] ?? [];
    if (!is_array($rawDays)) {
        throw new InvalidArgumentException('Choose at least one working day.');
    }
    $startTimes = is_array($_POST['start_times'] ?? null) ? $_POST['start_times'] : [];
    $endTimes = is_array($_POST['end_times'] ?? null) ? $_POST['end_times'] : [];
    $rawBreaks = is_array($_POST['breaks'] ?? null) ? $_POST['breaks'] : [];
    $days = [];

    foreach ($rawDays as $rawDay) {
        if (!is_string($rawDay) && !is_int($rawDay)) {
            throw new InvalidArgumentException('Choose valid working days.');
        }
        $day = filter_var($rawDay, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 7]]);
        if ($day === false) {
            throw new InvalidArgumentException('Choose valid working days.');
        }
        $day = (int) $day;
        if (isset($days[$day])) {
            continue;
        }

        $start = admin_groomer_schedule_time(is_string($startTimes[$day] ?? null) ? $startTimes[$day] : '');
        $end = admin_groomer_schedule_time(is_string($endTimes[$day] ?? null) ? $endTimes[$day] : '');
        if ($start === null || $end === null || $start >= $end) {
            throw new InvalidArgumentException('Enter valid working hours for each selected day.');
        }

        $breaks = [];
        $dayBreaks = $rawBreaks[$day] ?? [];
        if (!is_array($dayBreaks)) {
            throw new InvalidArgumentException('Enter valid break times.');
        }
        foreach ($dayBreaks as $break) {
            if (!is_array($break)
                || (isset($break['start_time']) && !is_string($break['start_time']))
                || (isset($break['end_time']) && !is_string($break['end_time']))) {
                throw new InvalidArgumentException('Enter valid break times.');
            }
            $breakStartValue = is_string($break['start_time'] ?? null) ? $break['start_time'] : '';
            $breakEndValue = is_string($break['end_time'] ?? null) ? $break['end_time'] : '';
            if ($breakStartValue === '' && $breakEndValue === '') {
                continue;
            }
            $breakStart = admin_groomer_schedule_time($breakStartValue);
            $breakEnd = admin_groomer_schedule_time($breakEndValue);
            if ($breakStart === null || $breakEnd === null || $breakStart >= $breakEnd
                || $breakStart < $start || $breakEnd > $end) {
                throw new InvalidArgumentException('Breaks must be valid and fall within working hours.');
            }
            $breaks[] = ['start_time' => $breakStart, 'end_time' => $breakEnd];
        }
        usort($breaks, static function (array $first, array $second): int {
            return strcmp($first['start_time'], $second['start_time']);
        });
        for ($index = 1; $index < count($breaks); $index++) {
            if ($breaks[$index]['start_time'] < $breaks[$index - 1]['end_time']) {
                throw new InvalidArgumentException('Break times cannot overlap.');
            }
        }
        $days[$day] = [
            'start_time' => $start,
            'end_time' => $end,
            'breaks' => $breaks,
        ];
    }
    if (!$days) {
        throw new InvalidArgumentException('Choose at least one working day.');
    }
    return $days;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!csrf_valid(posted_string('csrf'))) {
        $error = 'Your session expired. Reload the page and try again.';
    } else {
        $action = posted_string('action');
        $requestId = filter_var(posted_string('request_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $reviewNote = mb_substr(trim(posted_string('review_note')), 0, 255);
        if ($requestId === false || !in_array($action, ['approve_schedule', 'finish_schedule', 'save_schedule', 'reject_schedule', 'approve_leave', 'reject_leave'], true)) {
            $error = 'Choose a valid groomer schedule or leave request.';
        } else {
            try {
                $pdo->beginTransaction();
                if (in_array($action, ['approve_schedule', 'finish_schedule', 'save_schedule', 'reject_schedule'], true)) {
                    $lookup = $pdo->prepare(
                        'SELECT r.groomer_id, g.full_name, g.user_id
                         FROM GroomerScheduleRequests r JOIN Groomers g ON g.groomer_id = r.groomer_id
                         WHERE r.request_id = ?'
                    );
                    $lookup->execute([(int) $requestId]);
                    $profile = $lookup->fetch();
                    if (!$profile) {
                        throw new InvalidArgumentException('That groomer schedule request no longer exists.');
                    }
                    $groomerId = (int) $profile['groomer_id'];
                    $groomerLock = $pdo->prepare('SELECT groomer_id FROM Groomers WHERE groomer_id = ? FOR UPDATE');
                    $groomerLock->execute([$groomerId]);
                    $requestStatement = $pdo->prepare(
                        "SELECT status FROM GroomerScheduleRequests WHERE request_id = ? AND groomer_id = ? FOR UPDATE"
                    );
                    $requestStatement->execute([(int) $requestId, $groomerId]);
                    if ($requestStatement->fetchColumn() !== 'Pending') {
                        throw new InvalidArgumentException('This schedule request has already been reviewed.');
                    }

                    if (in_array($action, ['finish_schedule', 'save_schedule'], true)) {
                        $editedDays = admin_groomer_schedule_request_days();
                        $pdo->prepare('DELETE FROM GroomerScheduleRequestDays WHERE request_id = ?')->execute([(int) $requestId]);
                        $insertRequestDay = $pdo->prepare(
                            'INSERT INTO GroomerScheduleRequestDays (request_id, day_of_week, start_time, end_time)
                             VALUES (?, ?, ?, ?)'
                        );
                        $insertRequestBreak = $pdo->prepare(
                            'INSERT INTO GroomerScheduleRequestBreaks (request_id, day_of_week, start_time, end_time)
                             VALUES (?, ?, ?, ?)'
                        );
                        foreach ($editedDays as $dayNumber => $day) {
                            $insertRequestDay->execute([(int) $requestId, $dayNumber, $day['start_time'], $day['end_time']]);
                            foreach ($day['breaks'] as $break) {
                                $insertRequestBreak->execute([
                                    (int) $requestId,
                                    $dayNumber,
                                    $break['start_time'],
                                    $break['end_time'],
                                ]);
                            }
                        }
                    }

                    if (in_array($action, ['approve_schedule', 'finish_schedule'], true)) {
                        $dayStatement = $pdo->prepare(
                            'SELECT day_of_week, start_time, end_time
                             FROM GroomerScheduleRequestDays WHERE request_id = ? ORDER BY day_of_week'
                        );
                        $dayStatement->execute([(int) $requestId]);
                        $days = [];
                        foreach ($dayStatement->fetchAll() as $day) {
                            $days[(int) $day['day_of_week']] = $day;
                        }
                        if (!$days) {
                            throw new InvalidArgumentException('This request has no working days and cannot be approved.');
                        }
                        $breakStatement = $pdo->prepare(
                            'SELECT day_of_week, start_time, end_time
                             FROM GroomerScheduleRequestBreaks WHERE request_id = ? ORDER BY day_of_week, start_time'
                        );
                        $breakStatement->execute([(int) $requestId]);
                        $breaks = [];
                        foreach ($breakStatement->fetchAll() as $break) {
                            $breaks[(int) $break['day_of_week']][] = $break;
                        }

                        $activeStatuses = ['Pending', 'Scheduled', 'Waiting', 'Check-in', 'In Consultation'];
                        $statusPlaceholders = implode(',', array_fill(0, count($activeStatuses), '?'));
                        $appointmentStatement = $pdo->prepare(
                            "SELECT DISTINCT a.appointment_id, a.appointment_date, a.duration_minutes
                             FROM Appointments a
                             JOIN AppointmentServices aps ON aps.appointment_id = a.appointment_id
                             JOIN Services s ON s.service_id = aps.service_id
                             WHERE aps.groomer_id = ? AND s.service_category = 'Grooming & Hygiene'
                               AND a.archived_at IS NULL
                               AND a.status IN ($statusPlaceholders) AND a.appointment_date >= NOW()
                             ORDER BY a.appointment_date FOR UPDATE"
                        );
                        $appointmentStatement->execute(array_merge([$groomerId], $activeStatuses));
                        foreach ($appointmentStatement->fetchAll() as $appointment) {
                            $visitAt = new DateTimeImmutable((string) $appointment['appointment_date']);
                            $dayNumber = (int) $visitAt->format('N');
                            if (!isset($days[$dayNumber])) {
                                throw new InvalidArgumentException('Cannot approve: assigned appointment #' . (int) $appointment['appointment_id'] . ' falls on a proposed non-working day.');
                            }
                            $visitEnd = $visitAt->modify('+' . (int) $appointment['duration_minutes'] . ' minutes');
                            $workStart = new DateTimeImmutable($visitAt->format('Y-m-d') . ' ' . $days[$dayNumber]['start_time']);
                            $workEnd = new DateTimeImmutable($visitAt->format('Y-m-d') . ' ' . $days[$dayNumber]['end_time']);
                            if ($visitAt < $workStart || $visitEnd > $workEnd) {
                                throw new InvalidArgumentException('Cannot approve: assigned appointment #' . (int) $appointment['appointment_id'] . ' falls outside the proposed working hours.');
                            }
                            foreach ($breaks[$dayNumber] ?? [] as $break) {
                                $breakStart = new DateTimeImmutable($visitAt->format('Y-m-d') . ' ' . $break['start_time']);
                                $breakEnd = new DateTimeImmutable($visitAt->format('Y-m-d') . ' ' . $break['end_time']);
                                if ($visitAt < $breakEnd && $visitEnd > $breakStart) {
                                    throw new InvalidArgumentException('Cannot approve: assigned appointment #' . (int) $appointment['appointment_id'] . ' overlaps a proposed break.');
                                }
                            }
                        }

                        $pdo->prepare('DELETE FROM GroomerScheduleBreaks WHERE groomer_id = ?')->execute([$groomerId]);
                        $pdo->prepare('DELETE FROM GroomerSchedules WHERE groomer_id = ?')->execute([$groomerId]);
                        $insertDay = $pdo->prepare(
                            'INSERT INTO GroomerSchedules (groomer_id, day_of_week, start_time, end_time) VALUES (?, ?, ?, ?)'
                        );
                        $insertBreak = $pdo->prepare(
                            'INSERT INTO GroomerScheduleBreaks (groomer_id, day_of_week, start_time, end_time) VALUES (?, ?, ?, ?)'
                        );
                        foreach ($days as $dayNumber => $day) {
                            $insertDay->execute([$groomerId, $dayNumber, $day['start_time'], $day['end_time']]);
                            foreach ($breaks[$dayNumber] ?? [] as $break) {
                                $insertBreak->execute([$groomerId, $dayNumber, $break['start_time'], $break['end_time']]);
                            }
                        }
                        $newStatus = 'Approved';
                    } elseif ($action === 'save_schedule') {
                        role_log(
                            $pdo,
                            (int) $_SESSION['user_id'],
                            'groomer.schedule.edited',
                            'groomer_schedule_request',
                            (int) $requestId,
                            $reviewNote !== '' ? $reviewNote : $profile['full_name']
                        );
                        $success = 'Schedule edits saved. The request is still pending review.';
                        $newStatus = null;
                    } else {
                        $newStatus = 'Rejected';
                    }
                    if ($newStatus !== null) {
                        $pdo->prepare(
                            'UPDATE GroomerScheduleRequests
                             SET status = ?, reviewed_by_user_id = ?, reviewed_at = NOW(), review_note = ?
                             WHERE request_id = ?'
                        )->execute([$newStatus, (int) $_SESSION['user_id'], $reviewNote !== '' ? $reviewNote : null, (int) $requestId]);
                        notification_send_users(
                            $pdo,
                            !empty($profile['user_id']) ? [(int) $profile['user_id']] : [],
                            'schedule',
                            'Grooming schedule request ' . strtolower($newStatus),
                            'Your working hours request was ' . strtolower($newStatus) . '.' . ($reviewNote !== '' ? ' Admin note: ' . $reviewNote : ''),
                            'groomer_schedule.php',
                            'groomer_schedule_reviewed_' . (int) $requestId
                        );
                        role_log($pdo, (int) $_SESSION['user_id'], 'groomer.schedule.' . strtolower($newStatus), 'groomer_schedule_request', (int) $requestId, $reviewNote !== '' ? $reviewNote : $profile['full_name']);
                        $success = 'Groomer schedule request ' . strtolower($newStatus) . '.';
                    }
                } else {
                    $lookup = $pdo->prepare(
                        'SELECT l.groomer_id, l.start_date, l.end_date, l.status, g.full_name, g.user_id
                         FROM GroomerLeaves l JOIN Groomers g ON g.groomer_id = l.groomer_id
                         WHERE l.leave_id = ?'
                    );
                    $lookup->execute([(int) $requestId]);
                    $leave = $lookup->fetch();
                    if (!$leave) {
                        throw new InvalidArgumentException('That groomer leave request no longer exists.');
                    }
                    $groomerId = (int) $leave['groomer_id'];
                    $groomerLock = $pdo->prepare('SELECT groomer_id FROM Groomers WHERE groomer_id = ? FOR UPDATE');
                    $groomerLock->execute([$groomerId]);
                    $leaveLock = $pdo->prepare('SELECT status FROM GroomerLeaves WHERE leave_id = ? AND groomer_id = ? FOR UPDATE');
                    $leaveLock->execute([(int) $requestId, $groomerId]);
                    if ($leaveLock->fetchColumn() !== 'Pending') {
                        throw new InvalidArgumentException('This leave request has already been reviewed.');
                    }
                    if ($action === 'approve_leave') {
                        $activeStatuses = ['Pending', 'Scheduled', 'Waiting', 'Check-in', 'In Consultation'];
                        $statusPlaceholders = implode(',', array_fill(0, count($activeStatuses), '?'));
                        $conflictStatement = $pdo->prepare(
                            "SELECT a.appointment_id
                             FROM Appointments a
                             JOIN AppointmentServices aps ON aps.appointment_id = a.appointment_id
                             JOIN Services s ON s.service_id = aps.service_id
                             WHERE aps.groomer_id = ? AND s.service_category = 'Grooming & Hygiene'
                               AND a.archived_at IS NULL
                               AND DATE(a.appointment_date) BETWEEN ? AND ?
                               AND a.status IN ($statusPlaceholders)
                             ORDER BY a.appointment_date LIMIT 1 FOR UPDATE"
                        );
                        $conflictStatement->execute(array_merge([$groomerId, $leave['start_date'], $leave['end_date']], $activeStatuses));
                        $conflictId = $conflictStatement->fetchColumn();
                        if ($conflictId) {
                            throw new InvalidArgumentException('Cannot approve leave while grooming appointment #' . (int) $conflictId . ' is assigned in that period.');
                        }
                        $newStatus = 'Approved';
                    } else {
                        $newStatus = 'Rejected';
                    }
                    $pdo->prepare(
                        'UPDATE GroomerLeaves SET status = ?, reviewed_by_user_id = ?, reviewed_at = NOW(), review_note = ? WHERE leave_id = ?'
                    )->execute([$newStatus, (int) $_SESSION['user_id'], $reviewNote !== '' ? $reviewNote : null, (int) $requestId]);
                    notification_send_users(
                        $pdo,
                        !empty($leave['user_id']) ? [(int) $leave['user_id']] : [],
                        'schedule',
                        'Groomer leave request ' . strtolower($newStatus),
                        'Your leave request from ' . date('M j, Y', strtotime((string) $leave['start_date']))
                            . ' to ' . date('M j, Y', strtotime((string) $leave['end_date']))
                            . ' was ' . strtolower($newStatus) . '.' . ($reviewNote !== '' ? ' Admin note: ' . $reviewNote : ''),
                        'groomer_schedule.php',
                        'groomer_leave_reviewed_' . (int) $requestId
                    );
                    role_log($pdo, (int) $_SESSION['user_id'], 'groomer.leave.' . strtolower($newStatus), 'groomer_leave', (int) $requestId, $reviewNote !== '' ? $reviewNote : $leave['full_name']);
                    $success = 'Groomer leave request ' . strtolower($newStatus) . '.';
                }
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Admin groomer schedule review: ' . $exception->getMessage());
                $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'The request could not be reviewed.';
            }
        }
    }
}

$scheduleRequests = $pdo->query(
    "SELECT r.request_id, r.submitted_at, g.full_name
     FROM GroomerScheduleRequests r JOIN Groomers g ON g.groomer_id = r.groomer_id
     WHERE r.status = 'Pending' ORDER BY r.submitted_at"
)->fetchAll();
$ids = array_map(static function (array $row): int { return (int) $row['request_id']; }, $scheduleRequests);
$requestedDays = [];
$requestedBreaks = [];
if ($ids) {
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $dayStatement = $pdo->prepare("SELECT request_id, day_of_week, start_time, end_time FROM GroomerScheduleRequestDays WHERE request_id IN ($placeholders) ORDER BY request_id, day_of_week");
    $dayStatement->execute($ids);
    foreach ($dayStatement->fetchAll() as $day) {
        $requestedDays[(int) $day['request_id']][] = $day;
    }
    $breakStatement = $pdo->prepare("SELECT request_id, day_of_week, start_time, end_time FROM GroomerScheduleRequestBreaks WHERE request_id IN ($placeholders) ORDER BY request_id, day_of_week, start_time");
    $breakStatement->execute($ids);
    foreach ($breakStatement->fetchAll() as $break) {
        $requestedBreaks[(int) $break['request_id']][(int) $break['day_of_week']][] = $break;
    }
}
$leaveRequests = $pdo->query(
    "SELECT l.leave_id, l.start_date, l.end_date, l.reason, g.full_name
     FROM GroomerLeaves l JOIN Groomers g ON g.groomer_id = l.groomer_id
     WHERE l.status = 'Pending' ORDER BY l.start_date, l.leave_id"
)->fetchAll();
$dayNames = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

role_render('admin', ['groomer_schedules'], 'Groomer Schedule Requests', 'Approve working hours and leave submitted by groomers', function (array $context) use ($scheduleRequests, $requestedDays, $requestedBreaks, $leaveRequests, $dayNames, $error, $success): void {
    ?>
    <style>
      body.role-app.admin .schedule-requests-shell{min-width:0;margin:0 0 16px;padding:14px;display:flex;flex-direction:column;background:#fff;border:1px solid #c9dce9;border-radius:16px;box-shadow:0 5px 18px rgba(0,46,74,.08)}
      body.role-app.admin .schedule-requests-shell>.notice{margin:0 0 12px}
      body.role-app.admin .schedule-request-tabs{min-width:0;margin:0 0 12px;padding:2px 2px 6px;display:flex;align-items:center;gap:10px;overflow-x:auto;scrollbar-color:#b8d2e5 #eef5fa;scrollbar-width:thin}
      body.role-app.admin .schedule-request-tab{min-height:38px;padding:9px 16px;flex:0 0 auto;color:#0b4c78;background:#e6f0f8;border:0;border-radius:999px;font:inherit;font-size:.8rem;font-weight:700;line-height:1.2;white-space:nowrap;cursor:pointer;transition:background-color .15s ease,color .15s ease}
      body.role-app.admin .schedule-request-tab.active{background:#bbd3e5}
      body.role-app.admin .schedule-request-tab:hover,body.role-app.admin .schedule-request-tab:focus-visible{color:#fff;background:#01517d}
      body.role-app.admin .schedule-request-tab:focus-visible{outline:3px solid rgba(2,132,199,.35);outline-offset:2px}
      body.role-app.admin .schedule-request-section-header{box-sizing:border-box;min-height:54px;padding:8px 14px;display:flex;align-items:center;justify-content:space-between;gap:12px;color:#fff;background:#01517d;border:1px solid #01517d;border-radius:10px 10px 0 0}
      body.role-app.admin .schedule-request-section-header h2{min-width:0;margin:0;color:inherit;font-size:1rem;font-weight:700;line-height:1.3}
      body.role-app.admin .schedule-request-count{max-width:42%;overflow:hidden;color:#eaf3fa;font-size:.8rem;font-weight:700;text-align:right;text-overflow:ellipsis;white-space:nowrap}
      body.role-app.admin .schedule-request-body{box-sizing:border-box;height:clamp(300px,calc(100vh - 300px),620px);height:clamp(300px,calc(100dvh - 300px),620px);min-height:300px;overflow:hidden;border:1px solid #c5d9e8;border-top:0;border-radius:0 0 12px 12px}
      body.role-app.admin .schedule-request-view{width:100%;min-width:0;height:100%;min-height:100%;overflow:hidden}
      body.role-app.admin .schedule-request-view[hidden]{display:none!important}
      body.role-app.admin .schedule-request-table-wrap{width:100%;height:100%;overflow:auto;border:0;border-radius:0;box-shadow:none;scrollbar-color:#9fc5df #eef6fc;scrollbar-width:thin}
      body.role-app.admin .schedule-request-table-wrap::-webkit-scrollbar{width:10px;height:10px}
      body.role-app.admin .schedule-request-table-wrap::-webkit-scrollbar-track{background:#eef6fc}
      body.role-app.admin .schedule-request-table-wrap::-webkit-scrollbar-thumb{background:#9fc5df;border:2px solid #eef6fc;border-radius:999px}
      body.role-app.admin .schedule-request-view .records-table{min-width:1000px}
      body.role-app.admin .schedule-request-view .records-table thead th{position:sticky;top:0;z-index:2;background:#dceaf5;border-bottom:1px solid #bdd2e2}
      body.role-app.admin .schedule-request-view .records-table tbody tr.alt td{background:#eef5fc}
      body.role-app.admin .schedule-request-view .records-table tbody tr:hover td{background:#e1effa}
      body.role-app.admin .schedule-request-view .records-table .schedule-hours{white-space:normal;line-height:1.55}
      body.role-app.admin .schedule-request-view .records-table .schedule-hours>div+div{margin-top:7px;padding-top:7px;border-top:1px dashed #d7e8f5}
      body.role-app.admin .schedule-request-view .records-table .schedule-hours small{display:block;margin-top:3px}
      body.role-app.admin .groomer-review-open{width:auto;min-width:0;max-width:100%;padding:7px 13px}
      body.role-app.admin .groomer-leave-review-form{align-items:flex-end;gap:7px}
      body.role-app.admin .groomer-leave-review-form .field{flex:1 1 130px}
      body.role-app.admin .groomer-leave-review-form input{min-height:36px;border-color:#bed4e5;border-radius:8px}
      body.role-app.admin .schedule-review-dialog{width:min(760px,calc(100% - 28px));max-width:760px;max-height:min(90vh,900px);padding:0;overflow:auto;color:#17364d;background:#fff;border:1px solid #c5d9e8;border-radius:16px;box-shadow:0 24px 70px rgba(0,35,60,.28);scrollbar-color:#9fc5df #eef6fc;scrollbar-width:thin}
      body.role-app.admin .schedule-review-dialog::-webkit-scrollbar{width:10px;height:10px}
      body.role-app.admin .schedule-review-dialog::-webkit-scrollbar-track{background:#eef6fc}
      body.role-app.admin .schedule-review-dialog::-webkit-scrollbar-thumb{background:#9fc5df;border:2px solid #eef6fc;border-radius:999px}
      body.role-app.admin .schedule-review-dialog::backdrop{background:rgba(6,31,48,.58);backdrop-filter:blur(2px)}
      body.role-app.admin .schedule-review-dialog form{margin:0}
      body.role-app.admin .schedule-review-dialog-header{position:sticky;top:0;z-index:2;padding:18px 22px;display:flex;align-items:flex-start;justify-content:space-between;gap:12px;color:#fff;background:#01517d}
      body.role-app.admin .schedule-review-dialog-header h2{margin:0;color:inherit;font-size:1.15rem}
      body.role-app.admin .schedule-review-dialog-header p{margin:4px 0 0;color:#e5f2fb;font-size:.85rem}
      body.role-app.admin .schedule-review-close{min-width:36px;min-height:36px;color:#fff;background:transparent;border:1px solid rgba(255,255,255,.55);border-radius:8px;font-size:1.25rem;cursor:pointer}
      body.role-app.admin .schedule-review-content{padding:18px 22px}
      body.role-app.admin .schedule-review-day-tabs{margin:0 0 12px;display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:7px}
      body.role-app.admin .schedule-review-day-tab{min-width:0;min-height:54px;padding:7px 4px;display:grid;place-content:center;gap:3px;color:#0b4c78;background:#f2f7fb;border:1px solid #d2e2ed;border-radius:9px;font:inherit;cursor:pointer;transition:background-color .15s ease,border-color .15s ease,color .15s ease}
      body.role-app.admin .schedule-review-day-tab span{font-size:.82rem;font-weight:700}
      body.role-app.admin .schedule-review-day-tab small{color:#64839a;font-size:.67rem}
      body.role-app.admin .schedule-review-day-tab.is-working{background:#e8f4fb;border-color:#bdd8e9}
      body.role-app.admin .schedule-review-day-tab[aria-selected="true"]{color:#fff;background:#01517d;border-color:#01517d;box-shadow:0 3px 8px rgba(1,81,125,.18)}
      body.role-app.admin .schedule-review-day-tab[aria-selected="true"] small{color:#d8edf8}
      body.role-app.admin .schedule-review-day-tab:focus-visible{outline:3px solid rgba(2,132,199,.35);outline-offset:2px}
      body.role-app.admin .schedule-review-day{padding:16px;border:1px solid #cbdfea;border-radius:12px;background:linear-gradient(180deg,#f9fcfe,#f4f9fc)}
      body.role-app.admin .schedule-review-day-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:10px}
      body.role-app.admin .schedule-review-day-head label{display:flex;align-items:center;gap:9px;font-size:.95rem;font-weight:700}
      body.role-app.admin .schedule-review-day-head input[type=checkbox]{width:18px;height:18px;accent-color:#0783c2}
      body.role-app.admin .schedule-review-day-head .hint{font-weight:600}
      body.role-app.admin .schedule-review-times{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
      body.role-app.admin .schedule-review-times .field input,body.role-app.admin .schedule-review-dialog .schedule-review-note input{min-height:40px;border-color:#bed4e5;border-radius:9px}
      body.role-app.admin .schedule-review-breaks{margin-top:16px;padding-top:13px;border-top:1px solid #dbe8f0}
      body.role-app.admin .schedule-review-breaks-head{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:8px}
      body.role-app.admin .schedule-review-breaks-head strong{font-size:.84rem}
      body.role-app.admin .schedule-review-break-row{display:flex;align-items:flex-end;gap:8px;margin-top:8px}
      body.role-app.admin .schedule-review-break-row .field{flex:1}
      body.role-app.admin .schedule-review-break-empty{margin:8px 0 0;color:#6b879b;font-size:.8rem}
      body.role-app.admin .schedule-review-note{display:block;margin-top:16px}
      body.role-app.admin .schedule-review-dialog-footer{position:sticky;bottom:0;padding:14px 22px;display:flex;justify-content:flex-end;gap:9px;background:#fff;border-top:1px solid #d8e6f0}
      body.role-app.admin .schedule-review-dialog-footer .button{min-height:40px}
      body.role-app.admin .schedule-review-save{color:#fff;background:#0783c2;border-color:#0783c2}
      body.role-app.admin .schedule-review-save:hover{background:#03699f;border-color:#03699f}
      body.role-app.admin .schedule-review-finish{color:#fff;background:#198754;border-color:#198754}
      body.role-app.admin .schedule-review-finish:hover{background:#146c43;border-color:#146c43}
      @media(max-width:600px){body.role-app.admin .schedule-review-content{padding:14px}body.role-app.admin .schedule-review-dialog-header,body.role-app.admin .schedule-review-dialog-footer{padding:14px}body.role-app.admin .schedule-review-day-tabs{gap:4px}body.role-app.admin .schedule-review-day-tab{min-height:48px}body.role-app.admin .schedule-review-day-tab span{font-size:.75rem}body.role-app.admin .schedule-review-day-tab small{font-size:.62rem}body.role-app.admin .schedule-review-day{padding:12px}body.role-app.admin .schedule-review-break-row{align-items:stretch;flex-wrap:wrap}body.role-app.admin .schedule-review-break-row .field{min-width:calc(50% - 8px)}body.role-app.admin .schedule-review-dialog-footer{flex-direction:column-reverse}body.role-app.admin .schedule-review-dialog-footer .button{width:100%}}
      @media(max-width:760px){body.role-app.admin .schedule-request-tabs{gap:7px}body.role-app.admin .schedule-request-tab{min-height:36px;padding:8px 12px;font-size:.74rem}body.role-app.admin .groomer-leave-review-form{align-items:stretch;flex-direction:column}body.role-app.admin .groomer-leave-review-form .field,body.role-app.admin .groomer-leave-review-form .button{width:100%}}
    </style>
    <section class="schedule-requests-shell">
      <?php
      if ($error !== '') {
          echo '<div class="notice error" role="alert">' . e($error) . '</div>';
      }
      if ($success !== '') {
          echo '<div class="notice success" role="status">' . e($success) . '</div>';
      }
      ?>
      <nav class="schedule-request-tabs" role="tablist" aria-label="Groomer schedule requests">
        <button type="button" class="schedule-request-tab active" id="tab-working-hours" role="tab" aria-selected="true" aria-controls="schedule-view-working" data-title="Working schedule requests" data-count="<?= count($scheduleRequests) ?> pending">Working schedule requests</button>
        <button type="button" class="schedule-request-tab" id="tab-leave-requests" role="tab" aria-selected="false" aria-controls="schedule-view-leave" data-title="Leave requests" data-count="<?= count($leaveRequests) ?> pending" tabindex="-1">Leave requests</button>
      </nav>
      <div class="schedule-request-section-header">
        <h2 id="schedule-request-title">Working schedule requests</h2>
        <span class="schedule-request-count" id="schedule-request-count" role="status" aria-live="polite"><?= count($scheduleRequests) ?> pending</span>
      </div>
      <div class="schedule-request-body">
        <section class="schedule-request-view" id="schedule-view-working" role="tabpanel" aria-labelledby="tab-working-hours">
          <div class="table-wrap data-table-card schedule-request-table-wrap" role="region" aria-label="Working schedule requests" tabindex="0">
            <table class="records-table">
              <colgroup><col style="width:24%"><col style="width:11rem"><col style="width:38%"><col style="width:10rem"></colgroup>
              <thead><tr><th>Groomer</th><th>Submitted</th><th>Requested weekly hours</th><th>Review</th></tr></thead>
              <tbody>
                <?php if ($scheduleRequests): ?>
                  <?php foreach ($scheduleRequests as $index => $request): ?>
                    <?php $requestId = (int) $request['request_id']; ?>
                    <tr<?= $index % 2 ? ' class="alt"' : '' ?>>
                      <td data-label="Groomer"><?= e($request['full_name']) ?></td>
                      <td data-label="Submitted"><?= e(date('M j, Y g:i A', strtotime($request['submitted_at']))) ?></td>
                      <td class="schedule-hours" data-label="Requested weekly hours">
                        <?php foreach ($requestedDays[$requestId] ?? [] as $day): ?>
                          <div><strong><?= e($dayNames[(int) $day['day_of_week']]) ?>:</strong>
                            <?= e(date('g:i A', strtotime($day['start_time'])) . '–' . date('g:i A', strtotime($day['end_time']))) ?>
                            <?php $labels = []; foreach ($requestedBreaks[$requestId][(int) $day['day_of_week']] ?? [] as $break) { $labels[] = date('g:i A', strtotime($break['start_time'])) . '–' . date('g:i A', strtotime($break['end_time'])); } ?>
                            <?php if ($labels): ?><small>Break: <?= e(implode(', ', $labels)) ?></small><?php endif; ?>
                          </div>
                        <?php endforeach; ?>
                      </td>
                      <td data-label="Review">
                        <?php
                          $editorDays = [];
                          foreach ($requestedDays[$requestId] ?? [] as $requestedDay) {
                              $dayNumber = (int) $requestedDay['day_of_week'];
                              $editorDays[$dayNumber] = [
                                  'start_time' => substr((string) $requestedDay['start_time'], 0, 5),
                                  'end_time' => substr((string) $requestedDay['end_time'], 0, 5),
                                  'breaks' => [],
                              ];
                          }
                          foreach ($requestedBreaks[$requestId] ?? [] as $dayNumber => $dayBreaks) {
                              foreach ($dayBreaks as $dayBreak) {
                                  $editorDays[(int) $dayNumber]['breaks'][] = [
                                      'start_time' => substr((string) $dayBreak['start_time'], 0, 5),
                                      'end_time' => substr((string) $dayBreak['end_time'], 0, 5),
                                  ];
                              }
                          }
                        ?>
                        <button class="button small groomer-review-open" type="button"
                          data-groomer-name="<?= e($request['full_name']) ?>"
                          data-schedule="<?= e(json_encode($editorDays, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG)) ?>"
                          data-request-id="<?= $requestId ?>">Review</button>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php else: ?>
                  <tr class="empty-row"><td colspan="4"><div class="empty-state-box" role="status"><strong>No working-hour requests</strong><span>Groomer schedule proposals will appear here.</span></div></td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </section>
        <section class="schedule-request-view" id="schedule-view-leave" role="tabpanel" aria-labelledby="tab-leave-requests" hidden>
          <div class="table-wrap data-table-card schedule-request-table-wrap" role="region" aria-label="Leave requests" tabindex="0">
            <table class="records-table">
              <colgroup><col style="width:24%"><col style="width:14rem"><col style="width:30%"><col style="width:20rem"></colgroup>
              <thead><tr><th>Groomer</th><th>Requested dates</th><th>Reason</th><th>Review</th></tr></thead>
              <tbody>
                <?php if ($leaveRequests): ?>
                  <?php foreach ($leaveRequests as $index => $leave): ?>
                    <tr<?= $index % 2 ? ' class="alt"' : '' ?>>
                      <td data-label="Groomer"><?= e($leave['full_name']) ?></td>
                      <td data-label="Requested dates"><?= e(date('M j, Y', strtotime($leave['start_date'])) . ' – ' . date('M j, Y', strtotime($leave['end_date']))) ?></td>
                      <td data-label="Reason"><?= e($leave['reason'] ?: '—') ?></td>
                      <td data-label="Review">
                        <form method="post" class="actions groomer-leave-review-form">
                          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                          <input type="hidden" name="request_id" value="<?= (int) $leave['leave_id'] ?>">
                          <label class="field">Review note<input name="review_note" maxlength="255"></label>
                          <button class="button small" type="submit" name="action" value="approve_leave">Approve</button>
                          <button class="button danger small" type="submit" name="action" value="reject_leave">Reject</button>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php else: ?>
                  <tr class="empty-row"><td colspan="4"><div class="empty-state-box" role="status"><strong>No leave requests</strong><span>Pending leave will not affect booking until approved.</span></div></td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </section>
      </div>
    </section>
    <dialog class="schedule-review-dialog" id="schedule-review-dialog" aria-labelledby="schedule-review-title">
      <form method="post" id="schedule-review-form">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="request_id" id="schedule-review-request-id">
        <header class="schedule-review-dialog-header">
          <div>
            <h2 id="schedule-review-title">Review groomer schedule</h2>
            <p>Save changes to keep this request pending, or finish to publish the final hours.</p>
          </div>
          <button class="schedule-review-close" type="button" aria-label="Close review">&times;</button>
        </header>
        <div class="schedule-review-content">
          <div class="notice" role="status">Assigned grooming appointments are checked against the final hours. Save your edits first if you need to adjust around a conflict.</div>
          <div class="schedule-review-day-tabs" id="schedule-review-day-tabs" role="tablist" aria-label="Select a day to review"></div>
          <section class="schedule-review-day-panel" id="schedule-review-day-panel" role="tabpanel" aria-labelledby="schedule-review-tab-1"></section>
          <div id="schedule-review-payload"></div>
          <label class="field schedule-review-note">Review note (optional)<input name="review_note" maxlength="255"></label>
        </div>
        <footer class="schedule-review-dialog-footer">
          <button class="button danger" type="submit" name="action" value="reject_schedule">Reject request</button>
          <button class="button schedule-review-save" type="submit" name="action" value="save_schedule">Save changes</button>
          <button class="button schedule-review-finish" type="submit" name="action" value="finish_schedule">Finish &amp; publish</button>
        </footer>
      </form>
    </dialog>
    <script>
      (() => {
        const tabs = Array.from(document.querySelectorAll('.schedule-request-tab'));
        const panels = tabs.map((tab) => document.getElementById(tab.getAttribute('aria-controls')));
        const title = document.getElementById('schedule-request-title');
        const count = document.getElementById('schedule-request-count');

        function activateTab(tab, moveFocus) {
          tabs.forEach((item, index) => {
            const active = item === tab;
            item.classList.toggle('active', active);
            item.setAttribute('aria-selected', String(active));
            item.tabIndex = active ? 0 : -1;
            panels[index].hidden = !active;
          });
          title.textContent = tab.dataset.title;
          count.textContent = tab.dataset.count;
          const tableWrap = panels[tabs.indexOf(tab)].querySelector('.schedule-request-table-wrap');
          tableWrap.scrollTop = 0;
          tableWrap.scrollLeft = 0;
          if (moveFocus) tab.focus();
        }

        tabs.forEach((tab, index) => {
          tab.addEventListener('click', () => activateTab(tab, false));
          tab.addEventListener('keydown', (event) => {
            if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft' && event.key !== 'Home' && event.key !== 'End') return;
            event.preventDefault();
            const nextIndex = event.key === 'Home' ? 0
              : event.key === 'End' ? tabs.length - 1
                : event.key === 'ArrowRight' ? (index + 1) % tabs.length
                  : (index - 1 + tabs.length) % tabs.length;
            activateTab(tabs[nextIndex], true);
          });
        });

        const reviewDialog = document.getElementById('schedule-review-dialog');
        const reviewForm = document.getElementById('schedule-review-form');
        const reviewDayTabs = document.getElementById('schedule-review-day-tabs');
        const reviewDayPanel = document.getElementById('schedule-review-day-panel');
        const reviewPayload = document.getElementById('schedule-review-payload');
        const reviewRequestId = document.getElementById('schedule-review-request-id');
        const dayLabels = {1: 'Monday', 2: 'Tuesday', 3: 'Wednesday', 4: 'Thursday', 5: 'Friday', 6: 'Saturday', 7: 'Sunday'};
        let reviewSchedule = {};
        let activeReviewDay = 1;

        function addBreakRow(breakList, values) {
          const row = document.createElement('div');
          row.className = 'schedule-review-break-row';
          row.setAttribute('data-break-row', '');
          row.innerHTML = '<label class="field">Break starts<input type="time" data-break-start></label>'
            + '<label class="field">Break ends<input type="time" data-break-end></label>'
            + '<button class="button secondary small" type="button" data-remove-break>Remove</button>';
          row.querySelector('[data-break-start]').value = values ? values.start_time : '';
          row.querySelector('[data-break-end]').value = values ? values.end_time : '';
          row.querySelector('[data-remove-break]').addEventListener('click', () => {
            row.remove();
            breakList.parentElement.querySelector('[data-break-empty]').hidden = breakList.children.length > 0;
          });
          breakList.appendChild(row);
          breakList.parentElement.querySelector('[data-break-empty]').hidden = true;
        }

        function captureActiveReviewDay() {
          const toggle = reviewDayPanel.querySelector('[data-day-toggle]');
          if (!toggle) return;
          if (!toggle.checked) {
            delete reviewSchedule[activeReviewDay];
            return;
          }
          reviewSchedule[activeReviewDay] = {
            start_time: reviewDayPanel.querySelector('[data-day-start]').value,
            end_time: reviewDayPanel.querySelector('[data-day-end]').value,
            breaks: Array.from(reviewDayPanel.querySelectorAll('[data-break-row]')).map((row) => ({
              start_time: row.querySelector('[data-break-start]').value,
              end_time: row.querySelector('[data-break-end]').value
            }))
          };
        }

        function renderReviewDayTabs(focusDay) {
          reviewDayTabs.replaceChildren();
          for (let day = 1; day <= 7; day++) {
            const isWorking = Boolean(reviewSchedule[day] || reviewSchedule[String(day)]);
            const button = document.createElement('button');
            button.type = 'button';
            button.className = `schedule-review-day-tab${isWorking ? ' is-working' : ''}`;
            button.id = `schedule-review-tab-${day}`;
            button.setAttribute('role', 'tab');
            button.setAttribute('aria-controls', 'schedule-review-day-panel');
            button.setAttribute('aria-selected', String(day === activeReviewDay));
            button.tabIndex = day === activeReviewDay ? 0 : -1;
            button.dataset.day = String(day);
            button.innerHTML = `<span>${dayLabels[day].slice(0, 3)}</span><small>${isWorking ? 'Working' : 'Off'}</small>`;
            button.addEventListener('click', () => {
              captureActiveReviewDay();
              activeReviewDay = day;
              renderReviewDays(day);
            });
            button.addEventListener('keydown', (event) => {
              if (!['ArrowRight', 'ArrowLeft', 'Home', 'End'].includes(event.key)) return;
              event.preventDefault();
              const nextDay = event.key === 'Home' ? 1
                : event.key === 'End' ? 7
                  : event.key === 'ArrowRight' ? (day % 7) + 1
                    : ((day + 5) % 7) + 1;
              captureActiveReviewDay();
              activeReviewDay = nextDay;
              renderReviewDays(nextDay);
            });
            reviewDayTabs.appendChild(button);
          }
          reviewDayPanel.setAttribute('aria-labelledby', `schedule-review-tab-${activeReviewDay}`);
          if (focusDay) {
            const focusButton = reviewDayTabs.querySelector(`[data-day="${focusDay}"]`);
            if (focusButton) focusButton.focus();
          }
        }

        function renderReviewDayPanel() {
          const values = reviewSchedule[activeReviewDay] || reviewSchedule[String(activeReviewDay)];
          reviewDayPanel.innerHTML = `<div class="schedule-review-day">
            <div class="schedule-review-day-head">
              <label><input type="checkbox" data-day-toggle${values ? ' checked' : ''}> ${dayLabels[activeReviewDay]}</label>
              <span class="hint" data-day-status>${values ? 'Working day' : 'Day off'}</span>
            </div>
            <div class="schedule-review-times">
              <label class="field">Start time<input type="time" data-day-start value="${values ? values.start_time : '09:00'}"${values ? '' : ' disabled'}></label>
              <label class="field">End time<input type="time" data-day-end value="${values ? values.end_time : '17:00'}"${values ? '' : ' disabled'}></label>
            </div>
            <div class="schedule-review-breaks">
              <div class="schedule-review-breaks-head">
                <strong>Breaks</strong>
                <button class="button secondary small" type="button" data-add-break${values ? '' : ' disabled'}>Add break</button>
              </div>
              <p class="schedule-review-break-empty" data-break-empty${values && values.breaks.length ? ' hidden' : ''}>No breaks added for this day.</p>
              <div data-break-list></div>
            </div>
          </div>`;
          const breakList = reviewDayPanel.querySelector('[data-break-list]');
          (values && Array.isArray(values.breaks) ? values.breaks : []).forEach((breakValue) => {
            addBreakRow(breakList, breakValue);
          });
          reviewDayPanel.querySelector('[data-add-break]').addEventListener('click', () => addBreakRow(breakList));
          reviewDayPanel.querySelector('[data-day-toggle]').addEventListener('change', () => {
            captureActiveReviewDay();
            renderReviewDays();
            reviewDayPanel.querySelector('[data-day-toggle]').focus();
          });
        }

        function renderReviewDays(focusDay) {
          renderReviewDayTabs(focusDay);
          renderReviewDayPanel();
        }

        function renderSchedulePayload() {
          captureActiveReviewDay();
          reviewPayload.replaceChildren();
          const appendHidden = (name, value) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            reviewPayload.appendChild(input);
          };
          for (let day = 1; day <= 7; day++) {
            const values = reviewSchedule[day] || reviewSchedule[String(day)];
            if (!values) continue;
            appendHidden('work_days[]', String(day));
            appendHidden(`start_times[${day}]`, values.start_time);
            appendHidden(`end_times[${day}]`, values.end_time);
            values.breaks.forEach((breakValue, index) => {
              appendHidden(`breaks[${day}][${index}][start_time]`, breakValue.start_time);
              appendHidden(`breaks[${day}][${index}][end_time]`, breakValue.end_time);
            });
          }
        }

        reviewForm.addEventListener('submit', (event) => {
          if (event.submitter && event.submitter.value === 'reject_schedule') return;
          renderSchedulePayload();
        });

        document.querySelectorAll('.groomer-review-open').forEach((button) => {
          button.addEventListener('click', () => {
            reviewRequestId.value = button.dataset.requestId;
            document.getElementById('schedule-review-title').textContent = `Review ${button.dataset.groomerName}'s schedule`;
            reviewForm.querySelector('[name="review_note"]').value = '';
            reviewSchedule = JSON.parse(button.dataset.schedule || '{}');
            activeReviewDay = 1;
            for (let day = 1; day <= 7; day++) {
              if (reviewSchedule[day] || reviewSchedule[String(day)]) {
                activeReviewDay = day;
                break;
              }
            }
            renderReviewDays();
            reviewDialog.showModal();
          });
        });
        reviewDialog.querySelector('.schedule-review-close').addEventListener('click', () => reviewDialog.close());
        reviewDialog.addEventListener('click', (event) => {
          if (event.target === reviewDialog) reviewDialog.close();
        });
      })();
    </script>
    <?php
});
