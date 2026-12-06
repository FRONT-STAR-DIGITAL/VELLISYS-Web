<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

$raw = file_get_contents('php://input') ?: '';
$json = json_decode($raw, true);
if (!is_array($json)) {
    $json = [];
}
$tracking = (string) ($_GET['OrderTrackingId'] ?? $_GET['orderTrackingId'] ?? $json['OrderTrackingId'] ?? $json['orderTrackingId'] ?? '');
$ref = (string) ($_GET['OrderMerchantReference'] ?? $_GET['orderMerchantReference'] ?? $json['OrderMerchantReference'] ?? $json['orderMerchantReference'] ?? '');
$type = (string) ($_GET['OrderNotificationType'] ?? $json['OrderNotificationType'] ?? 'IPNCHANGE');

// Desk SMS credit packs (merchant refs start with VSMS-).
$smsOrder = null;
if (function_exists('company_sms_order_by_tracking') && $tracking !== '') {
    $smsOrder = company_sms_order_by_tracking($tracking);
}
if (!$smsOrder && function_exists('company_sms_order_by_merchant') && $ref !== '') {
    $smsOrder = company_sms_order_by_merchant($ref);
}
if ($smsOrder && function_exists('company_sms_refresh_from_pesapal')) {
    $smsOrder = company_sms_refresh_from_pesapal($smsOrder);
    if (($smsOrder['status'] ?? '') === 'paid' && function_exists('company_sms_apply_paid_order')) {
        company_sms_apply_paid_order($smsOrder, 0, 'Pesapal IPN');
    }
} else {
    $order = $tracking !== '' ? order_by_tracking($tracking) : null;
    if (!$order && $ref !== '') {
        $order = order_by_merchant($ref);
    }
    if ($order) {
        $order = refresh_order_from_pesapal($order);
        if (($order['status'] ?? '') === 'paid') {
            provision_paid_order($order);
        }
    }
}

header('Content-Type: application/json');
echo json_encode([
    'orderNotificationType' => $type !== '' ? $type : 'IPNCHANGE',
    'orderTrackingId' => $tracking,
    'orderMerchantReference' => $ref,
    'status' => 200,
]);
