<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

$user = require_login();
$role = (string) ($user['role'] ?? '');
$isPlatform = $role === 'platform';
$isSales = $role === 'sales_agent';
$defaultBack = $isPlatform
    ? 'admin_signups.php'
    : ($isSales ? (function_exists('sales_home') ? sales_home() : 'sales_home.php') : 'dashboard.php');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect($defaultBack);
}
csrf_check();

$action = post('action');
$key = trim(post('key'));
$back = $_SERVER['HTTP_REFERER'] ?? url($defaultBack);
if (!is_string($back) || $back === '') {
    $back = url($defaultBack);
}

// Any portal login can dismiss a bell item they can see.
if ($action === 'dismiss' && $key !== '') {
    notification_dismiss($key);
    redirect($back);
}

// Super Admin: reset desk password and email it to the requester.
if ($action === 'password_reset_send' && $isPlatform) {
    $alertId = (int) post('alert_id');
    $alert = null;
    if ($alertId > 0) {
        try {
            $alert = db_one('SELECT * FROM platform_alerts WHERE id = ? AND kind = ?', 'is', [$alertId, 'password_reset']);
        } catch (Throwable $e) {
            $alert = null;
        }
    }
    if (!$alert) {
        flash('That password request was not found.', 'err');
        redirect($back);
    }
    $email = strtolower(trim((string) ($alert['ref_email'] ?? '')));
    $cid = function_exists('platform_alert_company_id') ? platform_alert_company_id($alert) : (int) ($alert['company_id'] ?? 0);
    $done = function_exists('fulfill_password_reset_request')
        ? fulfill_password_reset_request($email, $cid, (int) ($user['id'] ?? 0))
        : ['ok' => false, 'error' => 'Reset helper missing.'];
    if ($key !== '') {
        notification_dismiss($key);
    }
    if (empty($done['ok'])) {
        flash((string) ($done['error'] ?? 'Could not reset and email that password.'), 'err');
        $toCid = (int) ($done['company_id'] ?? $cid);
        redirect($toCid > 0 ? url('admin_company.php?id=' . $toCid . '#password-reset') : $back);
    }
    flash(
        'Password reset to ' . (string) ($done['password'] ?? 'Folio2026')
        . ' and emailed to ' . (string) ($done['email'] ?? $email) . '.'
    );
    $toCid = (int) ($done['company_id'] ?? $cid);
    redirect($toCid > 0 ? url('admin_company.php?id=' . $toCid . '#password-reset') : $back);
}

// Planner Done is desk-only (not platform / sales).
if ($action === 'done' && !$isPlatform && !$isSales) {
    $eventId = (int) post('event_id');
    if ($eventId > 0 && function_exists('company_planner_enabled') && company_planner_enabled()) {
        planner_event_toggle_done($eventId);
        if ($key !== '') {
            notification_dismiss($key);
        }
        flash('Marked as done.');
    }
    redirect($back);
}

redirect($back);
