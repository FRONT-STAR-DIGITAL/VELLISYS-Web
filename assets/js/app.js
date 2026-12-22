try {
  document.cookie = 'vellisys_tz=' + encodeURIComponent(Intl.DateTimeFormat().resolvedOptions().timeZone || '') + ';path=/;max-age=31536000;samesite=lax';
} catch (e0) {}

(function pinTabbarBoot() {
  function run() {
    if (typeof pinAppTabbar === 'function') pinAppTabbar();
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', run);
  } else {
    run();
  }
  window.addEventListener('load', run);
})();

window.vellisysChartMoney = function (currency) {
  currency = currency || '';
  return function (v) {
    var n = Number(v);
    if (!isFinite(n)) return '';
    var sign = n < 0 ? '-' : '';
    var a = Math.abs(n);
    var unit = '';
    var x = a;
    if (a >= 1e12) { x = a / 1e12; unit = 'T'; }
    else if (a >= 1e9) { x = a / 1e9; unit = 'B'; }
    else if (a >= 1e6) { x = a / 1e6; unit = 'M'; }
    var num;
    if (unit) {
      if (x >= 100) num = String(Math.round(x));
      else num = (Math.round(x * 10) / 10).toFixed(1).replace(/\.0$/, '');
    } else {
      num = Math.round(a).toLocaleString('en-US');
    }
    return (currency ? currency + ' ' : '') + sign + num + unit;
  };
};

/** Hover tooltips that always show the numeric value (and % for pie/doughnut). Optional fmt(n) for money. */
window.vellisysChartTooltip = function (fmt) {
  return {
    enabled: true,
    displayColors: true,
    callbacks: {
      label: function (ctx) {
        var type = (ctx.chart && ctx.chart.config && ctx.chart.config.type) || '';
        var label = ctx.dataset.label || ctx.label || '';
        var v;
        if (typeof ctx.raw === 'number') {
          v = ctx.raw;
        } else {
          var parsed = ctx.parsed;
          if (parsed && typeof parsed === 'object') {
            var opts = (ctx.chart && ctx.chart.options) || {};
            var horizontal = opts.indexAxis === 'y';
            if (horizontal && parsed.x != null) v = parsed.x;
            else if (!horizontal && parsed.y != null) v = parsed.y;
            else if (parsed.y != null) v = parsed.y;
            else if (parsed.x != null) v = parsed.x;
            else if (parsed.r != null) v = parsed.r;
            else v = 0;
          } else {
            v = parsed;
          }
        }
        v = Number(v);
        if (!isFinite(v)) v = 0;
        var shown = typeof fmt === 'function' ? fmt(v) : (Math.round(v * 10) / 10).toLocaleString('en-US');
        if (type === 'doughnut' || type === 'pie') {
          var data = ctx.dataset.data || [];
          var total = 0;
          for (var i = 0; i < data.length; i++) total += Number(data[i]) || 0;
          var pct = total > 0 ? Math.round((v / total) * 100) : 0;
          return (label ? label + ': ' : '') + shown + ' (' + pct + '%)';
        }
        return (label ? label + ': ' : '') + shown;
      }
    }
  };
};

/** Draw percentages inside pie/doughnut slices. */
window.vellisysPiePercentPlugin = {
  id: 'vellisysPiePercent',
  afterDatasetsDraw: function (chart) {
    var type = (chart.config && chart.config.type) || '';
    if (type !== 'doughnut' && type !== 'pie') return;
    var meta = chart.getDatasetMeta(0);
    if (!meta || !meta.data) return;
    var data = (chart.data.datasets[0] && chart.data.datasets[0].data) || [];
    var total = 0;
    for (var i = 0; i < data.length; i++) total += Number(data[i]) || 0;
    if (total <= 0) return;
    var ctx = chart.ctx;
    meta.data.forEach(function (el, idx) {
      var v = Number(data[idx]) || 0;
      if (v <= 0) return;
      var pct = Math.round((v / total) * 100);
      if (pct < 6) return;
      var pos = el.tooltipPosition();
      ctx.save();
      ctx.fillStyle = '#ffffff';
      ctx.font = '700 12px "DM Sans", system-ui, sans-serif';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillText(pct + '%', pos.x, pos.y);
      ctx.restore();
    });
  }
};
window.vellisysPiePercentPlugins = function () {
  return [window.vellisysPiePercentPlugin];
};

/** Stop double-clicks from posting the same form twice (network lag / impatient taps). */
(function bindSingleSubmit() {
  function isPostForm(form) {
    if (!form) return false;
    if (form.getAttribute('data-allow-resubmit') === '1') return false;
    var method = (form.getAttribute('method') || form.method || 'get').toLowerCase();
    return method === 'post';
  }
  /**
   * Capture-phase submit handlers that disable the clicked button drop its
   * name/value from the POST (HTML skips disabled controls). Forms that rely
   * on button name="action" value="…" (Load SMS → Pesapal, settings, admin)
   * then look dead. Mirror the submitter into a hidden field first.
   */
  function preserveSubmitter(form, submitter) {
    if (!form || !submitter || !submitter.name) return;
    var name = String(submitter.name);
    var value = submitter.value == null ? '' : String(submitter.value);
    var existing = form.querySelectorAll('input[data-submitter-preserve="1"]');
    for (var i = 0; i < existing.length; i++) {
      if (existing[i].name === name) existing[i].remove();
    }
    var input = document.createElement('input');
    input.type = 'hidden';
    input.name = name;
    input.value = value;
    input.setAttribute('data-submitter-preserve', '1');
    form.appendChild(input);
  }
  function resolveSubmitter(form, event) {
    if (event && event.submitter) return event.submitter;
    try {
      var ae = document.activeElement;
      if (ae && ae.form === form) {
        var type = (ae.getAttribute('type') || ae.type || '').toLowerCase();
        if (ae.tagName === 'BUTTON' || type === 'submit' || type === 'image') return ae;
      }
    } catch (err) {}
    if (form && form._vellisysLastSubmitter && form._vellisysLastSubmitter.form === form) {
      return form._vellisysLastSubmitter;
    }
    // Implicit submit (Enter in an input) uses the first submit control.
    return form ? form.querySelector('button[type="submit"], input[type="submit"], button:not([type])') : null;
  }
  function lockForm(form, submitter) {
    if (!isPostForm(form)) return false;
    if (form.dataset.submitting === '1') return true;
    preserveSubmitter(form, submitter || resolveSubmitter(form, null));
    form.dataset.submitting = '1';
    var buttons = form.querySelectorAll('button[type="submit"], input[type="submit"]');
    for (var i = 0; i < buttons.length; i++) {
      buttons[i].disabled = true;
      buttons[i].setAttribute('aria-busy', 'true');
    }
    return false;
  }
  function unlockForm(form) {
    if (!form) return;
    form.dataset.submitting = '';
    form.dataset.uploadProgress = '';
    var buttons = form.querySelectorAll('button[type="submit"], input[type="submit"]');
    for (var i = 0; i < buttons.length; i++) {
      buttons[i].disabled = false;
      buttons[i].removeAttribute('aria-busy');
    }
    var preserved = form.querySelectorAll('input[data-submitter-preserve="1"]');
    for (var j = 0; j < preserved.length; j++) {
      preserved[j].remove();
    }
  }
  function formHasFiles(form) {
    var inputs = form.querySelectorAll('input[type="file"]');
    for (var i = 0; i < inputs.length; i++) {
      if (inputs[i].files && inputs[i].files.length) return true;
    }
    return false;
  }
  function ensureUploadBar() {
    var bar = document.getElementById('vellisys-upload-progress');
    if (bar) return bar;
    bar = document.createElement('div');
    bar.id = 'vellisys-upload-progress';
    bar.className = 'upload-progress';
    bar.hidden = true;
    bar.setAttribute('role', 'status');
    bar.setAttribute('aria-live', 'polite');
    bar.innerHTML =
      '<div class="upload-progress-card">' +
        '<div class="upload-progress-meta">' +
          '<strong class="upload-progress-label">Uploading…</strong>' +
          '<span class="upload-progress-pct">0%</span>' +
        '</div>' +
        '<div class="upload-progress-track" aria-hidden="true">' +
          '<span class="upload-progress-fill"></span>' +
        '</div>' +
      '</div>';
    document.body.appendChild(bar);
    return bar;
  }
  function setUploadProgress(pct, label, indeterminate) {
    var bar = ensureUploadBar();
    var fill = bar.querySelector('.upload-progress-fill');
    var pctEl = bar.querySelector('.upload-progress-pct');
    var labelEl = bar.querySelector('.upload-progress-label');
    bar.hidden = false;
    bar.classList.add('is-on');
    document.body.classList.add('has-upload-progress');
    if (labelEl) labelEl.textContent = label || 'Uploading…';
    if (indeterminate || pct == null || !isFinite(pct)) {
      bar.classList.add('is-indeterminate');
      if (fill) fill.style.width = '40%';
      if (pctEl) pctEl.textContent = '';
      return;
    }
    bar.classList.remove('is-indeterminate');
    var n = Math.max(0, Math.min(100, Math.round(pct)));
    if (fill) fill.style.width = n + '%';
    if (pctEl) pctEl.textContent = n + '%';
  }
  function hideUploadProgress() {
    var bar = document.getElementById('vellisys-upload-progress');
    if (!bar) return;
    bar.hidden = true;
    bar.classList.remove('is-on', 'is-indeterminate');
    document.body.classList.remove('has-upload-progress');
  }
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!(form instanceof HTMLFormElement)) return;
    var submitter = resolveSubmitter(form, e);
    if (form.getAttribute('data-no-upload-progress') === '1') {
      if (lockForm(form, submitter)) {
        e.preventDefault();
        e.stopPropagation();
      }
      return;
    }
    if (formHasFiles(form)) {
      if (form.dataset.submitting === '1' && form.dataset.uploadProgress === '1') {
        e.preventDefault();
        e.stopPropagation();
        return;
      }
      if (form.dataset.submitting === '1') {
        e.preventDefault();
        e.stopPropagation();
        return;
      }
      e.preventDefault();
      e.stopPropagation();
      lockForm(form, submitter);
      form.dataset.uploadProgress = '1';
      var action = form.getAttribute('action') || window.location.href;
      var method = (form.getAttribute('method') || 'post').toUpperCase();
      var xhr = new XMLHttpRequest();
      xhr.open(method, action, true);
      xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
      xhr.upload.onprogress = function (ev) {
        if (ev.lengthComputable && ev.total > 0) {
          setUploadProgress((ev.loaded / ev.total) * 100, 'Uploading…', false);
        } else {
          setUploadProgress(null, 'Uploading…', true);
        }
      };
      xhr.upload.onload = function () {
        setUploadProgress(100, 'Processing…', false);
      };
      xhr.onerror = function () {
        hideUploadProgress();
        unlockForm(form);
        window.alert('Upload failed. Check your connection and try again.');
      };
      xhr.onload = function () {
        hideUploadProgress();
        if (xhr.status >= 200 && xhr.status < 400) {
          var finalUrl = xhr.responseURL || '';
          if (finalUrl && finalUrl.split('#')[0] !== window.location.href.split('#')[0]) {
            window.location.href = finalUrl;
            return;
          }
          if (xhr.responseText) {
            document.open();
            document.write(xhr.responseText);
            document.close();
            return;
          }
          window.location.reload();
          return;
        }
        unlockForm(form);
        window.alert('Upload could not finish (' + xhr.status + '). Try again.');
      };
      setUploadProgress(0, 'Uploading…', false);
      try {
        xhr.send(new FormData(form));
      } catch (err) {
        hideUploadProgress();
        unlockForm(form);
        window.alert('Upload could not start. Try again.');
      }
      return;
    }
    if (lockForm(form, submitter)) {
      e.preventDefault();
      e.stopPropagation();
    }
  }, true);
  document.addEventListener('click', function (e) {
    var btn = e.target && e.target.closest ? e.target.closest('button[type="submit"], input[type="submit"], button:not([type])') : null;
    if (!btn || btn.disabled) return;
    var form = btn.form || (btn.closest ? btn.closest('form') : null);
    if (!form || !isPostForm(form)) return;
    form._vellisysLastSubmitter = btn;
    if (form.dataset.submitting === '1') {
      e.preventDefault();
      e.stopPropagation();
    }
  }, true);
})();

function eventEl(e) {
  var el = e && e.target;
  if (el && el.nodeType === 3) el = el.parentElement;
  return el && el.nodeType === 1 ? el : null;
}
function closestEl(e, sel) {
  var el = eventEl(e);
  return el && el.closest ? el.closest(sel) : null;
}
function navScrim() {
  return document.querySelector('[data-nav-scrim]');
}
/** Soft keyboard (not browser chrome) has taken a large bite of the viewport. */
function appTabbarKeyboardOpen() {
  var vv = window.visualViewport;
  if (!vv) return false;
  var layoutH = window.innerHeight || document.documentElement.clientHeight || 0;
  var gap = Math.max(0, layoutH - vv.height - vv.offsetTop);
  return gap > 140;
}

/**
 * Place the host at the bottom of the VISUAL viewport.
 * iOS often leaves position:fixed;bottom:0 stuck mid-screen after chrome
 * show/hide or rubber-band scroll - syncing top to visualViewport fixes that.
 * When the keyboard is open, park at layout bottom:0 and hide so keys cover it.
 */
function appTabbarPlaceHost(host, bar) {
  if (!host || !bar) return;
  var barH = Math.max(48, bar.offsetHeight || 48);
  var vv = window.visualViewport;
  var keyboard = appTabbarKeyboardOpen();

  document.documentElement.classList.toggle('keyboard-open', keyboard);
  if (document.body) document.body.classList.toggle('keyboard-open', keyboard);

  host.style.setProperty('display', 'block', 'important');
  host.style.setProperty('position', 'fixed', 'important');
  host.style.setProperty('left', '0px', 'important');
  host.style.setProperty('right', '0px', 'important');
  host.style.setProperty('width', '100%', 'important');
  host.style.setProperty('max-width', '100vw', 'important');
  host.style.setProperty('margin', '0', 'important');
  host.style.setProperty('padding', '0', 'important');
  host.style.setProperty('z-index', '99999', 'important');
  host.style.setProperty('transform', 'none', 'important');
  host.style.setProperty('webkit-transform', 'none', 'important');
  host.style.setProperty('translate', 'none', 'important');
  host.style.setProperty('filter', 'none', 'important');
  host.style.setProperty('pointer-events', 'none', 'important');

  if (keyboard) {
    host.style.setProperty('top', 'auto', 'important');
    host.style.setProperty('bottom', '0px', 'important');
    host.style.setProperty('visibility', 'hidden', 'important');
    host.setAttribute('aria-hidden', 'true');
    return;
  }

  host.style.setProperty('visibility', 'visible', 'important');
  host.removeAttribute('aria-hidden');

  if (vv) {
    var top = Math.round(vv.offsetTop + vv.height - barH);
    if (top < Math.round(vv.offsetTop)) {
      top = Math.round(vv.offsetTop);
    }
    host.style.setProperty('bottom', 'auto', 'important');
    host.style.setProperty('top', top + 'px', 'important');
  } else {
    host.style.setProperty('top', 'auto', 'important');
    host.style.setProperty('bottom', '0px', 'important');
  }
}

/** True when the bar has drifted away from the visual viewport bottom. */
function appTabbarHasDrifted(host) {
  if (!host || document.documentElement.classList.contains('keyboard-open')) {
    return false;
  }
  var rect = host.getBoundingClientRect();
  if (!rect || rect.height < 1) return false;
  var vv = window.visualViewport;
  var viewBottom = vv ? vv.height : (window.innerHeight || 0);
  // getBoundingClientRect is visual-viewport-relative in modern mobile browsers.
  return Math.abs(rect.bottom - viewBottom) > 10;
}

