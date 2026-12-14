#!/usr/bin/env node
'use strict';

/**
 * Settings TikTok-style landing + per-section Save guards.
 * Run: node tests/settings_sections_test.cjs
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

var ui = read('includes/settings_ui.php');
var settings = read('settings.php');
var css = read('assets/css/app.css');
var bootstrap = read('includes/bootstrap.php');
var app = read('assets/js/app.js');
var helpers = read('includes/helpers.php');

check(/settings_ui\.php/.test(bootstrap), 'bootstrap loads settings_ui.php');
check(/function settings_landing_groups/.test(ui), 'landing groups helper');
check(/function settings_prepare_partial_brand_post/.test(ui), 'partial brand hydrate helper');
check(/function settings_section_url/.test(ui), 'section URL helper');
check(/settings_section_brand_fields/.test(ui), 'brand field map per section');

check(/'staff'/.test(ui) && /Staff/.test(ui), 'People labeled Staff on landing');
check(/'printing'/.test(ui), 'Printing section in catalog');
check(/'sms'/.test(ui), 'SMS section in catalog');
check(/All Settings/.test(ui), 'All Settings row on landing');

check(/settings_normalize_section/.test(settings), 'settings.php resolves section');
check(/settingsIsHome/.test(settings), 'home landing branch');
check(/settings_render_landing/.test(settings), 'renders landing list');
check(/settings_prepare_partial_brand_post/.test(settings), 'POST save hydrates other sections');
check(/settings_section/.test(settings), 'forms post settings_section');
check(/\$settingsShow\('finances'\)/.test(settings), 'finances gated by section');
check(/\$settingsShow\('staff'\)/.test(settings), 'staff gated by section');
check(/\$settingsShow\('printing'\)/.test(settings), 'printing gated by section');
check(/id="printing"/.test(settings), 'printing card exists');
check(/Staff<\/h2>/.test(settings), 'staff section heading');
check(/thermal_width_mm/.test(settings), 'thermal width still present');

// Field ownership fixtures from the catalog source (per-array slice up to '],')
function sliceFields(key) {
  var re = new RegExp("'" + key + "'\\s*=>\\s*\\[([\\s\\S]*?)\\],");
  var m = ui.match(re);
  return m ? m[1] : '';
}
var companyFields = sliceFields('company');
var taxFields = sliceFields('tax');
var printingFields = sliceFields('printing');
var appearanceFields = sliceFields('appearance');
check(/'name'/.test(companyFields) && /'timezone'/.test(companyFields), 'company owns name + timezone');
check(/'tax_rate_percent'/.test(taxFields), 'tax owns tax_rate_percent');
check(/'thermal_width_mm'/.test(printingFields), 'printing owns thermal_width_mm');
check(/'brand_color'/.test(appearanceFields), 'appearance owns brand_color');
check(!/'tax_rate_percent'/.test(companyFields), 'company does not own tax_rate_percent');
check(!/'payment_note'/.test(appearanceFields), 'appearance does not own payment_note');

// Pure merge fixture: overlay only owned keys
function mergeSection(existing, posted, owned) {
  var out = Object.assign({}, existing);
  owned.forEach(function (k) {
    if (Object.prototype.hasOwnProperty.call(posted, k)) out[k] = posted[k];
  });
  return out;
}
var before = { name: 'Acme', tin: '123', brand_color: '#111111', payment_note: 'Pay here' };
var companyPost = { name: 'Acme Ltd', tin: 'SHOULD_NOT_APPLY' };
var afterCompany = mergeSection(before, companyPost, ['name', 'tagline', 'phone', 'email', 'website', 'city', 'address', 'timezone']);
check(afterCompany.name === 'Acme Ltd', 'section save updates owned field');
check(afterCompany.tin === '123', 'section save keeps other section field');
check(afterCompany.brand_color === '#111111', 'section save keeps appearance field');
check(afterCompany.payment_note === 'Pay here', 'section save keeps documents field');

check(/\.settings-row/.test(css), 'CSS for settings rows');
check(/min-height:\s*44px/.test(css) && /\.settings-row/.test(css), '44px row height');
check(/max-width:\s*560px/.test(css), 'centered max width for home');
check(/@media \(min-width:\s*768px\)/.test(css), 'desktop settings overrides gated at 768px');
check(
  /\.settings-layout\.settings-layout-focus\s*\{[\s\S]*?display:\s*block/.test(css),
  'focused section layout is display:block on desktop (not 188px TOC column)'
);
check(
  /\.settings-home\s*\{[\s\S]*?grid-template-columns:\s*repeat\(2/.test(css),
  'settings landing is 2-column grid on desktop'
);
check(
  /\.settings-card \.form-grid\s*\{[\s\S]*?grid-template-columns:\s*minmax\(0,\s*1fr\)\s+minmax\(0,\s*1fr\)/.test(css),
  'settings form fields use 2-column grid on desktop'
);
// ?section= is a Settings screen id - must NOT be a list-nav key (that broke Back).
check(!/category:\s*1,\s*section:\s*1/.test(app), 'app.js does not list-nav-copy section');
check(/settingsBackNav/.test(app) || /data-settings-home/.test(app), 'Settings Back nav helper present');

check(/settings_section_url\('finances'\)/.test(helpers), 'fee/expiry links use section=finances');
check(/settings_section_url\('staff'\)/.test(settings), 'staff redirects use section URL');

console.log(fail === 0 ? 'PASS' : fail + ' FAILED');
process.exit(fail === 0 ? 0 : 1);
