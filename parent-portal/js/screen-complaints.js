/* ═══════════════════════════════════════════════════════════════════
   KiddieTrac — Complaints log (2026-12-04).

   Any agency; Alberta family day home agencies must document every complaint,
   follow each up by a home visit or interview, tell the complainant (and the
   parent, when someone else complained) the outcome, and send the month's
   Complaint Record to the ministry (FDH Program Standard 2).

   #complaints (agency_admin, centre_director; platform admins inside an agency).
   A director sees and writes their own locations only; agency-wide complaints
   are the admins'. API: /director/complaints* (ComplaintController).
   House style: plain buttons in the last cell (kt-row-actions makes the ⋮),
   View / Edit open in the house popup, times in the agency's zone.
   Nothing is deleted: complaints are kept as records.
   ═══════════════════════════════════════════════════════════════════ */
(function (window) {
  'use strict';
  var KT = window.KT || {};
  var Shell = KT.Shell, Api = KT.Api;
  if (!Shell || !Api) return;

  var BASE = '/director/complaints';
  var STATUS = { open: ['Open', '#BE4038', '#FBE9E6'], investigating: ['Investigating', '#AE7015', '#FBF1DC'], resolved: ['Outcome reached', '#2C7BA0', '#E3F1F8'], closed: ['Closed', '#1E8E60', '#E7F4EC'] };

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; });
  }
  // The server sends ISO times already in the agency's zone (with its offset): print that wall clock, with the year.
  function when(iso) {
    if (!iso) return '—';
    var m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(iso);
    if (!m) return iso;
    var MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var h = +m[4], ap = h >= 12 ? 'PM' : 'AM';
    return MON[+m[2] - 1] + ' ' + (+m[3]) + ', ' + m[1] + ', ' + ((h % 12) || 12) + ':' + m[5] + ' ' + ap;
  }
  // ISO with offset -> the agency's wall clock for a datetime-local box (the offset is the agency's own).
  function local(iso) { var m = /^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2})/.exec(iso || ''); return m ? m[1] : ''; }
  function pill(status) {
    var s = STATUS[status] || [status, '#475569', '#F1F5F9'];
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
  function text(name, v, max, ro) { return '<input name="' + name + '" value="' + esc(v) + '" maxlength="' + (max || 200) + '"' + (ro ? ' disabled' : '') + ' style="' + INPUT + '">'; }
  function dt(name, v, max, ro) { return '<input type="datetime-local" name="' + name + '" value="' + esc(local(v)) + '"' + (max ? ' max="' + esc(max) + '"' : '') + (ro ? ' disabled' : '') + ' style="' + INPUT + '">'; }
  function area(name, v, rows, ro) { return '<textarea name="' + name + '" rows="' + (rows || 3) + '"' + (ro ? ' disabled' : '') + ' style="' + AREA + 'min-height:' + (22 * (rows || 3) + 14) + 'px;">' + esc(v) + '</textarea>'; }
  function select(name, v, opts, ro) {
    return '<select name="' + name + '"' + (ro ? ' disabled' : '') + ' style="' + INPUT + '">' + opts.map(function (o) {
      return '<option value="' + esc(o[0]) + '"' + (String(v == null ? '' : v) === String(o[0]) ? ' selected' : '') + '>' + esc(o[1]) + '</option>';
    }).join('') + '</select>';
  }
  function pairs(map, blank) { var out = blank ? [['', blank]] : []; Object.keys(map || {}).forEach(function (k) { out.push([k, map[k]]); }); return out; }
  function section(title, intro, inner) {
    return '<div style="margin:0 0 16px;"><div style="font-size:13.5px;font-weight:700;color:#0F2540;margin:0 0 2px;">' + esc(title) + '</div>'
      + (intro ? '<div style="font-size:12px;color:#64748B;margin:0 0 8px;">' + intro + '</div>' : '')
      + '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px 14px;">' + inner + '</div></div>';
  }

  function collect(root) {
    var out = {};
    root.querySelectorAll('input[name],select[name],textarea[name]').forEach(function (el) {
      if (el.disabled) return;
      var v = el.value;
      if (el.name === 'centre_id' || el.name === 'child_id') v = v === '' ? null : parseInt(v, 10);
      else if (v === '') v = null;
      out[el.name] = v;
    });
    return out;
  }

  function childOptions(data, centreId) {
    var kids = (data.children || []).filter(function (k) { return centreId && k.centre_id === +centreId; });
    return [['', centreId ? 'Not about one child' : 'Pick the location first']].concat(kids.map(function (k) { return [String(k.id), k.name]; }));
  }

  function formHtml(c, data, ro) {
    c = c || {};
    var o = data.options || {};
    var centres = (data.centres || []).map(function (x) { return [String(x.id), x.name]; });
    if (data.agency_wide) centres.unshift(['', 'Agency-wide / not one location']);
    // A complaint about a location since closed keeps its name, read-only.
    if (c.centre_id && !centres.some(function (x) { return x[0] === String(c.centre_id); })) centres.push([String(c.centre_id), c.centre_name || 'Closed location']);
    var kids = childOptions(data, c.centre_id || (centres[0] && centres[0][0]));
    if (c.child_id && !kids.some(function (x) { return x[0] === String(c.child_id); })) kids.push([String(c.child_id), c.child_name || 'Child']);
    return section('The complaint', '', ''
        + field('Received', dt('received_at', c.received_at || data.now_local_iso, data.now_local, ro))
        + field('How it came in', select('how_received', c.how_received || 'phone', pairs(o.how), ro))
        + field('Location', select('centre_id', c.centre_id == null ? (data.agency_wide && !c.id ? '' : (centres[0] ? centres[0][0] : '')) : String(c.centre_id), centres, ro))
        + field('About a child', '<span data-cm-kids>' + select('child_id', c.child_id == null ? '' : String(c.child_id), kids, ro) + '</span>', false, 'optional')
        + field('Who complained', select('complainant_type', c.complainant_type || 'parent', pairs(o.who), ro))
        + field('Their name', text('complainant_name', c.complainant_name, 160, ro), false, 'blank if anonymous')
        + field('How to reach them', text('complainant_contact', c.complainant_contact, 190, ro))
        + field('Category', select('category', c.category || 'care', pairs(o.category), ro))
        + field('What the complaint is', area('summary', c.summary, 4, ro), true))
      + section('Follow-up', 'Follow every complaint up with a home visit or an interview, and note what you found.', ''
        + field('How it was followed up', select('investigation_method', c.investigation_method, pairs(o.method, 'Not yet'), ro))
        + field('When', dt('investigated_at', c.investigated_at, data.now_local, ro))
        + field('What you found', area('investigation_notes', c.investigation_notes, 3, ro), true))
      + section('Outcome', 'Tell the complainant the outcome — and the parent too, when someone else complained about their child.', ''
        + field('Outcome', select('outcome', c.outcome, pairs(o.outcome, 'Not reached yet'), ro))
        + field('Referred to', text('referred_to', c.referred_to, 160, ro), false, 'e.g. licensing, police, Child Intervention')
        + field('Outcome in brief', area('outcome_notes', c.outcome_notes, 2, ro), true)
        + field('Action taken', area('action_taken', c.action_taken, 2, ro), true)
        + field('Complainant told', dt('complainant_told_at', c.complainant_told_at, data.now_local, ro))
        + field('Parent told', dt('parent_told_at', c.parent_told_at, data.now_local, ro), false, 'when the complainant is not the parent')
        + (c.id ? field('Status', select('status', c.status || 'open', pairs(o.status), ro)) : ''));
  }

  function timelineHtml(events) {
    if (!events || !events.length) return '<div style="font-size:12.5px;color:#64748B;">Nothing yet.</div>';
    return events.slice().reverse().map(function (e) {
      var icon = e.kind === 'note' ? '📝' : (e.kind === 'created' ? '🆕' : '✏️');
      return '<div style="display:flex;gap:10px;padding:8px 0;border-top:1px solid #EEF2F6;">'
        + '<div style="flex:0 0 auto;font-size:14px;">' + icon + '</div><div style="min-width:0;">'
        + '<div style="font-size:12px;color:#64748B;">' + esc(when(e.at)) + ' · ' + esc(e.by || '') + '</div>'
        + '<div style="font-size:13px;color:#0F172A;white-space:pre-wrap;word-break:break-word;">' + esc(e.body) + '</div></div></div>';
    }).join('');
  }

  /* View (read-only) or Edit, in the house popup. A new complaint opens as Edit. */
  function openRecord(main, data, id, mode) {
    var wrap = document.createElement('div');
    var isNew = !id;
    var ro = mode === 'view';
    var current = null;
    function wireKids(d) {
      var cs = wrap.querySelector('select[name="centre_id"]');
      if (!cs || ro) return;
      cs.onchange = function () {
        var holder = wrap.querySelector('[data-cm-kids]');
        if (holder) holder.innerHTML = select('child_id', '', childOptions(d, cs.value), false);
      };
    }
    function paint(c, events, d) {
      current = c;
      var due = (c && c.to_do) || [];
      wrap.innerHTML = (c ? '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:0 0 12px;font-size:12.5px;color:#475569;">'
            + '<b style="font-family:ui-monospace,monospace;color:#0F2540;">' + esc(c.ref) + '</b>' + pill(c.status)
            + (c.received_by ? '<span>Recorded by <b>' + esc(c.received_by) + '</b></span>' : '') + '</div>'
            + (due.length ? '<div style="background:#FBF1DC;border:1px solid #F0DCA8;color:#7A4F0E;border-radius:9px;padding:8px 12px;font-size:12.5px;margin:0 0 14px;"><b>Still to do:</b> ' + due.map(esc).join(' · ') + '</div>' : '')
          : '<div style="font-size:12.5px;color:#475569;margin:0 0 12px;">Record every complaint — about care, safety, staff, the home or anything else — even one that seems minor. Fill in what you know now and come back to add the follow-up and outcome.</div>')
        + '<form data-cm-form data-kt-nopack data-kt-nogrid onsubmit="return false">' + formHtml(c, d, ro) + '</form>'
        + (c ? '<div style="margin:6px 0 0;"><div style="font-size:13.5px;font-weight:700;color:#0F2540;margin:0 0 6px;">Steps and changes</div>'
            + (ro ? '' : '<div style="display:flex;gap:8px;margin:0 0 6px;" data-kt-nofb><textarea data-cm-note rows="2" maxlength="4000" placeholder="Add a step, e.g. Called the complainant back" style="' + AREA + 'min-height:44px;flex:1;"></textarea>'
              + '<button type="button" data-cm-addnote style="' + BTN + 'flex:0 0 auto;align-self:flex-start;">Add step</button></div>')
            + '<div data-cm-timeline>' + timelineHtml(events) + '</div></div>' : '');
      wireKids(d);
      var add = wrap.querySelector('[data-cm-addnote]');
      if (add) add.onclick = function () {
        var ta = wrap.querySelector('[data-cm-note]'), body = (ta.value || '').trim();
        if (!body) { ta.focus(); return; }
        add.disabled = true;
        Api.post(BASE + '/' + c.id + '/notes', { body: body }).then(function (r) {
          ta.value = '';
          wrap.querySelector('[data-cm-timeline]').innerHTML = timelineHtml(r.events);
          render(main);
        }).catch(function (e) { toast('⚠️', 'Could not add the step', e && e.message, '#DC2626'); })
          .then(function () { add.disabled = false; });
      };
    }

    var actions = [{ label: 'Close' }];
    if (!ro) actions.push({ label: isNew ? 'Record complaint' : 'Save changes', primary: true, busyLabel: 'Saving…', handler: function () {
      var body = collect(wrap.querySelector('[data-cm-form]'));
      if (!body.summary || !body.received_at) { toast('⚠️', 'A few things are needed', 'When it was received and what the complaint is.', '#DC2626'); return false; }
      var call = isNew ? Api.post(BASE, body) : Api.patch(BASE + '/' + id, body);
      return call.then(function (r) {
        toast('✅', isNew ? 'Complaint recorded' : 'Saved', r && r.complaint ? r.complaint.ref : '', '#16A34A');
        render(main);
        if (isNew && r && r.complaint) { setTimeout(function () { openRecord(main, data, r.complaint.id, 'edit'); }, 0); return; }
        paint(r.complaint, r.events, r);
        return false;
      }).catch(function (e) { toast('⚠️', 'Could not save', e && e.message, '#DC2626'); return false; });
    } });
    else actions.push({ label: 'Edit', primary: true, handler: function () { setTimeout(function () { openRecord(main, data, id, 'edit'); }, 0); } });

    var modal = Shell.Modal.open({ title: isNew ? 'Record a complaint' : (ro ? 'Complaint' : 'Edit complaint'), body: wrap, large: true, actions: actions });
    if (isNew) { paint(null, [], data); return modal; }
    wrap.innerHTML = '<div style="padding:20px;color:#64748B;font-size:13px;">Loading…</div>';
    Api.get(BASE + '/' + id).then(function (r) {
      if (!ro && !r.can_write) { ro = true; }
      paint(r.complaint, r.events, r);
    }).catch(function (e) { wrap.innerHTML = '<div style="padding:20px;color:#BE4038;font-size:13px;">' + esc((e && e.message) || 'Could not open this complaint.') + '</div>'; });
    return modal;
  }

  function download(btn, month, format) {
    if (!KT.fetchFileBlob) return;
    var base = KT.API_BASE || 'https://api.kiddietrac.com/api/v1';
    btn.disabled = true;
    KT.fetchFileBlob(base + BASE + '/monthly-record?month=' + encodeURIComponent(month) + '&format=' + format).then(function (b) {
      var type = format === 'csv' ? 'text/csv' : 'application/pdf';
      var blob = new Blob([b], { type: type });
      if (format === 'pdf' && KT.openFile) { KT.openFile(blob, { title: 'Complaint record ' + month, filename: 'complaint-record-' + month + '.pdf', label: 'Complaint record' }); return; }
      var a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = 'complaint-record-' + month + '.' + format;
      document.body.appendChild(a); a.click(); a.remove();
      setTimeout(function () { URL.revokeObjectURL(a.href); }, 60000);
    }).catch(function (e) { toast('⚠️', 'Download failed', e && e.message, '#DC2626'); })
      .then(function () { btn.disabled = false; });
  }

  function openMonthly(data) {
    var o = data.options || {};
    var t = String(data.today || '').slice(0, 7);
    var y = +t.slice(0, 4), m = +t.slice(5, 7) - 1;
    if (m < 1) { m += 12; y -= 1; }
    var last = y + '-' + (m < 10 ? '0' : '') + m;
    var wrap = document.createElement('div');
    wrap.innerHTML = '<div style="font-size:13px;color:#475569;margin:0 0 12px;">' + (o.monthly_record
        ? 'Every complaint received in the month, for ' + esc(o.submit_to || 'the ministry, monthly') + '. This is your own record printed from KiddieTrac — not the government form.'
        : 'Every complaint received in the month, as a printout or a spreadsheet.') + '</div>'
      + field('Month', '<input type="month" data-cm-month value="' + esc(last) + '" max="' + esc(t) + '" style="' + INPUT + 'max-width:200px;">');
    Shell.Modal.open({ title: o.monthly_record ? (o.record_label || 'Monthly complaint record') : 'Monthly complaints record', body: wrap, actions: [
      { label: 'Close' },
      { label: 'Spreadsheet', handler: function () { var mo = wrap.querySelector('[data-cm-month]').value; if (mo) download(wrap, mo, 'csv'); return false; } },
      { label: 'Printout (PDF)', primary: true, handler: function () { var mo = wrap.querySelector('[data-cm-month]').value; if (mo) download(wrap, mo, 'pdf'); return false; } }
    ] });
  }

  function tile(n, label, colour) {
    return '<div style="background:#fff;border:1px solid #E7EBF0;border-radius:12px;padding:10px 16px;min-width:130px;">'
      + '<div style="font:600 24px/1 ui-monospace,monospace;color:' + colour + ';">' + n + '</div>'
      + '<div style="font-size:12px;color:#64748B;margin-top:5px;">' + esc(label) + '</div></div>';
  }

  var filterStatus = 'active';

  async function render(main) {
    main.setAttribute('data-kt-pretty', '1');
    var head = '<div class="kt-page-hero"><h2>🗣️ Complaints log</h2><p>Every complaint about your program, how it was followed up and what came of it. '
      + 'Records are kept; nothing here is deleted.</p></div>';
    if (!main.querySelector('[data-cm-root]')) main.innerHTML = '<div class="kt-section" data-cm-root>' + head + '<p style="color:#64748B;font-size:13px;">Loading…</p></div>';
    var data;
    try { data = await Api.get(BASE + '?status=' + encodeURIComponent(filterStatus)); }
    catch (e) {
      main.innerHTML = '<div class="kt-section" data-cm-root>' + head
        + '<div style="background:#FEF3C7;border:1px solid #FDE68A;color:#92400E;border-radius:12px;padding:14px 16px;font-size:13px;">'
        + esc((e && e.message) || 'Only agency admins and directors can open the complaints log.') + '</div></div>';
      return;
    }
    data.now_local_iso = data.now_local;
    var list = data.complaints || [], c = data.counts || {}, o = data.options || {};
    var rows = list.length ? list.map(function (x) {
      var due = x.to_do || [];
      return '<tr>'
        /* Ref + received share a cell, and who it came from sits under the complaint (2026-12-04): with the
           right-hand panel open a 1440 screen leaves ~800px, and eight columns pushed Still to do and the menu
           behind a sideways scroll. */
        + '<td style="font-size:12.5px;min-width:84px;"><div style="font-family:ui-monospace,monospace;white-space:nowrap;">' + esc(x.ref) + '</div>'
        +   '<div style="font-size:12px;color:#64748B;line-height:1.35;margin-top:2px;">' + esc(when(x.received_at)) + '</div></td>'
        + '<td style="min-width:150px;"><b style="font-size:13px;">' + esc((o.category || {})[x.category] || x.category) + '</b>'
        +   '<div style="font-size:12px;color:#64748B;max-width:320px;overflow:hidden;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow-wrap:anywhere;">' + esc(x.summary) + '</div>'
        +   (x.complainant_type ? '<div style="font-size:11.5px;color:#94A3B8;margin-top:2px;"><span>From</span>: <span>' + esc((o.who || {})[x.complainant_type] || x.complainant_type) + '</span></div>' : '') + '</td>'
        + '<td style="font-size:12.5px;max-width:180px;overflow-wrap:anywhere;">' + esc(x.centre_name || 'Agency-wide') + (x.child_name ? '<div style="font-size:12px;color:#64748B;">' + esc(x.child_name) + '</div>' : '') + '</td>'
        + '<td>' + pill(x.status) + '</td>'
        + '<td style="font-size:12px;min-width:110px;max-width:200px;line-height:1.35;color:' + (due.length ? '#AE7015' : '#1E8E60') + ';">' + (due.length ? due.map(esc).join('<br>') : 'Nothing outstanding') + '</td>'
        + '<td style="text-align:center;white-space:nowrap;">'
        +   '<button type="button" data-cm-view="' + x.id + '" title="View">View</button>'
        +   '<button type="button" data-cm-edit="' + x.id + '" title="Edit">Edit</button>'
        + '</td></tr>';
    }).join('') : '<tr><td colspan="6" style="padding:28px;text-align:center;color:#64748B;">' + (filterStatus === 'active' ? 'No open complaints.' : 'No complaints recorded.') + '</td></tr>';

    var stale = list.filter(function (x) { return x.status !== 'closed' && !x.investigated_at && x.days_open > 7; }).length;
    var warn = stale ? '<div style="background:#FBF1DC;border:1px solid #F0DCA8;color:#7A4F0E;border-radius:10px;padding:9px 14px;font-size:13px;margin:0 0 10px;">'
      + '<b>' + stale + '</b> complaint' + (stale === 1 ? ' was' : 's were') + ' received over a week ago and ' + (stale === 1 ? 'has' : 'have') + ' not been followed up yet.</div>' : '';
    var filter = '<select data-cm-filter style="' + INPUT + 'width:auto;">'
      + [['active', 'Not closed'], ['', 'All'], ['open', 'Open'], ['investigating', 'Investigating'], ['resolved', 'Outcome reached'], ['closed', 'Closed']]
        .map(function (f) { return '<option value="' + f[0] + '"' + (f[0] === filterStatus ? ' selected' : '') + '>' + esc(f[1]) + '</option>'; }).join('') + '</select>';

    main.innerHTML = '<div class="kt-section" data-cm-root>' + head
      + '<div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin:0 0 14px;">'
      +   tile(c.open || 0, 'Not closed', c.open ? '#BE4038' : '#1E8E60')
      +   tile(c.not_followed_up || 0, 'Not followed up', c.not_followed_up ? '#AE7015' : '#1E8E60')
      +   tile(c.this_month || 0, 'This month', '#0F2540')
      +   tile(c.total || 0, 'On record', '#0F2540')
      +   '<div style="margin-left:auto;display:flex;gap:8px;flex-wrap:wrap;align-items:center;">' + filter
      +     '<button type="button" data-cm-monthly style="' + BTN + '" title="' + esc(o.monthly_record ? 'The month\'s Complaint Record to send to the ministry' : 'The month\'s complaints as a printout or spreadsheet') + '">⤓ Monthly record</button>'
      +     '<button type="button" data-cm-new style="' + PRIMARY + '">+ Record a complaint</button>'
      +   '</div>'
      + '</div>'
      + (o.monthly_record ? '<div style="font-size:12.5px;color:#475569;margin:0 0 10px;">Alberta family day homes: every complaint goes on the monthly Complaint Record sent to ' + esc(o.submit_to || 'the ministry') + '.</div>' : '')
      + warn
      /* The table scrolls inside its card on a narrow screen, so the ⋮ column never sits off the card (2026-12-04). */
      + '<div class="kt-card" style="overflow-x:auto;"><table style="width:100%;"><thead><tr><th>Ref / received</th><th>Complaint</th><th>Location</th><th>Status</th><th>Still to do</th><th></th></tr></thead>'
      + '<tbody>' + rows + '</tbody></table></div></div>';

    main.querySelector('[data-cm-new]').onclick = function () { openRecord(main, data, null, 'edit'); };
    main.querySelector('[data-cm-monthly]').onclick = function () { openMonthly(data); };
    main.querySelector('[data-cm-filter]').onchange = function () { filterStatus = this.value; render(main); };
    main.querySelectorAll('[data-cm-view]').forEach(function (b) { b.onclick = function () { openRecord(main, data, +b.getAttribute('data-cm-view'), 'view'); }; });
    main.querySelectorAll('[data-cm-edit]').forEach(function (b) { b.onclick = function () { openRecord(main, data, +b.getAttribute('data-cm-edit'), 'edit'); }; });
    // Bell links (#complaints?id=N) open that complaint once.
    var m = /[?&]id=(\d+)/.exec(location.hash || '');
    if (m) {
      try { history.replaceState(null, '', location.pathname + location.search + '#complaints'); } catch (e) {}
      openRecord(main, data, +m[1], 'view');
    }
  }

  ['agency_admin', 'centre_director', 'platform_admin'].forEach(function (r) { Shell.registerScreen(r + ':complaints', render); });
})(window);