/** Pin bottom tab bars to the screen bottom on every portal (admin, desk, sales). */
function pinAppTabbar() {
  var bar = document.querySelector('nav.app-tabbar');
  if (!bar || !document.body) return;
  var host = document.getElementById('app-tabbar-host');
  if (!host) {
    host = document.createElement('div');
    host.id = 'app-tabbar-host';
    host.setAttribute('data-app-tabbar-host', '');
    document.body.appendChild(host);
  }
  if (window.matchMedia && window.matchMedia('(min-width: 1025px)').matches) {
    host.style.display = 'none';
    document.documentElement.classList.remove('keyboard-open');
    document.body.classList.remove('keyboard-open');
    bar.style.removeProperty('position');
    bar.style.removeProperty('left');
    bar.style.removeProperty('right');
    bar.style.removeProperty('bottom');
    bar.style.removeProperty('top');
    bar.style.removeProperty('width');
    bar.style.removeProperty('z-index');
    bar.style.removeProperty('display');
    bar.style.removeProperty('transform');
    return;
  }
  // Fixed host on <body> so sheet/nav transforms cannot trap position:fixed.
  if (bar.parentElement !== host) host.appendChild(bar);
  if (host.parentElement !== document.body) document.body.appendChild(host);
  // Keep host as the last body child so nothing paints over the stacking context oddly.
  if (document.body.lastElementChild !== host) document.body.appendChild(host);

  bar.style.setProperty('display', 'grid', 'important');
  bar.style.setProperty('position', 'relative', 'important');
  bar.style.setProperty('left', 'auto', 'important');
  bar.style.setProperty('right', 'auto', 'important');
  bar.style.setProperty('bottom', 'auto', 'important');
  bar.style.setProperty('top', 'auto', 'important');
  bar.style.setProperty('width', '100%', 'important');
  bar.style.setProperty('max-width', '100vw', 'important');
  bar.style.setProperty('margin', '0', 'important');
  bar.style.setProperty('transform', 'none', 'important');
  bar.style.setProperty('webkit-transform', 'none', 'important');
  bar.style.setProperty('pointer-events', 'auto', 'important');

  appTabbarPlaceHost(host, bar);

  if (!document.documentElement.classList.contains('keyboard-open')) {
    document.documentElement.style.setProperty('--app-tabbar-h', Math.max(48, bar.offsetHeight || 48) + 'px');
  }

  if (!bar._tabbarPinned) {
    bar._tabbarPinned = true;
    var schedule = function () {
      if (bar._tabbarPinRaf) cancelAnimationFrame(bar._tabbarPinRaf);
      bar._tabbarPinRaf = requestAnimationFrame(function () {
        bar._tabbarPinRaf = 0;
        pinAppTabbar();
      });
    };
    window.addEventListener('resize', schedule);
    window.addEventListener('orientationchange', schedule);
    // Re-sync on scroll - required to correct iOS mid-screen drift.
    window.addEventListener('scroll', schedule, { passive: true });
    document.addEventListener('scroll', schedule, { passive: true, capture: true });
    if (window.visualViewport) {
      window.visualViewport.addEventListener('resize', schedule);
      window.visualViewport.addEventListener('scroll', schedule);
    }
    document.addEventListener('focusin', function (e) {
      var t = e && e.target;
      if (!t || !t.tagName) return;
      var tag = String(t.tagName).toLowerCase();
      if (tag === 'input' || tag === 'textarea' || tag === 'select' || t.isContentEditable) {
        setTimeout(schedule, 50);
        setTimeout(schedule, 300);
      }
    }, true);
    document.addEventListener('focusout', function () {
      setTimeout(schedule, 50);
      setTimeout(schedule, 300);
    }, true);
    // Watchdog: if the compositor leaves the bar mid-screen, snap it back.
    window.setInterval(function () {
      if (window.matchMedia && window.matchMedia('(min-width: 1025px)').matches) return;
      var h = document.getElementById('app-tabbar-host');
      if (h && appTabbarHasDrifted(h)) pinAppTabbar();
    }, 500);
  }
}
function setNavOpen(open) {
  if (typeof window.vellisysSetNav === 'function') {
    window.vellisysSetNav(open);
    return;
  }
  document.body.classList.toggle('nav-open', !!open);
  document.documentElement.classList.toggle('nav-open', !!open);
  document.querySelectorAll('[data-nav-toggle]').forEach(function (btn) {
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
  });
  var scrim = navScrim();
  if (scrim) scrim.hidden = !open;
}
function closeNav() {
  setNavOpen(false);
}

function closeTopBellIfOutside(target) {
  document.querySelectorAll('details.top-bell[open]').forEach(function (el) {
    if (target && el.contains(target)) return;
    el.removeAttribute('open');
  });
  syncBellScrim();
}

function syncBellScrim() {
  var open = !!document.querySelector('details.top-bell[open]');
  var scrim = document.querySelector('[data-bell-scrim]');
  if (scrim) scrim.hidden = !open;
  document.body.classList.toggle('bell-open', open);
}

document.addEventListener('toggle', function (e) {
  var t = e.target;
  if (t && t.matches && t.matches('details.top-bell')) {
    syncBellScrim();
  }
}, true);

document.addEventListener('pointerdown', function (e) {
  var target = eventEl(e);
  if (!target) return;
  if (closestEl(e, '[data-bell-scrim]')) {
    e.preventDefault();
    closeTopBellIfOutside(null);
    return;
  }
  // Leave the native <summary> toggle alone; only close on outside taps.
  if (closestEl(e, 'details.top-bell')) {
    return;
  }
  if (document.querySelector('details.top-bell[open]')) {
    closeTopBellIfOutside(target);
  }
}, true);

/** Share menu helpers: portal panel to <body> so table overflow never clips or shifts rows. */
function sharePopPanel(details) {
  if (!details) return null;
  if (details._sharePanel && document.documentElement.contains(details._sharePanel)) {
    return details._sharePanel;
  }
  return details.querySelector('.share-pop-panel, .share-pop-list');
}

function sharePopContains(details, target) {
  if (!details || !target) return false;
  if (details.contains(target)) return true;
  var panel = sharePopPanel(details);
  return !!(panel && panel.contains(target));
}

function placeSharePop(details) {
  if (!details || !details.open) return;
  var panel = sharePopPanel(details);
  var summary = details.querySelector('summary');
  if (!panel || !summary) return;
  details._sharePanel = panel;
  var inTable = !!(details.closest('td.row-actions, table.grid, .table-scroll'));
  if (!inTable) {
    restoreSharePopPanel(details);
    return;
  }
  details.classList.add('is-floating');
  panel.classList.add('share-pop-floating');
  // Escape overflow:hidden / overflow:auto ancestors (cards, table-scroll).
  if (panel.parentNode !== document.body) {
    panel._shareHome = details;
    document.body.appendChild(panel);
  }
  var rect = summary.getBoundingClientRect();
  var gap = 8;
  var pad = 12;
  var pw = panel.offsetWidth || Math.min(268, window.innerWidth - 24);
  var ph = panel.offsetHeight || 160;
  var left = rect.right - pw;
  if (left < pad) left = pad;
  if (left + pw > window.innerWidth - pad) left = Math.max(pad, window.innerWidth - pad - pw);
  var top = rect.bottom + gap;
  var openUp = false;
  if (top + ph > window.innerHeight - pad && rect.top - gap - ph >= pad) {
    top = rect.top - gap - ph;
    openUp = true;
  }
  panel.classList.toggle('is-above', openUp);
  panel.style.left = Math.round(left) + 'px';
  panel.style.top = Math.round(top) + 'px';
  panel.style.right = 'auto';
  var caretRight = Math.max(12, Math.min(pw - 24, rect.right - left - 16));
  panel.style.setProperty('--share-caret-right', Math.round(caretRight) + 'px');
}

function restoreSharePopPanel(details) {
  if (!details) return;
  details.classList.remove('is-floating');
  var panel = sharePopPanel(details);
  if (!panel) return;
  panel.classList.remove('share-pop-floating', 'is-above');
  panel.style.left = '';
  panel.style.top = '';
  panel.style.right = '';
  panel.style.setProperty('--share-caret-right', '');
  if (panel.parentNode === document.body) {
    details.appendChild(panel);
  }
  panel._shareHome = null;
  details._sharePanel = null;
}

function clearSharePopPlace(details) {
  restoreSharePopPanel(details);
}

function closeSharePops(except) {
  document.querySelectorAll('details.share-pop[open]').forEach(function (el) {
    if (except && el === except) return;
    el.removeAttribute('open');
    clearSharePopPlace(el);
  });
}

document.addEventListener('toggle', function (e) {
  var t = e.target;
  if (!t || !t.matches || !t.matches('details.share-pop')) return;
  if (t.open) {
    closeSharePops(t);
    // Place after open so panel has measurable size.
    requestAnimationFrame(function () {
      placeSharePop(t);
      requestAnimationFrame(function () { placeSharePop(t); });
    });
  } else {
    clearSharePopPlace(t);
  }
}, true);

window.addEventListener('resize', function () {
  document.querySelectorAll('details.share-pop[open]').forEach(placeSharePop);
});
window.addEventListener('scroll', function () {
  document.querySelectorAll('details.share-pop[open].is-floating').forEach(placeSharePop);
}, true);

document.addEventListener('click', function (e) {
  if (closestEl(e, '[data-print-pdf]')) {
    // Dedicated print page (print-sheet.js) owns this button - do not steal the gesture.
    if (document.querySelector('[data-print-bar]') || window.VellisysPrint) {
      return;
    }
    e.preventDefault();
    try {
      window.print();
    } catch (err) {
      /* silent: rare non-print pages */
    }
    return;
  }
  document.querySelectorAll('details.share-pop[open]').forEach(function (el) {
    if (!sharePopContains(el, e.target)) {
      el.removeAttribute('open');
      clearSharePopPlace(el);
    }
  });
  closeTopBellIfOutside(e.target);
  var q = closestEl(e, '[data-quick]');
  var qClose = closestEl(e, '[data-quick-close], [data-quick-scrim]');
  var panel = document.querySelector('[data-quick-panel]');
  var quickScrim = document.querySelector('[data-quick-scrim]');
  function setQuick(open) {
    if (panel) panel.hidden = !open;
    if (quickScrim) quickScrim.hidden = !open;
    document.body.classList.toggle('quick-open', !!(panel && !panel.hidden));
  }
  if (q) {
    e.preventDefault();
    var opening = !panel || panel.hidden;
    setQuick(opening);
    if (opening) {
      var calcPad = document.querySelector('[data-calc-pad]');
      if (calcPad) calcPad.hidden = true;
      document.body.classList.remove('calc-open');
    }
    return;
  }
  if (qClose) {
    e.preventDefault();
    setQuick(false);
    return;
  }
  if (panel && !panel.hidden && !panel.contains(e.target)) {
    setQuick(false);
  }

  if (closestEl(e, '[data-nav-toggle]')) {
    return;
  }
  if (closestEl(e, '[data-nav-scrim]')) {
    closeNav();
    return;
  }
  if (closestEl(e, '[data-nav] a') && window.matchMedia('(max-width: 820px)').matches) {
    closeNav();
  }
});

(function () {
  var pairs = document.querySelectorAll('[data-color-pair]');
  if (!pairs.length) return;

  var dropRow = null;
  var banner = null;
  var loupe = null;

  function clampByte(n) {
    n = parseInt(n, 10);
    if (!isFinite(n)) return 0;
    return Math.max(0, Math.min(255, n));
  }
  function hexToRgb(hex) {
    var v = String(hex || '').trim().toUpperCase();
    if (v.charAt(0) !== '#') v = '#' + v;
    if (/^#[0-9A-F]{3}$/.test(v)) {
      v = '#' + v.charAt(1) + v.charAt(1) + v.charAt(2) + v.charAt(2) + v.charAt(3) + v.charAt(3);
    }
    if (!/^#[0-9A-F]{6}$/.test(v)) return null;
    return {
      hex: v,
      r: parseInt(v.slice(1, 3), 16),
      g: parseInt(v.slice(3, 5), 16),
      b: parseInt(v.slice(5, 7), 16)
    };
  }
  function rgbToHex(r, g, b) {
    function h(n) { return clampByte(n).toString(16).toUpperCase().padStart(2, '0'); }
    return '#' + h(r) + h(g) + h(b);
  }
  function fillRgb(row, rgb) {
    var r = row.querySelector('[data-color-r]');
    var g = row.querySelector('[data-color-g]');
    var b = row.querySelector('[data-color-b]');
    if (r) r.value = String(rgb.r);
    if (g) g.value = String(rgb.g);
    if (b) b.value = String(rgb.b);
  }
  function parseCssColor(c) {
    if (!c || c === 'transparent' || c === 'none' || c === 'currentcolor') return null;
    var m = String(c).match(/rgba?\(\s*([\d.]+)[,\s/]+([\d.]+)[,\s/]+([\d.]+)(?:[,\s/]+([\d.]+%?))?\s*\)/i);
    if (!m) return null;
    var a = m[4] === undefined ? 1 : (String(m[4]).indexOf('%') >= 0 ? parseFloat(m[4]) / 100 : parseFloat(m[4]));
    if (!isFinite(a) || a < 0.08) return null;
    return hexToRgb(rgbToHex(m[1], m[2], m[3]));
  }
  function sampleBitmap(source, naturalW, naturalH, rect, clientX, clientY) {
    if (!naturalW || !naturalH || !rect.width || !rect.height) return null;
    try {
      var canvas = document.createElement('canvas');
      canvas.width = naturalW;
      canvas.height = naturalH;
      var ctx = canvas.getContext('2d', { willReadFrequently: true });
      if (!ctx) return null;
      ctx.drawImage(source, 0, 0, naturalW, naturalH);
      var x = Math.min(naturalW - 1, Math.max(0, Math.floor((clientX - rect.left) * naturalW / rect.width)));
      var y = Math.min(naturalH - 1, Math.max(0, Math.floor((clientY - rect.top) * naturalH / rect.height)));
      var p = ctx.getImageData(x, y, 1, 1).data;
      if (p[3] < 20) return null;
      return hexToRgb(rgbToHex(p[0], p[1], p[2]));
    } catch (err) {
      return null;
    }
  }
  function sampleAt(clientX, clientY) {
    var els = document.elementsFromPoint(clientX, clientY) || [];
    var i;
    for (i = 0; i < els.length; i++) {
      var el = els[i];
      if (!el || el === banner || el === loupe) continue;
      if (el.classList && (el.classList.contains('color-drop-banner') || el.classList.contains('color-loupe'))) continue;
      if (el.tagName === 'IMG') {
        var hit = sampleBitmap(el, el.naturalWidth, el.naturalHeight, el.getBoundingClientRect(), clientX, clientY);
        if (hit) return hit;
      }
      if (el.tagName === 'CANVAS') {
        try {
          var crect = el.getBoundingClientRect();
          var cx = Math.min(el.width - 1, Math.max(0, Math.floor((clientX - crect.left) * el.width / crect.width)));
          var cy = Math.min(el.height - 1, Math.max(0, Math.floor((clientY - crect.top) * el.height / crect.height)));
          var cp = el.getContext('2d').getImageData(cx, cy, 1, 1).data;
          if (cp[3] >= 20) return hexToRgb(rgbToHex(cp[0], cp[1], cp[2]));
        } catch (err2) {}
      }
      if (el.tagName === 'svg' || el.closest && el.closest('svg')) {
        var csSvg = window.getComputedStyle(el);
        var fromFill = parseCssColor(csSvg.fill) || parseCssColor(csSvg.stroke) || parseCssColor(csSvg.color);
        if (fromFill) return fromFill;
      }
    }
    for (i = 0; i < els.length; i++) {
      var node = els[i];
      if (!node || node === document.documentElement || node === document.body) continue;
      if (node === banner || node === loupe) continue;
      var cs = window.getComputedStyle(node);
      var found = parseCssColor(cs.backgroundColor) || parseCssColor(cs.borderTopColor) || parseCssColor(cs.color);
      if (found) return found;
    }
    return parseCssColor(window.getComputedStyle(document.body).backgroundColor);
  }
  function applyBrandVars() {
    var map = { primary: '--brand', accent: '--brand-2' };
    pairs.forEach(function (row) {
      var role = row.getAttribute('data-color-role') || 'primary';
      var picker = row.querySelector('[data-color-picker]');
      var hex = row.querySelector('[data-color-hex]');
      var swatch = row.querySelector('[data-color-swatch]');
      if (!picker) return;
      var parsed = hexToRgb(picker.value);
      if (!parsed) return;
      picker.value = parsed.hex;
      if (hex) hex.value = parsed.hex;
      if (swatch) swatch.style.background = parsed.hex;
      fillRgb(row, parsed);
      var prop = map[role];
      if (prop) document.documentElement.style.setProperty(prop, parsed.hex);
    });
    var preview = document.querySelector('[data-color-preview]');
    var primary = document.documentElement.style.getPropertyValue('--brand');
    if (preview && primary) preview.style.borderTopColor = primary;
  }
  function setRowColor(row, hex) {
    var parsed = hexToRgb(hex);
    if (!parsed) return;
    var picker = row.querySelector('[data-color-picker]');
    var hexEl = row.querySelector('[data-color-hex]');
    var swatch = row.querySelector('[data-color-swatch]');
    if (picker) picker.value = parsed.hex;
    if (hexEl) hexEl.value = parsed.hex;
    if (swatch) swatch.style.background = parsed.hex;
    fillRgb(row, parsed);
    applyBrandVars();
  }
  function stopDrop() {
    dropRow = null;
    document.body.classList.remove('color-drop-on');
    if (banner && banner.parentNode) banner.parentNode.removeChild(banner);
    if (loupe && loupe.parentNode) loupe.parentNode.removeChild(loupe);
    banner = null;
    loupe = null;
    document.removeEventListener('mousemove', onDropMove, true);
    document.removeEventListener('click', onDropClick, true);
    document.removeEventListener('keydown', onDropKey, true);
  }
  function onDropMove(e) {
    if (!loupe) return;
    loupe.style.left = e.clientX + 'px';
    loupe.style.top = e.clientY + 'px';
    var sampled = sampleAt(e.clientX, e.clientY);
    if (sampled) loupe.style.background = sampled.hex;
  }
  function onDropClick(e) {
    if (!dropRow) return;
    if (e.target && e.target.closest && e.target.closest('[data-color-drop]')) return;
    e.preventDefault();
    e.stopPropagation();
    var sampled = sampleAt(e.clientX, e.clientY);
    if (sampled) setRowColor(dropRow, sampled.hex);
    stopDrop();
  }
  function onDropKey(e) {
    if (e.key === 'Escape') {
      e.preventDefault();
      stopDrop();
    }
  }
  function startDrop(row) {
    stopDrop();
    dropRow = row;
    document.body.classList.add('color-drop-on');
    banner = document.createElement('div');
    banner.className = 'color-drop-banner';
    banner.textContent = 'Tap a colour on this page. Esc cancels.';
    loupe = document.createElement('div');
    loupe.className = 'color-loupe';
    document.body.appendChild(banner);
    document.body.appendChild(loupe);
    document.addEventListener('mousemove', onDropMove, true);
    document.addEventListener('click', onDropClick, true);
    document.addEventListener('keydown', onDropKey, true);
  }

  function openPicker(picker) {
    if (!picker) return;
    try {
      if (typeof picker.showPicker === 'function') {
        picker.showPicker();
        return;
      }
    } catch (err) {}
    picker.click();
  }

  pairs.forEach(function (row) {
    var picker = row.querySelector('[data-color-picker]');
    var hex = row.querySelector('[data-color-hex]');
    var drop = row.querySelector('[data-color-drop]');
    var wrap = row.querySelector('.color-swatch-wrap');
    if (picker) {
      picker.addEventListener('input', function () { setRowColor(row, picker.value); });
      picker.addEventListener('change', function () { setRowColor(row, picker.value); });
    }
    if (hex && picker) {
      hex.addEventListener('input', function () { setRowColor(row, hex.value); });
      hex.addEventListener('change', function () { setRowColor(row, hex.value); });
    }
    ['r', 'g', 'b'].forEach(function (ch) {
      var el = row.querySelector('[data-color-' + ch + ']');
      if (!el) return;
      el.addEventListener('input', function () {
        var r = row.querySelector('[data-color-r]');
        var g = row.querySelector('[data-color-g]');
        var b = row.querySelector('[data-color-b]');
        setRowColor(row, rgbToHex(r && r.value, g && g.value, b && b.value));
      });
    });
    if (wrap && picker) {
      wrap.addEventListener('click', function (e) {
        if (e.target === picker) return;
        e.preventDefault();
        openPicker(picker);
      });
    }
    if (drop) {
      drop.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        startDrop(row);
      });
    }
  });
})();

