/* Azure Cost — settings screen: connection test, subscription selection, collection control, demo data. */
(function () {
  'use strict';
  var bootEl = document.getElementById('azc-config-boot');
  if (!bootEl) return;
  var B = JSON.parse(bootEl.textContent), T = B.t;
  var byId = function (id) { return document.getElementById(id); };
  var field = function (name) { return document.querySelector('[name="' + name + '"]'); };
  function h(tag, cls, txt) { var e = document.createElement(tag); if (cls) e.className = cls; if (txt != null) e.textContent = txt; return e; }
  // GLPI 11 requires the token on AJAX writes (GLPI 12 checks the origin of the request)
  function csrf() { var m = document.querySelector('meta[property="glpi:csrf_token"]'); return m ? m.getAttribute('content') : ''; }
  function call(body) {
    return fetch(B.admin, { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-Glpi-Csrf-Token': csrf() }, body: JSON.stringify(body) })
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { j._status = r.status; return j; }); });
  }

  // ---------------------------------------------------------------- subscriptions <-> "scopes" field
  var scopes = field('scopes'), box = byId('azc-subs'), hint = byId('azc-subs-hint'), unsaved = byId('azc-unsaved');
  function parts() { return scopes.value.split(',').map(function (x) { return x.trim(); }).filter(Boolean); }
  function boxes() { return Array.prototype.slice.call(box.querySelectorAll('input.azc-sub')); }
  function paintHint() {
    var n = boxes().filter(function (b) { return b.checked; }).length;
    hint.textContent = n ? T.some_hint.replace('%s', n) : T.all_hint;
  }
  function fromField() {
    var cur = parts().map(function (x) { return x.toLowerCase(); });
    boxes().forEach(function (b) { b.checked = cur.indexOf(b.value.toLowerCase()) >= 0; });
    paintHint();
  }
  function toField() {
    var known = boxes().map(function (b) { return b.value.toLowerCase(); });
    var others = parts().filter(function (x) { return known.indexOf(x.toLowerCase()) < 0; });   // typed by hand (billing scopes...)
    var ticked = boxes().filter(function (b) { return b.checked; }).map(function (b) { return b.value; });
    scopes.value = ticked.concat(others).join(', ');
    paintHint(); unsaved.hidden = false; unsaved.textContent = T.unsaved;
  }
  function bind(b) { b.addEventListener('change', toField); }
  boxes().forEach(bind);
  scopes.addEventListener('input', fromField);
  fromField();

  function addSubscription(s) {
    var value = '/subscriptions/' + s.id, found = boxes().filter(function (b) { return b.value.toLowerCase() === value.toLowerCase(); })[0], label;
    if (found) label = found.closest('label');
    else {
      if (!boxes().length) box.textContent = '';
      label = h('label', 'form-check');
      found = h('input', 'form-check-input azc-sub'); found.type = 'checkbox'; found.value = value; bind(found);
      label.appendChild(found); label.appendChild(document.createTextNode(' ')); label.appendChild(h('span', '', s.name));
      label.appendChild(document.createTextNode(' ')); label.appendChild(h('span', 'text-secondary small', s.id));
      label.appendChild(document.createTextNode(' ')); label.appendChild(h('span', 'azc-sub-info small'));
      box.appendChild(label);
    }
    var info = label.querySelector('.azc-sub-info'), enabled = ['Enabled', 'Warned', 'PastDue'].indexOf(s.state) >= 0;
    info.className = 'azc-sub-info small ' + (enabled ? s.costs : 'skipped');
    info.textContent = '— ' + (enabled ? (T['costs_' + s.costs] || s.costs) : T.state_off + ' (' + s.state + ')') + (s.detail ? ' (' + s.detail + ')' : '');
  }

  // ---------------------------------------------------------------- connection test
  var test = byId('azc-test'), result = byId('azc-test-result');
  test.addEventListener('click', function () {
    test.disabled = true; result.hidden = false; result.className = 'mt-2 alert alert-secondary'; result.textContent = T.testing;
    call({ action: 'test', tenant: field('tenant').value, client_id: field('client_id').value, client_secret: field('client_secret').value })
      .then(function (j) {
        if (j.ok) {
          result.className = 'mt-2 alert alert-success'; result.textContent = j.message;
          j.subscriptions.forEach(addSubscription); fromField();
        } else {
          result.className = 'mt-2 alert alert-danger';
          result.textContent = T.failed + (j.stage ? ' (' + (T['stage_' + j.stage] || j.stage) + ')' : '') + ': ' + (j.message || j.error || ('HTTP ' + j._status));
        }
      })
      .catch(function (e) { result.className = 'mt-2 alert alert-danger'; result.textContent = T.failed + ': ' + e.message; })
      .then(function () { test.disabled = false; });
  });

  // ---------------------------------------------------------------- collection control and demonstration data
  var out = byId('azc-act-result');
  Array.prototype.forEach.call(document.querySelectorAll('button.azc-act'), function (b) {
    b.addEventListener('click', function () {
      if (b.dataset.confirm && !window.confirm(T[b.dataset.confirm])) return;
      b.disabled = true;
      call({ action: b.dataset.action, full: !!b.dataset.full, force: !!b.dataset.force }).then(function (j) {
        if (j._status === 200) { window.location.reload(); return; }
        out.className = 'small ms-2 text-danger'; out.textContent = T.error + ': ' + (j.error || ('HTTP ' + j._status)); b.disabled = false;
      }).catch(function (e) { out.className = 'small ms-2 text-danger'; out.textContent = T.error + ': ' + e.message; b.disabled = false; });
    });
  });
})();
