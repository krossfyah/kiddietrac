/* ═══════════════════════════════════════════════════════════════════
   KiddieTrac — Privacy breaches (2026-11-06; PLATFORM ONLY since 2026-11-29).

   Anthony 2026-11-06: "add a breach section in the portal to record these
   types of events - fully wire this up". 2026-11-29: "move the privacy
   breaches section to platform and only super admins have access to this
   section".

   PIPEDA s. 10.3: every breach of security safeguards involving personal
   information is recorded and the record kept 24 months, reported or not.
   s. 10.1: a real risk of significant harm (RROSH) means reporting to the
   Privacy Commissioner and notifying each person as soon as feasible.

   Two screens:
     #platform-privacy-breaches  (platform_admin) THE REGISTER for every
       agency: list with an Agency column + filter, one record per breach,
       its timeline, export, and who on the platform is alerted.
       API: /platform/privacy-breaches* (PrivacyBreachController, platform
       admins only).
     #privacy-breaches  (agency_admin, centre_director) REPORT ONLY: a form
       that sends the breach to KiddieTrac's privacy team and shows back the
       reference. They never see the register or any record, their own
       report included. API: /compliance/privacy-breaches/report.
       A platform admin opening it (old bell/email links) goes to the register.
   Nothing is ever deleted.
   ═══════════════════════════════════════════════════════════════════ */
