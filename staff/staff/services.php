<?php
require_once __DIR__ . '/../../includes/role_layout.php';
require_role(['staff']);

$services = [];
$servicesError = '';

try {
    $statement = db()->query(
        'SELECT service_name, service_category, base_price, duration_minutes, description
         FROM Services
         WHERE is_active = 1
         ORDER BY service_category, service_name'
    );
    $services = $statement->fetchAll();
} catch (Throwable $exception) {
    error_log('Staff services: ' . $exception->getMessage());
    $servicesError = 'Service information is unavailable. Check the database connection and required table names.';
}

role_render('staff', ['services'], 'Services', 'Browse the active services available at the clinic', function () use ($services, $servicesError): void {
    ?>
    <?php if ($servicesError !== ''): ?>
      <p class="notice error" role="alert"><?= e($servicesError) ?></p>
    <?php else: ?>
      <section class="panel">
        <div class="panel-header">
          <h2>Available services</h2>
          <span class="data-count"><?= count($services) ?> services</span>
        </div>
        <div class="table-wrap">
          <table class="records-table">
            <thead>
              <tr><th>Service</th><th>Category</th><th>Price</th><th>Duration</th><th>Description</th></tr>
            </thead>
            <tbody>
              <?php if ($services): ?>
                <?php foreach ($services as $service): ?>
                  <tr>
                    <td data-label="Service"><?= e($service['service_name']) ?></td>
                    <td data-label="Category"><?= e($service['service_category']) ?></td>
                    <td data-label="Price">₱<?= number_format((float) $service['base_price'], 2) ?></td>
                    <td data-label="Duration"><?= (int) $service['duration_minutes'] ?> min</td>
                    <td data-label="Description"><?= e($service['description'] ?: '—') ?></td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr class="empty-row">
                  <td colspan="5"><div class="empty"><strong>No active services</strong>Active clinic services will appear here.</div></td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>
    <?php endif; ?>
    <?php
});
