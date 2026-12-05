/* ═══════════════════════════════════════════════════════════════════
   KiddieTrac — Alberta funding claims (2026-12-04).

   The Affordability Grant monthly claim sheet and the ECE Workforce
   Supports hours, for the agency to transcribe into the Child Care
   Licensing Portal (no public API: export, never submit). Per child: age
   category, the hours registered for the month (carried forward until
   changed), attendance, the parent fee charged against the flat-fee limit.
   "Mark as entered" keeps a snapshot for six years. Each location keeps its
   Schedule A fees (from a date) for an estimated grant per child - an
   estimate, the portal's figure is final - and a child away all month with
   the grant team's approval can be marked as an approved absence.

   #ab-funding (agency_admin, centre_director; platform admins inside an
   agency). Alberta only: the menu item shows where /director/ab-funding
   answers enabled. API: /director/ab-funding* (AlbertaFundingController).
   Rates, caps and thresholds are a platform setting; platform admins edit
   them on the "Rates and caps" tab, and any figure not yet confirmed is
   marked on every tab. House style: plain buttons in the last cell
   (kt-row-actions makes the ⋮), edits in the house popup.
   ═══════════════════════════════════════════════════════════════════ */
(function (window) {
  'use strict';
  var KT = window.KT || {};
  var Shell = KT.Shell, Api = KT.Api;
  if (!Shell || !Api) return;

  var BASE = '/director/ab-funding';
  var CAT = { full: 'Full time', part: 'Part time', under: 'Under 50 h', preschool: 'Preschool' };
  var STATUS = {
    claim: ['Claim', '#1E8E60', '#E7F4EC'], approved_absence: ['Approved absence', '#1F6FB2', '#E8F1FB'], zero: ['Zero attendance', '#AE7015', '#FBF1DC'],
    not_set: ['Hours not set', '#BE4038', '#FBE9E6'], not_eligible: ['Not eligible', '#64748B', '#F1F5F9']
  };
  var MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  var S = { tab: 'claim', centre: null, month: null, boot: null };

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; });
  }
  function day(ymd) {
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(ymd || '');
    return m ? MON[+m[2] - 1] + ' ' + (+m[3]) + ', ' + m[1] : '—';
  }
  function money(n) { return '$' + (+n || 0).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
  function monthLabel(ym) { var m = /^(\d{4})-(\d{2})$/.exec(ym || ''); return m ? ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'][+m[2] - 1] + ' ' + m[1] : ym; }
  function pill(st) {
    var s = STATUS[st] || [st, '#475569', '#F1F5F9'];
    return '<span style="font:700 11px/1 system-ui,sans-serif;padding:4px 9px;border-radius:100px;background:' + s[2] + ';color:' + s[1] + ';white-space:nowrap;">' + esc(s[0]) + '</span>';
  }
  function toast(icon, title, msg, colour) { if (KT.toast) KT.toast(icon, title, msg || '', colour); }
  function isPlatform() {
    var u = {};
    try { u = JSON.parse(sessionStorage.getItem('kt_user') || localStorage.getItem('kt_user') || '{}'); } catch (e) {}
    return Array.isArray(u.roles) && u.roles.indexOf('platform_admin') !== -1;
  }

  var INPUT = 'box-sizing:border-box;height:32px;padding:4px 8px;border:1px solid #CBD5E1;border-radius:7px;font-size:13px;background:#fff;color:#0F172A;';
  var BTN = 'height:30px;padding:0 12px;border-radius:8px;border:1px solid #CBD5E1;background:#fff;color:#1E293B;font-size:12.5px;font-weight:600;cursor:pointer;';
  var PRIMARY = BTN + 'background:#0F2540;border-color:#0F2540;color:#fff;';
  var NOTE = 'background:#FFF7ED;border:1px solid #FED7AA;color:#7C2D12;border-radius:10px;padding:10px 12px;font-size:12.5px;margin:0 0 12px;';

  function tile(n, label, colour) {
    return '<div style="min-width:104px;padding:9px 13px;border:1px solid #E2E8F0;border-radius:12px;background:#fff;">'
      + '<div style="font:800 20px/1.1 system-ui,sans-serif;color:' + colour + ';">' + esc(n) + '</div>'
      + '<div style="font-size:11.5px;color:#64748B;margin-top:2px;">' + esc(label) + '</div></div>';
  }
  function unconfirmedNote(st) {
    var u = (st && st.unconfirmed) || [];
    if (!u.length) return '';
    return '<div style="' + NOTE + '"><b><span>To be confirmed</span>:</b> ' + u.map(esc).join('; ')
      + '. <span>These figures have not been checked against a published source yet - treat the result as a guide.</span></div>';
  }

  function download(btn, path, filename, format) {
    if (!KT.fetchFileBlob) return;
    var base = KT.API_BASE || 'https://api.kiddietrac.com/api/v1';
    if (btn) btn.disabled = true;
    KT.fetchFileBlob(base + BASE + path).then(function (b) {
      var blob = new Blob([b], { type: format === 'csv' ? 'text/csv' : 'application/pdf' });
      if (format === 'pdf' && KT.openFile) { KT.openFile(blob, { title: 'Affordability Grant claim sheet', filename: filename + '.pdf', label: 'Claim sheet' }); return; }
      var a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = filename + '.' + format;
      document.body.appendChild(a); a.click(); a.remove();
      setTimeout(function () { URL.revokeObjectURL(a.href); }, 60000);
    }).catch(function (e) { toast('⚠️', 'Download failed', e && e.message, '#DC2626'); })
      .then(function () { if (btn) btn.disabled = false; });
  }
  function q() { return '?centre_id=' + encodeURIComponent(S.centre || '') + '&month=' + encodeURIComponent(S.month || ''); }

  // ── Registered hours (house popup) ────────────────────────────────
  function openHours(main, l) {
    var wrap = document.createElement('div');
    wrap.innerHTML = '<div style="font-size:13px;color:#334155;margin:0 0 10px;"><b>' + esc(l.name) + '</b> · ' + esc(l.age_label) + '</div>'
      + '<label style="display:block;"><span style="display:block;font-size:12px;font-weight:600;color:#475569;margin:0 0 4px;">Hours registered to attend in <span>' + esc(monthLabel(S.month)) + '</span></span>'
      + '<input type="number" min="0" max="744" step="1" data-abf-h value="' + esc(l.registered_hours == null ? '' : l.registered_hours) + '" style="' + INPUT + 'width:140px;"></label>'
      + (l.suggested_hours ? '<div style="font-size:12px;color:#64748B;margin-top:6px;"><span>From the enrolment schedule, about</span> <b>' + esc(l.suggested_hours) + '</b> <span>hours a month.</span> '
        + '<button type="button" data-abf-use style="' + BTN + 'height:24px;padding:0 8px;font-size:11.5px;">Use it</button></div>' : '')
      + '<div style="font-size:12px;color:#64748B;margin-top:10px;line-height:1.5;"><span>Expected hours, not counting vacation or sick days. 100 or more is full time, 50 to 99 part time; under 50 gets no grant.</span> '
      + '<span>It applies from this month on until you change it - set a lower figure for a first or last month of care.</span></div>';
    var use = wrap.querySelector('[data-abf-use]');
    if (use) use.onclick = function () { wrap.querySelector('[data-abf-h]').value = l.suggested_hours; };
    Shell.Modal.open({ title: 'Registered hours', body: wrap, actions: [
      { label: 'Cancel' },
      { label: 'Save', primary: true, busyLabel: 'Saving…', handler: function () {
        var v = wrap.querySelector('[data-abf-h]').value;
        if (v === '' || isNaN(+v)) { toast('⚠️', 'Enter the hours', '', '#DC2626'); return false; }
        return Api.post(BASE + '/registered-hours', { centre_id: S.centre, child_id: l.child_id, month: S.month, hours: Math.round(+v) }).then(function (r) {
          toast('✅', 'Saved', r && r.message, '#16A34A'); paintClaim(main);
        }).catch(function (e) { toast('⚠️', 'Could not save', e && e.message, '#DC2626'); return false; });
      } }
    ] });
  }

  // ── Approved absence (house popup) ────────────────────────────────
  function openAbsence(main, l) {
    var a = l.absence || {};
    var wrap = document.createElement('div');
    wrap.innerHTML = '<div style="font-size:13px;color:#334155;margin:0 0 10px;"><b>' + esc(l.name) + '</b> · ' + esc(monthLabel(S.month)) + '</div>'
      + '<p style="font-size:12.5px;color:#475569;margin:0 0 10px;line-height:1.5;"><span>For a child away the whole month for a medical reason or a public health order, when the Affordability Grant team has approved the claim. Without it the month is claimed as zero attendance hours.</span></p>'
      + '<label style="display:block;margin:0 0 10px;"><span style="display:block;font-size:12px;font-weight:600;color:#475569;margin:0 0 4px;">Why the child was away</span>'
      + '<textarea data-abf-note maxlength="500" style="' + INPUT + 'width:100%;height:64px;font-family:inherit;">' + esc(a.note || '') + '</textarea></label>'
      + '<label style="display:block;"><span style="display:block;font-size:12px;font-weight:600;color:#475569;margin:0 0 4px;">Approval reference <span style="font-weight:400;color:#94A3B8;">(optional)</span></span>'
      + '<input type="text" maxlength="80" data-abf-aref value="' + esc(a.approval_ref || '') + '" style="' + INPUT + 'width:100%;"></label>';
    var actions = [{ label: 'Cancel' }];
    if (l.absence) actions.push({ label: 'Remove', busyLabel: 'Removing…', handler: function () {
      return Api.delete(BASE + '/absences?centre_id=' + encodeURIComponent(S.centre) + '&child_id=' + l.child_id + '&month=' + encodeURIComponent(S.month)).then(function (r) {
        toast('✅', 'Removed', r && r.message, '#16A34A'); paintClaim(main);
      }).catch(function (e) { toast('⚠️', 'Could not remove it', e && e.message, '#DC2626'); return false; });
    } });
    actions.push({ label: 'Save', primary: true, busyLabel: 'Saving…', handler: function () {
      var note = (wrap.querySelector('[data-abf-note]').value || '').trim();
      if (!note) { toast('⚠️', 'Add a note', 'Why the child was away.', '#DC2626'); return false; }
      return Api.post(BASE + '/absences', { centre_id: S.centre, child_id: l.child_id, month: S.month, note: note, approval_ref: wrap.querySelector('[data-abf-aref]').value || null }).then(function (r) {
        toast('✅', 'Saved', r && r.message, '#16A34A'); paintClaim(main);
      }).catch(function (e) { toast('⚠️', 'Could not save', e && e.message, '#DC2626'); return false; });
    } });
    Shell.Modal.open({ title: 'Approved absence', body: wrap, actions: actions });
  }

  // ── Schedule A fees (house popup) ──────────────────────────────────
  async function openSchedule(main) {
    var sc;
    try { sc = await Api.get(BASE + '/schedule?centre_id=' + encodeURIComponent(S.centre)); }
    catch (e) { toast('⚠️', 'Could not load the fees', e && e.message, '#DC2626'); return; }
    var first = S.month + '-01';
    var wrap = document.createElement('div');
    var rows = Object.keys(sc.categories).map(function (k) {
      var f = sc.in_force[k] || {};
      return '<tr><td>' + esc(sc.categories[k]) + (f.from ? '<div style="font-size:11.5px;color:#94A3B8;"><span>since</span> ' + esc(day(f.from)) + '</div>' : '') + '</td>'
        + '<td><input type="number" min="0" step="0.01" data-abf-ft="' + k + '" value="' + esc(f.full == null ? '' : f.full) + '" style="' + INPUT + 'width:110px;"></td>'
        + '<td><input type="number" min="0" step="0.01" data-abf-pt="' + k + '" value="' + esc(f.part == null ? '' : f.part) + '" placeholder="' + esc(f.full ? (f.full * sc.part_time_pct / 100).toFixed(2) : '') + '" style="' + INPUT + 'width:110px;"></td></tr>';
    }).join('');
    var hist = (sc.history || []).slice(0, 30).map(function (h) {
      return '<tr><td>' + esc(day(h.from)) + '</td><td>' + esc(sc.categories[h.category] || h.category) + '</td><td>' + (h.full == null ? '—' : money(h.full)) + '</td><td>' + (h.part == null ? '—' : money(h.part)) + '</td><td>' + esc(h.by || '') + ' · ' + esc(h.at) + '</td></tr>';
    }).join('');
    wrap.innerHTML = '<p style="font-size:12.5px;color:#475569;margin:0 0 10px;line-height:1.5;"><span>The monthly childcare fee for each age category in Schedule A of this location\'s grant agreement. The estimated grant is this fee less the flat parent fee; a part-time fee left blank is taken as</span> ' + esc(sc.part_time_pct) + '% <span>of the full-time fee.</span></p>'
      + '<label style="display:block;margin:0 0 10px;"><span style="display:block;font-size:12px;font-weight:600;color:#475569;margin:0 0 4px;">These fees apply from</span><input type="date" data-abf-from value="' + esc(first) + '" style="' + INPUT + '"></label>'
      + '<div style="overflow-x:auto;"><table data-kt-no-kebab data-kt-no-controls data-kt-no-filter style="width:100%;font-size:12.5px;"><thead><tr><th>Age category</th><th>Full time ($ a month)</th><th>Part time ($ a month)</th></tr></thead><tbody>' + rows + '</tbody></table></div>'
      + (hist ? '<details style="margin-top:12px;"><summary style="cursor:pointer;font-size:12.5px;font-weight:600;color:#334155;">Earlier fees</summary><div style="overflow-x:auto;"><table data-kt-no-kebab data-kt-no-controls data-kt-no-filter style="width:100%;font-size:12px;"><thead><tr><th>From</th><th>Age category</th><th>Full time</th><th>Part time</th><th>Saved</th></tr></thead><tbody>' + hist + '</tbody></table></div></details>' : '');
    Shell.Modal.open({ title: 'Schedule A fees · ' + sc.centre.name, body: wrap, large: true, actions: [
      { label: 'Cancel' },
      { label: 'Save fees', primary: true, busyLabel: 'Saving…', handler: function () {
        var fees = {};
        Object.keys(sc.categories).forEach(function (k) {
          var ft = wrap.querySelector('[data-abf-ft="' + k + '"]').value, pt = wrap.querySelector('[data-abf-pt="' + k + '"]').value;
          var f = sc.in_force[k] || {};
          var same = String(ft) === String(f.full == null ? '' : f.full) && String(pt) === String(f.part == null ? '' : f.part);
          if ((ft !== '' || pt !== '') && !same) fees[k] = { full: ft === '' ? null : +ft, part: pt === '' ? null : +pt };
        });
        if (!Object.keys(fees).length) { toast('⚠️', 'Nothing changed', 'Type the new fees first.', '#DC2626'); return false; }
        return Api.post(BASE + '/schedule', { centre_id: S.centre, effective_from: wrap.querySelector('[data-abf-from]').value, fees: fees }).then(function (r) {
          toast('✅', 'Saved', r && r.message, '#16A34A'); paintClaim(main);
        }).catch(function (e) { toast('⚠️', 'Could not save', e && e.message, '#DC2626'); return false; });
      } }
    ] });
  }

  function openEntered(main, d) {
    var wrap = document.createElement('div');
    wrap.innerHTML = '<p style="font-size:13px;color:#334155;margin:0 0 10px;line-height:1.5;"><span>Once you have entered this month\'s claim in the Child Care Licensing Portal, save a copy here. It is kept for six years as the claims record.</span></p>'
      + '<div style="font-size:13px;margin:0 0 10px;"><b>' + esc(d.centre.name) + '</b> · ' + esc(d.month_label) + ' · ' + esc(d.totals.children) + ' <span>children</span></div>'
      + '<label style="display:block;"><span style="display:block;font-size:12px;font-weight:600;color:#475569;margin:0 0 4px;">Portal confirmation or claim number <span style="font-weight:400;color:#94A3B8;">(optional)</span></span>'
      + '<input type="text" maxlength="80" data-abf-ref style="' + INPUT + 'width:100%;"></label>';
    Shell.Modal.open({ title: 'Mark as entered in the portal', body: wrap, actions: [
      { label: 'Cancel' },
      { label: 'Save', primary: true, busyLabel: 'Saving…', handler: function () {
        return Api.post(BASE + '/claim/entered', { centre_id: S.centre, month: S.month, portal_ref: wrap.querySelector('[data-abf-ref]').value || null }).then(function (r) {
          toast('✅', 'Saved', r && r.message, '#16A34A'); paintClaim(main);
        }).catch(function (e) { toast('⚠️', 'Could not save', e && e.message, '#DC2626'); return false; });
      } }
    ] });
  }

  // ── Affordability claim tab ───────────────────────────────────────
  async function paintClaim(main) {
    var box = main.querySelector('[data-abf-body]');
    box.innerHTML = '<p style="color:#64748B;font-size:13px;">Loading…</p>';
    var d;
    try { d = await Api.get(BASE + '/claim' + q()); }
    catch (e) { box.innerHTML = '<div style="' + NOTE + '">' + esc((e && e.message) || 'Could not load the claim.') + '</div>'; return; }
    var t = d.totals;
    var rows = d.lines.map(function (l, i) {
      var parent = l.parents[0];
      var fee = money(l.parent_fee) + (l.supplemental_fees ? ' <span style="color:#64748B;">+ ' + money(l.supplemental_fees) + '</span>' : '')
        + (l.fee_cap != null ? '<div style="font-size:11.5px;color:#64748B;"><span>Limit</span> ' + money(l.fee_cap) + '</div>' : '');
      var hrs = d.centre.preschool ? '<span style="color:#64748B;">Preschool</span>'
        : (l.registered_hours == null ? '<span style="color:#BE4038;">Not set</span>' : '<b>' + esc(l.registered_hours) + '</b> <span style="color:#64748B;">' + esc(CAT[l.hours_category] || '') + '</span>'
          + (l.registered_from && l.registered_from !== d.month ? '<div style="font-size:11.5px;color:#94A3B8;"><span>since</span> ' + esc(monthLabel(l.registered_from)) + '</div>' : ''));
      return '<tr>'
        + '<td><b>' + esc(l.name) + '</b>' + (l.ref ? '<div style="font-size:11.5px;color:#64748B;">' + esc(l.ref) + '</div>' : '')
        + '<div style="font-size:11.5px;color:#64748B;"><span>Born</span> ' + esc(day(l.date_of_birth)) + '</div>'
        + '<div style="font-size:11.5px;color:#64748B;">' + (parent ? esc(parent.name) : '<span style="color:#BE4038;">No parent on file</span>') + '</div></td>'
        + '<td>' + esc(l.age_label) + '</td>'
        + '<td style="white-space:nowrap;">' + hrs + '</td>'
        + '<td>' + pill(l.status) + '</td>'
        + '<td style="white-space:nowrap;">' + esc(l.attended_days) + ' <span>days</span><div style="font-size:11.5px;color:#64748B;">' + esc(l.attended_hours) + ' h</div></td>'
        + '<td style="white-space:nowrap;">' + fee + '</td>'
        + '<td style="white-space:nowrap;">' + (l.estimated_grant == null ? '<span style="color:#94A3B8;">—</span>' : '<b>' + money(l.estimated_grant) + '</b>') + '</td>'
        + '<td style="font-size:12px;color:' + (l.flags.length ? '#9A3412' : '#94A3B8') + ';min-width:180px;">' + (l.flags.length ? l.flags.map(esc).join('<br>') : '—') + '</td>'
        + '<td style="white-space:nowrap;">' + (d.centre.preschool ? '' : '<button type="button" data-abf-set="' + i + '" style="' + BTN + '">Set hours</button> ')
        + '<button type="button" data-abf-abs="' + i + '" style="' + BTN + '">' + (l.absence ? 'Edit absence' : 'Approved absence') + '</button></td>'
        + '</tr>';
    }).join('') || '<tr><td colspan="9" style="text-align:center;color:#64748B;padding:22px;">No children enrolled at this location in this month.</td></tr>';
    var ent = d.entered;
    box.innerHTML = unconfirmedNote(d.settings)
      + (ent ? '<div style="background:#ECFDF5;border:1px solid #A7F3D0;color:#065F46;border-radius:10px;padding:10px 12px;font-size:12.5px;margin:0 0 12px;">✓ <span>Marked as entered in the portal</span> '
          + esc(ent.at || '') + (ent.by ? ' · ' + esc(ent.by) : '') + (ent.portal_ref ? ' · ' + esc(ent.portal_ref) : '')
          + (ent.changed_since ? ' · <b style="color:#9A3412;">' + esc(ent.changed_since) + ' <span>' + (ent.changed_since === 1 ? 'child has changed since - check the portal' : 'children have changed since - check the portal') + '</span></b>' : '') + '</div>' : '')
      + '<div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin:0 0 12px;">'
      +   tile(t.children, 'Children', '#0F2540')
      +   (d.centre.preschool ? tile(t.preschool, 'Preschool', '#1E8E60') : tile(t.full, 'Full time', '#1E8E60') + tile(t.part, 'Part time', '#1E8E60'))
      +   (t.approved_absence ? tile(t.approved_absence, 'Approved absence', '#1F6FB2') : '')
      +   tile(t.zero, 'Zero attendance', t.zero ? '#AE7015' : '#64748B')
      +   tile(t.not_set, 'Hours not set', t.not_set ? '#BE4038' : '#1E8E60')
      +   tile(t.over_cap, 'Fees to check', t.over_cap ? '#AE7015' : '#1E8E60')
      +   tile(money(t.estimated_total), 'Estimated grant*', '#0F2540')
      +   tile(t.not_eligible, 'Not eligible', '#64748B')
      +   '<div style="margin-left:auto;display:flex;gap:8px;flex-wrap:wrap;">'
      +     '<button type="button" data-abf-sched style="' + BTN + '">Schedule A fees</button>'
      +     '<button type="button" data-abf-csv style="' + BTN + '">Spreadsheet</button>'
      +     '<button type="button" data-abf-pdf style="' + BTN + '">Claim sheet (PDF)</button>'
      +     '<button type="button" data-abf-entered style="' + PRIMARY + '">Mark as entered…</button>'
      +   '</div></div>'
      + '<div class="kt-card" style="overflow-x:auto;"><table style="width:100%;"><thead><tr><th>Child</th><th>Age category</th><th>Registered hours</th><th>Claim</th><th>Attended</th><th>Parent fee</th><th>Estimated grant*</th><th>Notes</th><th></th></tr></thead>'
      + '<tbody>' + rows + '</tbody></table></div>'
      + '<p style="font-size:12px;color:#334155;margin:10px 0 0;line-height:1.5;"><b>* <span>Estimate — the portal\'s figure is final.</span></b> <span>Schedule A fee for the age category less the flat parent fee.</span>'
      + (t.no_schedule ? ' <span style="color:#9A3412;">' + esc(t.no_schedule) + ' <span>' + (t.no_schedule === 1 ? 'claimed child has no Schedule A fee for their age category - add it under Schedule A fees.' : 'claimed children have no Schedule A fee for their age category - add them under Schedule A fees.') + '</span></span>' : '') + '</p>'
      + '<p style="font-size:12px;color:#64748B;margin:10px 0 0;line-height:1.5;"><span>Enter these figures in the Child Care Licensing Portal - KiddieTrac does not submit claims. Attendance and fees come from sign-ins and invoices for the month.</span> '
      + '<span>Source</span>: ' + esc((d.settings && d.settings.source) || '') + '.</p>';
    box.querySelectorAll('[data-abf-set]').forEach(function (b) { b.onclick = function () { openHours(main, d.lines[+b.getAttribute('data-abf-set')]); }; });
    box.querySelectorAll('[data-abf-abs]').forEach(function (b) { b.onclick = function () { openAbsence(main, d.lines[+b.getAttribute('data-abf-abs')]); }; });
    box.querySelector('[data-abf-sched]').onclick = function () { openSchedule(main); };
    var file = 'affordability-claim-' + S.month;
    box.querySelector('[data-abf-csv]').onclick = function () { download(this, '/claim/export' + q() + '&format=csv', file, 'csv'); };
    box.querySelector('[data-abf-pdf]').onclick = function () { download(this, '/claim/export' + q() + '&format=pdf', file, 'pdf'); };
    box.querySelector('[data-abf-entered]').onclick = function () { openEntered(main, d); };
  }

  // ── Workforce hours tab ──────────────────────────────────────────
  async function paintWorkforce(main) {
    var box = main.querySelector('[data-abf-body]');
    box.innerHTML = '<p style="color:#64748B;font-size:13px;">Loading…</p>';
    var w;
    try { w = await Api.get(BASE + '/workforce?month=' + encodeURIComponent(S.month) + (S.centre ? '&centre_id=' + S.centre : '')); }
    catch (e) { box.innerHTML = '<div style="' + NOTE + '">' + esc((e && e.message) || 'Could not load the hours.') + '</div>'; return; }
    var rows = w.rows.map(function (r) {
      return '<tr><td><b>' + esc(r.name) + '</b></td><td>' + (r.ece_label ? esc(r.ece_label) : '<span style="color:#BE4038;">None on file</span>') + '</td>'
        + '<td>' + esc(r.certificate || '—') + '</td><td style="white-space:nowrap;"><b>' + esc(r.hours.toFixed(2)) + '</b> h<div style="font-size:11.5px;color:#64748B;">' + esc(r.shifts) + ' <span>shifts</span></div></td>'
        + '<td>' + (r.meets_hours ? '<span style="color:#1E8E60;font-weight:700;">Yes</span>' : '<span style="color:#64748B;">No</span>') + '</td>'
        + '<td style="font-size:12px;color:#9A3412;">' + (r.flags.length ? r.flags.map(esc).join('<br>') : '') + '</td></tr>';
    }).join('') || '<tr><td colspan="6" style="text-align:center;color:#64748B;padding:22px;">Nobody clocked hours here in this month.</td></tr>';
    box.innerHTML = (w.min_confirmed ? '' : '<div style="' + NOTE + '"><b><span>To be confirmed</span>:</b> <span>the</span> ' + esc(w.min_hours) + ' <span>hours a month threshold has not been checked against the current Workforce Supports guidelines.</span></div>')
      + '<div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin:0 0 12px;">'
      +   tile(w.rows.length, 'Staff with hours', '#0F2540')
      +   tile(w.rows.filter(function (r) { return r.meets_hours; }).length, 'At ' + w.min_hours + '+ hours', '#1E8E60')
      +   tile(w.rows.filter(function (r) { return !r.ece_label; }).length, 'No ECE level', '#BE4038')
      +   '<div style="margin-left:auto;"><button type="button" data-abf-wcsv style="' + BTN + '">Spreadsheet</button></div></div>'
      + '<div class="kt-card" style="overflow-x:auto;"><table style="width:100%;"><thead><tr><th>Name</th><th>ECE level</th><th>Certificate number</th><th>Hours worked</th><th>Meets ' + esc(w.min_hours) + ' h</th><th>Notes</th></tr></thead>'
      + '<tbody>' + rows + '</tbody></table></div>'
      + '<p style="font-size:12px;color:#64748B;margin:10px 0 0;"><span>Hours come from the time clock (clock-ins not yet clocked out are left out). Enter them in the Workforce Supports claim in the licensing portal.</span></p>';
    box.querySelector('[data-abf-wcsv]').onclick = function () {
      download(this, '/workforce/export?month=' + encodeURIComponent(S.month) + (S.centre ? '&centre_id=' + S.centre : ''), 'workforce-hours-' + S.month, 'csv');
    };
  }

  // ── Rates and caps (platform admins) ─────────────────────────────
  async function paintRates(main) {
    var box = main.querySelector('[data-abf-body]');
    box.innerHTML = '<p style="color:#64748B;font-size:13px;">Loading…</p>';
    var d;
    try { d = await Api.get('/platform/ab-funding-settings'); }
    catch (e) { box.innerHTML = '<div style="' + NOTE + '">' + esc((e && e.message) || 'Only platform admins can change these.') + '</div>'; return; }
    var st = d.settings;
    box.innerHTML = '<p style="font-size:12.5px;color:#475569;margin:0 0 12px;line-height:1.5;"><span>These figures apply to every Alberta agency. Change them here when the government publishes new ones - no update needed. Untick "Confirmed" for any figure that has not been checked against a published source; agencies see it marked.</span></p>'
      + '<div class="kt-card" style="overflow-x:auto;"><table data-kt-no-kebab style="width:100%;"><thead><tr><th>Figure</th><th>Value</th><th>Confirmed</th></tr></thead><tbody>'
      + st.values.map(function (v) {
        return '<tr><td>' + esc(v.label) + '</td><td><input data-abf-k="' + esc(v.key) + '" value="' + esc(v.value) + '" style="' + INPUT + 'width:120px;"></td>'
          + '<td><label style="display:inline-flex;gap:6px;align-items:center;font-size:12.5px;"><input type="checkbox" data-abf-c="' + esc(v.key) + '"' + (v.confirmed ? ' checked' : '') + '> <span>Confirmed</span></label></td></tr>';
      }).join('') + '</tbody></table></div>'
      + '<div style="display:flex;gap:10px;align-items:center;margin-top:12px;"><button type="button" data-abf-save style="' + PRIMARY + '">Save figures</button>'
      + '<span style="font-size:12px;color:#64748B;"><span>Source</span>: ' + esc(st.source) + '</span></div>';
    box.querySelector('[data-abf-save]').onclick = function () {
      var b = this, body = { confirmed: {} };
      box.querySelectorAll('[data-abf-k]').forEach(function (i) { body[i.getAttribute('data-abf-k')] = i.value; });
      box.querySelectorAll('[data-abf-c]').forEach(function (i) { body.confirmed[i.getAttribute('data-abf-c')] = i.checked; });
      b.disabled = true;
      Api.put('/platform/ab-funding-settings', body).then(function (r) { toast('✅', 'Saved', r && r.message, '#16A34A'); paintRates(main); })
        .catch(function (e) { b.disabled = false; toast('⚠️', 'Could not save', e && e.message, '#DC2626'); });
    };
  }

  function paintTab(main) {
    main.querySelectorAll('[data-abf-tab]').forEach(function (b) {
      var on = b.getAttribute('data-abf-tab') === S.tab;
      b.style.background = on ? '#0F2540' : '#fff'; b.style.color = on ? '#fff' : '#1E293B'; b.style.borderColor = on ? '#0F2540' : '#CBD5E1';
    });
    var ctl = main.querySelector('[data-abf-ctl]');
    if (ctl) ctl.style.display = S.tab === 'rates' ? 'none' : 'flex';
    var all = main.querySelector('[data-abf-all]');
    if (all) all.hidden = S.tab !== 'workforce';
    if (S.tab === 'claim' && !S.centre) { var sel = main.querySelector('[data-abf-centre]'); if (sel && sel.options.length > 1) { S.centre = sel.options[1].value; sel.value = S.centre; } }
    if (S.tab === 'claim') return paintClaim(main);
    if (S.tab === 'workforce') return paintWorkforce(main);
    return paintRates(main);
  }

  async function render(main) {
    main.setAttribute('data-kt-pretty', '1');
    var head = '<div class="kt-page-hero"><h2>🧾 Funding claims</h2><p>The Affordability Grant claim and the Workforce Supports hours for each month, ready to enter in the Child Care Licensing Portal.</p></div>';
    main.innerHTML = '<div class="kt-section" data-abf-root>' + head + '<p style="color:#64748B;font-size:13px;">Loading…</p></div>';
    var data;
    try { data = await Api.get(BASE); }
    catch (e) {
      main.innerHTML = '<div class="kt-section" data-abf-root>' + head + '<div style="' + NOTE + '">' + esc((e && e.message) || 'Only agency admins and directors can open funding claims.') + '</div></div>';
      return;
    }
    if (!data.enabled) {
      main.innerHTML = '<div class="kt-section" data-abf-root>' + head + '<div style="' + NOTE + '">' + esc(data.message) + '</div></div>';
      return;
    }
    S.boot = data;
    if (!S.month) S.month = data.month;
    if (S.centre && !data.centres.some(function (c) { return String(c.id) === String(S.centre); })) S.centre = null;
    if (!S.centre && data.centres.length) S.centre = String(data.centres[0].id);
    var tabs = [['claim', 'Affordability claim'], ['workforce', 'Workforce hours']].concat(isPlatform() ? [['rates', 'Rates and caps']] : []);
    if (!tabs.some(function (t) { return t[0] === S.tab; })) S.tab = 'claim';
    main.innerHTML = '<div class="kt-section" data-abf-root>' + head
      + '<div style="display:flex;gap:8px;flex-wrap:wrap;margin:0 0 12px;">' + tabs.map(function (t) { return '<button type="button" data-abf-tab="' + t[0] + '" style="' + BTN + '">' + esc(t[1]) + '</button>'; }).join('') + '</div>'
      + '<div data-abf-ctl style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin:0 0 12px;">'
      +   '<label><span style="display:block;font-size:12px;font-weight:600;color:#475569;margin:0 0 4px;">Location</span><select data-abf-centre style="' + INPUT + 'min-width:220px;">'
      +     '<option value="" data-abf-all hidden>All my locations</option>'
      +     data.centres.map(function (c) { return '<option value="' + c.id + '"' + (String(c.id) === String(S.centre) ? ' selected' : '') + '>' + esc(c.name) + '</option>'; }).join('')
      +   '</select></label>'
      +   '<label><span style="display:block;font-size:12px;font-weight:600;color:#475569;margin:0 0 4px;">Month</span><input type="month" data-abf-month value="' + esc(S.month) + '" style="' + INPUT + '"></label>'
      + '</div>'
      + '<div data-abf-body></div></div>';
    main.querySelectorAll('[data-abf-tab]').forEach(function (b) { b.onclick = function () { S.tab = b.getAttribute('data-abf-tab'); paintTab(main); }; });
    main.querySelector('[data-abf-centre]').onchange = function () { S.centre = this.value || null; paintTab(main); };
    main.querySelector('[data-abf-month]').onchange = function () { if (/^\d{4}-\d{2}$/.test(this.value)) { S.month = this.value; paintTab(main); } };
    if (!data.centres.length) {
      main.querySelector('[data-abf-body]').innerHTML = '<div style="' + NOTE + '">No open locations to claim for.</div>';
      return;
    }
    paintTab(main);
  }

  ['agency_admin', 'centre_director', 'platform_admin'].forEach(function (r) { Shell.registerScreen(r + ':ab-funding', render); });
})(window);
