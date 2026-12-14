/* Flux Capacitor: start a check (POST, Unraid's csrf token), show its progress, reload when it ends. The page starts the
 * first check by itself when it opens with no result (#fc-progress[data-auto]); "Run a check" re-runs. Term buttons open
 * their explanation (native popover); this file only places it next to the word and opens it on hover too.
 * Everything else is server-rendered. */
(function () {
  'use strict';
  var root = document.getElementById('fc-stack');
  if (!root || root.getAttribute('data-started')) return;
  root.setAttribute('data-started', '1');
  var url = '/plugins/unraid-flux-capacitor/include/action.php';
  var btn = root.querySelector('#fc-run');
  var msg = root.querySelector('#fc-msg');
  var SAMPLES = root.getAttribute('data-samples') || '';
  function post(data) {
    // urlencoded like Unraid's own $.post (its request check reads csrf_token from the POST body)
    var body = new URLSearchParams(data);
    body.append('csrf_token', root.getAttribute('data-csrf') || '');
    return fetch(url, { method: 'POST', body: body, credentials: 'same-origin' }).then(function (r) { return r.json(); });
  }
  // the background history's on/off switch: saves SAMPLER in the cfg, starts or stops the sampler, then reloads
  var ht = root.querySelector('#fc-hist-toggle');
  if (ht) ht.addEventListener('click', function () {
    ht.disabled = true;
    var hm = root.querySelector('#fc-hist-msg');
    post({ action: 'sampler', on: ht.getAttribute('data-on') }).then(function (r) {
      // the setting not saved, or the sampler did not start or stop: say so instead of showing a state that is not true
      if (r && (r.applied === false || r.saved === false)) {
        ht.disabled = false;
        var act = r.on ? 'start' : 'stop';
        if (hm) hm.textContent = r.saved === false
          ? 'Could not save the setting (is the flash drive full or read-only?)' + (r.applied ? '; the sampler did ' + act + ' for now, until the next reboot' : '; the sampler did not ' + act) + '. Try again.'
          : 'Saved, but the sampler did not ' + act + (r.error ? ': ' + r.error : '') + '. Try again.';
        return;
      }
      location.reload();
    }, function () { ht.disabled = false; if (hm) hm.textContent = 'Could not reach the server (reload the page if the session expired).'; });
  });
  // the progress block: a bar and a line with the time left (updated every second, not a live region); the status
  // line #fc-msg (role=status) is told once at the start and once at the end, so a screen reader is not flooded
  function progress(win, elapsed) {
    var p = root.querySelector('#fc-progress');
    if (!p) {
      p = document.createElement('div'); p.className = 'fc-progress'; p.id = 'fc-progress';
      p.innerHTML = '<progress id="fc-bar" aria-label="Check progress"></progress> <span id="fc-progress-text"></span>';
      root.querySelector('.fc-controls').appendChild(p);
    }
    var bar = p.querySelector('#fc-bar'), txt = p.querySelector('#fc-progress-text');
    var t0 = Date.now() - elapsed * 1000;
    bar.max = win;
    function tick() {
      var e = Math.floor((Date.now() - t0) / 1000), left = win - e;
      bar.value = Math.min(e, win);
      txt.textContent = 'Sampling this server for ' + win + ' s: ' + SAMPLES + '. ' + (left > 0 ? 'About ' + left + ' s left.' : 'Reading the results.') + ' Nothing is changed and no disk is woken.';
    }
    if (msg) msg.textContent = 'A check is running; the result appears here when it ends.';
    tick(); return setInterval(tick, 1000);
  }
  function wait(win, elapsed) {
    if (btn) btn.disabled = true;
    var timer = progress(win, elapsed), polls = 0;
    (function poll() {
      setTimeout(function () {
        post({ action: 'status' }).then(function (s) {
          if (s.running && ++polls < 400) poll();
          else { clearInterval(timer); if (msg) msg.textContent = 'The check ended; loading the result.'; location.reload(); }
        }).catch(function () { clearInterval(timer); if (msg) msg.textContent = 'Could not read the status. Reload the page.'; });
      }, 3000);
    })();
  }
  function start(w, reason) {
    if (btn) btn.disabled = true;
    return post({ action: 'run', window: w, reason: reason }).then(function (r) {
      if (r.started || r.running) wait(w, 0);
      else { if (btn) btn.disabled = false; if (msg) msg.textContent = r.error || 'Could not start.'; }
    }).catch(function () { if (btn) btn.disabled = false; if (msg) msg.textContent = 'Could not start (reload the page if the session expired).'; });
  }
  if (btn) btn.addEventListener('click', function () {
    start(parseInt((root.querySelector('#fc-window') || {}).value || '30', 10), 'manual');
  });
  var pg = root.querySelector('#fc-progress');
  if (pg) {
    var win = parseInt(pg.getAttribute('data-window') || '30', 10), el = parseInt(pg.getAttribute('data-elapsed') || '0', 10);
    if (pg.getAttribute('data-auto')) start(win, 'page'); else wait(win, el);
  }
  var sv = root.querySelector('#fc-psu-save');
  if (sv) sv.addEventListener('click', function () {
    var m = root.querySelector('#fc-psu-msg');
    post({ action: 'psu', model: root.querySelector('#fc-psu-model').value, curve: root.querySelector('#fc-psu-curve').value }).then(function (r) {
      m.textContent = r.saved ? 'Saved. It applies from the next check.' : (r.error || 'Could not save.');
      var src = root.querySelector('#fc-psu-src');
      if (r.saved && r.source && src) { src.textContent = 'The next check uses: ' + r.source + '.'; }
    }).catch(function () { m.textContent = 'Could not save (reload the page if the session expired).'; });
  });

  // the money settings: saved to the cfg, the page reloads so every amount uses them
  var ps = root.querySelector('#fc-price-save');
  if (ps) ps.addEventListener('click', function () {
    var m = root.querySelector('#fc-price-msg');
    post({ action: 'prices', kwh: root.querySelector('#fc-price-kwh').value, per_tb: root.querySelector('#fc-price-tb').value, currency: root.querySelector('#fc-price-cur').value }).then(function (r) {
      if (r.saved) { m.textContent = 'Saved.'; location.reload(); } else { m.textContent = r.error || 'Could not save.'; }
    }).catch(function () { m.textContent = 'Could not save (reload the page if the session expired).'; });
  });

  // Other devices on the UPS: every row as name[] / watts[] pairs (empty rows are skipped by the server), then reload
  var os = root.querySelector('#fc-other-save');
  if (os) os.addEventListener('click', function () {
    var m = root.querySelector('#fc-other-msg');
    var pairs = [['action', 'other']];
    Array.prototype.forEach.call(root.querySelectorAll('.fc-other-t tbody tr'), function (tr) {
      pairs.push(['name[]', tr.querySelector('.fc-other-name').value], ['watts[]', tr.querySelector('.fc-other-w').value]);
    });
    post(pairs).then(function (r) {
      if (r.saved) { m.textContent = 'Saved.'; location.reload(); } else { m.textContent = r.error || 'Could not save.'; }
    }).catch(function () { m.textContent = 'Could not save (reload the page if the session expired).'; });
  });

  // copy buttons next to commands: the Clipboard API needs https or localhost; Unraid is often plain http on the LAN,
  // so a hidden textarea and execCommand('copy') are the fallback. The button says whether it worked.
  root.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('.fc-copy'); if (!b) return;
    var code = b.parentNode.querySelector('code'); if (!code) return;
    var text = code.textContent;
    function done(ok) { b.textContent = ok ? 'Copied' : 'Select and copy by hand'; setTimeout(function () { b.textContent = 'Copy'; }, 2500); }
    if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(function () { done(true); }, function () { done(false); }); return; }
    var t = document.createElement('textarea'); t.value = text; t.setAttribute('readonly', ''); t.style.position = 'fixed'; t.style.opacity = '0';
    document.body.appendChild(t); t.select(); var ok = false; try { ok = document.execCommand('copy'); } catch (x) { ok = false; }
    document.body.removeChild(t); done(ok);
  });

  // term explanations: <button class="fc-term" popovertarget="fc-tip-ID"> + <div popover id="fc-tip-ID">. The browser
  // opens and closes them (click, tap, Enter/Space, Esc, click outside); here they are placed under the word and also
  // opened while the pointer rests on it. Without JS the browser shows them centred; the glossary below has the same text.
  var anchor = null, hoverTimer = null, hoverOpen = null;
  function place(tip) {
    if (!anchor) return;
    var r = anchor.getBoundingClientRect(), w = Math.min(440, window.innerWidth - 16);
    tip.style.width = w + 'px'; tip.style.margin = '0';
    var left = Math.max(8, Math.min(r.left, window.innerWidth - w - 8));
    var top = r.bottom + 6, h = tip.offsetHeight;
    if (top + h > window.innerHeight - 8 && r.top - h - 6 > 8) top = r.top - h - 6;
    tip.style.left = left + 'px'; tip.style.top = Math.max(8, top) + 'px';
  }
  root.querySelectorAll('.fc-tip').forEach(function (tip) {
    tip.addEventListener('toggle', function (e) { if (e.newState === 'open') place(tip); });
  });
  root.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('.fc-term'); if (b) { anchor = b; hoverOpen = null; }
    var a = e.target.closest && e.target.closest('.fc-tip a[href^="#fc-g-"]');
    if (a) { var g = root.querySelector('details.fc-gloss'); if (g) g.open = true; var t = a.closest('.fc-tip'); if (t && t.hidePopover) t.hidePopover(); }
  });
  root.addEventListener('focusin', function (e) { var b = e.target.closest && e.target.closest('.fc-term'); if (b) anchor = b; });
  function tipOf(b) { return document.getElementById(b.getAttribute('popovertarget')); }
  root.addEventListener('mouseover', function (e) {
    var b = e.target.closest && e.target.closest('.fc-term'); if (!b) return;
    clearTimeout(hoverTimer);
    hoverTimer = setTimeout(function () {
      var t = tipOf(b); if (!t || !t.showPopover) return;
      anchor = b;
      if (t.matches(':popover-open')) { place(t); return; }
      t.showPopover(); hoverOpen = t;
    }, 350);
  });
  root.addEventListener('mouseout', function (e) {
    var b = e.target.closest && e.target.closest('.fc-term'); if (!b) return;
    clearTimeout(hoverTimer);
    var t = tipOf(b);
    // a tooltip opened by hover closes when the pointer leaves the word, unless it moved into the tooltip itself
    setTimeout(function () {
      if (t && hoverOpen === t && !t.matches(':hover') && t.matches(':popover-open')) { t.hidePopover(); hoverOpen = null; }
    }, 300);
  });
  document.addEventListener('mouseout', function (e) {
    var t = e.target.closest && e.target.closest('.fc-tip');
    if (t && t === hoverOpen && !(e.relatedTarget && t.contains(e.relatedTarget))) {
      setTimeout(function () { if (hoverOpen === t && !t.matches(':hover') && t.matches(':popover-open')) { t.hidePopover(); hoverOpen = null; } }, 300);
    }
  });
})();

