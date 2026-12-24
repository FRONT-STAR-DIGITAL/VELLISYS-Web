<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
if (function_exists('record_site_visit')) {
    record_site_visit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && ($user = current_user())) {
    if (($user['role'] ?? '') === 'platform') {
        redirect(platform_home());
    }
    if (($user['role'] ?? '') === 'sales_agent') {
        redirect(function_exists('sales_home') ? sales_home() : 'sales_home.php');
    }
    redirect(desk_safe_next((string) ($_GET['next'] ?? (function_exists('desk_home') ? desk_home() : 'dashboard.php'))));
}
$prefillEmail = strtolower(trim((string) ($_GET['email'] ?? '')));
if ($prefillEmail !== '' && !filter_var($prefillEmail, FILTER_VALIDATE_EMAIL)) {
    $prefillEmail = '';
}

$error = '';
$remember = true;
form_mark_open('login');
$pendingFlash = function_exists('flash') ? flash() : null;
if (is_array($pendingFlash) && trim((string) ($pendingFlash['text'] ?? '')) !== '') {
    $error = (string) $pendingFlash['text'];
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $remember = post('remember') === '1';
    if (!csrf_valid()) {
        $error = 'Please refresh this page and sign in again.';
    } elseif (form_is_spam('login', 0)) {
        $error = 'Please try again.';
    } elseif (login_rate_blocked(strtolower(post_plain('email', 190)))) {
        security_log('login_blocked', 'email=' . strtolower(post_plain('email', 190)));
        $error = login_rate_message();
    } elseif (attempt_login(strtolower(post_plain('email', 190)), post('password', '', 256))) {
        $user = current_user();
        login_rate_clear(strtolower(post_plain('email', 190)));
        if (($user['role'] ?? '') === 'platform') {
            security_log('login_ok', 'role=platform');
        }
        // Stay signed in until Sign out (durable cookie + DB session).
        remember_login(true);
        if (($user['role'] ?? '') === 'platform') {
            redirect(platform_home());
        }
        if (($user['role'] ?? '') === 'sales_agent') {
            redirect(function_exists('sales_home') ? sales_home() : 'sales_home.php');
        }
        $first = finish_member_first_login($user ?: []);
        $next = desk_safe_next(post('next') ?: (string) ($_GET['next'] ?? ''));
        if ($first) {
            $next = function_exists('desk_home') ? desk_home() : 'dashboard.php';
        }
        redirect($next);
    } else {
        login_rate_fail(strtolower(post_plain('email', 190)));
        security_log('login_fail', 'email=' . strtolower(post_plain('email', 190)));
        $error = login_fail_reason() ?: 'Those details did not match an account.';
    }
}

$adminEmail = platform_admin_email();
$adminPass = platform_admin_password();
$showDemoKeys = folio_is_local_dev_host();
$loginHelpTel = '+256779971024';
$loginHelpDisplay = '+256 779 971 024';
$loginHelpWa = 'https://wa.me/256779971024';
?>
<!DOCTYPE html>
<html lang="en" data-sw="<?= h(url('sw.js')) ?>" data-pwa-login="<?= h(url('login.php')) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title>Sign in · <?= h(product_name()) ?></title>
  <?php product_icons(); ?>
  <?php folio_landing_head(); ?>