document.addEventListener('keydown', function (e) {
  if (e.key !== 'Escape' || !document.body.classList.contains('nav-open')) return;
  closeNav();
});

document.querySelectorAll('[data-fill-login]').forEach(function (btn) {
  btn.addEventListener('click', function () {
    var email = document.getElementById('email');
    var pass = document.getElementById('password');
    if (email) email.value = btn.getAttribute('data-fill-email') || '';
    if (pass) pass.value = btn.getAttribute('data-fill-password') || '';
    if (email) email.focus();
  });
});

function togglePasswordButton(btn) {
  if (!btn) return;
  var wrap = btn.closest('.field-control, .gate-pw, .pw-field');
  var input = wrap ? wrap.querySelector('input[type="password"], input[type="text"]') : null;
  if (!input && btn.parentElement) input = btn.parentElement.querySelector('input');
  if (!input) return;
  var show = input.type === 'password';
  input.type = show ? 'text' : 'password';
  var on = btn.querySelector('[data-eye]');
  var off = btn.querySelector('[data-eye-off]');
  if (on) on.hidden = show;
  if (off) off.hidden = !show;
  btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
  btn.setAttribute('title', show ? 'Hide password' : 'Show password');
  btn.setAttribute('aria-pressed', show ? 'true' : 'false');
}

document.addEventListener('click', function (e) {
  var el = e.target;
  if (el && el.nodeType === 3) el = el.parentElement;
  var btn = el && el.closest ? el.closest('[data-toggle-password]') : null;
  if (!btn) return;
  e.preventDefault();
  e.stopPropagation();
  togglePasswordButton(btn);
});

function companyTaxDefaultOn() {
  var lines = document.querySelector('#lines');
  return !!(lines && lines.getAttribute('data-tax-default') === '1');
}

function applyLineTaxDefault(row) {
  if (!row) return;
  var on = companyTaxDefaultOn();
  var inp = row.querySelector('[data-vat-box]');
  if (inp) inp.checked = on;
  var yn = row.querySelector('[data-vat-yn]');
  if (yn) yn.textContent = on ? 'Y' : 'N';
}

document.addEventListener('click', function (e) {
  var add = e.target.closest('[data-add-line]');
  if (add) {
    e.preventDefault();
    var tbody = document.querySelector('#lines tbody');
    if (!tbody) return;
    var proto = tbody.querySelector('tr');
    if (!proto) return;
    var i = tbody.querySelectorAll('tr').length;
    var row = proto.cloneNode(true);
    row.querySelectorAll('input, textarea').forEach(function (inp) {
      if (inp.name) inp.name = inp.name.replace(/\[\d+\]/, '[' + i + ']');
      if (inp.type === 'checkbox') {
        applyLineTaxDefault(row);
        return;
      } else if (inp.name && inp.name.indexOf('item_qty') !== -1) {
        inp.value = '1';
      } else if (inp.name && inp.name.indexOf('item_unit') !== -1) {
        inp.value = 'pcs';
      } else if (inp.name && inp.name.indexOf('item_stock_id') !== -1) {
        inp.value = '0';
      } else {
        inp.value = '';
      }
    });
    var total = row.querySelector('[data-line-total]');
    if (total) {
      if (total.tagName === 'INPUT') total.value = '';
      else total.textContent = '0';
    }
    tbody.appendChild(row);
    var focus = row.querySelector('input[name^="item_name"], textarea[name^="item_desc"]');
    if (focus) focus.focus();
    refreshLinesPreview();
    return;
  }
  var removeOne = e.target.closest('[data-remove-line]');
  if (removeOne) {
    e.preventDefault();
    var row = removeOne.closest('tr');
    var tbody = document.querySelector('#lines tbody');
    if (!row || !tbody) return;
    if (tbody.querySelectorAll('tr').length <= 1) {
      row.querySelectorAll('input, textarea').forEach(function (inp) {
        if (inp.type === 'checkbox') {
          applyLineTaxDefault(row);
        } else if (inp.name && inp.name.indexOf('item_qty') !== -1) {
          inp.value = '1';
        } else if (inp.name && inp.name.indexOf('item_unit') !== -1) {
          inp.value = 'pcs';
        } else if (inp.name && inp.name.indexOf('item_stock_id') !== -1) {
          inp.value = '0';
        } else if (inp.type !== 'hidden') {
          inp.value = '';
        }
      });
      var total = row.querySelector('[data-line-total]');
      if (total) {
        if (total.tagName === 'INPUT') total.value = '';
        else total.textContent = '0';
      }
    } else {
      row.remove();
      renumberLines();
    }
    refreshLinesPreview();
    return;
  }
  var removeLast = e.target.closest('[data-remove-last-line]');
  if (removeLast) {
    e.preventDefault();
    var tbody = document.querySelector('#lines tbody');
    if (!tbody) return;
    var rows = tbody.querySelectorAll('tr');
    if (!rows.length) return;
    var btn = rows[rows.length - 1].querySelector('[data-remove-line]');
    if (btn) btn.click();
    return;
  }
  var addField = e.target.closest('[data-add-custom-field]');
  if (addField) {
    e.preventDefault();
    var box = document.querySelector('[data-custom-fields]');
    if (!box) return;
    var row = document.createElement('div');
    row.className = 'custom-field-row';
    row.innerHTML = '<input name="custom_field_label[]" placeholder="Field label"><input name="custom_field_key[]" placeholder="key (optional)">';
    box.appendChild(row);
    var inp = row.querySelector('input');
    if (inp) inp.focus();
    return;
  }
  var addLineCol = e.target.closest('[data-add-line-custom-field]');
  if (addLineCol) {
    e.preventDefault();
    var colBox = document.querySelector('[data-line-col-order]');
    if (!colBox) return;
    var colRow = document.createElement('div');
    colRow.className = 'to-order-row';
    colRow.setAttribute('data-to-order-row', '');
    colRow.setAttribute('data-to-kind', 'extra');
    colRow.innerHTML = toOrderMoveBtns() +
      '<input type="hidden" name="line_col_kind[]" value="custom">' +
      '<input type="hidden" name="line_col_key[]" value="">' +
      '<input name="line_col_label[]" value="" placeholder="e.g. Service" aria-label="Column label">' +
      toOrderRemoveBtn();
    colBox.appendChild(colRow);
    var colInp = colRow.querySelector('input[name="line_col_label[]"]');
    if (colInp) colInp.focus();
    return;
  }
  var addClientField = e.target.closest('[data-add-client-field]');
  if (addClientField) {
    e.preventDefault();
    var list = addClientField.closest('[data-to-tab-panel]');
    var toOrder = (list && list.querySelector('[data-to-order]')) || document.querySelector('[data-to-order]');
    if (!toOrder) return;
    var profile = toOrder.getAttribute('data-to-order') || 'people';
    toOrder.appendChild(buildToOrderExtraRow(profile));
    var inp2 = toOrder.lastElementChild && toOrder.lastElementChild.querySelector('input[name^="to_label"]');
    if (inp2) inp2.focus();
    return;
  }
  var moveTo = e.target.closest('[data-to-move]');
  if (moveTo) {
    e.preventDefault();
    var row = moveTo.closest('[data-to-order-row]');
    var toOrder = row && row.closest('[data-to-order]');
    if (!row || !toOrder) return;
    var dir = parseInt(moveTo.getAttribute('data-to-move'), 10) || 0;
    if (dir < 0 && row.previousElementSibling) {
      toOrder.insertBefore(row, row.previousElementSibling);
    } else if (dir > 0 && row.nextElementSibling) {
      toOrder.insertBefore(row.nextElementSibling, row);
    }
    return;
  }
  var removeTo = e.target.closest('[data-to-remove]');
  if (removeTo) {
    e.preventDefault();
    var gone = removeTo.closest('[data-to-order-row]');
    var host = gone && gone.closest('[data-to-tab-panel]');
    var lineHost = gone && gone.closest('[data-line-col-order]');
    if (gone) gone.remove();
    syncToCoreSelect(host);
    if (lineHost || document.querySelector('[data-line-col-order]')) syncLineBuiltinSelect();
    return;
  }
  var qtyBtn = e.target.closest('[data-qty-delta]');
  if (!qtyBtn) return;
  e.preventDefault();
  var wrap = qtyBtn.closest('.qty-wrap');
  var input = wrap && wrap.querySelector('input[name*="item_qty"]');
  if (!input) return;
  var n = parseFloat(String(input.value).replace(/,/g, ''));
  if (isNaN(n)) n = 0;
  n += parseFloat(qtyBtn.getAttribute('data-qty-delta')) || 0;
  if (n < 0) n = 0;
  input.value = Number.isInteger(n) ? String(n) : String(Math.round(n * 100) / 100);
  var row = wrap.closest('tr');
  if (row) updateLineTotal(row);
  refreshLinesPreview();
});

function renumberLines() {
  var tbody = document.querySelector('#lines tbody');
  if (!tbody) return;
  tbody.querySelectorAll('tr').forEach(function (row, i) {
    row.querySelectorAll('input, textarea').forEach(function (inp) {
      if (inp.name) inp.name = inp.name.replace(/\[\d+\]/, '[' + i + ']');
    });
  });
}

function parseLineNumber(v) {
  var n = parseFloat(String(v || '').replace(/,/g, ''));
  return isNaN(n) ? 0 : n;
}

function formatMoneyCommas(raw, allowDecimals) {
  var s = String(raw == null ? '' : raw).replace(/,/g, '').trim();
  if (s === '') return '';
  var neg = s.charAt(0) === '-';
  if (neg) s = s.slice(1);
  s = s.replace(/[^\d.]/g, '');
  if (s === '') return neg ? '-' : '';
  var parts = s.split('.');
  var intPart = parts[0] || '0';
  intPart = intPart.replace(/^0+(?=\d)/, '');
  intPart = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  var out = (neg ? '-' : '') + intPart;
  if (allowDecimals && parts.length > 1) {
    out += '.' + parts.slice(1).join('').replace(/\D/g, '').slice(0, 2);
  }
  return out;
}

function setLineTotalDisplay(el, n) {
  if (!el) return;
  if (!n) {
    if (el.tagName === 'INPUT') el.value = '';
    else el.textContent = '0';
    return;
  }
  var text = formatMoneyCommas(String(Math.round(n * 100) / 100), true);
  if (el.tagName === 'INPUT') el.value = text;
  else el.textContent = text || '0';
}

function updateLineTotal(row, fromTotal) {
  var qtyEl = row.querySelector('[data-line-qty]');
  var rateEl = row.querySelector('[data-line-rate]');
  var totEl = row.querySelector('[data-line-total]');
  if (fromTotal && totEl) {
    var total = parseLineNumber(totEl.value !== undefined ? totEl.value : totEl.textContent);
    var qty = parseLineNumber(qtyEl && qtyEl.value);
    if (!qty) {
      qty = 1;
      if (qtyEl) qtyEl.value = '1';
    }
    if (rateEl) rateEl.value = formatMoneyCommas(String(Math.round((total / qty) * 100) / 100), true);
    return;
  }
  var qty = parseLineNumber(qtyEl && qtyEl.value);
  var rate = parseLineNumber(rateEl && rateEl.value);
  setLineTotalDisplay(totEl, Math.round(qty * rate * 100) / 100);
}

function formatPreviewMoney(n) {
  if (!n) return '0';
  return n.toLocaleString('en-US', { minimumFractionDigits: n % 1 ? 2 : 0, maximumFractionDigits: 2 });
}

function docCurrencyCode() {
  var sel = document.querySelector('.document-form #currency, .document-form [name="currency"]');
  if (sel && sel.value) return String(sel.value).toUpperCase();
  var form = document.querySelector('.document-form');
  return form ? String(form.getAttribute('data-fx-home') || '').toUpperCase() : '';
}

function formatDeskMoney(n, currency) {
  currency = String(currency || docCurrencyCode() || '').toUpperCase();
  n = Math.round((Number(n) || 0) * 100) / 100;
  var text = formatPreviewMoney(n);
  return currency ? (text + ' ' + currency) : text;
}

function lineMoneyTotals() {
  var sub = 0;
  var taxedNet = 0;
  // Prefer tbody rows; fall back to any line row if the table was reparented by the browser.
  var rows = document.querySelectorAll('#lines tbody tr');
  if (!rows.length) {
    rows = document.querySelectorAll('#lines tr');
  }
  rows.forEach(function (row) {
    if (row.closest && row.closest('thead')) return;
    var nameEl = row.querySelector('input[name^="item_name"]');
    var descEl = row.querySelector('textarea[name^="item_desc"], input[name^="item_desc"]');
    var name = ((nameEl || {}).value || '').trim();
    var desc = ((descEl || {}).value || '').trim();
    var hasExtra = false;
    row.querySelectorAll('[data-line-extra]').forEach(function (ex) {
      if (String(ex.value || '').trim()) hasExtra = true;
    });
    if (!name && !desc && !hasExtra) return;
    var qty = parseLineNumber((row.querySelector('[data-line-qty]') || {}).value);
    var rate = parseLineNumber((row.querySelector('[data-line-rate]') || {}).value);
    var totEl = row.querySelector('[data-line-total]');
    var typedTot = totEl ? parseLineNumber(totEl.value !== undefined ? totEl.value : totEl.textContent) : 0;
    // Amount = qty × unit price; if rate is empty but Total Amt was typed, use that.
    var tot = Math.round(qty * rate * 100) / 100;
    if (!tot && typedTot) {
      tot = typedTot;
      if (!qty) qty = 1;
      if (!rate && qty) rate = Math.round((tot / qty) * 100) / 100;
    }
    if (!qty && rate && !tot) {
      qty = 1;
      tot = Math.round(rate * 100) / 100;
    }
    sub += tot;
    var taxBox = row.querySelector('[data-vat-box]');
    if (taxBox && taxBox.checked) taxedNet += tot;
  });
  var form = document.querySelector('.document-form');
  var taxRate = form ? (parseFloat(form.getAttribute('data-tax-rate') || '0') || 0) : 0;
  var taxAmt = Math.round(taxedNet * taxRate * 100) / 100;
  sub = Math.round(sub * 100) / 100;
  return { sub: sub, tax: taxAmt, grand: Math.round((sub + taxAmt) * 100) / 100 };
}

