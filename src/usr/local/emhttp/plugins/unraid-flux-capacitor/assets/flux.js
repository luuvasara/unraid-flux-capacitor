/* Flux Capacitor: start a check (POST, Unraid's csrf token), wait for it, reload. Everything else is server-rendered. */
(function () {
  'use strict';
  var root = document.getElementById('fc-stack');
  if (!root || root.getAttribute('data-started')) return;
  root.setAttribute('data-started', '1');
  var url = '/plugins/unraid-flux-capacitor/include/action.php';
  var btn = root.querySelector('#fc-run');
  var msg = root.querySelector('#fc-msg');
  function post(data) {
    // urlencoded like Unraid's own $.post (its request check reads csrf_token from the POST body)
    var body = new URLSearchParams(data);
    body.append('csrf_token', root.getAttribute('data-csrf') || '');
    return fetch(url, { method: 'POST', body: body, credentials: 'same-origin' }).then(function (r) { return r.json(); });
  }
  function wait(left) {
    if (msg) msg.textContent = 'Sampling: about ' + Math.max(0, left) + ' s left. Nothing on the server is changed.';
    setTimeout(function () {
      post({ action: 'status' }).then(function (s) {
        if (s.running) wait(left - 3); else location.reload();
      }).catch(function () { if (msg) msg.textContent = 'Could not read the status. Reload the page.'; });
    }, 3000);
  }
  if (btn) btn.addEventListener('click', function () {
    var w = parseInt((root.querySelector('#fc-window') || {}).value || '30', 10);
    btn.disabled = true;
    post({ action: 'run', window: w }).then(function (r) {
      if (r.started || r.running) wait(w + 5);
      else { btn.disabled = false; if (msg) msg.textContent = r.error || 'Could not start.'; }
    }).catch(function () { btn.disabled = false; if (msg) msg.textContent = 'Could not start (reload the page if the session expired).'; });
  });
  var sv = root.querySelector('#fc-psu-save');
  if (sv) sv.addEventListener('click', function () {
    var m = root.querySelector('#fc-psu-msg');
    post({ action: 'psu', model: root.querySelector('#fc-psu-model').value, curve: root.querySelector('#fc-psu-curve').value }).then(function (r) {
      m.textContent = r.saved ? 'Saved. It applies from the next check.' : (r.error || 'Could not save.');
    }).catch(function () { m.textContent = 'Could not save (reload the page if the session expired).'; });
  });
  if (root.querySelector('#fc-running')) wait(30);
})();
