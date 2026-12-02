<?php
date_default_timezone_set('Asia/Manila');
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/pet_photos.php';
require_once __DIR__ . '/../includes/appointment_priority.php';
require_role(['admin']);

$allowedStatuses = ['Scheduled', 'Check-in', 'In Consultation', 'Complete', 'Cancelled', 'No Show'];
$appointments = [];
$counts = ['total' => 0, 'today' => 0, 'scheduled' => 0, 'open_cases' => 0];
$error = '';
try {
    $pdo = db();
    $statement = $pdo->prepare(
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(a.appointment_date >= CURRENT_DATE AND a.appointment_date < DATE_ADD(CURRENT_DATE, INTERVAL 1 DAY)), 0) AS today,
                COALESCE(SUM(a.status = 'Scheduled'), 0) AS scheduled,
                COALESCE(SUM(a.status = 'In Consultation' AND mr.record_id IS NULL), 0) AS open_cases
         FROM Appointments a
         JOIN Pets p ON p.pet_id = a.pet_id AND p.archived_at IS NULL
         LEFT JOIN MedicalRecords mr ON mr.appointment_id = a.appointment_id
         WHERE a.archived_at IS NULL AND p.archived_at IS NULL"
    );
    $statement->execute();
    $counts = $statement->fetch() ?: $counts;

    // Load every appointment; search, status and date filters run live in the browser.
    $statement = $pdo->prepare(
        "SELECT a.appointment_id, a.appointment_date, a.status, p.pet_id, p.pet_name, p.photo_updated_at,
                o.full_name AS owner_name, v.full_name AS vet_name,
                (SELECT GROUP_CONCAT(DISTINCT s.service_name ORDER BY s.service_name SEPARATOR '|||AC_APPT_SERVICE|||')
                   FROM AppointmentServices aps
                   JOIN Services s ON s.service_id = aps.service_id
                  WHERE aps.appointment_id = a.appointment_id
                     AND COALESCE(s.service_category, '') <> 'Grooming & Hygiene') AS vet_service_names,
                (SELECT GROUP_CONCAT(DISTINCT s.service_name ORDER BY s.service_name SEPARATOR '|||AC_APPT_SERVICE|||')
                   FROM AppointmentServices aps
                   JOIN Services s ON s.service_id = aps.service_id
                  WHERE aps.appointment_id = a.appointment_id
                    AND s.service_category = 'Grooming & Hygiene') AS grooming_service_names,
                (SELECT GROUP_CONCAT(DISTINCT g.full_name ORDER BY g.full_name SEPARATOR ', ')
                   FROM AppointmentServices aps
                   JOIN Groomers g ON g.groomer_id = aps.groomer_id
                   JOIN Services s ON s.service_id = aps.service_id
                  WHERE aps.appointment_id = a.appointment_id
                    AND s.service_category = 'Grooming & Hygiene') AS groomer_names,
                mr.record_id, mr.diagnosis
         FROM Appointments a
         INNER JOIN Pets p ON p.pet_id = a.pet_id AND p.archived_at IS NULL
         INNER JOIN PetOwners o ON o.owner_id = p.owner_id
         LEFT JOIN Veterinarians v ON v.vet_id = a.vet_id
         LEFT JOIN MedicalRecords mr ON mr.appointment_id = a.appointment_id
         WHERE a.archived_at IS NULL AND p.archived_at IS NULL
         ORDER BY " . appointment_priority_case('a') . ",
                  a.appointment_date DESC, a.appointment_id DESC"
    );
    $statement->execute();
    $appointments = $statement->fetchAll();
    $vetAppointments = [];
    $groomingAppointments = [];
    foreach ($appointments as &$appointment) {
        $appointment['vet_services'] = !empty($appointment['vet_service_names'])
            ? explode('|||AC_APPT_SERVICE|||', (string) $appointment['vet_service_names'])
            : [];
        $appointment['grooming_services'] = !empty($appointment['grooming_service_names'])
            ? explode('|||AC_APPT_SERVICE|||', (string) $appointment['grooming_service_names'])
            : [];
        $appointment['vet_service_names'] = implode(', ', $appointment['vet_services']);
        $appointment['grooming_service_names'] = implode(', ', $appointment['grooming_services']);
    }
    unset($appointment);

    foreach ($appointments as $appointment) {
        if (!empty($appointment['vet_service_names'])) {
            $vetAppointments[] = $appointment;
        }
        if (!empty($appointment['grooming_service_names']) && !empty($appointment['groomer_names'])) {
            $groomingAppointments[] = $appointment;
        }
    }
} catch (PDOException $ex) {
    error_log($ex->getMessage());
    $error = 'Appointment data is unavailable. Check the database connection and required table names.';
}

require_once __DIR__ . '/../includes/admin_notifications.php';
$notifications = ['count' => 0, 'items' => [], 'error' => ''];
try {
    $noticeDb = db();
    $notifications = dashboard_notification_state(
        $noticeDb,
        (int) $_SESSION['user_id']
    );
} catch (Throwable $ex) {
    error_log($ex->getMessage());
    $notifications['error'] = 'Notification data is unavailable.';
}
$notificationBadge = $notifications['count'] > 99 ? '99+' : (string) $notifications['count'];
$pageTitle = 'Appointments';