</head>
<body class="gate gate-login">
<div class="gate-shell">
  <?php gate_art(
      'Manage your business documents in one place.',
      'Store, organize, and access your important documents securely - so you can focus on what moves your business forward.',
      '',
      [
          'heading_html' => 'Manage your<br>business documents<br><em>in one place.</em>',
      ]
  ); ?>
  <main class="gate-panel">
    <img class="gate-panel-mark" src="<?= h(product_v_mark_url()) ?>" alt="" decoding="async">
    <?php render_gate_home(); ?>
    <div class="gate-stack">
    <?php render_gate_card_mark(); ?>
    <form class="gate-box" method="post" action="<?= h(url('login.php')) ?>">
      <?= csrf_field() ?>
      <?= form_honeypot_field() ?>
      <?php if (desk_safe_next((string) ($_GET['next'] ?? post('next'))) !== 'dashboard.php' || post('next') !== ''): ?>
        <input type="hidden" name="next" value="<?= h(desk_safe_next((string) ($_GET['next'] ?? post('next')))) ?>">
      <?php endif; ?>
      <img class="gate-logo" src="<?= h(product_original_logo_url()) ?>" alt="<?= h(product_name()) ?>">
      <h2>Welcome back</h2>
      <p class="gate-lead">Sign in to your account to continue</p>
      <?php if ($error): ?><p class="lp-err"><?= h($error) ?></p><?php endif; ?>
      <label class="gate-field" for="email">Sign-in email</label>
      <div class="gate-control">
        <?= icon('mail', 18) ?>
        <input id="email" name="email" type="email" required maxlength="190" value="<?= h(post('email') ?: $prefillEmail) ?>" autocomplete="username" placeholder="you@company.com">
      </div>
      <label class="gate-field" for="password">Password</label>
      <div class="gate-control gate-pw">
        <?= icon('lock', 18) ?>
        <input id="password" name="password" type="password" required autocomplete="current-password" placeholder="Enter your password">
        <button class="pw-toggle" type="button" data-toggle-password aria-label="Show password" title="Show password" aria-pressed="false">
          <span data-eye><?= icon('eye', 16) ?></span>
          <span data-eye-off hidden><?= icon('eye-off', 16) ?></span>
        </button>
      </div>
      <div class="gate-row">
        <label class="gate-check">
          <input type="checkbox" name="remember" value="1" <?= $remember ? 'checked' : '' ?>>
          Stay signed in
        </label>
        <a class="gate-forgot" href="<?= h(url('forgot.php')) ?>">Forgot password?</a>
      </div>
      <button class="gate-submit" type="submit">Sign In <?= icon('arrow-right', 18) ?></button>
      <p class="gate-or"><span>or</span></p>
      <a class="gate-alt" href="<?= h(url('create_account.php')) ?>">Create Account - free Pro trial</a>
      <a class="gate-alt" href="<?= h(url('demo.php')) ?>" style="margin-top:10px">Book a demo</a>
      <?php if ($showDemoKeys): ?>
      <details class="gate-keys">
        <summary>Try a desk</summary>
        <p><strong>Vellisys super admin</strong> - companies and sign-ups</p>
        <code><?= h($adminEmail) ?></code>
        <code><?= h($adminPass) ?></code>
        <button type="button" class="lp-btn lp-btn-ghost" data-fill-login data-fill-email="<?= h($adminEmail) ?>" data-fill-password="<?= h($adminPass) ?>">Use super admin</button>
        <p><strong>Demo company desk</strong></p>
        <code>accounts@ofagros.org</code>
        <code>folio2026</code>
        <button type="button" class="lp-btn lp-btn-ghost" data-fill-login data-fill-email="accounts@ofagros.org" data-fill-password="folio2026">Use company admin</button>
        <p><strong>Ofagros desk login</strong></p>
        <code>desk@ofagros.org</code>
        <code>folio2026</code>
        <button type="button" class="lp-btn lp-btn-ghost" data-fill-login data-fill-email="desk@ofagros.org" data-fill-password="folio2026">Use desk login</button>
      </details>
      <?php endif; ?>
      <?php render_gate_legal(); ?>
    </form>
    </div>

    <aside class="gate-help" aria-labelledby="gate-help-title">
      <div class="gate-help-text">
        <h3 id="gate-help-title">Trouble logging in?</h3>
        <p>Call or WhatsApp us on <strong><?= h($loginHelpDisplay) ?></strong> and we will help you get into your portal.</p>
      </div>
      <div class="gate-help-actions">
        <a class="gate-help-btn gate-help-call" href="tel:<?= h($loginHelpTel) ?>"><?= icon('phone', 16) ?>Call</a>
        <a class="gate-help-btn gate-help-wa" href="<?= h($loginHelpWa) ?>" target="_blank" rel="noopener"><?= icon('whatsapp', 16) ?>WhatsApp</a>
      </div>
    </aside>

    <section class="gate-install" id="install" data-pwa-install>
      <p class="gate-install-kicker">Get the app</p>
      <h3>Install Vellisys</h3>
      <p>Put the app on your phone or computer. It opens on this sign-in page.</p>
      <button class="gate-submit gate-install-btn" type="button" data-pwa-install-btn>Install Vellisys</button>
      <p class="gate-install-note" data-pwa-ready hidden>Your browser is ready. Tap Install Vellisys to add it now.</p>
      <div class="gate-install-ios" data-pwa-ios hidden>
        <p><strong>iPhone and iPad</strong></p>
        <ol>
          <li>Stay on this sign-in page in <strong>Safari</strong>.</li>
          <li>Tap the <strong>Share</strong> button.</li>
          <li>Tap <strong>Add to Home Screen</strong>, then Add.</li>
          <li>Open the new Vellisys icon - it comes here, not to the landing page.</li>
        </ol>
      </div>
      <div class="gate-install-fallback" data-pwa-fallback hidden>
        <p><strong>Chrome, Edge, or Android</strong></p>
        <ol>
          <li>Tap <strong>Install Vellisys</strong> above when your browser offers it, or use Install app / Add to Home screen in the menu.</li>
          <li>Keep this sign-in page open while you install so the app starts here.</li>
        </ol>
        <p>On a Mac in Safari: File, then Add to Dock.</p>
      </div>
    </section>
  </main>
</div>
<?php public_float_widgets(); ?>
<script src="<?= h(asset('js/landing.js')) ?>" defer></script>
<script src="<?= h(asset('js/pwa.js')) ?>" defer></script>
<script src="<?= h(asset('js/push.js')) ?>" defer></script>
</body>
</html>
