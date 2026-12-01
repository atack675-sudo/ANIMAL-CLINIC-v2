<?php
require_once __DIR__ . '/../includes/role_layout.php';
require_once __DIR__ . '/../includes/pet_photos.php';
require_role(['vet']);

$pdo = db();
$vetStatement = $pdo->prepare('SELECT vet_id FROM Users WHERE user_id = ?');
$vetStatement->execute([(int) $_SESSION['user_id']]);
$vetId = (int) $vetStatement->fetchColumn();

role_render('vet', ['dashboard'], 'Veterinarian Dashboard', 'Assigned patients and consultation activity', function (array $context) use ($pdo, $vetId): void {
    $todayStatement = $pdo->prepare(
        'SELECT COUNT(*) FROM Appointments
         WHERE vet_id = ? AND archived_at IS NULL AND approved_at IS NOT NULL
           AND pet_id IN (SELECT pet_id FROM Pets WHERE archived_at IS NULL)
           AND appointment_date >= CURRENT_DATE
           AND appointment_date < DATE_ADD(CURRENT_DATE, INTERVAL 1 DAY)'
    );
    $todayStatement->execute([$vetId]);
    $todayCount = (int) $todayStatement->fetchColumn();

    $waitingStatement = $pdo->prepare("SELECT COUNT(*) FROM Appointments WHERE vet_id = ? AND archived_at IS NULL AND approved_at IS NOT NULL AND pet_id IN (SELECT pet_id FROM Pets WHERE archived_at IS NULL) AND status = 'Check-in'");
    $waitingStatement->execute([$vetId]);
    $waiting = (int) $waitingStatement->fetchColumn();

    $activeStatement = $pdo->prepare("SELECT COUNT(*) FROM Appointments WHERE vet_id = ? AND archived_at IS NULL AND approved_at IS NOT NULL AND pet_id IN (SELECT pet_id FROM Pets WHERE archived_at IS NULL) AND status = 'In Consultation'");
    $activeStatement->execute([$vetId]);
    $active = (int) $activeStatement->fetchColumn();

    $completeStatement = $pdo->prepare("SELECT COUNT(*) FROM Appointments WHERE vet_id = ? AND archived_at IS NULL AND approved_at IS NOT NULL AND pet_id IN (SELECT pet_id FROM Pets WHERE archived_at IS NULL) AND status = 'Complete'");
    $completeStatement->execute([$vetId]);
    $complete = (int) $completeStatement->fetchColumn();

    $appointmentStatement = $pdo->prepare(
        "SELECT a.appointment_id, a.appointment_date, a.status, p.pet_id, p.pet_name, p.photo_updated_at,
                o.full_name AS owner_name
         FROM Appointments a
         JOIN Pets p ON p.pet_id = a.pet_id
         JOIN PetOwners o ON o.owner_id = p.owner_id
         WHERE a.vet_id = ? AND a.archived_at IS NULL AND p.archived_at IS NULL
           AND a.approved_at IS NOT NULL
           AND a.appointment_date >= CURRENT_DATE
           AND a.appointment_date < DATE_ADD(CURRENT_DATE, INTERVAL 1 DAY)
           AND a.status <> 'Cancelled'
         ORDER BY a.appointment_date"
    );
    $appointmentStatement->execute([$vetId]);
    $appointments = $appointmentStatement->fetchAll();
    ?>
    <section class="clinic-banner" aria-label="Welcome">
      <div class="clinic-banner-copy">
        <p class="clinic-banner-eyebrow">Veterinarian dashboard</p>
        <h2>Welcome back, <?= e($_SESSION['full_name'] ?? 'Veterinarian') ?>!</h2>
        <p>Review your patients, consultations and schedule for the day.</p>
        <div class="clinic-banner-actions">
          <a class="button light" href="appointments.php">Today's appointments</a>
          <a class="button ghost" href="schedules.php">My schedule</a>
        </div>
      </div>
    </section>
    <style>
      .vet-dashboard-workspace{height:min(660px,calc(100vh - 260px));min-height:460px;padding:12px;display:flex;flex-direction:column;box-sizing:border-box}
      .vet-dashboard-summary{flex:none;margin:0;padding:2px 2px 12px;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}
      .vet-dashboard-summary .stat-card{min-width:0;min-height:92px;padding:15px 18px;--accent:#0284c7}
      .vet-dashboard-card{height:100%;min-height:0;display:flex;flex-direction:column;overflow:hidden;background:#fff;border:1px solid #cbdfee;border-radius:11px}
      .vet-dashboard-card>.panel-header{flex:none;border-radius:0}
      .vet-dashboard-search{flex:none;padding:6px 14px 0;background:#f2f8fc;border-bottom:1px solid #cbdfee}
      body.role-app.vet .vet-dashboard-search>.panel-body{margin:0;padding:4px 0 8px;background:transparent}
      .vet-dashboard-search .table-search-toolbar{align-items:end}
      .vet-dashboard-table-wrap{flex:1;min-height:0}
      body.role-app .vet-dashboard-workspace .vet-dashboard-table-wrap{height:auto;max-height:none;margin:0;overflow-x:auto;overflow-y:scroll;overscroll-behavior:contain;border:0;border-radius:0;box-shadow:none;scrollbar-color:#8fb4cc #edf4f8;scrollbar-width:thin}
      .vet-dashboard-table-wrap::-webkit-scrollbar{width:9px;height:9px}
      .vet-dashboard-table-wrap::-webkit-scrollbar-track{background:#edf4f8}
      .vet-dashboard-table-wrap::-webkit-scrollbar-thumb{background:#8fb4cc;border:2px solid #edf4f8;border-radius:999px}
      body.role-app .vet-dashboard-workspace .vet-dashboard-table-wrap>.records-table{width:100%;min-width:680px;table-layout:fixed}
      body.role-app .vet-dashboard-workspace .vet-dashboard-table-wrap.is-empty>.records-table{height:100%}
      body.role-app .vet-dashboard-workspace .vet-dashboard-table-wrap.is-empty>.records-table tbody,
      body.role-app .vet-dashboard-workspace .vet-dashboard-table-wrap.is-empty>.records-table .empty-row{height:100%}
      body.role-app .vet-dashboard-workspace .vet-dashboard-table-wrap.is-empty>.records-table .empty-row td{height:100%;padding:0;background:#e6f1fb}
      body.role-app .vet-dashboard-workspace .vet-dashboard-table-wrap.is-empty .empty-state-box{height:100%;min-height:0;padding:24px;background:#e6f1fb;box-sizing:border-box}
      @media(max-width:900px){.vet-dashboard-summary{grid-template-columns:repeat(2,minmax(0,1fr))}}
      @media(max-width:760px){.vet-dashboard-workspace{height:min(660px,calc(100vh - 240px));min-height:460px}}
      @media(max-width:520px){.vet-dashboard-summary{grid-template-columns:1fr;gap:8px}.vet-dashboard-summary .stat-card{min-height:76px;padding:11px 14px}}
    </style>
    <section class="panel vet-dashboard-workspace">
      <section class="stat-grid four vet-dashboard-summary" aria-label="Today's patient summary">
        <article class="stat-card"><span class="stat-label">Today's patients</span><strong class="stat-value"><?= $todayCount ?></strong></article>
        <article class="stat-card"><span class="stat-label">Waiting</span><strong class="stat-value"><?= $waiting ?></strong></article>
        <article class="stat-card"><span class="stat-label">In consultation</span><strong class="stat-value"><?= $active ?></strong></article>
        <article class="stat-card"><span class="stat-label">Completed visits</span><strong class="stat-value"><?= $complete ?></strong></article>
      </section>
      <div class="vet-dashboard-card">
        <div class="panel-header"><h2>Today's assigned patients</h2><span class="data-count"><?= count($appointments) ?> shown</span></div>
        <div class="vet-dashboard-search">
          <div class="panel-body table-search-toolbar">
            <label class="field">Search today's visits
              <input type="search" data-table-search placeholder="Pet, owner, time or status" autocomplete="off">
            </label>
            <span class="table-search-count" data-table-search-count aria-live="polite"></span>
          </div>
        </div>
        <div class="table-wrap data-table-card vet-dashboard-table-wrap<?= $appointments ? '' : ' is-empty' ?>">
          <table class="records-table">
            <colgroup><col style="width:8rem"><col style="width:30%"><col style="width:30%"><col></colgroup>
            <thead><tr><th>Time</th><th>Pet</th><th>Owner</th><th>Status</th></tr></thead>
            <tbody>
              <?php if ($appointments): ?>
                <?php foreach ($appointments as $index => $appointment): ?>
                  <?php $photoUrl = pet_photo_url($appointment['photo_updated_at'] ?? null, (int) $appointment['pet_id']); ?>
                  <tr<?= $index % 2 ? ' class="alt"' : '' ?>>
                    <td data-label="Time"><?= e(date('g:i A', strtotime($appointment['appointment_date']))) ?></td>
                    <td class="vet-pet-cell" data-label="Pet">
                      <?php if ($photoUrl !== ''): ?>
                        <img class="vet-pet-thumb" src="<?= e($photoUrl) ?>" alt="Photo of <?= e($appointment['pet_name']) ?>" loading="lazy">
                      <?php else: ?>
                        <span class="vet-pet-thumb vet-pet-thumb-empty" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($appointment['pet_name'], 0, 1))) ?></span>
                      <?php endif; ?>
                      <strong><?= e($appointment['pet_name']) ?></strong>
                    </td>
                    <td data-label="Owner"><?= e($appointment['owner_name']) ?></td>
                    <td data-label="Status"><span class="status <?= e(role_status_class($appointment['status'])) ?>"><?= e($appointment['status']) ?></span></td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr class="empty-row"><td colspan="4"><div class="empty-state-box"><strong>No patients assigned today</strong><small>New assignments and schedule changes will appear here and in your notifications.</small></div></td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </section>
    <?php
});