function updateDocRunningTotals() {
  var box = document.querySelector('[data-doc-sum]');
  var form = document.querySelector('.document-form');
  if (!box || !form) return;
  var t = lineMoneyTotals();
  var cur = docCurrencyCode();
  var set = function (sel, v) {
    var el = box.querySelector(sel);
    if (el) el.textContent = formatDeskMoney(v, cur);
  };
  set('[data-doc-sub]', t.sub);
  set('[data-doc-tax]', t.tax);
  set('[data-doc-grand]', t.grand);
  var dueEl = box.querySelector('[data-doc-due]');
  var due = t.grand;
  if (dueEl) {
    var kind = form.getAttribute('data-doc-kind') || '';
    if (kind === 'receipt' || kind === 'refund') {
      var paidInp = form.querySelector('#allocated_amount');
      var paid = paidInp ? parseFloat(String(paidInp.value || '').replace(/,/g, '')) : NaN;
      if (!paidInp || paidInp.value === '' || isNaN(paid)) paid = t.grand;
      var sel = form.querySelector('#related_id');
      var opt = sel && sel.selectedIndex >= 0 ? sel.options[sel.selectedIndex] : null;
      var balance = opt ? parseFloat(opt.getAttribute('data-balance') || '') : NaN;
      var base = !isNaN(balance) ? balance : t.grand;
      due = Math.max(0, Math.round((base - paid) * 100) / 100);
    }
    dueEl.textContent = formatDeskMoney(due, cur);
  }
  var foot = document.querySelector('[data-lines-preview-foot]');
  if (foot) {
    var taxName = form.getAttribute('data-tax-name') || 'Tax';
    var cols = lineColumnFlags();
    var n = previewColCount(cols);
    var lead = Math.max(n - 1, 1);
    foot.hidden = false;
    var rows =
      '<tr><td colspan="' + lead + '">Amount</td><td class="right mono">' + escapeHtml(formatDeskMoney(t.sub, cur)) + '</td></tr>' +
      '<tr><td colspan="' + lead + '">' + escapeHtml(taxName) + '</td><td class="right mono">' + escapeHtml(formatDeskMoney(t.tax, cur)) + '</td></tr>' +
      '<tr><td colspan="' + lead + '">Total</td><td class="right mono">' + escapeHtml(formatDeskMoney(t.grand, cur)) + '</td></tr>';
    if (dueEl) {
      rows += '<tr><td colspan="' + lead + '">Due</td><td class="right mono">' + escapeHtml(formatDeskMoney(due, cur)) + '</td></tr>';
    }
    foot.innerHTML = rows;
  }
}

function lineColumnEntries() {
  var panel = document.querySelector('[data-lines-panel]');
  var delivery = panel && panel.getAttribute('data-delivery') === '1';
  var builtins = { item: 'Item', description: 'Description', qty: 'Qty', rate: 'Unit price', total: 'Total Amt', vat: 'Tax (Y/N)' };
  var entries = [];
  if (panel) {
    try {
      var parsed = JSON.parse(panel.getAttribute('data-line-cols') || '[]');
      if (Array.isArray(parsed) && parsed.length) {
        parsed.forEach(function (row) {
          if (row && typeof row === 'object') {
            var key = String(row.key || '');
            var label = String(row.label || key);
            if (!key) return;
            if (delivery && (key === 'rate' || key === 'total' || key === 'vat')) return;
            entries.push({
              key: key,
              label: label || builtins[key] || key,
              builtin: row.builtin !== false && !!builtins[key]
            });
          } else {
            var k = String(row);
            if (!k) return;
            if (delivery && (k === 'rate' || k === 'total' || k === 'vat')) return;
            entries.push({ key: k, label: builtins[k] || k, builtin: !!builtins[k] });
          }
        });
      }
    } catch (err) {}
  }
  if (!entries.length) {
    entries = [
      { key: 'item', label: 'Item', builtin: true },
      { key: 'description', label: 'Description', builtin: true },
      { key: 'qty', label: 'Qty', builtin: true }
    ];
    if (!delivery) {
      entries.push(
        { key: 'rate', label: 'Unit price', builtin: true },
        { key: 'total', label: 'Total Amt', builtin: true },
        { key: 'vat', label: 'Tax (Y/N)', builtin: true }
      );
    }
  }
  return entries;
}

function lineColumnFlags() {
  var entries = lineColumnEntries();
  var keys = entries.map(function (e) { return e.key; });
  return {
    item: keys.indexOf('item') !== -1,
    description: keys.indexOf('description') !== -1,
    qty: keys.indexOf('qty') !== -1,
    rate: keys.indexOf('rate') !== -1,
    total: keys.indexOf('total') !== -1,
    vat: keys.indexOf('vat') !== -1,
    custom: entries.filter(function (e) { return !e.builtin; }),
    entries: entries
  };
}

function previewColCount(cols) {
  if (cols.entries && cols.entries.length) return cols.entries.length;
  var n = 0;
  if (cols.item) n++;
  if (cols.description) n++;
  if (cols.custom && cols.custom.length) n += cols.custom.length;
  if (cols.qty) n++;
  if (cols.rate) n++;
  if (cols.total) n++;
  if (cols.vat) n++;
  return Math.max(n, 1);
}

function refreshLinesPreview() {
  var body = document.querySelector('[data-lines-preview-body]');
  var panel = document.querySelector('[data-lines-panel]');
  if (body && panel) {
  var cols = lineColumnFlags();
  var entries = cols.entries || lineColumnEntries();
  var rows = document.querySelectorAll('#lines tbody tr');
  var html = '';
  var shown = 0;
  var cur = docCurrencyCode();
  var form = document.querySelector('.document-form');
  var taxName = (form && form.getAttribute('data-tax-name')) || 'Tax';
  rows.forEach(function (row) {
    var name = ((row.querySelector('input[name^="item_name"]') || {}).value || '').trim();
    var descEl = row.querySelector('textarea[name^="item_desc"]') || row.querySelector('input[name^="item_desc"]');
    var desc = ((descEl || {}).value || '').trim();
    var hasExtra = false;
    entries.forEach(function (cc) {
      if (cc.builtin) return;
      var ex = row.querySelector('[data-line-extra="' + cc.key + '"]');
      if (ex && String(ex.value || '').trim()) hasExtra = true;
    });
    if (!name && !desc && !hasExtra) return;
    shown += 1;
    var qty = parseFloat(String((row.querySelector('[data-line-qty]') || {}).value || '0').replace(/,/g, ''));
    var rate = parseFloat(String((row.querySelector('[data-line-rate]') || {}).value || '0').replace(/,/g, ''));
    var unitEl = row.querySelector('[data-line-unit]');
    var unit = String((unitEl && unitEl.value) || 'pcs').trim() || 'pcs';
    if (/^lot$/i.test(unit)) unit = 'pcs';
    if (isNaN(qty)) qty = 0;
    if (isNaN(rate)) rate = 0;
    var taxed = !!(row.querySelector('[data-vat-box]') || {}).checked;
    html += '<tr>';
    entries.forEach(function (col) {
      var key = col.key;
      var label = col.label || key;
      if (key === 'item') html += '<td data-label="' + escapeHtml(label) + '">' + escapeHtml(name || '-') + '</td>';
      else if (key === 'description') html += '<td data-label="' + escapeHtml(label) + '">' + escapeHtml(desc).replace(/\n/g, '<br>') + '</td>';
      else if (key === 'qty') {
        var qtyLabel = qty ? (String(qty) + (unit ? ' ' + unit : '')) : '';
        html += '<td class="center mono" data-label="' + escapeHtml(label) + '">' + escapeHtml(qtyLabel) + '</td>';
      }
      else if (key === 'rate') html += '<td class="right mono" data-label="' + escapeHtml(label) + '">' + escapeHtml(formatDeskMoney(rate, cur)) + '</td>';
      else if (key === 'total') html += '<td class="right mono" data-label="' + escapeHtml(label) + '">' + escapeHtml(formatDeskMoney(Math.round(qty * rate * 100) / 100, cur)) + '</td>';
      else if (key === 'vat') html += '<td class="center" data-label="' + escapeHtml(taxName) + '">' + (taxed ? 'Y' : 'N') + '</td>';
      else {
        var ex = row.querySelector('[data-line-extra="' + key + '"]');
        var val = ex ? String(ex.value || '').trim() : '';
        html += '<td data-label="' + escapeHtml(label) + '">' + escapeHtml(val || '-') + '</td>';
      }
    });
    html += '</tr>';
  });
  if (!shown) {
    html = '<tr class="lines-preview-empty"><td colspan="' + previewColCount(cols) + '" class="muted">Add an item above to preview the document table.</td></tr>';
  }
  body.innerHTML = html;
  }
  updateDocRunningTotals();
}

function escapeHtml(s) {
  return String(s)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

document.addEventListener('input', function (e) {
  var row = e.target.closest && e.target.closest('#lines tr');
  if (!row) return;
  if (e.target.matches('[data-line-qty], [data-line-rate]')) updateLineTotal(row);
  if (e.target.matches('[data-line-total]')) updateLineTotal(row, true);
  if (e.target.matches('input[name^="item_name"], textarea[name^="item_desc"], [data-line-qty], [data-line-unit], [data-line-rate], [data-line-total], [data-line-extra]')) {
    refreshLinesPreview();
  }
});

document.addEventListener('input', function (e) {
  if (e.target.matches('#allocated_amount, #currency, [name="currency"]')) refreshLinesPreview();
});
document.addEventListener('change', function (e) {
  if (e.target.matches('#related_id, #currency, [name="currency"]')) refreshLinesPreview();
});

document.addEventListener('change', function (e) {
  if (!e.target.matches('[data-vat-box]')) return;
  var yn = e.target.closest('label') && e.target.closest('label').querySelector('[data-vat-yn]');
  if (yn) yn.textContent = e.target.checked ? 'Y' : 'N';
  refreshLinesPreview();
});

if (document.querySelector('[data-lines-preview-body], [data-doc-sum]')) {
  refreshLinesPreview();
}

document.querySelectorAll('[data-letter-templates]').forEach(function (form) {
  var subject = form.querySelector('#subject');
  var body = form.querySelector('#body');
  var signBox = form.querySelector('[data-sign-box]');
  var signHint = form.querySelector('[data-sign-hint]');
  function applySign(needsSign) {
    var cb = signBox && signBox.querySelector('input[name="add_signature"]');
    if (!cb || cb.disabled) return;
    var id = form.querySelector('[name="document_id"]');
    if (id && id.value) return;
    cb.checked = !!needsSign;
  }
  form.querySelectorAll('input[name="letter_template"]').forEach(function (radio) {
    radio.addEventListener('change', function () {
      var card = radio.closest('.template-card');
      if (!card) return;
      if (subject) subject.value = card.getAttribute('data-subject') || '';
      setRichValue(form.querySelector('[data-rich-editor]'), card.getAttribute('data-body') || '', body);
      applySign(card.getAttribute('data-sign') === '1');
    });
  });
});

function syncPreparedByField(root) {
  var scope = root || document;
  var select = scope.querySelector('#doc_template');
  var box = scope.querySelector('[data-prepared-by-box]');
  if (!box) return;
  var isTrade = select ? select.value === 'trade' : box.getAttribute('data-trade-default') === '1';
  box.hidden = !isTrade;
  var input = box.querySelector('input[name="prepared_by"]');
  if (input) input.disabled = !isTrade;
}

document.querySelectorAll('#doc_template').forEach(function (select) {
  var form = select.closest('form') || document;
  syncPreparedByField(form);
  select.addEventListener('change', function () {
    syncPreparedByField(form);
  });
});

document.addEventListener('click', function (e) {
  var a = e.target.closest('[data-letter-docx]');
  if (!a) return;
  var form = document.querySelector('[data-letter-templates]');
  if (!form) return;
  e.preventDefault();
  var post = document.createElement('form');
  post.method = 'post';
  post.action = (a.getAttribute('href') || '').split('?')[0];
  function add(name, value) {
    var input = document.createElement('input');
    input.type = 'hidden';
    input.name = name;
    input.value = value;
    post.appendChild(input);
  }
  var csrf = form.querySelector('[name="csrf"]');
  if (csrf) add('csrf', csrf.value);
  var id = form.querySelector('[name="document_id"]');
  if (id && id.value) add('id', id.value);
  var tpl = form.querySelector('input[name="letter_template"]:checked');
  add('template', tpl ? tpl.value : 'none');
  add('subject', subjectValue(form));
  add('body', bodyValue(form));
  var date = form.querySelector('#date');
  if (date && date.value) add('date', date.value);
  var sig = form.querySelector('[data-sign-box] input[name="add_signature"]');
  add('add_signature', sig && sig.checked ? '1' : '0');
  var party = form.querySelector('#party_id');
  if (party) add('party_id', party.value);
  document.body.appendChild(post);
  post.submit();
});

function subjectValue(form) {
  var el = form.querySelector('#subject');
  return el ? el.value : '';
}
function bodyValue(form) {
  var wrap = form.querySelector('[data-rich-editor]');
  syncRichEditor(wrap);
  var el = form.querySelector('#body');
  return el ? el.value : '';
}

function textToRichHtml(s) {
  s = String(s || '').replace(/\r\n/g, '\n').replace(/\r/g, '\n').trim();
  if (!s) return '';
  if (/<\/?[a-z][\s\S]*>/i.test(s)) return s;
  return s.split(/\n{2,}/).map(function (p) {
    return '<p>' + p
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/\n/g, '<br>') + '</p>';
  }).join('');
}

function syncRichEditor(wrap) {
  if (!wrap) return;
  var surface = wrap.querySelector('.rich-surface');
  var ta = wrap.querySelector('textarea');
  if (!surface || !ta) return;
  ta.value = surface.innerHTML;
}

function setRichValue(wrap, value, taFallback) {
  var html = textToRichHtml(value);
  if (wrap) {
    var surface = wrap.querySelector('.rich-surface');
    var ta = wrap.querySelector('textarea');
    if (surface) surface.innerHTML = html;
    if (ta) ta.value = html;
    return;
  }
  if (taFallback) taFallback.value = value || '';
}

function richPlain(wrap) {
  if (!wrap) return '';
  var surface = wrap.querySelector('.rich-surface');
  if (!surface) return '';
  var t = (surface.innerText || surface.textContent || '').replace(/\u00a0/g, ' ').trim();
  return t;
}

document.querySelectorAll('[data-rich-editor]').forEach(function (wrap) {
  var surface = wrap.querySelector('.rich-surface');
  var form = wrap.closest('form');
  if (!surface) return;
  wrap.querySelectorAll('[data-cmd]').forEach(function (btn) {
    btn.addEventListener('mousedown', function (e) { e.preventDefault(); });
    btn.addEventListener('click', function (e) {
      e.preventDefault();
      surface.focus();
      try { document.execCommand(btn.getAttribute('data-cmd'), false, null); } catch (err) {}
      syncRichEditor(wrap);
    });
  });
  surface.addEventListener('input', function () { syncRichEditor(wrap); });
  surface.addEventListener('blur', function () { syncRichEditor(wrap); });
  if (form) {
    form.addEventListener('submit', function (e) {
      syncRichEditor(wrap);
      if (wrap.hasAttribute('data-rich-required') && !richPlain(wrap)) {
        e.preventDefault();
        surface.focus();
      }
    });
  }
});

document.querySelectorAll('form[data-brand-form]').forEach(function (form) {
  form.addEventListener('submit', function (ev) {
    var logo = form.querySelector('input[name="logo"]');
    if (logo && (!logo.files || !logo.files.length)) {
      logo.disabled = true;
    }
    var sig = form.querySelector('input[name="signature_file"]');
    if (sig && (!sig.files || !sig.files.length)) {
      sig.disabled = true;
    }
    // If Save image was clicked with no file, say so instead of falling through to save_brand.
    var submitter = ev.submitter || document.activeElement;
    if (submitter && submitter.getAttribute('name') === 'action' && submitter.value === 'upload_signature') {
      if (!sig || !sig.files || !sig.files.length) {
        ev.preventDefault();
        var status = form.querySelector('[data-sig-status]');
        if (status) status.textContent = 'Choose a signature image first.';
      }
    }
  });
});

document.querySelectorAll('[data-signature-pad]').forEach(function (root) {
  var canvas = root.querySelector('[data-sig-canvas]');
  var preview = root.querySelector('[data-sig-preview]');
  var status = root.querySelector('[data-sig-status]');
  if (!canvas) return;
  var ctx = canvas.getContext('2d');
  var drawing = false;
  var last = null;
  var inked = false;
  function sizeCanvas(force) {
    if (canvas.hidden && !force) return;
    if (inked && !force) return;
    var ratio = window.devicePixelRatio || 1;
    var w = canvas.clientWidth || 560;
    var h = canvas.clientHeight || 180;
    canvas.width = Math.round(w * ratio);
    canvas.height = Math.round(h * ratio);
    ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
    ctx.lineWidth = 2.2;
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    ctx.strokeStyle = '#111';
    if (force) inked = false;
  }
  sizeCanvas(true);
  window.addEventListener('resize', function () { sizeCanvas(false); });
  function pos(ev) {
    var r = canvas.getBoundingClientRect();
    var pt = ev.touches ? ev.touches[0] : ev;
    return { x: pt.clientX - r.left, y: pt.clientY - r.top };
  }
  function start(ev) {
    ev.preventDefault();
    drawing = true;
    last = pos(ev);
  }
  function move(ev) {
    if (!drawing) return;
    ev.preventDefault();
    var p = pos(ev);
    ctx.beginPath();
    ctx.moveTo(last.x, last.y);
    ctx.lineTo(p.x, p.y);
    ctx.stroke();
    last = p;
    inked = true;
  }
  function end() { drawing = false; }
  canvas.addEventListener('pointerdown', start);
  canvas.addEventListener('pointermove', move);
  canvas.addEventListener('pointerup', end);
  canvas.addEventListener('pointerleave', end);
  canvas.addEventListener('touchstart', start, { passive: false });
  canvas.addEventListener('touchmove', move, { passive: false });
  canvas.addEventListener('touchend', end);
  function csrf() {
    var field = document.querySelector('input[name="csrf"]');
    return field ? field.value : '';
  }
  var postUrl = root.getAttribute('data-sig-url') || 'settings.php';
  function postAction(action, extra) {
    var data = new FormData();
    data.append('csrf', csrf());
    data.append('action', action);
    data.append('ajax', '1');
    Object.keys(extra || {}).forEach(function (k) { data.append(k, extra[k]); });
    return fetch(postUrl, { method: 'POST', body: data, headers: { Accept: 'application/json' }, credentials: 'same-origin' }).then(function (res) {
      return res.text().then(function (text) {
        var json = null;
        try { json = JSON.parse(text); } catch (err) { json = null; }
        if (!json || !json.ok) {
          throw new Error((json && json.error) || 'Could not save the signature.');
        }
        return json;
      });
    });
  }
  function setStatus(msg) { if (status) status.textContent = msg || ''; }
  var cancel = root.querySelector('[data-sig-cancel]');
  var retake = root.querySelector('[data-sig-retake]');
  var remove = root.querySelector('[data-sig-remove]');
  var approve = root.querySelector('[data-sig-approve]');
  if (cancel) {
    cancel.addEventListener('click', function () {
      sizeCanvas(true);
      setStatus('Pad cleared.');
    });
  }
  function showPad() {
    if (preview) preview.hidden = true;
    canvas.hidden = false;
    sizeCanvas(true);
  }
  if (retake) {
    retake.addEventListener('click', function () {
      showPad();
      setStatus('Draw a new signature, then approve. The saved mark stays until you approve or remove it.');
    });
  }
  if (remove) {
    remove.addEventListener('click', function () {
      postAction('clear_signature').then(function () {
        if (preview) {
          preview.hidden = true;
          preview.querySelectorAll('img').forEach(function (img) { img.remove(); });
        }
        showPad();
        setStatus('Saved signature removed.');
      }).catch(function (err) { setStatus(err.message); });
    });
  }
  if (approve) {
    approve.addEventListener('click', function () {
      var blank = document.createElement('canvas');
      blank.width = canvas.width;
      blank.height = canvas.height;
      if (canvas.toDataURL() === blank.toDataURL()) {
        setStatus('Draw the signature first.');
        return;
      }
      postAction('save_signature', { signature_data: canvas.toDataURL('image/png') }).then(function (json) {
        if (preview) {
          var img = preview.querySelector('img') || document.createElement('img');
          img.alt = 'Approved signature';
          img.src = json.url;
          if (!img.parentNode) preview.insertBefore(img, preview.firstChild);
          preview.hidden = false;
        }
        canvas.hidden = true;
        setStatus('Signature approved.');
      }).catch(function (err) { setStatus(err.message); });
    });
  }
});

