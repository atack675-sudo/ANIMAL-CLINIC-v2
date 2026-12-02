<?php
require_once __DIR__ . '/../../includes/role_layout.php';
require_role(['staff']);

function groomer_schedule_time(string $value): ?string
{
    return preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $value) ? $value . ':00' : null;
}

function groomer_schedule_date(string $value): ?DateTimeImmutable
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date instanceof DateTimeImmutable && $date->format('Y-m-d') === $value ? $date : null;
}

$pdo = db();
$embedded = !empty($_GET['embedded']) || !empty($_POST['embedded']) || !empty($GLOBALS['groomer_schedule_embedded']);
$userId = (int) $_SESSION['user_id'];
$profileStatement = $pdo->prepare(
    "SELECT g.groomer_id, g.full_name, s.`role` AS staff_role,
            (s.can_manage_groomer_schedules = 1 OR s.`role` = 'Groomer') AS can_manage_groomer_schedules
     FROM Users u
     JOIN Staff s ON s.staff_id = u.staff_id
     JOIN Groomers g ON g.user_id = u.user_id
     WHERE u.user_id = ? AND u.`role` = 'staff' AND u.status = 'active' AND g.is_available = 1"
);
$profileStatement->execute([$userId]);
$groomer = $profileStatement->fetch();
if (!$groomer) {
    http_response_code(403);
    exit('A linked, active groomer profile is required. Ask clinic staff to link your account in Grooming.');
}
$groomerId = (int) $groomer['groomer_id'];
$scheduleActiveMenu = $groomer['staff_role'] === 'Groomer' ? ['schedules'] : ['grooming'];
$hasScheduleAccess = (bool) $groomer['can_manage_groomer_schedules'];
$days = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
$error = '';
$success = (string) ($_SESSION['groomer_schedule_flash'] ?? '');
unset($_SESSION['groomer_schedule_flash']);
$openPanel = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = posted_string('action');
    $openPanel = $action === 'request_leave' ? 'leave' : 'hours';
    if (!csrf_valid(posted_string('csrf'))) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif (!$hasScheduleAccess) {
        http_response_code(403);
        exit('Admin must grant groomer schedule access before you can request hours or leave.');
    } else {
        try {
            $pdo->beginTransaction();
            $profileLock = $pdo->prepare(
                "SELECT g.groomer_id
                 FROM Users u
                 JOIN Staff s ON s.staff_id = u.staff_id
                 JOIN Groomers g ON g.user_id = u.user_id
                 WHERE u.user_id = ?
                   AND (s.can_manage_groomer_schedules = 1 OR s.`role` = 'Groomer')
                   AND g.is_available = 1
                 FOR UPDATE"
            );
            $profileLock->execute([$userId]);
            if ((int) $profileLock->fetchColumn() !== $groomerId) {
                throw new InvalidArgumentException('Admin schedule access is required before requesting hours or leave.');
            }

            if ($action === 'submit_schedule') {
                $pendingStatement = $pdo->prepare(
                    "SELECT request_id FROM GroomerScheduleRequests
                     WHERE groomer_id = ? AND status = 'Pending'
                     LIMIT 1 FOR UPDATE"
                );
                $pendingStatement->execute([$groomerId]);
                $pendingRequestId = (int) $pendingStatement->fetchColumn();

                $rawDays = $_POST['work_days'] ?? [];
                $startTimes = is_array($_POST['start_times'] ?? null) ? $_POST['start_times'] : [];
                $endTimes = is_array($_POST['end_times'] ?? null) ? $_POST['end_times'] : [];
                $rawBreaks = is_array($_POST['breaks'] ?? null) ? $_POST['breaks'] : [];
                if (!is_array($rawDays)) {
                    throw new InvalidArgumentException('Choose at least one working day.');
                }
                $requestedDays = [];
                foreach ($rawDays as $rawDay) {
                    $day = filter_var($rawDay, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 7]]);
                    if ($day === false || isset($requestedDays[(int) $day])) {
                        if ($day === false) {
                            throw new InvalidArgumentException('Choose valid working days.');
                        }
                        continue;
                    }
                    $day = (int) $day;
                    $start = groomer_schedule_time(is_string($startTimes[$day] ?? null) ? $startTimes[$day] : '');
                    $end = groomer_schedule_time(is_string($endTimes[$day] ?? null) ? $endTimes[$day] : '');
                    if ($start === null || $end === null || $start >= $end) {
                        throw new InvalidArgumentException($days[$day] . ': enter valid working hours.');
                    }

                    $breaks = [];
                    $dayBreaks = $rawBreaks[$day] ?? [];
                    if (!is_array($dayBreaks) || count($dayBreaks) > 6) {
                      throw new InvalidArgumentException($days[$day] . ': add no more than six breaks.');
                    }
                    foreach ($dayBreaks as $break) {
                      if (!is_array($break)) {
                        throw new InvalidArgumentException($days[$day] . ': enter valid break times.');
                        }
                      $breakStartValue = is_string($break['start_time'] ?? null) ? $break['start_time'] : '';
                      $breakEndValue = is_string($break['end_time'] ?? null) ? $break['end_time'] : '';
                      if ($breakStartValue === '' && $breakEndValue === '') {
                        continue;
                      }
                      $breakStart = groomer_schedule_time($breakStartValue);
                      $breakEnd = groomer_schedule_time($breakEndValue);
                      if ($breakStart === null || $breakEnd === null || $breakStart >= $breakEnd
                        || $breakStart < $start || $breakEnd > $end) {
                        throw new InvalidArgumentException($days[$day] . ': breaks must fall within working hours.');
                      }
                      $breaks[] = [$breakStart, $breakEnd];
                    }
                    usort($breaks, static function (array $first, array $second): int {
                      return strcmp($first[0], $second[0]);
                    });
                    for ($index = 1; $index < count($breaks); $index++) {
                      if ($breaks[$index][0] < $breaks[$index - 1][1]) {
                        throw new InvalidArgumentException($days[$day] . ': breaks cannot overlap.');
                      }
                    }
                    $requestedDays[$day] = ['start' => $start, 'end' => $end, 'breaks' => $breaks];
                }
                if (!$requestedDays) {
                    throw new InvalidArgumentException('Choose at least one working day.');
                }

                if ($pendingRequestId > 0) {
                  $requestId = $pendingRequestId;
                  $pdo->prepare('DELETE FROM GroomerScheduleRequestBreaks WHERE request_id = ?')->execute([$requestId]);
                  $pdo->prepare('DELETE FROM GroomerScheduleRequestDays WHERE request_id = ?')->execute([$requestId]);
                  $pdo->prepare(
                    "UPDATE GroomerScheduleRequests
                     SET submitted_at = NOW(), reviewed_by_user_id = NULL, reviewed_at = NULL, review_note = NULL
                     WHERE request_id = ? AND groomer_id = ? AND status = 'Pending'"
                  )->execute([$requestId, $groomerId]);
                } else {
                  $pdo->prepare(
                    "INSERT INTO GroomerScheduleRequests (groomer_id, submitted_by_user_id, status)
                     VALUES (?, ?, 'Pending')"
                  )->execute([$groomerId, $userId]);
                  $requestId = (int) $pdo->lastInsertId();
                }
                $insertDay = $pdo->prepare(
                    'INSERT INTO GroomerScheduleRequestDays (request_id, day_of_week, start_time, end_time)
                     VALUES (?, ?, ?, ?)'
                );
                $insertBreak = $pdo->prepare(
                    'INSERT INTO GroomerScheduleRequestBreaks (request_id, day_of_week, start_time, end_time)
                     VALUES (?, ?, ?, ?)'
                );
                foreach ($requestedDays as $day => $schedule) {
                    $insertDay->execute([$requestId, $day, $schedule['start'], $schedule['end']]);
                    foreach ($schedule['breaks'] as [$breakStart, $breakEnd]) {
                        $insertBreak->execute([$requestId, $day, $breakStart, $breakEnd]);
                    }
                }
                role_notify_role(
                    $pdo,
                    'admin',
                    'schedule',
                    $pendingRequestId > 0 ? 'Groomer schedule request updated' : 'Groomer schedule request',
                    $groomer['full_name'] . ($pendingRequestId > 0 ? ' updated' : ' submitted') . ' working hours for Admin review.',
                    'admin/groomer_schedule_requests.php',
                    'groomer_schedule_request_' . $requestId . '_' . date('YmdHis')
                );
                  role_log($pdo, $userId, $pendingRequestId > 0 ? 'groomer.schedule.updated' : 'groomer.schedule.requested', 'groomer_schedule_request', $requestId, $pendingRequestId > 0 ? 'Updated pending working hours for Admin review' : 'Submitted working hours for Admin review');
                  $success = $pendingRequestId > 0
                    ? 'Pending schedule request updated. Hours will not appear in client booking until Admin approves them.'
                    : 'Schedule request submitted. Hours will not appear in client booking until Admin approves them.';
            } elseif ($action === 'request_leave') {
                $startDateValue = posted_string('start_date');
                $endDateValue = posted_string('end_date');
                $startDate = groomer_schedule_date($startDateValue);
                $endDate = groomer_schedule_date($endDateValue);
                $reason = mb_substr(trim(posted_string('reason')), 0, 150);
                if (!$startDate || !$endDate || $startDate < new DateTimeImmutable('today') || $endDate < $startDate) {
                    throw new InvalidArgumentException('Enter a valid leave period beginning today or later.');
                }
                $overlap = $pdo->prepare(
                    "SELECT leave_id FROM GroomerLeaves
                     WHERE groomer_id = ? AND status IN ('Pending','Approved')
                       AND start_date <= ? AND end_date >= ?
                     LIMIT 1 FOR UPDATE"
                );
                $overlap->execute([$groomerId, $endDateValue, $startDateValue]);
                if ($overlap->fetchColumn()) {
                    throw new InvalidArgumentException('That period overlaps an existing pending or approved leave.');
                }
                $pdo->prepare(
                    "INSERT INTO GroomerLeaves (groomer_id, start_date, end_date, reason, status, submitted_by_user_id)
                     VALUES (?, ?, ?, ?, 'Pending', ?)"
                )->execute([$groomerId, $startDateValue, $endDateValue, $reason !== '' ? $reason : null, $userId]);
                $leaveId = (int) $pdo->lastInsertId();
                role_notify_role(
                    $pdo,
                    'admin',
                    'schedule',
                    'Groomer leave request',
                    $groomer['full_name'] . ' requested leave from ' . $startDate->format('M j, Y') . ' to ' . $endDate->format('M j, Y') . '.',
                    'admin/groomer_schedule_requests.php',
                    'groomer_leave_request_' . $leaveId
                );
                role_log($pdo, $userId, 'groomer.leave.requested', 'groomer_leave', $leaveId, 'Requested leave ' . $startDateValue . ' through ' . $endDateValue);
                $success = 'Leave request submitted for Admin review.';
            } else {
                throw new InvalidArgumentException('Unsupported schedule request.');
            }

            $pdo->commit();
            $_SESSION['groomer_schedule_flash'] = $success;
            header('Location: ' . ($embedded ? 'groomer_dashboard.php#my-grooming-schedule' : 'groomer_schedule.php'));
            exit;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Groomer schedule request: ' . $exception->getMessage());
            $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'The request could not be saved.';
        }
    }
}

