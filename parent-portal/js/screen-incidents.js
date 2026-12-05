/* ============================================================
   KIDDIETRAC v20 - Incident Reports (parent + educator + director)
   3 screens in 1 file, registered for all 4 roles:
     incidents              list  (role-filtered server-side)
     incident-detail        show + actions (role-gated UI)
     incident-new           educator/director: create form
   ============================================================ */
(function (window) {
  'use strict';
  const { Api, Dom, Shell, Fmt, Auth } = window.KT;
  const { emptyState } = Shell;

  // API path varies by role. /provider, /director, /parent.
  function apiBase(role) {
    if (role === 'guardian') return '/parent';
    if (role === 'centre_director' || role === 'agency_admin') return '/director';
    return '/provider';
  }

  /* The API host. apiBase() above returns only the ROLE PREFIX, and Api.get()
     supplies the host itself -- so anything using a raw fetch() must add it, or the
     request goes to app.kiddietrac.com and 404s. That was the report button. */
  function apiHost() {
    return (window.KT && KT.API_BASE)
        || (window.Api && Api.base)
        || 'https://api.kiddietrac.com/api/v1';
  }

  function authToken() {
    return sessionStorage.getItem('kt_token') || localStorage.getItem('kt_token') || '';
  }

  /* Open the printable report in a new tab.
     Fetched with the auth header and shown from a blob: a plain <a href> arrives
     unauthenticated and 401s. The window is opened BEFORE the await -- a popup
     blocker rejects window.open() that is not a direct result of the click. */
  async function openReportPdf(inc, role, btn) {
    var was = btn ? btn.textContent : null;
    if (btn) { btn.disabled = true; btn.textContent = 'Building…'; }
    var inPanel = !!(window.KT && KT.openFile);
    var win = inPanel ? null : window.open('', '_blank');
    try {
      var h = { Authorization: 'Bearer ' + authToken() };
      var ag = sessionStorage.getItem('kt_active_agency_id') || localStorage.getItem('kt_active_agency_id');
      if (ag) { h['X-Active-Agency-Id'] = ag; }

      var r = await fetch(apiHost() + apiBase(role) + '/incidents/' + inc.id + '/report.pdf', { headers: h });
      if (!r.ok) { throw new Error('HTTP ' + r.status); }
      var repBlob = await r.blob();
      if (inPanel) { KT.openFile(repBlob, { title: 'Incident report', filename: 'incident-' + inc.id + '.pdf', label: 'Incident report' }); return true; }
      var u = URL.createObjectURL(repBlob);
      if (win) { win.location = u; } else { window.open(u, '_blank'); }
      setTimeout(function () { URL.revokeObjectURL(u); }, 60000);
      return true;
    } catch (e) {
      if (win) { win.close(); }
      var msg = 'Could not build the report (' + ((e && e.message) || 'error') + ')';
      if (window.KT && KT.Dom && KT.Dom.toast) { KT.Dom.toast(msg, 'error'); }
      else if (window.KT && KT.toast) { KT.toast('⚠️', 'Report', msg, '#DC2626'); }
      return msg;
    } finally {
      if (btn) { btn.disabled = false; btn.textContent = was; }
    }
  }

  /* An incident open in a dialog: { host, id, role, viewOnly, onDone, dirty }.
     Module-level because only one can be open at a time, and threading it through
     every render function would touch a dozen signatures for no gain. */
  var _modal = null;

  /* Wider than a standard modal — an incident report is a document, and at the
     default width the description wraps into a ribbon. Injected once. */
  function ensureModalCss() {
    if (document.getElementById('kt-inc-modal-css')) { return; }
    var st = document.createElement('style');
    st.id = 'kt-inc-modal-css';
    st.textContent =
      '.modal.kt-inc-modal{max-width:1080px;width:min(96vw,1080px);}'
      + '.modal.kt-inc-modal .modal-body{max-height:calc(100vh - 190px);overflow-y:auto;}'
      + '.modal.kt-inc-modal .kt-inc-detail{padding:0;}'
      + '@media(max-width:760px){.modal.kt-inc-modal{width:100vw;max-width:100vw;}}';
    document.head.appendChild(st);
  }

  /* Open an incident over the list instead of navigating to it. */
  function openIncidentDialog(id, role, viewOnly, onDone) {
    ensureModalCss();
    var host = document.createElement('div');
    host.style.cssText = 'min-height:140px;';
    host.appendChild(Dom.el('div', {
      style: 'padding:24px;color:var(--kt-text-muted);font-size:13.5px;',
    }, 'Loading…'));

    _modal = { host: host, id: id, role: role, viewOnly: !!viewOnly, onDone: onDone || null, dirty: false };

    Shell.Modal.open({
      title: viewOnly ? 'Incident report' : 'Incident',
      body: host,
      large: true,
      actions: [{ label: 'Done' }],
      onClose: function () {
        var st = _modal;
        _modal = null;
        // Refresh the list only now — never underneath an open dialog.
        if (st && st.dirty && st.onDone) { st.onDone(); }
      },
    });

    // Widen it. Shell.Modal gives us .modal.modal-large; this is the same element.
    try {
      var box = document.querySelector('.modal.modal-large');
      if (box) { box.classList.add('kt-inc-modal'); }
    } catch (e) { /* a narrower dialog is still a working dialog */ }

    return paintModal();
  }

  /* Re-render the open dialog's body from the server. */
  function paintModal() {
    if (!_modal) { return Promise.resolve(); }
    return renderIncidentDetail(_modal.host, {
      role: _modal.role,
      params: { id: _modal.id, view: _modal.viewOnly ? '1' : '', modal: '1' },
    });
  }

  /* After an action succeeded: in a dialog, re-render in place and mark the list
     stale; on the page, the old full re-render. */
  function afterAction() {
    if (_modal) {
      _modal.dirty = true;
      return paintModal();
    }
    return (window.KT && KT.Shell && KT.Shell.renderScreen)
      ? KT.Shell.renderScreen()
      : window.location.reload();
  }

  /* The signature pad, with a consistent refusal path.
     Returns a PNG data URL, or null if they backed out — callers must treat null
     as "do nothing", never as "proceed unsigned". */
  async function askForSignature(opts) {
    if (!(window.KT && KT.signaturePad)) {
      Dom.toast('The signature pad could not be loaded. Please reload and try again.', 'error');
      return null;
    }
    var sig = await KT.signaturePad(opts || {});
    return sig || null;
  }

  function esc(s) {
    return s == null ? '' : String(s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;')
      .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  /* WALL CLOCK — occurred_at only.
     The educator typed a local time into a datetime-local field and that is what is
     stored; there is no zone in it. Parsed from its parts on purpose: handing the
     string to Date() lets kt-tz-global treat it as UTC and shift it, which is how
     08:15 became 04:15 on a record of when a child was hurt. */
  function fmtWall(d) {
    if (!d) { return '-'; }
    var m = String(d).match(/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/);
    if (!m) { return String(d); }
    var MON = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    var hh = parseInt(m[4], 10);
    var ap = hh >= 12 ? 'PM' : 'AM';
    var h12 = hh % 12; if (h12 === 0) { h12 = 12; }
    return MON[parseInt(m[2], 10) - 1] + ' ' + parseInt(m[3], 10) + ', ' + m[1]
      + ', ' + h12 + ':' + m[5] + ' ' + ap;
  }

  /* A real INSTANT — created_at, submitted_at, reviewed_at, parent_notified_at,
     closed_at. Written by the server with app.timezone=UTC, so these are converted
     into the agency's zone, which is what kt-tz-global does to a bare timestamp. */
  /* AGENCY TIME (2026-12-04): the Alberta steps come as ISO strings already in the agency's zone ("…T23:59:59-06:00").
     Show that wall clock as written - the device's own zone would move a deadline by hours for anyone outside Alberta
     (a Pacific-time screen showed 23:59 as 9:59 p.m.). */
  function fmtAgencyIso(iso) {
    var m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(String(iso || ''));
    if (!m) { return fmtInstant(iso); }
    try {
      return new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5])).toLocaleString('en-CA', {
        timeZone: 'UTC', year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit',
      });
    } catch (e) { return fmtInstant(iso); }
  }
  function fmtInstant(d) {
    if (!d) { return '-'; }
    try {
      return new Date(d).toLocaleString('en-CA', {
        year: 'numeric', month: 'short', day: 'numeric',
        hour: 'numeric', minute: '2-digit',
      });
    } catch (e) { return String(d); }
  }

  /* Kept so nothing that still calls fmt() silently changes meaning: occurred_at is
     by far its commonest argument, and wall clock is the safe reading. */
  function fmt(d) {
    return fmtWall(d);
  }

  function statusBadge(status) {
    const map = {
      draft:              { c: 'tag-info',    t: 'DRAFT' },
      submitted:          { c: 'tag-warn',    t: 'AWAITING REVIEW' },
      director_reviewed:  { c: 'tag-info',    t: 'REVIEWED' },
      parent_notified:    { c: 'tag-warn',    t: 'AWAITING PARENT' },
      acknowledged:       { c: 'tag-success', t: 'ACKNOWLEDGED' },
      closed:             { c: 'tag-success', t: 'CLOSED' },
    };
    const m = map[status] || { c: 'tag-info', t: String(status || '').toUpperCase() };
    return '<span class="tag ' + m.c + '">' + m.t + '</span>';
  }

  function severityBadge(s) {
    const map = { low: 'tag-success', medium: 'tag-warn', high: 'tag-danger' };
    return '<span class="tag ' + (map[s] || 'tag-info') + '">' + (s || 'low').toUpperCase() + '</span>';
  }

  /* Serious-incident wording from the agency's province/state (kt-jurisdiction.js). */
  function jurSerious() {
    return (window.KT && KT.jurSerious) ? KT.jurSerious() : { short: 'Serious Occurrence', label: 'Serious occurrence (CCEYA)' };
  }

  function typeLabel(t) {
    return {
      general: 'General',
      injury: 'Injury',
      illness: 'Illness',
      serious_occurrence: jurSerious().short,
      behavioural: 'Behavioural',
      medication_error: 'Medication Error',
      other: 'Other',
    }[t] || t;
  }

  function isDirector(role) { return role === 'agency_admin' || role === 'centre_director'; }
  function isEducator(role) { return role === 'educator'; }
  function isGuardian(role) { return role === 'guardian'; }

  // Email the incident report to parent / director / agency admin (+ optional email).
  function openEmailReportDialog(inc, base) {
    var m = document.createElement('div');
    m.style.cssText = 'position:fixed;inset:0;background:rgba(15,23,42,0.55);z-index:100000;display:flex;align-items:center;justify-content:center;padding:20px;';
    m.innerHTML = '<div style="background:#fff;padding:24px;border-radius:14px;max-width:420px;width:100%;box-shadow:0 20px 50px rgba(0,0,0,.3);">'
      + '<h3 style="margin:0 0 4px;font-size:18px;color:#0F172A;">📧 Email incident report</h3>'
      + '<div style="font-size:13px;color:#64748B;margin-bottom:16px;">Send this report to:</div>'
      + '<label style="display:flex;align-items:center;gap:9px;font-size:14px;margin-bottom:10px;cursor:pointer;"><input type="checkbox" value="parent" checked style="width:16px;height:16px;"> Parent / guardian</label>'
      + '<label style="display:flex;align-items:center;gap:9px;font-size:14px;margin-bottom:10px;cursor:pointer;"><input type="checkbox" value="director" style="width:16px;height:16px;"> Centre director</label>'
      + '<label style="display:flex;align-items:center;gap:9px;font-size:14px;margin-bottom:14px;cursor:pointer;"><input type="checkbox" value="admin" style="width:16px;height:16px;"> Agency admin</label>'
      + '<label style="display:block;font-size:12.5px;font-weight:600;color:#475569;margin-bottom:4px;">Also send to (optional email)</label>'
      + '<input id="ir-extra" type="email" placeholder="name@example.com" style="width:100%;padding:9px;border:1px solid #E2E8F0;border-radius:8px;box-sizing:border-box;">'
      + '<div id="ir-msg" style="min-height:18px;font-size:12.5px;margin-top:10px;"></div>'
      + '<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:8px;">'
      + '<button id="ir-cancel" style="padding:9px 16px;border:1px solid #D1D5DB;background:#fff;border-radius:8px;font-weight:600;cursor:pointer;">Cancel</button>'
      + '<button id="ir-send" style="padding:9px 16px;border:none;background:#1F6080;color:#fff;border-radius:8px;font-weight:700;cursor:pointer;">Send</button>'
      + '</div></div>';
    document.body.appendChild(m);
    m.addEventListener('click', function (e) { if (e.target === m) m.remove(); });
    m.querySelector('#ir-cancel').onclick = function () { m.remove(); };
    m.querySelector('#ir-send').onclick = async function () {
      var to = Array.prototype.slice.call(m.querySelectorAll('input[type=checkbox]:checked')).map(function (c) { return c.value; });
      var extra = m.querySelector('#ir-extra').value.trim();
      var msg = m.querySelector('#ir-msg'); var btn = m.querySelector('#ir-send');
      if (!to.length && !extra) { msg.style.color = '#DC2626'; msg.textContent = 'Pick at least one recipient.'; return; }
      btn.disabled = true; msg.style.color = '#64748B'; msg.textContent = 'Sending…';
      try {
        var r = await Api.post(base + '/incidents/' + inc.id + '/email', { to: to, extra_email: extra || null });
        msg.style.color = '#16A34A'; msg.textContent = '✓ Sent to ' + r.recipients + ' recipient' + (r.recipients === 1 ? '' : 's') + '.';
        setTimeout(function () { m.remove(); }, 1200);
      } catch (e) {
        btn.disabled = false; msg.style.color = '#DC2626'; msg.textContent = (e && e.message) || 'Could not send.';
      }
    };
  }

  /* ===== LIST ===== */
  // The APK WebView can report a desktop-ish width, so gate mobile UI on the
  // kt-native class too (added on the native app) — not width alone.
  function isMobile() { return window.innerWidth <= 700 || document.documentElement.classList.contains('kt-native'); }
  function incAbsUrl(u) { if (!u) return u; if (/^https?:\/\//.test(u)) return u; var b = (window.KT && KT.API_BASE) || 'https://api.kiddietrac.com/api/v1'; return b.replace(/\/api\/v1\/?$/, '') + (u.charAt(0) === '/' ? u : '/' + u); }
  var INC_SEV_COLOR = { low: '#16A34A', medium: '#F59E0B', high: '#DC2626' };
  // Phone/APK: a stacked card is far easier to read than a 7-column table.
  function buildIncidentCard(inc) {
    var childName = inc.child ? ((inc.child.first_name || '') + ' ' + (inc.child.last_name || '')).trim() : '';
    if (!childName) childName = 'Incident';
    var recorded = personName(inc.recorded_by);
    var sev = INC_SEV_COLOR[inc.severity] || '#64748B';
    var photo = (inc.child && inc.child.photo_url) ? incAbsUrl(inc.child.photo_url) : null;
    var avatarHtml = (window.KT && KT.avatar)
      ? KT.avatar(childName, { size: 42, photoUrl: photo })
      : '<span style="display:flex;width:42px;height:42px;border-radius:50%;background:' + sev + ';color:#fff;align-items:center;justify-content:center;font-weight:800;font-size:15px;">' + esc((childName[0] || '?').toUpperCase()) + '</span>';
    var card = document.createElement('button');
    card.type = 'button';
    card.className = 'kt-inc-card';
    card.style.cssText = 'width:100%;text-align:left;display:block;background:#fff;border:1px solid #EDF1F6;--kt-edge:' + sev + ';border-radius:15px;padding:13px 14px;margin-bottom:11px;cursor:pointer;box-shadow:0 2px 8px -3px rgba(15,23,42,.12);font:inherit;';
    card.innerHTML =
      '<div style="display:flex;align-items:center;gap:11px;">' +
        '<span style="flex:0 0 auto;">' + avatarHtml + '</span>' +
        '<div style="flex:1;min-width:0;">' +
          '<div style="font-weight:800;font-size:15px;color:#0F172A;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' + esc(childName) + '</div>' +
          '<div style="font-size:12.5px;color:#475569;margin-top:1px;">' + esc(typeLabel(inc.incident_type)) + (inc.is_serious_occurrence ? ' <span class="tag tag-danger" style="font-size:9px;">SO</span>' : '') + '</div>' +
        '</div>' +
        '<span style="color:#CBD5E1;font-size:24px;line-height:1;flex-shrink:0;">›</span>' +
      '</div>' +
      '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px;margin-top:11px;padding-top:11px;border-top:1px solid #F1F5F9;">' +
        severityBadge(inc.severity) + statusBadge(inc.status) +
        '<span style="margin-left:auto;font-size:11.5px;color:#94A3B8;white-space:nowrap;">' + esc(fmt(inc.occurred_at)) + '</span>' +
      '</div>' +
      '<div style="font-size:11.5px;color:#94A3B8;margin-top:6px;">Recorded by ' + esc(recorded) + '</div>';
    card.addEventListener('click', function () { window.location.hash = '#incident-detail?id=' + inc.id; });
    return card;
  }


  /* `users` has no `name` column — the API selects first_name/last_name, and every
     caller here was still reading `.name`, so every Recorded-by cell rendered "-".
     One helper so the three call sites cannot drift apart again. */
  function personName(p) {
    if (!p) { return '-'; }
    var n = [p.first_name, p.last_name].filter(Boolean).join(' ').trim();
    return n || p.name || p.preferred_name || '-';
  }

  /* When this incident last MOVED — not when a field was last edited. The most
     specific stamp wins, so "submitted 3 days ago" is visible at a glance. */
  function lastStatusChange(inc) {
    var t = inc.closed_at || inc.acknowledged_at || inc.parent_notified_at
         || inc.reviewed_at || inc.director_reviewed_at || inc.submitted_at || inc.updated_at;
    if (!t) { return '-'; }
    /* These are server instants, so they are CONVERTED to the agency's zone —
       slicing the raw string showed UTC, four hours adrift in Toronto. */
    var shown = fmtInstant(t);
    var d = new Date(t);
    if (isNaN(d.getTime())) { return shown; }
    var days = Math.floor((Date.now() - d.getTime()) / 86400000);
    var rel = days <= 0 ? 'today' : (days === 1 ? 'yesterday' : days + ' days ago');
    return shown + ' · ' + rel;
  }

  async function renderIncidentsList(main, ctx) {
    Dom.clear(main);
    const role = ctx && ctx.role;
    const params = (ctx && ctx.params) || {};
    const base = apiBase(role);
    const filterStatus = params.status || '';
    // Only a director or admin gets the Edit control; an educator gets read-only View.
    const canManage = isDirector(role);

    const wrap = document.createElement('div');
    main.appendChild(wrap);

    wrap.insertAdjacentHTML('beforeend',
      // No page-header-v17 here — that class makes app-v2-shell skip its standard
      // "Operations / Incidents" auto-banner, leaving this screen with the old,
      // broken right-aligned header. Render a plain content header instead so the
      // consistent shell banner shows above.
      '<div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;padding:18px 2px 10px;">' +
        '<div>' +
          '<h2 style="font-size:20px;margin:0;color:#0F172A;">⚠️ Incident Reports</h2>' +
          '<div style="color:var(--kt-text-muted);font-size:13px;margin-top:2px;">' + (isGuardian(role) ? 'Reports involving your child' : 'All reports') + '</div>' +
        '</div>' +
        ((isEducator(role) || isDirector(role)) ? '<button class="btn btn-primary" id="kt-new-incident">+ New report</button>' : '') +
      '</div>' +
      (!isGuardian(role) ?
        '<div class="filter-bar" style="margin-bottom:16px;">' +
          '<select id="kt-filter-status" class="filter-select" style="padding:8px 12px; border:1.5px solid var(--kt-border); border-radius:8px;">' +
            '<option value="">All statuses</option>' +
            '<option value="draft"'              + (filterStatus==='draft'?' selected':'')              + '>Draft</option>' +
            '<option value="submitted"'          + (filterStatus==='submitted'?' selected':'')          + '>Awaiting review</option>' +
            '<option value="director_reviewed"'  + (filterStatus==='director_reviewed'?' selected':'')  + '>Reviewed</option>' +
            '<option value="parent_notified"'    + (filterStatus==='parent_notified'?' selected':'')    + '>Awaiting parent</option>' +
            '<option value="acknowledged"'       + (filterStatus==='acknowledged'?' selected':'')       + '>Acknowledged</option>' +
            '<option value="closed"'             + (filterStatus==='closed'?' selected':'')             + '>Closed</option>' +
          '</select>' +
        '</div>' : '') +
      '<div id="kt-incidents-list"><div class="loading-state"><div class="spinner"></div><p style="margin-top:12px;color:var(--kt-text-muted);">Loading...</p></div></div>'
    );

    const newBtn = wrap.querySelector('#kt-new-incident');
    if (newBtn) newBtn.addEventListener('click', () => { window.location.hash = '#incident-new'; });

    const filterSel = wrap.querySelector('#kt-filter-status');
    if (filterSel) filterSel.addEventListener('change', (e) => {
      const v = e.target.value;
      window.location.hash = v ? '#incidents?status=' + encodeURIComponent(v) : '#incidents';
    });

    let data;
    try {
      const qs = filterStatus ? '?status=' + encodeURIComponent(filterStatus) : '';
      data = await Api.get(base + '/incidents' + qs);
    } catch (e) {
      const listEl = wrap.querySelector('#kt-incidents-list');
      Dom.clear(listEl);
      listEl.appendChild(emptyState('⚠️', 'Could not load', (e && e.message) || 'Server error'));
      return;
    }

    const rows = (data && (data.data || data)) || [];
    const listEl = wrap.querySelector('#kt-incidents-list');
    Dom.clear(listEl);

    if (!Array.isArray(rows) || rows.length === 0) {
      listEl.appendChild(emptyState('📋', 'No incident reports',
        (isEducator(role) || isDirector(role)) ? 'Click + New report to record one.' : 'Reports will appear here.'));
      return;
    }

    if (isMobile()) {
      const cards = document.createElement('div');
      cards.setAttribute('data-kt-list', '1');
      rows.forEach(function (inc) { cards.appendChild(buildIncidentCard(inc)); });
      listEl.appendChild(cards);
      return;
    }
    const table = document.createElement('div');
    table.style.cssText = 'background:var(--kt-surface); border:1px solid var(--kt-border); border-radius:14px; overflow:hidden;';
    table.innerHTML =
      '<table class="data-table" style="margin:0;">' +
        '<thead><tr>' +
          '<th>When</th><th>Child</th><th>Type</th><th>Severity</th><th>Status</th><th>Last update</th><th>Recorded by</th><th></th>' +
        '</tr></thead>' +
        '<tbody></tbody>' +
      '</table>';
    const tbody = table.querySelector('tbody');

    rows.forEach(function (inc) {
      const childName = inc.child ? ((inc.child.first_name || '') + ' ' + (inc.child.last_name || '')).trim() : '-';
      const recorded  = personName(inc.recorded_by);
      const tr = document.createElement('tr');
      tr.style.cursor = 'pointer';
      tr.innerHTML =
        '<td>' + fmt(inc.occurred_at) + '</td>' +
        '<td><strong>' + esc(childName) + '</strong></td>' +
        '<td>' + esc(typeLabel(inc.incident_type)) + (inc.is_serious_occurrence ? ' <span class="tag tag-danger" style="font-size:9px;">SO</span>' : '') + '</td>' +
        '<td>' + severityBadge(inc.severity) + '</td>' +
        '<td>' + statusBadge(inc.status) + '</td>' +
        '<td style="font-size:12.5px; color:var(--kt-text-muted); white-space:nowrap;">' + esc(lastStatusChange(inc)) + '</td>' +
        '<td style="font-size:13px; color:var(--kt-text-muted);">' + esc(recorded) + '</td>' +
        // Real action control (not a bare arrow) so kt-row-actions.js collapses it
        // into the standard ⋮ kebab, consistent with every other data table.
        // Plain controls in the last cell — kt-row-actions collapses them into the ⋮.
        '<td style="text-align:right;white-space:nowrap;">' +
          '<button type="button" class="kt-inc-view kt-act-icon kt-act-info kt-icon-tip" data-id="' + inc.id + '" data-kttip="View" aria-label="View">👁️</button>' +
          // Reading the report is a READ, so it sits beside View and is offered to
          // anyone who can see the row — not buried in Manage → Report.
          '<button type="button" class="kt-inc-pdf kt-act-icon kt-icon-tip" data-id="' + inc.id + '" data-kttip="View report" aria-label="View report" style="margin-left:4px;">📄</button>' +
          (canManage ? '<button type="button" class="kt-inc-edit kt-act-icon kt-icon-tip" data-id="' + inc.id + '" data-kttip="Edit" aria-label="Edit" style="margin-left:4px;">✏️</button>' : '') +
        '</td>';
      tr.addEventListener('click', function () {
        openIncidentDialog(inc.id, role, false, function () { renderIncidentsList(main, ctx); });
      });
      var _eb = tr.querySelector('.kt-inc-edit');
      if (_eb) _eb.addEventListener('click', function (e) {
        e.stopPropagation();
        openManageDialog(inc, apiBase(role), function () { renderIncidentsList(main, ctx); });
      });
      var _pb = tr.querySelector('.kt-inc-pdf');
      if (_pb) _pb.addEventListener('click', function (e) {
        e.stopPropagation();
        openReportPdf(inc, role, _pb);
      });
      var _vb = tr.querySelector('.kt-inc-view');
      /* View means READ. The row itself still opens the working screen; this
         button opens the same report with every control stood down, so looking at
         an incident can never notify a family or close a record by mis-tap. */
      if (_vb) _vb.addEventListener('click', function (e) {
        e.stopPropagation();
        openIncidentDialog(inc.id, role, true, function () { renderIncidentsList(main, ctx); });
      });
      tbody.appendChild(tr);
    });
    listEl.appendChild(table);
  }

  /* ===== DETAIL ===== */
  async function renderIncidentDetail(main, ctx) {
    Dom.clear(main);
    const role = ctx && ctx.role;
    const id = ctx && ctx.params && ctx.params.id;
    const base = apiBase(role);

    if (!id) {
      main.appendChild(emptyState('⚠️', 'Missing incident ID', 'Add ?id=N to the URL.'));
      return;
    }

    let inc;
    try {
      const res = await Api.get(base + '/incidents/' + id);
      inc = (res && res.data) || res;
    } catch (e) {
      main.appendChild(emptyState('⚠️', 'Could not load', (e && e.message) || 'Server error'));
      return;
    }
    if (!inc) {
      main.appendChild(emptyState('🔍', 'Not found', 'This incident may have been deleted.'));
      return;
    }

    const childName = inc.child ? ((inc.child.first_name || '') + ' ' + (inc.child.last_name || '')).trim() : '-';

    const wrap = document.createElement('div');
    wrap.className = 'kt-inc-detail';
    main.appendChild(wrap);
    if (!document.getElementById('kt-inc-detail-css')) {
      var _ds = document.createElement('style'); _ds.id = 'kt-inc-detail-css';
      _ds.textContent = '@media(max-width:700px){#appMain .kt-inc-detail .page-header-v17{flex-direction:column;align-items:flex-start;gap:10px;}#appMain .kt-inc-detail .page-header-v17 .actions{display:flex;flex-wrap:wrap;gap:6px;margin-top:2px;}#appMain .kt-inc-detail .page-header-v17 h1{font-size:19px;line-height:1.25;}#appMain .kt-inc-detail > div{padding:16px !important;}#appMain .kt-inc-detail h2{font-size:16px !important;}}';
      document.head.appendChild(_ds);
    }

    const sst = inc.signature_stamps || {};
    /* The two staff signatures (recorded / reviewed and closed), each with its stamp underneath. */
    let sigsHtml = '';
    const _sigBox = function (img, name, what, stamp) {
      return '<div style="flex:1 1 240px; min-width:0;">' +
        (img ? '<img src="' + esc(img) + '" alt="Signature" style="max-width:220px; max-height:70px; display:block; background:#fff; border-radius:6px;">' : '') +
        '<div style="border-top:1px solid var(--kt-border); margin-top:4px; padding-top:4px; font-size:13px;">' +
          '<strong>' + esc(name || '-') + '</strong> &middot; <span style="color:var(--kt-text-muted);">' + esc(what) + '</span>' +
          ((window.KT && KT.sigStampHtml) ? KT.sigStampHtml(stamp) : '') +
        '</div></div>';
    };
    if (inc.recorder_signature_data || inc.closer_signature_data) {
      sigsHtml =
        '<div style="background:var(--kt-surface); border:1px solid var(--kt-border); border-radius:14px; padding:20px; margin-bottom:16px;">' +
          '<h2 style="font-family:var(--kt-font-display); font-size:16px; margin-bottom:12px;">Signatures</h2>' +
          '<div style="display:flex; flex-wrap:wrap; gap:18px;">' +
            (inc.recorder_signature_data ? _sigBox(inc.recorder_signature_data, inc.recorder_signed_name || personName(inc.recorded_by), 'Recorded this report', sst.recorder) : '') +
            (inc.closer_signature_data ? _sigBox(inc.closer_signature_data, inc.closer_signed_name || 'Director', 'Reviewed and closed', sst.closer) : '') +
          '</div>' +
        '</div>';
    }

    let acksHtml = '';
    if (Array.isArray(inc.acknowledgments) && inc.acknowledgments.length > 0) {
      acksHtml =
        '<div style="background:var(--kt-surface); border:1px solid var(--kt-border); border-radius:14px; padding:20px; margin-bottom:16px;">' +
          '<h2 style="font-family:var(--kt-font-display); font-size:16px; margin-bottom:12px;">Acknowledgments</h2>' +
          inc.acknowledgments.map(function (a) {
            return '<div style="padding:10px 0; border-bottom:1px solid var(--kt-border); font-size:13px;">' +
              '<strong>' + esc(a.signed_name) + '</strong><br>' +
              (a.comment ? '<em style="color:var(--kt-text-muted);">' + esc(a.comment) + '</em><br>' : '') +
              /* Signature stamp (2026-11-27): Signed date + time, IP, approximate location - server-built. */
              ((window.KT && KT.sigStampHtml && sst.acks && sst.acks[String(a.id)])
                ? KT.sigStampHtml(sst.acks[String(a.id)])
                : fmtInstant(a.signed_at)) +
            '</div>';
          }).join('') +
        '</div>';
    }

    let witnessesHtml = '';
    if (Array.isArray(inc.witnesses) && inc.witnesses.length > 0) {
      witnessesHtml =
        '<h2 style="font-family:var(--kt-font-display); font-size:18px; margin:24px 0 12px;">Witnesses</h2>' +
        '<ul style="padding-left:20px; line-height:1.6;">' +
          inc.witnesses.map(function (w) {
            return '<li>' + esc(w.name || '') + (w.role ? ' (' + esc(w.role) + ')' : '') + '</li>';
          }).join('') +
        '</ul>';
    }

    wrap.insertAdjacentHTML('beforeend',
      '<div class="page-header-v17">' +
        '<div>' +
          '<div class="crumbs">' +
            '<a href="#incidents" style="color:var(--kt-text-muted);">Incidents</a>' +
            '<span class="sep">&gt;</span>' +
            '<span style="color:var(--kt-text-muted);">#' + inc.id + '</span>' +
          '</div>' +
          '<h1>' + esc(typeLabel(inc.incident_type)) + ' - ' + esc(childName) + '</h1>' +
          '<div class="sub">' + fmt(inc.occurred_at) + (inc.location ? ' &middot; ' + esc(inc.location) : '') + '</div>' +
        '</div>' +
        '<div class="actions">' +
          severityBadge(inc.severity) + ' ' +
          statusBadge(inc.status) + ' ' +
          (inc.is_serious_occurrence ? '<span class="tag tag-danger">' + esc(jurSerious().label.toUpperCase()) + '</span>' : '') +
        '</div>' +
      '</div>' +

      '<div style="background:var(--kt-surface); border:1px solid var(--kt-border); border-radius:14px; padding:24px; margin-bottom:16px;">' +
        '<h2 style="font-family:var(--kt-font-display); font-size:18px; margin-bottom:12px;">What happened</h2>' +
        '<p style="white-space:pre-wrap; line-height:1.6;">' + esc(inc.description) + '</p>' +
        (inc.action_taken ?
          '<h2 style="font-family:var(--kt-font-display); font-size:18px; margin:24px 0 12px;">Action taken</h2>' +
          '<p style="white-space:pre-wrap; line-height:1.6;">' + esc(inc.action_taken) + '</p>' : '') +
        (inc.follow_up_required ?
          '<h2 style="font-family:var(--kt-font-display); font-size:18px; margin:24px 0 12px;">Follow-up required</h2>' +
          '<p style="white-space:pre-wrap; line-height:1.6;">' + esc(inc.follow_up_required) + '</p>' : '') +
        witnessesHtml +
        (inc.director_notes ?
          '<h2 style="font-family:var(--kt-font-display); font-size:18px; margin:24px 0 12px;">Director notes</h2>' +
          '<p style="white-space:pre-wrap; line-height:1.6; padding:12px; background:var(--kt-bg); border-radius:8px;">' + esc(inc.director_notes) + '</p>' : '') +
      '</div>' +

      '<div style="background:var(--kt-surface); border:1px solid var(--kt-border); border-radius:14px; padding:20px; margin-bottom:16px;">' +
        '<h2 style="font-family:var(--kt-font-display); font-size:16px; margin-bottom:12px;">Timeline</h2>' +
        /* INSTANTS (submitted, reviewed, notified, acknowledged, closed) are written by
           the server in UTC, so fmtInstant — the wall-clock fmt() is only right for
           occurred_at. With fmt() a report submitted at 9:50 AM Toronto read "1:50 PM"
           (Anthony, 2026-10-06). Same for signatures and note stamps. */
        '<div style="font-size:13px; line-height:1.8; color:var(--kt-text-muted);">' +
          '<div>Recorded by ' + esc(personName(inc.recorded_by)) + '</div>' +
          (inc.submitted_at        ? '<div>Submitted: ' + fmtInstant(inc.submitted_at) + '</div>' : '') +
          (inc.reviewed_at         ? '<div>Reviewed by ' + esc((inc.reviewed_by && inc.reviewed_by.name) || '-') + ': ' + fmtInstant(inc.reviewed_at) + '</div>' : '') +
          (inc.parent_notified_at  ? '<div>Parent notified: ' + fmtInstant(inc.parent_notified_at) + '</div>' : '') +
          (inc.acknowledged_at     ? '<div>Acknowledged: ' + fmtInstant(inc.acknowledged_at) + '</div>' : '') +
          (inc.closed_at           ? '<div>Closed: ' + fmtInstant(inc.closed_at) + '</div>' : '') +
        '</div>' +
      '</div>' +

      '<div id="kt-ab-ccc"></div>' +
      '<div id="kt-ns-steps"></div>' +
      sigsHtml +
      acksHtml +
      '<div id="kt-notes"></div>' +
      '<div id="kt-actions"></div>'
    );

    /* ?view=1 comes from the ⋮ View. Reading a report must not be able to change
       it — that covers the note box as much as the buttons below it. */
    const viewOnly = String((ctx && ctx.params && ctx.params.view) || '') === '1';
    renderNotes(wrap.querySelector('#kt-notes'), inc, role, base, viewOnly);
    renderActions(wrap.querySelector('#kt-actions'), inc, role, base, viewOnly);
    renderAlberta(wrap.querySelector('#kt-ab-ccc'), inc, role, viewOnly);
    renderNovaScotia(wrap.querySelector('#kt-ns-steps'), inc, role, viewOnly);
  }

  /* ===== ALBERTA — Child Care Connect (2026-12-04) =====
     Alberta agencies only (the server sends inc.alberta for staff; null elsewhere). The reportable type, each
     step with its due time, and — for directors and admins — buttons to record a step, mark the type, record that
     the ministry asked for an investigation, undo a mistaken step, and open our own printable record (not the
     government form). App\Support\AlbertaIncidents holds the rules. */
  function isAlbertaAgency() {
    return !!(window.KT && KT.jurisdiction && KT.jurisdiction.jurisdiction === 'CA-AB');
  }
  function abTypes() {
    var inc = window.KT && KT.jurisdiction && KT.jurisdiction.incident;
    return (inc && inc.reportable_types) || {};
  }
  async function openAbPdf(inc, btn) {
    var was = btn ? btn.textContent : null;
    if (btn) { btn.disabled = true; btn.textContent = 'Building…'; }
    var inPanel = !!(window.KT && KT.openFile);
    var win = inPanel ? null : window.open('', '_blank');
    try {
      var h = { Authorization: 'Bearer ' + authToken() };
      var ag = sessionStorage.getItem('kt_active_agency_id') || localStorage.getItem('kt_active_agency_id');
      if (ag) { h['X-Active-Agency-Id'] = ag; }
      var notice = !!(btn && btn.getAttribute('data-ab-notice'));
      var r = await fetch(apiHost() + '/director/incidents/' + inc.id + (notice ? '/alberta-notice.pdf' : '/alberta-report.pdf'), { headers: h });
      if (!r.ok) { throw new Error('HTTP ' + r.status); }
      var b = await r.blob();
      if (inPanel) {
        if (notice) { KT.openFile(b, { title: 'Notice to families', filename: 'notice-to-families.pdf', label: 'Notice to families' }); return; }
        KT.openFile(b, { title: 'Alberta incident record', filename: 'alberta-incident-record.pdf', label: 'Alberta incident record' }); return;
      }
      var u = URL.createObjectURL(b);
      if (win) { win.location = u; } else { window.open(u, '_blank'); }
      setTimeout(function () { URL.revokeObjectURL(u); }, 60000);
    } catch (e) {
      if (win) { win.close(); }
      Dom.toast('Could not build the record (' + ((e && e.message) || 'error') + ')', 'error');
    } finally {
      if (btn) { btn.disabled = false; btn.textContent = was; }
    }
  }

  function renderAlberta(el, inc, role, viewOnly) {
    var ab = inc && inc.alberta;
    if (!el || !ab || !ab.applies) { return; }
    var dir = isDirector(role) && !viewOnly;
    Dom.clear(el);
    var card = Dom.el('div', { style: 'background:var(--kt-surface);border:1px solid var(--kt-border);border-radius:14px;padding:20px;margin-bottom:16px;' });
    el.appendChild(card);
    card.appendChild(Dom.el('h2', { style: 'font-family:var(--kt-font-display);font-size:16px;margin-bottom:6px;' }, 'Alberta — Child Care Connect'));

    var IN = 'width:100%;box-sizing:border-box;padding:9px 11px;border:1.5px solid #CBD5E1;border-radius:8px;font:inherit;font-size:14px;background:#fff;';
    var LBL = 'display:block;font-weight:700;font-size:12.5px;color:#334155;margin:12px 0 5px;';

    async function send(payload) {
      var res = await Api.post('/director/incidents/' + inc.id + '/alberta', payload);
      inc.alberta = (res && res.data) || inc.alberta;
      Dom.toast('Saved.', 'success');
      renderAlberta(el, inc, role, viewOnly);
    }
    function typeDialog() {
      var box = Dom.el('div', {});
      box.appendChild(Dom.el('div', { style: 'font-size:13px;color:#64748B;' },
        'Alberta lists the incidents a program must report to Child Care Connect. Marking one starts the clock: report immediately (24 hours at the latest), then the written report within 2 working days.'));
      box.appendChild(Dom.el('label', { style: LBL }, 'Which reportable incident is this?'));
      var sel = Dom.el('select', { style: IN });
      sel.appendChild(Dom.el('option', { value: '' }, 'Not a reportable incident'));
      var t = ab.types || abTypes();
      Object.keys(t).forEach(function (k) {
        var o = Dom.el('option', { value: k }, t[k]); if (k === ab.reportable_type) { o.selected = true; } sel.appendChild(o);
      });
      box.appendChild(sel);
      Shell.Modal.open({ title: 'Alberta reportable incident', body: box, actions: [{ label: 'Cancel' }, { label: 'Save', primary: true, onClick: async function () {
        try { await send({ step: 'type', type: sel.value || null }); } catch (e) { Dom.toast((e && e.message) || 'Could not save', 'error'); return false; }
      } }] });
    }
    function stepDialog(st) {
      var box = Dom.el('div', {});
      box.appendChild(Dom.el('div', { style: 'font-size:13px;color:#64748B;' }, st.rule || ''));
      box.appendChild(Dom.el('label', { style: LBL }, 'When? (leave empty for now)'));
      var at = Dom.el('input', { type: 'datetime-local', style: IN });
      box.appendChild(at);
      var how = null; var ref = null; var need = null; var why = null;
      if (st.key === 'onsite_notice') {
        if (st.note) { box.appendChild(Dom.el('div', { style: 'font-size:12.5px;color:#92400E;background:#FFFBEB;border-radius:8px;padding:8px 10px;margin-top:10px;' }, st.note)); }
        box.appendChild(Dom.el('label', { style: LBL }, 'What happened?'));
        need = Dom.el('select', { style: IN });
        [['posted', 'Notice posted where families can see it'], ['not_needed', 'Not needed — licensing says it does not apply']].forEach(function (o) { need.appendChild(Dom.el('option', { value: o[0] }, o[1])); });
        box.appendChild(need);
        var whyLbl = Dom.el('label', { style: LBL + 'display:none;' }, 'Why is it not needed? (for example, what licensing told you)');
        why = Dom.el('textarea', { rows: '2', style: IN + 'display:none;' });
        box.appendChild(whyLbl); box.appendChild(why);
        need.addEventListener('change', function () { var on = need.value === 'not_needed'; whyLbl.style.display = on ? 'block' : 'none'; why.style.display = on ? 'block' : 'none'; });
      }
      if (st.key === 'initial') {
        box.appendChild(Dom.el('label', { style: LBL }, 'How was it reported?'));
        how = Dom.el('select', { style: IN });
        [['phone', 'Phone'], ['email', 'Email'], ['online', 'Online'], ['other', 'Other']].forEach(function (o) { how.appendChild(Dom.el('option', { value: o[0] }, o[1])); });
        box.appendChild(how);
        box.appendChild(Dom.el('label', { style: LBL }, 'Reference or the name of who you spoke to (optional)'));
        ref = Dom.el('input', { type: 'text', style: IN, maxlength: '120' });
        box.appendChild(ref);
        if (ab.contact) {
          box.appendChild(Dom.el('div', { style: 'font-size:12.5px;color:#64748B;margin-top:10px;' },
            'Child Care Connect: ' + (ab.contact.phone || '') + (ab.contact.email ? ' · ' + ab.contact.email : '')));
        }
      }
      Shell.Modal.open({ title: st.label, body: box, actions: [{ label: 'Cancel' }, { label: 'Record it', primary: true, onClick: async function () {
        var p = { step: st.key };
        if (at.value) { p.at = at.value; }
        if (how) { p.method = how.value; p.reference = (ref.value || '').trim() || null; }
        if (need) {
          p.status = need.value;
          if (need.value === 'not_needed') { if (!why.value.trim()) { Dom.toast('Say why the notice is not needed.', 'error'); return false; } p.reason = why.value.trim(); }
        }
        try { await send(p); } catch (e) { Dom.toast((e && e.message) || 'Could not save', 'error'); return false; }
      } }] });
    }
    function undoDialog() {
      var done = (ab.steps || []).filter(function (x) { return x.state === 'done'; });
      if (!done.length) { Dom.toast('Nothing has been recorded yet.', 'error'); return; }
      var box = Dom.el('div', {});
      box.appendChild(Dom.el('label', { style: LBL + 'margin-top:0;' }, 'Which step was recorded by mistake?'));
      var sel = Dom.el('select', { style: IN });
      done.forEach(function (x) { sel.appendChild(Dom.el('option', { value: x.key }, x.label)); });
      box.appendChild(sel);
      box.appendChild(Dom.el('label', { style: LBL }, 'Why?'));
      var why = Dom.el('textarea', { rows: '3', style: IN, placeholder: 'Recorded on the incident.' });
      box.appendChild(why);
      Shell.Modal.open({ title: 'Undo a step', body: box, actions: [{ label: 'Cancel' }, { label: 'Undo it', primary: true, onClick: async function () {
        if (!why.value.trim()) { Dom.toast('Say why it is being undone.', 'error'); return false; }
        try { await send({ step: 'undo', undo: sel.value, reason: why.value.trim() }); } catch (e) { Dom.toast((e && e.message) || 'Could not save', 'error'); return false; }
      } }] });
    }

    if (!ab.reportable_type) {
      card.appendChild(Dom.el('div', { style: 'font-size:13.5px;color:#475569;' }, 'Not marked as an Alberta reportable incident.'));
      if (dir) {
        var mk = Dom.el('button', { class: 'btn btn-secondary', style: 'margin-top:12px;' }, 'Mark as reportable…');
        mk.addEventListener('click', typeDialog);
        card.appendChild(mk);
      }
      return;
    }

    card.appendChild(Dom.el('div', { style: 'font-size:14px;font-weight:700;color:#0F172A;' }, ab.reportable_label || ''));
    if (ab.police_or_cis) {
      card.appendChild(Dom.el('div', { style: 'margin-top:8px;padding:9px 12px;border-radius:8px;background:#FBEAE8;color:#7A1710;font-size:13px;' },
        'Contact the police and/or Child Intervention Services immediately. A day home stays closed until the incident has been inspected.'));
    }
    if (ab.contact) {
      card.appendChild(Dom.el('div', { style: 'font-size:12.5px;color:#64748B;margin-top:6px;' },
        'Child Care Connect: ' + (ab.contact.phone || '') + (ab.contact.email ? ' · ' + ab.contact.email : '')));
    }
    var list = Dom.el('div', { style: 'margin-top:12px;display:flex;flex-direction:column;gap:8px;' });
    card.appendChild(list);
    (ab.steps || []).forEach(function (st) {
      var tone = st.state === 'done' && st.not_needed ? ['#F1F5F9', '#475569', 'Not needed — recorded ' + fmtAgencyIso(st.done)]
        : st.state === 'done' ? ['#ECFDF5', '#166534', 'Done ' + fmtAgencyIso(st.done)]
        : st.state === 'overdue' ? ['#FEF2F2', '#B91C1C', 'Overdue — was due ' + fmtAgencyIso(st.due)]
        : ['#FFFBEB', '#92400E', 'Due by ' + fmtAgencyIso(st.due)];
      var row = Dom.el('div', { style: 'display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:10px 12px;border-radius:10px;background:' + tone[0] + ';' });
      var txt = Dom.el('div', { style: 'flex:1 1 240px;min-width:0;' });
      txt.appendChild(Dom.el('div', { style: 'font-weight:700;font-size:13.5px;color:#0F172A;' }, st.label));
      txt.appendChild(Dom.el('div', { style: 'font-size:12.5px;color:' + tone[1] + ';' }, tone[2] + (st.rule && st.state !== 'done' ? ' · ' + st.rule : '')
        + (st.key === 'initial' && st.state === 'done' && st.method ? ' · ' + st.method + (st.reference ? ' (' + st.reference + ')' : '') : '')));
      row.appendChild(txt);
      if (dir && st.state !== 'done') {
        var b = Dom.el('button', { class: 'btn btn-primary btn-sm' }, 'Record…');
        b.addEventListener('click', function () { stepDialog(st); });
        row.appendChild(b);
      }
      list.appendChild(row);
    });

    if (dir) {
      var bar = Dom.el('div', { style: 'display:flex;gap:8px;flex-wrap:wrap;margin-top:14px;' });
      var pdf = Dom.el('button', { class: 'btn btn-secondary' }, '📄 Alberta incident record');
      pdf.addEventListener('click', function () { openAbPdf(inc, pdf); });
      bar.appendChild(pdf);
      if (ab.onsite_notice) {
        var np = Dom.el('button', { class: 'btn btn-secondary', 'data-ab-notice': '1' }, '📌 Notice to families');
        np.addEventListener('click', function () { openAbPdf(inc, np); });
        bar.appendChild(np);
      }
      var hasInv = (ab.steps || []).some(function (x) { return x.key === 'investigation_requested'; });
      if (!hasInv) {
        var inv = Dom.el('button', { class: 'btn btn-ghost' }, 'Ministry asked us to investigate…');
        inv.addEventListener('click', function () {
          stepDialog({ key: 'investigation_requested', label: 'Ministry asked the agency to investigate',
            rule: 'Inspect the home within 2–5 working days; final report within 12 working days of the incident.' });
        });
        bar.appendChild(inv);
      }
      var ty = Dom.el('button', { class: 'btn btn-ghost' }, 'Change type…');
      ty.addEventListener('click', typeDialog);
      bar.appendChild(ty);
      var un = Dom.el('button', { class: 'btn btn-ghost' }, 'Undo a step…');
      un.addEventListener('click', undoDialog);
      bar.appendChild(un);
      card.appendChild(bar);
      card.appendChild(Dom.el('div', { style: 'font-size:11.5px;color:#94A3B8;margin-top:8px;' },
        'The record is KiddieTrac’s own printout of these facts, not the Government of Alberta Incident Report form.'));
    }
  }

  /* ===== NOVA SCOTIA — notable situation / serious incident / suspected abuse (2026-12-05) =====
     Nova Scotia agencies only (the server sends inc.nova_scotia for staff; absent elsewhere). App\Support\NovaScotiaIncidents
     holds the rules (Regulations s.30, 30A, 30B). Directors and admins choose the category and record each step; every
     staff member involved signs the summary report as themselves; the summary report prints one copy per child with
     other children's names kept out. Alberta's card above is untouched. */
  function isNovaScotiaAgency() {
    return !!(window.KT && KT.jurisdiction && KT.jurisdiction.jurisdiction === 'CA-NS');
  }
  function nsCfg() {
    return (window.KT && KT.jurisdiction && KT.jurisdiction.incident) || {};
  }
  async function openNsPdf(inc, btn) {
    var was = btn ? btn.textContent : null;
    if (btn) { btn.disabled = true; btn.textContent = 'Building…'; }
    var inPanel = !!(window.KT && KT.openFile);
    var win = inPanel ? null : window.open('', '_blank');
    try {
      var h = { Authorization: 'Bearer ' + authToken() };
      var ag = sessionStorage.getItem('kt_active_agency_id') || localStorage.getItem('kt_active_agency_id');
      if (ag) { h['X-Active-Agency-Id'] = ag; }
      var r = await fetch(apiHost() + '/director/incidents/' + inc.id + '/ns-summary.pdf', { headers: h });
      if (!r.ok) { throw new Error('HTTP ' + r.status); }
      var b = await r.blob();
      if (inPanel) { KT.openFile(b, { title: 'Summary report', filename: 'summary-report.pdf', label: 'Summary report' }); return; }
      var u = URL.createObjectURL(b);
      if (win) { win.location = u; } else { window.open(u, '_blank'); }
      setTimeout(function () { URL.revokeObjectURL(u); }, 60000);
    } catch (e) {
      if (win) { win.close(); }
      Dom.toast('Could not build the summary report (' + ((e && e.message) || 'error') + ')', 'error');
    } finally {
      if (btn) { btn.disabled = false; btn.textContent = was; }
    }
  }

  function renderNovaScotia(el, inc, role, viewOnly) {
    var ns = inc && inc.nova_scotia;
    if (!el || !ns || !ns.applies) { return; }
    var dir = isDirector(role) && !viewOnly;
    var staff = (isDirector(role) || isEducator(role)) && !viewOnly;
    Dom.clear(el);
    var card = Dom.el('div', { style: 'background:var(--kt-surface);border:1px solid var(--kt-border);border-radius:14px;padding:20px;margin-bottom:16px;' });
    el.appendChild(card);
    card.appendChild(Dom.el('h2', { style: 'font-family:var(--kt-font-display);font-size:16px;margin-bottom:6px;' }, 'Nova Scotia — reporting steps'));

    var IN = 'width:100%;box-sizing:border-box;padding:9px 11px;border:1.5px solid #CBD5E1;border-radius:8px;font:inherit;font-size:14px;background:#fff;';
    var LBL = 'display:block;font-weight:700;font-size:12.5px;color:#334155;margin:12px 0 5px;';
    var cats = ns.categories || nsCfg().categories || {};
    var types = ns.serious_types || nsCfg().serious_types || {};
    var agencies = ns.referral_agencies || nsCfg().referral_agencies || {};

    async function send(payload) {
      var res = await Api.post('/director/incidents/' + inc.id + '/ns', payload);
      inc.nova_scotia = (res && res.data) || inc.nova_scotia;
      Dom.toast('Saved.', 'success');
      renderNovaScotia(el, inc, role, viewOnly);
    }
    function catDialog() {
      var box = Dom.el('div', {});
      box.appendChild(Dom.el('div', { style: 'font-size:13px;color:#64748B;' },
        'A serious incident must be reported to the licensee and the Department within 24 hours, and the summary report placed in the child’s file within 7 days. Suspected abuse by staff or a care provider follows the abuse protocol: report it to child protection at once.'));
      box.appendChild(Dom.el('label', { style: LBL }, 'What kind of incident is this?'));
      var sel = Dom.el('select', { style: IN });
      Object.keys(cats).forEach(function (k) { var o = Dom.el('option', { value: k }, cats[k]); if (k === ns.category) { o.selected = true; } sel.appendChild(o); });
      box.appendChild(sel);
      var tl = Dom.el('label', { style: LBL }, 'Which serious incident?');
      var ts = Dom.el('select', { style: IN });
      ts.appendChild(Dom.el('option', { value: '' }, 'Choose…'));
      Object.keys(types).forEach(function (k) { var o = Dom.el('option', { value: k }, types[k]); if (k === ns.serious_type) { o.selected = true; } ts.appendChild(o); });
      box.appendChild(tl); box.appendChild(ts);
      function sync() { var on = sel.value === 'serious'; tl.style.display = on ? 'block' : 'none'; ts.style.display = on ? 'block' : 'none'; }
      sel.addEventListener('change', sync); sync();
      Shell.Modal.open({ title: 'Kind of incident', body: box, actions: [{ label: 'Cancel' }, { label: 'Save', primary: true, onClick: async function () {
        if (sel.value === 'serious' && !ts.value) { Dom.toast('Choose which kind of serious incident.', 'error'); return false; }
        try { await send({ step: 'category', category: sel.value, serious_type: sel.value === 'serious' ? ts.value : null }); } catch (e) { Dom.toast((e && e.message) || 'Could not save', 'error'); return false; }
      } }] });
    }
    function stepDialog(st) {
      var box = Dom.el('div', {});
      box.appendChild(Dom.el('div', { style: 'font-size:13px;color:#64748B;' }, st.rule || ''));
      box.appendChild(Dom.el('label', { style: LBL }, 'When? (leave empty for now)'));
      var at = Dom.el('input', { type: 'datetime-local', style: IN });
      box.appendChild(at);
      var how = null; var ref = null; var ag = null; var why = null;
      if (st.key === 'department') {
        box.appendChild(Dom.el('label', { style: LBL }, 'How was the Department advised?'));
        how = Dom.el('select', { style: IN });
        [['phone', 'Phone'], ['email', 'Email'], ['online', 'Online'], ['in_person', 'In person'], ['other', 'Other']].forEach(function (o) { how.appendChild(Dom.el('option', { value: o[0] }, o[1])); });
        box.appendChild(how);
        box.appendChild(Dom.el('label', { style: LBL }, 'Reference or the name of who you spoke to (optional)'));
        ref = Dom.el('input', { type: 'text', style: IN, maxlength: '120' });
        box.appendChild(ref);
      }
      if (st.key === 'referral') {
        box.appendChild(Dom.el('label', { style: LBL }, 'Reported to'));
        ag = Dom.el('select', { style: IN });
        Object.keys(agencies).forEach(function (k) { ag.appendChild(Dom.el('option', { value: k }, agencies[k])); });
        box.appendChild(ag);
        box.appendChild(Dom.el('label', { style: LBL }, 'File number or the name of who you spoke to (optional)'));
        ref = Dom.el('input', { type: 'text', style: IN, maxlength: '120' });
        box.appendChild(ref);
      }
      if (st.key === 'parent_declined') {
        box.appendChild(Dom.el('label', { style: LBL }, 'What happened?'));
        why = Dom.el('textarea', { rows: '3', style: IN, placeholder: 'For example: the parent read the report but would not sign it.' });
        box.appendChild(why);
      }
      Shell.Modal.open({ title: st.label, body: box, actions: [{ label: 'Cancel' }, { label: 'Record it', primary: true, onClick: async function () {
        var p = { step: st.key };
        if (at.value) { p.at = at.value; }
        if (how) { p.method = how.value; }
        if (ag) { p.agency = ag.value; }
        if (ref) { p.reference = (ref.value || '').trim() || null; }
        if (why) { if (!why.value.trim()) { Dom.toast('Say what happened.', 'error'); return false; } p.reason = why.value.trim(); }
        try { await send(p); } catch (e) { Dom.toast((e && e.message) || 'Could not save', 'error'); return false; }
      } }] });
    }
    function undoDialog() {
      var done = (ns.steps || []).filter(function (x) { return x.state === 'done' && x.key !== 'parent_signed'; });
      var undoKeys = { parents: 1, licensee: 1, department: 1, referral: 1, protocol_department: 1, staff_signed: 1, summary_filed: 1 };
      done = done.filter(function (x) { return undoKeys[x.key]; });
      var ps = (ns.steps || []).filter(function (x) { return x.key === 'parent_signed' && x.declined; })[0];
      if (ps) { done.push({ key: 'parent_declined', label: 'Parent would not sign' }); }
      if (!done.length) { Dom.toast('Nothing has been recorded yet.', 'error'); return; }
      var box = Dom.el('div', {});
      box.appendChild(Dom.el('label', { style: LBL + 'margin-top:0;' }, 'Which step was recorded by mistake?'));
      var sel = Dom.el('select', { style: IN });
      done.forEach(function (x) { sel.appendChild(Dom.el('option', { value: x.key }, x.label)); });
      box.appendChild(sel);
      box.appendChild(Dom.el('label', { style: LBL }, 'Why?'));
      var why = Dom.el('textarea', { rows: '3', style: IN, placeholder: 'Recorded on the incident.' });
      box.appendChild(why);
      Shell.Modal.open({ title: 'Undo a step', body: box, actions: [{ label: 'Cancel' }, { label: 'Undo it', primary: true, onClick: async function () {
        if (!why.value.trim()) { Dom.toast('Say why it is being undone.', 'error'); return false; }
        try { await send({ step: 'undo', undo: sel.value, reason: why.value.trim() }); } catch (e) { Dom.toast((e && e.message) || 'Could not save', 'error'); return false; }
      } }] });
    }
    async function signNow(btn) {
      var sig = await askForSignature({ title: 'Sign the summary report', subtitle: 'You were involved in this incident and confirm the summary is accurate.', okLabel: 'Sign' });
      if (!sig) { return; }
      btn.disabled = true;
      try {
        var res = await Api.post(apiBase(role) + '/incidents/' + inc.id + '/ns-sign', { signature: sig });
        inc.nova_scotia = (res && res.data) || inc.nova_scotia;
        Dom.toast('Signed.', 'success');
        renderNovaScotia(el, inc, role, viewOnly);
      } catch (e) { btn.disabled = false; Dom.toast((e && e.message) || 'Could not sign', 'error'); }
    }

    card.appendChild(Dom.el('div', { style: 'font-size:14px;font-weight:700;color:#0F172A;' },
      (cats[ns.category] || ns.category) + (ns.serious_label ? ' — ' + ns.serious_label : '')));
    if (!ns.category_recorded) {
      card.appendChild(Dom.el('div', { style: 'font-size:12.5px;color:#64748B;margin-top:4px;' }, 'Not chosen yet — shown as ' + (ns.category === 'serious' ? 'a serious incident because it was filed as one.' : 'a notable situation.')));
    }
    if (ns.category === 'abuse') {
      card.appendChild(Dom.el('div', { style: 'margin-top:8px;padding:9px 12px;border-radius:8px;background:#FBEAE8;color:#7A1710;font-size:13px;' },
        'Report it to child protection now — the Department of Community Services, or Mi’kmaw Family and Children’s Services. Follow the Department’s abuse protocol.'));
    }
    if (ns.confirm) { card.appendChild(Dom.el('div', { style: 'font-size:12px;color:#92400E;background:#FFFBEB;border-radius:8px;padding:8px 10px;margin-top:8px;' }, ns.confirm)); }

    var list = Dom.el('div', { style: 'margin-top:12px;display:flex;flex-direction:column;gap:8px;' });
    card.appendChild(list);
    (ns.steps || []).forEach(function (st) {
      var tone = st.state === 'done' && st.declined ? ['#F1F5F9', '#475569', 'Parent would not sign — recorded ' + fmtAgencyIso(st.done) + (st.declined_reason ? ': ' + st.declined_reason : '')]
        : st.state === 'done' ? ['#ECFDF5', '#166534', 'Done ' + fmtAgencyIso(st.done)]
        : st.state === 'overdue' ? ['#FEF2F2', '#B91C1C', 'Overdue — was due ' + fmtAgencyIso(st.due)]
        : st.due ? ['#FFFBEB', '#92400E', 'Due by ' + fmtAgencyIso(st.due)]
        : st.optional ? ['#F8FAFC', '#475569', 'If the protocol asks for it']
        : ['#FFFBEB', '#92400E', st.immediate ? 'Do this now' : 'Not done yet'];
      var row = Dom.el('div', { style: 'display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:10px 12px;border-radius:10px;background:' + tone[0] + ';' });
      var txt = Dom.el('div', { style: 'flex:1 1 240px;min-width:0;' });
      txt.appendChild(Dom.el('div', { style: 'font-weight:700;font-size:13.5px;color:#0F172A;' }, st.label));
      var extra = '';
      if (st.key === 'department' && st.state === 'done' && st.method) { extra = ' · ' + st.method + (st.reference ? ' (' + st.reference + ')' : ''); }
      if (st.key === 'referral' && st.state === 'done' && st.agency_label) { extra = ' · ' + st.agency_label + (st.reference ? ' (' + st.reference + ')' : ''); }
      txt.appendChild(Dom.el('div', { style: 'font-size:12.5px;color:' + tone[1] + ';' }, tone[2] + (st.rule && st.state !== 'done' ? ' · ' + st.rule : '') + extra));
      row.appendChild(txt);
      if (dir && st.state !== 'done' && st.key !== 'parent_signed') {
        var b = Dom.el('button', { class: 'btn btn-primary btn-sm' }, 'Record…');
        b.addEventListener('click', function () { stepDialog(st); });
        row.appendChild(b);
      }
      if (dir && st.key === 'parent_signed' && st.state !== 'done') {
        var d = Dom.el('button', { class: 'btn btn-ghost btn-sm' }, 'Parent would not sign…');
        d.addEventListener('click', function () { stepDialog({ key: 'parent_declined', label: 'Parent would not sign', rule: 'Note what happened instead of a signature.' }); });
        row.appendChild(d);
      }
      list.appendChild(row);
    });

    var sigs = ns.staff_signatures || [];
    if (ns.category !== 'abuse') {
      card.appendChild(Dom.el('div', { style: 'font-weight:700;font-size:13px;color:#334155;margin-top:14px;' }, 'Signed by the staff involved'));
      card.appendChild(Dom.el('div', { style: 'font-size:12.5px;color:#475569;margin-top:4px;' }, sigs.length
        ? sigs.map(function (x) { return x.name + ' (' + fmtAgencyIso(x.at) + ')'; }).join(' · ')
        : 'Nobody has signed yet.'));
      var me = null;
      try { me = (JSON.parse(sessionStorage.getItem('kt_user') || localStorage.getItem('kt_user') || '{}') || {}).id; } catch (e) {}
      var signed = sigs.some(function (x) { return me && Number(x.user_id) === Number(me); });
      if (staff && !signed) {
        var sb = Dom.el('button', { class: 'btn btn-secondary btn-sm', style: 'margin-top:8px;' }, '✍️ I was involved — sign');
        sb.addEventListener('click', function () { signNow(sb); });
        card.appendChild(sb);
      }
    }

    if (dir) {
      var bar = Dom.el('div', { style: 'display:flex;gap:8px;flex-wrap:wrap;margin-top:14px;' });
      if (ns.category !== 'abuse') {
        var pdf = Dom.el('button', { class: 'btn btn-secondary' }, '📄 Summary report (this child)');
        pdf.addEventListener('click', function () { openNsPdf(inc, pdf); });
        bar.appendChild(pdf);
      }
      var ty = Dom.el('button', { class: 'btn btn-ghost' }, 'Change kind…');
      ty.addEventListener('click', catDialog);
      bar.appendChild(ty);
      var un = Dom.el('button', { class: 'btn btn-ghost' }, 'Undo a step…');
      un.addEventListener('click', undoDialog);
      bar.appendChild(un);
      card.appendChild(bar);
      card.appendChild(Dom.el('div', { style: 'font-size:11.5px;color:#94A3B8;margin-top:8px;' },
        'The summary report is KiddieTrac’s own printout, one per child, with other children’s names left out — not a government form.'));
    }
  }

  /* ===== NOTES (staff-internal audit trail) ===== */
  // Educators + directors/admins can append notes/details; each is stamped with
  // who wrote it and when. Guardians never see this section (the API also strips
  // notes from their payload).
  function renderNotes(el, inc, role, base, viewOnly) {
    Dom.clear(el);
    if (isGuardian(role)) return;

    const notes = Array.isArray(inc.notes) ? inc.notes : [];

    function noteAuthor(n) {
      if (n.author_name) return n.author_name;
      if (n.user) return ((n.user.first_name || '') + ' ' + (n.user.last_name || '')).trim() || 'Staff';
      return 'Staff';
    }
    function noteHtml(n) {
      return '<div class="kt-note-item" style="padding:11px 0;border-bottom:1px solid var(--kt-border);">' +
        '<div style="font-size:12.5px;color:var(--kt-text-muted);">' +
          '<strong style="color:var(--kt-text);">' + esc(noteAuthor(n)) + '</strong>' +
          '<span style="color:var(--kt-text-faint);"> &middot; ' + fmtInstant(n.created_at) + '</span>' +
        '</div>' +
        '<div style="white-space:pre-wrap;line-height:1.55;margin-top:3px;font-size:14px;">' + esc(n.note) + '</div>' +
      '</div>';
    }

    const card = document.createElement('div');
    card.style.cssText = 'background:var(--kt-surface); border:1px solid var(--kt-border); border-radius:14px; padding:20px; margin-bottom:16px;';
    card.innerHTML =
      '<h2 style="font-family:var(--kt-font-display); font-size:16px; margin-bottom:4px;">Notes &amp; details</h2>' +
      '<p style="font-size:12px; color:var(--kt-text-faint); margin:0 0 12px;">Staff-only. Every note records who added it and when.</p>' +
      '<div id="kt-note-list">' +
        (notes.length ? notes.map(noteHtml).join('') : '<div id="kt-note-empty" style="font-size:13px;color:var(--kt-text-muted);padding:4px 0 8px;">No notes yet.</div>') +
      '</div>' +
      (viewOnly ? '' :
      '<div style="margin-top:14px;">' +
        '<textarea id="kt-note-input" rows="3" placeholder="Add a note or extra detail…" style="width:100%; padding:10px; border:1.5px solid var(--kt-border); border-radius:8px; font-family:inherit; box-sizing:border-box; font-size:14px;"></textarea>' +
        // Left-aligned directly under the textarea — was flex-end, which parked it at
        // the far-right edge of a full-width card, easy to miss.
        '<div style="display:flex; justify-content:flex-start; margin-top:8px;">' +
          '<button class="btn btn-primary" id="kt-note-add">Add note</button>' +
        '</div>' +
      '</div>');
    el.appendChild(card);

    const input = card.querySelector('#kt-note-input');
    const addBtnEl = card.querySelector('#kt-note-add');
    const list = card.querySelector('#kt-note-list');
    // Read-only: the notes already written stay readable, the way to add one does not.
    if (!addBtnEl || !input) { return; }

    addBtnEl.addEventListener('click', async function () {
      const text = (input.value || '').trim();
      if (text.length < 1) { input.focus(); return; }
      addBtnEl.disabled = true; addBtnEl.textContent = 'Saving…';
      try {
        const res = await Api.post(base + '/incidents/' + inc.id + '/notes', { note: text });
        const n = (res && res.data) || res;
        const empty = list.querySelector('#kt-note-empty');
        if (empty) empty.remove();
        list.insertAdjacentHTML('beforeend', noteHtml(n));
        input.value = '';
        Dom.toast('Note added', 'success');
      } catch (e) {
        Dom.toast((e && e.message) || 'Could not add note', 'error');
      } finally {
        addBtnEl.disabled = false; addBtnEl.textContent = 'Add note';
      }
    });
  }


  /* The director's review, as a screen rather than a window.prompt.

     This is the moment somebody with authority reads what an educator wrote about
     a child being hurt and decides what happens next. It needs the report in front
     of it, somewhere to record a judgement, and the option to notify the family in
     the same breath — asking a director to review, close the box, find the report
     again and press a second button is how the second button gets forgotten. */

  /* Everything a director does to an incident, in one place.
     Four tabs because these are four different jobs; one long form would be read
     as one job and three-quarters of it skipped. */
  function openManageDialog(inc, base, onDone) {
    var tab = 'status';
    var wrap = Dom.el('div', { style: 'max-width:620px;' });
    var bar  = Dom.el('div', { style: 'display:flex;gap:4px;border-bottom:1px solid #E2E8F0;margin-bottom:16px;' });
    var pane = Dom.el('div', {});
    wrap.appendChild(bar); wrap.appendChild(pane);

    var TABS = [['status','Status'], ['note','Note'], ['contact','Log contact'], ['report','Report']];
    var IN = 'width:100%;box-sizing:border-box;padding:9px 11px;border:1.5px solid #CBD5E1;'
           + 'border-radius:8px;font:inherit;font-size:14px;';
    var LBL = 'display:block;font-weight:700;font-size:12.5px;color:#334155;margin:0 0 5px;';

    function paintBar() {
      Dom.clear(bar);
      TABS.forEach(function (t) {
        var on = tab === t[0];
        var b = Dom.el('button', { type: 'button', style:
          'padding:9px 14px;border:0;background:transparent;cursor:pointer;font-size:13.5px;font-weight:600;'
          + (on ? 'color:#1F6080;border-bottom:2px solid #1F6080;margin-bottom:-1px;' : 'color:#64748B;') }, t[1]);
        b.addEventListener('click', function () { tab = t[0]; paintBar(); paintPane(); });
        bar.appendChild(b);
      });
    }

    function say(msg, good) {
      Dom.toast(msg, good ? 'success' : 'error');
    }

    function paintPane() {
      Dom.clear(pane);

      if (tab === 'status') {
        pane.appendChild(Dom.el('div', { style: 'font-size:13px;color:#64748B;margin-bottom:12px;' },
          'Currently ' + String(inc.status || '').replace(/_/g, ' ') + '.'));
        var lab = Dom.el('label', { style: LBL }, 'Move it to'); pane.appendChild(lab);
        var sel = Dom.el('select', { style: IN + 'background:#fff;' });
        [['draft','Draft'],['submitted','Submitted for review'],['director_reviewed','Reviewed by a director'],
         ['parent_notified','Parent notified'],['acknowledged','Acknowledged by the parent'],['closed','Closed']]
          .forEach(function (o) {
            var op = Dom.el('option', { value: o[0] }, o[1]);
            if (o[0] === inc.status) { op.selected = true; }
            sel.appendChild(op);
          });
        pane.appendChild(sel);
        pane.appendChild(Dom.el('label', { style: LBL + 'margin-top:14px;' }, 'Why is it moving?'));
        var why = Dom.el('textarea', { rows: '3', style: IN,
          placeholder: 'Recorded on the incident so the history explains itself.' });
        pane.appendChild(why);
        var go = Dom.el('button', { class: 'btn btn-primary', style: 'margin-top:14px;' }, 'Change status');
        go.addEventListener('click', async function () {
          if (sel.value === inc.status) { say('It is already at that status.', false); return; }
          go.disabled = true;
          try {
            await Api.patch(base + '/incidents/' + inc.id + '/status', { status: sel.value, reason: why.value || null });
            say('Status changed.', true);
            Shell.Modal.close(); if (onDone) { onDone(); }
          } catch (e) { say((e && e.message) || 'Could not change the status', false); go.disabled = false; }
        });
        pane.appendChild(go);
      }

      if (tab === 'note') {
        pane.appendChild(Dom.el('label', { style: LBL }, 'Note'));
        var nt = Dom.el('textarea', { rows: '5', style: IN, placeholder: 'Staff-only. Records who wrote it and when.' });
        pane.appendChild(nt);
        var addN = Dom.el('button', { class: 'btn btn-primary', style: 'margin-top:12px;' }, 'Add note');
        addN.addEventListener('click', async function () {
          if (!nt.value.trim()) { say('Write something first.', false); return; }
          addN.disabled = true;
          try {
            await Api.post(base + '/incidents/' + inc.id + '/notes', { note: nt.value.trim(), kind: 'note' });
            say('Note added.', true); Shell.Modal.close(); if (onDone) { onDone(); }
          } catch (e) { say((e && e.message) || 'Could not add the note', false); addN.disabled = false; }
        });
        pane.appendChild(addN);
      }

      if (tab === 'contact') {
        pane.appendChild(Dom.el('div', { style: 'font-size:13px;color:#64748B;margin-bottom:12px;' },
          'Record that somebody was spoken to. This is what shows on the report as evidence of contact.'));
        pane.appendChild(Dom.el('label', { style: LBL }, 'Who did you speak to?'));
        var who = Dom.el('select', { style: IN + 'background:#fff;' });
        [['parent','A parent or guardian'],['educator','The educator'],['director','Another director'],['other','Someone else']]
          .forEach(function (o) { who.appendChild(Dom.el('option', { value: o[0] }, o[1])); });
        pane.appendChild(who);
        pane.appendChild(Dom.el('label', { style: LBL + 'margin-top:12px;' }, 'Their name'));
        var nm = Dom.el('input', { type: 'text', style: IN, placeholder: 'e.g. Farjana Jesmin' });
        pane.appendChild(nm);
        pane.appendChild(Dom.el('label', { style: LBL + 'margin-top:12px;' }, 'How?'));
        var how = Dom.el('select', { style: IN + 'background:#fff;' });
        [['in_person','In person'],['phone','By phone'],['email','By email'],['message','By message']]
          .forEach(function (o) { how.appendChild(Dom.el('option', { value: o[0] }, o[1])); });
        pane.appendChild(how);
        pane.appendChild(Dom.el('label', { style: LBL + 'margin-top:12px;' }, 'What was discussed?'));
        var what = Dom.el('textarea', { rows: '4', style: IN, placeholder: 'What was said, and anything agreed.' });
        pane.appendChild(what);
        var logIt = Dom.el('button', { class: 'btn btn-primary', style: 'margin-top:14px;' }, 'Log this contact');
        logIt.addEventListener('click', async function () {
          if (!what.value.trim()) { say('Say what was discussed.', false); return; }
          logIt.disabled = true;
          try {
            await Api.post(base + '/incidents/' + inc.id + '/notes', {
              note: what.value.trim(), kind: 'interaction',
              contact_with: who.value, contact_name: nm.value.trim() || null, contact_method: how.value,
            });
            say('Contact logged.', true); Shell.Modal.close(); if (onDone) { onDone(); }
          } catch (e) { say((e && e.message) || 'Could not log it', false); logIt.disabled = false; }
        });
        pane.appendChild(logIt);
      }

      if (tab === 'report') {
        pane.appendChild(Dom.el('div', { style: 'font-size:13.5px;color:#475569;line-height:1.6;margin-bottom:14px;' },
          'A printable incident report on your own branding — the child, what happened, what was done, '
          + 'every status change and every logged contact, with space for a signature.'));
        var dl = Dom.el('button', { class: 'btn btn-primary' }, '📄 Open the report');
        dl.addEventListener('click', async function () {
          var r = await openReportPdf(inc, null, dl);
          if (r !== true) { say(r, false); }
        });
        pane.appendChild(dl);
      }
    }

    paintBar(); paintPane();
    Shell.Modal.open({
      title: 'Manage incident',
      body: wrap,
      actions: [{ label: 'Done' }],
    });
  }

  /* Close an incident: say what was done, then sign it off.
     The note is collected in the confirmation itself because "what changed since
     this was filed" is the line a reader of the report most wants, and it had
     nowhere to live except the internal note thread. */
  async function openCloseDialog(inc, base) {
    var extra = document.createElement('div');
    extra.innerHTML =
      '<label style="display:block;font-size:12.5px;font-weight:700;color:#334155;margin-bottom:5px;">'
        + 'How this was resolved '
        + '<span style="font-weight:400;color:#94A3B8;">— this appears on the report</span>'
      + '</label>'
      + '<textarea id="kt-close-note" rows="4" placeholder="What was done, and anything that changed since it was filed…" '
        + 'style="width:100%;box-sizing:border-box;padding:9px;border:1.5px solid #CBD5E1;'
        + 'border-radius:8px;font-family:inherit;font-size:13.5px;"></textarea>';
    var ta = extra.querySelector('#kt-close-note');
    if (inc.director_notes) { ta.value = inc.director_notes; }

    var ok = await KT.confirm({
      title: 'Close this incident?',
      description: 'It stays on the child’s record and can still be read, but no further '
        + 'action can be taken on it. Make sure the parent has been notified first.\n\n'
        + 'You will be asked to sign the closure.',
      okLabel: 'Continue to sign',
      extra: extra,
    });
    if (!ok) { return; }

    var note = (ta.value || '').trim();
    /* Signed BEFORE the request: backing out here must leave the incident open,
       not closed-but-unsigned. */
    var sig = await askForSignature({
      title: 'Sign off this incident',
      subtitle: 'You are confirming this has been handled and the file can rest.',
      okLabel: 'Sign & close',
    });
    if (!sig) { Dom.toast('Not closed — the sign-off needs your signature.', 'error'); return; }

    try {
      await Api.post(base + '/incidents/' + inc.id + '/close', {
        signature: sig,
        director_notes: note || null,
      });
      Dom.toast('Incident closed and signed off', 'success');
      await afterAction();
    } catch (e) {
      Dom.toast((e && e.message) || 'Could not close this incident', 'error');
    }
  }

  function openReviewDialog(inc, base) {
    const wrap = document.createElement('div');
    wrap.style.cssText = 'max-width:640px;';

    const esc2 = (t) => String(t == null ? '' : t)
      .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
    const when = inc.occurred_at ? String(inc.occurred_at).replace('T',' ').slice(0,16) : '—';

    wrap.innerHTML =
      '<div style="background:var(--kt-surface-2,#F8FAFC);border:1px solid var(--kt-border,#E2E8F0);' +
        'border-radius:12px;padding:16px;margin-bottom:16px;">' +
        '<div style="font-size:11.5px;font-weight:800;letter-spacing:.6px;text-transform:uppercase;' +
          'color:var(--kt-text-muted,#64748B);margin-bottom:8px;">What you are reviewing</div>' +
        '<div style="font-size:13.5px;line-height:1.6;">' +
          '<b>' + esc2(typeLabel(inc.incident_type)) + '</b> · ' + esc2(inc.severity || '') +
          ' · ' + esc2(when) + (inc.location ? ' · ' + esc2(inc.location) : '') +
        '</div>' +
        '<div style="margin-top:10px;font-size:13.5px;line-height:1.6;white-space:pre-wrap;">' +
          esc2(inc.description || '(no description)') +
        '</div>' +
        (inc.action_taken ? '<div style="margin-top:10px;font-size:13px;color:var(--kt-text-muted,#475569);' +
          'line-height:1.6;white-space:pre-wrap;"><b>Action taken:</b> ' + esc2(inc.action_taken) + '</div>' : '') +
      '</div>' +
      '<div class="form-row" style="margin-bottom:14px;">' +
        '<label style="display:block;font-weight:700;font-size:13px;margin-bottom:5px;">Your review notes</label>' +
        '<textarea id="rv-notes" rows="4" placeholder="What did you check, and what happens next? These notes stay on the record." ' +
          'style="width:100%;box-sizing:border-box;padding:10px 12px;border:1.5px solid var(--kt-border,#CBD5E1);' +
          'border-radius:8px;font:inherit;font-size:14px;"></textarea>' +
      '</div>' +
      '<label style="display:flex;gap:9px;align-items:flex-start;font-size:13.5px;cursor:pointer;">' +
        '<input type="checkbox" id="rv-notify" checked style="width:17px;height:17px;margin-top:2px;flex:0 0 auto;">' +
        '<span>Notify the family now. They receive the report and can acknowledge it. ' +
        '<span style="color:var(--kt-text-muted,#64748B);">Leave this ticked unless you need to speak to them first.</span></span>' +
      '</label>';

    Shell.Modal.open({
      title: 'Review incident',
      body: wrap,
      actions: [
        { label: 'Cancel' },
        {
          label: 'Record review',
          primary: true,
          onClick: async () => {
            const notes = (document.getElementById('rv-notes') || {}).value || '';
            const notify = !!(document.getElementById('rv-notify') || {}).checked;
            try {
              // PATCH: the route is PATCH /director/incidents/{incident}/review; a POST was refused every time.
              await Api.patch(base + '/incidents/' + inc.id + '/review', { director_notes: notes.trim() || null });
              if (notify) {
                await Api.post(base + '/incidents/' + inc.id + '/notify-parent');
              }
              Dom.toast(notify ? 'Reviewed, and the family has been notified.' : 'Review recorded.', 'success');
              (window.KT && KT.Shell && KT.Shell.renderScreen ? KT.Shell.renderScreen() : window.location.reload());
            } catch (e) {
              /* false keeps the dialog open — a refusal must not throw away what
                 they typed, or the notes get written twice and shorter each time. */
              Dom.toast((e && e.message) || 'Could not record the review', 'error');
              return false;
            }
          },
        },
      ],
    });
  }


  /* The family's own words, and a request to meet.
     Separate from the acknowledgment on purpose: a parent should not have to sign
     something to be able to ask a question about it, and the questions keep coming
     after they have signed. */
  function appendParentVoiceCard(el, inc, base) {
    var card = document.createElement('div');
    card.style.cssText = 'background:var(--kt-surface);border:1px solid var(--kt-border);'
      + 'border-radius:14px;padding:24px;margin-top:16px;';
    card.innerHTML =
      '<h2 style="font-family:var(--kt-font-display);font-size:18px;margin-bottom:8px;">Your response</h2>' +
      '<p style="margin-bottom:16px;color:var(--kt-text-muted);line-height:1.6;">' +
        'If you would like to add anything — what your child told you at home, or something ' +
        'that does not match this report — write it here and it goes on the record with your name.' +
      '</p>' +
      '<div class="form-row">' +
        '<label>Your comments</label>' +
        '<textarea id="kt-pv-text" rows="4" placeholder="Anything you would like recorded." ' +
          'style="font-family:inherit;padding:10px;border:1.5px solid var(--kt-border);border-radius:8px;width:100%;box-sizing:border-box;"></textarea>' +
      '</div>' +
      '<label style="display:flex;gap:9px;align-items:flex-start;margin-top:14px;font-size:14px;cursor:pointer;">' +
        '<input type="checkbox" id="kt-pv-meet" style="width:17px;height:17px;margin-top:2px;flex:0 0 auto;">' +
        '<span>I would like to meet to discuss this. ' +
        '<span style="color:var(--kt-text-muted);">Your centre will be told and will contact you.</span></span>' +
      '</label>' +
      '<div class="form-row" id="kt-pv-meetnote" style="margin-top:12px;display:none;">' +
        '<label>When suits you? (optional)</label>' +
        '<input type="text" id="kt-pv-when" placeholder="e.g. any afternoon this week, or at pick-up" ' +
          'style="padding:10px;border:1.5px solid var(--kt-border);border-radius:8px;width:100%;box-sizing:border-box;">' +
      '</div>' +
      '<div style="margin-top:16px;">' +
        '<button class="btn btn-primary btn-block" id="kt-pv-send">Send to my centre</button>' +
      '</div>' +
      '<div id="kt-pv-msg" style="font-size:13px;margin-top:10px;min-height:18px;"></div>';
    el.appendChild(card);

    var meet = card.querySelector('#kt-pv-meet');
    var note = card.querySelector('#kt-pv-meetnote');
    meet.addEventListener('change', function () { note.style.display = meet.checked ? '' : 'none'; });

    var btn = card.querySelector('#kt-pv-send');
    var msg = card.querySelector('#kt-pv-msg');
    btn.addEventListener('click', async function () {
      var text = (card.querySelector('#kt-pv-text').value || '').trim();
      if (!text && !meet.checked) {
        msg.style.color = '#B3261E';
        msg.textContent = 'Write something, or tick the box to ask for a meeting.';
        return;
      }
      btn.disabled = true;
      var was = btn.textContent;
      btn.textContent = 'Sending…';
      try {
        var r = await Api.post(base + '/incidents/' + inc.id + '/feedback', {
          feedback: text || null,
          request_meeting: !!meet.checked,
          meeting_note: (card.querySelector('#kt-pv-when').value || '').trim() || null,
        });
        msg.style.color = '#166534';
        msg.textContent = (r && r.message) || 'Thank you — this is on the record.';
        card.querySelector('#kt-pv-text').value = '';
        meet.checked = false; note.style.display = 'none';
      } catch (e) {
        msg.style.color = '#B3261E';
        msg.textContent = (e && e.message) || 'That could not be sent.';
      } finally {
        btn.disabled = false;
        btn.textContent = was;
      }
    });
  }

  function renderActions(el, inc, role, base, viewOnly) {
    Dom.clear(el);

    /* Read-only: one way back, and one deliberate step into acting. Nothing here
       can change the record, so a director can open a report to check a detail
       without the controls that notify a parent sitting under their thumb. */
    if (viewOnly) {
      const back = document.createElement('button');
      back.className = 'btn btn-secondary';
      back.style.marginRight = '8px';
      back.dataset.ktIconized = '1';
      back.dataset.ktInpage = '1';   // see the note on the twin below
      if (!_modal) back.dataset.ktScreenBack = '1';   // phone Back: report -> incidents (2026-12-02)
      back.textContent = _modal ? 'Done' : '← Back to incidents';
      back.addEventListener('click', function () {
        if (_modal) { Shell.Modal.close(); return; }
        window.location.hash = '#incidents';
      });
      el.appendChild(back);

      /* Reading the report cannot change anything, so it belongs here — this is
         the screen a director lands on from the ⋮ View, and it had no way to reach
         the PDF at all without leaving read-only.
         Built directly rather than via addBtn(): addBtn leaves its button disabled
         after a successful call, which is right for "Close incident" and wrong for
         something you may want to open twice. */
      const pdfBtn = document.createElement('button');
      pdfBtn.className = 'btn btn-secondary';
      pdfBtn.style.marginRight = '8px';
      pdfBtn.dataset.ktIconized = '1';
      pdfBtn.textContent = '📄 View report';
      pdfBtn.addEventListener('click', function () { openReportPdf(inc, role, pdfBtn); });
      el.appendChild(pdfBtn);

      if (isDirector(role) || (isEducator(role) && inc.status === 'draft')) {
        addBtn(el, '✏️ Open to take action', 'btn-primary', function () {
          // In a dialog, step out of read-only in place rather than navigating away.
          if (_modal) { _modal.viewOnly = false; return paintModal(); }
          window.location.hash = '#incident-detail?id=' + inc.id;
        });
      }

      const note = document.createElement('div');
      note.style.cssText = 'margin-top:10px;font-size:12.5px;color:var(--kt-text-muted);';
      note.textContent = 'You are reading this report. Nothing on this screen changes it.';
      el.appendChild(note);
      return;
    }

    // Always offer a way back to the list — previously a director on an already
    // reviewed/notified incident saw only "Close", with no way to leave without
    // acting on it. Built via addBtn so it's byte-for-byte the same .btn.btn-secondary
    // as Close. data-kt-iconized stops kt-icon-buttons.js from converting it into a
    // 38px ⬅️ icon (it matches "back") — which is what made it a different size.
    const back = document.createElement('button');
    back.className = 'btn btn-secondary';
    back.style.marginRight = '8px';
    back.dataset.ktIconized = '1';
    // Moves between views in THIS screen; the shell's capture-phase back listener
    // would otherwise claim the word "back" and cancel the handler below.
    back.dataset.ktInpage = '1';
    if (!_modal) back.dataset.ktScreenBack = '1';   // phone Back: report -> incidents (2026-12-02)
    back.textContent = _modal ? 'Done' : '← Back to incidents';
    back.addEventListener('click', function () {
      if (_modal) { Shell.Modal.close(); return; }
      window.location.hash = '#incidents';
    });
    el.appendChild(back);

    // Staff: email the report to parent / director / agency admin.
    if ((isDirector(role) || isEducator(role)) && inc.status !== 'draft') {
      addBtn(el, '📧 Email report', 'btn-secondary', function () { openEmailReportDialog(inc, base); });
    }

    if (isDirector(role)) {
      if (inc.status === 'submitted') {
        addBtn(el, '🔍 Review incident', 'btn-primary', function () {
          openReviewDialog(inc, base);
        });
      }
      if (inc.status === 'director_reviewed' || inc.status === 'submitted') {
        addBtn(el, 'Notify parent', 'btn-success', async () => {
          if (!await KT.confirm('Send notification to the child\'s parents now?')) return;
          await Api.post(base + '/incidents/' + inc.id + '/notify-parent');
          await afterAction();
        });
      }
      if (inc.status !== 'closed') {
        /* "Close incident", not "Close" — beside a ⋮ menu and a modal, a button
           called Close reads as "close this window" as often as not, and this one
           ends the record. */
        addBtn(el, '🔒 Close incident', 'btn-secondary', async () => {
          await openCloseDialog(inc, base);
        });
      }
    }

    if (isEducator(role) && inc.status === 'draft') {
      addBtn(el, 'Submit for review', 'btn-primary', async () => {
        if (!await KT.confirm({
          title: 'Submit this report to your director?',
          description: 'You will be asked to sign it. Your signature is stored with the record and appears on the printed report.',
        })) { return; }
        /* Signed BEFORE the request: backing out of the pad must leave the draft
           exactly as it was, not submitted-but-unsigned. */
        const sig = await askForSignature({
          title: 'Sign this incident report',
          subtitle: 'You are confirming this is your account of what happened.',
          okLabel: 'Sign & submit',
        });
        if (!sig) { Dom.toast('Not submitted — the report needs your signature.', 'error'); return; }
        await Api.post(base + '/incidents/' + inc.id + '/submit', { signature: sig });
        Dom.toast('Submitted for review', 'success');
        await afterAction();
      });
    }

    /* Already acknowledged? The signing is done, but the conversation may not be —
       the response card stays available. */
    if (isGuardian(role) && inc.status !== 'parent_notified' && inc.status !== 'draft') {
      appendParentVoiceCard(el, inc, base);
    }

    if (isGuardian(role) && inc.status === 'parent_notified') {
      const card = document.createElement('div');
      card.style.cssText = 'background:var(--kt-surface); border:2px solid var(--kt-blue); border-radius:14px; padding:24px;';
      card.innerHTML =
        '<h2 style="font-family:var(--kt-font-display); font-size:18px; margin-bottom:8px;">Acknowledgment</h2>' +
        '<p style="margin-bottom:16px; color:var(--kt-text-muted); line-height:1.6;">' +
          'Please confirm you have read and understood this incident report. ' +
          'Typing your name below acts as your electronic signature.' +
        '</p>' +
        '<div class="form-row">' +
          '<label>Type your full name to acknowledge</label>' +
          '<input type="text" id="kt-ack-name" placeholder="e.g. Jane Doe" autocomplete="off" style="padding:10px; border:1.5px solid var(--kt-border); border-radius:8px; width:100%;">' +
        '</div>' +
        '<div class="form-row" style="margin-top:12px;">' +
          '<label>Sign here</label>' +
          '<div id="kt-ack-sig"></div>' +
          '<button type="button" id="kt-ack-sig-clear" style="margin-top:6px;font-size:11px;padding:3px 8px;border:1px solid var(--kt-border);background:#fff;border-radius:6px;cursor:pointer;">Clear</button>' +
          '<div style="font-size:11px;color:var(--kt-text-faint);margin-top:4px;">Draw your signature with your mouse or finger. Dated <span id="kt-ack-date"></span>.</div>' +
        '</div>' +
        '<div class="form-row" style="margin-top:12px;">' +
          '<label>Optional comment for the centre</label>' +
          '<textarea id="kt-ack-comment" rows="3" placeholder="(optional)" style="font-family:inherit; padding:10px; border:1.5px solid var(--kt-border); border-radius:8px; width:100%;"></textarea>' +
        '</div>' +
        '<div style="margin-top:16px;">' +
          '<button class="btn btn-primary btn-block" id="kt-ack-submit">Acknowledge</button>' +
        '</div>' +
        '<p style="font-size:11px; color:var(--kt-text-faint); margin-top:12px;">' +
          'For our records, your IP address, browser, and timestamp will be saved with this acknowledgment.' +
        '</p>';
      el.appendChild(card);

      appendParentVoiceCard(el, inc, base);

      // Signature pad (draw with mouse/finger, or the parent's saved signature). The PNG is
      // sent alongside the typed name so the acknowledgment has a real signature + date.
      // The shared pad (kt-signature-pad.js) since 2026-11-06: one pad, saved signatures included.
      card._sig = KT.signaturePadInline(card.querySelector('#kt-ack-sig'), { height: 140, context: 'incident_ack:' + inc.id });
      card.querySelector('#kt-ack-sig-clear').addEventListener('click', function () { card._sig.clear(); });
      var _dt = card.querySelector('#kt-ack-date'); if (_dt) _dt.textContent = new Date().toLocaleDateString();

      card.querySelector('#kt-ack-submit').addEventListener('click', async function () {
        const name = card.querySelector('#kt-ack-name').value.trim();
        const comment = card.querySelector('#kt-ack-comment').value.trim();
        if (name.length < 2) {
          Dom.toast('Please type your full name', 'error');
          return;
        }
        var sig = null;
        try { if (card._sig && !card._sig.isEmpty()) sig = card._sig.toDataURL(); } catch (e) {}
        if (!sig) { Dom.toast('Please draw your signature above', 'error'); return; }
        const btn = card.querySelector('#kt-ack-submit');
        btn.disabled = true; btn.textContent = 'Saving...';
        try {
          await Api.post(base + '/incidents/' + inc.id + '/acknowledge', {
            signed_name: name, comment: comment || null, signature_data: sig,
          });
          Dom.toast('Acknowledged. Thank you.', 'success');
          setTimeout(() => (window.KT && KT.Shell && KT.Shell.renderScreen ? KT.Shell.renderScreen() : window.location.reload()), 800);
        } catch (e) {
          Dom.toast((e && e.message) || 'Could not save', 'error');
          btn.disabled = false; btn.textContent = 'Acknowledge';
        }
      });
    }
  }

  function addBtn(el, label, cls, onClick) {
    const b = document.createElement('button');
    b.className = 'btn ' + cls;
    b.style.marginRight = '8px';
    b.textContent = label;
    b.addEventListener('click', async function () {
      b.disabled = true;
      try { await onClick(); }
      catch (e) {
        Dom.toast((e && e.message) || 'Action failed', 'error');
        b.disabled = false;
      }
    });
    el.appendChild(b);
  }

  /* ===== NEW (educator) ===== */
  async function renderIncidentNew(main, ctx) {
    Dom.clear(main);
    const role = ctx && ctx.role;
    const base = apiBase(role);

    /* The child dropdown.

       This asked /provider/bootstrap for rooms and flattened room.children — a key
       that endpoint does not return — and then fell back to /parent/children, which
       lists the children YOU are a guardian of. For an educator that is nobody, so
       the dropdown was empty and an incident could not be filed against any child.

       /provider/children is the educator's own roster and was never being called.
       Ordered by who is asking, each step only used if the one before found nobody. */
    let children = [];
    const pushAll = function (list) {
      (Array.isArray(list) ? list : []).forEach(function (c) {
        if (c && c.id && !children.some(function (x) { return x.id === c.id; })) { children.push(c); }
      });
    };

    // 1. an educator's / provider's own roster
    try {
      const r = await Api.get('/provider/children');
      pushAll(r && (r.children || r.data));
    } catch (e) {}

    // 2. rooms, for the shapes that do carry their children
    if (children.length === 0) {
      try {
        const r = await Api.get('/provider/bootstrap');
        if (r && r.rooms) {
          r.rooms.forEach(function (room) { pushAll(room && room.children); });
        }
      } catch (e) {}
    }

    // 3. a director or admin sees the whole centre through enrolments
    if (children.length === 0) {
      try {
        const r = await Api.get('/director/enrollments');
        pushAll((r && r.enrollments || []).filter(function (e) {
          return e.status === 'enrolled' || e.status === 'active';
        }).map(function (e) {
          return { id: e.child_id, first_name: e.first_name, last_name: e.last_name };
        }));
      } catch (e) {}
    }

    // 4. a guardian filing about their own child
    if (children.length === 0) {
      try {
        const r = await Api.get('/parent/children');
        pushAll(r && (r.children || r.data || r));
      } catch (e) {}
    }

    const wrap = document.createElement('div');
    wrap.className = 'kt-inc-form';
    main.appendChild(wrap);
    // Phone/APK: single-column form, tighter padding, 16px controls (no iOS zoom),
    // and a stacked header — the 2-column grid was unusable on a narrow screen.
    if (!document.getElementById('kt-inc-form-css')) {
      var _fs = document.createElement('style'); _fs.id = 'kt-inc-form-css';
      _fs.textContent = '@media(max-width:700px){#appMain .kt-inc-form .page-header-v17{flex-direction:column;align-items:flex-start;gap:8px;}#appMain .kt-inc-form .page-header-v17 h1{font-size:20px;line-height:1.25;}#appMain .kt-inc-form form{padding:16px !important;max-width:100% !important;}#appMain .kt-inc-form .form-grid{grid-template-columns:1fr !important;gap:12px !important;}#appMain .kt-inc-form label{display:block;font-size:13px;font-weight:700;color:#334155;margin-bottom:4px;}#appMain .kt-inc-form input,#appMain .kt-inc-form select,#appMain .kt-inc-form textarea{font-size:16px !important;}}';
      document.head.appendChild(_fs);
    }

    wrap.insertAdjacentHTML('beforeend',
      '<div class="page-header-v17">' +
        '<div>' +
          '<div class="crumbs">' +
            '<a href="#incidents" style="color:var(--kt-text-muted);">Incidents</a>' +
            '<span class="sep">&gt;</span>' +
            '<span style="color:var(--kt-text-muted);">New report</span>' +
          '</div>' +
          '<h1>New incident report</h1>' +
          '<div class="sub">Record what happened. You can save as draft and submit later.</div>' +
        '</div>' +
      '</div>' +

      '<form id="kt-new-incident-form" style="background:var(--kt-surface); border:1px solid var(--kt-border); border-radius:14px; padding:24px; max-width:760px;">' +
        '<div class="form-grid" style="display:grid; grid-template-columns:1fr 1fr; gap:14px;">' +
          '<div class="form-row">' +
            '<label>Child *</label>' +
            '<select name="child_id" required style="padding:10px; border:1.5px solid var(--kt-border); border-radius:8px; width:100%;">' +
              '<option value="">- select -</option>' +
              children.map(function (c) {
                return '<option value="' + c.id + '">' + esc(((c.first_name || '') + ' ' + (c.last_name || '')).trim()) + '</option>';
              }).join('') +
            '</select>' +
          '</div>' +
          '<div class="form-row">' +
            '<label>When did it happen? *</label>' +
            '<input type="datetime-local" name="occurred_at" required style="padding:10px; border:1.5px solid var(--kt-border); border-radius:8px; width:100%;">' +
          '</div>' +
          '<div class="form-row">' +
            '<label>Type *</label>' +
            '<select name="incident_type" required style="padding:10px; border:1.5px solid var(--kt-border); border-radius:8px; width:100%;">' +
              '<option value="general">General</option>' +
              '<option value="injury">Injury</option>' +
              '<option value="illness">Illness</option>' +
              '<option value="behavioural">Behavioural</option>' +
              '<option value="medication_error">Medication error</option>' +
              '<option value="serious_occurrence">' + esc(jurSerious().label) + '</option>' +
              '<option value="other">Other</option>' +
            '</select>' +
          '</div>' +
          '<div class="form-row">' +
            '<label>Severity</label>' +
            '<select name="severity" style="padding:10px; border:1.5px solid var(--kt-border); border-radius:8px; width:100%;">' +
              '<option value="low">Low</option>' +
              '<option value="medium">Medium</option>' +
              '<option value="high">High</option>' +
            '</select>' +
          '</div>' +
          (isAlbertaAgency() ?
          '<div class="form-row" style="grid-column:1/-1;">' +
            '<label>Alberta reportable incident?</label>' +
            '<select name="ab_reportable_type" style="padding:10px; border:1.5px solid var(--kt-border); border-radius:8px; width:100%;">' +
              '<option value="">No — not on Alberta\'s reportable list</option>' +
              Object.keys(abTypes()).map(function (k) { return '<option value="' + esc(k) + '">' + esc(abTypes()[k]) + '</option>'; }).join('') +
            '</select>' +
            '<div style="font-size:12px;color:var(--kt-text-muted);margin-top:4px;">A reportable incident goes to your director at once — the agency must tell Child Care Connect immediately.</div>' +
          '</div>' : '') +
          (isNovaScotiaAgency() ?
          '<div class="form-row" style="grid-column:1/-1;">' +
            '<label>Kind of incident (Nova Scotia)</label>' +
            '<select name="ns_category" id="kt-ns-cat" style="padding:10px; border:1.5px solid var(--kt-border); border-radius:8px; width:100%;">' +
              Object.keys(nsCfg().categories || {}).map(function (k) { return '<option value="' + esc(k) + '">' + esc(nsCfg().categories[k]) + '</option>'; }).join('') +
            '</select>' +
            '<select name="ns_serious_type" id="kt-ns-type" style="display:none; margin-top:8px; padding:10px; border:1.5px solid var(--kt-border); border-radius:8px; width:100%;">' +
              '<option value="">Which serious incident?</option>' +
              Object.keys(nsCfg().serious_types || {}).map(function (k) { return '<option value="' + esc(k) + '">' + esc(nsCfg().serious_types[k]) + '</option>'; }).join('') +
            '</select>' +
            '<div style="font-size:12px;color:var(--kt-text-muted);margin-top:4px;">A serious incident goes to your director at once — the licensee and the Department must be told within 24 hours. Suspected abuse: report to child protection now.</div>' +
          '</div>' : '') +
          '<div class="form-row" style="grid-column:1/-1;">' +
            '<label>Location</label>' +
            '<input type="text" name="location" placeholder="e.g. Acorn Room, outdoor playground" style="padding:10px; border:1.5px solid var(--kt-border); border-radius:8px; width:100%;">' +
          '</div>' +
          '<div class="form-row" style="grid-column:1/-1;">' +
            '<label>What happened? *</label>' +
            '<textarea name="description" required rows="5" placeholder="Describe the incident factually." style="padding:10px; border:1.5px solid var(--kt-border); border-radius:8px; font-family:inherit; width:100%;"></textarea>' +
          '</div>' +
          '<div class="form-row" style="grid-column:1/-1;">' +
            '<label>Action taken</label>' +
            '<textarea name="action_taken" rows="3" style="padding:10px; border:1.5px solid var(--kt-border); border-radius:8px; font-family:inherit; width:100%;"></textarea>' +
          '</div>' +
          '<div class="form-row" style="grid-column:1/-1;">' +
            '<label>Follow-up required</label>' +
            '<textarea name="follow_up_required" rows="2" style="padding:10px; border:1.5px solid var(--kt-border); border-radius:8px; font-family:inherit; width:100%;"></textarea>' +
          '</div>' +
        '</div>' +
        '<div class="kt-inc-actions" style="display:flex;gap:8px;margin-top:22px;flex-wrap:wrap;">' +
          '<button type="submit" class="btn btn-primary" data-submit="true" style="padding:10px 18px;font-size:14px;font-weight:700;border-radius:10px;flex:0 0 auto;">Save &amp; submit</button>' +
          '<button type="button" class="btn btn-secondary" data-submit="false" style="padding:10px 18px;font-size:14px;font-weight:700;border-radius:10px;flex:0 0 auto;">Save as draft</button>' +
          '<button type="button" class="btn btn-ghost" id="kt-cancel" style="padding:10px 16px;font-size:14px;font-weight:700;border-radius:10px;flex:0 0 auto;">Cancel</button>' +
        '</div>' +
      '</form>'
    );

    wrap.querySelector('#kt-cancel').addEventListener('click', function () {
      window.location.hash = '#incidents';
    });

    const form = wrap.querySelector('#kt-new-incident-form');
    /* Nova Scotia: the serious-incident kind shows only when "Serious incident" is chosen (2026-12-05). */
    (function () {
      var c = form && form.querySelector('#kt-ns-cat'); var t = form && form.querySelector('#kt-ns-type');
      if (!c || !t) return;
      var sync = function () { var on = c.value === 'serious'; t.style.display = on ? 'block' : 'none'; t.required = on; if (!on) t.value = ''; };
      c.addEventListener('change', sync); sync();
    })();
    /* PREFILL from the link (2026-10-13): a headcount that finds a child unaccounted for links
       here with child_id, type=serious_occurrence, when, where and what the count showed. */
    try {
      const pf = (ctx && ctx.params) || {};
      const setIf = function (name, v) { const el = form.querySelector('[name="' + name + '"]'); if (!el || v == null || v === '') return;
        if (el.tagName === 'SELECT' && !Array.prototype.some.call(el.options, function (o) { return o.value === String(v); })) return; el.value = String(v); };
      setIf('child_id', pf.child_id); setIf('incident_type', pf.type); setIf('severity', pf.severity);
      if (/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(pf.occurred_at || '')) setIf('occurred_at', pf.occurred_at);
      setIf('location', pf.location); setIf('description', pf.description);
    } catch (_) {}
    let pendingSubmit = false;

    wrap.querySelectorAll('[data-submit]').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        pendingSubmit = btn.getAttribute('data-submit') === 'true';
        form.requestSubmit();
      });
    });

    form.addEventListener('submit', async function (e) {
      e.preventDefault();
      const fd = new FormData(form);
      const data = {};
      fd.forEach(function (v, k) { if (v !== '') data[k] = v; });

      /* Sign FIRST, create second. Cancelling the pad then writes nothing at all
         rather than leaving an orphan draft, and the form is still filled in
         behind so they can sign, or switch to Save as draft. A draft is never
         signed — it is still being written. */
      let signature = null;
      if (pendingSubmit) {
        signature = await askForSignature({
          title: 'Sign this incident report',
          subtitle: 'You are confirming this is your account of what happened.',
          okLabel: 'Sign & submit',
        });
        if (!signature) {
          Dom.toast('Not submitted — the report needs your signature. You can still save it as a draft.', 'error');
          return;
        }
      }

      try {
        const res = await Api.post(base + '/incidents', data);
        const inc = (res && res.data) || res;
        if (pendingSubmit) {
          await Api.post(base + '/incidents/' + inc.id + '/submit', { signature: signature });
          Dom.toast('Submitted for review', 'success');
        } else {
          Dom.toast('Saved as draft', 'success');
        }
        setTimeout(function () { window.location.hash = '#incident-detail?id=' + inc.id; }, 600);
      } catch (e2) {
        Dom.toast((e2 && e2.message) || 'Could not save', 'error');
      }
    });
  }

  /* ===== Register ===== */
  window.KT = window.KT || {};
  window.KT.openIncidentDialog    = openIncidentDialog;
  window.KT.renderIncidentsList   = renderIncidentsList;
  window.KT.renderIncidentDetail  = renderIncidentDetail;
  window.KT.renderIncidentNew     = renderIncidentNew;

  if (Shell && Shell.registerScreen) {
    ['agency_admin', 'centre_director', 'educator', 'guardian'].forEach(function (r) {
      Shell.registerScreen(r + ':incidents',       renderIncidentsList);
      Shell.registerScreen(r + ':incident-detail', renderIncidentDetail);
    });
    ['educator', 'centre_director', 'agency_admin'].forEach(function (r) {
      Shell.registerScreen(r + ':incident-new',    renderIncidentNew);
    });
  }
})(window);
