#!/usr/bin/env node
'use strict';

/**
 * Public Home must load for logged-out visitors (no client bounce to login).
 * PWA cold-start stays on manifest start_url (login.php).
 * Run: node tests/home_public_access_test.cjs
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

var index = read('index.php');
var pwaStandalone = read('assets/js/pwa-standalone.js');
var pwa = read('assets/js/pwa.js');
var push = read('assets/js/push.js');
var helpers = read('includes/helpers.php');
var manifest = read('manifest.php');
var htaccess = read('.htaccess');

check(!/require_login\s*\(/.test(index), 'index.php does not require_login');
check(/current_user\s*\(/.test(index), 'index.php only redirects when a user is signed in');
check(/redirect\(\$role === 'platform' \? platform_home\(\) : 'dashboard\.php'\)/.test(index)
  || /redirect\(.*dashboard\.php/.test(index), 'signed-in non-sales users leave Home for the desk');
check(/pwa-standalone\.js/.test(index), 'index loads pwa-standalone.js');
check(/data-pwa-login/.test(index), 'index still exposes PWA login URL for installed chrome');

check(!/location\.replace/.test(pwaStandalone), 'pwa-standalone.js never redirects the page');
check(!/location\.href\s*=/.test(pwaStandalone), 'pwa-standalone.js does not assign location.href');
check(/display-mode:\s*standalone/.test(pwaStandalone), 'pwa-standalone detects display-mode standalone');
check(!/display-mode:\s*fullscreen/.test(pwaStandalone), 'pwa-standalone ignores fullscreen false-positives');
check(!/display-mode:\s*minimal-ui/.test(pwaStandalone), 'pwa-standalone ignores minimal-ui false-positives');
check(!/display-mode:\s*window-controls-overlay/.test(pwaStandalone), 'pwa-standalone ignores window-controls-overlay');

check(/function isInstalledApp/.test(pwa), 'pwa.js has isInstalledApp');
check(/return displayMode\('standalone'\);/.test(pwa), 'pwa.js treats only standalone as installed');
check(!/displayMode\('fullscreen'\)/.test(pwa), 'pwa.js does not treat fullscreen as installed');
check(!/displayMode\('minimal-ui'\)/.test(pwa), 'pwa.js does not treat minimal-ui as installed');

check(/return displayMode\('standalone'\);/.test(push), 'push.js treats only standalone as installed');
check(!/displayMode\('fullscreen'\)/.test(push), 'push.js does not treat fullscreen as installed');

check(/folio_pwa_detect_script/.test(helpers), 'helpers define early PWA detect script');
check(/display-mode:\s*standalone/.test(helpers), 'early detect uses standalone only');
check(!/fullscreen.*minimal-ui.*window-controls/.test(helpers.replace(/\s+/g, '')),
  'early detect no longer lists fullscreen/minimal-ui/wco together');

check(/start_url/.test(manifest) && /login\.php/.test(manifest), 'manifest start_url stays login.php for PWA cold start');
check(/DirectoryIndex\s+index\.php/.test(htaccess), '.htaccess DirectoryIndex prefers index.php');

check(/Automated SMS/.test(helpers), 'Home manage list includes Automated SMS');
check(/payment reminder/.test(helpers) && /debtor/i.test(helpers), 'SMS copy covers debtor payment reminders');
check(/schedule it for later|repeat until/.test(helpers), 'SMS copy covers schedule / repeat');
check(/'title' => 'Stock'/.test(helpers), 'Home manage list includes Stock');
check(/low-stock|low stock/i.test(helpers), 'Stock copy mentions low-stock');
check(/branch/i.test(helpers) && /counts and adjustments/.test(helpers), 'Stock copy mentions branches and counts');
check(/cost and sell/.test(helpers), 'Stock copy mentions valuation at cost and sell');
check(/SMS reminders/.test(index), 'hero points include SMS reminders');
check(/>Stock</.test(index) || /<li>Stock<\/li>/.test(index), 'hero points include Stock');
check(/—|–/.test(helpers.match(/function desk_manage_items[\s\S]*?^}/m)[0] || '') === false,
  'desk_manage_items copy uses hyphens, not long dashes');

console.log(fail === 0 ? 'PASS\n' : fail + ' FAILED\n');
process.exit(fail === 0 ? 0 : 1);
