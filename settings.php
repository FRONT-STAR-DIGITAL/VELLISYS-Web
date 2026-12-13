<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_desk_admin();

$brand = branding();
$error = '';
$cid = current_company_id();
$deskCompany = db_one('SELECT * FROM companies WHERE id = ?', 'i', [$cid]);
$members = db_all('SELECT id, name, job_title, email, role, access, features, status, branch_id, created_at, last_seen_at FROM users WHERE company_id = ? ORDER BY role = \'admin\' DESC, id', 'i', [$cid]);
$seats = company_user_limit($deskCompany ?: null);
$used = company_seat_count($cid);
$editUserId = (int) ($_GET['edit'] ?? 0);
$editMember = $editUserId ? load_desk_user($cid, $editUserId) : null;

if (isset($_GET['import_template'])) {
    import_send_template((string) $_GET['import_template']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    if ($action === 'add_user') {
        $made = create_desk_user($cid, [
            'name' => post('user_name'),
            'email' => post('user_email'),
            'password' => post('user_password'),
            'job_title' => post('user_title'),
            'access' => post('user_access'),
            'features' => posted_user_features(post('user_access') === 'sales' ? 'sales' : 'books'),
            'branch_id' => post('user_branch'),
        ]);
        if (empty($made['ok'])) {
            $error = (string) ($made['error'] ?? 'Could not add that user.');
        } else {
            flash('Login created for ' . $made['email'] . '. Temporary password: ' . $made['password']);
            redirect(settings_section_url('staff'));
        }
    } elseif ($action === 'edit_user') {
        $uid = (int) post('user_id');
        $member = load_desk_user($cid, $uid);
        if (!$member) {
            $error = 'That user is not on this desk.';
        } else {
            $access = post('user_access') === 'sales' ? 'sales' : 'books';
            $saved = update_desk_user($cid, $uid, [
                'name' => post('user_name'),
                'email' => post('user_email'),
                'password' => post('user_password'),
                'job_title' => post('user_title'),
                'access' => $access,
                'features' => posted_user_features($access),
                'branch_id' => post('user_branch'),
            ]);
            if (empty($saved['ok'])) {
                $error = (string) ($saved['error'] ?? 'Could not save that user.');
            } else {
                flash('User updated: ' . $saved['email'] . '.');
                redirect(settings_section_url('staff'));
            }
        }
    } elseif ($action === 'suspend_user' || $action === 'restore_user') {
        $uid = (int) post('user_id');
        $saved = set_desk_user_suspended($cid, $uid, $action === 'suspend_user');
        if (empty($saved['ok'])) {
            $error = (string) ($saved['error'] ?? 'Could not change that login.');
        } else {
            flash($saved['status'] === 'suspended' ? ($saved['email'] . ' is suspended and cannot sign in.') : ($saved['email'] . ' can sign in again.'));
            redirect(settings_section_url('staff'));
        }
    } elseif ($action === 'delete_user') {
        $uid = (int) post('user_id');
        $saved = delete_desk_user($cid, $uid, (int) $user['id']);
        if (empty($saved['ok'])) {
            $error = (string) ($saved['error'] ?? 'Could not delete that user.');
        } else {
            flash('Deleted login ' . $saved['email'] . '.');
            redirect(settings_section_url('staff'));
        }
    } elseif ($action === 'save_user_access') {
        $uid = (int) post('user_id');
        $member = db_one('SELECT * FROM users WHERE id = ? AND company_id = ?', 'ii', [$uid, $cid]);
        $access = post('user_access') === 'sales' ? 'sales' : 'books';
        if (!$member) {
            $error = 'That user is not on this desk.';
        } elseif (($member['role'] ?? '') === 'admin') {
            $error = 'The company admin already has every desk page.';
        } else {
            $feat = posted_user_features($access);
            db_exec('UPDATE users SET access=?, features=? WHERE id=? AND company_id=?', 'ssii', [$access, json_encode($feat, JSON_UNESCAPED_UNICODE), $uid, $cid]);
            flash('Access updated for ' . $member['email'] . '.');
            redirect(settings_section_url('staff'));
        }
    } elseif ($action === 'reset_password') {
        $uid = (int) post('user_id');
        $member = db_one('SELECT * FROM users WHERE id = ? AND company_id = ?', 'ii', [$uid, $cid]);
        $newPass = post('new_password');
        if (!$member) {
            $error = 'That user is not on this desk.';
        } elseif (strlen($newPass) < 8) {
            $error = 'Password must be at least 8 characters.';
        } else {
            db_exec('UPDATE users SET password_hash = ? WHERE id = ?', 'si', [password_hash($newPass, PASSWORD_DEFAULT), $uid]);
            flash('Password updated for ' . $member['email'] . '.');
            redirect(settings_section_url('staff'));
        }
    } elseif ($action === 'assign_branch') {
        $uid = (int) post('user_id');
        if (company_branches_enabled() && assign_user_branch($uid, post('user_branch'))) {
            flash('Branch updated.');
            redirect(settings_section_url('staff'));
        } else {
            $error = 'Could not assign that branch.';
        }
    } elseif ($action === 'save_signature') {
        $wantsJson = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
            || post('ajax') === '1';
        try {
            // No truncate: retina canvas PNGs exceed 900k chars and used to corrupt on cut.
            save_company_signature_png((string) ($_POST['signature_data'] ?? ''));
            if ($wantsJson) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => true, 'url' => company_signature_url()], JSON_UNESCAPED_SLASHES);
                exit;
            }
            flash('Signature approved.');
            redirect(settings_section_url('appearance'));
        } catch (Throwable $e) {
            if ($wantsJson) {
                header('Content-Type: application/json; charset=utf-8');
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
                exit;
            }
            $error = $e->getMessage();
        }
    } elseif ($action === 'upload_signature') {
        try {
            save_company_signature_upload($_FILES['signature_file'] ?? []);
            flash('Signature image saved.');
            redirect(settings_section_url('appearance'));
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    } elseif ($action === 'clear_signature') {
        $wantsJson = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
            || post('ajax') === '1';
        clear_company_signature();
        if ($wantsJson) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => true]);
            exit;
        }
        flash('Signature cleared. Draw it again to approve.');
        redirect(settings_section_url('appearance'));
    } elseif ($action === 'clear_logo') {
        if (function_exists('clear_company_logo')) {
            clear_company_logo();
        }
        flash('Logo removed. Sheets use the company name until you upload another.');
        redirect(settings_section_url('appearance'));
    } elseif ($action === 'add_time_pay') {
        // Early (or expired) renewal: days stack on remaining time via apply_company_renewal_payment.
        $co = db_one('SELECT * FROM companies WHERE id = ?', 'i', [$cid]) ?: $deskCompany;
        if (!$co) {
            $error = 'Company not found.';
        } elseif (!function_exists('company_start_renewal_checkout')) {
            $error = 'Payment is unavailable right now.';
        } else {
            $days = (int) post('renew_days');
            $pay = company_start_renewal_checkout($co, $user, $days);
            if (empty($pay['ok']) || trim((string) ($pay['redirect'] ?? '')) === '') {
                $error = (string) ($pay['error'] ?? 'Pesapal did not open. Try again or call support.');
            } else {
                redirect((string) $pay['redirect']);
            }
        }
    } elseif ($action === 'recheck_add_time') {
        if (function_exists('company_renewal_recheck_pending')) {
            $re = company_renewal_recheck_pending($cid);
            if ($re['paid'] > 0) {
                flash('Payment confirmed. Extra time was added to this desk.', 'ok');
            } elseif ($re['checked'] > 0) {
                flash('No new Pesapal confirmation yet. If you paid, wait a minute and check again.', 'ok');
            } else {
                flash('No pending Add time payment to check.', 'ok');
            }
        }
        redirect(settings_section_url('finances'));
    } elseif ($action === '' || $action === 'save_brand') {
    $saveSection = settings_normalize_section((string) post('settings_section'));
    if ($saveSection === '') {
        $saveSection = 'all';
    }
    // Partial section save: fill missing brand fields from stored values so other sections stay intact.
    if ($saveSection !== 'all' && function_exists('settings_prepare_partial_brand_post')) {
        settings_prepare_partial_brand_post($brand, $saveSection);
    }
    // Logo / signature uploads only when Appearance (or All) is being saved.
    $allowLogoUpload = ($saveSection === 'all' || $saveSection === 'appearance');
    $color = parse_hex_color(post('brand_color'), '#82B440');
    $accent = parse_hex_color(post('brand_accent'), '#C6A15B');
    $deep = hex_shade($color, 0.52);
    $logoPath = (string) ($brand['logo_path'] ?? '');
    if ($allowLogoUpload) {
        $taken = branding_take_logo_upload($cid);
        if (empty($taken['ok'])) {
            $error = (string) ($taken['error'] ?? 'Could not save the logo file.');
        } elseif (!empty($taken['path'])) {
            $logoPath = $taken['path'];
        }
    }
    // Same form as logo - honour a chosen signature file when Appearance/All is saved.
    $sigErr = (int) ($_FILES['signature_file']['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($allowLogoUpload && $error === '' && $sigErr !== UPLOAD_ERR_NO_FILE && !empty($_FILES['signature_file']['tmp_name'])) {
        try {
            save_company_signature_upload($_FILES['signature_file']);
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
    if ($error === '') {
        $thanksMsg = trim((string) post('thanks_message'));
        if ($thanksMsg === '') {
            $thanksMsg = 'Thank you';
        }
        $thanksMsg = mb_substr($thanksMsg, 0, 120);
        $thermalWidthMm = (int) post('thermal_width_mm') === 80 ? 80 : 58;
        // Cap to column widths so long phones / fields never fatal the whole settings save.
        $brandName = mb_substr(post('name'), 0, 160);
        $brandTagline = mb_substr(trim((string) post('tagline')), 0, 180);
        $brandTin = mb_substr(post('tin'), 0, 40);
        $brandVat = mb_substr(post('vat_no'), 0, 40);
        $brandAddress = mb_substr(post('address'), 0, 255);
        $brandCity = mb_substr(post('city'), 0, 120);
        $brandPhone = mb_substr(post('phone'), 0, 190);
        $brandEmail = mb_substr(post('email'), 0, 190);
        $brandWebsite = mb_substr(post('website'), 0, 190);
        $brandBank = mb_substr(post('bank_name'), 0, 120);
        $brandAcctName = mb_substr(post('account_name'), 0, 160);
        $brandAcctNo = mb_substr(post('account_number'), 0, 80);
        $brandPrefix = mb_substr(strtoupper(post('prefix') ?: 'OFG'), 0, 12);
        $pickTpl = static function (string $field) : string {
            $raw = trim((string) post($field));
            if ($raw === '' || $raw === 'default' || !array_key_exists($raw, doc_templates())) {
                return '';
            }
            return $raw;
        };
        $overallTpl = array_key_exists(post('doc_template'), doc_templates()) ? post('doc_template') : 'folio';
        $quoteTpl = $pickTpl('doc_template_quotation');
        $invoiceTpl = $pickTpl('doc_template_invoice');
        $receiptTpl = $pickTpl('doc_template_receipt');
        try {
        $hasKindTpl = function_exists('db_has_column')
            && db_has_column(db(), 'branding', 'doc_template_quotation')
            && db_has_column(db(), 'branding', 'doc_template_invoice')
            && db_has_column(db(), 'branding', 'doc_template_receipt');
        if ($hasKindTpl) {
            db_exec(
                'UPDATE branding SET name=?, tagline=?, tin=?, vat_no=?, address=?, city=?, phone=?, email=?, website=?, bank_name=?, account_name=?, account_number=?, brand_color=?, brand_accent=?, brand_deep=?, logo_path=?, prefix=?, payment_note=?, invoice_comments=?, receipt_comments=?, thanks_message=?, currency=?, fx_ugx_per_usd=?, letter_templates=?, doc_template=?, doc_template_quotation=?, doc_template_invoice=?, doc_template_receipt=?, number_format=?, logo_bg=?, tax_name=?, tax_rate=?, tax_default=? WHERE company_id=?',
                'ssssssssssssssssssssssdssssssisdii',
                [
                    $brandName,
                    $brandTagline,
                    $brandTin,
                    $brandVat,
                    $brandAddress,
                    $brandCity,
                    $brandPhone,
                    $brandEmail,
                    $brandWebsite,
                    $brandBank,
                    $brandAcctName,
                    $brandAcctNo,
                    $color,
                    $accent,
                    $deep,
                    $logoPath,
                    $brandPrefix,
                    post('payment_note'),
                    post('invoice_comments'),
                    post('receipt_comments'),
                    $thanksMsg,
                    posted_currency('currency', default_currency()),
                    parse_fx_rate(post('fx_ugx_per_usd')),
                    encode_letter_templates(isset($_POST['tpl']) && is_array($_POST['tpl']) ? $_POST['tpl'] : []),
                    $overallTpl,
                    $quoteTpl,
                    $invoiceTpl,
                    $receiptTpl,
                    sanitize_number_format(post('number_format')),
                    (isset($_POST['logo_bg']) && (is_array($_POST['logo_bg']) ? in_array('1', $_POST['logo_bg'], true) : (string) $_POST['logo_bg'] === '1')) ? 1 : 0,
                    sanitize_tax_name(post('tax_name')),
                    parse_tax_rate_percent(post('tax_rate_percent'), company_tax_percent()),
                    post('tax_default') === '1' ? 1 : 0,
                    current_company_id(),
                ]
            );
        } else {
            db_exec(
                'UPDATE branding SET name=?, tagline=?, tin=?, vat_no=?, address=?, city=?, phone=?, email=?, website=?, bank_name=?, account_name=?, account_number=?, brand_color=?, brand_accent=?, brand_deep=?, logo_path=?, prefix=?, payment_note=?, invoice_comments=?, receipt_comments=?, thanks_message=?, currency=?, fx_ugx_per_usd=?, letter_templates=?, doc_template=?, number_format=?, logo_bg=?, tax_name=?, tax_rate=?, tax_default=? WHERE company_id=?',
                'ssssssssssssssssssssssdsssisdii',
                [
                    $brandName,
                    $brandTagline,
                    $brandTin,
                    $brandVat,
                    $brandAddress,
                    $brandCity,
                    $brandPhone,
                    $brandEmail,
                    $brandWebsite,
                    $brandBank,
                    $brandAcctName,
                    $brandAcctNo,
                    $color,
                    $accent,
                    $deep,
                    $logoPath,
                    $brandPrefix,
                    post('payment_note'),
                    post('invoice_comments'),
                    post('receipt_comments'),
                    $thanksMsg,
                    posted_currency('currency', default_currency()),
                    parse_fx_rate(post('fx_ugx_per_usd')),
                    encode_letter_templates(isset($_POST['tpl']) && is_array($_POST['tpl']) ? $_POST['tpl'] : []),
                    $overallTpl,
                    sanitize_number_format(post('number_format')),
                    (isset($_POST['logo_bg']) && (is_array($_POST['logo_bg']) ? in_array('1', $_POST['logo_bg'], true) : (string) $_POST['logo_bg'] === '1')) ? 1 : 0,
                    sanitize_tax_name(post('tax_name')),
                    parse_tax_rate_percent(post('tax_rate_percent'), company_tax_percent()),
                    post('tax_default') === '1' ? 1 : 0,
                    current_company_id(),
                ]
            );
        }
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            if (stripos($msg, 'Data too long') !== false || stripos($msg, 'phone') !== false) {
                $error = 'One of the company fields is too long. Shorten the phone or address and try again.';
            } else {
                $error = 'Could not save settings. ' . $msg;
            }
        }
    }
    if ($error === '') {
        $tpl = array_key_exists(post('doc_template'), doc_templates()) ? post('doc_template') : 'folio';
        if (isset($thermalWidthMm) && ($saveSection === 'all' || $saveSection === 'printing')
            && function_exists('db_has_column') && db_has_column(db(), 'branding', 'thermal_width_mm')) {
            db_exec(
                'UPDATE branding SET thermal_width_mm = ? WHERE company_id = ?',
                'ii',
                [$thermalWidthMm, current_company_id()]
            );
        }
        // Do not rewrite every document's design - overall + per-kind defaults apply to new sheets.
        branding(true);
        if (function_exists('document_pdf_cache_clear_company')) {
            document_pdf_cache_clear_company($cid);
        }
        $tz = company_timezone_id();
        if (($saveSection === 'all' || $saveSection === 'company') && db_has_column(db(), 'companies', 'timezone')) {
            $tz = sanitize_company_timezone(post('timezone'));
            db_exec('UPDATE companies SET timezone = ? WHERE id = ?', 'si', [$tz, current_company_id()]);
            current_company(true);
            apply_desk_timezone();
        }
        unset($_SESSION['branding_welcome']);
        mark_branding_saved($cid, $user);
        flash('Settings saved. Desk dates use ' . str_replace('_', ' ', $tz) . '. New documents use your designs by type; existing sheets keep their own layout. USD converts at your ' . default_currency() . ' rate.');
        if (function_exists('record_company_activity')) {
            record_company_activity('settings', 'Letterhead and colours saved', [
                'detail' => 'Document layout ' . $tpl,
                'href' => 'settings.php',
            ]);
        }
        redirect(settings_section_url($saveSection === 'all' ? 'all' : $saveSection));
    }
    }
    if ($action === 'dismiss_welcome') {
        unset($_SESSION['branding_welcome']);
        redirect(settings_section_url(''));
    } elseif ($action === 'import_history') {
        $kind = post('import_kind');
        $file = $_FILES['import_file'] ?? [];
        if (!isset(import_kinds()[$kind])) {
            $error = 'Choose which template you are uploading: clients, documents, receipts, sales'
                . (company_stock_enabled() ? ' or stock.' : '.');
        } elseif (empty($file['tmp_name']) || !is_uploaded_file((string) $file['tmp_name'])) {
            $error = 'Choose the filled Excel or CSV file to upload.';
        } elseif ((int) ($file['size'] ?? 0) > 20 * 1024 * 1024) {
            $error = 'That file is larger than 20 MB. Split the sheet and upload again.';
        } else {
            $res = import_run($kind, (string) $file['tmp_name'], (string) ($file['name'] ?? 'upload.xlsx'));
            if (empty($res['ok'])) {
                $error = (string) ($res['error'] ?? 'Could not import that file.');
            } else {
                flash(import_flash_message($res));
                redirect(settings_section_url('import'));
            }
        }
        if ($error !== '') {
            flash($error, 'err');
            redirect(settings_section_url('import'));
        }
    }
}

$b = branding();
$settingsLogo = logo_url($b);
$settingsView = settings_normalize_section((string) ($_GET['section'] ?? ''));
if ($editUserId > 0 && $settingsView === '') {
    $settingsView = 'staff';
}
$settingsIsHome = ($settingsView === '');
$settingsIsAll = ($settingsView === 'all');
$settingsShow = static function (string $id) use ($settingsView, $settingsIsAll): bool {
    return $settingsIsAll || $settingsView === $id;
};
$settingsBrandOpen = false;
$settings_save = static function () use (&$settingsView, $settingsIsAll): void {
    $sec = $settingsIsAll ? 'all' : $settingsView;
    $meta = function_exists('settings_section_meta') ? settings_section_meta($sec) : null;
    $label = $sec === 'all' ? 'settings' : (string) (($meta['label'] ?? '') !== '' ? $meta['label'] : 'settings');
    echo '<input type="hidden" name="settings_section" value="' . h($sec) . '">';
    echo '<div class="actions settings-section-save"><button class="btn" type="submit" name="action" value="save_brand">'
        . icon('check', 14) . 'Save ' . h($label)
        . '</button></div>';
};
layout_start('Settings', $user);
if ($settingsIsHome) {
    ?>
<div class="page-head settings-home-head">
  <div>
    <h1><?= icon('settings') ?>Settings</h1>
    <p class="lede">Company letterhead, staff, finances, SMS, and printing. Tap a row to open that area.</p>
  </div>
</div>
<?php if ($error): ?><p class="flash flash-err" style="margin:0 0 16px"><?= icon('alert', 16) ?><?= h($error) ?></p><?php endif; ?>
<?php settings_render_landing(); ?>
    <?php
    layout_end();
    return;
}
if ($settingsIsAll) {
    ?>
<div class="page-head">
  <div>
    <a class="settings-back" href="<?= h(settings_section_url('')) ?>" data-settings-home="<?= h(settings_section_url('')) ?>"><?= icon('arrow-left', 18) ?><span>Settings</span></a>
    <h1><?= icon('settings') ?>All Settings</h1>
    <p class="lede">Every setting on one page. One Save at the bottom writes letterhead, colours, tax, bank, designs and printing together.</p>
  </div>
</div>
    <?php
} else {
    settings_render_section_head($settingsView);
}
?>

<?php if ($error): ?><p class="flash flash-err" style="margin:0 0 16px"><?= icon('alert', 16) ?><?= h($error) ?></p><?php endif; ?>

<div class="settings-layout<?= $settingsIsAll ? '' : ' settings-layout-focus' ?>">
  <?php if ($settingsIsAll): ?>
  <aside class="settings-toc">
    <a href="#account"><?= icon('lock', 16) ?>Account</a>
    <a href="#finances"><?= icon('wallet', 16) ?>Finances</a>
    <a href="#sms"><?= icon('phone', 16) ?>SMS</a>
    <a href="#notifications"><?= icon('bell', 16) ?>Notifications</a>
    <a href="#people"><?= icon('user', 16) ?>Staff</a>
    <a href="#appearance"><?= icon('palette', 16) ?>Appearance</a>
    <a href="#company"><?= icon('building', 16) ?>Company</a>
    <a href="#tax"><?= icon('hash', 16) ?>Tax</a>
    <a href="#bank"><?= icon('bank', 16) ?>Bank</a>
    <a href="#documents"><?= icon('invoice', 16) ?>Documents</a>
    <a href="#templates"><?= icon('palette', 16) ?>Templates</a>
    <a href="#printing"><?= icon('print', 16) ?>Printing</a>
    <a href="#import"><?= icon('upload', 16) ?>Bring in books</a>
  </aside>
  <?php endif; ?>

  <div class="settings-stack">
    <?php if ($settingsShow('account')): ?>
    <section class="card settings-card" id="account">
      <h2><?= icon('lock') ?>Signed-in account</h2>
      <p class="lede">This is who is using the desk. Change your own password below.</p>
      <div class="account-chip">
        <?= icon('user', 22) ?>
        <div>
          <strong><?= h($user['name']) ?></strong>
          <span><?= h($user['email']) ?><?= !empty($user['job_title']) ? ' · ' . h((string) $user['job_title']) : '' ?></span>
        </div>
      </div>
      <div class="settings-account-actions">
        <a class="btn sm" href="<?= h(url('account.php')) ?>"><?= icon('lock', 14) ?>Change my password</a>
      </div>
    </section>
    <?php endif; ?>

    <?php
      $financeCo = db_one('SELECT * FROM companies WHERE id = ?', 'i', [current_company_id()]);
      $deskStatus = function_exists('company_desk_status_summary')
          ? company_desk_status_summary($financeCo ?: [])
          : ['key' => 'unknown', 'label' => 'Unknown', 'detail' => '', 'tone' => 'muted'];
      $feeCur = $financeCo ? company_fee_currency($financeCo) : default_currency();
      $feeAmount = $financeCo ? company_fee_amount($financeCo) : 0.0;
      $feePaid = $financeCo ? company_fee_paid($financeCo) : 0.0;
      $feeBalance = $financeCo ? company_fee_balance($financeCo) : 0.0;
      $isTestingDesk = $financeCo && function_exists('company_is_testing') && company_is_testing($financeCo);
      $expiresOn = $financeCo ? company_expires_on($financeCo) : null;
      $timeLeft = $financeCo ? company_remaining_phrase($financeCo) : 'No paid term set';
      $timeUsed = $financeCo
          ? (function_exists('company_used_phrase') ? company_used_phrase($financeCo) : 'Not started')
          : 'Not started';
      $expiryWhen = $financeCo ? company_expiry_date_label($financeCo) : 'Expiry not set';
      $expiryState = $financeCo ? company_expiry_state($financeCo) : 'none';
      $paidFrom = trim((string) ($financeCo['paid_from'] ?? ''));
      $testingLeft = ($isTestingDesk && function_exists('company_testing_remaining_label'))
          ? company_testing_remaining_label($financeCo)
          : '';
      $testingExp = ($isTestingDesk && function_exists('company_testing_expires_at'))
          ? company_testing_expires_at($financeCo)
          : null;
    ?>
    <?php if ($settingsShow('finances')): ?>
    <section class="card settings-card" id="finances">
      <h2><?= icon('wallet') ?>Finances</h2>
      <p class="lede">What this desk has paid Vellisys for the system, what is still owed, and when access ends. Status shows whether you are on testing or already onboarded.</p>

      <div class="finance-status finance-status-<?= h((string) ($deskStatus['tone'] ?? 'muted')) ?>">
        <span class="finance-status-pill"><?= h((string) ($deskStatus['label'] ?? 'Unknown')) ?></span>
        <p class="finance-status-detail"><?= h((string) ($deskStatus['detail'] ?? '')) ?></p>
      </div>

      <?php if ($financeCo && function_exists('company_efris_enabled') && company_efris_enabled($financeCo)): ?>
        <div class="account-chip" style="margin:12px 0" id="efris">
          <?= icon('hash', 22) ?>
          <div>
            <strong>EFRIS</strong>
            <span>Enabled by Vellisys · fiscal marks show on eligible invoices and sale receipts</span>
          </div>
        </div>
      <?php endif; ?>

      <?php if ($isTestingDesk): ?>
        <div class="finance-metrics">
          <div>
            <span>Status</span>
            <strong>On testing</strong>
          </div>
          <div>
            <span>Time left on testing</span>
            <strong><?= h($testingLeft !== '' ? $testingLeft : 'No end date') ?></strong>
          </div>
          <div>
            <span>Testing ends</span>
            <strong><?= h($testingExp ? format_date($testingExp->format('Y-m-d')) : 'Not set') ?></strong>
          </div>
          <div>
            <span>System fee</span>
            <strong>Waived while testing</strong>
          </div>
        </div>
        <p class="hint">While you are on testing, Vellisys does not charge the paid term above. When you are onboarded, this page shows the fee, amount paid, balance and expiry.</p>
      <?php else: ?>
        <div class="finance-metrics">
          <div>
            <span>Amount paid</span>
            <strong><?= h(money($feePaid, $feeCur)) ?></strong>
          </div>
          <div>
            <span>Fee for this term</span>
            <strong><?= h(money($feeAmount, $feeCur)) ?></strong>
          </div>
          <div>
            <span>Balance</span>
            <strong class="<?= $feeBalance > 0.009 ? 'finance-owe' : '' ?>"><?= h(money($feeBalance, $feeCur)) ?></strong>
          </div>
          <div>
            <span>Quoted term</span>
            <strong><?php
              $quoted = (float) ($financeCo['paid_term'] ?? 0);
              $qUnit = normalize_paid_unit((string) ($financeCo['paid_unit'] ?? 'months'));
              if ($quoted > 0) {
                  $qWord = match ($qUnit) {
                      'weeks' => abs($quoted - 1) < 0.001 ? 'week' : 'weeks',
                      'years' => abs($quoted - 1) < 0.001 ? 'year' : 'years',
                      default => abs($quoted - 1) < 0.001 ? 'month' : 'months',
                  };
                  echo h(format_paid_term_number($quoted) . ' ' . $qWord);
              } else {
                  echo 'Not set';
              }
            ?></strong>
          </div>
          <div>
            <span>Activated time</span>
            <strong><?= h($financeCo ? company_activated_term_label($financeCo) : 'Not activated') ?></strong>
          </div>
          <div>
            <span>Expires</span>
            <strong class="finance-exp-<?= h($expiryState) ?>"><?= h($expiresOn ? format_date($expiresOn) : 'Not set') ?></strong>
          </div>
          <div>
            <span>Time used</span>
            <strong><?= h($timeUsed) ?></strong>
          </div>
          <div>
            <span>Time left</span>
            <strong class="finance-exp-<?= h($expiryState) ?>"><?= h($timeLeft) ?></strong>
          </div>
        </div>
        <p class="hint">
          <?= h($expiryWhen) ?><?= $paidFrom !== '' ? ' · Term started ' . h(format_date($paidFrom)) : '' ?>.
          Figures come from the Vellisys paid term on this company. Ask Vellisys if something looks wrong.
        </p>
      <?php endif; ?>

      <?php
        // Add time (early or after expiry): calendar months stack from later of today / current expiry.
        $addTimeQuotes = [];
        if ($financeCo && function_exists('company_renewal_day_options') && function_exists('company_renewal_quote')) {
            foreach (company_renewal_day_options() as $d) {
                $q = company_renewal_quote($financeCo, $d);
                if (!empty($q['ok'])) {
                    $addTimeQuotes[$d] = $q;
                }
            }
        }
        $addDefault = $financeCo && function_exists('company_renewal_default_days')
            ? company_renewal_default_days($financeCo)
            : 365;
        if (!isset($addTimeQuotes[$addDefault])) {
            $addDefault = (int) (array_key_first($addTimeQuotes) ?: 365);
        }
        $addPending = function_exists('company_renewal_pending_orders')
            ? company_renewal_pending_orders($cid, 5)
            : [];
        $addDaysLeft = $financeCo && function_exists('company_days_left')
            ? company_days_left(company_expires_on($financeCo))
            : null;
        if ($isTestingDesk && $testingExp && function_exists('desk_now')) {
            $secs = $testingExp->getTimestamp() - desk_now()->getTimestamp();
            $addDaysLeft = (int) floor($secs / 86400);
        }
      ?>
      <?php if ($addTimeQuotes): ?>
        <div class="finance-add-time">
          <h3><?= icon('calendar', 16) ?>Add time</h3>
          <p class="hint">
            Pay before or after expiry. Time is added as calendar months on top of remaining time
            <?php if ($isTestingDesk): ?>
              (testing desks go live when you pay).
            <?php else: ?>
              (current expiry
              <?= $expiresOn ? h(format_date($expiresOn)) : 'not set' ?>
              <?php if ($addDaysLeft !== null): ?>
                · <?= (int) $addDaysLeft ?> day<?= $addDaysLeft === 1 ? '' : 's' ?> left
              <?php endif; ?>).
            <?php endif; ?>
          </p>
          <form method="post" class="finance-add-time-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_time_pay">
            <label for="add_time_days">Period</label>
            <select id="add_time_days" name="renew_days" required>
              <?php foreach ($addTimeQuotes as $d => $q): ?>
                <option value="<?= (int) $d ?>"<?= (int) $d === $addDefault ? ' selected' : '' ?>>
                  <?= h(function_exists('company_renewal_period_label') ? company_renewal_period_label((int) $d) : ((int) $d . ' days')) ?>
                  · <?= h(money((float) $q['amount'], (string) $q['currency'])) ?>
                </option>
              <?php endforeach; ?>
            </select>
            <button class="btn" type="submit"><?= icon('wallet') ?>Add time · Pay with Pesapal</button>
          </form>
          <?php if ($addPending): ?>
            <form method="post" class="finance-add-time-recheck">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="recheck_add_time">
              <button class="btn ghost sm" type="submit"><?= icon('clock', 14) ?>Check pending payment</button>
            </form>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($settingsShow('sms')): ?>
    <section class="card settings-card" id="sms">
      <h2><?= icon('phone') ?>SMS</h2>
      <p class="lede">Buy credits and send customer reminders from this desk. Minimum load is UGX 10,000.</p>
      <?php if ($financeCo && function_exists('company_sms_credits')): ?>
        <div class="account-chip" style="margin:12px 0">
          <?= icon('phone', 22) ?>
          <div>
            <strong>SMS credits</strong>
            <span>
              <?= (int) company_sms_credits($financeCo) ?> remaining
              · <?= function_exists('company_sms_enabled') && company_sms_enabled($financeCo) ? 'enabled' : 'not enabled yet' ?>
              · UGX <?= (int) (function_exists('company_sms_unit_price') ? company_sms_unit_price() : 45) ?> each
            </span>
          </div>
        </div>
      <?php else: ?>
        <p class="hint">SMS credits will show here once this desk is loaded.</p>
      <?php endif; ?>
      <div class="settings-account-actions" style="margin-top:12px">
        <a class="btn sm" href="<?= h(url('company_sms.php')) ?>"><?= icon('phone', 14) ?>Open SMS</a>
        <?php if (is_desk_admin()): ?>
          <a class="btn sm" href="<?= h(url('company_sms_buy.php')) ?>"><?= icon('wallet', 14) ?>Load SMS</a>
        <?php endif; ?>
      </div>
    </section>
    <?php endif; ?>

    <?php if ($settingsShow('notifications')): ?>
    <?php render_push_settings_card(); ?>
    <?php endif; ?>

    <?php if ($settingsShow('staff')): ?>
    <section class="card settings-card" id="people">
      <h2><?= icon('user') ?>Staff</h2>
      <p class="lede">This desk has <?= (int) $used ?> of <?= (int) $seats ?> login<?= $seats === 1 ? '' : 's' ?>. Vellisys sets the number. <?= h(company_plan_label()) ?> allows up to <?= (int) plan_user_limit_max($deskCompany ?: null) ?> users. Only the company admin sees profit, net profit, reports, settings, branches and activities. Use Edit to change password, branch, access and pages. You can also suspend or delete a login. Online means active in the last <?= (int) (function_exists('platform_online_window_minutes') ? platform_online_window_minutes() : 5) ?> minutes.</p>
      <?php if ($editMember): ?>
        <?php
          $eAccess = ((string) ($editMember['access'] ?? 'books')) === 'sales' ? 'sales' : 'books';
          $eFeat = parse_user_features($editMember['features'] ?? '', $eAccess);
          $eIsAdmin = ($editMember['role'] ?? '') === 'admin';
        ?>
        <form method="post" class="people-add" autocomplete="off">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="edit_user">
          <input type="hidden" name="user_id" value="<?= (int) $editMember['id'] ?>">
          <h3>Edit <?= h($editMember['name']) ?></h3>
          <div class="form-grid">
            <div>
              <label for="edit_user_name">Name</label>
              <input id="edit_user_name" name="user_name" required value="<?= h(post('user_name') !== '' ? post('user_name') : (string) $editMember['name']) ?>">
            </div>
            <div>
              <label for="edit_user_title">Title</label>
              <input id="edit_user_title" name="user_title" value="<?= h(post('user_title') !== '' ? post('user_title') : (string) ($editMember['job_title'] ?? '')) ?>">
            </div>
            <div>
              <label for="edit_user_email">Sign-in email</label>
              <input id="edit_user_email" name="user_email" type="email" required value="<?= h(post('user_email') !== '' ? post('user_email') : (string) $editMember['email']) ?>">
              <p class="hint">Used to open the desk. Not printed on documents.</p>
            </div>
            <?php if (!$eIsAdmin): ?>
            <div>
              <label for="edit_user_access">Access</label>
              <select id="edit_user_access" name="user_access" data-access-select>
                <?php foreach (desk_staff_access_levels() as $key => $info): ?>
                  <option value="<?= h($key) ?>" <?= $eAccess === $key ? 'selected' : '' ?>><?= h($info['label']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <?php endif; ?>
            <div>
              <label for="edit_user_password">New password (optional)</label>
              <input id="edit_user_password" name="user_password" type="password" minlength="8" autocomplete="new-password">
            </div>
            <?php if (company_branches_enabled()): ?>
            <div>
              <label for="edit_user_branch">Branch</label>
              <select id="edit_user_branch" name="user_branch">
                <?php render_branch_options((int) ($editMember['branch_id'] ?? 0)); ?>
              </select>
            </div>
            <?php endif; ?>
          </div>
          <?php if ($eIsAdmin): ?>
            <p class="hint">The company admin keeps every desk page. Leave the password blank to keep the current one.</p>
          <?php else: ?>
            <p class="hint">Leave the password blank to keep the current one. Tick editing, deleting and backdating documents if this person should change issued sheets.</p>
            <?php render_desk_feature_checks($eFeat); ?>
          <?php endif; ?>
          <div class="actions" style="margin-top:12px">
            <button class="btn sm" type="submit"><?= icon('check', 14) ?>Save user</button>
            <a class="btn ghost sm" href="<?= h(settings_section_url('staff')) ?>">Cancel</a>
          </div>
        </form>
      <?php endif; ?>
      <?php if (!$members): ?>
        <p class="empty">No logins yet.</p>
      <?php else: ?>
        <div class="table-scroll">
        <table class="grid">
          <thead>
            <tr>
              <th>Name</th>
              <th>Title</th>
              <th>Sign-in email</th>
              <th>Access</th>
              <th>Presence</th>
              <th>Status</th>
              <?php if (company_branches_enabled()): ?><th>Branch</th><?php endif; ?>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($members as $m):
                $online = function_exists('user_is_online') && user_is_online($m['last_seen_at'] ?? null);
                ?>
              <tr>
                <td><?= h($m['name']) ?></td>
                <td><?= h((string) ($m['job_title'] ?? '')) ?></td>
                <td class="mono"><?= h($m['email']) ?></td>
                <td><?= h(desk_access_label((string) $m['role'], (string) ($m['access'] ?? 'books'))) ?></td>
                <td>
                  <span class="people-online-dot<?= $online ? ' is-on' : '' ?>" aria-hidden="true"></span>
                  <span class="pill<?= $online ? ' online' : ' offline' ?>"><?= $online ? 'Online' : 'Offline' ?></span>
                </td>
                <td><?= (($m['status'] ?? 'live') === 'suspended') ? 'Suspended' : 'Live' ?></td>
                <?php if (company_branches_enabled()): ?>
                  <td><?= h(function_exists('company_branch_label') ? company_branch_label((int) ($m['branch_id'] ?? 0)) : 'Head office') ?></td>
                <?php endif; ?>
                <td class="row-actions">
                  <div class="actions people-user-actions">
                    <a class="btn ghost sm" href="<?= h(settings_section_url('staff', ['edit' => (int) $m['id']])) ?>">Edit</a>
                    <?php if (($m['status'] ?? 'live') === 'suspended'): ?>
                      <form method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="restore_user">
                        <input type="hidden" name="user_id" value="<?= (int) $m['id'] ?>">
                        <button class="btn ghost sm" type="submit">Restore</button>
                      </form>
                    <?php else: ?>
                      <form method="post" onsubmit="return confirm('Suspend this login? They will not be able to sign in.');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="suspend_user">
                        <input type="hidden" name="user_id" value="<?= (int) $m['id'] ?>">
                        <button class="btn ghost sm" type="submit">Suspend</button>
                      </form>
                    <?php endif; ?>
                    <form method="post" onsubmit="return confirm('Delete this login? This cannot be undone.');">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="delete_user">
                      <input type="hidden" name="user_id" value="<?= (int) $m['id'] ?>">
                      <button class="btn danger sm" type="submit">Delete</button>
                    </form>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        </div>
      <?php endif; ?>
      <?php if (!$editMember && $used < $seats): ?>
        <form method="post" class="people-add" autocomplete="off" data-access-features="new">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="add_user">
          <h3>Add a user</h3>
          <div class="form-grid">
            <div>
              <label for="user_name">Name</label>
              <input id="user_name" name="user_name" required value="<?= h(post('user_name')) ?>">
            </div>
            <div>
              <label for="user_title">Title</label>
              <input id="user_title" name="user_title" value="<?= h(post('user_title')) ?>" placeholder="Accountant">
            </div>
            <div>
              <label for="user_email">Sign-in email</label>
              <input id="user_email" name="user_email" type="email" required value="<?= h(post('user_email')) ?>">
              <p class="hint">Used to open the desk. Not printed on documents.</p>
            </div>
            <div>
              <label for="user_access">Access</label>
              <select id="user_access" name="user_access" data-access-select>
                <?php foreach (desk_staff_access_levels() as $key => $info): ?>
                  <option value="<?= h($key) ?>" <?= post('user_access') === $key ? 'selected' : '' ?>><?= h($info['label']) ?></option>
                <?php endforeach; ?>
              </select>
              <p class="hint"><?= h(desk_staff_access_levels()['books']['hint']) ?> <?= h(desk_staff_access_levels()['sales']['hint']) ?></p>
            </div>
            <div>
              <label for="user_password">Temporary password</label>
              <input id="user_password" name="user_password" value="<?= h(post('user_password') !== '' ? post('user_password') : default_desk_password()) ?>" minlength="8">
            </div>
            <?php if (company_branches_enabled()): ?>
            <div>
              <label for="user_branch">Branch</label>
              <select id="user_branch" name="user_branch">
                <?php render_branch_options((int) post('user_branch')); ?>
              </select>
            </div>
            <?php endif; ?>
          </div>
          <p class="hint">Tick the pages this login may open. Profit, reports, settings, branches and activities stay with the admin. Tick editing, deleting and backdating documents if this person should change issued sheets.</p>
          <?php render_desk_feature_checks(posted_user_features(post('user_access') === 'sales' ? 'sales' : 'books')); ?>
          <div class="actions" style="margin-top:12px">
            <button class="btn sm" type="submit"><?= icon('plus', 14) ?>Create login</button>
          </div>
        </form>
      <?php endif; ?>
      <?php if (!$editMember && $used >= $seats): ?>
        <p class="hint">All <?= (int) $seats ?> seats are in use. Delete a login to free a seat, or ask Vellisys to raise the limit.</p>
      <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php
      $brandSections = ['appearance', 'company', 'tax', 'bank', 'documents', 'templates', 'printing'];
      $openBrandForm = $settingsIsAll || in_array($settingsView, $brandSections, true);
      if ($openBrandForm):
    ?>
    <form method="post" enctype="multipart/form-data" data-brand-form>
    <?= csrf_field() ?>
    <?php endif; ?>
    <?php if ($settingsShow('appearance')): ?>
    <section class="card settings-card" id="appearance">
      <h2><?= icon('palette') ?>Appearance</h2>
      <p class="lede">Logo and two brand colours. Tap a colour square to open the colour picker and choose any colour. Use Eyedrop to sample a colour from this page. Hex and R G B show the exact code.</p>
      <div class="form-grid">
        <div>
          <label for="brand_color">Primary</label>
          <?php render_color_row('brand_color', (string) ($b['brand_color'] ?? ''), 'primary', '#82B440'); ?>
        </div>
        <div>
          <label for="brand_accent">Accent</label>
          <?php render_color_row('brand_accent', (string) ($b['brand_accent'] ?? ''), 'accent', '#C6A15B'); ?>
        </div>
        <div>
          <label for="logo">Logo</label>
          <input id="logo" name="logo" type="file" accept="image/*,.svg">
          <?php if ($settingsLogo !== ''): ?>
            <div class="logo-preview"><img src="<?= h($settingsLogo) ?>" alt=""></div>
            <p class="hint" style="margin:6px 0 8px">Optional on thermal and other sheets. Remove it anytime - you do not need to replace it.</p>
            <button class="btn ghost sm" type="submit" form="clear-logo-form"><?= icon('trash', 14) ?>Remove logo</button>
          <?php else: ?>
            <p class="hint" style="margin:6px 0 0">No logo yet - initials <strong><?= h(brand_initials($b)) ?></strong> show on the desk until you upload one. You can leave sheets without a logo.</p>
          <?php endif; ?>
        </div>
      </div>
      <div class="sig-block" data-signature-pad data-sig-url="<?= h(url('settings.php')) ?>">
        <h3>Signature</h3>
        <p class="hint">Write with a finger or mouse, or upload a signature image (PNG, JPG, GIF or WebP - phone photos are resized automatically). Cancel clears the pad only. Retake lets you draw again without dropping the stored mark until you approve the new one. Remove deletes the saved signature.</p>
        <?php $sigUrl = company_signature_url($b); ?>
        <div class="sig-preview" data-sig-preview <?= $sigUrl === '' ? 'hidden' : '' ?>>
          <?php if ($sigUrl !== ''): ?>
            <img src="<?= h($sigUrl) ?>" alt="Approved signature">
          <?php endif; ?>
          <span>Approved</span>
        </div>
        <canvas class="sig-canvas" width="560" height="180" data-sig-canvas <?= $sigUrl !== '' ? 'hidden' : '' ?>></canvas>
        <div class="sig-actions">
          <button class="btn ghost sm" type="button" data-sig-cancel>Cancel</button>
          <button class="btn ghost sm" type="button" data-sig-retake>Retake</button>
          <button class="btn ghost sm" type="button" data-sig-remove>Remove</button>
          <button class="btn sm" type="button" data-sig-approve>Approve signature</button>
        </div>
        <p class="hint" data-sig-status></p>
      </div>
      <div class="sig-upload">
        <label for="signature_file">Upload a signature image</label>
        <input id="signature_file" name="signature_file" type="file" accept="image/png,image/jpeg,image/gif,image/webp,image/*">
        <p class="hint">Scan or photo of the sign-off. PNG, JPG, GIF or WebP up to 8 MB - large photos are resized to fit. iPhone HEIC must be shared as JPG first. Use <strong>Save image</strong> here, or <strong>Save settings</strong> with the file chosen - both keep the mark.</p>
        <button class="btn ghost sm" type="submit" name="action" value="upload_signature"><?= icon('check', 14) ?>Save image</button>
      </div>
      <div class="palette-swatches" aria-hidden="true">
        <span style="background:var(--brand)"></span>
        <span style="background:var(--brand-2)"></span>
      </div>
      <div class="preview-nav" data-color-preview>
        <span>Navigation preview</span>
        <strong><?= h($b['name']) ?></strong>
      </div>
      <?php if (!$settingsIsAll) { $settings_save(); } ?>
    </section>
    <?php endif; ?>

    <?php if ($settingsShow('company')): ?>
    <section class="card settings-card" id="company">
      <h2><?= icon('building') ?>Company</h2>
      <p class="lede">Printed on every Head office sheet under the logo. The email here is the company contact on documents - not the sign-in emails under People. Named branches (Business and Pro) keep their own address.</p>
      <div class="form-grid">
        <div>
          <label for="name">Company name</label>
          <input id="name" name="name" required value="<?= h($b['name']) ?>">
        </div>
        <div>
          <label for="tagline">Tagline</label>
          <input id="tagline" name="tagline" maxlength="180" value="<?= h($b['tagline']) ?>" placeholder="Optional - e.g. Building materials, school supplies">
          <p class="hint">Optional. Printed under your company name on documents when saved. Leave blank to hide it. Thermal receipts never show a tagline.</p>
        </div>
        <div>
          <label for="phone">Phone</label>
          <input id="phone" name="phone" maxlength="190" value="<?= h($b['phone']) ?>" placeholder="Main line or WhatsApp">
          <p class="hint">Up to 190 characters - multiple numbers separated by commas or spaces are fine.</p>
        </div>
        <div>
          <label for="email">Email on documents</label>
          <input id="email" name="email" type="email" value="<?= h($b['email']) ?>" placeholder="accounts@company.com">
          <p class="hint">Shows on quotations, invoices and receipts. Keep sign-in emails under People.</p>
        </div>
        <div>
          <label for="website">Website</label>
          <input id="website" name="website" value="<?= h($b['website']) ?>">
        </div>
        <div>
          <label for="city">City</label>
          <input id="city" name="city" value="<?= h($b['city'] ?? '') ?>">
        </div>
        <div style="grid-column:1 / -1">
          <label for="address">Address</label>
          <input id="address" name="address" value="<?= h($b['address']) ?>">
        </div>
        <div style="grid-column:1 / -1">
          <label for="timezone">Time zone</label>
          <?php $deskTz = company_timezone_id($deskCompany ?: null); ?>
          <select id="timezone" name="timezone">
            <?php foreach (desk_timezone_groups() as $region => $zones): ?>
              <optgroup label="<?= h($region) ?>">
                <?php foreach ($zones as $zoneId): ?>
                  <option value="<?= h($zoneId) ?>"<?= $zoneId === $deskTz ? ' selected' : '' ?>><?= h(company_timezone_label($zoneId)) ?></option>
                <?php endforeach; ?>
              </optgroup>
            <?php endforeach; ?>
          </select>
          <p class="hint">The desk clock, “today” on new sheets, and dated reports use this zone. Vellisys headquarters stays on Africa/Kampala.</p>
        </div>
      </div>
      <?php if (!$settingsIsAll) { $settings_save(); } ?>
    </section>
    <?php endif; ?>

    <?php if ($settingsShow('tax')): ?>
    <section class="card settings-card" id="tax">
      <h2><?= icon('hash') ?>Tax</h2>
      <p class="lede">TIN and the tax number print on stationery. Name the tax your country uses and the percent charged on taxed lines. Choose whether new products and lines start with tax on; each item still has its own Y/N box. Sheets already issued keep the rate they were saved with.</p>
      <div class="form-grid">
        <div>
          <label for="tin">TIN</label>
          <input id="tin" name="tin" value="<?= h($b['tin']) ?>">
        </div>
        <div>
          <label for="vat_no">Tax / VAT number</label>
          <input id="vat_no" name="vat_no" value="<?= h($b['vat_no'] ?? '') ?>">
        </div>
        <div>
          <label for="tax_name">Tax name</label>
          <input id="tax_name" name="tax_name" maxlength="40" value="<?= h(company_tax_name($b)) ?>" placeholder="VAT">
          <p class="hint">VAT, GST, SST, IVA, or whatever your books call it.</p>
        </div>
        <div>
          <label for="tax_rate_percent">Tax rate (%)</label>
          <input id="tax_rate_percent" name="tax_rate_percent" inputmode="decimal" value="<?= h(rtrim(rtrim(number_format(company_tax_percent($b), 4, '.', ''), '0'), '.')) ?>">
          <p class="hint">Enter a percent, for example 18 for 18%. New documents use this on lines marked Y.</p>
        </div>
        <div style="grid-column:1 / -1">
          <label class="check" for="tax_default">
            <input id="tax_default" type="checkbox" name="tax_default" value="1" <?= company_tax_default($b) ? 'checked' : '' ?>>
            Tax new products and services by default
          </label>
          <p class="hint">New stock items and blank document lines start with the tax box <?= company_tax_name($b) ?> <?= company_tax_default($b) ? 'on (Y)' : 'off (N)' ?>. You can still tick or untick tax on each product and each line.</p>
        </div>
        <div>
          <label for="currency-pick">Currency</label>
          <?php currency_field('currency', 'currency', (string) ($b['currency'] ?? default_currency()), ['data-fx-home-input' => true]); ?>
          <p class="hint">Pick a currency, or type any three-letter primary code (UGX, KES, EUR, MWK…).</p>
        </div>
        <div>
          <label for="fx_ugx_per_usd">1 USD equals</label>
          <div class="fx-row">
            <input id="fx_ugx_per_usd" name="fx_ugx_per_usd" inputmode="decimal" value="<?= h(rtrim(rtrim(number_format(fx_home_per_usd(), 4, '.', ''), '0'), '.')) ?>">
            <span data-fx-home-label><?= h(default_currency()) ?></span>
          </div>
          <p class="hint">Used when a document is in USD and your books are in <?= h(default_currency()) ?>, and on printed equivalents.</p>
        </div>
        <div>
          <label for="prefix">Document prefix</label>
          <input id="prefix" name="prefix" maxlength="12" value="<?= h($b['prefix']) ?>">
        </div>
        <div style="grid-column:1 / -1">
          <label for="number_format">Document number format</label>
          <input id="number_format" name="number_format" maxlength="80" value="<?= h((string) ($b['number_format'] ?? default_number_format())) ?>">
          <p class="hint">Use <code>{prefix}</code>, <code>{kind}</code> (INV, QTN, RCT…), <code>{yyyy}</code> or <code>{yy}</code>, and <code>{seq:4}</code>. Example now: <strong><?= h(format_document_number('invoice', 1, $b)) ?></strong></p>
        </div>
      </div>
      <?php if (!$settingsIsAll) { $settings_save(); } ?>
    </section>
    <?php endif; ?>

    <?php if ($settingsShow('bank')): ?>
    <section class="card settings-card" id="bank">
      <h2><?= icon('bank') ?>Bank</h2>
      <p class="lede">Shown as the payment note on invoices unless you write something else below.</p>
      <div class="form-grid">
        <div>
          <label for="bank_name">Bank</label>
          <input id="bank_name" name="bank_name" value="<?= h($b['bank_name'] ?? '') ?>">
        </div>
        <div>
          <label for="account_name">Account name</label>
          <input id="account_name" name="account_name" value="<?= h($b['account_name'] ?? '') ?>">
        </div>
        <div>
          <label for="account_number">Account number</label>
          <input id="account_number" name="account_number" value="<?= h($b['account_number'] ?? '') ?>">
        </div>
      </div>
      <?php if (!$settingsIsAll) { $settings_save(); } ?>
    </section>
    <?php endif; ?>

    <?php if ($settingsShow('documents')): ?>
    <section class="card settings-card" id="documents">
      <h2><?= icon('invoice') ?>Document copy</h2>
      <label for="payment_note">Payment note on invoices</label>
      <textarea id="payment_note" name="payment_note" rows="2"><?= h($b['payment_note'] ?? '') ?></textarea>
      <label for="invoice_comments">Default invoice comments</label>
      <textarea id="invoice_comments" name="invoice_comments" rows="4"><?= h($b['invoice_comments'] ?? '') ?></textarea>
      <p class="hint">Printed on invoices when that invoice has no comments of its own. Receipts do not use this text.</p>
      <label for="receipt_comments">Default receipt comments</label>
      <textarea id="receipt_comments" name="receipt_comments" rows="3"><?= h($b['receipt_comments'] ?? '') ?></textarea>
      <p class="hint">Printed on receipts when that receipt has no comments of its own.</p>
      <?php if (!$settingsIsAll) { $settings_save(); } ?>
    </section>
    <?php endif; ?>

    <?php if ($settingsShow('templates')): ?>
    <section class="card settings-card" id="templates">
      <h2><?= icon('palette') ?>Document designs</h2>
      <p class="lede">Layouts on white paper with black type and your brand colours. The overall design below is the company default for every sheet. You can then set quotations, invoices and receipts to their own layouts - for example Folio bar on quotations and Thermal roll on receipts - without one choice rewriting the others. Existing documents keep the design already saved on them; new ones pick up these defaults. On small screens A4 pages are scaled to fit. Thermal roll and Thermal minimal are narrow receipts for a kitchen or Bluetooth shop printer - pick 58&nbsp;mm or 80&nbsp;mm below so the slip fills the paper. Thermal minimal is text-only (no logo on top).</p>
      <p class="hint">Thermal paper width and the thank-you line are under <a href="<?= h(settings_section_url('printing')) ?>">Printing</a><?= $settingsIsAll ? ' (below)' : '' ?>.</p>
      <?php $letterTpls = letter_templates(true); ?>
      <label class="check">
        <input type="hidden" name="logo_bg" value="0">
        <input type="checkbox" name="logo_bg" value="1" <?= !empty($b['logo_bg']) ? 'checked' : '' ?>>
        Put the company logo in the background of documents
      </label>
      <p class="hint">A faint watermark of your logo on invoices, receipts, quotations, letters and the rest - not only the Logo watermark and Bond watermark layouts.</p>
      <h3 style="margin:18px 0 8px;font-size:1rem">Overall default</h3>
      <p class="hint" style="margin-top:0">Used for letters and any type that has no separate design below.</p>
      <div class="design-grid">
        <?php
        $currentDesign = function_exists('doc_template_overall')
            ? doc_template_overall($b)
            : doc_template_key(['doc_template' => $b['doc_template'] ?? 'folio']);
        foreach (doc_templates() as $key => $info):
            ?>
          <label class="design-card<?= $currentDesign === $key ? ' is-selected' : '' ?>">
            <div class="design-previews" aria-hidden="true">
              <div class="design-preview">
                <div class="design-mini mini-<?= h($key) ?>"></div>
              </div>
            </div>
            <span class="design-pick">
              <input type="radio" name="doc_template" value="<?= h($key) ?>" <?= $currentDesign === $key ? 'checked' : '' ?>>
              <strong><?= h($info['name']) ?></strong>
            </span>
            <span class="design-blurb"><?= h($info['blurb']) ?></span>
          </label>
        <?php endforeach; ?>
      </div>
      <?php
        $kindDesigns = [
            'doc_template_quotation' => 'Quotations',
            'doc_template_invoice' => 'Invoices',
            'doc_template_receipt' => 'Receipts',
        ];
        $templatesList = doc_templates();
      ?>
      <h3 style="margin:28px 0 8px;font-size:1rem">By document type</h3>
      <p class="hint" style="margin-top:0">Leave as overall default, or pick a layout for that type alone.</p>
      <div class="form-grid">
        <?php foreach ($kindDesigns as $field => $label):
            $picked = strtolower(trim((string) ($b[$field] ?? '')));
            if ($picked !== '' && !isset($templatesList[$picked])) {
                $picked = '';
            }
            ?>
          <div>
            <label for="<?= h($field) ?>"><?= h($label) ?></label>
            <select id="<?= h($field) ?>" name="<?= h($field) ?>">
              <option value="default" <?= $picked === '' ? 'selected' : '' ?>>Same as overall default</option>
              <?php foreach ($templatesList as $key => $info): ?>
                <option value="<?= h($key) ?>" <?= $picked === $key ? 'selected' : '' ?>><?= h($info['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        <?php endforeach; ?>
      </div>

      <h2 style="margin-top:28px"><?= icon('letter') ?>Letter starting texts</h2>
      <p class="lede">The letter itself stays fully editable when you write it. These are starting texts only. Put <code>{company}</code> where the company name should appear. Open one tab at a time - Save still stores every letter and email template. Download a blank Word letterhead from Letters when you need to finish a note in Microsoft Word.</p>
      <div class="tpl-tabs" data-tpl-tabs>
        <div class="tpl-tab-bar" data-tpl-tab-bar>
          <?php foreach ($letterTpls as $key => $tpl): ?>
            <button type="button" class="tpl-tab" data-tpl-tab="<?= h($key) ?>"><?= h($tpl['title']) ?></button>
          <?php endforeach; ?>
        </div>
        <div data-tpl-list>
          <?php foreach ($letterTpls as $key => $tpl): ?>
            <div class="tpl-edit" data-tpl-card data-tpl-panel="<?= h($key) ?>">
              <div class="form-grid">
                <div>
                  <label>Title on the desk</label>
                  <input name="tpl[<?= h($key) ?>][title]" value="<?= h($tpl['title']) ?>" required>
                </div>
                <div>
                  <label>Heading on the page</label>
                  <input name="tpl[<?= h($key) ?>][heading]" value="<?= h($tpl['heading']) ?>">
                </div>
                <div style="grid-column:1 / -1">
                  <label>Subject</label>
                  <input name="tpl[<?= h($key) ?>][subject]" value="<?= h($tpl['subject']) ?>">
                </div>
              </div>
              <label>Body</label>
              <textarea name="tpl[<?= h($key) ?>][body]" rows="7"><?= h($tpl['body']) ?></textarea>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
      <p class="hint" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:12px">
        <button class="btn ghost sm" type="button" data-add-template><?= icon('plus', 14) ?>Add template</button>
        Clear a custom title and save to remove it.
      </p>
      <?php if (!$settingsIsAll) { $settings_save(); } ?>
    </section>
    <?php endif; ?>

    <?php if ($settingsShow('printing')): ?>
    <section class="card settings-card" id="printing">
      <h2><?= icon('print') ?>Printing</h2>
      <p class="lede">Thermal receipt width for Bluetooth and kitchen printers. Pocket printers such as the MPT&nbsp;II use 58&nbsp;mm.</p>
      <?php
        $thermalMm = function_exists('brand_thermal_width_mm') ? brand_thermal_width_mm($b) : 58;
      ?>
      <fieldset class="thermal-width-pick">
        <legend>Thermal paper width</legend>
        <label class="check">
          <input type="radio" name="thermal_width_mm" value="58" <?= $thermalMm === 58 ? 'checked' : '' ?>>
          58&nbsp;mm - pocket Bluetooth printers (most handheld rolls)
        </label>
        <label class="check">
          <input type="radio" name="thermal_width_mm" value="80" <?= $thermalMm === 80 ? 'checked' : '' ?>>
          80&nbsp;mm - counter / kitchen roll printers
        </label>
        <p class="hint">Pocket Bluetooth printers such as the MPT&nbsp;II use 58&nbsp;mm. Choose that here so Print sends a true 58&nbsp;mm slip (not a shrunk A4 page). Counter rolls stay on 80&nbsp;mm. In the print dialog: your Bluetooth printer, margins none, scale 100% - not fit to page.</p>
      </fieldset>
      <label for="thanks_message">Thank you on thermal roll</label>
      <input id="thanks_message" name="thanks_message" maxlength="120" value="<?= h(($b['thanks_message'] ?? '') !== '' ? (string) $b['thanks_message'] : 'Thank you') ?>">
      <p class="hint">The bold line above your email and QR on the thermal receipt. Change it to whatever your clients should see (for example Thank you, or Asante sana). Leave blank to use Thank you.</p>

      <?php if (!$settingsIsAll) { $settings_save(); } ?>
    </section>
    <?php endif; ?>

    <?php if ($openBrandForm): ?>
    <?php if ($settingsIsAll): ?>
    <div class="settings-save-dock">
      <input type="hidden" name="settings_section" value="all">
      <button class="btn" type="submit" name="action" value="save_brand"><?= icon('check') ?>Save settings</button>
    </div>
    <?php endif; ?>
    </form>
    <?php endif; ?>
    <?php if ($settingsLogo !== '' && ($settingsShow('appearance') || $settingsIsAll)): ?>
    <form id="clear-logo-form" method="post" action="<?= h(settings_section_url('appearance')) ?>" style="display:none" aria-hidden="true">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="clear_logo">
      <input type="hidden" name="settings_section" value="appearance">
    </form>
    <?php endif; ?>
    <?php if ($settingsShow('import')): ?>
    <section class="card settings-card" id="import">
      <h2><?= icon('upload') ?>Bring in books</h2>
      <p class="lede">After onboarding, drop in clients, old invoices, receipts and sales from a spreadsheet. Vellisys <strong>adds</strong> them to this desk. It does not replace what you have already issued.</p>
      <ol class="import-steps">
        <li>Download the matching Excel template. Keep the header row. Sample rows show the shape - delete them before you upload, or leave them if they are real.</li>
        <li>Copy from your old books, a notebook, or another system. Dates as <span class="mono">YYYY-MM-DD</span> (for example 2025-06-15). On documents and sales, the same <strong>Group</strong> number means one sheet with several lines.</li>
        <li>Upload one file at a time. Start with <strong>Clients</strong>, then <strong>Documents</strong> or <strong>Sales</strong>, then <strong>Receipts</strong> so payments can sit against invoices you just brought in.</li>
        <li>Open Clients, Invoices and Receipts to check. If a document number is already on this desk, that row is skipped. Blank numbers get the next Vellisys number.</li>
      </ol>
      <div class="import-packs">
        <?php foreach (import_kinds() as $ikey => $ipack): ?>
          <article class="import-pack">
            <h3><?= icon($ipack['icon'], 16) ?><?= h($ipack['title']) ?></h3>
            <p><?= h($ipack['lead']) ?></p>
            <a class="btn ghost sm" href="<?= h(url('settings.php?import_template=' . urlencode($ikey))) ?>"><?= icon('download', 14) ?>Download <?= class_exists('ZipArchive') ? 'Excel' : 'CSV' ?></a>
          </article>
        <?php endforeach; ?>
      </div>
      <form method="post" enctype="multipart/form-data" class="import-upload">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="import_history">
        <div class="form-grid">
          <div>
            <label for="import_kind">This file is</label>
            <select id="import_kind" name="import_kind" required>
              <?php foreach (import_kinds() as $ikey => $ipack): ?>
                <option value="<?= h($ikey) ?>"><?= h($ipack['title']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label for="import_file">Filled file</label>
            <input id="import_file" name="import_file" type="file" accept=".xlsx,.csv,.txt,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv" required>
          </div>
        </div>
        <p class="hint">Excel (.xlsx) or CSV. Maximum 20 MB. Stock keeps every product row, including 1,000 or more. Blank prices and quantities save as 0. Matching client names are reused, not duplicated.</p>
        <div class="actions" style="margin-top:12px">
          <button class="btn" type="submit"><?= icon('upload') ?>Upload and add to this desk</button>
        </div>
      </form>
    </section>
    <?php endif; ?>
  </div>
</div>
<template id="tpl-proto">
  <div class="tpl-edit" data-tpl-card data-tpl-panel="__KEY__">
    <div class="form-grid">
      <div>
        <label>Title on the desk</label>
        <input name="tpl[__KEY__][title]" placeholder="Thank you">
      </div>
      <div>
        <label>Heading on the page</label>
        <input name="tpl[__KEY__][heading]" placeholder="THANK YOU">
      </div>
      <div style="grid-column:1 / -1">
        <label>Subject</label>
        <input name="tpl[__KEY__][subject]">
      </div>
    </div>
    <label>Body</label>
    <textarea name="tpl[__KEY__][body]" rows="7">Dear Sir / Madam,

Yours faithfully,
Accounts
{company}</textarea>
  </div>
</template>
<?php
$featDefaults = json_encode([
    'books' => desk_feature_defaults('books'),
    'sales' => desk_feature_defaults('sales'),
], JSON_UNESCAPED_UNICODE);
layout_end('<script>window.vellisysFeatureDefaults=' . $featDefaults . ';</script><script src="' . h(asset('js/people-access.js')) . '"></script>');
?>