document.querySelectorAll('[data-receipt-form]').forEach(function (form) {
  var sel = form.querySelector('[data-against-invoice]');
  if (!sel) return;
  sel.addEventListener('change', function () {
    var opt = sel.options[sel.selectedIndex];
    if (!opt || !opt.value) return;
    var party = form.querySelector('#party_id');
    var currency = form.querySelector('#currency');
    var amount = form.querySelector('#allocated_amount');
    if (party && opt.getAttribute('data-party')) {
      party.value = opt.getAttribute('data-party');
      party.dispatchEvent(new Event('change', { bubbles: true }));
    }
    if (amount && opt.getAttribute('data-balance')) amount.value = opt.getAttribute('data-balance');
    if (currency && opt.getAttribute('data-currency')) {
      var from = currency.value;
      var to = opt.getAttribute('data-currency');
      currency.value = to;
      currency.setAttribute('data-fx-currency', to);
      if (from && to && from !== to) convertDocumentCurrency(form, from, to);
    }
    syncDocReceivedCurrency(form);
    updateFxPreview(form);
  });
});

function syncDocReceivedCurrency(form) {
  var badge = (form || document).querySelector('[data-doc-received-cur]');
  if (!badge) return;
  var code = docCurrencyCode();
  if (code) badge.textContent = code;
}

function fxHome(form) {
  return String((form && form.getAttribute('data-fx-home')) || 'USD').toUpperCase();
}

function fxRate(form) {
  var el = (form || document).querySelector('[data-fx-rate]');
  var n = parseFloat(String((el && el.value) || '0').replace(/,/g, ''));
  return n > 0 ? n : 1;
}

function fxTaxRate(form) {
  var n = parseFloat(String((form && form.getAttribute('data-tax-rate')) || '0.18'));
  if (isNaN(n) || n < 0) n = 0.18;
  if (n > 1) n = n / 100;
  return n;
}

function convertAmount(n, from, to, rate, home) {
  from = String(from || '').toUpperCase();
  to = String(to || '').toUpperCase();
  home = String(home || 'USD').toUpperCase();
  if (from === to) return n;
  var usd = from === 'USD' ? n : n / rate;
  if (to === 'USD') return Math.round(usd * 100) / 100;
  return Math.round(usd * rate * 100) / 100;
}

function formatConverted(n, currency) {
  currency = String(currency || '').toUpperCase();
  var zero = { BIF:1, CLP:1, DJF:1, GNF:1, ISK:1, JPY:1, KMF:1, KRW:1, PYG:1, RWF:1, UGX:1, VND:1, VUV:1, XAF:1, XOF:1, XPF:1 };
  if (zero[currency] && Math.abs(n - Math.round(n)) < 0.0001) return String(Math.round(n));
  return n.toFixed(2);
}

function convertDocumentCurrency(form, from, to) {
  if (!from || !to || from === to) return;
  var rate = fxRate(form);
  var home = fxHome(form);
  form.querySelectorAll('[data-line-rate]').forEach(function (inp) {
    var n = parseFloat(String(inp.value || '0').replace(/,/g, ''));
    if (!n) {
      inp.value = '';
      return;
    }
    inp.value = formatConverted(convertAmount(n, from, to, rate, home), to);
    var row = inp.closest('tr');
    if (row) updateLineTotal(row);
  });
  var alloc = form.querySelector('#allocated_amount');
  if (alloc && alloc.value) {
    var a = parseFloat(String(alloc.value).replace(/,/g, ''));
    if (!isNaN(a) && a) alloc.value = formatConverted(convertAmount(a, from, to, rate, home), to);
  }
}

function updateFxPreview(form) {
  if (!form) return;
  var hint = form.querySelector('[data-fx-preview]');
  var currency = form.querySelector('#currency');
  if (!hint || !currency) return;
  var home = fxHome(form);
  var from = (currency.value || home).toUpperCase();
  var to = from === 'USD' ? home : 'USD';
  var rate = fxRate(form);
  var net = 0;
  var vat = 0;
  form.querySelectorAll('#lines tbody tr').forEach(function (row) {
    var qty = parseFloat(String((row.querySelector('[data-line-qty]') || {}).value || '0').replace(/,/g, ''));
    var unit = parseFloat(String((row.querySelector('[data-line-rate]') || {}).value || '0').replace(/,/g, ''));
    if (isNaN(qty)) qty = 0;
    if (isNaN(unit)) unit = 0;
    var line = Math.round(qty * unit * 100) / 100;
    net += line;
    var box = row.querySelector('[data-vat-box]');
    if (box && box.checked) vat += Math.round(line * fxTaxRate(form) * 100) / 100;
  });
  var alloc = form.querySelector('#allocated_amount');
  if (alloc && alloc.value) {
    var a = parseFloat(String(alloc.value).replace(/,/g, ''));
    if (!isNaN(a) && a > net) net = a;
  }
  var total = net + vat;
  if (from === to) {
    hint.textContent = 'Working in ' + from + '.';
    return;
  }
  if (!total) {
    hint.textContent = 'Also ' + to + ' at ' + rate.toLocaleString('en-US') + ' ' + home + ' / USD.';
    return;
  }
  var conv = convertAmount(total, from, to, rate, home);
  var shown = formatConverted(conv, to);
  hint.textContent = 'Also ' + to + ' ' + shown + ' at ' + rate.toLocaleString('en-US') + ' ' + home + ' / USD.';
}

document.querySelectorAll('[data-fx-form]').forEach(function (form) {
  var currency = form.querySelector('#currency');
  if (currency && !currency.getAttribute('data-fx-currency')) {
    currency.setAttribute('data-fx-currency', currency.value);
  }
  form.addEventListener('change', function (e) {
    if (e.target === currency) {
      var from = currency.getAttribute('data-fx-currency') || currency.value;
      var to = currency.value;
      convertDocumentCurrency(form, from, to);
      currency.setAttribute('data-fx-currency', to);
    }
    syncDocReceivedCurrency(form);
    updateFxPreview(form);
  });
  form.addEventListener('input', function () {
    updateFxPreview(form);
  });
  syncDocReceivedCurrency(form);
  updateFxPreview(form);
});

document.querySelectorAll('.currency-code').forEach(function (inp) {
  var tidy = function () {
    inp.value = String(inp.value || '').toUpperCase().replace(/[^A-Z]/g, '').slice(0, 3);
    var wrap = inp.closest('[data-currency-pick]');
    var sel = wrap && wrap.querySelector('[data-currency-select]');
    if (sel) {
      var code = inp.value;
      var match = false;
      Array.prototype.forEach.call(sel.options, function (opt) {
        if (opt.value === code) match = true;
      });
      sel.value = match ? code : 'other';
    }
    if (inp.hasAttribute('data-fx-home-input')) {
      document.querySelectorAll('[data-fx-home-label]').forEach(function (el) {
        el.textContent = inp.value || 'USD';
      });
      var form = inp.closest('[data-fx-form]');
      if (form) form.setAttribute('data-fx-home', inp.value || 'USD');
    }
  };
  inp.addEventListener('input', tidy);
  inp.addEventListener('blur', tidy);
});

document.querySelectorAll('[data-currency-pick]').forEach(function (wrap) {
  var sel = wrap.querySelector('[data-currency-select]');
  var custom = wrap.querySelector('[data-currency-custom]');
  if (!sel || !custom) return;
  sel.addEventListener('change', function () {
    if (sel.value && sel.value !== 'other') {
      custom.value = sel.value;
      custom.dispatchEvent(new Event('input', { bubbles: true }));
    } else {
      custom.focus();
      custom.select();
    }
  });
});

document.querySelectorAll('[data-add-template]').forEach(function (btn) {
  btn.addEventListener('click', function () {
    var list = document.querySelector('[data-tpl-list]');
    var proto = document.querySelector('#tpl-proto');
    var bar = document.querySelector('[data-tpl-tab-bar]');
    if (!list || !proto) return;
    var key = 'c' + Date.now();
    var html = proto.innerHTML.replace(/__KEY__/g, key);
    list.insertAdjacentHTML('beforeend', html);
    if (bar) {
      var tab = document.createElement('button');
      tab.type = 'button';
      tab.className = 'tpl-tab';
      tab.setAttribute('data-tpl-tab', key);
      tab.textContent = 'New template';
      bar.appendChild(tab);
    }
    var card = list.lastElementChild;
    var title = card && card.querySelector('input[name$="[title]"]');
    if (window.folioActivateTpl) window.folioActivateTpl(key);
    if (title) title.focus();
  });
});

(function () {
  var root = document.querySelector('[data-tpl-tabs]');
  if (!root) return;
  function activate(key) {
    root.querySelectorAll('[data-tpl-tab]').forEach(function (t) {
      t.classList.toggle('is-on', t.getAttribute('data-tpl-tab') === key);
    });
    root.querySelectorAll('[data-tpl-panel]').forEach(function (p) {
      p.hidden = p.getAttribute('data-tpl-panel') !== key;
    });
  }
  window.folioActivateTpl = activate;
  root.addEventListener('click', function (e) {
    var t = e.target.closest('[data-tpl-tab]');
    if (!t || !root.contains(t)) return;
    activate(t.getAttribute('data-tpl-tab'));
  });
  var first = root.querySelector('[data-tpl-tab]');
  if (first) activate(first.getAttribute('data-tpl-tab'));
})();

(function () {
  var root = document.querySelector('[data-clock]');
  if (!root) return;
  var dateEl = root.querySelector('[data-clock-date]');
  if (!dateEl) return;
  function partsOf(now) {
    try {
      var zone = root.getAttribute('data-timezone') || 'Africa/Kampala';
      var fmt = new Intl.DateTimeFormat('en-GB', {
        timeZone: zone,
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        year: 'numeric'
      });
      var map = {};
      fmt.formatToParts(now).forEach(function (p) { map[p.type] = p.value; });
      return [map.weekday, map.day, map.month, map.year].filter(Boolean).join(' ');
    } catch (err) {
      return null;
    }
  }
  function tick() {
    var p = partsOf(new Date());
    if (p) dateEl.textContent = p;
  }
  tick();
  setInterval(tick, 60000);
})();

document.querySelectorAll('[data-kinds-form]').forEach(function (form) {
  var box = form.querySelector('[data-custom-doc]');
  var toggle = form.querySelector('[data-custom-kind]');
  function sync() {
    if (!box || !toggle) return;
    box.hidden = !toggle.checked;
  }
  if (toggle) toggle.addEventListener('change', sync);
  sync();
});

(function () {
  var root = document.querySelector('[data-company-modules]');
  if (!root) return;
  var stock = root.querySelector('[data-company-module="stock"]');
  var till = root.querySelector('[data-company-module="till_day"]');
  var letters = root.querySelector('[data-company-module="letters"]');
  var customBox = document.querySelector('[data-kinds-form] [data-custom-doc]');

  function syncTill() {
    if (!stock || !till) return;
    if (!stock.checked) {
      till.checked = false;
      till.disabled = true;
    } else {
      till.disabled = false;
    }
  }
  function syncLetters() {
    if (!customBox || !letters) return;
    customBox.hidden = !letters.checked;
  }
  if (stock) stock.addEventListener('change', syncTill);
  if (letters) letters.addEventListener('change', syncLetters);
  syncTill();
  syncLetters();
})();

(function () {
  var form = document.querySelector('[data-party-book]');
  if (!form) return;
  var book = {};
  try {
    book = JSON.parse(form.getAttribute('data-party-book') || '{}');
  } catch (e) {
    return;
  }
  var combo = form.querySelector('[data-client-combo]');
  var search = form.querySelector('[data-client-search]');
  var panel = form.querySelector('[data-client-panel]');
  var list = form.querySelector('[data-client-list]');
  var party = form.querySelector('#party_id');
  if (!search || !party) return;

  function fillFromId(id) {
    var row = book[id] || book[String(id)] || {};
    var map = {
      to_name: row.name || search.value,
      to_phone: row.phone || row.email || '',
      to_phone2: row.phone2 || '',
      to_email: row.email || '',
      to_address: row.address || '',
      to_contact: row.contact || '',
      to_tin: row.tin || '',
      to_city: row.city || '',
      to_country: row.country || '',
      to_entity: row.entity || ''
    };
    Object.keys(map).forEach(function (name) {
      form.querySelectorAll('[name="' + name + '"]').forEach(function (el) {
        if (el && map[name] !== '') el.value = map[name];
        else if (el && name !== 'to_name') el.value = map[name];
      });
    });
    if (map.to_entity) applyToEntityProfile();
    var extras = row.extras || {};
    form.querySelectorAll('[data-to-extra]').forEach(function (el) {
      var key = el.getAttribute('data-to-extra');
      var part = el.getAttribute('data-to-extra-part');
      var val = extras[key];
      if (part) {
        el.value = (val && typeof val === 'object') ? (val[part] || '') : '';
        return;
      }
      if (val == null || typeof val === 'object') {
        el.value = '';
        return;
      }
      el.value = String(val);
    });
    party.value = id ? String(id) : '';
  }

  function entries() {
    return Object.keys(book).map(function (id) {
      return { id: id, row: book[id] || {} };
    }).filter(function (item) {
      return (item.row.name || '').trim() !== '';
    });
  }

  function renderList(q) {
    if (!list) return;
    q = String(q || '').trim().toLowerCase();
    var items = entries().filter(function (item) {
      if (!q) return true;
      var blob = [item.row.name, item.row.phone, item.row.email, item.row.address].join(' ').toLowerCase();
      return blob.indexOf(q) !== -1;
    }).slice(0, 40);
    if (!items.length) {
      list.innerHTML = '<li class="client-combo-empty">No saved match. Keep typing to add a new client</li>';
    } else {
      list.innerHTML = items.map(function (item) {
        var extra = [item.row.phone, item.row.email].filter(Boolean).join(', ');
        return '<li><button type="button" data-client-pick="' + item.id + '"><strong>' +
          String(item.row.name || '').replace(/</g, '&lt;') + '</strong>' +
          (extra ? '<span>' + String(extra).replace(/</g, '&lt;') + '</span>' : '') +
          '</button></li>';
      }).join('');
    }
    if (panel) panel.hidden = false;
    list.scrollTop = 0;
  }

  function matchExact(name) {
    name = String(name || '').trim().toLowerCase();
    if (!name) return '';
    var found = '';
    entries().forEach(function (item) {
      if ((item.row.name || '').trim().toLowerCase() === name) found = item.id;
    });
    return found;
  }

  search.addEventListener('focus', function () {
    renderList(search.value);
  });
  search.addEventListener('input', function () {
    var id = matchExact(search.value);
    party.value = id;
    if (!id) {
      // typing a new name - don't wipe address until they pick someone
    }
    renderList(search.value);
  });
  if (combo) {
    combo.addEventListener('click', function (e) {
      var sc = e.target.closest('[data-client-scroll]');
      if (sc) {
        e.preventDefault();
        var dir = parseInt(sc.getAttribute('data-client-scroll'), 10) || 0;
        if (list) list.scrollTop += dir * 80;
        return;
      }
      var pick = e.target.closest('[data-client-pick]');
      if (!pick) return;
      e.preventDefault();
      fillFromId(pick.getAttribute('data-client-pick'));
      if (panel) panel.hidden = true;
    });
  }
  party.addEventListener('change', function () {
    if (party.value) fillFromId(party.value);
  });
  document.addEventListener('click', function (e) {
    if (!combo) return;
    if (!combo.contains(e.target)) {
      if (panel) panel.hidden = true;
    }
  });
})();

