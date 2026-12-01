<?php
// client/billing.php - balances and payment history
require_once __DIR__ . '/client_layout.php';
$c = client_boot();
$pdo = $c['pdo'];
$unpaid = $payments = [];
$totals = ['charged' => 0.0, 'paid' => 0.0];
if (!$c['dbError']) {
    $unpaid = client_unpaid($pdo, $c['ownerId']);
    $payments = qall($pdo,
        "SELECT pay.payment_id, pay.amount_paid, pay.payment_date, pay.payment_method, pay.payment_status, pay.void_reason, pay.appointment_id, p.pet_name
         FROM Payments pay JOIN Appointments a ON a.appointment_id = pay.appointment_id JOIN Pets p ON p.pet_id = a.pet_id
         WHERE p.owner_id = ? ORDER BY pay.payment_date DESC, pay.payment_id DESC LIMIT 100", [$c['ownerId']]);
    $t = qall($pdo,
        "SELECT COALESCE(SUM(c.total_charged),0) AS charged FROM Appointments a JOIN Pets p ON p.pet_id = a.pet_id
         JOIN (SELECT appointment_id, SUM(charged_price) AS total_charged FROM AppointmentServices GROUP BY appointment_id) c ON c.appointment_id = a.appointment_id
         WHERE p.owner_id = ? AND a.status = 'Complete'", [$c['ownerId']]);
    $totals['charged'] = (float) ($t[0]['charged'] ?? 0);
    $paid = qall($pdo,
        "SELECT COALESCE(SUM(pay.amount_paid),0) AS total_paid
         FROM Payments pay JOIN Appointments a ON a.appointment_id = pay.appointment_id
         JOIN Pets p ON p.pet_id = a.pet_id WHERE p.owner_id = ? AND pay.payment_status = 'Recorded'", [$c['ownerId']]);
    $totals['paid'] = (float) ($paid[0]['total_paid'] ?? 0);
}
$balance = 0.0;
foreach ($unpaid as $u) {
    $balance += (float) $u['total_charged'] - (float) $u['total_paid'];
}
client_header($c, 'Billing', 'Charges, payments and balances', 'billing');
?>
        <section class="panel billing-workspace" aria-label="Billing">
          <section class="stat-grid billing-summary" aria-label="Billing summary">
            <article class="stat-card"><span class="stat-label">Total billed</span><strong class="stat-value">₱<?= number_format($totals['charged'], 2) ?></strong><span class="stat-note">Completed visits</span></article>
            <article class="stat-card"><span class="stat-label">Total paid</span><strong class="stat-value">₱<?= number_format($totals['paid'], 2) ?></strong><span class="stat-note"><?= count($payments) ?> payment<?= count($payments) === 1 ? '' : 's' ?> in history</span></article>
            <article class="stat-card"><span class="stat-label">Balance due</span><strong class="stat-value<?= $balance > 0 ? ' due' : '' ?>">₱<?= number_format($balance, 2) ?></strong><span class="stat-note"><?= $balance > 0 ? 'Pay at the front desk' : 'All paid up' ?></span></article>
          </section>
          <div class="billing-tabs" role="tablist" aria-label="Billing records">
            <button type="button" role="tab" id="billing-tab-unpaid" aria-controls="billing-panel-unpaid" aria-selected="true" tabindex="0">Unpaid balances</button>
            <button type="button" role="tab" id="billing-tab-history" aria-controls="billing-panel-history" aria-selected="false" tabindex="-1">Payment history</button>
          </div>
          <div class="billing-panels">
            <section class="billing-tabpanel" id="billing-panel-unpaid" role="tabpanel" aria-labelledby="billing-tab-unpaid">
              <div class="billing-category-card">
                <div class="panel-header"><h2>Unpaid balances</h2><span class="data-count"><?= count($unpaid) ?> visit<?= count($unpaid) === 1 ? '' : 's' ?></span></div>
                <div class="billing-category-search">
                  <?php client_search('balance-search', 'Find an unpaid visit', 'Search pet, service or date…', 'unpaid-body', 'balance-count', 'balance-empty'); ?>
                </div>
                <div class="table-wrap billing-table-wrap data-table-card<?= $unpaid ? '' : ' is-empty' ?>">
                  <table class="records-table appointment-table billing-balance-table">
                    <colgroup><col style="width:16%"><col style="width:14%"><col style="width:22%"><col style="width:16%"><col style="width:16%"><col style="width:16%"></colgroup>
                    <thead><tr><th>Visit</th><th>Pet</th><th>Service</th><th class="col-right">Total</th><th class="col-right">Paid</th><th class="col-right">Balance</th></tr></thead>
                    <tbody id="unpaid-body">
                      <?php if ($unpaid): ?>
                        <?php foreach ($unpaid as $i => $u): ?>
                          <tr data-search-item<?= $i % 2 ? ' class="alt"' : '' ?>><td data-label="Visit"><?= e(date('M j, Y', strtotime($u['appointment_date']))) ?></td><td data-label="Pet"><?= e($u['pet_name']) ?></td><td data-label="Service"><?= e($u['service_names']) ?></td>
                            <td class="col-right" data-label="Total">₱<?= number_format((float) $u['total_charged'], 2) ?></td><td class="col-right col-money" data-label="Paid">₱<?= number_format((float) $u['total_paid'], 2) ?></td>
                            <td class="col-right col-due" data-label="Balance">₱<?= number_format((float) $u['total_charged'] - (float) $u['total_paid'], 2) ?></td></tr>
                        <?php endforeach; ?>
                        <tr class="empty-row" id="balance-empty" data-search-empty hidden><td colspan="6"><div class="empty-state-box"><strong>No visits match your search</strong><small>Try another pet, service or date.</small></div></td></tr>
                      <?php else: ?>
                        <tr class="appointment-empty-row"><td colspan="6"><div class="appointment-empty-state"><strong>You’re all paid up</strong><span>Grooming balances appear when the groomer marks a session done; other visit balances appear after completion.</span></div></td></tr>
                      <?php endif; ?>
                    </tbody>
                  </table>
                </div>
              </div>
            </section>
            <section class="billing-tabpanel" id="billing-panel-history" role="tabpanel" aria-labelledby="billing-tab-history" hidden>
              <div class="billing-category-card">
                <div class="panel-header"><h2>Payment history</h2><span class="data-count"><?= count($payments) ?> payment<?= count($payments) === 1 ? '' : 's' ?></span></div>
                <div class="billing-category-search">
                  <?php client_search('payment-search', 'Find a payment', 'Search pet, payment method or date…', 'payment-body', 'payment-count', 'payment-empty'); ?>
                </div>
                <div class="table-wrap billing-table-wrap data-table-card<?= $payments ? '' : ' is-empty' ?>">
                  <table class="records-table appointment-table billing-payment-table">
                    <colgroup><col style="width:12%"><col style="width:20%"><col style="width:16%"><col style="width:16%"><col style="width:16%"><col style="width:20%"></colgroup>
                    <thead><tr><th>Payment</th><th>Date</th><th>Pet</th><th class="col-center">Method</th><th class="col-right">Amount</th><th>Status</th></tr></thead>
                    <tbody id="payment-body">
                      <?php if ($payments): ?>
                        <?php foreach ($payments as $i => $p): ?>
                          <tr data-search-item<?= $i % 2 ? ' class="alt"' : '' ?>><td data-label="Payment">#TRX-<?= (int) $p['payment_id'] ?></td><td data-label="Date"><?= e(date('M j, Y g:i A', strtotime($p['payment_date']))) ?></td><td data-label="Pet"><?= e($p['pet_name']) ?></td>
                            <td class="col-center" data-label="Method"><?= e($p['payment_method'] ?: '—') ?></td><td class="col-right col-money" data-label="Amount">₱<?= number_format((float) $p['amount_paid'], 2) ?></td>
                            <td data-label="Status"><span class="status <?= e(status_class($p['payment_status'])) ?>"><?= e($p['payment_status']) ?></span><?= $p['void_reason'] ? '<br><span class="hint">' . e($p['void_reason']) . '</span>' : '' ?></td></tr>
                        <?php endforeach; ?>
                        <tr class="empty-row" id="payment-empty" data-search-empty hidden><td colspan="6"><div class="empty-state-box"><strong>No payments match your search</strong><small>Try another pet, method or date.</small></div></td></tr>
                      <?php else: ?>
                        <tr class="appointment-empty-row"><td colspan="6"><div class="appointment-empty-state"><strong>No payments recorded</strong><span>Payments made at the front desk will appear here.</span></div></td></tr>
                      <?php endif; ?>
                    </tbody>
                  </table>
                </div>
              </div>
            </section>
          </div>
        </section>
        <style>
          .billing-workspace{height:min(760px,calc(100vh - 160px));min-height:560px;padding:12px;display:flex;flex-direction:column;box-sizing:border-box}
          .billing-summary{flex:none;margin:0;padding:2px 2px 12px;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
          .billing-summary .stat-card{min-width:0;min-height:96px;padding:15px 18px}
          .billing-tabs{flex:none;margin:0 2px;padding:3px 2px 12px;display:flex;align-items:center;gap:8px;overflow-x:auto;scrollbar-color:#b8d2e5 #eef5fa;scrollbar-width:thin}
          .billing-tabs button{min-height:38px;padding:9px 16px;flex:0 0 auto;color:#0b4c78;background:#e6f0f8;border:0;border-radius:999px;font:inherit;font-size:.8rem;font-weight:700;line-height:1.2;white-space:nowrap;cursor:pointer;transition:background-color .15s ease,color .15s ease}
          .billing-tabs button[aria-selected="true"]{color:#fff;background:#015b8c}
          .billing-tabs button:hover,.billing-tabs button:focus-visible{color:#fff;background:#01517d}
          .billing-tabs button:focus-visible{outline:3px solid rgba(2,132,199,.35);outline-offset:2px}
          .billing-panels{flex:1;min-height:0}
          .billing-tabpanel{height:100%;min-height:0}
          .billing-category-card{height:100%;min-height:0;display:flex;flex-direction:column;overflow:hidden;background:#fff;border:1px solid #cbdfee;border-radius:11px}
          .billing-category-card>.panel-header{flex:none;border-radius:0}
          .billing-category-search{flex:none;padding:11px 14px 0;background:#f2f8fc;border-bottom:1px solid #cbdfee}
          body.client-app .billing-category-search .client-search{margin:0 0 11px;align-items:end;flex-wrap:nowrap;gap:10px}
          body.client-app .billing-category-search .client-search label{min-width:0;flex:1 1 auto}
          body.client-app .billing-category-search .search-count{width:auto;flex:none;white-space:nowrap}
          body.client-app .billing-workspace .billing-table-wrap{flex:1;height:auto;min-height:0;max-height:none;margin:0;overflow-x:auto;overflow-y:scroll;overscroll-behavior:contain;border:0;border-radius:0;box-shadow:none;scrollbar-color:#8fb4cc #edf4f8;scrollbar-width:thin}
          .billing-table-wrap::-webkit-scrollbar{width:9px;height:9px}
          .billing-table-wrap::-webkit-scrollbar-track{background:#edf4f8}
          .billing-table-wrap::-webkit-scrollbar-thumb{background:#8fb4cc;border:2px solid #edf4f8;border-radius:999px}
          body.client-app .billing-workspace .billing-balance-table{width:100%;min-width:760px;table-layout:fixed}
          body.client-app .billing-workspace .billing-payment-table{width:100%;min-width:950px;table-layout:fixed}
          body.client-app .billing-workspace .billing-table-wrap.is-empty table{height:100%}
          body.client-app .billing-workspace .billing-table-wrap.is-empty tbody,
          body.client-app .billing-workspace .billing-table-wrap.is-empty .appointment-empty-row{height:100%}
          body.client-app .billing-workspace .billing-table-wrap.is-empty .appointment-empty-row td{height:100%;padding:0;background:#e6f1fb}
          body.client-app .billing-workspace .billing-table-wrap.is-empty .appointment-empty-state{height:100%;min-height:0;padding:24px;background:#e6f1fb;box-sizing:border-box}
          @media(max-width:760px){.billing-workspace{height:min(760px,calc(100vh - 140px));min-height:520px}.billing-summary{grid-template-columns:1fr;gap:8px;padding-bottom:10px}.billing-summary .stat-card{min-height:80px;padding:12px 15px}.billing-tabs{padding-bottom:10px}}
          @media(max-width:540px){body.client-app .billing-category-search .client-search{flex-wrap:wrap}body.client-app .billing-category-search .search-count{min-height:0}}
        </style>
        <script>
          (function () {
            var tabs = Array.prototype.slice.call(document.querySelectorAll('.billing-tabs [role="tab"]'));
            var panels = tabs.map(function (tab) {
              return document.getElementById(tab.getAttribute('aria-controls'));
            });
            function selectTab(index, moveFocus) {
              tabs.forEach(function (tab, tabIndex) {
                var selected = tabIndex === index;
                tab.setAttribute('aria-selected', selected ? 'true' : 'false');
                tab.tabIndex = selected ? 0 : -1;
                panels[tabIndex].hidden = !selected;
              });
              if (moveFocus) tabs[index].focus();
            }
            tabs.forEach(function (tab, index) {
              tab.addEventListener('click', function () { selectTab(index, false); });
              tab.addEventListener('keydown', function (event) {
                var nextIndex = index;
                if (event.key === 'ArrowRight') nextIndex = (index + 1) % tabs.length;
                else if (event.key === 'ArrowLeft') nextIndex = (index + tabs.length - 1) % tabs.length;
                else if (event.key === 'Home') nextIndex = 0;
                else if (event.key === 'End') nextIndex = tabs.length - 1;
                else return;
                event.preventDefault();
                selectTab(nextIndex, true);
              });
            });
          })();
        </script>
<?php client_footer($c);