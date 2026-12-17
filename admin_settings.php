<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_platform();

$error = '';
$current = admin_settings_current();
$allowedCurrencies = array_keys(pricing_currencies());
$otpReady = function_exists('system_otp_mail_configured') && system_otp_mail_configured();
$otpAccount = $otpReady && function_exists('system_otp_mail_account') ? system_otp_mail_account() : null;
$otpFrom = is_array($otpAccount) ? (string) ($otpAccount['from_email'] ?? '') : '';

$view = admin_settings_normalize_section((string) ($_GET['section'] ?? ''));
$values = $current;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    // A post with no section is the old single form: treat it as All Settings.
    $saveSection = admin_settings_normalize_section((string) post('settings_section'));
    if ($saveSection === '') {
        $saveSection = 'all';
    }
    $res = admin_settings_collect($saveSection, $_POST, $current, $allowedCurrencies);
    if ($res['error'] !== '') {
        $error = $res['error'];
        $view = $saveSection;
        // Show what was typed, not the stored value, so nothing is lost on a validation error.
        foreach (admin_settings_owned_fields($saveSection) as $field) {
            if ($field === 'signups_open') {
                $values[$field] = !empty($_POST[$field]);
            } elseif (isset($_POST[$field]) && is_string($_POST[$field])) {
                $values[$field] = trim($_POST[$field]);
            }
        }
    } else {
        foreach ($res['save'] as $key => $val) {
            save_platform_setting($key, $val);
        }
        $meta = admin_settings_section_meta($saveSection);
        flash(($saveSection === 'all' ? 'Platform settings' : (string) ($meta['label'] ?? 'Settings')) . ' saved.');
        redirect($saveSection === 'all' && !isset($_POST['settings_section']) ? 'admin_settings.php' : 'admin_settings.php?section=' . $saveSection);
    }
}

$isHome = ($view === '');
$isAll = ($view === 'all');

layout_admin_start('Settings', $user);

if ($isHome):
    ?>
<div class="page-head settings-home-head">
  <div>
    <h1><?= icon('settings') ?>Settings</h1>
    <p class="lede">Amounts and defaults used across checkout and new desk logins. Desk logins themselves are edited on each company page. Tap a row to open that area.</p>
  </div>
</div>
    <?php if ($error): ?><p class="flash flash-err" style="margin:0 0 16px"><?= icon('alert', 16) ?><?= h($error) ?></p><?php endif; ?>
    <?php
    admin_settings_render_overview($values, $otpReady);
    settings_render_landing(admin_settings_landing_groups(), [
        'url' => static fn (string $key): string => admin_settings_section_url($key),
        'all_url' => admin_settings_section_url('all'),
        'legacy_hash' => false,
    ]);
    layout_end();
    return;
endif;

if ($isAll):
    ?>
<div class="page-head">
  <div>
    <a class="settings-back" href="<?= h(admin_settings_section_url('')) ?>" data-settings-home="<?= h(admin_settings_section_url('')) ?>"><?= icon('arrow-left', 18) ?><span>Settings</span></a>
    <h1><?= icon('settings') ?>All Settings</h1>
    <p class="lede">Every setting on one page. One Save at the bottom writes them all together.</p>
  </div>
</div>
    <?php
else:
    settings_render_section_head($view, admin_settings_section_meta($view), admin_settings_section_url(''));
endif;
?>

<?php if ($error): ?><p class="flash flash-err" style="margin:0 0 16px"><?= icon('alert', 16) ?><?= h($error) ?></p><?php endif; ?>

<div class="settings-layout settings-layout-focus">
  <div class="settings-stack">
    <?php if ($view === 'notifications'): ?>
      <?php admin_settings_render_notifications(); ?>
    <?php elseif ($view === 'otp'): ?>
      <section class="card settings-card" id="otp">
        <h2><?= icon('mail') ?>System OTP for Create Account</h2>
        <?php admin_settings_render_block('otp', $values, ['otp_ready' => $otpReady, 'otp_from' => $otpFrom]); ?>
      </section>
    <?php else: ?>
      <form class="card settings-card" method="post" action="<?= h(admin_settings_section_url($view)) ?>" id="<?= h($view) ?>">
        <?= csrf_field() ?>
        <?php if ($isAll): ?>
          <h2><?= icon('bank', 16) ?>Super admin figures</h2>
          <?php admin_settings_render_block('currency', $values); ?>
          <h2><?= icon('package', 16) ?>Stock add-on</h2>
          <?php admin_settings_render_block('stock', $values); ?>
          <h2><?= icon('lock', 16) ?>Desk logins</h2>
          <?php admin_settings_render_block('logins', $values); ?>
          <?php admin_settings_render_block('signups', $values); ?>
          <h2><?= icon('send', 16) ?>Where alerts arrive</h2>
          <?php admin_settings_render_block('alerts', $values); ?>
          <h2><?= icon('mail', 16) ?>System OTP for Create Account</h2>
          <?php admin_settings_render_block('otp', $values, ['otp_ready' => $otpReady, 'otp_from' => $otpFrom]); ?>
          <?php settings_render_save_row('all', 'settings'); ?>
        <?php else:
            $meta = admin_settings_section_meta($view) ?? ['label' => 'settings'];
            admin_settings_render_block($view, $values);
            settings_render_save_row($view, (string) $meta['label']);
        endif; ?>
      </form>
      <?php if ($isAll): ?>
        <?php admin_settings_render_notifications(); ?>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>
<?php layout_end(); ?>
