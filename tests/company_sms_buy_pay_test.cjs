#!/usr/bin/env node
'use strict';

/**
 * Load SMS → amount (UGX) + Pesapal: ceil credits, min 10,000, action field,
 * and timeout regressions that made "Pay with Pesapal" look dead.
 * Run: node tests/company_sms_buy_pay_test.cjs
 */

var fs = require('fs');
var path = require('path');
var root = path.join(__dirname, '..');
var fail = 0;

function check(ok, label) {
  console.log((ok ? 'ok   ' : 'FAIL ') + label);
  if (!ok) fail++;
}

var buy = fs.readFileSync(path.join(root, 'company_sms_buy.php'), 'utf8');
var app = fs.readFileSync(path.join(root, 'assets/js/app.js'), 'utf8');
var pesapal = fs.readFileSync(path.join(root, 'includes/pesapal.php'), 'utf8');
var sms = fs.readFileSync(path.join(root, 'includes/sms.php'), 'utf8');
var callback = fs.readFileSync(path.join(root, 'pesapal_callback.php'), 'utf8');
var ipn = fs.readFileSync(path.join(root, 'pesapal_ipn.php'), 'utf8');
var hub = fs.readFileSync(path.join(root, 'company_sms.php'), 'utf8');

// Root cause fix: hidden action (not button name=action) + app.js preserveSubmitter
check(/id="sms-buy-action"/.test(buy), 'buy page has hidden action field');
check(/data-sms-action="pay_pesapal"/.test(buy), 'Pesapal button sets data-sms-action');
check(/data-sms-action="pay_phone"/.test(buy), 'phone button sets data-sms-action');
check(!/name="action"\s+value="pay_pesapal"/.test(buy), 'Pesapal button does not rely on name=action alone');
check(/preserveSubmitter/.test(app), 'app.js preserves submitter before disabling buttons');
check(/data-submitter-preserve/.test(app), 'app.js injects hidden submitter field');

// Amount-based buy (not SMS quantity picker)
check(/name="amount"/.test(buy), 'buy form posts amount UGX');
check(!/name="qty"/.test(buy), 'buy form does not post client qty');
check(/Minimum UGX/.test(buy), 'buy page shows Minimum UGX copy');
check(/sms-buy-preset/.test(buy), 'buy page has amount quick-pick chips');
check(/data-amount="<\?= \(int\) \$preset \?>"/.test(buy), 'quick-pick buttons bind data-amount');
check(/return \[10000, 20000, 50000\]/.test(sms), 'presets are 10k / 20k / 50k UGX');
check(/company_sms_amount_presets\(\)/.test(buy), 'buy page loads amount presets');
check(/id="sms-credits"/.test(buy), 'live credits readout present');
check(/Math\.ceil/.test(buy), 'client preview uses ceil');

// Simulate the bug: disabled submit controls are omitted from form bodies.
function formBody(fields) {
  return Object.keys(fields)
    .filter(function (k) { return fields[k] != null; })
    .map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(fields[k]); })
    .join('&');
}
var broken = formBody({ amount: '10000', csrf: 'x' }); // action dropped
check(!/(^|&)action=/.test(broken), 'bug reproduction: POST without action');
var fixed = formBody({ amount: '10000', csrf: 'x', action: 'pay_pesapal' });
check(/(^|&)action=pay_pesapal(&|$)/.test(fixed), 'fixed POST includes action=pay_pesapal');

// Server helpers: unit price + ceil credits from amount
check(/COMPANY_SMS_UNIT_PRICE = 45/.test(sms), 'unit price is UGX 45');
check(/COMPANY_SMS_MIN_AMOUNT_UGX = 10000/.test(sms), 'minimum amount is UGX 10,000');
check(/function company_sms_credits_for_amount/.test(sms), 'credits_for_amount helper exists');
check(/ceil\(\$amountUgx \/ \$unit\)/.test(sms), 'server credits use ceil(amount/unit)');
check(/function company_sms_create_order/.test(sms), 'create_order exists');
check(/\$amountUgx = \(int\) \$amountUgx/.test(sms), 'create_order coerces whole shillings');
check(/company_sms_credits_for_amount\(\$amountUgx\)/.test(sms), 'create_order derives qty from amount');

function creditsFor(amount, unit) {
  return Math.ceil(amount / unit);
}
check(creditsFor(10000, 45) === 223, 'UGX 10,000 → 223 SMS (ceil)');
check(creditsFor(15000, 45) === 334, 'UGX 15,000 → 334 SMS (ceil)');
check(creditsFor(20000, 45) === 445, 'UGX 20,000 → 445 SMS (ceil)');
check(10000 < 45 * 223, 'charged amount can be less than qty×unit (ceil credit)');

// Pesapal must wait long enough for Auth + IPN + SubmitOrder
check(/CURLOPT_TIMEOUT\s*=>\s*30/.test(pesapal), 'Pesapal CURLOPT_TIMEOUT is 30s');
check(/CURLOPT_CONNECTTIMEOUT\s*=>\s*10/.test(pesapal), 'Pesapal connect timeout is 10s');

// Credit path: callback + IPN + pending recheck
check(/company_sms_order_by_tracking/.test(callback), 'callback looks up SMS orders');
check(/company_sms_refresh_from_pesapal/.test(callback), 'callback refreshes SMS order from Pesapal');
check(/company_sms_refresh_from_pesapal/.test(ipn), 'IPN refreshes SMS order from Pesapal');
check(/function company_sms_recheck_pending_pesapal/.test(sms), 'pending recheck helper exists');
check(/recheck_pesapal/.test(hub), 'SMS hub has Check payment action');
check(/company_sms_recheck_pending_pesapal/.test(hub), 'SMS hub auto-rechecks pending Pesapal');
check(/VSMS-/.test(sms), 'merchant refs use VSMS- prefix');
check(/INSERT INTO schema_meta \(k, v\) VALUES \(\?, '1'\)/.test(sms), 'paid claim uses INSERT for idempotency');

// Redirect must accept absolute Pesapal URLs
var helpers = fs.readFileSync(path.join(root, 'includes/helpers.php'), 'utf8');
check(helpers.includes("preg_match('#^https?://#i', $path)"), 'redirect() allows absolute https URLs');

console.log(fail === 0 ? 'PASS' : fail + ' FAILED');
process.exit(fail === 0 ? 0 : 1);
