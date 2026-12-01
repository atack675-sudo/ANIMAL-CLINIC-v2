<?php
date_default_timezone_set('Asia/Manila');
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/passwords.php';
require_once __DIR__ . '/../includes/audit_log.php';
require_once __DIR__ . '/../includes/notifications.php';
require_role(['admin']);
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$error = '';
$success = '';
$passwordWeak = false;
$activeSection = 'create';
$resetCredentials = $_SESSION['user_password_reset_flash'] ?? null;
$passwordRequestFlash = $_SESSION['password_request_flash'] ?? null;
unset($_SESSION['user_password_reset_flash']);
unset($_SESSION['password_request_flash']);

function manage_users_notify_admins(PDO $pdo, string $category, string $title, string $message, ?string $link, string $eventKey): void
{
    try {
        $adminIds = notification_role_users($pdo, 'admin');
    } catch (PDOException $ex) {
        error_log('Admin notification recipients could not be loaded: ' . $ex->getMessage());
        return;
    }

    if (!$adminIds) {
        error_log('Admin notification was not sent because there are no active admin accounts.');
        return;
    }

    notification_send_users($pdo, $adminIds, $category, $title, $message, $link, $eventKey);
}

/* ------------------------------------------------------------------
   Create account / change status
------------------------------------------------------------------ */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!csrf_valid(posted_string('csrf'))) {
        $error = 'Your session expired. Reload the page and try again.';
    } else {
        $action = posted_string('action');
        if ($action === 'set_vet_capacity') {
            $activeSection = 'capacity';
        } elseif (in_array($action, ['set_status', 'set_schedule_permission', 'set_groomer_schedule_permission'], true)) {
            $activeSection = 'accounts';
        }
        $pdo = null;
        try {
            $pdo = db();
            if ($action === 'create_user') {
                $fullName = trim(posted_string('full_name'));
                $email = normalize_email(posted_string('email'));
                $password = posted_string('password');
                $accountRole = posted_string('role');
                $licenseNumber = trim(posted_string('license_number'));
                $contactNumber = trim(posted_string('contact_number'));
                $staffPosition = posted_string('staff_role');
                $otherStaffPosition = trim(posted_string('staff_role_other'));

                if (!valid_full_name($fullName) || strlen($fullName) > 100) {
                    $error = 'Enter a valid full name (up to 100 characters).';
                } elseif (!valid_email($email)) {
                    $error = 'Enter a valid email address.';
                } elseif (!in_array($accountRole, ['staff', 'vet'], true)) {
                    $error = 'Only Staff and Veterinarian accounts can be created here.';
                } elseif (password_policy_error($password) !== '') {
                    // No banner text: the "Weak password" popup is shown on the field instead.
                    $passwordWeak = true;
                } elseif ($accountRole === 'vet' && ($licenseNumber === '' || strlen($licenseNumber) > 20)) {
                    $error = 'Enter the veterinarian license number (up to 20 characters).';
                } elseif ($accountRole === 'vet' && ($contactNumber === '' || strlen($contactNumber) > 20)) {
                    $error = 'Enter the veterinarian contact number (up to 20 characters).';
                } elseif ($accountRole === 'staff' && !in_array($staffPosition, ['Clinic Staff', 'Groomer', 'Receptionist', 'Veterinary Assistant', 'Other'], true)) {
                    $error = 'Choose a valid staff position.';
                } elseif ($accountRole === 'staff' && $staffPosition === 'Other' && ($otherStaffPosition === '' || mb_strlen($otherStaffPosition) > 50)) {
                    $error = 'Enter a staff position up to 50 characters long.';
                } else {
                    if ($staffPosition === 'Other') {
                        $staffPosition = $otherStaffPosition;
                    }
                    $pdo->beginTransaction();
                    $check = $pdo->prepare('SELECT user_id FROM Users WHERE email = ? LIMIT 1 FOR UPDATE');
                    $check->execute([$email]);
                    if ($check->fetch()) {
                        $pdo->rollBack();
                        $error = 'An account with this email already exists.';
                    } else {
                        $staffId = null;
                        $vetId = null;

                        if ($accountRole === 'vet') {
                            $insertProfile = $pdo->prepare(
                                'INSERT INTO Veterinarians (full_name, license_number, contact_number) VALUES (?, ?, ?)'
                            );
                            $insertProfile->execute([$fullName, $licenseNumber, $contactNumber]);
                            $vetId = (int) $pdo->lastInsertId();
                            $assignServices = $pdo->prepare(
                                'INSERT IGNORE INTO VetServices (vet_id, service_id)
                                 SELECT ?, service_id FROM Services'
                            );
                            $assignServices->execute([$vetId]);
                        } else {
                            $insertProfile = $pdo->prepare(
                                'INSERT INTO Staff (full_name, `role`, can_manage_groomer_schedules) VALUES (?, ?, ?)'
                            );
                            $insertProfile->execute([$fullName, $staffPosition, $staffPosition === 'Groomer' ? 1 : 0]);
                            $staffId = (int) $pdo->lastInsertId();
                        }

                        $insertUser = $pdo->prepare(
                            "INSERT INTO Users (full_name, email, password_hash, `role`, status, staff_id, vet_id)
                             VALUES (?, ?, ?, ?, 'active', ?, ?)"
                        );
                        $insertUser->execute([
                            $fullName,
                            $email,
                            password_hash($password, PASSWORD_DEFAULT),
                            $accountRole,
                            $staffId,
                            $vetId,
                        ]);
                        $userId = (int) $pdo->lastInsertId();

                        if ($accountRole === 'staff' && $staffPosition === 'Groomer') {
                            $existingGroomer = $pdo->prepare(
                                'SELECT groomer_id FROM Groomers
                                 WHERE user_id IS NULL AND full_name = ? LIMIT 1 FOR UPDATE'
                            );
                            $existingGroomer->execute([$fullName]);
                            $groomerId = (int) $existingGroomer->fetchColumn();
                            if ($groomerId > 0) {
                                $pdo->prepare(
                                    'UPDATE Groomers SET user_id = ? WHERE groomer_id = ? AND user_id IS NULL'
                                )->execute([$userId, $groomerId]);
                            } else {
                                $pdo->prepare(
                                    'INSERT INTO Groomers (user_id, full_name) VALUES (?, ?)'
                                )->execute([$userId, $fullName]);
                            }
                        }

                        $pdo->commit();
                        $createdRoleLabel = $accountRole === 'vet' ? 'Veterinarian' : $staffPosition;
                        manage_users_notify_admins(
                            $pdo,
                            'account',
                            'Account created',
                            $createdRoleLabel . ' account created for ' . $fullName . '.',
                            'admin/manage_users.php#section-accounts',
                            'admin_account_created_' . $userId
                        );
                        $success = $accountRole === 'vet'
                            ? 'Veterinarian account created.'
                            : ($staffPosition === 'Groomer'
                                ? 'Groomer account created and linked to its profile.'
                                : 'Staff account created.');
                    }
                }
            } elseif ($action === 'set_status') {
                $userId = filter_var(posted_string('user_id'), FILTER_VALIDATE_INT);
                $status = posted_string('status');
                if (!$userId || !in_array($status, ['active', 'inactive'], true)) {
                    $error = 'Invalid account status request.';
                } elseif ((int) $userId === (int) $_SESSION['user_id'] && $status === 'inactive') {
                    $error = 'You cannot deactivate your own account.';
                } else {
                    $accountStatement = $pdo->prepare(
                        'SELECT full_name, `role` FROM Users WHERE user_id = ? AND archived_at IS NULL'
                    );
                    $accountStatement->execute([(int) $userId]);
                    $targetAccount = $accountStatement->fetch();
                    $update = $pdo->prepare('UPDATE Users SET status = ? WHERE user_id = ? AND archived_at IS NULL');
                    $update->execute([$status, $userId]);
                    if ($update->rowCount()) {
                        audit_log_record(
                            $pdo,
                            (int) $_SESSION['user_id'],
                            $status === 'active' ? 'user.account.reactivated' : 'user.account.deactivated',
                            'user',
                            (int) $userId,
                            'Account status changed to ' . $status
                        );
                        $targetRoleLabel = ($targetAccount['role'] ?? '') === 'vet'
                            ? 'Veterinarian'
                            : ucfirst((string) ($targetAccount['role'] ?? 'user'));
                        $statusAction = $status === 'active' ? 'activated' : 'deactivated';
                        manage_users_notify_admins(
                            $pdo,
                            'account',
                            'Account ' . $statusAction,
                            $targetRoleLabel . ' account for ' . (string) ($targetAccount['full_name'] ?? 'a user')
                                . ' was ' . $statusAction . '.',
                            'admin/manage_users.php#section-accounts',
                            uniqid('admin_account_status_' . (int) $userId . '_' . $status . '_')
                        );
                        $success = 'Account status updated.';
                    } else {
                        $success = 'Account status is unchanged or the account no longer exists.';
                    }
                }
            } elseif ($action === 'set_schedule_permission') {
                $userId = filter_var(posted_string('user_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $permission = posted_string('can_manage_vet_schedules');
                if ($userId === false || !in_array($permission, ['0', '1'], true)) {
                    $error = 'Choose a valid staff account and permission.';
                } else {
                    $pdo->beginTransaction();
                    $staffStatement = $pdo->prepare(
                      "SELECT s.staff_id
                         FROM Users u JOIN Staff s ON s.staff_id = u.staff_id
                       JOIN Groomers g ON g.user_id = u.user_id
                       WHERE u.user_id = ? AND u.`role` = 'staff'
                         FOR UPDATE"
                    );
                    $staffStatement->execute([(int) $userId]);
                    $staffId = (int) $staffStatement->fetchColumn();
                    if ($staffId < 1) {
                        $pdo->rollBack();
                        $error = 'That staff account could not be found.';
                    } else {
                        $pdo->prepare('UPDATE Staff SET can_manage_vet_schedules = ? WHERE staff_id = ?')
                            ->execute([(int) $permission, $staffId]);
                        audit_log_record(
                            $pdo,
                            (int) $_SESSION['user_id'],
                            'staff.schedule_permission.updated',
                            'staff',
                            $staffId,
                            'Vet schedule management ' . ((int) $permission === 1 ? 'granted' : 'revoked')
                        );
                        $pdo->commit();
                        $success = (int) $permission === 1
                            ? 'Veterinarian schedule management access granted.'
                            : 'Veterinarian schedule management access revoked.';
                    }
                }
                  } elseif ($action === 'set_groomer_schedule_permission') {
                    $userId = filter_var(posted_string('user_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    $permission = posted_string('can_manage_groomer_schedules');
                    if ($userId === false || !in_array($permission, ['0', '1'], true)) {
                      $error = 'Choose a valid staff account and grooming schedule permission.';
                    } else {
                      $pdo->beginTransaction();
                      $staffStatement = $pdo->prepare(
                        "SELECT s.staff_id, s.`role`
                         FROM Users u JOIN Staff s ON s.staff_id = u.staff_id
                         WHERE u.user_id = ? AND u.`role` = 'staff'
                         FOR UPDATE"
                      );
                      $staffStatement->execute([(int) $userId]);
                      $staff = $staffStatement->fetch();
                      $staffId = (int) ($staff['staff_id'] ?? 0);
                      if ($staffId < 1) {
                        $pdo->rollBack();
                        $error = 'That staff account could not be found.';
                      } elseif ($staff['role'] === 'Groomer') {
                        $pdo->rollBack();
                        $error = 'Grooming access is automatic for Groomer accounts.';
                      } else {
                        $pdo->prepare('UPDATE Staff SET can_manage_groomer_schedules = ? WHERE staff_id = ?')
                          ->execute([(int) $permission, $staffId]);
                        audit_log_record(
                          $pdo,
                          (int) $_SESSION['user_id'],
                          'staff.groomer_schedule_permission.updated',
                          'staff',
                          $staffId,
                          'Groomer schedule access ' . ((int) $permission === 1 ? 'granted' : 'revoked')
                        );
                        $pdo->commit();
                        $success = (int) $permission === 1
                          ? 'Grooming schedule access granted.'
                          : 'Grooming schedule access revoked.';
                      }
                    }
            } elseif ($action === 'set_vet_capacity') {
                $vetId = filter_var(posted_string('vet_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $capacity = filter_var(posted_string('max_appointments_per_day'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
                if ($vetId === false || $capacity === false) {
                    $error = 'Set a daily capacity between 1 and 100 appointments.';
                } else {
                    $pdo->beginTransaction();
                    $update = $pdo->prepare('UPDATE Veterinarians SET max_appointments_per_day = ? WHERE vet_id = ?');
                    $update->execute([(int) $capacity, (int) $vetId]);
                    if ($update->rowCount() < 1) {
                        $exists = $pdo->prepare('SELECT vet_id FROM Veterinarians WHERE vet_id = ?');
                        $exists->execute([(int) $vetId]);
                        if (!$exists->fetchColumn()) {
                            throw new InvalidArgumentException('That veterinarian no longer exists.');
                        }
                    }
                    audit_log_record(
                        $pdo,
                        (int) $_SESSION['user_id'],
                        'vet.daily_capacity.updated',
                        'veterinarian',
                        (int) $vetId,
                        'Daily appointment capacity set to ' . (int) $capacity
                    );
                    $pdo->commit();
                    $success = 'Daily appointment capacity updated.';
                }
            } else {
                $error = 'Unsupported request.';
            }
        } catch (Throwable $ex) {
            if ($pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($ex instanceof PDOException && $ex->getCode() === '23000') {
                $error = 'This email or veterinarian license number is already in use.';
            } else {
                error_log($ex->getMessage());
                $error = 'The account could not be saved. Check the database connection and try again.';
            }
        }
    }
}

/* ------------------------------------------------------------------
   Load every account (search and role filter run live in the browser)
------------------------------------------------------------------ */
$users = [];
$listError = '';
try {
    $statement = db()->prepare(
        "SELECT u.user_id, u.full_name, u.email, u.`role`, u.status, u.must_change_password,
          u.created_at, u.staff_id, u.vet_id,
          COALESCE(s.can_manage_vet_schedules, 0) AS can_manage_vet_schedules,
                COALESCE(s.can_manage_groomer_schedules, 0) AS can_manage_groomer_schedules,
          COALESCE(s.`role`, '') AS staff_position,
                EXISTS (SELECT 1 FROM Groomers g WHERE g.user_id = u.user_id) AS has_groomer_profile,
                CASE WHEN u.`role` = 'staff' AND EXISTS (
                    SELECT 1 FROM Groomers g
                    WHERE g.user_id = u.user_id
                      AND (
                        EXISTS (SELECT 1 FROM GroomerScheduleRequests r WHERE r.groomer_id = g.groomer_id AND r.status = 'Pending')
                        OR EXISTS (SELECT 1 FROM GroomerLeaves l WHERE l.groomer_id = g.groomer_id AND l.status = 'Pending')
                      )
                      )
                THEN 1 ELSE 0 END AS has_pending_schedule_or_leave_request
         FROM Users u
         LEFT JOIN Staff s ON s.staff_id = u.staff_id
         WHERE u.archived_at IS NULL
         ORDER BY u.created_at DESC, u.user_id DESC"
    );
    $statement->execute();
    $users = $statement->fetchAll();
} catch (Throwable $ex) {
    error_log($ex->getMessage());
    $listError = 'User accounts are unavailable. Check the database connection and required user columns.';
}
$veterinarians = [];
try {
    $veterinarians = db()->query(
        'SELECT vet_id, full_name, max_appointments_per_day
         FROM Veterinarians
         ORDER BY full_name'
    )->fetchAll();
} catch (Throwable $ex) {
    error_log('Veterinarian capacity list failed: ' . $ex->getMessage());
    $listError = 'Veterinarian booking capacity is unavailable.';
}
$passwordRequests = [];
$passwordRequestsError = '';
try {
    $requestQuery = "SELECT r.request_id, r.request_email, r.user_id, r.status AS request_status,
                r.submitted_at, r.verification_method, r.verification_result, r.verification_notes,
                r.verified_by_user_id,
                u.full_name AS account_name, u.email AS account_email,
                u.`role` AS account_role, u.status AS account_status, u.archived_at AS account_archived_at,
                u.created_at AS account_created_at,
                COALESCE(o.phone, s.contact_number, v.contact_number) AS verification_contact,
                verifier.full_name AS verified_by_name
         FROM PasswordRecoveryRequests r
         LEFT JOIN Users u ON u.user_id = r.user_id
         LEFT JOIN PetOwners o ON o.owner_id = u.owner_id
         LEFT JOIN Staff s ON s.staff_id = u.staff_id
         LEFT JOIN Veterinarians v ON v.vet_id = u.vet_id
         LEFT JOIN Users verifier ON verifier.user_id = r.verified_by_user_id";
    $pendingStatement = db()->prepare(
        $requestQuery . " WHERE r.status = 'Pending' ORDER BY r.submitted_at ASC, r.request_id ASC"
    );
    $pendingStatement->execute();
    $passwordRequests = $pendingStatement->fetchAll();
} catch (Throwable $ex) {
    error_log('Password recovery request list failed: ' . $ex->getMessage());
    $passwordRequestsError = 'Password recovery requests are unavailable. Check the database connection and migration.';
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
$pageTitle = 'Manage Users';
$activePage = 'users';

$roleLabel = function (string $role): string {
    return $role === 'vet' ? 'Veterinarian' : ucfirst($role);
};
$filterRoles = ['admin', 'staff', 'vet', 'client'];
if (is_array($resetCredentials) || is_array($passwordRequestFlash)) {
    $activeSection = 'recovery';
}
$sectionContent = [
    'create' => ['Create Staff or Veterinarian account', 'All fields are required'],
    'capacity' => ['Veterinarian daily booking capacity', 'Confirmed appointments only'],
    'recovery' => ['Password recovery requests', number_format(count($passwordRequests)) . ' pending'],
    'accounts' => ['Registered accounts', number_format(count($users)) . ' shown'],
];
$manageSectionTitle = $sectionContent[$activeSection][0];
$manageSectionMeta = $sectionContent[$activeSection][1];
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
    *{box-sizing:border-box}html,body{width:100%;height:100%;margin:0}body.admin-dashboard{min-width:320px;height:100vh;height:100dvh;overflow:hidden;color:var(--ink);background:#f4f9fd;font:14px/1.45 Arial,Helvetica,sans-serif}
    .app-shell{width:100%;height:100%;display:grid;grid-template-columns:198px minmax(0,1fr);overflow:hidden}.sidebar{position:relative;z-index:2;min-width:0;padding:20px 10px 16px;overflow:hidden auto;color:#fff;background:linear-gradient(180deg,var(--blue-700),var(--blue-900))}
    .sidebar:after{position:absolute;z-index:-1;right:-60px;bottom:0;left:-60px;height:210px;background:url("../assets/images/Abstract%20Blue%20Wave%20Gradient.png") center bottom/cover no-repeat;opacity:.34;content:"";pointer-events:none}
    .brand-lockup{margin:2px 0 28px;display:flex;align-items:center;flex-direction:column;gap:8px;color:#fff;text-align:center;text-decoration:none}.brand-logo{width:94px;height:94px;display:block;object-fit:cover;background:#fff;border:2px solid rgba(255,255,255,.55);border-radius:50%}
    .brand-copy{font-size:.92rem;font-weight:700;line-height:1.35}.brand-copy span{display:block;font-size:.82rem;font-weight:400}.side-nav{display:grid;gap:5px}
    .nav-item{min-width:0;min-height:46px;padding:10px 12px;display:grid;grid-template-columns:23px minmax(0,1fr);align-items:center;gap:12px;color:#eaf3fa;border-radius:10px;font-size:.92rem;text-decoration:none}
    .nav-item svg{width:23px;height:23px;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:2}.nav-item:first-child svg path{fill:currentColor;stroke:none}.nav-item:hover,.nav-item.active{color:#fff;background:var(--blue-500)}.logout-link{margin-top:16px}
    .main-area{min-width:0;min-height:0;display:grid;grid-template-rows:76px minmax(0,1fr);overflow:hidden}.topbar{position:relative;z-index:5;min-width:0;padding:10px clamp(18px,2.4vw,36px);display:flex;align-items:center;justify-content:space-between;gap:16px;background:linear-gradient(100deg,var(--blue-50),#fff 76%);border-bottom:1px solid var(--line);box-shadow:0 2px 9px rgba(0,46,74,.06)}
    .topbar-title h1{margin:0;color:var(--blue-900);font-size:1.48rem;line-height:1.2}.topbar-title p{margin:2px 0 0;color:var(--blue-700);font-size:.91rem}.profile-area{display:flex;align-items:center;gap:12px;color:var(--blue-900)}
    .notification-menu{position:relative}.notification{position:relative;width:34px;height:36px;display:grid;place-items:center;color:var(--blue-700);list-style:none;cursor:pointer}.notification::-webkit-details-marker{display:none}.notification svg{width:27px;height:27px;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:1.8}
    .notification-count{position:absolute;top:-3px;right:-5px;min-width:18px;height:18px;padding:0 4px;display:grid;place-items:center;color:white;background:#e33b43;border:2px solid white;border-radius:999px;font-size:.64rem;font-weight:700}
    .notification-panel{position:absolute;top:calc(100% + 13px);right:-18px;z-index:8;width:min(360px,calc(100vw - 24px));max-height:min(460px,calc(100dvh - 100px));padding:8px;overflow-y:auto;color:var(--ink);background:white;border:1px solid var(--line);border-radius:13px;box-shadow:0 14px 36px rgba(0,46,74,.2)}
    .notification-panel h2{margin:4px 8px 8px;color:var(--blue-900);font-size:.95rem}.notification-item{padding:9px 8px;display:grid;grid-template-columns:10px minmax(0,1fr) auto;align-items:center;gap:9px;border-top:1px solid #edf3f8;text-decoration:none}
    .notification-item:hover{background:var(--blue-50)}.notification-dot{width:9px;height:9px;border-radius:50%;background:var(--blue-500)}.notification-dot.inventory,.notification-dot.billing{background:#e59824}.notification-dot.transaction{background:#39a267}
    .notification-copy{min-width:0;display:grid;gap:2px}.notification-copy strong{color:var(--blue-900);font-size:.8rem}.notification-copy small,.notification-empty{color:var(--muted);font-size:.75rem}.notification-item-count{color:var(--blue-700);font-size:.78rem;font-weight:700}.notification-empty{margin:0;padding:14px 8px;text-align:center}
    .profile-divider{width:1px;height:34px;margin:0 5px;background:var(--blue-300)}.profile-display{min-width:0;display:flex;align-items:center;gap:9px;color:inherit;text-decoration:none}.profile-avatar{width:42px;height:42px;display:grid;place-items:center;color:var(--blue-700);background:var(--blue-100);border-radius:50%}.profile-avatar svg{width:27px;height:27px;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:1.8}.profile-copy{min-width:0}.profile-name{max-width:180px;overflow:hidden;color:var(--blue-900);font-weight:700;text-overflow:ellipsis;white-space:nowrap}
    .page-content{width:100%;max-width:none;min-width:0;min-height:0;margin:0;padding:12px clamp(16px,1.8vw,26px) 24px;overflow-x:hidden;overflow-y:auto;overscroll-behavior:contain}
    .notice{margin-bottom:14px;padding:11px 14px;border-radius:9px}.notice.error{color:#842626;background:#fdeaea}.notice.success{color:#17623b;background:#e3f5e9}.notice.info{color:var(--blue-900);background:var(--blue-50)}

    .panel{min-width:0;margin:0 0 14px;overflow:hidden;background:white;border:1px solid #cbdfee;border-radius:16px;box-shadow:0 6px 18px rgba(0,46,74,.11)}.panel-header{min-height:48px;padding:9px 15px;display:flex;align-items:center;justify-content:space-between;gap:10px;color:white;background:linear-gradient(105deg,#015b8c,#002e4a)}.panel-header h2,.panel-title h2{margin:0;color:inherit;font-size:.98rem}.panel-title{min-width:0;display:flex;align-items:center;gap:9px}.panel-body{min-width:0;padding:15px}.data-count,.muted{color:var(--muted);font-size:.78rem}.panel-header .data-count{color:#eaf3fa;font-weight:700}
    .form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));align-items:start;gap:12px}.form-grid .wide{grid-column:1/-1}.form-grid label{min-width:0;display:grid;align-content:start;align-self:start;gap:5px;color:var(--blue-900);font-size:.82rem;font-weight:700}.form-grid label[hidden]{display:none}
    .form-grid input,.form-grid select,.toolbar input,.toolbar select{width:100%;min-width:0;min-height:41px;padding:9px 11px;color:var(--ink);background:white;border:1px solid #bed4e5;border-radius:8px;font:inherit}.form-grid input:focus,.form-grid select:focus,.toolbar input:focus,.toolbar select:focus{outline:3px solid rgba(2,132,199,.16);border-color:var(--blue-500)}
    /* Dropdown arrow: custom, aligned with the field padding */
    .form-grid select,.toolbar select{-webkit-appearance:none;-moz-appearance:none;appearance:none;padding-right:42px;cursor:pointer;background:#fff url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23002e4a' stroke-width='2.4' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E") no-repeat right 16px center/16px 16px}
    .toolbar{margin:0 0 13px;display:flex;align-items:flex-end;flex-wrap:wrap;gap:12px}.toolbar label{min-width:150px;flex:1 1 220px;display:grid;gap:5px;color:var(--blue-900);font-size:.79rem;font-weight:700}.toolbar label.role-filter{flex:0 1 220px}
    .button,button.button{min-height:40px;padding:8px 13px;display:inline-flex;align-items:center;justify-content:center;gap:6px;color:white;background:var(--blue-500);border:1px solid var(--blue-500);border-radius:8px;font:inherit;font-size:.84rem;font-weight:700;text-decoration:none;cursor:pointer}.button:hover,button.button:hover{background:var(--blue-700);border-color:var(--blue-700)}.button.secondary{color:var(--blue-700);background:white;border-color:#b8d2e5}.button.secondary:hover{background:var(--blue-50)}.button.danger{background:#b93838;border-color:#b93838}.button.danger:hover{background:#972b2b;border-color:#972b2b}.button:disabled{opacity:.55;cursor:not-allowed}
    .button.small{min-height:34px;padding:6px 12px;font-size:.78rem}

    /* ---------- Weak-password popup (same style as signup) ---------- */
    .pw-wrap{position:relative;display:block}
    .pw-wrap input{padding-right:50px}
    .pw-toggle{position:absolute;top:50%;right:8px;width:34px;height:34px;padding:0;display:flex;align-items:center;justify-content:center;color:#647d9f;background:transparent;border:0;border-radius:50%;transform:translateY(-50%);cursor:pointer;transition:color .2s,background .2s}
    .pw-toggle:hover{color:var(--blue-900);background:rgba(2,132,199,.08)}.pw-toggle:focus-visible{outline:2px solid var(--blue-500);outline-offset:1px}
    .pw-toggle svg{width:22px;height:22px}.pw-toggle .eye-open{display:none}.pw-toggle .eye-closed{display:block}
    .pw-toggle[aria-pressed="true"] .eye-open{display:block}.pw-toggle[aria-pressed="true"] .eye-closed{display:none}
    .pw-tip{position:absolute;top:calc(100% + 8px);left:0;z-index:5;max-width:min(100%,calc(100vw - 48px));display:flex;align-items:center;gap:8px;padding:8px 12px;color:#b3261e;background:#fff;border:1px solid #f3b4b0;border-radius:10px;box-shadow:0 8px 24px rgba(0,46,74,.18);font-size:.85rem;font-weight:700;line-height:1;white-space:normal;pointer-events:none;opacity:0;visibility:hidden;transform:translateY(-4px);transition:opacity .2s ease,transform .2s ease,visibility 0s .2s}
    .pw-tip.show{opacity:1;visibility:visible;transform:translateY(0);transition-delay:0s}
    .pw-tip::before{position:absolute;top:-6px;left:20px;width:10px;height:10px;content:"";background:#fff;border-top:1px solid #f3b4b0;border-left:1px solid #f3b4b0;transform:rotate(45deg)}
    .pw-tip svg{width:16px;height:16px;flex:none}
    .pw-requirements{color:var(--muted);font-size:.72rem;font-weight:500;line-height:1.4}
    .form-grid input.invalid{border-color:#d93025;box-shadow:0 0 0 3px rgba(217,48,37,.12)}

    /* ---------- Table: aligned columns, grid lines, alternating colors ---------- */
    .table-wrap{width:100%;min-width:0;overflow-x:auto;overflow-y:hidden;border:1px solid var(--grid-line);border-radius:12px;background:#fff}
    .records-table{width:100%;min-width:820px;table-layout:fixed;border-collapse:separate;border-spacing:0;text-align:left}
    .records-table th,.records-table td{padding:12px 14px;overflow:hidden;border-right:1px solid var(--grid-line);border-bottom:1px solid var(--grid-line);text-overflow:ellipsis;white-space:nowrap;vertical-align:middle}
    .records-table th:last-child,.records-table td:last-child{border-right:0}
    .records-table thead th{position:sticky;top:0;z-index:1;color:var(--blue-900);background:linear-gradient(180deg,#e4f1fb,#cfe5f5);border-bottom:2px solid var(--grid-strong);border-right-color:#b5d2e7;font-size:.77rem;font-weight:700;letter-spacing:.02em;text-transform:uppercase}
    .records-table tbody td{color:#244661;font-size:.83rem;line-height:1.35;background:#fff}
    .records-table tbody tr.alt td{background:#f1f7fc}
    .records-table tbody tr:hover td{background:#e1effa}
    .records-table tbody tr:last-child td{border-bottom:0}
    .records-table tr[hidden]{display:none}
    .records-table .col-center{text-align:center}
    .records-table .col-name{font-weight:700;color:var(--blue-900)}
    .records-table tbody tr.empty-row td{padding:0;background:#fff;border-right:0;border-bottom:0}
    .empty-state-box{min-height:150px;padding:16px;display:flex;align-items:center;justify-content:center;flex-direction:column;gap:6px;color:var(--muted);text-align:center;white-space:normal}.empty-state-box span{font-size:.92rem;font-weight:700;color:#4d6f8a}.empty-state-box small{font-size:.76rem;color:#7b97ad}

    .status,.role-pill{padding:5px 11px;display:inline-flex;align-items:center;border-radius:999px;font-size:.72rem;font-weight:700;line-height:1.2;white-space:nowrap}
    .status{color:#225d40;background:#e3f5e9}.status.active{color:#225d40;background:#e3f5e9}.status.inactive{color:#8c3232;background:#fdeaea}
    .role-pill{color:#155c86;background:#e2f2fc}.role-pill.admin{color:#fff;background:#015b8c}.role-pill.staff{color:#155c86;background:#e2f2fc}.role-pill.vet{color:#0b6b57;background:#e0f5f0}.role-pill.client{color:#4a5a68;background:#edf0f3}
    .inline-form{display:inline-flex}
    @media(max-width:1050px){.app-shell{grid-template-columns:178px minmax(0,1fr)}.brand-logo{width:82px;height:82px}}
    @media(max-width:760px){.app-shell{grid-template-columns:68px minmax(0,1fr)}.sidebar{padding:12px 6px}.brand-lockup{margin:3px 0 24px}.brand-logo{width:48px;height:48px}.brand-copy,.nav-item span{display:none}.nav-item{min-height:45px;padding:10px;grid-template-columns:1fr;justify-items:center}.nav-item svg{width:24px;height:24px}.main-area{grid-template-rows:68px minmax(0,1fr)}.topbar{padding:8px 12px;gap:8px}.topbar-title h1{font-size:1.12rem}.topbar-title p{font-size:.76rem}.profile-area{gap:7px}.profile-divider,.profile-copy,.profile-chevron{display:none}.profile-avatar{width:36px;height:36px}.profile-avatar svg{width:22px;height:22px}.page-content{padding:12px 11px 18px}.form-grid{grid-template-columns:minmax(0,1fr)}.form-grid .wide{grid-column:1}}
    @media(max-width:480px){.topbar-title h1{font-size:1rem}.topbar-title p{font-size:.68rem}.notification{width:30px}.notification svg{width:24px;height:24px}.panel-header{padding:8px 10px}.panel-header h2,.panel-title h2{font-size:.88rem}.panel-body{padding:11px}.notification-panel{right:-41px}}
    .notification-empty.error{color:#8c3232}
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
    @media(max-width:760px){body.admin-dashboard .page-content{padding:14px}body.admin-dashboard .panel-header{padding:11px 14px}body.admin-dashboard .panel-body{padding:16px}body.admin-dashboard .toolbar{padding:12px}}
    @media(max-width:480px){body.admin-dashboard .page-content{padding:12px}body.admin-dashboard .stat-grid{gap:10px}}
  </style>
</head>
<body class="admin-dashboard role-app">
  <div class="app-shell">
    <aside class="sidebar">
      <a class="brand-lockup" href="dashboard.php"><img class="brand-logo" src="../assets/images/Animal%20Clinic%20Heart%20Emblem%20Transparent.png" alt="Animal Clinic"><span class="brand-copy">Animal Clinic<span>Management System</span></span></a>
      <nav class="side-nav" aria-label="Admin navigation">
        <a class="nav-item" href="dashboard.php"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 10.8 12 3l9 7.8v9a1.2 1.2 0 0 1-1.2 1.2h-5.3v-6.2h-5V21H4.2A1.2 1.2 0 0 1 3 19.8z"/></svg><span>Dashboard</span></a>
        <a class="nav-item active" href="manage_users.php" aria-current="page"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 20v-1.6a3.4 3.4 0 0 0-3.4-3.4H5.4A3.4 3.4 0 0 0 2 18.4V20m7.5-9a4 4 0 1 0 0-8 4 4 0 0 0 0 8zm12.5 9v-1.6a3.4 3.4 0 0 0-2.6-3.3M16.2 3.1a4 4 0 0 1 0 7.7"/></svg><span>Manage Users</span></a>
        <a class="nav-item" href="appointments.php"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 10h18M7 14h3m-3 3h3m4-3h3"/></svg><span>Appointments</span></a>
        <a class="nav-item" href="schedule_requests.php"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 10h18"/><circle cx="16" cy="16" r="3"/><path d="M16 14.5V16l1 1"/></svg><span>Vet Schedules</span></a>
        <a class="nav-item" href="groomer_schedule_requests.php"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m14 6 4 4M4 20l8.5-8.5M7 17l-3-3m13-3 3-3a2.1 2.1 0 0 0-3-3l-3 3m-6 6 3 3"/><circle cx="6" cy="6" r="2"/><circle cx="18" cy="18" r="2"/></svg><span>Groomer Schedules</span></a>
        <a class="nav-item" href="inventory.php"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 2 9 5-9 5-9-5zm-9 9 9 5 9-5m-18 5 9 5 9-5M12 12v9"/></svg><span>Inventory</span></a>
        <a class="nav-item" href="admin_reports.php"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20V11h4v9zm6 0V5h4v15zm6 0V8h4v12z"/></svg><span>Reports</span></a>
        <a class="nav-item" href="admin_settings.php"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 8.5a3.5 3.5 0 1 0 0 7 3.5 3.5 0 0 0 0-7z"/><path d="m19.4 15 .1.1 1.1 1.7-1.8 3.1-2-.5a8 8 0 0 1-1.5.9l-.4 2h-3.6l-.4-2a8 8 0 0 1-1.5-.9l-2 .5-1.8-3.1 1.1-1.7a7 7 0 0 1 0-1.8l-1.1-1.7 1.8-3.1 2 .5a8 8 0 0 1 1.5-.9l.4-2h3.6l.4 2a8 8 0 0 1 1.5.9l2-.5 1.8 3.1-1.1 1.7a7 7 0 0 1-.1 1.8z"/></svg><span>Settings</span></a>
        <a class="nav-item logout-link" href="../logout.php?session_context=admin"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 17l5-5-5-5m5 5H3m9-9h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7"/></svg><span>Logout</span></a>
      </nav>
    </aside>
    <div class="main-area">
      <header class="topbar"><div class="topbar-title"><div><h1><?= e($pageTitle) ?></h1><p>Manage staff and veterinarian accounts</p></div></div>
        <div class="profile-area"><details class="notification-menu" id="notification-menu"><summary class="notification" id="notification-summary" aria-label="Open clinic notifications" title="Clinic notifications"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9m-8 12h4"/></svg><?php if ($notifications['count'] > 0): ?><span class="notification-count"><?= e($notificationBadge) ?></span><?php endif; ?></summary>
          <div class="notification-panel"><h2>Clinic notifications</h2><div id="notification-items" aria-live="polite"><?php if ($notifications['error']): ?><p class="notification-empty error" role="alert"><?= e($notifications['error']) ?></p><?php elseif ($notifications['items']): ?><?php foreach ($notifications['items'] as $item): ?><a class="notification-item" href="<?= e($item['href']) ?>"><span class="notification-dot <?= e($item['kind']) ?>" aria-hidden="true"></span><span class="notification-copy"><strong><?= e($item['label']) ?></strong><small><?= e($item['detail']) ?></small></span><?php if ($item['count'] > 0): ?><span class="notification-item-count"><?= number_format($item['count']) ?></span><?php endif; ?></a><?php endforeach; ?><?php else: ?><p class="notification-empty">No notifications right now.</p><?php endif; ?></div></div>
        </details><span class="profile-divider" aria-hidden="true"></span><a class="profile-display" href="admin_settings.php" aria-label="Admin profile settings"><span class="profile-avatar" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg></span><span class="profile-copy"><span class="profile-name"><?= e($_SESSION['full_name'] ?? 'Admin') ?></span></span></a></div>
      </header>
      <main class="page-content">
        <section class="manage-users-shell" aria-label="Manage user accounts">
        <?php if ($error): ?><div class="notice error" role="alert"><?= e($error) ?></div><?php endif; ?>
        <?php if (is_array($resetCredentials) || is_array($passwordRequestFlash)): ?>
          <div id="password-recovery-feedback">
            <?php if (is_array($resetCredentials)): ?>
              <div class="notice success" role="status">
                Temporary password for <strong><?= e((string) ($resetCredentials['email'] ?? 'the account')) ?></strong>:
                <code><?= e((string) ($resetCredentials['password'] ?? '')) ?></code>
                Share it privately. It is shown only once, and the user must choose a new password at next login.
              </div>
            <?php endif; ?>
            <?php if (is_array($passwordRequestFlash)): ?>
              <div class="notice <?= ($passwordRequestFlash['type'] ?? '') === 'error' ? 'error' : 'success' ?>" role="<?= ($passwordRequestFlash['type'] ?? '') === 'error' ? 'alert' : 'status' ?>">
                <?= e((string) ($passwordRequestFlash['message'] ?? 'Password recovery request updated.')) ?>
              </div>
            <?php endif; ?>
          </div>
        <?php endif; ?>
        <?php if ($listError): ?><div class="notice error" role="alert"><?= e($listError) ?></div><?php endif; ?>
        <?php if ($passwordRequestsError !== ''): ?><div class="notice error" role="alert"><?= e($passwordRequestsError) ?></div><?php endif; ?>

          <nav class="manage-user-tabs" role="tablist" aria-label="Manage user sections">
            <button type="button" class="manage-user-tab<?= $activeSection === 'create' ? ' active' : '' ?>" id="tab-create" role="tab" aria-selected="<?= $activeSection === 'create' ? 'true' : 'false' ?>" aria-controls="section-create" data-section="create" data-title="Create Staff or Veterinarian account" data-meta="All fields are required" aria-label="Create Staff or Veterinarian Account">Create Account</button>
            <button type="button" class="manage-user-tab<?= $activeSection === 'capacity' ? ' active' : '' ?>" id="tab-capacity" role="tab" aria-selected="<?= $activeSection === 'capacity' ? 'true' : 'false' ?>" aria-controls="section-capacity" data-section="capacity" data-title="Veterinarian daily booking capacity" data-meta="Confirmed appointments only" aria-label="Veterinarian Daily Booking Capacity">Vet Daily Capacity</button>
            <button type="button" class="manage-user-tab<?= $activeSection === 'recovery' ? ' active' : '' ?>" id="tab-recovery" role="tab" aria-selected="<?= $activeSection === 'recovery' ? 'true' : 'false' ?>" aria-controls="password-recovery-requests" data-section="recovery" data-title="Password recovery requests" data-meta="<?= e(number_format(count($passwordRequests))) ?> pending" aria-label="Password Recovery Requests">Password Recovery</button>
            <button type="button" class="manage-user-tab<?= $activeSection === 'accounts' ? ' active' : '' ?>" id="tab-accounts" role="tab" aria-selected="<?= $activeSection === 'accounts' ? 'true' : 'false' ?>" aria-controls="section-accounts" data-section="accounts" data-title="Registered accounts" data-meta="<?= e(number_format(count($users))) ?> shown" aria-label="Registered Accounts">Registered Accounts</button>
          </nav>
          <div class="manage-section-header" data-success-message="<?= e($success) ?>">
            <h2 id="manage-section-title"><?= e($manageSectionTitle) ?></h2>
            <span class="manage-section-meta" id="manage-section-meta" role="status" aria-live="polite"><?= e($manageSectionMeta) ?></span>
          </div>
          <div class="manage-section-body">
          <section class="manage-section" id="section-create" role="tabpanel" aria-labelledby="tab-create"<?= $activeSection !== 'create' ? ' hidden' : '' ?>>
            <div class="manage-section-content">
            <form method="post" class="form-grid" id="create-user-form" novalidate>
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="create_user">
              <label>Full name<input type="text" name="full_name" required maxlength="100" autocomplete="name"></label>
              <label>Email address<input type="email" name="email" required maxlength="254" autocomplete="email"></label>
              <label>Password
                <span class="pw-wrap">
                  <input type="password" id="password" name="password" required minlength="7" maxlength="14" autocomplete="new-password" aria-describedby="password-requirements"<?= $passwordWeak ? ' class="invalid"' : '' ?>>
                  <button type="button" class="pw-toggle" aria-label="Show password" aria-pressed="false">
                    <svg class="eye-open" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                      <path d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5ZM12 17c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5Zm0-8c-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3-1.34-3-3-3Z"/>
                    </svg>
                    <svg class="eye-closed" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                      <path d="M12 7c2.76 0 5 2.24 5 5 0 .65-.13 1.26-.36 1.83l2.92 2.92c1.51-1.26 2.7-2.89 3.44-4.75-1.73-4.39-6-7.5-11-7.5-1.4 0-2.74.25-3.98.7l2.16 2.16C10.74 7.13 11.35 7 12 7ZM2 4.27l2.28 2.28.46.46C3.08 8.3 1.78 10.02 1 12c1.73 4.39 6 7.5 11 7.5 1.55 0 3.03-.3 4.38-.84l.42.42L19.73 22 21 20.73 3.27 3 2 4.27ZM7.53 9.8l1.55 1.55c-.05.21-.08.43-.08.65 0 1.66 1.34 3 3 3 .22 0 .44-.03.65-.08l1.55 1.55c-.67.33-1.41.53-2.2.53-2.76 0-5-2.24-5-5 0-.79.2-1.53.53-2.2Zm4.31-.78 3.15 3.15.02-.16c0-1.66-1.34-3-3-3l-.17.01Z"/>
                    </svg>
                  </button>
                  <span class="pw-tip<?= $passwordWeak ? ' show' : '' ?>" id="pwTip" role="alert">
                    <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20Zm1 15h-2v-2h2v2Zm0-4h-2V7h2v6Z"/></svg>
                    <span><?= e(password_policy_description()) ?></span>
                  </span>
                </span>
                <span class="pw-requirements" id="password-requirements"><?= e(password_policy_description()) ?></span>
              </label>
              <label>Account type<select name="role" id="account-role" required><option value="staff">Staff</option><option value="vet">Veterinarian</option></select></label>
              <label class="vet-only" hidden>Veterinarian license number<input type="text" name="license_number" id="license-number" maxlength="20"></label>
              <label class="vet-only" hidden>Contact number<input type="text" name="contact_number" id="contact-number" maxlength="20" autocomplete="tel"></label>
              <label class="staff-only">Staff position
                <select name="staff_role" id="staff-position" required>
                  <option value="Clinic Staff">Clinic Staff</option>
                  <option value="Groomer">Groomer</option>
                  <option value="Receptionist">Receptionist</option>
                  <option value="Veterinary Assistant">Veterinary Assistant</option>
                  <option value="Other">Other (specify)</option>
                </select>
              </label>
              <label class="wide staff-only" id="other-staff-position-field" hidden>Other staff position
                <input type="text" name="staff_role_other" id="other-staff-position" maxlength="50" placeholder="Enter position">
              </label>
              <div class="create-account-action"><button class="button" type="submit">Create account</button></div>
            </form>
            </div>
          </section>

          <section class="manage-section" id="section-capacity" role="tabpanel" aria-labelledby="tab-capacity"<?= $activeSection !== 'capacity' ? ' hidden' : '' ?>>
            <div class="manage-section-content manage-table-content">
            <div class="table-wrap data-table-card manage-table-scroll vet-capacity-wrap" role="region" aria-label="Veterinarian daily booking capacity table" tabindex="0">
              <table class="records-table vet-capacity-table">
                <colgroup><col style="width:62%"><col style="width:38%"></colgroup>
                <thead><tr><th>Veterinarian</th><th>Daily limit</th></tr></thead>
                <tbody>
                  <?php foreach ($veterinarians as $index => $veterinarian): ?>
                    <tr<?= $index % 2 === 1 ? ' class="alt"' : '' ?>>
                      <td class="capacity-vet-name" data-label="Veterinarian"><?= e($veterinarian['full_name']) ?></td>
                      <td data-label="Daily limit">
                        <div class="capacity-limit-view">
                          <span><strong><?= (int) $veterinarian['max_appointments_per_day'] ?></strong> appointments / day</span>
                          <button class="button secondary capacity-edit" type="button" data-capacity-edit aria-expanded="false" aria-controls="capacity-form-<?= (int) $veterinarian['vet_id'] ?>">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m14 5 5 5M4 20l4.5-1 10-10a2.1 2.1 0 0 0-3-3l-10 10L4 20Z"/></svg>
                            Edit
                          </button>
                        </div>
                        <form method="post" class="capacity-form" id="capacity-form-<?= (int) $veterinarian['vet_id'] ?>" hidden>
                          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                          <input type="hidden" name="action" value="set_vet_capacity">
                          <input type="hidden" name="vet_id" value="<?= (int) $veterinarian['vet_id'] ?>">
                          <label class="sr-only" for="capacity-<?= (int) $veterinarian['vet_id'] ?>">Maximum confirmed appointments per day</label>
                          <input id="capacity-<?= (int) $veterinarian['vet_id'] ?>" type="number" name="max_appointments_per_day" min="1" max="100" step="1" value="<?= (int) $veterinarian['max_appointments_per_day'] ?>" required>
                          <button class="button small" type="submit">Save limit</button>
                          <button class="button small secondary" type="button" data-capacity-cancel>Cancel</button>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                  <?php if (!$veterinarians): ?>
                    <tr class="empty-row"><td colspan="2"><div class="empty-state-box"><span>No records yet</span><small>Veterinarian capacity records will appear here.</small></div></td></tr>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
            </div>
          </section>

          <section class="manage-section" id="password-recovery-requests" role="tabpanel" aria-labelledby="tab-recovery"<?= $activeSection !== 'recovery' ? ' hidden' : '' ?>>
            <div class="manage-section-content manage-table-content">
            <div class="table-wrap data-table-card manage-table-scroll password-request-wrap" role="region" aria-label="Password recovery requests table" tabindex="0">
              <table class="records-table password-requests-table">
                <colgroup><col style="width:19%"><col style="width:22%"><col style="width:9%"><col style="width:20%"><col style="width:30%"></colgroup>
                <thead><tr><th>Registered email</th><th>Matched account</th><th class="col-center">Status</th><th class="col-center">Submitted</th><th class="col-center">Review</th></tr></thead>
                <tbody>
                  <?php foreach ($passwordRequests as $index => $request):
                      $requestHasAccount = !empty($request['user_id']);
                      $requestIsSelf = $requestHasAccount && (int) $request['user_id'] === (int) $_SESSION['user_id'];
                      $requestAccountStatus = !$requestHasAccount
                          ? 'Unmatched'
                          : ($request['account_archived_at'] !== null ? 'Archived' : (string) $request['account_status']);
                      $canApproveRequest = $requestHasAccount
                          && $request['account_status'] === 'active'
                          && $request['account_archived_at'] === null
                          && !$requestIsSelf
                          && $request['verification_result'] === 'Verified';
                      $requestName = (string) ($request['account_name'] ?? 'No matched account');
                      $requestRole = (string) ($request['account_role'] ?? 'Unknown');
                      $requestEmail = (string) $request['request_email'];
                      $verificationContact = trim((string) ($request['verification_contact'] ?? ''));
                  ?>
                    <tr<?= $index % 2 === 1 ? ' class="alt"' : '' ?>>
                      <td data-label="Registered email"><?= e($requestEmail) ?></td>
                      <td data-label="Matched account">
                        <?= $requestHasAccount
                            ? e($requestName) . ' (' . e($roleLabel($requestRole)) . ')'
                            : 'No matching account' ?>
                      </td>
                      <td class="col-center" data-label="Status">
                        <?php if ($requestHasAccount): ?>
                          <span class="status <?= $request['account_archived_at'] !== null ? 'inactive' : e((string) $request['account_status']) ?>"><?= e($requestAccountStatus === 'Archived' ? 'Archived' : ucfirst((string) $request['account_status'])) ?></span>
                        <?php else: ?>
                          <span class="status inactive">Unmatched</span>
                        <?php endif; ?>
                      </td>
                      <td class="col-center recovery-submitted" data-label="Submitted"><?= e(date('M j, Y g:i A', strtotime((string) $request['submitted_at']))) ?></td>
                      <td data-label="Review">
                        <div class="password-request-actions">
                          <button class="button request-action request-review" type="button"
                            data-review-request
                            data-request-id="<?= (int) $request['request_id'] ?>"
                            data-request-email="<?= e($requestEmail) ?>"
                            data-request-status="<?= e((string) $request['request_status']) ?>"
                            data-submitted-at="<?= e(date('M j, Y g:i A', strtotime((string) $request['submitted_at']))) ?>"
                            data-account-name="<?= e($requestName) ?>"
                            data-account-email="<?= e((string) ($request['account_email'] ?? '')) ?>"
                            data-account-role="<?= e($requestHasAccount ? $roleLabel($requestRole) : 'No matching account') ?>"
                            data-account-status="<?= e($requestAccountStatus) ?>"
                            data-account-created="<?= e(!empty($request['account_created_at']) ? date('M j, Y', strtotime((string) $request['account_created_at'])) : 'Not available') ?>"
                            data-verification-contact="<?= e($verificationContact !== '' ? $verificationContact : 'No registered contact on file') ?>"
                            data-verification-method="<?= e((string) ($request['verification_method'] ?? '')) ?>"
                            data-verification-result="<?= e((string) $request['verification_result']) ?>"
                            data-verification-details="<?= e((string) ($request['verification_notes'] ?? '')) ?>"
                            <?= $requestIsSelf ? 'disabled title="A different administrator must review this request."' : '' ?>>Review</button>
                          <button class="button request-action request-approve" type="button"
                            data-approve-request
                            data-request-id="<?= (int) $request['request_id'] ?>"
                            data-request-email="<?= e($requestEmail) ?>"
                            data-account-name="<?= e($requestName) ?>"
                            <?= !$canApproveRequest ? 'disabled title="' . ($requestIsSelf ? 'A different administrator must review this request.' : (!$requestHasAccount ? 'No matching account.' : ($request['account_archived_at'] !== null ? 'Archived accounts cannot receive password resets.' : ($request['account_status'] !== 'active' ? 'The account must be active.' : 'Verify identity before approval.')))) . '"' : '' ?>>Approve</button>
                          <button class="button request-action request-reject" type="button"
                            data-reject-request
                            data-request-id="<?= (int) $request['request_id'] ?>"
                            data-request-email="<?= e($requestEmail) ?>"
                            data-account-name="<?= e($requestName) ?>"
                            <?= $requestIsSelf ? 'disabled title="A different administrator must review this request."' : '' ?>>Reject</button>
                        </div>
                        <?php if (!$requestIsSelf && !$requestHasAccount): ?><span class="request-review-note">No matching account; rejection only.</span><?php endif; ?>
                        <?php if (!$requestIsSelf && $requestHasAccount && $request['account_archived_at'] !== null): ?><span class="request-review-note">Archived accounts cannot receive password resets.</span><?php endif; ?>
                        <?php if (!$requestIsSelf && $requestHasAccount && $request['account_archived_at'] === null && $request['account_status'] !== 'active'): ?><span class="request-review-note">Activate the account before approval.</span><?php endif; ?>
                        <?php if (!$requestIsSelf && $requestHasAccount && $request['account_archived_at'] === null && $request['account_status'] === 'active' && $request['verification_result'] !== 'Verified'): ?><span class="request-review-note">Verification required before approval.</span><?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                  <?php if (!$passwordRequests): ?>
                    <tr class="empty-row"><td colspan="5"><div class="empty-state-box recovery-empty-state" role="status"><span>No pending requests</span><small>New password recovery requests will appear here.</small></div></td></tr>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
            </div>
          </section>

        <dialog class="workflow-dialog" id="recovery-review-dialog" aria-labelledby="recovery-review-title">
          <form method="post" action="password_requests.php" id="recovery-verify-form">
            <div class="workflow-dialog-header">
              <div><h2 id="recovery-review-title">Review and verify identity</h2><p>Email address alone is not sufficient proof of identity.</p></div>
              <button class="dialog-close" type="button" data-close-dialog aria-label="Close dialog">&times;</button>
            </div>
            <div class="workflow-dialog-body">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="action" value="verify">
              <input type="hidden" name="request_id" id="verify-request-id">
              <dl class="request-details">
                <div><dt>Registered full name</dt><dd data-review-detail="account-name"></dd></div>
                <div><dt>Requested email</dt><dd data-review-detail="request-email"></dd></div>
                <div><dt>Account email</dt><dd data-review-detail="account-email"></dd></div>
                <div><dt>Account type / role</dt><dd data-review-detail="account-role"></dd></div>
                <div><dt>Account status</dt><dd data-review-detail="account-status"></dd></div>
                <div><dt>Account created</dt><dd data-review-detail="account-created"></dd></div>
                <div><dt>Request submitted</dt><dd data-review-detail="submitted-at"></dd></div>
                <div><dt>Request status</dt><dd data-review-detail="request-status"></dd></div>
                <div class="wide-detail"><dt>Registered contact information</dt><dd data-review-detail="verification-contact"></dd></div>
              </dl>
              <section class="verification-section" aria-labelledby="verification-section-title">
                <h3 id="verification-section-title">Identity verification</h3>
                <label>Verification method
                  <select name="verification_method" id="verification-method" required>
                    <option value="">Choose a method</option>
                    <option value="in_person">In-person identity verification</option>
                    <option value="registered_contact">Previously registered contact information</option>
                    <option value="other">Other: Please specify</option>
                  </select>
                </label>
                <label id="verification-method-details-label" hidden>Other verification method (please specify)
                  <input type="text" name="verification_method_details" id="verification-method-details" minlength="3" maxlength="1000" autocomplete="off" placeholder="Specify the verification method">
                </label>
                <label>Verification result
                  <select name="verification_result" id="verification-result" required>
                    <option value="Not verified">Not verified</option>
                    <option value="Verified">Verified</option>
                  </select>
                </label>
              </section>
            </div>
            <div class="workflow-dialog-actions">
              <button class="button secondary" type="button" data-close-dialog>Cancel</button>
              <button class="button" type="submit">Save verification</button>
            </div>
          </form>
        </dialog>

        <dialog class="workflow-dialog" id="recovery-approve-dialog" aria-labelledby="recovery-approve-title">
          <form method="post" action="password_requests.php" id="recovery-approve-form">
            <div class="workflow-dialog-header">
              <div><h2 id="recovery-approve-title">Approve and issue temporary password</h2><p id="approval-account-summary"></p></div>
              <button class="dialog-close" type="button" data-close-dialog aria-label="Close dialog">&times;</button>
            </div>
            <div class="workflow-dialog-body">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="action" value="approve">
              <input type="hidden" name="request_id" id="approve-request-id">
              <div class="approval-notice">Identity verification must already be saved. Share the temporary password privately; it will be displayed once and the user must change it at next login.</div>
              <label>Temporary password
                <div class="password-generate-row">
                  <input type="password" name="temporary_password" id="temporary-password" required minlength="7" maxlength="14" autocomplete="new-password">
                  <button class="button secondary" type="button" id="generate-temporary-password">Generate</button>
                </div>
              </label>
              <label>Confirm temporary password
                <input type="password" name="confirm_password" id="confirm-temporary-password" required minlength="7" maxlength="14" autocomplete="new-password">
              </label>
              <p class="password-policy"><?= e(password_policy_description()) ?></p>
              <p class="password-generator-error" id="password-generator-error" role="alert" hidden></p>
            </div>
            <div class="workflow-dialog-actions">
              <button class="button secondary" type="button" data-close-dialog>Cancel</button>
              <button class="button request-approve" type="submit">Approve</button>
            </div>
          </form>
        </dialog>

        <dialog class="workflow-dialog" id="recovery-reject-dialog" aria-labelledby="recovery-reject-title">
          <form method="post" action="password_requests.php" id="recovery-reject-form">
            <div class="workflow-dialog-header">
              <div><h2 id="recovery-reject-title">Reject recovery request</h2><p id="rejection-account-summary"></p></div>
              <button class="dialog-close" type="button" data-close-dialog aria-label="Close dialog">&times;</button>
            </div>
            <div class="workflow-dialog-body">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="action" value="reject">
              <input type="hidden" name="request_id" id="reject-request-id">
              <label>Reason for rejection
                <textarea name="rejection_reason" required minlength="8" maxlength="500" rows="4" placeholder="Record why this request cannot be approved."></textarea>
              </label>
            </div>
            <div class="workflow-dialog-actions">
              <button class="button secondary" type="button" data-close-dialog>Cancel</button>
              <button class="button request-reject" type="submit">Reject</button>
            </div>
          </form>
        </dialog>

          <section class="manage-section" id="section-accounts" role="tabpanel" aria-labelledby="tab-accounts"<?= $activeSection !== 'accounts' ? ' hidden' : '' ?>>
            <div class="manage-section-content manage-table-content accounts-table-content">
            <div class="toolbar accounts-filter-row">
              <label>Search by name or email<input type="search" id="user-search" placeholder="Start typing a name or email…" maxlength="150" autocomplete="off"></label>
              <label class="role-filter">Filter by role<select id="role-filter"><option value="">All roles</option><?php foreach ($filterRoles as $role): ?><option value="<?= e($role) ?>"><?= e($roleLabel($role)) ?></option><?php endforeach; ?></select></label>
              <button class="button secondary" type="button" id="user-clear">Clear</button>
            </div>
            <div class="table-wrap data-table-card manage-table-scroll users-table-wrap" role="region" aria-label="Registered accounts table" tabindex="0">
              <table class="records-table users-table">
                <colgroup><col style="width:18%"><col style="width:24%"><col style="width:14%"><col style="width:13%"><col style="width:15%"><col style="width:16%"></colgroup>
                <thead><tr><th>Name</th><th>Email</th><th class="col-center">Role</th><th class="col-center">Status</th><th class="col-center">Created</th><th class="col-center">Action</th></tr></thead>
                <tbody id="users-body">
                  <?php foreach ($users as $user):
                      $isSelf = (int) $user['user_id'] === (int) $_SESSION['user_id'];
                      $nextStatus = $user['status'] === 'active' ? 'inactive' : 'active';
                      $searchText = mb_strtolower($user['full_name'] . ' ' . $user['email']);
                  ?>
                    <tr class="user-row" data-search="<?= e($searchText) ?>" data-role="<?= e($user['role']) ?>">
                      <td class="col-name" title="<?= e($user['full_name']) ?>" data-label="Name"><?= e($user['full_name']) ?><?= $isSelf ? ' <span class="muted">(you)</span>' : '' ?></td>
                      <td title="<?= e($user['email']) ?>" data-label="Email"><?= e($user['email']) ?></td>
                      <td class="col-center" data-label="Role"><span class="role-pill <?= e($user['role']) ?>"><?= e($roleLabel($user['role'])) ?></span></td>
                      <td class="col-center" data-label="Status">
                        <span class="status <?= e($user['status']) ?>"><?= e(ucfirst($user['status'])) ?></span>
                        <?php if (!empty($user['must_change_password'])): ?><span class="password-change-status">Password change required</span><?php endif; ?>
                      </td>
                      <td class="col-center" data-label="Created"><?= e(date('M j, Y', strtotime($user['created_at']))) ?></td>
                      <td class="col-center" data-label="Action">
                        <div class="account-actions">
                          <form method="post" class="inline-form">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="set_status"><input type="hidden" name="user_id" value="<?= (int) $user['user_id'] ?>"><input type="hidden" name="status" value="<?= e($nextStatus) ?>">
                            <button class="button small <?= $nextStatus === 'inactive' ? 'danger' : 'secondary' ?>" type="submit"<?= $isSelf && $nextStatus === 'inactive' ? ' disabled' : '' ?>><?= $nextStatus === 'active' ? 'Activate' : 'Deactivate' ?></button>
                          </form>
                          <?php if ($user['role'] === 'staff' && !empty($user['staff_id']) && !empty($user['has_pending_schedule_or_leave_request'])): ?>
                            <?php $nextPermission = empty($user['can_manage_vet_schedules']) ? 1 : 0; ?>
                            <form method="post" class="inline-form">
                              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                              <input type="hidden" name="action" value="set_schedule_permission">
                              <input type="hidden" name="user_id" value="<?= (int) $user['user_id'] ?>">
                              <input type="hidden" name="can_manage_vet_schedules" value="<?= $nextPermission ?>">
                              <button class="button small secondary" type="submit"><?= $nextPermission ? 'Grant schedule access' : 'Revoke schedule access' ?></button>
                            </form>
                            <?php if (!empty($user['has_groomer_profile']) && $user['staff_position'] !== 'Groomer'): ?>
                              <?php $nextGroomerPermission = empty($user['can_manage_groomer_schedules']) ? 1 : 0; ?>
                              <form method="post" class="inline-form">
                                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="set_groomer_schedule_permission">
                                <input type="hidden" name="user_id" value="<?= (int) $user['user_id'] ?>">
                                <input type="hidden" name="can_manage_groomer_schedules" value="<?= $nextGroomerPermission ?>">
                                <button class="button small secondary" type="submit"><?= $nextGroomerPermission ? 'Grant grooming access' : 'Revoke grooming access' ?></button>
                              </form>
                            <?php endif; ?>
                          <?php endif; ?>
                        </div>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                  <tr class="empty-row" id="users-empty"<?= $users ? ' hidden' : '' ?>>
                    <td colspan="6"><div class="empty-state-box"><span id="users-empty-title"><?= $users ? 'No matching accounts' : 'No records yet' ?></span><small id="users-empty-note"><?= $users ? 'Try a different name, email or role.' : 'No accounts have been created yet.' ?></small></div></td>
                  </tr>
                </tbody>
              </table>
            </div>
            </div>
          </section>
          </div>
        </section>
      </main>
    </div>
  </div>
  <script>
    (() => {
      const tabs = Array.from(document.querySelectorAll('.manage-user-tab'));
      const sections = tabs.map((tab) => document.getElementById(tab.getAttribute('aria-controls')));
      const title = document.getElementById('manage-section-title');
      const meta = document.getElementById('manage-section-meta');
      const sectionHeader = document.querySelector('.manage-section-header');
      const body = document.querySelector('.manage-section-body');

      function activateTab(tab, moveFocus) {
        tabs.forEach((item, index) => {
          const active = item === tab;
          item.classList.toggle('active', active);
          item.setAttribute('aria-selected', String(active));
          item.tabIndex = active ? 0 : -1;
          sections[index].hidden = !active;
        });
        title.textContent = tab.dataset.title;
        meta.classList.remove('is-success');
        meta.removeAttribute('title');
        meta.textContent = tab.dataset.section === 'accounts'
          ? document.querySelectorAll('#users-body tr.user-row:not([hidden])').length.toLocaleString() + ' shown'
          : tab.dataset.meta;
        body.scrollTop = 0;
        body.scrollLeft = 0;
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

      const hashSection = window.location.hash === '#section-accounts'
        ? 'accounts'
        : window.location.hash === '#section-capacity'
          ? 'capacity'
          : ['#password-recovery-requests', '#password-recovery-feedback'].includes(window.location.hash)
            ? 'recovery'
            : '';
      const hashTab = tabs.find((tab) => tab.dataset.section === hashSection);
      activateTab(hashTab || tabs.find((tab) => tab.classList.contains('active')) || tabs[0], false);
      const successMessage = sectionHeader.dataset.successMessage;
      if (successMessage) {
        meta.textContent = successMessage;
        meta.title = successMessage;
        meta.classList.add('is-success');
        window.setTimeout(() => {
          if (!meta.classList.contains('is-success')) return;
          const activeTab = tabs.find((tab) => tab.getAttribute('aria-selected') === 'true');
          meta.classList.remove('is-success');
          meta.removeAttribute('title');
          meta.textContent = activeTab.dataset.section === 'accounts'
            ? document.querySelectorAll('#users-body tr.user-row:not([hidden])').length.toLocaleString() + ' shown'
            : activeTab.dataset.meta;
        }, 5500);
      }
    })();
  </script>
  <script>
    (() => {
      document.querySelectorAll('[data-capacity-edit]').forEach((editButton) => {
        const cell = editButton.closest('td');
        const summary = cell.querySelector('.capacity-limit-view');
        const form = cell.querySelector('.capacity-form');
        const input = form.querySelector('input[type="number"]');
        const cancelButton = form.querySelector('[data-capacity-cancel]');

        editButton.addEventListener('click', () => {
          summary.hidden = true;
          form.hidden = false;
          editButton.setAttribute('aria-expanded', 'true');
          input.focus();
          input.select();
        });

        cancelButton.addEventListener('click', () => {
          input.value = input.defaultValue;
          form.hidden = true;
          summary.hidden = false;
          editButton.setAttribute('aria-expanded', 'false');
          editButton.focus();
        });
      });
    })();
  </script>
  <script>
    (() => {
      /* ---------- Live search + role filter + Clear ---------- */
      const search = document.getElementById('user-search');
      const roleFilter = document.getElementById('role-filter');
      const clearBtn = document.getElementById('user-clear');
      const rows = Array.from(document.querySelectorAll('#users-body tr.user-row'));
      const emptyRow = document.getElementById('users-empty');
      const count = document.getElementById('manage-section-meta');
      const normalize = (value) => String(value || '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, ' ')
        .trim();
      const indexedRows = rows.map((row) => ({ row, searchText: normalize(row.dataset.search) }));

      function applyFilters() {
        const query = normalize(search.value).split(/\s+/).filter(Boolean);
        const role = roleFilter.value;
        let shown = 0;

        indexedRows.forEach(({ row, searchText }) => {
          const matches = query.every((term) => searchText.includes(term)) && (!role || row.dataset.role === role);
          row.hidden = !matches;
          row.classList.toggle('alt', matches && shown % 2 === 1);  // keep alternating colors correct
          if (matches) shown++;
        });

        if (document.getElementById('tab-accounts').getAttribute('aria-selected') === 'true') {
            count.classList.remove('is-success');
            count.removeAttribute('title');
          count.textContent = shown.toLocaleString() + ' shown';
        }
        emptyRow.hidden = shown !== 0;
      }

      search.addEventListener('input', applyFilters);
      roleFilter.addEventListener('change', applyFilters);
      clearBtn.addEventListener('click', () => {
        search.value = '';
        roleFilter.value = '';
        applyFilters();
        search.focus();
      });
      applyFilters();

      /* ---------- Show only the fields that fit the account type ---------- */
      const accountRole = document.getElementById('account-role');
      const vetFields = document.querySelectorAll('.vet-only');
      const staffFields = document.querySelectorAll('.staff-only');
      const license = document.getElementById('license-number');
      const contact = document.getElementById('contact-number');
      const staffPosition = document.getElementById('staff-position');
      const otherStaffPositionField = document.getElementById('other-staff-position-field');
      const otherStaffPosition = document.getElementById('other-staff-position');

      function syncAccountFields() {
        const isVet = accountRole.value === 'vet';
        vetFields.forEach((el) => { el.hidden = !isVet; });
        staffFields.forEach((el) => { el.hidden = isVet; });
        license.required = isVet;
        contact.required = isVet;
        staffPosition.required = !isVet;
        const needsOtherPosition = !isVet && staffPosition.value === 'Other';
        otherStaffPositionField.hidden = !needsOtherPosition;
        otherStaffPosition.required = needsOtherPosition;
      }

      accountRole.addEventListener('change', syncAccountFields);
      staffPosition.addEventListener('change', syncAccountFields);
      syncAccountFields();

      /* ---------- Password requirements ---------- */
      const form = document.getElementById('create-user-form');
      const pw = document.getElementById('password');
      const tip = document.getElementById('pwTip');
      const passwordToggle = document.querySelector('.pw-toggle');

      passwordToggle.addEventListener('mousedown', (event) => event.preventDefault());
      passwordToggle.addEventListener('click', () => {
        const show = pw.type === 'password';
        const start = pw.selectionStart;
        const end = pw.selectionEnd;
        pw.type = show ? 'text' : 'password';
        passwordToggle.setAttribute('aria-pressed', String(show));
        passwordToggle.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        pw.focus({ preventScroll: true });
        try { pw.setSelectionRange(start, end); } catch (error) {}
      });

      function isStrong(p) {
        return p.length >= 7 && p.length <= 14 &&
               /[a-z]/.test(p) && /[A-Z]/.test(p) &&
               /[0-9]/.test(p) && /[^A-Za-z0-9]/.test(p);
      }

      function updatePasswordTip(showIfEmpty) {
        const weak = !isStrong(pw.value) && (pw.value !== '' || showIfEmpty);
        tip.classList.toggle('show', weak);
        pw.classList.toggle('invalid', weak);
      }

      pw.addEventListener('input', () => updatePasswordTip(false));
      pw.addEventListener('focus', () => updatePasswordTip(false));
      pw.addEventListener('blur', () => tip.classList.remove('show'));

      form.addEventListener('submit', (e) => {
        // The form is novalidate so only the popup shows for passwords; check the other required fields here.
        if (!form.checkValidity()) {
          e.preventDefault();
          form.reportValidity();
          return;
        }
        if (!isStrong(pw.value)) {
          e.preventDefault();
          updatePasswordTip(true);
          pw.focus();
        }
      });

    })();
  </script>
  <script>
    (() => {
      const reviewDialog = document.getElementById('recovery-review-dialog');
      const approveDialog = document.getElementById('recovery-approve-dialog');
      const rejectDialog = document.getElementById('recovery-reject-dialog');
      const detailNames = ['account-name', 'request-email', 'account-email', 'account-role', 'account-status', 'account-created', 'submitted-at', 'request-status', 'verification-contact'];
      const approveForm = document.getElementById('recovery-approve-form');
      const temporaryPassword = document.getElementById('temporary-password');
      const confirmTemporaryPassword = document.getElementById('confirm-temporary-password');
      const verificationMethod = document.getElementById('verification-method');
      const verificationMethodDetails = document.getElementById('verification-method-details');
      const verificationMethodDetailsLabel = document.getElementById('verification-method-details-label');

      function syncVerificationMethodDetails() {
        const needsDetails = verificationMethod.value === 'other';
        verificationMethodDetailsLabel.hidden = !needsDetails;
        verificationMethodDetails.required = needsDetails;
        if (!needsDetails) verificationMethodDetails.value = '';
      }

      function temporaryPasswordPolicyError(value) {
        const length = Array.from(value).length;
        if (length < 7) return 'Password must be at least 7 characters.';
        if (length > 14) return 'Password must not exceed 14 characters.';
        if (!/[a-z]/.test(value)) return 'Password must include a lowercase letter.';
        if (!/[A-Z]/.test(value)) return 'Password must include an uppercase letter.';
        if (!/[0-9]/.test(value)) return 'Password must include a number.';
        if (!/[^A-Za-z0-9]/.test(value)) return 'Password must include a special character.';
        return '';
      }

      function validateTemporaryPassword() {
        temporaryPassword.setCustomValidity(temporaryPasswordPolicyError(temporaryPassword.value));
        confirmTemporaryPassword.setCustomValidity(
          temporaryPassword.value === confirmTemporaryPassword.value ? '' : 'The temporary passwords do not match.'
        );
      }

      function openDialog(dialog) {
        if (dialog && typeof dialog.showModal === 'function') dialog.showModal();
      }

      function fillDialogDetails(button, dialog) {
        detailNames.forEach((name) => {
          const value = button.getAttribute('data-' + name) || 'Not available';
          const target = dialog.querySelector('[data-review-detail="' + name + '"]');
          if (target) target.textContent = value;
        });
      }

      document.querySelectorAll('[data-review-request]').forEach((button) => {
        button.addEventListener('click', () => {
          fillDialogDetails(button, reviewDialog);
          document.getElementById('verify-request-id').value = button.dataset.requestId;
          verificationMethod.value = button.dataset.verificationMethod || '';
          document.getElementById('verification-result').value = button.dataset.verificationResult || 'Not verified';
          verificationMethodDetails.value = button.dataset.verificationDetails || '';
          syncVerificationMethodDetails();
          openDialog(reviewDialog);
        });
      });
      verificationMethod.addEventListener('change', syncVerificationMethodDetails);

      document.querySelectorAll('[data-approve-request]').forEach((button) => {
        button.addEventListener('click', () => {
          document.getElementById('approve-request-id').value = button.dataset.requestId;
          document.getElementById('approval-account-summary').textContent =
            (button.dataset.accountName || 'Account') + ' · ' + (button.dataset.requestEmail || '');
          document.getElementById('temporary-password').value = '';
          document.getElementById('confirm-temporary-password').value = '';
          temporaryPassword.setCustomValidity('');
          confirmTemporaryPassword.setCustomValidity('');
          openDialog(approveDialog);
        });
      });

      document.querySelectorAll('[data-reject-request]').forEach((button) => {
        button.addEventListener('click', () => {
          document.getElementById('reject-request-id').value = button.dataset.requestId;
          document.getElementById('rejection-account-summary').textContent =
            (button.dataset.accountName || 'Account') + ' · ' + (button.dataset.requestEmail || '');
          document.querySelector('#recovery-reject-form textarea[name="rejection_reason"]').value = '';
          openDialog(rejectDialog);
        });
      });

      document.querySelectorAll('[data-close-dialog]').forEach((button) => {
        button.addEventListener('click', () => button.closest('dialog').close());
      });

      approveForm.addEventListener('submit', (event) => {
        validateTemporaryPassword();
        if (!approveForm.checkValidity()) {
          event.preventDefault();
          approveForm.reportValidity();
        }
      });
      temporaryPassword.addEventListener('input', validateTemporaryPassword);
      confirmTemporaryPassword.addEventListener('input', validateTemporaryPassword);

      document.getElementById('generate-temporary-password').addEventListener('click', () => {
        const error = document.getElementById('password-generator-error');
        error.hidden = true;
        if (!window.crypto || typeof window.crypto.getRandomValues !== 'function') {
          error.textContent = 'Secure password generation is unavailable in this browser. Enter a password manually.';
          error.hidden = false;
          return;
        }

        try {
          function randomIndex(length) {
            const values = new Uint32Array(1);
            const limit = Math.floor(4294967296 / length) * length;
            do { window.crypto.getRandomValues(values); } while (values[0] >= limit);
            return values[0] % length;
          }

          const groups = [
            'ABCDEFGHJKLMNPQRSTUVWXYZ',
            'abcdefghijkmnopqrstuvwxyz',
            '23456789',
            '!@#$%&*?'
          ];
          const allCharacters = groups.join('');
          const characters = groups.map((group) => group[randomIndex(group.length)]);
          while (characters.length < 14) characters.push(allCharacters[randomIndex(allCharacters.length)]);
          for (let index = characters.length - 1; index > 0; index -= 1) {
            const swap = randomIndex(index + 1);
            [characters[index], characters[swap]] = [characters[swap], characters[index]];
          }
          temporaryPassword.value = characters.join('');
          confirmTemporaryPassword.value = temporaryPassword.value;
          validateTemporaryPassword();
        } catch (generationError) {
          error.textContent = 'The secure password generator failed. Enter a password manually.';
          error.hidden = false;
        }
      });
    })();
  </script>
  <script src="../assets/JS/admin_notifications.js" defer></script>
  <script src="../assets/JS/admin-shell.js" defer></script>
  <style>
    .account-actions{display:grid;justify-items:center;gap:6px}
    .notice code{margin:0 6px;padding:4px 8px;display:inline-block;color:var(--blue-900);background:#fff;border:1px solid #b8d2e5;border-radius:6px;font-size:.95rem;user-select:all}
    .password-change-status{margin-top:5px;padding:4px 8px;display:block;color:#805400;background:#fff2d6;border-radius:999px;font-size:.68rem;font-weight:700;white-space:normal}
    body.admin-dashboard.role-app .vet-capacity-wrap{width:100%;max-width:none;min-height:0;margin:0}
    body.admin-dashboard.role-app .vet-capacity-wrap>.vet-capacity-table{width:100%;min-width:0;table-layout:fixed}
    .capacity-form{width:100%;min-width:0;display:grid;grid-template-columns:minmax(100px,150px) auto auto;align-items:center;gap:8px}
    .capacity-form input[type=number]{width:100%;min-width:0}
    .capacity-form[hidden]{display:none!important}
    .capacity-limit-view{min-width:0;display:flex;align-items:center;justify-content:space-between;gap:12px}
    .capacity-limit-view>span{color:#31516d;font-size:.9rem;white-space:nowrap}
    .capacity-limit-view strong{font-weight:700}
    .capacity-edit{min-width:90px;min-height:36px!important;border-color:#0284c7!important}
    .capacity-edit svg{width:14px;height:14px;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:1.8}
    .password-requests-table{min-width:1050px}
    body.admin-dashboard.role-app .users-table{min-width:1020px}
    .password-request-actions{display:flex;align-items:center;justify-content:center;flex-wrap:wrap;gap:8px}
    .request-action{width:88px;min-height:36px;padding:6px 10px;flex:0 0 88px;border-radius:8px;font-size:.78rem}
    .manage-users-shell .button.request-review{color:#fff;background:#1769aa;border-color:#1769aa}
    .manage-users-shell .button.request-review:hover{background:#105487;border-color:#105487}
    .manage-users-shell .button.request-approve{color:#fff;background:#23834f;border-color:#23834f}
    .manage-users-shell .button.request-approve:hover{background:#17643b;border-color:#17643b}
    .manage-users-shell .button.request-approve:disabled{color:#fff;background:#9fc5ae;border-color:#9fc5ae;opacity:1}
    .manage-users-shell .button.request-reject{color:#fff;background:#b93838;border-color:#b93838}
    .manage-users-shell .button.request-reject:hover{background:#972b2b;border-color:#972b2b}
    .request-action:disabled{opacity:.42;cursor:not-allowed}
    .request-review-note{margin-top:5px;display:block;color:var(--muted);font-size:.76rem;line-height:1.35;text-align:center;white-space:normal}
    .inline-form input[type=number]{width:90px;min-height:34px;padding:5px 8px;border:1px solid #bed4e5;border-radius:7px}
    .inline-form{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
    .workflow-dialog{width:min(720px,calc(100vw - 28px));max-width:none;max-height:min(90dvh,820px);padding:0;overflow:hidden;color:var(--ink);background:#fff;border:1px solid #b9d6ea;border-radius:16px;box-shadow:0 24px 70px rgba(0,20,40,.3)}
    .workflow-dialog::backdrop{background:rgba(0,30,55,.58);backdrop-filter:blur(2px)}
    .workflow-dialog form{max-height:inherit;display:flex;flex-direction:column}
    .workflow-dialog-body label[hidden]{display:none}
    .workflow-dialog-header{padding:16px 20px;display:flex;align-items:flex-start;justify-content:space-between;gap:14px;color:#fff;background:linear-gradient(100deg,#015b8c,#002e4a)}
    .workflow-dialog-header h2{margin:0;font-size:1.08rem}.workflow-dialog-header p{margin:4px 0 0;color:#e5f2fb;font-size:.8rem}
    .dialog-close{width:34px;height:34px;flex:none;color:#fff;background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.38);border-radius:8px;font-size:1.35rem;line-height:1;cursor:pointer}
    .workflow-dialog-body{padding:18px 20px;overflow-y:auto;display:grid;gap:16px}
    .workflow-dialog-body label{min-width:0;display:grid;gap:6px;color:var(--blue-900);font-size:.82rem;font-weight:700}
    .workflow-dialog-body input,.workflow-dialog-body select,.workflow-dialog-body textarea{width:100%;min-width:0;min-height:40px;padding:9px 10px;color:var(--ink);background:#fff;border:1px solid #bed4e5;border-radius:8px;font:inherit}
    .workflow-dialog-body textarea{min-height:96px;resize:vertical}
    .workflow-dialog-body input:focus,.workflow-dialog-body select:focus,.workflow-dialog-body textarea:focus{outline:3px solid rgba(2,132,199,.16);border-color:var(--blue-500)}
    .request-details{margin:0;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
    .request-details div{min-width:0;padding:10px 12px;background:#f6fafd;border:1px solid #e0edf6;border-radius:9px}
    .request-details .wide-detail{grid-column:1/-1}
    .request-details dt{color:var(--muted);font-size:.68rem;font-weight:700;letter-spacing:.04em;text-transform:uppercase}
    .request-details dd{margin:3px 0 0;overflow-wrap:anywhere;color:var(--blue-900);font-size:.84rem;font-weight:600}
    .verification-section{padding:14px;display:grid;gap:12px;background:#f7fbfe;border:1px solid #dceaf5;border-radius:12px}
    .verification-section h3{margin:0;color:var(--blue-900);font-size:.94rem}
    .approval-notice{padding:10px 12px;color:#315b77;background:#eef6fc;border-left:3px solid var(--blue-500);border-radius:8px;font-size:.8rem}
    .password-generate-row{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:center;gap:8px}
    .password-generate-row .button{min-height:40px}
    .password-policy{margin:0;color:var(--muted);font-size:.76rem}
    .password-generator-error{margin:0;color:#a52a2a;font-size:.78rem}
    .workflow-dialog-actions{padding:12px 20px;display:flex;justify-content:flex-end;gap:8px;background:#f7fbfe;border-top:1px solid #e0edf6}
    .workflow-dialog-actions .button{min-width:96px}
    .sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}
    @media(max-width:760px){
      body.admin-dashboard.role-app .vet-capacity-wrap{max-width:none}
      .vet-capacity-table{display:block}
      .vet-capacity-table thead{position:absolute;width:1px;height:1px;padding:0;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}
      .vet-capacity-table tbody{display:grid;gap:10px}
      .vet-capacity-table tbody tr:not(.empty-row){display:grid;grid-template-columns:minmax(0,1fr);overflow:hidden;background:#fff;border:1px solid var(--grid-line);border-radius:10px}
      .vet-capacity-table tbody td[data-label]{min-width:0;padding:10px;display:grid;gap:5px;border-right:0;white-space:normal}
      .vet-capacity-table tbody td[data-label]::before{color:var(--muted);content:attr(data-label);font-size:.68rem;font-weight:700;letter-spacing:.04em;text-transform:uppercase}
      .vet-capacity-table tbody td[data-label="Veterinarian"],.vet-capacity-table tbody td[data-label="Daily limit"]{grid-column:1/-1}
      .capacity-limit-view{flex-wrap:wrap}
      .capacity-form{grid-template-columns:minmax(0,1fr) auto auto}
      .password-request-actions{justify-content:flex-start}
      .workflow-dialog-body{padding:14px}
      .workflow-dialog-header,.workflow-dialog-actions{padding:12px 14px}
      .request-details{grid-template-columns:minmax(0,1fr)}
      .request-details .wide-detail{grid-column:auto}
      .password-generate-row{grid-template-columns:minmax(0,1fr) auto}
    }
    .manage-users-shell{min-width:0;margin:0 0 16px;padding:14px;display:flex;flex-direction:column;background:#fff;border:1px solid #c9dce9;border-radius:16px;box-shadow:0 5px 18px rgba(0,46,74,.08)}
    .manage-users-shell>.notice,.manage-users-shell #password-recovery-feedback{margin:0 0 12px}
    .manage-users-shell #password-recovery-feedback .notice{margin:0 0 8px}
    .manage-users-shell #password-recovery-feedback .notice:last-child{margin-bottom:0}
    .manage-user-tabs{min-width:0;margin:0 0 12px;padding:2px 2px 6px;display:flex;align-items:center;gap:10px;overflow-x:auto;scrollbar-color:#b8d2e5 #eef5fa;scrollbar-width:thin}
    .manage-user-tab{min-height:38px;padding:9px 16px;flex:0 0 auto;color:#0b4c78;background:#e6f0f8;border:0;border-radius:999px;font:inherit;font-size:.8rem;font-weight:700;line-height:1.2;white-space:nowrap;cursor:pointer;transition:background-color .15s ease,color .15s ease}
    .manage-user-tab.active{background:#bbd3e5}
    .manage-user-tab:hover,.manage-user-tab:focus-visible{color:#fff;background:#01517d}
    .manage-user-tab:focus-visible{outline:3px solid rgba(2,132,199,.35);outline-offset:2px}
    .manage-section-header{box-sizing:border-box;min-height:54px;padding:8px 14px;display:flex;align-items:center;justify-content:space-between;gap:12px;color:#fff;background:#01517d;border:1px solid #01517d;border-radius:10px 10px 0 0}
    .manage-section-header h2{min-width:0;margin:0;flex:none;color:inherit;font-size:1rem;font-weight:700;line-height:1.3}
    .manage-section-meta{max-width:42%;flex:none;overflow:hidden;color:#eaf3fa;font-size:.8rem;font-weight:700;text-align:right;text-overflow:ellipsis;white-space:nowrap}
    .manage-section-meta.is-success{color:#d5ffe2}
    .manage-section-body{box-sizing:border-box;height:clamp(300px,calc(100vh - 300px),620px);height:clamp(300px,calc(100dvh - 300px),620px);min-height:300px;overflow:hidden;border:1px solid #c5d9e8;border-top:0;border-radius:0 0 12px 12px}
    .manage-section[hidden]{display:none!important}
    .manage-section{width:100%;min-width:0;height:100%;min-height:100%;overflow:auto}
    .manage-section-content{min-width:0;min-height:100%;padding:18px}
    .manage-section-content.manage-table-content{box-sizing:border-box;width:100%;height:100%;padding:0;overflow:hidden}
    .manage-section-content.accounts-table-content{display:flex;flex-direction:column}
    body.admin-dashboard.role-app .manage-users-shell .accounts-filter-row{box-sizing:border-box;min-height:0;margin:0;padding:12px 14px;display:grid;grid-template-columns:minmax(0,1.35fr) minmax(180px,1fr) auto;align-items:end;gap:12px;background:#f4f9fd;border:0;border-bottom:1px solid #c5d9e8;border-radius:0}
    .accounts-filter-row label{min-width:0;display:grid;gap:5px;color:#123d5b;font-size:.76rem;font-weight:700}
    .accounts-filter-row input,.accounts-filter-row select{width:100%;min-width:0;min-height:40px;padding:8px 10px;background:#fff;border:1px solid #bfd4e4;border-radius:7px}
    .accounts-filter-row .button{min-height:40px;white-space:nowrap}
    body.admin-dashboard.role-app .manage-users-shell .table-wrap.data-table-card{box-sizing:border-box;width:100%;height:100%;min-width:0;min-height:0;max-height:none;margin:0;overflow:auto;background:#fff;border:0;border-radius:0;box-shadow:none;scrollbar-color:#9fc5df #eef6fc;scrollbar-width:thin}
    body.admin-dashboard.role-app .manage-users-shell .table-wrap.data-table-card.users-table-wrap{height:auto;min-height:0;flex:1 1 0;border-top:0}
    body.admin-dashboard.role-app .manage-users-shell .manage-table-scroll::-webkit-scrollbar{width:10px;height:10px}
    body.admin-dashboard.role-app .manage-users-shell .manage-table-scroll::-webkit-scrollbar-track{background:#eef6fc}
    body.admin-dashboard.role-app .manage-users-shell .manage-table-scroll::-webkit-scrollbar-thumb{background:#9fc5df;border:2px solid #eef6fc;border-radius:999px}
    body.admin-dashboard.role-app .manage-users-shell .vet-capacity-table{width:100%;min-width:0;table-layout:fixed}
    .capacity-limit-view[hidden]{display:none!important}
    body.admin-dashboard.role-app .manage-users-shell .data-table-card .recovery-submitted{font-size:.82rem!important;letter-spacing:-.01em}
    body.admin-dashboard.role-app .manage-users-shell .data-table-card .records-table thead th{position:sticky;top:0;z-index:3;color:#123d5b;background:#dceaf5;border-bottom:1px solid #c5d9e8}
    body.admin-dashboard.role-app .manage-users-shell .records-table tbody tr.alt td{background:#eef5fc}
    body.admin-dashboard.role-app .manage-users-shell .records-table tbody tr:nth-child(even):not(.alt) td{background:#fff}
    body.admin-dashboard.role-app .manage-users-shell .records-table tbody tr:not(.empty-row):hover td{background:#e2eff8}
    .manage-users-shell .records-table tbody tr.empty-row:hover td{background:#fff}
    .manage-users-shell .password-requests-table{min-width:1100px}
    .manage-users-shell .users-table{min-width:1020px}
    .manage-users-shell .recovery-empty-state{height:clamp(180px,calc(100dvh - 465px),420px)}
    .manage-users-shell .capacity-form{grid-template-columns:minmax(100px,150px) auto auto}
    .create-account-action{grid-column:2;align-self:end;display:flex;align-items:flex-end;justify-content:flex-end}
    .create-account-action .button{color:#fff;background:#23834f;border-color:#23834f}
    .create-account-action .button:hover{background:#17643b;border-color:#17643b}
    @media(max-width:760px){
      .manage-users-shell{padding:10px}
      .manage-section-header{min-height:50px;padding:9px 12px}
      .manage-section-header h2{font-size:.9rem}
      .manage-section-meta{font-size:.72rem}
      .manage-section-body{height:clamp(300px,calc(100vh - 250px),620px);height:clamp(300px,calc(100dvh - 250px),620px)}
      .manage-section-content:not(.manage-table-content){padding:12px}
      .manage-users-shell .capacity-form{grid-template-columns:minmax(0,1fr) auto auto}
      .create-account-action{grid-column:1}
      body.admin-dashboard.role-app .manage-users-shell .accounts-filter-row{grid-template-columns:minmax(0,1.2fr) minmax(150px,1fr) auto;gap:9px;padding:10px}
    }
    @media(max-width:480px){
      .manage-users-shell{padding:8px}
      .manage-user-tabs{gap:7px}
      .manage-user-tab{min-height:36px;padding:8px 12px;font-size:.74rem}
      .manage-section-meta{text-align:left}
      .manage-section-content:not(.manage-table-content){padding:10px}
      .create-account-action{grid-column:1}
      body.admin-dashboard.role-app .manage-users-shell .accounts-filter-row{grid-template-columns:minmax(0,1fr);gap:8px}
      .accounts-filter-row .button{justify-self:end}
    }
  </style>
</body>
</html>