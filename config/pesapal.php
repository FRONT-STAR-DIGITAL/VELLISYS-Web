<?php
/**
 * Pesapal API 3.0 (live). Keys come from PESAPAL_CONSUMER_KEY / PESAPAL_CONSUMER_SECRET on the host only.
 */
return [
    'consumer_key' => trim((string) (getenv('PESAPAL_CONSUMER_KEY') ?: '')),
    'consumer_secret' => trim((string) (getenv('PESAPAL_CONSUMER_SECRET') ?: '')),
    'base' => rtrim((string) (getenv('PESAPAL_BASE') ?: 'https://pay.pesapal.com/v3/api'), '/'),
    'ipn_url' => (string) (getenv('PESAPAL_IPN_URL') ?: ''),
];
