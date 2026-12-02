<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/audit_log.php';
require_once __DIR__ . '/includes/passwords.php';
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

require_login(true);

$role = current_role();
$sessionContext = auth_session_context();
$error = '';

if (empty($_SESSION['must_change_password'])) {
    header('Location: ' . home_for_role($role));
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $newPassword = posted_string('new_password');
    $confirmPassword = posted_string('confirm_password');

    if (!csrf_valid(posted_string('csrf'))) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif (($passwordError = password_policy_error($newPassword)) !== '') {
        $error = $passwordError;
    } elseif ($newPassword !== $confirmPassword) {
        $error = 'The new password and confirmation do not match.';
    } else {
        $pdo = null;
        try {
            $pdo = db();
            $pdo->beginTransaction();
            $account = $pdo->prepare(
                "SELECT password_hash FROM Users
                 WHERE user_id = ? AND `role` = ? AND status = 'active'
                 FOR UPDATE"
            );
            $account->execute([(int) $_SESSION['user_id'], $role]);
            $currentHash = $account->fetchColumn();
            if (!is_string($currentHash)) {
                $pdo->rollBack();
                $error = 'Your active account could not be verified. Contact the clinic administrator.';
            } elseif (password_verify($newPassword, $currentHash)) {
                $pdo->rollBack();
                $error = 'Choose a password different from your temporary password.';
            } else {
                $pdo->prepare(
                    "UPDATE Users
                     SET password_hash = ?, must_change_password = 0
                     WHERE user_id = ? AND `role` = ? AND status = 'active'"
                )->execute([
                    password_hash($newPassword, PASSWORD_DEFAULT),
                    (int) $_SESSION['user_id'],
                    $role,
                ]);
                audit_log_record(
                    $pdo,
                    (int) $_SESSION['user_id'],
                    'user.password.updated',
                    'user',
                    (int) $_SESSION['user_id'],
                    'Temporary password replaced with a new password'
                );
                $pdo->commit();
                unset($_SESSION['csrf']);
                $_SESSION['must_change_password'] = false;
                session_regenerate_id(true);
                header('Location: ' . home_for_role($role));
                exit;
            }
        } catch (Throwable $exception) {
            if ($pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Forced password change failed: ' . $exception->getMessage());
            $error = 'Your password could not be changed. Please try again.';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Set a new password | Animal Clinic</title>
  <link rel="stylesheet" href="assets/css/auth-flow.css">
</head>
<body class="auth-page">
  <main class="welcome-card">
    <section class="intro" aria-label="Animal Clinic introduction">
      <h1><img src="assets/images/Healthy%20Pets,%20Happier%20Lives.png" alt="Healthy pets, happier lives"></h1>
      <p>Book appointments, keep track of medical records and vaccinations, and manage bills in one place.</p>
      <img class="pets" src="assets/images/pet.png" alt="A happy dog and cat">
    </section>
    <section class="actions" aria-labelledby="change-password-title">
      <form class="logout-back-form" method="post" action="logout.php?session_context=<?= e($sessionContext) ?>">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <button class="back" type="submit" aria-label="Log out and return to sign in">
          <span class="back-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5M12 19l-7-7 7-7"/></svg></span>
        </button>
      </form>
      <div class="brand"><img src="assets/images/Animal%20Clinic%20Heart%20Emblem%20Transparent.png" alt="Animal Clinic logo"></div>
      <h2 id="change-password-title">Set a New Password</h2>
      <p class="subtitle">Your administrator issued a temporary password. Choose a new password to continue.</p>
      <?php if ($error !== ''): ?><div class="alert error" role="alert"><?= e($error) ?></div><?php endif; ?>
      <form class="auth-form" method="post" action="change_password.php?session_context=<?= e($sessionContext) ?>">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <label class="form-label" for="new-password">New password
          <span class="password-input-wrap">
            <input id="new-password" name="new_password" type="password" required minlength="7" maxlength="14" autocomplete="new-password">
            <button class="toggle-password" type="button" aria-label="Show password" aria-pressed="false" aria-controls="new-password">
              <svg class="eye-open" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5ZM12 17c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5Zm0-8c-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3-1.34-3-3-3Z"/></svg>
              <svg class="eye-closed" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 7c2.76 0 5 2.24 5 5 0 .65-.13 1.26-.36 1.83l2.92 2.92c1.51-1.26 2.7-2.89 3.44-4.75-1.73-4.39-6-7.5-11-7.5-1.4 0-2.74.25-3.98.7l2.16 2.16C10.74 7.13 11.35 7 12 7ZM2 4.27l2.28 2.28.46.46C3.08 8.3 1.78 10.02 1 12c1.73 4.39 6 7.5 11 7.5 1.55 0 3.03-.3 4.38-.84l.42.42L19.73 22 21 20.73 3.27 3 2 4.27ZM7.53 9.8l1.55 1.55c-.05.21-.08.43-.08.65 0 1.66 1.34 3 3 3 .22 0 .44-.03.65-.08l1.55 1.55c-.67.33-1.41.53-2.2.53-2.76 0-5-2.24-5-5 0-.79.2-1.53.53-2.2Zm4.31-.78 3.15 3.15.02-.16c0-1.66-1.34-3-3-3l-.17.01Z"/></svg>
            </button>
          </span>
          <span class="field-hint"><?= e(password_policy_description()) ?></span>
        </label>
        <label class="form-label" for="confirm-password">Confirm new password
          <span class="password-input-wrap">
            <input id="confirm-password" name="confirm_password" type="password" required minlength="7" maxlength="14" autocomplete="new-password">
            <button class="toggle-password" type="button" aria-label="Show password" aria-pressed="false" aria-controls="confirm-password">
              <svg class="eye-open" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5ZM12 17c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5Zm0-8c-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3-1.34-3-3-3Z"/></svg>
              <svg class="eye-closed" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 7c2.76 0 5 2.24 5 5 0 .65-.13 1.26-.36 1.83l2.92 2.92c1.51-1.26 2.7-2.89 3.44-4.75-1.73-4.39-6-7.5-11-7.5-1.4 0-2.74.25-3.98.7l2.16 2.16C10.74 7.13 11.35 7 12 7ZM2 4.27l2.28 2.28.46.46C3.08 8.3 1.78 10.02 1 12c1.73 4.39 6 7.5 11 7.5 1.55 0 3.03-.3 4.38-.84l.42.42L19.73 22 21 20.73 3.27 3 2 4.27ZM7.53 9.8l1.55 1.55c-.05.21-.08.43-.08.65 0 1.66 1.34 3 3 3 .22 0 .44-.03.65-.08l1.55 1.55c-.67.33-1.41.53-2.2.53-2.76 0-5-2.24-5-5 0-.79.2-1.53.53-2.2Zm4.31-.78 3.15 3.15.02-.16c0-1.66-1.34-3-3-3l-.17.01Z"/></svg>
            </button>
          </span>
        </label>
        <button class="button" type="submit">Save New Password</button>
      </form>
    </section>
  </main>
  <script>
    document.querySelectorAll('.toggle-password').forEach(function (toggle) {
      var input = document.getElementById(toggle.getAttribute('aria-controls'));
      toggle.addEventListener('mousedown', function (event) { event.preventDefault(); });
      toggle.addEventListener('click', function () {
        var start = input.selectionStart;
        var end = input.selectionEnd;
        var visible = input.type === 'password';
        input.type = visible ? 'text' : 'password';
        toggle.setAttribute('aria-pressed', String(visible));
        toggle.setAttribute('aria-label', visible ? 'Hide password' : 'Show password');
        input.focus({ preventScroll: true });
        try { input.setSelectionRange(start, end); } catch (exception) {}
      });
    });

    window.addEventListener('pagehide', function () {
      document.querySelectorAll('.password-input-wrap input').forEach(function (input) {
        input.value = '';
        input.type = 'password';
      });
      document.querySelectorAll('.toggle-password').forEach(function (toggle) {
        toggle.setAttribute('aria-pressed', 'false');
        toggle.setAttribute('aria-label', 'Show password');
      });
    });
  </script>
</body>
</html>
