<?php
require_once __DIR__ . '/../../includes/role_layout.php';
require_role(['staff']);

$pdo = db();
$stats = [
    'today_appointments' => 0,
    'pending_requests' => 0,
    'in_clinic' => 0,
    'completed_today' => 0,
];
$appointments = [];
$dashboardError = '';

try {
    $statistics = $pdo->prepare(
        "SELECT
            COALESCE(SUM(CASE
                WHEN a.appointment_date >= CURRENT_DATE
                 AND a.appointment_date < DATE_ADD(CURRENT_DATE, INTERVAL 1 DAY)
                 AND a.status NOT IN ('Cancelled', 'Rejected') THEN 1 ELSE 0
            END), 0) AS today_appointments,
            COALESCE(SUM(CASE WHEN a.status = 'Pending' THEN 1 ELSE 0 END), 0) AS pending_requests,
            COALESCE(SUM(CASE
                WHEN a.status IN ('Waiting', 'Check-in', 'In Consultation') THEN 1 ELSE 0
            END), 0) AS in_clinic,
            COALESCE(SUM(CASE
                WHEN a.appointment_date >= CURRENT_DATE
                 AND a.appointment_date < DATE_ADD(CURRENT_DATE, INTERVAL 1 DAY)
                 AND a.status = 'Complete' THEN 1 ELSE 0
            END), 0) AS completed_today
         FROM Appointments a
         JOIN Pets p ON p.pet_id = a.pet_id
         WHERE a.archived_at IS NULL AND p.archived_at IS NULL"
    );
    $statistics->execute();
    $stats = array_merge($stats, $statistics->fetch() ?: []);

    $today = $pdo->prepare(
        "SELECT a.appointment_id, a.appointment_date, a.status, p.pet_name, o.full_name AS owner_name
         FROM Appointments a
         JOIN Pets p ON p.pet_id = a.pet_id
         JOIN PetOwners o ON o.owner_id = p.owner_id
         WHERE a.appointment_date >= CURRENT_DATE
           AND a.appointment_date < DATE_ADD(CURRENT_DATE, INTERVAL 1 DAY)
           AND a.status NOT IN ('Cancelled', 'Rejected')
           AND a.archived_at IS NULL
           AND p.archived_at IS NULL
         ORDER BY a.appointment_date
         LIMIT 10"
    );
    $today->execute();
    $appointments = $today->fetchAll();
} catch (Throwable $exception) {
    error_log('Staff dashboard data: ' . $exception->getMessage());
    $dashboardError = 'Some dashboard information is unavailable. Check the database connection and required tables.';
}

role_render('staff', ['dashboard'], 'Staff Dashboard', 'Today’s clinic activity at a glance', function () use ($stats, $appointments, $dashboardError): void {
    ?>
    <section class="clinic-banner" aria-label="Welcome">
      <div class="clinic-banner-copy">
        <p class="clinic-banner-eyebrow">Clinic staff dashboard</p>
        <h2>Welcome back, <?= e($_SESSION['full_name'] ?? 'Clinic Staff') ?>!</h2>
        <p>Keep track of today’s appointments and the patients currently in the clinic.</p>
        <div class="clinic-banner-actions">
          <a class="button light" href="appointments.php">Manage appointments</a>
          <a class="button ghost" href="queue.php">Open patient queue</a>
        </div>
      </div>
    </section>
    <?php if ($dashboardError !== ''): ?>
      <p class="notice error" role="alert"><?= e($dashboardError) ?></p>
    <?php endif; ?>
    <section class="panel staff-dashboard-overview" aria-label="Staff dashboard overview">
      <div class="panel-body">
        <section class="stat-grid" aria-label="Clinic activity summary">
          <article class="stat-card" style="--accent:#0284c7"><span class="stat-label">Today’s appointments</span><strong class="stat-value"><?= (int) $stats['today_appointments'] ?></strong></article>
          <article class="stat-card" style="--accent:#b67815"><span class="stat-label">Pending requests</span><strong class="stat-value"><?= (int) $stats['pending_requests'] ?></strong></article>
          <article class="stat-card" style="--accent:#6550a4"><span class="stat-label">Patients in clinic</span><strong class="stat-value"><?= (int) $stats['in_clinic'] ?></strong></article>
          <article class="stat-card" style="--accent:#225d40"><span class="stat-label">Completed today</span><strong class="stat-value"><?= (int) $stats['completed_today'] ?></strong></article>
        </section>
        <section class="panel">
          <div class="panel-header">
            <h2>Today’s appointments</h2>
            <a class="button light small" href="appointments.php?date=today">View all</a>
          </div>
          <div class="table-wrap staff-dashboard-appointments-wrap">
            <table class="records-table">
              <colgroup><col style="width:7rem"><col><col><col style="width:10rem"></colgroup>
              <thead><tr><th>Time</th><th>Pet</th><th>Owner</th><th>Status</th></tr></thead>
              <tbody>
                <?php if ($appointments): ?>
                  <?php foreach ($appointments as $index => $appointment): ?>
                    <tr<?= $index % 2 ? ' class="alt"' : '' ?>>
                      <td data-label="Time"><?= e(date('g:i A', strtotime($appointment['appointment_date']))) ?></td>
                      <td data-label="Pet"><?= e($appointment['pet_name']) ?></td>
                      <td data-label="Owner"><?= e($appointment['owner_name']) ?></td>
                      <td data-label="Status"><span class="status <?= e(role_status_class($appointment['status'])) ?>"><?= e($appointment['status']) ?></span></td>
                    </tr>
                  <?php endforeach; ?>
                <?php else: ?>
                  <tr class="empty-row"><td colspan="4"><div class="empty"><strong>No appointments scheduled today</strong>Upcoming visits will appear here.</div></td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </section>
      </div>
    </section>
    <?php
});
