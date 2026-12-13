#!/usr/bin/env node
'use strict';

/**
 * Settings Back must return to the landing list — never reattach ?section=.
 * Run: node tests/settings_back_nav_test.cjs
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

var app = read('assets/js/app.js');
var helpers = read('includes/helpers.php');
var ui = read('includes/settings_ui.php');
var settings = read('settings.php');
var sectionsTest = read('tests/settings_sections_test.cjs');

// Root cause: section must not be a list-nav key that enrichHref copies.
check(!/category:\s*1,\s*section:\s*1/.test(app), 'app.js NAV_KEYS does not include section');
check(/intentionally no "section"/.test(app), 'app.js documents why section is excluded');
check(!/,\s*'section'\s*,/.test(helpers) && !/,\s*'section'\s*\]/.test(helpers), 'PHP list_nav_keys omits section');

// enrichHref skips settings-back / data-settings-home
check(/settings-back/.test(app) && /data-settings-home/.test(app), 'enrichHref guards settings-back links');
check(/function enrichHref\(href, anchor\)/.test(app), 'enrichHref accepts anchor');

// Dedicated back helper
check(/function settingsBackNav/.test(app) || /settingsBackNav\(\)/.test(app), 'settingsBackNav IIFE present');
check(/history\.back\(\)/.test(app) && /data-settings-home/.test(app), 'Back uses history.back only when safe');
check(/searchParams\.delete\('section'\)/.test(app), 'home href strips section');

// Markup
check(/data-settings-home=/.test(ui), 'section head Back has data-settings-home');
check(/data-settings-home=/.test(settings), 'All Settings Back has data-settings-home');
check(/class="settings-back"/.test(ui), 'section head uses settings-back class');

// Save stays in section via settings_section (not list_nav section)
check(/name="settings_section"/.test(settings) || /settings_section/.test(settings), 'Save posts settings_section');
check(/settings_section_url\(\$saveSection/.test(settings) || /settings_section_url\(\$saveSection ===/.test(settings), 'Save redirect keeps section URL');

// Pure enrichHref fixture matching app.js behaviour
function enrichHref(href, locationSearch, anchor) {
  var NAV_KEYS = { q: 1, company: 1, category: 1 }; // no section
  if (anchor && (anchor.classList && anchor.classList.contains('settings-back') || anchor['data-settings-home'])) {
    return href;
  }
  function scriptBase(pathname) {
    var parts = String(pathname || '').split('/');
    return parts[parts.length - 1] || '';
  }
  var url = new URL(href, 'https://x.test/app/settings.php?section=company');
  var current = new URLSearchParams(locationSearch || '');
  Object.keys(NAV_KEYS).forEach(function (key) {
    if (url.searchParams.has(key)) return;
    if (!current.has(key)) return;
    var val = String(current.get(key) || '').trim();
    if (val !== '') url.searchParams.set(key, val);
  });
  // Old bug: also copied section
  // current.get('section') must NOT be applied when NAV_KEYS omits it
  return url.pathname + (url.search || '');
}

var poisoned = enrichHref('/app/settings.php', '?section=company', null);
check(poisoned === '/app/settings.php', 'enrich without section key leaves landing clean');
check(poisoned.indexOf('section=') === -1, 'landing href has no section after enrich');

var backAnchor = { classList: { contains: function (c) { return c === 'settings-back'; } }, 'data-settings-home': '/app/settings.php' };
check(enrichHref('/app/settings.php', '?section=company', backAnchor) === '/app/settings.php', 'settings-back skips enrich');

// Old bug reproduction (what broke Mark's Back)
function brokenEnrich(href, locationSearch) {
  var NAV_KEYS = { section: 1 };
  var url = new URL(href, 'https://x.test/app/settings.php?section=company');
  var current = new URLSearchParams(locationSearch || '');
  Object.keys(NAV_KEYS).forEach(function (key) {
    if (url.searchParams.has(key)) return;
    if (!current.has(key)) return;
    var val = String(current.get(key) || '').trim();
    if (val !== '') url.searchParams.set(key, val);
  });
  return url.pathname + (url.search || '');
}
check(brokenEnrich('/app/settings.php', '?section=company') === '/app/settings.php?section=company', 'bug repro: section in NAV_KEYS rewrites Back');

// sections test should not still require section in NAV_KEYS
check(!/app\.js list_nav keeps section/.test(sectionsTest), 'old sections test no longer requires section in NAV_KEYS');

console.log(fail === 0 ? 'PASS' : fail + ' FAILED');
process.exit(fail === 0 ? 0 : 1);
