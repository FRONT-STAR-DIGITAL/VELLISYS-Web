(function () {
  var savedHref = '';
  var thermalPdfBusy = false;
  var btBusy = false;
  var strippedHrefs = [];
  var lastPdfBlob = null;
  var lastPdfName = '';

  function capsApi() {
    return window.VellisysPrintCapabilities || null;
  }

  function detectEnv(extra) {
    var ua = navigator.userAgent || '';
    var standalone = false;
    try {
      standalone = !!(window.matchMedia && window.matchMedia('(display-mode: standalone)').matches)
        || !!(navigator.standalone);
    } catch (e) {}
    var canShare = false;
    try {
      if (navigator.share && navigator.canShare && typeof File === 'function') {
        var probe = new File([new Uint8Array([37, 80, 68, 70])], 'probe.pdf', { type: 'application/pdf' });
        canShare = !!navigator.canShare({ files: [probe] });
      }
    } catch (e2) {}
    var env = {
      userAgent: ua,
      platform: navigator.platform || '',
      maxTouchPoints: navigator.maxTouchPoints || 0,
      standalone: standalone,
      displayModeStandalone: standalone,
      bluetoothRequestDevice: !!(navigator.bluetooth && typeof navigator.bluetooth.requestDevice === 'function'),
      canShareFiles: canShare,
      windowPrint: typeof window.print === 'function',
      pdfDownload: true,
      rawBt: true,
      thermalPdf: useThermalPdfPrint()
    };
    if (extra) {
      for (var k in extra) {
        if (Object.prototype.hasOwnProperty.call(extra, k)) env[k] = extra[k];
      }
    }
    return env;
  }

  function currentCaps() {
    var api = capsApi();
    if (!api) {
      return {
        ios: false,
        android: /Android/i.test(navigator.userAgent || ''),
        firefox: /Firefox/i.test(navigator.userAgent || ''),
        chromium: true,
        standalone: false,
        bluetooth: btSupported(),
        htmlPrint: true,
        autoPrint: true,
        blobIframePrint: true,
        fileShare: false,
        pdfDownload: true,
        rawBt: /Android/i.test(navigator.userAgent || '')
      };
    }
    var env = detectEnv();
    // Prefer live BT module over UA guess (desktop Chrome with flag off, etc.).
    env.bluetoothRequestDevice = btSupported();
    return api.capabilities(env);
  }

  function printOpts() {
    return {
      thermal: isThermalPrint(),
      thermal58: useThermalPdfPrint()
    };
  }

  function isIos() {
    var api = capsApi();
    if (api) return api.isIos(detectEnv());
    var ua = navigator.userAgent || '';
    return /iPad|iPhone|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  }
  function isNarrow() {
    var w = (window.visualViewport && window.visualViewport.width)
      || document.documentElement.clientWidth
      || window.innerWidth
      || 0;
    return w > 0 && w < 900;
  }
  function btApi() {
    return window.VellisysThermalBluetooth || null;
  }
  function btSupported() {
    var api = btApi();
    return !!(api && typeof api.supported === 'function' && api.supported());
  }
  function isThermalPrint() {
    return !!(document.body && document.body.classList.contains('print-thermal'))
      || !!document.querySelector('.invoice-sheet.sheet-thermal');
  }
  function markPages(root) {
    var sheet = (root || document).querySelector('.invoice-sheet');
    if (!sheet || sheet.classList.contains('sheet-thermal')) return;
    sheet.style.minHeight = '0';
    // A4 is 297mm tall; Trade Document is A5 (210mm).
    var pageMm = sheet.classList.contains('sheet-trade') ? 210 : 297;
    var pagePx = (pageMm * 96) / 25.4;
    if (sheet.offsetHeight > pagePx + 8) {
      sheet.classList.add('is-multipage');
      (root || document).documentElement.classList.add('is-multipage');
    } else {
      sheet.classList.remove('is-multipage');
      (root || document).documentElement.classList.remove('is-multipage');
    }
  }
  function keepPdfTitle(doc) {
    var t = (doc.title || '').trim();
    // Keep document-number.pdf so Save as PDF uses the sheet number.
    if (/\.pdf$/i.test(t) || /^[A-Za-z0-9][A-Za-z0-9._-]{2,80}$/.test(t)) {
      return;
    }
    doc.title = '\u00a0';
  }
  function stripPrintUrls(doc) {
    keepPdfTitle(doc);
    var nodes = doc.querySelectorAll('a[href]');
    for (var i = 0; i < nodes.length; i++) {
      var a = nodes[i];
      // Print chrome uses buttons now; still skip anything in the bar.
      if (a.closest && a.closest('[data-print-bar]')) continue;
      var href = a.getAttribute('href');
      if (href == null) continue;
      strippedHrefs.push({ el: a, href: href });
      a.removeAttribute('href');
    }
  }
  function restorePrintUrls() {
    for (var i = 0; i < strippedHrefs.length; i++) {
      var item = strippedHrefs[i];
      if (item.el && item.href) {
        item.el.setAttribute('href', item.href);
      }
    }
    strippedHrefs = [];
  }
  function scrubLocation() {
    if (savedHref) return;
    savedHref = location.href;
    try {
      // Drop query/hash so printers do not print a long URL - but stay on this
      // path. Replacing with "/" made many phones show a blank page until Back.
      var path = location.pathname || '';
      if (path === '') path = savedHref;
      history.replaceState(null, '', path);
    } catch (e) {}
    keepPdfTitle(document);
  }
  function restoreLocation() {
    if (savedHref) {
      try {
        history.replaceState(null, '', savedHref);
      } catch (e) {}
      savedHref = '';
    }
    restorePrintUrls();
  }
  function clearFit() {
    document.querySelectorAll('.invoice-sheet').forEach(function (sheet) {
      sheet.style.transform = 'none';
      sheet.style.zoom = '1';
      sheet.style.marginLeft = '0';
    });
    document.querySelectorAll('.sheet-stage').forEach(function (stage) {
      stage.style.height = 'auto';
      stage.style.overflow = 'visible';
    });
  }
  function thermalWidthMm(doc) {
    var root = doc || document;
    var body = root.body;
    var sheet = root.querySelector('.invoice-sheet.sheet-thermal');
    var raw = (body && body.getAttribute('data-thermal-mm'))
      || (sheet && sheet.getAttribute('data-thermal-mm'))
      || '';
    var n = parseInt(raw, 10);
    if (n === 80) return 80;
    if (n === 58) return 58;
    try {
      var cssMm = getComputedStyle(root.documentElement).getPropertyValue('--thermal-mm');
      n = parseInt(String(cssMm || '').trim(), 10);
      if (n === 80) return 80;
    } catch (e) {}
    return 58;
  }
  function useThermalPdfPrint() {
    var tag = document.querySelector('script[data-thermal-pdf-print]');
    return !!(tag && thermalWidthMm(document) === 58);
  }
  /**
   * Chrome drops `@page { size: 80mm auto }` (invalid). Without a real height the
   * job falls back to A4/Letter and many roll printers refuse or shrink the slip.
   * Measure the laid-out slip and declare an explicit Wmm × Nmm page (58 or 80).
   */
  function setThermalPageSize(doc) {
    var root = doc || document;
    var sheet = root.querySelector('.invoice-sheet.sheet-thermal');
    if (!sheet) return;
    var widthMm = thermalWidthMm(root);
    var pageName = widthMm === 80 ? 'thermal-roll-80' : 'thermal-roll';
    // Collapse any A4 min-height before measuring so the roll is content-tall only.
    sheet.style.display = 'block';
    sheet.style.height = 'auto';
    sheet.style.minHeight = '0';
    sheet.style.maxHeight = 'none';
    var rect = sheet.getBoundingClientRect();
    var px = Math.max(rect.height || 0, sheet.scrollHeight || 0, sheet.offsetHeight || 0);
    // CSS px → mm, plus a small buffer so the cutter does not clip the last line.
    var mm = Math.ceil((px * 25.4) / 96) + 4;
    if (!isFinite(mm) || mm < 40) mm = 80;
    if (mm > 4000) mm = 4000;
    var style = root.getElementById('thermal-page-size');
    if (!style) {
      style = root.createElement('style');
      style.id = 'thermal-page-size';
      root.head.appendChild(style);
    }
    style.textContent =
      '@page { size: ' + widthMm + 'mm ' + mm + 'mm; margin: 0; }' +
      '@page ' + pageName + ' { size: ' + widthMm + 'mm ' + mm + 'mm; margin: 0; }' +
      'html, body { width: ' + widthMm + 'mm !important; max-width: ' + widthMm + 'mm !important; margin: 0 !important; height: auto !important; }' +
      '.print-thermal, .print-thermal .sheet-wrap, .print-thermal .sheet-stage,' +
      '.invoice-sheet.sheet-thermal { page: ' + pageName + '; display: block !important; width: ' + widthMm + 'mm !important; max-width: ' + widthMm + 'mm !important; height: auto !important; min-height: 0 !important; margin: 0 !important; }' +
      '.invoice-sheet.sheet-thermal .doc-authenticity, .invoice-sheet.sheet-thermal .thermal-thanks { margin-top: 6px !important; }';
  }
  function applyScreenFit() {
    if (typeof window.fitDocumentSheets === 'function') {
      window.fitDocumentSheets();
      return;
    }
  }
  function waitImages(doc, fn) {
    var imgs = Array.prototype.slice.call(doc.images || []);
    var left = imgs.filter(function (img) { return !img.complete; }).length;
    if (!left) { fn(); return; }
    var timer = window.setTimeout(fn, 2500);
    function done() {
      left -= 1;
      if (left <= 0) {
        window.clearTimeout(timer);
        fn();
      }
    }
    imgs.forEach(function (img) {
      if (img.complete) return;
      img.addEventListener('load', done);
      img.addEventListener('error', done);
    });
  }
  function loadHtml2Pdf() {
    if (typeof window.html2pdf === 'function') {
      return Promise.resolve(window.html2pdf);
    }
    var host = document.querySelector('script[data-html2pdf]');
    var src = (host && host.getAttribute('data-html2pdf')) || '';
    if (!src) return Promise.reject(new Error('missing'));
    return new Promise(function (resolve, reject) {
      var s = document.createElement('script');
      s.src = src;
      s.async = true;
      s.onload = function () {
        if (typeof window.html2pdf === 'function') resolve(window.html2pdf);
        else reject(new Error('load'));
      };
      s.onerror = function () { reject(new Error('load')); };
      document.head.appendChild(s);
    });
  }
  function nextFrame() {
    return new Promise(function (resolve) {
      requestAnimationFrame(function () {
        requestAnimationFrame(resolve);
      });
    });
  }

  function setTip(text, isErr) {
    var tip = document.querySelector('[data-print-tip]');
    if (!tip) {
      if (text && isErr) {
        try { console.warn('[print]', text); } catch (e) {}
      }
      return;
    }
    tip.hidden = !text;
    tip.textContent = text || '';
    tip.classList.toggle('is-err', !!isErr);
  }

  function ensureTipEl() {
    var bar = document.querySelector('[data-print-bar]');
    if (!bar) return null;
    var tip = bar.querySelector('[data-print-tip]');
    if (tip) return tip;
    tip = document.createElement('p');
    tip.className = 'print-bar-tip';
    tip.setAttribute('data-print-tip', '1');
    bar.insertBefore(tip, bar.firstChild);
    return tip;
  }

  function setPrimaryBusy(busy, label) {
    var btn = document.querySelector('[data-print-pdf]');
    var sys = document.querySelector('[data-print-system]');
    var save = document.querySelector('[data-print-save]');
    var change = document.querySelector('[data-print-bt-change]');
    if (btn) {
      btn.disabled = !!busy;
      if (busy) btn.setAttribute('aria-busy', 'true');
      else btn.removeAttribute('aria-busy');
      if (!btn.getAttribute('data-label-html')) {
        btn.setAttribute('data-label-html', btn.innerHTML);
      }
      if (busy && label) {
        // Keep icon if present; replace trailing text.
        var icon = btn.querySelector('svg');
        btn.textContent = '';
        if (icon) btn.appendChild(icon);
        btn.appendChild(document.createTextNode(' ' + label));
      } else if (!busy && btn.getAttribute('data-label-html')) {
        btn.innerHTML = btn.getAttribute('data-label-html');
      }
    }
    if (sys) sys.disabled = !!busy;
    if (save) save.disabled = !!busy;
    if (change) change.disabled = !!busy;
  }

  function rememberedLabel(api) {
    if (!api) return '';
    if (api.isConnected && api.isConnected() && api.connectedLabel) {
      return api.connectedLabel() || '';
    }
    if (api.rememberedName) {
      var name = api.rememberedName();
      if (name) return name;
    }
    // Id alone is enough — nameless MPT clones still reconnect by device id.
    if (api.hasRememberedPrinter && api.hasRememberedPrinter()) return 'Bluetooth printer';
    if (api.rememberedId && api.rememberedId()) return 'Bluetooth printer';
    return '';
  }

  function updatePrintLabel() {
    var btn = document.querySelector('[data-print-pdf]');
    if (!btn || !isThermalPrint() || !btSupported()) return;
    var api = btApi();
    var name = rememberedLabel(api);
    var icon = btn.querySelector('svg');
    var label = name ? ('Print · ' + name) : 'Print';
    btn.textContent = '';
    if (icon) btn.appendChild(icon);
    btn.appendChild(document.createTextNode(label));
    btn.setAttribute('data-label-html', btn.innerHTML);
  }

  function ensureActionButton(attr, label, beforeEl) {
    var actions = document.querySelector('.print-bar-actions');
    if (!actions) return null;
    var el = actions.querySelector('[' + attr + ']');
    if (!el) {
      el = document.createElement('button');
      el.type = 'button';
      el.className = 'btn ghost';
      el.setAttribute(attr, '1');
      el.textContent = label;
      if (beforeEl) actions.insertBefore(el, beforeEl);
      else {
        var back = actions.querySelector('[data-print-back]');
        if (back) actions.insertBefore(el, back);
        else actions.appendChild(el);
      }
    } else {
      el.textContent = label;
    }
    return el;
  }

  /**
   * Phone-first chrome: one Print button, always-visible fallbacks so no device
   * is stuck with a dead primary action (iOS / Firefox / no Bluetooth).
   */
  function refreshBtChrome() {
    ensureTipEl();
    if (!isThermalPrint()) {
      // A4 / trade: still expose Save PDF when html2pdf is wired (rare on those pages).
      return;
    }
    var caps = currentCaps();
    var api = btApi();
    var canBt = btSupported();
    var hasRemembered = !!(canBt && (
      (api.hasRememberedPrinter && api.hasRememberedPrinter())
      || (api.rememberedId && api.rememberedId())
    ));
    var remembered = hasRemembered ? rememberedLabel(api) : '';
    var actions = document.querySelector('.print-bar-actions');
    var tip = document.querySelector('[data-print-tip]');

    // System print is always available as a fallback (AirPrint / Save as PDF / CUPS).
    var sys = ensureActionButton('data-print-system', 'System print');
    // Save PDF for iOS / blocked iframes / when the dialog never appears.
    if (useThermalPdfPrint() || document.querySelector('script[data-html2pdf]')) {
      ensureActionButton('data-print-save', 'Save PDF', sys);
    }

    if (canBt && actions) {
      var change = actions.querySelector('[data-print-bt-change]');
      if (hasRemembered && !change) {
        change = document.createElement('button');
        change.type = 'button';
        change.className = 'btn ghost';
        change.setAttribute('data-print-bt-change', '1');
        change.textContent = 'Change printer';
        if (sys) actions.insertBefore(change, sys);
        else actions.appendChild(change);
      } else if (!hasRemembered && change) {
        change.remove();
      }
      updatePrintLabel();
      if (tip) {
        tip.classList.remove('is-err');
        tip.hidden = false;
        tip.textContent = hasRemembered
          ? ('Ready for ' + (remembered || 'your Bluetooth printer') + '. Tap Print — we send straight to the Bluetooth printer. Use System print or Save PDF if needed.')
          : 'Tap Print and pick your Bluetooth printer once. Next time we reconnect automatically. System print / Save PDF work on every device.';
      }
      return;
    }

    if (tip) {
      tip.classList.remove('is-err');
      tip.hidden = false;
      if (caps.ios) {
        tip.textContent = 'On iPhone/iPad tap Print for AirPrint, or Save PDF to share. Direct Bluetooth pocket printers need Chrome on Android.';
      } else if (caps.firefox) {
        tip.textContent = 'Tap Print for the system dialog, or Save PDF. Pocket Bluetooth printers need Chrome on Android (or Chrome/Edge on desktop).';
      } else {
        tip.textContent = 'Tap Print for the system dialog. For pocket Bluetooth printers open this desk in Chrome on Android.';
      }
    }
  }

  function pdfFilename() {
    var t = (document.title || 'receipt').trim() || 'receipt';
    if (!/\.pdf$/i.test(t)) t += '.pdf';
    return t.replace(/\s+/g, '-');
  }

  function downloadPdfBlob(blob, filename) {
    if (!blob) return false;
    lastPdfBlob = blob;
    lastPdfName = filename || pdfFilename();
    var url = URL.createObjectURL(blob);
    try {
      var a = document.createElement('a');
      a.href = url;
      a.download = lastPdfName;
      a.rel = 'noopener';
      a.style.display = 'none';
      document.body.appendChild(a);
      a.click();
      a.remove();
      window.setTimeout(function () {
        try { URL.revokeObjectURL(url); } catch (e) {}
      }, 60000);
      return true;
    } catch (e) {
      try { URL.revokeObjectURL(url); } catch (e2) {}
      return false;
    }
  }

  function sharePdfBlob(blob, filename) {
    if (!blob || !navigator.share) {
      return Promise.reject(new Error('share-unsupported'));
    }
    var name = filename || lastPdfName || pdfFilename();
    var file = blob;
    try {
      if (typeof File === 'function' && !(blob instanceof File)) {
        file = new File([blob], name, { type: 'application/pdf' });
      }
    } catch (e) {
      file = blob;
    }
    try {
      if (navigator.canShare && !navigator.canShare({ files: [file] })) {
        return Promise.reject(new Error('share-unsupported'));
      }
    } catch (e2) {
      return Promise.reject(new Error('share-unsupported'));
    }
    return navigator.share({ files: [file] });
  }

  function bytesToBase64(bytes) {
    var chunk = 0x8000;
    var parts = [];
    for (var i = 0; i < bytes.length; i += chunk) {
      parts.push(String.fromCharCode.apply(null, bytes.subarray(i, i + chunk)));
    }
    return btoa(parts.join(''));
  }

  /**
   * Android RawBT intent — only when ESC/POS payload fits a URL. Never blocks;
   * returns false when unsupported so callers can keep falling back.
   */
  function tryRawBt(bytes) {
    var caps = currentCaps();
    if (!caps.rawBt || !bytes || !bytes.length || bytes.length > 45000) return false;
    try {
      var b64 = bytesToBase64(bytes);
      var href = 'intent:base64,' + b64 + '#Intent;scheme=rawbt;package=ru.a402d.rawbtprinter;end';
      window.location.href = href;
      return true;
    } catch (e) {
      return false;
    }
  }

  function buildThermalPdfBlob() {
    var sheet = document.querySelector('.invoice-sheet.sheet-thermal');
    if (!sheet) return Promise.reject(new Error('No thermal receipt on this page.'));
    clearFit();
    scrubLocation();
    stripPrintUrls(document);
    var widthMm = 58;
    sheet.style.display = 'block';
    sheet.style.width = widthMm + 'mm';
    sheet.style.maxWidth = widthMm + 'mm';
    sheet.style.height = 'auto';
    sheet.style.minHeight = '0';
    sheet.style.maxHeight = 'none';
    sheet.style.margin = '0';
    sheet.style.transform = 'none';
    sheet.style.zoom = '1';
    return loadHtml2Pdf().then(function (html2pdf) {
      return nextFrame().then(function () {
        var w = Math.max(sheet.scrollWidth || 0, sheet.offsetWidth || 0, Math.round((widthMm * 96) / 25.4));
        var h = Math.max(sheet.scrollHeight || 0, sheet.offsetHeight || 0, 1);
        var heightMm = Math.ceil((h * 25.4) / 96) + 4;
        if (!isFinite(heightMm) || heightMm < 40) heightMm = 80;
        if (heightMm > 4000) heightMm = 4000;
        return html2pdf().set({
          margin: 0,
          filename: pdfFilename(),
          image: { type: 'jpeg', quality: 0.96 },
          html2canvas: {
            scale: 2,
            useCORS: true,
            allowTaint: true,
            backgroundColor: '#ffffff',
            logging: false,
            width: w,
            height: h,
            windowWidth: w,
            windowHeight: h,
            x: 0,
            y: 0,
            scrollX: 0,
            scrollY: 0,
          },
          jsPDF: {
            unit: 'mm',
            format: [widthMm, heightMm],
            orientation: 'portrait',
          },
          pagebreak: { mode: ['avoid-all'] },
        }).from(sheet).toPdf().get('pdf').then(function (pdf) {
          try {
            var total = pdf.internal.getNumberOfPages();
            while (total > 1) {
              pdf.deletePage(total);
              total--;
            }
          } catch (e) {}
          return pdf.output('blob');
        });
      });
    });
  }

  function printBlobInIframe(blob) {
    return new Promise(function (resolve, reject) {
      if (!blob) {
        reject(new Error('blob'));
        return;
      }
      var caps = currentCaps();
      if (!caps.blobIframePrint) {
        reject(new Error('iframe-print-unsupported'));
        return;
      }
      var url = URL.createObjectURL(blob);
      var iframe = document.createElement('iframe');
      iframe.setAttribute('title', 'Print receipt');
      iframe.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;opacity:0;pointer-events:none';
      var settled = false;
      function finish(ok, err) {
        if (settled) return;
        settled = true;
        window.setTimeout(function () {
          try { URL.revokeObjectURL(url); } catch (e) {}
          try { iframe.remove(); } catch (e2) {}
        }, ok ? 90000 : 0);
        if (ok) resolve(true);
        else reject(err || new Error('print-failed'));
      }
      iframe.onload = function () {
        try {
          var win = iframe.contentWindow;
          if (!win) throw new Error('frame');
          var printed = false;
          function onAfter() {
            printed = true;
            try { win.removeEventListener('afterprint', onAfter); } catch (e) {}
          }
          try { win.addEventListener('afterprint', onAfter); } catch (e2) {}
          win.focus();
          win.print();
          // Some engines fire print sync and never emit afterprint — treat as success.
          window.setTimeout(function () {
            finish(true);
          }, printed ? 100 : 800);
        } catch (e) {
          finish(false, e);
        }
      };
      iframe.onerror = function () {
        finish(false, new Error('iframe'));
      };
      document.body.appendChild(iframe);
      iframe.src = url;
    });
  }

  /**
   * Pocket Bluetooth printers (MPT II etc.) are not Android print services —
   * they never appear in the system dialog. Send ESC/POS over Web Bluetooth.
   */
  function printBluetooth(forceChooser) {
    if (btBusy) return;
    var api = btApi();
    var sheet = document.querySelector('.invoice-sheet.sheet-thermal');
    if (!api || !btSupported()) {
      openSystemPrint();
      return;
    }
    if (!sheet) {
      ensureTipEl();
      setTip('No thermal receipt on this page.', true);
      return;
    }
    btBusy = true;
    setPrimaryBusy(true, 'Printing…');
    setTip('Connecting to printer…', false);
    clearFit();
    api.printSheet(sheet, { forceChooser: !!forceChooser }).then(function (res) {
      btBusy = false;
      setPrimaryBusy(false);
      refreshBtChrome();
      setTip('Printed on ' + ((res && res.label) || 'Bluetooth printer') + '.', false);
    }).catch(function (err) {
      btBusy = false;
      setPrimaryBusy(false);
      refreshBtChrome();
      var msg = api.friendlyError ? api.friendlyError(err) : String((err && err.message) || err || 'Print failed');
      var cancelled = /no printer chosen|cancelled|canceled|chooser/i.test(msg)
        || (err && (err.name === 'NotFoundError'));
      ensureTipEl();
      if (cancelled) {
        setTip(msg, true);
        return;
      }
      setTip(msg + ' — try System print or Save PDF.', true);
      // Android without a working GATT: offer RawBT when ESC/POS fits.
      if (currentCaps().rawBt && api.buildEscPosBytes) {
        api.buildEscPosBytes(sheet).then(function (built) {
          if (built && built.bytes && tryRawBt(built.bytes)) {
            setTip(msg + ' Opened RawBT as a fallback — if nothing happens, install RawBT or use System print / Save PDF.', true);
          }
        }).catch(function () { /* keep tip */ });
      }
    });
  }

  function finishThermalBusy() {
    thermalPdfBusy = false;
    setPrimaryBusy(false);
    restoreLocation();
    applyScreenFit();
  }

  /**
   * 58mm: real PDF (pocket printers ignore HTML @page). Ordered fallbacks:
   * hidden-iframe print → Save PDF (+ share when available) → HTML window.print.
   */
  function printThermalPdf(opts) {
    opts = opts || {};
    if (thermalPdfBusy) return;
    var sheet = document.querySelector('.invoice-sheet.sheet-thermal');
    if (!sheet) {
      openHtmlPrint();
      return;
    }
    thermalPdfBusy = true;
    setPrimaryBusy(true, opts.saveOnly ? 'Saving…' : 'Preparing…');
    ensureTipEl();
    setTip(opts.saveOnly ? 'Building PDF…' : 'Preparing print…', false);

    buildThermalPdfBlob().then(function (blob) {
      if (!blob) throw new Error('blob');
      lastPdfBlob = blob;
      lastPdfName = pdfFilename();
      if (opts.saveOnly) {
        var saved = downloadPdfBlob(blob, lastPdfName);
        finishThermalBusy();
        if (saved) {
          setTip('PDF saved. Open it to print or share.', false);
          if (currentCaps().fileShare) {
            sharePdfBlob(blob, lastPdfName).catch(function () { /* user cancelled */ });
          }
        } else {
          setTip('Could not save the PDF. Try System print.', true);
        }
        return null;
      }
      var caps = currentCaps();
      if (caps.blobIframePrint) {
        return printBlobInIframe(blob).then(function () {
          finishThermalBusy();
          setTip('Print dialog opened. If nothing appeared, tap Save PDF.', false);
        }).catch(function () {
          // iOS / blocked iframe / popup policy → download (+ share) instead of silent fail.
          var ok = downloadPdfBlob(blob, lastPdfName);
          finishThermalBusy();
          if (ok) {
            setTip('Could not open the print dialog here. PDF saved — open it to print, or tap System print.', true);
            if (caps.fileShare) {
              sharePdfBlob(blob, lastPdfName).catch(function () {});
            }
          } else {
            openHtmlPrint();
            setTip('Print dialog may be blocked. Tap System print or Save PDF.', true);
          }
        });
      }
      // iOS: skip broken blob iframe; save/share immediately.
      var downloaded = downloadPdfBlob(blob, lastPdfName);
      finishThermalBusy();
      if (downloaded) {
        setTip('PDF ready. On iPhone/iPad open the file and use Share → Print (AirPrint), or tap System print on this page.', false);
        if (caps.fileShare) {
          sharePdfBlob(blob, lastPdfName).catch(function () {});
        }
      } else {
        openHtmlPrint();
        setTip('Tap Print in the system dialog, or try Save PDF.', false);
      }
      return null;
    }).catch(function (err) {
      finishThermalBusy();
      ensureTipEl();
      var reason = String((err && err.message) || err || '');
      setTip(
        reason === 'missing' || reason === 'load'
          ? 'Could not load the PDF helper. Tap System print instead.'
          : 'Could not prepare the PDF. Tap System print instead.',
        true
      );
      // Last resort — may still work for 80mm-like HTML layouts.
      try {
        openHtmlPrint();
      } catch (e) {
        setTip('Print is not available in this browser. Use Save PDF if shown, or open the desk in Chrome.', true);
      }
    });
  }

  function savePdfNow() {
    if (lastPdfBlob) {
      if (downloadPdfBlob(lastPdfBlob, lastPdfName || pdfFilename())) {
        setTip('PDF saved. Open it to print or share.', false);
        return;
      }
    }
    if (useThermalPdfPrint() || document.querySelector('.invoice-sheet.sheet-thermal')) {
      printThermalPdf({ saveOnly: true });
      return;
    }
    // Non-thermal: system dialog is the Save as PDF path on desktop.
    openHtmlPrint();
    setTip('In the print dialog choose Save as PDF / Print to PDF.', false);
  }

  function openHtmlPrint() {
    clearFit();
    scrubLocation();
    stripPrintUrls(document);
    markPages(document);
    setThermalPageSize(document);
    window.focus();
    try {
      window.print();
    } catch (e) {
      ensureTipEl();
      setTip('Could not open the print dialog. Tap Save PDF if available.', true);
    }
  }

  /**
   * System dialog / PDF path (Save as PDF, AirPrint, CUPS).
   * Skips Bluetooth on purpose — used by the System print button.
   */
  function openSystemPrint() {
    var caps = currentCaps();
    // iOS Safari: blob PDF iframes fail; HTML → AirPrint is the real system dialog.
    if (caps.ios) {
      openHtmlPrint();
      return;
    }
    if (useThermalPdfPrint()) {
      printThermalPdf();
      return;
    }
    openHtmlPrint();
  }

  /**
   * Primary Print: Bluetooth ESC/POS when Web Bluetooth is available on a
   * thermal sheet; otherwise the existing system/PDF path (with device fallbacks).
   */
  function openPrint() {
    var caps = currentCaps();
    var opts = printOpts();
    var api = capsApi();
    var primary = api ? api.choosePrimaryPath(caps, opts) : (
      opts.thermal && btSupported() ? 'bluetooth'
        : (opts.thermal58 ? 'thermal-pdf' : 'html-print')
    );
    if (primary === 'bluetooth') {
      printBluetooth(false);
      return;
    }
    if (primary === 'thermal-pdf' || primary === 'pdf-download' || primary === 'pdf-share') {
      printThermalPdf({ saveOnly: primary === 'pdf-download' || (primary === 'pdf-share' && !caps.blobIframePrint && caps.ios) });
      return;
    }
    if (primary === 'html-print') {
      openHtmlPrint();
      return;
    }
    ensureTipEl();
    setTip('This browser cannot print directly. Tap Save PDF, then open the file to print.', true);
    savePdfNow();
  }

  window.addEventListener('beforeprint', function () {
    if (useThermalPdfPrint() && thermalPdfBusy) return;
    if (btBusy) return;
    clearFit();
    scrubLocation();
    stripPrintUrls(document);
    setThermalPageSize(document);
  });
  window.addEventListener('afterprint', function () {
    restoreLocation();
    applyScreenFit();
    window.setTimeout(applyScreenFit, 50);
  });

  function goBack(btn) {
    var href = (btn && (btn.getAttribute('data-href') || btn.getAttribute('data-print-href'))) || '';
    if (href) {
      window.location.assign(href);
      return;
    }
    if (window.history.length > 1) {
      window.history.back();
    }
  }
  function whenPrintReady(fn) {
    waitImages(document, function () {
      var go = function () {
        applyScreenFit();
        markPages(document);
        setThermalPageSize(document);
        fn();
      };
      if (document.fonts && document.fonts.ready && typeof document.fonts.ready.then === 'function') {
        document.fonts.ready.then(go).catch(go);
      } else {
        go();
      }
    });
  }
  function autoOpenPrint() {
    var caps = currentCaps();
    var opts = printOpts();
    var api = capsApi();
    var allow = api ? api.shouldAutoOpen(caps, opts) : (!isIos() && !(opts.thermal && btSupported()) && !opts.thermal58);
    refreshBtChrome();
    if (!allow) {
      ensureTipEl();
      setPrimaryBusy(false);
      // Thermal tips come from refreshBtChrome; A4/iOS/Firefox need a nudge to tap.
      if (!opts.thermal && (caps.ios || caps.firefox)) {
        setTip('Tap Print when you are ready. If the dialog does not open, use Share / Save as PDF from the system sheet.', false);
      }
      return;
    }
    var delay = 60;
    window.setTimeout(function () {
      openSystemPrint();
    }, delay);
  }
  function boot() {
    applyScreenFit();
    window.setTimeout(applyScreenFit, 80);
    window.setTimeout(applyScreenFit, 300);
    refreshBtChrome();
    document.addEventListener('click', function (e) {
      var back = e.target && e.target.closest ? e.target.closest('[data-print-back]') : null;
      if (back) {
        e.preventDefault();
        goBack(back);
        return;
      }
      var change = e.target && e.target.closest ? e.target.closest('[data-print-bt-change]') : null;
      if (change) {
        e.preventDefault();
        printBluetooth(true);
        return;
      }
      var save = e.target && e.target.closest ? e.target.closest('[data-print-save]') : null;
      if (save) {
        e.preventDefault();
        savePdfNow();
        return;
      }
      var sys = e.target && e.target.closest ? e.target.closest('[data-print-system]') : null;
      if (sys) {
        e.preventDefault();
        openSystemPrint();
        return;
      }
      var t = e.target && e.target.closest ? e.target.closest('[data-print-pdf]') : null;
      if (!t) return;
      e.preventDefault();
      openPrint();
    });
    // Show the on-screen preview, then open print when appropriate.
    document.documentElement.classList.add('print-preview');
    whenPrintReady(autoOpenPrint);
  }

  window.VellisysPrint = {
    openPrint: openPrint,
    openSystemPrint: openSystemPrint,
    savePdf: savePdfNow,
    capabilities: currentCaps,
    refresh: refreshBtChrome
  };

  if (document.readyState === 'complete') {
    boot();
  } else {
    window.addEventListener('load', boot);
  }
})();
