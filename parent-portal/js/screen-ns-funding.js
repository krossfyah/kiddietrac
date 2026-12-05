/* ═══════════════════════════════════════════════════════════════════
   KiddieTrac — Nova Scotia centres: funding and staffing (2026-12-05).

   Four tabs for licensed facilities in a Nova Scotia agency:
   - Fee reduction: mark a location as a funded centre (from a date); its
     invoices then carry the province's daily fee reduction as its own line
     per child; new registration / waitlist fees and fee increases are
     refused there, and existing ones are listed here.
   - Staffing: the acting director the director has designated (Reg. 35),
     and whether the director started before May 1, 2012.
   - QIG worksheet: per fixed 2-week reporting period, in the online claim
     form's order (space, fee reduction, wage compensation). Export only.
   - Subsidy claim: the Child Care Subsidy monthly claim, days by category
     within the limits, withdrawals; due by the 15th.

   #ns-funding (agency_admin, centre_director; platform admins inside an
   agency). Nova Scotia only: the menu item shows where /director/ns-funding
   answers enabled. API: /director/ns-funding* (NovaScotiaFundingController).
   House style: plain buttons in the last cell (kt-row-actions makes the ⋮),
   edits in the house popup.
   ═══════════════════════════════════════════════════════════════════ */
(function (window) {
  'use strict';
  var KT = window.KT || {};
  var Shell = KT.Shell, Api = KT.Api;
  if (!Shell || !Api) return;

  var BASE = '/director/ns-funding';
  var MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  var CARE = { full: 'Full day', part: 'Part day', after_school: 'After school' };
  var S = { tab: 'fees', centre: null, month: null, date: null, boot: null };

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; });
  }
  function day(ymd) {
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(ymd || '');
    return m ? MON[+m[2] - 1] + ' ' + (+m[3]) + ', ' + m[1] : '—';
  }
  function money(n) { return n == null ? '—' : '$' + (+n || 0).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
  function toast(icon, title, msg, colour) { if (KT.toast) KT.toast(icon, title, msg || '', colour); }

  var INPUT = 'box-sizing:border-box;height:32px;padding:4px 8px;border:1px solid #CBD5E1;border-radius:7px;font-size:13px;background:#fff;color:#0F172A;';
  var BTN = 'height:30px;padding:0 12px;border-radius:8px;border:1px solid #CBD5E1;background:#fff;color:#1E293B;font-size:12.5px;font-weight:600;cursor:pointer;';
  var PRIMARY = BTN + 'background:#0F2540;border-color:#0F2540;color:#fff;';
  var NOTE = 'background:#FFF7ED;border:1px solid #FED7AA;color:#7C2D12;border-radius:10px;padding:10px 12px;font-size:12.5px;margin:0 0 12px;';
  var INFO = 'background:#F1F5F9;border:1px solid #E2E8F0;color:#334155;border-radius:10px;padding:10px 12px;font-size:12.5px;margin:0 0 12px;line-height:1.5;';
  var TH = 'text-align:left;padding:8px 10px;font-size:12px;color:#475569;border-bottom:1px solid #E2E8F0;white-space:nowrap;';
  var TD = 'padding:8px 10px;font-size:13px;border-bottom:1px solid #F1F5F9;vertical-align:top;';
  var LBL = 'display:block;font-size:12px;font-weight:600;color:#475569;margin:0 0 4px;';

  function centre() { return ((S.boot && S.boot.centres) || []).filter(function (c) { return String(c.id) === String(S.centre); })[0] || null; }
  function tile(n, label, colour) {
    return '<div style="min-width:104px;padding:9px 13px;border:1px solid #E2E8F0;border-radius:12px;background:#fff;">'
      + '<div style="font:800 20px/1.1 system-ui,sans-serif;color:' + (colour || '#0F2540') + ';">' + esc(n) + '</div>'
      + '<div style="font-size:11.5px;color:#64748B;margin-top:2px;">' + esc(label) + '</div></div>';
  }
  function table(head, rows) {
    return '<div style="overflow-x:auto;border:1px solid #E2E8F0;border-radius:12px;background:#fff;margin:0 0 14px;"><table class="kt-table" style="width:100%;border-collapse:collapse;">'
      + '<thead><tr>' + head.map(function (h) { return '<th style="' + TH + '">' + esc(h) + '</th>'; }).join('') + '</tr></thead><tbody>' + rows.join('') + '</tbody></table></div>';
  }
  function flags(list) { return (list || []).length ? '<div style="font-size:11.5px;color:#92400E;margin-top:3px;">' + list.map(function (f) { return '⚠️ ' + esc(f); }).join('<br>') + '</div>' : ''; }
  function download(btn, path, filename) {
    if (!KT.fetchFileBlob) return;
    var base = KT.API_BASE || 'https://api.kiddietrac.com/api/v1';
    if (btn) btn.disabled = true;
    KT.fetchFileBlob(base + BASE + path).then(function (b) {
      var a = document.createElement('a');
      a.href = URL.createObjectURL(new Blob([b], { type: 'text/csv' }));
      a.download = filename + '.csv';
      document.body.appendChild(a); a.click(); a.remove();
      setTimeout(function () { URL.revokeObjectURL(a.href); }, 60000);
    }).catch(function (e) { toast('⚠️', 'Download failed', e && e.message, '#DC2626'); })
      .then(function () { if (btn) btn.disabled = false; });
  }

  // ── Fee reduction ─────────────────────────────────────────────────
  function paintFees(body) {
    var c = centre(), b = S.boot, f = (c && c.funding) || {};
    var rates = (b.fee_reduction && b.fee_reduction.rates) || {};
    body.innerHTML = (b.warnings.length ? '<div style="' + NOTE + '"><b>Fee rules at funded centres:</b><br>' + b.warnings.map(esc).join('<br>') + '</div>' : '')
      + '<div style="' + INFO + '"><span>At a funded centre each invoice shows the province\'s daily fee reduction as its own line for each child: the rate for the child\'s age group or program × their scheduled care days, never more than the fee. New registration or waitlist fees and fee increases are refused there.</span></div>'
      + '<div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;margin:0 0 14px;">'
      +   tile(f.funded ? 'Funded' : 'Not funded', esc(c ? c.name : ''), f.funded ? '#1E8E60' : '#64748B')
      +   (f.funded && f.funded_from ? tile(day(f.funded_from), 'Funded from') : '')
      +   '<button type="button" data-nsf-edit style="' + PRIMARY + '">Edit</button>'
      + '</div>'
      + '<h3 style="font-size:14px;margin:0 0 8px;">Daily fee reduction rates</h3>'
      + table(['Age group / program', 'Per day'], Object.keys(b.programs).map(function (k) {
        return '<tr><td style="' + TD + '">' + esc(b.programs[k]) + '</td><td style="' + TD + '">' + money(rates[k]) + '</td></tr>';
      }))
      + '<div style="font-size:12px;color:#64748B;">' + esc((b.fee_reduction && b.fee_reduction.source) || '') + '</div>';
    body.querySelector('[data-nsf-edit]').onclick = function () { openFunding(body, c); };
  }
  function openFunding(body, c) {
    var f = c.funding || {}, b = S.boot, progs = f.room_programs || {};
    var opts = function (sel) { return '<option value="">By age (default)</option>' + Object.keys(b.programs).map(function (k) { return '<option value="' + k + '"' + (sel === k ? ' selected' : '') + '>' + esc(b.programs[k]) + '</option>'; }).join(''); };
    var wrap = document.createElement('div');
    wrap.innerHTML = '<label style="display:flex;gap:8px;align-items:center;margin:0 0 12px;font-size:13px;"><input type="checkbox" data-nsf-on' + (f.funded ? ' checked' : '') + '> <span>This location is a funded centre (Quality Investment Grant agreement)</span></label>'
      + '<label style="display:block;margin:0 0 12px;"><span style="' + LBL + '">Funded from</span><input type="date" data-nsf-from value="' + esc(f.funded_from || '') + '" style="' + INPUT + '"></label>'
      + '<div style="' + LBL + '">Program by room <span style="font-weight:400;color:#94A3B8;">(optional - otherwise by the child\'s age)</span></div>'
      + (c.rooms || []).map(function (r) { return '<label style="display:flex;gap:8px;align-items:center;margin:0 0 6px;font-size:13px;"><span style="min-width:120px;">' + esc(r.name) + '</span><select data-nsf-room="' + r.id + '" style="' + INPUT + 'flex:1;">' + opts(progs[String(r.id)]) + '</select></label>'; }).join('');
    Shell.Modal.open({ title: 'Funded centre', body: wrap, actions: [{ label: 'Cancel' }, { label: 'Save', primary: true, busyLabel: 'Saving…', handler: function () {
      var rp = {};
      wrap.querySelectorAll('[data-nsf-room]').forEach(function (s) { if (s.value) rp[s.getAttribute('data-nsf-room')] = s.value; });
      return Api.post(BASE + '/centre', { centre_id: c.id, funded: wrap.querySelector('[data-nsf-on]').checked, funded_from: wrap.querySelector('[data-nsf-from]').value || null, room_programs: rp })
        .then(function (r) { toast('✅', 'Saved', r && r.message, '#16A34A'); reload(); })
        .catch(function (e) { toast('⚠️', 'Could not save', e && e.message, '#DC2626'); return false; });
    } }] });
  }

  // ── Staffing ──────────────────────────────────────────────────────
  function paintStaffing(body) {
    var c = centre(), st = (c && c.staffing) || {};
    var acting = (c.staff || []).filter(function (p) { return String(p.id) === String(st.acting_director_id); })[0];
    body.innerHTML = '<div style="' + INFO + '"><span>The director or the acting director they designate must be at the centre during all operating hours. An acting director needs Level 1 or higher; after 3 weeks they need the director\'s qualifications (Level 2 or 3) or the Minister\'s approval. Two thirds of the staff the ratios require must be classified. The Room ratios screen checks this live.</span></div>'
      + table(['Acting director', 'Since', 'Director started before May 1, 2012', ''], ['<tr><td style="' + TD + '">' + (acting ? esc(acting.name) + ' <span style="color:#64748B;">· ' + esc(acting.level) + '</span>' : '<span style="color:#B45309;">None designated</span>') + '</td>'
        + '<td style="' + TD + '">' + (st.acting_since ? day(st.acting_since) : '—') + '</td><td style="' + TD + '">' + (st.director_before_2012 ? 'Yes - Level 1 is enough' : 'No') + '</td>'
        + '<td style="' + TD + '" class="kt-row-actions"><button type="button" data-nss-edit style="' + BTN + '">Edit</button></td></tr>']);
    body.querySelector('[data-nss-edit]').onclick = function () {
      var wrap = document.createElement('div');
      wrap.innerHTML = '<label style="display:block;margin:0 0 12px;"><span style="' + LBL + '">Acting director</span><select data-nss-who style="' + INPUT + 'width:100%;"><option value="">None</option>'
        + (c.staff || []).map(function (p) { return '<option value="' + p.id + '"' + (String(p.id) === String(st.acting_director_id) ? ' selected' : '') + '>' + esc(p.name) + ' · ' + esc(p.level) + '</option>'; }).join('') + '</select></label>'
        + '<label style="display:block;margin:0 0 12px;"><span style="' + LBL + '">Acting since <span style="font-weight:400;color:#94A3B8;">(when the director is away for a stretch)</span></span><input type="date" data-nss-since value="' + esc(st.acting_since || '') + '" style="' + INPUT + '"></label>'
        + '<label style="display:flex;gap:8px;align-items:center;margin:0 0 8px;font-size:13px;"><input type="checkbox" data-nss-d12' + (st.director_before_2012 ? ' checked' : '') + '> <span>The director began as a facility director before May 1, 2012</span></label>'
        + '<label style="display:flex;gap:8px;align-items:center;font-size:13px;"><input type="checkbox" data-nss-a12' + (st.acting_before_2012 ? ' checked' : '') + '> <span>The acting director held Level 1 as a director before May 1, 2012</span></label>';
      Shell.Modal.open({ title: 'Acting director', body: wrap, actions: [{ label: 'Cancel' }, { label: 'Save', primary: true, busyLabel: 'Saving…', handler: function () {
        return Api.post(BASE + '/staffing', { centre_id: c.id, acting_director_id: +wrap.querySelector('[data-nss-who]').value || null, acting_since: wrap.querySelector('[data-nss-since]').value || null,
          director_before_2012: wrap.querySelector('[data-nss-d12]').checked, acting_before_2012: wrap.querySelector('[data-nss-a12]').checked })
          .then(function () { toast('✅', 'Saved', '', '#16A34A'); reload(); })
          .catch(function (e) { toast('⚠️', 'Could not save', e && e.message, '#DC2626'); return false; });
      } }] });
    };
  }

  // ── QIG worksheet ─────────────────────────────────────────────────
  function paintQig(body) {
    var periods = S.boot.periods || [];
    if (!S.date) S.date = (S.boot.period && S.boot.period.from) || S.boot.today;
    body.innerHTML = '<label style="display:block;margin:0 0 12px;"><span style="' + LBL + '">Reporting period</span><select data-nsq-p style="' + INPUT + 'min-width:280px;">'
      + periods.map(function (p) { return '<option value="' + p.from + '"' + (p.from === S.date ? ' selected' : '') + '>' + esc(p.year + ' · ' + p.n + ': ' + day(p.from) + ' – ' + day(p.to)) + '</option>'; }).join('') + '</select></label>'
      + '<div data-nsq-body><p style="color:#64748B;font-size:13px;">Loading…</p></div>';
    body.querySelector('[data-nsq-p]').onchange = function () { S.date = this.value; paintQigBody(body.querySelector('[data-nsq-body]')); };
    paintQigBody(body.querySelector('[data-nsq-body]'));
  }
  function paintQigBody(el) {
    var qs = '?centre_id=' + encodeURIComponent(S.centre) + '&date=' + encodeURIComponent(S.date);
    Api.get(BASE + '/qig' + qs).then(function (w) {
      var sp = w.space;
      el.innerHTML = (w.unconfirmed.length ? '<div style="' + NOTE + '"><b>To be confirmed:</b> ' + w.unconfirmed.map(esc).join('; ') + '</div>' : '')
        + (w.submitted ? '<div style="' + INFO + '">Marked submitted ' + esc(w.submitted.at) + (w.submitted.by ? ' by ' + esc(w.submitted.by) : '') + (w.submitted.note ? ' · ' + esc(w.submitted.note) : '') + '</div>' : '')
        + '<div style="display:flex;gap:8px;flex-wrap:wrap;margin:0 0 12px;"><button type="button" data-nsq-csv style="' + BTN + '">Download CSV</button><button type="button" data-nsq-done style="' + PRIMARY + '">Mark as submitted</button></div>'
        + '<h3 style="font-size:14px;margin:0 0 8px;">1. Space information</h3>'
        + '<div style="display:flex;gap:10px;flex-wrap:wrap;margin:0 0 14px;">' + Object.keys(sp.capacity_by_group).map(function (g) { return tile(sp.capacity_by_group[g], 'Capacity · ' + g); }).join('')
        + tile(sp.licensed_capacity, 'Licensed capacity') + tile(sp.average_daily_enrolment, 'Average daily enrolment') + tile(sp.vacancy, 'Vacancy') + tile(sp.waitlist, 'Wait list') + tile(sp.operating_hours || '—', 'Operating hours') + '</div>'
        + '<h3 style="font-size:14px;margin:0 0 8px;">2. Fee reduction' + (w.funded ? '' : ' <span style="font-weight:400;color:#64748B;">(not a funded centre in this period)</span>') + '</h3>'
        + table(['Age group / program', 'Children', 'Days enrolled', 'Daily fee (average)', 'Reduction rate', 'Reduction'], w.fee_reduction.map(function (r) {
          return '<tr><td style="' + TD + '">' + esc(r.label) + '</td><td style="' + TD + '">' + r.children + '</td><td style="' + TD + '">' + r.days_enrolled + '</td><td style="' + TD + '">' + money(r.daily_fee) + '</td><td style="' + TD + '">' + money(r.reduction_rate) + '</td><td style="' + TD + '">' + money(r.reduction) + '</td></tr>';
        }))
        + '<h3 style="font-size:14px;margin:0 0 8px;">3. Wage compensation</h3>'
        + table(['Name', 'Position', 'Level', 'APP', 'Classification no.', 'Step', 'Hours', 'Funding rate', 'Estimate', ''], w.staff.map(function (s, i) {
          return '<tr><td style="' + TD + '">' + esc(s.name) + flags(s.flags) + '</td><td style="' + TD + '">' + esc(s.position_label) + '</td><td style="' + TD + '">' + esc(s.level_label) + '</td><td style="' + TD + '">' + (s.app ? 'Yes' : 'No') + '</td>'
            + '<td style="' + TD + '">' + esc(s.classification_number || '—') + '</td><td style="' + TD + '">' + (s.step || '—') + '</td><td style="' + TD + '">' + s.hours + '</td><td style="' + TD + '">' + money(s.rate) + '</td><td style="' + TD + '">' + money(s.estimate) + '</td>'
            + '<td style="' + TD + '" class="kt-row-actions"><button type="button" data-nsq-edit="' + i + '" style="' + BTN + '">Edit</button></td></tr>';
        }))
        + '<div style="font-size:12.5px;color:#334155;margin:0 0 8px;"><b>Estimated wage funding:</b> ' + money(w.wage_estimate_total) + (w.fee_reduction_total != null ? ' · <b>Fee reductions:</b> ' + money(w.fee_reduction_total) : '') + ' <span style="color:#64748B;">- estimates; the Department calculates the grant from the online form.</span></div>'
        + '<ul style="font-size:12px;color:#64748B;margin:0;padding-left:18px;">' + w.notes.map(function (n) { return '<li>' + esc(n) + '</li>'; }).join('') + '</ul>';
      el.querySelector('[data-nsq-csv]').onclick = function () { download(this, '/qig/export' + qs, 'qig-worksheet-' + S.date); };
      el.querySelector('[data-nsq-done]').onclick = function () {
        var wrap = document.createElement('div');
        wrap.innerHTML = '<p style="font-size:13px;color:#334155;margin:0 0 10px;">Keep a copy of this worksheet as submitted on the online claim form.</p><label><span style="' + LBL + '">Note <span style="font-weight:400;color:#94A3B8;">(optional)</span></span><input type="text" maxlength="120" data-nsq-note style="' + INPUT + 'width:100%;"></label>';
        Shell.Modal.open({ title: 'Mark as submitted', body: wrap, actions: [{ label: 'Cancel' }, { label: 'Save', primary: true, busyLabel: 'Saving…', handler: function () {
          return Api.post(BASE + '/qig/submitted', { centre_id: S.centre, date: S.date, note: wrap.querySelector('[data-nsq-note]').value || null })
            .then(function (r) { toast('✅', 'Saved', r && r.message, '#16A34A'); paintQigBody(el); })
            .catch(function (e) { toast('⚠️', 'Could not save', e && e.message, '#DC2626'); return false; });
        } }] });
      };
      el.querySelectorAll('[data-nsq-edit]').forEach(function (btn) { btn.onclick = function () { openPlacement(el, w.staff[+btn.getAttribute('data-nsq-edit')]); }; });
    }).catch(function (e) { el.innerHTML = '<div style="' + NOTE + '">' + esc((e && e.message) || 'Could not load the worksheet.') + '</div>'; });
  }
  function openPlacement(el, s) {
    var pos = S.boot.positions, wrap = document.createElement('div');
    wrap.innerHTML = '<div style="font-size:13px;color:#334155;margin:0 0 10px;"><b>' + esc(s.name) + '</b> · ' + esc(s.level_label) + '</div>'
      + '<label style="display:block;margin:0 0 10px;"><span style="' + LBL + '">Position</span><select data-nsp-pos style="' + INPUT + 'width:100%;">' + Object.keys(pos).map(function (k) { return '<option value="' + k + '"' + (k === s.position ? ' selected' : '') + '>' + esc(pos[k]) + '</option>'; }).join('') + '</select></label>'
      + '<label style="display:block;margin:0 0 10px;"><span style="' + LBL + '">Step on the wage scale</span><select data-nsp-step style="' + INPUT + '"><option value="">Not set</option>' + [1, 2, 3, 4, 5].map(function (n) { return '<option value="' + n + '"' + (n === s.step ? ' selected' : '') + '>Step ' + n + '</option>'; }).join('') + '</select></label>'
      + '<div style="font-size:12px;color:#64748B;margin:0 0 10px;">One step per year of at least 1,080 hours worked as a trained ECE (any setting); the step carries over when the level changes.</div>'
      + '<label style="display:flex;gap:8px;align-items:center;font-size:13px;"><input type="checkbox" data-nsp-app' + (s.app ? ' checked' : '') + '> <span>Advanced Practitioner Program premium (Level 2 or 3)</span></label>';
    Shell.Modal.open({ title: 'QIG placement', body: wrap, actions: [{ label: 'Cancel' }, { label: 'Save', primary: true, busyLabel: 'Saving…', handler: function () {
      return Api.post(BASE + '/qig/staff', { centre_id: S.centre, user_id: s.user_id, position: wrap.querySelector('[data-nsp-pos]').value, step: +wrap.querySelector('[data-nsp-step]').value || null, app: wrap.querySelector('[data-nsp-app]').checked })
        .then(function () { toast('✅', 'Saved', '', '#16A34A'); paintQigBody(el); })
        .catch(function (e) { toast('⚠️', 'Could not save', e && e.message, '#DC2626'); return false; });
    } }] });
  }

  // ── Subsidy claim ─────────────────────────────────────────────────
  function paintSubsidy(body) {
    if (!S.month) S.month = S.boot.month;
    body.innerHTML = '<label style="display:block;margin:0 0 12px;"><span style="' + LBL + '">Month</span><input type="month" data-nsc-m value="' + esc(S.month) + '" style="' + INPUT + '"></label><div data-nsc-body><p style="color:#64748B;font-size:13px;">Loading…</p></div>';
    body.querySelector('[data-nsc-m]').onchange = function () { if (/^\d{4}-\d{2}$/.test(this.value)) { S.month = this.value; paintSubsidyBody(body.querySelector('[data-nsc-body]')); } };
    paintSubsidyBody(body.querySelector('[data-nsc-body]'));
  }
  function paintSubsidyBody(el) {
    var qs = '?centre_id=' + encodeURIComponent(S.centre) + '&month=' + encodeURIComponent(S.month);
    Api.get(BASE + '/subsidy' + qs).then(function (cl) {
      el.innerHTML = '<div style="' + INFO + '">Due by <b>' + esc(day(cl.due)) + '</b>. ' + cl.working_days + ' working days. Limits: ' + cl.limits.sick + ' sick and ' + cl.limits.absent + ' absent days a month; ' + cl.limits.vacation_per_year + ' vacation days a year (April to March). Days over a limit are not claimed unless the caseworker approves them.</div>'
        + (cl.submitted ? '<div style="' + INFO + '">Marked submitted ' + esc(cl.submitted.at) + (cl.submitted.by ? ' by ' + esc(cl.submitted.by) : '') + '</div>' : '')
        + '<div style="display:flex;gap:10px;flex-wrap:wrap;margin:0 0 12px;">' + tile(cl.totals.children, 'Children') + tile(cl.totals.days, 'Days claimed') + tile(money(cl.totals.amount), 'Total claimed') + tile(cl.totals.flags, 'To check', cl.totals.flags ? '#B45309' : '#1E8E60') + '</div>'
        + '<div style="display:flex;gap:8px;flex-wrap:wrap;margin:0 0 12px;"><button type="button" data-nsc-csv style="' + BTN + '">Download CSV</button><button type="button" data-nsc-done style="' + PRIMARY + '">Mark as submitted</button></div>'
        + (cl.lines.length ? table(['Child', 'Client ID', 'Care', 'Present', 'Sick', 'Absent', 'Holiday', 'Vacation', 'Other', 'Days', 'Rate', 'Claimed', ''], cl.lines.map(function (l, i) {
          var c = l.claim;
          return '<tr><td style="' + TD + '">' + esc(l.name) + (l.withdrawn ? ' <span class="kt-pill kt-pill-warning" style="font-size:11px;">Withdrawn ' + esc(day(l.withdrawn)) + '</span>' : '') + flags(l.flags) + '</td><td style="' + TD + '">' + esc(l.client_id || '—') + '</td><td style="' + TD + '">' + esc(CARE[l.type_of_care] || '—') + '</td>'
            + [c.present, c.sick, c.absent, c.holiday, c.vacation, c.other, l.days].map(function (n) { return '<td style="' + TD + '">' + n + '</td>'; }).join('')
            + '<td style="' + TD + '">' + money(l.rate) + '</td><td style="' + TD + '">' + money(l.amount) + '</td><td style="' + TD + '" class="kt-row-actions"><button type="button" data-nsc-edit="' + i + '" style="' + BTN + '">Edit</button></td></tr>';
        })) : '<div style="' + INFO + '">No children with a subsidy at this location in ' + esc(S.month) + '.</div>');
      el.querySelector('[data-nsc-csv]').onclick = function () { download(this, '/subsidy/export' + qs, 'subsidy-claim-' + S.month); };
      el.querySelector('[data-nsc-done]').onclick = function () {
        var box = document.createElement('div');
        box.innerHTML = '<p style="font-size:13px;color:#334155;margin:0;">Keep a copy of this claim as sent to the Department. The reminder stops for this month.</p>';
        Shell.Modal.open({ title: 'Mark as submitted', body: box, actions: [{ label: 'Cancel' }, { label: 'Save', primary: true, busyLabel: 'Saving…', handler: function () {
          return Api.post(BASE + '/subsidy/submitted', { centre_id: S.centre, month: S.month })
            .then(function (r) { toast('✅', 'Saved', r && r.message, '#16A34A'); paintSubsidyBody(el); })
            .catch(function (e) { toast('⚠️', 'Could not save', e && e.message, '#DC2626'); return false; });
        } }] });
      };
      el.querySelectorAll('[data-nsc-edit]').forEach(function (btn) { btn.onclick = function () { openChild(el, cl.lines[+btn.getAttribute('data-nsc-edit')]); }; });
    }).catch(function (e) { el.innerHTML = '<div style="' + NOTE + '">' + esc((e && e.message) || 'Could not load the claim.') + '</div>'; });
  }
  function openChild(el, l) {
    var wrap = document.createElement('div');
    wrap.innerHTML = '<div style="font-size:13px;color:#334155;margin:0 0 10px;"><b>' + esc(l.name) + '</b></div>'
      + '<label style="display:block;margin:0 0 10px;"><span style="' + LBL + '">Client ID number</span><input type="text" maxlength="40" data-nsk-id value="' + esc(l.client_id || '') + '" style="' + INPUT + 'width:100%;"></label>'
      + '<label style="display:block;margin:0 0 10px;"><span style="' + LBL + '">Type of care</span><select data-nsk-care style="' + INPUT + '"><option value="">Not set</option>' + Object.keys(CARE).map(function (k) { return '<option value="' + k + '"' + (k === l.type_of_care ? ' selected' : '') + '>' + CARE[k] + '</option>'; }).join('') + '</select></label>'
      + '<label style="display:block;margin:0 0 10px;"><span style="' + LBL + '">Extra sick days the caseworker approved this month</span><input type="number" min="0" max="23" data-nsk-sick value="0" style="' + INPUT + 'width:100px;"></label>'
      + '<label style="display:flex;gap:8px;align-items:center;font-size:13px;"><input type="checkbox" data-nsk-vac' + (l.extra_vacation ? ' checked' : '') + '> <span>5 extra vacation days (shared custody or court-ordered access, documented)</span></label>';
    Shell.Modal.open({ title: 'Subsidy details', body: wrap, actions: [{ label: 'Cancel' }, { label: 'Save', primary: true, busyLabel: 'Saving…', handler: function () {
      return Api.post(BASE + '/subsidy/child', { centre_id: S.centre, month: S.month, child_id: l.child_id, client_id: wrap.querySelector('[data-nsk-id]').value || null,
        type_of_care: wrap.querySelector('[data-nsk-care]').value || null, extra_sick_days: +wrap.querySelector('[data-nsk-sick]').value || 0, extra_vacation: wrap.querySelector('[data-nsk-vac]').checked })
        .then(function () { toast('✅', 'Saved', '', '#16A34A'); paintSubsidyBody(el); })
        .catch(function (e) { toast('⚠️', 'Could not save', e && e.message, '#DC2626'); return false; });
    } }] });
  }

  // ── Shell ─────────────────────────────────────────────────────────
  var MAIN = null;
  function paintTab(main) {
    main.querySelectorAll('[data-nsf-tab]').forEach(function (b) { var on = b.getAttribute('data-nsf-tab') === S.tab; b.style.background = on ? '#0F2540' : '#fff'; b.style.color = on ? '#fff' : '#1E293B'; });
    var body = main.querySelector('[data-nsf-body]');
    if (!centre()) { body.innerHTML = '<div style="' + NOTE + '">No licensed facilities to show. Family homes are not covered here.</div>'; return; }
    ({ fees: paintFees, staffing: paintStaffing, qig: paintQig, subsidy: paintSubsidy })[S.tab](body);
  }
  function reload() { if (MAIN) render(MAIN); }

  async function render(main) {
    MAIN = main;
    var h = (location.hash.split('?')[1] || '');
    h.split('&').forEach(function (kv) { var p = kv.split('='); if (p[0] === 'tab' && p[1]) S.tab = p[1]; if (p[0] === 'centre_id' && p[1]) S.centre = p[1]; if (p[0] === 'month' && /^\d{4}-\d{2}$/.test(p[1] || '')) S.month = p[1]; });
    var head = '<div class="kt-page-hero"><h2>🧾 Nova Scotia funding</h2><p>Fee reductions at funded centres, the acting director, the QIG worksheet for each reporting period and the monthly Child Care Subsidy claim.</p></div>';
    main.innerHTML = '<div class="kt-section" data-nsf-root>' + head + '<p style="color:#64748B;font-size:13px;">Loading…</p></div>';
    var data;
    try { data = await Api.get(BASE); }
    catch (e) { main.innerHTML = '<div class="kt-section" data-nsf-root>' + head + '<div style="' + NOTE + '">' + esc((e && e.message) || 'Only agency admins and directors can open this screen.') + '</div></div>'; return; }
    if (!data.enabled) { main.innerHTML = '<div class="kt-section" data-nsf-root>' + head + '<div style="' + NOTE + '">' + esc(data.message) + '</div></div>'; return; }
    S.boot = data;
    if (S.centre && !data.centres.some(function (c) { return String(c.id) === String(S.centre); })) S.centre = null;
    if (!S.centre && data.centres.length) S.centre = String(data.centres[0].id);
    var tabs = [['fees', 'Fee reduction'], ['staffing', 'Staffing'], ['qig', 'QIG worksheet'], ['subsidy', 'Subsidy claim']];
    if (!tabs.some(function (t) { return t[0] === S.tab; })) S.tab = 'fees';
    main.innerHTML = '<div class="kt-section" data-nsf-root>' + head
      + '<div style="display:flex;gap:8px;flex-wrap:wrap;margin:0 0 12px;">' + tabs.map(function (t) { return '<button type="button" data-nsf-tab="' + t[0] + '" style="' + BTN + '">' + esc(t[1]) + '</button>'; }).join('') + '</div>'
      + '<label style="display:block;margin:0 0 14px;"><span style="' + LBL + '">Location</span><select data-nsf-centre style="' + INPUT + 'min-width:220px;">'
      +   data.centres.map(function (c) { return '<option value="' + c.id + '"' + (String(c.id) === String(S.centre) ? ' selected' : '') + '>' + esc(c.name) + '</option>'; }).join('')
      + '</select></label><div data-nsf-body></div></div>';
    main.querySelectorAll('[data-nsf-tab]').forEach(function (b) { b.onclick = function () { S.tab = b.getAttribute('data-nsf-tab'); paintTab(main); }; });
    main.querySelector('[data-nsf-centre]').onchange = function () { S.centre = this.value || null; paintTab(main); };
    paintTab(main);
  }

  ['agency_admin', 'centre_director', 'platform_admin'].forEach(function (r) { Shell.registerScreen(r + ':ns-funding', render); });
})(window);
