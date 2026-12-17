<?php
declare(strict_types=1);

/**
 * Super admin Settings: same landing + focused section pattern as company Settings
 * (see settings_ui.php). Each section owns its own fields and its own Save.
 */

/** @return list<string> */
function admin_settings_section_keys(): array
{
    return ['currency', 'stock', 'logins', 'signups', 'alerts', 'otp', 'notifications', 'all'];
}

/**
 * Landing list groups (same shape settings_render_landing() reads).
 *
 * @return list<array{title:string, rows:list<array{key:string,label:string,icon:string,desc:string}>}>
 */
function admin_settings_landing_groups(): array
{
    return [
        [
            'title' => 'Money',
            'rows' => [
                ['key' => 'currency', 'label' => 'Currency', 'icon' => 'bank', 'desc' => 'Currency for Dashboard, Finances and System'],
                ['key' => 'stock', 'label' => 'Stock add-on', 'icon' => 'package', 'desc' => 'Add-on prices at checkout'],
            ],
        ],
        [
            'title' => 'Desk logins',
            'rows' => [
                ['key' => 'logins', 'label' => 'Default password', 'icon' => 'lock', 'desc' => 'Temporary password for new desk logins'],
                ['key' => 'signups', 'label' => 'Website sign-ups', 'icon' => 'user', 'desc' => 'Accept or pause register, demo and checkout forms'],
            ],
        ],
        [
            'title' => 'Alerts',
            'rows' => [
                ['key' => 'alerts', 'label' => 'Alert email', 'icon' => 'send', 'desc' => 'Where copies of alerts arrive'],
                ['key' => 'otp', 'label' => 'System OTP', 'icon' => 'mail', 'desc' => 'Create Account codes mailer status'],
                ['key' => 'notifications', 'label' => 'Notifications', 'icon' => 'bell', 'desc' => 'Bell, inbox badges and alerts on this device'],
            ],
        ],
    ];
}

function admin_settings_section_meta(string $key): ?array
{
    foreach (admin_settings_landing_groups() as $group) {
        foreach ($group['rows'] as $row) {
            if ($row['key'] === $key) {
                return $row;
            }
        }
    }
    if ($key === 'all') {
        return ['key' => 'all', 'label' => 'All Settings', 'icon' => 'settings', 'desc' => 'Every setting on one page'];
    }
    return null;
}

function admin_settings_normalize_section(?string $raw): string
{
    $key = strtolower(trim((string) $raw));
    $aliases = [
        'figures' => 'currency',
        'addon' => 'stock',
        'password' => 'logins',
        'desk' => 'logins',
        'register' => 'signups',
        'email' => 'alerts',
        'push' => 'notifications',
    ];
    $key = $aliases[$key] ?? $key;
    return in_array($key, admin_settings_section_keys(), true) ? $key : '';
}

function admin_settings_section_url(string $section = ''): string
{
    $section = admin_settings_normalize_section($section);
    return url('admin_settings.php' . ($section !== '' ? '?section=' . rawurlencode($section) : ''));
}

/**
 * Posted fields each Save owns. Fields not listed here are never touched by that Save.
 *
 * @return array<string, list<string>>
 */
function admin_settings_section_fields(): array
{
    return [
        'currency' => ['admin_currency'],
        'stock' => ['stock_addon_solo_ugx', 'stock_addon_multi_ugx'],
        'logins' => ['default_desk_password'],
        'signups' => ['signups_open'],
        'alerts' => ['alert_email'],
    ];
}

/** @return list<string> */
function admin_settings_owned_fields(string $section): array
{
    $map = admin_settings_section_fields();
    if ($section === 'all') {
        return array_merge(...array_values($map));
    }
    return $map[$section] ?? [];
}

/**
 * Validate the posted fields a section owns and return what to store.
 * Pure: reads only the arguments.
 *
 * @param array<string,mixed> $post
 * @param array{admin_currency:string,stock_addon_solo_ugx:int,stock_addon_multi_ugx:int,default_desk_password:string,signups_open:bool,alert_email:string} $current
 * @param list<string> $allowedCurrencies
 * @return array{error:string, save:array<string,string>}
 */
