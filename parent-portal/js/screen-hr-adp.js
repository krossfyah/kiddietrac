/* ═══════════════════════════════════════════════════════════════════════
   screen-hr-adp.js - ADP export, Phase A (2026-12-04, Anthony: "build phase A (ADP file export)").

   Human resources > Payroll > "ADP export" (agency admins), three views:
     Export            pick a LOCKED pay period -> the fix-list (unlocked centres, no File #, unmapped hour types,
                       duplicate File #s, zero / negative rows) -> "Make ADP file". Every file is kept; ⋮ Download
                       gives back the very same bytes. A second export of the same period asks first.
     Employee numbers  each person's ADP File # (and their own company code, if not their centre's).
     Settings          product (Workforce Now Canada / US, RUN), company codes, pay frequency, batch ID pattern,
                       the earnings code for each kind of hours, RUN column headings.
   HR profile > "ADP" card (KTHrAdp.profile): directors see the number, agency admins change it.
   Server: App\Http\Controllers\Api\HrAdpController (rules in App\Support\HrAdp). Lazy: a "d" dependency of screen-hr.js.
   ═══════════════════════════════════════════════════════════════════════ */
(function (window) {
  'use strict';
  var KT = window.KT;
  if (!KT || !KT.Api) return;
  var Api = KT.Api;

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function toast(i, t, m, c) { try { KT.toast && KT.toast(i, t, m || '', c); } catch (e) {} }
  function errMsg(e) {
    var d = e && e.data;
    if (d && d.errors) { var k = Object.keys(d.errors)[0]; if (k && d.errors[k] && d.errors[k][0]) return d.errors[k][0]; }
    return (d && d.message) || 'Something went wrong. Please try again.';
  }
  var MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  function day(s) { var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(s || ''); return m ? MON[+m[2] - 1] + ' ' + (+m[3]) + ', ' + m[1] : ''; }
  function span(a, b) { return day(a) + ' – ' + day(b); }
  function when(ts) { try { if (KT.fmtDateTime) return KT.fmtDateTime(ts); } catch (e) {} return String(ts || ''); }
  function hrs(n) { var v = Number(n) || 0; return v.toFixed(2); }
  function money(n) { var v = Number(n) || 0; return '$' + v.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
  function pill(bg, fg, t) { return '<span data-kt-no-tone style="display:inline-block;padding:2px 9px;border-radius:999px;font-size:12px;font-weight:700;background:' + bg + ';color:' + fg + ';white-space:nowrap;">' + esc(t) + '</span>'; }
  function el(html) { var d = document.createElement('div'); d.innerHTML = html; return d; }
  function modal(o) { return KT.Shell.Modal.open(o); }
  function closeModal() { try { var r = document.getElementById('modalRoot'); var x = r && r.querySelector('.modal-close'); if (x) x.click(); } catch (e) {} }
  function later(fn) { setTimeout(fn, 0); }
  function msg(box, t) { var m = box.querySelector('[data-msg]'); if (m) m.textContent = t || ''; }
  function today() { try { if (KT.agencyToday) return KT.agencyToday(); } catch (e) {} return new Date().toISOString().slice(0, 10); }
  function addDays(ymd, n) { var d = new Date(ymd + 'T12:00:00'); d.setDate(d.getDate() + n); return d.toISOString().slice(0, 10); }
  function table(head, rows, attr) {
    return '<div style="overflow-x:auto;"><table class="hrx-t"' + (attr || '') + '><thead><tr>' + head.map(function (h) { return '<th' + (h.r ? ' style="text-align:right;"' : '') + '>' + esc(h.t || h) + '</th>'; }).join('') + '</tr></thead><tbody>' + rows.join('') + '</tbody></table></div>';
  }
  function td(v, right, raw) { return '<td' + (right ? ' style="text-align:right;white-space:nowrap;"' : '') + '>' + (raw ? v : esc(v)) + '</td>'; }

  function css() {
    if (document.getElementById('kt-hradp-css')) return;
    var s = document.createElement('style'); s.id = 'kt-hradp-css';
    s.textContent = '.hrx-t{width:100%;border-collapse:collapse;font-size:13px;}.hrx-t th{text-align:left;font-size:11.5px;color:#64748B;font-weight:800;padding:6px 8px;border-bottom:1px solid #E2E8F0;white-space:nowrap;}'
      + '.hrx-t td{padding:7px 8px;border-bottom:1px solid #F1F5F9;vertical-align:top;}'
      + '.adp-tot{display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:8px;margin:10px 0;}.adp-tot div{border:1px solid #E2E8F0;border-radius:10px;padding:8px 10px;}'
      + '.adp-tot span{display:block;font-size:11.5px;color:#64748B;font-weight:700;}.adp-tot b{font-size:16px;}'
      + '.adp-seg{display:flex;gap:6px;flex-wrap:wrap;margin:0 0 10px;}.adp-seg button[aria-pressed="true"]{background:var(--kt-brand,#2A5580);color:#fff;border-color:transparent;}'
      + '.adp-fix{border:1px solid #FDE68A;background:#FFFBEB;border-radius:10px;padding:10px 12px;margin:10px 0;}.adp-fix li{margin:4px 0;font-size:13px;}'
      + '.adp-ok{border:1px solid #A7F3D0;background:#ECFDF5;border-radius:10px;padding:10px 12px;margin:10px 0;font-size:13px;}'
      + '.adp-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px 14px;}'
      + '.adp-mono{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:12px;word-break:break-all;}'
      + '@media (prefers-color-scheme: dark){.adp-fix{background:rgba(253,230,138,.10);border-color:rgba(253,230,138,.35);}.adp-ok{background:rgba(167,243,208,.10);border-color:rgba(167,243,208,.35);}.adp-tot div{border-color:rgba(148,163,184,.35);}}';
    document.head.appendChild(s);
  }

  var S = { view: 'export', from: null, to: null, skips: {}, preview: null };

  function has(k) { return k === 'adp'; }

  function draw(k, host) {
    css();
    host.innerHTML = '<div class="kt-card" style="padding:12px 14px;" data-kt-nogrid>'
      + '<div class="adp-seg" role="group" aria-label="ADP export">'
      + seg('export', 'Export') + seg('people', 'Employee numbers') + seg('settings', 'ADP settings') + '</div><div data-adp-body></div></div>';
    host.querySelectorAll('[data-seg]').forEach(function (b) {
      b.addEventListener('click', function () { S.view = b.getAttribute('data-seg'); draw(k, host); });
    });
    var body = host.querySelector('[data-adp-body]');
    if (S.view === 'people') return drawPeople(body);
    if (S.view === 'settings') return drawSettings(body);
    return drawExport(body);
  }
  function seg(k, label) { return '<button type="button" class="hr-b" data-seg="' + k + '" aria-pressed="' + (S.view === k) + '" data-kt-iconized="1">' + esc(label) + '</button>'; }

  // ── Export ────────────────────────────────────────────────────────────
  async function drawExport(body) {
    if (!S.from) { var t = today(); var mon = addDays(t, -((new Date(t + 'T12:00:00').getDay() + 6) % 7) - 7); S.from = mon; S.to = addDays(mon, 6); }
    body.innerHTML = '<div class="hr-bar" style="margin:0 0 6px;flex-wrap:wrap;gap:8px;align-items:flex-end;">'
      + '<div><label class="hr-l">Pay period from</label><input class="hr-i" type="date" data-f="from" value="' + esc(S.from) + '"></div>'
      + '<div><label class="hr-l">To</label><input class="hr-i" type="date" data-f="to" value="' + esc(S.to) + '"></div>'
      + '<button type="button" class="hr-b p" data-check data-kt-iconized="1">Check this period</button></div>'
      + '<div class="hr-sub">Only a period whose timesheets are approved and locked at every centre can be exported (Clock-ins &amp; timesheets &rarr; Approve &amp; lock).</div>'
      + '<div data-adp-check></div><div data-adp-history style="margin-top:14px;"></div>';
    body.querySelector('[data-check]').addEventListener('click', function () {
      S.from = body.querySelector('[data-f="from"]').value; S.to = body.querySelector('[data-f="to"]').value; S.skips = {};
      check(body);
    });
    drawHistory(body.querySelector('[data-adp-history]'));
    if (S.preview && S.preview.from === S.from && S.preview.to === S.to) check(body);
  }

  function query() {
    var q = 'from=' + encodeURIComponent(S.from) + '&to=' + encodeURIComponent(S.to);
    Object.keys(S.skips).forEach(function (id) { q += '&skips[' + encodeURIComponent(id) + ']=' + encodeURIComponent(S.skips[id]); });
    return q;
  }

  async function check(body) {
    var box = body.querySelector('[data-adp-check]');
    if (!S.from || !S.to) { box.innerHTML = '<div class="hr-note">Choose the first and last day of the pay period.</div>'; return; }
    box.innerHTML = '<div class="hr-sub" style="padding:10px 2px;">Checking…</div>';
    var r;
    try { r = await Api.get('/hr/adp/preview?' + query()); } catch (e) { box.innerHTML = '<div class="hr-note">' + esc(errMsg(e)) + '</div>'; return; }
    if (!box.isConnected) return;
    S.preview = r;
    var t = r.totals || {};
    var fix = [];
    (r.unlocked || []).forEach(function (u) {
      fix.push('🔒 <b>' + esc(u.name) + '</b>: ' + esc(u.days) + ' day(s) not approved and locked (' + esc(u.first === u.last ? day(u.first) : span(u.first, u.last)) + '). <a href="#timesheets?tab=lock">Approve &amp; lock</a>');
    });
    (r.problems || []).forEach(function (p) { fix.push('⚙️ ' + esc(p.text) + ' <a href="#" data-goset>Open ADP settings</a>'); });
    (r.unmapped || []).forEach(function (u) {
      fix.push('🏷️ <b>' + esc(u.name) + '</b> has ' + (u.amount != null ? esc(money(u.amount)) : esc(hrs(u.hours)) + ' h') + ' in this period but no ADP earnings code. <a href="#" data-goset>Map codes</a>');
    });
    (r.people || []).forEach(function (p) {
      (p.problems || []).forEach(function (q) { fix.push('👤 <b>' + esc(p.name) + '</b>: ' + esc(q.text)); });
    });
    var rows = (r.people || []).map(function (p) {
      var lv = (p.leave || []).map(function (l) { return esc((l.code || l.name) + ' ' + hrs(l.hours)); }).join('<br>');
      var status = p.skipped != null ? pill('#F1F5F9', '#475569', 'Left out') : (p.problems || []).length ? pill('#FEF3C7', '#92400E', 'Needs fixing') : pill('#ECFDF5', '#047857', 'Ready');
      var acts = '<button type="button" data-num="' + p.user_id + '" title="ADP number">✏️ ADP number</button>'
        + (p.skipped != null ? '<button type="button" data-back="' + p.user_id + '" title="Put back">↩️ Put back in</button>' : '<button type="button" data-skip="' + p.user_id + '" title="Leave out">🚫 Leave out of this file</button>');
      return '<tr' + (p.skipped != null ? ' style="opacity:.6;"' : '') + '>' + td('<b>' + esc(p.name) + '</b>' + (p.skipped != null ? '<div class="hr-sub">Left out: ' + esc(p.skipped) + '</div>' : ''), false, true)
        + td(p.file_number || '—') + td(p.company_code || '—') + td(hrs(p.reg_hours), true) + td(hrs(p.ot_hours), true) + td(lv || '—', false, true)
        + td(p.claims ? money(p.claims) : '—', true) + td(status, false, true) + '<td style="text-align:center;white-space:nowrap;">' + acts + '</td></tr>';
    });
    var prev = (r.previous || []);
    box.innerHTML = '<div class="adp-tot">'
      + tile('People', String(t.people || 0)) + tile('Regular hours', hrs(t.reg_hours)) + tile('O/T hours', hrs(t.ot_hours)) + tile('Leave hours', hrs(t.leave_hours))
      + tile('Reimbursements', money(t.claims)) + tile('Clocked paid hours', hrs(t.clocked_hours)) + '</div>'
      + '<div class="hr-sub">' + esc(r.product_label) + (r.batch_id ? ' · Batch ID <b data-no-i18n>' + esc(r.batch_id) + '</b>' : '') + ' · ' + esc(span(r.from, r.to)) + '</div>'
      + (prev.length ? '<div class="adp-fix">⚠️ This period was already exported ' + prev.length + ' time(s), last on ' + esc(when(prev[0].at)) + (prev[0].by ? ' by ' + esc(prev[0].by) : '') + ' (' + esc(prev[0].file_name) + '). Importing it into ADP again can pay the same hours twice.</div>' : '')
      + (fix.length ? '<div class="adp-fix"><b>Fix these before the file can be made (' + fix.length + ')</b><ul style="margin:6px 0 0;padding-left:18px;">' + fix.map(function (f) { return '<li>' + f + '</li>'; }).join('') + '</ul>'
        + '<div class="hr-sub" style="margin-top:6px;">Someone who should not be paid through ADP this time can be left out with a reason (⋮ on their row); that is recorded in the audit log.</div></div>'
        : (r.ready ? '<div class="adp-ok">✅ Everything checks out. Make the file, then import it in ADP (Workforce Now: Process &rarr; Payroll &rarr; Import Paydata).</div>' : ''))
      + (rows.length ? table(['Person', 'File #', 'Co code', { t: 'Reg hours', r: 1 }, { t: 'O/T hours', r: 1 }, 'Leave (code hours)', { t: 'Reimbursements', r: 1 }, 'Status', ''], rows, ' data-kt-list data-kt-no-controls')
        : '<div class="hr-sub" style="margin:10px 0;">No clock-ins, paid overtime, paid leave or claims in this period.</div>')
      + '<div style="display:flex;justify-content:flex-end;margin-top:10px;"><button type="button" class="hr-b p" data-make' + (r.ready ? '' : ' disabled') + ' data-kt-iconized="1">Make ADP file</button></div>';
    box.querySelectorAll('[data-goset]').forEach(function (a) { a.addEventListener('click', function (e) { e.preventDefault(); S.view = 'settings'; redraw(body); }); });
    box.querySelectorAll('[data-num]').forEach(function (b) { b.addEventListener('click', function () { var p = find(r, +b.getAttribute('data-num')); editNumber(p.user_id, p.name, { file_number: p.file_number, company_code: null }, function () { check(body); }); }); });
    box.querySelectorAll('[data-skip]').forEach(function (b) { b.addEventListener('click', function () { var p = find(r, +b.getAttribute('data-skip')); skip(p, body); }); });
    box.querySelectorAll('[data-back]').forEach(function (b) { b.addEventListener('click', function () { delete S.skips[b.getAttribute('data-back')]; check(body); }); });
    var mk = box.querySelector('[data-make]'); if (mk) mk.addEventListener('click', function () { make(body, mk, !!prev.length); });
  }
  function tile(k, v) { return '<div><span>' + esc(k) + '</span><b data-no-i18n>' + esc(v) + '</b></div>'; }
  function find(r, id) { return (r.people || []).filter(function (p) { return p.user_id === id; })[0] || { user_id: id, name: '' }; }
  function redraw(body) { var host = body.closest('[data-kt-nogrid]'); host = host && host.parentNode; if (host) draw('adp', host); }

  function skip(p, body) {
    var box = el('<div><div class="hr-sub" style="margin-bottom:8px;">' + esc(p.name) + ' will not be in this file. Say why; it is kept with the export and in the audit log.</div>'
      + '<label class="hr-l">Reason</label><textarea class="hr-i" data-f="reason" rows="3" maxlength="200" style="width:100%;" placeholder="e.g. Paid by cheque this period"></textarea>'
      + '<div class="hr-sub" data-msg style="color:#B91C1C;margin-top:6px;"></div></div>');
    modal({ title: 'Leave out of this ADP file', body: box, actions: [
      { label: 'Cancel' },
      { label: 'Leave out', primary: true, handler: function () {
        var v = String(box.querySelector('[data-f="reason"]').value || '').trim();
        if (v.length < 3) { msg(box, 'Give a reason.'); return false; }
        S.skips[p.user_id] = v; later(function () { check(body); });
      } }
    ] });
  }

  function make(body, btn, repeat) {
    var go = function (confirmRepeat) {
      btn.disabled = true;
      var o = { from: S.from, to: S.to, skips: S.skips, confirm_repeat: !!confirmRepeat };
      Api.post('/hr/adp/exports', o).then(function (x) {
        toast('✅', 'ADP file made', x.export.file_name, '#16A34A');
        download(x.export);
        S.skips = {}; check(body); drawHistory(body.querySelector('[data-adp-history]'));
      }, function (e) {
        btn.disabled = false;
        if (e && e.status === 409 && e.data && e.data.repeat) return askRepeat(e.data.message, go);
        toast('⚠️', 'Not made', errMsg(e), '#B45309');
      });
    };
    if (repeat) return askRepeat('This period was already exported. Importing it into ADP again can pay the same hours twice.', go);
    go(false);
  }
  function askRepeat(text, go) {
    var box = el('<div><div class="adp-fix" style="margin:0;">⚠️ ' + esc(text) + '</div><div class="hr-sub" style="margin-top:8px;">Only make it again if the first file was never imported, or you are replacing it in ADP.</div></div>');
    modal({ title: 'Export this period again?', body: box, actions: [{ label: 'Cancel' }, { label: 'Make it again', primary: true, handler: function () { later(function () { go(true); }); } }] });
  }

  async function download(x) {
    try {
      var url = (KT.API_BASE || '/api/v1') + '/hr/adp/exports/' + x.id + '/download';
      if (!KT.fetchFileBlob) throw new Error('');
      var blob = await KT.fetchFileBlob(url);
      var a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = x.file_name; document.body.appendChild(a); a.click();
      setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 2000);
    } catch (e) { toast('⚠️', 'Could not download', errMsg(e), '#B45309'); }
  }

  async function drawHistory(host) {
    if (!host) return;
    host.innerHTML = '<div class="hr-sub">Loading exports…</div>';
    var r;
    try { r = await Api.get('/hr/adp/exports'); } catch (e) { host.innerHTML = '<div class="hr-note">' + esc(errMsg(e)) + '</div>'; return; }
    if (!host.isConnected) return;
    var list = r.rows || [];
    var rows = list.map(function (x) {
      return '<tr>' + td('<b>' + esc(span(x.from, x.to)) + '</b>' + (x.repeat_of_id ? '<div class="hr-sub">Made again</div>' : ''), false, true) + td(x.product_label)
        + td('<span data-no-i18n>' + esc(x.file_name) + '</span>', false, true) + td(String(x.people), true) + td(String(x.rows), true)
        + td(hrs((x.totals || {}).reg_hours) + ' / ' + hrs((x.totals || {}).ot_hours), true) + td(esc(x.by) + '<div class="hr-sub">' + esc(when(x.at)) + '</div>', false, true)
        + '<td style="text-align:center;white-space:nowrap;"><button type="button" data-view="' + x.id + '" title="View">👁️ View</button><button type="button" data-dl="' + x.id + '" title="Download">📥 Download</button></td></tr>';
    });
    host.innerHTML = '<b style="font-size:14px;">Files made</b>'
      + (rows.length ? table(['Pay period', 'ADP product', 'File', { t: 'People', r: 1 }, { t: 'Lines', r: 1 }, { t: 'Reg / O/T hours', r: 1 }, 'Made by', ''], rows, ' data-kt-list data-kt-no-controls')
        : '<div class="hr-sub" style="margin-top:6px;">No ADP files yet.</div>');
    var by = {}; list.forEach(function (x) { by[x.id] = x; });
    host.querySelectorAll('[data-dl]').forEach(function (b) { b.addEventListener('click', function () { download(by[b.getAttribute('data-dl')]); }); });
    host.querySelectorAll('[data-view]').forEach(function (b) { b.addEventListener('click', function () { viewExport(by[b.getAttribute('data-view')]); }); });
  }

  function viewExport(x) {
    var t = x.totals || {};
    var kv = function (k, v) { return '<div class="hr-kv"><span>' + esc(k) + '</span><b data-no-i18n>' + v + '</b></div>'; };
    var lb = t.leave_by_code || {};
    var box = el('<div>' + kv('Pay period', esc(span(x.from, x.to))) + kv('ADP product', esc(x.product_label)) + (x.batch_id ? kv('Batch ID', esc(x.batch_id)) : '')
      + kv('File', esc(x.file_name) + ((t.files || []).length > 1 ? '<div class="hr-sub">' + esc(t.files.join(', ')) + '</div>' : '')) + kv('People', esc(x.people)) + kv('Lines', esc(x.rows))
      + kv('Regular hours', esc(hrs(t.reg_hours))) + kv('O/T hours', esc(hrs(t.ot_hours))) + kv('Leave hours', esc(hrs(t.leave_hours))
        + (Object.keys(lb).length ? '<div class="hr-sub">' + Object.keys(lb).map(function (c) { return esc(c + ' ' + hrs(lb[c])); }).join(' · ') + '</div>' : ''))
      + kv('Reimbursements', esc(money(t.claims))) + kv('Clocked paid hours', esc(hrs(t.clocked_hours)))
      + kv('Made by', esc(x.by) + ' · ' + esc(when(x.at))) + kv('SHA-256', '<span class="adp-mono">' + esc(x.sha256) + '</span>')
      + ((x.skipped || []).length ? '<div style="margin-top:8px;"><b>Left out</b><ul style="margin:4px 0 0;padding-left:18px;">' + x.skipped.map(function (s) { return '<li>' + esc(s.name) + ': ' + esc(s.reason) + '</li>'; }).join('') + '</ul></div>' : '')
      + '<div class="hr-sub" style="margin-top:8px;">Download gives back exactly this file (it is checked against the SHA-256 above).</div></div>');
    modal({ title: 'ADP file', body: box, actions: [{ label: 'Close' }, { label: 'Download', primary: true, handler: function () { download(x); } }] });
  }

  // ── Employee numbers ──────────────────────────────────────────────────
  async function drawPeople(body) {
    body.innerHTML = '<div class="hr-sub" style="padding:10px 2px;">Loading…</div>';
    var r;
    try { r = await Api.get('/hr/adp/people'); } catch (e) { body.innerHTML = '<div class="hr-note">' + esc(errMsg(e)) + '</div>'; return; }
    if (!body.isConnected) return;
    var list = r.rows || [];
    var missing = list.filter(function (p) { return !p.file_number; }).length;
    var rows = list.map(function (p) {
      return '<tr>' + td('<b>' + esc(p.name) + '</b>', false, true) + td((p.file_number ? '<span data-no-i18n>' + esc(p.file_number) + '</span>' : '<span class="hr-sub">Not set</span>') + (p.duplicate ? ' ' + pill('#FEF3C7', '#92400E', 'Used twice') : ''), false, true)
        + td(p.company_code || '—') + '<td style="text-align:center;white-space:nowrap;">' + (r.is_admin ? '<button type="button" data-num="' + p.user_id + '" title="Edit">✏️ Edit ADP number</button>' : '') + '</td></tr>';
    });
    body.innerHTML = '<div class="hr-sub" style="margin-bottom:8px;">The File # is the employee number in ADP (Workforce Now) or the Employee ID (RUN). A company code here is only needed when this person is paid under a different ADP company than their centre.'
      + (missing ? ' <b>' + missing + ' without a number.</b>' : '') + '</div>'
      + (rows.length ? table(['Person', 'File #', 'Own company code', ''], rows, ' data-kt-list') : '<div class="hr-sub">No staff found.</div>');
    var by = {}; list.forEach(function (p) { by[p.user_id] = p; });
    body.querySelectorAll('[data-num]').forEach(function (b) { b.addEventListener('click', function () { var p = by[b.getAttribute('data-num')]; editNumber(p.user_id, p.name, p, function () { drawPeople(body); }); }); });
  }

  async function editNumber(id, name, cur, done) {
    if (cur && cur.company_code === null) { try { cur = await Api.get('/hr/adp/people/' + id); } catch (e) {} }
    cur = cur || {};
    var box = el('<div><div class="hr-sub" style="margin-bottom:8px;">' + esc(name) + '</div><div class="adp-grid">'
      + '<div><label class="hr-l">ADP File # (employee number)</label><input class="hr-i" data-f="file_number" maxlength="12" value="' + esc(cur.file_number || '') + '" placeholder="e.g. 004512" style="width:100%;"></div>'
      + '<div><label class="hr-l">Own company code (optional)</label><input class="hr-i" data-f="company_code" maxlength="10" value="' + esc(cur.company_code || '') + '" placeholder="Leave blank to use the centre\'s" style="width:100%;text-transform:uppercase;"></div>'
      + '</div><div class="hr-sub" style="margin-top:6px;">Type it exactly as ADP shows it, leading zeros included.</div><div class="hr-sub" data-msg style="color:#B91C1C;margin-top:6px;"></div></div>');
    modal({ title: 'ADP employee number', body: box, actions: [
      { label: 'Cancel' },
      { label: 'Save', primary: true, handler: function () {
        var o = { file_number: String(box.querySelector('[data-f="file_number"]').value || '').trim() || null, company_code: String(box.querySelector('[data-f="company_code"]').value || '').trim().toUpperCase() || null };
        Api.put('/hr/adp/people/' + id, o).then(function (x) {
          toast(x.warning ? '⚠️' : '✅', 'Saved', x.warning || '', x.warning ? '#B45309' : '#16A34A');
          later(closeModal); if (done) done();
        }, function (e) { msg(box, errMsg(e)); });
        return false;
      } }
    ] });
  }

  // ── Settings ──────────────────────────────────────────────────────────
  async function drawSettings(body) {
    body.innerHTML = '<div class="hr-sub" style="padding:10px 2px;">Loading…</div>';
    var r;
    try { r = await Api.get('/hr/adp/settings'); } catch (e) { body.innerHTML = '<div class="hr-note">' + esc(errMsg(e)) + '</div>'; return; }
    if (!body.isConnected) return;
    var s = r.settings, sg = r.suggest || {};
    var opt = function (map, v) { return Object.keys(map).map(function (k) { return '<option value="' + esc(k) + '"' + (k === v ? ' selected' : '') + '>' + esc(map[k]) + '</option>'; }).join(''); };
    var inp = function (f, v, ph, extra) { return '<input class="hr-i" data-f="' + f + '" value="' + esc(v || '') + '" placeholder="' + esc(ph || '') + '" maxlength="12" style="width:100%;' + (extra || '') + '">'; };
    var codeRow = function (label, f, v, ph, note) { return '<tr>' + td('<b>' + esc(label) + '</b>' + (note ? '<div class="hr-sub">' + esc(note) + '</div>' : ''), false, true) + '<td style="min-width:140px;">' + inp(f, v, ph) + '</td></tr>'; };
    var leaveRows = (r.leave_types || []).filter(function (t) { return t.paid; }).map(function (t) {
      return codeRow(t.name, 'leave:' + t.id, s.codes.leave[t.id] || '', t.suggest ? 'Suggested: ' + t.suggest : 'Your ADP code', 'Paid leave, in hours');
    });
    var centreRows = (r.centres || []).map(function (c) { return '<tr>' + td(c.name) + '<td style="min-width:120px;">' + inp('centre:' + c.id, s.centre_codes[c.id] || '', s.company_code || 'Same as agency', 'text-transform:uppercase;') + '</td></tr>'; });
    var run = s.product === 'run';
    body.innerHTML = '<div class="adp-grid">'
      + '<div><label class="hr-l">ADP product</label><select class="hr-i" data-f="product" style="width:100%;">' + opt(r.products, s.product) + '</select></div>'
      + '<div><label class="hr-l">Company code</label>' + inp('company_code', s.company_code, 'e.g. ABC', 'text-transform:uppercase;') + '<div class="hr-sub">Workforce Now: the 3-character code (it names the file PRcccEPI.csv).</div></div>'
      + '<div><label class="hr-l">Pay frequency</label><select class="hr-i" data-f="pay_frequency" style="width:100%;">' + opt(r.frequencies, s.pay_frequency) + '</select></div>'
      + '<div><label class="hr-l">Batch ID pattern</label>' + inp('batch_pattern', s.batch_pattern, '{YY}{MM}{DD}') + '<div class="hr-sub">From the period\'s last day: {YYYY} {YY} {MM} {DD}, {N} = how many times this period was exported. Example: <b data-adp-batch data-no-i18n></b></div></div>'
      + '</div>'
      + '<div style="margin-top:12px;"><b style="font-size:14px;">Company code by centre</b><div class="hr-sub">Only if a centre is paid under its own ADP company. Blank = the agency\'s code.</div>' + (centreRows.length ? table(['Centre', 'Company code'], centreRows) : '') + '</div>'
      + '<div style="margin-top:12px;"><b style="font-size:14px;">Earnings codes</b><div class="hr-sub">Type the codes your ADP account uses; the grey text is only a suggestion. ' + (run ? '' : 'Workforce Now puts regular and overtime hours in their own columns (Reg Hours, O/T Hours); leave goes in Hours 3 / Hours 4 and reimbursements in Earnings 3.') + '</div>'
      + table(['Kind of hours', 'ADP code'], [
          codeRow('Regular hours', 'code:reg', s.codes.reg, 'Suggested: ' + sg.reg, run ? '' : 'Reg Hours column in Workforce Now'),
          codeRow('Overtime (paid)', 'code:ot', s.codes.ot, 'Suggested: ' + sg.ot, run ? 'Approved overtime taken as pay' : 'O/T Hours column in Workforce Now')
        ].concat(leaveRows).concat([codeRow('Reimbursements (approved claims)', 'code:claims', s.codes.claims, 'Suggested: ' + sg.claims, 'Dollars, not hours')]))
      + (leaveRows.length ? '' : '<div class="hr-sub">No paid leave types yet (Time off &rarr; Leave types).</div>') + '<div class="hr-sub">KiddieTrac has no separate stat holiday pay record: give your stat holiday leave type its ADP code here.</div></div>'
      + '<div style="margin-top:12px;display:grid;gap:8px;">'
      + '<label style="display:flex;gap:8px;align-items:flex-start;font-size:13px;"><input type="checkbox" class="kt-nosw" data-f="ot_in_clocked"' + (s.ot_in_clocked ? ' checked' : '') + '> <span>Overtime is part of the clocked hours (take approved overtime out of regular hours, so it is not paid twice)</span></label>'
      + '<label style="display:flex;gap:8px;align-items:flex-start;font-size:13px;"><input type="checkbox" class="kt-nosw" data-f="include_claims"' + (s.include_claims ? ' checked' : '') + '> <span>Add approved expense and mileage claims as reimbursements</span></label></div>'
      + '<div data-run style="margin-top:12px;' + (run ? '' : 'display:none;') + '"><b style="font-size:14px;">RUN column headings</b><div class="hr-sub">Match these to the Time Sheet Import template from your RUN account (Employees &rarr; Time sheet import). Order: ' + esc(Object.keys(r.run_fields).map(function (k) { return r.run_fields[k]; }).join(', ')) + '.</div>'
      + '<div class="adp-grid" style="margin-top:6px;">' + Object.keys(r.run_fields).map(function (k) { return '<div><label class="hr-l">' + esc(r.run_fields[k]) + '</label><input class="hr-i" data-f="run:' + k + '" maxlength="40" value="' + esc(s.run_headers[k] || '') + '" style="width:100%;"></div>'; }).join('') + '</div></div>'
      + '<div class="hr-sub" data-msg style="color:#B91C1C;margin-top:8px;"></div>'
      + '<div style="display:flex;justify-content:flex-end;margin-top:10px;"><button type="button" class="hr-b p" data-save data-kt-iconized="1">Save ADP settings</button></div>';
    var v = function (f) { var e = body.querySelector('[data-f="' + f + '"]'); return e ? (e.type === 'checkbox' ? e.checked : String(e.value || '').trim()) : ''; };
    var batchEx = function () {
      var p = v('batch_pattern') || '{YY}{MM}{DD}', t = today();
      body.querySelector('[data-adp-batch]').textContent = p.replace('{YYYY}', t.slice(0, 4)).replace('{YY}', t.slice(2, 4)).replace('{MM}', t.slice(5, 7)).replace('{DD}', t.slice(8, 10)).replace('{N}', '1');
    };
    batchEx();
    body.querySelector('[data-f="batch_pattern"]').addEventListener('input', batchEx);
    body.querySelector('[data-f="product"]').addEventListener('change', function () { body.querySelector('[data-run]').style.display = v('product') === 'run' ? '' : 'none'; });
    body.querySelector('[data-save]').addEventListener('click', function () {
      var o = { product: v('product'), company_code: v('company_code').toUpperCase() || null, pay_frequency: v('pay_frequency'), batch_pattern: v('batch_pattern') || '{YY}{MM}{DD}',
        ot_in_clocked: v('ot_in_clocked'), include_claims: v('include_claims'), centre_codes: {}, codes: { reg: v('code:reg') || null, ot: v('code:ot') || null, claims: v('code:claims') || null, leave: {} }, run_headers: {} };
      (r.centres || []).forEach(function (c) { var x = v('centre:' + c.id).toUpperCase(); if (x) o.centre_codes[c.id] = x; });
      (r.leave_types || []).forEach(function (t) { var x = v('leave:' + t.id); if (x) o.codes.leave[t.id] = x; });
      Object.keys(r.run_fields).forEach(function (k) { o.run_headers[k] = v('run:' + k) || r.run_fields[k]; });
      msg(body, '');
      Api.put('/hr/adp/settings', o).then(function () { toast('✅', 'ADP settings saved', '', '#16A34A'); drawSettings(body); }, function (e) { msg(body, errMsg(e)); });
    });
  }

  // ── HR profile card ───────────────────────────────────────────────────
  async function profile(host, id) {
    var r;
    try { r = await Api.get('/hr/adp/people/' + id); } catch (e) { host.innerHTML = ''; return; }
    if (!host.isConnected) return;
    host.innerHTML = '<div class="kt-card" style="padding:12px 14px;" data-kt-nogrid><div class="hr-bar" style="margin:0 0 6px;"><b style="font-size:14px;">ADP</b><span style="flex:1"></span>'
      + (r.is_admin ? '<button type="button" class="hr-b" data-adp-edit data-kt-iconized="1">Edit</button>' : '') + '</div>'
      + '<div class="hr-kv"><span>File # (employee number)</span><b data-no-i18n>' + (r.file_number ? esc(r.file_number) : '<span class="hr-sub">Not set</span>') + '</b></div>'
      + '<div class="hr-kv"><span>Own company code</span><b data-no-i18n>' + (r.company_code ? esc(r.company_code) : '<span class="hr-sub">Centre\'s code</span>') + '</b></div></div>';
    var b = host.querySelector('[data-adp-edit]');
    if (b) b.addEventListener('click', function () {
      // Editing opens its own popup (it takes the HR profile's place, like Payroll tax setup does).
      editNumber(id, '', r, null);
    });
  }

  window.KTHrAdp = { has: has, draw: draw, profile: profile };
})(window);