(function () {
  var plan = document.querySelector('[data-planner-plan]');
  var seats = document.querySelector('[data-user-limit]');
  if (!plan || !seats) return;
  function maxForPlan() {
    var opt = plan.options[plan.selectedIndex];
    var n = opt ? parseInt(opt.getAttribute('data-max-users') || '0', 10) : 0;
    if (n > 0) return n;
    if (plan.value === 'office') return 4;
    if (plan.value === 'starter') return 2;
    return 3;
  }
  function syncSeats() {
    var max = maxForPlan();
    Array.prototype.forEach.call(seats.options, function (opt) {
      var val = parseInt(opt.value, 10);
      opt.hidden = val > max;
      opt.disabled = val > max;
    });
    if (parseInt(seats.value, 10) > max) seats.value = String(max);
  }
  plan.addEventListener('change', syncSeats);
  syncSeats();
})();

(function () {
  var plan = document.querySelector('[data-planner-plan]');
  var toggle = document.querySelector('[data-planner-toggle]');
  if (!plan || !toggle) return;
  function syncPlanner() {
    if (plan.value === 'sme' || plan.value === 'office') {
      toggle.checked = true;
    }
  }
  plan.addEventListener('change', syncPlanner);
})();


(function () {
  var plan = document.querySelector('[data-planner-plan]');
  var pnl = document.querySelector('[data-pnl-toggle]');
  if (!plan || !pnl) return;
  function syncPnl() {
    if (plan.value === 'office') {
      pnl.checked = true;
    }
  }
  plan.addEventListener('change', syncPnl);
})();

(function () {
  var plan = document.querySelector('[data-planner-plan]');
  var root = document.querySelector('[data-company-modules]');
  if (!plan || !root) return;
  function tick(key) {
    var el = root.querySelector('[data-company-module="' + key + '"]');
    if (el && !el.disabled) el.checked = true;
  }
  function syncModulesForPlan() {
    if (plan.value === 'sme' || plan.value === 'office') {
      tick('planner');
      tick('branches');
    }
    if (plan.value === 'office') {
      tick('pnl');
    }
  }
  plan.addEventListener('change', syncModulesForPlan);
})();

(function () {
  function prettyDate(iso) {
    if (!iso) return 'Choose a date';
    var parts = String(iso).split('-');
    if (parts.length !== 3) return iso;
    var y = parseInt(parts[0], 10);
    var m = parseInt(parts[1], 10) - 1;
    var d = parseInt(parts[2], 10);
    var months = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    var suf = 'th';
    if (d % 10 === 1 && d % 100 !== 11) suf = 'st';
    else if (d % 10 === 2 && d % 100 !== 12) suf = 'nd';
    else if (d % 10 === 3 && d % 100 !== 13) suf = 'rd';
    return months[m] + ' ' + d + suf + ', ' + y;
  }
  document.querySelectorAll('.doc-date-control').forEach(function (wrap) {
    var input = wrap.querySelector('[data-date-input]');
    var out = wrap.querySelector('[data-date-pretty]');
    if (!input || !out) return;
    function sync() {
      out.textContent = prettyDate(input.value);
    }
    input.addEventListener('input', sync);
    input.addEventListener('change', sync);
    sync();
  });
})();

(function () {
  var root = document.querySelector('[data-desk-calc]');
  if (!root) return;
  var pad = root.querySelector('[data-calc-pad]');
  var screen = root.querySelector('[data-calc-screen]');
  var histEl = root.querySelector('[data-calc-history]');
  if (!pad || !screen) return;
  var cur = '0';
  var acc = null;
  var op = null;
  var fresh = true;
  var history = [];
  function shown(n) {
    if (!isFinite(n)) return 'Error';
    var s = String(Math.round(n * 1e10) / 1e10);
    return s;
  }
  function render() {
    screen.textContent = cur;
  }
  function compute() {
    var b = parseFloat(cur);
    if (acc === null || !op || isNaN(b)) return b;
    if (op === '+') return acc + b;
    if (op === '-') return acc - b;
    if (op === '*') return acc * b;
    if (op === '/') return b === 0 ? NaN : acc / b;
    return b;
  }
  function pushHistory(expr) {
    history.unshift(expr);
    history = history.slice(0, 8);
    if (!histEl) return;
    histEl.innerHTML = history.map(function (row) {
      return '<li>' + row.replace(/</g, '&lt;') + '</li>';
    }).join('');
  }
  root.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-calc]');
    if (!btn) return;
    e.preventDefault();
    var act = btn.getAttribute('data-calc');
    if (act === 'digit') {
      var d = btn.getAttribute('data-digit') || '';
      cur = fresh || cur === '0' ? d : cur + d;
      fresh = false;
      render();
      return;
    }
    if (act === 'dot') {
      if (fresh) {
        cur = '0.';
        fresh = false;
      } else if (cur.indexOf('.') === -1) {
        cur += '.';
      }
      render();
      return;
    }
    if (act === 'clear') {
      cur = '0';
      acc = null;
      op = null;
      fresh = true;
      render();
      return;
    }
    if (act === 'back') {
      if (fresh) return;
      cur = cur.length <= 1 ? '0' : cur.slice(0, -1);
      if (cur === '-') cur = '0';
      render();
      return;
    }
    if (act === 'op') {
      var next = btn.getAttribute('data-op');
      if (!fresh && acc !== null && op) {
        var res = compute();
        pushHistory(shown(acc) + ' ' + op + ' ' + cur + ' = ' + shown(res));
        acc = res;
        cur = shown(res);
      } else {
        acc = parseFloat(cur);
      }
      op = next;
      fresh = true;
      render();
      return;
    }
    if (act === 'eq') {
      if (acc === null || !op) return;
      var result = compute();
      pushHistory(shown(acc) + ' ' + op + ' ' + cur + ' = ' + shown(result));
      cur = shown(result);
      acc = null;
      op = null;
      fresh = true;
      render();
      return;
    }
    if (act === 'copy') {
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(cur);
      }
      return;
    }
    if (act === 'history' && histEl) {
      histEl.hidden = !histEl.hidden;
    }
  });
  function setOpen(open) {
    pad.hidden = !open;
    document.body.classList.toggle('calc-open', open);
    document.querySelectorAll('[data-calc-toggle]').forEach(function (el) {
      el.setAttribute('aria-label', pad.hidden ? 'Open calculator' : 'Close calculator');
      el.classList.toggle('is-on', !pad.hidden);
    });
  }
  document.addEventListener('click', function (e) {
    var t = closestEl(e, '[data-calc-toggle]');
    if (!t) return;
    e.preventDefault();
    var panel = document.querySelector('[data-quick-panel]');
    var scrim = document.querySelector('[data-quick-scrim]');
    if (panel) panel.hidden = true;
    if (scrim) scrim.hidden = true;
    document.body.classList.remove('quick-open');
    setOpen(pad.hidden);
  });
})();

(function () {
  var table = document.querySelector('#lines[data-stock-catalog]');
  var raw = document.getElementById('desk-stock-catalog');
  if (!table || !raw) return;
  var cat = [];
  try { cat = JSON.parse(raw.textContent || '[]'); } catch (e) { return; }
  var box = document.createElement('div');
  box.className = 'pos-suggest stock-line-suggest';
  box.hidden = true;
  document.body.appendChild(box);
  var currentInp = null;
  function esc(s) {
    return String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
  }
  function place(inp) {
    var r = inp.getBoundingClientRect();
    box.style.position = 'fixed';
    box.style.left = Math.max(8, r.left) + 'px';
    box.style.top = (r.bottom + 4) + 'px';
    box.style.width = Math.max(r.width, 240) + 'px';
    box.style.maxWidth = 'min(92vw, 360px)';
    box.style.zIndex = '80';
  }
  function docPriceList() {
    var form = table.closest('form') || document.querySelector('[data-party-book]');
    if (!form) return 'retail';
    var party = form.querySelector('#party_id');
    var book = {};
    try { book = JSON.parse(form.getAttribute('data-party-book') || '{}'); } catch (e) { return 'retail'; }
    var id = party ? String(party.value || '') : '';
    var row = id ? (book[id] || book[String(id)] || null) : null;
    return row && row.price_list === 'wholesale' ? 'wholesale' : 'retail';
  }
  function catalogUnitPrice(p) {
    if (docPriceList() === 'wholesale' && p.wholesale != null && Number(p.wholesale) > 0.0001) {
      return p.wholesale;
    }
    return p.sell;
  }
  function fill(inp, p) {
    var row = inp.closest('tr');
    if (!row) return;
    inp.value = p.name;
    var hid = row.querySelector('input[name^="item_stock_id"]');
    if (hid) hid.value = p.id;
    // Visible textarea or hidden input when Description column is off.
    var desc = row.querySelector('textarea[name^="item_desc"], input[name^="item_desc"]');
    if (desc) desc.value = p.description || '';
    var rate = row.querySelector('[data-line-rate]');
    if (rate) {
      var sell = catalogUnitPrice(p);
      if (sell != null && sell !== '') {
        rate.value = typeof formatMoneyCommas === 'function'
          ? formatMoneyCommas(String(sell), true)
          : String(sell);
      }
    }
    var unitInp = row.querySelector('[data-line-unit]');
    if (unitInp && p.unit) unitInp.value = p.unit;
    var tax = row.querySelector('[data-vat-box]');
    if (tax) {
      tax.checked = !!p.taxed;
      var yn = row.querySelector('[data-vat-yn]');
      if (yn) yn.textContent = p.taxed ? 'Y' : 'N';
    }
    box.hidden = true;
    if (typeof updateLineTotal === 'function') updateLineTotal(row);
    if (rate) rate.dispatchEvent(new Event('input', { bubbles: true }));
    else if (typeof refreshLinesPreview === 'function') refreshLinesPreview();
    else if (typeof updateDocRunningTotals === 'function') updateDocRunningTotals();
  }
  function matchExact(name) {
    var s = String(name || '').trim().toLowerCase();
    if (!s) return null;
    for (var i = 0; i < cat.length; i++) {
      if (String(cat[i].name || '').toLowerCase() === s) return cat[i];
    }
    return null;
  }
  function showFor(inp) {
    currentInp = inp;
    var row = inp.closest('tr');
    var hid = row && row.querySelector('input[name^="item_stock_id"]');
    if (hid) hid.value = '';
    var typed = inp.value.trim();
    var s = typed.toLowerCase();
    if (!s) { box.hidden = true; return; }
    var list = cat.filter(function (p) {
      return String(p.name).toLowerCase().indexOf(s) !== -1 || String(p.sku).toLowerCase().indexOf(s) !== -1;
    }).slice(0, 8);
    var html = list.map(function (p) {
      var unit = catalogUnitPrice(p);
      return '<button type="button" class="pos-opt" data-id="' + p.id + '"><strong>' + esc(p.name) + '</strong><span>' + esc(p.sku || '') + (p.service ? ' · Service' : (p.qty != null ? ' · ' + p.qty + ' left' : '')) + ' · ' + esc(unit) + '</span></button>';
    }).join('');
    var exact = list.some(function (p) { return String(p.name).toLowerCase() === s; });
    if (!exact) {
      html += '<button type="button" class="pos-opt" data-keep="1"><strong>Keep "' + esc(typed) + '"</strong><span>Not in stock. Save this name as typed.</span></button>';
    }
    place(inp);
    box.innerHTML = html;
    box.hidden = false;
  }
  table.addEventListener('input', function (e) {
    if (!e.target.matches('input[name^="item_name"]')) return;
    showFor(e.target);
  });
  table.addEventListener('focusin', function (e) {
    if (e.target.matches('input[name^="item_name"]') && e.target.value.trim()) showFor(e.target);
  });
  // Exact catalog name on blur / Enter → pull saved description without a click.
  table.addEventListener('focusout', function (e) {
    if (!e.target.matches('input[name^="item_name"]')) return;
    var inp = e.target;
    setTimeout(function () {
      if (!box.hidden && currentInp === inp) return;
      var p = matchExact(inp.value);
      if (!p) return;
      var row = inp.closest('tr');
      var desc = row && row.querySelector('textarea[name^="item_desc"], input[name^="item_desc"]');
      var hid = row && row.querySelector('input[name^="item_stock_id"]');
      var needDesc = desc && !String(desc.value || '').trim() && String(p.description || '').trim();
      var needId = hid && !String(hid.value || '').trim();
      if (needDesc || needId) fill(inp, p);
    }, 180);
  });
  table.addEventListener('keydown', function (e) {
    if (e.key !== 'Enter' || !e.target.matches('input[name^="item_name"]')) return;
    var p = matchExact(e.target.value);
    if (!p) return;
    e.preventDefault();
    fill(e.target, p);
  });
  box.addEventListener('mousedown', function (e) {
    e.preventDefault();
  });
  box.addEventListener('click', function (e) {
    var keep = e.target.closest('[data-keep]');
    if (keep) {
      box.hidden = true;
      return;
    }
    var btn = e.target.closest('[data-id]');
    if (!btn || !currentInp) return;
    var p = cat.find(function (x) { return String(x.id) === String(btn.getAttribute('data-id')); });
    if (p) fill(currentInp, p);
  });
  document.addEventListener('click', function (e) {
    if (!box.contains(e.target) && !(currentInp && currentInp.contains(e.target))) box.hidden = true;
  });
  var wrap = table.closest('.lines-wrap');
  if (wrap) {
    wrap.addEventListener('scroll', function () {
      if (currentInp && !box.hidden) place(currentInp);
    });
  }
})();

(function () {
  function closeTutLightbox() {
    var lb = document.querySelector('.tut-lightbox');
    if (!lb) return;
    lb.remove();
    document.body.classList.remove('tut-lightbox-open');
  }
  document.addEventListener('click', function (e) {
    var open = e.target.closest ? e.target.closest('[data-tut-open]') : null;
    if (open) {
      e.preventDefault();
      var img = open.querySelector('img');
      if (!img) return;
      closeTutLightbox();
      var box = document.createElement('div');
      box.className = 'tut-lightbox';
      box.setAttribute('role', 'dialog');
      box.setAttribute('aria-modal', 'true');
      box.setAttribute('aria-label', img.getAttribute('alt') || 'Screenshot');
      var close = document.createElement('button');
      close.type = 'button';
      close.className = 'tut-lightbox-close';
      close.setAttribute('data-tut-close', '');
      close.setAttribute('aria-label', 'Close');
      close.textContent = '\u00d7';
      var big = document.createElement('img');
      big.src = img.currentSrc || img.src;
      big.alt = img.alt || '';
      box.appendChild(close);
      box.appendChild(big);
      document.body.appendChild(box);
      document.body.classList.add('tut-lightbox-open');
      close.focus();
      return;
    }
    if (e.target.classList && e.target.classList.contains('tut-lightbox')) {
      closeTutLightbox();
      return;
    }
    if (e.target.closest && e.target.closest('[data-tut-close]')) {
      e.preventDefault();
      closeTutLightbox();
    }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeTutLightbox();
  });
})();

function toOrderMoveBtns() {
  return '<div class="to-order-move">' +
    '<button class="btn ghost sm to-order-btn" type="button" data-to-move="-1" aria-label="Move up">' +
    '<svg class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m18 15-6-6-6 6"/></svg></button>' +
    '<button class="btn ghost sm to-order-btn" type="button" data-to-move="1" aria-label="Move down">' +
    '<svg class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></button>' +
    '</div>';
}

function toOrderRemoveBtn() {
  return '<button class="btn ghost sm to-order-remove" type="button" data-to-remove aria-label="Remove">' +
    '<svg class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg></button>';
}

function toProfileName(profile, field) {
  return field + '[' + profile + '][]';
}

function buildToOrderExtraRow(profile) {
  profile = profile || 'people';
  var row = document.createElement('div');
  row.className = 'to-order-row';
  row.setAttribute('data-to-order-row', '');
  row.setAttribute('data-to-kind', 'extra');
  row.innerHTML = toOrderMoveBtns() +
    '<input type="hidden" name="' + toProfileName(profile, 'to_kind') + '" value="extra">' +
    '<input type="hidden" name="' + toProfileName(profile, 'to_key') + '" value="">' +
    '<input name="' + toProfileName(profile, 'to_label') + '" value="" placeholder="e.g. Vehicle no" aria-label="Field label">' +
    '<select name="' + toProfileName(profile, 'to_type') + '" aria-label="Field type">' +
    '<option value="text">Short text</option>' +
    '<option value="tel">Phone</option>' +
    '<option value="date">Date</option>' +
    '<option value="number">Number</option>' +
    '<option value="textarea">Long text</option>' +
    '<option value="period">Period (from-to)</option>' +
    '</select>' +
    toOrderRemoveBtn();
  return row;
}

