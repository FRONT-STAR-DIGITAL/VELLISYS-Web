/**
 * Pure print-path helpers (no DOM). Used by print-sheet.js and unit tests.
 * Paths, in preferred order when each is available:
 *   bluetooth → thermal-pdf (iframe) → html-print → pdf-download → pdf-share → rawbt
 */
(function (global) {
  'use strict';

  function uaOf(env) {
    return String((env && env.userAgent) || '');
  }

  function isIos(env) {
    var ua = uaOf(env);
    if (/iPad|iPhone|iPod/i.test(ua)) return true;
    return !!(env && env.platform === 'MacIntel' && (env.maxTouchPoints || 0) > 1);
  }

  function isAndroid(env) {
    return /Android/i.test(uaOf(env));
  }

  function isFirefox(env) {
    return /Firefox|FxiOS/i.test(uaOf(env));
  }

  function isChromium(env) {
    var ua = uaOf(env);
    return /Chrome|CriOS|Edg|Chromium/i.test(ua) && !/OPR|Opera/i.test(ua) || /Edg/i.test(ua);
  }

  function isStandalone(env) {
    return !!(env && (env.standalone === true || env.displayModeStandalone === true));
  }

  /**
   * @param {object} env
   * @returns {{
   *   ios:boolean, android:boolean, firefox:boolean, chromium:boolean, standalone:boolean,
   *   bluetooth:boolean, htmlPrint:boolean, autoPrint:boolean, blobIframePrint:boolean,
   *   fileShare:boolean, pdfDownload:boolean, rawBt:boolean
   * }}
   */
  function capabilities(env) {
    env = env || {};
    var ios = isIos(env);
    var android = isAndroid(env);
    var firefox = isFirefox(env);
    var chromium = isChromium(env);
    var bt = !!(env.bluetoothRequestDevice);
    // Safari iOS / Firefox often ignore or silently no-op window.print() fired without a tap.
    // 58mm PDF auto-print is always async (html2pdf), so it is never a user gesture — skip auto.
    var autoPrint = !ios && !firefox && env.thermalPdf !== true;
    // iOS Safari cannot reliably print blob: PDFs from a hidden iframe.
    var blobIframePrint = !ios;
    return {
      ios: ios,
      android: android,
      firefox: firefox,
      chromium: chromium,
      standalone: isStandalone(env),
      bluetooth: bt,
      htmlPrint: env.windowPrint !== false,
      autoPrint: autoPrint,
      blobIframePrint: blobIframePrint,
      fileShare: !!env.canShareFiles,
      pdfDownload: env.pdfDownload !== false,
      rawBt: android && env.rawBt !== false
    };
  }

  /**
   * Pick the primary action for the Print button.
   * @param {ReturnType<typeof capabilities>} caps
   * @param {{thermal?:boolean, thermal58?:boolean}} opts
   */
  function choosePrimaryPath(caps, opts) {
    opts = opts || {};
    if (opts.thermal && caps.bluetooth) return 'bluetooth';
    // Chromium: 58mm PDF in a hidden iframe fills the pocket roll correctly.
    if (opts.thermal58 && caps.blobIframePrint) return 'thermal-pdf';
    // iOS: blob iframe print is unreliable — prefer HTML → AirPrint; Save PDF is secondary.
    if (opts.thermal58 && caps.ios && caps.htmlPrint) return 'html-print';
    if (opts.thermal58 && caps.pdfDownload) return 'pdf-download';
    if (caps.htmlPrint) return 'html-print';
    if (caps.pdfDownload) return 'pdf-download';
    if (caps.fileShare) return 'pdf-share';
    return 'manual';
  }

  /**
   * Ordered fallbacks after the primary path fails (excludes the primary).
   */
  function fallbackPaths(caps, opts, primary) {
    opts = opts || {};
    var order = [];
    if (opts.thermal && caps.bluetooth) order.push('bluetooth');
    if (opts.thermal58 && caps.blobIframePrint) order.push('thermal-pdf');
    if (caps.htmlPrint) order.push('html-print');
    if (caps.pdfDownload) order.push('pdf-download');
    if (caps.fileShare) order.push('pdf-share');
    if (opts.thermal && caps.rawBt) order.push('rawbt');
    return order.filter(function (p) { return p !== primary; });
  }

  function pathLabel(path) {
    switch (path) {
      case 'bluetooth': return 'Bluetooth printer';
      case 'thermal-pdf': return 'Print dialog (PDF)';
      case 'html-print': return 'System print';
      case 'pdf-download': return 'Save PDF';
      case 'pdf-share': return 'Share PDF';
      case 'rawbt': return 'RawBT';
      default: return 'Print';
    }
  }

  /** Whether to auto-open a print dialog on page load for this environment. */
  function shouldAutoOpen(caps, opts) {
    if (!caps || !caps.autoPrint) return false;
    if (opts && opts.thermal && caps.bluetooth) return false; // needs a tap for the chooser
    if (opts && opts.thermal58) return false; // async PDF = no user gesture
    return !!caps.htmlPrint;
  }

  var api = {
    isIos: isIos,
    isAndroid: isAndroid,
    isFirefox: isFirefox,
    isChromium: isChromium,
    capabilities: capabilities,
    choosePrimaryPath: choosePrimaryPath,
    fallbackPaths: fallbackPaths,
    pathLabel: pathLabel,
    shouldAutoOpen: shouldAutoOpen
  };

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = api;
  }
  global.VellisysPrintCapabilities = api;
})(typeof window !== 'undefined' ? window : typeof globalThis !== 'undefined' ? globalThis : this);