$publishedStatement = $pdo->prepare(
    'SELECT day_of_week, start_time, end_time FROM GroomerSchedules WHERE groomer_id = ? ORDER BY day_of_week'
);
$publishedStatement->execute([$groomerId]);
$published = $publishedStatement->fetchAll();
$publishedDays = [];
foreach ($published as $schedule) {
  $publishedDays[(int) $schedule['day_of_week']] = $schedule;
}
$publishedBreakStatement = $pdo->prepare(
  'SELECT day_of_week, start_time, end_time
   FROM GroomerScheduleBreaks WHERE groomer_id = ? ORDER BY day_of_week, start_time'
);
$publishedBreakStatement->execute([$groomerId]);
$publishedBreaks = [];
foreach ($publishedBreakStatement->fetchAll() as $break) {
  $publishedBreaks[(int) $break['day_of_week']][] = $break;
}
$requestStatement = $pdo->prepare(
    'SELECT request_id, status, submitted_at, review_note
     FROM GroomerScheduleRequests WHERE groomer_id = ? ORDER BY submitted_at DESC LIMIT 10'
);
$requestStatement->execute([$groomerId]);
$requests = $requestStatement->fetchAll();
$leaveStatement = $pdo->prepare(
    "SELECT leave_id, start_date, end_date, reason, status
     FROM GroomerLeaves WHERE groomer_id = ? AND (status = 'Pending' OR end_date >= CURRENT_DATE)
     ORDER BY start_date LIMIT 20"
);
$leaveStatement->execute([$groomerId]);
$leaves = $leaveStatement->fetchAll();
$calendarSchedule = [];
foreach ($publishedDays as $day => $schedule) {
  $dayBreaks = [];
  foreach ($publishedBreaks[$day] ?? [] as $break) {
    $dayBreaks[] = [substr((string) $break['start_time'], 0, 5), substr((string) $break['end_time'], 0, 5)];
  }
  $calendarSchedule[$day] = [
    'start' => substr((string) $schedule['start_time'], 0, 5),
    'end' => substr((string) $schedule['end_time'], 0, 5),
    'breaks' => $dayBreaks,
  ];
}
$calendarLeaves = array_map(static function (array $leave): array {
  return [
    'start' => (string) $leave['start_date'],
    'end' => (string) $leave['end_date'],
    'status' => (string) $leave['status'],
    'reason' => (string) ($leave['reason'] ?? ''),
  ];
}, $leaves);
$calendarData = [
  'schedule' => $calendarSchedule,
  'leaves' => $calendarLeaves,
  'today' => date('Y-m-d'),
];
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
$hasPendingSchedule = false;
$pendingScheduleDate = '';
$pendingScheduleRequestId = null;
$pendingScheduleStatement = $pdo->prepare(
  "SELECT request_id, submitted_at
   FROM GroomerScheduleRequests
   WHERE groomer_id = ? AND status = 'Pending'
   ORDER BY submitted_at DESC LIMIT 1"
);
$pendingScheduleStatement->execute([$groomerId]);
$pendingSchedule = $pendingScheduleStatement->fetch();
if ($pendingSchedule) {
  $hasPendingSchedule = true;
  $pendingScheduleRequestId = (int) $pendingSchedule['request_id'];
  $pendingScheduleDate = date('M j, Y', strtotime($pendingSchedule['submitted_at']));
}
$scheduleFormDays = $publishedDays;
$scheduleFormBreaks = $publishedBreaks;
if ($pendingScheduleRequestId !== null) {
  $requestDaysStatement = $pdo->prepare(
    'SELECT day_of_week, start_time, end_time
     FROM GroomerScheduleRequestDays WHERE request_id = ? ORDER BY day_of_week'
  );
  $requestDaysStatement->execute([$pendingScheduleRequestId]);
  $scheduleFormDays = [];
  foreach ($requestDaysStatement->fetchAll() as $schedule) {
    $scheduleFormDays[(int) $schedule['day_of_week']] = $schedule;
  }

  $requestBreaksStatement = $pdo->prepare(
    'SELECT day_of_week, start_time, end_time
     FROM GroomerScheduleRequestBreaks WHERE request_id = ? ORDER BY day_of_week, start_time'
  );
  $requestBreaksStatement->execute([$pendingScheduleRequestId]);
  $scheduleFormBreaks = [];
  foreach ($requestBreaksStatement->fetchAll() as $break) {
    $scheduleFormBreaks[(int) $break['day_of_week']][] = $break;
  }
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
  && (string) ($_POST['action'] ?? '') === 'submit_schedule'
  && $error !== '') {
  $postedTime = static function ($value): string {
    return is_string($value)
      && preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $value)
      ? $value
      : '';
  };
  $postedDays = is_array($_POST['work_days'] ?? null) ? $_POST['work_days'] : [];
  $postedStarts = is_array($_POST['start_times'] ?? null) ? $_POST['start_times'] : [];
  $postedEnds = is_array($_POST['end_times'] ?? null) ? $_POST['end_times'] : [];
  $postedBreaks = is_array($_POST['breaks'] ?? null) ? $_POST['breaks'] : [];
  $scheduleFormDays = [];
  $scheduleFormBreaks = [];
  foreach ($postedDays as $rawDay) {
    $day = filter_var($rawDay, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 7]]);
    if ($day === false || isset($scheduleFormDays[(int) $day])) {
      continue;
    }
    $day = (int) $day;
    $scheduleFormDays[$day] = [
      'day_of_week' => $day,
      'start_time' => $postedTime($postedStarts[$day] ?? null),
      'end_time' => $postedTime($postedEnds[$day] ?? null),
    ];
    foreach (is_array($postedBreaks[$day] ?? null) ? $postedBreaks[$day] : [] as $break) {
      if (!is_array($break)) {
        continue;
      }
      $scheduleFormBreaks[$day][] = [
        'start_time' => $postedTime($break['start_time'] ?? null),
        'end_time' => $postedTime($break['end_time'] ?? null),
      ];
    }
  }
}
$pendingLeaves = count(array_filter($leaves, static function (array $leave): bool {
  return $leave['status'] === 'Pending';
}));