function admin_settings_collect(string $section, array $post, array $current, array $allowedCurrencies): array
{
    $owned = array_fill_keys(admin_settings_owned_fields($section), true);
    $save = [];
    if (isset($owned['admin_currency'])) {
        $picked = strtoupper(trim((string) ($post['admin_currency'] ?? '')));
        if (!in_array($picked, $allowedCurrencies, true)) {
            $picked = in_array($current['admin_currency'], $allowedCurrencies, true) ? $current['admin_currency'] : 'USD';
        }
        $save['admin_currency'] = $picked;
    }
    if (isset($owned['stock_addon_solo_ugx'])) {
        $save['stock_addon_solo_ugx'] = (string) max(0, (int) ($post['stock_addon_solo_ugx'] ?? 0));
    }
    if (isset($owned['stock_addon_multi_ugx'])) {
        $save['stock_addon_multi_ugx'] = (string) max(0, (int) ($post['stock_addon_multi_ugx'] ?? 0));
    }
    if (isset($owned['default_desk_password'])) {
        $pass = trim((string) ($post['default_desk_password'] ?? ''));
        if (strlen($pass) < 8) {
            return ['error' => 'The default desk password must be at least 8 characters.', 'save' => []];
        }
        $save['default_desk_password'] = $pass;
    }
    if (isset($owned['signups_open'])) {
        $save['signups_open'] = !empty($post['signups_open']) ? '1' : '0';
    }
    if (isset($owned['alert_email'])) {
        $mail = strtolower(trim((string) ($post['alert_email'] ?? '')));
        if ($mail !== '' && !filter_var($mail, FILTER_VALIDATE_EMAIL)) {
            return ['error' => 'Alert Gmail must be a valid email, or leave it blank.', 'save' => []];
        }
        $save['alert_email'] = $mail;
    }
    return ['error' => '', 'save' => $save];
}

/** Current platform values, keyed like the posted fields. */
function admin_settings_current(): array
{
    return [
        'admin_currency' => platform_currency(),
        'stock_addon_solo_ugx' => platform_setting_int('stock_addon_solo_ugx', 50000),
        'stock_addon_multi_ugx' => platform_setting_int('stock_addon_multi_ugx', 100000),
        'default_desk_password' => default_desk_password(),
        'signups_open' => platform_setting('signups_open', '1') !== '0',
        'alert_email' => platform_alert_email(),
    ];
}

/** Read-only snapshot at the top of the landing. */
function admin_settings_render_overview(array $v, bool $otpReady): void
{
    $money = static fn (int $n): string => number_format($n);
    $tiles = [
        ['Currency', (string) $v['admin_currency']],
        ['Stock add-on', 'UGX ' . $money((int) $v['stock_addon_solo_ugx']) . ' / ' . $money((int) $v['stock_addon_multi_ugx'])],
        ['Website sign-ups', $v['signups_open'] ? 'Open' : 'Paused'],
        ['Alert email', (string) $v['alert_email'] !== '' ? (string) $v['alert_email'] : 'Not set'],
        ['System OTP mail', $otpReady ? 'Ready' : 'Not ready'],
    ];
    ?>
<section class="card settings-overview" aria-label="Overview">
  <h2 class="settings-overview-title"><?= icon('reports', 16) ?>Overview</h2>
  <dl class="settings-overview-grid">
    <?php foreach ($tiles as [$label, $value]): ?>
      <div class="settings-overview-tile"><dt><?= h($label) ?></dt><dd><?= h($value) ?></dd></div>
    <?php endforeach; ?>
  </dl>
</section>
    <?php
}

/**
 * Field blocks. Each block is one section's form fields; "All Settings" renders them all.
 *
 * @param array<string,mixed> $v
 */
