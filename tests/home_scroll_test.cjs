#!/usr/bin/env node
'use strict';

/**
 * Public Home (body.lp) must document-scroll on desktop/tablet/mobile.
 * PWA height lock is for sign-in (body.gate) only - not marketing Home.
 * Run: node tests/home_scroll_test.cjs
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

var css = read('assets/css/landing.css');
var index = read('index.php');
var standalone = read('assets/js/pwa-standalone.js');

check(/class="lp"/.test(index) || /body class="lp"/.test(index), 'index.php uses body.lp');

// Root marketing scroll: no full-axis overflow:hidden on html/body.lp base rules.
var htmlBlock = css.match(/^html\s*\{([^}]+)\}/m);
var lpBlock = css.match(/^body\.lp\s*\{([^}]+)\}/m);
check(!!htmlBlock, 'found base html rule');
check(!!lpBlock, 'found base body.lp rule');
if (htmlBlock) {
  check(!/\boverflow\s*:\s*hidden\b/.test(htmlBlock[1]), 'base html is not overflow:hidden');
  check(!/\bheight\s*:\s*100(vh|dvh|%)\b/.test(htmlBlock[1]), 'base html is not height-locked to viewport');
  check(!/\bmax-height\s*:\s*100(vh|dvh)\b/.test(htmlBlock[1]), 'base html has no max-height viewport lock');
}
if (lpBlock) {
  check(!/\boverflow\s*:\s*hidden\b/.test(lpBlock[1]), 'base body.lp is not overflow:hidden');
  check(!/\bheight\s*:\s*100(vh|dvh)\b/.test(lpBlock[1]), 'base body.lp is not height:100vh/dvh');
  check(/min-height\s*:\s*100%/.test(lpBlock[1]), 'base body.lp uses min-height, not a fixed viewport height');
}

// Regression: bare html.is-pwa must not freeze every page (broke Home after PWA stay-on-site).
check(!/html\.is-pwa\s*,\s*\n?\s*html\.is-pwa body\.gate/.test(css),
  'no bare html.is-pwa paired with body.gate overflow lock');
check(/html\.is-pwa:has\(body\.gate\)/.test(css), 'PWA scroll lock scoped with :has(body.gate)');
check(/html\.is-pwa:has\(body\.lp\)/.test(css), 'PWA marketing Home explicitly keeps document scroll');
check(/html\.is-pwa body\.lp\s*\{[^}]*overflow-y\s*:\s*visible/.test(css),
  'html.is-pwa body.lp keeps overflow-y:visible');

// display-mode media must not lock bare html for fullscreen/minimal-ui false-positives.
check(!/@media\s*\(display-mode:\s*standalone\)\s*,\s*\n?\s*\(display-mode:\s*fullscreen\)/.test(css),
  'display-mode media no longer bundles fullscreen with standalone');
check(!/\(display-mode:\s*minimal-ui\)/.test(css), 'display-mode media ignores minimal-ui');
check(!/\(display-mode:\s*window-controls-overlay\)/.test(css), 'display-mode media ignores window-controls-overlay');

var standaloneMedia = css.match(/@media\s*\(display-mode:\s*standalone\)\s*\{([\s\S]*?)\n\}/);
check(!!standaloneMedia, 'standalone display-mode block exists');
if (standaloneMedia) {
  var block = standaloneMedia[1];
  check(/html:has\(body\.gate\)/.test(block), 'standalone media locks html only with :has(body.gate)');
  check(!/(^|[^\w:.-])html\s*,\s*body\.gate/.test(block), 'standalone media does not use bare html, body.gate');
  check(/html:has\(body\.lp\)/.test(block) || /body\.lp\s*\{[^}]*overflow-y\s*:\s*visible/.test(block),
    'standalone media keeps body.lp scrolling');
}

check(!/location\.replace/.test(standalone), 'pwa-standalone still does not bounce Home away');

console.log(fail === 0 ? 'PASS\n' : fail + ' FAILED\n');
process.exit(fail === 0 ? 0 : 1);
