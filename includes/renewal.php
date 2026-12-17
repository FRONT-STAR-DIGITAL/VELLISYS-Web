<?php
declare(strict_types=1);

/**
 * Desk self-renewal helpers: early “Add time”, expiry invoices, pending recheck.
 */

function company_renewal_default_days(array $company): int
{
    $opts = company_renewal_day_options();
    $quoted = function_exists('company_quoted_term_days') ? company_quoted_term_days($company) : 365;
    $best = 365;
    $bestDiff = PHP_INT_MAX;
    foreach ($opts as $d) {
        $diff = abs($d - $quoted);
        if ($diff < $bestDiff) {
            $bestDiff = $diff;
            $best = $d;
        }
    }
    return in_array($best, $opts, true) ? $best : 365;
}

/** Desk admin contact for renewal mail / Pesapal billing. */
function company_renewal_contact(array $company): array
{
    $cid = (int) ($company['id'] ?? 0);
    $name = '';
    $email = '';
    if ($cid > 0) {
        try {
            $row = db_one(
                "SELECT name, email FROM users WHERE company_id = ? AND role = 'admin' ORDER BY id ASC LIMIT 1",
                'i',
                [$cid]
            );
            $name = trim((string) ($row['name'] ?? ''));
            $email = strtolower(trim((string) ($row['email'] ?? '')));
        } catch (Throwable $e) {
        }
    }
    return [
        'name' => $name !== '' ? $name : 'Accounts',
        'email' => $email,
    ];
}

function company_renewal_pay_url(array $order): string
{
    $pid = trim((string) ($order['public_id'] ?? ''));
    if ($pid === '') {
        return absolute_url('dashboard.php');
    }
    return absolute_url('renew.php?o=' . rawurlencode($pid));
}

/**
 * Create + open Pesapal for a renewal span (expired or early Add time).
 *
 * @return array{ok:bool,error?:string,redirect?:string,order?:array}
 */
function company_start_renewal_checkout(array $company, array $user, int $days): array
{
    $created = create_company_renewal_order($company, $user, $days);
    if (empty($created['ok']) || empty($created['order'])) {
        return ['ok' => false, 'error' => (string) ($created['error'] ?? 'Could not start payment.')];
    }
    $order = $created['order'];
    $label = function_exists('company_renewal_period_label')
        ? company_renewal_period_label($days)
        : ($days . ' days');
    $order['plan_name'] = 'renewal ' . $label;
    if (!function_exists('start_pesapal_payment')) {
        return ['ok' => false, 'error' => 'Payment is unavailable right now.', 'order' => $order];
    }
    $pay = start_pesapal_payment($order);
    if (empty($pay['ok']) || trim((string) ($pay['redirect'] ?? '')) === '') {
        $err = trim((string) ($pay['error'] ?? ''));
        return [
            'ok' => false,
            'error' => $err !== '' ? $err : 'Pesapal did not open a payment page.',
            'order' => $order,
        ];
    }
    $redirect = trim((string) $pay['redirect']);
    if (!preg_match('#^https?://#i', $redirect)) {
        return ['ok' => false, 'error' => 'Pesapal returned an invalid payment link.', 'order' => $order];
    }
    $fresh = function_exists('order_by_public')
        ? (order_by_public((string) ($order['public_id'] ?? '')) ?: $order)
        : $order;
    return ['ok' => true, 'redirect' => $redirect, 'order' => $fresh];
}

/**
 * Resume or start Pesapal for an existing renewal order (email / renew.php link).
 *
 * @return array{ok:bool,error?:string,redirect?:string,order?:array}
 */
function company_resume_renewal_payment(array $order): array
{
    if (!order_is_renewal($order)) {
        return ['ok' => false, 'error' => 'That is not a renewal payment.'];
    }
    if (($order['status'] ?? '') === 'paid') {
        return ['ok' => false, 'error' => 'This renewal is already paid.', 'order' => $order];
    }
    $existing = trim((string) ($order['pesapal_redirect'] ?? ''));
    if ($existing !== '' && (!function_exists('pesapal_configured') || pesapal_configured()) && preg_match('#^https?://#i', $existing) && ($order['status'] ?? '') === 'pending') {
        return ['ok' => true, 'redirect' => $existing, 'order' => $order];
    }
    if (!function_exists('start_pesapal_payment')) {
        return ['ok' => false, 'error' => 'Payment is unavailable right now.', 'order' => $order];
    }
    $rd = (int) ($order['renew_days'] ?? 0);
    $label = function_exists('company_renewal_period_label')
        ? company_renewal_period_label($rd)
        : ($rd . ' days');
    $order['plan_name'] = 'renewal ' . $label;
    $pay = start_pesapal_payment($order);
    if (empty($pay['ok']) || trim((string) ($pay['redirect'] ?? '')) === '') {
        return [
            'ok' => false,
            'error' => (string) ($pay['error'] ?? 'Pesapal did not open a payment page.'),
            'order' => $order,
        ];
    }
    $redirect = trim((string) $pay['redirect']);
    if (!preg_match('#^https?://#i', $redirect)) {
        return ['ok' => false, 'error' => 'Pesapal returned an invalid payment link.', 'order' => $order];
    }
    return ['ok' => true, 'redirect' => $redirect, 'order' => $order];
}

