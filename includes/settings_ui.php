<?php
declare(strict_types=1);

/**
 * Company Settings: TikTok-style landing + focused section screens.
 */

/** @return list<string> */
function settings_section_keys(): array
{
    return [
        'account',
        'finances',
        'sms',
        'notifications',
        'staff',
        'appearance',
        'company',
        'tax',
        'bank',
        'documents',
        'templates',
        'printing',
        'import',
        'all',
    ];
}

/**
 * Branding / company columns touched by each saveable brand section.
 * Missing keys mean the section has no brand UPDATE (staff, finances, …).
 *
 * @return array<string, list<string>>
 */
function settings_section_brand_fields(): array
{
    return [
        'appearance' => [
            'brand_color', 'brand_accent', 'logo', 'signature_file',
        ],
        'company' => [
            'name', 'tagline', 'phone', 'email', 'website', 'city', 'address', 'timezone',
        ],
        'tax' => [
            'tin', 'vat_no', 'tax_name', 'tax_rate_percent', 'tax_default',
            'currency', 'fx_ugx_per_usd', 'prefix', 'number_format',
        ],
        'bank' => [
            'bank_name', 'account_name', 'account_number',
        ],
        'documents' => [
            'payment_note', 'invoice_comments', 'receipt_comments',
        ],
        'templates' => [
            'doc_template', 'doc_template_quotation', 'doc_template_invoice', 'doc_template_receipt',
            'logo_bg', 'tpl',
        ],
        'printing' => [
            'thermal_width_mm', 'thanks_message',
        ],
    ];
}

/**
 * Landing list: grouped rows (icon + label + chevron).
 *
 * @return list<array{title:string, rows:list<array{key:string,label:string,icon:string,desc:string}>}>
 */
function settings_landing_groups(): array
{
    return [
        [
            'title' => 'Business',
            'rows' => [
                ['key' => 'company', 'label' => 'Company', 'icon' => 'building', 'desc' => 'Name, address, phone, timezone'],
                ['key' => 'appearance', 'label' => 'Appearance', 'icon' => 'palette', 'desc' => 'Logo, colours, signature'],
                ['key' => 'tax', 'label' => 'Tax & currency', 'icon' => 'hash', 'desc' => 'TIN, tax rate, currency, prefixes'],
                ['key' => 'bank', 'label' => 'Bank', 'icon' => 'bank', 'desc' => 'Bank name and account details'],
            ],
        ],
        [
            'title' => 'Desk',
            'rows' => [
                ['key' => 'finances', 'label' => 'Finances', 'icon' => 'wallet', 'desc' => 'Subscription, Add time, EFRIS'],
                ['key' => 'staff', 'label' => 'Staff', 'icon' => 'user', 'desc' => 'Logins, access, branches'],
                ['key' => 'sms', 'label' => 'SMS', 'icon' => 'phone', 'desc' => 'Credits and Load SMS'],
                ['key' => 'notifications', 'label' => 'Notifications', 'icon' => 'bell', 'desc' => 'Alerts on this device'],
            ],
        ],
        [
            'title' => 'Documents',
            'rows' => [
                ['key' => 'documents', 'label' => 'Document copy', 'icon' => 'invoice', 'desc' => 'Payment notes and comments'],
                ['key' => 'templates', 'label' => 'Document designs', 'icon' => 'palette', 'desc' => 'Layouts and letter texts'],
                ['key' => 'printing', 'label' => 'Printing', 'icon' => 'print', 'desc' => 'Thermal paper width'],
            ],
        ],
        [
            'title' => 'Data',
            'rows' => [
                ['key' => 'import', 'label' => 'Bring in books', 'icon' => 'upload', 'desc' => 'Import clients and history'],
            ],
        ],
        [
            'title' => 'Account',
            'rows' => [
                ['key' => 'account', 'label' => 'Signed-in account', 'icon' => 'lock', 'desc' => 'Your password'],
            ],
        ],
    ];
}

function settings_section_meta(string $key): ?array
{
    foreach (settings_landing_groups() as $group) {
        foreach ($group['rows'] as $row) {
            if ($row['key'] === $key) {
                return $row;
            }
        }
    }
    if ($key === 'all') {
        return [
            'key' => 'all',
            'label' => 'All Settings',
            'icon' => 'settings',
            'desc' => 'Every setting on one page',
        ];
    }
    return null;
}

function settings_normalize_section(?string $raw): string
{
    $key = strtolower(trim((string) $raw));
    // Legacy aliases from old anchors / People label.
    $aliases = [
        'people' => 'staff',
        'person' => 'staff',
        'users' => 'staff',
        'subscription' => 'finances',
        'designs' => 'templates',
        'design' => 'templates',
        'letterhead' => 'appearance',
        'brand' => 'appearance',
        'alerts' => 'notifications',
        'push' => 'notifications',
        'thermal' => 'printing',
        'print' => 'printing',
        'books' => 'import',
    ];
    if (isset($aliases[$key])) {
        $key = $aliases[$key];
    }
    if ($key === '' || $key === 'home' || $key === 'index' || $key === 'menu') {
        return '';
    }
    return in_array($key, settings_section_keys(), true) ? $key : '';
}

