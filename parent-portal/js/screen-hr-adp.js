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
      + '.adp-card{padding:14px 16px;margin-top:14px;}.adp-ct{font-size:15px;font-weight:800;}'
      + '.adp-mono{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:12px;word-break:break-all;}'
      + '@media (prefers-color-scheme: dark){.adp-fix{background:rgba(253,230,138,.10);border-color:rgba(253,230,138,.35);}.adp-ok{background:rgba(167,243,208,.10);border-color:rgba(167,243,208,.35);}.adp-tot div{border-color:rgba(148,163,184,.35);}}';
    document.head.appendChild(s);
  }

  var S = { view: 'export', from: null, to: null, skips: {}, preview: null, admin: null, conn: null, openSend: null, wasLive: null };

  function has(k) { return k === 'adp'; }

  function draw(k, host) {
    css();
    // Phase B: directors see the tab too, with only "Sent to ADP" (their centres' people); everything else is admin-only.
    if (S.admin == null) {
      host.innerHTML = '<div class="hr-sub" style="padding:10px 2px;">Loading…</div>';
      conn(true).then(function (c) { S.admin = !!c.is_admin; if (host.isConnected) draw(k, host); }, function () { S.admin = true; if (host.isConnected) draw(k, host); });
      return;
    }
    if (!S.admin) S.view = 'sends';
    // ADP settings + ADP connection live in Settings -> ADP (2026-12-05, like Xero / Sage); this tab keeps the work.
    if (S.view === 'settings' || S.view === 'connection') S.view = 'export';
    host.innerHTML = '<div class="kt-card" style="padding:12px 14px;" data-kt-nogrid>'
      + '<div class="adp-seg" role="group" aria-label="ADP export">'
      + (S.admin ? seg('export', 'Export') + seg('sends', 'Sent to ADP') + seg('people', 'Employee numbers') + seg('workers', 'ADP workers')
        + '<span style="flex:1"></span><a class="hr-b" href="#adp" data-kt-iconized="1" style="text-decoration:none;display:inline-flex;align-items:center;">⚙️ ADP settings and connection</a>'
        : seg('sends', 'Sent to ADP')) + '</div><div data-adp-body></div></div>';
    host.querySelectorAll('[data-seg]').forEach(function (b) {
      b.addEventListener('click', function () { S.view = b.getAttribute('data-seg'); draw(k, host); });
    });
    var body = host.querySelector('[data-adp-body]');
    if (S.view === 'people') return drawPeople(body);
    if (S.view === 'sends') return drawSends(body);
    if (S.view === 'workers') return drawWorkers(body);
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
      + '<div style="display:flex;justify-content:flex-end;margin-top:10px;"><button type="button" class="hr-b p" data-make' + (r.ready ? '' : ' disabled') + ' data-kt-iconized="1">Make ADP file</button></div>'
      + '<div data-adp-api></div>';   // Phase B: Send straight to ADP
    box.querySelectorAll('[data-goset]').forEach(function (a) { a.addEventListener('click', function (e) { e.preventDefault(); location.hash = '#adp'; }); });   // Settings -> ADP
    box.querySelectorAll('[data-num]').forEach(function (b) { b.addEventListener('click', function () { var p = find(r, +b.getAttribute('data-num')); editNumber(p.user_id, p.name, { file_number: p.file_number, company_code: null }, function () { check(body); }); }); });
    box.querySelectorAll('[data-skip]').forEach(function (b) { b.addEventListener('click', function () { var p = find(r, +b.getAttribute('data-skip')); skip(p, body); }); });
    box.querySelectorAll('[data-back]').forEach(function (b) { b.addEventListener('click', function () { delete S.skips[b.getAttribute('data-back')]; check(body); }); });
    var mk = box.querySelector('[data-make]'); if (mk) mk.addEventListener('click', function () { make(body, mk, !!prev.length); });
    if (r.product !== 'run') apiPanel(body, box);   // Phase B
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
        + td((x.channel === 'api' ? pill('#EFF6FF', '#1D4ED8', 'Sent via API') : pill('#F1F5F9', '#475569', 'File')) + '<div class="hr-sub" data-no-i18n>' + esc(x.file_name) + '</div>', false, true) + td(String(x.people), true) + td(String(x.rows), true)
        + td(hrs((x.totals || {}).reg_hours) + ' / ' + hrs((x.totals || {}).ot_hours), true) + td(esc(x.by) + '<div class="hr-sub">' + esc(when(x.at)) + '</div>', false, true)
        + '<td style="text-align:center;white-space:nowrap;"><button type="button" data-view="' + x.id + '" title="View">👁️ View</button><button type="button" data-dl="' + x.id + '" title="Download">📥 Download</button></td></tr>';
    });
    host.innerHTML = '<b style="font-size:14px;">Files made and sends</b>'
      + (rows.length ? table(['Pay period', 'ADP product', 'How', { t: 'People', r: 1 }, { t: 'Lines', r: 1 }, { t: 'Reg / O/T hours', r: 1 }, 'Made by', ''], rows, ' data-kt-list data-kt-no-controls')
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
      Api.put('/hr/adp/settings', o).then(function () { toast('✅', 'ADP settings saved', '', '#16A34A'); drawSettings(body); changed(); }, function (e) { msg(body, errMsg(e)); });
    });
  }

  // ══ PHASE B (2026-12-04): Works with ADP® — the direct ADP Workforce Now® connection ══════════════════
  // Server: App\Http\Controllers\Api\HrAdpApiController (rules in App\Support\HrAdpApi + HrAdpSend).
  function key() { var s = ''; for (var i = 0; i < 24; i++) s += 'abcdefghijklmnopqrstuvwxyz0123456789'.charAt(Math.floor(Math.random() * 36)); return 'k' + Date.now().toString(36) + '-' + s.slice(0, 16); }
  function statusPill(st) {
    var m = { accepted: ['#ECFDF5', '#047857', 'Accepted'], rejected: ['#FEF2F2', '#B91C1C', 'Not accepted'], held: ['#FEF3C7', '#92400E', 'Not sent'], unknown: ['#FEF3C7', '#92400E', 'Check in ADP'],
      pending: ['#EFF6FF', '#1D4ED8', 'Waiting'], sending: ['#EFF6FF', '#1D4ED8', 'Sending'], queued: ['#EFF6FF', '#1D4ED8', 'Queued'], running: ['#EFF6FF', '#1D4ED8', 'Sending'],
      done: ['#ECFDF5', '#047857', 'All accepted'], partial: ['#FEF3C7', '#92400E', 'Needs attention'], failed: ['#FEF2F2', '#B91C1C', 'Not sent'] };
    var x = m[st] || ['#F1F5F9', '#475569', st]; return pill(x[0], x[1], x[2]);
  }
  function linesText(ls) {
    return (ls || []).map(function (l) { return '<span style="white-space:nowrap;">' + esc(l.code) + ' ' + (l.amount != null ? esc(money(l.amount)) : esc(hrs(l.hours)) + ' h') + '</span>'; }).join('<br>');
  }
  function fileText(f, cb) { var r = new FileReader(); r.onload = function () { cb(String(r.result || '')); }; r.onerror = function () { cb(''); }; r.readAsText(f); }

  async function conn(force) {
    if (S.conn && !force) return S.conn;
    S.conn = await Api.get('/hr/adp/connection');
    return S.conn;
  }

  // ── Send panel under the Export check ─────────────────────────────────
  async function apiPanel(body, box) {
    var host = box.querySelector('[data-adp-api]');
    if (!host) return;
    var c;
    try { c = await conn(); } catch (e) { return; }
    if (!host.isConnected) return;
    if (!c.connection.connected || c.product === 'run') {
      host.innerHTML = c.product === 'run' ? '' : '<div class="hr-sub" style="margin-top:8px;">Works with ADP®: connect KiddieTrac to ADP Workforce Now® (ADP connection) to send these hours straight into a payroll batch instead of importing a file. <a href="#adp">Settings → ADP</a></div>';
      return;
    }
    host.innerHTML = '<div class="hr-sub" style="padding:8px 2px;">Checking against ADP…</div>';
    var r;
    try { r = await Api.get('/hr/adp/send-check?' + query()); } catch (e) { host.innerHTML = '<div class="hr-note">' + esc(errMsg(e)) + '</div>'; return; }
    if (!host.isConnected) return;
    var a = r.api || {}, items = [];
    (a.problems || []).forEach(function (p) { items.push('🔌 ' + esc(p.text)); });
    var names = {}; (r.people || []).forEach(function (p) { names[p.user_id] = p.name; });
    Object.keys(a.people || {}).forEach(function (uid) { (a.people[uid] || []).forEach(function (q) { items.push('👤 <b>' + esc(names[uid] || '') + '</b>: ' + esc(q.text)); }); });
    var env = c.connection.environment === 'sandbox' ? ' (ADP sandbox)' : '';
    host.innerHTML = '<div style="margin-top:14px;border-top:1px solid #E2E8F0;padding-top:10px;"><b style="font-size:14px;">Send straight to ADP' + esc(env) + '</b>'
      + (items.length ? '<div class="adp-fix"><b>Before sending, fix these too (' + items.length + ')</b><ul style="margin:6px 0 0;padding-left:18px;">' + items.map(function (f) { return '<li>' + f + '</li>'; }).join('') + '</ul></div>'
        : (r.ready && a.ready ? '<div class="adp-ok">✅ Every person is matched to an active ADP worker and every code is set. The hours go into batch <b data-no-i18n>' + esc(r.batch_id) + '</b>, one person at a time; you see each person\'s answer from ADP.</div>' : ''))
      + (r.busy ? '<div class="adp-fix">⏳ A send to ADP is running now. Wait for it to finish.</div>' : '')
      + '<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:8px;"><button type="button" class="hr-b" data-goworkers data-kt-iconized="1">ADP workers</button>'
      + '<button type="button" class="hr-b p" data-send' + (r.ready && a.ready && !r.busy ? '' : ' disabled') + ' data-kt-iconized="1">Send to ADP</button></div></div>';
    host.querySelector('[data-goworkers]').addEventListener('click', function () { S.view = 'workers'; redraw(body); });
    var sb = host.querySelector('[data-send]');
    if (sb) sb.addEventListener('click', function () { confirmSend(body, r, sb); });
  }

  function confirmSend(body, r, btn) {
    var t = r.totals || {}, k = key();
    var cos = {}; (r.people || []).forEach(function (p) { if (p.skipped == null && p.company_code) cos[p.company_code] = 1; });
    var box = el('<div><div class="adp-tot">' + tile('People', String(t.people || 0)) + tile('Regular hours', hrs(t.reg_hours)) + tile('O/T hours', hrs(t.ot_hours))
      + tile('Leave hours', hrs(t.leave_hours)) + tile('Reimbursements', money(t.claims)) + '</div>'
      + '<div class="hr-kv"><span>Pay period</span><b data-no-i18n>' + esc(span(r.from, r.to)) + '</b></div><div class="hr-kv"><span>Batch ID</span><b data-no-i18n>' + esc(r.batch_id) + '</b></div>'
      + '<div class="hr-kv"><span>Company code</span><b data-no-i18n>' + esc(Object.keys(cos).join(', ')) + '</b></div>'
      + '<div class="hr-sub" style="margin-top:8px;">The hours are added to the batch in ADP Workforce Now®. Check the batch in ADP before you run payroll. Anyone ADP does not accept is listed with ADP\'s reason, and you can fix and resend just those people.</div></div>');
    var go = function (confirmRepeat) {
      btn.disabled = true;
      Api.post('/hr/adp/sends', { from: S.from, to: S.to, skips: S.skips, send_key: k, confirm_repeat: !!confirmRepeat }).then(function (x) {
        toast('📤', 'Sending to ADP', span(x.send.from, x.send.to), '#2563EB');
        S.skips = {}; S.openSend = x.send.id; S.view = 'sends'; redraw(body);
      }, function (e) {
        btn.disabled = false;
        if (e && e.status === 409 && e.data && e.data.repeat) {
          var b2 = el('<div><div class="adp-fix" style="margin:0;">⚠️ ' + esc(e.data.message) + '</div><div class="hr-sub" style="margin-top:8px;">Only send it again if the earlier hours never reached ADP, or you removed them from the batch in ADP.</div></div>');
          modal({ title: 'Send this period again?', body: b2, actions: [{ label: 'Cancel' }, { label: 'Send again', primary: true, handler: function () { later(function () { go(true); }); } }] });
          return;
        }
        toast('⚠️', 'Not sent', errMsg(e), '#B45309');
      });
    };
    modal({ title: 'Send these hours to ADP?', body: box, actions: [{ label: 'Cancel' }, { label: 'Send to ADP', primary: true, handler: function () { later(function () { go(false); }); } }] });
  }

  // ── Sent to ADP (history + one send's results) ────────────────────────
  async function drawSends(body) {
    body.innerHTML = '<div class="hr-sub" style="padding:10px 2px;">Loading…</div>';
    var r;
    try { r = await Api.get('/hr/adp/sends'); } catch (e) { body.innerHTML = '<div class="hr-note">' + esc(errMsg(e)) + '</div>'; return; }
    if (!body.isConnected) return;
    var list = r.rows || [];
    var rows = list.map(function (x) {
      var p = x.progress ? ' <span class="hr-sub">' + esc(x.progress.done + ' / ' + x.progress.of) + '</span>' : '';
      return '<tr>' + td('<b>' + esc(span(x.from, x.to)) + '</b>' + (x.kind === 'resend' ? '<div class="hr-sub">Resend of rejected rows</div>' : '') + (x.auto ? '<div class="hr-sub">Sent automatically</div>' : ''), false, true)
        + td('<span data-no-i18n>' + esc(x.batch_id || '') + '</span>', false, true) + td(statusPill(x.status) + p, false, true)
        + td(String(x.accepted) + ' / ' + String(x.total), true) + td(String(x.rejected + x.held), true) + td(String(x.unknown), true)
        + td(esc(x.by) + '<div class="hr-sub">' + esc(when(x.at)) + '</div>', false, true)
        + '<td style="text-align:center;white-space:nowrap;"><button type="button" data-open="' + x.id + '" title="View">👁️ View</button></td></tr>';
    });
    body.innerHTML = (r.is_admin ? '' : '<div class="hr-sub" style="margin-bottom:8px;">The results for the people at your centres. Sending is done by an agency admin.</div>')
      + (rows.length ? table(['Pay period', 'Batch', 'Status', { t: 'Accepted', r: 1 }, { t: 'Not sent', r: 1 }, { t: 'To check', r: 1 }, 'Sent by', ''], rows, ' data-kt-list data-kt-no-controls')
        : '<div class="hr-sub">Nothing has been sent to ADP through the connection yet.</div>')
      + '<div data-adp-send style="margin-top:14px;"></div>';
    body.querySelectorAll('[data-open]').forEach(function (b) { b.addEventListener('click', function () { S.openSend = +b.getAttribute('data-open'); showSend(body); }); });
    if (S.openSend) showSend(body);
  }

  async function showSend(body) {
    var host = body.querySelector('[data-adp-send]');
    if (!host || !S.openSend) return;
    var id = S.openSend, r;
    try { r = await Api.get('/hr/adp/sends/' + id); } catch (e) { host.innerHTML = '<div class="hr-note">' + esc(errMsg(e)) + '</div>'; return; }
    if (!host.isConnected || S.openSend !== id) return;
    var s = r.send, live = s.status === 'queued' || s.status === 'running';
    var rows = (r.rows || []).map(function (x) {
      var acts = r.is_admin && x.status === 'unknown' ? '<button type="button" data-yes="' + x.id + '" title="It is in ADP">✅ It is in ADP</button><button type="button" data-no="' + x.id + '" title="It is not in ADP">↩️ It is not in ADP</button>' : '';
      return '<tr>' + td('<b>' + esc(x.name) + '</b>', false, true) + td('<span data-no-i18n>' + esc(x.file_number || '—') + '</span>', false, true) + td(x.company_code || '—')
        + td(linesText(x.lines), false, true) + td(statusPill(x.status), false, true) + td(esc(x.message || '') + (x.request_id ? '<div class="hr-sub adp-mono" title="KiddieTrac request ID">' + esc(x.request_id) + '</div>' : ''), false, true)
        + '<td style="text-align:center;white-space:nowrap;">' + acts + '</td></tr>';
    });
    var fixable = r.is_admin && !live && (s.rejected + s.held) > 0;
    host.innerHTML = '<div class="kt-card" style="padding:12px 14px;" data-kt-nogrid><div class="hr-bar" style="margin:0 0 6px;"><b style="font-size:14px;">' + esc(span(s.from, s.to)) + ' · batch <span data-no-i18n>' + esc(s.batch_id || '') + '</span></b><span style="flex:1"></span>' + statusPill(s.status) + '</div>'
      + (live && s.progress ? '<div class="hr-sub">Sending… ' + esc(s.progress.done + ' of ' + s.progress.of) + ' done. You can leave this screen; the sender gets a notice when it finishes.</div>' : '')
      + (s.message ? '<div class="adp-fix">' + esc(s.message) + '</div>' : '')
      + (s.unknown ? '<div class="adp-fix">⚠️ ' + esc(s.unknown) + ' person(s) may or may not have reached ADP. Open the batch in ADP Workforce Now® and check; then mark each one here. KiddieTrac never sends them again by itself.</div>' : '')
      + table(['Person', 'File #', 'Co code', 'Sent', 'Result', 'ADP says', ''], rows, ' data-kt-list data-kt-no-controls')
      + (fixable ? '<div style="display:flex;justify-content:flex-end;margin-top:10px;"><button type="button" class="hr-b p" data-resend data-kt-iconized="1">Fix and resend rejected rows only</button></div>' : '') + '</div>';
    host.querySelectorAll('[data-yes],[data-no]').forEach(function (b) {
      b.addEventListener('click', function () {
        var yes = b.hasAttribute('data-yes'), rid = b.getAttribute(yes ? 'data-yes' : 'data-no');
        Api.post('/hr/adp/send-rows/' + rid + '/resolve', { arrived: yes }).then(function () { toast('✅', 'Marked', '', '#16A34A'); showSend(body); }, function (e) { toast('⚠️', 'Not marked', errMsg(e), '#B45309'); });
      });
    });
    var rb = host.querySelector('[data-resend]');
    if (rb) rb.addEventListener('click', function () {
      var k = key();
      var b2 = el('<div><div class="hr-sub">Only the people ADP did not accept (or KiddieTrac held back) are sent again, into the same batch, with today\'s numbers and matches. Fix their File #, codes or matches first. Nobody ADP accepted is sent twice.</div></div>');
      modal({ title: 'Resend the rejected rows?', body: b2, actions: [{ label: 'Cancel' }, { label: 'Resend', primary: true, handler: function () {
        Api.post('/hr/adp/sends/' + s.id + '/resend', { send_key: k }).then(function (x) { later(closeModal); S.openSend = x.send.id; drawSends(body); }, function (e) { toast('⚠️', 'Not resent', errMsg(e), '#B45309'); });
        return false;
      } }] });
    });
    if (live) setTimeout(function () { if (host.isConnected && S.openSend === id) { if (s.status !== 'queued' && s.status !== 'running') drawSends(body); else showSend(body); } }, 3000);
    else if (S.wasLive === id) { S.wasLive = null; drawSends(body); return; }
    if (live) S.wasLive = id;
  }

  // ── ADP workers (matching) ────────────────────────────────────────────
  async function drawWorkers(body) {
    body.innerHTML = '<div class="hr-sub" style="padding:10px 2px;">Loading…</div>';
    var r;
    try { r = await Api.get('/hr/adp/workers'); } catch (e) { body.innerHTML = '<div class="hr-note">' + esc(errMsg(e)) + '</div>'; return; }
    if (!body.isConnected) return;
    var pull = r.pull || {}, busy = pull.status === 'queued' || pull.status === 'running';
    var age = r.age_secs == null ? 'never read' : (r.age_secs < 3600 ? Math.max(1, Math.round(r.age_secs / 60)) + ' min ago' : Math.round(r.age_secs / 3600) + ' h ago');
    var head = '<div class="hr-bar" style="margin:0 0 8px;flex-wrap:wrap;gap:8px;"><div class="hr-sub">ADP worker list: <b data-no-i18n>' + esc(r.workers || 0) + '</b> worker(s), read ' + esc(age)
      + '. KiddieTrac only reads from ADP; it never changes anyone in ADP.</div><span style="flex:1"></span>'
      + '<button type="button" class="hr-b" data-pull' + (r.connected && !busy ? '' : ' disabled') + ' data-kt-iconized="1">' + (busy ? 'Reading from ADP…' : 'Refresh from ADP') + '</button></div>'
      + (pull.status === 'failed' ? '<div class="adp-fix">' + esc(pull.message || '') + '</div>' : '')
      + (!r.connected ? '<div class="hr-note">Connect to ADP first (ADP connection). <a href="#adp">Settings → ADP</a></div>' : '');
    var adpOnly = r.adp_only || [];
    var rows = (r.rows || []).map(function (p) {
      var w = p.worker, st;
      if (w) st = (p.problems || []).length ? pill('#FEF3C7', '#92400E', 'Check') : pill('#ECFDF5', '#047857', p.how === 'confirmed' ? 'Confirmed' : 'Matched by File #');
      else st = p.suggestion ? pill('#EFF6FF', '#1D4ED8', 'Suggested') : pill('#F1F5F9', '#475569', 'Not in ADP');
      var acts = (p.suggestion ? '<button type="button" data-ok="' + p.user_id + '" title="Confirm the match">✅ Confirm match</button>' : '')
        + (adpOnly.length ? '<button type="button" data-pick="' + p.user_id + '" title="Choose the ADP worker">🔗 Choose the ADP worker</button>' : '')
        + (p.how === 'confirmed' ? '<button type="button" data-unlink="' + p.user_id + '" title="Unlink">⛓️ Unlink</button>' : '');
      var adp = w ? esc(w.name) + '<div class="hr-sub"><span data-no-i18n>' + esc((w.file_number || '—') + ' · ' + (w.company_code || '—')) + '</span> · ' + esc(w.status || '') + '</div>'
        : (p.suggestion ? '<span class="hr-sub">' + esc(p.suggestion.name) + ' (<span data-no-i18n>' + esc(p.suggestion.file_number || '—') + '</span>): same name and e-mail</span>' : '—');
      return '<tr>' + td('<b>' + esc(p.name) + '</b><div class="hr-sub" data-no-i18n>' + esc((p.file_number || '—') + ' · ' + (p.company_code || '—')) + '</div>', false, true)
        + td(adp, false, true) + td(st + ((p.problems || []).length ? '<div class="hr-sub">' + p.problems.map(function (q) { return esc(q.text); }).join('<br>') + '</div>' : ''), false, true)
        + '<td style="text-align:center;white-space:nowrap;">' + acts + '</td></tr>';
    });
    var simple = function (title, list, fn) { return list.length ? '<div style="margin-top:12px;"><b style="font-size:14px;">' + esc(title) + ' (' + list.length + ')</b><ul style="margin:6px 0 0;padding-left:18px;font-size:13px;">' + list.map(fn).join('') + '</ul></div>' : ''; };
    body.innerHTML = head + (rows.length ? table(['KiddieTrac person (File # · company)', 'ADP worker', 'Match', ''], rows, ' data-kt-list') : '')
      + simple('In ADP, not in KiddieTrac', adpOnly, function (w) { return '<li>' + esc(w.name) + ' <span class="hr-sub" data-no-i18n>' + esc((w.file_number || '—') + ' · ' + (w.company_code || '—')) + '</span></li>'; })
      + simple('In KiddieTrac, not found in ADP', r.kt_only || [], function (p) { return '<li>' + esc(p.name) + (p.suggestion ? ' <span class="hr-sub">(suggested match above)</span>' : '') + '</li>'; })
      + simple('Terminated in ADP but still on staff here', r.terminated || [], function (p) { return '<li>' + esc(p.name) + '</li>'; })
      + '<div class="hr-sub" style="margin-top:10px;">A match by File # is used as is. A suggested match (same first and last name and the same e-mail address) is never used until you confirm it.</div>';
    var pb = body.querySelector('[data-pull]');
    if (pb) pb.addEventListener('click', function () { pb.disabled = true; Api.post('/hr/adp/workers/refresh', {}).then(function () { later(function () { drawWorkers(body); }); }, function (e) { pb.disabled = false; toast('⚠️', 'Not refreshed', errMsg(e), '#B45309'); }); });
    if (busy) setTimeout(function () { if (body.isConnected && S.view === 'workers') drawWorkers(body); }, 3000);
    var by = {}; (r.rows || []).forEach(function (p) { by[p.user_id] = p; });
    var link = function (uid, w) { Api.put('/hr/adp/workers/' + uid + '/link', { associate_oid: w.associate_oid, file_number: w.file_number }).then(function () { toast('✅', 'Matched', w.name, '#16A34A'); drawWorkers(body); }, function (e) { toast('⚠️', 'Not matched', errMsg(e), '#B45309'); }); };
    body.querySelectorAll('[data-ok]').forEach(function (b) { b.addEventListener('click', function () { var p = by[b.getAttribute('data-ok')]; link(p.user_id, p.suggestion); }); });
    body.querySelectorAll('[data-unlink]').forEach(function (b) { b.addEventListener('click', function () { Api.delete('/hr/adp/workers/' + b.getAttribute('data-unlink') + '/link').then(function () { drawWorkers(body); }, function (e) { toast('⚠️', 'Not unlinked', errMsg(e), '#B45309'); }); }); });
    body.querySelectorAll('[data-pick]').forEach(function (b) {
      b.addEventListener('click', function () {
        var p = by[b.getAttribute('data-pick')];
        var box = el('<div><div class="hr-sub" style="margin-bottom:8px;">' + esc(p.name) + ': which ADP worker is this? Only ADP workers not yet matched are listed.</div>'
          + '<select class="hr-i" data-f="w" style="width:100%;">' + adpOnly.map(function (w, i) { return '<option value="' + i + '">' + esc(w.name + ' · ' + (w.file_number || '—') + ' · ' + (w.company_code || '—')) + '</option>'; }).join('') + '</select></div>');
        modal({ title: 'Choose the ADP worker', body: box, actions: [{ label: 'Cancel' }, { label: 'Match', primary: true, handler: function () { link(p.user_id, adpOnly[+box.querySelector('[data-f="w"]').value]); } }] });
      });
    });
  }

  // ── ADP connection ────────────────────────────────────────────────────
  async function drawConnection(body) {
    body.innerHTML = '<div class="hr-sub" style="padding:10px 2px;">Loading…</div>';
    var r;
    try { r = await conn(true); } catch (e) { body.innerHTML = '<div class="hr-note">' + esc(errMsg(e)) + '</div>'; return; }
    if (!body.isConnected) return;
    var c = r.connection;
    var opt = function (map, v) { return Object.keys(map).map(function (k) { return '<option value="' + esc(k) + '"' + (k === v ? ' selected' : '') + '>' + esc(map[k]) + '</option>'; }).join(''); };
    var state = c.connected ? pill('#ECFDF5', '#047857', 'Connected') : c.status === 'failed' ? pill('#FEF2F2', '#B91C1C', 'Test failed') : c.status === 'setup' ? pill('#FEF3C7', '#92400E', 'Not tested yet') : pill('#F1F5F9', '#475569', 'Not connected');
    var certLine = c.has_certificate ? 'Certificate ends ' + day(c.cert_not_after) + (c.cert_days_left != null ? ' (' + c.cert_days_left + ' days)' : '') : 'No certificate yet';
    body.innerHTML = '<div class="hr-sub" style="margin-bottom:10px;">Works with ADP®: send approved, locked hours straight into ADP Workforce Now® (US or Canada). You need ADP API Central for your ADP account: it gives you a client ID, a client secret and a certificate. RUN Powered by ADP® uses the file instead.'
      + (r.product === 'run' ? ' <b>Your ADP product is set to RUN, so only the file is available.</b>' : '') + '</div>'
      + '<div class="kt-card" style="padding:12px 14px;margin-bottom:12px;" data-kt-nogrid><div class="hr-bar" style="margin:0;"><b style="font-size:14px;">Status</b><span style="flex:1"></span>' + state + '</div>'
      + '<div class="hr-sub" style="margin-top:6px;">' + esc(certLine) + (c.last_test_at ? ' · Last test ' + esc(when(c.last_test_at)) + ': ' + esc(c.last_test_message || '') : '') + '</div>'
      + (c.cert_days_left != null && c.cert_days_left <= 30 ? '<div class="adp-fix">⏰ The certificate ends in ' + esc(c.cert_days_left) + ' day(s). Make a new request file, give it to ADP and upload the new certificate.</div>' : '') + '</div>'
      // step 1
      + '<b style="font-size:14px;">1. ADP API Central project</b><div class="adp-grid" style="margin-top:6px;">'
      + '<div><label class="hr-l">Environment</label><select class="hr-i" data-f="environment" style="width:100%;">' + opt(c.environments, c.environment) + '</select></div>'
      + '<div><label class="hr-l">Country</label><select class="hr-i" data-f="region" style="width:100%;">' + opt(c.regions, c.region) + '</select></div>'
      + '<div><label class="hr-l">Client ID</label><input class="hr-i" data-f="client_id" autocomplete="off" placeholder="' + esc(c.client_id_masked ? 'Saved (' + c.client_id_masked + ')' : 'From ADP API Central') + '" style="width:100%;"></div>'
      + '<div><label class="hr-l">Client secret</label><input class="hr-i" type="password" data-f="client_secret" autocomplete="new-password" placeholder="' + esc(c.has_secret ? 'Saved (hidden)' : 'From ADP API Central') + '" style="width:100%;"></div>'
      + '<div><label class="hr-l">ADP code for regular hours</label><input class="hr-i" data-f="reg_code" maxlength="10" value="' + esc(c.reg_code || 'R') + '" style="width:100%;text-transform:uppercase;"></div>'
      + '<div><label class="hr-l">ADP code for overtime hours</label><input class="hr-i" data-f="ot_code" maxlength="10" value="' + esc(c.ot_code || 'O') + '" style="width:100%;text-transform:uppercase;"></div></div>'
      + '<div class="hr-sub" style="margin-top:4px;">Leave and reimbursement codes come from ADP settings. Saved secrets are never shown again; leave a box empty to keep what is saved.</div>'
      + '<label style="display:flex;gap:8px;align-items:flex-start;font-size:13px;margin-top:8px;"><input type="checkbox" class="kt-nosw" data-f="auto_send"' + (c.auto_send ? ' checked' : '') + '> <span>Send automatically when a whole pay period is approved and locked. Everything is checked first; if anything needs fixing, nothing is sent and the agency admins are told instead.</span></label>'
      + '<div style="display:flex;justify-content:flex-end;margin-top:8px;"><button type="button" class="hr-b p" data-save data-kt-iconized="1">Save</button></div>'
      // step 2
      + '<div style="margin-top:14px;"><b style="font-size:14px;">2. Certificate</b>'
      + '<div class="hr-sub" style="margin-top:4px;">Recommended: KiddieTrac makes the private key and keeps it on the server; you give ADP only the request file (CSR). In ADP API Central, upload the request file to your project, then download the certificate ADP issues and upload it here.</div>'
      + '<div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px;"><button type="button" class="hr-b" data-csr data-kt-iconized="1">' + (c.has_csr ? 'Make a new request file' : 'Make a request file (CSR)') + '</button>'
      + (c.has_csr ? '<button type="button" class="hr-b" data-csrdl data-kt-iconized="1">Download the request file</button>' : '') + '</div>'
      + '<div style="margin-top:8px;"><label class="hr-l">Certificate from ADP (.pem, .crt or .cer)</label><input type="file" class="hr-i" data-f="cert" accept=".pem,.crt,.cer,.txt"></div>'
      + '<details style="margin-top:6px;"><summary class="hr-sub" style="cursor:pointer;">I already have a certificate and its private key</summary><div class="hr-sub" style="margin:6px 0;">Only if ADP gave you a key made elsewhere. The key is stored encrypted and never shown again.</div>'
      + '<label class="hr-l">Private key (.key or .pem, no password)</label><input type="file" class="hr-i" data-f="key" accept=".key,.pem,.txt"></details>'
      + '<div style="display:flex;justify-content:flex-end;margin-top:8px;"><button type="button" class="hr-b" data-upload data-kt-iconized="1">Upload certificate</button></div>'
      + (c.has_certificate ? '<div class="hr-sub">Certificate: <span data-no-i18n>' + esc(c.cert_subject || '') + '</span> · ' + (c.cert_source === 'csr' ? 'made from KiddieTrac\'s request file' : 'uploaded with its key') + '</div>' : '') + '</div>'
      // step 3
      + '<div style="margin-top:14px;"><b style="font-size:14px;">3. Test the connection</b><div class="hr-sub" style="margin-top:4px;">KiddieTrac signs in to ADP with the certificate and reads one worker. Nothing is sent until a test passes, and a change to the ID, secret or certificate needs a new test.</div>'
      + '<div style="display:flex;justify-content:flex-end;margin-top:8px;gap:8px;"><button type="button" class="hr-b p" data-test' + (c.complete ? '' : ' disabled') + ' data-kt-iconized="1">Test connection</button></div><div data-testout></div></div>'
      + '<div class="hr-sub" data-msg style="color:#B91C1C;margin-top:8px;"></div>'
      + ((c.client_id_masked || c.has_key || c.has_certificate) ? '<div style="margin-top:16px;border-top:1px solid #E2E8F0;padding-top:10px;display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;"><span class="hr-sub">Disconnecting wipes the client ID, secret, key, request file, certificate and worker list. Sends already made stay in the history.</span><button type="button" class="hr-b" data-disc data-kt-iconized="1">Disconnect from ADP</button></div>' : '');
    var v = function (f) { var e = body.querySelector('[data-f="' + f + '"]'); return e ? (e.type === 'checkbox' ? e.checked : String(e.value || '').trim()) : ''; };
    var after = function (x, t) { S.conn = null; toast('✅', t, '', '#16A34A'); drawConnection(body); changed(); };
    body.querySelector('[data-save]').addEventListener('click', function () {
      msg(body, '');
      var o = { environment: v('environment'), region: v('region'), reg_code: v('reg_code').toUpperCase(), ot_code: v('ot_code').toUpperCase(), auto_send: v('auto_send') };
      if (v('client_id')) o.client_id = v('client_id');
      var sec = body.querySelector('[data-f="client_secret"]').value; if (sec) o.client_secret = sec;
      Api.put('/hr/adp/connection', o).then(function (x) { after(x, 'Saved'); }, function (e) { msg(body, errMsg(e)); });
    });
    var mk = function (confirm) {
      Api.post('/hr/adp/connection/csr', { confirm_replace: !!confirm }).then(function (x) { after(x, 'Request file made'); }, function (e) {
        if (e && e.status === 409 && e.data && e.data.confirm) {
          modal({ title: 'Make a new request file?', body: el('<div class="adp-fix" style="margin:0;">⚠️ ' + esc(e.data.message) + '</div>'), actions: [{ label: 'Cancel' }, { label: 'Make a new one', primary: true, handler: function () { later(function () { mk(true); }); } }] });
          return;
        }
        msg(body, errMsg(e));
      });
    };
    body.querySelector('[data-csr]').addEventListener('click', function () { mk(false); });
    var dl = body.querySelector('[data-csrdl]');
    if (dl) dl.addEventListener('click', async function () {
      try {
        var blob = await KT.fetchFileBlob((KT.API_BASE || '/api/v1') + '/hr/adp/connection/csr');
        var a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = 'kiddietrac-adp.csr'; document.body.appendChild(a); a.click();
        setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 2000);
      } catch (e) { toast('⚠️', 'Could not download', errMsg(e), '#B45309'); }
    });
    body.querySelector('[data-upload]').addEventListener('click', function () {
      msg(body, '');
      var cf = body.querySelector('[data-f="cert"]').files[0], kf = body.querySelector('[data-f="key"]').files[0];
      if (!cf) { msg(body, 'Choose the certificate file ADP gave you.'); return; }
      fileText(cf, function (ct) {
        var send = function (kt) { Api.post('/hr/adp/connection/certificate', kt ? { certificate: ct, private_key: kt } : { certificate: ct }).then(function (x) { after(x, 'Certificate saved'); }, function (e) { msg(body, errMsg(e)); }); };
        if (kf) fileText(kf, send); else send(null);
      });
    });
    var tb = body.querySelector('[data-test]');
    if (tb) tb.addEventListener('click', function () {
      tb.disabled = true; var out = body.querySelector('[data-testout]'); out.innerHTML = '<div class="hr-sub">Testing…</div>';
      Api.post('/hr/adp/connection/test', {}).then(function (x) {
        S.conn = null; changed(); out.innerHTML = x.ok ? '<div class="adp-ok">✅ ' + esc(x.message) + '</div>' : '<div class="adp-fix">⚠️ ' + esc(x.message) + '</div>';
        setTimeout(function () { if (body.isConnected) drawConnection(body); }, 1800);
      }, function (e) { tb.disabled = false; out.innerHTML = '<div class="hr-note">' + esc(errMsg(e)) + '</div>'; });
    });
    var db = body.querySelector('[data-disc]');
    if (db) db.addEventListener('click', function () {
      modal({ title: 'Disconnect from ADP?', body: el('<div class="adp-fix" style="margin:0;">The client ID, client secret, private key, request file, certificate and ADP worker list are wiped. To connect again you need a new request file and certificate from ADP.</div>'),
        actions: [{ label: 'Cancel' }, { label: 'Disconnect', primary: true, handler: function () { Api.delete('/hr/adp/connection').then(function (x) { after(x, 'Disconnected'); }, function (e) { toast('⚠️', 'Not disconnected', errMsg(e), '#B45309'); }); } }] });
    });
  }

  // ══ Settings -> ADP (#adp, 2026-12-05, Anthony: "add the ADP settings in the settings section like we did for Xero and
  // sage"). Same page shape as Settings -> Xero / Sage: hero, a status card, then the setup cards. The ADP settings
  // (file + codes) and the ADP connection are the same pieces the HR tab used (drawSettings / drawConnection, same
  // /hr/adp endpoints); the work (Export, Sent to ADP, Employee numbers, ADP workers) stays in HR -> Payroll -> ADP export.
  // Agency admins + platform admins (the API: HR add-on + agency admin). No HR add-on = the menu item shows the house
  // Upgrade lock (FeatureFlagController 'hr' hashes include 'adp').
  function changed() { if (typeof S.onChange === 'function') { try { S.onChange(); } catch (e) {} } }
  function chip(bg, fg, t) { return pill(bg, fg, t); }
  async function statusCard(box) {
    var c, st;
    try { c = await conn(true); st = await Api.get('/hr/adp/settings'); } catch (e) { box.innerHTML = '<div class="hr-note">' + esc(errMsg(e)) + '</div>'; return; }
    if (!box.isConnected) return;
    var k = c.connection, s = st.settings || {};
    var fileReady = !!(s.company_code || Object.keys(s.centre_codes || {}).length);
    var chips = [], attn = [];
    var envs = k.environments || {}, regs = k.regions || {};
    if (k.connected) chips.push(chip('#ECFDF5', '#047857', 'Connected (' + (k.environment === 'sandbox' ? 'sandbox' : 'production') + ', ' + (k.region === 'us' ? 'US' : 'Canada') + ')'));
    else if (fileReady || s.product === 'run') chips.push(chip('#EFF6FF', '#1D4ED8', 'File export only'));
    else chips.push(chip('#F1F5F9', '#475569', 'Not set up'));
    if (k.has_certificate && k.cert_not_after) chips.push(chip('#F1F5F9', '#334155', 'Certificate ends ' + day(k.cert_not_after)));
    if (k.status === 'failed') attn.push('The last connection test failed: ' + (k.last_test_message || ''));
    else if (k.status === 'setup' && (k.client_id_masked || k.has_certificate)) attn.push(k.complete ? 'Test the connection: nothing is sent until a test passes.' : 'Finish the connection: client ID, client secret and the certificate from ADP.');
    if (k.cert_days_left != null && k.cert_days_left < 0) attn.push('The certificate has ended. Make a new request file and upload the new certificate.');
    else if (k.cert_days_left != null && k.cert_days_left <= 30) attn.push('The certificate ends in ' + k.cert_days_left + ' day(s).');
    if (!fileReady && s.product !== 'run' && (k.connected || k.client_id_masked)) attn.push('Add your ADP company code under ADP settings.');
    if (attn.length) chips.push(chip('#FEF3C7', '#92400E', 'Needs attention'));
    box.innerHTML = '<div class="xr-h" style="display:flex;align-items:center;gap:10px;font-size:15px;font-weight:800;margin:0 0 8px;">🔌 <span>ADP</span><span style="flex:1"></span>' + chips.join(' ') + '</div>'
      + '<div class="hr-sub">Product: <b>' + esc((st.products || {})[s.product] || s.product || '') + '</b>'
      + (k.connected ? ' · Connected ' + esc(when(k.connected_at || k.last_test_at)) : '') + (k.auto_send ? ' · Sends automatically when a pay period is locked' : '') + '</div>'
      + (attn.length ? '<div class="adp-fix"><ul style="margin:0;padding-left:18px;">' + attn.map(function (a) { return '<li>' + esc(a) + '</li>'; }).join('') + '</ul></div>' : '')
      + '<div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px;">'
      + '<button type="button" class="hr-b" data-jump="settings" data-kt-iconized="1">Manage ADP settings</button>'
      + (s.product === 'run' ? '' : '<button type="button" class="hr-b" data-jump="connection" data-kt-iconized="1">Manage connection</button>')
      + '<span style="flex:1"></span><a class="hr-b p" href="#hr-payroll?tab=adp" data-kt-iconized="1" style="text-decoration:none;display:inline-flex;align-items:center;">Open ADP export</a></div>';
    box.querySelectorAll('[data-jump]').forEach(function (b) {
      b.addEventListener('click', function () { var t = document.querySelector('[data-adp-card="' + b.getAttribute('data-jump') + '"]'); if (t) t.scrollIntoView({ behavior: 'smooth', block: 'start' }); });
    });
  }
  async function renderSettingsPage(main) {
    css();
    try { if (window.KTHr && KTHr.css) KTHr.css(); } catch (e) {}   // the HR buttons / inputs (screen-hr.js loads with this page: lazy "d")
    S.conn = null;
    main.innerHTML = '<div class="xr-wrap" style="padding:20px 24px;max-width:1800px;margin:0 auto;">'
      + '<div class="kt-hero" style="background:linear-gradient(135deg,#1E293B 0%,#334155 55%,#475569 100%);">'
      + '<div class="kt-hero-greet">🔌 SETTINGS</div><h1>ADP</h1>'
      + '<div class="kt-hero-sub">Works with ADP®: make the paydata file for ADP Workforce Now® or RUN Powered by ADP®, or connect to ADP Workforce Now® (US or Canada) and send locked pay periods straight into a payroll batch. Product names are trademarks of their owners.</div></div>'
      + '<div class="kt-card adp-card" data-adp-status data-kt-nogrid></div>'
      + '<div class="kt-card adp-card" data-adp-card="settings" data-kt-nogrid><b class="adp-ct">ADP settings</b><div class="hr-sub" style="margin:2px 0 10px;">Product, company codes, pay frequency, batch ID and the earnings codes, used by the file and by the connection.</div><div data-body></div></div>'
      + '<div class="kt-card adp-card" data-adp-card="connection" data-kt-nogrid><b class="adp-ct">ADP connection</b><div class="hr-sub" style="margin:2px 0 10px;">ADP Workforce Now® only. Off until a connection test passes.</div><div data-body></div></div>'
      + '</div>';
    var st = main.querySelector('[data-adp-status]');
    S.onChange = function () { if (st.isConnected) statusCard(st); else S.onChange = null; };
    statusCard(st);
    drawSettings(main.querySelector('[data-adp-card="settings"] [data-body]'));
    drawConnection(main.querySelector('[data-adp-card="connection"] [data-body]'));
  }
  (function reg() {
    if (!(window.KT && KT.Shell && KT.Shell.registerScreen)) { setTimeout(reg, 200); return; }
    ['agency_admin', 'platform_admin'].forEach(function (r) { KT.Shell.registerScreen(r + ':adp', renderSettingsPage); });
  })();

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