$renderSchedule = function (array $context = []) use ($embedded, $groomer, $hasScheduleAccess, $days, $publishedDays, $publishedBreaks, $scheduleFormDays, $scheduleFormBreaks, $requests, $leaves, $calendarData, $jsonFlags, $hasPendingSchedule, $pendingScheduleDate, $pendingLeaves, $error, $success, $openPanel): void {
    ?>
    <?php if ($error !== ''): ?><div class="notice error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <?php if ($success !== ''): ?><div class="notice success" role="status"><?= e($success) ?></div><?php endif; ?>
    <?php if (!$hasScheduleAccess): ?>
      <div class="notice info" role="status">Admin must grant this staff account grooming schedule access before working hours or leave can be requested. Requests remain unavailable until access is granted.</div>
    <?php else: ?>
      <style>
        .schedule-workspace{height:min(760px,calc(100vh - 180px));min-height:540px;padding:10px;display:flex;flex-direction:column;box-sizing:border-box}
        .schedule-tabs{flex:none;min-width:0;margin:0 2px;padding:4px 2px 12px;display:flex;align-items:center;gap:8px;overflow-x:auto;scrollbar-color:#b8d2e5 #eef5fa;scrollbar-width:thin}
        .schedule-tabs button{min-height:38px;padding:9px 15px;flex:0 0 auto;color:#0b4c78;background:#e6f0f8;border:0;border-radius:999px;font:inherit;font-size:.82rem;font-weight:700;line-height:1.2;white-space:nowrap;cursor:pointer;transition:background-color .15s ease,color .15s ease}
        .schedule-tabs button[aria-selected="true"]{color:#fff;background:#015b8c}
        .schedule-tabs button:hover,.schedule-tabs button:focus-visible{color:#fff;background:#01517d}
        .schedule-tabs button:focus-visible{outline:3px solid rgba(2,132,199,.35);outline-offset:2px}
        .schedule-tabpanel{flex:1;min-width:0;min-height:0;overflow:hidden}
        .schedule-tabpanel[hidden]{display:none}
        .schedule-tab-card{height:100%;min-width:0;min-height:0;display:flex;flex-direction:column;overflow:hidden;background:#fff;border:1px solid #cbdfee;border-radius:11px}
        .schedule-tab-card>.panel-header{flex:none;border-radius:0}
        .schedule-tab-card>.panel-body{min-width:0;min-height:0;flex:1;overflow-y:auto}
        .schedule-workspace.is-form-active{height:auto;min-height:0}
        .schedule-workspace.is-form-active .schedule-tabpanel{flex:none;min-height:0;overflow:visible}
        .schedule-workspace.is-form-active .schedule-tab-card{height:auto;min-height:0;display:block;overflow:visible}
        .schedule-workspace.is-form-active .schedule-tab-card>.panel-body{height:auto;min-height:0;flex:none;overflow:visible}
        .schedule-requests-panel{height:100%;min-width:0;min-height:0;display:flex;flex-direction:column;overflow:hidden}
        .schedule-requests-panel>.panel-body{flex:none}
        .schedule-requests-panel .data-table-card{flex:1;min-width:0;min-height:0;max-height:none;height:auto;margin:0;overflow-x:auto;overflow-y:scroll;overscroll-behavior:contain;border:0;border-radius:0 0 11px 11px;scrollbar-color:#8fb4cc #edf4f8;scrollbar-width:thin}
        .schedule-requests-panel .data-table-card::-webkit-scrollbar{width:9px;height:9px}
        .schedule-requests-panel .data-table-card::-webkit-scrollbar-track{background:#edf4f8}
        .schedule-requests-panel .data-table-card::-webkit-scrollbar-thumb{background:#8fb4cc;border:2px solid #edf4f8;border-radius:999px}
        .schedule-requests-panel .sched-note-text{display:block;max-width:34ch;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
        .gcal-toolbar{margin-bottom:14px;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:.75rem}
        .gcal-nav,.gcal-views{display:flex;align-items:center;gap:.4rem}
        .gcal-nav-btn{width:2.2rem;height:2.2rem;display:inline-grid;place-items:center;padding:0;color:#123d5c;background:#f1f8fd;border:1px solid #b9d3e6;border-radius:10px;font:inherit;font-size:1.1rem;font-weight:800;cursor:pointer}
        .gcal-nav-btn:hover{background:#e0f2fe;border-color:#0284c7}
        .gcal-today-btn{height:2.2rem;padding:0 .9rem;color:#075985;background:#fff;border:1px solid #b9d3e6;border-radius:10px;font:inherit;font-size:.85rem;font-weight:700;cursor:pointer}
        .gcal-today-btn:hover{background:#e0f2fe;border-color:#0284c7}
        .gcal-nav-btn:focus-visible,.gcal-today-btn:focus-visible,.gcal-view:focus-visible{outline:3px solid rgba(2,132,199,.4);outline-offset:2px}
        .gcal-title{min-width:9rem;margin:0 .4rem;color:#123d5c;font-size:1.2rem;font-weight:800}
        .gcal-views{gap:.25rem;padding:3px;background:#eef4f9;border-radius:12px}
        .gcal-view{padding:.4rem 1rem;color:#56738a;background:transparent;border:0;border-radius:9px;font:inherit;font-size:.85rem;font-weight:800;cursor:pointer}
        .gcal-view[aria-pressed="true"]{color:#fff;background:#0284c7;box-shadow:0 3px 8px rgba(3,105,161,.25)}
        .gcal-frame{width:100%;min-width:0;overflow:hidden;background:#fff;border:1px solid #d5e5f1;border-radius:14px}
        .gcal-dow,.gcal-days{width:100%;min-width:0;display:grid;grid-template-columns:repeat(7,minmax(0,1fr))}
        .gcal-dow{background:#f7fafc;border-bottom:1px solid #d5e5f1}
        .gcal-dow span{padding:.55rem .4rem;color:#56738a;font-size:.78rem;font-weight:800;text-align:center}
        .gcal-day{min-width:0;min-height:5.2rem;padding:.3rem .35rem .35rem;display:flex;flex-direction:column;align-items:flex-start;gap:.16rem;border-right:1px solid #e3edf5;border-bottom:1px solid #e3edf5}
        .gcal-day:nth-child(7n){border-right:0}
        .gcal-day.is-out{background:#fafcfd}
        .gcal-day.is-out .gcal-date{color:#a9bccb}
        .gcal-day.is-out .gcal-event{opacity:.45}
        .gcal-day.is-today .gcal-date{color:#fff;background:#0284c7}
        .gcal-date{width:1.55rem;height:1.55rem;display:inline-grid;place-items:center;color:#123d5c;border-radius:50%;font-size:.8rem;font-weight:700}
        .gcal-event{max-width:100%;padding:.15rem .4rem;overflow:hidden;color:#fff;background:#0284c7;border-radius:6px;font-size:.71rem;font-weight:700;line-height:1.25;white-space:nowrap;text-overflow:ellipsis}
        .gcal-event.leave-approved{background:#2f8f5b}
        .gcal-event.leave-pending{color:#684900;background:#e0a21b}
        .gcal-break{color:#7a5a00;background:#fff8df;border:1px solid #f1d98a}
        .gcal-legend{margin-top:14px;display:flex;flex-wrap:wrap;gap:1rem;color:#56738a;font-size:.76rem;font-weight:600}
        .gcal-legend i{width:.8rem;height:.8rem;margin-right:.35rem;display:inline-block;vertical-align:-1px;border-radius:3px;background:#0284c7}
        .gcal-legend .approved{background:#2f8f5b}.gcal-legend .pending{background:#e0a21b}.gcal-legend .break{background:#f3c65e}
        .groomer-schedule-form{display:grid;gap:1rem}
        .sched-bar{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:.75rem}
        .sched-summary{color:#123d5c;font-size:.92rem;font-weight:700}
        .sched-bar-actions,.groomer-break-actions{display:flex;flex-wrap:wrap;gap:.5rem}
        .groomer-day-chip-row{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:.6rem}
        .groomer-day-option{min-width:0;display:grid;grid-template-rows:minmax(4.5rem,1fr) auto;gap:.3rem}
        .groomer-day-chip{position:relative;min-width:0;min-height:4.5rem;padding:.65rem .25rem;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:.2rem;color:#56738a;background:#f7fafc;border:1.5px dashed #b9d3e6;border-radius:14px;cursor:pointer;user-select:none;transition:transform .15s ease,background .15s ease,border-color .15s ease}
        .groomer-day-chip:hover{border-color:#0284c7;transform:translateY(-2px)}
        .groomer-day-chip input{position:absolute;inset:0;margin:0;opacity:0;cursor:pointer}
        .groomer-day-chip:focus-within{outline:3px solid rgba(2,132,199,.4);outline-offset:2px}
        .groomer-day-chip strong{font-size:1rem}
        .groomer-day-chip span{max-width:100%;font-size:.72rem;font-weight:700;text-align:center;white-space:nowrap}
        .groomer-day-chip.is-on{color:#fff;background:linear-gradient(160deg,#0ea5e9,#0369a1);border:1.5px solid #0369a1;box-shadow:0 8px 18px rgba(3,105,161,.22)}
        .groomer-day-edit{width:100%;min-height:28px;padding:.3rem .2rem;color:#075985;background:#f2f8fc;border:1px solid #d5e5f1;border-radius:8px;font:inherit;font-size:.66rem;font-weight:800;white-space:nowrap;cursor:pointer}
        .groomer-day-edit:hover{background:#e0f2fe;border-color:#8fb4cc}
        .groomer-day-edit:focus-visible{outline:3px solid rgba(2,132,199,.4);outline-offset:2px}
        .groomer-day-option.is-on .groomer-day-edit{background:#e8f4fb;border-color:#b9d3e6}
        .sched-rows-empty{min-height:92px;padding:1rem;display:grid;place-items:center;text-align:center;color:#56738a;background:#f7fafc;border:1.5px dashed #b9d3e6;border-radius:14px}
        .sched-rows-empty[hidden]{display:none}
        .groomer-schedule-preview{padding:.8rem;background:#f7fafc;border:1px solid #d5e5f1;border-radius:14px}
        .groomer-schedule-preview[hidden],.groomer-day-card[hidden]{display:none!important}
        .groomer-schedule-preview-head{margin-bottom:.6rem;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:.4rem}
        .groomer-schedule-preview-head strong{color:#123d5c;font-size:.88rem}
        .groomer-schedule-preview-head span{color:#56738a;font-size:.75rem}
        .groomer-schedule-preview-list{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:.5rem}
        .groomer-schedule-preview-item{min-width:0;padding:.6rem .7rem;display:grid;gap:.22rem;background:#fff;border:1px solid #d5e5f1;border-radius:10px}
        .groomer-schedule-preview-item strong{color:#123d5c;font-size:.8rem}
        .groomer-schedule-preview-item span{color:#075985;font-size:.78rem;font-weight:800}
        .groomer-schedule-preview-item small{color:#667f91;font-size:.7rem;line-height:1.35}
        .groomer-schedule-dialog{width:min(640px,calc(100vw - 24px));max-width:none;max-height:min(85vh,760px);padding:0;overflow:hidden;background:#fff;border:1px solid #cbdfee;border-radius:18px;box-shadow:0 24px 70px rgba(9,43,66,.28)}
        .groomer-schedule-dialog[open]{display:flex;flex-direction:column}
        .groomer-schedule-dialog::backdrop{background:rgba(9,35,54,.58);backdrop-filter:blur(3px)}
        .groomer-schedule-dialog-header,.groomer-schedule-dialog-footer{padding:1rem 1.25rem;display:flex;align-items:center;justify-content:space-between;gap:1rem}
        .groomer-schedule-dialog-header{color:#fff;background:linear-gradient(120deg,#015b8c,#023c5b)}
        .groomer-schedule-dialog-header h3{margin:0;color:#fff;font-size:1.08rem}
        .groomer-schedule-dialog-header p{margin:.3rem 0 0;color:rgba(255,255,255,.84);font-size:.82rem;line-height:1.45}
        .groomer-schedule-dialog-header [data-close-schedule-editor]{flex:none;padding:.45rem .7rem;color:#fff;background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.34);border-radius:9px}
        .groomer-schedule-dialog-header [data-close-schedule-editor]:hover,.groomer-schedule-dialog-header [data-close-schedule-editor]:focus-visible{color:#fff;background:rgba(255,255,255,.22)}
        .groomer-schedule-dialog-body{min-height:0;padding:1rem;overflow-y:auto}
        .groomer-schedule-dialog-footer{justify-content:flex-end;background:#f5f9fc;border-top:1px solid #d5e5f1}
        .groomer-schedule-dialog .groomer-day-card{padding:0;border:0;background:transparent}
        .groomer-schedule-dialog .groomer-break-list{max-height:250px;overflow-y:auto}
        .groomer-day-rows{display:grid;gap:.8rem}
        .groomer-day-card{min-width:0;margin:0;padding:1rem 1.1rem;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));align-items:end;gap:.8rem;background:#fff;border:1px solid #d5e5f1;border-left:5px solid #0284c7;border-radius:14px}
        .groomer-day-card h3{grid-column:1/-1;margin:0;display:flex;align-items:center;justify-content:space-between;gap:12px;color:#123d5c;font-size:1.02rem}
        .groomer-day-duration{padding:5px 10px;color:#075985;background:#e0f2fe;border-radius:999px;font-size:.78rem;font-weight:800;white-space:nowrap}
        .groomer-break-list{grid-column:1/-1;display:grid;gap:.5rem}
        .groomer-break-row{display:flex;flex-wrap:wrap;align-items:flex-end;gap:.6rem;padding:.55rem .7rem;background:#fffbeb;border:1px solid #f3dd9a;border-radius:12px}
        .groomer-break-row .field{flex:1 1 7rem;min-width:0}
        .groomer-break-actions{grid-column:1/-1}
        .groomer-break-heading{margin-right:auto;align-self:center;color:#123d5c;font-size:.88rem}
        #groomer-leave-form{align-content:start;gap:15px}
        #groomer-leave-form>p.hint:first-of-type{padding:11px 13px;color:#245a7c;background:#f1f8fd;border-left:3px solid #0284c7;border-radius:8px;line-height:1.5}
        #groomer-leave-form .field{gap:7px}
        #groomer-leave-form .field input{min-height:44px}
        #leave-length{padding:10px 12px;color:#56738a;background:#f7fafc;border:1px solid #e1edf5;border-radius:9px}
        @media(max-width:760px){.schedule-workspace{height:min(760px,calc(100vh - 150px));min-height:480px}.schedule-tabs{margin:0;padding:4px 0 10px;gap:7px}.schedule-tabs button{padding:9px 12px}.gcal-day{min-height:5.2rem}.gcal-event{padding:.15rem .25rem;font-size:.62rem}.gcal-title{min-width:0;font-size:1.05rem}}
        @media(max-width:560px){.groomer-day-chip-row{gap:.35rem}.groomer-day-chip{padding:.55rem .1rem;border-radius:12px}.groomer-day-chip strong{font-size:.85rem}.groomer-day-chip span{font-size:.6rem;white-space:normal;overflow-wrap:anywhere}.groomer-day-edit{font-size:.58rem}.groomer-day-card{padding:.9rem .8rem}.groomer-schedule-dialog-header,.groomer-schedule-dialog-footer{padding:.85rem}.groomer-schedule-dialog-body{padding:.85rem}.gcal-day{padding:.25rem}.gcal-break{display:none}.gcal-dow span{font-size:.67rem}}
        @media(max-width:420px){.groomer-day-card{grid-template-columns:1fr}}
        @media(prefers-reduced-motion:reduce){.groomer-day-chip{transition:none}.groomer-day-chip:hover{transform:none}}
      </style>
      <noscript>
        <div class="notice" role="status">Calendar navigation and schedule tabs require JavaScript. All schedule and request panels are shown below.</div>
        <style>
          .schedule-tabs{display:none!important}
          .schedule-workspace{height:auto!important;min-height:0!important;overflow:visible!important}
          .schedule-tabpanel{flex:none!important;min-height:0;overflow:visible!important;margin-bottom:1rem}
          .schedule-tabpanel[hidden]{display:block!important}
          .schedule-tab-card{height:auto!important;min-height:0}
          .schedule-tab-card>.panel-body{overflow:visible!important}
          .groomer-schedule-dialog{position:static!important;display:block!important;width:auto;max-width:none;max-height:none;margin:0;padding:0;overflow:visible;border:0;border-radius:0;box-shadow:none}
          .groomer-schedule-dialog-header,.groomer-schedule-dialog-footer{display:none}
          .groomer-schedule-dialog-body{padding:0;overflow:visible}
        </style>
      </noscript>
      <section class="panel schedule-workspace" aria-label="Schedule workspace">
        <div class="schedule-tabs" role="tablist" aria-label="Schedule workspace">
          <button type="button" role="tab" id="tab-schedule" aria-controls="panel-schedule" aria-selected="true" tabindex="0">My schedule</button>
          <button type="button" role="tab" id="toggle-hours" aria-controls="drop-hours" aria-selected="false" tabindex="-1">Request working hours</button>
          <button type="button" role="tab" id="toggle-leave" aria-controls="drop-leave" aria-selected="false" tabindex="-1">Request leave</button>
          <button type="button" role="tab" id="tab-recent-requests" aria-controls="panel-recent-requests" aria-selected="false" tabindex="-1">Recent requests</button>
        </div>
        <section class="schedule-tabpanel" id="panel-schedule" role="tabpanel" aria-labelledby="tab-schedule">
          <div class="schedule-tab-card">
            <div class="panel-header"><h2>My schedule</h2><span class="data-count">Admin-approved</span></div>
            <div class="panel-body">
              <?php if (!$publishedDays): ?><div class="notice cal-empty-note" role="status">No working hours have been published yet. Submit a request below; hours appear here after Admin approval.</div><?php endif; ?>
              <div class="gcal-toolbar">
                <div class="gcal-nav">
                  <button class="gcal-nav-btn" type="button" id="gcal-prev" aria-label="Previous month or week">&#8249;</button>
                  <button class="gcal-nav-btn" type="button" id="gcal-next" aria-label="Next month or week">&#8250;</button>
                  <h3 class="gcal-title" id="gcal-title" aria-live="polite"></h3>
                  <button class="gcal-today-btn" type="button" id="gcal-today">Today</button>
                </div>
                <div class="gcal-views" role="group" aria-label="Calendar view">
                  <button class="gcal-view" type="button" data-gcal-view="week" aria-pressed="false">Week</button>
                  <button class="gcal-view" type="button" data-gcal-view="month" aria-pressed="true">Month</button>
                </div>
              </div>
              <div class="gcal-frame" id="gcal-frame" role="region" aria-label="Published groomer schedule calendar"></div>
              <div class="gcal-legend"><span><i></i>Working hours</span><span><i class="break"></i>Break</span><span><i class="approved"></i>Approved leave</span><span><i class="pending"></i>Leave awaiting review</span></div>
              <p class="hint">Only approved working hours are used in client booking. Existing appointments are not moved automatically.</p>
            </div>
            <script type="application/json" id="gcal-data"><?= json_encode($calendarData, $jsonFlags) ?></script>
          </div>
        </section>

        <section class="schedule-tabpanel" id="drop-hours" role="tabpanel" aria-labelledby="toggle-hours" hidden>
          <div class="schedule-tab-card">
            <div class="panel-header"><h2>Request working hours</h2><span class="data-count"><?= $hasPendingSchedule ? 'Awaiting Admin review' : 'Requires Admin approval' ?></span></div>
            <form class="panel-body groomer-schedule-form" method="post" action="groomer_schedule.php" id="groomer-schedule-form">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="submit_schedule"><input type="hidden" name="embedded" value="<?= $embedded ? '1' : '0' ?>">
          <?php if ($hasPendingSchedule): ?><div class="notice" role="status">Your schedule request from <?= e($pendingScheduleDate) ?> is waiting for Admin review. You can update its working days and breaks here; Admin approval is still required.</div><?php endif; ?>
          <p class="hint">Propose a weekly schedule. Only approved requests update bookable hours; existing appointments are not moved automatically.</p>
          <div class="notice error" id="groomer-schedule-error" role="alert" hidden></div>
          <div class="sched-bar"><span class="sched-summary" id="groomer-schedule-summary" aria-live="polite"></span><div class="sched-bar-actions"><button class="button secondary small" type="button" id="preset-weekdays">Mon-Fri</button><button class="button secondary small" type="button" id="preset-sixdays">Mon-Sat</button></div></div>
          <div class="groomer-day-chip-row" role="group" aria-label="Working days">
            <?php foreach ($days as $dayNumber => $dayLabel): $schedule = $scheduleFormDays[$dayNumber] ?? null; ?>
              <div class="groomer-day-option<?= $schedule ? ' is-on' : '' ?>" data-chip="<?= $dayNumber ?>">
                <label class="groomer-day-chip<?= $schedule ? ' is-on' : '' ?>"><input type="checkbox" name="work_days[]" value="<?= $dayNumber ?>" data-day-toggle<?= $schedule ? ' checked' : '' ?>><strong><?= e(substr($dayLabel, 0, 3)) ?></strong><span data-chip-time><?= $schedule ? e(($schedule['start_time'] !== '' ? date('g:ia', strtotime($schedule['start_time'])) : '—') . '–' . ($schedule['end_time'] !== '' ? date('g:ia', strtotime($schedule['end_time'])) : '—')) : 'Off' ?></span></label>
                <button class="groomer-day-edit" type="button" data-edit-day><?= $schedule ? 'Edit hours' : 'Set hours' ?></button>
              </div>
            <?php endforeach; ?>
          </div>
          <p class="hint">Select a weekday to set its hours and breaks. Click a selected day again to remove it.</p>
          <section class="groomer-schedule-preview" id="groomer-schedule-preview" aria-label="Selected working hours"<?= $scheduleFormDays ? '' : ' hidden' ?>>
            <div class="groomer-schedule-preview-head"><strong>Selected schedule</strong><span>Review each day before submitting</span></div>
            <div class="groomer-schedule-preview-list" id="groomer-schedule-preview-list" aria-live="polite">
              <?php
                $formatPreviewTime = static function (string $time): string {
                  if ($time === '') {
                    return '—';
                  }
                  $timestamp = strtotime($time);
                  if ($timestamp === false) {
                    return '—';
                  }
                  $minutes = date('i', $timestamp);
                  return date('g', $timestamp) . ($minutes === '00' ? '' : ':' . $minutes)
                    . strtolower(substr(date('a', $timestamp), 0, 1));
                };
              ?>
              <?php foreach ($scheduleFormDays as $dayNumber => $schedule): ?>
                <?php
                  $previewBreaks = $scheduleFormBreaks[$dayNumber] ?? [];
                ?>
                <div class="groomer-schedule-preview-item">
                  <strong><?= e($days[$dayNumber]) ?></strong>
                  <span><?= e($formatPreviewTime((string) $schedule['start_time'])) ?>–<?= e($formatPreviewTime((string) $schedule['end_time'])) ?></span>
                  <small><?php if ($previewBreaks): ?>Break: <?php foreach ($previewBreaks as $breakIndex => $break): ?><?= $breakIndex > 0 ? ', ' : '' ?><?= e($formatPreviewTime((string) $break['start_time'])) ?>–<?= e($formatPreviewTime((string) $break['end_time'])) ?><?php endforeach; ?><?php else: ?>No breaks scheduled<?php endif; ?></small>
                </div>
              <?php endforeach; ?>
            </div>
          </section>
          <p class="sched-rows-empty" id="sched-rows-empty"<?= $scheduleFormDays ? ' hidden' : '' ?>>No weekdays selected yet. Select one above to add it.</p>
          <dialog class="groomer-schedule-dialog" id="groomer-schedule-dialog" aria-labelledby="groomer-schedule-dialog-title">
            <header class="groomer-schedule-dialog-header">
              <div>
                <h3 id="groomer-schedule-dialog-title">Edit working hours</h3>
                <p>Set the working period and breaks for this day. Choose Done, then submit the request when your week is ready.</p>
              </div>
              <button class="button ghost small" type="button" data-close-schedule-editor aria-label="Close day editor">Close</button>
            </header>
            <div class="groomer-schedule-dialog-body">
              <div class="notice error" id="groomer-schedule-dialog-error" role="alert" hidden></div>
              <div class="groomer-day-rows">
            <?php foreach ($days as $dayNumber => $dayLabel): $schedule = $scheduleFormDays[$dayNumber] ?? null; ?>
              <section class="groomer-day-card" data-schedule-day data-day="<?= $dayNumber ?>"<?= $schedule ? '' : ' hidden' ?>>
                <h3><span><?= e($dayLabel) ?></span><span class="groomer-day-duration" data-day-duration></span></h3>
                <label class="field">Start<input type="time" name="start_times[<?= $dayNumber ?>]" value="<?= e($schedule ? substr((string) $schedule['start_time'], 0, 5) : '09:00') ?>" data-day-time="start"<?= $schedule ? '' : ' disabled' ?>></label>
                <label class="field">End<input type="time" name="end_times[<?= $dayNumber ?>]" value="<?= e($schedule ? substr((string) $schedule['end_time'], 0, 5) : '17:00') ?>" data-day-time="end"<?= $schedule ? '' : ' disabled' ?>></label>
                <div class="groomer-break-list" data-break-list data-next-index="<?= count($scheduleFormBreaks[$dayNumber] ?? []) ?>">
                  <?php foreach ($scheduleFormBreaks[$dayNumber] ?? [] as $breakIndex => $break): ?>
                    <div class="groomer-break-row" data-break-row><label class="field">Break from<input type="time" name="breaks[<?= $dayNumber ?>][<?= $breakIndex ?>][start_time]" value="<?= e(substr((string) $break['start_time'], 0, 5)) ?>" data-break-time="start"></label><label class="field">To<input type="time" name="breaks[<?= $dayNumber ?>][<?= $breakIndex ?>][end_time]" value="<?= e(substr((string) $break['end_time'], 0, 5)) ?>" data-break-time="end"></label><button class="button secondary small" type="button" data-remove-break aria-label="Remove break">Remove</button></div>
                  <?php endforeach; ?>
                </div>
                <div class="groomer-break-actions"><strong class="groomer-break-heading">Breaks</strong><button class="button secondary small" type="button" data-add-lunch>Add lunch (1 hr)</button><button class="button secondary small" type="button" data-add-break>Add break</button><button class="button secondary small" type="button" data-remove-day>Remove day</button></div>
              </section>
            <?php endforeach; ?>
            </div>
          </div>
          <footer class="groomer-schedule-dialog-footer">
            <button class="button" type="button" data-close-schedule-editor>Done editing</button>
          </footer>
          </dialog>
          <p class="sched-summary" id="groomer-schedule-summary-total" aria-live="polite"></p>
          <button class="button" type="submit"><?= $hasPendingSchedule ? 'Update pending request' : 'Submit schedule request' ?></button>
            </form>
          </div>
        </section>

        <section class="schedule-tabpanel" id="drop-leave" role="tabpanel" aria-labelledby="toggle-leave" hidden>
          <div class="schedule-tab-card">
            <div class="panel-header"><h2>Request leave</h2><span class="data-count"><?= $pendingLeaves > 0 ? e((string) $pendingLeaves) . ' awaiting review' : 'Requires Admin approval' ?></span></div>
            <form class="panel-body form-grid" method="post" action="groomer_schedule.php" id="groomer-leave-form">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="request_leave"><input type="hidden" name="embedded" value="<?= $embedded ? '1' : '0' ?>">
          <p class="hint wide">Approved leave is removed from client booking availability.</p>
          <label class="field">Start date<input type="date" name="start_date" min="<?= e(date('Y-m-d')) ?>" required></label>
          <label class="field">End date<input type="date" name="end_date" min="<?= e(date('Y-m-d')) ?>" required></label>
          <label class="field wide">Reason (optional)<input name="reason" maxlength="150" placeholder="Reason for leave"></label>
          <p class="hint wide" id="leave-length" aria-live="polite">Choose your first and last day away.</p>
          <div class="actions wide"><button class="button" type="submit">Submit leave request</button></div>
            </form>
          </div>
        </section>

        <section class="schedule-tabpanel" id="panel-recent-requests" role="tabpanel" aria-labelledby="tab-recent-requests" hidden>
          <div class="schedule-tab-card schedule-requests-panel">
            <div class="panel-header"><h2>Recent requests</h2><span class="data-count"><?= count($requests) + count($leaves) ?> records</span></div>
            <div class="panel-body table-search-toolbar">
              <label class="field">Search recent requests
                <input type="search" id="groomer-request-search" placeholder="Request, date or status" autocomplete="off">
              </label>
              <span class="table-search-count" id="groomer-request-count" aria-live="polite"></span>
            </div>
            <div class="table-wrap data-table-card">
              <table class="records-table" id="groomer-request-table">
                <colgroup><col style="width:14%"><col style="width:24%"><col style="width:14%"><col style="width:48%"></colgroup>
                <thead><tr><th>Request</th><th>Submitted / dates</th><th>Status</th><th>Admin note / reason</th></tr></thead>
                <tbody>
                  <?php
                    $requestRows = [];
                    foreach ($requests as $request) {
                      $requestRows[] = [
                        'type' => 'Schedule',
                        'dates' => date('M j, Y g:i A', strtotime((string) $request['submitted_at'])),
                        'status' => (string) $request['status'],
                        'note' => (string) ($request['review_note'] ?? ''),
                      ];
                    }
                    foreach ($leaves as $leave) {
                      $sameDay = $leave['start_date'] === $leave['end_date'];
                      $dateLabel = date('M j, Y', strtotime((string) $leave['start_date']));
                      if (!$sameDay) {
                        $dateLabel .= ' – ' . date('M j, Y', strtotime((string) $leave['end_date']));
                      }
                      $requestRows[] = [
                        'type' => 'Leave',
                        'dates' => $dateLabel,
                        'status' => (string) $leave['status'],
                        'note' => (string) ($leave['reason'] ?? ''),
                      ];
                    }
                  ?>
                  <?php if ($requestRows): foreach ($requestRows as $index => $request): ?>
                    <tr<?= $index % 2 ? ' class="alt"' : '' ?>>
                      <td data-label="Request"><strong><?= e($request['type']) ?></strong></td>
                      <td data-label="Submitted / dates"><?= e($request['dates']) ?></td>
                      <td data-label="Status"><span class="status <?= e(role_status_class($request['status'])) ?>"><?= e($request['status']) ?></span></td>
                      <td data-label="Admin note / reason"><span class="sched-note-text"><?= e($request['note'] !== '' ? $request['note'] : '—') ?></span></td>
                    </tr>
                  <?php endforeach; else: ?>
                    <tr class="empty-row"><td colspan="4"><div class="empty-state-box"><strong>No schedule or leave requests yet</strong><small>Requests you submit will appear here with the Admin’s decision.</small></div></td></tr>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </section>
      </section>
      <script>
        (function () {
          var data = JSON.parse(document.getElementById('gcal-data').textContent);
          var calendar = document.getElementById('gcal-frame');
          var title = document.getElementById('gcal-title');
          var cursorParts = data.today.split('-');
          var cursor = new Date(Number(cursorParts[0]), Number(cursorParts[1]) - 1, Number(cursorParts[2]));
          var view = 'month';
          var shortDays = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
          var monthNames = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
          function dateKey(date) {
            return date.getFullYear() + '-' + ('0' + (date.getMonth() + 1)).slice(-2) + '-' + ('0' + date.getDate()).slice(-2);
          }
          function leaveFor(key) {
            return data.leaves.find(function (leave) { return leave.start <= key && key <= leave.end; });
          }
          function dayNumber(date) { return date.getDay() || 7; }
          function appendEvent(cell, text, className, titleText) {
            var event = document.createElement('span');
            event.className = 'gcal-event' + (className ? ' ' + className : '');
            event.textContent = text;
            if (titleText) event.title = titleText;
            cell.appendChild(event);
          }
          function renderDay(cell, date, isOut) {
            var key = dateKey(date), day = dayNumber(date), leave = leaveFor(key), schedule = data.schedule[day];
            cell.className = 'gcal-day' + (isOut ? ' is-out' : '') + (key === data.today ? ' is-today' : '');
            var dateLabel = document.createElement('span');
            dateLabel.className = 'gcal-date';
            dateLabel.textContent = String(date.getDate());
            cell.appendChild(dateLabel);
            if (leave) {
              appendEvent(cell, leave.status === 'Approved' ? 'On leave' : 'Leave pending', leave.status === 'Approved' ? 'leave-approved' : 'leave-pending', leave.reason);
            } else if (schedule) {
              appendEvent(cell, schedule.start + '–' + schedule.end, '', 'Published working hours');
              schedule.breaks.forEach(function (breakTime) {
                appendEvent(cell, 'Break ' + breakTime[0] + '–' + breakTime[1], 'gcal-break');
              });
            }
          }
          function renderCalendar() {
            calendar.replaceChildren();
            var grid = document.createElement('div');
            grid.className = 'gcal-days';
            if (view === 'month') {
              var year = cursor.getFullYear(), month = cursor.getMonth();
              title.textContent = monthNames[month] + ' ' + year;
              var weekdays = document.createElement('div');
              weekdays.className = 'gcal-dow';
              shortDays.forEach(function (day) { var item = document.createElement('span'); item.textContent = day; weekdays.appendChild(item); });
              calendar.appendChild(weekdays);
              var offset = (new Date(year, month, 1).getDay() + 6) % 7;
              var count = new Date(year, month + 1, 0).getDate();
              var weeks = Math.ceil((offset + count) / 7);
              for (var index = 0; index < weeks * 7; index++) {
                var date = new Date(year, month, 1 - offset + index), cell = document.createElement('div');
                renderDay(cell, date, date.getMonth() !== month); grid.appendChild(cell);
              }
            } else {
              var monday = new Date(cursor.getFullYear(), cursor.getMonth(), cursor.getDate() - ((cursor.getDay() + 6) % 7));
              var sunday = new Date(monday.getFullYear(), monday.getMonth(), monday.getDate() + 6);
              title.textContent = monthNames[monday.getMonth()].slice(0, 3) + ' ' + monday.getDate() + ' – ' + monthNames[sunday.getMonth()].slice(0, 3) + ' ' + sunday.getDate() + ', ' + sunday.getFullYear();
              var weekHeader = document.createElement('div'); weekHeader.className = 'gcal-dow';
              shortDays.forEach(function (day) { var item = document.createElement('span'); item.textContent = day; weekHeader.appendChild(item); });
              calendar.appendChild(weekHeader);
              for (var dayIndex = 0; dayIndex < 7; dayIndex++) {
                var weekDate = new Date(monday.getFullYear(), monday.getMonth(), monday.getDate() + dayIndex), weekCell = document.createElement('div');
                renderDay(weekCell, weekDate, false); grid.appendChild(weekCell);
              }
            }
            calendar.appendChild(grid);
            document.querySelectorAll('[data-gcal-view]').forEach(function (button) {
              button.setAttribute('aria-pressed', button.dataset.gcalView === view ? 'true' : 'false');
            });
          }
          document.getElementById('gcal-prev').addEventListener('click', function () { cursor = new Date(cursor.getFullYear(), cursor.getMonth() + (view === 'month' ? -1 : 0), cursor.getDate() + (view === 'week' ? -7 : 0)); renderCalendar(); });
          document.getElementById('gcal-next').addEventListener('click', function () { cursor = new Date(cursor.getFullYear(), cursor.getMonth() + (view === 'month' ? 1 : 0), cursor.getDate() + (view === 'week' ? 7 : 0)); renderCalendar(); });
          document.getElementById('gcal-today').addEventListener('click', function () { cursor = new Date(Number(cursorParts[0]), Number(cursorParts[1]) - 1, Number(cursorParts[2])); renderCalendar(); });
          document.querySelectorAll('[data-gcal-view]').forEach(function (button) { button.addEventListener('click', function () { view = button.dataset.gcalView; renderCalendar(); }); });
          renderCalendar();

          var scheduleTabs = [
            { button: document.getElementById('tab-schedule'), panel: document.getElementById('panel-schedule') },
            { button: document.getElementById('toggle-hours'), panel: document.getElementById('drop-hours') },
            { button: document.getElementById('toggle-leave'), panel: document.getElementById('drop-leave') },
            { button: document.getElementById('tab-recent-requests'), panel: document.getElementById('panel-recent-requests') }
          ];
          var scheduleWorkspace = document.querySelector('.schedule-workspace');
          function selectScheduleTab(index, moveFocus) {
            scheduleTabs.forEach(function (tab, tabIndex) {
              var selected = tabIndex === index;
              tab.button.setAttribute('aria-selected', selected ? 'true' : 'false');
              tab.button.tabIndex = selected ? 0 : -1;
              tab.panel.hidden = !selected;
            });
            scheduleWorkspace.classList.toggle('is-form-active', index === 1 || index === 2);
            if (moveFocus) scheduleTabs[index].button.focus();
          }
          scheduleTabs.forEach(function (tab, index) {
            tab.button.addEventListener('click', function () { selectScheduleTab(index, false); });
            tab.button.addEventListener('keydown', function (event) {
              var nextIndex = index;
              if (event.key === 'ArrowRight') nextIndex = (index + 1) % scheduleTabs.length;
              else if (event.key === 'ArrowLeft') nextIndex = (index + scheduleTabs.length - 1) % scheduleTabs.length;
              else if (event.key === 'Home') nextIndex = 0;
              else if (event.key === 'End') nextIndex = scheduleTabs.length - 1;
              else return;
              event.preventDefault();
              selectScheduleTab(nextIndex, true);
            });
          });
          var initialPanel = <?= json_encode($openPanel, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
          var initialTab = initialPanel === 'hours' ? 1 : (initialPanel === 'leave' ? 2 : 0);
          selectScheduleTab(initialTab, false);
          if (initialPanel !== '') scheduleTabs[initialTab].panel.scrollIntoView({ block: 'nearest' });
          var requestSearch = document.getElementById('groomer-request-search');
          var requestTable = document.getElementById('groomer-request-table');
          var requestCount = document.getElementById('groomer-request-count');
          var requestBody = requestTable.tBodies[0];
          var requestRows = Array.prototype.filter.call(requestBody.rows, function (row) {
            return !row.querySelector('td[colspan]');
          }).map(function (row) {
            return { element: row, text: row.textContent.toLocaleLowerCase() };
          });
          var noMatchRow = null;
          if (requestRows.length > 0) {
            noMatchRow = document.createElement('tr');
            noMatchRow.className = 'empty-row';
            noMatchRow.hidden = true;
            var noMatchCell = document.createElement('td');
            noMatchCell.colSpan = requestTable.tHead.rows[0].cells.length;
            var noMatchState = document.createElement('div');
            noMatchState.className = 'empty-state-box';
            var noMatchTitle = document.createElement('strong');
            noMatchTitle.textContent = 'No matching records';
            var noMatchHelp = document.createElement('small');
            noMatchHelp.textContent = 'Try a different search term.';
            noMatchState.append(noMatchTitle, noMatchHelp);
            noMatchCell.appendChild(noMatchState);
            noMatchRow.appendChild(noMatchCell);
            requestBody.appendChild(noMatchRow);
          }
          function updateRequestResults() {
            var query = requestSearch.value.trim().toLocaleLowerCase();
            var visible = 0;
            requestRows.forEach(function (item) {
              var matches = item.text.includes(query);
              item.element.hidden = !matches;
              if (matches) visible++;
            });
            if (noMatchRow) noMatchRow.hidden = visible > 0;
            requestCount.textContent = visible + ' of ' + requestRows.length + ' shown';
          }
          requestSearch.addEventListener('input', updateRequestResults);
          updateRequestResults();
          var form = document.getElementById('groomer-schedule-form');
          var dayRows = Array.from(form.querySelectorAll('[data-schedule-day]'));
          var dayNames = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
          var scheduleDialog = document.getElementById('groomer-schedule-dialog');
          var scheduleDialogTitle = document.getElementById('groomer-schedule-dialog-title');
          var scheduleDialogError = document.getElementById('groomer-schedule-dialog-error');
          var schedulePreview = document.getElementById('groomer-schedule-preview');
          var schedulePreviewList = document.getElementById('groomer-schedule-preview-list');
          var activeScheduleDay = null;
          function dayToggle(row) {
            var chip = document.querySelector('[data-chip="' + row.dataset.day + '"]');
            var toggle = chip ? chip.querySelector('[data-day-toggle]') : null;
            if (!toggle) throw new Error('Missing working-day checkbox for day ' + row.dataset.day);
            return toggle;
          }
          function minutes(value) { if (!value) return null; var parts = value.split(':'); return Number(parts[0]) * 60 + Number(parts[1]); }
          function clock(value) { if (!value) return '—'; var time = minutes(value), hour = Math.floor(time / 60); return (hour % 12 || 12) + (time % 60 ? ':' + ('0' + (time % 60)).slice(-2) : '') + (hour >= 12 ? 'p' : 'a'); }
          function breaksFor(row) { return Array.from(row.querySelectorAll('[data-break-row]')); }
          function openDayEditor(row) {
            var day = row.dataset.day;
            var toggle = dayToggle(row);
            if (!toggle.checked) toggle.checked = true;
            activeScheduleDay = day;
            scheduleDialogTitle.textContent = 'Edit ' + dayNames[Number(day) - 1] + ' hours';
            scheduleDialogError.hidden = true;
            if (!scheduleDialog.open) scheduleDialog.showModal();
            dayRows.forEach(function (dayRow) { dayRow.hidden = dayRow !== row; });
            updateSummary();
            row.querySelector('[data-day-time="start"]').focus();
          }
          function updateDay(row) {
            var day = row.dataset.day, chip = document.querySelector('[data-chip="' + day + '"]'), toggle = dayToggle(row);
            var start = row.querySelector('[data-day-time="start"]'), end = row.querySelector('[data-day-time="end"]');
            var selected = toggle.checked;
            row.hidden = !selected || !scheduleDialog.open || activeScheduleDay !== day;
            chip.classList.toggle('is-on', selected);
            chip.querySelector('.groomer-day-chip').classList.toggle('is-on', selected);
            chip.querySelector('[data-edit-day]').textContent = selected ? 'Edit hours' : 'Set hours';
            start.disabled = end.disabled = !toggle.checked;
            row.querySelectorAll('[data-break-row] input').forEach(function (input) { input.disabled = !toggle.checked; });
            row.querySelectorAll('[data-add-break],[data-add-lunch]').forEach(function (button) { button.disabled = !toggle.checked; });
            chip.querySelector('[data-chip-time]').textContent = !selected ? 'Off' : clock(start.value) + '–' + clock(end.value);
            var total = (minutes(end.value) || 0) - (minutes(start.value) || 0);
            breaksFor(row).forEach(function (breakRow) { var from = minutes(breakRow.querySelector('[data-break-time="start"]').value), to = minutes(breakRow.querySelector('[data-break-time="end"]').value); if (from !== null && to !== null && to > from) total -= to - from; });
            var displayedTotal = Math.max(0, total);
            var displayedHours = Math.floor(displayedTotal / 60), displayedMinutes = displayedTotal % 60;
            row.querySelector('[data-day-duration]').textContent = displayedHours + ' h'
              + (displayedMinutes ? ' ' + displayedMinutes + ' min' : '') + ' working';
            return selected && total > 0 ? total : 0;
          }
          function updateSummary() {
            var daysCount = 0, total = 0, selectedRows = [];
            dayRows.forEach(function (row) {
              var dayTotal = updateDay(row);
              if (dayToggle(row).checked) {
                daysCount++;
                selectedRows.push(row);
                total += dayTotal;
              }
            });
            document.getElementById('groomer-schedule-summary').textContent = daysCount + ' working day' + (daysCount === 1 ? '' : 's') + ' selected';
            var hours = Math.floor(total / 60), mins = total % 60;
            document.getElementById('groomer-schedule-summary-total').textContent = daysCount + ' working day' + (daysCount === 1 ? '' : 's') + ' · ' + hours + (mins ? ' h ' + mins + ' min' : ' h') + ' per week, excluding breaks';
            document.getElementById('sched-rows-empty').hidden = daysCount > 0;
            schedulePreview.hidden = daysCount === 0;
            schedulePreviewList.replaceChildren();
            selectedRows.forEach(function (row) {
              var item = document.createElement('div');
              item.className = 'groomer-schedule-preview-item';
              var title = document.createElement('strong');
              title.textContent = dayNames[Number(row.dataset.day) - 1];
              var period = document.createElement('span');
              period.textContent = clock(row.querySelector('[data-day-time="start"]').value) + '–'
                + clock(row.querySelector('[data-day-time="end"]').value);
              var breakDescriptions = breaksFor(row).map(function (breakRow) {
                var start = breakRow.querySelector('[data-break-time="start"]').value;
                var end = breakRow.querySelector('[data-break-time="end"]').value;
                return start && end ? clock(start) + '–' + clock(end) : '';
              }).filter(Boolean);
              var details = document.createElement('small');
              details.textContent = breakDescriptions.length ? 'Break: ' + breakDescriptions.join(', ') : 'No breaks';
              item.append(title, period, details);
              schedulePreviewList.appendChild(item);
            });
          }
          function bindBreak(row) {
            row.querySelector('[data-remove-break]').addEventListener('click', function () { row.remove(); updateSummary(); });
            row.querySelectorAll('input').forEach(function (input) { input.addEventListener('input', updateSummary); });
          }
          function addBreak(dayRow, startValue, endValue) {
            var day = dayRow.dataset.day, list = dayRow.querySelector('[data-break-list]'), index = Number(list.dataset.nextIndex);
            list.dataset.nextIndex = String(index + 1);
            var row = document.createElement('div'); row.className = 'groomer-break-row'; row.dataset.breakRow = '';
            row.innerHTML = '<label class="field">Break from<input type="time" name="breaks[' + day + '][' + index + '][start_time]" data-break-time="start"></label><label class="field">To<input type="time" name="breaks[' + day + '][' + index + '][end_time]" data-break-time="end"></label><button class="button secondary small" type="button" data-remove-break aria-label="Remove break">Remove</button>';
            row.querySelector('[data-break-time="start"]').value = startValue || '';
            row.querySelector('[data-break-time="end"]').value = endValue || '';
            list.appendChild(row); bindBreak(row); updateSummary();
          }
          dayRows.forEach(function (row) {
            var day = row.dataset.day, chip = document.querySelector('[data-chip="' + day + '"]'), toggle = chip.querySelector('[data-day-toggle]');
            toggle.addEventListener('change', function () {
              if (toggle.checked) {
                openDayEditor(row);
              } else {
                updateSummary();
              }
            });
            chip.querySelector('[data-edit-day]').addEventListener('click', function () { openDayEditor(row); });
            row.querySelectorAll('input[type="time"]').forEach(function (input) { input.addEventListener('input', updateSummary); });
            breaksFor(row).forEach(bindBreak);
            row.querySelector('[data-add-break]').addEventListener('click', function () { addBreak(row); });
            row.querySelector('[data-add-lunch]').addEventListener('click', function () {
              var start = minutes(row.querySelector('[data-day-time="start"]').value) || 12 * 60;
              addBreak(row, ('0' + Math.floor(start / 60)).slice(-2) + ':' + ('0' + (start % 60)).slice(-2), ('0' + Math.floor((start + 60) / 60)).slice(-2) + ':' + ('0' + ((start + 60) % 60)).slice(-2));
            });
            row.querySelector('[data-remove-day]').addEventListener('click', function () {
              toggle.checked = false;
              scheduleDialog.close();
            });
          });
          scheduleDialog.querySelectorAll('[data-close-schedule-editor]').forEach(function (button) {
            button.addEventListener('click', function () { scheduleDialog.close(); });
          });
          scheduleDialog.addEventListener('close', function () {
            activeScheduleDay = null;
            scheduleDialogError.hidden = true;
            updateSummary();
          });
          document.getElementById('preset-weekdays').addEventListener('click', function () { dayRows.forEach(function (row) { var check = Number(row.dataset.day) <= 5; dayToggle(row).checked = check; if (check) { row.querySelector('[data-day-time="start"]').value = '09:00'; row.querySelector('[data-day-time="end"]').value = '17:00'; } }); updateSummary(); });
          document.getElementById('preset-sixdays').addEventListener('click', function () { dayRows.forEach(function (row) { var check = Number(row.dataset.day) <= 6; dayToggle(row).checked = check; if (check) { row.querySelector('[data-day-time="start"]').value = '09:00'; row.querySelector('[data-day-time="end"]').value = '17:00'; } }); updateSummary(); });
          document.getElementById('groomer-schedule-form').addEventListener('submit', function (event) {
            var selected = dayRows.filter(function (row) { return dayToggle(row).checked; });
            var message = '', invalidRow = null;
            if (!selected.length) message = 'Choose at least one working day.';
            selected.forEach(function (row) {
              if (message) return;
              var start = minutes(row.querySelector('[data-day-time="start"]').value), end = minutes(row.querySelector('[data-day-time="end"]').value);
              if (start === null || end === null || end <= start) { message = dayNames[Number(row.dataset.day) - 1] + ': enter valid working hours.'; invalidRow = row; return; }
              breaksFor(row).forEach(function (breakRow) {
                var from = minutes(breakRow.querySelector('[data-break-time="start"]').value), to = minutes(breakRow.querySelector('[data-break-time="end"]').value);
                if ((from === null) !== (to === null) || (from !== null && (to <= from || from < start || to > end))) {
                  message = dayNames[Number(row.dataset.day) - 1] + ': check that breaks fall within working hours.';
                  invalidRow = row;
                }
              });
            });
            if (message) {
              event.preventDefault();
              if (invalidRow) {
                document.getElementById('groomer-schedule-error').hidden = true;
                openDayEditor(invalidRow);
                scheduleDialogError.textContent = message;
                scheduleDialogError.hidden = false;
              } else {
                var error = document.getElementById('groomer-schedule-error');
                error.textContent = message;
                error.hidden = false;
                error.scrollIntoView({ behavior: 'smooth', block: 'center' });
              }
            }
          });
          updateSummary();
          var leaveStart = document.querySelector('[name="start_date"]'), leaveEnd = document.querySelector('[name="end_date"]'), leaveLength = document.getElementById('leave-length');
          function updateLeaveLength() {
            if (!leaveStart.value || !leaveEnd.value || leaveEnd.value < leaveStart.value) { leaveLength.textContent = 'Choose your first and last day away.'; return; }
            var count = Math.round((new Date(leaveEnd.value + 'T12:00:00') - new Date(leaveStart.value + 'T12:00:00')) / 86400000) + 1;
            leaveLength.textContent = count + ' day' + (count === 1 ? '' : 's') + ' requested.';
          }
          leaveStart.addEventListener('change', updateLeaveLength); leaveEnd.addEventListener('change', updateLeaveLength);
          document.getElementById('groomer-leave-form').addEventListener('submit', function (event) {
            if (leaveEnd.value < leaveStart.value) { event.preventDefault(); leaveEnd.setCustomValidity('End date must be on or after the start date.'); leaveEnd.reportValidity(); }
            else leaveEnd.setCustomValidity('');
          });
        })();
      </script>
    <?php endif; ?>
    <style>
      .sched-bar{margin:14px 0;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px}
      .sched-summary{color:#123d5c;font-size:.88rem;font-weight:700}
      .sched-bar-actions,.groomer-break-actions{display:flex;flex-wrap:wrap;gap:6px}
      .groomer-request-drop[hidden]{display:none}
      .groomer-day-rows{display:grid;gap:8px;margin:12px 0}
      .groomer-break-actions{grid-column:1/-1;justify-content:flex-end}
      .groomer-action .sched-action-status{min-height:1.2rem;color:#9a6a0f;font-size:.78rem;font-weight:700}
      @media(max-width:650px){.groomer-day-card{grid-template-columns:1fr 1fr}.groomer-break-row{flex-wrap:wrap}.groomer-break-row .field{min-width:120px}}
    </style>
    <?php
};

if ($embedded) {
  $renderSchedule();
  return;
}

role_render('staff', $scheduleActiveMenu, 'My Grooming Schedule', 'Request working hours and leave for Admin review', $renderSchedule);