#!/usr/bin/env node
'use strict';

/**
 * Renewal audit guards: Pesapal timeouts, idempotent apply, Add time UI,
 * month-only periods, expiry invoice hooks, pay link page.
 * Run: node tests/renewal_audit_test.cjs
 */

var fs = require('fs');
var path = require('path');
var root = path.join(__dirname, '..');
var fail = 0;

function check(ok, label) {
  console.log((ok ? 'ok   ' : 'FAIL ') + label);
  if (!ok) fail++;
}

function read(rel) {
  return fs.readFileSync(path.join(root, rel), 'utf8');
}

var pesapal = read('includes/pesapal.php');
var onboard = read('includes/onboard.php');
var helpers = read('includes/helpers.php');
var renewal = read('includes/renewal.php');
var settings = read('settings.php');
var sms = read('includes/sms.php');
var renewPage = read('renew.php');
var migrate = read('includes/migrate.php');
var bootstrap = read('includes/bootstrap.php');
var callback = read('pesapal_callback.php');
var adminCo = read('admin_company.php');
var app = read('assets/js/app.js');
var css = read('assets/css/app.css');

check(/CURLOPT_TIMEOUT\s*=>\s*30/.test(pesapal), 'Pesapal timeout is 30s (not 4s)');
check(/preserveSubmitter/.test(app), 'app.js still preserves submitter for renewal forms');

check(/INSERT INTO schema_meta \(k, v\) VALUES \(\?, '1'\)/.test(onboard), 'renewal apply uses INSERT claim');
check(!/REPLACE INTO schema_meta \(k, v\) VALUES \(\?, '1'\)/.test(onboard.split('order_is_renewal')[1] || ''), 'renewal path no longer REPLACE-claims');

check(/sms_expired_for=NULL/.test(helpers), 'Pesapal renewal clears sms_expired_* flags');
check(/renewal_invoice_for=NULL/.test(helpers), 'Pesapal renewal clears renewal_invoice_* flags');
check(/company_renewal_days_to_months/.test(helpers), 'apply path maps day keys to calendar months');
check(/modify\('\+' \. \$months \. ' months'\)/.test(helpers), 'renewal stacks calendar months');
check(/\$base < \$today/.test(helpers), 'renewal base is later of today or current expiry');

check(/return \[30, 90, 180, 365\]/.test(helpers), 'renewal day keys are month spans only');
check(!/return \[7, 14, 30, 90, 180, 365\]/.test(helpers), 'old 7/14 day options removed');
check(/function company_renewal_period_label/.test(helpers), 'period label helper exists');
check(/function company_renewal_month_options/.test(helpers), 'month options helper exists');

check(/function company_start_renewal_checkout/.test(renewal), 'shared checkout helper exists');
check(/function company_renewal_invoice_send/.test(renewal), 'expiry invoice sender exists');
check(/function company_renewal_recheck_pending/.test(renewal), 'pending recheck helper exists');
check(/renew\.php\?o=/.test(renewal), 'pay URL uses renew.php?o=');

check(/company_renewal_invoice_send/.test(sms), 'expired SMS path also sends renewal invoice');
check(/Pay: /.test(sms), 'SMS may append pay link when it fits');

check(/add_time_pay/.test(settings), 'Settings Add time posts add_time_pay');
check(/Add time · Pay with Pesapal/.test(settings), 'Settings shows Add time button');
check(/recheck_add_time/.test(settings), 'Settings has pending payment recheck');
check(/finance-add-time-form/.test(settings), 'Add time uses stacked full-width form');
check(!/form-grid" style="align-items:end"/.test(settings), 'Add time no longer uses cramped form-grid');
check(/company_renewal_period_label/.test(settings), 'Add time options use month labels');
check(/\.finance-add-time-form/.test(css), 'CSS stacks Add time select + Pay full width');

check(/Pay with Pesapal/.test(renewPage), 'renew.php has Pay with Pesapal');
check(/company_resume_renewal_payment/.test(renewPage), 'renew.php resumes Pesapal');
check(/company_renewal_period_label/.test(renewPage), 'renew.php shows month period label');

check(/folio_ensure_renewal_invoice/.test(migrate), 'migration for renewal_invoice columns');
check(/return '(9[3-9])'/.test(migrate), 'schema stamp 93 or later');
check(/renewal\.php/.test(bootstrap), 'bootstrap loads renewal.php');

check(/Check payment/.test(callback) || /still processing/.test(callback), 'callback tells user to recheck if pending');
check(/Renewal invoices/.test(adminCo), 'admin company shows renewal invoices');
check(/company_renewal_period_label/.test(adminCo), 'admin renewal table shows period labels');

// Pure stacking math: calendar months from later of today / current expiry
function extendMonths(base, today, months) {
  var b = !base || base < today ? today : base;
  var d = new Date(b + 'T12:00:00Z');
  d.setUTCMonth(d.getUTCMonth() + months);
  return d.toISOString().slice(0, 10);
}
check(extendMonths('2026-12-20', '2026-12-13', 1) === '2027-01-20', 'early renew: +1 calendar month on remaining expiry');
check(extendMonths('2026-12-01', '2026-12-13', 3) === '2027-03-13', 'expired renew: +3 months from today');
check(extendMonths('', '2026-12-13', 12) === '2027-12-13', 'empty expiry: +1 year from today');

console.log(fail === 0 ? 'PASS' : fail + ' FAILED');
process.exit(fail === 0 ? 0 : 1);
