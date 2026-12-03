<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_platform();

$id = (int) ($_GET['id'] ?? post('id'));
$company = $id ? db_one('SELECT * FROM companies WHERE id = ?', 'i', [$id]) : null;
if (!$company) {
    flash('Company not found.', 'err');
    redirect('admin_companies.php');
}
$brand = branding_for($id);
$members = db_all('SELECT id, name, job_title, email, role, access, features, status, created_at FROM users WHERE company_id = ? ORDER BY role = \'admin\' DESC, id', 'i', [$id]);
$error = '';
$mailSticky = null;
$editUserId = (int) ($_GET['edit_user'] ?? 0);
$editMember = $editUserId ? load_desk_user($id, $editUserId) : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    if ($action === 'testing_extend') {
        $days = (int) post('days');
        if ($days === 0) {
            $days = 7;
        }
        $done = sales_adjust_testing_days($id, $days);
        flash(empty($done['ok']) ? ($done['error'] ?? 'Failed') : 'Testing time updated.', empty($done['ok']) ? 'err' : 'ok');
        redirect('admin_company.php?id=' . $id);
    }
    if ($action === 'testing_set_expiry') {
        $done = sales_set_testing_expiry($id, post('testing_expires_at'));
        flash(empty($done['ok']) ? ($done['error'] ?? 'Failed') : 'Testing end date saved.', empty($done['ok']) ? 'err' : 'ok');
        redirect('admin_company.php?id=' . $id);
    }
    if ($action === 'testing_promote') {
        $keepEmail = post('keep_email') !== '';
        $done = sales_promote_testing_to_onboard($id, [
            'desk_email' => post('promote_email'),
            'keep_email' => $keepEmail,
            'data_mode' => post('data_mode') ?: 'keep',
        ]);
        if (empty($done['ok'])) {
            flash((string) ($done['error'] ?? 'Could not promote.'), 'err');
            redirect('admin_company.php?id=' . $id . '#promote-onboard');
        }
        $msg = 'Promoted to onboard · ' . ($done['email'] ?? '');
        if (!empty($done['email_changed'])) {
            $msg .= ' · password Folio2026';
        }
        if (($done['data_mode'] ?? '') === 'clean') {
            $msg .= ' · data cleaned';
        }
        flash($msg);
        redirect('admin_company.php?id=' . $id);
    }
    if ($action === 'testing_set_login') {
        $done = sales_testing_set_login($id, post('desk_email'), true);
        flash(
            empty($done['ok'])
                ? ($done['error'] ?? 'Could not update desk login.')
                : ('Desk login set to ' . ($done['email'] ?? '') . ' · password Folio2026'),
            empty($done['ok']) ? 'err' : 'ok'
        );
        redirect('admin_company.php?id=' . $id);
    }
    if ($action === 'profile') {
        $status = post('status') ?: 'onboarding';
        if (!in_array($status, ['onboarding', 'live', 'suspended'], true)) {
            $status = 'onboarding';
        }
        $name = post('name') ?: $company['name'];
        $kindsPosted = $_POST['enabled_kinds'] ?? [];
        $plan = normalize_company_plan(post('plan') ?: (string) ($company['plan'] ?? 'sme'));
        $limit = clamp_user_limit((int) post('user_limit'), $plan);
        $modulesPosted = isset($_POST['company_modules_posted']);
        $mods = function_exists('posted_company_modules') ? posted_company_modules() : [];
        // Platform admin may add/remove modules on testing desks the same as live.
        if ($modulesPosted) {
            $docMods = array_intersect($mods, ['quotes', 'invoices', 'receipts', 'letters']);
            if ($docMods === []) {
                $error = 'Select at least one document module (quotations, invoices, receipts or letters).';
            }
        } elseif (!is_array($kindsPosted) || $kindsPosted === []) {
            $error = 'Select at least one document type this company will use.';
        }
        if ($error === '' && $limit < company_seat_count($id)) {
            $error = 'This desk already has ' . company_seat_count($id) . ' logins. Raise the seat count or remove a user first.';
        }
        if ($error === '') {
            if ($modulesPosted && function_exists('company_modules_flag_payload')) {
                $flags = company_modules_flag_payload($mods, $plan, $company);
                $kindsJson = $flags['enabled_kinds'];
                $plannerOn = (int) $flags['planner_enabled'];
                $pnlOn = (int) $flags['pnl_enabled'];
                $stockOn = (int) $flags['stock_enabled'];
                $tillOn = (int) $flags['till_day_enabled'];
                $modulesJson = $flags['company_modules'];
            } else {
                $kindsJson = posted_enabled_kinds();
                $plannerOn = planner_resolve_enabled($plan, !empty($_POST['planner_enabled']), $company);
                $pnlOn = pnl_resolve_enabled($plan, !empty($_POST['pnl_enabled']), $company);
                $stockOn = !empty($_POST['stock_enabled']) ? 1 : 0;
                $tillOn = ($stockOn === 1 && !empty($_POST['till_day_enabled'])) ? 1 : 0;
                $modulesJson = null;
            }
            $customDocJson = posted_custom_doc();
            if (!array_key_exists('custom_doc_title', $_POST) && !isset($_POST['custom_field_label'])) {
                $customDocJson = (string) ($company['custom_doc'] ?? $customDocJson);
            }
            $lineColsJson = posted_document_line_columns();
            if (!isset($_POST['line_columns_present'])) {
                $lineColsJson = (string) ($company['line_columns'] ?? $lineColsJson);
            }
            try {
                try {
                    if ($modulesJson !== null && function_exists('db_has_column') && db_has_column(db(), 'companies', 'company_modules')) {
                        db_exec(
                            'UPDATE companies SET name=?, status=?, plan=?, notes=?, enabled_kinds=?, custom_doc=?, nature_of_business=?, client_audience=?, client_fields=?, line_columns=?, user_limit=?, planner_enabled=?, pnl_enabled=?, stock_enabled=?, till_day_enabled=?, company_modules=? WHERE id=?',
                            'ssssssssssiiiiisi',
                            [$name, $status, $plan, post('notes') ?: null, $kindsJson, $customDocJson, sanitize_nature_of_business(post('nature_of_business')), posted_client_fields()['audience'], posted_client_fields_json(), $lineColsJson, $limit, $plannerOn, $pnlOn, $stockOn, $tillOn, $modulesJson, $id]
                        );
                    } else {
                        db_exec(
                            'UPDATE companies SET name=?, status=?, plan=?, notes=?, enabled_kinds=?, custom_doc=?, nature_of_business=?, client_audience=?, client_fields=?, line_columns=?, user_limit=?, planner_enabled=?, pnl_enabled=?, stock_enabled=?, till_day_enabled=? WHERE id=?',
                            'ssssssssssiiiiii',
                            [$name, $status, $plan, post('notes') ?: null, $kindsJson, $customDocJson, sanitize_nature_of_business(post('nature_of_business')), posted_client_fields()['audience'], posted_client_fields_json(), $lineColsJson, $limit, $plannerOn, $pnlOn, $stockOn, $tillOn, $id]
                        );
                    }
                } catch (Throwable $eTill) {
                    db_exec(
                        'UPDATE companies SET name=?, status=?, plan=?, notes=?, enabled_kinds=?, custom_doc=?, nature_of_business=?, client_audience=?, client_fields=?, line_columns=?, user_limit=?, planner_enabled=?, pnl_enabled=?, stock_enabled=? WHERE id=?',
                        'ssssssssssiiiii',
                        [$name, $status, $plan, post('notes') ?: null, $kindsJson, $customDocJson, sanitize_nature_of_business(post('nature_of_business')), posted_client_fields()['audience'], posted_client_fields_json(), $lineColsJson, $limit, $plannerOn, $pnlOn, $stockOn, $id]
                    );
                }
                try {
                    db_exec('UPDATE branding SET name=?, plan=? WHERE company_id=?', 'ssi', [$name, $plan, $id]);
                } catch (Throwable $e) {
                    db_exec('UPDATE branding SET name=? WHERE company_id=?', 'si', [$name, $id]);
                }
                if (function_exists('document_pdf_cache_clear_company')) {
                    document_pdf_cache_clear_company($id);
                }
            } catch (Throwable $e) {
                $error = 'Could not save the company profile. Check the form and try again.';
            }
            if ($error === '') {
                $assignAgent = (int) post('sales_agent_id');
                if (function_exists('sales_assign_company_agent')) {
                    $assigned = sales_assign_company_agent($id, $assignAgent > 0 ? $assignAgent : null);
                    if (empty($assigned['ok'])) {
                        $error = (string) ($assigned['error'] ?? 'Could not assign the sales agent.');
                    }
                }
            }
            if ($error === '') {
                if ($status === 'live') {
                    company_mark_onboard_step($id, 'desk_live');
                }
                if (function_exists('sales_sync_lead_for_company_status')) {
                    sales_sync_lead_for_company_status($id, $status);
                }
                flash('Company profile saved.');
                redirect('admin_company.php?id=' . $id);
            }
        }
    }
    if ($action === 'location') {
        $loc = posted_admin_location();
        try {
            db_exec(
                'UPDATE companies SET loc_office=?, loc_street=?, loc_city=?, loc_region=?, loc_country=? WHERE id=?',
                'sssssi',
                [$loc['office'], $loc['street'], $loc['city'], $loc['region'], $loc['country'], $id]
            );
            flash('Location saved for ' . $company['name'] . '. Desks do not see this.');
            redirect('admin_company.php?id=' . $id);
        } catch (Throwable $e) {
            $error = 'Could not save the location.';
        }
    }
    if ($action === 'branding') {
        $color = parse_hex_color(post('brand_color'), '#82B440');
        $accent = parse_hex_color(post('brand_accent'), '#C6A15B');
        $deep = hex_shade($color, 0.52);
        $logoPath = (string) ($brand['logo_path'] ?? '');
        $taken = branding_take_logo_upload($id);
        if (empty($taken['ok'])) {
            $error = (string) ($taken['error'] ?? 'Could not save the logo file.');
        } elseif (!empty($taken['path'])) {
            $logoPath = $taken['path'];
        }
        if ($error === '') {
            try {
                db_exec(
                    'UPDATE branding SET tagline=?, tin=?, vat_no=?, address=?, city=?, phone=?, email=?, website=?, bank_name=?, account_name=?, account_number=?, brand_color=?, brand_accent=?, brand_deep=?, logo_path=?, prefix=?, payment_note=?, invoice_comments=?, receipt_comments=?, currency=?, fx_ugx_per_usd=? WHERE company_id=?',
                    'ssssssssssssssssssssdi',
                    [
                        mb_substr(trim((string) post('tagline')), 0, 180),
                        post('tin'),
                        post('vat_no'),
                        post('address'),
                        post('city'),
                        post('phone'),
                        post('email'),
                        post('website'),
                        post('bank_name'),
                        post('account_name'),
                        post('account_number'),
                        $color,
                        $accent,
                        $deep,
                        $logoPath,
                        strtoupper(post('prefix') ?: prefix_from_name($company['name'])),
                        post('payment_note'),
                        post('invoice_comments'),
                        post('receipt_comments'),
                        posted_currency('currency', 'UGX'),
                        parse_fx_rate(post('fx_ugx_per_usd')),
                        $id,
                    ]
                );
                if (function_exists('document_pdf_cache_clear_company')) {
                    document_pdf_cache_clear_company($id);
                }
                flash('Stationery saved for ' . $company['name'] . '.');
                redirect('admin_company.php?id=' . $id);
            } catch (Throwable $e) {
                $error = 'Could not save stationery. Check the fields and try again.';
            }
        }
    }
    if ($action === 'add_user') {
        $made = create_desk_user($id, [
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
            company_mark_onboard_step($id, 'desk_login');
            flash('Desk login created for ' . $made['email'] . ($made['role'] === 'admin' ? ' as company admin.' : '.'));
            redirect('admin_company.php?id=' . $id);
        }
    }
    if ($action === 'edit_user') {
        $uid = (int) post('user_id');
        $access = post('user_access') === 'sales' ? 'sales' : 'books';
        $saved = update_desk_user($id, $uid, [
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
            flash('Desk login updated for ' . $saved['email'] . '.');
            redirect('admin_company.php?id=' . $id);
        }
    }
    if ($action === 'reset_user_password') {
        $uid = (int) post('user_id');
        $saved = reset_desk_user_password($id, $uid, post('new_password'));
        if (empty($saved['ok'])) {
            $error = (string) ($saved['error'] ?? 'Could not reset that password.');
        } else {
            flash('Password reset for ' . $saved['email'] . ': ' . $saved['password']);
            redirect('admin_company.php?id=' . $id);
        }
    }
    if ($action === 'reset_passwords_default') {
        $defaultPw = function_exists('sales_testing_default_password')
            ? sales_testing_default_password()
            : 'Folio2026';
        $okN = 0;
        $emails = [];
        foreach ($members as $m) {
            $uid = (int) ($m['id'] ?? 0);
            if ($uid < 1) {
                continue;
            }
            $saved = reset_desk_user_password($id, $uid, $defaultPw);
            if (!empty($saved['ok'])) {
                $okN++;
                $emails[] = (string) ($saved['email'] ?? '');
            }
        }
        if ($okN < 1) {
            $error = 'No desk logins to reset on this company.';
        } else {
            flash(
                'Password reset to ' . $defaultPw . ' for ' . $okN . ' login'
                . ($okN === 1 ? '' : 's')
                . ($emails ? (': ' . implode(', ', array_slice($emails, 0, 4)) . (count($emails) > 4 ? '…' : '')) : '')
                . '.'
            );
            redirect('admin_company.php?id=' . $id . '#password-reset');
        }
    }
    if ($action === 'reset_and_send_password') {
        $uid = (int) post('user_id');
        $target = $uid > 0 ? load_desk_user($id, $uid) : null;
        if (!$target) {
            $error = 'That desk login was not found.';
        } elseif (!function_exists('fulfill_password_reset_request')) {
            $error = 'Reset helper missing.';
        } else {
            $done = fulfill_password_reset_request(
                (string) ($target['email'] ?? ''),
                $id,
                (int) ($user['id'] ?? 0)
            );
            if (empty($done['ok'])) {
                $error = (string) ($done['error'] ?? 'Could not reset and email that password.');
            } else {
                flash(
                    'Password reset to ' . (string) ($done['password'] ?? 'Folio2026')
                    . ' and emailed to ' . (string) ($done['email'] ?? $target['email']) . '.'
                );
                redirect('admin_company.php?id=' . $id . '#password-reset');
            }
        }
    }
    if ($action === 'suspend_user' || $action === 'restore_user') {
        $uid = (int) post('user_id');
        $saved = set_desk_user_suspended($id, $uid, $action === 'suspend_user');
        if (empty($saved['ok'])) {
            $error = (string) ($saved['error'] ?? 'Could not change that login.');
        } else {
            flash($saved['status'] === 'suspended' ? ($saved['email'] . ' is suspended.') : ($saved['email'] . ' can sign in again.'));
            redirect('admin_company.php?id=' . $id);
        }
    }
    if ($action === 'delete_user') {
        $uid = (int) post('user_id');
        $saved = delete_desk_user($id, $uid);
        if (empty($saved['ok'])) {
            $error = (string) ($saved['error'] ?? 'Could not delete that user.');
        } else {
            flash('Deleted desk login ' . $saved['email'] . '.');
            redirect('admin_company.php?id=' . $id);
        }
    }
    if ($action === 'go_live') {
        db_exec("UPDATE companies SET status='live' WHERE id=?", 'i', [$id]);
        company_mark_onboard_step($id, 'desk_live');
        $member = $members[0] ?? null;
        if ($member) {
            $live = send_live_email(array_merge($company, ['status' => 'live']), $member, (int) $user['id']);
            flash($company['name'] . ' is live. ' . ($live['ok'] ? 'The team was emailed from ' . product_email() . '.' : 'Welcome mail was queued from ' . product_email() . '.'));
        } else {
            flash($company['name'] . ' is live.');
        }
        redirect('admin_company.php?id=' . $id);
    }
    if ($action === 'mailbox' || $action === 'mailbox_test') {
        $provider = post('mail_provider');
        if (!isset(mail_provider_presets()[$provider])) {
            $provider = 'hostinger';
        }
        $email = strtolower(trim(post('mail_email')));
        $existingEmail = strtolower(trim((string) ($company['mail_email'] ?? '')));
        // Never wipe a saved mailbox when the browser omits the email field.
        if ($email === '' && $existingEmail !== '') {
            $email = $existingEmail;
        }
        $fromName = trim(post('mail_from_name'));
        if ($fromName === '') {
            $fromName = (string) ($company['mail_from_name'] ?? '') ?: (string) $company['name'];
        }
        // Known providers always lock to their SMTP/IMAP hosts so Gmail cannot keep Hostinger endpoints.
        $ends = mail_provider_endpoints($provider, [
            'smtp_host' => post('smtp_host'),
            'smtp_port' => (int) post('smtp_port'),
            'smtp_secure' => post('smtp_secure'),
            'pop_host' => post('pop_host'),
            'pop_port' => (int) post('pop_port'),
            'imap_host' => post('imap_host'),
            'imap_port' => (int) post('imap_port'),
        ]);
        $host = (string) $ends['smtp_host'];
        $port = (int) $ends['smtp_port'];
        $secure = (string) $ends['smtp_secure'];
        $popHost = (string) $ends['pop_host'];
        $popPort = (int) $ends['pop_port'];
        $imapHost = (string) $ends['imap_host'];
        $imapPort = (int) $ends['imap_port'];
        $passPlain = mail_normalize_secret(post('mail_password'), $provider);
        $stored = (string) ($company['mail_password'] ?? '');
        $hadStored = $stored !== '';
        if ($passPlain !== '') {
            $enc = mail_encrypt_secret($passPlain, $provider);
            if ($enc === '') {
                $error = 'Could not store the mailbox password. Try pasting it again.';
            } else {
                $stored = $enc;
            }
        }
        $prevProvider = strtolower(trim((string) ($company['mail_provider'] ?? '')));
        $providerChanged = $prevProvider !== '' && $prevProvider !== $provider;
        if ($error === '' && $email === '') {
            $error = 'Enter the mailbox email to save.';
        } elseif ($error === '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'The sending mailbox must be a valid email.';
        } elseif ($error === '' && $provider === 'gmail' && $passPlain !== '' && !mail_app_password_ok($passPlain, 'gmail')) {
            $error = 'Gmail needs a 16-character App Password from Google Account - Security - 2-Step Verification - App passwords (not the normal Gmail sign-in password). Paste it with or without spaces.';
        } elseif ($error === '' && $provider === 'yahoo' && $passPlain !== '' && !mail_app_password_ok($passPlain, 'yahoo')) {
            $error = 'Yahoo needs a 16-character App Password from Yahoo Account Security - Generate app password (not the normal Yahoo sign-in password). Paste it with or without spaces.';
        } elseif ($error === '' && in_array($provider, ['hostinger', 'titan'], true) && $passPlain !== '' && strlen($passPlain) < 6) {
            $error = ucfirst($provider) . ' needs the full mailbox password from the email panel (at least 6 characters).';
        } elseif ($error === '' && $providerChanged && $passPlain === '') {
            $error = 'Enter the ' . ucfirst($provider) . ' mailbox password again after changing mail type.';
        } elseif ($error === '' && $action === 'mailbox_test' && $passPlain === '' && !$hadStored) {
            $error = 'Enter the mailbox password from the email panel before sending a test.';
        }
        if ($error === '') {
            try {
                db_exec(
                    'UPDATE companies SET mail_provider=?, mail_email=?, mail_password=?, mail_from_name=?, smtp_host=?, smtp_port=?, smtp_secure=?, pop_host=?, pop_port=?, imap_host=?, imap_port=? WHERE id=?',
                    'sssssissisii',
                    [$provider, $email, $stored, $fromName, $host, $port, $secure, $popHost, $popPort, $imapHost, $imapPort, $id]
                );
            } catch (Throwable $e) {
                $error = 'Could not save the sending mailbox. Check the mail type, address and password, then try again.';
            }
        }
        if ($error === '') {
            $company = db_one('SELECT * FROM companies WHERE id = ?', 'i', [$id]);
            // Confirm the email actually landed - catch silent bind/write failures.
            $savedEmail = strtolower(trim((string) ($company['mail_email'] ?? '')));
            if ($savedEmail === '' || $savedEmail !== $email) {
                $error = 'The mailbox email did not save. Try again.';
            }
        }
        if ($error === '') {
            company_mark_onboard_step($id, 'mailbox');
            if ($action === 'mailbox_test') {
                $acct = company_mail_account($company);
                if (!$acct) {
                    $error = 'Mailbox email was saved. Enter the mailbox password, Save mailbox, then Send test.';
                } else {
                    $coBrand = branding_for($id);
                    $from = (string) $acct['from_email'];
                    $html = branded_company_wrap($coBrand, '<p style="margin:0 0 14px;color:#000000">This is a test from <strong>' . h($company['name']) . '</strong>.</p><p style="margin:0 0 14px;color:#000000">Reminders, custom letters, quotations, invoices and receipts leave from <strong>' . h($from) . '</strong> in these colours, with this logo and these contact details.</p><p style="margin:0;color:#000000">If you can read this in <strong>' . h(product_email()) . '</strong>, the company mailbox is sending.</p>', 'Mailbox test');
                    $text = 'Mailbox test from ' . $company['name'] . ' (' . $from . ").\n\nCheck " . product_email() . ".\nSent from Vellisys system";
                    $inlines = company_logo_inlines($coBrand);
                    // Always deliver the test to the Vellisys inbox.
                    $targets = [];
                    $watch = strtolower(trim(product_email()));
                    if ($watch !== '' && filter_var($watch, FILTER_VALIDATE_EMAIL)) {
                        $targets[] = $watch;
                    }
                    $alert = platform_alert_email();
                    if ($alert !== '' && !emails_same($alert, $watch)) {
                        $targets[] = $alert;
                    }
                    if (!$targets) {
                        $targets[] = $from;
                    }
                    $okTo = [];
                    $err = '';
                    $prevCopy = $GLOBALS['folio_skip_platform_copy'] ?? null;
                    $GLOBALS['folio_skip_platform_copy'] = true;
                    foreach ($targets as $toAddr) {
                        $test = deliver_mail($acct, $toAddr, 'Mailbox test: ' . $company['name'], $html, $text, $from, $inlines);
                        log_email(null, (int) $user['id'], $toAddr, 'Mailbox test: ' . $company['name'], $text, !empty($test['ok']), (string) ($test['error'] ?? ''), $from);
                        if (!empty($test['ok'])) {
                            $okTo[] = $toAddr;
                        } else {
                            $err = (string) ($test['error'] ?? 'SMTP did not accept the message.');
                        }
                    }
                    if ($prevCopy === null) {
                        unset($GLOBALS['folio_skip_platform_copy']);
                    } else {
                        $GLOBALS['folio_skip_platform_copy'] = $prevCopy;
                    }
                    if ($okTo) {
                        flash('Company test sent from ' . $from . ' (their logo and colours) to ' . implode(' and ', $okTo) . '. Open ' . product_email() . '.');
                    } else {
                        $provHint = match ((string) ($company['mail_provider'] ?? '')) {
                            'gmail' => ' For Gmail: Google Account - Security - 2-Step Verification - App passwords (16 characters). Workspace must allow App Passwords.',
                            'yahoo' => ' For Yahoo: Account Security - Generate app password (16 characters), not the normal Yahoo login.',
                            'titan' => ' For Titan use the mailbox password from the Titan panel.',
                            'hostinger' => ' For Hostinger use the mailbox password from hPanel.',
                            default => ' Check the mail type, mailbox and password.',
                        };
                        flash('Company test was not sent from ' . $from . ': ' . ($err !== '' ? $err : 'SMTP did not accept the message.') . $provHint, 'err');
                    }
                    redirect('admin_company.php?id=' . $id);
                }
            } else {
                $ready = company_mail_account($company);
                flash(
                    $ready
                        ? ('Sending mailbox saved for ' . $company['name'] . ' as ' . $email . '. The company desk cannot edit it.')
                        : ('Mailbox email saved as ' . $email . '. Enter the mailbox password and Save mailbox again to finish.')
                );
                redirect('admin_company.php?id=' . $id);
            }
        }
        if ($error !== '') {
            // Keep what they typed so a failed save does not look like a wipe
            // (company is reloaded from DB below).
            $mailSticky = [
                'mail_provider' => $provider,
                'mail_email' => $email,
                'mail_from_name' => $fromName,
                'smtp_host' => $host,
                'smtp_port' => $port,
                'smtp_secure' => $secure,
                'pop_host' => $popHost,
                'pop_port' => $popPort,
                'imap_host' => $imapHost,
                'imap_port' => $imapPort,
            ];
        }
    }
    if ($action === 'extend_days') {
        $days = (int) post('extend_days');
        if ($days === 0) {
            $days = 7;
        }
        $done = function_exists('company_extend_expiry_days')
            ? company_extend_expiry_days($id, $days)
            : ['ok' => false, 'error' => 'Extend helper missing.'];
        if (empty($done['ok'])) {
            flash((string) ($done['error'] ?? 'Could not extend.'), 'err');
        } else {
            $sign = $days >= 0 ? '+' : '';
            flash(
                $company['name'] . ' access ' . $sign . $days . ' day' . (abs($days) === 1 ? '' : 's')
                . ' · now until ' . format_date((string) ($done['expires_at'] ?? '')) . '.'
            );
        }
        redirect('admin_company.php?id=' . $id . '#term');
    }
    if ($action === 'term') {
        $term = parse_paid_term(post('paid_term'));
        $unit = normalize_paid_unit(post('paid_unit'));
        $term = clamp_paid_term($term, $unit);
        $from = post('paid_from');
        $sendReceipt = post('send_receipt') !== '';
        if ($term <= 0) {
            if ($sendReceipt) {
                $error = 'Set the paid term, start date and amount before sending a payment receipt.';
            } else {
            db_exec(
                'UPDATE companies SET paid_term=0, paid_unit=?, paid_from=NULL, expires_at=NULL, renewal_notice_sent_at=NULL WHERE id=?',
                'si',
                [$unit, $id]
            );
            flash('Paid term cleared for ' . $company['name'] . '.');
            redirect('admin_company.php?id=' . $id);
            }
        } else {
        if ($from === '' || !DateTime::createFromFormat('Y-m-d', $from)) {
            $from = date('Y-m-d');
        }
        $feeAmount = money_parse(post('fee_amount'));
        $paidRaw = str_replace([',', ' '], '', post('fee_paid'));
        $feePaid = $paidRaw === '' ? $feeAmount : money_parse($paidRaw);
        $feeCurrency = posted_currency('fee_currency', 'USD');
        $expires = function_exists('compute_fee_expiry_date')
            ? compute_fee_expiry_date($from, $term, $unit, $feeAmount, $feePaid)
            : compute_expiry_date($from, $term, $unit);
        if (!$expires) {
            $error = 'Could not calculate the expiry date. Check the start date, term and amount paid.';
        } else {
            $prevPaid = company_fee_paid($company);
            $remindClear = function_exists('db_has_column') && db_has_column(db(), 'companies', 'fee_remind_sent')
                ? ', fee_remind_sent=NULL'
                : '';
            if (function_exists('db_has_column') && db_has_column(db(), 'companies', 'sms_remind_sent')) {
                $remindClear .= ', sms_remind_sent=NULL';
            }
            db_exec(
                'UPDATE companies SET paid_term=?, paid_unit=?, paid_from=?, expires_at=?, renewal_notice_sent_at=NULL'
                . $remindClear . ', fee_amount=?, fee_paid=?, fee_currency=? WHERE id=?',
                'dsssddsi',
                [$term, $unit, $from, $expires, $feeAmount, $feePaid, $feeCurrency, $id]
            );
            $fresh = db_one('SELECT * FROM companies WHERE id = ?', 'i', [$id]);
            company_mark_onboard_step($id, 'paid_term');
            // Align Finances Taken in with Amount paid on this company (not only positive deltas).
            if (function_exists('sync_company_fee_ledger')) {
                sync_company_fee_ledger($id, $feePaid, $feeCurrency, 'Paid term for ' . $company['name']);
            }
            $activated = function_exists('company_activated_term_label') && $fresh
                ? company_activated_term_label($fresh)
                : (format_paid_term_number($term) . ' ' . $unit);
            $note = $company['name'] . ' activated for ' . $activated . ' (quoted '
                . format_paid_term_number($term) . ' ' . $unit . '), until ' . format_date($expires) . '.';
            $payDelta = round($feePaid - $prevPaid, 2);
            if ($payDelta > 0.009 && function_exists('desk_notify_fee_payment') && $fresh) {
                desk_notify_fee_payment($id, $payDelta, $feeCurrency, $fresh);
            }
            if ($sendReceipt) {
                $sent = send_payment_receipt($fresh ?: $company, $user);
                if (!empty($sent['ok'])) {
                    flash($note . ' Payment receipt sent to ' . ($sent['contact']['email'] ?? '') . ' from ' . product_email() . '.');
                } elseif (($sent['status'] ?? '') === 'queued') {
                    flash($note . ' Receipt queued for ' . ($sent['contact']['email'] ?? '') . '. ' . ($sent['error'] ?? ''), 'err');
                } else {
                    flash($note . ' ' . ($sent['error'] ?? 'Could not send the payment receipt.'), 'err');
                }
            } else {
                flash($note);
            }
            redirect('admin_company.php?id=' . $id);
        }
        }
    }
    if ($action === 'onboard_steps') {
        $posted = $_POST['onboard'] ?? [];
        $keys = [];
        if (is_array($posted)) {
            foreach (array_keys(onboard_step_defs()) as $key) {
                if (!empty($posted[$key])) {
                    $keys[] = $key;
                }
            }
        }
        company_save_onboard_steps($id, $keys, company_onboard_map($company));
        flash('Onboarding steps saved for ' . $company['name'] . '.');
        redirect('admin_company.php?id=' . $id);
    }
    if ($action === 'send_receipt_only') {
        $sent = send_payment_receipt($company, $user);
        if (!empty($sent['ok'])) {
            flash('Payment receipt sent to ' . ($sent['contact']['email'] ?? '') . ' from ' . product_email() . '.');
        } elseif (($sent['status'] ?? '') === 'queued') {
            flash('Payment receipt queued for ' . ($sent['contact']['email'] ?? '') . '. ' . ($sent['error'] ?? ''), 'err');
        } else {
            flash($sent['error'] ?? 'Could not send the payment receipt.', 'err');
        }
        redirect('admin_company.php?id=' . $id);
    }
    if ($action === 'send_login_credentials') {
        $target = null;
        foreach ($members as $m) {
            if (($m['role'] ?? '') === 'admin') {
                $target = $m;
                break;
            }
        }
        $target = $target ?: ($members[0] ?? null);
        if (!$target) {
            $error = 'Create a desk login before sending credentials.';
        } else {
            $reset = reset_desk_user_password($id, (int) $target['id']);
            if (empty($reset['ok'])) {
                $error = (string) ($reset['error'] ?? 'Could not prepare a temporary password.');
            } else {
                $sent = send_login_credentials_email($company, array_merge($target, ['email' => $reset['email']]), (string) $reset['password'], (int) $user['id']);
                if (!empty($sent['ok'])) {
                    flash('Login credentials sent from ' . product_email() . ' to ' . $reset['email'] . '. The temporary password is in that email. Ask them to change it after they sign in.');
                } elseif (($sent['status'] ?? '') === 'queued' || !empty($sent['error'])) {
                    flash('Credentials queued for ' . $reset['email'] . '. ' . ($sent['error'] ?? 'Mail is waiting to send.'), 'err');
                } else {
                    flash($sent['error'] ?? 'Could not send login credentials.', 'err');
                }
                redirect('admin_company.php?id=' . $id);
            }
        }
    }
    if ($action === 'reset_training') {
        if (!function_exists('company_reset_scopes') || !function_exists('company_reset_training_data')) {
            $error = 'Training reset is temporarily unavailable. Redeploy or clear OPcache, then try again.';
        } else {
            $confirm = trim(post('reset_confirm'));
            $scopes = $_POST['reset_scope'] ?? [];
            if (!is_array($scopes)) {
                $scopes = [];
            }
            if (post('reset_all') !== '') {
                $scopes = array_keys(company_reset_scopes());
            }
            if (strcasecmp($confirm, (string) $company['name']) !== 0) {
                $error = 'Type the company name exactly to confirm the reset.';
            } else {
                $done = company_reset_training_data($id, $scopes);
                if (empty($done['ok'])) {
                    $error = (string) ($done['error'] ?? 'Could not reset that desk.');
                } else {
                    flash($company['name'] . ' is ready for official use. Cleared: ' . implode(', ', $done['cleared'] ?? []) . '. Logins, branding, mailbox and paid term were kept.');
                    redirect('admin_company.php?id=' . $id);
                }
            }
        }
    }
    if ($action === 'delete_company') {
        $confirm = trim(post('delete_confirm'));
        if (strcasecmp($confirm, (string) $company['name']) !== 0) {
            $error = 'Type the company name exactly to delete it.';
        } else {
            $gone = platform_delete_company($id);
            if (empty($gone['ok'])) {
                $error = (string) ($gone['error'] ?? 'Could not delete that company.');
            } else {
                flash('Deleted ' . $gone['name'] . '. The desk and its logins are gone.');
                redirect('admin_companies.php');
            }
        }
    }
}

$company = db_one('SELECT * FROM companies WHERE id = ?', 'i', [$id]);
if (is_array($mailSticky)) {
    foreach ($mailSticky as $k => $v) {
        $company[$k] = $v;
    }
}
$brand = branding_for($id);
$members = db_all('SELECT id, name, job_title, email, role, access, created_at, last_seen_at, last_login_at FROM users WHERE company_id = ? ORDER BY role = \'admin\' DESC, id', 'i', [$id]);
$onboardDefs = onboard_step_defs();
$onboardProgress = company_onboard_progress($company);
$receiptContact = company_notice_email($id, $brand ?: [], $members);
$receiptPreview = company_expires_on($company) ? payment_receipt_copy($company, $receiptContact, $members) : null;
$useFrom = desk_now()->modify('-30 days')->format('Y-m-d');
$useTo = desk_now()->format('Y-m-d');
$deskUse = platform_usage_counts($id, $useFrom, $useTo);
$onlineNow = 0;
$lastSeen = null;
$lastLogin = null;
foreach ($members as $m) {
    if (user_is_online($m['last_seen_at'] ?? null)) {
        $onlineNow++;
    }
    $seen = (string) ($m['last_seen_at'] ?? '');
    $login = (string) ($m['last_login_at'] ?? '');
    if ($seen !== '' && ($lastSeen === null || strcmp($seen, $lastSeen) > 0)) {
        $lastSeen = $seen;
    }
    if ($login !== '' && ($lastLogin === null || strcmp($login, $lastLogin) > 0)) {
        $lastLogin = $login;
    }
}
$deskHealth = platform_desk_health(['last_seen_at' => $lastSeen, 'last_login_at' => $lastLogin]);
$resetScopes = function_exists('company_reset_scopes') ? company_reset_scopes() : [];
$deskEmails = [];
$toList = [];
foreach ($members as $m) {
    $em = strtolower(trim((string) ($m['email'] ?? '')));
    if ($em !== '') {
        $toList[] = $em;
    }
}
$brandMail = strtolower(trim((string) ($brand['email'] ?? '')));
if ($brandMail !== '') {
    $toList[] = $brandMail;
}
$toList = array_values(array_unique($toList));
if ($toList) {
    $in = implode(',', array_fill(0, count($toList), '?'));
    $types = 's' . str_repeat('s', count($toList));
    $deskEmails = db_all(
        'SELECT * FROM emails WHERE from_email = ? AND to_email IN (' . $in . ') ORDER BY id DESC LIMIT 12',
        $types,
        array_merge([product_email()], $toList)
    );
}

$isTesting = company_is_testing($company);
$selfOnboarded = function_exists('company_is_self_onboarded') && company_is_self_onboarded($company);
$testingCreds = $isTesting ? sales_testing_credentials($id) : null;
$salesAgents = function_exists('sales_agents') ? sales_agents(true) : [];
$assignedAgentId = (int) ($company['sales_agent_id'] ?? 0);
$assignedAgent = $assignedAgentId > 0 && function_exists('sales_agent') ? sales_agent($assignedAgentId) : null;
layout_admin_start($company['name'], $user);
?>
<div class="page-head">
  <div>
    <h1><?= icon('building') ?><?= h($company['name']) ?></h1>
    <p class="lede"><?php if ($isTesting): ?>Testing mode · <?= h(company_testing_remaining_label($company)) ?> · <?php endif; ?><?php if ($selfOnboarded): ?>Self-onboarded · <?php endif; ?><?= h(ucfirst((string) $company['status'])) ?> · <?= h($brand['currency'] ?? 'UGX') ?> · <?= count($members) ?> / <?= (int) company_user_limit($company) ?> user<?= count($members) === 1 ? '' : 's' ?> · <?= h(company_term_label($company)) ?><?php if (company_expires_on($company)): ?> · <?= h(company_remaining_phrase($company)) ?> · <?= h(company_expiry_date_label($company)) ?><?php endif; ?><?php if ($assignedAgent): ?> · Sales agent <?= h((string) $assignedAgent['name']) ?><?php endif; ?><?php $nob = trim((string) ($company['nature_of_business'] ?? '')); if ($nob !== ''): ?> · <?= h($nob) ?><?php endif; ?></p>
  </div>
  <div class="actions">
    <?php if ($isTesting): ?>
      <a class="btn" href="<?= h(url('sales_desk.php?id=' . $id . '&go=1')) ?>"><?= icon('desk') ?>Open desk</a>
    <?php else: ?>
      <a class="btn" href="<?= h(url('admin_desk.php?id=' . $id)) ?>"><?= icon('desk') ?>Open desk</a>
    <?php endif; ?>
    <?php if (!$isTesting && $company['status'] !== 'live'): ?>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= $id ?>">
        <input type="hidden" name="action" value="go_live">
        <button class="btn ghost" type="submit"><?= icon('check') ?>Mark live</button>
      </form>
    <?php endif; ?>
  </div>
</div>

<?php if ($error): ?><p class="flash flash-err" style="margin:0 0 16px"><?= icon('alert', 16) ?><?= h($error) ?></p><?php endif; ?>

<?php if ($isTesting): ?>
<div class="card pad-form" style="margin-bottom:16px" id="testing-controls">
  <h2 style="margin-top:0">Testing mode<?php if ($selfOnboarded): ?> · Self-onboarded<?php endif; ?></h2>
  <p class="lede" style="margin-top:0">
    <?php if ($selfOnboarded): ?>Opened via Create Account (self-register). <?php endif; ?>
    Ends <?= !empty($company['testing_expires_at']) ? h(format_date((string) $company['testing_expires_at'])) : '-' ?>
    · <?= h(company_testing_remaining_label($company)) ?>.
  </p>
  <?php if ($testingCreds): ?>
    <p><strong>Username:</strong> <code><?= h((string) ($testingCreds['email'] ?: '-')) ?></code></p>
    <p><strong>Password:</strong> <code><?= h((string) (($testingCreds['password'] !== '' ? $testingCreds['password'] : sales_testing_default_password()))) ?></code></p>
  <?php endif; ?>
  <form method="post" class="form-grid" style="margin-top:12px">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= $id ?>">
    <input type="hidden" name="action" value="testing_set_login">
    <div class="full">
      <label for="desk_email">Desk login email</label>
      <input id="desk_email" name="desk_email" type="email" required value="<?= h((string) ($testingCreds['email'] ?? '')) ?>" placeholder="FirstWord@vellisys.com">
      <p class="hint" style="margin:4px 0 0">Saving resets the password to Folio2026.</p>
    </div>
    <div class="full actions">
      <button class="btn sm" type="submit"><?= icon('check', 14) ?>Save login</button>
    </div>
  </form>
  <div class="actions wrap-actions" style="margin-top:12px">
    <form method="post" class="inline-form">
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="action" value="testing_extend">
      <input type="hidden" name="days" value="7">
      <button class="btn ghost sm" type="submit">+7 days</button>
    </form>
    <form method="post" class="inline-form">
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="action" value="testing_extend">
      <input type="hidden" name="days" value="-7">
      <button class="btn ghost sm" type="submit">-7 days</button>
    </form>
    <form method="post" class="inline-form testing-expiry-form">
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="action" value="testing_set_expiry">
      <input type="date" name="testing_expires_at" value="<?= h(!empty($company['testing_expires_at']) ? substr((string) $company['testing_expires_at'], 0, 10) : '') ?>" required>
      <button class="btn ghost sm" type="submit">Set end date</button>
    </form>
  </div>

  <div class="testing-promote" id="promote-onboard">
    <h3 style="margin:18px 0 6px">Promote to onboard</h3>
    <form method="post" class="pad-form testing-promote-form">
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="action" value="testing_promote">
      <div class="form-grid">
        <div class="full">
          <label for="promote_email">Desk login email</label>
          <input id="promote_email" name="promote_email" type="email" required value="<?= h((string) ($testingCreds['email'] ?? '')) ?>" placeholder="accounts@theircompany.com" data-promote-email>
        </div>
        <div class="full">
          <label class="check"><input type="checkbox" name="keep_email" value="1" data-keep-email> Keep the current email</label>
        </div>
        <div class="full">
          <span class="label-text">Data</span>
          <div class="testing-promote-choices">
            <label class="check"><input type="radio" name="data_mode" value="keep" checked> Keep existing data</label>
            <label class="check"><input type="radio" name="data_mode" value="clean"> Clean data</label>
          </div>
          <p class="hint" style="margin:6px 0 0">Clean removes documents, stock, clients, mail log, activities, planner and P&amp;L. Logins, branding and mailbox stay.</p>
        </div>
      </div>
      <div class="actions" style="margin-top:14px">
        <button class="btn" type="submit" onclick="return confirm('Promote this testing desk to onboard?');"><?= icon('check') ?>Promote to onboard</button>
      </div>
    </form>
  </div>
</div>
<script>
(function () {
  var form = document.querySelector('.testing-promote-form');
  if (!form) return;
  var email = form.querySelector('[data-promote-email]');
  var keep = form.querySelector('[data-keep-email]');
  if (!email || !keep) return;
  var original = email.value;
  function sync() {
    if (keep.checked) {
      email.value = original;
      email.readOnly = true;
      email.classList.add('is-readonly');
    } else {
      email.readOnly = false;
      email.classList.remove('is-readonly');
    }
  }
  keep.addEventListener('change', sync);
  sync();
})();
</script>
<?php endif; ?>

<div class="stats">
  <div class="card stat">
    <?= icon('clock', 20) ?>
    <span>Desk</span>
    <strong><?= h($deskHealth['label']) ?></strong>
    <em class="admin-health is-<?= h($deskHealth['key']) ?>"><?= h(format_when($lastSeen)) ?></em>
  </div>
  <div class="card stat">
    <?= icon('user', 20) ?>
    <span>On this desk now</span>
    <strong><?= $onlineNow ?></strong>
  </div>
  <div class="card stat">
    <?= icon('clients', 20) ?>
    <span>People onboard</span>
    <strong><?= count($members) ?> / <?= (int) company_user_limit($company) ?></strong>
  </div>
</div>
<div class="stats">
  <div class="card stat">
    <?= icon('file', 20) ?>
    <span>Sheets, last 30 days</span>
    <strong><?= (int) $deskUse['documents'] ?></strong>
  </div>
  <div class="card stat">
    <?= icon('clock', 20) ?>
    <span>Desk events, last 30 days</span>
    <strong><?= (int) $deskUse['activities'] ?></strong>
  </div>
  <div class="card stat">
    <?= icon('reports', 20) ?>
    <span>Use score</span>
    <strong><?= (int) $deskUse['score'] ?></strong>
  </div>
  <div class="card stat">
    <?= icon('user', 20) ?>
    <span>Last sign-in</span>
    <strong><?= h(format_when($lastLogin)) ?></strong>
  </div>
</div>
<p class="hint" style="margin:-8px 0 20px">This snapshot is people and how busy the desk is. What they invoiced their own clients lives on their books, not here. Paid term for Vellisys is further down.</p>

<?php
$locCountry = company_loc($company, 'country');
$locRegion = company_loc($company, 'region');
$locKnownCountry = in_array($locCountry, platform_countries(), true);
$locUg = $locCountry === 'Uganda' || ($locCountry === '' && in_array($locRegion, uganda_regions(), true));
$locUgRegion = in_array($locRegion, uganda_regions(), true) ? $locRegion : '';
?>
<form class="card form-wide" method="post" style="margin-bottom:20px" data-admin-location>
  <?= csrf_field() ?>
  <input type="hidden" name="id" value="<?= $id ?>">
  <input type="hidden" name="action" value="location">
  <div class="card-head"><h2><?= icon('pin', 16) ?>Location</h2></div>
  <p class="hint" style="padding:0 22px;margin:0 0 8px">Vellisys only. Used for country and region reports. This is not the printed address on their stationery, and the company desk cannot see or edit it.</p>
  <div class="form-grid" style="padding:0 22px">
    <div>
      <label for="loc_office">Office no</label>
      <input id="loc_office" name="loc_office" value="<?= h(company_loc($company, 'office')) ?>" placeholder="Plot 12, Suite 3">
    </div>
    <div>
      <label for="loc_street">Street name</label>
      <input id="loc_street" name="loc_street" value="<?= h(company_loc($company, 'street')) ?>" placeholder="Kampala Road">
    </div>
    <div>
      <label for="loc_city">City / district</label>
      <input id="loc_city" name="loc_city" list="loc-districts" value="<?= h(company_loc($company, 'city')) ?>" placeholder="Kampala">
      <datalist id="loc-districts">
        <?php foreach (uganda_districts() as $d): ?>
          <option value="<?= h($d) ?>">
        <?php endforeach; ?>
      </datalist>
    </div>
    <div data-loc-ug <?= $locUg ? '' : 'hidden' ?>>
      <label for="loc_region_ug">Region (Uganda)</label>
      <select id="loc_region_ug" name="loc_region_ug">
        <option value="">Select region</option>
        <?php foreach (uganda_regions() as $reg): ?>
          <option value="<?= h($reg) ?>" <?= $locUgRegion === $reg ? 'selected' : '' ?>><?= h($reg) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div data-loc-other <?= $locUg ? 'hidden' : '' ?>>
      <label for="loc_region_other">Region / state</label>
      <input id="loc_region_other" name="loc_region_other" value="<?= h($locUg ? '' : $locRegion) ?>" placeholder="County or province">
    </div>
    <div>
      <label for="loc_country">Country</label>
      <select id="loc_country" name="loc_country" data-loc-country>
        <option value="">Select country</option>
        <?php foreach (platform_countries() as $cc): ?>
          <option value="<?= h($cc) ?>" <?= $locKnownCountry && $locCountry === $cc ? 'selected' : '' ?>><?= h($cc) ?></option>
        <?php endforeach; ?>
        <option value="other" <?= $locCountry !== '' && !$locKnownCountry ? 'selected' : '' ?>>Other</option>
      </select>
    </div>
    <div data-loc-country-other <?= $locCountry !== '' && !$locKnownCountry ? '' : 'hidden' ?>>
      <label for="loc_country_other">Country name</label>
      <input id="loc_country_other" name="loc_country_other" value="<?= h($locKnownCountry ? '' : $locCountry) ?>">
    </div>
  </div>
  <div class="actions" style="padding:6px 22px 22px">
    <button class="btn sm" type="submit"><?= icon('check', 14) ?>Save location</button>
    <a class="btn ghost sm" href="<?= h(url('admin_locations.php')) ?>"><?= icon('reports', 14) ?>Location reports</a>
  </div>
</form>

<div class="desk-grid">
  <div class="card">
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= $id ?>">
      <div class="card-head">
        <h2><?= icon('check', 16) ?>Onboarding</h2>
        <span class="pill<?= $onboardProgress['done'] === $onboardProgress['total'] ? '' : ' warn' ?>"><?= (int) $onboardProgress['done'] ?> / <?= (int) $onboardProgress['total'] ?></span>
      </div>
      <p class="hint onboard-lead">Tick each step as you finish it. The last box is when the client confirms they signed in.</p>
      <ol class="onboard-list">
        <?php $stepN = 0; foreach ($onboardDefs as $key => $label): $stepN++; $isLast = $key === 'login_confirmed'; $when = company_onboard_when($company, $key); ?>
          <li class="onboard-step<?= $isLast ? ' is-last' : '' ?><?= company_onboard_done($company, $key) ? ' is-done' : '' ?>">
            <label class="onboard-tick">
              <input type="checkbox" name="onboard[<?= h($key) ?>]" value="1" <?= company_onboard_done($company, $key) ? 'checked' : '' ?>>
              <span class="onboard-num"><?= $stepN ?></span>
              <span class="onboard-copy">
                <strong><?= h($label) ?></strong>
                <?php if ($when !== ''): ?><span class="onboard-when">Done <?= h($when) ?></span><?php endif; ?>
                <?php if ($isLast): ?><span class="onboard-note">Call or write until they confirm they can open the desk, then tick this box.</span><?php endif; ?>
              </span>
            </label>
          </li>
        <?php endforeach; ?>
      </ol>
      <div class="actions onboard-actions">
        <button class="btn sm" type="submit" name="action" value="onboard_steps"><?= icon('check', 14) ?>Save steps</button>
        <button class="btn ghost sm" type="submit" name="action" value="send_login_credentials"><?= icon('mail', 14) ?>Send login credentials</button>
        <button class="btn ghost sm" type="submit" name="action" value="send_receipt_only"><?= icon('receipt', 14) ?>Send receipt email</button>
        <a class="btn ghost sm" href="<?= h(url('admin_payment_receipt.php?id=' . $id)) ?>"><?= icon('eye', 14) ?>Preview receipt</a>
      </div>
    </form>
  </div>
  <div class="card">
    <div class="card-head"><h2><?= icon('user', 16) ?>Desk logins</h2></div>
    <?php if (!$members): ?>
      <p class="empty">No users yet.</p>
    <?php else: ?>
      <div class="table-scroll">
      <table class="grid">
        <thead><tr><th>Name</th><th>Title</th><th>Sign-in email</th><th>Access</th><th>Status</th><th>Last sign-in</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($members as $m): ?>
            <tr>
              <td><?= h($m['name']) ?></td>
              <td><?= h((string) ($m['job_title'] ?? '')) ?></td>
              <td class="mono"><?= h($m['email']) ?></td>
              <td><?= h(desk_access_label((string) $m['role'], (string) ($m['access'] ?? 'books'))) ?></td>
              <td><?= (($m['status'] ?? 'live') === 'suspended') ? 'Suspended' : 'Live' ?></td>
              <td class="mono"><?php if (user_is_online($m['last_seen_at'] ?? null)): ?><span class="pill">Online</span><?php else: ?><?= h(format_when($m['last_login_at'] ?? null)) ?><?php endif; ?></td>
              <td class="row-actions">
                <div class="actions">
                  <a class="btn ghost sm" href="<?= h(url('admin_company.php?id=' . $id . '&edit_user=' . (int) $m['id'])) ?>">Edit</a>
                  <form method="post" onsubmit="return confirm('Reset this password to a new temporary one?');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <input type="hidden" name="action" value="reset_user_password">
                    <input type="hidden" name="user_id" value="<?= (int) $m['id'] ?>">
                    <button class="btn ghost sm" type="submit">Reset p/w</button>
                  </form>
                  <?php if (($m['status'] ?? 'live') === 'suspended'): ?>
                    <form method="post">
                      <?= csrf_field() ?>
                      <input type="hidden" name="id" value="<?= $id ?>">
                      <input type="hidden" name="action" value="restore_user">
                      <input type="hidden" name="user_id" value="<?= (int) $m['id'] ?>">
                      <button class="btn ghost sm" type="submit">Restore</button>
                    </form>
                  <?php else: ?>
                    <form method="post" onsubmit="return confirm('Suspend this login?');">
                      <?= csrf_field() ?>
                      <input type="hidden" name="id" value="<?= $id ?>">
                      <input type="hidden" name="action" value="suspend_user">
                      <input type="hidden" name="user_id" value="<?= (int) $m['id'] ?>">
                      <button class="btn ghost sm" type="submit">Suspend</button>
                    </form>
                  <?php endif; ?>
                  <form method="post" onsubmit="return confirm('Delete this desk login?');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= $id ?>">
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
    <?php if ($editMember): ?>
      <?php
        $eAccess = ((string) ($editMember['access'] ?? 'books')) === 'sales' ? 'sales' : 'books';
        $eFeat = parse_user_features($editMember['features'] ?? '', $eAccess);
        $eIsAdmin = ($editMember['role'] ?? '') === 'admin';
      ?>
    <form class="form" method="post" style="padding-bottom:18px">
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="action" value="edit_user">
      <input type="hidden" name="user_id" value="<?= (int) $editMember['id'] ?>">
      <p class="hint">Edit <?= h($editMember['email']) ?>. Leave the password blank to keep the current one.</p>
      <label for="edit_user_name">Name</label>
      <input id="edit_user_name" name="user_name" required value="<?= h((string) $editMember['name']) ?>">
      <label for="edit_user_title">Title</label>
      <input id="edit_user_title" name="user_title" value="<?= h((string) ($editMember['job_title'] ?? '')) ?>">
      <label for="edit_user_email">Sign-in email</label>
      <input id="edit_user_email" name="user_email" type="email" required value="<?= h((string) $editMember['email']) ?>">
      <p class="hint">Used to open the desk. Not printed on documents.</p>
      <?php if (!$eIsAdmin): ?>
      <label for="edit_user_access">Access</label>
      <select id="edit_user_access" name="user_access" data-access-select>
        <?php foreach (desk_staff_access_levels() as $key => $info): ?>
          <option value="<?= h($key) ?>" <?= $eAccess === $key ? 'selected' : '' ?>><?= h($info['label']) ?></option>
        <?php endforeach; ?>
      </select>
      <?php render_desk_feature_checks($eFeat, 'features[]', $company); ?>
      <?php endif; ?>
      <label for="edit_user_password">New password (optional)</label>
      <input id="edit_user_password" name="user_password" type="password" minlength="8" autocomplete="new-password">
      <?php if (plan_includes_branches((string) ($company['plan'] ?? 'sme'))): ?>
      <label for="edit_user_branch">Branch</label>
      <select id="edit_user_branch" name="user_branch">
        <?php render_branch_options((int) ($editMember['branch_id'] ?? 0), true, $id); ?>
      </select>
      <?php endif; ?>
      <div class="actions" style="margin-top:12px">
        <button class="btn sm" type="submit"><?= icon('check', 14) ?>Save login</button>
        <a class="btn ghost sm" href="<?= h(url('admin_company.php?id=' . $id)) ?>">Cancel</a>
      </div>
    </form>
    <?php endif; ?>
      <?php if (!$editMember && count($members) < company_user_limit($company)): ?>
    <form class="form" method="post" style="padding-bottom:18px" data-access-features="new">
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="action" value="add_user">
      <p class="hint">Seats: <?= count($members) ?> of <?= (int) company_user_limit($company) ?>. This plan allows up to <?= (int) plan_user_limit_max($company) ?> users. You choose how many this desk gets. The first login is the company admin.</p>
      <label for="user_name">Add a desk user</label>
      <input id="user_name" name="user_name" required placeholder="Name">
      <label for="user_title">Title</label>
      <input id="user_title" name="user_title" placeholder="Accountant">
      <label for="user_email">Sign-in email</label>
      <input id="user_email" name="user_email" type="email" required placeholder="admin@company.com">
      <p class="hint">Used to open the desk. Not printed on documents.</p>
      <label for="user_access">Access</label>
      <select id="user_access" name="user_access" data-access-select>
        <?php foreach (desk_staff_access_levels() as $key => $info): ?>
          <option value="<?= h($key) ?>"><?= h($info['label']) ?></option>
        <?php endforeach; ?>
      </select>
      <?php render_desk_feature_checks(desk_feature_defaults('books'), 'features[]', $company); ?>
      <label for="user_password">Temporary password</label>
      <input id="user_password" name="user_password" value="<?= h(default_desk_password()) ?>">
      <?php if (plan_includes_branches((string) ($company['plan'] ?? 'sme'))): ?>
      <label for="user_branch">Branch</label>
      <select id="user_branch" name="user_branch">
        <?php render_branch_options(0, true, $id); ?>
      </select>
      <?php endif; ?>
      <div class="actions" style="margin-top:12px">
        <button class="btn sm" type="submit"><?= icon('plus', 14) ?>Create login</button>
      </div>
    </form>
      <?php elseif (!$editMember): ?>
        <p class="hint">All <?= (int) company_user_limit($company) ?> seats are in use.</p>
      <?php endif; ?>
  </div>
</div>

<form class="card form-wide" method="post" style="margin-top:16px" id="term">
  <?= csrf_field() ?>
  <input type="hidden" name="id" value="<?= $id ?>">
  <input type="hidden" name="action" value="term">
  <div class="card-head"><h2><?= icon('calendar', 16) ?>Paid term</h2></div>
  <div class="form-grid" style="padding:0 22px">
    <div>
      <label for="paid_from">Paid from</label>
      <input id="paid_from" name="paid_from" type="date" value="<?= h((string) ($company['paid_from'] ?: date('Y-m-d'))) ?>">
    </div>
    <div>
      <label for="paid_term">Number</label>
      <input id="paid_term" name="paid_term" type="number" min="0" max="520" step="0.01" value="<?= h(format_paid_term_number((float) ($company['paid_term'] ?? 0))) ?>">
    </div>
    <div>
      <label for="paid_unit">Unit</label>
      <select id="paid_unit" name="paid_unit">
        <option value="weeks" <?= ($company['paid_unit'] ?? '') === 'weeks' ? 'selected' : '' ?>>Weeks</option>
        <option value="months" <?= ($company['paid_unit'] ?? 'months') === 'months' ? 'selected' : '' ?>>Months</option>
        <option value="years" <?= ($company['paid_unit'] ?? '') === 'years' ? 'selected' : '' ?>>Years</option>
      </select>
    </div>
    <div>
      <label for="fee_amount">Fee for this term</label>
      <input id="fee_amount" name="fee_amount" inputmode="decimal" value="<?= h(company_fee_amount($company) > 0 ? (string) company_fee_amount($company) : '') ?>" placeholder="0">
    </div>
    <div>
      <label for="fee_paid">Amount paid</label>
      <input id="fee_paid" name="fee_paid" inputmode="decimal" value="<?= h(company_fee_paid($company) > 0 ? (string) company_fee_paid($company) : '') ?>" placeholder="Same as fee if left blank">
    </div>
    <div>
      <label for="fee_currency">Fee currency</label>
      <?php currency_field('fee_currency', 'fee_currency', company_fee_currency($company)); ?>
    </div>
  </div>
  <div style="padding:0 22px 22px">
    <p class="hint" style="margin:8px 0 12px">
      <?php if (company_expires_on($company)): ?>
        Current expiry <?= h(format_date($company['expires_at'])) ?> · <?= h(company_remaining_phrase($company)) ?>.
        Activated <?= h(company_activated_term_label($company)) ?>.
        Balance <?= h(money(company_fee_balance($company), company_fee_currency($company))) ?>.
        Saving activates time in proportion to amount paid / fee (for example 60,000 of 200,000 on 1 year → about 3 months, 18 days) and keeps Finances Taken in in sync. Set number to 0 to clear the term (fees already collected stay on Finances).
      <?php else: ?>
        Set the quoted term (weeks, months or years) and fee. Amount paid activates only that share of the term - for example 60,000 of 200,000 on 1 year activates about 3 months, 18 days. Reports list desks one month from expiry so you can chase renewals.
      <?php endif; ?>
    </p>
    <div class="actions admin-term-actions">
      <button class="btn" type="submit"><?= icon('check') ?>Save paid term</button>
      <button class="btn ghost" type="submit" name="send_receipt" value="1"><?= icon('receipt', 16) ?>Save and send receipt</button>
      <?php if ($receiptPreview): ?>
        <a class="btn ghost" href="<?= h(url('admin_payment_receipt.php?id=' . $id)) ?>"><?= icon('eye', 16) ?>Preview receipt</a>
        <a class="btn ghost" href="<?= h(payment_receipt_whatsapp_url($company)) ?>" target="_blank" rel="noopener"><?= icon('whatsapp', 16) ?>WhatsApp</a>
      <?php endif; ?>
      <a class="btn ghost" href="<?= h(url('admin_finances.php?pay=' . $id . '#make-payment')) ?>"><?= icon('bank', 16) ?>Make payment</a>
    </div>
    <?php if ($receiptPreview): ?>
      <details class="receipt-preview" style="margin-top:16px">
        <summary>Payment receipt template</summary>
        <p class="hint">Shows period, amount paid and balance remaining. Sent from <?= h(product_email()) ?> to <?= h($receiptContact['email'] !== '' ? $receiptContact['email'] : 'the company email on file') ?>. Use Preview receipt to share on WhatsApp.</p>
        <div class="mail-preview">
          <div class="mail-preview-head"><?= h($receiptPreview['subject']) ?></div>
          <iframe title="Payment receipt preview" srcdoc="<?= h(email_html_preview($receiptPreview['html'])) ?>"></iframe>
        </div>
      </details>
    <?php endif; ?>
  </div>
</form>
<form class="card form-wide" method="post" style="margin-top:12px" id="extend-days">
  <?= csrf_field() ?>
  <input type="hidden" name="id" value="<?= $id ?>">
  <input type="hidden" name="action" value="extend_days">
  <div class="card-head"><h2><?= icon('calendar', 16) ?>Add days</h2></div>
  <div class="form-grid" style="padding:0 22px 8px">
    <div>
      <label for="extend_days">Days to add</label>
      <input id="extend_days" name="extend_days" type="number" min="-366" max="366" step="1" value="7">
      <p class="hint">Grace time without changing amount paid. Use 7 for a week. Negative days pull the end date earlier. If already expired, days count from today.</p>
    </div>
  </div>
  <div class="actions" style="padding:0 22px 22px">
    <button class="btn" type="submit"><?= icon('plus', 16) ?>Add days</button>
    <button class="btn ghost" type="submit" name="extend_days" value="7">+7 days</button>
    <button class="btn ghost" type="submit" name="extend_days" value="14">+14 days</button>
    <button class="btn ghost" type="submit" name="extend_days" value="30">+30 days</button>
  </div>
</form>

<?php
  $mailProvider = (string) ($company['mail_provider'] ?? 'hostinger');
  if (!isset(mail_provider_presets()[$mailProvider])) {
      $mailProvider = 'hostinger';
  }
  $mailEnds = mail_provider_endpoints($mailProvider, [
      'smtp_host' => (string) ($company['smtp_host'] ?? ''),
      'smtp_port' => (int) ($company['smtp_port'] ?? 0),
      'smtp_secure' => (string) ($company['smtp_secure'] ?? ''),
      'pop_host' => (string) ($company['pop_host'] ?? ''),
      'pop_port' => (int) ($company['pop_port'] ?? 0),
      'imap_host' => (string) ($company['imap_host'] ?? ''),
      'imap_port' => (int) ($company['imap_port'] ?? 0),
  ]);
  $readyAcct = company_mail_account($company);
?>
<form class="card form-wide" method="post" style="margin-top:16px" data-mail-box data-mail-provider-current="<?= h($mailProvider) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="id" value="<?= $id ?>">
  <div class="card-head"><h2><?= icon('send', 16) ?>Sending mailbox</h2></div>
  <div class="form-grid" style="padding:0 22px">
    <div>
      <label for="mail_provider">Mail type</label>
      <select id="mail_provider" name="mail_provider" data-mail-provider>
        <?php foreach (mail_provider_presets() as $key => $preset): ?>
          <option value="<?= h($key) ?>" <?= $mailProvider === $key ? 'selected' : '' ?>><?= h($preset['label']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label for="mail_email">Mailbox email</label>
      <input id="mail_email" name="mail_email" type="email" value="<?= h((string) ($company['mail_email'] ?? '')) ?>" placeholder="you@company.com" autocomplete="off" data-lpignore="true" data-1p-ignore="true" spellcheck="false">
    </div>
    <div>
      <label for="mail_password" data-mail-pass-label>Password</label>
      <?php render_password_toggle_field(
          'mail_password',
          'mail_password',
          !empty($company['mail_password']) ? 'Saved · leave blank to keep' : 'App Password or mailbox password'
      ); ?>
      <p class="hint" style="margin:6px 0 0" data-mail-pass-hint hidden></p>
    </div>
    <div>
      <label for="mail_from_name">From name</label>
      <input id="mail_from_name" name="mail_from_name" value="<?= h((string) (($company['mail_from_name'] ?? '') !== '' ? $company['mail_from_name'] : $company['name'])) ?>">
    </div>
  </div>

  <div class="mail-gmail-steps" data-mail-gmail-steps<?= $mailProvider === 'gmail' ? '' : ' hidden' ?> style="padding:4px 22px 0">
    <ol class="hint" style="margin:0;padding-left:18px;line-height:1.55">
      <li>Open <a href="https://myaccount.google.com/security" target="_blank" rel="noopener">Google Account → Security</a> and turn on <strong>2-Step Verification</strong>.</li>
      <li>Open <a href="https://myaccount.google.com/apppasswords" target="_blank" rel="noopener">App passwords</a>, create one for “Mail”, copy the 16 characters.</li>
      <li>Paste that App Password below (spaces are fine). Do <strong>not</strong> use the normal Gmail login password.</li>
      <li>Click <strong>Save mailbox</strong>, then <strong>Send test</strong>. The test arrives in <?= h(product_email()) ?>.</li>
    </ol>
    <p class="hint" style="margin:8px 0 0">Google Workspace: your admin must allow App Passwords. If App Passwords are blocked, Gmail SMTP cannot connect from Vellisys.</p>
  </div>

  <div class="mail-yahoo-steps" data-mail-yahoo-steps<?= $mailProvider === 'yahoo' ? '' : ' hidden' ?> style="padding:4px 22px 0">
    <ol class="hint" style="margin:0;padding-left:18px;line-height:1.55">
      <li>Open <a href="https://login.yahoo.com/account/security" target="_blank" rel="noopener">Yahoo Account Security</a> and turn on <strong>2-Step Verification</strong> if it is not already on.</li>
      <li>Choose <strong>Generate app password</strong> (or App passwords), create one for Mail, copy the 16 characters.</li>
      <li>Paste that App Password below (spaces are fine). Do <strong>not</strong> use the normal Yahoo login password.</li>
      <li>Click <strong>Save mailbox</strong>, then <strong>Send test</strong>. The test arrives in <?= h(product_email()) ?>.</li>
    </ol>
  </div>

  <div style="padding:12px 22px 0">
    <p class="hint" style="margin:0 0 8px" data-mail-help><?= h(mail_provider_hint($mailProvider)) ?></p>
    <p class="hint" style="margin:0" data-mail-endpoint-summary>
      Sends via <strong><?= h((string) $mailEnds['smtp_host']) ?>:<?= (int) $mailEnds['smtp_port'] ?></strong>
      (<?= h(strtoupper((string) $mailEnds['smtp_secure'])) ?>).
      Hosts are locked for Hostinger, Titan, Gmail and Yahoo - only Custom edits them.
    </p>
  </div>

  <details class="mail-advanced" data-mail-advanced<?= $mailProvider === 'custom' ? ' open' : '' ?> style="padding:8px 22px 0">
    <summary style="cursor:pointer;font-weight:700;color:var(--brand-ink,#08143A)">Advanced SMTP / POP / IMAP</summary>
    <div class="form-grid" style="padding:12px 0 0">
      <div>
        <label for="smtp_host">SMTP host</label>
        <input id="smtp_host" name="smtp_host" data-mail-field="smtp_host" value="<?= h((string) $mailEnds['smtp_host']) ?>"<?= $mailProvider === 'custom' ? '' : ' readonly' ?>>
      </div>
      <div>
        <label for="smtp_port">SMTP port</label>
        <input id="smtp_port" name="smtp_port" type="number" data-mail-field="smtp_port" value="<?= (int) $mailEnds['smtp_port'] ?>"<?= $mailProvider === 'custom' ? '' : ' readonly' ?>>
      </div>
      <div>
        <label for="smtp_secure">SMTP security</label>
        <select id="smtp_secure" name="smtp_secure" data-mail-field="smtp_secure"<?= $mailProvider === 'custom' ? '' : ' disabled' ?>>
          <?php foreach (['ssl' => 'SSL (465)', 'tls' => 'STARTTLS (587)', 'none' => 'None'] as $k => $label): ?>
            <option value="<?= h($k) ?>" <?= (string) $mailEnds['smtp_secure'] === $k ? 'selected' : '' ?>><?= h($label) ?></option>
          <?php endforeach; ?>
        </select>
        <?php if ($mailProvider !== 'custom'): ?>
          <input type="hidden" name="smtp_secure" value="<?= h((string) $mailEnds['smtp_secure']) ?>" data-mail-secure-fallback>
        <?php endif; ?>
      </div>
      <div>
        <label for="pop_host">POP host</label>
        <input id="pop_host" name="pop_host" data-mail-field="pop_host" value="<?= h((string) $mailEnds['pop_host']) ?>"<?= $mailProvider === 'custom' ? '' : ' readonly' ?>>
      </div>
      <div>
        <label for="pop_port">POP port</label>
        <input id="pop_port" name="pop_port" type="number" data-mail-field="pop_port" value="<?= (int) $mailEnds['pop_port'] ?>"<?= $mailProvider === 'custom' ? '' : ' readonly' ?>>
      </div>
      <div>
        <label for="imap_host">IMAP host</label>
        <input id="imap_host" name="imap_host" data-mail-field="imap_host" value="<?= h((string) $mailEnds['imap_host']) ?>"<?= $mailProvider === 'custom' ? '' : ' readonly' ?>>
      </div>
      <div>
        <label for="imap_port">IMAP port</label>
        <input id="imap_port" name="imap_port" type="number" data-mail-field="imap_port" value="<?= (int) $mailEnds['imap_port'] ?>"<?= $mailProvider === 'custom' ? '' : ' readonly' ?>>
      </div>
    </div>
  </details>

  <div style="padding:12px 22px 22px">
    <p class="hint" style="margin:0 0 12px">
      Desk Settings show this address as locked - only Super Admin can change it. Passwords are encrypted at rest.
      Send test uses the company logo and colours and is delivered to <?= h(product_email()) ?><?= platform_alert_email() !== '' ? ' (and your alert email)' : '' ?>.
      <?php if ($readyAcct): ?>
        <strong>Ready:</strong> sending via <?= h((string) ($readyAcct['host'] ?? '')) ?>:<?= (int) ($readyAcct['port'] ?? 0) ?> as <?= h((string) ($readyAcct['from_email'] ?? '')) ?>.
      <?php else: ?>
        <strong>Not ready:</strong> pick the mail type, enter the mailbox and password, then Save.
      <?php endif; ?>
    </p>
    <div class="actions">
      <button class="btn" type="submit" name="action" value="mailbox"><?= icon('check') ?>Save mailbox</button>
      <button class="btn ghost" type="submit" name="action" value="mailbox_test"><?= icon('send', 16) ?>Send test</button>
    </div>
  </div>
</form>
<script type="application/json" data-mail-presets><?= json_encode(mail_provider_presets(), JSON_UNESCAPED_SLASHES) ?></script>

<form class="card form-wide" method="post" style="margin-top:16px" id="admin-company-profile">
  <?= csrf_field() ?>
  <input type="hidden" name="id" value="<?= $id ?>">
  <input type="hidden" name="action" value="profile">
  <div class="card-head"><h2><?= icon('settings', 16) ?>Company</h2></div>
  <div class="form-grid" style="padding:0 22px">
    <div>
      <label for="name">Legal name</label>
      <input id="name" name="name" required value="<?= h($company['name']) ?>">
    </div>
    <div>
      <?php render_nature_of_business_field((string) ($company['nature_of_business'] ?? '')); ?>
    </div>
    <div>
      <label for="status">Status</label>
      <select id="status" name="status">
        <?php foreach (['onboarding' => 'Onboarding', 'live' => 'Live', 'suspended' => 'Suspended'] as $k => $label): ?>
          <option value="<?= h($k) ?>" <?= $company['status'] === $k ? 'selected' : '' ?>><?= h($label) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label for="sales_agent_id">Sales agent</label>
      <select id="sales_agent_id" name="sales_agent_id">
        <option value="">Unassigned</option>
        <?php foreach ($salesAgents as $a): ?>
          <option value="<?= (int) $a['id'] ?>" <?= $assignedAgentId === (int) $a['id'] ? 'selected' : '' ?>><?= h((string) $a['name']) ?><?= trim((string) ($a['email'] ?? '')) !== '' ? ' · ' . h((string) $a['email']) : '' ?></option>
        <?php endforeach; ?>
      </select>
      <p class="hint">This agent’s sale and the person who supports the client. They see fee, amount paid and balance under Companies in the sales portal.</p>
    </div>
    <div>
      <label for="user_limit">Logins allowed</label>
      <select id="user_limit" name="user_limit" data-user-limit>
        <?php $limitMax = plan_user_limit_max($company); ?>
        <?php for ($n = 1; $n <= 4; $n++): ?>
          <option value="<?= $n ?>" data-min-plan="<?= $n <= 2 ? 'starter' : ($n === 3 ? 'sme' : 'office') ?>" <?= company_user_limit($company) === $n ? 'selected' : '' ?>><?= h(desk_user_limit_choice_label($n)) ?></option>
        <?php endfor; ?>
      </select>
      <p class="hint">Vellisys Start up to 2, Business up to 3, Pro up to 4. You give this desk the number it may use (now <?= (int) $limitMax ?> max on this plan).</p>
    </div>
    <div>
      <label for="plan">Plan</label>
      <select id="plan" name="plan" data-planner-plan data-plan-user-max>
        <?php foreach (company_plan_options() as $key => $label): ?>
          <option value="<?= h($key) ?>" data-max-users="<?= (int) plan_user_limit_max($key) ?>" <?= normalize_company_plan((string) ($company['plan'] ?? 'sme')) === $key ? 'selected' : '' ?>><?= h($label) ?></option>
        <?php endforeach; ?>
      </select>
      <p class="hint">Vellisys Business and Pro unlock Branches (and can auto-enable Planner). Detach modules below after onboard.</p>
    </div>
  </div>
  <div style="padding:0 22px 22px">
    <label for="notes">Internal notes</label>
    <textarea id="notes" name="notes" rows="3"><?= h((string) $company['notes']) ?></textarea>
    <?php render_client_fields_admin($company); ?>
    <input type="hidden" name="company_modules_posted" value="1">
    <?php
      if (function_exists('render_company_modules_fields')) {
          render_company_modules_fields($company);
          render_desk_kinds_fields($company, false);
      } else {
          render_desk_kinds_fields($company);
      }
    ?>
    <div class="actions sticky-save" style="margin-top:12px">
      <button class="btn" type="submit"><?= icon('check') ?>Save company</button>
    </div>
  </div>
</form>

<div class="admin-company-save-dock" aria-label="Save company">
  <button class="btn" type="submit" form="admin-company-profile"><?= icon('check') ?>Save company</button>
</div>

<form class="card form-wide" method="post" enctype="multipart/form-data" style="margin-top:16px">
  <?= csrf_field() ?>
  <input type="hidden" name="id" value="<?= $id ?>">
  <input type="hidden" name="action" value="branding">
  <div class="card-head"><h2><?= icon('palette', 16) ?>Stationery</h2></div>
  <p class="lede" style="padding:0 22px 0">Logo and two brand colours, matching Settings. Tap a colour square to open the colour picker. Use Eyedrop to sample from the page.</p>
  <div class="form-grid" style="padding:0 22px">
    <div>
      <label for="tagline">Tagline</label>
      <input id="tagline" name="tagline" maxlength="180" value="<?= h((string) ($brand['tagline'] ?? '')) ?>" placeholder="Optional - printed under the company name">
      <p class="hint">Optional. Shown on documents only when saved. Trade sheets use “Deals in: …”; other templates show the plain line. Leave blank to hide.</p>
    </div>
    <div>
      <label for="prefix">Prefix</label>
      <input id="prefix" name="prefix" value="<?= h((string) ($brand['prefix'] ?? '')) ?>">
    </div>
    <div>
      <label for="currency-pick">Currency</label>
      <?php currency_field('currency', 'currency', (string) ($brand['currency'] ?? 'UGX'), ['data-fx-home-input' => true]); ?>
      <p class="hint">Choose the desk currency, or type a custom three-letter primary code.</p>
    </div>
    <div>
      <label for="fx_ugx_per_usd">1 USD equals</label>
      <div class="fx-row">
        <input id="fx_ugx_per_usd" name="fx_ugx_per_usd" inputmode="decimal" value="<?= h(rtrim(rtrim(number_format((float) ($brand['fx_ugx_per_usd'] ?? 1), 4, '.', ''), '0'), '.')) ?>">
        <span data-fx-home-label><?= h(normalize_currency((string) ($brand['currency'] ?? 'UGX'), 'UGX')) ?></span>
      </div>
    </div>
    <div>
      <label for="tin">TIN</label>
      <input id="tin" name="tin" value="<?= h((string) ($brand['tin'] ?? '')) ?>">
    </div>
    <div>
      <label for="vat_no">VAT / VRN</label>
      <input id="vat_no" name="vat_no" value="<?= h((string) ($brand['vat_no'] ?? '')) ?>">
    </div>
    <div>
      <label for="phone">Phone</label>
      <input id="phone" name="phone" value="<?= h((string) ($brand['phone'] ?? '')) ?>">
    </div>
    <div>
      <label for="email">Email on documents</label>
      <input id="email" name="email" type="email" value="<?= h((string) ($brand['email'] ?? '')) ?>" placeholder="accounts@company.com">
      <p class="hint">Printed on sheets. Desk sign-in emails are managed under People / Logins.</p>
    </div>
    <div>
      <label for="website">Website</label>
      <input id="website" name="website" value="<?= h((string) ($brand['website'] ?? '')) ?>">
    </div>
    <div>
      <label for="city">City</label>
      <input id="city" name="city" value="<?= h((string) ($brand['city'] ?? '')) ?>">
    </div>
  </div>
  <div style="padding:0 22px 22px">
    <label for="address">Address</label>
    <input id="address" name="address" value="<?= h((string) ($brand['address'] ?? '')) ?>">
    <div class="form-grid">
      <div>
        <label for="bank_name">Bank</label>
        <input id="bank_name" name="bank_name" value="<?= h((string) ($brand['bank_name'] ?? '')) ?>">
      </div>
      <div>
        <label for="account_name">Account name</label>
        <input id="account_name" name="account_name" value="<?= h((string) ($brand['account_name'] ?? '')) ?>">
      </div>
      <div>
        <label for="account_number">Account number</label>
        <input id="account_number" name="account_number" value="<?= h((string) ($brand['account_number'] ?? '')) ?>">
      </div>
      <div>
        <label for="brand_color">Primary</label>
        <?php render_color_row('brand_color', (string) ($brand['brand_color'] ?? ''), 'primary', '#82B440'); ?>
      </div>
      <div>
        <label for="brand_accent">Accent</label>
        <?php render_color_row('brand_accent', (string) ($brand['brand_accent'] ?? ''), 'accent', '#C6A15B'); ?>
      </div>
    </div>
    <label for="logo">Logo</label>
    <input id="logo" name="logo" type="file" accept="image/*">
    <?php $adminLogo = logo_url($brand); if ($adminLogo !== ''): ?>
      <div class="logo-preview"><img src="<?= h($adminLogo) ?>" alt=""></div>
    <?php else: ?>
      <p class="hint" style="margin:6px 0 0">No logo - desk shows initials <?= h(brand_initials($brand)) ?>.</p>
    <?php endif; ?>
    <label for="payment_note">Payment note</label>
    <textarea id="payment_note" name="payment_note" rows="3"><?= h((string) ($brand['payment_note'] ?? '')) ?></textarea>
    <label for="invoice_comments">Invoice comments</label>
    <textarea id="invoice_comments" name="invoice_comments" rows="4"><?= h((string) ($brand['invoice_comments'] ?? '')) ?></textarea>
    <p class="hint">Only invoices. Receipts use the receipt comments below.</p>
    <label for="receipt_comments">Receipt comments</label>
    <textarea id="receipt_comments" name="receipt_comments" rows="3"><?= h((string) ($brand['receipt_comments'] ?? '')) ?></textarea>
    <div class="actions" style="margin-top:16px">
      <button class="btn" type="submit"><?= icon('check') ?>Save stationery</button>
    </div>
  </div>
</form>

<div class="card form-wide" style="margin-top:16px" id="reset">
  <div class="card-head"><h2><?= icon('alert', 16) ?>Training reset</h2></div>
  <div style="padding:0 22px 8px">
    <p class="lede">After a training run, clear practice data so this desk is as good as new for official books. Logins, branding, mailbox and paid term stay. Tick what to delete.</p>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="action" value="reset_training">
      <label class="check" style="margin-bottom:10px"><input type="checkbox" name="reset_all" value="1" data-reset-all> Everything listed below</label>
      <div class="form-grid">
        <?php foreach ($resetScopes as $key => $label): ?>
          <label class="check"><input type="checkbox" name="reset_scope[]" value="<?= h($key) ?>" data-reset-scope> <?= h($label) ?></label>
        <?php endforeach; ?>
      </div>
      <p class="hint">Clients also clears documents, because sheets hang off client records.</p>
      <label for="reset_confirm">Type <?= h($company['name']) ?> to confirm</label>
      <input id="reset_confirm" name="reset_confirm" required autocomplete="off" placeholder="<?= h($company['name']) ?>">
      <div class="actions" style="margin:12px 0 8px">
        <button class="btn danger" type="submit" onclick="return confirm('Clear the selected practice data on <?= h($company['name']) ?>? This cannot be undone.');"><?= icon('alert', 16) ?>Reset selected data</button>
      </div>
    </form>
  </div>
</div>

<div class="card" style="margin-top:16px" id="vellisys-mail">
  <div class="card-head">
    <h2><?= icon('letter', 16) ?>Letters from <?= h(product_email()) ?></h2>
    <a class="btn ghost sm" href="<?= h(url('admin_mail.php')) ?>">All platform mail</a>
  </div>
  <?php if (!$deskEmails): ?>
    <p class="empty">No letters from <?= h(product_email()) ?> to this desk yet.</p>
  <?php else: ?>
    <div class="table-scroll">
      <table class="grid">
        <thead><tr><th>When</th><th>To</th><th>Subject</th><th>Status</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($deskEmails as $row): ?>
            <tr>
              <td class="mono"><?= h(substr((string) $row['created_at'], 0, 16)) ?></td>
              <td class="mono"><?= h($row['to_email']) ?></td>
              <td><?= h($row['subject']) ?></td>
              <td><span class="pill<?= $row['status'] === 'queued' ? ' warn' : '' ?>"><?= h($row['status']) ?></span></td>
              <td><a class="btn ghost sm" href="<?= h(url('admin_mail.php?id=' . (int) $row['id'])) ?>">View</a></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<div class="card form-wide" style="margin-top:16px" id="password-reset">
  <div class="card-head"><h2><?= icon('lock', 16) ?>Password reset</h2></div>
  <div style="padding:0 22px 22px">
    <p class="lede">Reset a desk login to <strong>Folio2026</strong> and email it to that person, or reset every login on this company.</p>
    <?php if (!$members): ?>
      <p class="empty" style="padding:8px 0 0">No desk logins on this company yet.</p>
    <?php else: ?>
      <div class="table-scroll" style="margin:0 0 14px">
        <table class="grid">
          <thead>
            <tr>
              <th>Name</th>
              <th>Sign-in email</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($members as $m): ?>
              <tr>
                <td><?= h((string) ($m['name'] ?? '')) ?></td>
                <td class="mono"><?= h((string) ($m['email'] ?? '')) ?></td>
                <td class="row-actions">
                  <form method="post" class="inline-form" onsubmit="return confirm('Reset password for <?= h((string) ($m['email'] ?? '')) ?> to Folio2026 and email it to them?');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <input type="hidden" name="action" value="reset_and_send_password">
                    <input type="hidden" name="user_id" value="<?= (int) ($m['id'] ?? 0) ?>">
                    <button class="btn sm" type="submit"><?= icon('mail', 14) ?>Reset and send email</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= $id ?>">
        <input type="hidden" name="action" value="reset_passwords_default">
        <p class="hint" style="margin:0 0 10px">Or reset all <?= count($members) ?> login<?= count($members) === 1 ? '' : 's' ?> to Folio2026 without emailing.</p>
        <div class="actions">
          <button class="btn ghost" type="submit" onclick="return confirm('Reset all desk passwords on <?= h($company['name']) ?> to Folio2026?');"><?= icon('lock', 16) ?>Reset all to Folio2026</button>
        </div>
      </form>
    <?php endif; ?>
  </div>
</div>

<div class="card form-wide" style="margin-top:16px" id="delete-company">
  <div class="card-head"><h2><?= icon('trash', 16) ?>Delete company</h2></div>
  <div style="padding:0 22px 22px">
    <p class="lede">Remove this desk from Vellisys. Logins, books, stock, branding and the assigned mailbox leave with it. Super-admin fee history stays. This cannot be undone.</p>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="action" value="delete_company">
      <label for="delete_confirm">Type <?= h($company['name']) ?> to confirm</label>
      <input id="delete_confirm" name="delete_confirm" required autocomplete="off" placeholder="<?= h($company['name']) ?>">
      <div class="actions" style="margin:12px 0 0">
        <button class="btn danger" type="submit" onclick="return confirm('Delete this company permanently? The desk and its logins cannot be recovered.');"><?= icon('trash', 16) ?>Delete company</button>
      </div>
    </form>
  </div>
</div>
<?php
$featDefaults = json_encode([
    'books' => desk_feature_defaults('books'),
    'sales' => desk_feature_defaults('sales'),
], JSON_UNESCAPED_UNICODE);
layout_end('<script>window.vellisysFeatureDefaults=' . $featDefaults . ';</script><script src="' . h(asset('js/people-access.js')) . '"></script><script>
(function () {
  var form = document.querySelector("[data-admin-location]");
  if (!form) return;
  var country = form.querySelector("[data-loc-country]");
  var ug = form.querySelector("[data-loc-ug]");
  var other = form.querySelector("[data-loc-other]");
  var otherCountry = form.querySelector("[data-loc-country-other]");
  function sync() {
    var v = country ? country.value : "";
    var isUg = v === "Uganda" || v === "";
    if (ug) ug.hidden = !isUg;
    if (other) other.hidden = isUg;
    if (otherCountry) otherCountry.hidden = v !== "other";
  }
  if (country) country.addEventListener("change", sync);
  sync();
})();
(function () {
  var all = document.querySelector("[data-reset-all]");
  var boxes = document.querySelectorAll("[data-reset-scope]");
  if (!all || !boxes.length) return;
  all.addEventListener("change", function () {
    boxes.forEach(function (b) { b.checked = all.checked; });
  });
})();
</script>');
?>