function buildToOrderCoreRow(key, label, profile) {
  profile = profile || 'people';
  var row = document.createElement('div');
  row.className = 'to-order-row';
  row.setAttribute('data-to-order-row', '');
  row.setAttribute('data-to-kind', 'core');
  var esc = function (s) {
    return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
  };
  row.innerHTML = toOrderMoveBtns() +
    '<input type="hidden" name="' + toProfileName(profile, 'to_kind') + '" value="core">' +
    '<input type="hidden" name="' + toProfileName(profile, 'to_key') + '" value="' + esc(key) + '">' +
    '<input type="hidden" name="' + toProfileName(profile, 'to_label') + '" value="' + esc(label) + '">' +
    '<input type="hidden" name="' + toProfileName(profile, 'to_type') + '" value="text">' +
    '<span class="to-order-label">' + esc(label) + '</span>' +
    '<span class="to-order-kind">Usual</span>' +
    toOrderRemoveBtn();
  return row;
}

function syncToCoreSelect(panel) {
  var root = panel || document;
  var used = {};
  root.querySelectorAll('[data-to-order-row][data-to-kind="core"] input[name*="to_key"]').forEach(function (el) {
    used[el.value] = true;
  });
  var sel = root.querySelector('[data-to-add-core]');
  if (!sel) return;
  Array.prototype.forEach.call(sel.options, function (opt) {
    if (!opt.value) return;
    opt.disabled = !!used[opt.value];
  });
}

document.querySelectorAll('[data-to-add-core]').forEach(function (sel) {
  sel.addEventListener('change', function () {
    var key = sel.value;
    if (!key) return;
    var opt = sel.options[sel.selectedIndex];
    var panel = sel.closest('[data-to-tab-panel]');
    var box = panel && panel.querySelector('[data-to-order]');
    var profile = (box && box.getAttribute('data-to-order')) || 'people';
    if (box) box.appendChild(buildToOrderCoreRow(key, opt.textContent || key, profile));
    sel.value = '';
    syncToCoreSelect(panel);
  });
});

function syncLineBuiltinSelect() {
  var sel = document.querySelector('[data-line-add-builtin]');
  var box = document.querySelector('[data-line-col-order]');
  if (!sel || !box) return;
  var used = {};
  box.querySelectorAll('[data-line-col-key]').forEach(function (row) {
    var key = row.getAttribute('data-line-col-key');
    if (key) used[key] = true;
  });
  Array.prototype.forEach.call(sel.options, function (opt) {
    if (!opt.value) return;
    opt.disabled = !!used[opt.value];
  });
}

function buildLineColBuiltinRow(key, label) {
  var row = document.createElement('div');
  row.className = 'to-order-row';
  row.setAttribute('data-to-order-row', '');
  row.setAttribute('data-to-kind', 'core');
  row.setAttribute('data-line-col-key', key);
  row.innerHTML = toOrderMoveBtns() +
    '<input type="hidden" name="line_col_kind[]" value="builtin">' +
    '<input type="hidden" name="line_col_key[]" value="' + escapeHtml(key) + '">' +
    '<input type="hidden" name="line_col_label[]" value="' + escapeHtml(label) + '">' +
    '<span class="to-order-label">' + escapeHtml(label) + '</span>' +
    '<span class="to-order-kind">Column</span>' +
    toOrderRemoveBtn();
  return row;
}

document.querySelectorAll('[data-line-add-builtin]').forEach(function (sel) {
  sel.addEventListener('change', function () {
    var key = sel.value;
    if (!key) return;
    var opt = sel.options[sel.selectedIndex];
    var box = document.querySelector('[data-line-col-order]');
    if (box) box.appendChild(buildLineColBuiltinRow(key, opt.textContent || key));
    sel.value = '';
    syncLineBuiltinSelect();
  });
});
if (document.querySelector('[data-line-col-order]')) syncLineBuiltinSelect();

(function () {
  var tabs = document.querySelector('[data-to-field-tabs]');
  if (!tabs) return;
  tabs.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-to-tab]');
    if (!btn) return;
    var key = btn.getAttribute('data-to-tab');
    tabs.querySelectorAll('[data-to-tab]').forEach(function (b) {
      b.classList.toggle('is-on', b === btn);
    });
    document.querySelectorAll('[data-to-tab-panel]').forEach(function (p) {
      p.hidden = p.getAttribute('data-to-tab-panel') !== key;
    });
  });
})();

function applyToEntityProfile() {
  var sel = document.querySelector('[data-to-entity]');
  if (!sel) return;
  var entity = sel.value || 'person';
  var profile = entity === 'organisation' ? 'organisations' : (entity === 'other' ? 'other' : 'people');
  var labels = { person: 'Client name', organisation: 'Company name', other: 'Name' };
  var nameLab = document.querySelector('[data-to-name-label]');
  if (nameLab) nameLab.textContent = labels[entity] || 'Name';
  document.querySelectorAll('[data-to-profile]').forEach(function (box) {
    var on = box.getAttribute('data-to-profile') === profile;
    box.hidden = !on;
    box.querySelectorAll('input, select, textarea').forEach(function (el) {
      el.disabled = !on;
    });
  });
}

document.addEventListener('change', function (e) {
  if (e.target && e.target.matches('[data-to-entity]')) applyToEntityProfile();
});
if (document.querySelector('[data-to-entity], [data-to-profile]')) {
  applyToEntityProfile();
}

(function () {
  var wrap = document.querySelector('[data-top-search]');
  if (!wrap) return;
  var form = wrap.querySelector('[data-search-form]');
  var input = wrap.querySelector('[data-search-input]');
  var live = wrap.querySelector('[data-search-live]');
  var toggle = wrap.querySelector('[data-search-toggle]');
  var closeBtn = wrap.querySelector('[data-search-close]');
  var timer = 0;
  function apiUrl() {
    var action = (form && form.getAttribute('action')) || 'search.php';
    return action.replace(/search\.php.*$/, 'search_api.php');
  }
  function openSearch() {
    wrap.classList.add('is-open');
    if (input) {
      input.focus();
      input.select();
    }
  }
  function closeSearch() {
    wrap.classList.remove('is-open');
    if (live) {
      live.hidden = true;
      live.innerHTML = '';
    }
  }
  if (toggle) {
    toggle.addEventListener('click', function () {
      if (wrap.classList.contains('is-open')) closeSearch();
      else openSearch();
    });
  }
  if (closeBtn) closeBtn.addEventListener('click', closeSearch);
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeSearch();
  });
  document.addEventListener('click', function (e) {
    if (!wrap.contains(e.target)) {
      if (live) live.hidden = true;
    }
  });
  function renderHits(data) {
    if (!live) return;
    var hits = (data && data.hits) || [];
    if (!hits.length) {
      live.innerHTML = '<p class="muted">No matches. Press Enter to search the full list.</p>';
      live.hidden = false;
      return;
    }
    var html = '<ul>';
    hits.forEach(function (hit) {
      var badge = hit.badge ? '<em>' + String(hit.badge).replace(/</g, '') + '</em>' : '';
      var extra = hit.no_list_nav ? ' data-no-list-nav' : '';
      html += '<li><a href="' + String(hit.href || '#').replace(/"/g, '') + '"' + extra + '><strong>' +
        String(hit.title || '').replace(/</g, '&lt;') + '</strong><span>' +
        String(hit.subtitle || '').replace(/</g, '&lt;') + '</span>' + badge + '</a></li>';
    });
    html += '</ul>';
    live.innerHTML = html;
    live.hidden = false;
  }
  if (input) {
    input.addEventListener('input', function () {
      var q = input.value.trim();
      window.clearTimeout(timer);
      if (q.length < 2) {
        if (live) {
          live.hidden = true;
          live.innerHTML = '';
        }
        return;
      }
      timer = window.setTimeout(function () {
        fetch(apiUrl() + '?q=' + encodeURIComponent(q), { credentials: 'same-origin', cache: 'no-store' })
          .then(function (r) { return r.json(); })
          .then(renderHits)
          .catch(function () {});
      }, 180);
    });
    input.addEventListener('focus', function () {
      wrap.classList.add('is-open');
      if (live && live.innerHTML) live.hidden = false;
    });
  }
})();

document.addEventListener('click', function (e) {
  var btn = closestEl(e, '[data-chart-download]');
  if (!btn) return;
  e.preventDefault();
  var id = btn.getAttribute('data-chart-download');
  var canvas = id ? document.getElementById(id) : null;
  if (!canvas || !canvas.toDataURL) return;
  var tmp = document.createElement('canvas');
  tmp.width = canvas.width || canvas.offsetWidth;
  tmp.height = canvas.height || canvas.offsetHeight;
  var ctx = tmp.getContext('2d');
  if (!ctx) return;
  ctx.fillStyle = '#ffffff';
  ctx.fillRect(0, 0, tmp.width, tmp.height);
  ctx.drawImage(canvas, 0, 0);
  var name = btn.getAttribute('data-chart-file') || (id + '.png');
  tmp.toBlob(function (blob) {
    if (!blob) return;
    var a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = name;
    document.body.appendChild(a);
    a.click();
    a.remove();
  });
});

/** Auto thousands-commas on money amount fields while typing. */
(function moneyCommaInputs() {
  function isMoneyField(el) {
    if (!el || el.disabled || el.readOnly) return false;
    if (el.type === 'number') return false;
    if (el.closest && el.closest('[data-pos-till]') && el.matches('[data-line-qty]')) {
      return false;
    }
    if (el.matches('[data-money-commas], #allocated_amount, #ledger-amount, [data-line-rate], [data-line-total], [data-pos-paid], [data-pos-discount]')) {
      return true;
    }
    if (el.matches('input[name="amount"], input[name="paid"], input[name="fee_amount"], input[name="fee_paid"], input[name="pay_amount"]')) {
      return true;
    }
    return false;
  }
  function allowDecimals(el) {
    var ccy = '';
    try {
      ccy = (typeof docCurrencyCode === 'function' ? docCurrencyCode() : '') || '';
    } catch (e1) {}
    if (ccy === 'UGX' || ccy === 'RWF' || ccy === 'JPY') return false;
    return true;
  }
  function apply(el) {
    if (!isMoneyField(el)) return;
    var start = el.selectionStart;
    var before = el.value;
    var next = formatMoneyCommas(before, allowDecimals(el));
    if (next === before) return;
    var beforeDigits = String(before).replace(/[^\d]/g, '');
    var nextDigits = String(next).replace(/[^\d]/g, '');
    if (beforeDigits !== '' && nextDigits === '') return;
    el.value = next;
    if (typeof start === 'number' && el === document.activeElement) {
      var diff = next.length - before.length;
      var pos = Math.max(0, start + diff);
      try { el.setSelectionRange(pos, pos); } catch (e2) {}
    }
  }
  document.addEventListener('input', function (e) {
    if (e.target && e.target.tagName === 'INPUT') apply(e.target);
  });
  document.addEventListener('blur', function (e) {
    if (e.target && e.target.tagName === 'INPUT') apply(e.target);
  }, true);
  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('input[data-money-commas], #allocated_amount, #ledger-amount, [data-line-rate], [data-line-total]').forEach(apply);
  });
})();

/** Make data-table rows open their item when tapped (actions stay normal). */
(function () {
  function skipTable(table) {
    if (!table || !table.classList || !table.classList.contains('grid')) return true;
    if (table.classList.contains('lines') || table.classList.contains('lines-preview-table') || table.classList.contains('no-row-open')) {
      return true;
    }
    if (table.closest('.document-form, .sheet, .sheet-wrap, .expense-card, [data-pos-root], [data-lines-panel]')) {
      return true;
    }
    return false;
  }

  function linkLabel(a) {
    return String((a.getAttribute('aria-label') || '') + ' ' + (a.getAttribute('title') || '') + ' ' + (a.textContent || ''))
      .replace(/\s+/g, ' ')
      .trim()
      .toLowerCase();
  }

  function hrefOk(href) {
    if (!href) return false;
    var h = String(href).trim();
    if (!h || h === '#' || h.indexOf('javascript:') === 0) return false;
    if (/^(mailto:|tel:|sms:)/i.test(h)) return false;
    return true;
  }

  function isSecondaryAction(a) {
    var label = linkLabel(a);
    var href = String(a.getAttribute('href') || '').toLowerCase();
    if (/\b(view|open)\b/.test(label)) return false;
    if (/\b(delete|void|trash|print|email|message|share|whatsapp|csv|word|export|sell|invoice|receipt|payment|remind|convert|onboard|desk)\b/.test(label)) {
      return true;
    }
    if (href.indexOf('print=1') !== -1) return true;
    if (/document_email\.php|letter_docx\.php|export\.php|desk_mail\.php|whatsapp|wa\.me/.test(href)) return true;
    if (/document_action\.php\?(receive|pay)=/.test(href)) return true;
    if (/action=void|action=delete|action=convert/.test(href)) return true;
    return false;
  }

  function preferScore(a) {
    var label = linkLabel(a);
    var inActions = !!a.closest('td.row-actions, .row-actions');
    if (/\bview\b/.test(label) || label === 'open' || /(^|\s)open(\s|$)/.test(label)) return inActions ? 90 : 100;
    if (!inActions) return 80;
    if (/\bedit\b/.test(label) || /\blead\b/.test(label)) return 60;
    if (!isSecondaryAction(a)) return 40;
    return 0;
  }

  function resolveRowHref(tr) {
    if (!tr) return '';
    var preset = (tr.getAttribute('data-row-href') || '').trim();
    if (hrefOk(preset)) return preset;

    var best = null;
    var bestScore = 0;
    var links = tr.querySelectorAll('a[href]');
    for (var i = 0; i < links.length; i++) {
      var a = links[i];
      var href = a.getAttribute('href');
      if (!hrefOk(href)) continue;
      if (a.closest('form')) continue;
      var score = preferScore(a);
      if (score <= 0) continue;
      if (score > bestScore) {
        bestScore = score;
        best = href;
      }
    }
    return best || '';
  }

  function markRows(root) {
    var scope = root && root.querySelectorAll ? root : document;
    scope.querySelectorAll('table.grid tbody tr').forEach(function (tr) {
      var table = tr.closest('table');
      if (skipTable(table)) {
        tr.removeAttribute('data-row-href');
        tr.removeAttribute('tabindex');
        tr.removeAttribute('role');
        return;
      }
      var href = resolveRowHref(tr);
      if (!href) {
        tr.removeAttribute('data-row-href');
        tr.removeAttribute('tabindex');
        if (tr.getAttribute('role') === 'link') tr.removeAttribute('role');
        return;
      }
      tr.setAttribute('data-row-href', href);
      if (!tr.hasAttribute('tabindex')) tr.setAttribute('tabindex', '0');
      if (!tr.getAttribute('role')) tr.setAttribute('role', 'link');
    });
  }

  function interactiveTarget(el) {
    return !!(el && el.closest && el.closest('a, button, input, select, textarea, label, summary, form, details, .row-actions, td.row-actions'));
  }

  function go(href, newTab) {
    if (!hrefOk(href)) return;
    if (newTab) {
      window.open(href, '_blank', 'noopener');
      return;
    }
    window.location.href = href;
  }

  function onActivate(e, tr) {
    if (!tr || interactiveTarget(e.target)) return;
    var href = tr.getAttribute('data-row-href') || resolveRowHref(tr);
    if (!hrefOk(href)) return;
    e.preventDefault();
    go(href, !!(e.metaKey || e.ctrlKey || e.shiftKey));
  }

  document.addEventListener('click', function (e) {
    if (e.defaultPrevented || e.button !== 0) return;
    var tr = e.target && e.target.closest ? e.target.closest('table.grid tbody tr[data-row-href]') : null;
    if (!tr || skipTable(tr.closest('table'))) return;
    onActivate(e, tr);
  });

  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Enter' && e.key !== ' ') return;
    var tr = e.target;
    if (!tr || !tr.matches || !tr.matches('table.grid tbody tr[data-row-href]')) return;
    if (skipTable(tr.closest('table'))) return;
    e.preventDefault();
    go(tr.getAttribute('data-row-href'), !!(e.metaKey || e.ctrlKey || e.shiftKey));
  });

  function boot() {
    markRows(document);
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
  // Re-mark after filter/search scripts hide/show rows or rewrite markup.
  document.addEventListener('input', function (e) {
    if (e.target && e.target.matches && e.target.matches('[data-table-filter]')) {
      setTimeout(boot, 0);
    }
  });
})();

/**
 * Preserve list page query + mid-page scroll across POST→redirect and edit links.
 * Desk, sales, and admin all load app.js, so one helper covers every portal.
 */