/* the result layout (LayoutE.php) behaviour, next to the plugin's assets/flux.js (which keeps the run button, the progress, the
 * term popovers and the copy buttons):
 *  - a waterfall part button (aria-pressed) filters the cause table to that part's rows, scrolls the table into view
 *    and says so in the status line; pressing it again, or "Show all causes", lists every cause again;
 *  - each cause row's button opens the full finding below it (WAI-ARIA APG disclosure: aria-expanded + aria-controls);
 *  - the column headers sort the table (aria-sort on the header). */
(function () {
  'use strict';
  var root = document.getElementById('fc-stack');
  var t = document.getElementById('fe-t');
  if (!root || !t) return;
  var txt = document.getElementById('fe-filter-txt');
  var all = document.getElementById('fe-all');
  var groups = function () { return Array.prototype.slice.call(t.querySelectorAll('tbody.fe-g')); };
  var total = groups().length;
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  function filter(part, label) {
    var n = 0;
    groups().forEach(function (g) { var on = !part || g.getAttribute('data-part') === part; g.hidden = !on; if (on) n++; });
    root.querySelectorAll('button.fe-part').forEach(function (b) { b.setAttribute('aria-pressed', part && b.getAttribute('data-part') === part ? 'true' : 'false'); });
    txt.textContent = part ? 'Showing ' + n + ' of ' + total + ' causes: ' + label + '.' : 'All ' + total + ' causes.';
    all.hidden = !part;
  }
  root.addEventListener('click', function (e) {
    var p = e.target.closest('button.fe-part');
    if (p) {
      var on = p.getAttribute('aria-pressed') === 'true';
      filter(on ? null : p.getAttribute('data-part'), p.firstChild.textContent.trim());
      if (!on) document.getElementById('fe-t-h').scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'start' });
      return;
    }
    if (e.target.closest('#fe-all')) { filter(null); return; }
    var x = e.target.closest('button.fe-x');
    if (x) {
      var open = x.getAttribute('aria-expanded') !== 'true';
      x.setAttribute('aria-expanded', open ? 'true' : 'false');
      document.getElementById(x.getAttribute('aria-controls')).hidden = !open;
    }
  });
  t.querySelectorAll('thead button[data-sort]').forEach(function (b) {
    b.addEventListener('click', function () {
      var th = b.closest('th'), col = +b.getAttribute('data-sort'), num = b.getAttribute('data-type') === 'num';
      var dir = th.getAttribute('aria-sort') === 'ascending' ? 'descending' : 'ascending';
      t.querySelectorAll('thead th').forEach(function (h) { h.removeAttribute('aria-sort'); });
      th.setAttribute('aria-sort', dir);
      groups().sort(function (a, c) {
        var x = a.rows[0].cells[col].getAttribute('data-v'), y = c.rows[0].cells[col].getAttribute('data-v');
        var r = num ? (+x) - (+y) : x.localeCompare(y);
        return dir === 'ascending' ? r : -r;
      }).forEach(function (g) { t.appendChild(g); });
    });
  });
}());
