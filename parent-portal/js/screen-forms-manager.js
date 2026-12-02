/* ═══════════════════════════════════════════════════════════════════
   Forms Manager (admin) — upload a fillable PDF, assign it to roles, and
   track e-sign completions. Two tabs: Library (upload + manage) and
   Completed (a table of sign-offs with a ⋮ kebab: view / download / email).
   Backend: /admin/managed-forms* + /admin/managed-forms/signoffs.
   ═══════════════════════════════════════════════════════════════════ */
(function () {
  'use strict';
  var KT = window.KT || (window.KT = {});
  var Api = KT.Api;
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  var API_HOST = ((KT.API_BASE || 'https://api.kiddietrac.com/api/v1')).replace(/\/api\/v1\/?$/, '');
  var AUD = [['guardian', 'Parents', '👪'], ['educator', 'Educators', '🎓'],
             ['home_visitor', 'Home visitors', '🏡'], ['centre_director', 'Directors', '🏫']];
  var audLabel = function (a) { var m = { guardian: 'Parents', educator: 'Educators', home_visitor: 'Home visitors', centre_director: 'Directors' }; return m[a] || a; };
  function fileUrl(u) { return u ? (/^https?:/.test(u) ? u : API_HOST + u) : ''; }
  function openUrl(u) {
    try { if (window.Capacitor && Capacitor.Plugins && Capacitor.Plugins.Browser) { Capacitor.Plugins.Browser.open({ url: u }); return; } } catch (e) {}
    window.open(u, '_blank');
  }
  function fmtDate(s) { try { return KT.Fmt ? KT.Fmt.date(s) : new Date(String(s).replace(' ', 'T') + 'Z').toLocaleString(); } catch (e) { return s || ''; } }
  function toast(icon, t, m, c) { if (KT.toast) KT.toast(icon, t, m, c || '#16A34A'); }

  /* READ-ONLY FOR AUDITORS (2026-10-06). The server refuses every write for an auditor;
     this keeps the screen from offering them. Top-level write buttons are hidden by a
     body class (some live in sheets appended to <body>, outside this container), and
     both row-menu builders below drop every item that is not a View/Download/Open. */
  var FM_RO = false;
  function fmReadOnly() {
    try {
      var u = (KT.Auth && KT.Auth.user && KT.Auth.user()) || JSON.parse(sessionStorage.getItem('kt_user') || localStorage.getItem('kt_user') || 'null');
      var r = (u && KT.Shell && KT.Shell.Roles && KT.Shell.Roles.primaryRoleOf) ? KT.Shell.Roles.primaryRoleOf(u) : null;
      return r === 'auditor';
    } catch (e) { return false; }
  }
  function fmReadOnlyStyle() {
    if (document.getElementById('kt-fm-ro-css')) { return; }
    var st = document.createElement('style');
    st.id = 'kt-fm-ro-css';
    st.textContent = 'body.kt-fm-ro #pk-open,body.kt-fm-ro #fr-open,body.kt-fm-ro #fm-upload,body.kt-fm-ro #pk-upload,'
      + 'body.kt-fm-ro #pk-send,body.kt-fm-ro #fr-send,body.kt-fm-ro #fm-sync,body.kt-fm-ro .fm-edit,body.kt-fm-ro .fm-toggle,'
      + 'body.kt-fm-ro .fm-del,body.kt-fm-ro .pkv-again,body.kt-fm-ro .fm-upload-open,body.kt-fm-ro #cs-annotate,body.kt-fm-ro #cs-sign{display:none !important}'
      + 'body.kt-fm-dir #fm-sync,body.kt-fm-dir #pk-narrow button[data-c="narrow"]{display:none !important}';
    document.head.appendChild(st);
  }
  /* A CENTRE DIRECTOR'S FORMS MANAGER (2026-11-13, Anthony: "directors should have access to forms manager",
     scoped to their centres). The server (ManagedFormController + CentreScope::people) shows them their centres'
     people only and ties what they upload to their centre. Here: no Sync (agency-wide), no "Only the people you
     picked" on an agency-wide form (it would take the form away from other centres), no Edit/Activate/Delete on a
     form they cannot manage (f.can_manage), and - only when they direct several centres - one picker saying which
     centre a new form or a new parent belongs to. */
  var FM_DIR = false, FM_CENTRE = null;
  function fmIsDirector() {
    try {
      var u = (KT.Auth && KT.Auth.user && KT.Auth.user()) || JSON.parse(sessionStorage.getItem('kt_user') || localStorage.getItem('kt_user') || 'null');
      return !!(u && KT.Shell && KT.Shell.Roles && KT.Shell.Roles.primaryRoleOf && KT.Shell.Roles.primaryRoleOf(u) === 'centre_director');
    } catch (e) { return false; }
  }
  function fmDirectorCentrePicker(container) {
    if (!FM_DIR) { return; }
    Api.get('/admin/centres').then(function (r) {
      var cs = (r && r.centres) || [];
      if (cs.length < 2) { FM_CENTRE = cs.length ? cs[0].id : null; return; }
      var wrap = container.querySelector('.fm-wrap');
      if (!wrap || wrap.querySelector('#fm-centre')) { return; }
      var bar = document.createElement('div');
      bar.style.cssText = 'display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:12px 0 0;font-size:13px;color:#334155;';
      bar.innerHTML = '<label for="fm-centre" style="font-weight:700;">\uD83C\uDFEB Centre for new forms and new parents</label>'
        + '<select id="fm-centre" style="height:30px;border:1px solid #CBD5E1;border-radius:8px;padding:0 8px;font:inherit;">'
        + cs.map(function (c) { return '<option value="' + c.id + '">' + esc(c.name) + '</option>'; }).join('') + '</select>';
      wrap.insertBefore(bar, wrap.firstChild);
      var sel = bar.querySelector('select');
      FM_CENTRE = Number(sel.value);
      sel.addEventListener('change', function () { FM_CENTRE = Number(sel.value); });
    }).catch(function () {});
  }
  function fmMenuAllowed(label) {
    return !FM_RO || /^\s*(view|download|open)\b/i.test(String(label || ''));
  }

  /* THE NDA IS A TAB, NOT A WAY OUT (2026-10-20). Anthony: "forms manager and send nda to a
     prospect doesnt retain the top bar with all of the other sections". "Send NDA to a
     prospect" was a link to #prospect-ndas, a separate screen, so the row of tabs
     (Library, Multiple forms, Request files, Completed) vanished the moment it was
     clicked. It now opens in this screen's body like every other tab. #prospect-ndas
     still works: for a role that has Forms Manager it lands here on the NDA tab
     (screen-prospect-nda.js), and a sales rep, who has no Forms Manager, keeps the page. */
  var FM_START = null;
  function render(container, startTab) {
    FM_RO = fmReadOnly();
    fmReadOnlyStyle();
    /* PHONE (2026-10-25, Anthony: "the send multiple forms button - doesnt look good"): the action
       buttons were a heavy pill pushed to the right under the heading. Full width, 40px, on a phone;
       the page's side padding drops from 24px to 12px so the cards get the width. */
    if (!document.getElementById('fm-phone-css')) {
      var _fmc = document.createElement('style');
      _fmc.id = 'fm-phone-css';
      _fmc.textContent = '@media (max-width:600px){'
        + '#pk-open,#fr-open{width:100% !important;margin-left:0 !important;height:40px !important;min-height:40px !important;padding:0 16px !important;font-size:14px !important;border-radius:10px !important;}'
        + '.fm-wrap{padding:0 12px 16px !important;}'
        + '}';
      document.head.appendChild(_fmc);
    }
    FM_DIR = fmIsDirector();
    try { document.body.classList.toggle('kt-fm-ro', FM_RO); document.body.classList.toggle('kt-fm-dir', FM_DIR); } catch (e) {}
    container.innerHTML =
      (FM_RO ? '<div style="margin:12px 0 0;padding:0 24px;"><div style="display:inline-flex;align-items:center;gap:6px;background:#F1F5F9;border:1px solid #E2E8F0;color:#334155;border-radius:999px;padding:4px 12px;font-size:12px;font-weight:700;">🔒 Read-only (auditor) — you can view and download, not change</div></div>' : '')
      + '<div class="fm-wrap" style="padding:0 24px 24px;color:#0F172A;">'
      + '<div style="display:flex;flex-wrap:wrap;gap:8px;margin:16px 0 16px;">'
      + '<button class="fm-tab" data-t="library" type="button" style="border:1px solid #E2E8F0;border-radius:9px;padding:8px 16px;font-size:13.5px;font-weight:700;cursor:pointer;">📚 Library</button>'
      + '<button class="fm-tab" data-t="package" type="button" style="border:1px solid #E2E8F0;border-radius:9px;padding:8px 16px;font-size:13.5px;font-weight:700;cursor:pointer;">📦 Multiple forms</button>'
      + '<button class="fm-tab" data-t="files" type="button" style="border:1px solid #E2E8F0;border-radius:9px;padding:8px 16px;font-size:13.5px;font-weight:700;cursor:pointer;">📥 Request files</button>'
      + '<button class="fm-tab" data-t="completed" type="button" style="border:1px solid #E2E8F0;border-radius:9px;padding:8px 16px;font-size:13.5px;font-weight:700;cursor:pointer;">✅ Completed</button>'
      /* Our NDA to a prospect (2026-10-09): the KiddieTrac team only — platform admins
         and sales reps. It opens its own screen, because a prospect is not in any agency. */
      + ((function () { try { var u = JSON.parse(sessionStorage.getItem('kt_user') || localStorage.getItem('kt_user') || '{}');
            return sessionStorage.getItem('kt_is_platform_admin') === '1' || (u.roles || []).indexOf('sales_rep') !== -1; } catch (e) { return false; } })()
          ? '<button class="fm-tab" data-t="nda" type="button" style="border:1px solid #E2E8F0;border-radius:9px;padding:8px 16px;font-size:13.5px;font-weight:700;cursor:pointer;">🤝 Prospect NDAs</button>' : '')
      + '</div><div id="fm-body"></div></div>';
    var body = container.querySelector('#fm-body');
    var tabs = container.querySelectorAll('.fm-tab');
    function activate(t) {
      tabs.forEach(function (b) { var on = b.getAttribute('data-t') === t; b.style.background = on ? '#1F6080' : '#fff'; b.style.color = on ? '#fff' : '#334155'; });
      if (t === 'nda' && KT.ProspectNda) KT.ProspectNda.render(body, { embedded: true });
      else if (t === 'completed') renderCompleted(body);
      else if (t === 'files') renderFileRequests(body);
      else if (t === 'package') renderPackage(body);
      else renderLibrary(body);
    }
    tabs.forEach(function (b) { b.addEventListener('click', function () { activate(b.getAttribute('data-t')); }); });
    var start = (typeof startTab === 'string' && startTab) || FM_START || 'library';
    FM_START = null;
    if (!container.querySelector('.fm-tab[data-t="' + start + '"]')) start = 'library';
    activate(start);
    fmDirectorCentrePicker(container);
  }

  /* ───────── PACKAGE: several forms, several people, one email ─────────

     Assigning used to be one form at a time, from the form's own Edit dialog. Onboarding a
     family meant opening the consent form, picking them, saving; then the photo permission;
     then the medical form — and the parent was told about none of it, because assigning has
     never sent anything.

     The tab now shows the HISTORY — what went to whom, when, and who sent it — and the
     sending itself happens in a dialog over the top. That ordering is deliberate: the
     question an admin arrives with is almost always "did this already go out?", and the
     answer used to be unavailable anywhere in the portal.
     (Anthony, 2026-09-09) */

  /* Survives the tab switch to the Library and back — a render-scoped variable would be
     rebuilt empty by the very re-render it needs to outlive. */
  var PK_RESUME = null;

  function renderPackage(body) {
    body.innerHTML =
      '<div style="display:flex;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-bottom:16px;">'
      + '<div style="min-width:0;">'
      +   '<div style="font-size:17px;font-weight:800;color:#0F172A;">📦 Multiple forms</div>'
      +   '<div style="font-size:13px;color:#64748B;margin-top:2px;">Send several forms at once, and see everything that has gone out.</div>'
      + '</div>'
      + '<button id="pk-open" type="button" data-kt-iconized="1" style="margin-left:auto;background:linear-gradient(135deg,#0FA3B1,#1F6FB2 60%,#2456A6);color:#fff;border:0;border-radius:10px;padding:11px 20px;font-weight:800;font-size:13.5px;cursor:pointer;">+ Send multiple forms</button>'
      + '</div>'
      + '<div id="pk-history"><div style="padding:26px;text-align:center;color:#94A3B8;">Loading…</div></div>';

    body.querySelector('#pk-open').addEventListener('click', function () { openPackageDialog(body); });
    loadPackageHistory(body.querySelector('#pk-history'));

    // Coming back from an upload in the Library: reopen the dialog where it left off.
    if (PK_RESUME) { setTimeout(function () { openPackageDialog(body); }, 250); }
  }

  /* ONE POPUP MENU, used by both kebabs on this screen.

     The Completed tab already had this logic inline; a second copy for the sends table
     would be the point at which the two menus start behaving differently -- one closing
     on scroll, one not, one flipping above the button near the bottom of the window and
     one running off the screen. Lifted out unchanged in behaviour. */
  function openMenu(btn, build) {
    var menu = document.createElement('div');
    menu.style.cssText = 'position:fixed;z-index:2147483000;background:#fff;border:1px solid #E5E7EB;'
      + 'border-radius:12px;box-shadow:0 12px 34px rgba(15,23,42,.18);padding:6px 0;min-width:190px;';

    function close() {
      if (menu.parentNode) { menu.remove(); }
      document.removeEventListener('click', onDoc, true);
      window.removeEventListener('scroll', close, true);
    }
    function onDoc(ev) { if (!menu.contains(ev.target) && ev.target !== btn) { close(); } }

    function item(icon, label, danger, fn) {
      if (!fmMenuAllowed(label)) { return document.createComment('read-only'); }
      var mi = document.createElement('button');
      mi.type = 'button';
      mi.style.cssText = 'display:flex;align-items:center;gap:10px;width:100%;text-align:left;'
        + 'background:none;border:none;padding:10px 15px;font-size:13.5px;cursor:pointer;color:'
        + (danger ? '#B91C1C' : '#111827') + ';font-family:inherit;white-space:nowrap;';
      mi.innerHTML = '<span style="width:18px;text-align:center;">' + icon + '</span><span>' + label + '</span>';
      mi.onmouseenter = function () { mi.style.background = '#F1F5F9'; };
      mi.onmouseleave = function () { mi.style.background = 'none'; };
      mi.onclick = function (ev) { ev.stopPropagation(); close(); fn(); };
      menu.appendChild(mi);
      return mi;
    }

    build(item, close);
    if (!menu.children.length) { return; }

    document.body.appendChild(menu);
    var rect = btn.getBoundingClientRect();
    var mw = menu.offsetWidth || 190, mh = menu.offsetHeight || 150;
    menu.style.left = Math.max(8, Math.min(rect.right - mw, innerWidth - mw - 8)) + 'px';
    // Flips above the button rather than off the bottom of a phone screen.
    menu.style.top = (rect.bottom + 6 + mh > innerHeight - 8
      ? Math.max(8, rect.top - mh - 6)
      : rect.bottom + 6) + 'px';
    setTimeout(function () {
      document.addEventListener('click', onDoc, true);
      window.addEventListener('scroll', close, true);
    }, 0);
  }

  /* A plain dialog for the package views. Uses the same scrim and card as the send
     dialog so the screen has one look, and opts out of the modal guard for the same
     reason that one does -- it ships its own ✕. */
  function openSheet(titleHtml, bodyHtml, wide) {
    var stale = document.getElementById('pk-sheet');
    if (stale && stale.parentNode) { stale.parentNode.removeChild(stale); }

    var ov = document.createElement('div');
    ov.id = 'pk-sheet';
    ov.className = 'kt-scrim';
    ov.setAttribute('data-no-modal-guard', '1');
    ov.style.cssText = 'position:fixed;inset:0;z-index:2147479000;display:flex;align-items:flex-start;'
      + 'justify-content:center;padding:20px;overflow-y:auto;background:rgba(8,20,40,.55);';
    var card = document.createElement('div');
    card.style.cssText = 'background:#fff;border-radius:16px;max-width:' + (wide ? '900px' : '640px')
      + ';width:100%;margin:auto;box-shadow:0 30px 80px -20px rgba(8,20,40,.6);overflow:hidden;';
    card.innerHTML =
      '<div style="padding:18px 22px;border-bottom:1px solid #EEF2F7;display:flex;align-items:center;gap:12px;">'
      +   '<div style="min-width:0;">' + titleHtml + '</div>'
      +   '<button class="modal-close" type="button" aria-label="Close" data-kt-iconized="1" style="margin-left:auto;background:#F1F5F9;border:0;border-radius:9px;width:34px;height:34px;font-size:17px;cursor:pointer;color:#475569;">✕</button>'
      + '</div>'
      + '<div id="pk-sheet-body" style="padding:18px 22px;max-height:min(70vh,720px);overflow-y:auto;" data-kt-scroll="1">' + bodyHtml + '</div>';
    ov.appendChild(card);
    document.body.appendChild(ov);
    card.querySelector('.modal-close').addEventListener('click', function () { ov.remove(); });
    return { overlay: ov, card: card, body: card.querySelector('#pk-sheet-body') };
  }

  /** What has been sent — the answer to "did this already go out?" */
  function loadPackageHistory(el) {
    Api.get('/admin/managed-forms/packages').then(function (d) {
      var rows = (d && d.sends) || [];
      if (!rows.length) {
        el.innerHTML = '<div style="padding:30px;text-align:center;color:#64748B;background:#F8FAFC;border-radius:12px;">Nothing sent yet. Use <strong>+ Send multiple forms</strong> above.</div>';
        return;
      }
      var th = function (t, extra) {
        return '<th style="text-align:left;padding:10px 14px;font-size:11px;font-weight:800;color:#64748B;text-transform:uppercase;letter-spacing:.4px;white-space:nowrap;' + (extra || '') + '">' + t + '</th>';
      };
      /* SEARCHABLE AND SORTABLE, like every other table in the portal.

         data-kt-filter-always asks kt-table-filter.js for the search box and the row
         counter even while this is short — a history an admin comes to precisely to
         answer "did this already go out?" should not gain and lose its controls as it
         grows. kt-polish.js makes the headers sortable; the data-kt-sort keys written
         onto the cells below are what make that sort mean anything, since three of the
         five columns hold stacked lines or a badge rather than one plain value.
         (Anthony, 2026-09-09) */
      el.innerHTML = '<div style="overflow-x:auto;background:#fff;border:1px solid #E5E7EB;border-radius:12px;">'
        + '<table data-kt-paginate="25" data-kt-filter-always="1" style="width:100%;border-collapse:collapse;font-size:13px;">'
        + '<thead><tr style="background:#F9FAFB;">'
        +   th('Sent') + th('Forms') + th('Sent to') + th('Signed') + th('Emailed') + th('Read') + th('By') + th('')
        + '</tr></thead><tbody>'
        + rows.map(function (r) {
            var titles = (r.forms || []);
            var people = (r.recipients || []);
            var formCell = titles.slice(0, 3).map(function (t) {
              return '<div style="font-weight:600;color:#111827;">' + esc(t) + '</div>';
            }).join('') + (titles.length > 3
              ? '<div style="font-size:11.5px;color:#94A3B8;">+' + (titles.length - 3) + ' more</div>' : '');
            var whoCell = people.slice(0, 3).map(function (p) {
              return '<div>' + esc(p.name || p.email || '—')
                + (p.name && p.email ? '<span style="color:#94A3B8;font-size:11.5px;"> · ' + esc(p.email) + '</span>' : '')
                + '</div>';
            }).join('') + (people.length > 3
              ? '<div style="font-size:11.5px;color:#94A3B8;">+' + (people.length - 3) + ' more</div>' : '');
            /* Three distinct states, because a tick alone cannot say whether email was
               switched off or simply reached nobody. */
            var mail = !r.notified
              ? '<span style="font-size:11px;font-weight:800;color:#64748B;background:#F1F5F9;border:1px solid #E2E8F0;border-radius:999px;padding:2px 9px;">Not sent</span>'
              : (r.emailed > 0
                  ? '<span style="color:#16A34A;font-weight:700;">✓ ' + r.emailed + ' of ' + r.recipient_count + '</span>'
                  : '<span style="font-size:11px;font-weight:800;color:#B45309;background:#FEF3C7;border:1px solid #FDE68A;border-radius:999px;padding:2px 9px;">None went</span>');
            /* Sort keys. Dates sort by the raw stamp, never by the formatted text
               ("9 Sep" would file under 9). The two stacked columns sort by their first
               entry, which is what the eye reads first. Email sorts by state, so the
               three states group instead of interleaving. */
            var kSent  = String(r.sent_at || '');
            var kForms = String(titles[0] || '').toLowerCase();
            var kWho   = String((people[0] && (people[0].name || people[0].email)) || '').toLowerCase();
            var kMail  = !r.notified ? '0 not sent' : (r.emailed > 0 ? '2 sent ' + r.emailed : '1 none went');

            /* WAS IT OPENED (2026-09-17).

               Anthony: "add read receipt to the forms manager table for multiple forms."

               "Sent" and "Signed" left a gap somebody kept falling into: a package showing
               0 of 7 signed might be a family ignoring their paperwork or an email that
               never arrived, and chasing the first when it is the second annoys a parent
               who never received anything. This is the middle answer.

               DELIVERY FIRST, THEN READING. A suppressed or failed email is a different
               problem from an unopened one and must not read as "just not opened yet" -
               that is precisely what happened to Safia's send, which sat looking ignored
               when it had never left the building.

               An open is evidence, not proof: some clients prefetch images and some strip
               them entirely, so "not opened" can mean either. It is worth showing because
               the strong signal - opened - is trustworthy, and the weak one is labelled
               rather than dressed up. */
            var readCell;
            var kRead;
            if (!r.notified) {
              readCell = '<span style="color:#CBD5E1;">—</span>';
              kRead = '0';
            } else if ((r.delivered_count || 0) === 0 && r.undelivered_count === 0) {
              /* No email record matched (2026-10-25). Unknown is not the same as undelivered:
                 saying "Not delivered" here sent Safia chasing a send that had arrived. */
              readCell = '<span style="color:#94A3B8;font-size:12px;" title="No email record was found for this send.">No record</span>';
              kRead = '1';
            } else if ((r.delivered_count || 0) === 0) {
              readCell = '<span style="font-size:11px;font-weight:800;color:#B91C1C;background:#FEE2E2;'
                + 'border:1px solid #FCA5A5;border-radius:999px;padding:2px 9px;white-space:nowrap;"'
                + ' title="The email never left — it was suppressed or failed. Open the package to see why.">'
                + 'Not delivered</span>';
              kRead = '1';
            } else if ((r.read_count || 0) === 0) {
              readCell = '<span style="font-size:11px;font-weight:800;color:#64748B;background:#F1F5F9;'
                + 'border:1px solid #CBD5E1;border-radius:999px;padding:2px 9px;white-space:nowrap;"'
                + ' title="Delivered, but no open recorded. Some mail apps never report one.">'
                + 'Unopened</span>';
              kRead = '2';
            } else {
              readCell = '<span style="font-size:11px;font-weight:800;color:#166534;background:#DCFCE7;'
                + 'border:1px solid #BBF7D0;border-radius:999px;padding:2px 9px;white-space:nowrap;"'
                + ' title="An open was recorded for ' + r.read_count + ' of ' + r.recipient_count + ' recipient(s).">'
                + '✓ Read ' + r.read_count + ' of ' + r.recipient_count + '</span>';
              kRead = '3';
            }

            /* HOW MUCH HAS COME BACK. A package is forms x people signatures; this is how
               many of them exist. Sorted on the RATIO, not the count — "2 of 2" is
               finished and "2 of 40" is barely started, and a column that put them next
               to each other would be the wrong list to work from. */
            var pct = (r.slots ? (r.signed || 0) / r.slots : -1);
            var doneCell;
            if (!r.slots) {
              doneCell = '<span style="color:#CBD5E1;">—</span>';
            } else if (r.signed >= r.slots) {
              doneCell = '<span style="font-size:11px;font-weight:800;color:#166534;background:#DCFCE7;border:1px solid #BBF7D0;border-radius:999px;padding:2px 9px;white-space:nowrap;">✓ All ' + r.slots + '</span>';
            } else {
              doneCell = '<span style="font-size:11px;font-weight:800;color:' + (r.signed ? '#B45309' : '#64748B') + ';background:' + (r.signed ? '#FEF3C7' : '#F1F5F9') + ';border:1px solid ' + (r.signed ? '#FDE68A' : '#E2E8F0') + ';border-radius:999px;padding:2px 9px;white-space:nowrap;">'
                + (r.signed || 0) + ' of ' + r.slots + '</span>';
            }
            /* The search box matches on text, so every value a reader might type has to
               BE in the row. Titles and addresses past the third are folded into
               "+2 more", which reads well and cannot be searched — so they ride along
               in a visually-hidden span. Filtering a send history by a form name that
               happens to be fourth in the list should still find it. */
            var hidden = titles.slice(3).concat(people.slice(3).map(function (p) {
              return [p.name, p.email].filter(Boolean).join(' ');
            })).join(' ');
            var hiddenCell = hidden
              ? '<span style="position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;">' + esc(hidden) + '</span>'
              : '';
            return '<tr style="border-top:1px solid #F3F4F6;vertical-align:top;">'
              + '<td data-kt-sort="' + esc(kSent) + '" style="padding:11px 14px;white-space:nowrap;color:#374151;">' + esc(fmtStamp(r.sent_at)) + '</td>'
              + '<td data-kt-sort="' + esc(kForms) + '" style="padding:11px 14px;position:relative;">' + formCell + hiddenCell + '</td>'
              + '<td data-kt-sort="' + esc(kWho) + '" style="padding:11px 14px;color:#334155;">' + whoCell + '</td>'
              + '<td data-kt-sort="' + esc(String(pct.toFixed(4))) + '" style="padding:11px 14px;white-space:nowrap;">' + doneCell + '</td>'
              + '<td data-kt-sort="' + esc(kMail) + '" style="padding:11px 14px;white-space:nowrap;">' + mail + '</td>'
              + '<td data-kt-sort="' + esc(kRead) + '" style="padding:11px 14px;white-space:nowrap;">' + readCell + '</td>'
              + '<td data-kt-sort="' + esc(String(r.sent_by || '').toLowerCase()) + '" style="padding:11px 14px;color:#475569;white-space:nowrap;">' + esc(r.sent_by || '—') + '</td>'
              + '<td style="padding:11px 8px;text-align:right;">'
              +   '<button class="pk-kebab" data-id="' + r.id + '" data-kt-iconized="1" title="Actions" '
              +   'style="width:32px;height:32px;border:1px solid #E5E7EB;background:#fff;border-radius:8px;cursor:pointer;font-size:17px;color:#475569;">⋮</button>'
              + '</td>'
              + '</tr>';
          }).join('')
        + '</tbody></table></div>';
      wirePackageKebabs(el, rows);
      /* This table appears on a TAB SWITCH, which changes no hash — so without asking,
         its search box and sortable headers arrive only if the sweep bus happens to be
         alive. See KT.enhanceTables. */
      if (KT.enhanceTables) { KT.enhanceTables(); }
    }).catch(function (e) {
      el.innerHTML = '<div style="padding:24px;color:#B91C1C;">Could not load: ' + esc(e.message || '') + '</div>';
    });
  }

  /* View · Print · Download · Resend · Delete, on each send. */
  function wirePackageKebabs(el, rows) {
    var byId = {};
    rows.forEach(function (r) { byId[String(r.id)] = r; });

    el.querySelectorAll('.pk-kebab').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.stopPropagation();
        var r = byId[btn.getAttribute('data-id')];
        if (!r) { return; }

        openMenu(btn, function (item) {
          item('👁', 'View forms', false, function () { viewPackage(r.id); });
          item('🖨', 'Print summary', false, function () { printPackage(r.id); });
          item('⬇️', 'Download PDF', false, function () { downloadPackagePdf(r); });
          /* Absent, not disabled, when the send predates the ids being kept: an action
             that is visible and refuses is worse than one that was never offered. */
          if (r.can_resend) {
            /* TWO DIFFERENT SENDS, named for what they do rather than for the endpoint.
               One chases what is missing; the other posts on what is finished. Labelled
               with the count so nobody has to open the row to find out whether pressing
               it would do anything. */
            var outstanding = r.slots ? (r.slots - (r.signed || 0)) : 0;
            if (outstanding > 0) {
              item('🔔', 'Send reminder (' + outstanding + ' unsigned)', false, function () { resendPackage(r, el); });
            }
            if (r.signed > 0) {
              item('📤', 'Resend ' + r.signed + ' completed copy(ies)', false, function () { redeliverPackage(r); });
            }
          }
          item('🗑', 'Delete from history', true, function () { deletePackage(r, el); });
        });
      });
    });
  }

  /* The three read-only views share one fetch and one renderer, so Print cannot show
     something View does not. */
  function packageSheetHtml(d) {
    /* d.id is the send this table belongs to — the per-form resend posts against it, so
       the server can check the pairing really is part of this package. */
    var forms = (d.forms || []);
    var people = (d.recipients || []);
    var totalSlots = forms.length * people.length;
    var doneSlots = 0;
    people.forEach(function (p) {
      (p.forms || []).forEach(function (f) { if (f.signed_at) { doneSlots++; } });
    });

    var h = '<div style="display:flex;flex-wrap:wrap;gap:18px;font-size:13px;color:#334155;margin-bottom:16px;">'
      + '<div><div style="font-size:11px;font-weight:800;color:#94A3B8;text-transform:uppercase;letter-spacing:.4px;">Sent</div>'
      +   esc(fmtStamp(d.sent_at)) + '</div>'
      + '<div><div style="font-size:11px;font-weight:800;color:#94A3B8;text-transform:uppercase;letter-spacing:.4px;">By</div>'
      +   esc(d.sent_by || '—') + '</div>'
      + '<div><div style="font-size:11px;font-weight:800;color:#94A3B8;text-transform:uppercase;letter-spacing:.4px;">Emailed</div>'
      +   (d.notified ? esc(String(d.emailed)) + ' of ' + people.length : 'not sent') + '</div>'
      /* The same answer as the table's Read column, so opening a package never disagrees
         with the row it was opened from. */
      + '<div><div style="font-size:11px;font-weight:800;color:#94A3B8;text-transform:uppercase;letter-spacing:.4px;">Read</div>'
      +   (!d.notified ? '—'
            : ((d.delivered_count || 0) === 0 ? 'not delivered'
              : esc(String(d.read_count || 0)) + ' of ' + people.length)) + '</div>'
      + '<div><div style="font-size:11px;font-weight:800;color:#94A3B8;text-transform:uppercase;letter-spacing:.4px;">Signed</div>'
      +   doneSlots + ' of ' + totalSlots + '</div>'
      + '</div>';

    if (d.note) {
      h += '<div style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:11px 14px;'
        + 'font-size:13px;color:#334155;margin-bottom:16px;"><strong>Note sent with it:</strong> '
        + esc(d.note) + '</div>';
    }

    h += '<div style="font-size:11px;font-weight:800;color:#64748B;text-transform:uppercase;letter-spacing:.4px;margin-bottom:6px;">Forms in this package</div>';
    h += '<div style="border:1px solid #E5E7EB;border-radius:10px;overflow:hidden;margin-bottom:18px;">';
    forms.forEach(function (f, i) {
      h += '<div style="display:flex;gap:10px;align-items:center;padding:9px 13px;font-size:13px;'
        + (i ? 'border-top:1px solid #F1F5F9;' : '') + '">'
        + '<span style="flex:1;min-width:0;font-weight:600;color:#111827;">' + esc(f.title) + '</span>'
        /* A form withdrawn since the send still belongs in the record of it — saying so
           is the difference between a history and a list of things that happen to exist. */
        + (f.still_here
            ? (f.active ? '' : '<span style="font-size:11px;color:#B45309;background:#FEF3C7;border-radius:999px;padding:1px 8px;">archived</span>')
            : '<span style="font-size:11px;color:#B91C1C;background:#FEE2E2;border-radius:999px;padding:1px 8px;">deleted since</span>')
        + '<span style="font-size:12px;color:#64748B;white-space:nowrap;">' + f.signed + ' signed</span>'
        + '</div>';
    });
    h += '</div>';

    h += '<div style="font-size:11px;font-weight:800;color:#64748B;text-transform:uppercase;letter-spacing:.4px;margin-bottom:6px;">Who it went to</div>';
    h += '<div style="overflow-x:auto;"><table style="width:100%;border-collapse:collapse;font-size:12.5px;">'
      + '<thead><tr style="background:#F9FAFB;">'
      + '<th style="text-align:left;padding:8px 12px;font-size:11px;color:#64748B;text-transform:uppercase;">Person</th>'
      + forms.map(function (f) {
          return '<th style="text-align:left;padding:8px 12px;font-size:11px;color:#64748B;text-transform:uppercase;">' + esc(f.title) + '</th>';
        }).join('')
      + '</tr></thead><tbody>';
    people.forEach(function (p) {
      h += '<tr style="border-top:1px solid #F3F4F6;">'
        + '<td style="padding:9px 12px;"><div style="font-weight:600;color:#111827;">' + esc(p.name || p.email || '—') + '</div>'
        + (p.email ? '<div style="font-size:11px;color:#94A3B8;">' + esc(p.email) + '</div>' : '') + '</td>'
        /* A SIGNED CELL IS THE DOCUMENT. Clicking it opens the completed PDF — the
           returned form is the thing an admin came to this row to look at, and until now
           the only route to it was the Completed tab and a second search. Cells with no
           signature stay inert; there is nothing behind them yet. */
        + (p.forms || []).map(function (f, fi) {
            /* NOT BACK YET → the one control that helps: send THIS form to THIS person
               again. Chasing the whole package because one person's one form went astray
               is how a reminder turns into noise everybody learns to ignore. */
            if (!f.signed_at) {
              var fid = ((d.forms || [])[fi] || {}).id;
              return '<td style="padding:9px 12px;white-space:nowrap;">'
                + ((fid && p.id)
                    ? '<button type="button" class="pkv-again" data-f="' + esc(fid) + '" data-u="' + esc(p.id) + '"'
                      + ' data-t="' + esc(f.form) + '" data-n="' + esc(p.name || p.email || 'them') + '"'
                      + ' title="Send this form to this person again"'
                      + ' style="background:none;border:0;padding:0;font:inherit;color:#1F6FB2;font-weight:700;cursor:pointer;text-decoration:underline;">Send again</button>'
                    : '<span style="color:#94A3B8;">—</span>')
                + '</td>';
            }
            return '<td style="padding:9px 12px;white-space:nowrap;">'
              + (f.file_url
                  ? '<button type="button" class="pkv-open" data-u="' + esc(f.file_url) + '" data-t="' + esc((p.name || '') + ' — ' + f.form) + '"'
                    + ' title="Open the completed form"'
                    + ' style="background:none;border:0;padding:0;font:inherit;color:#16A34A;font-weight:700;cursor:pointer;text-decoration:underline;">'
                    + '✓ ' + esc(fmtStamp(f.signed_at)) + '</button>'
                  /* Signed as a read-and-sign notice: there is no filled PDF, and saying
                     so beats a link that opens a blank form. */
                  : '<span style="color:#16A34A;font-weight:700;" title="Signed as a read-and-sign notice — no filled PDF">✓ ' + esc(fmtStamp(f.signed_at)) + '</span>')
              + '</td>';
          }).join('')
        + '</tr>';
    });
    h += '</tbody></table></div>';
    return h;
  }

  function viewPackage(id) {
    var sheet = openSheet(
      '<div style="font-size:17px;font-weight:800;color:#0F172A;">📦 Package sent</div>'
      + '<div style="font-size:12.5px;color:#64748B;margin-top:2px;">What went out, to whom, and who has signed since.</div>',
      '<div style="padding:26px;text-align:center;color:#94A3B8;">Loading…</div>', true);

    Api.get('/admin/managed-forms/packages/' + id).then(function (r) {
      var d = (r && r.send) || {};
      sheet.body.innerHTML = packageSheetHtml(d);
      sheet.body.querySelectorAll('.pkv-open').forEach(function (b) {
        b.addEventListener('click', function () {
          openPdfPopup(fileUrl(b.getAttribute('data-u')), b.getAttribute('data-t'));
        });
      });
      sheet.body.querySelectorAll('.pkv-again').forEach(function (b) {
        b.addEventListener('click', function () {
          var msg = 'Send “' + b.getAttribute('data-t') + '” to ' + b.getAttribute('data-n') + ' again?';
          Promise.resolve(KT.confirm ? KT.confirm(msg) : confirm(msg)).then(function (ok) {
            if (!ok) { return; }
            b.disabled = true; b.textContent = 'Sending…';
            Api.post('/admin/managed-forms/packages/' + id + '/resend-one', {
              form_id: Number(b.getAttribute('data-f')),
              user_id: Number(b.getAttribute('data-u')),
            }).then(function (r) {
              b.textContent = 'Sent ✓';
              b.style.color = '#16A34A';
              b.style.textDecoration = 'none';
              toast('📤', 'Sent again', (r && r.message) || '', '#16A34A');
            }).catch(function (e) {
              b.disabled = false; b.textContent = 'Send again';
              toast('⚠️', 'Could not send', (e && e.message) || '', '#B91C1C');
            });
          });
        });
      });
      /* One form, one person, one signature: open it straight away. Making somebody hunt
         for the single link on the page is the kind of small friction that makes a
         feature feel unfinished. */
      var only = onlyCompleted(d);
      if (only) { openPdfPopup(fileUrl(only.url), only.title); }
    }).catch(function (e) {
      sheet.body.innerHTML = '<div style="padding:20px;color:#B91C1C;">Could not load: ' + esc(e.message || '') + '</div>';
    });
  }

  function printPackage(id) {
    Api.get('/admin/managed-forms/packages/' + id).then(function (r) {
      var d = (r && r.send) || {};
      /* Printed from a hidden iframe rather than a popup window: a blocker kills
         window.open() that is not a direct click, and the click here is on a menu item
         that has already closed by the time the fetch resolves. */
      var html = '<!doctype html><html><head><meta charset="utf-8"><title>Package sent '
        + esc(fmtStamp(d.sent_at)) + '</title>'
        + '<style>body{font:13px/1.5 system-ui,-apple-system,sans-serif;color:#0F172A;padding:24px;}'
        + 'table{width:100%;border-collapse:collapse;} th,td{text-align:left;}'
        + '@page{margin:14mm;}</style></head><body>'
        + '<h1 style="font-size:19px;margin:0 0 14px;">📦 Package sent</h1>'
        + packageSheetHtml(d)
        + '</body></html>';
      // One print path for phones, the apps and desktop (kt-doc-viewer.js, 2026-11-06).
      if (window.KT && KT.printDoc) { KT.printDoc({ html: html }, { title: 'Package sent' }); return; }
      var f = document.createElement('iframe');
      f.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;';
      document.body.appendChild(f);
      var doc = f.contentDocument;
      doc.open();
      doc.write(html);
      doc.close();
      f.contentWindow.focus();
      f.contentWindow.print();
      // Left in place briefly: removing it during print cancels the job in some browsers.
      setTimeout(function () { f.remove(); }, 60000);
    }).catch(function (e) {
      toast('⚠️', 'Could not print', (e && e.message) || '', '#B91C1C');
    });
  }

  /* The one completed copy, when there is exactly one. */
  function onlyCompleted(d) {
    var hits = [];
    (d.recipients || []).forEach(function (p) {
      (p.forms || []).forEach(function (f) {
        if (f.signed_at && f.file_url) { hits.push({ url: f.file_url, title: (p.name || '') + ' — ' + f.form }); }
      });
    });
    return hits.length === 1 ? hits[0] : null;
  }

  /* pdf-lib, borrowed from the filler rather than loaded a second way. It is already the
     library this screen's forms are written with, and a second copy from a second CDN is
     a second thing to break. */
  function pdfLib() {
    if (window.PDFLib) { return Promise.resolve(window.PDFLib); }
    return new Promise(function (res, rej) {
      var src = 'https://unpkg.com/pdf-lib@1.17.1/dist/pdf-lib.min.js';
      var ex = document.querySelector('script[data-kt-lib="' + src + '"]');
      if (ex) { ex.addEventListener('load', function () { res(window.PDFLib); }); ex.addEventListener('error', rej); return; }
      var sc = document.createElement('script');
      sc.src = src; sc.async = true; sc.setAttribute('data-kt-lib', src);
      sc.onload = function () { res(window.PDFLib); };
      sc.onerror = function () { rej(new Error('Could not load the PDF tools.')); };
      document.head.appendChild(sc);
    });
  }

  /* EVERY COMPLETED FORM IN THE PACKAGE, AS ONE PDF.

     Was a CSV, which was the wrong reading of "download": what a package produces is
     signed documents, and a spreadsheet of dates is not one of them. The completed copies
     are merged client-side with pdf-lib — the host has no PDF library, which is also why
     the filler flattens in the browser — so a package of four forms downloads as one file
     in the order the summary lists them.

     Falls back to the blank forms when nothing has been signed yet, because "download the
     pack so I can print it" is the other real reason to press this. */
  function downloadPackagePdf(r) {
    toast('⬇️', 'Preparing PDF', 'Collecting the forms…', '#1F6080');
    Api.get('/admin/managed-forms/packages/' + r.id).then(function (res) {
      var d = (res && res.send) || {};
      var items = [];
      (d.recipients || []).forEach(function (p) {
        (p.forms || []).forEach(function (f) {
          if (f.signed_at && f.file_url) { items.push(f.file_url); }
        });
      });
      var completed = items.length;
      if (!completed) {
        (d.forms || []).forEach(function (f) { if (f.file_url) { items.push(f.file_url); } });
      }
      if (!items.length) {
        toast('⚠️', 'Nothing to download', 'No files are attached to this package.', '#B45309');
        return;
      }

      return pdfLib().then(function (PDFLib) {
        return PDFLib.PDFDocument.create().then(function (out) {
          var chain = Promise.resolve();
          var added = 0;
          items.forEach(function (u) {
            chain = chain.then(function () {
              return fetch(fileUrl(u)).then(function (resp) {
                if (!resp.ok) { throw new Error('HTTP ' + resp.status); }
                return resp.arrayBuffer();
              }).then(function (buf) {
                return PDFLib.PDFDocument.load(buf, { ignoreEncryption: true });
              }).then(function (src) {
                return out.copyPages(src, src.getPageIndices()).then(function (pages) {
                  pages.forEach(function (pg) { out.addPage(pg); });
                  added++;
                });
              }).catch(function () {
                /* One unreadable file must not lose the other three. Counted, and
                   reported at the end rather than as a popup per failure. */
              });
            });
          });
          return chain.then(function () {
            if (!added) { throw new Error('None of the files could be read.'); }
            return out.save().then(function (bytes) {
              var name = (completed ? 'completed-forms-' : 'forms-') + r.id + '-'
                + String(r.sent_at || '').slice(0, 10) + '.pdf';
              var blob = new Blob([bytes], { type: 'application/pdf' });
              var a = document.createElement('a');
              a.href = URL.createObjectURL(blob);
              a.download = name;
              document.body.appendChild(a);
              a.click();
              setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 30000);
              toast('✅', 'Downloaded', added + ' form(s) in one PDF'
                + (added < items.length ? ' · ' + (items.length - added) + ' could not be read' : '')
                + (completed ? '' : ' — blank copies, nothing signed yet'), '#16A34A');
            });
          });
        });
      });
    }).catch(function (e) {
      toast('⚠️', 'Could not download', (e && e.message) || '', '#B91C1C');
    });
  }

  /* Post the finished copies on — to the agency and back to whoever signed each one. */
  function redeliverPackage(r) {
    var msg = 'Send the ' + (r.signed || 0) + ' completed form(s) again?\n\n'
      + 'Each goes to the agency’s admins and directors, and a copy back to the person who signed it.';
    Promise.resolve(KT.confirm ? KT.confirm(msg) : confirm(msg)).then(function (ok) {
      if (!ok) { return; }
      Api.post('/admin/managed-forms/packages/' + r.id + '/redeliver', {}).then(function (d) {
        toast('📤', 'Sent', (d && d.message) || '', '#16A34A');
      }).catch(function (e) {
        toast('⚠️', 'Could not send', (e && e.message) || '', '#B91C1C');
      });
    });
  }


  function resendPackage(r, el) {
    var who = (r.recipients || []).map(function (p) { return p.name || p.email; }).filter(Boolean);
    var msg = 'Email this package again to ' + (who.length > 3
      ? who.slice(0, 3).join(', ') + ' and ' + (who.length - 3) + ' more'
      : who.join(', ')) + '?\n\nAnyone who has already signed everything in it is skipped.';

    Promise.resolve(KT.confirm ? KT.confirm(msg) : confirm(msg)).then(function (ok) {
      if (!ok) { return; }
      Api.post('/admin/managed-forms/packages/' + r.id + '/resend', {}).then(function (d) {
        toast('📤', 'Sent again', (d && d.message) || '', '#16A34A');
        loadPackageHistory(el);
      }).catch(function (e) {
        toast('⚠️', 'Could not resend', (e && e.message) || '', '#B91C1C');
      });
    });
  }

  function deletePackage(r, el) {
    /* Says exactly what survives. "Delete" on a history row reads like it might undo the
       send, and somebody pressing it deserves to know it does not. */
    var msg = 'Remove this send from the history?\n\nThe forms, the assignments and any '
      + 'signatures stay exactly as they are — this only removes the record that it was sent.';
    Promise.resolve(KT.confirm ? KT.confirm(msg) : confirm(msg)).then(function (ok) {
      if (!ok) { return; }
      Api.delete('/admin/managed-forms/packages/' + r.id).then(function (d) {
        toast('🗑️', 'Removed', (d && d.message) || '', '#B91C1C');
        loadPackageHistory(el);
      }).catch(function (e) {
        toast('⚠️', 'Could not remove', (e && e.message) || '', '#B91C1C');
      });
    });
  }

  /* ───────── REQUEST FILES: the other direction ─────────

     A form package sends a document out for somebody to fill in. This asks for documents
     they already have — an immunization card, both sides of an ID, last year's tax slip —
     which until now happened over email, so "what did we ask for and what is still
     missing" could only be answered by reading a thread.

     A request is a LIST of lines, each with its own description, kind and quantity, and
     the recipient gets a page with one button per line. Everything that arrives is filed
     on their own record, so it shows up in their Documents screen and on their user record
     with no separate place to look. (Anthony, 2026-09-10) */

  var PRI = {
    low:    ['Low', '#64748B', '#F1F5F9', '#E2E8F0'],
    normal: ['Normal', '#1E40AF', '#EFF6FF', '#BFDBFE'],
    high:   ['High', '#B45309', '#FEF3C7', '#FDE68A'],
    urgent: ['Urgent', '#B91C1C', '#FEE2E2', '#FECACA'],
  };
  function priChip(p) {
    var v = PRI[p] || PRI.normal;
    return '<span style="font-size:11px;font-weight:800;color:' + v[1] + ';background:' + v[2]
      + ';border:1px solid ' + v[3] + ';border-radius:999px;padding:2px 9px;white-space:nowrap;">' + v[0] + '</span>';
  }

  function renderFileRequests(body) {
    body.innerHTML =
      '<div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:14px;">'
      +   '<div><div style="font-size:17px;font-weight:800;color:#0F172A;">📥 Request files</div>'
      +   '<div style="font-size:12.5px;color:#64748B;margin-top:2px;">Ask a parent or a staff member for documents. They upload from a link — no password — and everything lands on their record.</div></div>'
      + '<button id="fr-open" type="button" data-kt-iconized="1" style="margin-left:auto;background:linear-gradient(135deg,#0FA3B1,#1F6FB2 60%,#2456A6);color:#fff;border:0;border-radius:10px;padding:11px 20px;font-weight:800;font-size:13.5px;cursor:pointer;">+ Request files</button>'
      + '</div>'
      + '<div id="fr-list"><div style="padding:26px;text-align:center;color:#94A3B8;">Loading…</div></div>';

    body.querySelector('#fr-open').addEventListener('click', function () { openFileRequestDialog(body); });
    loadFileRequests(body.querySelector('#fr-list'));
  }

  function loadFileRequests(el) {
    Api.get('/admin/file-requests').then(function (d) {
      var rows = (d && d.requests) || [];
      var th = function (t) {
        return '<th style="text-align:left;padding:10px 14px;font-size:11px;font-weight:800;color:#64748B;text-transform:uppercase;letter-spacing:.4px;white-space:nowrap;">' + t + '</th>';
      };
      /* Empty, it is still the table with its search box, like every other tab here (2026-11-06, sub-tab filter
         sweep): a plain "nothing yet" panel made this the one tab without the filter field. */
      if (!rows.length) {
        el.innerHTML = '<div style="overflow-x:auto;background:#fff;border:1px solid #E5E7EB;border-radius:12px;">'
          + '<table data-kt-no-kebab="1" data-kt-filter-always="1" style="width:100%;border-collapse:collapse;font-size:13px;">'
          + '<thead><tr style="background:#F9FAFB;">' + th('Requested') + th('From') + th('What') + th('Received') + th('Priority') + th('Due') + th('By') + th('') + '</tr></thead>'
          + '<tbody><tr><td colspan="8" style="padding:30px;text-align:center;color:#64748B;">Nothing requested yet. Use <strong>+ Request files</strong> above.</td></tr></tbody></table></div>';
        return;
      }
      el.innerHTML = '<div style="overflow-x:auto;background:#fff;border:1px solid #E5E7EB;border-radius:12px;">'
        + '<table data-kt-no-kebab="1" data-kt-paginate="25" data-kt-filter-always="1" style="width:100%;border-collapse:collapse;font-size:13px;">'
        + '<thead><tr style="background:#F9FAFB;">'
        +   th('Requested') + th('From') + th('What') + th('Received') + th('Priority') + th('Due') + th('By') + th('')
        + '</tr></thead><tbody>'
        + rows.map(function (r) {
            var pct = r.asked ? r.received / r.asked : -1;
            var got = !r.asked
              ? '<span style="color:#CBD5E1;">—</span>'
              : (r.received >= r.asked
                  ? '<span style="font-size:11px;font-weight:800;color:#166534;background:#DCFCE7;border:1px solid #BBF7D0;border-radius:999px;padding:2px 9px;white-space:nowrap;">✓ All ' + r.asked + '</span>'
                  : '<span style="font-size:11px;font-weight:800;color:' + (r.received ? '#B45309' : '#64748B') + ';background:' + (r.received ? '#FEF3C7' : '#F1F5F9') + ';border:1px solid ' + (r.received ? '#FDE68A' : '#E2E8F0') + ';border-radius:999px;padding:2px 9px;white-space:nowrap;">' + r.received + ' of ' + r.asked + '</span>');
            /* An overdue request says so. A due date that has passed and looks like every
               other due date is a due date nobody acts on. */
            var overdue = r.due_on && r.status !== 'complete' && String(r.due_on).slice(0, 10) < ((window.KT && KT.agencyToday) ? KT.agencyToday() : new Date().toISOString().slice(0, 10));
            return '<tr style="border-top:1px solid #F3F4F6;vertical-align:top;">'
              + '<td data-kt-sort="' + esc(String(r.created_at || '')) + '" style="padding:11px 14px;white-space:nowrap;color:#374151;">' + esc(fmtStamp(r.created_at)) + '</td>'
              + '<td data-kt-sort="' + esc(String(r.person || '').toLowerCase()) + '" style="padding:11px 14px;"><div style="font-weight:600;color:#111827;">' + esc(r.person) + '</div>'
              +   (r.email ? '<div style="font-size:11.5px;color:#94A3B8;">' + esc(r.email) + '</div>' : '') + '</td>'
              + '<td data-kt-sort="' + esc(String(r.items)) + '" style="padding:11px 14px;color:#334155;white-space:nowrap;">' + r.items + ' item' + (r.items === 1 ? '' : 's') + '</td>'
              + '<td data-kt-sort="' + esc(pct.toFixed(4)) + '" style="padding:11px 14px;white-space:nowrap;">' + got + '</td>'
              + '<td data-kt-sort="' + esc(({ urgent: '3', high: '2', normal: '1', low: '0' })[r.priority] || '1') + '" style="padding:11px 14px;white-space:nowrap;">' + priChip(r.priority) + '</td>'
              + '<td data-kt-sort="' + esc(String(r.due_on || '9999')) + '" style="padding:11px 14px;white-space:nowrap;color:' + (overdue ? '#B91C1C;font-weight:700' : '#475569') + ';">'
              +   (r.due_on ? esc(String(r.due_on).slice(0, 10)) + (overdue ? ' · overdue' : '') : '<span style="color:#CBD5E1;">—</span>') + '</td>'
              + '<td data-kt-sort="' + esc(String(r.requested_by || '').toLowerCase()) + '" style="padding:11px 14px;color:#475569;white-space:nowrap;">' + esc(r.requested_by || '—') + '</td>'
              + '<td style="padding:11px 8px;text-align:right;">'
              +   '<button class="fr-kebab" data-id="' + r.id + '" type="button" data-kt-iconized="1" title="Actions" style="width:32px;height:32px;border:1px solid #E5E7EB;background:#fff;border-radius:8px;cursor:pointer;font-size:17px;color:#475569;">⋮</button>'
              + '</td></tr>';
          }).join('')
        + '</tbody></table></div>';

      var byId = {};
      rows.forEach(function (r) { byId[String(r.id)] = r; });
      el.querySelectorAll('.fr-kebab').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
          e.stopPropagation();
          var r = byId[btn.getAttribute('data-id')];
          if (!r) { return; }
          openMenu(btn, function (item) {
            item('👁', 'View files', false, function () { viewFileRequest(r.id); });
            /* THE LINK THE FAMILY WAS SENT (2026-09-17). Anthony: "open link for the
               request files table."

               Until now the only copy of the upload link lived in the email. A parent who
               never got it, lost it, or is standing at the desk with the documents on
               their phone left staff with nothing to hand them - the only move was another
               reminder email and hope.

               It is the SAME link, not a new one, so the copy already in their inbox keeps
               working. It is also a real credential, so fetching it is audited. */
            item('\u{1F517}', 'Open upload link', false, function () { openFileRequestLink(r); });
            if (r.received > 0) {
              item('⬇️', 'Download ' + r.received + ' file(s)', false, function () { downloadFileRequest(r.id); });
            }
            if (r.received < r.asked) {
              item('🔔', 'Send reminder', false, function () { remindFileRequest(r, el); });
            }
            item('🗑', 'Delete request', true, function () { deleteFileRequest(r, el); });
          });
        });
      });

      if (KT.enhanceTables) { KT.enhanceTables(); }
    }).catch(function (e) {
      el.innerHTML = '<div style="padding:24px;color:#B91C1C;">Could not load: ' + esc(e.message || '') + '</div>';
    });
  }

  function frItemsHtml(d) {
    return (d.items || []).map(function (it) {
      var files = it.files || [];
      return '<div style="border:1px solid ' + (it.done ? '#BBF7D0' : '#E2E8F0') + ';background:' + (it.done ? '#F0FDF4' : '#fff')
        + ';border-radius:11px;padding:12px 14px;margin-bottom:9px;">'
        + '<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">'
        +   '<div style="font-weight:700;color:#111827;font-size:13.5px;">' + esc(it.description) + '</div>'
        +   '<span style="font-size:11.5px;color:#64748B;">' + files.length + ' of ' + it.quantity + '</span>'
        +   (it.done ? '<span style="font-size:11px;font-weight:800;color:#166534;">✓ complete</span>' : '')
        + '</div>'
        + (files.length
            ? '<div style="margin-top:8px;display:flex;flex-direction:column;gap:5px;">'
              + files.map(function (f) {
                  /* BOTH VERBS. Somebody checking a document wants to look at it; somebody
                     filing it with a licensing body wants it on disk. Offering only "Open"
                     made the second person right-click and save from a PDF viewer.

                     Both go through /admin/file-requests/{id}/files/{doc}/download rather
                     than the raw /storage path: these are ID documents and immunization
                     cards, and possession of a URL is not authorisation to read one. */
                  return '<div style="display:flex;align-items:center;gap:9px;font-size:12.5px;">'
                    + '<span>' + (/pdf/i.test(f.file_type || '') ? '📄' : /image/i.test(f.file_type || '') ? '🖼️' : '📎') + '</span>'
                    + '<span style="flex:1;min-width:0;color:#334155;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' + esc(f.title) + '</span>'
                    + '<span style="color:#94A3B8;white-space:nowrap;">' + esc(frSize(f.file_size)) + '</span>'
                    + '<button type="button" class="frv-open" data-d="' + esc(f.id) + '" data-t="' + esc(f.title) + '" data-type="' + esc(f.file_type || '') + '"'
                    + ' style="background:none;border:0;padding:0;font:inherit;color:#1F6080;font-weight:700;cursor:pointer;text-decoration:underline;">View</button>'
                    + '<button type="button" class="frv-dl" data-d="' + esc(f.id) + '" data-t="' + esc(f.title) + '"'
                    + ' style="background:none;border:0;padding:0;font:inherit;color:#475569;font-weight:700;cursor:pointer;text-decoration:underline;">Download</button>'
                    + '</div>';
                }).join('')
              + '</div>'
            : '<div style="margin-top:6px;font-size:12.5px;color:#94A3B8;">Nothing sent yet.</div>')
        + '</div>';
    }).join('') || '<div style="color:#94A3B8;font-size:13px;">No items.</div>';
  }

  function frSize(n) {
    n = Number(n) || 0;
    if (n < 1024) { return n + ' B'; }
    if (n < 1048576) { return Math.round(n / 1024) + ' KB'; }
    return (n / 1048576).toFixed(1) + ' MB';
  }

  /**
   * Fetch one requested file through the API, then either show it or save it.
   *
   * Streamed with the bearer token rather than linked at its /storage path — the endpoint
   * checks the document really belongs to this request and that the caller is an admin
   * here. A blob URL then serves both verbs from one download, so viewing and then saving
   * does not fetch somebody's passport twice.
   */
  function frFetchFile(reqId, btn, save) {
    var was = btn.textContent;
    btn.disabled = true;
    btn.textContent = save ? 'Saving…' : 'Opening…';
    /* Opened on the click, before any await — a popup blocker rejects a window.open()
       that is not a direct result of one. Not needed for a save. */
    var inPanel = !save && !!(window.KT && KT.openFile);
    var win = (save || inPanel) ? null : window.open('', '_blank');

    fetch(API_HOST + '/api/v1/admin/file-requests/' + reqId + '/files/' + btn.getAttribute('data-d') + '/download', {
      headers: {
        Authorization: 'Bearer ' + (sessionStorage.getItem('kt_token') || localStorage.getItem('kt_token') || ''),
        'X-Active-Agency-Id': sessionStorage.getItem('kt_active_agency_id') || '',
      },
    }).then(function (r) {
      if (!r.ok) { throw new Error('HTTP ' + r.status); }
      return r.blob();
    }).then(function (blob) {
      var u = URL.createObjectURL(blob);
      if (save) {
        var a = document.createElement('a');
        a.href = u;
        a.download = String(btn.getAttribute('data-t') || 'file').replace(/[^A-Za-z0-9._ -]+/g, '-');
        document.body.appendChild(a);
        a.click();
        a.remove();
      } else if (inPanel) {
        KT.openFile(blob, { title: String(btn.getAttribute('data-t') || 'File'), filename: String(btn.getAttribute('data-t') || 'file'), label: 'Uploaded file' });
      } else if (win) {
        win.location = u;
      } else {
        window.open(u, '_blank');
      }
      setTimeout(function () { URL.revokeObjectURL(u); }, 60000);
    }).catch(function (e) {
      if (win) { win.close(); }
      toast('⚠️', save ? 'Could not download' : 'Could not open', (e && e.message) || '', '#B91C1C');
    }).finally(function () {
      btn.disabled = false;
      btn.textContent = was;
    });
  }

  /* Opens the signed upload page and puts the link on the clipboard, because the two
     things staff actually do with it are "show me" and "send me that so I can text it". */
  async function openFileRequestLink(r) {
    try {
      var res = await Api.get('/admin/file-requests/' + r.id + '/link');
      if (!res || !res.url) { throw new Error('No link came back.'); }

      window.open(res.url, '_blank');
      try { await navigator.clipboard.writeText(res.url); } catch (e) { /* not fatal */ }

      if (KT.toast) {
        KT.toast('\u{1F517}', 'Upload link opened',
          'Copied to the clipboard — valid for ' + (res.expires_days || 21)
            + ' days, for ' + (res.to || 'this family') + '.', '#1F6080');
      }
    } catch (e) {
      if (KT.toast) { KT.toast('⚠️', 'Could not get that link', (e && e.message) || '', '#B91C1C'); }
    }
  }

  function viewFileRequest(id) {
    var sheet = openSheet(
      '<div style="font-size:17px;font-weight:800;color:#0F172A;">📥 Files requested</div>'
      + '<div style="font-size:12.5px;color:#64748B;margin-top:2px;">What was asked for, and what has arrived.</div>',
      '<div style="padding:26px;text-align:center;color:#94A3B8;">Loading…</div>', true);

    Api.get('/admin/file-requests/' + id).then(function (r) {
      var d = (r && r.request) || {};
      sheet.body.innerHTML =
        '<div style="display:flex;flex-wrap:wrap;gap:18px;font-size:13px;color:#334155;margin-bottom:16px;">'
        + '<div><div style="font-size:11px;font-weight:800;color:#94A3B8;text-transform:uppercase;letter-spacing:.4px;">From</div>' + esc(d.person || '—') + '</div>'
        + '<div><div style="font-size:11px;font-weight:800;color:#94A3B8;text-transform:uppercase;letter-spacing:.4px;">Requested by</div>' + esc(d.requested_by || '—') + '</div>'
        + '<div><div style="font-size:11px;font-weight:800;color:#94A3B8;text-transform:uppercase;letter-spacing:.4px;">Priority</div>' + priChip(d.priority) + '</div>'
        + '<div><div style="font-size:11px;font-weight:800;color:#94A3B8;text-transform:uppercase;letter-spacing:.4px;">Due</div>' + (d.due_on ? esc(String(d.due_on).slice(0, 10)) : '—') + '</div>'
        + '<div><div style="font-size:11px;font-weight:800;color:#94A3B8;text-transform:uppercase;letter-spacing:.4px;">Received</div>' + (d.received || 0) + ' of ' + (d.asked || 0) + '</div>'
        + '</div>'
        + (d.note ? '<div style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:11px 14px;font-size:13px;color:#334155;margin-bottom:16px;"><strong>Note:</strong> ' + esc(d.note) + '</div>' : '')
        + frItemsHtml(d);

      sheet.body.querySelectorAll('.frv-open').forEach(function (b) {
        b.addEventListener('click', function () { frFetchFile(id, b, false); });
      });
      sheet.body.querySelectorAll('.frv-dl').forEach(function (b) {
        b.addEventListener('click', function () { frFetchFile(id, b, true); });
      });
    }).catch(function (e) {
      sheet.body.innerHTML = '<div style="padding:20px;color:#B91C1C;">Could not load: ' + esc(e.message || '') + '</div>';
    });
  }

  /* Every file this person sent, one after another. Mixed types (a PDF and two photos)
     cannot be merged into one document, so they arrive as separate downloads — spaced out,
     because a browser treats six at once as a popup storm and blocks most of them. */
  function downloadFileRequest(id) {
    Api.get('/admin/file-requests/' + id).then(function (r) {
      var d = (r && r.request) || {};
      var files = [];
      (d.items || []).forEach(function (it) { (it.files || []).forEach(function (f) { files.push(f); }); });
      if (!files.length) {
        toast('⚠️', 'Nothing to download', 'No files have been sent yet.', '#B45309');
        return;
      }
      toast('⬇️', 'Downloading', files.length + ' file(s)…', '#1F6080');
      /* One at a time, through the authorised route, and SEQUENTIALLY — six parallel
         saves read as a popup storm and a browser blocks most of them. */
      var chain = Promise.resolve();
      var ok = 0;
      files.forEach(function (f) {
        chain = chain.then(function () {
          return fetch(API_HOST + '/api/v1/admin/file-requests/' + id + '/files/' + f.id + '/download', {
            headers: {
              Authorization: 'Bearer ' + (sessionStorage.getItem('kt_token') || localStorage.getItem('kt_token') || ''),
              'X-Active-Agency-Id': sessionStorage.getItem('kt_active_agency_id') || '',
            },
          }).then(function (r) {
            if (!r.ok) { throw new Error('HTTP ' + r.status); }
            return r.blob();
          }).then(function (blob) {
            var u = URL.createObjectURL(blob);
            var a = document.createElement('a');
            a.href = u;
            a.download = String(f.title || 'file').replace(/[^A-Za-z0-9._ -]+/g, '-');
            document.body.appendChild(a);
            a.click();
            a.remove();
            ok++;
            setTimeout(function () { URL.revokeObjectURL(u); }, 60000);
          }).catch(function () {
            /* One unreadable file must not lose the rest; counted and reported at the end. */
          });
        });
      });
      return chain.then(function () {
        if (ok < files.length) {
          toast('⚠️', 'Some files failed', ok + ' of ' + files.length + ' downloaded.', '#B45309');
        }
      });
    }).catch(function (e) {
      toast('⚠️', 'Could not download', (e && e.message) || '', '#B91C1C');
    });
  }

  function remindFileRequest(r, el) {
    var msg = 'Send ' + (r.person || 'them') + ' a reminder about the '
      + (r.asked - r.received) + ' item(s) still outstanding?';
    Promise.resolve(KT.confirm ? KT.confirm(msg) : confirm(msg)).then(function (ok) {
      if (!ok) { return; }
      Api.post('/admin/file-requests/' + r.id + '/remind', {}).then(function (d) {
        toast('🔔', 'Reminder sent', (d && d.message) || '', '#16A34A');
        loadFileRequests(el);
      }).catch(function (e) {
        toast('⚠️', 'Could not send', (e && e.message) || '', '#B91C1C');
      });
    });
  }

  function deleteFileRequest(r, el) {
    /* Says what survives. Deleting the ASK must not read as deleting the documents
       somebody has already handed over in good faith. */
    var msg = 'Delete this request?\n\nAny files ' + (r.person || 'they') + ' already sent stay on their record — '
      + 'only the request itself is removed.';
    Promise.resolve(KT.confirm ? KT.confirm(msg) : confirm(msg)).then(function (ok) {
      if (!ok) { return; }
      Api.delete('/admin/file-requests/' + r.id).then(function (d) {
        toast('🗑️', 'Deleted', (d && d.message) || '', '#B91C1C');
        loadFileRequests(el);
      }).catch(function (e) {
        toast('⚠️', 'Could not delete', (e && e.message) || '', '#B91C1C');
      });
    });
  }

  /* The ask itself. Recipient, priority, due date, note, and the list of what is wanted. */
  function openFileRequestDialog(hostBody) {
    var LBL2 = 'display:block;font-size:11.5px;font-weight:800;color:#64748B;text-transform:uppercase;letter-spacing:.4px;margin-bottom:5px;';
    var IN = 'width:100%;padding:9px 12px;border:1.5px solid #E2E8F0;border-radius:10px;font-size:13.5px;box-sizing:border-box;font-family:inherit;';

    var sheet = openSheet(
      '<div style="font-size:17px;font-weight:800;color:#0F172A;">📥 Request files</div>'
      + '<div style="font-size:12.5px;color:#64748B;margin-top:2px;">They get one email with a link, and a button for each thing you ask for.</div>',
      '<div style="display:grid;gap:14px;">'
      + '<div><label style="' + LBL2 + '">Ask</label>'
      +   '<select id="fr-user" style="' + IN + 'background:#fff;"><option value="">Loading people…</option></select>'
      +   '<div style="font-size:12px;color:#64748B;margin-top:6px;">…or type an address instead</div>'
      +   '<input id="fr-email" type="email" placeholder="name@example.com" style="' + IN + 'margin-top:4px;"></div>'
      + '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">'
      +   '<div><label style="' + LBL2 + '">Priority</label><select id="fr-pri" style="' + IN + 'background:#fff;">'
      +     '<option value="low">Low</option><option value="normal" selected>Normal</option>'
      +     '<option value="high">High</option><option value="urgent">Urgent</option></select></div>'
      +   '<div><label style="' + LBL2 + '">Needed by</label><input id="fr-due" type="date" style="' + IN + '"></div>'
      + '</div>'
      + '<div><label style="' + LBL2 + '">Note (optional)</label>'
      +   '<textarea id="fr-note" rows="2" placeholder="Anything they should know — where to find it, why you need it…" style="' + IN + 'resize:vertical;"></textarea></div>'
      + '<div><div style="display:flex;align-items:center;gap:10px;margin-bottom:6px;">'
      +   '<label style="' + LBL2 + 'margin:0;">What do you need?</label>'
      +   '<button id="fr-add" type="button" style="margin-left:auto;background:#fff;border:1.5px solid #BFDBFE;color:#1F6FB2;border-radius:9px;padding:6px 13px;font-size:12.5px;font-weight:800;cursor:pointer;">+ Add another</button>'
      + '</div><div id="fr-items"></div></div>'
      + '<div id="fr-msg" style="font-size:13px;color:#B91C1C;min-height:18px;"></div>'
      + '<div style="display:flex;gap:10px;justify-content:flex-end;border-top:1px solid #EEF2F7;padding-top:14px;">'
      +   '<label style="display:flex;align-items:center;gap:8px;margin-right:auto;font-size:13px;font-weight:600;color:#334155;cursor:pointer;">'
      +     '<input id="fr-notify" type="checkbox" checked style="width:17px;height:17px;accent-color:#1F6080;"> Email them now</label>'
      +   '<button id="fr-send" type="button" style="background:#1F6080;border:0;color:#fff;border-radius:10px;padding:11px 24px;font-size:14px;font-weight:800;cursor:pointer;">Send request</button>'
      + '</div></div>');

    var items = [{ description: '', kind: 'any', quantity: 1 }];
    var itemsEl = sheet.body.querySelector('#fr-items');

    function paintItems() {
      itemsEl.innerHTML = items.map(function (it, i) {
        return '<div style="display:grid;grid-template-columns:1fr 130px 78px 34px;gap:8px;align-items:center;margin-bottom:8px;">'
          + '<input class="fri-d" data-i="' + i + '" placeholder="e.g. Immunization card" value="' + esc(it.description) + '" style="' + IN + '">'
          + '<select class="fri-k" data-i="' + i + '" style="' + IN + 'background:#fff;">'
          +   ['any:Any file', 'pdf:PDF', 'image:Photo/scan', 'document:Word doc'].map(function (o) {
                var p = o.split(':');
                return '<option value="' + p[0] + '"' + (it.kind === p[0] ? ' selected' : '') + '>' + p[1] + '</option>';
              }).join('')
          + '</select>'
          + '<input class="fri-q" data-i="' + i + '" type="number" min="1" max="20" value="' + esc(it.quantity) + '" title="How many files" style="' + IN + '">'
          + (items.length > 1
              ? '<button class="fri-x" data-i="' + i + '" type="button" title="Remove" style="background:none;border:0;color:#DC2626;font-size:16px;cursor:pointer;">✕</button>'
              : '<span></span>')
          + '</div>';
      }).join('');

      itemsEl.querySelectorAll('.fri-d').forEach(function (b) {
        b.addEventListener('input', function () { items[+b.getAttribute('data-i')].description = b.value; });
      });
      itemsEl.querySelectorAll('.fri-k').forEach(function (b) {
        b.addEventListener('change', function () { items[+b.getAttribute('data-i')].kind = b.value; });
      });
      itemsEl.querySelectorAll('.fri-q').forEach(function (b) {
        b.addEventListener('input', function () { items[+b.getAttribute('data-i')].quantity = Math.max(1, parseInt(b.value, 10) || 1); });
      });
      itemsEl.querySelectorAll('.fri-x').forEach(function (b) {
        b.addEventListener('click', function () { items.splice(+b.getAttribute('data-i'), 1); paintItems(); });
      });
    }
    paintItems();
    sheet.body.querySelector('#fr-add').addEventListener('click', function () {
      items.push({ description: '', kind: 'any', quantity: 1 });
      paintItems();
    });

    /* The picker only ever offers this agency's people — /admin/users is scoped
       server-side — and the typed address is re-checked there too. */
    Api.get('/admin/users').then(function (d) {
      var people = (d && (d.users || d.data)) || [];
      var sel = sheet.body.querySelector('#fr-user');
      sel.innerHTML = '<option value="">— choose a person —</option>'
        + people.map(function (u) {
            var nm = ((u.first_name || '') + ' ' + (u.last_name || '')).trim() || u.email || ('#' + u.id);
            return '<option value="' + u.id + '">' + esc(nm) + (u.email ? ' · ' + esc(u.email) : '') + '</option>';
          }).join('');
    }).catch(function () {
      sheet.body.querySelector('#fr-user').innerHTML = '<option value="">Could not load people — type an address instead</option>';
    });

    sheet.body.querySelector('#fr-send').addEventListener('click', function () {
      var msg = sheet.body.querySelector('#fr-msg');
      var clean = items.filter(function (i) { return (i.description || '').trim(); });
      if (!clean.length) { msg.textContent = 'Add at least one thing you need.'; return; }
      var uid = sheet.body.querySelector('#fr-user').value;
      var email = (sheet.body.querySelector('#fr-email').value || '').trim();
      if (!uid && !email) { msg.textContent = 'Choose a person, or type an address.'; return; }

      var btn = sheet.body.querySelector('#fr-send');
      btn.disabled = true; btn.textContent = 'Sending…';
      msg.style.color = '#64748B'; msg.textContent = '';

      Api.post('/admin/file-requests', {
        user_id: uid ? Number(uid) : null,
        email: email || null,
        priority: sheet.body.querySelector('#fr-pri').value,
        due_on: sheet.body.querySelector('#fr-due').value || null,
        note: (sheet.body.querySelector('#fr-note').value || '').trim() || null,
        notify: sheet.body.querySelector('#fr-notify').checked,
        items: clean.map(function (i) {
          return { description: i.description.trim(), kind: i.kind, quantity: i.quantity };
        }),
      }).then(function (r) {
        sheet.overlay.remove();
        toast('📥', 'Requested', (r && r.message) || '', '#16A34A');
        if (hostBody) { loadFileRequests(hostBody.querySelector('#fr-list')); }
      }).catch(function (e) {
        btn.disabled = false; btn.textContent = 'Send request';
        msg.style.color = '#B91C1C';
        msg.textContent = (e && e.message) || 'Could not send that request.';
      });
    });
  }

  /** The send dialog. Forms as a TICKABLE TABLE, people picked or typed. */
  function openPackageDialog(hostBody) {
    var stale = document.getElementById('pk-ov');
    if (stale && stale.parentNode) stale.parentNode.removeChild(stale);

    var ov = document.createElement('div');
    ov.id = 'pk-ov';
    ov.className = 'kt-scrim';
    ov.setAttribute('data-no-modal-guard', '1');
    ov.style.cssText = 'position:fixed;inset:0;z-index:2147479000;display:flex;align-items:flex-start;'
      + 'justify-content:center;padding:20px;overflow-y:auto;background:rgba(8,20,40,.55);';
    var card = document.createElement('div');
    card.style.cssText = 'background:#fff;border-radius:16px;max-width:760px;width:100%;margin:auto;'
      + 'box-shadow:0 30px 80px -20px rgba(8,20,40,.6);overflow:hidden;';
    ov.appendChild(card);

    card.innerHTML =
      '<div style="padding:18px 22px;border-bottom:1px solid #EEF2F7;display:flex;align-items:center;gap:12px;">'
      +   '<div style="min-width:0;"><div style="font-size:17px;font-weight:800;color:#0F172A;">📦 Send multiple forms</div>'
      +   '<div style="font-size:12.5px;color:#64748B;margin-top:2px;">Everyone chosen is assigned every form ticked, and gets one email listing them all.</div></div>'
      +   '<button id="pk-x" type="button" aria-label="Close" data-kt-iconized="1" style="margin-left:auto;background:#F1F5F9;border:0;border-radius:9px;width:34px;height:34px;font-size:17px;cursor:pointer;color:#475569;">✕</button>'
      + '</div>'
      + '<div style="padding:18px 22px;max-height:min(70vh,720px);overflow-y:auto;">'
      +   '<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:8px;">'
      +     '<span style="' + LBL + 'margin:0;">Forms in this package</span>'
      +     '<button id="pk-upload" type="button" data-kt-iconized="1" style="margin-left:auto;background:#fff;border:1.5px solid #BFDBFE;color:#1F6FB2;border-radius:9px;padding:6px 13px;font-size:12.5px;font-weight:800;cursor:pointer;">+ Upload a form</button>'
      +   '</div>'
      +   '<div id="pk-forms" style="border:1.5px solid #E2E8F0;border-radius:12px;overflow:hidden;margin-bottom:6px;">'
      +     '<div style="padding:18px;text-align:center;color:#94A3B8;font-size:13px;">Loading forms…</div>'
      +   '</div>'
      +   '<div id="pk-fcount" style="font-size:12.5px;color:#64748B;margin-bottom:16px;">No forms chosen yet.</div>'
      +   peopleBlockHtml('pk', 'Everyone you tick here receives every form above.')
      +   '<div style="' + LBL + '">Or type email addresses</div>'
      +   '<input id="pk-emails" type="text" placeholder="anne@example.com, ben@example.com" style="' + FIELD + 'margin-bottom:4px;">'
      +   '<div style="font-size:12.5px;color:#64748B;line-height:1.5;margin-bottom:16px;">Separate with commas. Each address must already have an account here — a form is signed while signed in, so there is nowhere to put a signature for an address with nobody behind it. Anything unrecognised is reported back, never silently dropped.</div>'
      +   '<div style="' + LBL + '">Add a note (optional)</div>'
      +   '<textarea id="pk-note" rows="2" placeholder="e.g. Please complete these before Monday." style="' + FIELD + 'resize:vertical;margin-bottom:14px;"></textarea>'
      +   toggleCardHtml('pk-notify', 'Email them now', 'Sends one email listing the forms, with a link to sign them. Untick to assign quietly — they will still see the forms in the portal.', true)
      + '</div>'
      + '<div style="padding:14px 22px;border-top:1px solid #EEF2F7;display:flex;gap:10px;align-items:center;flex-wrap:wrap;background:#FCFDFE;">'
      +   '<button id="pk-send" type="button" style="background:#1F6080;border:none;color:#fff;border-radius:10px;padding:11px 24px;font-size:14px;font-weight:800;cursor:pointer;">Send package</button>'
      +   '<button id="pk-cancel" type="button" style="background:#F1F5F9;border:1px solid #CBD5E1;color:#334155;border-radius:10px;padding:11px 18px;font-size:13.5px;font-weight:700;cursor:pointer;">Cancel</button>'
      +   '<span id="pk-out" style="font-size:13px;"></span>'
      + '</div>';

    document.body.appendChild(ov);

    var chosenForms = {};
    var listEl = ov.querySelector('#pk-forms');
    var countEl = ov.querySelector('#pk-fcount');
    var out = ov.querySelector('#pk-out');
    var close = function () { if (ov.parentNode) ov.parentNode.removeChild(ov); };
    ov.querySelector('#pk-x').addEventListener('click', close);
    ov.querySelector('#pk-cancel').addEventListener('click', close);

    function say(msg, bad) { out.style.color = bad ? '#B91C1C' : '#15803D'; out.textContent = msg; }
    function paintCount() {
      var n = Object.keys(chosenForms).length;
      countEl.textContent = n === 0 ? 'No forms chosen yet.' : (n === 1 ? '1 form chosen.' : n + ' forms chosen.');
      countEl.style.color = n ? '#1E40AF' : '#64748B';
    }

    Api.get('/admin/managed-forms').then(function (d) {
      /* Only ACTIVE forms — an archived one still resolves, and putting it in a package
         would assign paperwork nobody intends to collect. */
      var forms = ((d && d.forms) || []).filter(function (f) { return f.active !== false && f.active !== 0; });
      if (!forms.length) {
        listEl.innerHTML = '<div style="padding:20px;text-align:center;color:#64748B;font-size:13px;">No active forms. Upload one first.</div>';
        return;
      }
      /* A TABLE with real tick boxes, not a row of switches: these are several
         independent choices out of a list, which is exactly what a checkbox column means.
         A toggle reads as "turn this feature on" and gives no column to scan down. */
      listEl.innerHTML = '<table style="width:100%;border-collapse:collapse;font-size:13px;">'
        + '<thead><tr style="background:#F8FAFC;">'
        +   '<th style="width:42px;padding:9px 0 9px 14px;"><input type="checkbox" id="pk-all" title="Choose all" style="width:16px;height:16px;accent-color:#1F6080;cursor:pointer;"></th>'
        +   '<th style="text-align:left;padding:9px 10px;font-size:11px;font-weight:800;color:#64748B;text-transform:uppercase;letter-spacing:.4px;">Form</th>'
        +   '<th style="text-align:left;padding:9px 10px;font-size:11px;font-weight:800;color:#64748B;text-transform:uppercase;letter-spacing:.4px;white-space:nowrap;">What they do</th>'
        + '</tr></thead><tbody>'
        + forms.map(function (f) {
            var desc = (f.description || '').trim();
            /* What the RECIPIENT gets. A list of titles cannot tell the two apart, so a
               package of "forms to fill in" could quietly contain one nobody can type into. */
            var kind = f.fillable
              ? '<span style="display:inline-block;font-size:10.5px;font-weight:800;color:#0F766E;background:#ECFDF5;border:1px solid #A7F3D0;border-radius:999px;padding:2px 8px;white-space:nowrap;">📝 Fill &amp; sign</span>'
              : '<span style="display:inline-block;font-size:10.5px;font-weight:800;color:#475569;background:#F1F5F9;border:1px solid #E2E8F0;border-radius:999px;padding:2px 8px;white-space:nowrap;">✍️ Sign only</span>';
            return '<tr class="pk-row" data-id="' + f.id + '" style="border-top:1px solid #F1F5F9;cursor:pointer;">'
              + '<td style="padding:10px 0 10px 14px;"><input type="checkbox" class="pk-f" data-id="' + f.id + '" style="width:16px;height:16px;accent-color:#1F6080;cursor:pointer;"></td>'
              + '<td style="padding:10px;"><div style="font-weight:700;color:#0F172A;">' + esc(f.title) + '</div>'
              +   (desc ? '<div style="font-size:12.5px;color:#64748B;margin-top:2px;line-height:1.45;">' + esc(desc) + '</div>' : '') + '</td>'
              + '<td style="padding:10px;">' + kind + '</td></tr>';
          }).join('')
        + '</tbody></table>';

      function setRow(c) {
        var id = c.getAttribute('data-id');
        if (c.checked) { chosenForms[id] = true; } else { delete chosenForms[id]; }
        var tr = c.closest('tr'); if (tr) tr.style.background = c.checked ? '#F0F9FF' : '';
      }
      listEl.querySelectorAll('.pk-f').forEach(function (c) {
        c.addEventListener('change', function () { setRow(c); paintCount(); });
      });
      // The whole row is the target — a 16px box is a poor thing to aim at.
      listEl.querySelectorAll('.pk-row').forEach(function (tr) {
        tr.addEventListener('click', function (e) {
          if (e.target && e.target.classList && e.target.classList.contains('pk-f')) return;
          var c = tr.querySelector('.pk-f'); c.checked = !c.checked; setRow(c); paintCount();
        });
      });
      var all = listEl.querySelector('#pk-all');
      all.addEventListener('click', function (e) { e.stopPropagation(); });
      all.addEventListener('change', function () {
        listEl.querySelectorAll('.pk-f').forEach(function (c) { c.checked = all.checked; setRow(c); });
        paintCount();
      });

      if (PK_RESUME) {
        var want = PK_RESUME; PK_RESUME = null;
        listEl.querySelectorAll('.pk-f').forEach(function (c, i) {
          var id = c.getAttribute('data-id');
          if (want.ids.indexOf(id) !== -1 || (want.tickNewest && i === 0)) { c.checked = true; setRow(c); }
        });
        paintCount();
      }
    }).catch(function (e) {
      listEl.innerHTML = '<div style="padding:18px;color:#B91C1C;font-size:13px;">Could not load forms: ' + esc(e.message || '') + '</div>';
    });

    var picker = attachPeoplePicker(ov, {
      toggle: '#pk-rtoggle', panel: '#pk-rpicker', list: '#pk-rlist',
      search: '#pk-rsearch', count: '#pk-rcount'
    }, []);

    ov.querySelector('#pk-upload').addEventListener('click', function () {
      /* Hand off to the LIBRARY's upload dialog rather than building a second one: it owns
         the fillable toggle, the audiences and the people picker, and two upload forms
         would drift apart the moment either changed. */
      PK_RESUME = { ids: Object.keys(chosenForms), tickNewest: true };
      close();
      var libTab = document.querySelector('.fm-tab[data-t="library"]');
      if (libTab) { libTab.click(); }
      setTimeout(function () {
        var open = [].slice.call(document.querySelectorAll('button')).filter(function (b) {
          return /upload a form/i.test(b.textContent || '');
        })[0];
        if (open) { open.click(); }
      }, 500);
    });

    var notifyBox = ov.querySelector('#pk-notify');
    ov.querySelector('#pk-send').addEventListener('click', function () {
      var btn = this;
      var formIds = Object.keys(chosenForms).map(Number);
      var userIds = picker.ids().map(Number);
      var emails = (ov.querySelector('#pk-emails').value || '')
        .split(/[,;\s]+/).map(function (x) { return x.trim(); }).filter(Boolean);

      // Each half named separately — "nothing happened" is the least useful thing to say.
      if (!formIds.length) { say('Tick at least one form to send.', true); return; }
      if (!userIds.length && !emails.length) { say('Choose people, or type an email address.', true); return; }

      btn.disabled = true; say('Sending…', false);
      var choice = btn.getAttribute('data-aud') || null;
      btn.removeAttribute('data-aud');
      var oldAsk = ov.querySelector('#pk-narrow'); if (oldAsk) oldAsk.remove();
      Api.post('/admin/managed-forms/bulk-assign', {
        form_ids: formIds, user_ids: userIds, emails: emails,
        notify: !notifyBox || notifyBox.checked,
        note: (ov.querySelector('#pk-note').value || '').trim() || null,
        audience_choice: choice,
        centre_id: (FM_DIR && FM_CENTRE) ? FM_CENTRE : undefined
      }).then(function (r) {
        btn.disabled = false;
        var un = (r && r.unmatched) || [];
        if (un.length) {
          /* Sent for the rest, and SAID so for the ones it could not reach. Closing on a
             success toast here would be a quiet lie about who was written to. */
          say((r.message || 'Sent.') + ' No account for: ' + un.join(', '), true);
          if (hostBody) loadPackageHistory(hostBody.querySelector('#pk-history'));
          return;
        }
        toast('📦', 'Package sent', (r && r.message) || '');
        close();
        if (hostBody) loadPackageHistory(hostBody.querySelector('#pk-history'));
      }).catch(function (e) {
        btn.disabled = false;
        /* ASK BEFORE NARROWING (2026-10-20). Naming people on a form that is open to a
           role makes it theirs alone - that took the daily sleep chart away from every
           provider. The server stops and lists those forms; the admin picks. */
        if (e && e.status === 409 && e.data && e.data.code === 'would_narrow') {
          say('', false);
          var roleWord = function (r) { return ({ educator: 'educators', guardian: 'parents', centre_director: 'directors', agency_admin: 'admins' })[r] || (String(r).replace(/_/g, ' ') + 's'); };
          var rows = (e.data.forms || []).map(function (f) {
            var who = (f.audiences || []).map(roleWord).join(' & ');
            return '<li style="margin:2px 0;"><b>' + esc(f.title) + '</b> - open to all ' + esc(who) + (f.people != null ? ' (' + f.people + ' people)' : '') + '</li>';
          }).join('');
          var ask = document.createElement('div');
          ask.id = 'pk-narrow';
          ask.setAttribute('role', 'alert');
          ask.style.cssText = 'margin:10px 0;padding:12px 14px;border:1.5px solid #F59E0B;background:#FFFBEB;border-radius:12px;color:#78350F;font-size:13px;line-height:1.45;';
          ask.innerHTML = '<div style="font-weight:800;margin-bottom:4px;">⚠️ These forms are open to everyone in a role</div>'
            + '<ul style="margin:4px 0 8px 18px;padding:0;">' + rows + '</ul>'
            + '<div style="margin-bottom:10px;">Sending them to the people you picked can make them <b>only</b> theirs, and everyone else loses access.</div>'
            + '<div style="display:flex;flex-wrap:wrap;gap:8px;">'
            + '<button type="button" data-c="keep" style="border:0;border-radius:9px;padding:8px 12px;font-weight:800;cursor:pointer;background:#0F766E;color:#fff;">Keep everyone + add these people</button>'
            + '<button type="button" data-c="narrow" style="border:1.5px solid #B45309;border-radius:9px;padding:8px 12px;font-weight:800;cursor:pointer;background:#fff;color:#92400E;">Only the people I picked</button>'
            + '</div>';
          btn.parentNode.insertBefore(ask, btn);
          [].forEach.call(ask.querySelectorAll('button[data-c]'), function (b) {
            b.addEventListener('click', function () {
              btn.setAttribute('data-aud', b.getAttribute('data-c'));
              btn.click();
            });
          });
          return;
        }
        /* The server's message already NAMES the addresses it could not place, so
           appending the list again read as "ghost@nowhere.test ... (ghost@nowhere.test)".
           Only add it when the message did not say it. */
        var msg = (e && e.message) || 'Could not send that package.';
        var un = (e && e.data && e.data.unmatched) || [];
        var missing = un.filter(function (a) { return msg.indexOf(a) === -1; });
        say(missing.length ? (msg + ' (' + missing.join(', ') + ')') : msg, true);
      });
    });
  }

  /* ───────── LIBRARY: upload + list ───────── */
  var FIELD = 'width:100%;padding:10px 12px;border:1.5px solid #E2E8F0;border-radius:10px;font-size:14px;box-sizing:border-box;background:#fff;color:#0F172A;font-family:inherit;';
  var LBL = 'display:block;font-size:12px;font-weight:800;color:#475569;text-transform:uppercase;letter-spacing:.3px;margin:0 0 6px;';
  function renderLibrary(body) {
    // The upload panel is PORTALED to <body> further down, so that the scrim covers
    // the sidebar and top bar instead of sliding under them. Its listeners survive
    // the move — but they must not assume the panel is still inside #fm-body,
    // because after the move it is not. Every fq() for a field then
    // returned null: choosing a file threw before it could show the name, and
    // Upload did nothing at all, throwing on the first field it touched. Look
    // inside the container first, then anywhere in the document — the ids are
    // unique and any stale overlay is removed above.
    function fq(sel) { return body.querySelector(sel) || document.querySelector(sel); }
    function fqa(sel) { var n = body.querySelectorAll(sel); return n.length ? n : document.querySelectorAll(sel); }
    // The dialog now lives in <body>, so a re-render cannot dispose of it implicitly.
    var _stale = document.getElementById('fm-upload-ov');
    if (_stale && _stale.parentNode) _stale.parentNode.removeChild(_stale);

    body.innerHTML =
      '<div class="kt-card" style="background:#fff;border:1px solid #E7EBF0;border-radius:16px;padding:22px 24px;margin-bottom:18px;box-shadow:0 1px 4px rgba(15,23,42,.05);">'
      + '<div style="font-weight:800;font-size:15px;margin:0 0 4px;color:#0F172A;">⬆️ Upload a new form</div>'
      + '<div style="font-size:12.5px;color:#94A3B8;margin-bottom:18px;">Add a PDF, choose who signs it, then assign.</div>'
      + '<div style="display:flex;flex-direction:column;gap:16px;">'
      // Title
      + '<div><label for="fm-title" style="' + LBL + '">Form title</label>'
      + '<input id="fm-title" placeholder="e.g. Consent to photograph" style="' + FIELD + '"></div>'
      // Description
      + '<div><label for="fm-desc" style="' + LBL + '">Description</label>'
      + '<textarea id="fm-desc" placeholder="A short note about this form" rows="2" style="' + FIELD + 'resize:vertical;min-height:52px;"></textarea></div>'
      // Audience chips
      + '<div><label style="' + LBL + '">Who must sign it?</label>'
      + '<div style="display:flex;gap:10px;flex-wrap:wrap;">'
      + AUD.map(function (a) {
          return '<label class="fm-audchip" style="display:inline-flex;align-items:center;gap:8px;font-size:13.5px;font-weight:600;color:#334155;cursor:pointer;border:1.5px solid #E2E8F0;border-radius:999px;padding:8px 14px;user-select:none;transition:all .12s;">'
            + '<input type="checkbox" class="fm-aud" value="' + a[0] + '" style="accent-color:#1F6FB2;width:16px;height:16px;margin:0;">'
            + '<span>' + a[2] + ' ' + a[1] + '</span></label>';
        }).join('')
      + '</div></div>'
      // File
      + '<div><label style="' + LBL + '">PDF file</label>'
      + '<label id="fm-drop" for="fm-file" style="display:flex;align-items:center;gap:12px;border:1.5px dashed #CBD5E1;border-radius:10px;padding:14px 16px;cursor:pointer;background:#F8FAFC;transition:all .12s;">'
      + '<span style="font-size:22px;line-height:1;">📄</span>'
      + '<span id="fm-fname" style="font-size:13.5px;color:#64748B;font-weight:600;">Choose a PDF…</span>'
      + '<span style="margin-left:auto;font-size:12px;font-weight:800;color:#1F6FB2;border:1.5px solid #BFDBFE;background:#EFF6FF;border-radius:8px;padding:6px 12px;">Browse</span>'
      + '</label>'
      + '<input id="fm-file" type="file" accept="application/pdf" style="position:absolute;width:1px;height:1px;opacity:0;overflow:hidden;"></div>'
      // Fill-and-sign toggle — PER FORM, not a global behaviour. Only makes sense
      // for a PDF that was authored with real form fields; a read-and-sign notice
      // should stay read-and-sign.
      // Named recipients. Role audiences reach EVERY parent or educator; often the
      // real need is narrower — this consent for these three families. Both work
      // together: a form reaches you if your role matches OR you are named here.
      + '<div style="border:1.5px solid #E2E8F0;border-radius:12px;padding:13px 15px;margin-bottom:16px;">'
      + '<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">'
      + '<span style="font-weight:800;font-size:13.5px;color:#0F172A;">Or send to specific people</span>'
      + '<span id="fm-rcount" style="font-size:12px;font-weight:800;color:#1E40AF;background:#EFF6FF;border:1px solid #BFDBFE;border-radius:999px;padding:2px 10px;">none selected</span>'
      + '<button id="fm-rtoggle" type="button" data-kt-iconized="1" style="margin-left:auto;background:#fff;border:1.5px solid #CBD5E1;color:#1F6080;border-radius:9px;padding:7px 14px;font-size:12.5px;font-weight:800;cursor:pointer;">Choose people</button>'
      + '</div>'
      + '<div style="font-size:12.5px;color:#64748B;line-height:1.5;margin-top:4px;">Leave empty to use the audiences above. Pick people to send it only to them.</div>'
      + '<div id="fm-rpicker" style="display:none;margin-top:11px;">'
      + '<input id="fm-rsearch" type="text" placeholder="Search by name or email…" style="width:100%;box-sizing:border-box;padding:9px 11px;border:1.5px solid #E2E8F0;border-radius:9px;font-size:13.5px;margin-bottom:8px;">'
      + '<div id="fm-rlist" style="max-height:230px;overflow-y:auto;border:1px solid #EEF2F7;border-radius:9px;"></div>'
      + '</div></div>'
      + '<label id="fm-fillable-wrap" style="display:flex;gap:11px;align-items:flex-start;border:1.5px solid #E2E8F0;border-radius:12px;padding:13px 15px;margin-bottom:16px;cursor:pointer;">'
      + '<input id="fm-fillable" type="checkbox" style="width:18px;height:18px;flex:0 0 auto;margin-top:1px;accent-color:#1F6FB2;">'
      + '<span><span style="display:block;font-weight:800;font-size:13.5px;color:#0F172A;">Let recipients fill this form in</span>'
      + '<span style="display:block;font-size:12.5px;color:#64748B;line-height:1.5;margin-top:2px;">'
      + 'Tick this if the PDF has fillable fields. Recipients get the form on screen with typing fields and sign it in place, on desktop or the app. '
      + 'Leave it off for read-and-sign notices.</span></span></label>'
      // Reuse: the same sheet completed over and over (per child, per week) rather
      // than signed once and finished.
      + '<label id="fm-reusable-wrap" style="display:flex;gap:11px;align-items:flex-start;border:1.5px solid #E2E8F0;border-radius:12px;padding:13px 15px;margin-bottom:16px;cursor:pointer;">'
      + '<input id="fm-reusable" type="checkbox" style="width:18px;height:18px;flex:0 0 auto;margin-top:1px;accent-color:#1F6FB2;">'
      + '<span><span style="display:block;font-weight:800;font-size:13.5px;color:#0F172A;">Allow this form to be reused</span>'
      + '<span style="display:block;font-size:12.5px;color:#64748B;line-height:1.5;margin-top:2px;">'
      + 'Keeps the form available after it is submitted, so staff can complete it again — once per child, or week after week. '
      + 'Each submission is kept as its own record.</span></span></label>'
      /* COUNTER-SIGNED OR NOT (2026-10-09: "add option to multiforms and forms library
         when adding new forms for counter signing option or not"). On by default — the
         behaviour every form had until now. Off: the form is complete once signed; no
         "Awaiting review", no counter-sign step, and the signer's Documents say so. */
      + '<label id="fm-countersign-wrap" style="display:flex;gap:11px;align-items:flex-start;border:1.5px solid #1F6FB2;background:#EFF6FF;border-radius:12px;padding:13px 15px;margin-bottom:16px;cursor:pointer;">'
      + '<input id="fm-countersign" type="checkbox" checked style="width:18px;height:18px;flex:0 0 auto;margin-top:1px;accent-color:#1F6FB2;">'
      + '<span><span style="display:block;font-weight:800;font-size:13.5px;color:#0F172A;">Requires counter-signature</span>'
      + '<span style="display:block;font-size:12.5px;color:#64748B;line-height:1.5;margin-top:2px;">'
      + 'An admin or director reviews and counter-signs each completed copy. Turn off for forms that are complete once signed (notices, daily charts).'
      + '</span></span></label>'
      // Optional: where a completed copy goes. Often a compliance inbox or a
      // director, so a signed form does not only live in the Completed tab.
      + '<div><label for="fm-notify" style="' + LBL + '">Email completed forms to <span style="color:#CBD5E1;font-weight:600;text-transform:none;letter-spacing:0;">(optional)</span></label>'
      + '<input id="fm-notify" type="email" placeholder="e.g. compliance@youragency.com" style="' + FIELD + '">'
      + '<div style="font-size:12.5px;color:#64748B;line-height:1.5;margin-top:5px;">Each time someone signs this form, the completed PDF is emailed here. Leave blank to send nothing.</div></div>'
      // Action row
      + '<div style="display:flex;align-items:center;gap:14px;border-top:1px solid #F1F5F9;padding-top:16px;">'
      + '<button id="fm-upload" type="button" data-kt-iconized="1" style="background:linear-gradient(135deg,#0FA3B1,#1F6FB2 60%,#2456A6);color:#fff;border:0;border-radius:10px;padding:11px 24px;font-weight:800;font-size:13.5px;cursor:pointer;">Upload form</button>'
      + '<span id="fm-upout" style="font-size:13px;font-weight:700;"></span></div>'
      + '</div></div>'
      + '<div id="fm-list"><div style="padding:26px;text-align:center;color:#94A3B8;">Loading…</div></div>';

    // Chip active-state highlight + filename echo + dropzone accent.
    fqa('.fm-audchip').forEach(function (chip) {
      var cb = chip.querySelector('input');
      function sync() {
        chip.style.borderColor = cb.checked ? '#1F6FB2' : '#E2E8F0';
        chip.style.background = cb.checked ? '#EFF6FF' : '#fff';
        chip.style.color = cb.checked ? '#1E40AF' : '#334155';
      }
      cb.addEventListener('change', sync); sync();
    });
    [['#fm-fillable', '#fm-fillable-wrap'], ['#fm-reusable', '#fm-reusable-wrap'], ['#fm-countersign', '#fm-countersign-wrap']].forEach(function (pair) {
      var cb = fq(pair[0]), wrap = fq(pair[1]);
      if (!cb || !wrap) return;
      var sync = function () {
        wrap.style.borderColor = cb.checked ? '#1F6FB2' : '#E2E8F0';
        wrap.style.background = cb.checked ? '#EFF6FF' : '#fff';
      };
      cb.addEventListener('change', sync); sync();
    });
    // People picker, shared with the Edit dialog (see attachPeoplePicker). It used
    // to be inline here, which is how the two dialogs drifted apart.
    var picker = attachPeoplePicker(body, {
      toggle: '#fm-rtoggle', panel: '#fm-rpicker', list: '#fm-rlist',
      search: '#fm-rsearch', count: '#fm-rcount',
    }, []);
    var fileIn = fq('#fm-file'), drop = fq('#fm-drop');
    fileIn.addEventListener('change', function () {
      var f = fileIn.files[0];
      fq('#fm-fname').textContent = f ? f.name : 'Choose a PDF…';
      fq('#fm-fname').style.color = f ? '#0F172A' : '#64748B';
      drop.style.borderColor = f ? '#1F6FB2' : '#CBD5E1';
      drop.style.background = f ? '#EFF6FF' : '#F8FAFC';
    });

    fq('#fm-upload').onclick = function () {
      var out = fq('#fm-upout');
      var title = fq('#fm-title').value.trim();
      var desc = fq('#fm-desc').value.trim();
      var auds = [].slice.call(fqa('.fm-aud:checked')).map(function (c) { return c.value; });
      var file = fq('#fm-file').files[0];
      if (!title) { out.style.color = '#B91C1C'; out.textContent = 'Add a title.'; return; }
      // A title alone does not say what the form is for, and the Completed and
      // Library tables both show the description now.
      if (!desc) { out.style.color = '#B91C1C'; out.textContent = 'Add a description.'; return; }
      var people = picker.ids();
      if (!auds.length && !people.length) {
        out.style.color = '#B91C1C';
        out.textContent = 'Pick an audience, or choose specific people.';
        return;
      }
      if (!file) { out.style.color = '#B91C1C'; out.textContent = 'Choose a PDF.'; return; }
      out.style.color = '#64748B'; out.textContent = 'Uploading…';
      var fd = new FormData();
      fd.append('title', title); fd.append('description', desc);
      fd.append('fillable', fq('#fm-fillable').checked ? '1' : '0');
      fd.append('reusable', fq('#fm-reusable').checked ? '1' : '0');
      fd.append('requires_countersign', fq('#fm-countersign').checked ? '1' : '0');
      var notify = (fq('#fm-notify').value || '').trim();
      if (notify) fd.append('notify_email', notify);
      if (people.length) fd.append('recipient_ids', JSON.stringify(people.map(Number)));
      auds.forEach(function (a) { fd.append('audiences[]', a); });
      if (FM_DIR && FM_CENTRE) fd.append('centre_id', String(FM_CENTRE));
      fd.append('file', file);
      Api.post('/admin/managed-forms', fd).then(function () {
        out.style.color = '#047857'; out.textContent = '✓ Uploaded.';
        try { body.dispatchEvent(new CustomEvent('kt-fm-uploaded')); } catch (e) {}
        toast('🗂️', 'Form uploaded', '"' + title + '" is now assigned.', '#16A34A');
        /* Came from the package tab: go back to it rather than stranding somebody in the
           Library holding a half-built package. */
        if (PK_RESUME) {
          var pkTab = document.querySelector('.fm-tab[data-t="package"]');
          if (pkTab) { pkTab.click(); return; }
        }
        renderLibrary(body);
      }).catch(function (e) {
        // Laravel answers a 422 with {message, errors:{field:[...]}}. The summary
        // message only names the first failure ("The title field is required.
        // (and 2 more errors)"), which told the user nothing about the other two.
        // List every field error instead.
        out.style.color = '#B91C1C';
        var errs = e && e.data && e.data.errors;
        if (errs && typeof errs === 'object') {
          var lines = [];
          Object.keys(errs).forEach(function (k) {
            var msgs = Array.isArray(errs[k]) ? errs[k] : [errs[k]];
            msgs.forEach(function (m) { lines.push('• ' + m); });
          });
          out.innerHTML = '';
          out.appendChild(document.createTextNode('✗ Could not upload:'));
          var ul = document.createElement('div');
          ul.style.cssText = 'margin-top:4px;white-space:pre-line;';
          ul.textContent = lines.join(String.fromCharCode(10));
          out.appendChild(ul);
        } else {
          out.textContent = '✗ ' + ((e && e.message) || 'Upload failed');
        }
      });
    };

    // ── Upload panel -> dialog ───────────────────────────────────────────────
    // The panel is built and wired exactly as before, then MOVED into a dialog.
    // Moving a node keeps its listeners, so none of the upload wiring above needs
    // to know it now lives in a modal — and the screen leads with the library
    // instead of a tall form pushing existing forms below the fold.
    (function () {
      var panel = body.firstElementChild;                     // the upload card
      var list = fq('#fm-list');
      if (!panel || !list || panel === list) return;

      var bar = document.createElement('div');
      bar.style.cssText = 'display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:16px;';
      bar.innerHTML = '<div style="min-width:0;">'
        + '<div style="font-size:17px;font-weight:800;color:#0F172A;">Forms library</div>'
        + '<div style="font-size:13px;color:#64748B;margin-top:2px;">Upload a PDF and assign it to roles or to specific people.</div></div>';
      var openBtn = document.createElement('button');
      openBtn.type = 'button';
      openBtn.setAttribute('data-kt-iconized', '1');
      openBtn.className = 'fm-upload-open';
      openBtn.textContent = '+ Upload a form';
      openBtn.style.cssText = 'margin-left:auto;background:linear-gradient(135deg,#0FA3B1,#1F6FB2 60%,#2456A6);'
        + 'color:#fff;border:0;border-radius:10px;padding:11px 20px;font-weight:800;font-size:13.5px;cursor:pointer;';
      bar.appendChild(openBtn);
      body.insertBefore(bar, list);

      // The overlay lives INSIDE the screen container, so a re-render after a
      // successful upload disposes of it automatically.
      var ov = document.createElement('div');
      ov.id = 'fm-upload-ov';
      ov.className = 'kt-scrim';
      ov.setAttribute('data-no-modal-guard', '1');
      ov.style.cssText = 'display:none;position:fixed;inset:0;z-index:2147479000;'
        + 'align-items:flex-start;justify-content:center;padding:20px;overflow-y:auto;';
      var card = document.createElement('div');
      card.style.cssText = 'background:#fff;border-radius:16px;max-width:640px;width:100%;margin:auto;'
        + 'box-shadow:0 30px 80px -20px rgba(8,20,40,.6);overflow:hidden;';
      var head = document.createElement('div');
      head.style.cssText = 'background:linear-gradient(135deg,#1B3A63 0%,#265B7A 50%,#2F8C86 100%);color:#fff;padding:14px 18px;display:flex;align-items:center;gap:12px;';
      head.innerHTML = '<div style="flex:1;min-width:0;">'
        + '<div style="font-size:10.5px;font-weight:800;letter-spacing:1.2px;opacity:.75;">FORMS MANAGER</div>'
        + '<div style="font-size:17px;font-weight:800;margin-top:2px;">Upload a form</div></div>';
      var closeBtn = document.createElement('button');
      closeBtn.type = 'button';
      closeBtn.setAttribute('aria-label', 'Close');
      closeBtn.setAttribute('data-kt-iconized', '1');
      closeBtn.textContent = '✕';
      closeBtn.style.cssText = 'background:rgba(255,255,255,.14);color:#fff;border:0;border-radius:9px;'
        + 'width:34px;height:34px;font-size:17px;line-height:1;cursor:pointer;flex:0 0 auto;';
      head.appendChild(closeBtn);
      var scroller = document.createElement('div');
      // The overlay itself scrolls (overflow-y:auto above), so this must not scroll
      // as well or the upload dialog shows two scrollbars, the same fault as the
      // shell modal. Let it grow and leave the scrolling to the overlay.
      scroller.style.cssText = 'padding:16px;';

      panel.parentNode.removeChild(panel);                    // move, listeners intact
      panel.style.margin = '0';
      panel.style.border = '0';
      panel.style.boxShadow = 'none';
      panel.style.padding = '0';
      scroller.appendChild(panel);
      card.appendChild(head); card.appendChild(scroller); ov.appendChild(card);
      // PORTAL to <body>. Inside #fm-body the sidebar and top bar painted over it
      // regardless of z-index, so the scrim missed them and the dialog slid under the
      // top bar. The other two dialogs already attach here.
      document.body.appendChild(ov);

      var prevOverflow = '';
      function open() {
        prevOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        ov.style.display = 'flex';
      }
      function close() { document.body.style.overflow = prevOverflow; ov.style.display = 'none'; }
      openBtn.addEventListener('click', open);
      closeBtn.addEventListener('click', close);
      ov.addEventListener('click', function (e) { if (e.target === ov) close(); });
      document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && ov.style.display === 'flex') close();
      });
      // A successful upload re-renders the library; make sure the page can scroll
      // again even though this overlay is about to be discarded with it.
      body.addEventListener('kt-fm-uploaded', close);
    })();

    loadList(fq('#fm-list'));
  }

  /**
   * A timestamp in the AGENCY's timezone — never UTC, never the viewer's device.
   * This used to call toLocaleDateString/toLocaleTimeString straight on the server
   * string, which renders in whatever zone the viewer happens to be in, so an
   * evening upload could show the wrong DAY entirely. kt-tz.js owns the agency zone
   * (from /auth/me) and is the single source of truth for this everywhere.
   */
  /* The completed-forms grid showed `String(signed_at).slice(0,10)` — the raw UTC
     date off the server, never converted. An evening submission in Toronto is already
     the NEXT day in UTC, so the grid could date a form to the day after it was signed,
     while the same value elsewhere on the screen read correctly through fmtStamp.
     Everything now goes through fmtStamp, which tells the string it is UTC and renders
     it in the agency's zone with the time. (2026-09-10) */
  function fmtStamp(ts) {
    if (!ts) return '';
    try {
      // Server datetimes are UTC and carry no zone marker, so they must be told
      // they are UTC before being rendered in the agency zone. Formatted in ONE
      // Intl call against KT.tz() — composing KT.fmtDate + KT.fmtTime produced
      // "Aug 12, 2026 05:10 a.m. · 1:10 a.m.", i.e. the UTC time and the agency
      // time side by side.
      var iso = String(ts).trim().replace(' ', 'T');
      if (!/[Zz]|[+-]\d{2}:?\d{2}$/.test(iso)) iso += 'Z';
      var d = new Date(iso);
      if (isNaN(d.getTime())) return String(ts);
      var zone = (KT.tz && KT.tz()) || undefined;
      return new Intl.DateTimeFormat(undefined, {
        timeZone: zone, day: 'numeric', month: 'short', year: 'numeric',
        hour: 'numeric', minute: '2-digit',
      }).format(d);
    } catch (e) { return String(ts); }
  }

  /** Rename / re-describe a form without re-uploading the PDF. */
  /**
   * Wires up a "send to specific people" picker inside `scope`.
   *
   * Both the upload dialog and the Edit dialog need this, and it started life inline
   * in the upload dialog only — which is why editing a form could not show, let alone
   * change, who had been named. `preselected` is a list of user ids to start ticked,
   * so Edit opens showing the current selection.
   *
   * Returns { ids() } — the chosen ids as numbers.
   */
  function attachPeoplePicker(scope, sel, preselected) {
    var chosen = {};                              // id -> label
    var loaded = false;
    var toggle = scope.querySelector(sel.toggle);
    var panel  = scope.querySelector(sel.panel);
    var list   = scope.querySelector(sel.list);
    var search = scope.querySelector(sel.search);
    var count  = scope.querySelector(sel.count);
    var ROLE_LABEL = { guardian: 'Parent', educator: 'Educator', home_visitor: 'Home visitor',
                       centre_director: 'Director', agency_admin: 'Admin', platform_admin: 'Super admin',
                       auditor: 'Auditor', sales_rep: 'Sales' };

    (preselected || []).forEach(function (id) { chosen[String(id)] = String(id); });

    function syncCount() {
      var n = Object.keys(chosen).length;
      count.textContent = n ? (n + ' selected') : 'none selected';
      count.style.background = n ? '#ECFDF5' : '#EFF6FF';
      count.style.color = n ? '#0F766E' : '#1E40AF';
      count.style.borderColor = n ? '#A7F3D0' : '#BFDBFE';
    }

    function paint(rows) {
      var q = (search.value || '').trim().toLowerCase();
      var shown = rows.filter(function (u) {
        if (!q) return true;
        return (u.__label + ' ' + (u.email || '')).toLowerCase().indexOf(q) !== -1;
      }).slice(0, 200);
      if (!shown.length) {
        list.innerHTML = '<div style="padding:16px;text-align:center;color:#94A3B8;font-size:13px;">No one matches that.</div>';
        return;
      }
      list.innerHTML = shown.map(function (u) {
        var on = !!chosen[String(u.id)];
        return '<label style="display:flex;align-items:center;gap:10px;padding:9px 11px;border-bottom:1px solid #F1F5F9;cursor:pointer;">'
          + '<input type="checkbox" data-uid="' + u.id + '" ' + (on ? 'checked' : '')
          + ' style="width:17px;height:17px;accent-color:#1F6FB2;flex:0 0 auto;">'
          + '<span style="min-width:0;"><span style="display:block;font-size:13.5px;font-weight:700;color:#0F172A;">' + esc(u.__label) + '</span>'
          + '<span style="display:block;font-size:11.5px;color:#64748B;">' + esc(u.__role) + (u.email ? ' · ' + esc(u.email) : '') + '</span></span></label>';
      }).join('');
      list.querySelectorAll('input[data-uid]').forEach(function (cb) {
        cb.addEventListener('change', function () {
          var id = cb.getAttribute('data-uid');
          var rec = rows.filter(function (x) { return String(x.id) === String(id); })[0];
          if (cb.checked) chosen[id] = rec ? rec.__label : id; else delete chosen[id];
          syncCount();
        });
      });
    }

    function load() {
      loaded = true;
      list.innerHTML = '<div style="padding:16px;text-align:center;color:#94A3B8;font-size:13px;">Loading people…</div>';
      Api.get('/admin/users').then(function (d) {
        var rows = (d && (d.users || d.data || d)) || [];
        if (!Array.isArray(rows)) rows = [];
        rows.forEach(function (u) {
          u.__label = ((u.first_name || '') + ' ' + (u.last_name || '')).trim() || u.name || u.email || ('User ' + u.id);
          var r = u.roles || u.primary_role || [];
          if (typeof r === 'string') r = [r];
          u.__role = (r || []).map(function (x) { return ROLE_LABEL[x] || x; }).join(', ') || 'Member';
        });
        rows.sort(function (a, b) { return a.__label.localeCompare(b.__label); });
        paint(rows);
        search.addEventListener('input', function () { paint(rows); });
      }).catch(function (e) {
        list.innerHTML = '<div style="padding:16px;color:#B91C1C;font-size:13px;">Could not load people: ' + esc(e.message || '') + '</div>';
      });
    }

    toggle.addEventListener('click', function () {
      var open = panel.style.display !== 'none';
      panel.style.display = open ? 'none' : 'block';
      toggle.textContent = open ? 'Choose people' : 'Hide list';
      if (! open && ! loaded) load();
    });

    syncCount();
    return { ids: function () { return Object.keys(chosen).map(Number); } };
  }

  /** The "send to specific people" block, shared markup for both dialogs. */
  function peopleBlockHtml(prefix, hint) {
    return '<div style="border:1.5px solid #E2E8F0;border-radius:12px;padding:13px 15px;margin-bottom:16px;">'
      + '<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">'
      + '<span style="font-weight:800;font-size:13.5px;color:#0F172A;">Or send to specific people</span>'
      + '<span id="' + prefix + '-rcount" style="font-size:12px;font-weight:800;color:#1E40AF;background:#EFF6FF;border:1px solid #BFDBFE;border-radius:999px;padding:2px 10px;">none selected</span>'
      + '<button id="' + prefix + '-rtoggle" type="button" data-kt-iconized="1" style="margin-left:auto;background:#fff;border:1.5px solid #CBD5E1;color:#1F6080;border-radius:9px;padding:7px 14px;font-size:12.5px;font-weight:800;cursor:pointer;">Choose people</button>'
      + '</div>'
      + '<div style="font-size:12.5px;color:#64748B;line-height:1.5;margin-top:4px;">' + hint + '</div>'
      + '<div id="' + prefix + '-rpicker" style="display:none;margin-top:11px;">'
      + '<input id="' + prefix + '-rsearch" type="text" placeholder="Search by name or email…" style="width:100%;box-sizing:border-box;padding:9px 11px;border:1.5px solid #E2E8F0;border-radius:9px;font-size:13.5px;margin-bottom:8px;">'
      + '<div id="' + prefix + '-rlist" style="max-height:230px;overflow-y:auto;border:1px solid #EEF2F7;border-radius:9px;"></div>'
      + '</div></div>';
  }

  /** One checkbox card, used for the fillable / reusable toggles in both dialogs. */
  function toggleCardHtml(id, title, blurb, checked) {
    return '<label id="' + id + '-wrap" style="display:flex;gap:11px;align-items:flex-start;border:1.5px solid '
      + (checked ? '#1F6FB2' : '#E2E8F0') + ';border-radius:12px;padding:13px 15px;margin-bottom:12px;cursor:pointer;">'
      + '<input id="' + id + '" type="checkbox" ' + (checked ? 'checked' : '')
      + ' style="width:18px;height:18px;flex:0 0 auto;margin-top:1px;accent-color:#1F6FB2;">'
      + '<span><span style="display:block;font-weight:800;font-size:13.5px;color:#0F172A;">' + title + '</span>'
      + '<span style="display:block;font-size:12.5px;color:#64748B;line-height:1.5;margin-top:2px;">' + blurb + '</span></span></label>';
  }

  /**
   * Edit EVERYTHING that was chosen at upload — not just the title and description.
   * Audiences, the fill-in and reuse toggles and the named people were upload-only,
   * so a wrong choice meant deleting the form and re-uploading the PDF to change a
   * boolean. Takes the whole form record so every control opens pre-populated.
   */
  /**
   * Show a PDF in a popup over the portal instead of handing it to the browser.
   *
   * openUrl() opens a new tab (and in the APK, an external browser), which loses the
   * session and drops the user out of the app to find their way back. This keeps the
   * document inside the page, with an explicit "Open in new tab" escape hatch for
   * anyone who prefers the browser's own viewer.
   */
  function openPdfPopup(url, title) {
    // This viewer was generalised into kt-doc-viewer.js so every document in the
    // portal opens the same way. Kept as a thin wrapper: same call sites, one
    // implementation. The local copy below is the fallback if that file fails to load.
    if (window.KT && KT.viewDocument) { KT.viewDocument(url, { title: title || 'Form', label: 'Form' }); return; }
    return openPdfPopupLocal(url, title);
  }
  function openPdfPopupLocal(url, title) {
    if (!url) return;
    var ov = document.createElement('div');
    ov.setAttribute('data-no-modal-guard', '1');
    ov.className = 'kt-scrim';
    ov.style.cssText = 'position:fixed;inset:0;z-index:2147481200;'
      + 'display:flex;align-items:center;justify-content:center;padding:18px;';
    ov.innerHTML =
      '<div style="background:#F6F9FC;border-radius:16px;width:100%;max-width:960px;height:min(92vh,1100px);'
      + 'display:flex;flex-direction:column;overflow:hidden;box-shadow:0 30px 80px -20px rgba(8,20,40,.6);">'
      + '<div style="background:linear-gradient(135deg,#1B3A63 0%,#265B7A 50%,#2F8C86 100%);color:#fff;padding:13px 16px;display:flex;align-items:center;gap:12px;flex:0 0 auto;">'
      +   '<div style="min-width:0;flex:1;">'
      +     '<div style="font-size:10.5px;font-weight:800;letter-spacing:1.2px;opacity:.75;">FORM</div>'
      +     '<div style="font-size:15.5px;font-weight:800;margin-top:2px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' + esc(title || 'Form') + '</div>'
      +   '</div>'
      +   '<button id="fv-new" type="button" data-kt-iconized="1" style="background:rgba(255,255,255,.14);color:#fff;border:0;border-radius:9px;padding:7px 12px;font-size:12.5px;font-weight:800;cursor:pointer;white-space:nowrap;">Open in new tab</button>'
      +   '<button id="fv-close" type="button" aria-label="Close" style="background:rgba(255,255,255,.14);color:#fff;border:0;border-radius:9px;width:34px;height:34px;font-size:17px;line-height:1;cursor:pointer;flex:0 0 auto;">\u2715</button>'
      + '</div>'
      + '<iframe src="' + esc(url) + '" title="' + esc(title || 'Form') + '" style="flex:1;width:100%;border:0;background:#fff;"></iframe>'
      + '</div>';
    document.body.appendChild(ov);
    function close() { if (ov.parentNode) ov.parentNode.removeChild(ov); }
    ov.querySelector('#fv-close').addEventListener('click', close);
    ov.querySelector('#fv-new').addEventListener('click', function () { openUrl(url); });
    ov.addEventListener('click', function (e) { if (e.target === ov) close(); });
  }

  function openEditDialog(form, el) {
    var auds = form.audiences || [];
    var ov = document.createElement('div');
    ov.setAttribute('data-no-modal-guard', '1');
    ov.className = 'kt-scrim';
    ov.style.cssText = 'position:fixed;inset:0;z-index:2147479500;display:flex;align-items:flex-start;justify-content:center;padding:18px;overflow-y:auto;';
    ov.innerHTML = '<div style="background:#fff;border-radius:16px;max-width:520px;width:100%;overflow:hidden;box-shadow:0 30px 80px -20px rgba(8,20,40,.6);margin:auto;">'
      + '<div style="background:linear-gradient(135deg,#1B3A63 0%,#265B7A 50%,#2F8C86 100%);color:#fff;padding:14px 18px;font-size:16px;font-weight:800;">Edit form</div>'
      + '<div style="padding:18px;">'
      + '<div style="font-size:11px;font-weight:800;letter-spacing:.5px;color:#64748B;text-transform:uppercase;margin-bottom:6px;">Title</div>'
      + '<input id="fe-title" type="text" style="width:100%;box-sizing:border-box;padding:11px;border:1.5px solid #E2E8F0;border-radius:10px;font-size:15px;">'
      + '<div style="font-size:11px;font-weight:800;letter-spacing:.5px;color:#64748B;text-transform:uppercase;margin:14px 0 6px;">Description</div>'
      + '<textarea id="fe-desc" rows="3" style="width:100%;box-sizing:border-box;padding:11px;border:1.5px solid #E2E8F0;border-radius:10px;font-size:14px;font-family:inherit;resize:vertical;"></textarea>'
      + '<div style="font-size:11px;font-weight:800;letter-spacing:.5px;color:#64748B;text-transform:uppercase;margin:14px 0 6px;">Who signs it</div>'
      + '<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;">'
        + AUD.map(function (a) {
            var on = auds.indexOf(a[0]) !== -1;
            return '<label style="display:inline-flex;align-items:center;gap:7px;border:1.5px solid ' + (on ? '#1F6FB2' : '#E2E8F0')
              + ';border-radius:999px;padding:7px 13px;font-size:13px;font-weight:700;color:#0F172A;cursor:pointer;background:' + (on ? '#EFF6FF' : '#fff') + ';">'
              + '<input type="checkbox" class="fe-aud" value="' + a[0] + '" ' + (on ? 'checked' : '')
              + ' style="accent-color:#1F6FB2;width:16px;height:16px;margin:0;">'
              + '<span>' + a[2] + ' ' + a[1] + '</span></label>';
          }).join('')
      + '</div>'
      + peopleBlockHtml('fe', 'Leave empty to use the audiences above. Pick people to send it only to them.')
      + toggleCardHtml('fe-fillable', 'Let recipients fill this form in',
          'Turn on for a PDF with real form fields. A read-and-sign notice should stay read-and-sign.', !!form.fillable)
      + toggleCardHtml('fe-reusable', 'Reusable form',
          'Stays on the list after signing, so it can be filled again for the next child or week.', !!form.reusable)
      + toggleCardHtml('fe-countersign', 'Requires counter-signature',
          'An admin or director reviews and counter-signs each completed copy. Off: complete once signed.',
          form.requires_countersign === undefined || form.requires_countersign === null ? true : !!Number(form.requires_countersign))
      + '<div style="font-size:11px;font-weight:800;letter-spacing:.5px;color:#64748B;text-transform:uppercase;margin:4px 0 6px;">Email completed forms to (optional)</div>'
      + '<input id="fe-notify" type="email" placeholder="e.g. compliance@youragency.com" style="width:100%;box-sizing:border-box;padding:11px;border:1.5px solid #E2E8F0;border-radius:10px;font-size:14px;margin-bottom:6px;">'
      + '<div style="font-size:12.5px;color:#64748B;line-height:1.5;margin-bottom:14px;">Each signature emails the completed PDF here. Clear it to stop sending.</div>'
      + '<div id="fe-msg" style="font-size:12.5px;color:#B91C1C;min-height:16px;margin-top:2px;"></div>'
      + '<div style="display:flex;gap:10px;justify-content:flex-end;margin-top:8px;">'
      + '<button id="fe-cancel" type="button" data-kt-iconized="1" style="background:#fff;border:1.5px solid #CBD5E1;color:#1F6080;border-radius:10px;padding:9px 16px;font-weight:800;font-size:13px;cursor:pointer;">Cancel</button>'
      + '<button id="fe-save" type="button" data-kt-iconized="1" style="background:linear-gradient(135deg,#0FA3B1,#1F6FB2);color:#fff;border:0;border-radius:10px;padding:9px 18px;font-weight:800;font-size:13px;cursor:pointer;">Save changes</button>'
      + '</div></div></div>';
    document.body.appendChild(ov);
    ov.querySelector('#fe-title').value = form.title || '';
    ov.querySelector('#fe-desc').value = form.description || '';
    ov.querySelector('#fe-notify').value = form.notify_email || '';

    // Same live border feedback the upload dialog gives its toggles.
    ['fe-fillable', 'fe-reusable', 'fe-countersign'].forEach(function (id) {
      var cb = ov.querySelector('#' + id), wrap = ov.querySelector('#' + id + '-wrap');
      cb.addEventListener('change', function () { wrap.style.borderColor = cb.checked ? '#1F6FB2' : '#E2E8F0'; });
    });
    ov.querySelectorAll('.fe-aud').forEach(function (cb) {
      cb.addEventListener('change', function () {
        var lab = cb.closest('label');
        lab.style.borderColor = cb.checked ? '#1F6FB2' : '#E2E8F0';
        lab.style.background = cb.checked ? '#EFF6FF' : '#fff';
      });
    });

    var picker = attachPeoplePicker(ov, {
      toggle: '#fe-rtoggle', panel: '#fe-rpicker', list: '#fe-rlist',
      search: '#fe-rsearch', count: '#fe-rcount',
    }, form.recipient_ids || []);

    function close() { ov.remove(); }
    ov.querySelector('#fe-cancel').addEventListener('click', close);
    ov.addEventListener('click', function (e) { if (e.target === ov) close(); });

    var save = ov.querySelector('#fe-save');
    save.addEventListener('click', function () {
      var msg = ov.querySelector('#fe-msg');
      var t = ov.querySelector('#fe-title').value.trim();
      if (!t) { msg.textContent = 'A title is required.'; return; }
      if (!ov.querySelector('#fe-desc').value.trim()) { msg.textContent = 'A description is required.'; return; }
      var chosenAuds = [].slice.call(ov.querySelectorAll('.fe-aud:checked')).map(function (c) { return c.value; });
      // Preserve any audience this dialog has no chip for, rather than silently
      // deleting it: the server accepts roles the UI may not list yet, and a save
      // must never quietly narrow who a form reaches.
      var chipValues = AUD.map(function (a) { return a[0]; });
      (auds || []).forEach(function (a) {
        if (chipValues.indexOf(a) === -1 && chosenAuds.indexOf(a) === -1) chosenAuds.push(a);
      });
      var people = picker.ids();
      if (!chosenAuds.length && !people.length) {
        msg.textContent = 'Pick an audience, or choose specific people — otherwise nobody can sign it.';
        return;
      }
      save.disabled = true; save.textContent = 'Saving…';
      Api.patch('/admin/managed-forms/' + form.id, {
        title: t,
        description: ov.querySelector('#fe-desc').value.trim(),
        audiences: chosenAuds,
        recipient_ids: people,
        fillable: ov.querySelector('#fe-fillable').checked,
        reusable: ov.querySelector('#fe-reusable').checked,
        requires_countersign: ov.querySelector('#fe-countersign').checked,
        notify_email: ov.querySelector('#fe-notify').value.trim(),
      })
        .then(function () { toast('✏️', 'Form updated', '', '#16A34A'); close(); loadList(el); })
        .catch(function (e) {
          save.disabled = false; save.textContent = 'Save changes';
          msg.textContent = (e && e.message) || 'Could not save.';
        });
    });
  }

  function loadList(el) {
    Api.get('/admin/managed-forms').then(function (d) {
      var forms = (d && d.forms) || [];
      if (!forms.length) { el.innerHTML = '<div style="padding:30px;text-align:center;color:#64748B;background:#F8FAFC;border-radius:12px;">No forms uploaded yet.</div>'; return; }
      el.innerHTML = '<table style="width:100%;border-collapse:collapse;font-size:13px;background:#fff;border:1px solid #E5E7EB;border-radius:12px;overflow:hidden;">'
        + '<thead><tr style="background:#F9FAFB;">' + ['Form', 'Description', 'Assigned to', 'Reusable', 'Email copy', 'Uploaded by', 'Signed', 'Status', ''].map(function (h) { return '<th style="text-align:left;padding:9px 14px;font-size:11px;color:#6B7280;text-transform:uppercase;">' + h + '</th>'; }).join('') + '</tr></thead><tbody>'
        + forms.map(function (f) {
          var auds = (f.audiences || []).map(function (a) { return '<span style="display:inline-block;background:#EFF6FB;color:#1F6080;border-radius:20px;padding:2px 9px;font-size:11px;font-weight:700;margin:1px 3px 1px 0;">' + esc(audLabel(a)) + '</span>'; }).join('');
          return '<tr style="border-top:1px solid #F3F4F6;">'
            + '<td style="padding:9px 14px;"><span class="fm-open" data-u="' + esc(fileUrl(f.file_url)) + '" style="color:#2563EB;font-weight:700;cursor:pointer;">' + esc(f.title) + '</span></td>'
            // Description gets its own sortable column. As a grey sub-line under the
            // title it was easy to miss entirely, and it could not be sorted or scanned.
            + '<td style="padding:9px 14px;color:#475569;max-width:320px;">' + (f.description ? esc(f.description) : '<span style="color:#CBD5E1;">—</span>') + '</td>'
            /* Both cells CLOSE. The "Assigned to" td used to be left open and a
               "+N named" chip was emitted after the NEXT cell had already closed, so it
               belonged to no cell at all: the browser hoisted it out of the table and it
               rendered as a loose "+1 named" line above the rows, once per form. The
               named-recipient count is still on the form's Edit dialog, where it can be
               acted on rather than just counted at. */
            + '<td style="padding:9px 14px;">' + (auds || '—') + '</td>'
            /* REUSABLE AT A GLANCE (2026-11-27, Anthony: "forms library table add a column
               that shows reusable"). Reusable = stays on the list after signing and is due
               again each day (daily charts); No = one-time, done once it is signed. */
            + '<td data-kt-sort="' + (f.reusable ? 'Yes' : 'No') + '" style="padding:9px 14px;white-space:nowrap;">' + (f.reusable
                ? '<span data-kttip="Stays on the list after signing, so it can be filled again" style="font-size:11px;font-weight:800;color:#0F766E;background:#ECFDF5;border:1px solid #A7F3D0;border-radius:999px;padding:2px 9px;">Yes</span>'
                : '<span data-kttip="One-time: once signed it leaves the list" style="font-size:11px;font-weight:800;color:#64748B;background:#F1F5F9;border:1px solid #E2E8F0;border-radius:999px;padding:2px 9px;">No</span>') + '</td>'
            // Whether a completed copy is emailed on, and where to. Without this the
            // only way to know was to open Edit on every form one at a time.
            + '<td style="padding:9px 14px;white-space:nowrap;">' + (f.notify_email
                ? '<span style="font-size:11px;font-weight:800;color:#0F766E;background:#ECFDF5;border:1px solid #A7F3D0;border-radius:999px;padding:2px 9px;">On</span>'
                  + '<div style="font-size:11px;color:#94A3B8;margin-top:3px;">' + esc(f.notify_email) + '</div>'
                : '<span style="font-size:11px;font-weight:800;color:#64748B;background:#F1F5F9;border:1px solid #E2E8F0;border-radius:999px;padding:2px 9px;">Off</span>') + '</td>'
            + '<td style="padding:9px 14px;color:#475569;white-space:nowrap;">'
            + esc(f.uploaded_by || '—')
            + '<div style="font-size:11.5px;color:#94A3B8;">' + esc(fmtStamp(f.created_at)) + '</div></td>'
            + '<td style="padding:9px 14px;font-weight:700;color:#0F172A;">' + (f.signoff_count || 0) + '</td>'
            + '<td style="padding:9px 14px;">' + (f.active ? '<span style="color:#16A34A;font-weight:700;">● Active</span>' : '<span style="color:#94A3B8;">Off</span>') + '</td>'
            + '<td style="padding:9px 8px;text-align:right;white-space:nowrap;">' + ((FM_RO || f.can_manage === false) ? '' : (''
            + '<button class="fm-edit kt-act-icon" data-id="' + f.id + '" data-t="' + esc(f.title) + '" data-d="' + esc(f.description || '') + '" title="Edit details" style="border:1px solid #BFDBFE;background:#EFF6FF;color:#1E40AF;">✏️</button>'
            + '<button class="fm-toggle kt-act-icon" data-kt-autosave="1" data-id="' + f.id + '" data-active="' + (f.active ? 1 : 0) + '" title="' + (f.active ? 'Deactivate' : 'Activate') + '" style="border:1px solid #E5E7EB;background:#fff;border-radius:8px;padding:5px 9px;cursor:pointer;font-size:13px;">' + (f.active ? '⏸' : '▶️') + '</button> '
            + '<button class="fm-del kt-act-icon" data-id="' + f.id + '" data-t="' + esc(f.title) + '" title="Delete" style="border:1px solid #FECACA;background:#FEF2F2;color:#B91C1C;border-radius:8px;padding:5px 9px;cursor:pointer;font-size:13px;">🗑️</button>'))
            + '</td></tr>';
        }).join('') + '</tbody></table>';
      // View it in the portal's document panel like every other document, rather
      // than handing it to the browser — which on the APK opens an EXTERNAL browser
      // and drops the user out of the app.
      el.querySelectorAll('.fm-open').forEach(function (b) {
        b.addEventListener('click', function () { openPdfPopup(b.getAttribute('data-u'), b.textContent.trim()); });
      });
      // Pass the loaded record, not scraped data- attributes: the dialog now needs
      // audiences, both toggles and the named recipients as well.
      var byId = {};
      forms.forEach(function (f) { byId[String(f.id)] = f; });
      el.querySelectorAll('.fm-edit').forEach(function (b) {
        b.addEventListener('click', function () {
          var rec = byId[String(b.getAttribute('data-id'))];
          if (rec) openEditDialog(rec, el);
        });
      });
      el.querySelectorAll('.fm-toggle').forEach(function (b) { b.addEventListener('click', function () {
        var on = b.getAttribute('data-active') === '1';
        Api.patch('/admin/managed-forms/' + b.getAttribute('data-id'), { active: !on }).then(function () { loadList(el); }).catch(function (e) { toast('⚠️', 'Failed', e.message || '', '#B91C1C'); });
      }); });
      el.querySelectorAll('.fm-del').forEach(function (b) { b.addEventListener('click', function () {
        Promise.resolve(KT.confirm ? KT.confirm('Delete "' + b.getAttribute('data-t') + '"? Its sign-offs are removed too.') : confirm('Delete?')).then(function (ok) {
          if (!ok) return;
          Api.delete('/admin/managed-forms/' + b.getAttribute('data-id')).then(function () { toast('🗑️', 'Deleted', '', '#B91C1C'); loadList(el); }).catch(function (e) { toast('⚠️', 'Failed', e.message || '', '#B91C1C'); });
        });
      }); });
    }).catch(function (e) { el.innerHTML = '<div style="padding:24px;color:#B91C1C;">Could not load: ' + esc(e.message || '') + '</div>'; });
  }

  /* ───────── COMPLETED: sign-offs table + kebab ───────── */
  function renderCompleted(body) {
    body.innerHTML = '<div id="fm-comp"><div style="padding:26px;text-align:center;color:#94A3B8;">Loading…</div></div>';
    var el = body.querySelector('#fm-comp');
    Api.get('/admin/managed-forms/signoffs').then(function (d) {
      var rows = (d && d.signoffs) || [];
      if (!rows.length) { el.innerHTML = '<div style="padding:30px;text-align:center;color:#64748B;background:#F8FAFC;border-radius:12px;">No forms have been signed yet.</div>'; return; }
      /* ONE PAGE IN THE PAGE (2026-12-01, ticket #407: "UI froze 20s" on this tab, iLearn, 795 sign-offs, Android).
         Every sign-off used to be built as a row, and kt-table-filter's pager only HID the rows past the first page.
         ~15,000 elements stayed in the page, so every portal-wide sweep (row menus, overlays, icons, phone tables)
         and every layout walked all of them: the tab took ~9 s of a phone's main thread and each tap on a row's ⋮
         another 1-4 s. Now only the page on screen is built (25 by default; the reader's rows-per-page choice is
         kept, "All" included), the same way Timesheets does it. The search, the header sort, the counts in the
         banners and the export still cover every sign-off. The table is marked server-paged, so kt-table-filter
         keeps only its header sorting, which is re-applied here to the whole list. */
      var COLS = ['Form', 'Description', 'Signed by', 'Signed (agency time)', 'Copy emailed', 'Sent back', 'Counter-signed', 'Synced'];
      /* MORE FILTERS, FOLDED AWAY (2026-12-02, Anthony: "add more filters to forms manager section to search by user name,
         form type, date range and how this filter collapsable"). Signed by (name or email), Form (every form that has a
         sign-off) and a date range on the signed date, in agency time. They sit in a panel under a "Filters" button that
         shows how many are set; open or closed is remembered on this device. Search, sort, paging, the counts and the
         export all work on the filtered list. */
      var forms = {};
      rows.forEach(function (r) { var t = (r.form_title || '').trim(); if (t) { forms[t] = (forms[t] || 0) + 1; } });
      var formOpts = Object.keys(forms).sort(function (a, b) { return a.toLowerCase() < b.toLowerCase() ? -1 : 1; });
      if (FMC.f.form && !forms[FMC.f.form]) { FMC.f.form = ''; }
      var FS = 'box-sizing:border-box;height:34px;padding:6px 10px;border:1px solid #D1D5DB;border-radius:9px;font-size:13px;font-family:inherit;background:#fff;color:#111827;min-width:0;width:100%;';
      var LB = 'display:flex;flex-direction:column;gap:4px;font-size:11px;font-weight:700;color:#64748B;text-transform:uppercase;letter-spacing:.04em;';
      el.innerHTML = '<div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:flex-end;gap:8px;margin:0 0 10px;">'
          + '<input type="search" id="fm-comp-q" value="' + esc(FMC.q) + '" placeholder="🔍 Search form, signer, email…" aria-label="Search completed forms"'
          + ' style="flex:1 1 200px;max-width:340px;min-width:0;width:100%;box-sizing:border-box;padding:9px 12px;border:1px solid #D1D5DB;border-radius:9px;font-size:13px;font-family:inherit;">'
          + '<button type="button" id="fm-comp-ftog" data-kt-iconized="1" aria-expanded="false" aria-controls="fm-comp-fpanel" style="display:inline-flex;align-items:center;gap:6px;height:36px;padding:0 12px;border:1px solid #D1D5DB;border-radius:9px;background:#fff;color:#1F2937;font-size:13px;font-weight:700;cursor:pointer;font-family:inherit;white-space:nowrap;">'
          + '<span aria-hidden="true">⚲</span> Filters <span id="fm-comp-fn" style="display:none;min-width:18px;height:18px;padding:0 5px;border-radius:999px;background:#0E7490;color:#fff;font-size:11px;line-height:18px;text-align:center;"></span><span id="fm-comp-fcar" aria-hidden="true" style="font-size:10px;color:#64748B;">▼</span></button></div>'
        + '<div id="fm-comp-fpanel" hidden style="margin:0 0 12px;padding:12px 14px;border:1px solid #E5E7EB;border-radius:12px;background:#F8FAFC;">'
          + '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px;align-items:end;">'
            + '<label style="' + LB + '">Signed by<input type="search" id="fm-f-who" value="' + esc(FMC.f.who) + '" placeholder="Name or email" style="' + FS + 'text-transform:none;font-weight:400;letter-spacing:0;"></label>'
            + '<label style="' + LB + '">Form<select id="fm-f-form" style="' + FS + 'text-transform:none;font-weight:400;letter-spacing:0;"><option value="">All forms</option>'
              + formOpts.map(function (t) { return '<option value="' + esc(t) + '"' + (FMC.f.form === t ? ' selected' : '') + '>' + esc(t) + ' (' + forms[t] + ')</option>'; }).join('') + '</select></label>'
            + '<label style="' + LB + '">Signed from<input type="date" id="fm-f-from" value="' + esc(FMC.f.from) + '" style="' + FS + 'text-transform:none;font-weight:400;letter-spacing:0;"></label>'
            + '<label style="' + LB + '">Signed to<input type="date" id="fm-f-to" value="' + esc(FMC.f.to) + '" style="' + FS + 'text-transform:none;font-weight:400;letter-spacing:0;"></label>'
          + '</div>'
          + '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px;margin-top:10px;">'
            + '<span style="font-size:11.5px;color:#64748B;margin-right:4px;">Quick dates:</span>'
            + [['7', 'Last 7 days'], ['30', 'Last 30 days'], ['month', 'This month'], ['year', 'This year']].map(function (x) {
                return '<button type="button" data-fm-quick="' + x[0] + '" data-kt-iconized="1" style="height:28px;padding:0 10px;border:1px solid #CBD5E1;border-radius:999px;background:#fff;color:#334155;font-size:12px;font-weight:600;cursor:pointer;font-family:inherit;">' + x[1] + '</button>';
              }).join('')
            + '<span style="flex:1"></span><span id="fm-f-shown" style="font-size:12px;color:#475569;"></span>'
            + '<button type="button" id="fm-f-clear" data-kt-iconized="1" style="height:28px;padding:0 12px;border:0;border-radius:8px;background:transparent;color:#B91C1C;font-size:12.5px;font-weight:700;cursor:pointer;font-family:inherit;">Clear filters</button>'
          + '</div></div>'
        + '<table id="fm-comp-table" data-kt-no-kebab="1" data-kt-server-paged="1" data-kt-rows-key="fm-completed" style="width:100%;border-collapse:collapse;font-size:13px;background:#fff;border:1px solid #E5E7EB;border-radius:12px;overflow:hidden;">'
        + '<thead><tr style="background:#F9FAFB;">' + COLS.concat(['']).map(function (h) { return '<th style="text-align:left;padding:9px 14px;font-size:11px;color:#6B7280;text-transform:uppercase;">' + h + '</th>'; }).join('') + '</tr></thead>'
        + '<tbody id="fm-comp-body"></tbody></table><div id="fm-comp-pager"></div>';
      function rowHtml(r) {
          var who = (((r.first_name || '') + ' ' + (r.last_name || '')).trim()) || r.signer_name || r.email || '—';
          // The description is what the form is FOR — a list of titles like "test 8"
          // says nothing on its own. It is mandatory at upload, so it is always there.
          var desc = (r.form_description || '').trim();
          return '<tr style="border-top:1px solid #F3F4F6;">'
            + '<td style="padding:9px 14px;font-weight:600;color:#111827;">' + esc(r.form_title) + '</td>'
            + '<td style="padding:9px 14px;color:#475569;max-width:320px;">' + (desc ? esc(desc) : '<span style="color:#CBD5E1;">—</span>') + '</td>'
            + '<td style="padding:9px 14px;">' + esc(who) + (r.email ? '<div style="font-size:11px;color:#94A3B8;">' + esc(r.email) + '</div>' : '') + '</td>'
            + '<td style="padding:9px 14px;color:#374151;white-space:nowrap;">' + esc(fmtStamp(r.signed_at)) + '</td>'
            // Did the completed copy actually reach the address on the form? Three
            // distinct states, because "no tick" alone cannot tell an admin whether
            // sending was off or simply had not happened.
            + '<td style="padding:9px 14px;white-space:nowrap;">' + (
                r.notified_at
                  ? '<span style="color:#16A34A;font-weight:700;">✓ ' + esc(fmtStamp(r.notified_at)) + '</span>'
                    + (r.notified_to ? '<div style="font-size:11px;color:#94A3B8;">' + esc(r.notified_to) + '</div>' : '')
                  : (r.form_notify_email
                      ? '<span style="font-size:11px;font-weight:800;color:#B45309;background:#FEF3C7;border:1px solid #FDE68A;border-radius:999px;padding:2px 9px;">Not sent</span>'
                      : '<span style="font-size:11px;color:#94A3B8;">Not set up</span>')
              ) + '</td>'
            /* SENT BACK TO THE SIGNER, and whether they have resubmitted since.

               A returned form still looks completed in every other column - it was
               signed, the copy was emailed - so without this the tab shows it as done
               while everyone is actually waiting on the parent. The count matters too:
               a form returned three times is a different conversation from one returned
               once. */
            + '<td style="padding:9px 14px;white-space:nowrap;">' + (
                r.correction_requested_at
                  ? (r.corrected_at
                      ? '<span style="font-size:11px;font-weight:800;color:#0F766E;background:#ECFDF5;border:1px solid #A7F3D0;border-radius:999px;padding:2px 9px;">Resubmitted</span>'
                        + '<div style="font-size:11px;color:#94A3B8;margin-top:3px;">Sent back ' + esc(fmtStamp(r.correction_requested_at)) + '</div>'
                      : '<span style="font-size:11px;font-weight:800;color:#B45309;background:#FEF3C7;border:1px solid #FDE68A;border-radius:999px;padding:2px 9px;">Awaiting signer</span>'
                        + '<div style="font-size:11px;color:#94A3B8;margin-top:3px;">' + esc(fmtStamp(r.correction_requested_at))
                          + ((r.correction_count || 0) > 1 ? ' \u00B7 ' + r.correction_count + 'x' : '') + '</div>')
                  : '<span style="color:#CBD5E1;">\u2014</span>'
              ) + '</td>'
            /* COUNTER-SIGNED, or waiting on us.

               Without this column a form the parent completed weeks ago and nobody has
               looked at is indistinguishable from one that was reviewed and returned -
               which is the gap the whole feature exists to close. "Awaiting review" is
               a prompt, not a decoration. */
            + '<td style="padding:9px 14px;white-space:nowrap;">' + (
                r.countersigned_at
                  ? '<span style="color:#16A34A;font-weight:700;">\u2713 ' + esc(fmtStamp(r.countersigned_at)) + '</span>'
                    + (r.countersigner_name ? '<div style="font-size:11px;color:#94A3B8;">' + esc(r.countersigner_name) + '</div>' : '')
                    + (r.shared_to ? '<div title="' + esc('Shared with ' + r.shared_to) + '" style="font-size:11px;color:#0E7490;max-width:200px;overflow:hidden;text-overflow:ellipsis;">\uD83D\uDCE8 Shared with ' + esc(r.shared_to) + '</div>' : '')
                  : (r.requires_countersign !== undefined && r.requires_countersign !== null && !Number(r.requires_countersign))
                    ? '<span style="font-size:11.5px;color:#94A3B8;">Not required</span>'
                    : '<span style="font-size:11px;font-weight:800;color:#1D4ED8;background:#EFF6FF;border:1px solid #BFDBFE;border-radius:999px;padding:2px 9px;">Awaiting review</span>'
              ) + '</td>'
            /* SYNCED — is this form actually ON the signer's record?

               "Completed" and "filed" are different facts. Filing runs at signature time
               and is best-effort by design, so a form can be complete here and missing
               from the family's Documents — most often because the account did not exist
               yet when it was signed. Nothing showed that, so the only way to find out
               was for somebody to go looking for a document that was never there. */
            + '<td style="padding:9px 14px;white-space:nowrap;">' + (function () {
                /* "FILED" HAS TO SAY WHERE, AND CHECK THAT SOMEBODY IS THERE.

                   The first version only asked whether a documents row existed. That row
                   is scoped to a user id, and a row pointing at an account that no longer
                   exists is filed onto nothing - it reported a confident green tick for a
                   document nobody could open. Anthony found exactly that. So the target is
                   resolved too, and the cell names the record it went to: "synced" with no
                   answer to "synced WHERE" is not an answer. */
                if (!r.document_id) {
                  return '<span style="font-size:11px;font-weight:800;color:#B91C1C;background:#FEF2F2;'
                    + 'border:1px solid #FECACA;border-radius:999px;padding:2px 9px;" '
                    + 'title="Completed, but not on the signer’s record yet">Not filed</span>';
                }
                if (!r.document_user_exists) {
                  return '<span style="font-size:11px;font-weight:800;color:#B45309;background:#FEF3C7;'
                    + 'border:1px solid #FDE68A;border-radius:999px;padding:2px 9px;" '
                    + 'title="A document row exists but the account it was filed to (user '
                    + esc(String(r.document_user_id || '?')) + ') no longer exists, so nobody can open it.">'
                    + 'Orphaned</span>';
                }
                var onWhom = (r.document_user_name || '').trim();
                return '<span style="color:#16A34A;font-weight:700;" title="Filed on '
                  + esc(onWhom || 'the signer') + '’s record">✓ Filed</span>'
                  + (onWhom ? '<div style="font-size:11px;color:#94A3B8;margin-top:2px;">' + esc(onWhom) + '</div>' : '');
              })() + '</td>'
            + '<td style="padding:9px 8px;text-align:right;">' + kebab(r) + '</td></tr>';
      }
      /* Offered only when there is something to fix — and stated as a count, because
         "some forms are missing from records" is the kind of thing an admin needs to see
         the size of before deciding whether to worry. */
      var unfiled = rows.filter(function (x) { return !x.document_id; }).length;
      var orphaned = rows.filter(function (x) { return x.document_id && !x.document_user_exists; }).length;
      if (orphaned) {
        /* Separated from "not filed" because the remedy is different: re-running the
           sync will not help a document whose owner is gone - somebody has to decide
           whose record it belongs on. */
        var ob = document.createElement('div');
        ob.style.cssText = 'margin:0 0 12px;background:#FEF3C7;border:1px solid #FDE68A;border-radius:10px;'
          + 'padding:10px 14px;font-size:13px;color:#92400E;';
        ob.innerHTML = '<strong>' + orphaned + '</strong> completed form' + (orphaned === 1 ? '' : 's')
          + ' were filed to an account that no longer exists, so nobody can open them. '
          + 'Syncing will not fix these — the sign-off needs to be pointed at a real person first.';
        el.insertBefore(ob, el.firstChild);
      }
      if (unfiled) {
        var bar = document.createElement('div');
        bar.style.cssText = 'margin:0 0 12px;background:#FEF2F2;border:1px solid #FECACA;border-radius:10px;'
          + 'padding:10px 14px;display:flex;align-items:center;gap:10px;flex-wrap:wrap;';
        bar.innerHTML = '<span style="font-size:13px;color:#7F1D1D;flex:1;min-width:220px;">'
          + '<strong>' + unfiled + '</strong> completed form' + (unfiled === 1 ? ' is' : 's are')
          + ' not on the signer’s record yet — usually because the account did not exist when it was signed.</span>'
          + '<button id="fm-sync" type="button" style="background:#B91C1C;color:#fff;border:0;border-radius:9px;'
          + 'padding:8px 14px;font-size:12.5px;font-weight:800;cursor:pointer;white-space:nowrap;">Sync now</button>';
        el.insertBefore(bar, el.firstChild);
        bar.querySelector('#fm-sync').onclick = function (ev) {
          var b = ev.currentTarget;
          b.disabled = true; b.textContent = 'Syncing…';
          Api.post('/admin/managed-forms/signoffs/sync-documents', {}).then(function (d) {
            toast(d && d.remaining ? '⚠' : '✓',
              'Sync complete', (d && d.message) || '', (d && d.remaining) ? '#B45309' : '#16A34A');
            var host = document.querySelector('#fm-comp');
            if (host) { renderCompleted(host.parentNode || host); }
          }).catch(function (e) {
            b.disabled = false; b.textContent = 'Sync now';
            toast('⚠', 'Could not sync', (e && e.message) || '', '#B91C1C');
          });
        };
      }

      /* The text a person can see in each cell, worked out once per row with no DOM: the search matches exactly
         what the old row filter matched (badges like "Awaiting review" and "Not filed" included), and the export
         writes the same words. */
      function cellsOf(i) {
        if (!rows[i].__fmCells) {
          rows[i].__fmCells = rowHtml(rows[i]).split('</td>').slice(0, COLS.length).map(function (c) {
            return c.replace(/<[^>]*>/g, ' ').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&amp;/g, '&').replace(/\s+/g, ' ').trim();
          });
        }
        return rows[i].__fmCells;
      }
      var SORTKEY = {
        'Form': function (r) { return (r.form_title || '').toLowerCase(); },
        'Description': function (r) { return (r.form_description || '').toLowerCase(); },
        'Signed by': function (r) { return ((((r.first_name || '') + ' ' + (r.last_name || '')).trim()) || r.signer_name || r.email || '').toLowerCase(); },
        'Signed (agency time)': function (r) { return r.signed_at || ''; },
        'Copy emailed': function (r) { return r.notified_at || ''; },
        'Sent back': function (r) { return r.correction_requested_at || ''; },
        'Counter-signed': function (r) { return r.countersigned_at || ''; },
        'Synced': function (r) { return !r.document_id ? 0 : (!r.document_user_exists ? 1 : 2); },
      };
      var view = [];
      // The signed day in agency time (signed_at is UTC), worked out once per row: the date range is the day people saw.
      var dayFmt = null;
      try { dayFmt = new Intl.DateTimeFormat('en-CA', { timeZone: (KT.tz && KT.tz()) || undefined, year: 'numeric', month: '2-digit', day: '2-digit' }); } catch (e) {}
      function dayOf(r) {
        if (r.__fmDay === undefined) {
          var iso = String(r.signed_at || '').trim().replace(' ', 'T');
          if (iso && !/[Zz]|[+-]\d{2}:?\d{2}$/.test(iso)) { iso += 'Z'; }
          var dt = iso ? new Date(iso) : null;
          r.__fmDay = dt && !isNaN(dt.getTime()) ? (dayFmt ? dayFmt.format(dt) : dt.toISOString().slice(0, 10)) : '';
        }
        return r.__fmDay;
      }
      function whoOf(r) {
        return [((r.first_name || '') + ' ' + (r.last_name || '')).trim(), r.signer_name, r.email].filter(Boolean).join(' ').toLowerCase();
      }
      function activeFilters() { var f = FMC.f; return (f.who.trim() ? 1 : 0) + (f.form ? 1 : 0) + (f.from || f.to ? 1 : 0); }
      function rebuildView() {
        var q = (FMC.q || '').trim().toLowerCase(), f = FMC.f, who = f.who.trim().toLowerCase();
        var from = f.from, to = f.to;
        if (from && to && from > to) { var sw = from; from = to; to = sw; }   // typed backwards: still the span they meant
        view = [];
        for (var i = 0; i < rows.length; i++) {
          var r = rows[i];
          if (f.form && (r.form_title || '').trim() !== f.form) { continue; }
          if (who && whoOf(r).indexOf(who) === -1) { continue; }
          if (from || to) { var day = dayOf(r); if (!day || (from && day < from) || (to && day > to)) { continue; } }
          if (!q || cellsOf(i).join(' ').toLowerCase().indexOf(q) !== -1) { view.push(i); }
        }
        if (FMC.sort && SORTKEY[FMC.sort.col]) {
          var k = SORTKEY[FMC.sort.col], dir = FMC.sort.dir === 'desc' ? -1 : 1;
          view.sort(function (a, b) { var x = k(rows[a]), y = k(rows[b]); return (x < y ? -1 : x > y ? 1 : a - b) * dir; });
        }
      }
      var tbl = el.querySelector('#fm-comp-table'), tb = el.querySelector('#fm-comp-body'), pagerEl = el.querySelector('#fm-comp-pager');
      var RPP = KT.rowsPerPage || null;
      var rppKey = RPP && RPP.keyFor ? RPP.keyFor(tbl) : 'fm-completed';
      /* NO 'ALL' HERE (2026-12-01, ticket #414: Safia picked All on her phone, the tab built all ~795 rows again and froze
         18.6 s). Anthony chose a cap of 100: the choice is 10/25/50/100, and a saved All reads as 100. Search, sort and
         export still cover every sign-off. */
      function size() { var n = RPP ? RPP.get(rppKey) : null; return (n === null || n === undefined) ? 25 : (!n || n > 100) ? 100 : n; }
      function drawPage() {
        if (!tb || !tb.isConnected) { return; }
        var per = size(), pages = per ? Math.max(1, Math.ceil(view.length / per)) : 1;
        FMC.page = Math.min(Math.max(1, FMC.page || 1), pages);
        var slice = per ? view.slice((FMC.page - 1) * per, FMC.page * per) : view;
        tb.innerHTML = slice.length ? slice.map(function (i) { return rowHtml(rows[i]); }).join('')
          : '<tr><td colspan="9" style="padding:28px;text-align:center;color:#6B7280;">' + (activeFilters()
              ? 'No completed forms match these filters' + (FMC.q ? ' and “' + esc(FMC.q) + '”' : '') + '.'
              : 'No completed forms match “' + esc(FMC.q) + '”.') + '</td></tr>';
        var shownEl = el.querySelector('#fm-f-shown');
        if (shownEl) { shownEl.textContent = activeFilters() || FMC.q ? view.length + ' of ' + rows.length + ' shown' : rows.length + ' completed'; }
        wireKebabs(el, rows);   // el, not tb: its "Email the copy" and "Delete" redraw through el.parentNode
        tbl.__ktRecordTotal = view.length;
        if (pagerEl && KT.pagerBar) {
          KT.pagerBar(pagerEl, FMC.page, pages, function (pg) { FMC.page = pg; drawPage(); }, {
            size: per, total: view.length, allowAll: false, max: 100,
            onSize: function (n) { if (RPP) { RPP.set(rppKey, n); } FMC.page = 1; drawPage(); },
          });
        }
        if (KT.enhanceTables) { KT.enhanceTables(); }
      }
      // Every export of this table is the whole list (as searched), not the page on screen.
      tbl.__ktExportAll = function () { return { headers: COLS, rows: view.map(cellsOf) }; };
      // The header click sorts the rows on screen (kt-polish); sort the whole list the same way, then redraw.
      var head = tbl.querySelector('thead');
      head.addEventListener('click', function () {
        var on = Array.prototype.find.call(head.querySelectorAll('th'), function (th) { return th.dataset.ktSort === 'asc' || th.dataset.ktSort === 'desc'; });
        if (!on) { return; }
        var col = (on.textContent || '').replace(/[⇅↑↓]/g, '').trim();
        if (!SORTKEY[col]) { return; }
        FMC.sort = { col: col, dir: on.dataset.ktSort };
        rebuildView(); FMC.page = 1; drawPage();
      });
      var qBox = el.querySelector('#fm-comp-q'), qt = null;
      qBox.addEventListener('input', function () {
        clearTimeout(qt);
        qt = setTimeout(function () { FMC.q = qBox.value; rebuildView(); FMC.page = 1; drawPage(); }, 180);
      });
      // The filter panel: open/closed remembered on this device; the button shows how many filters are set.
      var ftog = el.querySelector('#fm-comp-ftog'), fpanel = el.querySelector('#fm-comp-fpanel');
      var fWho = el.querySelector('#fm-f-who'), fForm = el.querySelector('#fm-f-form'), fFrom = el.querySelector('#fm-f-from'), fTo = el.querySelector('#fm-f-to');
      function badge() {
        var n = activeFilters(), b = el.querySelector('#fm-comp-fn');
        b.textContent = String(n); b.style.display = n ? 'inline-block' : 'none';
        ftog.style.borderColor = n ? '#0E7490' : '#D1D5DB';
      }
      function setOpen(open, keep) {
        fpanel.hidden = !open;
        ftog.setAttribute('aria-expanded', open ? 'true' : 'false');
        el.querySelector('#fm-comp-fcar').textContent = open ? '▲' : '▼';
        if (keep) { try { localStorage.setItem('kt_fm_filters_open', open ? '1' : '0'); } catch (e) {} }
      }
      var wasOpen = null;
      try { wasOpen = localStorage.getItem('kt_fm_filters_open'); } catch (e) {}
      setOpen(wasOpen === '1' || (wasOpen === null && activeFilters() > 0), false);
      ftog.addEventListener('click', function () { setOpen(fpanel.hidden, true); });
      function apply() {
        FMC.f = { who: fWho.value || '', form: fForm.value || '', from: fFrom.value || '', to: fTo.value || '' };
        badge(); rebuildView(); FMC.page = 1; drawPage();
      }
      var ft = null;
      fWho.addEventListener('input', function () { clearTimeout(ft); ft = setTimeout(apply, 180); });
      [fForm, fFrom, fTo].forEach(function (x) { x.addEventListener('change', apply); });
      el.querySelectorAll('[data-fm-quick]').forEach(function (b) {
        b.addEventListener('click', function () {
          var k = b.getAttribute('data-fm-quick'), today = dayFmt ? dayFmt.format(new Date()) : new Date().toISOString().slice(0, 10);
          var y = +today.slice(0, 4), m = +today.slice(5, 7), dd = +today.slice(8, 10), start;
          if (k === 'month') { start = today.slice(0, 8) + '01'; }
          else if (k === 'year') { start = today.slice(0, 5) + '01-01'; }
          else { var t = new Date(Date.UTC(y, m - 1, dd)); t.setUTCDate(t.getUTCDate() - (+k - 1)); start = t.toISOString().slice(0, 10); }
          fFrom.value = start; fTo.value = today; apply();
        });
      });
      el.querySelector('#fm-f-clear').addEventListener('click', function () {
        fWho.value = ''; fForm.value = ''; fFrom.value = ''; fTo.value = ''; apply();
      });
      badge();
      rebuildView();
      drawPage();
    }).catch(function (e) { el.innerHTML = '<div style="padding:24px;color:#B91C1C;">Could not load: ' + esc(e.message || '') + '</div>'; });
  }
  /* The Completed tab's search, sort and page survive its own redraws (after a counter-sign, an email, a sync),
     so the row someone just acted on stays in front of them. */
  var FMC = { q: '', page: 1, sort: null, f: { who: '', form: '', from: '', to: '' } };

  function kebab(r) {
    return '<button class="fm-kebab" data-id="' + r.id + '" data-fid="' + r.managed_form_id + '" style="width:32px;height:32px;border:1px solid #E5E7EB;background:#fff;border-radius:8px;cursor:pointer;font-size:17px;color:#475569;" title="Actions" data-kt-iconized="1">⋮</button>';
  }

  function wireKebabs(el, rows) {
    var byId = {}; rows.forEach(function (r) { byId[r.id] = r; });
    el.querySelectorAll('.fm-kebab').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.stopPropagation();
        var r = byId[btn.getAttribute('data-id')];
        var menu = document.createElement('div');
        menu.style.cssText = 'position:fixed;z-index:2147483000;background:#fff;border:1px solid #E5E7EB;border-radius:12px;box-shadow:0 12px 34px rgba(15,23,42,.18);padding:6px 0;min-width:190px;';
        function item(icon, label, danger, fn) {
          if (!fmMenuAllowed(label)) { return document.createComment('read-only'); }
          var mi = document.createElement('button'); mi.type = 'button';
          mi.style.cssText = 'display:flex;align-items:center;gap:10px;width:100%;text-align:left;background:none;border:none;padding:10px 15px;font-size:13.5px;cursor:pointer;color:' + (danger ? '#B91C1C' : '#111827') + ';font-family:inherit;white-space:nowrap;';
          mi.innerHTML = '<span style="width:18px;text-align:center;">' + icon + '</span><span>' + label + '</span>';
          mi.onmouseenter = function () { mi.style.background = '#F1F5F9'; }; mi.onmouseleave = function () { mi.style.background = 'none'; };
          mi.onclick = function (ev) { ev.stopPropagation(); close(); fn(); };
          return mi;
        }
        // The signature-only view is gone: the signature is embedded in the document
        // itself (with the signer's name and date), so a separate "here is the
        // squiggle" screen shows less than the PDF does.
        // Download the COMPLETED copy — r.file_url is the blank original, which is
        // why this opened an empty form. Fall back to the original only when no
        // completed copy exists, and say so rather than pretending.
        menu.appendChild(item('\uD83D\uDC41', 'View form', false, function () {
          openPdfPopup(fileUrl(r.filled_file_url || r.file_url), r.form_title || 'Form');
        }));

        /* REVIEW AND COUNTER-SIGN.

           Offered only while there is nothing to see yet: counter-signing twice would
           mean two agency signatures on one agreement, and the server refuses it with a
           409 anyway. Once it is done the entry becomes the finished document. */
        var _csOff = r.requires_countersign !== undefined && r.requires_countersign !== null && !Number(r.requires_countersign);
        if (!r.countersigned_at && !_csOff) {   // a form set to need none offers no counter-sign
          menu.appendChild(item('\u270D\uFE0F', 'Review & counter-sign', false, function () {
            /* RE-FIND THE HOST, DO NOT REUSE THE CAPTURED ONE.

               `el` is whichever #fm-comp existed when these kebabs were wired. Any
               re-render since - a tab click, a background refresh - has replaced it,
               and writing into the old node updates a div no longer on the page: the
               counter-signature saved, the email went, and the row still read
               "Awaiting review" until the tab was clicked again. */
            openCountersign(r, function () {
              var host = document.querySelector('#fm-comp');
              if (host) { renderCompleted(host.parentNode || host); }
            });
          }));
        } else {
          menu.appendChild(item('\uD83D\uDCDC', 'View the counter-signed PDF', false, function () {
            if (!r.countersigned_file_url) {
              toast('\u2139\uFE0F', 'No stamped copy', 'The counter-signature is recorded, but the PDF could not be stamped. The original form is unchanged.', '#B45309');
              return;
            }
            openPdfPopup(fileUrl(r.countersigned_file_url), (r.form_title || 'Form') + ' (counter-signed)');
          }));
          if (r.countersigned_at) {
            menu.appendChild(item('\uD83D\uDCE8', 'Share with staff or email\u2026', false, function () {
              openShareDialog(r, function () {
                var host = document.querySelector('#fm-comp');
                if (host) { renderCompleted(host.parentNode || host); }
              });
            }));
          }
        }
        // Send the completed copy to the address configured ON THE FORM: for
        // submissions signed before that address was set, and to re-send one that
        // still shows as "Not sent".
        if (r.form_notify_email) {
          menu.appendChild(item('\uD83D\uDCE4', (r.notified_at ? 'Email the copy again' : 'Email the copy') + ' to ' + r.form_notify_email, false, function () {
            Api.post('/admin/managed-forms/signoffs/' + r.id + '/email', {})
              .then(function (d) { toast('\u2709', 'Sent', (d && d.message) || 'Copy emailed.', '#16A34A'); renderCompleted(el.parentNode || el); })
              .catch(function (e) { toast('\u26A0', 'Could not send', (e && e.message) || '', '#B91C1C'); });
          }));
        }
        menu.appendChild(item('⬇️', r.filled_file_url ? 'Download completed form' : 'Download blank form (not completed)', false, function () {
          if (window.KT && KT.openFile) { KT.openFile(fileUrl(r.filled_file_url || r.file_url), { title: r.title || r.form_title || 'Form', label: 'Form' }); }
          else { openUrl(fileUrl(r.filled_file_url || r.file_url)); }
        }));
        /* RETURN IT, rather than opening a blank mailto.

           The old entry handed the admin their desktop mail client with an empty
           message and no record anywhere that a form had been questioned. Nothing made
           the form outstanding for the parent again either, so even a perfectly worded
           email left them with no way to resubmit. */
        if (!r.countersigned_at) {
          /* data-kt-inpage OR THE SHELL EATS THE CLICK.
 
             app-v2-shell treats any control whose label matches /\bback\b/ as a back
             button, swallows the click and navigates history. "Send back to the signer"
             matches, so choosing it jumped to the previous screen and the dialog never
             opened. The attribute is the documented opt-out for an in-page action. */
          var backItem = item('↩️',
            (r.correction_requested_at && !r.corrected_at) ? 'Sent back \u2014 waiting on the signer' : 'Send back to the signer',
            false, function () {
              if (r.correction_requested_at && !r.corrected_at) {
                toast('\u23F3', 'Already sent back',
                  'This was returned ' + fmtStamp(r.correction_requested_at) + ' and is waiting for them to resubmit.', '#B45309');
                return;
              }
              openReturnDialog(r, function () {
                var host = document.querySelector('#fm-comp');
                if (host) { renderCompleted(host.parentNode || host); }
              });
            });
          /* Auditors get a comment node, not a button (item() hides every action but
             view/download for them), and a comment has no setAttribute — the ⋮ menu on
             Completed threw for every auditor (ticket #119, 2026-10-07). */
          if (backItem.nodeType === 1) backItem.setAttribute('data-kt-inpage', '1');
          menu.appendChild(backItem);
        }

        /* WITHDRAW THE SIGNATURE.

           The one action here that removes a record rather than a note about one, so the
           confirm says exactly what goes and what happens next — the completed PDF, the
           copy filed on the signer's own record, and the form becoming outstanding for
           them again. That last part is usually the reason somebody is doing this: the
           wrong person signed, or signed the wrong thing.

           The server checks the caller is an admin or director of this agency; this menu
           entry is the convenience, not the control. */
        menu.appendChild(item('🗑', 'Delete this sign-off', true, function () {
          var who = (((r.first_name || '') + ' ' + (r.last_name || '')).trim()) || r.signer_name || r.email || 'this person';
          var msg = 'Withdraw ' + who + '’s signature on “' + (r.form_title || 'this form') + '”?\n\n'
            + 'The completed PDF and their filed copy are deleted, and the form becomes outstanding for them again. '
            + 'This is recorded in the audit log and cannot be undone.';
          Promise.resolve(KT.confirm ? KT.confirm(msg) : confirm(msg)).then(function (ok) {
            if (!ok) { return; }
            Api.delete('/admin/managed-forms/signoffs/' + r.id).then(function (d) {
              toast('🗑️', 'Signature withdrawn', (d && d.message) || '', '#B91C1C');
              renderCompleted(el.parentNode || el);
            }).catch(function (e) {
              toast('⚠️', 'Could not delete', (e && e.message) || '', '#B91C1C');
            });
          });
        }));
        document.body.appendChild(menu);
        var rect = btn.getBoundingClientRect();
        var mw = menu.offsetWidth || 190, mh = menu.offsetHeight || 150;
        menu.style.left = Math.max(8, Math.min(rect.right - mw, innerWidth - mw - 8)) + 'px';
        menu.style.top = (rect.bottom + 6 + mh > innerHeight - 8 ? Math.max(8, rect.top - mh - 6) : rect.bottom + 6) + 'px';
        function close() { if (menu.parentNode) menu.remove(); document.removeEventListener('click', onDoc, true); }
        function onDoc(ev) { if (!menu.contains(ev.target) && ev.target !== btn) close(); }
        setTimeout(function () { document.addEventListener('click', onDoc, true); }, 0);
      });
    });
  }

  /* SEND A COMPLETED FORM BACK FOR CORRECTION.

     The note is mandatory here as well as on the server. A form returned with no reason
     is a rejection the parent cannot act on, and they resubmit the same thing - which
     costs another round trip and teaches them the portal is noise.

     It does not close on a backdrop click: it holds text somebody typed. */
  function openReturnDialog(r, onDone) {
    var who = (((r.first_name || '') + ' ' + (r.last_name || '')).trim()) || r.signer_name || 'the signer';
    var to = (r.email || '').trim();

    var ov = document.createElement('div');
    ov.className = 'kt-scrim';
    ov.setAttribute('data-no-modal-guard', '1');
    ov.style.cssText = 'position:fixed;inset:0;z-index:2147483001;display:flex;align-items:center;justify-content:center;padding:20px;';
    ov.innerHTML = '<div style="background:#fff;border-radius:16px;max-width:520px;width:100%;max-height:92vh;overflow:auto;box-shadow:0 24px 60px rgba(0,0,0,.35);">'
      + '<div style="background:linear-gradient(135deg,#1B3A63 0%,#265B7A 50%,#2F8C86 100%);color:#fff;padding:14px 18px;">'
        + '<div style="font-size:10.5px;font-weight:800;letter-spacing:1.2px;opacity:.75;">SEND BACK FOR CORRECTION</div>'
        + '<div style="font-size:16px;font-weight:800;margin-top:2px;">' + esc(r.form_title || 'Form') + '</div>'
        + '<div style="font-size:12px;opacity:.85;margin-top:2px;">Completed by ' + esc(who) + ' \u00B7 ' + esc(fmtStamp(r.signed_at)) + '</div>'
      + '</div>'
      + '<div style="padding:20px;">'
        + '<label for="fm-rt-note" style="display:block;font-size:11.5px;font-weight:800;color:#64748B;text-transform:uppercase;letter-spacing:.5px;margin-bottom:6px;">What needs changing</label>'
        + '<textarea id="fm-rt-note" rows="4" maxlength="2000" placeholder="e.g. The start date is missing, and the emergency contact number has a digit missing."'
          + ' style="width:100%;box-sizing:border-box;border:1px solid #CBD5E1;border-radius:10px;padding:10px 12px;font-size:13px;font-family:inherit;resize:vertical;"></textarea>'
        + '<div style="font-size:11.5px;color:#94A3B8;margin-top:6px;line-height:1.5;">This is the only thing they are told, so be specific.</div>'
        + '<div style="margin-top:14px;background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:12px 14px;font-size:12.5px;color:#475569;line-height:1.6;">'
          + '<strong>What happens:</strong> the form becomes outstanding for ' + esc(who) + ' again with their answers still in it, and '
          + (to ? ('an email goes to <strong>' + esc(to) + '</strong>')
                : '<strong>no email can be sent \u2014 there is no address on their account</strong>')
          + '. This submission is kept exactly as it is; their correction arrives as a new one.'
        + '</div>'
        + '<div id="fm-rt-err" style="display:none;margin-top:12px;background:#FEF2F2;border:1px solid #FECACA;color:#B91C1C;border-radius:10px;padding:10px 12px;font-size:12.5px;"></div>'
        + '<div style="display:flex;gap:10px;margin-top:18px;">'
          /* THIRD control in this one feature caught by the shell's /\bback\b/ rule -
             the kebab entry, the counter-sign "Back to the form", and now the submit
             button itself, whose label is "Send it back". Any button in this codebase
             whose text contains the word "back" needs this attribute or the shell
             swallows the click and navigates history instead. */
          + '<button id="fm-rt-go" data-kt-inpage="1" style="flex:1;background:#B45309;color:#fff;border:0;border-radius:10px;padding:12px;font-weight:800;font-size:13px;cursor:pointer;">Send it back</button>'
          + '<button id="fm-rt-cancel" style="flex:0 0 auto;background:#F1F5F9;color:#334155;border:0;border-radius:10px;padding:12px 18px;font-weight:700;font-size:13px;cursor:pointer;">Cancel</button>'
        + '</div>'
      + '</div></div>';
    document.body.appendChild(ov);

    var err = ov.querySelector('#fm-rt-err');
    function fail(m) { err.textContent = m; err.style.display = ''; }
    ov.querySelector('#fm-rt-cancel').onclick = function () { ov.remove(); };

    var go = ov.querySelector('#fm-rt-go');
    go.onclick = function () {
      err.style.display = 'none';
      var note = (ov.querySelector('#fm-rt-note').value || '').trim();
      if (note.length < 3) { fail('Please say what needs changing \u2014 they have nothing else to go on.'); return; }
      go.disabled = true; go.textContent = 'Sending\u2026';
      Api.post('/admin/managed-forms/signoffs/' + r.id + '/return', { note: note }).then(function (d) {
        ov.remove();
        /* Report whether it actually reached them. A parent who is never told is the
           whole failure mode this feature is meant to remove. */
        toast(d && d.sent ? '\u21A9\ufe0f' : '\u26A0', d && d.sent ? 'Sent back' : 'Recorded, not emailed',
          (d && d.message) || '', d && d.sent ? '#B45309' : '#B91C1C');
        if (onDone) { onDone(); }
      }).catch(function (e) {
        go.disabled = false; go.textContent = 'Send it back';
        fail((e && e.message) || 'Could not send it back.');
      });
    };
  }

  /* SHARE A COUNTER-SIGNED FORM (2026-10-20). Anthony: "with counter signing a form under
     forms manager add option to send form to a staff member/educator or to a specific
     email. If sent to staff such as educator send a brief email indicating new counter
     signed documents available under documents".

     Staff picked here get the counter-signed copy FILED to their own Documents, plus a
     short email and a bell notice saying it is there (no attachment). A typed address has
     no account, so it gets the PDF attached. The list comes from the server and is
     re-checked there: this agency's educators, home visitors, directors and admins
     (a director: their own centres). Used in step 2 of counter-signing and from the ⋮
     menu of a form already counter-signed. */
  var shareStaffCache = null;
  var SHARE_ROLE = { educator: 'Educator', home_visitor: 'Home visitor', centre_director: 'Director', agency_admin: 'Admin' };
  function loadShareStaff() {
    if (shareStaffCache) { return Promise.resolve(shareStaffCache); }
    return Api.get('/admin/managed-forms/share-recipients').then(function (d) {
      shareStaffCache = (d && d.staff) || [];
      return shareStaffCache;
    });
  }
  function sharePickerHtml(px, open) {
    var L = 'font-size:11px;font-weight:800;color:#64748B;text-transform:uppercase;letter-spacing:.5px;';
    var F = 'width:100%;box-sizing:border-box;border:1px solid #CBD5E1;border-radius:9px;padding:7px 10px;font-size:13px;font-family:inherit;';
    return '<details id="' + px + '-share"' + (open ? ' open' : '') + ' style="background:#fff;border:1px solid #E5E7EB;border-radius:12px;padding:12px 16px;margin-top:12px;">'
      + '<summary style="cursor:pointer;font-size:13px;font-weight:800;color:#0F172A;list-style-position:inside;">'
        + '📨 Share with staff or another email' + (open ? '' : ' <span style="font-weight:600;color:#94A3B8;font-size:12px;">optional</span>')
        + '<span id="' + px + '-count" style="margin-left:6px;font-size:11px;font-weight:800;color:#0E7490;"></span></summary>'
      + '<div style="margin-top:10px;">'
        + '<div style="display:flex;align-items:center;gap:8px;margin-bottom:6px;"><span style="' + L + '">Staff</span>'
          + '<span style="font-size:11.5px;color:#94A3B8;">filed to their Documents, with a short email</span></div>'
        + '<input id="' + px + '-find" type="search" data-kt-nofit="1" placeholder="Search staff by name or email…" style="' + F + 'margin-bottom:6px;">'
        + '<div id="' + px + '-list" data-kt-scroll="1" style="max-height:176px;overflow:auto;border:1px solid #E5E7EB;border-radius:9px;">'
          + '<div style="padding:10px 12px;font-size:12.5px;color:#94A3B8;">Loading staff…</div></div>'
        + '<div style="display:flex;align-items:center;gap:8px;margin:12px 0 6px;"><span style="' + L + '">Other email addresses</span>'
          + '<span style="font-size:11.5px;color:#94A3B8;">the PDF is attached</span></div>'
        + '<input id="' + px + '-emails" type="text" data-kt-nofit="1" inputmode="email" autocomplete="off" placeholder="name@example.com, another@example.com" style="' + F + '">'
        + '<div style="' + L + 'margin:12px 0 6px;">Message <span style="text-transform:none;font-weight:600;color:#94A3B8;letter-spacing:0;">optional, included in the email</span></div>'
        + '<textarea id="' + px + '-msg" rows="2" maxlength="1000" placeholder="e.g. FYI, Ava’s allergy plan is now approved." style="' + F + 'resize:vertical;"></textarea>'
      + '</div></details>';
  }
  function wireSharePicker(root, px) {
    var $ = function (id) { return root.querySelector('#' + px + '-' + id); };
    var picked = {};
    var staff = [];
    function count() {
      var n = Object.keys(picked).length;
      var e = parseEmails().list.length;
      var parts = [];
      if (n) { parts.push(n + ' staff'); }
      if (e) { parts.push(e + ' email' + (e === 1 ? '' : 's')); }
      $('count').textContent = parts.length ? '· ' + parts.join(', ') : '';
    }
    function paint() {
      var q = ($('find').value || '').trim().toLowerCase();
      var rows = staff.filter(function (u) {
        return !q || (u.name || '').toLowerCase().indexOf(q) !== -1 || (u.email || '').toLowerCase().indexOf(q) !== -1;
      });
      $('list').innerHTML = rows.length ? rows.map(function (u) {
        return '<label style="display:flex;align-items:center;gap:9px;padding:7px 11px;border-bottom:1px solid #F1F5F9;cursor:pointer;font-size:13px;">'
          + '<input type="checkbox" data-uid="' + u.id + '"' + (picked[u.id] ? ' checked' : '') + ' style="width:15px;height:15px;flex:0 0 auto;margin:0;">'
          + '<span style="min-width:0;flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><strong style="color:#0F172A;">' + esc(u.name) + '</strong>'
          + (u.email ? ' <span style="color:#94A3B8;">' + esc(u.email) + '</span>' : ' <span style="color:#B45309;">no email, Documents only</span>') + '</span>'
          + '<span style="flex:0 0 auto;font-size:10.5px;font-weight:800;color:#475569;background:#F1F5F9;border-radius:999px;padding:2px 8px;">' + esc(SHARE_ROLE[u.role] || 'Staff') + '</span>'
          + '</label>';
      }).join('') : '<div style="padding:10px 12px;font-size:12.5px;color:#94A3B8;">' + (staff.length ? 'No one matches.' : 'No staff to share with.') + '</div>';
    }
    function parseEmails() {
      var raw = ($('emails').value || '').split(/[\s,;]+/).filter(Boolean);
      var bad = raw.filter(function (e) { return !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(e); });
      return { list: raw.filter(function (e) { return bad.indexOf(e) === -1; }), bad: bad };
    }
    $('list').addEventListener('change', function (e) {
      var uid = e.target && e.target.getAttribute('data-uid');
      if (!uid) { return; }
      if (e.target.checked) { picked[uid] = true; } else { delete picked[uid]; }
      count();
    });
    $('find').addEventListener('input', paint);
    $('emails').addEventListener('input', count);
    loadShareStaff().then(function (list) { staff = list; paint(); })
      .catch(function () { $('list').innerHTML = '<div style="padding:10px 12px;font-size:12.5px;color:#B91C1C;">Could not load staff. You can still type an email address.</div>'; });
    return {
      /* null when nothing is chosen; {error} when an address does not parse. */
      value: function () {
        var em = parseEmails();
        if (em.bad.length) { return { error: '"' + em.bad[0] + '" does not look like an email address.' }; }
        var ids = Object.keys(picked).map(Number);
        if (!ids.length && !em.list.length) { return null; }
        return { share_user_ids: ids, share_emails: em.list, share_message: ($('msg').value || '').trim() || null };
      }
    };
  }
  /* "Filed to the Documents of A and B · emailed c@d" — what actually happened, not what was asked. */
  function sharedSummary(sh) {
    if (!sh) { return ''; }
    var bits = [];
    if (sh.filed && sh.filed.length) { bits.push('In the Documents of ' + sh.filed.join(', ')); }
    if (sh.emailed && sh.emailed.length) { bits.push('PDF emailed to ' + sh.emailed.join(', ')); }
    if (sh.skipped && sh.skipped.length) { bits.push('Not emailed: ' + sh.skipped.join('; ')); }
    return bits.join('. ') + (bits.length ? '.' : '');
  }

  function openShareDialog(r, onDone) {
    if (document.getElementById('sh-share')) { return; }
    var ov = document.createElement('div');
    ov.className = 'kt-scrim';
    ov.setAttribute('data-no-modal-guard', '1');
    ov.style.cssText = 'position:fixed;inset:0;z-index:2147483001;display:flex;align-items:center;justify-content:center;padding:18px;';
    ov.innerHTML = '<div style="background:#F6F9FC;border-radius:16px;width:100%;max-width:560px;max-height:92vh;display:flex;flex-direction:column;overflow:hidden;box-shadow:0 30px 80px -20px rgba(8,20,40,.6);">'
      + '<div style="background:linear-gradient(135deg,#1B3A63 0%,#265B7A 50%,#2F8C86 100%);color:#fff;padding:13px 16px;display:flex;align-items:center;gap:12px;">'
        + '<div style="min-width:0;flex:1;"><div style="font-size:10.5px;font-weight:800;letter-spacing:1.2px;opacity:.75;">SHARE COUNTER-SIGNED FORM</div>'
        + '<div style="font-size:15px;font-weight:800;margin-top:2px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' + esc(r.form_title || 'Form') + '</div>'
        + (r.shared_to ? '<div style="font-size:11.5px;opacity:.8;margin-top:1px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">Already shared with ' + esc(r.shared_to) + '</div>' : '')
        + '</div>'
        + '<button id="sh-x" type="button" aria-label="Close" style="background:rgba(255,255,255,.14);color:#fff;border:0;border-radius:9px;width:32px;height:32px;font-size:16px;cursor:pointer;">✕</button>'
      + '</div>'
      + '<div style="flex:1;overflow:auto;padding:4px 16px 14px;">' + sharePickerHtml('sh', true)
        + '<div id="sh-err" style="display:none;margin-top:12px;background:#FEF2F2;border:1px solid #FECACA;color:#B91C1C;border-radius:10px;padding:9px 12px;font-size:12.5px;"></div></div>'
      + '<div style="background:#fff;border-top:1px solid #E5E7EB;padding:11px 16px;display:flex;gap:10px;justify-content:flex-end;">'
        + '<button id="sh-cancel" type="button" style="background:#F1F5F9;color:#334155;border:0;border-radius:10px;padding:9px 16px;font-weight:700;font-size:13px;cursor:pointer;">Cancel</button>'
        + '<button id="sh-go" type="button" style="background:#1F6080;color:#fff;border:0;border-radius:10px;padding:9px 18px;font-weight:800;font-size:13px;cursor:pointer;">Share</button>'
      + '</div></div>';
    document.body.appendChild(ov);
    var picker = wireSharePicker(ov, 'sh');
    var err = ov.querySelector('#sh-err');
    function close() { if (ov.parentNode) { ov.parentNode.removeChild(ov); } }
    ov.querySelector('#sh-x').onclick = close;
    ov.querySelector('#sh-cancel').onclick = close;
    ov.querySelector('#sh-go').onclick = function () {
      var v = picker.value();
      if (!v) { err.textContent = 'Choose a staff member or type an email address.'; err.style.display = ''; return; }
      if (v.error) { err.textContent = v.error; err.style.display = ''; return; }
      err.style.display = 'none';
      var btn = ov.querySelector('#sh-go');
      btn.disabled = true; btn.textContent = 'Sharing…';
      Api.post('/admin/managed-forms/signoffs/' + r.id + '/share', v).then(function (d) {
        close();
        var sh = d && d.shared;
        toast('📨', 'Shared', sharedSummary(sh) || 'Shared.', sh && sh.skipped && sh.skipped.length ? '#B45309' : '#16A34A');
        if (onDone) { onDone(); }
      }).catch(function (e) {
        btn.disabled = false; btn.textContent = 'Share';
        err.textContent = (e && e.message) || 'Could not share it.'; err.style.display = '';
      });
    };
  }

  /* REVIEW, THEN COUNTER-SIGN. TWO STEPS, IN THAT ORDER.

     Counter-signing asserts that somebody READ the thing. A flow that offers the pen
     from a table row lets an admin sign a document they have never opened, which turns
     the assertion into a rubber stamp. So the form itself opens first, full size, and
     the pen is only reachable from the second step.

     The signature is captured and SHOWN before anything is submitted. Clicking a button
     that both signs and sends in one motion gives no chance to look at what was drawn;
     here the last click is "Complete", with the signature visible above it.

     It does NOT close on a backdrop click. Every other dialog in this screen does, but
     none of the others holds a review note somebody typed - losing that to a stray click,
     or to a text selection that ends outside the panel, is not a fair trade for the
     convenience of dismissing it.
  */
  function openCountersign(r, onDone) {
    /* ONE AT A TIME. Two of these on screen means two elements carrying every id this
       dialog looks itself up by, and the second one silently drives the first: the
       visible panel stops responding while the hidden one changes step. A double-tap on
       the kebab is enough to cause it. */
    if (document.getElementById('cs-step1')) { return; }
    var who = (((r.first_name || '') + ' ' + (r.last_name || '')).trim()) || r.signer_name || r.email || 'the parent';
    var parentTo = (r.email || '').trim();
    var agencyTo = (r.form_notify_email || '').trim();
    var formUrl = fileUrl(r.filled_file_url || r.file_url);
    var nativeApp = !!(window.KT && KT.isNativeApp && KT.isNativeApp() && KT.renderDocumentInto);
    var signature = null;
    var annotated = null;   // {base64, notes} once the reviewer adds anything

    var ov = document.createElement('div');
    ov.className = 'kt-scrim';
    ov.setAttribute('data-no-modal-guard', '1');
    ov.style.cssText = 'position:fixed;inset:0;z-index:2147483001;display:flex;align-items:center;justify-content:center;padding:18px;';

    function stepPill(n, label, on) {
      return '<span style="display:inline-flex;align-items:center;gap:6px;font-size:11.5px;font-weight:800;'
        + 'color:' + (on ? '#fff' : 'rgba(255,255,255,.55)') + ';">'
        + '<span style="width:19px;height:19px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;'
        + 'background:' + (on ? '#22B1B3' : 'rgba(255,255,255,.18)') + ';color:#fff;font-size:11px;">' + n + '</span>'
        + label + '</span>';
    }

    ov.innerHTML = '<div style="background:#F6F9FC;border-radius:16px;width:100%;max-width:960px;height:min(92vh,1100px);'
        + 'display:flex;flex-direction:column;overflow:hidden;box-shadow:0 30px 80px -20px rgba(8,20,40,.6);">'
      /* header */
      + '<div style="background:linear-gradient(135deg,#1B3A63 0%,#265B7A 50%,#2F8C86 100%);color:#fff;padding:13px 16px;display:flex;align-items:center;gap:14px;flex:0 0 auto;flex-wrap:wrap;">'
        /* flex-basis, so on a phone the title keeps a usable width and the step pills
           wrap underneath instead of squeezing it to one word per line. */
        + '<div style="min-width:0;flex:1 1 220px;">'
          + '<div style="font-size:10.5px;font-weight:800;letter-spacing:1.2px;opacity:.75;">REVIEW &amp; COUNTER-SIGN</div>'
          + '<div style="font-size:15.5px;font-weight:800;margin-top:2px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">'
            + esc(r.form_title || 'Form') + '</div>'
          + '<div style="font-size:11.5px;opacity:.8;margin-top:1px;">Completed by ' + esc(who) + ' · ' + esc(fmtStamp(r.signed_at)) + '</div>'
        + '</div>'
        + '<div id="cs-steps" style="display:flex;gap:14px;align-items:center;">'
          + '<span id="cs-p1">' + stepPill(1, 'Review', true) + '</span>'
          + '<span style="opacity:.4;">→</span>'
          + '<span id="cs-p2">' + stepPill(2, 'Counter-sign', false) + '</span>'
        + '</div>'
        + '<button id="cs-x" type="button" aria-label="Close" style="background:rgba(255,255,255,.14);color:#fff;border:0;'
          + 'border-radius:9px;width:34px;height:34px;font-size:17px;line-height:1;cursor:pointer;flex:0 0 auto;">✕</button>'
      + '</div>'

      /* ── step 1: the form, full size, plus anything the reviewer wants to add ── */
      + '<div id="cs-step1" style="flex:1;display:flex;flex-direction:column;min-height:0;">'
        + (formUrl
            ? (nativeApp
                /* The app's WebView cannot draw a PDF in a frame (a blank panel); the
                   viewer's pdf.js fills this host instead, after the dialog is built. */
                ? '<div id="cs-frame" data-kt-scroll="1" style="flex:1;overflow:auto;background:#0B1220;padding:14px 12px;min-height:0;"></div>'
                : '<iframe id="cs-frame" src="' + esc(formUrl) + '" title="Completed form" '
                  + 'style="flex:1;width:100%;border:0;background:#fff;min-height:0;"></iframe>')
            : '<div style="flex:1;display:flex;align-items:center;justify-content:center;color:#64748B;background:#fff;">'
              + 'This form was signed as a read-and-sign notice, so there is no PDF to review.</div>')
        + '<div style="flex:0 0 auto;background:#fff;border-top:1px solid #E5E7EB;padding:12px 16px;">'
          + '<div style="display:flex;align-items:baseline;gap:8px;margin-bottom:6px;">'
            + '<label for="cs-note" style="font-size:11px;font-weight:800;color:#64748B;text-transform:uppercase;letter-spacing:.5px;">Add information</label>'
            + '<span style="font-size:11.5px;color:#94A3B8;">optional — appears on the counter-signature page and in the email</span>'
            + (formUrl ? '<button id="cs-annotate" type="button" style="margin-left:auto;background:#0E7490;border:0;border-radius:8px;padding:6px 12px;font-size:12px;font-weight:800;color:#fff;cursor:pointer;white-space:nowrap;">'
                + (r.fillable ? '✎ Edit the form' : '✎ Add information to the form') + '</button>' : '')
            + (formUrl ? '<button id="cs-newtab" type="button" style="background:#F1F5F9;border:0;border-radius:8px;padding:6px 11px;font-size:12px;font-weight:700;color:#334155;cursor:pointer;white-space:nowrap;">Open in a new tab</button>' : '')
          + '</div>'
          + '<textarea id="cs-note" rows="2" maxlength="2000" placeholder="e.g. Reviewed against the enrolment record. Allergy plan confirmed. Approved." '
            + 'style="width:100%;box-sizing:border-box;border:1px solid #CBD5E1;border-radius:10px;padding:9px 12px;font-size:13px;font-family:inherit;resize:vertical;"></textarea>'
        + '</div>'
      + '</div>'

      /* ── step 2: sign, look at it, complete ── */
      + '<div id="cs-step2" hidden style="flex:1;overflow:auto;background:#F6F9FC;padding:20px;display:none;">'
        + '<div style="max-width:560px;margin:0 auto;">'
          + '<div style="background:#fff;border:1px solid #E5E7EB;border-radius:12px;padding:16px 18px;">'
            + '<div style="font-size:11px;font-weight:800;color:#64748B;text-transform:uppercase;letter-spacing:.5px;margin-bottom:8px;">You are counter-signing</div>'
            + '<div style="font-size:14px;color:#0F172A;line-height:1.7;">'
              + '<strong>' + esc(r.form_title || 'Form') + '</strong><br>'
              + 'Completed by ' + esc(who) + ' on ' + esc(fmtStamp(r.signed_at))
            + '</div>'
            + '<div id="cs-noteview" style="margin-top:12px;"></div>'
            + '<div id="cs-addedview"></div>'
          + '</div>'

          + '<div style="background:#fff;border:1px solid #E5E7EB;border-radius:12px;padding:16px 18px;margin-top:12px;">'
            + '<div style="font-size:11px;font-weight:800;color:#64748B;text-transform:uppercase;letter-spacing:.5px;margin-bottom:8px;">Your signature</div>'
            + '<div id="cs-sigbox" style="border:2px dashed #CBD5E1;border-radius:10px;background:#FBFDFF;min-height:96px;'
              + 'display:flex;align-items:center;justify-content:center;padding:10px;">'
              + '<button id="cs-sign" type="button" style="background:#065F46;color:#fff;border:0;border-radius:10px;'
                + 'padding:10px 18px;font-weight:800;font-size:13px;cursor:pointer;">✍️ Add your signature</button>'
            + '</div>'
            + '<div style="font-size:11.5px;color:#94A3B8;margin-top:8px;line-height:1.5;">'
              + 'Added on a new final page. Nothing the parent signed is altered.</div>'
          + '</div>'

          + '<label style="display:flex;align-items:flex-start;gap:9px;margin-top:12px;font-size:13px;color:#334155;cursor:pointer;'
            + 'background:#fff;border:1px solid #E5E7EB;border-radius:12px;padding:14px 16px;">'
            + '<input type="checkbox" id="cs-send" checked style="margin-top:2px;width:16px;height:16px;cursor:pointer;">'
            + '<span>Email the counter-signed copy to both sides'
              + '<span style="display:block;font-size:11.5px;color:#94A3B8;margin-top:2px;">'
                + (parentTo ? esc(parentTo) : '<em>no address on the signer’s account</em>')
                + ' &amp; ' + (agencyTo ? esc(agencyTo) : '<em>no address set on the form</em>')
              + '</span></span>'
          + '</label>'
          + sharePickerHtml('cs', false)
          + '<div id="cs-err" style="display:none;margin-top:12px;background:#FEF2F2;border:1px solid #FECACA;color:#B91C1C;'
            + 'border-radius:10px;padding:10px 12px;font-size:12.5px;"></div>'
        + '</div>'
      + '</div>'

      /* footer */
      + '<div style="flex:0 0 auto;background:#fff;border-top:1px solid #E5E7EB;padding:12px 16px;display:flex;gap:10px;align-items:center;">'
        /* Same hijack: "Back to the form" matches the shell's back rule, so without
           data-kt-inpage this navigated away from the dialog instead of returning to
           step 1. */
        + '<button id="cs-back" hidden type="button" data-kt-inpage="1" style="background:#F1F5F9;color:#334155;border:0;border-radius:10px;'
          + 'padding:11px 16px;font-weight:700;font-size:13px;cursor:pointer;">← Back to the form</button>'
        + '<button id="cs-cancel" type="button" style="background:#F1F5F9;color:#334155;border:0;border-radius:10px;'
          + 'padding:11px 16px;font-weight:700;font-size:13px;cursor:pointer;">Cancel</button>'
        /* THE OTHER ANSWER TO A REVIEW.
 
           Reviewing a form has two possible outcomes - accept it, or ask for a fix - and
           until now only one of them was reachable from here. An admin who opened the
           document, found a problem and wanted it corrected had to close the dialog,
           find the row again and open a different menu entry. data-kt-inpage because the
           label contains "back", which the shell otherwise claims as history navigation. */
        + '<button id="cs-sendback" type="button" data-kt-inpage="1" style="background:#FEF3C7;color:#92400E;'
          + 'border:1px solid #FDE68A;border-radius:10px;padding:11px 16px;font-weight:700;font-size:13px;'
          + 'cursor:pointer;">↩️ Send back for correction</button>'
        + '<div style="flex:1;"></div>'
        + '<button id="cs-next" type="button" style="background:#1F6080;color:#fff;border:0;border-radius:10px;'
          + 'padding:11px 20px;font-weight:800;font-size:13px;cursor:pointer;">Next: counter-sign →</button>'
        + '<button id="cs-done" hidden disabled type="button" style="background:#065F46;color:#fff;border:0;border-radius:10px;'
          + 'padding:11px 20px;font-weight:800;font-size:13px;cursor:not-allowed;opacity:.45;">Complete counter-signature</button>'
      + '</div>'
      + '</div>';

    document.body.appendChild(ov);

    var $ = function (id) { return ov.querySelector(id); };
    var err = $('#cs-err');
    var csShare = wireSharePicker(ov, 'cs');
    function fail(m) { err.textContent = m; err.style.display = ''; }
    function close() { if (ov.parentNode) { ov.parentNode.removeChild(ov); } }

    $('#cs-x').onclick = close;
    $('#cs-cancel').onclick = close;
    if ($('#cs-newtab')) { $('#cs-newtab').onclick = function () { openUrl(formUrl); }; }
    if (nativeApp && formUrl && $('#cs-frame')) { KT.renderDocumentInto($('#cs-frame'), formUrl, { title: r.form_title || 'Form' }); }

    /* EDITING THE DOCUMENT ITSELF, not just adding a note beside it.

       The parent's PDF is flattened by the time it gets here, so kt-form-filler has
       no AcroForm fields to fill and reports the form as not fillable. kt-form-annotate
       draws onto the page instead, on a COPY - `filled_file_url` still points at exactly
       what the parent signed. */
    function afterEdit(res, label) {
      ov.style.display = 'flex';
      if (!res) { return; }
      annotated = res;
      var b = $('#cs-annotate');
      b.textContent = '✎ ' + label + ' — edit again';
      b.style.background = '#065F46';
      /* Show the edited copy, so what is reviewed on screen is what gets sent. */
      var fr = $('#cs-frame');
      if (fr && nativeApp) {
        var bin = atob(res.base64), bytes = new Uint8Array(bin.length);
        for (var bi = 0; bi < bin.length; bi++) { bytes[bi] = bin.charCodeAt(bi); }
        KT.renderDocumentInto(fr, bytes.buffer, { title: r.form_title || 'Form' });
      } else if (fr) { fr.src = 'data:application/pdf;base64,' + res.base64; }
    }

    if ($('#cs-annotate')) {
      $('#cs-annotate').onclick = function () {

        /* A FILLABLE FORM IS EDITED THROUGH ITS OWN FIELDS.

           The copy the parent returned is FLATTENED - the AcroForm fields were written
           into the page and discarded - so there is nothing left on it to type into.
           The fields still exist on the blank template, so review reopens THAT with the
           parent's answers loaded and the reviewer corrects or completes them in the
           same boxes the parent used. Writing a teal note on top of a form that has a
           proper empty field for the thing being added would be the wrong answer.

           A non-fillable form (a scan, a PDF with no fields) has nothing to reopen, so
           it keeps the annotate layer. */
        if (r.fillable) {
          if (!KT.formFiller) { toast('⚠', 'Not available', 'The form editor did not load.', '#B91C1C'); return; }
          ov.style.display = 'none';
          Api.get('/admin/managed-forms/' + r.managed_form_id + '/signoff/' + r.id).then(function (d) {
            var sg = (d && d.signoff) || {};
            var vals = {};
            try {
              vals = typeof sg.field_values === 'string' ? (JSON.parse(sg.field_values) || {}) : (sg.field_values || {});
            } catch (e) { vals = {}; }
            var before = JSON.parse(JSON.stringify(vals));
            return KT.formFiller.open({
              id: r.managed_form_id,
              title: (r.form_title || 'Form'),
              fileUrl: fileUrl(sg.file_url || r.file_url),   // the BLANK template, which still has its fields
              draftValues: vals,
              reviewMode: true,
              reviewSignature: sg.signature || null,
              reviewSignerName: r.signer_name || '',
              reviewSignedOn: (d && d.stamp) || fmtStamp(r.signed_at)   // the stored signature stamp, re-printed as signed
            }).then(function (res) {
              if (!res || !res.base64) { ov.style.display = 'flex'; return; }
              /* WHICH FIELDS CHANGED, NAMED INDIVIDUALLY. The rebuilt document carries
                 the parent's own signature, so it has to say exactly what the agency
                 altered - otherwise the counter-signature quietly certifies answers the
                 parent never gave. */
              var changes = [];
              var after = res.values || {};
              Object.keys(after).forEach(function (k) {
                var av = String(after[k] == null ? '' : after[k]);
                var bv = String(before[k] == null ? '' : before[k]);
                if (av !== bv) {
                  changes.push({ page: 1, text: bv
                    ? ('Field "' + k + '" changed from "' + bv + '" to "' + av + '"')
                    : ('Field "' + k + '" completed: "' + av + '"') });
                }
              });
              afterEdit({ base64: res.base64, notes: changes },
                changes.length ? (changes.length + ' field' + (changes.length === 1 ? '' : 's') + ' changed') : 'form rebuilt');
            });
          }).catch(function (e) {
            ov.style.display = 'flex';
            toast('⚠', 'Could not open the form', (e && e.message) || '', '#B91C1C');
          });
          return;
        }

        if (!KT.formAnnotate) { toast('⚠', 'Not available', 'The form editor did not load.', '#B91C1C'); return; }
        ov.style.display = 'none';
        KT.formAnnotate.open({ url: formUrl, title: r.form_title || 'Form' }).then(function (res) {
          afterEdit(res, res ? (res.notes.length + ' addition' + (res.notes.length === 1 ? '' : 's')) : '');
        }).catch(function () { ov.style.display = 'flex'; });
      };
    }

    /* THE PANES CARRY AN INLINE display, SO `hidden` ALONE DOES NOTHING.

       `el.hidden` works by way of the UA rule [hidden]{display:none}, which an inline
       style attribute outranks - and both panes set their own display to lay out the
       viewer. Setting hidden flipped the attribute while the pane stayed on screen:
       step 2 was "active" and invisible behind step 1. Drive display directly for the
       panes, and keep hidden for the buttons, which have no inline display. */
    function show(step) {
      var s1 = $('#cs-step1'), s2 = $('#cs-step2');
      s1.style.display = (step === 1) ? 'flex' : 'none';
      s2.style.display = (step === 2) ? 'block' : 'none';
      s1.hidden = step !== 1;
      s2.hidden = step !== 2;
      $('#cs-next').hidden = step !== 1;
      $('#cs-done').hidden = step !== 2;
      $('#cs-back').hidden = step !== 2;
      $('#cs-cancel').hidden = step !== 1;
      $('#cs-sendback').hidden = step !== 1;
      $('#cs-p1').innerHTML = stepPill(1, 'Review', step === 1);
      $('#cs-p2').innerHTML = stepPill(2, 'Counter-sign', step === 2);
    }

    /* CLOSE THIS ONE BEFORE OPENING THE NEXT.
 
       Leaving the review dialog stacked behind the return dialog means two panels
       carrying ids this screen looks itself up by, and dismissing the front one reveals
       a counter-signature flow for a form that has just been sent back - which is a
       state that should no longer be reachable. One window at a time. */
    $('#cs-sendback').onclick = function () {
      close();
      openReturnDialog(r, onDone);
    };

    $('#cs-next').onclick = function () {
      /* Carry the note forward as written. Showing it back on the signing step is the
         last chance to notice a typo that is about to be printed onto a PDF and mailed
         to a family. */
      var note = ($('#cs-note').value || '').trim();
      var adds = (annotated && annotated.notes) ? annotated.notes : [];
      $('#cs-addedview').innerHTML = adds.length
        ? '<div style="font-size:11px;font-weight:800;color:#64748B;text-transform:uppercase;letter-spacing:.5px;margin:12px 0 4px;">'
          + (r.fillable ? 'Changed on the form itself' : 'Added to the form itself') + '</div>'
          + adds.map(function (a) {
              return '<div style="background:#ECFEFF;--kt-edge:#0E7490;border-radius:8px;padding:8px 11px;'
                + 'font-size:12.5px;color:#155E75;line-height:1.5;margin-bottom:6px;white-space:pre-wrap;">'
                + '<strong>Page ' + a.page + ':</strong> ' + esc(a.text) + '</div>';
            }).join('')
        : '';
      $('#cs-noteview').innerHTML = note
        ? '<div style="font-size:11px;font-weight:800;color:#64748B;text-transform:uppercase;letter-spacing:.5px;margin-bottom:4px;">Information you added</div>'
          + '<div style="background:#F8FAFC;--kt-edge:#22B1B3;border-radius:8px;padding:9px 11px;font-size:13px;color:#334155;line-height:1.55;white-space:pre-wrap;">'
          + esc(note) + '</div>'
        : '<div style="font-size:12.5px;color:#94A3B8;">No extra information added.</div>';
      show(2);
    };
    $('#cs-back').onclick = function () { err.style.display = 'none'; show(1); };

    $('#cs-sigbox').addEventListener('click', function (e) {
      if (e.target.id !== 'cs-sign' && e.target.id !== 'cs-redo') { return; }
      /* The pad sits at z-index 2147482000 and this panel at 2147483001, so summoning it
         from here paints it behind: the canvas is live but from the user's seat nothing
         happened. Stand the dialog down while the pad is up rather than trade z-indexes
         with a component several full-screen sheets already summon. */
      ov.style.display = 'none';
      KT.signaturePad({
        title: 'Counter-sign this form',
        subtitle: 'Your signature is added on a new final page. Nothing the parent signed is altered.',
        okLabel: 'Use this signature'
      }).then(function (dataUrl) {
        /* 'flex', not '' — clearing the property drops the inline display:flex this
           overlay relies on for centring, and the panel comes back adrift at the left
           edge and clipped. Restore the value, never just unset it. */
        ov.style.display = 'flex';
        if (!dataUrl) { return; }
        signature = dataUrl;
        $('#cs-sigbox').style.border = '1px solid #E5E7EB';
        $('#cs-sigbox').style.background = '#fff';
        $('#cs-sigbox').innerHTML = '<div style="width:100%;display:flex;align-items:center;gap:12px;">'
          + '<img src="' + esc(dataUrl) + '" alt="Your signature" style="max-height:80px;max-width:70%;">'
          + '<button id="cs-redo" type="button" style="margin-left:auto;background:#F1F5F9;border:0;border-radius:9px;'
          + 'padding:8px 13px;font-size:12.5px;font-weight:700;color:#334155;cursor:pointer;">Sign again</button></div>';
        $('#cs-done').disabled = false;
        $('#cs-done').style.opacity = '1';
        $('#cs-done').style.cursor = 'pointer';
      }).catch(function () { ov.style.display = 'flex'; });
    });

    $('#cs-done').onclick = function () {
      if (!signature) { fail('Please add your signature first.'); return; }
      var shareV = csShare.value();
      if (shareV && shareV.error) { fail(shareV.error); return; }
      err.style.display = 'none';
      var btn = $('#cs-done');
      btn.disabled = true; btn.textContent = 'Counter-signing…';
      var sendOn = !!$('#cs-send').checked;   // read now: close() takes the dialog away
      Api.post('/admin/managed-forms/signoffs/' + r.id + '/countersign', {
        signature: signature,
        note: ($('#cs-note').value || '').trim() || null,
        send: !!$('#cs-send').checked,
        annotated_pdf: annotated ? annotated.base64 : null,
        annotations: annotated ? annotated.notes : null,
        share_user_ids: shareV ? shareV.share_user_ids : null,
        share_emails: shareV ? shareV.share_emails : null,
        share_message: shareV ? shareV.share_message : null
      }).then(function (d) {
        close();
        /* Say who it actually reached, not who it was aimed at. A suppressed parent is a
           silent non-delivery otherwise, and the admin carries on believing the family
           has their copy. */
        var sent = (d && d.sent_to) || [];
        var shareMsg = sharedSummary(d && d.shared);
        /* The stamped copy is made by the server's worker a minute later (2026-11-06), so
           say what is true now - recorded, on its way - not "sent". */
        if (d && d.pending) {
          var will = d.will_send_to || [];
          var willShare = d.will_share || [];
          toast('✍️', 'Counter-signed',
            'The counter-signed copy is being prepared'
              + (will.length ? ' and will be emailed to ' + will.join(' and ')
                             : (!sendOn ? '. No email will be sent' : '. Nobody can be emailed for this form'))
              + (willShare.length ? '. It will also be shared with ' + willShare.join(', ') : '')
              + '. This takes a minute or two.',
            (will.length || !sendOn) ? '#16A34A' : '#B45309');
          if (onDone) { onDone(); }
          return;
        }
        toast('✍️', 'Counter-signed',
          (sent.length ? ('Sent to ' + sent.join(' and ') + '.')
                      : (($('#cs-send') && !$('#cs-send').checked)
                          ? 'Recorded. No email was sent.'
                          : 'Recorded, but nothing could be emailed — check the delivery settings for this agency.'))
            + (shareMsg ? ' ' + shareMsg : ''),
          sent.length ? '#16A34A' : '#B45309');
        if (onDone) { onDone(); }
      }).catch(function (e) {
        btn.disabled = false; btn.textContent = 'Complete counter-signature';
        fail((e && e.message) || 'Could not counter-sign.');
      });
    };

    show(1);
  }

  function viewSignoff(r) {
    Api.get('/admin/managed-forms/' + r.managed_form_id + '/signoff/' + r.id).then(function (d) {
      var s = d && d.signoff; if (!s) return;
      var who = (((s.first_name || '') + ' ' + (s.last_name || '')).trim()) || s.signer_name || s.email || '';
      var ov = document.createElement('div');
      ov.className = 'kt-scrim';
      ov.setAttribute('data-no-modal-guard', '1');
      ov.style.cssText = 'position:fixed;inset:0;z-index:2147483001;display:flex;align-items:center;justify-content:center;padding:20px;';
      ov.innerHTML = '<div style="background:#fff;border-radius:16px;max-width:460px;width:100%;overflow:hidden;box-shadow:0 24px 60px rgba(0,0,0,.35);">'
        + '<div style="padding:18px 20px;border-bottom:1px solid #EEF2F6;"><div style="font-size:16px;font-weight:800;">' + esc(s.form_title) + '</div><div style="font-size:12.5px;color:#64748B;margin-top:2px;">Signed by ' + esc(who) + ' · ' + esc(fmtDate(s.signed_at)) + '</div></div>'
        + '<div style="padding:20px;">'
        + '<div style="font-size:11.5px;font-weight:800;color:#64748B;text-transform:uppercase;letter-spacing:.5px;margin-bottom:8px;">Signature</div>'
        + (s.signature ? '<img src="' + esc(s.signature) + '" alt="signature" style="max-width:100%;border:1px solid #E5E7EB;border-radius:10px;background:#fff;">' : '<div style="color:#94A3B8;">No signature on file.</div>')
        /* The signature stamp: Signed date + time, IP address, approximate location (SignatureStamp, 2026-11-27). */
        + (KT.sigStampHtml ? KT.sigStampHtml(d.stamp, 'font-size:11.5px;line-height:1.55;color:#64748B;margin-top:8px') : '')
        + (d.countersign_stamp && KT.sigStampHtml
            ? '<div style="font-size:11.5px;font-weight:800;color:#64748B;text-transform:uppercase;letter-spacing:.5px;margin:14px 0 4px;">Counter-signed by ' + esc(s.countersigner_name || 'the agency') + '</div>'
              + KT.sigStampHtml(d.countersign_stamp, 'font-size:11.5px;line-height:1.55;color:#64748B')
            : '')
        + '<div style="display:flex;gap:10px;margin-top:16px;">'
        + '<button id="fm-vform" style="flex:1;background:#1F6080;color:#fff;border:0;border-radius:10px;padding:11px;font-weight:800;font-size:13px;cursor:pointer;">Open the form (PDF)</button>'
        + '<button id="fm-vclose" style="flex:0 0 auto;background:#F1F5F9;color:#334155;border:0;border-radius:10px;padding:11px 18px;font-weight:700;font-size:13px;cursor:pointer;">Close</button>'
        + '</div></div></div>';
      document.body.appendChild(ov);
      ov.querySelector('#fm-vform').onclick = function () { openPdfPopup(fileUrl(s.file_url), s.form_title || 'Form'); };
      ov.querySelector('#fm-vclose').onclick = function () { ov.remove(); };
      ov.addEventListener('click', function (e) { if (e.target === ov) ov.remove(); });
    }).catch(function (e) { toast('⚠️', 'Could not load', e.message || '', '#B91C1C'); });
  }

  try {
    ['platform_admin', 'agency_admin', 'centre_director', 'auditor'].forEach(function (r) {
      if (KT.Shell && KT.Shell.registerScreen) KT.Shell.registerScreen(r + ':forms-manager', render);
    });
  } catch (e) {}
  KT.renderFormsManager = render;
  /* Open Forms Manager on a given tab (used by #prospect-ndas). */
  KT.openFormsManagerTab = function (tab) { FM_START = tab; location.replace('#forms-manager'); };
})();
