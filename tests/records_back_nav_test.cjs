#!/usr/bin/env node
'use strict';

/**
 * Records: "All records" / Cancel must reach the table, not reattach the current URL.
 * Root cause: "view" is a list-nav key, so list-nav copied ?view=1 onto the same-script link.
 * Run: node tests/records_back_nav_test.cjs
 */

var fs = require('fs');
var path = require('path');
var root = path.join(__dirname, '..');
var fail = 0;
function check(ok, label) {
  console.log((ok ? 'ok   ' : 'FAIL ') + label);
  if (!ok) fail++;
}
function read(rel) { return fs.readFileSync(path.join(root, rel), 'utf8'); }

var app = read('assets/js/app.js');
var page = read('records.php');
var css = read('assets/css/app.css');

var navKeys = (app.match(/var NAV_KEYS = \{([\s\S]*?)\};/) || ['', ''])[1];
check(/\bview:\s*1/.test(navKeys), 'fixture: "view" is a list-nav key (the root cause)');

// Same logic as enrichHref in app.js (without the opt-out, then with it).
function enrich(href, loc, anchorOptOut, honourOptOut) {
  if (honourOptOut && anchorOptOut) return href;
  var url = new URL(href, 'https://x.test' + loc.path);
  var cur = new URL('https://x.test' + loc.path + loc.search);
  var keys = ['q', 'tab', 'bucket', 'view', 'kind', 'branch', 'range', 'from', 'to', 'status', 'filter', 'sort', 'company', 'category'];
  keys.forEach(function (k) {
    if (url.searchParams.has(k) || !cur.searchParams.has(k)) return;
    url.searchParams.set(k, cur.searchParams.get(k));
  });
  return url.pathname + url.search;
}
var oldView = { path: '/records.php', search: '?view=1' };
check(enrich('records.php', oldView, false, false) === '/records.php?view=1', 'old ?view=1 page: Back link was rewritten to the same page (the bug)');
var newView = { path: '/records.php', search: '?record=1&ret=q%3Dann' };
check(enrich('records.php?q=ann', newView, false, false) === '/records.php?q=ann', 'new ?record=1 page: Back link is left alone');
check(enrich('records.php', oldView, true, true) === 'records.php', 'opt-out attribute keeps the link untouched');

check(/anchor\.hasAttribute\('data-no-list-nav'\)/.test(app), 'app.js honours data-no-list-nav');
check(!/records\.php\?view=|\['view'\]\s*=>/.test(page) && !/\$_GET\['view'\] \?\?\s*0\)/.test(page.replace("$_GET['record'] ?? $_GET['view'] ?? 0", '')), 'records.php no longer builds ?view= links');
check(/\$_GET\['record'\]/.test(page), 'record view uses ?record=');
check(/\$_GET\['view'\]/.test(page), 'old ?view= bookmarks still open');

function count(re) { return (page.match(re) || []).length; }
check(count(/data-no-list-nav href="<\?= h\(\$listHref\(\)\) \?>"[^>]*>[^<]*<\?= icon\('arrow-left', 16\) \?>All records/g) === 1, 'All records link is a plain link to the list');
check(count(/data-no-list-nav href="<\?= h\(\$isEdit \? \$recHref/g) === 2, 'both Cancel links are plain links');
check(/\$listHref = static fn/.test(page) && /\$keepState\(/.test(page), 'list state is rebuilt from a whitelist');
check(/name="ret" value="<\?= h\(\$backState\) \?>"/.test(page), 'delete from the table keeps the list state');
check(/name="ret" value="<\?= h\(\$retQs\) \?>"/.test(page), 'view and form pass the list state along');
check(count(/data-no-list-nav/g) >= 6, 'open, edit, create, cancel and back links opt out of list-nav');
check(!/history\.back|javascript:/.test(page), 'no history call on the records page');

// Title row
check(/\.records-head h1\s*\{[^}]*overflow-wrap: anywhere/.test(css), 'long record titles wrap inside the title row');
check(/\.records-head > div:first-child\s*\{[^}]*min-width: 0/.test(css), 'title column can shrink on mobile');
check(count(/class="page-head records-head"/g) === 3, 'form, view and list title rows use records-head');

console.log(fail === 0 ? '\nAll records back-nav checks passed.' : '\n' + fail + ' check(s) FAILED.');
process.exit(fail === 0 ? 0 : 1);