function settings_section_url(string $section = '', array $extra = []): string
{
    $section = settings_normalize_section($section);
    $qs = $extra;
    if ($section !== '') {
        $qs['section'] = $section;
    }
    $path = 'settings.php';
    if ($qs) {
        $path .= '?' . http_build_query($qs);
    }
    return url($path);
}

function settings_is_brand_section(string $section): bool
{
    return array_key_exists($section, settings_section_brand_fields());
}

/**
 * Fill $_POST with existing brand values for fields this section does not own,
 * so a partial Save cannot wipe other columns.
 */
function settings_prepare_partial_brand_post(array $brand, string $section): void
{
    $section = settings_normalize_section($section);
    if ($section === '' || $section === 'all' || !settings_is_brand_section($section)) {
        return;
    }
    $owned = settings_section_brand_fields()[$section];
    $ownedMap = array_fill_keys($owned, true);

    $set = static function (string $key, mixed $value) use ($ownedMap): void {
        if (isset($ownedMap[$key])) {
            return;
        }
        if (is_array($value)) {
            $_POST[$key] = $value;
            return;
        }
        $_POST[$key] = (string) $value;
    };

    $set('name', (string) ($brand['name'] ?? ''));
    $set('tagline', (string) ($brand['tagline'] ?? ''));
    $set('tin', (string) ($brand['tin'] ?? ''));
    $set('vat_no', (string) ($brand['vat_no'] ?? ''));
    $set('address', (string) ($brand['address'] ?? ''));
    $set('city', (string) ($brand['city'] ?? ''));
    $set('phone', (string) ($brand['phone'] ?? ''));
    $set('email', (string) ($brand['email'] ?? ''));
    $set('website', (string) ($brand['website'] ?? ''));
    $set('bank_name', (string) ($brand['bank_name'] ?? ''));
    $set('account_name', (string) ($brand['account_name'] ?? ''));
    $set('account_number', (string) ($brand['account_number'] ?? ''));
    $set('brand_color', (string) ($brand['brand_color'] ?? '#82B440'));
    $set('brand_accent', (string) ($brand['brand_accent'] ?? '#C6A15B'));
    $set('prefix', (string) ($brand['prefix'] ?? 'OFG'));
    $set('payment_note', (string) ($brand['payment_note'] ?? ''));
    $set('invoice_comments', (string) ($brand['invoice_comments'] ?? ''));
    $set('receipt_comments', (string) ($brand['receipt_comments'] ?? ''));
    $set('thanks_message', (string) (($brand['thanks_message'] ?? '') !== '' ? $brand['thanks_message'] : 'Thank you'));
    $set('currency', (string) ($brand['currency'] ?? (function_exists('default_currency') ? default_currency() : 'UGX')));
    $set('fx_ugx_per_usd', (string) ($brand['fx_ugx_per_usd'] ?? ''));
    $set('doc_template', (string) ($brand['doc_template'] ?? 'folio'));
    foreach (['doc_template_quotation', 'doc_template_invoice', 'doc_template_receipt'] as $kindField) {
        $rawKind = trim((string) ($brand[$kindField] ?? ''));
        $set($kindField, $rawKind !== '' ? $rawKind : 'default');
    }
    $set('number_format', (string) ($brand['number_format'] ?? (function_exists('default_number_format') ? default_number_format() : '')));
    $set('tax_name', function_exists('company_tax_name') ? company_tax_name($brand) : (string) ($brand['tax_name'] ?? 'VAT'));
    $set(
        'tax_rate_percent',
        function_exists('company_tax_percent')
            ? rtrim(rtrim(number_format(company_tax_percent($brand), 4, '.', ''), '0'), '.')
            : (string) ($brand['tax_rate'] ?? '18')
    );
    // Checkboxes / radios not owned by this section must keep stored values.
    if (!isset($ownedMap['tax_default'])) {
        if (function_exists('company_tax_default') ? company_tax_default($brand) : !empty($brand['tax_default'])) {
            $_POST['tax_default'] = '1';
        } else {
            unset($_POST['tax_default']);
        }
    }
    if (!isset($ownedMap['logo_bg'])) {
        $_POST['logo_bg'] = !empty($brand['logo_bg']) ? '1' : '0';
    }
    if (!isset($ownedMap['thermal_width_mm'])) {
        $mm = function_exists('brand_thermal_width_mm') ? brand_thermal_width_mm($brand) : 58;
        $_POST['thermal_width_mm'] = (string) ($mm === 80 ? 80 : 58);
    }
    if (!isset($ownedMap['timezone'])) {
        $tz = function_exists('company_timezone_id') ? company_timezone_id() : (string) ($brand['timezone'] ?? 'Africa/Kampala');
        $_POST['timezone'] = $tz;
    }
    if (!isset($ownedMap['tpl'])) {
        $letters = function_exists('letter_templates') ? letter_templates(true) : [];
        $tplPost = [];
        foreach ($letters as $key => $tpl) {
            $tplPost[$key] = [
                'title' => (string) ($tpl['title'] ?? ''),
                'heading' => (string) ($tpl['heading'] ?? ''),
                'subject' => (string) ($tpl['subject'] ?? ''),
                'body' => (string) ($tpl['body'] ?? ''),
            ];
        }
        $_POST['tpl'] = $tplPost;
    }
}

