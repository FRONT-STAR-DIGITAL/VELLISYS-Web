/**
 * Web Bluetooth → ESC/POS for pocket thermal printers (MPT-II, GOOJPRT, Zjiang, …).
 * Phone Chrome/Android primary; also desktop Chrome/Edge. No npm deps.
 */
(function (global) {
  'use strict';

  var STORAGE_ID = 'vellisys-bt-printer-id';
  var STORAGE_NAME = 'vellisys-bt-printer-name';

  /** Known BLE printer services + write characteristics (tried in order). */
  var PRINTER_SERVICES = [
    { service: '000018f0-0000-1000-8000-00805f9b34fb', characteristic: '00002af1-0000-1000-8000-00805f9b34fb' },
    { service: '49535343-fe7d-4ae5-8fa9-9fafd205e455', characteristic: '49535343-8841-43f4-a8d4-ecbe34729bb3' },
    { service: '0000ff00-0000-1000-8000-00805f9b34fb', characteristic: '0000ff02-0000-1000-8000-00805f9b34fb' },
    { service: '0000ffe0-0000-1000-8000-00805f9b34fb', characteristic: '0000ffe1-0000-1000-8000-00805f9b34fb' },
    { service: '0000ae30-0000-1000-8000-00805f9b34fb' },
    { service: 'e7810a71-73ae-499d-8c15-faa9aef0c3f2' },
    { service: '6e400001-b5a3-f393-e0a9-e50e24dcca9e' }
  ];

  var NAME_PREFIXES = ['MPT', 'MTP', 'POS', 'Printer', 'BT', 'GOOJPRT', 'ZJ', 'RPP', 'InnerPrinter', 'BlueTooth'];

  var session = {
    device: null,
    characteristic: null,
    label: ''
  };
  /** Bumped to invalidate late gatt.connect() results after a timeout/abort. */
  var connectGen = 0;
  /** Device currently mid-connect (may not be on session yet). */
  var inflightDevice = null;

  function supported() {
    return !!(global.navigator && global.navigator.bluetooth && typeof global.navigator.bluetooth.requestDevice === 'function');
  }

  function rememberedId() {
    try { return localStorage.getItem(STORAGE_ID) || ''; } catch (e) { return ''; }
  }

  function rememberedName() {
    try { return localStorage.getItem(STORAGE_NAME) || ''; } catch (e) { return ''; }
  }

  function remember(device) {
    if (!device) return;
    try {
      if (device.id) localStorage.setItem(STORAGE_ID, device.id);
      // MPT clones often advertise no name — still store a stable label so the
      // print bar can show Change printer / Print · … after reconnect by id.
      var label = (device.name && String(device.name).trim())
        || rememberedName()
        || 'Bluetooth printer';
      localStorage.setItem(STORAGE_NAME, label);
    } catch (e) {}
  }

  function hasRememberedPrinter() {
    return !!rememberedId();
  }

  function forget() {
    try {
      localStorage.removeItem(STORAGE_ID);
      localStorage.removeItem(STORAGE_NAME);
    } catch (e) {}
    disconnect();
  }

  function forceDisconnectDevice(device) {
    if (!device || !device.gatt) return;
    try {
      device.gatt.disconnect();
    } catch (e) {}
  }

  /**
   * Cancel an in-flight silent reconnect. GATT connect keeps running after a
   * Promise timeout unless we disconnect the device that was connecting
   * (session.device is only set after bind finishes).
   */
  function abortInflightConnect() {
    var device = inflightDevice;
    if (!device) return false;
    inflightDevice = null;
    connectGen += 1;
    forceDisconnectDevice(device);
    if (session.device === device) {
      session.device = null;
      session.characteristic = null;
      session.label = '';
    }
    return true;
  }

  function disconnect() {
    abortInflightConnect();
    forceDisconnectDevice(session.device);
    session.device = null;
    session.characteristic = null;
    session.label = '';
  }

  function isConnected() {
    return !!(session.device && session.device.gatt && session.device.gatt.connected && session.characteristic);
  }

  function connectedLabel() {
    return session.label || rememberedName() || 'Bluetooth printer';
  }

  function serviceUuids() {
    return PRINTER_SERVICES.map(function (s) { return s.service; });
  }

  function friendlyError(err) {
    if (!err) return 'Could not print.';
    var name = String(err.name || '');
    var msg = String(err.message || err);
    if (name === 'NotFoundError' || /cancelled|canceled|chooser/i.test(msg)) {
      return 'No printer chosen. Tap Print again and pick your Bluetooth printer.';
    }
    // SecurityError is also thrown when user-activation expired (chooser blocked),
    // not only on insecure origins — do not always blame HTTPS.
    if (name === 'SecurityError' && /secure|https|insecure/i.test(msg)) {
      return 'Bluetooth print needs HTTPS (or localhost). Open the live desk site.';
    }
    if (name === 'SecurityError' || /user.?activation|gesture|must be handling/i.test(msg)) {
      return 'Could not open the printer list. Tap Print again and pick your Bluetooth printer.';
    }
    if (name === 'NetworkError' || /gatt|disconnect|connect|reconnect-timeout/i.test(msg)) {
      return 'Lost the printer. Turn it on, stay close, then tap Print again.';
    }
    if (/writable|characteristic/i.test(msg)) {
      return 'Connected, but this device is not a receipt printer we recognise. Try another Bluetooth printer.';
    }
    if (/bluetooth/i.test(msg) && /not available|unsupported/i.test(msg)) {
      return 'This browser cannot talk Bluetooth. Use Chrome on Android (or Chrome/Edge on desktop).';
    }
    return msg.length > 140 ? msg.slice(0, 140) + '…' : msg;
  }

  async function findWritableCharacteristic(server) {
    var i;
    var entry;
    var service;
    var ch;
    var list;
    var w;
    for (i = 0; i < PRINTER_SERVICES.length; i++) {
      entry = PRINTER_SERVICES[i];
      if (!entry.characteristic) continue;
      try {
        service = await server.getPrimaryService(entry.service);
        ch = await service.getCharacteristic(entry.characteristic);
        if (ch) return ch;
      } catch (e) { /* try next */ }
    }
    try {
      list = await server.getPrimaryServices();
    } catch (e2) {
      list = [];
    }
    for (i = 0; i < list.length; i++) {
      try {
        var chars = await list[i].getCharacteristics();
        w = chars.find(function (c) {
          return c.properties.write || c.properties.writeWithoutResponse;
        });
        if (w) return w;
      } catch (e3) { /* continue */ }
    }
    throw new Error('No writable printer characteristic was found on this device.');
  }

  async function bindDevice(device) {
    if (!device || !device.gatt) {
      throw new Error('The selected device does not support Bluetooth printing.');
    }
    var gen = connectGen;
    inflightDevice = device;
    try {
      var server = device.gatt.connected ? device.gatt : await device.gatt.connect();
      if (gen !== connectGen) {
        forceDisconnectDevice(device);
        throw new Error('reconnect-timeout');
      }
      var characteristic = await findWritableCharacteristic(server);
      if (gen !== connectGen) {
        forceDisconnectDevice(device);
        throw new Error('reconnect-timeout');
      }
      session.device = device;
      session.characteristic = characteristic;
      session.label = device.name || rememberedName() || 'Bluetooth printer';
      remember(device);
      device.addEventListener('gattserverdisconnected', function onDisc() {
        if (session.device === device) {
          session.characteristic = null;
        }
      });
      return session;
    } finally {
      if (inflightDevice === device) inflightDevice = null;
    }
  }

  async function reconnectRemembered() {
    if (!supported() || !navigator.bluetooth.getDevices) return null;
    var id = rememberedId();
    if (!id) return null;
    var devices = await navigator.bluetooth.getDevices();
    var match = devices.find(function (d) { return d.id === id; });
    if (!match) return null;
    await bindDevice(match);
    return session;
  }

  async function requestAndConnect() {
    if (!supported()) {
      throw new Error('Web Bluetooth is not available on this browser.');
    }
    var optionalServices = serviceUuids();
    var filters = [];
    var i;
    for (i = 0; i < NAME_PREFIXES.length; i++) {
      filters.push({ namePrefix: NAME_PREFIXES[i] });
    }
    // Many MPT clones advertise no useful name/service — acceptAll is the reliable phone path.
    var device;
    try {
      device = await navigator.bluetooth.requestDevice({
        acceptAllDevices: true,
        optionalServices: optionalServices
      });
    } catch (err) {
      // If acceptAll fails oddly, try filtered chooser once.
      if (err && err.name === 'NotFoundError') throw err;
      device = await navigator.bluetooth.requestDevice({
        filters: filters,
        optionalServices: optionalServices
      });
    }
    await bindDevice(device);
    return session;
  }

  function sleep(ms) {
    return new Promise(function (resolve) { setTimeout(resolve, ms); });
  }

  function withTimeout(promise, ms, label) {
    var settled = false;
    return new Promise(function (resolve, reject) {
      var timer = setTimeout(function () {
        if (settled) return;
        settled = true;
        // Abort the underlying gatt.connect so it cannot freeze the chooser
        // or overwrite a printer the user picks next.
        abortInflightConnect();
        reject(new Error(label || 'reconnect-timeout'));
      }, ms);
      promise.then(function (value) {
        if (settled) return;
        settled = true;
        clearTimeout(timer);
        resolve(value);
      }, function (err) {
        if (settled) return;
        settled = true;
        clearTimeout(timer);
        reject(err);
      });
    });
  }

  /**
   * Prefer a fast silent reconnect, but never let a dead/out-of-range GATT
   * attempt burn the user-activation window — fall back to the chooser.
   */
  async function ensureConnected(forceChooser) {
    if (!forceChooser && isConnected()) return session;
    if (!forceChooser && rememberedId()) {
      try {
        var again = await withTimeout(reconnectRemembered(), 2500, 'reconnect-timeout');
        if (again && isConnected()) return again;
      } catch (e) {
        // Reconnect may have finished in the same tick as the timeout.
        if (isConnected()) return session;
        abortInflightConnect();
        session.device = null;
        session.characteristic = null;
        session.label = '';
      }
    }
    return requestAndConnect();
  }

  /**
   * Rebind the already-chosen device (no chooser). Used after canvas capture.
   * Always timed — a hung gatt.connect must not leave Print stuck on Printing….
   */
  async function ensureGattReady() {
    if (isConnected()) return session;
    var device = session.device;
    if (device && device.gatt) {
      try {
        await withTimeout(bindDevice(device), 4000, 'reconnect-timeout');
        if (isConnected()) return session;
      } catch (e) {
        if (isConnected()) return session;
        abortInflightConnect();
        // Drop the stale session handle so getDevices fallback can run cleanly.
        if (session.device === device) {
          session.device = null;
          session.characteristic = null;
        }
      }
    }
    if (rememberedId()) {
      try {
        var again = await withTimeout(reconnectRemembered(), 4000, 'reconnect-timeout');
        if (again && isConnected()) return again;
      } catch (e2) {
        if (isConnected()) return session;
        abortInflightConnect();
      }
    }
    throw new Error('Lost the printer connection before sending. Tap Print again.');
  }

  async function writeChunks(bytes, onProgress) {
    var ch = session.characteristic;
    if (!ch) throw new Error('Printer not connected.');
    var withoutResponse = ch.properties.writeWithoutResponse && !ch.properties.write;
    var chunkSize = 182;
    var total = bytes.length;
    var sent = 0;
    var i;
    for (i = 0; i < total; i += chunkSize) {
      var slice = bytes.subarray(i, Math.min(i + chunkSize, total));
      if (withoutResponse) {
        await ch.writeValueWithoutResponse(slice);
        await sleep(12);
      } else {
        await ch.writeValueWithResponse(slice);
        await sleep(8);
      }
      sent += slice.length;
      if (typeof onProgress === 'function') onProgress(sent, total);
    }
    await sleep(200);
  }

  /** Scale canvas to printer dots, threshold to 1-bit MSB-first rows. */
  function canvasToBitmap(source, targetWidthDots) {
    var w = Math.max(8, Math.floor(targetWidthDots / 8) * 8);
    var scale = w / source.width;
    var h = Math.max(1, Math.round(source.height * scale));
    var c = document.createElement('canvas');
    c.width = w;
    c.height = h;
    var ctx = c.getContext('2d');
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, w, h);
    ctx.imageSmoothingEnabled = false;
    ctx.drawImage(source, 0, 0, w, h);
    var img = ctx.getImageData(0, 0, w, h);
    var data = img.data;
    var bytesPerRow = w / 8;
    var out = new Uint8Array(bytesPerRow * h);
    var y;
    var x;
    for (y = 0; y < h; y++) {
      for (x = 0; x < w; x++) {
        var idx = (y * w + x) * 4;
        var r = data[idx];
        var g = data[idx + 1];
        var b = data[idx + 2];
        var a = data[idx + 3];
        var lum = (0.299 * r + 0.587 * g + 0.114 * b);
        // Transparent → white; dark pixels print (bit=1).
        var black = a > 32 && lum < 180;
        if (black) {
          out[y * bytesPerRow + (x >> 3)] |= 0x80 >> (x & 7);
        }
      }
    }
    return { width: w, height: h, bytesPerRow: bytesPerRow, data: out };
  }

  function encodeBitmap(bitmap) {
    var parts = [];
    var ESC = 0x1b;
    var GS = 0x1d;
    // ESC @ init
    parts.push(new Uint8Array([ESC, 0x40]));
    // ESC 7 heating — darker on PT-210 / MPT class
    parts.push(new Uint8Array([ESC, 0x37, 7, 80, 2]));
    var strip = 24;
    var top;
    for (top = 0; top < bitmap.height; top += strip) {
      var rows = Math.min(strip, bitmap.height - top);
      var block = new Uint8Array(8 + bitmap.bytesPerRow * rows);
      block[0] = GS;
      block[1] = 0x76;
      block[2] = 0x30;
      block[3] = 0x00;
      block[4] = bitmap.bytesPerRow & 0xff;
      block[5] = (bitmap.bytesPerRow >> 8) & 0xff;
      block[6] = rows & 0xff;
      block[7] = (rows >> 8) & 0xff;
      block.set(
        bitmap.data.subarray(top * bitmap.bytesPerRow, (top + rows) * bitmap.bytesPerRow),
        8
      );
      parts.push(block);
    }
    // Feed for tear bar
    parts.push(new Uint8Array([ESC, 0x64, 4]));
    var total = 0;
    parts.forEach(function (p) { total += p.length; });
    var out = new Uint8Array(total);
    var off = 0;
    parts.forEach(function (p) {
      out.set(p, off);
      off += p.length;
    });
    return out;
  }

  function loadHtml2Pdf() {
    if (typeof global.html2pdf === 'function') {
      return Promise.resolve(global.html2pdf);
    }
    var host = document.querySelector('script[data-html2pdf]');
    var src = (host && host.getAttribute('data-html2pdf')) || '';
    if (!src) {
      return Promise.reject(new Error('Missing print library.'));
    }
    return new Promise(function (resolve, reject) {
      var s = document.createElement('script');
      s.src = src;
      s.async = true;
      s.onload = function () {
        if (typeof global.html2pdf === 'function') resolve(global.html2pdf);
        else reject(new Error('Could not load canvas printer.'));
      };
      s.onerror = function () { reject(new Error('Could not load canvas printer.')); };
      document.head.appendChild(s);
    });
  }

  async function renderSheetCanvas(sheet) {
    var html2pdf = await loadHtml2Pdf();
    var widthMm = 58;
    try {
      var raw = (document.body && document.body.getAttribute('data-thermal-mm'))
        || sheet.getAttribute('data-thermal-mm')
        || '';
      if (parseInt(raw, 10) === 80) widthMm = 80;
    } catch (e) {}
    // Vendor bundle only exposes html2pdf (html2canvas is internal). Capture via toCanvas().
    var canvas = await html2pdf().set({
      margin: 0,
      image: { type: 'jpeg', quality: 0.98 },
      html2canvas: {
        scale: 2,
        useCORS: true,
        allowTaint: true,
        backgroundColor: '#ffffff',
        logging: false,
        imageTimeout: 4000,
        scrollX: 0,
        scrollY: 0
      },
      pagebreak: { mode: ['avoid-all'] }
    }).from(sheet).toCanvas().get('canvas');
    if (!canvas) throw new Error('Could not capture the receipt for printing.');
    var dots = widthMm >= 80 ? 576 : 384;
    return { canvas: canvas, dots: dots, widthMm: widthMm };
  }

  /**
   * Print a thermal .invoice-sheet element to a Bluetooth ESC/POS printer.
   * Must run from a user gesture (button click) on first pairing.
   * Connect while the gesture is fresh, capture the slip (may drop idle BLE),
   * then rebind the same device before writing ESC/POS.
   */
  async function printSheet(sheet, options) {
    options = options || {};
    if (!sheet) throw new Error('No receipt to print.');
    if (!supported()) {
      throw new Error('Web Bluetooth is not available on this browser.');
    }
    await ensureConnected(!!options.forceChooser);
    var rendered = await renderSheetCanvas(sheet);
    var bitmap = canvasToBitmap(rendered.canvas, rendered.dots);
    var bytes = encodeBitmap(bitmap);
    await ensureGattReady();
    await writeChunks(bytes, options.onProgress);
    return { ok: true, label: connectedLabel(), widthMm: rendered.widthMm };
  }

  global.VellisysThermalBluetooth = {
    supported: supported,
    printSheet: printSheet,
    ensureConnected: ensureConnected,
    reconnectRemembered: reconnectRemembered,
    isConnected: isConnected,
    connectedLabel: connectedLabel,
    rememberedName: rememberedName,
    rememberedId: rememberedId,
    hasRememberedPrinter: hasRememberedPrinter,
    forget: forget,
    disconnect: disconnect,
    friendlyError: friendlyError
  };
})(typeof window !== 'undefined' ? window : this);