(function listPositionRestore() {
  var STORAGE_KEY = 'vellisys-list-pos';
  var NAV_KEYS = {
    p: 1, sp: 1, ep: 1, cp: 1, dp: 1, ip: 1,
    q: 1, tab: 1, bucket: 1, view: 1, kind: 1, branch: 1,
    range: 1, from: 1, to: 1, status: 1, filter: 1, sort: 1,
    company: 1, category: 1
    // intentionally no "section": Settings uses ?section= as a screen, not a list
    // filter. Copying it onto settings.php would break the Back-to-landing link.
  };
  var EPHEMERAL = {
    edit: 1, add: 1, import: 1, new: 1, template: 1, preview: 1,
    asked: 1, popup: 1, refresh: 1, paid: 1, ok: 1
  };

  function pathName() {
    return location.pathname || '';
  }

  function scriptBase(pathname) {
    var parts = String(pathname || '').split('/');
    return parts[parts.length - 1] || '';
  }

  function readParams(search) {
    try {
      return new URLSearchParams(search || '');
    } catch (e) {
      return new URLSearchParams();
    }
  }

  function listSearch(search) {
    var src = readParams(search);
    var out = new URLSearchParams();
    Object.keys(NAV_KEYS).forEach(function (key) {
      if (!src.has(key)) return;
      var val = String(src.get(key) || '').trim();
      if (val !== '') out.set(key, val);
    });
    return out.toString();
  }

  function hasEphemeral(search) {
    var src = readParams(search);
    return Object.keys(EPHEMERAL).some(function (key) {
      return src.has(key) && String(src.get(key) || '').trim() !== '';
    });
  }

  function scrollYNow() {
    return window.scrollY || window.pageYOffset || document.documentElement.scrollTop || 0;
  }

  function isListLikePage() {
    if (hasEphemeral(location.search)) return false;
    if (document.querySelector('.stock-pager, .pager, [data-list-root]')) return true;
    return document.querySelectorAll('table.grid tbody tr').length >= 2;
  }

  function rowIdFromEl(el) {
    if (!el || !el.closest) return '';
    var row = el.closest('[data-list-row], tr[id^="list-row-"]');
    if (!row) return '';
    var data = row.getAttribute('data-list-row');
    if (data) return String(data);
    var id = row.id || '';
    if (id.indexOf('list-row-') === 0) return id.slice(9);
    return '';
  }

  function rowIdFromHref(href) {
    try {
      var url = new URL(href, location.href);
      var edit = url.searchParams.get('edit');
      if (edit && /^\d+$/.test(edit)) return edit;
      var id = url.searchParams.get('id');
      if (id && /^\d+$/.test(id) && /_(edit|view)\.php$/i.test(url.pathname)) return id;
    } catch (e) {}
    return '';
  }

  function saveState(extra) {
    // Only snapshot real list pages so edit/detail screens do not clobber return targets.
    if (!isListLikePage()) return;
    try {
      var state = {
        path: pathName(),
        base: scriptBase(pathName()),
        search: listSearch(location.search),
        y: Math.max(0, Math.round(scrollYNow())),
        row: (extra && extra.row) || '',
        ts: Date.now()
      };
      if (!state.row && extra && extra.href) state.row = rowIdFromHref(extra.href);
      sessionStorage.setItem(STORAGE_KEY, JSON.stringify(state));
    } catch (e) {}
  }

  function loadState() {
    try {
      var raw = sessionStorage.getItem(STORAGE_KEY);
      if (!raw) return null;
      var state = JSON.parse(raw);
      if (!state || typeof state !== 'object') return null;
      if (state.ts && Date.now() - Number(state.ts) > 30 * 60 * 1000) return null;
      return state;
    } catch (e) {
      return null;
    }
  }

  function clearState() {
    try { sessionStorage.removeItem(STORAGE_KEY); } catch (e) {}
  }

  function compatibleSearch(saved, current) {
    var a = readParams(saved || '');
    var b = readParams(current || '');
    var keys = Object.keys(NAV_KEYS);
    for (var i = 0; i < keys.length; i++) {
      var key = keys[i];
      if (String(a.get(key) || '') !== String(b.get(key) || '')) return false;
    }
    return true;
  }

  function enrichHref(href, anchor) {
    try {
      // Settings Back / home links must stay on the landing URL (no ?section=).
      if (anchor && (anchor.classList.contains('settings-back')
        || anchor.getAttribute('data-settings-home')
        || anchor.hasAttribute('data-no-list-nav'))) {
        return href;
      }
      var url = new URL(href, location.href);
      if (url.origin !== location.origin) return href;
      if (scriptBase(url.pathname) !== scriptBase(pathName())) return href;
      var current = readParams(location.search);
      Object.keys(NAV_KEYS).forEach(function (key) {
        if (url.searchParams.has(key)) return;
        if (!current.has(key)) return;
        var val = String(current.get(key) || '').trim();
        if (val !== '') url.searchParams.set(key, val);
      });
      return url.pathname + (url.search || '') + (url.hash || '');
    } catch (e) {
      return href;
    }
  }

  function cssEscape(value) {
    if (window.CSS && typeof CSS.escape === 'function') return CSS.escape(value);
    return String(value).replace(/[^a-zA-Z0-9_-]/g, '\\$&');
  }

  function ensureHidden(form, name, value) {
    if (!form || !name) return;
    var all = form.querySelectorAll('input[name="' + cssEscape(name) + '"]');
    var node = null;
    for (var i = 0; i < all.length; i++) {
      if (all[i].type === 'hidden') { node = all[i]; break; }
    }
    if (node) {
      if (!node.value) node.value = value;
      node.setAttribute('data-list-nav', '');
      return;
    }
    node = document.createElement('input');
    node.type = 'hidden';
    node.name = name;
    node.value = value;
    node.setAttribute('data-list-nav', '');
    form.appendChild(node);
  }

  function injectListFields(form) {
    if (!form || form.method && String(form.method).toLowerCase() === 'get') return;
    var params = readParams(location.search);
    Object.keys(NAV_KEYS).forEach(function (key) {
      if (!params.has(key)) return;
      var val = String(params.get(key) || '').trim();
      if (val === '') return;
      ensureHidden(form, key, val);
    });
    var state = loadState();
    var returnTo = '';
    if (state && state.base) {
      returnTo = state.base + (state.search ? ('?' + state.search) : '');
    } else {
      returnTo = scriptBase(pathName()) + (listSearch(location.search) ? ('?' + listSearch(location.search)) : '');
    }
    if (returnTo) ensureHidden(form, '_list_return', returnTo);
  }

  function restore() {
    if (hasEphemeral(location.search)) return;
    var state = loadState();
    if (!state) return;
    var here = pathName();
    var base = scriptBase(here);
    if (state.path !== here && state.base !== base) return;
    var currentList = listSearch(location.search);
    var samePage = !state.search || compatibleSearch(state.search, currentList);

    var done = false;
    function apply() {
      if (done) return;
      var row = state.row ? document.getElementById('list-row-' + state.row) : null;
      if (!row && state.row) {
        row = document.querySelector('[data-list-row="' + cssEscape(String(state.row)) + '"]');
      }
      // Prefer the concrete row whenever it is on the rendered page.
      if (row && row.scrollIntoView) {
        try {
          row.scrollIntoView({ block: 'center', behavior: 'auto' });
        } catch (e1) {
          row.scrollIntoView(true);
        }
        done = true;
        clearState();
        return;
      }
      if (!samePage) return;
      if (typeof state.y === 'number' && state.y > 0) {
        window.scrollTo(0, state.y);
        done = true;
        clearState();
      }
    }

    apply();
    window.addEventListener('load', function () {
      setTimeout(apply, 0);
      setTimeout(apply, 120);
    });
    setTimeout(apply, 0);
  }

  document.addEventListener('click', function (e) {
    if (e.defaultPrevented || e.button !== 0) return;
    var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
    if (!a) return;
    var href = a.getAttribute('href') || '';
    if (!href || href.charAt(0) === '#' || href.indexOf('javascript:') === 0) return;
    var row = rowIdFromEl(a) || rowIdFromHref(href);
    // Do not snapshot list scroll when leaving a Settings section via Back -
    // restore must not fight the return to the landing list.
    if (!(a.classList.contains('settings-back') || a.getAttribute('data-settings-home'))) {
      saveState({ row: row, href: href });
    }
    var enriched = enrichHref(href, a);
    if (enriched && enriched !== href && !e.metaKey && !e.ctrlKey && !e.shiftKey && !e.altKey) {
      a.setAttribute('href', enriched);
    }
  }, true);

  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form || form.tagName !== 'FORM') return;
    var row = rowIdFromEl(document.activeElement) || '';
    if (!row) {
      var item = form.querySelector('input[name="item_id"], input[name="branch_id"], input[name="id"]');
      if (item && item.value) row = String(item.value);
    }
    saveState({ row: row });
    injectListFields(form);
  }, true);

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', restore);
  } else {
    restore();
  }
})();

/**
 * Settings section Back: always reach the landing list.
 * Default is a real href to settings.php. Use history.back() only when the
 * previous document is already that landing (so Android/iOS swipe-back and the
 * in-page arrow stay consistent). Never let list-nav reattach ?section=.
 */
(function settingsBackNav() {
  function scriptBase(pathname) {
    var parts = String(pathname || '').split('/');
    return parts[parts.length - 1] || '';
  }

  function isSettingsLandingUrl(url) {
    try {
      if (!url || !/^(admin_)?settings\.php$/.test(scriptBase(url.pathname))) return false;
      var section = String(url.searchParams.get('section') || '').trim();
      return section === '' || section === 'home' || section === 'menu';
    } catch (e) {
      return false;
    }
  }

  function homeFromAnchor(a) {
    var raw = a.getAttribute('data-settings-home') || a.getAttribute('href') || 'settings.php';
    try {
      var url = new URL(raw, location.href);
      url.searchParams.delete('section');
      return url.pathname + (url.search || '') + (url.hash || '');
    } catch (e) {
      return 'settings.php';
    }
  }

  document.addEventListener('click', function (e) {
    if (e.defaultPrevented || e.button !== 0) return;
    if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    var a = e.target && e.target.closest ? e.target.closest('a.settings-back, a[data-settings-home]') : null;
    if (!a) return;
    var home = homeFromAnchor(a);
    // Keep the visible href clean even if something else rewrote it.
    a.setAttribute('href', home);
    var canBack = false;
    try {
      if (window.history.length > 1 && document.referrer) {
        var ref = new URL(document.referrer);
        canBack = ref.origin === location.origin && isSettingsLandingUrl(ref);
      }
    } catch (err) {
      canBack = false;
    }
    if (canBack) {
      e.preventDefault();
      window.history.back();
      return;
    }
    // Otherwise follow the real landing href (direct open / Save / deep link).
  }, true);
})();


/**
 * Records column editor (super admin). Reuses the custom-fields editor rows; the up/down arrows
 * are handled by the shared [data-to-move] handler. X archives saved columns (never deletes).
 */
(function recordsColumnEditor() {
  var list = document.querySelector('[data-rec-list]');
  if (!list) return;
  var usual = document.querySelector('[data-rec-add-usual]');
  var tpl = document.querySelector('[data-rec-template]');
  var empty = document.querySelector('[data-rec-empty]');
  var seq = 0;

  function liveRows() {
    return Array.prototype.filter.call(list.querySelectorAll('[data-rec-row]'), function (row) {
      return !row.classList.contains('is-archived');
    });
  }

  function syncState() {
    var rows = list.querySelectorAll('[data-rec-row]');
    if (empty) empty.hidden = rows.length > 0;
    if (!usual) return;
    var used = {};
    liveRows().forEach(function (row) {
      var inp = row.querySelector('[data-rec-label]');
      if (inp) used[String(inp.value).trim().toLowerCase()] = true;
    });
    Array.prototype.forEach.call(usual.options, function (opt) {
      if (!opt.value) return;
      opt.disabled = !!used[String(opt.getAttribute('data-label') || '').toLowerCase()];
    });
  }

  function showOptions(row) {
    var type = row.querySelector('[data-rec-type]');
    var box = row.querySelector('[data-rec-options]');
    if (type && box) box.hidden = type.value !== 'dropdown';
  }

  function addRow(preset) {
    if (!tpl) return null;
    seq += 1;
    var html = tpl.innerHTML.replace(/__T__/g, 'n' + seq);
    var wrap = document.createElement('div');
    wrap.innerHTML = html.trim();
    var row = wrap.firstElementChild;
    if (!row) return null;
    list.appendChild(row);
    if (preset) {
      var label = row.querySelector('[data-rec-label]');
      var type = row.querySelector('[data-rec-type]');
      var opts = row.querySelector('[data-rec-options] textarea');
      if (label) label.value = preset.label || '';
      if (type && preset.type) type.value = preset.type;
      if (opts) opts.value = preset.options || '';
    }
    showOptions(row);
    syncState();
    var focus = row.querySelector('[data-rec-label]');
    if (focus) focus.focus();
    return row;
  }

  function setArchived(row, on) {
    row.classList.toggle('is-archived', on);
    var flag = row.querySelector('[data-rec-archived]');
    if (flag) flag.value = on ? '1' : '0';
    var restore = row.querySelector('[data-rec-restore]');
    if (restore) restore.hidden = !on;
  }

  if (usual) {
    usual.addEventListener('change', function () {
      var opt = usual.options[usual.selectedIndex];
      if (!opt || !opt.value) return;
      addRow({
        label: opt.getAttribute('data-label') || '',
        type: opt.getAttribute('data-type') || 'text',
        options: opt.getAttribute('data-options') || ''
      });
      usual.value = '';
    });
  }

  var custom = document.querySelector('[data-rec-add-custom]');
  if (custom) {
    custom.addEventListener('click', function (e) {
      e.preventDefault();
      addRow(null);
    });
  }

  list.addEventListener('change', function (e) {
    var row = e.target.closest && e.target.closest('[data-rec-row]');
    if (row && e.target.matches('[data-rec-type]')) showOptions(row);
  });
  list.addEventListener('input', function (e) {
    if (e.target.matches && e.target.matches('[data-rec-label]')) syncState();
  });

  list.addEventListener('click', function (e) {
    var arch = e.target.closest('[data-rec-archive]');
    if (arch) {
      e.preventDefault();
      var row = arch.closest('[data-rec-row]');
      if (!row) return;
      if (row.hasAttribute('data-rec-new')) {
        row.remove();
      } else {
        var name = (row.querySelector('[data-rec-label]') || {}).value || 'this column';
        var msg = 'Archive "' + name + '"? It leaves the table and the forms. Saved data is kept and comes back if you restore the column.';
        if (!window.confirm(msg)) return;
        setArchived(row, true);
      }
      syncState();
      return;
    }
    var rest = e.target.closest('[data-rec-restore]');
    if (rest) {
      e.preventDefault();
      var r = rest.closest('[data-rec-row]');
      if (r) setArchived(r, false);
      syncState();
    }
  });

  syncState();
})();

/**
 * Records: long text and Works Done are tall lists. Enter starts the next "- " item.
 * Other record fields are left alone.
 */
(function recordsWorksDoneBullets() {
  var BULLET = '- ';

  function lineStart(value, pos) {
    return value.lastIndexOf('\n', Math.max(0, pos - 1)) + 1;
  }

  function applyValue(ta, next, caret) {
    var max = parseInt(ta.getAttribute('maxlength') || '0', 10);
    if (max > 0 && next.length > max) return false;
    ta.value = next;
    ta.setSelectionRange(caret, caret);
    return true;
  }

  function ensureBullet(ta) {
    if (ta.value === '') {
      applyValue(ta, BULLET, BULLET.length);
      return;
    }
    var start = ta.selectionStart;
    var end = ta.selectionEnd;
    if (start !== end) return;
    var from = lineStart(ta.value, start);
    var line = ta.value.slice(from, start);
    if (line === '' && start === ta.value.length && ta.value.slice(-1) !== '\n') return;
    if (line.indexOf('-') === 0) return;
    if (line !== '') return;
    applyValue(ta, ta.value.slice(0, start) + BULLET + ta.value.slice(end), start + BULLET.length);
  }

  function insertBulletLine(ta) {
    var start = ta.selectionStart;
    var end = ta.selectionEnd;
    var insert = '\n' + BULLET;
    applyValue(ta, ta.value.slice(0, start) + insert + ta.value.slice(end), start + insert.length);
  }

  function bulletPaste(text) {
    return String(text || '').replace(/\r\n/g, '\n').replace(/\r/g, '\n').split('\n').map(function (line) {
      line = line.replace(/^\s+/, '').replace(/\s+$/, '');
      if (line === '') return '';
      if (/^[-*]\s+/.test(line)) return '- ' + line.replace(/^[-*]\s+/, '');
      if (line === '-' || line === '*') return '- ';
      return '- ' + line;
    }).join('\n');
  }

  function bind(ta) {
    if (ta.getAttribute('data-records-bullets-bound') === '1') return;
    ta.setAttribute('data-records-bullets-bound', '1');
    var sawEnterKey = false;
    ta.addEventListener('focus', function () {
      if (ta.value === '') ensureBullet(ta);
    });
    ta.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter' || e.isComposing || e.ctrlKey || e.metaKey || e.altKey) return;
      e.preventDefault();
      sawEnterKey = true;
      insertBulletLine(ta);
    });
    ta.addEventListener('beforeinput', function (e) {
      if (e.inputType !== 'insertLineBreak' && e.inputType !== 'insertParagraph') return;
      e.preventDefault();
      if (sawEnterKey) return;
      insertBulletLine(ta);
    });
    ta.addEventListener('paste', function (e) {
      var clip = e.clipboardData ? e.clipboardData.getData('text') : '';
      if (!clip || (clip.indexOf('\n') === -1 && clip.indexOf('\r') === -1)) return;
      e.preventDefault();
      var start = ta.selectionStart;
      var end = ta.selectionEnd;
      var chunk = bulletPaste(clip);
      var before = ta.value.slice(0, start);
      if (before !== '' && before.slice(-1) !== '\n' && chunk !== '' && chunk.charAt(0) !== '\n') {
        chunk = '\n' + chunk;
      }
      applyValue(ta, before + chunk + ta.value.slice(end), (before + chunk).length);
    });
  }

  function boot() {
    var nodes = document.querySelectorAll('textarea[data-records-bullets]');
    for (var i = 0; i < nodes.length; i++) bind(nodes[i]);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})();