function settings_redirect_section(string $section, array $extra = []): void
{
    redirect(settings_section_url($section, $extra));
}

/**
 * Grouped landing rows. Company Settings uses the defaults; Super admin Settings passes its own
 * groups, a row-URL builder and the All Settings URL.
 *
 * @param list<array{title:string, rows:list<array<string,string>>}>|null $groups
 * @param array{url?:callable, all_url?:string, legacy_hash?:bool, home_class?:string} $opts
 */
function settings_render_landing(?array $groups = null, array $opts = []): void
{
    $groups = $groups ?? settings_landing_groups();
    $rowUrl = $opts['url'] ?? static fn (string $key): string => settings_section_url($key);
    $allUrl = (string) ($opts['all_url'] ?? settings_section_url('all'));
    $legacyHash = $opts['legacy_hash'] ?? true;
    ?>
<div class="settings-home">
  <?php foreach ($groups as $group): ?>
    <section class="settings-group" aria-label="<?= h($group['title']) ?>">
      <h2 class="settings-group-title"><?= h($group['title']) ?></h2>
      <div class="settings-rows" role="list">
        <?php foreach ($group['rows'] as $row): ?>
          <a class="settings-row" role="listitem" href="<?= h($rowUrl($row['key'])) ?>">
            <span class="settings-row-icon" aria-hidden="true"><?= icon($row['icon'], 20) ?></span>
            <span class="settings-row-text">
              <span class="settings-row-label"><?= h($row['label']) ?></span>
              <?php if (($row['desc'] ?? '') !== ''): ?>
                <span class="settings-row-desc"><?= h($row['desc']) ?></span>
              <?php endif; ?>
            </span>
            <span class="settings-row-chevron" aria-hidden="true"><?= icon('chevron-right', 18) ?></span>
          </a>
        <?php endforeach; ?>
      </div>
    </section>
  <?php endforeach; ?>

  <section class="settings-group" aria-label="All Settings">
    <div class="settings-rows" role="list">
      <a class="settings-row settings-row-all" role="listitem" href="<?= h($allUrl) ?>">
        <span class="settings-row-icon" aria-hidden="true"><?= icon('settings', 20) ?></span>
        <span class="settings-row-text">
          <span class="settings-row-label">All Settings</span>
          <span class="settings-row-desc">Classic full page with one Save for everything</span>
        </span>
        <span class="settings-row-chevron" aria-hidden="true"><?= icon('chevron-right', 18) ?></span>
      </a>
    </div>
  </section>
</div>
<?php if ($legacyHash): ?>
<script>
(function () {
  // Old deep links settings.php#finances → focused section.
  var hash = (location.hash || '').replace(/^#/, '');
  if (!hash) return;
  var map = {
    account: 'account', finances: 'finances', sms: 'sms', efris: 'finances',
    notifications: 'notifications', people: 'staff', appearance: 'appearance',
    company: 'company', tax: 'tax', bank: 'bank', documents: 'documents',
    templates: 'templates', import: 'import', printing: 'printing'
  };
  var key = map[hash];
  if (!key) return;
  var base = <?= json_encode(url('settings.php'), JSON_UNESCAPED_SLASHES) ?>;
  location.replace(base + '?section=' + encodeURIComponent(key));
})();
</script>
<?php endif; ?>
    <?php
}

/** Per-section Save row (same markup on company and Super admin Settings). */
function settings_render_save_row(string $section, string $label): void
{
    echo '<input type="hidden" name="settings_section" value="' . h($section) . '">';
    echo '<div class="actions settings-section-save"><button class="btn" type="submit" name="action" value="save_brand">'
        . icon('check', 14) . 'Save ' . h($label)
        . '</button></div>';
}

function settings_render_section_head(string $section, ?array $meta = null, ?string $back = null): void
{
    $meta = $meta ?? settings_section_meta($section) ?: [
        'label' => 'Settings',
        'icon' => 'settings',
        'desc' => '',
    ];
    $back = $back ?? settings_section_url('');
    ?>
<div class="settings-subhead">
  <a class="settings-back" href="<?= h($back) ?>" data-settings-home="<?= h($back) ?>"><?= icon('arrow-left', 18) ?><span>Settings</span></a>
  <h1><?= icon((string) $meta['icon'], 22) ?><?= h((string) $meta['label']) ?></h1>
  <?php if (($meta['desc'] ?? '') !== ''): ?>
    <p class="lede"><?= h((string) $meta['desc']) ?></p>
  <?php endif; ?>
</div>
    <?php
}