/** @return list<array<string,mixed>> */
function company_renewal_pending_orders(int $companyId, int $limit = 10): array
{
    if ($companyId < 1) {
        return [];
    }
    try {
        return db_all(
            "SELECT * FROM website_orders
             WHERE company_id = ? AND purpose = 'renewal' AND status IN ('pending','draft')
             ORDER BY id DESC
             LIMIT " . (int) max(1, min(50, $limit)),
            'i',
            [$companyId]
        );
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * @return array{checked:int,paid:int,orders:list<array>}
 */
function company_renewal_recheck_pending(int $companyId): array
{
    $stats = ['checked' => 0, 'paid' => 0, 'orders' => []];
    if (!function_exists('refresh_order_from_pesapal')) {
        return $stats;
    }
    foreach (company_renewal_pending_orders($companyId) as $order) {
        if (trim((string) ($order['pesapal_tracking'] ?? '')) === '') {
            continue;
        }
        $stats['checked']++;
        $fresh = refresh_order_from_pesapal($order);
        if (($fresh['status'] ?? '') === 'paid') {
            $stats['paid']++;
        }
        $stats['orders'][] = $fresh;
    }
    return $stats;
}

function company_renewal_invoice_key(array $company): string
{
    if (function_exists('sms_expired_key')) {
        return sms_expired_key($company);
    }
    if (function_exists('company_is_testing') && company_is_testing($company)) {
        $at = trim((string) ($company['testing_expires_at'] ?? ''));
        return 't:' . ($at !== '' ? $at : 'none');
    }
    $at = function_exists('company_expires_on') ? (string) (company_expires_on($company) ?? '') : trim((string) ($company['expires_at'] ?? ''));
    return $at !== '' ? 'p:' . substr($at, 0, 10) : '';
}

/**
 * Once per expiry: create a renewal invoice order and email a Pay with Pesapal link.
 * Never throws to the caller.
 *
 * @return array{ok:bool,skipped?:bool,error?:string,order?:array}
 */
function company_renewal_invoice_send(array $company): array
{
    try {
        if (function_exists('folio_ensure_renewal_invoice')) {
            folio_ensure_renewal_invoice(db());
        }
        $cid = (int) ($company['id'] ?? 0);
        if ($cid < 1) {
            return ['ok' => false, 'skipped' => true, 'error' => 'No company'];
        }
        if (!function_exists('company_access_expired') || !company_access_expired($company)) {
            return ['ok' => false, 'skipped' => true, 'error' => 'Not expired'];
        }
        $key = company_renewal_invoice_key($company);
        if ($key === '') {
            return ['ok' => false, 'skipped' => true, 'error' => 'No expiry key'];
        }
        $state = db_one(
            'SELECT renewal_invoice_for, renewal_invoice_sent_at FROM companies WHERE id = ?',
            'i',
            [$cid]
        ) ?: [];
        if ((string) ($state['renewal_invoice_for'] ?? '') === $key
            && trim((string) ($state['renewal_invoice_sent_at'] ?? '')) !== '') {
            return ['ok' => false, 'skipped' => true, 'error' => 'Already sent'];
        }
        // Claim before create/email so parallel cron + login cannot double-invoice.
        $claim = db_prepare(
            'UPDATE companies SET renewal_invoice_for=?, renewal_invoice_sent_at=NULL
             WHERE id=? AND (renewal_invoice_for IS NULL OR renewal_invoice_for<>?
               OR renewal_invoice_sent_at IS NULL)',
            'sis',
            [$key, $cid, $key]
        );
        $claim->execute();
        $won = $claim->affected_rows > 0;
        $claim->close();
        if (!$won) {
            return ['ok' => false, 'skipped' => true, 'error' => 'Already sent'];
        }

        $contact = company_renewal_contact($company);
        $email = $contact['email'];
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            db_exec(
                'UPDATE companies SET renewal_invoice_sent_at=NOW() WHERE id=? AND renewal_invoice_for=?',
                'is',
                [$cid, $key]
            );
            return ['ok' => false, 'skipped' => true, 'error' => 'No admin email'];
        }
        $user = [
            'name' => $contact['name'],
            'email' => $email,
        ];
        $days = company_renewal_default_days($company);
        $created = create_company_renewal_order($company, $user, $days);
        if (empty($created['ok']) || empty($created['order'])) {
            return ['ok' => false, 'error' => (string) ($created['error'] ?? 'Could not create invoice order.')];
        }
        $order = $created['order'];
        $payUrl = company_renewal_pay_url($order);
        $amount = (float) ($order['amount'] ?? 0);
        $currency = (string) ($order['currency'] ?? 'UGX');
        $coName = trim((string) ($company['name'] ?? 'your company'));
        $due = function_exists('company_expires_on') ? company_expires_on($company) : null;
        $dueLabel = $due && function_exists('format_date') ? format_date($due) : 'on expiry';
        $amountLabel = function_exists('money') ? money($amount, $currency) : ($currency . ' ' . number_format($amount, 0));
        $merchant = function_exists('pesapal_merchant_display_name')
            ? pesapal_merchant_display_name()
            : 'FRONT STAR DIGITAL INNOVATIONS';
        $periodLabel = function_exists('company_renewal_period_label')
            ? company_renewal_period_label($days)
            : ($days . ' days');
        $subject = 'Vellisys renewal invoice · ' . $coName . ' · ' . $periodLabel;
        $html = function_exists('vellisys_email_wrap')
            ? vellisys_email_wrap(
                '<p style="margin:0 0 16px">Dear ' . h($contact['name']) . ',</p>'
                . '<p style="margin:0 0 14px">Your Vellisys desk for <strong>' . h($coName) . '</strong> has expired'
                . ($dueLabel !== 'on expiry' ? (' (ended ' . h($dueLabel) . ')') : '')
                . '. Renew to restore access.</p>'
                . '<p style="margin:0 0 14px"><strong>Invoice</strong><br>'
                . h($periodLabel) . ' · ' . h($amountLabel) . '<br>'
                . 'Due: ' . h($dueLabel) . '<br>'
                . 'Pay to: ' . h($merchant) . ' (Pesapal)</p>'
                . '<p style="margin:24px 0"><a href="' . h($payUrl) . '" style="display:inline-block;padding:12px 18px;background:#0b3d6e;color:#fff;text-decoration:none;border-radius:8px;font-weight:700">Pay with Pesapal</a></p>'
                . '<p style="margin:0;font-size:13px;color:#555">Or open this link: ' . h($payUrl) . '</p>'
            )
            : '<p>Renew ' . h($coName) . ': ' . h($payUrl) . '</p>';
        $text = "Dear {$contact['name']},\n\n"
            . "Your Vellisys desk for {$coName} has expired. Renew for {$periodLabel} ({$amountLabel}).\n"
            . "Due: {$dueLabel}. Pay with Pesapal: {$payUrl}\n\n"
            . "Kind regards,\nVellisys\n" . product_email();
        $sent = ['ok' => false, 'error' => 'mail'];
        if (function_exists('send_platform_email')) {
            $sent = send_platform_email($email, $subject, $html, $text, 0, product_email());
        }
        try {
            db_exec(
                "INSERT INTO renewal_notices (company_id, to_email, subject, body, status) VALUES (?,?,?,?,?)",
                'issss',
                [
                    $cid,
                    $email,
                    function_exists('mb_substr') ? mb_substr($subject, 0, 255) : substr($subject, 0, 255),
                    $text,
                    !empty($sent['ok']) ? 'sent' : 'failed',
                ]
            );
        } catch (Throwable $e) {
        }
        db_exec(
            'UPDATE companies SET renewal_invoice_sent_at=NOW() WHERE id=? AND renewal_invoice_for=?',
            'is',
            [$cid, $key]
        );
        if (function_exists('platform_alert_add')) {
            platform_alert_add(
                'renewal_invoice',
                'Renewal invoice · ' . $coName,
                $periodLabel . (!empty($sent['ok']) ? ' · emailed' : ' · email failed') . ' · ' . $amountLabel,
                'admin_company.php?id=' . $cid,
                '',
                'urgent',
                $cid
            );
        }
        if (empty($sent['ok'])) {
            return ['ok' => false, 'error' => (string) ($sent['error'] ?? 'Email failed'), 'order' => $order];
        }
        return ['ok' => true, 'order' => $order];
    } catch (Throwable $e) {
        error_log('company_renewal_invoice_send: ' . $e->getMessage());
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/** Latest open renewal invoice order for a desk (for gate / settings UI). */
function company_renewal_open_invoice(int $companyId): ?array
{
    if ($companyId < 1) {
        return null;
    }
    try {
        return db_one(
            "SELECT * FROM website_orders
             WHERE company_id = ? AND purpose = 'renewal' AND status IN ('pending','draft')
             ORDER BY id DESC LIMIT 1",
            'i',
            [$companyId]
        ) ?: null;
    } catch (Throwable $e) {
        return null;
    }
}