function admin_settings_render_block(string $block, array $v, array $ctx = []): void
{
    switch ($block) {
        case 'currency':
            ?>
  <div class="form-grid">
    <div>
      <label for="admin_currency">Currency for Dashboard, Finances and System</label>
      <select id="admin_currency" name="admin_currency">
        <?php foreach (pricing_currencies() as $code => $meta): ?>
          <option value="<?= h($code) ?>" <?= $v['admin_currency'] === $code ? 'selected' : '' ?>><?= h($code) ?> - <?= h((string) ($meta['name'] ?? $code)) ?></option>
        <?php endforeach; ?>
      </select>
      <p class="hint">Package fees and paid terms are converted into this currency for the super admin portal. Each company desk still bills in its own currency.</p>
    </div>
  </div>
            <?php
            return;
        case 'stock':
            ?>
  <div class="form-grid">
    <div>
      <label for="stock_addon_solo_ugx">Single-branch add-on (UGX)</label>
      <input id="stock_addon_solo_ugx" name="stock_addon_solo_ugx" type="number" min="0" step="1" required value="<?= (int) $v['stock_addon_solo_ugx'] ?>">
      <p class="hint">Charged on Start (one branch) when the buyer ticks stock management at checkout.</p>
    </div>
    <div>
      <label for="stock_addon_multi_ugx">More than one branch (UGX)</label>
      <input id="stock_addon_multi_ugx" name="stock_addon_multi_ugx" type="number" min="0" step="1" required value="<?= (int) $v['stock_addon_multi_ugx'] ?>">
      <p class="hint">Charged on Business and Pro, or any package with more than one branch.</p>
    </div>
  </div>
            <?php
            return;
        case 'logins':
            ?>
  <div class="form-grid">
    <div>
      <label for="default_desk_password">Default temporary password</label>
      <input id="default_desk_password" name="default_desk_password" required minlength="8" value="<?= h((string) $v['default_desk_password']) ?>">
      <p class="hint">Pre-filled when you create a desk login. You can still type a different password on the company page.</p>
    </div>
  </div>
            <?php
            return;
        case 'signups':
            ?>
  <div class="form-grid">
    <div>
      <label class="check" for="signups_open">
        <input id="signups_open" name="signups_open" type="checkbox" value="1" <?= !empty($v['signups_open']) ? 'checked' : '' ?>>
        Accept website register, demo and checkout forms
      </label>
      <p class="hint">Turn this off if you need to pause new public requests. Existing desks still sign in. You can still create companies here.</p>
    </div>
  </div>
            <?php
            return;
        case 'alerts':
            ?>
  <div class="form-grid">
    <div>
      <label for="alert_email">Alert email (where you want copies)</label>
      <input id="alert_email" name="alert_email" type="email" value="<?= h((string) $v['alert_email']) ?>" placeholder="you@gmail.com" autocomplete="off">
      <p class="hint">This is only a delivery address for password-reset alerts and copies of Vellisys letters - it does not connect Gmail or Yahoo for sending. Platform letters still leave from <?= h(product_email()) ?>.</p>
    </div>
  </div>
            <?php
            return;
        case 'otp':
            $ready = !empty($ctx['otp_ready']);
            $from = (string) ($ctx['otp_from'] ?? '');
            ?>
  <div>
    <p class="hint">Create Account codes are sent by the system mailer (direct SMTP), not Google and not the Vellisys letter queue. Configure <code>FOLIO_SMTP_*</code> in Dokploy, or optional <code>FOLIO_OTP_SMTP_*</code> for a dedicated OTP mailbox.</p>
    <p class="hint" style="margin-top:8px"><?= $ready
        ? ('System OTP mail is ready' . ($from !== '' ? ' (from ' . h($from) . ')' : '') . '.')
        : 'System OTP mail is not ready yet - set FOLIO_SMTP_USER / FOLIO_SMTP_PASS (or FOLIO_OTP_SMTP_*) on the host.' ?></p>
  </div>
            <?php
            return;
    }
}

function admin_settings_render_notifications(): void
{
    ?>
<section class="card settings-card" id="portal-notifications">
  <h2><?= icon('bell') ?>Portal notifications</h2>
  <p class="lede">New self-registrations, sign-ups, questions and renewals appear on the bell in the top bar with a count badge. Inbox items (Sign-ups, Questions, Feedback, Messages) also show number badges on the side-nav icons.</p>
  <p class="hint" style="padding:0 22px 18px;margin:0">Allow device notifications below so this phone or computer also receives push alerts when you are away from the portal.</p>
</section>
    <?php
    if (function_exists('render_push_settings_card')) {
        render_push_settings_card();
    }
}
