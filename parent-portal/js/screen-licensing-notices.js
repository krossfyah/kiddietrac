/* ═══════════════════════════════════════════════════════════════════
   KiddieTrac — Licensing notices with proof of delivery (2026-12-04).

   When licensing sends the agency a report, a variation / condition on the
   licence, an order to remedy, a probationary licence, a cancellation or an
   administrative penalty, the agency records it and sends it on to the
   affected educators and parents. Alberta: educators within 2 days, parents
   within 3 (FDH Standards 6D, 7D), with a copy, and proof kept.

   #licensing-notices (agency_admin, centre_director; platform admins inside an
   agency). API: /director/licensing-notices* (LicensingNoticeController).
   The sends are announcements (bell, push, email); proof of delivery prints as
   a PDF or a spreadsheet. House style: plain buttons in the last cell
   (kt-row-actions makes the ⋮), View in the house popup, agency times.
   Nothing is deleted: these are licensing records.
   ═══════════════════════════════════════════════════════════════════ */
(function (window) {
  'use strict';
  var KT = window.KT || {};
  var Shell = KT.Shell, Api = KT.Api;
  if (!Shell || !Api) return;

  var BASE = '/director/licensing-notices';
  var STATE = {
    off: ['Not sent to them', '#64748B', '#F1F5F9'], not_sent: ['Not sent yet', '#AE7015', '#FBF1DC'], due: ['Not sent yet', '#AE7015', '#FBF1DC'],
    overdue: ['Overdue', '#BE4038', '#FBE9E6'], sent: ['Sent', '#1E8E60', '#E7F4EC'], late: ['Sent late', '#BE4038', '#FBE9E6']
  };
  var EMAIL = { sent: 'Sent', captured: 'Sent', pending: 'Queued', failed: 'Failed', bounced: 'Bounced', suppressed: 'Not sent (blocked)', no_email: 'No email address', no_record: 'No mail record' };
  var MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; });
  }
  // The server sends ISO times already in the agency's zone (with its offset): print that wall clock.
  function when(iso) {
    if (!iso) return '—';
    var m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(iso);
    if (!m) return iso;
    var h = +m[4], ap = h >= 12 ? 'PM' : 'AM';
    return MON[+m[2] - 1] + ' ' + (+m[3]) + ', ' + m[1] + ', ' + ((h % 12) || 12) + ':' + m[5] + ' ' + ap;
  }
  function day(ymd) {
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(ymd || '');
    return m ? MON[+m[2] - 1] + ' ' + (+m[3]) + ', ' + m[1] : '—';
  }
  function pill(state) {
    var s = STATE[state] || [state, '#475569', '#F1F5F9'];
    return '<span style="font:700 11px/1 system-ui,sans-serif;padding:4px 9px;border-radius:100px;background:' + s[2] + ';color:' + s[1] + ';white-space:nowrap;">' + esc(s[0]) + '</span>';
  }
  function toast(icon, title, msg, colour) { if (KT.toast) KT.toast(icon, title, msg || '', colour); }

  var INPUT = 'width:100%;box-sizing:border-box;height:30px;padding:4px 8px;border:1px solid #CBD5E1;border-radius:7px;font-size:13px;background:#fff;color:#0F172A;';
  var AREA = 'width:100%;box-sizing:border-box;min-height:60px;padding:6px 8px;border:1px solid #CBD5E1;border-radius:7px;font-size:13px;font-family:inherit;resize:vertical;background:#fff;color:#0F172A;';
  var BTN = 'height:30px;padding:0 12px;border-radius:8px;border:1px solid #CBD5E1;background:#fff;color:#1E293B;font-size:12.5px;font-weight:600;cursor:pointer;';
  var PRIMARY = BTN + 'background:#0F2540;border-color:#0F2540;color:#fff;';

  function field(label, html, wide, hint) {
    return '<label style="display:block;' + (wide ? 'grid-column:1/-1;' : '') + '"><span style="display:block;font-size:12px;font-weight:600;color:#475569;margin:0 0 4px;">' + esc(label)
      + (hint ? ' <span style="font-weight:400;color:#94A3B8;">' + esc(hint) + '</span>' : '') + '</span>' + html + '</label>';
  }

  // One audience's cell in the list: the state, then when it went / when it is due and how many have read it.
  function partCell(p) {
    if (!p.on) return '<span style="color:#94A3B8;font-size:12.5px;">' + esc(STATE.off[0]) + '</span>';
    var sub = p.sent_at ? [when(p.sent_at), p.reached != null ? (p.read || 0) + ' of ' + p.reached + ' read' : '']
      : [p.due_on ? 'Due by ' + day(p.due_on) : ''];
    return pill(p.state) + sub.filter(Boolean).map(function (t) { return '<div style="font-size:11.5px;color:#64748B;margin-top:3px;">' + esc(t) + '</div>'; }).join('');
  }

  function download(btn, id, ref, format) {
    if (!KT.fetchFileBlob) return;
    var base = KT.API_BASE || 'https://api.kiddietrac.com/api/v1';
    if (btn) btn.disabled = true;
    KT.fetchFileBlob(base + BASE + '/' + id + '/proof?format=' + format).then(function (b) {
      var blob = new Blob([b], { type: format === 'csv' ? 'text/csv' : 'application/pdf' });
      var name = 'licensing-notice-' + ref + '-proof-of-delivery';
      if (format === 'pdf' && KT.openFile) { KT.openFile(blob, { title: 'Proof of delivery ' + ref, filename: name + '.pdf', label: 'Proof of delivery' }); return; }
      var a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = name + '.' + format;
      document.body.appendChild(a); a.click(); a.remove();
      setTimeout(function () { URL.revokeObjectURL(a.href); }, 60000);
    }).catch(function (e) { toast('⚠️', 'Download failed', e && e.message, '#DC2626'); })
      .then(function () { if (btn) btn.disabled = false; });
  }

  function openNew(main, data) {
    var wrap = document.createElement('div');
    var r = data.rules;
    var kinds = Object.keys(data.kinds || {}).map(function (k) { return '<option value="' + esc(k) + '">' + esc(data.kinds[k]) + '</option>'; }).join('');
    var where = (data.agency_wide ? '<option value="">The agency as a whole (every program)</option>' : '<option value="">Choose…</option>')
      + (data.centres || []).map(function (c) { return '<option value="' + c.id + '">' + esc(c.name) + '</option>'; }).join('');
    wrap.innerHTML = '<div style="font-size:12.5px;color:#475569;margin:0 0 12px;">Record what licensing sent you and send it on. '
        + (r ? esc(r.rule || '') + '.' : 'Families and educators get it in the app and by email, and you keep proof of who it reached.') + '</div>'
      + '<form data-ln-form data-kt-nopack data-kt-nogrid onsubmit="return false" style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">'
      + field('Type of notice *', '<select name="kind" style="' + INPUT + '">' + kinds + '</select>')
      + field('Received from licensing on *', '<input type="date" name="received_on" value="' + esc(data.today) + '" max="' + esc(data.today) + '" style="' + INPUT + '">')
      + field('Title *', '<input name="title" maxlength="160" placeholder="e.g. Order to remedy — outdoor play space" style="' + INPUT + '">', true)
      + field('Concerns *', '<select name="centre_id" style="' + INPUT + '">' + where + '</select>', true, data.agency_wide ? 'one program, or the agency as a whole' : '')
      + field('What it says', '<textarea name="summary" rows="4" maxlength="4000" placeholder="A short summary in plain words: what licensing found or decided, and what happens next." style="' + AREA + 'min-height:100px;"></textarea>', true)
      + field('Copy of the notice (PDF)', '<input type="file" name="pdf" accept="application/pdf,.pdf" style="font-size:12.5px;">', true, 'sent with it — include it for a report')
      + '<div style="grid-column:1/-1;font-size:12.5px;color:#334155;">'
      +   '<div style="font-weight:600;color:#475569;margin:0 0 6px;">Send it to</div>'
      +   '<label style="display:flex;gap:8px;align-items:center;margin:0 0 6px;"><input type="checkbox" name="to_educators" checked><span><span>Educators</span>' + (r && r.educators_days ? ' <span style="color:#94A3B8;">· within ' + r.educators_days + ' days</span>' : '') + '</span></label>'
      +   '<label style="display:flex;gap:8px;align-items:center;margin:0 0 10px;"><input type="checkbox" name="to_parents" checked><span><span>Parents and guardians</span> <span style="color:#94A3B8;">· ' + (r && r.parents_days ? 'within ' + r.parents_days + ' days, ' : '') + 'always by email too</span></span></label>'
      +   '<label style="display:flex;gap:8px;align-items:center;margin:0 0 4px;"><input type="radio" name="send_now" value="1" checked><span>Send now</span></label>'
      +   '<label style="display:flex;gap:8px;align-items:center;"><input type="radio" name="send_now" value="0"><span><span>Save it and send later</span>' + (r && (r.educators_days || r.parents_days) ? ' <span style="color:#94A3B8;">· you get a reminder on the due day</span>' : '') + '</span></label>'
      + '</div></form>';
    Shell.Modal.open({ title: 'Record a licensing notice', body: wrap, large: true, actions: [
      { label: 'Cancel' },
      { label: 'Record', primary: true, busyLabel: 'Saving…', handler: function () {
        var f = wrap.querySelector('[data-ln-form]');
        var title = (f.title.value || '').trim();
        if (!title || !f.received_on.value) { toast('⚠️', 'A few things are needed', 'The title and the date you received it.', '#DC2626'); return false; }
        if (!data.agency_wide && !f.centre_id.value) { toast('⚠️', 'Choose the location', 'Which program the notice concerns.', '#DC2626'); return false; }
        if (!f.to_educators.checked && !f.to_parents.checked) { toast('⚠️', 'Choose who it goes to', 'Educators, parents or both.', '#DC2626'); return false; }
        var fd = new FormData();
        fd.append('kind', f.kind.value); fd.append('title', title); fd.append('received_on', f.received_on.value);
        if (f.centre_id.value) fd.append('centre_id', f.centre_id.value);
        fd.append('summary', f.summary.value || '');
        fd.append('to_educators', f.to_educators.checked ? '1' : '0');
        fd.append('to_parents', f.to_parents.checked ? '1' : '0');
        var now = f.querySelector('input[name="send_now"]:checked');
        fd.append('send_now', now && now.value === '0' ? '0' : '1');
        if (f.pdf.files && f.pdf.files[0]) fd.append('pdf', f.pdf.files[0]);
        return Api.post(BASE, fd).then(function (res) {
          var s = res && res.sent || {};
          var parts = [];
          if (s.educators != null) parts.push(s.educators + ' educator' + (s.educators === 1 ? '' : 's'));
          if (s.parents != null) parts.push(s.parents + ' parent' + (s.parents === 1 ? '' : 's'));
          toast('✅', parts.length ? 'Notice sent' : 'Notice recorded', parts.length ? 'Reached ' + parts.join(' and ') + '.' : 'Send it from the list when you are ready.', '#16A34A');
          render(main);
          if (res && res.notice) setTimeout(function () { openView(main, res.notice.id); }, 0);
        }).catch(function (e) { toast('⚠️', 'Could not record it', e && e.message, '#DC2626'); return false; });
      } }
    ] });
  }

  function peopleTable(list, parents) {
    if (!list.length) return '<div style="font-size:12.5px;color:#64748B;">Nobody was in this group when it was sent.</div>';
    return '<div style="overflow-x:auto;"><table data-kt-no-kebab data-kt-no-controls data-kt-no-filter style="width:100%;font-size:12.5px;"><thead><tr><th>Name</th>' + (parents ? '<th>Family</th>' : '')
      + '<th>In the app</th><th>Read in the app</th><th>Email</th><th>Opened</th></tr></thead><tbody>'
      + list.map(function (r) {
        return '<tr><td>' + esc(r.name) + (r.email ? '<div style="font-size:11px;color:#94A3B8;">' + esc(r.email) + '</div>' : '') + '</td>'
          + (parents ? '<td>' + esc(r.family || '—') + '</td>' : '')
          + '<td>' + esc(when(r.delivered_at)) + '</td>'
          + '<td>' + (r.read_at ? esc(when(r.read_at)) : '<span style="color:#94A3B8;">Not yet</span>') + '</td>'
          + '<td>' + esc(EMAIL[r.email_status] || r.email_status) + '</td>'
          + '<td>' + (r.opened_at ? esc(when(r.opened_at)) : '—') + '</td></tr>';
      }).join('') + '</tbody></table></div>';
  }

  /* The copy to the Minister (Nova Scotia s.46(3)): shown only when the server sends n.minister_copy. */
  function ministerHtml(n) {
    var m = n.minister_copy;
    if (!m) return '';
    var IN = 'padding:8px 10px;border:1.5px solid #CBD5E1;border-radius:8px;font:inherit;font-size:13px;background:#fff;';
    var methods = [['email', 'Email'], ['mail', 'Mail'], ['online', 'Online'], ['hand', 'By hand'], ['other', 'Other']];
    var h = '<div style="margin:16px 0 0;padding:12px 14px;border:1px solid #E2E8F0;border-radius:10px;background:' + (m.at ? '#F0FDF4' : '#FFFBEB') + ';">'
      + '<div style="font-weight:700;font-size:13.5px;color:#0F2540;">Copy to the Minister</div>'
      + '<div style="font-size:12.5px;color:#475569;margin:2px 0 8px;">' + (m.at
        ? 'Sent ' + esc(when(m.at)) + (m.method ? ' · ' + esc(m.method) : '') + (m.note ? ' · ' + esc(m.note) : '')
        : 'Nova Scotia asks for a copy of every notice to parents to go to the Minister. Record when it went - it prints on the proof.') + '</div>';
    if (n.can_write) {
      h += '<div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">'
        + '<input type="datetime-local" data-ln-minister-at style="' + IN + '" title="When (leave empty for now)">'
        + '<select data-ln-minister-method style="' + IN + '">' + methods.map(function (o) { return '<option value="' + o[0] + '"' + (m.method === o[0] ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('') + '</select>'
        + '<input type="text" data-ln-minister-note maxlength="500" placeholder="Note (optional)" value="' + esc(m.note || '') + '" style="' + IN + 'flex:1 1 180px;">'
        + '<button type="button" data-ln-minister-save style="' + BTN + '">' + (m.at ? 'Update' : 'Record it') + '</button>'
        + (m.at ? '<button type="button" data-ln-minister-clear style="' + BTN + '">Clear</button>' : '')
        + '</div>';
    }
    return h + '</div>';
  }

  function openView(main, id) {
    var wrap = document.createElement('div');
    var cur = null;
    function part(n, who, label) {
      var p = n[who];
      var head = '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:16px 0 6px;"><b style="font-size:13.5px;color:#0F2540;">' + esc(label) + '</b>' + pill(p.state)
        + (p.due_on ? '<span style="font-size:12px;color:#64748B;">Due by ' + esc(day(p.due_on)) + '</span>' : '')
        + (p.sent_at ? '<span style="font-size:12px;color:#64748B;">Sent ' + esc(when(p.sent_at)) + ' · ' + (p.read || 0) + ' of ' + (p.reached || 0) + ' read</span>' : '')
        + (!p.sent_at && n.can_write ? '<button type="button" data-ln-send="' + who + '" style="' + PRIMARY + 'margin-left:auto;">' + esc(p.on ? 'Send to ' + label.toLowerCase() + ' now' : 'Also send to ' + label.toLowerCase()) + '</button>' : '')
        + '</div>';
      return head + (p.sent_at ? peopleTable(p.people || [], who === 'parents') : '');
    }
    function paint(n) {
      cur = n;
      wrap.innerHTML = '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:0 0 10px;font-size:12.5px;color:#475569;">'
          + '<b style="font-family:ui-monospace,monospace;color:#0F2540;">' + esc(n.ref) + '</b><span>' + esc(n.kind_label) + '</span>'
          + '<span>· ' + esc(n.centre_name || 'The agency as a whole') + '</span>'
          + '<span>· Received ' + esc(day(n.received_on)) + '</span>'
          + (n.recorded_by ? '<span>· Recorded by <b>' + esc(n.recorded_by) + '</b></span>' : '') + '</div>'
        + '<div style="font-size:15px;font-weight:700;color:#0F2540;margin:0 0 6px;">' + esc(n.title) + '</div>'
        + (n.summary ? '<div style="font-size:13px;color:#334155;white-space:pre-wrap;margin:0 0 8px;">' + esc(n.summary) + '</div>' : '')
        + (n.pdf_name ? '<div style="font-size:12.5px;margin:0 0 6px;">📎 ' + (n.pdf_url ? '<a href="' + esc(n.pdf_url) + '" target="_blank" rel="noopener">' + esc(n.pdf_name) + '</a>' : esc(n.pdf_name)) + '</div>' : '')
        + part(n, 'educators', 'Educators') + part(n, 'parents', 'Parents')
        + ministerHtml(n)
        + '<div style="margin:16px 0 0;">' + field('Also given another way', '<textarea data-ln-other rows="2" maxlength="2000"' + (n.can_write ? '' : ' disabled')
          + ' placeholder="e.g. Posted a copy in each home on Dec 5; paper copy handed to the Smith family" style="' + AREA + '">' + esc(n.other_delivery || '') + '</textarea>', true, 'printed on the proof')
          + (n.can_write ? '<div style="margin-top:6px;"><button type="button" data-ln-other-save style="' + BTN + '">Save note</button></div>' : '') + '</div>';
      wrap.querySelectorAll('[data-ln-send]').forEach(function (b) {
        b.onclick = function () {
          b.disabled = true;
          Api.post(BASE + '/' + n.id + '/send', { audience: b.getAttribute('data-ln-send') }).then(function (r) {
            toast('✅', 'Sent', 'Reached ' + (r.reached || 0) + (r.reached === 1 ? ' person.' : ' people.'), '#16A34A');
            paint(r.notice); render(main);
          }).catch(function (e) { b.disabled = false; toast('⚠️', 'Could not send it', e && e.message, '#DC2626'); });
        };
      });
      /* Nova Scotia (2026-12-05): when and how the copy went to the Minister (Regulations s.46(3)), printed on the proof. */
      var mc = wrap.querySelector('[data-ln-minister-save]');
      if (mc) mc.onclick = function () {
        var body = { method: wrap.querySelector('[data-ln-minister-method]').value, note: wrap.querySelector('[data-ln-minister-note]').value || '' };
        var at = wrap.querySelector('[data-ln-minister-at]').value; if (at) body.at = at;
        mc.disabled = true;
        Api.post(BASE + '/' + n.id + '/minister-copy', body).then(function (r) {
          toast('✅', 'Saved', '', '#16A34A'); paint(r.notice); render(main);
        }).catch(function (e) { mc.disabled = false; toast('⚠️', 'Could not save', e && e.message, '#DC2626'); });
      };
      var mcx = wrap.querySelector('[data-ln-minister-clear]');
      if (mcx) mcx.onclick = function () {
        mcx.disabled = true;
        Api.post(BASE + '/' + n.id + '/minister-copy', { method: 'clear' }).then(function (r) {
          toast('✅', 'Cleared', '', '#16A34A'); paint(r.notice); render(main);
        }).catch(function (e) { mcx.disabled = false; toast('⚠️', 'Could not save', e && e.message, '#DC2626'); });
      };
      var save = wrap.querySelector('[data-ln-other-save]');
      if (save) save.onclick = function () {
        save.disabled = true;
        Api.post(BASE + '/' + n.id + '/delivery', { other_delivery: wrap.querySelector('[data-ln-other]').value || '' }).then(function (r) {
          toast('✅', 'Saved', '', '#16A34A'); paint(r.notice); render(main);
        }).catch(function (e) { save.disabled = false; toast('⚠️', 'Could not save', e && e.message, '#DC2626'); });
      };
    }
    Shell.Modal.open({ title: 'Licensing notice', body: wrap, large: true, actions: [
      { label: 'Close' },
      { label: 'Spreadsheet', handler: function () { if (cur) download(null, cur.id, cur.ref, 'csv'); return false; } },
      { label: 'Proof of delivery (PDF)', primary: true, handler: function () { if (cur) download(null, cur.id, cur.ref, 'pdf'); return false; } }
    ] });
    wrap.innerHTML = '<div style="padding:20px;color:#64748B;font-size:13px;">Loading…</div>';
    Api.get(BASE + '/' + id).then(function (r) { paint(r.notice); })
      .catch(function (e) { wrap.innerHTML = '<div style="padding:20px;color:#BE4038;font-size:13px;">' + esc((e && e.message) || 'Could not open this notice.') + '</div>'; });
  }

  function tile(n, label, colour) {
    return '<div style="background:#fff;border:1px solid #E7EBF0;border-radius:12px;padding:10px 16px;min-width:130px;">'
      + '<div style="font:600 24px/1 ui-monospace,monospace;color:' + colour + ';">' + n + '</div>'
      + '<div style="font-size:12px;color:#64748B;margin-top:5px;">' + esc(label) + '</div></div>';
  }

  async function render(main) {
    main.setAttribute('data-kt-pretty', '1');
    var head = '<div class="kt-page-hero"><h2>📋 Licensing notices</h2><p>When licensing sends you a report, a condition, an order or another notice, record it here and send it on to the educators and families it concerns. '
      + 'Every send keeps proof of who it reached.</p></div>';
    if (!main.querySelector('[data-ln-root]')) main.innerHTML = '<div class="kt-section" data-ln-root>' + head + '<p style="color:#64748B;font-size:13px;">Loading…</p></div>';
    var data;
    try { data = await Api.get(BASE); }
    catch (e) {
      main.innerHTML = '<div class="kt-section" data-ln-root>' + head
        + '<div style="background:#FEF3C7;border:1px solid #FDE68A;color:#92400E;border-radius:12px;padding:14px 16px;font-size:13px;">'
        + esc((e && e.message) || 'Only agency admins and directors can open licensing notices.') + '</div></div>';
      return;
    }
    if (!data || !data.enabled) {
      main.innerHTML = '<div class="kt-section" data-ln-root>' + head
        + '<div style="background:#FEF3C7;border:1px solid #FDE68A;color:#92400E;border-radius:12px;padding:14px 16px;font-size:13px;">'
        + esc((data && data.message) || 'Licensing notices are not set up for this province or state.') + '</div></div>';
      return;
    }
    var list = data.notices || [], c = data.counts || {};
    var rows = list.length ? list.map(function (n) {
      return '<tr><td style="white-space:nowrap;"><b style="font-family:ui-monospace,monospace;color:#0F2540;font-size:12px;">' + esc(n.ref) + '</b><div style="font-size:12px;color:#64748B;margin-top:3px;">' + esc(day(n.received_on)) + '</div></td>'
        + '<td style="min-width:180px;"><div style="font-weight:600;color:#0F172A;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;">' + esc(n.title) + '</div>'
        + '<div style="font-size:12px;color:#64748B;margin-top:3px;">' + esc(n.kind_label) + (n.has_pdf ? ' · 📎' : '') + '</div>'
        + '<div style="font-size:12px;color:#64748B;margin-top:2px;"><span>Concerns</span>: <span>' + esc(n.centre_name || 'Agency-wide') + '</span></div></td>'
        + '<td>' + partCell(n.educators) + '</td>'
        + '<td>' + partCell(n.parents) + '</td>'
        + '<td style="white-space:nowrap;"><button type="button" data-ln-view="' + n.id + '" style="' + BTN + '">View</button> '
        + '<button type="button" data-ln-proof="' + n.id + '" data-ref="' + esc(n.ref) + '" style="' + BTN + '">Proof of delivery</button></td></tr>';
    }).join('') : '<tr><td colspan="5" style="text-align:center;color:#64748B;padding:22px;">No licensing notices recorded yet.</td></tr>';
    var r = data.rules;
    main.innerHTML = '<div class="kt-section" data-ln-root>' + head
      + '<div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin:0 0 12px;">'
      +   tile(c.not_sent || 0, 'Not sent yet', c.not_sent ? '#BE4038' : '#1E8E60')
      +   tile(c.late || 0, 'Sent late', c.late ? '#AE7015' : '#1E8E60')
      +   tile(c.total || 0, 'On record', '#0F2540')
      +   '<div style="margin-left:auto;display:flex;gap:8px;flex-wrap:wrap;align-items:center;">'
      +     '<button type="button" data-ln-new style="' + PRIMARY + '">+ Record a notice</button>'
      +   '</div>'
      + '</div>'
      + (r ? '<div style="font-size:12.5px;color:#475569;margin:0 0 10px;">' + esc(r.rule) + '.</div>' : '')
      + '<div class="kt-card" style="overflow-x:auto;"><table style="width:100%;"><thead><tr><th>Ref / received</th><th>Notice</th><th>Educators</th><th>Parents</th><th></th></tr></thead>'
      + '<tbody>' + rows + '</tbody></table></div></div>';

    main.querySelector('[data-ln-new]').onclick = function () { openNew(main, data); };
    main.querySelectorAll('[data-ln-view]').forEach(function (b) { b.onclick = function () { openView(main, +b.getAttribute('data-ln-view')); }; });
    main.querySelectorAll('[data-ln-proof]').forEach(function (b) { b.onclick = function () { download(b, +b.getAttribute('data-ln-proof'), b.getAttribute('data-ref'), 'pdf'); }; });
    // Bell links (#licensing-notices?id=N) open that notice once.
    var m = /[?&]id=(\d+)/.exec(location.hash || '');
    if (m) {
      try { history.replaceState(null, '', location.pathname + location.search + '#licensing-notices'); } catch (e) {}
      openView(main, +m[1]);
    }
  }

  ['agency_admin', 'centre_director', 'platform_admin'].forEach(function (r) { Shell.registerScreen(r + ':licensing-notices', render); });
})(window);
