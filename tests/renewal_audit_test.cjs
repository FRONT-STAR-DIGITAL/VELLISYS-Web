#!/usr/bin/env node
'use strict';

/**
 * Renewal audit guards: Pesapal timeouts, idempotent apply, Add time UI,
 * expiry invoice hooks, pay link page.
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

check(/CURLOPT_TIMEOUT\s*=>\s*30/.test(pesapal), 'Pesapal timeout is 30s (not 4s)');
check(/preserveSubmitter/.test(app), 'app.js still preserves submitter for renewal forms');

check(/INSERT INTO schema_meta \(k, v\) VALUES \(\?, '1'\)/.test(onboard), 'renewal apply uses INSERT claim');
check(!/REPLACE INTO schema_meta \(k, v\) VALUES \(\?, '1'\)/.test(onboard.split('order_is_renewal')[1] || ''), 'renewal path no longer REPLACE-claims');

check(/sms_expired_for=NULL/.test(helpers), 'Pesapal renewal clears sms_expired_* flags');
check(/renewal_invoice_for=NULL/.test(helpers), 'Pesapal renewal clears renewal_invoice_* flags');
check(/\$base < \$today/.test(helpers) && /modify\('\+' \. \$days/.test(helpers), 'renewal extends from later of today or current expiry');

check(/function company_start_renewal_checkout/.test(renewal), 'shared checkout helper exists');
check(/function company_renewal_invoice_send/.test(renewal), 'expiry invoice sender exists');
check(/function company_renewal_recheck_pending/.test(renewal), 'pending recheck helper exists');
check(/renew\.php\?o=/.test(renewal), 'pay URL uses renew.php?o=');

check(/company_renewal_invoice_send/.test(sms), 'expired SMS path also sends renewal invoice');
check(/Pay: /.test(sms), 'SMS may append pay link when it fits');

check(/add_time_pay/.test(settings), 'Settings Add time posts add_time_pay');
check(/Add time · Pay with Pesapal/.test(settings), 'Settings shows Add time button');
check(/recheck_add_time/.test(settings), 'Settings has pending payment recheck');

check(/Pay with Pesapal/.test(renewPage), 'renew.php has Pay with Pesapal');
check(/company_resume_renewal_payment/.test(renewPage), 'renew.php resumes Pesapal');

check(/folio_ensure_renewal_invoice/.test(migrate), 'migration for renewal_invoice columns');
check(/return '93'/.test(migrate), 'schema stamp 93');
check(/renewal\.php/.test(bootstrap), 'bootstrap loads renewal.php');

check(/Check payment/.test(callback) || /still processing/.test(callback), 'callback tells user to recheck if pending');
check(/Renewal invoices/.test(adminCo), 'admin company shows renewal invoices');

// Pure quote stacking math fixture
function extendFrom(base, today, days) {
  var b = !base || base < today ? today : base;
  var d = new Date(b + 'T00:00:00Z');
  d.setUTCDate(d.getUTCDate() + days);
  return d.toISOString().slice(0, 10);
}
check(extendFrom('2026-12-20', '2026-12-13', 30) === '2027-01-19', 'early renew: stack on remaining expiry');
check(extendFrom('2026-12-01', '2026-12-13', 30) === '2027-01-12', 'expired renew: stack from today');
check(extendFrom('', '2026-12-13', 7) === '2026-12-20', 'trial/empty expiry: stack from today');

console.log(fail === 0 ? 'PASS' : fail + ' FAILED');
process.exit(fail === 0 ? 0 : 1);
