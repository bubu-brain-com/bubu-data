<div class="tab-content">
  <section class="account-section" id="account-storage">
    <h2>Storage</h2>
    <div class="storage-bar storage-bar-large" role="meter" aria-label="Storage used" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= min(
        $storagePercent,
        100,
    ) ?>" aria-valuetext="<?= Security::e(
    ui_format_size($storageUsed) . ' of ' . ui_format_size($storageLimit),
) ?>">
      <div class="storage-fill" style="width:<?= min($storagePercent, 100) ?>%"></div>
    </div>
    <p><?= ui_format_size($storageUsed) ?> of <?= ui_format_size(
     $storageLimit,
 ) ?> used (<?= $storagePercent ?>%)</p>
    <p class="section-hint">Client connections are managed under <a href="dashboard.php?tab=agents#agent-connection">Agents</a>.</p>
  </section>
  <section class="account-section" id="account-password">
    <h2>Change password</h2>
    <form method="post" action="api.php" class="account-form">
      <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>"><input type="hidden" name="action" value="change_password">
      <div class="form-group"><label for="account-current-password">Current password</label><input type="password" name="old_password" required id="account-current-password" autocomplete="current-password"></div>
      <div class="form-group"><label for="account-new-password">New password</label><input type="password" name="new_password" required minlength="8" id="account-new-password" autocomplete="new-password" aria-describedby="new-password-hint"></div>
      <p class="field-hint" id="new-password-hint">Use at least eight characters and a password you do not use elsewhere.</p>
      <button type="submit" class="btn btn-primary">Update password</button>
    </form>
  </section>
  <section class="account-section" id="account-2fa">
    <h2>Two-factor authentication</h2>
    <p><?= !empty($customer['totp_secret'])
        ? 'Enabled. You use an authenticator code when signing in.'
        : 'Not set up. You will be asked to complete setup when you sign in.' ?></p>
    <form method="post" action="api.php" class="account-form" id="reset2FAForm">
      <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>"><input type="hidden" name="action" value="reset_2fa">
      <div class="form-group"><label for="account-disable-2fa-password">Confirm your password</label><input type="password" name="password" required id="account-disable-2fa-password" autocomplete="current-password"></div>
      <p class="field-hint">Resetting two-factor authentication starts a new authenticator setup. Keep access to your current account until setup is complete.</p>
      <button type="submit" class="btn btn-secondary" data-confirm="Reset two-factor authentication? You will need to set it up again.">Reset authenticator</button>
    </form>
  </section>
  <section class="account-section" id="account-audit">
    <h2>Activity</h2>
<?php
$auditPage = filter_var($_GET['audit_page'] ?? 0, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 0, 'max_range' => 2000],
]);
$auditPage = $auditPage === false ? 0 : $auditPage;
$auditError = '';
try {
    $auditFilters = Audit::filters($_GET);
} catch (DomainException $e) {
    $auditFilters = Audit::filters([]);
    $auditError = $e->getMessage();
}
$auditLog = Audit::listForCustomer($customer['id'], 51, $auditPage * 50, $auditFilters);
$auditMore = count($auditLog) > 50;
$auditLog = array_slice($auditLog, 0, 50);
$auditUrl = fn($page) => 'dashboard.php?' .
    http_build_query(['tab' => 'account', 'audit_page' => $page] + $auditFilters) .
    '#account-audit';
?>
    <p id="audit-history" class="section-hint">Page <?= $auditPage +
        1 ?> · Up to 50 entries · Time zone: <?= Security::e(date_default_timezone_get()) ?></p>
    <?php if ($auditError): ?><p role="alert" class="alert alert-error"><?= Security::e(
    $auditError,
) ?></p><?php endif; ?>
    <form method="get" class="audit-filters activity-filters">
      <input type="hidden" name="tab" value="account">
      <label>Action contains<input name="action" maxlength="100" value="<?= Security::e(
          $auditFilters['action'],
      ) ?>" placeholder="For example, upload"></label>
      <label>From<input type="text" inputmode="numeric" placeholder="YYYY-MM-DD" pattern="[0-9]{4}-[0-9]{2}-[0-9]{2}" name="from" value="<?= Security::e(
          $auditFilters['from'],
      ) ?>"></label>
      <label>To<input type="text" inputmode="numeric" placeholder="YYYY-MM-DD" pattern="[0-9]{4}-[0-9]{2}-[0-9]{2}" name="to" value="<?= Security::e(
          $auditFilters['to'],
      ) ?>"></label>
      <button class="btn btn-secondary" type="submit">Apply filters</button><a class="btn btn-secondary" href="dashboard.php?tab=account#account-audit">Reset</a>
    </form>
    <p><a class="btn btn-secondary" href="audit-download.php?<?= Security::e(
        http_build_query($auditFilters),
    ) ?>">Download CSV</a></p>
    <p class="section-hint">CSV exports contain up to 10,000 matching entries. Use a narrower date range for older activity.</p>
    <?php if (
        !$auditLog
    ): ?><div class="empty-state"><h3>No matching activity</h3><p>Change the filters or return after you have added files or connected an agent.</p></div>
    <?php else: ?>
    <table class="data-table" data-local-search="false"><caption class="sr-only">Account activity</caption><thead><tr><th scope="col">Action</th><th scope="col">Agent</th><th scope="col">Path</th><th scope="col">Time</th></tr></thead><tbody>
      <?php foreach ($auditLog as $entry): ?><tr><td><?= Security::e(
    $entry['action'],
) ?></td><td><?= Security::e($entry['agent_name'] ?? '—') ?></td><td><?= Security::e(
    $entry['path'],
) ?></td><td><?= date('M j, Y H:i:s', (int) $entry['timestamp']) ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
    <nav class="pagination" aria-label="Activity pages">
      <?php if ($auditPage > 0): ?><a class="btn btn-secondary" href="<?= Security::e(
    $auditUrl($auditPage - 1),
) ?>">Newer activity</a><?php endif; ?>
      <?php if (
          $auditMore &&
          $auditPage < 2000
      ): ?><a class="btn btn-secondary" href="<?= Security::e(
    $auditUrl($auditPage + 1),
) ?>">Older activity</a><?php endif; ?>
    </nav>
  </section>
</div>