$statusClass = function ($value): string {
    return strtolower(trim(preg_replace('/[^a-z0-9]+/i', '_', (string) $value), '_'));
};
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
  <title><?= e($pageTitle) ?> | Animal Clinic</title>
  <script src="../assets/JS/admin-sidebar-state.js"></script>
  <style>
    :root{--blue-50:#eaf3fa;--blue-100:#c2dcf1;--blue-300:#81b7e0;--blue-500:#0284c7;--blue-700:#015b8c;--blue-900:#002e4a;--black-blue:#000914;--ink:#092947;--muted:#42637e;--line:#d7e8f5;--grid-line:#d3e3ef;--grid-strong:#8fbadb}
    *{box-sizing:border-box}html,body{width:100%;height:100%;margin:0}
    body.admin-dashboard{min-width:320px;height:100vh;height:100dvh;overflow:hidden;color:var(--ink);background:#f4f9fd;font:14px/1.45 Arial,Helvetica,sans-serif}
    .admin-dashboard a{color:inherit}.app-shell{width:100%;height:100%;display:grid;grid-template-columns:198px minmax(0,1fr);overflow:hidden}
    .sidebar{position:relative;z-index:2;min-width:0;padding:20px 10px 16px;overflow:hidden auto;color:#fff;background:linear-gradient(180deg,var(--blue-700),var(--blue-900))}
    .sidebar:after{position:absolute;z-index:-1;right:-60px;bottom:0;left:-60px;height:210px;background:url("../assets/images/Abstract%20Blue%20Wave%20Gradient.png") center bottom/cover no-repeat;opacity:.34;content:"";pointer-events:none}
    .brand-lockup{margin:2px 0 28px;display:flex;align-items:center;flex-direction:column;gap:8px;color:#fff;text-align:center;text-decoration:none}
    .brand-logo{width:94px;height:94px;display:block;object-fit:cover;background:#fff;border:2px solid rgba(255,255,255,.55);border-radius:50%}
    .brand-copy{font-size:.92rem;font-weight:700;line-height:1.35}.brand-copy span{display:block;font-size:.82rem;font-weight:400}
    .side-nav{display:grid;gap:5px}.nav-item{min-width:0;min-height:46px;padding:10px 12px;display:grid;grid-template-columns:23px minmax(0,1fr);align-items:center;gap:12px;color:#eaf3fa;border-radius:10px;font-size:.92rem;text-decoration:none;transition:background-color .15s ease}
    .nav-item svg{width:23px;height:23px;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:2}.nav-item:first-child svg path{fill:currentColor;stroke:none}
    .nav-item:hover,.nav-item.active{color:#fff;background:var(--blue-500)}.logout-link{margin-top:16px}.logout-form{margin:0}.logout-form .nav-item{width:100%;border:0;background:transparent;text-align:left;font-family:inherit;cursor:pointer}
    .main-area{min-width:0;min-height:0;display:grid;grid-template-rows:76px minmax(0,1fr);overflow:hidden}
    .topbar{position:relative;z-index:5;min-width:0;padding:10px clamp(18px,2.4vw,36px);display:flex;align-items:center;justify-content:space-between;gap:16px;background:linear-gradient(100deg,var(--blue-50),#fff 76%);border-bottom:1px solid var(--line);box-shadow:0 2px 9px rgba(0,46,74,.06)}
    .topbar-title h1{margin:0;color:var(--blue-900);font-size:1.48rem;line-height:1.2}.topbar-title p{margin:2px 0 0;color:var(--blue-700);font-size:.91rem}
    .profile-area{display:flex;align-items:center;gap:12px;color:var(--blue-900)}.notification-menu{position:relative}
    .notification{position:relative;width:34px;height:36px;display:grid;place-items:center;color:var(--blue-700);list-style:none;cursor:pointer}.notification::-webkit-details-marker{display:none}
    .notification svg{width:27px;height:27px;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:1.8}
    .notification-count{position:absolute;top:-3px;right:-5px;min-width:18px;height:18px;padding:0 4px;display:grid;place-items:center;color:#fff;background:#e33b43;border:2px solid #fff;border-radius:999px;font-size:.64rem;font-weight:700}
    .notification-panel{position:absolute;top:calc(100% + 13px);right:-18px;z-index:8;width:min(360px,calc(100vw - 24px));max-height:min(460px,calc(100dvh - 100px));padding:8px;overflow-y:auto;color:var(--ink);background:#fff;border:1px solid var(--line);border-radius:13px;box-shadow:0 14px 36px rgba(0,46,74,.2)}
    .notification-panel h2{margin:4px 8px 8px;color:var(--blue-900);font-size:.95rem}.notification-item{padding:9px 8px;display:grid;grid-template-columns:10px minmax(0,1fr) auto;align-items:center;gap:9px;border-top:1px solid #edf3f8;text-decoration:none}
    .notification-item:hover{background:var(--blue-50)}.notification-dot{width:9px;height:9px;border-radius:50%;background:var(--blue-500)}.notification-dot.inventory,.notification-dot.billing{background:#e59824}.notification-dot.transaction{background:#39a267}
    .notification-copy{min-width:0;display:grid;gap:2px}.notification-copy strong{color:var(--blue-900);font-size:.8rem}.notification-copy small,.notification-empty{color:var(--muted);font-size:.75rem}
    .notification-item-count{color:var(--blue-700);font-size:.78rem;font-weight:700}.notification-empty{margin:0;padding:14px 8px;color:var(--muted);font-size:.78rem;text-align:center}.notification-empty.error{color:#8c3232}
    .profile-divider{width:1px;height:34px;margin:0 5px;background:var(--blue-300)}.profile-display{min-width:0;display:flex;align-items:center;gap:9px;color:inherit;text-decoration:none;transition:opacity .15s ease}
    .profile-display:hover{opacity:.82}.profile-display:focus-visible{outline:3px solid rgba(2,132,199,.28);outline-offset:4px;border-radius:8px}
    .profile-avatar{width:42px;height:42px;display:grid;place-items:center;color:var(--blue-700);background:var(--blue-100);border-radius:50%}.profile-avatar svg{width:27px;height:27px;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:1.8}
    .profile-copy{min-width:0}.profile-name{max-width:180px;overflow:hidden;color:var(--blue-900);font-weight:700;text-overflow:ellipsis;white-space:nowrap}
    .page-content{width:100%;max-width:none;min-width:0;min-height:0;margin:0;padding:12px clamp(14px,1.8vw,26px) 24px;overflow-x:hidden;overflow-y:auto;overscroll-behavior:contain}
    .notice{margin-bottom:14px;padding:11px 14px;border-radius:9px}.notice.error{color:#842626;background:#fdeaea}

    /* ---------- Clean stat cards (no icons) ---------- */
    .stat-grid{margin:0 0 16px;display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px}
    .stat-card{min-width:0;min-height:104px;padding:18px 22px;display:grid;align-content:center;gap:8px;background:#fff;border:1px solid #e0ebf4;border-left:4px solid var(--accent,#0284c7);border-radius:12px;box-shadow:0 1px 2px rgba(0,46,74,.05),0 4px 14px rgba(0,46,74,.05);transition:box-shadow .18s ease,transform .18s ease}
    .stat-card:hover{transform:translateY(-1px);box-shadow:0 2px 4px rgba(0,46,74,.06),0 8px 20px rgba(0,46,74,.09)}
    .stat-label{display:block;color:var(--muted);font-size:.74rem;font-weight:700;letter-spacing:.07em;text-transform:uppercase;line-height:1.3}
    .stat-value{display:block;color:var(--blue-900);font-size:2rem;font-weight:700;letter-spacing:-.03em;line-height:1.1;font-variant-numeric:tabular-nums}

    /* ---------- Panel ---------- */
    .panel{min-width:0;margin:0;overflow:hidden;background:#fff;border:1px solid #cbdfee;border-radius:16px;box-shadow:0 6px 18px rgba(0,46,74,.11)}
    .panel-header{min-height:48px;padding:9px 15px;display:flex;align-items:center;justify-content:space-between;gap:10px;color:#fff;background:linear-gradient(105deg,#015b8c,#002e4a)}
    .panel-title{min-width:0;display:flex;align-items:center;gap:9px}.panel-title h2,.panel-header h2{margin:0;color:inherit;font-size:.98rem}.panel-body{min-width:0;padding:15px}

    /* ---------- Filters ---------- */
    .toolbar{margin:0 0 13px;display:flex;align-items:flex-end;flex-wrap:wrap;gap:9px}.toolbar label{min-width:150px;flex:1 1 170px;display:grid;gap:5px;color:var(--blue-900);font-size:.79rem;font-weight:700}
    .toolbar input,.toolbar select{width:100%;min-width:0;min-height:41px;padding:9px 11px;color:var(--ink);background:#fff;border:1px solid #bed4e5;border-radius:8px;font:inherit}
    .toolbar input:focus,.toolbar select:focus{outline:3px solid rgba(2,132,199,.16);border-color:var(--blue-500)}
    /* Dropdown arrow: custom, aligned with the field padding */
    .toolbar select{-webkit-appearance:none;-moz-appearance:none;appearance:none;padding-right:42px;cursor:pointer;background:#fff url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23002e4a' stroke-width='2.4' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E") no-repeat right 16px center/16px 16px}
    .button,button.button{min-height:40px;padding:8px 13px;display:inline-flex;align-items:center;justify-content:center;gap:6px;color:#fff;background:var(--blue-500);border:1px solid var(--blue-500);border-radius:8px;font:inherit;font-size:.84rem;font-weight:700;text-decoration:none;cursor:pointer}
    .button:hover,button.button:hover{background:var(--blue-700);border-color:var(--blue-700)}.button.secondary{color:var(--blue-700);background:#fff;border-color:#b8d2e5}.button.secondary:hover{background:var(--blue-50)}

    /* ---------- Table: aligned columns, grid lines, alternating rows, hover ---------- */
    .table-wrap{width:100%;min-width:0;overflow-x:auto;overflow-y:hidden;background:#fff;border:1px solid var(--grid-line);border-radius:12px}
    .records-table{width:100%;min-width:1000px;table-layout:fixed;border-collapse:separate;border-spacing:0;text-align:left}
    .records-table th,.records-table td{padding:12px 14px;overflow:hidden;border-right:1px solid var(--grid-line);border-bottom:1px solid var(--grid-line);text-overflow:ellipsis;white-space:nowrap;vertical-align:middle}
    .records-table th:last-child,.records-table td:last-child{border-right:0}
    .records-table thead th{position:sticky;top:0;z-index:1;color:var(--blue-900);background:linear-gradient(180deg,#e4f1fb,#cfe5f5);border-bottom:2px solid var(--grid-strong);border-right-color:#b5d2e7;font-size:.77rem;font-weight:700;letter-spacing:.02em;text-transform:uppercase}
    .records-table tbody td{color:#244661;font-size:.83rem;line-height:1.35;background:#fff}
    .records-table tbody tr.alt td{background:#f1f7fc}
    .records-table tbody tr:hover td{background:#e1effa}
    .records-table tbody tr:last-child td{border-bottom:0}
    .records-table tr[hidden]{display:none}
    .records-table .col-id{font-weight:700;color:var(--blue-700)}
    .records-table .col-center{text-align:center}
    .records-table tbody tr.empty-row td{padding:0;background:#fff;border-right:0;border-bottom:0}
    .records-table tbody tr.empty-row:hover td{background:#fff}
    .empty-state-box{min-height:170px;padding:16px;display:flex;align-items:center;justify-content:center;flex-direction:column;gap:6px;color:var(--muted);text-align:center;white-space:normal}
    .empty-state-box span{font-size:.92rem;font-weight:700;color:#4d6f8a}.empty-state-box small{font-size:.76rem;color:#7b97ad}

    /* ---------- Status pills (same colors as the dashboard) ---------- */
    .status{padding:5px 11px;display:inline-flex;align-items:center;color:#225d40;background:#e3f5e9;border-radius:999px;font-size:.72rem;font-weight:700;line-height:1.2;white-space:nowrap}
    .status.scheduled{color:#155c86;background:#e2f2fc}
    .status.check_in{color:#55368f;background:#eee7fb}
    .status.in_consultation{color:#8a2f6d;background:#fbe6f3}
    .status.complete,.status.completed{color:#225d40;background:#e3f5e9}
    .status.cancelled{color:#8c3232;background:#fdeaea}
    .status.no_show{color:#8a4b08;background:#fff0d6}

    @media(max-width:1050px){.app-shell{grid-template-columns:178px minmax(0,1fr)}.brand-logo{width:82px;height:82px}.stat-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
    @media(max-width:760px){.app-shell{grid-template-columns:68px minmax(0,1fr)}.sidebar{padding:12px 6px}.brand-lockup{margin:3px 0 24px}.brand-logo{width:48px;height:48px}.brand-copy,.nav-item span{display:none}.nav-item{min-height:45px;padding:10px;grid-template-columns:1fr;justify-items:center}.nav-item svg{width:24px;height:24px}.logout-link{margin-top:10px}
      .main-area{grid-template-rows:68px minmax(0,1fr)}.topbar{padding:8px 12px;gap:8px}.topbar-title h1{font-size:1.12rem}.topbar-title p{font-size:.76rem}.profile-area{gap:7px}.profile-divider,.profile-copy{display:none}.profile-avatar{width:36px;height:36px}.profile-avatar svg{width:22px;height:22px}
      .page-content{padding:12px 11px 18px}
      .stat-grid{gap:9px}.stat-card{min-height:80px;padding:12px 14px}.stat-label{font-size:.68rem}.stat-value{font-size:1.5rem}}
    @media(max-width:480px){.topbar-title h1{font-size:1rem}.topbar-title p{font-size:.68rem}.notification{width:30px}.notification svg{width:24px;height:24px}.profile-area{gap:5px}
      .stat-grid{grid-template-columns:minmax(0,1fr)}.stat-card{min-height:72px}.panel-header{padding:8px 10px}.panel-header h2,.panel-title h2{font-size:.88rem}.panel-body{padding:11px}.notification-panel{right:-41px}}
  </style>
  <style>
    body.admin-dashboard{font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5}
    body.admin-dashboard .topbar-title h1{font-size:1.4rem;line-height:1.2}
    body.admin-dashboard .topbar-title p,body.admin-dashboard .page-intro p{font-size:.875rem}
    body.admin-dashboard .page-intro h2{font-size:1.25rem}
    body.admin-dashboard .panel{border-radius:14px}
    body.admin-dashboard .panel-header{min-height:44px;padding:9px 14px}
    body.admin-dashboard .panel-header h2,body.admin-dashboard .panel-title h2{font-size:1rem}
    body.admin-dashboard .button,body.admin-dashboard button.button{min-height:40px;font-size:.85rem;line-height:1.25}
    body.admin-dashboard .button.small{min-height:34px;font-size:.8rem}
    body.admin-dashboard .records-table thead th{font-size:.75rem}
    body.admin-dashboard .records-table tbody td{font-size:.84rem;line-height:1.4}
    body.admin-dashboard .stat-label{font-size:.75rem}
    body.admin-dashboard .stat-value{font-size:1.75rem}
    body.admin-dashboard .status{font-size:.75rem}
    body.admin-dashboard .form-grid label,body.admin-dashboard label.field{font-size:.82rem}
    body.admin-dashboard input,body.admin-dashboard select,body.admin-dashboard textarea{font-family:inherit;font-size:.875rem}
    body.admin-dashboard .hint,body.admin-dashboard .form-note,body.admin-dashboard .data-count{font-size:.8rem}
    @media(max-width:760px){body.admin-dashboard .topbar-title h1{font-size:1.12rem}body.admin-dashboard .topbar-title p{font-size:.78rem}}
    @media(max-width:480px){body.admin-dashboard .topbar-title h1{font-size:1.05rem}body.admin-dashboard .page-intro h2{font-size:1.15rem}body.admin-dashboard .panel-header{padding:9px 11px}body.admin-dashboard .panel-header h2,body.admin-dashboard .panel-title h2{font-size:.95rem}body.admin-dashboard .panel-body{padding:12px}}
  </style>
  <link rel="stylesheet" href="../assets/css/data-tables.css">
  <link rel="stylesheet" href="../assets/css/admin-professional.css">
  <style>
    body.admin-dashboard .main-area{width:100%;min-width:0}
    body.admin-dashboard .page-content{width:100%;max-width:1600px;padding:clamp(16px,2vw,30px);overflow-x:hidden}
    body.admin-dashboard .panel{border:1px solid #d7e8f5;border-radius:18px;box-shadow:0 8px 24px rgba(0,46,74,.08)}
    body.admin-dashboard .panel-header{min-height:54px;padding:12px 18px}
    body.admin-dashboard .panel-body{padding:clamp(16px,2vw,24px)}
    body.admin-dashboard .stat-grid{gap:16px;margin-bottom:20px}
    body.admin-dashboard .stat-card{border-radius:16px;box-shadow:0 2px 6px rgba(0,46,74,.04),0 8px 20px rgba(0,46,74,.06)}
    body.admin-dashboard .toolbar{gap:12px;padding:14px;background:#f6fafe;border:1px solid #e1edf6;border-radius:14px}
    body.admin-dashboard .toolbar label{min-width:0;flex:1 1 220px}
    body.admin-dashboard .toolbar input,body.admin-dashboard .toolbar select{min-height:44px;border-radius:10px}
    body.admin-dashboard .toolbar .button{min-height:44px;border-radius:10px}
    body.admin-dashboard .data-table-card{border-color:#d1e2ee;border-radius:14px;box-shadow:0 3px 12px rgba(0,46,74,.04)}
    body.admin-dashboard .appointments-overview-shell{margin:0 0 20px;padding:16px;background:#fff;border:1px solid #cbdfee;border-radius:16px;box-shadow:0 6px 18px rgba(0,46,74,.08)}
    body.admin-dashboard .appointments-overview-shell .stat-grid{margin:0 0 16px}
    body.admin-dashboard .appointments-overview-shell .stat-card{background:#e5f1f8;border-color:#c5dbea;border-left-color:#1686bf}
    body.admin-dashboard .appointment-register-panel{padding:0;overflow:hidden;border-color:#c9dce9;border-radius:14px;box-shadow:0 3px 12px rgba(0,46,74,.05)}
    body.admin-dashboard .appointment-register-tabs{margin:0 0 12px;padding:0;display:flex;align-items:center;gap:10px;overflow-x:auto}
    body.admin-dashboard .appointment-register-tab{min-height:38px;padding:9px 16px;flex:0 0 auto;color:#0b4c78;background:#e6f0f8;border:0;border-radius:999px;font:inherit;font-size:.8rem;font-weight:700;line-height:1.2;white-space:nowrap;cursor:pointer;transition:background-color .15s ease,color .15s ease}
    body.admin-dashboard .appointment-register-tab:hover,body.admin-dashboard .appointment-register-tab:focus-visible{color:#fff;background:#01517d}
    body.admin-dashboard .appointment-register-tab:focus-visible{outline:3px solid rgba(1,81,125,.22);outline-offset:2px}
    body.admin-dashboard .appointment-register-tab.active{background:#bbd3e5}
    body.admin-dashboard .appointment-register-tab.active:hover{color:#fff;background:#01517d}
    body.admin-dashboard .appointment-register-heading{min-height:54px;padding:12px 18px;color:#fff;background:#01517d;border-radius:10px 10px 0 0}
    body.admin-dashboard .appointment-register-heading h2{color:#fff}
    body.admin-dashboard .appointment-register-heading .data-count{color:#fff}
    body.admin-dashboard .register-view-body{padding-top:0}
    body.admin-dashboard .appointment-register-toolbar{margin:0;padding:14px;display:grid;grid-template-columns:minmax(220px,2fr) minmax(135px,.8fr) minmax(145px,.8fr) auto;align-items:end;gap:12px;background:#f3f8fc;border:0;border-bottom:1px solid #dce8f1;border-radius:0}
    body.admin-dashboard .appointment-register-toolbar.grooming-toolbar{grid-template-columns:minmax(0,1fr) auto}
    body.admin-dashboard .appointments-table-scroll{height:360px;overflow:auto;border:0;border-radius:0}
    body.admin-dashboard .appointments-table-scroll .records-table{min-width:1080px}
    body.admin-dashboard .appointments-table-scroll .records-table thead th{background:#dceaf5;border-bottom:1px solid #bdd2e2}
    body.admin-dashboard .appointments-table-scroll .records-table tbody tr.alt td{background:#eef5fc}
    body.admin-dashboard .appointments-table-scroll .empty-state-box{min-height:310px}
    body.admin-dashboard .appointments-table-scroll .records-table tbody tr.appt-row{cursor:pointer}
    body.admin-dashboard .appointments-table-scroll .records-table tbody tr.appt-row:focus-visible{outline:2px solid #1686bf;outline-offset:-2px}
    body.admin-dashboard .appointment-details-dialog{width:min(840px,calc(100vw - 32px));max-width:none;max-height:min(92dvh,760px);padding:0;overflow:hidden;color:#244661;background:#fff;border:1px solid #9fc5e1;border-radius:22px;box-shadow:0 22px 58px rgba(0,46,74,.28)}
    body.admin-dashboard .appointment-details-dialog::backdrop{background:rgba(0,30,55,.58);backdrop-filter:blur(2px)}
    body.admin-dashboard .appointment-details-dialog-shell{max-height:inherit;display:flex;flex-direction:column}
    body.admin-dashboard .appointment-details-header{min-height:96px;padding:15px 28px;display:flex;align-items:center;justify-content:space-between;gap:16px;color:#fff;background:linear-gradient(105deg,#015b8c,#002e4a)}
    body.admin-dashboard .appointment-details-title-group{min-width:0;display:flex;align-items:center;gap:18px}
    body.admin-dashboard .appointment-details-title-icon{width:50px;height:50px;flex:none;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:2}
    body.admin-dashboard .appointment-details-title-divider{width:1px;height:48px;flex:none;background:rgba(255,255,255,.42)}
    body.admin-dashboard .appointment-details-header h2{margin:0;color:#fff;font-size:1.55rem;font-weight:700;line-height:1.2}
    body.admin-dashboard .appointment-details-header p{margin:4px 0 0;color:#e7f2fa;font-size:1.05rem;line-height:1.3}
    body.admin-dashboard .appointment-details-close{width:40px;height:40px;flex:none;color:#fff;background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.45);border-radius:9px;font-size:1.5rem;line-height:1;cursor:pointer}
    body.admin-dashboard .appointment-details-body{min-height:0;flex:1 1 auto;padding:20px;overflow-y:auto;display:grid;grid-template-columns:244px minmax(0,1fr);gap:14px;background:#fff}
    body.admin-dashboard .appointment-detail-sidebar{min-width:0;display:grid;align-content:start;gap:18px}
    body.admin-dashboard .appointment-detail-photo-card{width:100%;height:210px;overflow:hidden;background:#f1f7fc;border:1.5px solid #7694af;border-radius:18px}
    body.admin-dashboard .appointment-detail-pet-photo,body.admin-dashboard .appointment-detail-pet-fallback{width:100%;height:100%;display:grid;place-items:center;object-fit:cover;color:#244661;background:#e5f1f8;font-size:2rem;font-weight:400}
    body.admin-dashboard .appointment-detail-pet-photo{display:block}
    body.admin-dashboard .appointment-detail-status-block{padding:0 2px;color:#244661}
    body.admin-dashboard .appointment-detail-status-heading{margin:0 0 10px;padding-bottom:5px;color:#244661;border-bottom:1px solid #b5d2e7;font-size:1.15rem;font-weight:700;line-height:1.25;text-transform:uppercase}
    body.admin-dashboard .appointment-detail-status{min-height:40px;padding:7px 14px;display:inline-flex;align-items:center;gap:10px;color:#155c86;background:#e2f2fc;border-radius:999px;font-size:.96rem;font-weight:700;line-height:1.25}
    body.admin-dashboard .appointment-detail-status svg{width:20px;height:20px;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:2}
    body.admin-dashboard .appointment-detail-main{min-width:0;padding:24px 28px;background:#fff;border:1.5px solid #b5d2e7;border-radius:20px;box-shadow:0 4px 12px rgba(0,46,74,.05)}
    body.admin-dashboard .appointment-detail-identity-list{display:grid;gap:8px}
    body.admin-dashboard .appointment-detail-identity-row{display:grid;grid-template-columns:160px minmax(0,1fr);align-items:baseline;gap:8px;color:#244661;font-size:1.05rem;line-height:1.35}
    body.admin-dashboard .appointment-detail-identity-label{color:#244661;font-weight:700;text-transform:uppercase}
    body.admin-dashboard .appointment-detail-identity-value{min-width:0;color:#244661;font-weight:600;overflow-wrap:anywhere}
    body.admin-dashboard .appointment-detail-separator{height:1px;margin:15px 0;background:#9bbbd4;border:0}
    body.admin-dashboard .appointment-detail-section-heading{margin:0 0 7px;display:flex;align-items:center;gap:12px;color:#244661;font-size:1.2rem;font-weight:700;line-height:1.3}
    body.admin-dashboard .appointment-detail-section-icon{width:38px;height:38px;flex:none;display:grid;place-items:center;color:#fff;background:#0876c9;border-radius:50%}
    body.admin-dashboard .appointment-detail-section-icon svg{width:24px;height:24px;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:1.8}
    body.admin-dashboard .appointment-detail-list{margin:0;padding-left:28px;display:grid;gap:3px;color:#244661;font-size:1.05rem;line-height:1.4;overflow-wrap:anywhere}
    @media(max-width:760px){body.admin-dashboard .page-content{padding:14px}body.admin-dashboard .panel-header{padding:11px 14px}body.admin-dashboard .panel-body{padding:16px}body.admin-dashboard .toolbar{padding:12px}}
    @media(max-width:760px){body.admin-dashboard .appointment-register-toolbar{grid-template-columns:repeat(2,minmax(0,1fr))}body.admin-dashboard .appointment-register-toolbar label:first-child{grid-column:1/-1}body.admin-dashboard .appointment-register-toolbar .button{justify-self:start}}
    @media(max-width:700px){body.admin-dashboard .appointment-details-dialog{max-height:90dvh}body.admin-dashboard .appointment-details-header{min-height:78px;padding:12px 16px}body.admin-dashboard .appointment-details-title-icon{width:38px;height:38px}body.admin-dashboard .appointment-details-title-divider{height:40px}body.admin-dashboard .appointment-details-header h2{font-size:1.22rem}body.admin-dashboard .appointment-details-header p{font-size:.9rem}body.admin-dashboard .appointment-details-body{grid-template-columns:minmax(0,1fr);padding:14px;gap:14px}body.admin-dashboard .appointment-detail-sidebar{grid-template-columns:180px minmax(0,1fr);align-items:center;gap:14px}body.admin-dashboard .appointment-detail-photo-card{height:160px}body.admin-dashboard .appointment-detail-status-heading{font-size:1rem}body.admin-dashboard .appointment-detail-main{padding:18px}body.admin-dashboard .appointment-detail-identity-row{grid-template-columns:140px minmax(0,1fr);font-size:.96rem}body.admin-dashboard .appointment-detail-section-heading{font-size:1.08rem}body.admin-dashboard .appointment-detail-list{font-size:.94rem}}
    @media(max-width:480px){body.admin-dashboard .appointment-details-header{padding:10px 12px}body.admin-dashboard .appointment-details-title-group{gap:9px}body.admin-dashboard .appointment-details-title-icon{width:30px;height:30px}body.admin-dashboard .appointment-details-title-divider{height:34px}body.admin-dashboard .appointment-details-header h2{font-size:1.05rem}body.admin-dashboard .appointment-details-header p{font-size:.78rem}body.admin-dashboard .appointment-details-close{width:34px;height:34px}body.admin-dashboard .appointment-detail-sidebar{grid-template-columns:120px minmax(0,1fr);gap:10px}body.admin-dashboard .appointment-detail-photo-card{height:120px}body.admin-dashboard .appointment-detail-status-heading{font-size:.88rem}body.admin-dashboard .appointment-detail-status{min-height:34px;padding:6px 10px;font-size:.82rem}body.admin-dashboard .appointment-detail-main{padding:14px}body.admin-dashboard .appointment-detail-identity-row{grid-template-columns:110px minmax(0,1fr);font-size:.82rem}body.admin-dashboard .appointment-detail-list{font-size:.84rem}}
    @media(max-width:480px){body.admin-dashboard .page-content{padding:12px}body.admin-dashboard .stat-grid{gap:10px}body.admin-dashboard .appointment-register-panel{padding:10px}body.admin-dashboard .appointment-register-toolbar{grid-template-columns:minmax(0,1fr)}body.admin-dashboard .appointment-register-toolbar label:first-child{grid-column:auto}body.admin-dashboard .appointment-register-heading{padding:11px 13px}}
  </style>
</head>
<body class="admin-dashboard role-app">
  <div class="app-shell">
    <aside class="sidebar">
      <a class="brand-lockup" href="dashboard.php">
        <img class="brand-logo" src="../assets/images/Animal%20Clinic%20Heart%20Emblem%20Transparent.png" alt="Animal Clinic">
        <span class="brand-copy">Animal Clinic<span>Management System</span></span>
      </a>
      <nav class="side-nav" aria-label="Admin navigation">
        <a class="nav-item" href="dashboard.php"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 10.8 12 3l9 7.8v9a1.2 1.2 0 0 1-1.2 1.2h-5.3v-6.2h-5V21H4.2A1.2 1.2 0 0 1 3 19.8z"/></svg><span>Dashboard</span></a>
        <a class="nav-item" href="manage_users.php"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 20v-1.6a3.4 3.4 0 0 0-3.4-3.4H5.4A3.4 3.4 0 0 0 2 18.4V20m7.5-9a4 4 0 1 0 0-8 4 4 0 0 0 0 8zm12.5 9v-1.6a3.4 3.4 0 0 0-2.6-3.3M16.2 3.1a4 4 0 0 1 0 7.7"/></svg><span>Manage Users</span></a>
        <a class="nav-item active" href="appointments.php" aria-current="page"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 10h18M7 14h3m-3 3h3m4-3h3"/></svg><span>Appointments</span></a>
        <a class="nav-item" href="schedule_requests.php"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 10h18"/><circle cx="16" cy="16" r="3"/><path d="M16 14.5V16l1 1"/></svg><span>Vet Schedules</span></a>
        <a class="nav-item" href="groomer_schedule_requests.php"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m14 6 4 4M4 20l8.5-8.5M7 17l-3-3m13-3 3-3a2.1 2.1 0 0 0-3-3l-3 3m-6 6 3 3"/><circle cx="6" cy="6" r="2"/><circle cx="18" cy="18" r="2"/></svg><span>Groomer Schedules</span></a>
        <a class="nav-item" href="inventory.php"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 2 9 5-9 5-9-5zm-9 9 9 5 9-5m-18 5 9 5 9-5M12 12v9"/></svg><span>Inventory</span></a>
        <a class="nav-item" href="admin_reports.php"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20V11h4v9zm6 0V5h4v15zm6 0V8h4v12z"/></svg><span>Reports</span></a>
        <a class="nav-item" href="admin_settings.php"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 8.5a3.5 3.5 0 1 0 0 7 3.5 3.5 0 0 0 0-7z"/><path d="m19.4 15 .1.1 1.1 1.7-1.8 3.1-2-.5a8 8 0 0 1-1.5.9l-.4 2h-3.6l-.4-2a8 8 0 0 1-1.5-.9l-2 .5-1.8-3.1 1.1-1.7a7 7 0 0 1 0-1.8l-1.1-1.7 1.8-3.1 2 .5a8 8 0 0 1 1.5-.9l.4-2h3.6l.4 2a8 8 0 0 1 1.5.9l2-.5 1.8 3.1-1.1 1.7a7 7 0 0 1-.1 1.8z"/></svg><span>Settings</span></a>
        <form class="logout-form" method="post" action="../logout.php?session_context=admin">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <button class="nav-item logout-link" type="submit"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 17l5-5-5-5m5 5H3m9-9h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7"/></svg><span>Logout</span></button>
        </form>
      </nav>
    </aside>
    <div class="main-area">
      <header class="topbar">
        <div class="topbar-title"><div><h1><?= e($pageTitle) ?></h1><p>Review schedules and appointment records</p></div></div>
        <div class="profile-area">
          <details class="notification-menu" id="notification-menu">
            <summary class="notification" id="notification-summary" aria-label="Open clinic notifications" title="Clinic notifications"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9m-8 12h4"/></svg><?php if ($notifications['count'] > 0): ?><span class="notification-count"><?= e($notificationBadge) ?></span><?php endif; ?></summary>
            <div class="notification-panel"><h2>Clinic notifications</h2>
              <div id="notification-items" aria-live="polite">
                <?php if ($notifications['error']): ?><p class="notification-empty error" role="alert"><?= e($notifications['error']) ?></p><?php elseif ($notifications['items']): ?>
                  <?php foreach ($notifications['items'] as $item): ?><a class="notification-item" href="<?= e($item['href']) ?>"><span class="notification-dot <?= e($item['kind']) ?>" aria-hidden="true"></span><span class="notification-copy"><strong><?= e($item['label']) ?></strong><small><?= e($item['detail']) ?></small></span><?php if ($item['count'] > 0): ?><span class="notification-item-count"><?= number_format($item['count']) ?></span><?php endif; ?></a><?php endforeach; ?>
                <?php else: ?><p class="notification-empty">No notifications right now.</p><?php endif; ?>
              </div>
            </div>
          </details>
          <span class="profile-divider" aria-hidden="true"></span>
          <a class="profile-display" href="admin_settings.php" aria-label="Admin profile settings"><span class="profile-avatar" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg></span><span class="profile-copy"><span class="profile-name"><?= e($_SESSION['full_name'] ?? 'Admin') ?></span></span></a>
        </div>
      </header>
      <main class="page-content">
        <?php if ($error): ?><div class="notice error" role="alert"><?= e($error) ?></div><?php endif; ?>

        <section class="appointments-overview-shell" aria-label="Appointment overview and registers">
          <section class="stat-grid" aria-label="Appointment summaries">
            <article class="stat-card"><span class="stat-label">All Appointments</span><strong class="stat-value"><?= number_format((int) $counts['total']) ?></strong></article>
            <article class="stat-card"><span class="stat-label">Scheduled Today</span><strong class="stat-value"><?= number_format((int) $counts['today']) ?></strong></article>
            <article class="stat-card"><span class="stat-label">Scheduled Appointments</span><strong class="stat-value"><?= number_format((int) $counts['scheduled']) ?></strong></article>
            <article class="stat-card"><span class="stat-label">In-Consultation Without Records</span><strong class="stat-value"><?= number_format((int) $counts['open_cases']) ?></strong></article>
          </section>

          <nav class="appointment-register-tabs" role="tablist" aria-label="Appointment registers">
            <button type="button" class="appointment-register-tab active" id="tab-grooming" role="tab" aria-selected="true" aria-controls="register-grooming" data-section="grooming" data-title="Grooming Appointment Register">Grooming Appointment Register</button>
            <button type="button" class="appointment-register-tab" id="tab-veterinary" role="tab" aria-selected="false" aria-controls="register-veterinary" data-section="veterinary" data-title="Veterinary Appointment Register">Veterinary Appointment Register</button>
          </nav>
          <section class="panel appointment-register-panel" aria-label="Appointment registers">
          <div class="panel-header appointment-register-heading">
            <h2 id="register-title">Grooming Appointment Register</h2>
            <span class="data-count" id="register-count" aria-live="polite"><?= number_format(count($groomingAppointments)) ?> shown</span>
          </div>

          <section class="register-view" id="register-grooming" role="tabpanel" aria-labelledby="tab-grooming">
            <div class="register-view-body">
              <form class="toolbar appointment-register-toolbar grooming-toolbar" id="grooming-filters" onsubmit="return false">
                <label>Search pet, owner, groomer, service, date, or ID<input type="search" id="grooming-search" placeholder="Search any part of a name, service, date, or ID…" maxlength="100" autocomplete="off"></label>
                <button class="button secondary" type="button" id="grooming-clear">Clear</button>
              </form>
              <div class="table-wrap data-table-card appointments-table-scroll">
                <table class="records-table appointments-table">
                  <colgroup><col style="width:5rem"><col style="width:11rem"><col style="width:13%"><col style="width:14%"><col style="width:22%"><col style="width:18%"><col style="width:9rem"></colgroup>
                  <thead><tr><th>ID</th><th class="col-center">Date &amp; Time</th><th>Pet</th><th>Owner</th><th>Groomer</th><th>Service</th><th class="col-center">Status</th></tr></thead>
                  <tbody id="grooming-body">
                    <?php foreach ($groomingAppointments as $index => $appointment):
                        $groomer = $appointment['groomer_names'] ?: 'Not assigned';
                        $service = $appointment['grooming_service_names'] ?: 'Not assigned';
                        $appointmentDay = date('Y-m-d', strtotime($appointment['appointment_date']));
                        $searchText = mb_strtolower(implode(' ', array_filter([
                            (string) $appointment['appointment_id'],
                            $appointment['pet_name'],
                            $appointment['owner_name'],
                            $groomer,
                            $service,
                            $appointment['status'],
                            $appointmentDay,
                        ])));
                    ?>
                      <tr class="appt-row<?= $index % 2 === 1 ? ' alt' : '' ?>"
                          data-search="<?= e($searchText) ?>"
                          data-status="<?= e($appointment['status']) ?>"
                          data-date="<?= e($appointmentDay) ?>"
                          data-appointment-id="<?= (int) $appointment['appointment_id'] ?>"
                          data-appointment-date="<?= e(date('M j, Y g:i A', strtotime($appointment['appointment_date']))) ?>"
                          data-pet-name="<?= e($appointment['pet_name']) ?>"
                          data-photo-url="<?= e(pet_photo_url($appointment['photo_updated_at'] ?? null, (int) $appointment['pet_id'])) ?>"
                          data-owner-name="<?= e($appointment['owner_name']) ?>"
                          data-provider-label="Groomer"
                          data-provider-name="<?= e($groomer) ?>"
                          data-services="<?= e(json_encode($appointment['grooming_services'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>"
                          data-status-class="<?= e($statusClass($appointment['status'])) ?>"
                          tabindex="0" aria-haspopup="dialog" aria-label="View details for appointment #<?= (int) $appointment['appointment_id'] ?>">
                        <td class="col-id" data-label="ID">#<?= (int) $appointment['appointment_id'] ?></td>
                        <td class="col-center" data-label="Date &amp; Time"><?= e(date('M j, Y g:i A', strtotime($appointment['appointment_date']))) ?></td>
                        <td title="<?= e($appointment['pet_name']) ?>" data-label="Pet"><?= e($appointment['pet_name']) ?></td>
                        <td title="<?= e($appointment['owner_name']) ?>" data-label="Owner"><?= e($appointment['owner_name']) ?></td>
                        <td title="<?= e($groomer) ?>" data-label="Groomer"><?= e($groomer) ?></td>
                        <td class="service-cell" title="<?= e($service) ?>" data-label="Service"><?= e($service) ?></td>
                        <td class="col-center" data-label="Status"><span class="status <?= e($statusClass($appointment['status'])) ?>"><?= e($appointment['status']) ?></span></td>
                      </tr>
                    <?php endforeach; ?>
                    <tr class="empty-row" id="grooming-empty"<?= $groomingAppointments ? ' hidden' : '' ?>>
                      <td colspan="7"><div class="empty-state-box"><span>No grooming appointments found</span><small><?= $groomingAppointments ? 'No grooming appointments match your search.' : 'No grooming appointments have been recorded yet.' ?></small></div></td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
          </section>

          <section class="register-view" id="register-veterinary" role="tabpanel" aria-labelledby="tab-veterinary" hidden>
            <div class="register-view-body">
              <form class="toolbar appointment-register-toolbar" id="appointment-filters" onsubmit="return false">
                <label>Search pet, owner, veterinarian, service, diagnosis, or ID<input type="search" id="appt-search" placeholder="Search any part of a name, service, diagnosis, or ID…" maxlength="100" autocomplete="off"></label>
                <label>Status<select id="appt-status"><option value="">All statuses</option><?php foreach ($allowedStatuses as $status): ?><option value="<?= e($status) ?>"><?= e($status) ?></option><?php endforeach; ?></select></label>
                <label>Date<input type="date" id="appt-date"></label>
                <button class="button secondary" type="button" id="appt-clear">Clear</button>
              </form>
              <div class="table-wrap data-table-card appointments-table-scroll">
                <table class="records-table appointments-table">
                  <colgroup><col style="width:5rem"><col style="width:10rem"><col style="width:13%"><col style="width:14%"><col style="width:14%"><col style="width:18%"><col style="width:18%"><col style="width:9rem"></colgroup>
                  <thead><tr><th>ID</th><th class="col-center">Date &amp; Time</th><th>Pet</th><th>Owner</th><th>Veterinarian</th><th>Service</th><th>Diagnosis</th><th class="col-center">Status</th></tr></thead>
                  <tbody id="appt-body">
                    <?php foreach ($vetAppointments as $index => $appointment):
                        $vet = $appointment['vet_name'] ?: 'Unassigned';
                        $vetPlain = preg_replace('/^dr\.?\s+/i', '', (string) $appointment['vet_name']);
                        $service = $appointment['vet_service_names'] ?: 'Not assigned';
                        $diagnosis = $appointment['diagnosis'] ?: ($appointment['record_id'] ? 'Record available' : 'Not recorded');
                        $searchText = mb_strtolower(implode(' ', array_filter([
                            (string) $appointment['appointment_id'],
                            $appointment['pet_name'],
                            $appointment['owner_name'],
                            $appointment['vet_name'],
                            $vetPlain,
                            $service,
                            $diagnosis,
                        ])));
                    ?>
                      <tr class="appt-row<?= $index % 2 === 1 ? ' alt' : '' ?>"
                          data-search="<?= e($searchText) ?>"
                          data-status="<?= e($appointment['status']) ?>"
                          data-date="<?= e(date('Y-m-d', strtotime($appointment['appointment_date']))) ?>"
                          data-appointment-id="<?= (int) $appointment['appointment_id'] ?>"
                          data-appointment-date="<?= e(date('M j, Y g:i A', strtotime($appointment['appointment_date']))) ?>"
                          data-pet-name="<?= e($appointment['pet_name']) ?>"
                          data-photo-url="<?= e(pet_photo_url($appointment['photo_updated_at'] ?? null, (int) $appointment['pet_id'])) ?>"
                          data-owner-name="<?= e($appointment['owner_name']) ?>"
                          data-provider-label="Veterinarian"
                          data-provider-name="<?= e($vet) ?>"
                          data-services="<?= e(json_encode($appointment['vet_services'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>"
                          data-diagnosis="<?= e($diagnosis) ?>"
                          data-status-class="<?= e($statusClass($appointment['status'])) ?>"
                          tabindex="0" aria-haspopup="dialog" aria-label="View details for appointment #<?= (int) $appointment['appointment_id'] ?>">
                        <td class="col-id" data-label="ID">#<?= (int) $appointment['appointment_id'] ?></td>
                        <td class="col-center" data-label="Date &amp; Time"><?= e(date('M j, Y g:i A', strtotime($appointment['appointment_date']))) ?></td>
                        <td title="<?= e($appointment['pet_name']) ?>" data-label="Pet"><?= e($appointment['pet_name']) ?></td>
                        <td title="<?= e($appointment['owner_name']) ?>" data-label="Owner"><?= e($appointment['owner_name']) ?></td>
                        <td title="<?= e($vet) ?>" data-label="Veterinarian"><?= e($vet) ?></td>
                        <td class="service-cell" title="<?= e($service) ?>" data-label="Service"><?= e($service) ?></td>
                        <td title="<?= e($diagnosis) ?>" data-label="Diagnosis"><?= e($diagnosis) ?></td>
                        <td class="col-center" data-label="Status"><span class="status <?= e($statusClass($appointment['status'])) ?>"><?= e($appointment['status']) ?></span></td>
                      </tr>
                    <?php endforeach; ?>
                    <tr class="empty-row" id="appt-empty"<?= $vetAppointments ? ' hidden' : '' ?>>
                      <td colspan="8"><div class="empty-state-box"><span>No records found</span><small><?= $vetAppointments ? 'No veterinary appointments match your search or filters.' : 'No veterinary appointments have been recorded yet.' ?></small></div></td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
          </section>
          </section>
        </section>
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
            <div class="appointment-details-body" id="appointment-details-body">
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
              </aside>
              <section class="appointment-detail-main" aria-label="Appointment information">
                <div class="appointment-detail-identity-list" id="appointment-detail-identity"></div>
                <hr class="appointment-detail-separator">
                <section class="appointment-detail-section">
                  <h3 class="appointment-detail-section-heading">
                    <span class="appointment-detail-section-icon" aria-hidden="true">
                      <svg viewBox="0 0 24 24"><circle cx="6" cy="6" r="2"></circle><circle cx="12" cy="4.5" r="2"></circle><circle cx="18" cy="6" r="2"></circle><circle cx="20" cy="11" r="2"></circle><path d="M12 21c-3.5 0-7-2.8-7-6.2S7.5 9 12 9s7 2.4 7 5.8S15.5 21 12 21Z"></path></svg>
                    </span>
                    <span>Services</span>
                  </h3>
                  <ul class="appointment-detail-list" id="appointment-detail-services"></ul>
                </section>
                <hr class="appointment-detail-separator">
                <section class="appointment-detail-section">
                  <h3 class="appointment-detail-section-heading">
                    <span class="appointment-detail-section-icon" aria-hidden="true">
                      <svg viewBox="0 0 24 24"><path d="M6 3v5a3 3 0 0 0 6 0V3M4 3h4M10 3h4M9 11v2a4 4 0 0 0 8 0v-1"></path><circle cx="17" cy="10" r="2"></circle><path d="M17 8V5a2 2 0 0 1 2-2h1"></path><circle cx="20" cy="3" r="1"></circle></svg>
                    </span>
                    <span>Diagnosis</span>
                  </h3>
                  <ul class="appointment-detail-list" id="appointment-detail-diagnosis"></ul>
                </section>
              </section>
            </div>
          </div>
        </dialog>
      </main>
    </div>
  </div>
  <script>
    (() => {
      const normalize = (value) => String(value || '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, ' ')
        .trim();
      const tabs = Array.from(document.querySelectorAll('.appointment-register-tab'));
      const views = Array.from(document.querySelectorAll('.register-view'));
      const registerTitle = document.getElementById('register-title');
      const registerCount = document.getElementById('register-count');

      function updateRegisterCount() {
        const activeTab = tabs.find((tab) => tab.getAttribute('aria-selected') === 'true');
        const activeView = activeTab ? document.getElementById(activeTab.getAttribute('aria-controls')) : null;
        const shown = activeView ? activeView.querySelectorAll('tr.appt-row:not([hidden])').length : 0;
        registerCount.textContent = shown.toLocaleString() + ' shown';
      }

      function activateTab(tab, moveFocus) {
        tabs.forEach((item) => {
          const isActive = item === tab;
          item.classList.toggle('active', isActive);
          item.setAttribute('aria-selected', isActive ? 'true' : 'false');
        });
        views.forEach((view) => {
          view.hidden = view.id !== tab.getAttribute('aria-controls');
        });
        registerTitle.textContent = tab.dataset.title;
        updateRegisterCount();
        if (moveFocus) tab.focus();
      }

      tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => activateTab(tab, false));
        tab.addEventListener('keydown', (event) => {
          let nextIndex = index;
          if (event.key === 'ArrowRight') nextIndex = (index + 1) % tabs.length;
          else if (event.key === 'ArrowLeft') nextIndex = (index - 1 + tabs.length) % tabs.length;
          else if (event.key === 'Home') nextIndex = 0;
          else if (event.key === 'End') nextIndex = tabs.length - 1;
          else return;
          event.preventDefault();
          activateTab(tabs[nextIndex], true);
        });
      });

      function filterRows(rows, emptyRow, searchValue, statusValue, dateValue) {
        const query = normalize(searchValue).split(/\s+/).filter(Boolean);
        let shown = 0;
        rows.forEach((row) => {
          const searchText = normalize(row.dataset.search);
          const textMatch = query.every((term) => searchText.includes(term));
          const matches = textMatch
            && (!statusValue || row.dataset.status === statusValue)
            && (!dateValue || row.dataset.date === dateValue);

          row.hidden = !matches;
          row.classList.toggle('alt', matches && shown % 2 === 1);
          if (matches) shown++;
        });
        emptyRow.hidden = shown !== 0;
        updateRegisterCount();
      }

      const groomingSearch = document.getElementById('grooming-search');
      const groomingRows = Array.from(document.querySelectorAll('#grooming-body tr.appt-row'));
      const groomingEmpty = document.getElementById('grooming-empty');
      function applyGroomingFilters() {
        filterRows(groomingRows, groomingEmpty, groomingSearch.value, '', '');
      }
      groomingSearch.addEventListener('input', applyGroomingFilters);
      document.getElementById('grooming-clear').addEventListener('click', () => {
        groomingSearch.value = '';
        applyGroomingFilters();
        groomingSearch.focus();
      });

      const search = document.getElementById('appt-search');
      const statusSel = document.getElementById('appt-status');
      const dateInput = document.getElementById('appt-date');
      const rows = Array.from(document.querySelectorAll('#appt-body tr.appt-row'));
      const emptyRow = document.getElementById('appt-empty');
      function applyFilters() {
        filterRows(rows, emptyRow, search.value, statusSel.value, dateInput.value);
      }

      search.addEventListener('input', applyFilters);
      statusSel.addEventListener('change', applyFilters);
      dateInput.addEventListener('input', applyFilters);
      dateInput.addEventListener('change', applyFilters);
      document.getElementById('appt-clear').addEventListener('click', () => {
        search.value = '';
        statusSel.value = '';
        dateInput.value = '';
        applyFilters();
        search.focus();
      });

      const detailsDialog = document.getElementById('appointment-details-dialog');
      const detailsSubtitle = document.getElementById('appointment-details-subtitle');
      const appointmentDetailTargets = {
        photo: document.getElementById('appointment-detail-photo'),
        identity: document.getElementById('appointment-detail-identity'),
        status: document.getElementById('appointment-detail-status'),
        statusText: document.getElementById('appointment-detail-status-text'),
        services: document.getElementById('appointment-detail-services'),
        diagnosis: document.getElementById('appointment-detail-diagnosis'),
      };

      function appendAppointmentIdentityRow(list, label, value) {
        const row = document.createElement('div');
        row.className = 'appointment-detail-identity-row';
        const identityLabel = document.createElement('span');
        identityLabel.className = 'appointment-detail-identity-label';
        identityLabel.textContent = label;
        const identityValue = document.createElement('span');
        identityValue.className = 'appointment-detail-identity-value';
        identityValue.textContent = String(value || 'Not recorded');
        row.append(identityLabel, identityValue);
        list.appendChild(row);
      }

      function fillAppointmentDetailList(list, values) {
        list.replaceChildren();
        (values.length ? values : ['Not recorded']).forEach((itemText) => {
          const item = document.createElement('li');
          item.textContent = itemText;
          list.appendChild(item);
        });
      }

      function openAppointmentDetails(row) {
        appointmentDetailTargets.photo.replaceChildren();
        appointmentDetailTargets.identity.replaceChildren();
        appointmentDetailTargets.services.replaceChildren();
        appointmentDetailTargets.diagnosis.replaceChildren();
        detailsSubtitle.textContent = 'Appointment #' + row.dataset.appointmentId + ' - ' + row.dataset.appointmentDate;
        if (row.dataset.photoUrl) {
          const image = document.createElement('img');
          image.className = 'appointment-detail-pet-photo';
          image.alt = 'Photo of ' + String(row.dataset.petName || 'pet');
          image.addEventListener('error', () => {
            const fallback = document.createElement('span');
            fallback.className = 'appointment-detail-pet-fallback';
            fallback.setAttribute('aria-hidden', 'true');
            fallback.textContent = Array.from(String(row.dataset.petName || '?'))[0].toLocaleUpperCase();
            image.replaceWith(fallback);
          }, { once: true });
          image.src = row.dataset.photoUrl;
          appointmentDetailTargets.photo.appendChild(image);
        } else {
          const fallback = document.createElement('span');
          fallback.className = 'appointment-detail-pet-fallback';
          fallback.setAttribute('aria-hidden', 'true');
          fallback.textContent = Array.from(String(row.dataset.petName || '?'))[0].toLocaleUpperCase();
          appointmentDetailTargets.photo.appendChild(fallback);
        }

        const identityList = document.createElement('div');
        identityList.className = 'appointment-detail-identity-list';
        appendAppointmentIdentityRow(identityList, 'Pet:', row.dataset.petName);
        appendAppointmentIdentityRow(identityList, 'Owner:', row.dataset.ownerName);
        appendAppointmentIdentityRow(identityList, (row.dataset.providerLabel || 'Provider') + ':', row.dataset.providerName);
        appendAppointmentIdentityRow(identityList, 'Appointment ID:', '#' + row.dataset.appointmentId);
        appendAppointmentIdentityRow(identityList, 'Date & Time:', row.dataset.appointmentDate);
        appointmentDetailTargets.identity.appendChild(identityList);
        appointmentDetailTargets.status.className = 'status appointment-detail-status ' + (row.dataset.statusClass || '');
        appointmentDetailTargets.statusText.textContent = row.dataset.status || 'Unknown';
        fillAppointmentDetailList(
          appointmentDetailTargets.services,
          JSON.parse(row.dataset.services || '[]')
        );
        const diagnosis = String(row.dataset.diagnosis || 'Not recorded');
        const diagnoses = diagnosis.split(/\r?\n/).map((item) => item.trim()).filter(Boolean);
        fillAppointmentDetailList(appointmentDetailTargets.diagnosis, diagnoses);
        detailsDialog.showModal();
      }

      document.querySelectorAll('.appt-row').forEach((row) => {
        row.addEventListener('click', () => openAppointmentDetails(row));
        row.addEventListener('keydown', (event) => {
          if (event.key !== 'Enter' && event.key !== ' ') return;
          event.preventDefault();
          openAppointmentDetails(row);
        });
      });
      document.querySelectorAll('[data-close-appointment-details]').forEach((button) => {
        button.addEventListener('click', () => detailsDialog.close());
      });
      detailsDialog.addEventListener('click', (event) => {
        if (event.target === detailsDialog) detailsDialog.close();
      });

      applyGroomingFilters();
      applyFilters();
      activateTab(tabs.find((tab) => tab.classList.contains('active')) || tabs[0], false);

    })();
  </script>
  <script src="../assets/JS/admin_notifications.js" defer></script>
  <script src="../assets/JS/admin-shell.js" defer></script>
</body>
</html>