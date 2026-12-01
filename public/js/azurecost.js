/* Azure Cost panel (GLPI plugin). No dependencies; strings and URLs come from #azc-boot. */
(function () {
  'use strict';
  var bootEl = document.getElementById('azc-boot');
  if (!bootEl) return;
  var B = JSON.parse(bootEl.textContent), T = B.t;
  var $ = function (id) { return document.getElementById('azc-' + id); };
  var NS = 'http://www.w3.org/2000/svg';
  var currency = 'USD';

  // ------------------------------------------------------------------ helpers
  function t(key) {
    var args = arguments, i = 1;
    return String(T[key] == null ? key : T[key]).replace(/%%|%s/g, function (m) { return m === '%%' ? '%' : (i < args.length ? args[i++] : ''); });
  }
  function money(v) {
    try { return new Intl.NumberFormat(B.locale, { style: 'currency', currency: currency }).format(v); }
    catch (e) { return currency + ' ' + Number(v).toFixed(2); }
  }
  function num(v, d) { return new Intl.NumberFormat(B.locale, { minimumFractionDigits: d, maximumFractionDigits: d }).format(v); }
  function iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
  function parse(s) { return new Date(Number(s.slice(0, 4)), Number(s.slice(5, 7)) - 1, Number(s.slice(8, 10) || 1)); }
  function dateTxt(s) { return s ? new Intl.DateTimeFormat(B.locale).format(parse(s)) : '—'; }
  function dayTxt(s) { return new Intl.DateTimeFormat(B.locale, { day: '2-digit', month: '2-digit' }).format(parse(s)); }
  function monthTxt(k) { return new Intl.DateTimeFormat(B.locale, { month: '2-digit', year: '2-digit' }).format(parse(k)); }
  function signed(v) { return (v >= 0 ? '+' : '−') + money(Math.abs(v)); }
  function pctTxt(p) { return p == null ? '—' : (p >= 0 ? '+' : '−') + num(Math.abs(p), 1) + '%'; }
  function svgEl(tag, attrs, txt) {
    var e = document.createElementNS(NS, tag);
    for (var k in attrs) e.setAttribute(k, attrs[k]);
    if (txt != null) e.textContent = txt;
    return e;
  }
  function h(tag, cls, txt) { var e = document.createElement(tag); if (cls) e.className = cls; if (txt != null) e.textContent = txt; return e; }
  function td(txt, cls) { return h('td', cls, txt); }
  function empty(target, msg) { target.textContent = ''; target.appendChild(h('p', 'azc-empty', msg || t('no_data'))); }
  function table(headers, numeric) {
    var tb = h('table', 'azc-tab'), r = tb.createTHead().insertRow();
    headers.forEach(function (x, i) { r.appendChild(h('th', numeric.indexOf(i) >= 0 ? 'azc-num' : '', x)); });
    tb.createTBody();
    return tb;
  }
  function get(route, params) {
    var q = new URLSearchParams(params || {}); q.set('r', route);
    return fetch(B.data + '?' + q.toString(), { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then(function (r) {
      if (!r.ok) throw new Error('HTTP ' + r.status);
      return r.json();
    });
  }
  // GLPI 11 requires the token on AJAX writes (GLPI 12 checks the origin of the request)
  function csrf() { var m = document.querySelector('meta[property="glpi:csrf_token"]'); return m ? m.getAttribute('content') : ''; }
  function post(body) {
    return fetch(B.save, { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-Glpi-Csrf-Token': csrf() }, body: JSON.stringify(body) })
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { if (!r.ok) throw new Error(j.error || ('HTTP ' + r.status)); }); })
      .then(load)
      .catch(function (e) { showError(t('save_failed', e.message)); });
  }
  function scope() { return { subscription: $('subscription').value, provider: $('provider').value, currency: $('currency').value }; }
  function period() { return Object.assign({ from: $('from').value, to: $('to').value }, scope()); }
  // refills a filter keeping its first option ("all") and, when still offered, the chosen value
  function options(sel, list) {
    var key = JSON.stringify(list);
    if (sel.dataset.list === key) return;
    var chosen = sel.value;
    sel.dataset.list = key; sel.length = 1;
    list.forEach(function (i) { var o = h('option', '', i.name); o.value = i.k; sel.appendChild(o); });
    sel.value = chosen;
    if (sel.selectedIndex < 0) sel.value = '';
  }
  function same(x) { return { k: x, name: x }; }
  var fieldSeq = 0;
  function input(type, cls, label, value) {
    var i = h('input', 'form-control form-control-sm' + (cls ? ' ' + cls : '')); i.type = type; i.setAttribute('aria-label', label); i.title = label;
    i.name = 'azc-f' + (++fieldSeq);
    if (type === 'number') { i.step = '0.01'; i.min = '0'; }
    if (value != null) i.value = value;
    return i;
  }
  function button(label, cls) { var b = h('button', 'btn btn-sm ' + (cls || 'btn-primary'), label); b.type = 'submit'; return b; }

  // ------------------------------------------------------------------ charts
  function columns(target, items, label, dual, legendKey) {
    target.textContent = '';
    if (!items.length) { empty(target); return; }
    var W = 800, H = 240, mL = 68, mB = 26, mT = 8;
    var max = Math.max.apply(null, items.map(function (i) { return Math.max(i.v || 0, i.b || 0); })) || 1;
    var svg = svgEl('svg', { viewBox: '0 0 ' + W + ' ' + H, role: 'img' });
    var card = target.closest ? target.closest('section') : null, head = card ? card.querySelector('h3') : null;
    if (head) { if (!head.id) head.id = 'azc-h-' + (target.id || 'chart'); svg.setAttribute('aria-labelledby', head.id); }
    for (var g = 0; g <= 4; g++) {
      var y = mT + (H - mT - mB) * (1 - g / 4);
      svg.appendChild(svgEl('line', { x1: mL, x2: W, y1: y, y2: y, 'class': 'azc-axis' }));
      svg.appendChild(svgEl('text', { x: mL - 6, y: y + 4, 'text-anchor': 'end' }, num(max * g / 4, 2)));
    }
    var w = (W - mL) / items.length, step = Math.ceil(items.length / 12);
    items.forEach(function (it, i) {
      var sub = dual ? [[it.b, 'azc-col2', t('prev_year')], [it.v, 'azc-col', t('current').toLowerCase()]] : [[it.v, 'azc-col', '']];
      sub.forEach(function (s, j) {
        var h2 = (H - mT - mB) * (s[0] || 0) / max, width = w * 0.8 / sub.length;
        var r = svgEl('rect', { x: mL + i * w + w * 0.1 + j * width, y: H - mB - h2, width: Math.max(width, 1), height: h2, 'class': s[1] });
        r.appendChild(svgEl('title', {}, label(it.k) + (s[2] ? ' (' + s[2] + ')' : '') + ' — ' + money(s[0] || 0)));
        svg.appendChild(r);
      });
      if (i % step === 0) svg.appendChild(svgEl('text', { x: mL + i * w + w / 2, y: H - 8, 'text-anchor': 'middle' }, label(it.k)));
    });
    target.appendChild(svg);
    var legend = h('p', 'azc-legend');
    if (dual) legend.textContent = t('legend_dual', currency);
    else {
      var total = items.reduce(function (a, i) { return a + (i.v || 0); }, 0), peak = items.reduce(function (a, i) { return (i.v || 0) > (a.v || 0) ? i : a; }, items[0]);
      legend.textContent = t(legendKey, currency, money(total), money(total / items.length), label(peak.k), money(peak.v));
    }
    target.appendChild(legend);
  }

  function bars(target, items) {
    target.textContent = '';
    if (!items.length) { empty(target); return; }
    var max = items[0].v || 1;
    items.forEach(function (it) {
      var line = h('div', 'azc-bar'), track = h('span', 'azc-track'), fill = h('span', 'azc-fill');
      var name = h('span', 'azc-name', it.k); name.title = it.k;
      fill.style.width = Math.max(100 * it.v / max, 0.5) + '%'; track.appendChild(fill);
      line.appendChild(name); line.appendChild(track); line.appendChild(h('span', 'azc-val', money(it.v))); target.appendChild(line);
    });
  }

  function spark(values) {
    var W = 96, H = 26, max = Math.max.apply(null, values), min = Math.min.apply(null, values), d = (max - min) || 1;
    var pts = values.map(function (v, i) { return (2 + i * (W - 4) / Math.max(values.length - 1, 1)).toFixed(1) + ',' + (H - 3 - (H - 6) * (v - min) / d).toFixed(1); });
    var svg = svgEl('svg', { viewBox: '0 0 ' + W + ' ' + H, 'class': 'azc-spark', 'aria-hidden': 'true' });
    svg.appendChild(svgEl('polyline', { points: pts.join(' ') }));
    var last = pts[pts.length - 1].split(',');
    svg.appendChild(svgEl('circle', { cx: last[0], cy: last[1], r: 2.5 }));
    return svg;
  }

  // ------------------------------------------------------------------ components
  function variationTable(target, items) {
    target.textContent = '';
    if (!items.length) { empty(target, t('no_compare')); return; }
    var tb = table([t('cm_name'), t('previous'), t('current'), t('change'), '%'], [1, 2, 3, 4]), b = tb.tBodies[0];
    items.forEach(function (i) {
      var r = b.insertRow(), cls = 'azc-num' + (i.delta > 0 ? ' azc-up' : (i.delta < 0 ? ' azc-down' : ''));
      var n = td(i.k); n.title = i.k; r.appendChild(n);
      r.appendChild(td(money(i.previous), 'azc-num')); r.appendChild(td(money(i.current), 'azc-num'));
      r.appendChild(td(signed(i.delta), cls)); r.appendChild(td(i.pct == null ? t('new') : pctTxt(i.pct), cls));
    });
    target.appendChild(tb);
  }

  function trendTable(target, trend) {
    target.textContent = '';
    if (!trend.items.length) { empty(target, t('no_history')); return; }
    var tb = table([t('cm_name'), t('n_months', trend.months.length), t('last_month'), t('vs_previous')], [2, 3]), b = tb.tBodies[0];
    trend.items.forEach(function (i) {
      var r = b.insertRow(), n = td(i.k); n.title = i.k; r.appendChild(n);
      var c = h('td'); c.appendChild(spark(i.series));
      c.title = trend.months.map(function (m, k) { return monthTxt(m) + ': ' + money(i.series[k]); }).join('\n'); r.appendChild(c);
      r.appendChild(td(money(i.last), 'azc-num'));
      r.appendChild(td(pctTxt(i.pct), 'azc-num' + (i.pct > 0 ? ' azc-up' : (i.pct < 0 ? ' azc-down' : ''))));
    });
    target.appendChild(tb);
  }

  function paintCoverage(target, items) {
    target.textContent = '';
    if (!items.length) { empty(target, t('no_subscriptions')); return; }
    var tb = table([t('subscription'), t('status'), t('last_cost_day'), t('last_ok'), t('note')], []), b = tb.tBodies[0];
    items.forEach(function (i) {
      var r = b.insertRow(), c = h('td'); c.appendChild(h('span', 'azc-badge ' + i.status, t('st_' + i.status)));
      r.appendChild(td(i.subscription)); r.appendChild(c); r.appendChild(td(dateTxt(i.last_day))); r.appendChild(td(i.last_ok || '—'));
      var note = h('td'); note.appendChild(document.createTextNode(i.reason || (i.status === 'empty' ? t('empty_note') : '')));
      ['resources', 'tags', 'amortized', 'advisor', 'inventory'].forEach(function (k) {
        var e = (i.extras || {})[k];
        if (e) note.appendChild(h('div', 'azc-extra' + (e.error ? ' failed' : ''), t('ex_' + k) + ': ' + (e.error || t('cs_ok'))));
      });
      r.appendChild(note);
    });
    target.appendChild(tb);
  }

  function paintCollections(target, items) {
    target.textContent = '';
    if (!items.length) { empty(target, t('no_collections')); return; }
    var tb = table(['#', t('col_start'), t('col_end'), t('status'), t('rows'), t('error')], [4]), b = tb.tBodies[0];
    items.forEach(function (i) {
      var r = b.insertRow(); r.appendChild(td(String(i.id)));
      r.appendChild(td(i.date_start || '')); r.appendChild(td(i.date_end || t('cs_running')));
      r.appendChild(td(T['cs_' + i.status] || i.status || '')); r.appendChild(td(i.row_count == null ? '—' : String(i.row_count), 'azc-num')); r.appendChild(td(i.error || ''));
    });
    target.appendChild(tb);
  }

  function line(target, label, value) { var l = h('div', 'azc-line'); l.appendChild(h('span', '', label)); l.appendChild(h('strong', '', value)); target.appendChild(l); }

  function commitmentForm(c) {
    var fm = h('form', 'azc-inline'), name = input('text', 'azc-wide', t('cm_name'), c ? c.name : ''), amount = input('number', '', t('cm_amount'), c ? c.amount : '');
    var start = input('date', '', t('cm_start'), c && c.start_set ? c.start : ''), end = input('date', '', t('cm_end'), c ? (c.end || '') : '');
    name.placeholder = t('cm_name'); amount.placeholder = t('cm_amount'); name.required = true; amount.required = true;
    var save = button(c ? t('save') : t('add'));
    [name, amount, start, end, save].forEach(function (x) { fm.appendChild(x); });
    fm.addEventListener('submit', function (e) {
      e.preventDefault(); save.disabled = true;
      post({ action: 'commitment', id: c ? c.id : 0, name: name.value, amount: amount.value, start: start.value, end: end.value }).then(function () { save.disabled = false; if (!c) fm.reset(); });
    });
    if (c) {
      var del = h('button', 'btn btn-sm btn-outline-danger', t('remove')); del.type = 'button';
      del.addEventListener('click', function () { if (window.confirm(t('cm_confirm'))) post({ action: 'commitment_delete', id: c.id }); });
      fm.appendChild(del);
    }
    return fm;
  }

  function paintCommitments(target, list) {
    if (target.contains(document.activeElement)) return;   // do not overwrite what is being typed
    target.textContent = '';
    if (!list.length) target.appendChild(h('p', 'azc-empty', t('cm_none')));
    list.forEach(function (c) {
      var box = h('div', 'azc-item ' + c.status), head = h('div', 'azc-item-head');
      head.appendChild(h('strong', '', c.name)); head.appendChild(h('span', 'azc-badge ' + c.status, t('cm_' + c.status))); box.appendChild(head);
      var track = h('div', 'azc-track'), fill = h('span', 'azc-fill'); fill.style.width = Math.min(Math.max(c.pct, 0), 100) + '%'; track.appendChild(fill); box.appendChild(track);
      var g = h('div', 'azc-grid');
      line(g, t('cm_amount'), money(c.amount));
      line(g, t('cm_consumed'), money(c.consumed) + ' (' + num(c.pct, 1) + '%)');
      line(g, t('cm_balance'), money(c.balance));
      line(g, t('cm_term'), c.start_set ? t('cm_term_val', dateTxt(c.start), c.end ? dateTxt(c.end) : t('cm_no_end')) + (c.months ? ' ' + t('cm_term_months', c.months) : '') : t('cm_no_start'));
      line(g, t('cm_average', c.average_months), money(c.monthly_average));
      if (c.contract) { var cl = h('div', 'azc-line'), ca = h('a', '', c.contract); ca.href = c.contract_url; cl.appendChild(h('span', '', t('cm_contract'))); cl.appendChild(h('strong')).appendChild(ca); g.appendChild(cl); }
      line(g, t('cm_runs_out'), c.balance <= 0 ? t('cm_already') : (c.runs_out ? dateTxt(c.runs_out) : '—'));
      if (c.slack_at_end != null) line(g, c.slack_at_end >= 0 ? t('cm_surplus') : t('cm_shortfall'), money(Math.abs(c.slack_at_end)));
      box.appendChild(g);
      box.appendChild(h('p', 'azc-item-text', (c.start_set ? '' : t('cm_warn_start', dateTxt(c.start)) + ' ') + t('cm_explain')));
      if (B.canEdit) box.appendChild(commitmentForm(c));
      target.appendChild(box);
    });
    if (B.canEdit) {
      var add = h('div', 'azc-item'); add.appendChild(h('div', 'azc-item-head')).appendChild(h('strong', '', t('cm_new')));
      add.appendChild(commitmentForm(null)); target.appendChild(add);
    }
  }

  function paintBudgets(target, items) {
    if (target.contains(document.activeElement)) return;
    target.textContent = '';
    items.forEach(function (o) {
      var name = o.k === '*' ? t('bg_total') : o.name;
      var box = h('div', 'azc-item ' + o.status), head = h('div', 'azc-item-head');
      head.appendChild(h('strong', '', name)); head.appendChild(h('span', 'azc-badge ' + o.status, t('bg_' + o.status))); box.appendChild(head);
      if (o.target) {
        var track = h('div', 'azc-track'), fill = h('span', 'azc-fill'), mark = h('span', 'azc-mark');
        fill.style.width = Math.min(o.pct, 100) + '%'; track.appendChild(fill);
        mark.style.left = Math.min(o.pct_projection, 100) + '%'; mark.title = t('bg_projection', money(o.projection)); track.appendChild(mark); box.appendChild(track);
      }
      box.appendChild(h('div', 'azc-item-text', t('bg_spent', money(o.spent)) + (o.target ? ' ' + t('bg_of', money(o.target), num(o.pct, 1)) : '') +
        ' · ' + t('bg_projection', money(o.projection)) + (o.target ? ' (' + num(o.pct_projection, 0) + '%)' : '')));
      if (B.canEdit) {
        var fm = h('form', 'azc-inline'), i = input('number', '', t('bg_target') + ' — ' + name, o.target || ''), b = button(t('save'));
        i.placeholder = t('bg_target');
        fm.appendChild(i); fm.appendChild(b);
        fm.addEventListener('submit', function (e) { e.preventDefault(); b.disabled = true; post({ action: 'budget', subscription: o.k, amount: i.value }).then(function () { b.disabled = false; }); });
        box.appendChild(fm);
      }
      target.appendChild(box);
    });
  }

  // ------------------------------------------------------------------ views
  function vOverview() {
    return get('data', period()).then(function (d) {
      currency = d.currency;
      $('k-total').textContent = money(d.total);
      $('k-average').textContent = d.days ? money(d.total / d.days) : '—';
      var months = d.by_month, today = new Date(), thisMonth = iso(today).slice(0, 7);
      var cur = months.filter(function (m) { return m.k === thisMonth; })[0], prev = months.filter(function (m) { return m.k < thisMonth; }).pop();
      $('k-projection').textContent = '—'; $('k-projection-s').textContent = ''; $('k-change').textContent = '—'; $('k-change-s').textContent = '';
      if (cur) {
        var daysInMonth = new Date(today.getFullYear(), today.getMonth() + 1, 0).getDate();
        var proj = Math.max(cur.v / Math.max(today.getDate() - 1, 1) * daysInMonth, cur.v);   // the current day is usually incomplete
        $('k-projection').textContent = money(proj); $('k-projection-s').textContent = t('accumulated', money(cur.v));
        if (prev && prev.v) { $('k-change').textContent = pctTxt((proj / prev.v - 1) * 100); $('k-change-s').textContent = t('proj_vs', monthTxt(prev.k), money(prev.v)); }
      }
      var cm = d.commitments || [];
      $('kpi-balance').hidden = !cm.length;
      if (cm.length) {
        var bal = cm.reduce(function (a, c) { return a + c.balance; }, 0), amt = cm.reduce(function (a, c) { return a + c.amount; }, 0), used = cm.reduce(function (a, c) { return a + c.consumed; }, 0);
        $('k-balance').textContent = money(bal);
        $('k-balance-s').textContent = t('consumed_of', num(amt ? used / amt * 100 : 0, 1), money(amt)) + (cm.length > 1 ? ' · ' + t('cm_total', cm.length) : '');
      }
      columns($('g-day'), d.by_day, dayTxt, false, 'legend_day');
      columns($('g-month'), d.by_month, monthTxt, false, 'legend_month');
      var a = d.alerts, box = $('alerts'); box.textContent = '';
      function chip(txt, cls, href) { var c = h('a', 'azc-chip ' + cls, txt); c.href = href; box.appendChild(c); }
      if (!a) { box.hidden = true; return; }
      if (a.budget_over) chip(t('al_over', a.budget_over), 'over', '#budget');
      if (a.commitment === 'depleted') chip(t('al_depleted'), 'over', '#budget');
      else if (a.commitment === 'risk') chip(t('al_risk'), 'risk', '#budget');
      if (a.budget_risk) chip(t('al_proj', a.budget_risk), 'risk', '#budget');
      if (a.collection_problems) chip(t('al_coll', a.collection_problems), 'error', '#collection');
      if (a.annual_savings) chip(t('al_adv', money(a.annual_savings)), 'info', '#savings');
      box.hidden = !box.children.length;
    });
  }

  function vDetail() {
    return get('detail', period()).then(function (d) {
      currency = d.currency; bars($('g-service'), d.by_service); bars($('g-subscription'), d.by_subscription); bars($('g-group'), d.by_group);
    });
  }

  function vVariation() {
    return get('variation', scope()).then(function (d) {
      currency = d.currency; var v = d.month;
      $('var-period').textContent = t('var_period', dateTxt(v.current[0]), dateTxt(v.current[1]), dateTxt(v.previous[0]), dateTxt(v.previous[1]));
      variationTable($('v-service'), v.service); variationTable($('v-subscription'), v.subscription);
      trendTable($('t-service'), d.services); trendTable($('t-group'), d.groups);
      columns($('g-yearly'), d.yearly.map(function (x) { return { k: x.k, v: x.current, b: x.previous }; }), monthTxt, true);
      var tb = table([t('month'), t('prev_year_h'), t('current'), t('change'), '%'], [1, 2, 3, 4]), b = tb.tBodies[0];
      d.yearly.forEach(function (x) {
        var r = b.insertRow(), cls = 'azc-num' + (x.delta > 0 ? ' azc-up' : (x.delta < 0 ? ' azc-down' : ''));
        r.appendChild(td(monthTxt(x.k) + (x.partial ? ' ' + t('partial') : ''))); r.appendChild(td(x.previous ? money(x.previous) : '—', 'azc-num')); r.appendChild(td(money(x.current), 'azc-num'));
        r.appendChild(td(x.previous ? signed(x.delta) : '—', cls)); r.appendChild(td(x.previous && !x.partial ? pctTxt(x.pct) : '—', cls));
      });
      $('t-yearly').textContent = ''; $('t-yearly').appendChild(tb);
    });
  }

  function assetCell(i) {
    var c = h('td');
    if (i.asset) {
      if (i.asset.url) { var a = h('a', '', i.asset.name); a.href = i.asset.url; c.appendChild(a); }
      else c.textContent = t('asset_hidden');
    } else if (i.suggestion && B.canEdit) {
      var b = h('button', 'btn btn-sm btn-outline-secondary', t('asset_link', i.suggestion.name)); b.type = 'button';
      b.addEventListener('click', function () { b.disabled = true; post({ action: 'link', resource: i.id, itemtype: i.suggestion.itemtype, items_id: i.suggestion.items_id }); });
      c.appendChild(b);
    } else c.textContent = '—';
    return c;
  }

  function paintCompliance(c) {
    $('compliance').hidden = !c;
    if (!c) return;
    var target = $('t-compliance'); target.textContent = '';
    if (!c.inventory) { $('tc-summary').textContent = t('tc_none'); return; }
    $('tc-summary').textContent = t('tc_summary', c.ok, c.checked, money(c.ok_v), money(c.checked_v), c.unknown);
    var tb = table([t('tag'), t('tc_resources'), t('tc_cost')], [1, 2]), body = tb.tBodies[0];
    c.tags.forEach(function (g) { var x = body.insertRow(); x.appendChild(td(g.key)); x.appendChild(td(String(g.n), 'azc-num')); x.appendChild(td(money(g.v), 'azc-num')); });
    target.appendChild(tb);
  }

  function vResources() {
    var p = period(), pr = Object.assign({ search: $('search').value }, p), pt = Object.assign({ key: $('tag').value }, p);
    return Promise.all([get('resources', pr), get('tags', pt)]).then(function (r) {
      var d = r[0], g = r[1]; currency = d.currency;
      $('rec-period').textContent = t('rec_period', monthTxt(d.month_from), monthTxt(d.month_to), d.resources, money(d.total), d.limit);
      var target = $('t-resources');
      if (d.no_data) empty(target, t('rec_none_yet'));
      else if (!d.items.length) empty(target, t('rec_none'));
      else {
        var checked = !!(d.compliance && d.compliance.inventory);
        var heads = [t('resource'), t('type'), t('group'), t('subscription'), t('cost'), t('asset')].concat(checked ? [t('missing')] : []);
        var tb = table(heads, [4]), b = tb.tBodies[0];
        d.items.forEach(function (i) {
          var x = b.insertRow(), n = td(i.name); n.title = i.id; x.appendChild(n); x.appendChild(td(i.type)); x.appendChild(td(i.group)); x.appendChild(td(i.subscription)); x.appendChild(td(money(i.v), 'azc-num'));
          x.appendChild(assetCell(i));
          if (checked) x.appendChild(td(i.missing === null ? t('missing_unknown') : (i.missing.join(', ') || '—')));
        });
        target.textContent = ''; target.appendChild(tb);
      }
      paintCompliance(d.compliance);
      var tg = $('t-tags'); tg.textContent = '';
      if (!g.keys.length) tg.appendChild(h('p', 'azc-empty', t('tag_none')));
      else {
        var tt = table([t('tag'), t('tag_cost'), t('tag_pct')], [1, 2]), tb2 = tt.tBodies[0];
        g.keys.forEach(function (k) { var x = tb2.insertRow(); x.appendChild(td(k.key)); x.appendChild(td(money(k.v), 'azc-num')); x.appendChild(td(k.pct == null ? '—' : num(k.pct, 1) + '%', 'azc-num')); });
        tg.appendChild(tt);
      }
      options($('tag'), g.keys.map(function (k) { return same(k.key); }));
      var tv = $('t-tag-values'); tv.textContent = '';
      if (g.values.length) {
        var t3 = table([t('tag_value'), t('cost')], [1]), b3 = t3.tBodies[0];
        g.values.forEach(function (v) { var x = b3.insertRow(); x.appendChild(td(v.k)); x.appendChild(td(money(v.v), 'azc-num')); });
        tv.appendChild(t3);
      }
    });
  }

  function vBudget() {
    return Promise.all([get('budgets'), get('commitments')]).then(function (r) {
      currency = r[0].currency; paintBudgets($('budgets'), r[0].budgets); paintCommitments($('commitments'), r[1].commitments);
    });
  }

  function vSavings() {
    return get('savings', scope()).then(function (d) {
      currency = d.currency;
      $('adv-summary').textContent = d.count ? t('adv_summary', d.count, money(d.largest)) : t('adv_none');
      var target = $('t-advisor'); target.textContent = '';
      if (d.count) {
        var tb = table([t('subscription'), t('recommendation'), t('detail'), t('impact'), t('per_year'), t('per_month')], [4, 5]), b = tb.tBodies[0];
        d.recommendations.forEach(function (r) {
          var x = b.insertRow(), c = td(r.summary); c.title = r.original || '';
          var term = r.term === 'P1Y' ? t('y1') : (r.term === 'P3Y' ? t('y3') : r.term);
          var det = [r.sku, r.quantity ? t('qty', r.quantity) : '', term || ''].filter(Boolean).join(' · ');
          x.appendChild(td(r.subscription)); x.appendChild(c); x.appendChild(td(det)); x.appendChild(td(T['imp_' + r.impact] || r.impact || ''));
          x.appendChild(td(money(r.annual), 'azc-num')); x.appendChild(td(money(r.monthly), 'azc-num'));
        });
        target.appendChild(tb);
      }
      var al = $('t-amortized'); al.textContent = '';
      if (!d.months.length) { $('am-summary').textContent = ''; empty(al, t('am_none')); return; }
      $('am-summary').textContent = d.months.some(function (m) { return Math.abs(m.delta) > 0.5; }) ? t('am_diff') : t('am_same');
      var t2 = table([t('month'), t('actual'), t('amortized'), t('difference')], [1, 2, 3]), b2 = t2.tBodies[0];
      d.months.forEach(function (m) { var x = b2.insertRow(); x.appendChild(td(monthTxt(m.k))); x.appendChild(td(money(m.actual), 'azc-num')); x.appendChild(td(money(m.amortized), 'azc-num')); x.appendChild(td(signed(m.delta), 'azc-num')); });
      al.appendChild(t2);
    });
  }

  function paintAlerts(target, items) {
    target.textContent = '';
    if (!items.length) { empty(target, t('alerts_none')); return; }
    var tb = table([t('alert'), t('note'), t('alert_since'), t('alert_notified')], []), b = tb.tBodies[0];
    items.forEach(function (i) { var r = b.insertRow(); r.appendChild(td(i.name)); r.appendChild(td(i.message || '')); r.appendChild(td(i.date_creation || '')); r.appendChild(td(i.date_notified || '')); });
    target.appendChild(tb);
  }

  function vCollection() { return get('coverage').then(function (d) { paintCoverage($('coverage'), d.coverage); paintCollections($('t-collections'), d.collections); paintAlerts($('t-alerts'), d.alerts || []); }); }

  var VIEWS = {
    overview: { load: vOverview, period: true }, detail: { load: vDetail, period: true }, variation: { load: vVariation, filter: true },
    resources: { load: vResources, period: true }, budget: { load: vBudget }, savings: { load: vSavings, filter: true }, collection: { load: vCollection }
  };
  var current = 'overview';

  function showError(msg) { var e = $('banner-error'); e.hidden = false; e.textContent = msg; }

  function header() {
    return get('state', { provider: $('provider').value, currency: $('currency').value }).then(function (d) {
      currency = d.currency;
      $('banner-demo').hidden = d.mode !== 'demo';
      var last = d.last_collection;
      var info = d.last_collection_ok ? t('hdr_last', d.last_collection_ok) : t('hdr_none');
      if (d.paused) info += ' · ' + t('hdr_paused');
      else if (d.collecting) info = d.progress ? t('hdr_progress', d.progress.done, d.progress.total) : t('hdr_collecting');
      $('collection-info').textContent = info;
      $('collect').hidden = !B.canCollect || d.paused; $('collect').disabled = !!d.collecting;
      var em = $('banner-empty'); em.hidden = !d.empty;
      if (d.empty && !em.firstChild) {
        em.appendChild(h('strong', '', t('empty_title') + ' '));
        if (B.canConfig) { var a = h('a', '', t('empty_admin')); a.href = B.configUrl; em.appendChild(a); } else em.appendChild(document.createTextNode(t('empty_user')));
      }
      var e = $('banner-error');
      e.hidden = !(last && (last.status === 'error' || last.status === 'partial') && last.error);
      if (!e.hidden) e.textContent = t('hdr_problem', T['cs_' + last.status] || last.status, String(last.error).slice(0, 220));
      options($('subscription'), d.subscriptions.map(same));
      options($('provider'), d.providers);
      $('provider-label').hidden = d.providers.length < 2;
      options($('currency'), d.currencies.map(same));
      $('currency-label').hidden = d.currencies.length < 2 && !$('currency').value;
      var note = $('banner-currency');
      note.hidden = !d.other_currencies.length || !(VIEWS[current].period || VIEWS[current].filter);
      note.textContent = t('other_currencies', d.currency, d.other_currencies.join(', '));
      $('csv').href = B.export + '?' + new URLSearchParams(period()).toString();
    });
  }

  function load() {
    return header().then(function () { return VIEWS[current].load(); })
      .catch(function (e) { showError(t('load_failed', e.message)); });
  }

  function route() {
    var name = (location.hash || '#overview').slice(1);
    current = VIEWS[name] ? name : 'overview';
    var v = VIEWS[current];
    Object.keys(VIEWS).forEach(function (k) { $('view-' + k).hidden = k !== current; });
    document.querySelectorAll('#azc-menu a').forEach(function (a) { if (a.getAttribute('href') === '#' + current) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current'); });
    $('filters').hidden = !(v.period || v.filter);
    $('filters').classList.toggle('azc-no-period', !v.period);
    load();
  }

  function shortcut(p) {
    var now = new Date(), from, to = now;
    if (p === 'month') from = new Date(now.getFullYear(), now.getMonth(), 1);
    else if (p === 'prev') { from = new Date(now.getFullYear(), now.getMonth() - 1, 1); to = new Date(now.getFullYear(), now.getMonth(), 0); }
    else if (p === '30') from = new Date(now.getTime() - 29 * 864e5);
    else from = new Date(now.getFullYear(), now.getMonth() - 11, 1);
    $('from').value = iso(from); $('to').value = iso(to); load();
  }

  document.querySelectorAll('#azc-filters .azc-shortcuts button').forEach(function (b) { b.addEventListener('click', function () { shortcut(b.dataset.p); }); });
  ['from', 'to', 'subscription', 'tag', 'currency'].forEach(function (i) { $(i).addEventListener('change', load); });
  $('provider').addEventListener('change', function () { $('subscription').value = ''; $('currency').value = ''; $('tag').value = ''; load(); });
  $('filters').addEventListener('submit', function (e) { e.preventDefault(); });
  $('search-form').addEventListener('submit', function (e) { e.preventDefault(); load(); });
  $('collect').addEventListener('click', function (e) {
    // shift+click asks for the whole history again
    var full = e.shiftKey && window.confirm(t('collect_full'));
    $('collect').disabled = true;
    post({ action: 'collect', full: full }).then(function () {
      var n = 0, timer = setInterval(function () { load().then(function () { if (!$('collect').disabled || ++n > 360) clearInterval(timer); }); }, 10000);
    });
  });
  window.addEventListener('hashchange', route);

  var start = new Date();
  $('from').value = iso(new Date(start.getFullYear(), start.getMonth(), 1)); $('to').value = iso(start);
  route();
  if (B.refresh > 0) setInterval(load, B.refresh * 1000);
})();
