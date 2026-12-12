#!/usr/bin/env node
'use strict';

/**
 * Print path feature-detect / fallback ranking (no browser).
 * Run: node tests/print_capabilities_test.cjs
 */

var fs = require('fs');
var path = require('path');
var vm = require('vm');

var code = fs.readFileSync(path.join(__dirname, '..', 'assets/js/print-capabilities.js'), 'utf8');
var sandbox = { module: { exports: {} }, exports: {}, console: console };
sandbox.global = sandbox;
sandbox.globalThis = sandbox;
sandbox.window = undefined;
vm.runInNewContext(code, sandbox);
var api = sandbox.module.exports;

var fail = 0;
function check(ok, label) {
  console.log((ok ? 'ok   ' : 'FAIL ') + label);
  if (!ok) fail++;
}

function caps(partial) {
  return api.capabilities(partial);
}

var androidChrome = caps({
  userAgent: 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/120.0.0.0 Mobile Safari/537.36',
  bluetoothRequestDevice: true,
  windowPrint: true,
  canShareFiles: true,
  thermalPdf: true
});
check(androidChrome.bluetooth === true, 'Android Chrome: bluetooth');
check(androidChrome.blobIframePrint === true, 'Android Chrome: blob iframe print ok');
check(api.choosePrimaryPath(androidChrome, { thermal: true, thermal58: true }) === 'bluetooth', 'Android Chrome thermal → bluetooth');
check(api.shouldAutoOpen(androidChrome, { thermal: true, thermal58: true }) === false, 'Android Chrome BT: no auto-open (needs gesture)');

var desktop = caps({
  userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36',
  bluetoothRequestDevice: false,
  windowPrint: true,
  thermalPdf: true
});
check(api.choosePrimaryPath(desktop, { thermal: true, thermal58: true }) === 'thermal-pdf', 'Desktop Chrome 58mm → thermal-pdf');
check(api.shouldAutoOpen(desktop, { thermal: true, thermal58: true }) === false, '58mm thermal: never auto-open (async PDF)');

var desktopA4 = caps({
  userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36',
  bluetoothRequestDevice: false,
  windowPrint: true,
  thermalPdf: false
});
check(api.choosePrimaryPath(desktopA4, { thermal: false }) === 'html-print', 'Desktop A4 → html-print');
check(api.shouldAutoOpen(desktopA4, { thermal: false }) === true, 'Desktop A4: auto-open ok');

var ios = caps({
  userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Version/17.0 Mobile/15E148 Safari/604.1',
  bluetoothRequestDevice: false,
  windowPrint: true,
  canShareFiles: true,
  thermalPdf: true
});
check(ios.ios === true, 'iPhone detected');
check(ios.bluetooth === false, 'iOS: no Web Bluetooth');
check(ios.blobIframePrint === false, 'iOS: no blob iframe print');
check(ios.autoPrint === false, 'iOS: no auto-print');
check(api.choosePrimaryPath(ios, { thermal: true, thermal58: true }) === 'html-print', 'iOS thermal → html-print (AirPrint)');
check(api.shouldAutoOpen(ios, { thermal: true, thermal58: true }) === false, 'iOS: no auto-open');
var iosFallbacks = api.fallbackPaths(ios, { thermal: true, thermal58: true }, 'html-print');
check(iosFallbacks.indexOf('pdf-download') !== -1, 'iOS fallbacks include pdf-download');
check(iosFallbacks.indexOf('bluetooth') === -1, 'iOS fallbacks exclude bluetooth');

var ipad = caps({
  userAgent: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/17.0 Safari/605.1.15',
  platform: 'MacIntel',
  maxTouchPoints: 5,
  windowPrint: true,
  thermalPdf: true
});
check(ipad.ios === true, 'iPad desktop-UA detected as iOS');
check(api.shouldAutoOpen(ipad, {}) === false, 'iPad: no auto-open');

var fx = caps({
  userAgent: 'Mozilla/5.0 (Android 14; Mobile; rv:121.0) Gecko/121.0 Firefox/121.0',
  bluetoothRequestDevice: false,
  windowPrint: true,
  thermalPdf: true
});
check(fx.firefox === true, 'Firefox detected');
check(fx.autoPrint === false, 'Firefox: no auto-print');
check(api.choosePrimaryPath(fx, { thermal: true, thermal58: true }) === 'thermal-pdf', 'Firefox 58mm → thermal-pdf (iframe may work)');
check(fx.rawBt === true, 'Android Firefox: RawBT available as last resort');

var androidNoBt = caps({
  userAgent: 'Mozilla/5.0 (Linux; Android 12) AppleWebKit/537.36 Chrome/119.0.0.0 Mobile Safari/537.36',
  bluetoothRequestDevice: false,
  windowPrint: true,
  thermalPdf: true
});
var fall = api.fallbackPaths(androidNoBt, { thermal: true, thermal58: true }, 'thermal-pdf');
check(fall.indexOf('rawbt') !== -1, 'Android fallbacks include rawbt');
check(fall.indexOf('pdf-download') !== -1, 'Android fallbacks include pdf-download');
check(fall.indexOf('html-print') !== -1, 'Android fallbacks include html-print');

['bluetooth', 'thermal-pdf', 'html-print', 'pdf-download', 'pdf-share', 'rawbt'].forEach(function (p) {
  check(!!api.pathLabel(p) && api.pathLabel(p) !== 'Print', 'label for ' + p);
});

console.log(fail === 0 ? 'PASS' : fail + ' FAILED');
process.exit(fail === 0 ? 0 : 1);