(function (window) {
  'use strict';
  var KT = window.KT || {};
  var Shell = KT.Shell, Api = KT.Api;
  if (!Shell || !Api) return;

  var BASE = '/platform/privacy-breaches';
  var REPORT = '/compliance/privacy-breaches/report';
  var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  var STATUS = { open: ['Open', '#BE4038', '#FBE9E6'], assessing: ['Assessing', '#AE7015', '#FBF1DC'], reported: ['Reported', '#2C7BA0', '#E3F1F8'], closed: ['Closed', '#1E8E60', '#E7F4EC'] };

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
    });
  }
  // YYYY-MM-DD from its parts - never new Date(date), which shifts a day west of UTC.
  function day(ymd) {
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(ymd || ''));
    return m ? MONTHS[+m[2] - 1] + ' ' + (+m[3]) + ', ' + m[1] : '—';
  }
  function pill(status) {
    var s = STATUS[status] || [status, '#475569', '#F1F5F9'];
    return '<span style="font:700 11px/1 system-ui,sans-serif;padding:4px 9px;border-radius:100px;background:' + s[2] + ';color:' + s[1] + ';white-space:nowrap;">' + esc(s[0]) + '</span>';
  }
  function rroshText(b) {
    if (b.rrosh === 'yes') return '<b style="color:#BE4038;">Yes</b>';
    if (b.rrosh === 'no') return 'No';
    return '<span style="color:#AE7015;">Not decided</span>';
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
  function text(name, v, max) { return '<input name="' + name + '" value="' + esc(v) + '" maxlength="' + (max || 200) + '" style="' + INPUT + '">'; }
  function date(name, v, maxDay) { return '<input type="date" name="' + name + '" value="' + esc(v ? String(v).slice(0, 10) : '') + '"' + (maxDay ? ' max="' + esc(maxDay) + '"' : '') + ' style="' + INPUT + '">'; }
  function num(name, v) { return '<input type="number" min="0" name="' + name + '" value="' + esc(v == null ? '' : v) + '" style="' + INPUT + '">'; }
  // Inline min-height on every textarea: kt-polish-v22 shrinks textareas that do not say their own height.
  function area(name, v, rows) { return '<textarea name="' + name + '" rows="' + (rows || 3) + '" style="' + AREA + 'min-height:' + (22 * (rows || 3) + 14) + 'px;">' + esc(v) + '</textarea>'; }
  function select(name, v, opts) {
    return '<select name="' + name + '" style="' + INPUT + '">' + opts.map(function (o) {
      return '<option value="' + esc(o[0]) + '"' + (String(v == null ? '' : v) === o[0] ? ' selected' : '') + '>' + esc(o[1]) + '</option>';
    }).join('') + '</select>';
  }
  function section(title, intro, inner) {
    return '<div style="margin:0 0 16px;"><div style="font-size:13.5px;font-weight:700;color:#0F2540;margin:0 0 2px;">' + esc(title) + '</div>'
      + (intro ? '<div style="font-size:12px;color:#64748B;margin:0 0 8px;">' + intro + '</div>' : '')
      + '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px 14px;">' + inner + '</div></div>';
  }
  function checks(infoTypes, chosen) {
    chosen = chosen || [];
    return '<div style="grid-column:1/-1;display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:6px 14px;" data-kt-nofb>'
      + Object.keys(infoTypes || {}).map(function (k) {
        return '<label style="display:flex;align-items:center;gap:6px;font-size:12.5px;color:#334155;"><input type="checkbox" name="info_types" value="' + esc(k) + '"'
          + (chosen.indexOf(k) >= 0 ? ' checked' : '') + ' style="flex:0 0 auto;width:15px;height:15px;margin:0;">' + esc(infoTypes[k]) + '</label>';
      }).join('') + '</div>';
  }

  function collect(root) {
    var out = { info_types: [] };
    root.querySelectorAll('input[name],select[name],textarea[name]').forEach(function (el) {
      if (el.name === 'info_types') { if (el.checked) out.info_types.push(el.value); return; }
      var v = el.value;
      if (el.type === 'number') v = v === '' ? null : parseInt(v, 10);
      else if (el.name === 'centre_id' || el.name === 'agency_id') v = v === '' ? null : parseInt(v, 10);
      else if (v === '' && el.name !== 'title' && el.name !== 'description' && el.name !== 'discovered_on') v = null;
      out[el.name] = v;
    });
    return out;
  }

  /* ══ AGENCY SIDE: REPORT A PRIVACY BREACH ══════════════════════════════════════════════════════════ */

  var HERO_REPORT = '<div class="kt-page-hero"><h2>🔓 Report a privacy breach</h2><p>Personal information lost, seen or sent where it should not have been? '
    + 'Tell KiddieTrac\'s privacy team the same day, even if it looks minor. They record it, decide with you whether it must be reported, and follow it up.</p></div>';

  function reportFormHtml(ctx) {
    var centres = [['', 'Whole agency / not one centre']].concat((ctx.centres || []).map(function (c) { return [String(c.id), c.name]; }));
    return section('What happened', '', ''
        + field('Title', text('title', '', 200), true, 'a short name, no one\'s name in it')
        + field('Discovered on', date('discovered_on', ctx.today, ctx.today))
        + field('Happened on', date('occurred_on', '', ctx.today), false, 'if you know')
        + field('Centre', select('centre_id', '', centres))
        + field('What happened', area('description', '', 4), true))
      + section('Information and people involved', 'Counts only. Keep the names of children and families out of this report.', ''
        + checks(ctx.info_types, [])
        + field('People affected', num('individuals_affected', null))
        + field('Children affected', num('children_affected', null))
        + field('Who received it or could see it', area('recipients', '', 2), true))
      + section('What has been done so far', 'For example: recalled the email, asked the people who got it to delete it, changed a password.', ''
        + field('Steps taken', area('containment', '', 3), true));
  }

  /* The signed-in account's OWN platform role (not while impersonating or previewing a role with View as - then they
     see what that agency person sees). Super admins run agency screens as agency_admin, so this one sends them on. */
  function ownPlatform() {
    try {
      if (sessionStorage.getItem('kt_impersonating') || sessionStorage.getItem('kt_view_as')) return false;
      var u = JSON.parse(sessionStorage.getItem('kt_user') || localStorage.getItem('kt_user') || '{}');
      return !!(u && Array.isArray(u.roles) && u.roles.indexOf('platform_admin') !== -1);
    } catch (e) { return false; }
  }

  async function renderReport(main) {
    if (ownPlatform()) { toPlatform(); return; }
    main.setAttribute('data-kt-pretty', '1');
    main.innerHTML = '<div class="kt-section" data-pb-root>' + HERO_REPORT + '<p style="color:#64748B;font-size:13px;">Loading…</p></div>';
    var ctx;
    try { ctx = await Api.get(REPORT); }
    catch (e) {
      main.innerHTML = '<div class="kt-section" data-pb-root>' + HERO_REPORT
        + '<div style="background:#FEF3C7;border:1px solid #FDE68A;color:#92400E;border-radius:12px;padding:14px 16px;font-size:13px;">'
        + esc((e && e.message) || 'Only agency admins and centre directors can report a privacy breach.') + '</div></div>';
      return;
    }
    paintForm(main, ctx);
  }

  function paintForm(main, ctx) {
    main.innerHTML = '<div class="kt-section" data-pb-root>' + HERO_REPORT
      + '<div class="kt-card" style="padding:16px 18px;">'
      + '<form data-pb-report data-kt-nopack data-kt-nogrid onsubmit="return false">' + reportFormHtml(ctx) + '</form>'
      + '<div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;border-top:1px solid #EEF2F6;padding-top:12px;">'
      + '<button type="button" data-pb-send style="' + PRIMARY + '" data-kttip="Sends this report to KiddieTrac\'s privacy team">Send report</button>'
      + '<span style="font-size:12px;color:#64748B;">Once sent, the report goes to KiddieTrac\'s privacy team only. You get a reference number; the report itself is not shown here again.</span>'
      + '</div></div></div>';
    var btn = main.querySelector('[data-pb-send]');
    btn.onclick = function () {
      var data = collect(main.querySelector('[data-pb-report]'));
      if (!data.title || !data.description || !data.discovered_on) {
        toast('⚠️', 'A few things are needed', 'Title, Discovered on and What happened.', '#DC2626');
        return;
      }
      btn.disabled = true;
      var was = btn.textContent;
      btn.textContent = 'Sending…';
      Api.post(REPORT, data).then(function (r) {
        paintSent(main, ctx, r && r.ref);
      }).catch(function (e) {
        toast('⚠️', 'Could not send the report', e && e.message, '#DC2626');
        btn.disabled = false;
        btn.textContent = was;
      });
    };
  }

  function paintSent(main, ctx, ref) {
    main.innerHTML = '<div class="kt-section" data-pb-root>' + HERO_REPORT
      + '<div class="kt-card" style="padding:22px 22px;">'
      + '<div style="font-size:16px;font-weight:800;color:#1E8E60;margin:0 0 6px;">✅ Report sent</div>'
      + '<div style="font-size:13px;color:#334155;margin:0 0 4px;">Your reference number:</div>'
      + '<div data-pb-ref style="font:700 20px/1.2 ui-monospace,monospace;color:#0F2540;margin:0 0 12px;">' + esc(ref || '—') + '</div>'
      + '<div style="font-size:13px;color:#475569;margin:0 0 16px;">KiddieTrac\'s privacy team has your report and will contact you if they need more. Keep this reference number; you will not be able to open the report here.</div>'
      + '<button type="button" data-pb-again style="' + BTN + '">Report another breach</button>'
      + '</div></div>';
    main.querySelector('[data-pb-again]').onclick = function () { paintForm(main, ctx); };
  }

  /* ══ PLATFORM SIDE: THE REGISTER ═══════════════════════════════════════════════════════════════════ */

  var LEVELS = [['', 'Choose…'], ['low', 'Low'], ['medium', 'Medium'], ['high', 'High']];

  function formHtml(b, ctx, centres, isNew) {
    b = b || {};
    var cs = [['', 'Whole agency / not one centre']].concat((centres || []).map(function (c) { return [String(c.id), c.name]; }));
    var agencyPick = isNew
      ? field('Agency', select('agency_id', ctx.agencyId ? String(ctx.agencyId) : '', [['', 'Choose the agency…']].concat((ctx.agencies || []).map(function (a) { return [String(a.id), a.name]; }))), true)
      : '';
    return section('What happened', '', ''
        + agencyPick
        + field('Title', text('title', b.title, 200), true, 'a short name, no one\'s name in it')
        + field('Discovered on', date('discovered_on', b.discovered_on || ctx.today))
        + field('Happened on', date('occurred_on', b.occurred_on))
        + field('Happened until', date('occurred_to', b.occurred_to), false, 'if it ran over days')
        + field('Centre', '<span data-pb-centres>' + select('centre_id', b.centre_id == null ? '' : String(b.centre_id), cs) + '</span>')
        + field('Status', select('status', b.status || 'open', [['open', 'Open'], ['assessing', 'Assessing'], ['reported', 'Reported'], ['closed', 'Closed']]))
        + field('Confirmed as a breach on', date('determined_on', b.determined_on), false, 'starts the 24 months')
        + field('What happened', area('description', b.description, 4), true)
        + field('Cause', area('cause', b.cause, 2), true))
      + section('Information and people involved', 'Counts only here. Keep names of children and families out of this record.', ''
        + checks(ctx.info_types, b.info_types)
        + field('Detail about the information', area('info_detail', b.info_detail, 2), true)
        + field('People affected', num('individuals_affected', b.individuals_affected))
        + field('Children affected', num('children_affected', b.children_affected))
        + field('Who received it or could see it', area('recipients', b.recipients, 2), true))
      + section('Containment', 'What was done to stop it and reduce harm (recall, ask recipients to delete, change passwords, fix the cause).', ''
        + field('Steps taken', area('containment', b.containment, 3), true)
        + field('Contained on', date('contained_on', b.contained_on)))
      + section('Real risk of significant harm', 'Weigh how sensitive the information is and how likely it is to be misused. '
          + 'Significant harm includes humiliation, damage to reputation or relationships, financial loss, identity theft and loss of opportunity. '
          + 'If the answer is yes, report to the Privacy Commissioner and notify the people affected as soon as feasible.', ''
        + field('Sensitivity', select('sensitivity', b.sensitivity, LEVELS))
        + field('Likelihood of misuse', select('misuse_likelihood', b.misuse_likelihood, LEVELS))
        + field('Real risk of significant harm?', select('rrosh', b.rrosh || 'undetermined', [['undetermined', 'Not decided yet'], ['yes', 'Yes'], ['no', 'No']]))
        + field('Reasoning', area('rrosh_reasoning', b.rrosh_reasoning, 3), true, 'why you decided this'))
      + section('Reporting and notification', 'Report through the Commissioner\'s online breach form (priv.gc.ca). Record the dates here.', ''
        + field('Reported to the Commissioner on', date('opc_reported_on', b.opc_reported_on))
        + field('Commissioner file number', text('opc_reference', b.opc_reference, 100))
        + field('People notified on', date('individuals_notified_on', b.individuals_notified_on))
        + field('How they were notified', text('notification_method', b.notification_method, 200))
        + field('Others notified', area('others_notified', b.others_notified, 2), true, 'e.g. the ministry, police, a bank'));
  }

  function timelineHtml(events) {
    if (!events || !events.length) return '<div style="font-size:12.5px;color:#64748B;">Nothing yet.</div>';
    return events.slice().reverse().map(function (e) {
      var icon = e.kind === 'note' ? '📝' : (e.kind === 'created' ? '🆕' : '✏️');
      return '<div style="display:flex;gap:10px;padding:8px 0;border-top:1px solid #EEF2F6;">'
        + '<div style="flex:0 0 auto;font-size:14px;">' + icon + '</div><div style="min-width:0;">'
        + '<div style="font-size:12px;color:#64748B;">' + esc(e.at || '') + ' · ' + esc(e.by || '') + '</div>'
        + '<div style="font-size:13px;color:#0F172A;white-space:pre-wrap;word-break:break-word;">' + esc(e.body) + '</div></div></div>';
    }).join('');
  }

  function agencyName(ctx, id) {
    var a = (ctx.agencies || []).filter(function (x) { return x.id === +id; })[0];
    return a ? a.name : '';
  }

  function openRecord(main, ctx, id) {
    var wrap = document.createElement('div');
    var isNew = !id;
    function paint(b, events, centres) {
      var due = (b && b.to_do) || [];
      wrap.innerHTML = (b ? '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:0 0 12px;font-size:12.5px;color:#475569;">'
            + '<b style="font-family:ui-monospace,monospace;color:#0F2540;">' + esc(b.ref) + '</b>' + pill(b.status)
            + '<span>🏢 <b>' + esc(b.agency_name || agencyName(ctx, b.agency_id)) + '</b></span>'
            + '<span>Keep this record until <b>' + day(b.retain_until) + '</b></span></div>'
            + (due.length ? '<div style="background:#FBF1DC;border:1px solid #F0DCA8;color:#7A4F0E;border-radius:9px;padding:8px 12px;font-size:12.5px;margin:0 0 14px;"><b>Still to do:</b> ' + due.map(esc).join(' · ') + '</div>' : '')
          : '<div style="font-size:12.5px;color:#475569;margin:0 0 12px;">Record every breach of the safeguards around personal information, even one you decide is low risk. '
            + 'Fill in what you know now; you can come back and add to it.</div>')
        + '<form data-pb-form onsubmit="return false">' + formHtml(b, ctx, centres, isNew) + '</form>'
        + (b ? '<div style="margin:6px 0 0;"><div style="font-size:13.5px;font-weight:700;color:#0F2540;margin:0 0 6px;">Steps and changes</div>'
            + '<div style="display:flex;gap:8px;margin:0 0 6px;" data-kt-nofb><textarea data-pb-note rows="2" maxlength="4000" placeholder="Add a step taken, e.g. Asked the recipients to delete the email" style="' + AREA + 'min-height:44px;flex:1;"></textarea>'
            + '<button type="button" data-pb-addnote style="' + BTN + 'flex:0 0 auto;align-self:flex-start;">Add step</button></div>'
            + '<div data-pb-timeline>' + timelineHtml(events) + '</div></div>' : '');
      // New record: the Centre list follows the chosen agency.
      var ag = wrap.querySelector('select[name="agency_id"]');
      if (ag) ag.onchange = function () { loadCentres(+ag.value); };
      if (isNew && ag && ag.value) loadCentres(+ag.value);
      var add = wrap.querySelector('[data-pb-addnote]');
      if (add) add.onclick = function () {
        var ta = wrap.querySelector('[data-pb-note]'), body = (ta.value || '').trim();
        if (!body) { ta.focus(); return; }
        add.disabled = true;
        Api.post(BASE + '/' + b.id + '/notes', { body: body }).then(function (r) {
          ta.value = '';
          wrap.querySelector('[data-pb-timeline]').innerHTML = timelineHtml(r.events);
          render(main);
        }).catch(function (e) { toast('⚠️', 'Could not add the step', e && e.message, '#DC2626'); })
          .then(function () { add.disabled = false; });
      };
    }
    function loadCentres(agencyId) {
      var holder = wrap.querySelector('[data-pb-centres]');
      if (!holder) return;
      if (!agencyId) { holder.innerHTML = select('centre_id', '', [['', 'Whole agency / not one centre']]); return; }
      Api.get(BASE + '/agencies/' + agencyId + '/centres').then(function (r) {
        holder.innerHTML = select('centre_id', '', [['', 'Whole agency / not one centre']].concat((r.centres || []).map(function (c) { return [String(c.id), c.name]; })));
      }).catch(function () {});
    }

    var modal = Shell.Modal.open({
      title: isNew ? 'Record a privacy breach' : 'Privacy breach',
      body: wrap,
      large: true,
      actions: [
        { label: 'Close' },
        { label: isNew ? 'Record breach' : 'Save changes', primary: true, busyLabel: 'Saving…', handler: function () {
          var data = collect(wrap.querySelector('[data-pb-form]'));
          if (isNew && !data.agency_id) { toast('⚠️', 'Choose the agency', 'Every breach belongs to one agency.', '#DC2626'); return false; }
          if (!data.title || !data.description || !data.discovered_on) {
            toast('⚠️', 'A few things are needed', 'Title, Discovered on and What happened.', '#DC2626');
            return false;
          }
          var call = isNew ? Api.post(BASE, data) : Api.patch(BASE + '/' + id, data);
          return call.then(function (r) {
            toast('✅', isNew ? 'Breach recorded' : 'Saved', r && r.breach ? r.breach.ref : '', '#16A34A');
            render(main);
            // A new record closes and reopens as itself, so the timeline and "Save changes" appear.
            if (isNew && r && r.breach) { setTimeout(function () { openRecord(main, ctx, r.breach.id); }, 0); return; }
            paint(r.breach, r.events, r.centres);
            return false;
          }).catch(function (e) { toast('⚠️', 'Could not save', e && e.message, '#DC2626'); return false; });
        } }
      ]
    });

    if (isNew) { paint(null, [], []); return modal; }
    wrap.innerHTML = '<div style="padding:20px;color:#64748B;font-size:13px;">Loading…</div>';
    Api.get(BASE + '/' + id).then(function (r) { paint(r.breach, r.events, r.centres); })
      .catch(function (e) { wrap.innerHTML = '<div style="padding:20px;color:#BE4038;font-size:13px;">' + esc((e && e.message) || 'Could not open this record.') + '</div>'; });
    return modal;
  }

  /* WHO ON THE PLATFORM GETS THE ALERTS (2026-11-29). Server: PrivacyBreachAlerts::platformSettings
     (platform_settings 'privacy.breach_alerts'). Agencies are never alerted. */
  function check(name, on, label, hint) {
    return '<label style="display:flex;align-items:flex-start;gap:8px;font-size:13px;color:#0F172A;margin:0 0 8px;">'
      + '<input type="checkbox" data-s="' + name + '"' + (on ? ' checked' : '') + ' style="flex:0 0 auto;width:15px;height:15px;margin:2px 0 0;">'
      + '<span>' + esc(label) + (hint ? '<span style="display:block;font-size:12px;color:#64748B;">' + esc(hint) + '</span>' : '') + '</span></label>';
  }
  function hourLabel(h) { return (h % 12 || 12) + ':00 ' + (h < 12 ? 'AM' : 'PM'); }

  function openSettings() {
    var wrap = document.createElement('div');
    wrap.innerHTML = '<div style="padding:20px;color:#64748B;font-size:13px;">Loading…</div>';
    Shell.Modal.open({
      title: 'Privacy breach alerts',
      body: wrap,
      large: true,
      actions: [
        { label: 'Close' },
        { label: 'Save', primary: true, busyLabel: 'Saving…', handler: function () {
          var q = function (n) { var el = wrap.querySelector('[data-s="' + n + '"]'); return el ? el.checked : false; };
          var box = wrap.querySelector('[data-s="extra_emails"]');
          if (!box) return false;
          var mails = (box.value || '').split(/[\s,;]+/).map(function (s) { return s.trim(); }).filter(Boolean);
          var bad = mails.filter(function (m) { return !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(m); });
          if (bad.length) { toast('⚠️', 'Check the email addresses', bad.join(', '), '#DC2626'); return false; }
          if (mails.length > 5) { toast('⚠️', 'Up to 5 extra addresses', '', '#DC2626'); return false; }
          var muted = [];
          wrap.querySelectorAll('[data-person]').forEach(function (el) { if (!el.checked) muted.push(+el.getAttribute('data-person')); });
          return Api.post(BASE + '/alert-settings', {
            email: q('email'), bell: q('bell'), reminders: q('reminders'),
            muted: muted, extra_emails: mails,
            events: { recorded: q('ev_recorded'), risk: q('ev_risk'), reported: q('ev_reported'), closed: q('ev_closed') },
            reminder_hour: +wrap.querySelector('[data-s="reminder_hour"]').value,
            overdue_days: +wrap.querySelector('[data-s="overdue_days"]').value || 7
          }).then(function () { toast('✅', 'Alert settings saved', '', '#16A34A'); });
        } }
      ]
    });
    Api.get(BASE + '/alert-settings').then(function (r) {
      var s = r.settings || {}, ev = s.events || {}, muted = s.muted || [];
      var people = (r.people || []).map(function (p) {
        return '<label style="display:flex;align-items:center;gap:8px;font-size:13px;color:#0F172A;padding:5px 0;border-top:1px solid #EEF2F6;">'
          + '<input type="checkbox" data-person="' + p.user_id + '"' + (muted.indexOf(p.user_id) < 0 ? ' checked' : '') + ' style="flex:0 0 auto;width:15px;height:15px;margin:0;">'
          + '<span style="flex:1;min-width:0;">' + esc(p.name) + '</span>'
          + '<span style="font-size:12px;color:#64748B;text-align:right;">Platform admin</span></label>';
      }).join('') || '<div style="font-size:12.5px;color:#64748B;">No platform admins yet.</div>';
      var hours = '';
      for (var h = 0; h < 24; h++) hours += '<option value="' + h + '"' + (h === s.reminder_hour ? ' selected' : '') + '>' + hourLabel(h) + '</option>';
      wrap.innerHTML = section('Who gets them', 'Only KiddieTrac platform admins are alerted, for every agency. Agency admins and directors are never alerted; they only report breaches.', ''
          + '<div style="grid-column:1/-1;"><div style="font-size:12px;font-weight:600;color:#475569;margin:0 0 4px;">Platform admins (untick to leave someone out)</div>' + people + '</div>'
          + field('Also email these addresses', '<textarea data-s="extra_emails" rows="2" style="' + AREA + 'min-height:58px;" placeholder="privacy.officer@example.com">' + esc((s.extra_emails || []).join('\n')) + '</textarea>', true,
              'up to 5, e.g. a privacy officer or advisor. They get the summary email only and cannot open the register.'))
        + section('How', '', ''
          + '<div>' + check('email', s.email, 'Email') + check('bell', s.bell, 'Bell and phone notification') + '</div>')
        + section('When', '', ''
          + '<div>' + check('ev_recorded', ev.recorded, 'A breach is recorded or reported by an agency')
          + check('ev_risk', ev.risk, 'Real risk of significant harm is set to Yes', 'Reporting to the Commissioner and notifying people is now due')
          + check('ev_reported', ev.reported, 'It is reported to the Commissioner')
          + check('ev_closed', ev.closed, 'It is closed') + '</div>'
          + '<div>' + check('reminders', s.reminders, 'Daily reminder while a breach is overdue', 'One email per person listing every agency\'s overdue breaches')
          + '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;font-size:13px;color:#334155;margin:4px 0 0 23px;" data-kt-nofb>'
          + 'Send at <select data-s="reminder_hour" style="' + INPUT + 'width:auto;">' + hours + '</select> <span>Toronto time</span>'
          + ' <span>when a risk decision is still open after</span> <input type="number" min="1" max="30" data-s="overdue_days" value="' + esc(s.overdue_days) + '" style="' + INPUT + 'width:60px;"> <span>days</span></div></div>');
    }).catch(function (e) { wrap.innerHTML = '<div style="padding:20px;color:#BE4038;font-size:13px;">' + esc((e && e.message) || 'Could not load the settings.') + '</div>'; });
  }

  function exportCsv(btn, today, agencyId) {
    if (!KT.fetchFileBlob) return;
    var base = KT.API_BASE || 'https://api.kiddietrac.com/api/v1';
    btn.disabled = true;
    KT.fetchFileBlob(base + BASE + '/export' + (agencyId ? '?agency_id=' + agencyId : '')).then(function (b) {
      var a = document.createElement('a');
      a.href = URL.createObjectURL(new Blob([b], { type: 'text/csv' }));
      a.download = 'privacy-breach-register-' + today + '.csv';
      document.body.appendChild(a); a.click(); a.remove();
      setTimeout(function () { URL.revokeObjectURL(a.href); }, 60000);
    }).catch(function (e) { toast('⚠️', 'Download failed', e && e.message, '#DC2626'); })
      .then(function () { btn.disabled = false; });
  }

  function tile(n, label, colour) {
    return '<div style="background:#fff;border:1px solid #E7EBF0;border-radius:12px;padding:10px 16px;min-width:130px;">'
      + '<div style="font:600 24px/1 ui-monospace,monospace;color:' + colour + ';">' + n + '</div>'
      + '<div style="font-size:12px;color:#64748B;margin-top:5px;">' + esc(label) + '</div></div>';
  }

  var filterAgency = 0;   // 0 = every agency

  async function render(main) {
    main.setAttribute('data-kt-pretty', '1');
    var head = '<div class="kt-page-hero"><h2>🔓 Privacy breaches</h2><p>Every agency\'s privacy breaches, kept at least 24 months as PIPEDA requires, '
      + 'whether or not they were reported. Agencies report them here; only platform admins can see the register.</p></div>';
    if (!main.querySelector('[data-pb-root]')) main.innerHTML = '<div class="kt-section" data-pb-root>' + head + '<p style="color:#64748B;font-size:13px;">Loading…</p></div>';
    var data;
    try { data = await Api.get(BASE + (filterAgency ? '?agency_id=' + filterAgency : '')); }
    catch (e) {
      main.innerHTML = '<div class="kt-section" data-pb-root>' + head
        + '<div style="background:#FEF3C7;border:1px solid #FDE68A;color:#92400E;border-radius:12px;padding:14px 16px;font-size:13px;">'
        + esc((e && e.message) || 'Only KiddieTrac platform admins can open the privacy breach register.') + '</div></div>';
      return;
    }
    var list = data.breaches || [], c = data.counts || {}, agencies = data.agencies || [];
    var rows = list.length ? list.map(function (b) {
      var due = b.to_do || [];
      return '<tr>'
        + '<td style="font-family:ui-monospace,monospace;font-size:12.5px;white-space:nowrap;">' + esc(b.ref) + '</td>'
        + '<td style="font-size:12.5px;">' + esc(b.agency_name || '') + '</td>'
        + '<td><b style="font-size:13px;">' + esc(b.title) + '</b>' + (b.centre_name ? '<div style="font-size:12px;color:#64748B;">' + esc(b.centre_name) + '</div>' : '') + '</td>'
        + '<td style="white-space:nowrap;">' + day(b.discovered_on) + '</td>'
        + '<td>' + pill(b.status) + '</td>'
        + '<td>' + rroshText(b) + '</td>'
        + '<td style="font-size:12px;color:' + (due.length ? '#AE7015' : '#1E8E60') + ';">' + (due.length ? due.map(esc).join('<br>') : 'Nothing outstanding') + '</td>'
        + '<td style="white-space:nowrap;">' + day(b.retain_until) + '</td>'
        + '<td style="text-align:right;"><button type="button" data-pb-open="' + b.id + '" style="' + BTN + '">View</button></td>'
        + '</tr>';
    }).join('') : '<tr><td colspan="9" style="padding:28px;text-align:center;color:#64748B;">No breaches recorded' + (filterAgency ? ' for this agency' : '') + '.</td></tr>';

    var warn = '';
    if (c.report_due) warn += '<div style="background:#FBE9E6;border:1px solid #F2C9C3;color:#8F2A23;border-radius:10px;padding:9px 14px;font-size:13px;margin:0 0 10px;">'
      + '<b>' + c.report_due + '</b> breach' + (c.report_due === 1 ? ' has' : 'es have') + ' a real risk of significant harm and still need' + (c.report_due === 1 ? 's' : '')
      + ' reporting to the Privacy Commissioner or notifying the people affected. PIPEDA says as soon as feasible.</div>';
    var stale = list.filter(function (b) { return b.status !== 'closed' && b.rrosh === 'undetermined' && b.days_open > 7; }).length;
    if (stale) warn += '<div style="background:#FBF1DC;border:1px solid #F0DCA8;color:#7A4F0E;border-radius:10px;padding:9px 14px;font-size:13px;margin:0 0 10px;">'
      + '<b>' + stale + '</b> breach' + (stale === 1 ? ' was' : 'es were') + ' discovered over a week ago without a decision on the risk of harm.</div>';

    var withB = agencies.filter(function (a) { return a.has; }), rest = agencies.filter(function (a) { return !a.has; });
    var opt = function (a) { return '<option value="' + a.id + '"' + (a.id === filterAgency ? ' selected' : '') + '>' + esc(a.name) + '</option>'; };
    var filter = '<select data-pb-agency style="' + INPUT + 'width:auto;max-width:260px;" data-kttip="Show one agency\'s breaches">'
      + '<option value="0">All agencies</option>'
      + (withB.length ? '<optgroup label="With breaches">' + withB.map(opt).join('') + '</optgroup>' : '')
      + (rest.length ? '<optgroup label="Other agencies">' + rest.map(opt).join('') + '</optgroup>' : '') + '</select>';

    main.innerHTML = '<div class="kt-section" data-pb-root>' + head
      + '<div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin:0 0 14px;">'
      +   tile(c.open || 0, 'Open', c.open ? '#BE4038' : '#1E8E60')
      +   tile(c.needs_decision || 0, 'Risk not decided', c.needs_decision ? '#AE7015' : '#1E8E60')
      +   tile(c.report_due || 0, 'Report or notify due', c.report_due ? '#BE4038' : '#1E8E60')
      +   tile(c.kept || 0, 'On record', '#0F2540')
      +   '<div style="margin-left:auto;display:flex;gap:8px;flex-wrap:wrap;align-items:center;">' + filter
      +     '<button type="button" data-pb-settings style="' + BTN + '" data-kttip="Who on the platform gets breach emails and notifications, and when">⚙ Alert settings</button>'
      +     '<button type="button" data-pb-export style="' + BTN + '" data-kttip="The register as a spreadsheet (the agency chosen, or every agency)">⤓ Download register</button>'
      +     '<button type="button" data-pb-new style="' + PRIMARY + '">+ Record a breach</button>'
      +   '</div>'
      + '</div>'
      + warn
      + '<div class="kt-card"><table><thead><tr><th>Ref</th><th>Agency</th><th>Breach</th><th>Discovered</th><th>Status</th><th>Real risk of harm</th><th>Still to do</th><th>Keep until</th><th></th></tr></thead>'
      + '<tbody>' + rows + '</tbody></table></div></div>';

    var ctx = { agencies: agencies, info_types: data.info_types, today: data.today, agencyId: filterAgency };
    main.querySelector('[data-pb-new]').onclick = function () { openRecord(main, ctx, null); };
    main.querySelector('[data-pb-export]').onclick = function () { exportCsv(this, data.today, filterAgency); };
    main.querySelector('[data-pb-settings]').onclick = openSettings;
    main.querySelector('[data-pb-agency]').onchange = function () { filterAgency = +this.value || 0; render(main); };
    main.querySelectorAll('[data-pb-open]').forEach(function (b) {
      b.onclick = function () { openRecord(main, ctx, +b.getAttribute('data-pb-open')); };
    });
    // The alert emails and bell link to #platform-privacy-breaches?id=N: open that record once, then drop the id so
    // a redraw (after a save) does not open it again.
    var m = /[?&]id=(\d+)/.exec(location.hash || '');
    if (m) {
      try { history.replaceState(null, '', location.pathname + location.search + '#platform-privacy-breaches'); } catch (e) {}
      openRecord(main, ctx, +m[1]);
    }
  }

  // A platform admin on the agency hash (an old bell row or email, or the agency menu): the register is on Platform.
  function toPlatform() {
    var m = /[?&]id=(\d+)/.exec(location.hash || '');
    location.hash = '#platform-privacy-breaches' + (m ? '?id=' + m[1] : '');
  }

  Shell.registerScreen('agency_admin:privacy-breaches', renderReport);
  Shell.registerScreen('centre_director:privacy-breaches', renderReport);
  Shell.registerScreen('platform_admin:privacy-breaches', toPlatform);
  Shell.registerScreen('platform_admin:platform-privacy-breaches', render);
})(window);
