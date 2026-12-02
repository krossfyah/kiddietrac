/* Kiddietrac v22p3.5 - Onboarding wizard
   Multi-step capture for new users (admin, director, educator, guardian).
   Auto-triggers on first dashboard load when user.onboarded_at is null.
   Re-runnable from the user management 'Reopen onboarding' link, so admins
   can hand the wizard back to a user whose profile needs more detail.
*/
(function (window) {
  'use strict';
  if (!window.KT || !window.KT.Shell) return;
  var Shell = window.KT.Shell;

  function token() { return sessionStorage.getItem('kt_token') || localStorage.getItem('kt_token'); }
  function apiBase() { return (window.KT && window.KT.API_BASE) || 'https://api.kiddietrac.com/api/v1'; }
  function getUser() { try { return JSON.parse(sessionStorage.getItem('kt_user') || '{}'); } catch (e) { return {}; } }
  function setUser(u) { sessionStorage.setItem('kt_user', JSON.stringify(u)); }
  function role() { var u = getUser(); return (u && (u.primary_role || (u.roles && u.roles[0]))) || ''; }
  /* A RESELLER IS NOT AN AGENCY ADMIN BEING SET UP (2026-10-21). It holds agency-admin
     access in the agencies it owns, so the wizard took it for one and its last steps
     rewrote the agency (country, currency, branding, team). A Reseller gets its own short
     setup: its own profile only - never a step or a save that touches an agency. Two-step
     sign-in follows from the shell's own gate. */
  function isReseller() {
    var u = getUser(), rs = (u && u.roles) || [];
    return rs.indexOf('reseller_admin') !== -1 && rs.indexOf('platform_admin') === -1;
  }
  function esc(s) { return s == null ? '' : String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }

  // Best-effort device fingerprint for analytics (which device families onboard).
  // { type: 'Android' | 'Apple iPhone' | 'Apple iPad' | 'Desktop / laptop' | 'Other',
  //   detail: native-app flag + trimmed user-agent }. Never throws.
  function detectDevice() {
    var type = 'Other', native = '';
    try {
      var ua = navigator.userAgent || '';
      var C = window.Capacitor;
      if (C && typeof C.getPlatform === 'function') {
        var p = C.getPlatform();               // 'ios' | 'android' | 'web'
        if (p === 'android') { type = 'Android'; native = 'KiddieTrac Android app · '; }
        else if (p === 'ios') { type = /iPad/i.test(ua) ? 'Apple iPad' : 'Apple iPhone'; native = 'KiddieTrac iOS app · '; }
      }
      if (type === 'Other') {                   // browser (no native shell)
        if (/Android/i.test(ua)) type = 'Android';
        else if (/iPhone/i.test(ua)) type = 'Apple iPhone';
        else if (/iPad/i.test(ua) || (/Macintosh/i.test(ua) && navigator.maxTouchPoints > 1)) type = 'Apple iPad';
        else if (/Windows|Macintosh|Linux|CrOS/i.test(ua)) type = 'Desktop / laptop';
      }
      return { type: type, detail: (native + ua).slice(0, 160) };
    } catch (e) { return { type: type, detail: native }; }
  }

  async function api(method, path, body) {
    var opts = { method: method, headers: { 'Authorization': 'Bearer ' + token(), 'Accept': 'application/json' } };
    if (body !== undefined) { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
    var res = await fetch(apiBase() + path, opts);
    var json = await res.json().catch(function () { return {}; });
    if (!res.ok) {
      var msg = json.message || ('API ' + res.status);
      if (json.errors) {
        var first = Object.values(json.errors)[0];
        if (first && first[0]) msg = first[0];
      }
      throw new Error(msg);
    }
    return json;
  }

  // Agency-scoped calls (team invites, branding) need the active-agency header.
  async function agencyReq(method, path, body, agencyId) {
    var headers = { 'Authorization': 'Bearer ' + token(), 'Accept': 'application/json', 'Content-Type': 'application/json' };
    if (agencyId) headers['X-Active-Agency-Id'] = String(agencyId);
    var res = await fetch(apiBase() + path, { method: method, headers: headers, body: JSON.stringify(body || {}) });
    var json = await res.json().catch(function () { return {}; });
    if (!res.ok) {
      var m = json.message || ('API ' + res.status);
      if (json.errors) { var f = Object.values(json.errors)[0]; if (f && f[0]) m = f[0]; }
      throw new Error(m);
    }
    return json;
  }
  function agencyPost(path, body, agencyId) { return agencyReq('POST', path, body, agencyId); }
  function agencyPatch(path, body, agencyId) { return agencyReq('PATCH', path, body, agencyId); }

  // ─── Field config per role ───────────────────────────────────────────
  var COMMON_STEPS = [
    { id: 'profile', title: 'Your profile', subtitle: 'Confirm the basics so people know who they are messaging.' },
    { id: 'address', title: 'Address & emergency contact', subtitle: 'Where you are and who to reach in an emergency.' },
    { id: 'role',    title: '',           subtitle: '' }, // populated per-role
  ];

  // v22p83: countries offered at onboarding. Selecting one applies the agency's
  // currency, locale and compliance frameworks (see CurrencyController).
  var ONBOARD_COUNTRIES = [
    { code: 'CA', label: '🇨🇦 Canada' },
    { code: 'US', label: '🇺🇸 United States' },
    { code: 'GB', label: '🇬🇧 United Kingdom' },
    { code: 'AU', label: '🇦🇺 Australia' },
    { code: 'NZ', label: '🇳🇿 New Zealand' },
    { code: 'IE', label: '🇮🇪 Ireland' },
  ];

  function roleStepConfig(r) {
    if (r === 'agency_admin') {
      return {
        title: 'About your organization',
        subtitle: 'Quick details about your agency for billing and compliance.',
        fields: [
          { k: 'country',                      label: 'Country (sets currency & childcare/PCI/privacy compliance)', type: 'select', options: ONBOARD_COUNTRIES.map(function (c) { return c.label; }) },
          { k: 'business_name',                label: 'Business / legal entity name', type: 'text', placeholder: 'KiddieTrac Inc.' },
          { k: 'business_registration_number', label: 'Business / tax registration number',  type: 'text', placeholder: 'e.g. HST/CRA, EIN, VAT' },
          { k: 'billing_email',                label: 'Billing email',                 type: 'email' },
          { k: 'target_centre_count',          label: 'Number of centres you operate', type: 'number' },
        ],
      };
    }
    if (r === 'centre_director') {
      return {
        title: 'About your role',
        subtitle: 'Your credentials help families understand who is caring for their child.',
        fields: [
          { k: 'years_experience',     label: 'Years of experience',                       type: 'number' },
          { k: 'rece_number',          label: 'RECE registration number',                  type: 'text', placeholder: 'College of ECE Ontario #' },
          { k: 'first_aid_expiry',     label: 'First aid certification expiry',           type: 'date' },
          { k: 'supervisor_qualified', label: 'Supervisor-qualified under CCEYA?',         type: 'select', options: ['Yes', 'No'] },
          { k: 'languages_spoken',     label: 'Languages spoken (comma-separated)',        type: 'text', placeholder: 'English, French' },
        ],
      };
    }
    if (r === 'educator') {
      return {
        title: 'About your role',
        subtitle: 'Your credentials and specialties help with room assignments.',
        fields: [
          { k: 'rece_number',       label: 'RECE registration number',         type: 'text', placeholder: 'College of ECE Ontario #' },
          { k: 'first_aid_expiry',  label: 'First aid certification expiry',  type: 'date' },
          { k: 'cpr_expiry',        label: 'CPR certification expiry',         type: 'date' },
          { k: 'specialty',         label: 'Specialty room',                   type: 'select', options: ['Infant', 'Toddler', 'Preschool', 'Kindergarten', 'School-age', 'Mixed'] },
          { k: 'languages_spoken',  label: 'Languages spoken (comma-separated)', type: 'text', placeholder: 'English, French' },
        ],
      };
    }
    if (r === 'home_visitor') {
      return {
        title: 'About your role',
        subtitle: 'A few details about your home-visiting practice.',
        fields: [
          { k: 'credentials',      label: 'Credentials / certification',        type: 'text', placeholder: 'e.g. RECE, ECE diploma' },
          { k: 'first_aid_expiry', label: 'First aid certification expiry',      type: 'date' },
          { k: 'languages_spoken', label: 'Languages spoken (comma-separated)',  type: 'text', placeholder: 'English, French' },
          { k: 'coverage_area',    label: 'Coverage area / neighbourhoods',      type: 'text' },
          { k: 'caseload',         label: 'Approximate caseload (families)',     type: 'number' },
        ],
      };
    }
    if (r === 'sales_rep') {
      return {
        title: 'About you',
        subtitle: 'A few details for your sales profile.',
        fields: [
          { k: 'job_title',     label: 'Job title',               type: 'text', placeholder: 'Account Executive' },
          { k: 'work_phone',    label: 'Work phone',              type: 'tel' },
          { k: 'territory',     label: 'Territory / region',      type: 'text', placeholder: 'e.g. Ontario' },
          { k: 'calendar_link', label: 'Booking / calendar link', type: 'text', placeholder: 'https://calendly.com/' },
        ],
      };
    }
    // guardian
    return {
      title: 'About your family',
      subtitle: 'A few extra details so the centre can communicate with you properly.',
      fields: [
        { k: 'preferred_contact',  label: 'Preferred way to receive updates', type: 'select', options: ['Email', 'SMS', 'In-app push'] },
        { k: 'employer',           label: 'Employer (for emergency reach)',   type: 'text' },
        { k: 'work_phone',         label: 'Work phone',                       type: 'tel' },
        { k: 'authorized_pickups', label: 'Other people authorized to pick up (one per line)', type: 'textarea' },
        /* Photo permission is not a field here (2026-11-06): it was one answer per parent, saved where nothing read
           it. It has its own step after the children, one answer per child (renderPhotoStep). */
      ],
    };
  }

  // ─── Wizard renderer ─────────────────────────────────────────────────
  // v22p91: agency admins get two extra steps after the role step — "Invite
  // your team" and (only if their plan includes it) "White-label branding".
  // So the step list is built dynamically; we fetch the agency's feature flags
  // first to decide whether the white-label step applies.
  function render(container, ctx) {
    var user = (ctx && ctx.user) || getUser();
    var r = role();
    container.innerHTML = '<div style="max-width:760px;margin:48px auto;padding:40px;text-align:center;color:#64748B;font-size:14px;">Loading your setup…</div>';
    (async function () {
      var whiteLabel = false;
      if (r === 'agency_admin' && user.agency_id && !isReseller()) {
        try {
          var f = await api('GET', '/admin/agencies/' + user.agency_id + '/features');
          whiteLabel = !!(f && f.flags && f.flags.white_label);
        } catch (e) { /* default: no white-label step */ }
      }
      buildWizard(container, user, r, whiteLabel);
    })();
  }

  function removeOnbOverlay() {
    var el = document.getElementById('kt-onboarding-overlay');
    if (el && el.parentNode) el.parentNode.removeChild(el);
  }

  function buildWizard(container, user, r, whiteLabel) {
    var roleStep = roleStepConfig(r);
    COMMON_STEPS[2].title = roleStep.title;
    COMMON_STEPS[2].subtitle = roleStep.subtitle;

    // Render onboarding as a DIMMED MODAL POPOUT over the portal — the portal
    // must not be visible/usable behind the setup flow. We mount a fixed,
    // full-viewport overlay on <body> (position:fixed is reliable there, immune
    // to any transformed portal ancestor) and reassign `container` to it so all
    // the existing #kt-* queries + submit/validate keep working unchanged.
    try { container.innerHTML = ''; } catch (e) {}
    removeOnbOverlay();
    var overlay = document.createElement('div');
    overlay.id = 'kt-onboarding-overlay';
    overlay.style.cssText = 'position:fixed;inset:0;z-index:5000;background:rgba(8,15,30,0.74);'
      + '-webkit-backdrop-filter:blur(4px);backdrop-filter:blur(4px);overflow-y:auto;overflow-x:hidden;'
      + 'display:flex;align-items:flex-start;justify-content:center;'
      /* Clear the status bar and the system nav bar (2026-10-20, Closed Testing Report issue 7):
         the APK draws under both, so a flat 24px put the header under the clock and the last
         fields under the back/home bar. */
      + 'padding:calc(24px + var(--kt-safe-top, env(safe-area-inset-top, 0px))) 14px calc(32px + var(--kt-safe-bottom, env(safe-area-inset-bottom, 0px)));';
    document.body.appendChild(overlay);
    container = overlay;

    var steps = isReseller()
      ? [{ id: 'profile', title: 'Your profile', subtitle: 'Just the basics - you can change them any time in Settings.' }]
      : COMMON_STEPS.slice();
    if (r === 'guardian' && !isReseller()) {
      steps.push({
        id: 'children',
        title: 'About your children',
        subtitle: 'A photo so staff recognise them, and what the room needs to know to keep them safe.',
      });
      /* PHOTO PERMISSION IN SIGN-UP (2026-11-06, Anthony: "add this to the onboarding wizard with parents onboarding
         to the system to ask these questions as well"). The same per-child question as the portal's own prompt
         (kt-photo-consent.js), saved the same way (/me/photo-consent, source "onboarding"). Only the primary parent
         chooses (App\Support\MediaConsent::decidersFor); another parent sees what applies, read only. */
      if (window.KT && KT.photoConsent) {
        steps.push({ id: 'photos', title: 'Photo permission', subtitle: 'What educators may do with photos and videos of each of your children.' });
      }
    }
    /* A RESTORED FAMILY RE-CONFIRMS (rrc1201): someone signing in as staff who is also a parent of the restored family
       still owes their children's new photos, so they get the children step too (the server will not finish without). */
    var _rc = user.reconfirm || null;
    if (_rc && _rc.children && _rc.children.length && r !== 'guardian' && !isReseller()) {
      steps.push({ id: 'children', title: 'About your children',
        subtitle: 'Your family was restored: a current photo of each child, and what the room needs to know.' });
    }
    if (r === 'agency_admin' && !isReseller()) {
      steps.push({ id: 'team', title: 'Invite your team', subtitle: 'Add directors and educators (optional — you can do this anytime).' });
      if (whiteLabel) steps.push({ id: 'whitelabel', title: 'Make it yours', subtitle: 'Your plan includes white-label branding — add your logo and colours.' });
    }

    var state = {
      /* Pick up where they left off. This used to be a hard 0: every sign-in
         restarted the wizard at step 1, and because nothing reached the server
         until the final step, an interrupted run lost everything typed along the
         way. Progress is now saved after each step and the furthest step kept in
         profile_extras.onboarding_step. Clamped to the current step list — that
         list is built from the user's role, so a stored index can outlive it. */
      step: (function () {
        var pe = user.profile_extras || {};
        var n = parseInt(pe.onboarding_step, 10);
        if (!(n > 0)) { return 0; }
        return Math.min(n, steps.length - 1);
      })(),
      steps: steps,
      data: {
        first_name:    user.first_name || '',
        last_name:     user.last_name || '',
        sex:           user.sex || '',
        ethnicity:     (user.profile_extras && user.profile_extras.ethnicity) || '',
        preferred_name: user.preferred_name || '',
        phone:         user.phone || '',
        direct_phone:  (user.profile_extras && user.profile_extras.direct_phone) || '',
        home_phone:    (user.profile_extras && user.profile_extras.home_phone) || '',
        // rrc1201: a restored parent's photo on file does not count - blank, so a new one is required.
        photo_url:     (user.reconfirm && user.reconfirm.parent_photo) ? '' : (user.photo_url || ''),
        username:      user.username || '',
        provider_bio:  user.provider_bio || '',
        date_of_birth: String(user.date_of_birth || '').slice(0, 10),
        // Preferred language → users.locale. Seed only if it's one of the offered
        // codes. Anthony 2026-11-27: anything else (the en-CA / en-US account default, or no
        // value) starts on English, so a first sign-in defaults to English.
        locale:        (function (l) { l = String(l || '').slice(0, 2).toLowerCase(); return ['fr', 'es', 'hi'].indexOf(l) !== -1 ? l : 'en'; })(user.locale),
      },
      isProvider: !!user.is_provider,
      role_extras: (user.profile_extras && user.profile_extras.role_extras) || {},
      address: (function () {
        var pe = user.profile_extras || {};
        /* Nothing on their profile yet, but their own provider record has an address:
           start from it so they confirm it rather than retype it (2026-10-09). */
        var pa = user.provider_address || null;
        if (pa && !pe.address_line1) {
          pe = Object.assign({}, pe, { address_line1: pa.address_line1 || '', address_line2: pa.address_line2 || '',
            city: pa.city || '', province: pa.province || '', postal_code: pa.postal_code || '' });
        }
        return {
          address_line1: pe.address_line1 || '',
          address_line2: pe.address_line2 || '',
          city: pe.city || '',
          province: pe.province || '',
          postal_code: pe.postal_code || '',
          emergency_contact_name: pe.emergency_contact_name || '',
          emergency_contact_phone: pe.emergency_contact_phone || '',
          emergency_contact_email: pe.emergency_contact_email || '',
          emergency_contact_relation: pe.emergency_contact_relation || '',
        };
      })(),
      team: [],
      whitelabel: { brand_logo_url: '', brand_primary_color: '#1F6080', brand_support_email: user.email || '', brand_privacy_url: '', brand_terms_url: '' },
      agencyId: user.agency_id,
    };

    container.innerHTML =
      '<div style="max-width:640px;width:100%;margin:8px auto;">' +
        '<div style="background:linear-gradient(135deg,#081C41,#1F6080);color:white;border-radius:18px 18px 0 0;padding:28px 32px;">' +
          '<div style="font-size:11px;font-weight:800;letter-spacing:1.5px;text-transform:uppercase;opacity:0.85;margin-bottom:8px;">Welcome to Kiddietrac</div>' +
          '<h1 style="font-family:\'Baloo 2\',system-ui,sans-serif;font-size:28px;margin:0 0 4px;font-weight:800;letter-spacing:-0.5px;">Let\'s set up your account</h1>' +
          '<p style="margin:0;opacity:0.9;font-size:14px;">A few questions to personalize your experience. You can edit any of this later from your profile.</p>' +
        '</div>' +
        '<div id="kt-onboarding-card" style="background:white;border-radius:0 0 18px 18px;padding:32px;box-shadow:0 8px 24px rgba(15,23,42,0.08);">' +
          '<div id="kt-step-bar" style="display:flex;gap:6px;margin-bottom:24px;"></div>' +
          '<div id="kt-step-title" style="margin-bottom:18px;"></div>' +
          '<div id="kt-step-body"></div>' +
          '<div id="kt-step-msg" style="font-size:13px;min-height:20px;margin-top:12px;"></div>' +
          '<div style="display:flex;justify-content:space-between;align-items:center;margin-top:24px;padding-top:18px;border-top:1px solid #E5E7EB;">' +
            '<button id="kt-back" type="button" data-kt-screen-back="1" style="padding:10px 18px;background:white;color:#475569;border:1.5px solid #CBD5E1;border-radius:10px;font-weight:600;cursor:pointer;">Back</button>' +
            '<div style="font-size:12px;color:#64748B;">Step <span id="kt-step-n">1</span> of ' + steps.length + '</div>' +
            '<button id="kt-next" type="button" style="padding:10px 24px;background:linear-gradient(135deg,#081C41,#1F6080);color:white;border:none;border-radius:10px;font-weight:700;cursor:pointer;">Next</button>' +
          '</div>' +
        '</div>' +
      '</div>';

    function drawBar() {
      var bar = container.querySelector('#kt-step-bar');
      bar.innerHTML = '';
      // Colourized progress: each completed step lights up in its own hue so the
      // bar reads as a cheerful multi-colour progression, not one flat colour.
      var palette = ['#EF4444', '#F59E0B', '#EAB308', '#10B981', '#06B6D4', '#3B82F6', '#8B5CF6', '#EC4899', '#F97316', '#14B8A6'];
      for (var i = 0; i < steps.length; i++) {
        var el = document.createElement('div');
        var done = i <= state.step;
        var col = done ? palette[i % palette.length] : '#E2E8F0';
        el.style.cssText = 'flex:1;height:7px;border-radius:4px;background:' + col + ';transition:background 220ms ease;'
          + (done ? 'box-shadow:0 1px 4px ' + col + '66;' : '');
        bar.appendChild(el);
      }
      container.querySelector('#kt-step-n').textContent = String(state.step + 1);
    }

    function drawTitle() {
      var s = steps[state.step];
      container.querySelector('#kt-step-title').innerHTML =
        '<div style="font-size:22px;font-weight:800;color:#0F172A;margin-bottom:4px;font-family:\'Baloo 2\',system-ui,sans-serif;">' + esc(s.title) + '</div>' +
        '<div style="font-size:14px;color:#64748B;">' + esc(s.subtitle) + '</div>';
    }

    function drawStep() {
      drawBar();
      drawTitle();
      var body = container.querySelector('#kt-step-body');
      body.innerHTML = '';
      var id = steps[state.step].id;
      if (id === 'profile') body.appendChild(renderProfileStep(state, container));
      else if (id === 'address') body.appendChild(renderAddressStep(state));
      else if (id === 'role') body.appendChild(renderRoleStep(state, roleStep));
      else if (id === 'children') body.appendChild(renderChildrenStep(state));
      else if (id === 'photos') body.appendChild(renderPhotoStep(state));
      else if (id === 'team') body.appendChild(renderTeamStep(state));
      else if (id === 'whitelabel') body.appendChild(renderWhiteLabelStep(state, container));

      container.querySelector('#kt-back').style.visibility = state.step === 0 ? 'hidden' : 'visible';
      container.querySelector('#kt-next').textContent = state.step === steps.length - 1 ? 'Save and continue' : 'Next';
    }

    container.querySelector('#kt-back').addEventListener('click', function () {
      // Hold on to what was typed on the step being left. Back used to discard
      // it, so a Back/Next round trip quietly emptied the fields again.
      collectCurrentStep(state, container);
      if (state.step > 0) { state.step--; drawStep(); }
    });
    container.querySelector('#kt-next').addEventListener('click', async function () {
      collectCurrentStep(state, container);
      // Validate the CURRENT step before moving on (previously validation only
      // ran at the very end, so users breezed past missing required fields).
      if (!validateStep(state, container)) return;
      if (steps[state.step].id === 'photos' && !(await savePhotoStep(state, container))) return;
      if (state.step < steps.length - 1) {
        state.step++;
        drawStep();
        saveProgress(state);
      } else {
        await submit(state, container);
      }
    });

    drawStep();
  }

  function input(label, key, value, type, placeholder, options, required) {
    type = type || 'text';
    var req = required ? ' data-req="1"' : '';
    var html;
    if (type === 'textarea') {
      html = '<textarea data-k="' + esc(key) + '"' + req + ' rows="3" placeholder="' + esc(placeholder || '') + '" style="' + inputStyle() + 'font-family:inherit;resize:vertical;">' + esc(value || '') + '</textarea>';
    } else if (type === 'select') {
      html = '<select data-k="' + esc(key) + '"' + req + ' style="' + inputStyle() + 'background:white;">' +
        '<option value="">Select…</option>' +
        (options || []).map(function (o) {
          return '<option value="' + esc(o) + '"' + (value === o ? ' selected' : '') + '>' + esc(o) + '</option>';
        }).join('') +
      '</select>';
    } else {
      html = '<input data-k="' + esc(key) + '"' + req + ' type="' + esc(type) + '" placeholder="' + esc(placeholder || '') + '" value="' + esc(value || '') + '" style="' + inputStyle() + '">';
    }
    var wrap = document.createElement('div');
    wrap.style.cssText = 'margin-bottom:14px;';
    var star = required ? ' <span style="color:#DC2626;font-weight:800;" title="Required">*</span>' : '';
    wrap.innerHTML = '<label style="display:block;font-size:13px;font-weight:700;color:#334155;margin-bottom:6px;">' + esc(label) + star + '</label>' + html;
    return wrap;
  }
  function inputStyle() {
    return 'width:100%;padding:11px 14px;border:1.5px solid #E2E8F0;border-radius:10px;font-size:14px;box-sizing:border-box;background:#fff;';
  }

  // ── Phone as separate area code + number ─────────────────────────────
  function digits(s) { return (s == null ? '' : String(s)).replace(/[^0-9]/g, ''); }
  function fmtLocal(d) { d = digits(d); if (d.length >= 7) return d.slice(0, 3) + '-' + d.slice(3, 7); if (d.length > 3) return d.slice(0, 3) + '-' + d.slice(3); return d; }
  function splitPhone(v) {
    var d = digits(v);
    if (d.length === 11 && d[0] === '1') d = d.slice(1); // strip country code
    if (d.length >= 10) return { area: d.slice(0, 3), num: fmtLocal(d.slice(3, 10)) };
    if (d.length > 3)  return { area: d.slice(0, 3), num: fmtLocal(d.slice(3)) };
    return { area: '', num: (v || '') };
  }
  function combinePhone(area, num) {
    var a = digits(area), n = digits(num);
    // A value with no digits is a note ('call the office') -- returning '' deleted it.
    if (!a && !n) return num ? String(num) : '';
    if (a && n) return '(' + a + ') ' + (n.length >= 7 ? n.slice(0, 3) + '-' + n.slice(3, 7) : n);
    return (a ? '(' + a + ') ' : '') + (num || '');
  }
  function phoneInput(label, key, value, required) {
    /* One field. The separate "Area" box was the wizard's own copy of a split that
       nothing else in the portal does any more; KT.Phone formats as you type. */
    var shown = (window.KT && KT.Phone) ? KT.Phone.format(value) : (value || '');
    var req = required ? ' data-req="1"' : '';
    var star = required ? ' <span style="color:#DC2626;font-weight:800;" title="Required">*</span>' : '';
    var wrap = document.createElement('div');
    wrap.style.cssText = 'margin-bottom:14px;';
    wrap.innerHTML =
      '<label style="display:block;font-size:13px;font-weight:700;color:#334155;margin-bottom:6px;">' + esc(label) + star + '</label>'
      + '<input data-pnum="' + esc(key) + '"' + req + ' inputmode="tel" placeholder="(416) 555-0199" value="' + esc(shown) + '" style="' + inputStyle() + '">';
    var f = wrap.querySelector('[data-pnum]');
    if (f && window.KT && KT.Phone) KT.Phone.attach(f);
    return wrap;
  }

  // ── Camera capture (take a photo instead of uploading a file) ────────
  // Uses getUserMedia for a live capture on desktop AND mobile; if the browser
  // can't grant camera access it falls back to a native capture file input
  // (which opens the device camera on phones). Result is a Blob passed to `cb`.
  function openCamera(cb) {
    var nav = window.navigator || {};
    if (!(nav.mediaDevices && nav.mediaDevices.getUserMedia)) {
      // Fallback: native camera via a capture-enabled file input.
      var fi = document.createElement('input');
      fi.type = 'file'; fi.accept = 'image/*'; fi.setAttribute('capture', 'user'); fi.style.display = 'none'; fi.setAttribute('data-kt-noface', '1');
      fi.addEventListener('change', function () { var f = fi.files && fi.files[0]; if (f) cb(f); });
      document.body.appendChild(fi); fi.click();
      setTimeout(function () { if (fi.parentNode) fi.parentNode.removeChild(fi); }, 60000);
      return;
    }
    var ov = document.createElement('div');
    ov.style.cssText = 'position:fixed;inset:0;z-index:6000;background:rgba(6,12,24,0.92);display:flex;flex-direction:column;align-items:center;justify-content:center;gap:16px;padding:20px;';
    ov.innerHTML =
      '<div style="color:#E2E8F0;font-size:14px;font-weight:700;">Center your face, then capture</div>'
      + '<video autoplay playsinline muted style="width:min(88vw,420px);aspect-ratio:1/1;object-fit:cover;border-radius:16px;background:#000;transform:scaleX(-1);"></video>'
      + '<div style="display:flex;gap:12px;">'
      +   '<button data-cam="shot" disabled style="padding:12px 22px;background:#22D3EE;color:#062B36;border:none;border-radius:10px;font-weight:800;cursor:pointer;opacity:.5;">Starting camera…</button>'
      +   '<button data-cam="cancel" style="padding:12px 18px;background:transparent;color:#CBD5E1;border:1.5px solid #475569;border-radius:10px;font-weight:700;cursor:pointer;">Cancel</button>'
      + '</div>';
    document.body.appendChild(ov);
    var video = ov.querySelector('video');
    var shotBtn = ov.querySelector('[data-cam="shot"]');
    var stream = null;
    // Capture only once the camera is actually delivering pictures.
    function ready() { if (video.videoWidth > 0 && video.readyState >= 2) { shotBtn.disabled = false; shotBtn.style.opacity = '1'; shotBtn.textContent = '📸 Capture'; } }
    video.addEventListener('loadeddata', ready); video.addEventListener('playing', ready);
    function stop() { try { if (stream) stream.getTracks().forEach(function (t) { t.stop(); }); } catch (e) {} if (ov.parentNode) ov.parentNode.removeChild(ov); }
    nav.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 1280 }, height: { ideal: 1280 } }, audio: false })
      .then(function (s) { stream = s; video.srcObject = s; })
      .catch(function () { stop(); alert('Could not access the camera. You can upload a photo instead.'); });
    ov.querySelector('[data-cam="cancel"]').addEventListener('click', stop);
    shotBtn.addEventListener('click', function () {
      if (!(video.videoWidth > 0)) return;
      var vw = video.videoWidth, vh = video.videoHeight;
      var side = Math.min(vw, vh);
      var cv = document.createElement('canvas'); cv.width = side; cv.height = side;
      var cx = cv.getContext('2d');
      // mirror horizontally to match the on-screen preview, center-crop to square
      cx.translate(side, 0); cx.scale(-1, 1);
      cx.drawImage(video, (vw - side) / 2, (vh - side) / 2, side, side, 0, 0, side, side);
      // A covered lens or a camera still waking up gives one flat colour: ask again instead of saving it.
      try {
        var px = cx.getImageData(0, 0, side, side).data, step = Math.max(4, Math.floor(px.length / 4 / 400)) * 4, lo = 255, hi = 0;
        for (var i = 0; i < px.length; i += step) { var v = (px[i] + px[i + 1] + px[i + 2]) / 3; if (v < lo) lo = v; if (v > hi) hi = v; }
        if (hi - lo < 12) { shotBtn.textContent = 'That came out blank - try again'; return; }
      } catch (e) {}
      cv.toBlob(function (blob) { stop(); if (blob) cb(blob); }, 'image/jpeg', 0.92);
    });
  }

  /* rrc1201: the account was restored and the photo has not been replaced yet. */
  function _restoredNeedsPhoto(state) {
    var u = getUser() || {};
    return !!(u.reconfirm && u.reconfirm.parent_photo && !state.data.photo_url);
  }

  function renderProfileStep(state, container) {
    var box = document.createElement('div');

    // Avatar uploader — uploads immediately to /auth/me/avatar.
    var av = document.createElement('div');
    av.style.cssText = 'display:flex;align-items:center;gap:16px;margin-bottom:18px;';
    var prevBg = state.data.photo_url ? "background:#F1F5F9 url('" + absUrlO(state.data.photo_url) + "') center/cover no-repeat;" : 'background:#F1F5F9;';
    av.innerHTML =
      '<div id="kt-av-prev" style="width:72px;height:72px;border-radius:50%;' + prevBg + 'display:flex;align-items:center;justify-content:center;color:#64748B;font-size:26px;flex-shrink:0;border:2px solid #E2E8F0;">' + (state.data.photo_url ? '' : '👤') + '</div>' +
      '<div><div style="display:flex;gap:8px;flex-wrap:wrap;">' +
        '<button type="button" id="kt-av-btn" style="background:white;color:#1F6080;border:1.5px solid #1F6080;padding:8px 14px;border-radius:9px;font-weight:600;cursor:pointer;font-size:13px;">Upload photo</button>' +
        '<button type="button" id="kt-av-cam" style="background:white;color:#1F6080;border:1.5px solid #1F6080;padding:8px 14px;border-radius:9px;font-weight:600;cursor:pointer;font-size:13px;">📷 Take photo</button>' +
        '</div>' +
        '<input id="kt-av-file" type="file" data-kt-face accept="image/png,image/jpeg,image/webp" style="display:none;">' +
        '<div id="kt-av-msg" style="font-size:11px;color:' + (_restoredNeedsPhoto(state) ? '#B45309;font-weight:700' : '#64748B') + ';margin-top:5px;">'
        + (isReseller() ? 'Optional' : _restoredNeedsPhoto(state) ? 'Your account was restored — please add a current photo of yourself.' : 'Required · upload one or take a photo now') + '</div></div>';
    var avLabel = document.createElement('div');
    avLabel.style.cssText = 'font-size:13px;font-weight:700;color:#334155;margin-bottom:6px;';
    avLabel.innerHTML = isReseller() ? 'Profile photo (optional)' : 'Profile photo <span style="color:#DC2626;font-weight:800;" title="Required">*</span>';
    box.appendChild(avLabel);
    box.appendChild(av);

    var row = document.createElement('div');
    row.style.cssText = 'display:grid;grid-template-columns:1fr 1fr;gap:12px;';
    row.appendChild(input('First name',    'first_name',     state.data.first_name, 'text', null, null, true));
    row.appendChild(input('Last name',     'last_name',      state.data.last_name,  'text', null, null, true));
    box.appendChild(row);
    // Sex — mandatory. Drives the default avatar when no photo is uploaded.
    if (!isReseller()) box.appendChild(input('Sex', 'sex', state.data.sex, 'select', null, ['Male', 'Female'], true));
    /* DATE OF BIRTH — mandatory for educators (2026-10-09: "DOB and address info needs
       to be mandatory for educators being onboarded including emergency contact"). The
       server refuses to finish an educator's onboarding without it, too. */
    if (role() === 'educator') {
      box.appendChild(input('Date of birth', 'date_of_birth', state.data.date_of_birth, 'date', null, null, true));
    }
    // Preferred language — mandatory. Sets the app locale (users.locale) so the
    // portal + emails speak the user's language from the first sign-in.
    var LANGS_ONB = [['en', 'English'], ['fr', 'Français'], ['es', 'Español'], ['hi', 'हिन्दी']];
    var langWrap = document.createElement('div');
    langWrap.style.cssText = 'margin-bottom:14px;';
    langWrap.innerHTML = '<label style="display:block;font-size:13px;font-weight:700;color:#334155;margin-bottom:6px;">Preferred language <span style="color:#DC2626;font-weight:800;" title="Required">*</span></label>'
      + '<select data-k="locale" data-req="1" style="' + inputStyle() + 'background:white;">'
      + '<option value="">Select…</option>'
      + LANGS_ONB.map(function (l) { return '<option value="' + l[0] + '"' + (state.data.locale === l[0] ? ' selected' : '') + '>' + l[1] + '</option>'; }).join('')
      + '</select>';
    box.appendChild(langWrap);
    // Race / ethnicity — optional + self-reported (analytics only). Lands in
    // state.data.ethnicity → profile_extras on submit.
    if (!isReseller()) box.appendChild(input('Race / ethnicity (optional)', 'ethnicity', state.data.ethnicity, 'select', null,
      ['White', 'Black', 'South Asian', 'Chinese', 'Filipino', 'Latin American', 'Arab',
       'Southeast Asian', 'West Asian', 'Korean', 'Japanese',
       'Indigenous (First Nations, Métis, Inuit)', 'Mixed / multiple', 'Other', 'Prefer not to say'], false));
    box.appendChild(input('Preferred name (optional, what we call you)', 'preferred_name', state.data.preferred_name));
    box.appendChild(phoneInput('Mobile phone', 'phone', state.data.phone, true));

    /* ASK ABOUT TEXT ALERTS WHILE THEY ARE TYPING THE NUMBER (2026-09-18).

       Anthony: "what can we do to allow everyone to opt in for SMS going forward."

       Texts are consent-gated per person, and the only place to say yes was a toggle
       inside Settings > Notifications behind a confirm dialog - somewhere a parent never
       goes. iLearn ended up with 52 people, 42 mobile numbers and ONE opt-in, so an
       agency-wide broadcast reached one person and reported it as a success.

       So it is asked here, directly under the mobile number, because that is the moment
       the question makes sense. UNTICKED by default and it stays that way unless they
       tick it: a pre-ticked box is not consent, and a carrier complaint is the agency's
       problem, not ours to create for them. The exact wording shown is stored with the
       answer (AuthController::updateOnboarding). */
    var smsWrap = document.createElement('div');
    smsWrap.style.cssText = 'margin:-4px 0 14px;padding:12px 14px;background:#F8FAFC;'
      + 'border:1px solid #E2E8F0;border-radius:10px;';
    var smsLab = document.createElement('label');
    smsLab.style.cssText = 'display:flex;gap:10px;align-items:flex-start;cursor:pointer;font-size:13.5px;color:#334155;line-height:1.5;';
    var smsBox = document.createElement('input');
    smsBox.type = 'checkbox';
    smsBox.setAttribute('data-sms-consent', '1');
    smsBox.setAttribute('data-kt-switch', '1');
    smsBox.style.cssText = 'margin:0;flex:0 0 auto;cursor:pointer;';   // a switch: kt-consistency-polish.css sizes it
    smsBox.checked = state.data.sms_opt_in === true;
    smsLab.appendChild(smsBox);
    var smsTxt = document.createElement('span');
    smsTxt.innerHTML = '<b>Text me alerts</b> when my child is signed in or out, and for urgent notices.'
      + '<span style="display:block;color:#64748B;font-size:12px;margin-top:4px;">'
      + 'Message frequency varies. Message and data rates may apply. Reply STOP at any time to '
      + 'stop them. Optional &mdash; leave this unticked and you will still get email and in-app notices.'
      + '</span>';
    smsLab.appendChild(smsTxt);
    smsWrap.appendChild(smsLab);
    if (!isReseller()) box.appendChild(smsWrap);

    var phRow = document.createElement('div');
    phRow.style.cssText = 'display:grid;grid-template-columns:1fr 1fr;gap:12px;';
    phRow.appendChild(phoneInput('Direct phone (optional)', 'direct_phone', state.data.direct_phone));
    phRow.appendChild(phoneInput('Home phone (optional)', 'home_phone', state.data.home_phone));
    box.appendChild(phRow);
    // Optional username — lets one person keep several accounts under one email
    // and sign in to the right one. Letters, numbers, and . _ - only.
    box.appendChild(input('Username (optional — sign in with this if you share an email across accounts)', 'username', state.data.username, 'text'));

    setTimeout(function () {
      var fileEl = box.querySelector('#kt-av-file');
      var msg = box.querySelector('#kt-av-msg');
      // Run any chosen/captured image through the cropper (reposition/zoom to fill
      // the circle) then upload the cropped result.
      function handleImage(f) {
        if (!f) return;
        if (f.size && f.size > 20 * 1024 * 1024) { msg.textContent = 'Image too large (max 20 MB)'; msg.style.color = '#DC2626'; return; }
        if (window.KT && KT.AvatarCropper) {
          KT.AvatarCropper.open(f, function (blob) { fileEl.value = ''; if (blob) uploadAvatar(blob); });
        } else {
          uploadAvatar(f);
        }
      }
      box.querySelector('#kt-av-btn').addEventListener('click', function () { fileEl.click(); });
      var camBtn = box.querySelector('#kt-av-cam');
      if (camBtn) camBtn.addEventListener('click', function () { openCamera(handleImage); });
      fileEl.addEventListener('change', function () { handleImage(fileEl.files[0]); });
      // A profile photo must show a face, checked on the device (KT.faceGate, 2026-10-30).
      function uploadAvatar(blob) {
        if (!(window.KT && KT.faceGate)) { uploadAvatarNow(blob); return; }
        KT.faceGate(blob, { who: 'self', retry: function () { fileEl.click(); } }).then(function (ok) { if (ok) uploadAvatarNow(blob); });
      }
      function uploadAvatarNow(blob) {
        msg.textContent = 'Uploading…'; msg.style.color = '#64748B';
        var fd = new FormData(); fd.append('avatar', blob, 'avatar.jpg');
        fetch(apiBase() + '/auth/me/avatar', { method: 'POST', headers: { 'Authorization': 'Bearer ' + token() }, body: fd })
          .then(function (res) { return res.json().then(function (j) { if (!res.ok) throw new Error(j.message || ('HTTP ' + res.status)); return j; }); })
          .then(function (j) {
            state.data.photo_url = j.photo_url;
            var prev = box.querySelector('#kt-av-prev');
            prev.style.cssText = 'width:72px;height:72px;border-radius:50%;background:#F1F5F9 url(\'' + absUrlO(j.photo_url) + '\') center/cover no-repeat;border:2px solid #E2E8F0;';
            prev.textContent = '';
            msg.textContent = '✓ Looking good'; msg.style.color = '#16A34A';
            try { var u = getUser(); u.photo_url = j.photo_url; setUser(u); } catch (e) {}
          })
          .catch(function (e) { msg.textContent = 'Upload failed: ' + (e.message || 'error'); msg.style.color = '#DC2626'; });
      }
    }, 0);
    return box;
  }

  function absUrlO(p) {
    if (!p) return '';
    if (/^https?:\/\//i.test(p)) return p;
    return apiBase().replace(/\/api\/v1\/?$/, '') + p;
  }

  // ── Agency-admin: invite team (directors / educators) ──────────────
  function renderTeamStep(state) {
    var box = document.createElement('div');
    box.innerHTML = '<div id="kt-team-rows"></div>' +
      '<button type="button" id="kt-team-add" style="margin-top:6px;background:white;color:#1F6080;border:1.5px dashed #1F6080;border-radius:9px;padding:9px 14px;font-weight:600;cursor:pointer;font-size:13px;">+ Add a team member</button>' +
      '<div style="margin-top:16px;background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:12px 14px;font-size:12px;color:#64748B;">Each person gets an email invite to set their password. <strong>Parents</strong> are added per family later under <strong>Families</strong> (once you’ve added children). This step is optional — skip it and add people anytime.</div>';
    var rowsWrap = box.querySelector('#kt-team-rows');

    function addRow(pre) {
      pre = pre || {};
      var row = document.createElement('div');
      row.setAttribute('data-team-row', '1');
      /* Columns in kt-mobile-app.css, keyed off [data-team-row] — inline they could not
   be collapsed, and 150px + three fields + a button does not fit a phone. */
      row.style.cssText = 'display:grid;gap:8px;align-items:center;margin-bottom:8px;';
      row.innerHTML =
        /* Blank first (2026-10-09): no role is chosen for anyone until somebody picks one. */
        '<select data-tk="role" style="' + inputStyle() + 'background:white;padding:9px 10px;">' +
          '<option value=""' + (!pre.role ? ' selected' : '') + '>Choose a role…</option>' +
          '<option value="centre_director"' + (pre.role === 'centre_director' ? ' selected' : '') + '>Centre director</option>' +
          '<option value="educator"' + (pre.role === 'educator' ? ' selected' : '') + '>Educator</option>' +
        '</select>' +
        '<input data-tk="first_name" placeholder="First name" value="' + esc(pre.first_name || '') + '" style="' + inputStyle() + 'padding:9px 10px;">' +
        '<input data-tk="last_name" placeholder="Last name" value="' + esc(pre.last_name || '') + '" style="' + inputStyle() + 'padding:9px 10px;">' +
        '<input data-tk="email" type="email" placeholder="email@agency.com" value="' + esc(pre.email || '') + '" style="' + inputStyle() + 'padding:9px 10px;">' +
        '<button type="button" data-tk-del style="background:white;border:1px solid #E2E8F0;border-radius:8px;color:#DC2626;cursor:pointer;height:38px;">×</button>';
      row.querySelector('[data-tk-del]').addEventListener('click', function () { row.remove(); });
      rowsWrap.appendChild(row);
    }

    (state.team && state.team.length ? state.team : [{}]).forEach(addRow);
    box.querySelector('#kt-team-add').addEventListener('click', function () { addRow(); });
    return box;
  }

  // ── Agency-admin: white-label branding (plan includes it) ──────────
  function renderWhiteLabelStep(state, container) {
    var box = document.createElement('div');
    var wl = state.whitelabel;
    var prevBg = wl.brand_logo_url ? "background:#F8FAFC url('" + absUrlO(wl.brand_logo_url) + "') center/contain no-repeat;" : 'background:#F8FAFC;';
    box.innerHTML =
      '<div style="display:flex;align-items:center;gap:14px;margin-bottom:16px;">' +
        '<div id="kt-wl-prev" style="width:120px;height:64px;border:1px solid #E2E8F0;border-radius:10px;' + prevBg + 'display:flex;align-items:center;justify-content:center;color:#64748B;font-size:22px;flex-shrink:0;">' + (wl.brand_logo_url ? '' : '🖼') + '</div>' +
        '<div><button type="button" id="kt-wl-btn" style="background:white;color:#1F6080;border:1.5px solid #1F6080;padding:8px 14px;border-radius:9px;font-weight:600;cursor:pointer;font-size:13px;">Upload your logo</button>' +
          '<input id="kt-wl-file" type="file" accept="image/png,image/jpeg,image/svg+xml,image/webp" style="display:none;">' +
          '<div id="kt-wl-msg" style="font-size:11px;color:#64748B;margin-top:5px;">PNG/SVG, max 2 MB</div></div>' +
      '</div>';
    // Primary colour — pick from the colour WHEEL or type a hex; the two stay in
    // sync. The wheel input carries data-k so it's the value that gets collected.
    var colorRow = document.createElement('div');
    colorRow.style.cssText = 'margin-bottom:14px;';
    colorRow.innerHTML = '<label style="display:block;font-size:13px;font-weight:700;color:#334155;margin-bottom:6px;">Primary colour</label>'
      + '<div style="display:flex;align-items:center;gap:10px;">'
      + '<input id="kt-wl-wheel" data-k="brand_primary_color" type="color" value="' + esc(wl.brand_primary_color || '#1F6080') + '" title="Pick from the colour wheel" style="width:54px;height:42px;border:1.5px solid #E2E8F0;border-radius:10px;padding:3px;cursor:pointer;background:#fff;">'
      + '<input id="kt-wl-hex" type="text" value="' + esc(wl.brand_primary_color || '#1F6080') + '" placeholder="#1F6080" maxlength="7" style="' + inputStyle() + 'max-width:140px;font-family:monospace;text-transform:lowercase;">'
      + '<span id="kt-wl-swatch" style="width:30px;height:30px;border-radius:50%;border:1px solid #E2E8F0;flex-shrink:0;background:' + esc(wl.brand_primary_color || '#1F6080') + ';"></span>'
      + '</div>';
    box.appendChild(colorRow);
    box.appendChild(input('Support email', 'brand_support_email', wl.brand_support_email, 'email'));
    var r2 = document.createElement('div');
    r2.style.cssText = 'display:grid;grid-template-columns:1fr 1fr;gap:12px;';
    r2.appendChild(input('Privacy policy URL', 'brand_privacy_url', wl.brand_privacy_url, 'text', 'https://…/privacy'));
    r2.appendChild(input('Terms & conditions URL', 'brand_terms_url', wl.brand_terms_url, 'text', 'https://…/terms'));
    box.appendChild(r2);

    setTimeout(function () {
      var fileEl = box.querySelector('#kt-wl-file');
      var msg = box.querySelector('#kt-wl-msg');
      box.querySelector('#kt-wl-btn').addEventListener('click', function () { fileEl.click(); });

      // Keep the colour wheel, hex box and swatch in sync.
      var wheel = box.querySelector('#kt-wl-wheel');
      var hex = box.querySelector('#kt-wl-hex');
      var sw = box.querySelector('#kt-wl-swatch');
      if (wheel && hex && sw) {
        wheel.addEventListener('input', function () { hex.value = wheel.value.toLowerCase(); sw.style.background = wheel.value; });
        hex.addEventListener('input', function () {
          var v = hex.value.trim(); if (v && v[0] !== '#') v = '#' + v;
          if (/^#[0-9a-fA-F]{6}$/.test(v)) { wheel.value = v; sw.style.background = v; }
        });
      }
      fileEl.addEventListener('change', function () {
        var f = fileEl.files[0]; if (!f) return;
        if (f.size > 2 * 1024 * 1024) { msg.textContent = 'Max 2 MB'; msg.style.color = '#DC2626'; return; }
        msg.textContent = 'Uploading…'; msg.style.color = '#64748B';
        var fd = new FormData(); fd.append('image', f);
        fetch(apiBase() + '/marketing/images', { method: 'POST', headers: { 'Authorization': 'Bearer ' + token() }, body: fd })
          .then(function (res) { return res.json().then(function (j) { if (!res.ok) throw new Error(j.message || ('HTTP ' + res.status)); return j; }); })
          .then(function (j) {
            wl.brand_logo_url = j.url || '';
            var prev = box.querySelector('#kt-wl-prev');
            prev.style.cssText = 'width:120px;height:64px;border:1px solid #E2E8F0;border-radius:10px;background:#F8FAFC url(\'' + absUrlO(wl.brand_logo_url) + '\') center/contain no-repeat;';
            prev.textContent = '';
            msg.textContent = '✓ Uploaded'; msg.style.color = '#16A34A';
          })
          .catch(function (e) { msg.textContent = 'Upload failed: ' + (e.message || 'error'); msg.style.color = '#DC2626'; });
      });
    }, 0);
    return box;
  }
  function renderAddressStep(state) {
    var box = document.createElement('div');
    // Required for educators (2026-10-09): address and one emergency contact.
    var reqA = role() === 'educator';
    box.appendChild(input('Street address',  'address_line1', state.address.address_line1, 'text', null, null, reqA));
    box.appendChild(input('Apt / unit (optional)', 'address_line2', state.address.address_line2));
    // City full-width, then Province + Postal side by side — the old 3-across
    // row squished the postal field on phones (it truncated "L9V1C4").
    box.appendChild(input('City', 'city', state.address.city, 'text', null, null, reqA));
    /* Country (2026-10-13): Canada or the United States; the province list follows it. */
    var isUS = String(state.address.country || '').toUpperCase() === 'US';
    var cWrap = input('Country', 'country', isUS ? 'US' : 'CA', 'select', null, ['CA', 'US'], reqA);
    var cSel = cWrap.querySelector('select');
    if (cSel) { [].forEach.call(cSel.options, function (o) { if (o.value === 'CA') o.textContent = 'Canada'; if (o.value === 'US') o.textContent = 'United States'; if (!o.value) o.remove(); }); cSel.value = isUS ? 'US' : 'CA'; }
    box.insertBefore(cWrap, box.firstChild);
    var row = document.createElement('div');
    row.style.cssText = 'display:grid;grid-template-columns:1fr 1fr;gap:12px;';
    row.appendChild(input(isUS ? 'State' : 'Province', 'province', state.address.province, 'select', null,
      isUS ? ['AL','AK','AZ','AR','CA','CO','CT','DE','DC','FL','GA','HI','ID','IL','IN','IA','KS','KY','LA','ME','MD','MA','MI','MN','MS','MO','MT','NE','NV','NH','NJ','NM','NY','NC','ND','OH','OK','OR','PA','RI','SC','SD','TN','TX','UT','VT','VA','WA','WV','WI','WY'] : ['ON','QC','BC','AB','MB','SK','NS','NB','NL','PE','NT','NU','YT'], reqA));
    row.appendChild(input(isUS ? 'ZIP code' : 'Postal code', 'postal_code', state.address.postal_code, 'text', isUS ? '43215' : 'M5G 1Z4', null, reqA));
    box.appendChild(row);
    if (cSel) cSel.addEventListener('change', function () {
      var us = cSel.value === 'US';
      var pSel = row.querySelector('select[data-k="province"]');
      if (pSel) {
        var keep = pSel.value;
        pSel.innerHTML = '<option value="">Select…</option>' + (us ? ['AL','AK','AZ','AR','CA','CO','CT','DE','DC','FL','GA','HI','ID','IL','IN','IA','KS','KY','LA','ME','MD','MA','MI','MN','MS','MO','MT','NE','NV','NH','NJ','NM','NY','NC','ND','OH','OK','OR','PA','RI','SC','SD','TN','TX','UT','VT','VA','WA','WV','WI','WY'] : ['ON','QC','BC','AB','MB','SK','NS','NB','NL','PE','NT','NU','YT']).map(function (c) { return '<option value="' + c + '">' + c + '</option>'; }).join('');
        pSel.value = keep;
      }
      var labs = row.querySelectorAll('label');
      if (labs[0]) labs[0].firstChild.textContent = us ? 'State' : 'Province';
      if (labs[1]) labs[1].firstChild.textContent = us ? 'ZIP code' : 'Postal code';
    });

    // Emergency contact — a titled card. Must be someone OTHER than the user
    // (validated on Next and again server-side).
    var ec = document.createElement('div');
    ec.style.cssText = 'margin-top:14px;padding:16px 16px 4px;border:1px solid #E2E8F0;border-radius:12px;background:#F8FAFC;';
    var ecHead = document.createElement('div');
    ecHead.innerHTML = '<div style="font-size:12px;font-weight:800;color:#334155;letter-spacing:.4px;text-transform:uppercase;margin-bottom:3px;">Emergency contact</div>'
      + '<div style="font-size:12px;color:#64748B;margin-bottom:12px;">Someone <strong>other than yourself</strong> we can reach in an emergency.</div>';
    ec.appendChild(ecHead);
    ec.appendChild(input('Full name', 'emergency_contact_name', state.address.emergency_contact_name, 'text', null, null, reqA));
    var ecRow = document.createElement('div');
    ecRow.style.cssText = 'display:grid;grid-template-columns:1fr 1fr;gap:12px;';
    ecRow.appendChild(input('Relationship', 'emergency_contact_relation', state.address.emergency_contact_relation, 'text', 'e.g. spouse, parent', null, reqA));
    ecRow.appendChild(input('Email', 'emergency_contact_email', state.address.emergency_contact_email, 'email', 'name@example.com'));
    ec.appendChild(ecRow);
    ec.appendChild(phoneInput('Phone', 'emergency_contact_phone', state.address.emergency_contact_phone, reqA));
    box.appendChild(ec);

    // Additional emergency contacts (optional) — add as many as needed.
    var extraWrap = document.createElement('div');
    extraWrap.style.cssText = 'margin-top:10px;';
    box.appendChild(extraWrap);
    state.address.extra_contacts = Array.isArray(state.address.extra_contacts) ? state.address.extra_contacts : [];
    function addContactRow(preset) {
      var idx = extraWrap.querySelectorAll('.kt-ec-row').length;
      var r = document.createElement('div');
      r.className = 'kt-ec-row';
      // Columns in kt-mobile-app.css, keyed off .kt-ec-row.
      r.style.cssText = 'display:grid;gap:8px;align-items:end;margin-top:8px;';
      r.innerHTML =
        '<div><label style="display:block;font-size:12.5px;font-weight:700;color:#334155;margin-bottom:5px;">Contact name</label>'
        + '<input data-ec="name" value="' + esc((preset && preset.name) || '') + '" style="' + inputStyle() + '"></div>'
        + '<div><label style="display:block;font-size:12.5px;font-weight:700;color:#334155;margin-bottom:5px;">Phone</label>'
        + '<input data-ec="phone" type="tel" value="' + esc((preset && preset.phone) || '') + '" style="' + inputStyle() + '"></div>'
        + '<button type="button" class="kt-ec-del" title="Remove" style="height:44px;width:40px;border:1px solid #E2E8F0;background:#fff;color:#B91C1C;border-radius:10px;font-size:16px;cursor:pointer;">✕</button>'
        + '<div style="grid-column:1 / -1;"><label style="display:block;font-size:12.5px;font-weight:700;color:#334155;margin-bottom:5px;">Email (optional)</label>'
        + '<input data-ec="email" type="email" value="' + esc((preset && preset.email) || '') + '" placeholder="name@example.com" style="' + inputStyle() + '"></div>';
      r.querySelector('.kt-ec-del').addEventListener('click', function () { r.remove(); });
      extraWrap.appendChild(r);
    }
    (state.address.extra_contacts || []).forEach(function (c) { addContactRow(c); });
    var addBtn = document.createElement('button');
    addBtn.type = 'button';
    addBtn.textContent = '＋ Add another emergency contact';
    addBtn.style.cssText = 'margin-top:12px;background:#fff;border:1.5px dashed #CBD5E1;color:#1F6080;border-radius:10px;padding:11px;font-size:13.5px;font-weight:700;cursor:pointer;width:100%;';
    addBtn.addEventListener('click', function () { addContactRow(null); });
    box.appendChild(addBtn);
    return box;
  }
  function renderRoleStep(state, roleStep) {
    var box = document.createElement('div');
    // Home-daycare providers must introduce themselves to families. This bio
    // shows on the family's provider card + the provider welcome email, so it's
    // mandatory (min ~a sentence or two) and leads the role step.
    if (state.isProvider) {
      var bioWrap = document.createElement('div');
      bioWrap.style.cssText = 'margin-bottom:18px;padding:16px;border:1px solid #CFE8EE;border-radius:12px;background:linear-gradient(135deg,#F2FBFD,#F8FAFC);';
      bioWrap.innerHTML =
        '<div style="font-size:13px;font-weight:800;color:#0F172A;margin-bottom:3px;">Your bio <span style="color:#DC2626;">*</span></div>'
        + '<div style="font-size:12px;color:#64748B;margin-bottom:10px;">Introduce yourself to the families in your care — your experience, your approach, what makes your home special. This appears on each family’s provider card and their welcome email.</div>'
        + '<textarea data-bio="1" rows="8" placeholder="e.g. Hi, I’m Chearstine! I’ve run a licensed home daycare for 8 years and love nature walks, music, and cozy story time. Your little one will feel right at home…" style="' + inputStyle() + 'min-height:220px;line-height:1.55;font-family:inherit;resize:vertical;">' + esc(state.data.provider_bio || '') + '</textarea>'
        + '<div id="kt-bio-count" style="font-size:11px;color:#94A3B8;margin-top:5px;text-align:right;"></div>';
      box.appendChild(bioWrap);
      setTimeout(function () {
        var ta = bioWrap.querySelector('[data-bio]');
        var ct = bioWrap.querySelector('#kt-bio-count');
        function upd() { var n = (ta.value || '').trim().length; ct.textContent = n + ' characters' + (n < 40 ? ' · at least 40' : ' ✓'); ct.style.color = n < 40 ? '#B45309' : '#16A34A'; }
        ta.addEventListener('input', upd); upd();
      }, 0);
    }
    roleStep.fields.forEach(function (f) {
      box.appendChild(input(f.label, f.k, state.role_extras[f.k], f.type, f.placeholder, f.options));
    });
    return box;
  }

  function collectCurrentStep(state, container) {
    var id = state.steps[state.step].id;
    var body = container.querySelector('#kt-step-body');
    body.querySelectorAll('[data-k]').forEach(function (el) {
      var k = el.dataset.k;
      var v = el.value;
      if (id === 'profile') state.data[k] = v;
      else if (id === 'address') state.address[k] = v;
      else if (id === 'role') state.role_extras[k] = v;
      else if (id === 'whitelabel') state.whitelabel[k] = v;
    });
    // Split phone fields (area code + number) → combine into the single stored value.
    body.querySelectorAll('[data-pnum]').forEach(function (numEl) {
      var key = numEl.getAttribute('data-pnum');
      var areaEl = body.querySelector('[data-parea="' + key + '"]');
      var combined = combinePhone(areaEl ? areaEl.value : '', numEl.value);
      if (id === 'profile') state.data[key] = combined;
      else if (id === 'address') state.address[key] = combined;
    });
    /* An explicit true or false either way, never absent: the API leaves the column
       alone when the key is missing, so a wizard that forgot to send it would look
       exactly like a client too old to ask. */
    if (id === 'profile') {
      var smsEl = body.querySelector('[data-sms-consent]');
      if (smsEl) state.data.sms_opt_in = !!smsEl.checked;
    }
    // Provider bio lives on the role step (its own attribute so it doesn't land
    // in role_extras) → store on state.data.provider_bio.
    if (id === 'role') {
      var bioEl = body.querySelector('[data-bio]');
      if (bioEl) state.data.provider_bio = bioEl.value;
    }
    if (id === 'team') collectTeam(state, body);
    if (id === 'children') collectChildren(state, body);
    if (id === 'address') {
      var extras = [];
      body.querySelectorAll('.kt-ec-row').forEach(function (row) {
        var n = row.querySelector('[data-ec="name"]'); var p = row.querySelector('[data-ec="phone"]'); var em = row.querySelector('[data-ec="email"]');
        var nm = n ? n.value.trim() : ''; var ph = p ? p.value.trim() : ''; var mail = em ? em.value.trim() : '';
        if (nm || ph || mail) extras.push({ name: nm, phone: ph, email: mail });
      });
      state.address.extra_contacts = extras;
    }
  }

  // Pull the team-invite rows out of the DOM into state.team.
  function collectTeam(state, body) {
    var rows = [];
    body.querySelectorAll('[data-team-row]').forEach(function (row) {
      var get = function (sel) { var el = row.querySelector(sel); return el ? el.value.trim() : ''; };
      var email = get('[data-tk="email"]');
      var first = get('[data-tk="first_name"]');
      if (!email && !first) return; // skip empty rows
      rows.push({
        role: get('[data-tk="role"]'),   // no silent default: an unpicked role is caught on Next
        first_name: first,
        last_name: get('[data-tk="last_name"]'),
        email: email,
      });
    });
    state.team = rows;
  }

  // Validate the CURRENT step's required fields; highlight + message if any are
  // missing. Returns true when the step is complete enough to advance.

  /* ── Children (guardian) ─────────────────────────────────────────────
     One card per child: a photo, what they are allergic to, and which of the
     agency's expected immunizations they have had. Saved per child when the step
     is left, so a parent who gets three children in never loses the first two.

     The vaccines offered come from the agency's own schedule rather than a free
     text box, so what a parent enters is something the immunization report can
     measure rather than prose somebody has to read. */
  /* Photo permission, one answer per child (see the 'photos' step). The form is kt-photo-consent.js's own. */
  function renderPhotoStep(state) {
    var box = document.createElement('div');
    var PC = window.KT && KT.photoConsent;
    state.pc = { loading: true, read: null, all: false, data: null };
    box.innerHTML = '<div style="color:#64748B;font-size:14px;padding:8px 0;">Loading your children…</div>';
    api('GET', '/me/photo-consent').then(function (data) {
      state.pc.loading = false;
      state.pc.data = data;
      if (!data.children || !data.children.length) {
        box.innerHTML = '<div style="color:#64748B;font-size:14px;line-height:1.5;">Your children are not linked to your account yet. '
          + 'Once your centre links them, you will be asked about photos then.</div>';
        return;
      }
      box.innerHTML = PC.styles()
        + '<p style="margin:0 0 12px;font-size:14px;color:#334155;line-height:1.5;">Educators share photos and videos of the day. '
        + 'Choose what is right for each child. You can change it any time in My settings → Photos.</p>'
        + '<div data-onb-pc>' + PC.formHtml(data) + '</div>';
      if (PC.canAnswer(data) && !data.viewing_as) {
        state.pc.read = PC.wire(box.querySelector('[data-onb-pc]'), function (all) { state.pc.all = all; });
      }
    }).catch(function () {
      state.pc.loading = false;
      box.innerHTML = '<div style="color:#64748B;font-size:14px;line-height:1.5;">We could not load your children just now. '
        + 'You can carry on: you will be asked about photos once you are in.</div>';
    });
    return box;
  }
  async function savePhotoStep(state, container) {
    if (!state.pc || !state.pc.read) return true;
    var answers = state.pc.read();
    if (!answers.length) return true;
    var msg = container.querySelector('#kt-step-msg');
    try {
      await api('POST', '/me/photo-consent', { answers: answers, source: 'onboarding' });
      return true;
    } catch (e) {
      msg.style.color = '#DC2626';
      msg.textContent = 'Your photo choices did not save: ' + ((e && e.message) || 'try again.');
      return false;
    }
  }

  function renderChildrenStep(state) {
    var wrap = document.createElement('div');
    wrap.innerHTML = '<div style="color:#64748B;font-size:13px;padding:8px 0;">Loading your children…</div>';

    state.kids = state.kids || { list: [], schedule: [] };

    function load() {
      state.kids.failed = false;
      state.kids.loaded = false;
      wrap.innerHTML = '<div style="color:#64748B;font-size:13px;padding:8px 0;">Loading your children…</div>';
      api('GET', '/parent/onboarding/children').then(function (res) {
        var list = (res && res.children) || [];
        /* A RESTORED FAMILY (rrc1201): a photo on file from before the restore does not count. Blank it, so the card asks
           for a new one and the step will not continue without it (the server refuses to finish otherwise). */
        list.forEach(function (k) { if (k.photo_stale) { k.photo_url = ''; k.restored = true; } });
        /* The sign-in catch-up shows only the children it was opened for (enrolled,
           no photo) — not a withdrawn sibling from years ago. */
        if (state.kids.onlyIds) {
          var want = {};
          state.kids.onlyIds.forEach(function (id) { want[id] = 1; });
          list = list.filter(function (k) { return want[k.id]; });
        }
        state.kids.list = list;
        state.kids.schedule = (res && res.schedule) || [];
        state.kids.loaded = true;
        paint();
      }).catch(function () {
        /* A failed load must not read as "no children to photograph". It used to
           leave the list empty, and an empty list satisfies the photo check — so one
           flaky request turned a required step into a skipped one, permanently,
           because onboarding only ever runs once. */
        state.kids.failed = true;
        wrap.innerHTML = '<div style="color:#B45309;font-size:13px;padding:8px 0;">'
          + 'We could not load your children just now. '
          + '<button type="button" data-kids-retry style="margin-left:6px;background:#fff;border:1.5px solid #FCD34D;'
          + 'color:#92400E;border-radius:8px;padding:4px 10px;font-size:12px;font-weight:800;cursor:pointer;">Try again</button>'
          + (state.kids.onlyIds ? '' : '<div style="margin-top:4px;">You can also add these details later from your child\'s profile.</div>')
          + '</div>';
        var rb = wrap.querySelector('[data-kids-retry]');
        if (rb) { rb.addEventListener('click', load); }
      });
    }
    load();

    function paint() {
      if (!state.kids.list.length) {
        wrap.innerHTML = '<div style="color:#64748B;font-size:13px;padding:8px 0;">'
          + 'No children are linked to your family yet. Your centre will add them, '
          + 'and you can fill this in from their profile afterwards.</div>';
        return;
      }
      wrap.innerHTML = '';
      state.kids.list.forEach(function (kid, i) { wrap.appendChild(card(kid, i)); });
      /* The cards are rebuilt on every paint, so the allergy rows are painted and wired
         after them rather than inside card() — which runs before they are in the DOM. */
      wireAllergies();
    }

    function card(kid, idx) {
      var box = document.createElement('div');
      box.style.cssText = 'border:1px solid #E2E8F0;border-radius:14px;padding:14px;margin-bottom:14px;background:#fff;';

      var photo = kid.photo_url
        ? '<img decoding="sync" src="' + kid.photo_url + '" alt="" style="width:64px;height:64px;border-radius:50%;object-fit:cover;">'
        : '<div style="width:64px;height:64px;border-radius:50%;background:#F1F5F9;display:flex;align-items:center;'
          + 'justify-content:center;font-size:26px;color:#94A3B8;">🧒</div>';

      box.innerHTML =
        '<div style="display:flex;gap:14px;align-items:center;">'
        +   '<div data-kid-photo>' + photo + '</div>'
        +   '<div style="min-width:0;flex:1;">'
        +     '<div style="font-weight:800;font-size:15px;color:#0F172A;">' + esc(kid.name) + '</div>'
        +     (kid.photo_url ? '' :
              '<div style="margin-top:3px;font-size:12px;color:#B45309;font-weight:700;">'
              + (kid.restored ? 'Your account was restored — please add a current photo of ' + esc(kid.name) + '.'
                 : 'Photo needed — educators use it to check they have the right child at '
              + 'pickup and in an emergency.') + '</div>')
        +     '<button type="button" data-kid-upload style="margin-top:6px;background:#1F6080;color:#fff;border:0;'
        +       'border-radius:8px;padding:7px 14px;font-size:12.5px;font-weight:700;cursor:pointer;">'
        +       (kid.photo_url ? 'Change photo' : 'Add photo') + '</button>'
        +     '<input type="file" data-kid-file data-kt-face accept="image/png,image/jpeg,image/webp" style="display:none;">'
        +     '<div data-kid-msg style="font-size:11.5px;margin-top:5px;color:'
        +       (kid.photo_url ? '#1E8E60' : '#DC2626') + ';">'
        +       (kid.photo_url ? 'Photo added' : 'Required — staff use this to recognise them') + '</div>'
        +   '</div>'
        + '</div>'
        /* THE ALLERGY QUESTIONNAIRE, ASKED OF THE PARENT.

           This was one comma-separated box. The parent knows the things the box could not
           hold — how bad the reaction is, whether there is an EpiPen and where it lives —
           and staff were left to chase all of it afterwards, or not. The one row per
           allergy asks for exactly that, and no more: severity is a choice, the EpiPen
           question only appears once it is relevant, and a parent with nothing to declare
           does nothing at all.

           Dietary needs stay a simple list — "vegetarian" has no severity, and asking for
           one would be a form pretending to be careful. (Anthony, 2026-09-10) */
        + '<label style="display:block;font-size:12.5px;font-weight:700;color:#334155;margin:14px 0 4px;">Allergies</label>'
        + '<div data-kid-allergies data-kid-index="' + idx + '"></div>'
        + '<button type="button" data-kid-add-allergy="' + idx + '" style="margin-top:6px;background:#fff;'
        +   'border:1.5px solid #BFDBFE;color:#1F6FB2;border-radius:9px;padding:6px 13px;font-size:12.5px;'
        +   'font-weight:800;cursor:pointer;">＋ Add an allergy</button>'
        + '<label style="display:block;font-size:12.5px;font-weight:700;color:#334155;margin:14px 0 4px;">Dietary needs</label>'
        + '<input data-kid-diet value="' + esc((kid.dietary_restrictions || []).map(function (d) {
              return typeof d === 'string' ? d : (d && d.restriction) || '';
            }).filter(Boolean).join(', ')) + '"'
        +   ' placeholder="e.g. Vegetarian, No pork — separate with commas"'
        +   ' style="width:100%;box-sizing:border-box;padding:9px 11px;border:1px solid #E2E8F0;border-radius:9px;font-size:13px;">'
        + '<label style="display:block;font-size:12.5px;font-weight:700;color:#334155;margin:12px 0 4px;">Anything else the room should know</label>'
        + '<textarea data-kid-notes rows="2" placeholder="Medication, a condition to watch for, how they settle…"'
        +   ' style="width:100%;box-sizing:border-box;padding:9px 11px;border:1px solid #E2E8F0;border-radius:9px;font-size:13px;">'
        +   esc(kid.medical_notes || '') + '</textarea>'
        + shotsHtml(kid);

      // Photo upload, straight away — so a parent who abandons the wizard has still
      // given the room a face to match to the child.
      var btn = box.querySelector('[data-kid-upload]');
      var file = box.querySelector('[data-kid-file]');
      var note = box.querySelector('[data-kid-msg]');
      btn.addEventListener('click', function () { file.click(); });
      file.addEventListener('change', function () {
        var f = file.files && file.files[0];
        if (!f) { return; }
        if (window.KT && KT.faceGateInput && !KT.faceGateInput(file, { who: 'child', name: kid.first_name })) { return; }
        note.style.color = '#64748B';
        note.textContent = 'Uploading…';
        var fd = new FormData();
        fd.append('photo', f, f.name || 'photo.jpg');
        fetch(apiBase() + '/parent/onboarding/children/' + kid.id + '/photo', {
          method: 'POST',
          headers: { Authorization: 'Bearer ' + token() },
          body: fd,
        }).then(function (r) { return r.ok ? r.json() : r.json().then(function (j) { throw new Error(j.message || 'Upload failed'); }); })
          .then(function (j) {
            kid.photo_url = j.photo_url;
            state.kids.list[idx] = kid;
            note.style.color = '#1E8E60';
            note.textContent = 'Photo added';
            var holder = box.querySelector('[data-kid-photo]');
            if (holder) {
              holder.innerHTML = '<img decoding="sync" src="' + kid.photo_url + '" alt="" style="width:64px;height:64px;'
                + 'border-radius:50%;object-fit:cover;">';
            }
            btn.textContent = 'Change photo';
          })
          .catch(function (e) {
            note.style.color = '#DC2626';
            note.textContent = (e && e.message) || 'Could not upload that photo';
          });
      });

      return box;
    }

    function shotsHtml(kid) {
      var sched = state.kids.schedule || [];
      if (!sched.length) { return ''; }
      var had = {};
      (kid.immunizations || []).forEach(function (s) {
        had[(s.vaccine || '') + '|' + (s.dose_label || '')] = s.administered_on || '';
      });
      var rows = sched.map(function (v, i) {
        var key = (v.vaccine || '') + '|' + (v.dose_label || '');
        var on = had[key] || '';
        return '<div style="display:flex;align-items:center;gap:8px;padding:5px 0;">'
          + '<div style="flex:1;min-width:0;font-size:12.5px;color:#334155;">' + esc(v.vaccine)
          +   (v.dose_label ? ' <span style="color:#94A3B8;">' + esc(v.dose_label) + '</span>' : '') + '</div>'
          + '<input type="date" data-shot="' + esc(key) + '" value="' + esc(on) + '"'
          +   ' style="padding:5px 8px;border:1px solid #E2E8F0;border-radius:8px;font-size:12px;">'
          + '</div>';
      }).join('');
      return '<div style="margin-top:14px;border-top:1px solid #F1F5F9;padding-top:10px;">'
        + '<div style="font-size:12.5px;font-weight:700;color:#334155;">Immunizations</div>'
        + '<div style="font-size:11.5px;color:#64748B;margin-bottom:6px;">'
        + 'Add the date for any your child has had. Leave the rest blank — you can fill them in later.</div>'
        + rows + '</div>';
    }

    /* Rows live on state so a repaint of the step (a photo upload, say) does not lose
       what has been typed. Seeded from whatever is on file, in either shape — a record a
       director already filled in must open with its detail intact, not as a blank form
       that would then overwrite it. */
    function allergyRowsFor(i) {
      var kid = (state.kids.list || [])[i] || {};
      state.kids.allergyRows = state.kids.allergyRows || {};
      if (!state.kids.allergyRows[i]) {
        state.kids.allergyRows[i] = (kid.allergies || []).map(function (a) {
          if (typeof a === 'string') { return { allergen: a, severity: '' }; }
          return {
            allergen: a.allergen || '',
            severity: a.severity || '',
            reaction: a.reaction || '',
            epipen_required: !!a.epipen_required,
            epipen_location: a.epipen_location || '',
            action_plan: a.action_plan || '',
          };
        }).filter(function (a) { return a.allergen; });
      }
      return state.kids.allergyRows[i];
    }

    function paintAllergies(host, i) {
      var rows = allergyRowsFor(i);
      host.innerHTML = '';
      if (!rows.length) {
        var none = document.createElement('div');
        none.style.cssText = 'font-size:12.5px;color:#94A3B8;padding:4px 0;';
        none.textContent = 'None — leave this empty if your child has no allergies.';
        host.appendChild(none);
        return;
      }
      rows.forEach(function (row, ri) {
        var severe = row.severity === 'anaphylactic';
        var box = document.createElement('div');
        box.style.cssText = 'border:1.5px solid ' + (severe ? '#FECACA' : '#E2E8F0') + ';background:'
          + (severe ? '#FEF2F2' : '#fff') + ';border-radius:10px;padding:10px 11px;margin-bottom:8px;';

        var top = document.createElement('div');
        top.style.cssText = 'display:grid;grid-template-columns:1fr 140px 30px;gap:8px;align-items:center;';
        var IN2 = 'width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid #E2E8F0;border-radius:8px;font-size:13px;';

        var name = document.createElement('input');
        name.style.cssText = IN2;
        name.placeholder = 'What are they allergic to?';
        name.value = row.allergen || '';
        name.addEventListener('input', function () { row.allergen = this.value; });
        top.appendChild(name);

        var sev = document.createElement('select');
        sev.style.cssText = IN2 + 'background:#fff;';
        [['', 'How severe?'], ['mild', 'Mild'], ['moderate', 'Moderate'], ['anaphylactic', 'Anaphylactic']]
          .forEach(function (o) {
            var op = document.createElement('option');
            op.value = o[0]; op.textContent = o[1];
            if ((row.severity || '') === o[0]) { op.selected = true; }
            sev.appendChild(op);
          });
        sev.addEventListener('change', function () { row.severity = this.value; paintAllergies(host, i); });
        top.appendChild(sev);

        var rm = document.createElement('button');
        rm.type = 'button';
        rm.textContent = '✕';
        rm.setAttribute('data-kt-no-icon', '1');
        rm.style.cssText = 'background:none;border:0;color:#DC2626;font-size:15px;cursor:pointer;';
        rm.addEventListener('click', function () { rows.splice(ri, 1); paintAllergies(host, i); });
        top.appendChild(rm);
        box.appendChild(top);

        /* Only once it is serious. Asking every parent about an EpiPen for a mild
           intolerance is how a form teaches people to skim it. */
        if (row.severity === 'anaphylactic' || row.severity === 'moderate') {
          var epi = document.createElement('div');
          epi.style.cssText = 'margin-top:8px;display:flex;align-items:center;gap:9px;flex-wrap:wrap;';
          var lab = document.createElement('label');
          lab.style.cssText = 'display:flex;align-items:center;gap:7px;font-size:12.5px;font-weight:700;color:#334155;cursor:pointer;';
          var cb = document.createElement('input');
          cb.type = 'checkbox';
          cb.checked = !!row.epipen_required;
          cb.style.cssText = 'width:16px;height:16px;accent-color:#DC2626;';
          lab.appendChild(cb);
          lab.appendChild(document.createTextNode('They carry an EpiPen'));
          epi.appendChild(lab);

          var loc = document.createElement('input');
          loc.style.cssText = IN2 + 'flex:1;min-width:170px;';
          loc.placeholder = 'Where will it be kept?';
          loc.value = row.epipen_location || '';
          loc.style.display = cb.checked ? '' : 'none';
          loc.addEventListener('input', function () { row.epipen_location = this.value; });
          cb.addEventListener('change', function () {
            row.epipen_required = cb.checked;
            loc.style.display = cb.checked ? '' : 'none';
            if (!cb.checked) { row.epipen_location = ''; loc.value = ''; }
          });
          epi.appendChild(loc);
          box.appendChild(epi);

          var rx = document.createElement('input');
          rx.style.cssText = IN2 + 'margin-top:8px;';
          rx.placeholder = 'What happens when they react? (optional)';
          rx.value = row.reaction || '';
          rx.addEventListener('input', function () { row.reaction = this.value; });
          box.appendChild(rx);
        }

        host.appendChild(box);
      });
    }

    /* Wired after every paint of the step, because the cards are rebuilt each time. */
    function wireAllergies() {
      wrap.querySelectorAll('[data-kid-allergies]').forEach(function (host) {
        paintAllergies(host, parseInt(host.getAttribute('data-kid-index'), 10));
      });
      wrap.querySelectorAll('[data-kid-add-allergy]').forEach(function (b) {
        b.addEventListener('click', function () {
          var i = parseInt(b.getAttribute('data-kid-add-allergy'), 10);
          allergyRowsFor(i).push({ allergen: '', severity: '' });
          paintAllergies(wrap.querySelector('[data-kid-allergies][data-kid-index="' + i + '"]'), i);
        });
      });
    }

    return wrap;
  }

  /* Save every child card. Called when the children step is left. */
  function collectChildren(state, body) {
    var kids = (state.kids && state.kids.list) || [];
    var cards = body.querySelectorAll('[data-kid-allergies]');
    var list = [];

    cards.forEach(function (allergyEl, i) {
      var kid = kids[i];
      if (!kid) { return; }
      var card = allergyEl.closest('div');
      while (card && !card.querySelector('[data-kid-upload]')) { card = card.parentElement; }
      if (!card) { return; }

      var split = function (v) {
        return String(v || '').split(',').map(function (x) { return x.trim(); })
          .filter(function (x) { return x !== ''; });
      };
      var shots = [];
      card.querySelectorAll('[data-shot]').forEach(function (d) {
        if (!d.value) { return; }
        var parts = d.getAttribute('data-shot').split('|');
        shots.push({ vaccine: parts[0], dose_label: parts[1] || null, administered_on: d.value });
      });

      /* ALLERGIES COME FROM THE ROWS, NOT A TEXT BOX.

         allergyEl is now the container the questionnaire paints into; its rows live on
         state so they survive a repaint. Blank rows are dropped — somebody who pressed
         "Add an allergy" and thought better of it has not declared anything. */
      var rows = ((state.kids && state.kids.allergyRows) || {})[i] || [];
      var allergies = rows.map(function (r) {
        var out = { allergen: String(r.allergen || '').trim() };
        if (r.severity) { out.severity = r.severity; }
        if (r.reaction) { out.reaction = r.reaction; }
        if (r.epipen_required) {
          out.epipen_required = true;
          if (r.epipen_location) { out.epipen_location = r.epipen_location; }
        }
        return out;
      }).filter(function (r) { return r.allergen; });

      list.push({
        id: kid.id,
        allergies: allergies,
        dietary_restrictions: split((card.querySelector('[data-kid-diet]') || {}).value),
        medical_notes: ((card.querySelector('[data-kid-notes]') || {}).value || '').trim() || null,
        immunizations: shots,
      });
    });

    // Saved per child rather than in one request: a parent with three children who
    // loses connection halfway keeps the two that got through.
    list.forEach(function (payload) {
      api('POST', '/parent/onboarding/children/' + payload.id, payload).catch(function () {});
    });
  }
  function validateStep(state, container) {
    var msg = container.querySelector('#kt-step-msg');
    var body = container.querySelector('#kt-step-body');
    var id = state.steps[state.step].id;
    // Team invites: a filled-in person must have a role picked (the list starts blank).
    if (id === 'team') {
      var noRole = null;
      body.querySelectorAll('[data-team-row]').forEach(function (row) {
        var g = function (sel) { var el = row.querySelector(sel); return el ? el.value.trim() : ''; };
        var sel = row.querySelector('[data-tk="role"]');
        if ((g('[data-tk="email"]') || g('[data-tk="first_name"]')) && sel && !sel.value) {
          sel.style.borderColor = '#DC2626'; if (!noRole) noRole = sel;
        } else if (sel) { sel.style.borderColor = ''; }
      });
      if (noRole) {
        msg.textContent = 'Choose a role for each person you are inviting.'; msg.style.color = '#DC2626';
        try { noRole.focus(); } catch (e) {}
        return false;
      }
    }
    var missing = [];
    var firstBad = null;
    body.querySelectorAll('[data-req]').forEach(function (el) {
      var v = (el.value || '').trim();
      var labelEl = el.parentNode ? el.parentNode.querySelector('label') : null;
      var label = labelEl ? labelEl.textContent.replace(/\*/g, '').trim() : 'A required field';
      if (!v) { missing.push(label); el.style.borderColor = '#DC2626'; if (!firstBad) firstBad = el; }
      else { el.style.borderColor = '#E2E8F0'; }
    });
    // Every child needs a photo before this step will advance. Same rule as the
    // adult's own profile photo above, and for the same reason: a roster of grey
    // silhouettes helps nobody recognise a child at the door.
    if (id === 'children') {
      // Could not read the list? Then we cannot claim every child has a photo.
      if (state.kids && state.kids.failed) {
        msg.style.color = '#DC2626';
        msg.textContent = 'We could not load your children just now — please check your connection and try again before continuing.';
        return false;
      }
      var kids = (state.kids && state.kids.list) || [];
      var noPhoto = kids.filter(function (k) { return !k.photo_url; });
      if (noPhoto.length) {
        msg.style.color = '#DC2626';
        msg.textContent = noPhoto.length === 1
          ? 'Please add a photo of ' + noPhoto[0].name + '.'
          : 'Please add a photo of each child: ' + noPhoto.map(function (k) { return k.name; }).join(', ') + '.';
        return false;
      }
    }
    // Photo permission: every child this parent chooses for needs an answer. A list that could not load does not hold
    // up sign-up - the portal asks again on its own (kt-photo-consent.js).
    if (id === 'photos' && state.pc) {
      if (state.pc.loading) { msg.style.color = '#DC2626'; msg.textContent = 'Still loading your children. One moment.'; return false; }
      if (state.pc.read && !state.pc.all) { msg.style.color = '#DC2626'; msg.textContent = 'Choose a photo option for each child.'; return false; }
    }
    if (id === 'profile' && !state.data.photo_url && !isReseller()) {
      missing.push('Profile photo');
      var avMsg = body.querySelector('#kt-av-msg');
      if (avMsg) { avMsg.textContent = 'Profile photo is required'; avMsg.style.color = '#DC2626'; }
    }
    // Providers must write a real bio (≥ 40 chars) on the role step.
    if (id === 'role' && state.isProvider) {
      var bioEl2 = body.querySelector('[data-bio]');
      var bioVal = bioEl2 ? (bioEl2.value || '').trim() : '';
      if (bioVal.length < 40) {
        if (bioEl2) { bioEl2.style.borderColor = '#DC2626'; if (!firstBad) firstBad = bioEl2; }
        msg.style.color = '#DC2626';
        msg.textContent = bioVal.length === 0
          ? 'Please write a short bio so families know who will be caring for their child.'
          : 'Your bio is a little short — add a sentence or two more (at least 40 characters).';
        if (firstBad && firstBad.focus) try { firstBad.focus(); } catch (e) {}
        return false;
      }
    }
    if (missing.length) {
      msg.style.color = '#DC2626';
      msg.textContent = 'Please complete: ' + missing.join(', ') + '.';
      if (firstBad && firstBad.focus) try { firstBad.focus(); } catch (e) {}
      return false;
    }
    // A person can't be their own emergency contact — compare the entered email,
    // name or phone against the signed-in user's own details.
    if (id === 'address') {
      var u = getUser();
      var ownEmail = (u.email || '').trim().toLowerCase();
      var ownName = ((u.first_name || '') + ' ' + (u.last_name || '')).trim().toLowerCase().replace(/\s+/g, ' ');
      var ownPhone = digits(u.phone);
      var ecEmailEl = body.querySelector('[data-k="emergency_contact_email"]');
      var ecNameEl = body.querySelector('[data-k="emergency_contact_name"]');
      var ecEmail = ecEmailEl ? ecEmailEl.value.trim().toLowerCase() : '';
      var ecName = ecNameEl ? ecNameEl.value.trim().toLowerCase().replace(/\s+/g, ' ') : '';
      var areaEl = body.querySelector('[data-parea="emergency_contact_phone"]');
      var numEl = body.querySelector('[data-pnum="emergency_contact_phone"]');
      var ecPhone = digits((areaEl ? areaEl.value : '') + (numEl ? numEl.value : ''));
      var clashes = (ecEmail && ecEmail === ownEmail)
        || (ecName && ownName && ecName === ownName)
        || (ecPhone && ownPhone && ecPhone.length >= 10 && ecPhone === ownPhone);
      if (clashes) {
        msg.style.color = '#DC2626';
        msg.textContent = 'Your emergency contact can’t be yourself — please enter someone else who can be reached in an emergency.';
        var bad = ecEmailEl || ecNameEl; if (bad && bad.focus) try { bad.focus(); } catch (e) {}
        return false;
      }
    }
    msg.textContent = '';
    return true;
  }

  /* Save what has been filled in so far WITHOUT finishing onboarding, and record
     the step reached so the next sign-in resumes here. Deliberately fire-and-
     forget: the wizard must not stall behind a slow network, and a failed save
     costs only the resume point, never the run in progress. The username is left
     out because it is uniqueness-checked on save and a half-typed one would 422
     the whole partial save; it goes up with the final submit. */
  function saveProgress(state) {
    try {
      var payload = Object.assign({}, state.data, state.address, {
        role_extras: state.role_extras,
        onboarding_step: state.step,
        complete: false,
      });
      delete payload.username;
      api('PATCH', '/auth/me/onboarding', payload).catch(function () {});
    } catch (e) { /* never block the wizard on a progress save */ }
  }

  async function submit(state, container) {
    var btn = container.querySelector('#kt-next');
    var msg = container.querySelector('#kt-step-msg');
    btn.disabled = true; btn.textContent = 'Saving…';
    msg.textContent = '';

    if (!state.data.first_name || !state.data.last_name) {
      msg.textContent = 'First and last name are required.'; msg.style.color = '#DC2626';
      btn.disabled = false; btn.textContent = 'Save and continue';
      state.step = 0;
      // Re-draw step 0 so user sees the missing fields
      var ev = new CustomEvent('redraw'); container.dispatchEvent(ev);
      return;
    }
    if (!state.data.sex && !isReseller()) {
      msg.textContent = 'Please select your sex.'; msg.style.color = '#DC2626';
      btn.disabled = false; btn.textContent = 'Save and continue';
      state.step = 0;
      var evsx = new CustomEvent('redraw'); container.dispatchEvent(evsx);
      return;
    }
    // A profile photo is mandatory (marked with a red asterisk in the form).
    if (!state.data.photo_url && !isReseller()) {
      msg.textContent = 'A profile photo is required — tap “Upload avatar”.'; msg.style.color = '#DC2626';
      btn.disabled = false; btn.textContent = 'Save and continue';
      state.step = 0;
      var evp = new CustomEvent('redraw'); container.dispatchEvent(evp);
      return;
    }

    // Auto-detect the device the user is onboarding on (analytics only — no UI).
    // Prefers Capacitor's native platform (the APK) then falls back to UA sniffing.
    var dev = detectDevice();
    var payload = Object.assign({}, state.data, state.address, {
      role_extras: state.role_extras,
      device_type: dev.type,
      device_detail: dev.detail,
      complete: true,
    });
    try {
      var fresh = await api('PATCH', '/auth/me/onboarding', payload);
      setUser(fresh);
      // Apply the chosen language immediately (kt-i18n reads localStorage first),
      // mirroring the Settings language picker, so the portal loads translated.
      try { if (state.data.locale) localStorage.setItem('kt_locale', state.data.locale); } catch (e) {}
      // v22p83: if an agency admin picked a country, apply its currency +
      // compliance to the agency. Best-effort — never block onboarding on it.
      if (!isReseller() && state.role_extras && state.role_extras.country) {
        var picked = ONBOARD_COUNTRIES.filter(function (c) { return c.label === state.role_extras.country; })[0];
        if (picked) { try { await api('PATCH', '/admin/country', { country: picked.code }); } catch (e) { /* non-fatal */ } }
      }

      // v22p91 — agency-admin extras (best-effort; never block finishing).
      var notes = [];
      if (!isReseller() && state.team && state.team.length) {
        var invited = 0;
        for (var i = 0; i < state.team.length; i++) {
          var m = state.team[i];
          if (!m.email || !m.first_name || !m.last_name) continue;
          try { await agencyPost('/admin/users', { role: m.role, first_name: m.first_name, last_name: m.last_name, email: m.email, send_invite: true }, state.agencyId); invited++; }
          catch (e) { /* skip this invite */ }
        }
        if (invited) notes.push(invited + ' invite' + (invited === 1 ? '' : 's') + ' sent');
      }
      // Branding lives behind the "Make it yours" step, which is ONLY shown to
      // agency admins — and the /features endpoint is admin-only (403 otherwise).
      // brand_support_email defaults to the user's own email for every role, so
      // without this role gate an educator/director/parent finishing onboarding
      // silently PATCHed the admin endpoint → a 403 in the audit log.
      var wl = state.whitelabel || {};
      if (role() === 'agency_admin' && !isReseller() && state.agencyId && (wl.brand_logo_url || wl.brand_privacy_url || wl.brand_terms_url || wl.brand_support_email)) {
        try {
          await agencyPatch('/admin/agencies/' + state.agencyId + '/features', {
            brand_logo_url: wl.brand_logo_url || null,
            brand_primary_color: /^#[0-9a-fA-F]{6}$/.test(wl.brand_primary_color || '') ? wl.brand_primary_color : null,
            brand_support_email: wl.brand_support_email || null,
            brand_privacy_url: wl.brand_privacy_url || null,
            brand_terms_url: wl.brand_terms_url || null,
          }, state.agencyId);
          notes.push('branding saved');
        } catch (e) { /* non-fatal */ }
      }

      // Done! Redirect to the ROLE's own home screen — not a hardcoded
      // #dashboard (a home visitor has no dashboard screen, which produced a
      // "Required role: Guardian" 403 when it fell through to a guardian view).
      var landing = 'dashboard';
      try {
        var rr = role();
        if (isReseller()) landing = 'reseller';
        else if (window.KT && KT.Shell && typeof KT.Shell.homeHashForRole === 'function') landing = KT.Shell.homeHashForRole(rr);
        else landing = (rr === 'home_visitor') ? 'home' : ((rr === 'guardian' || rr === 'educator') ? 'today' : 'dashboard');
      } catch (e) {}
      msg.textContent = '✓ All set' + (notes.length ? ' — ' + notes.join(' · ') : '') + ' — taking you to your home…';
      msg.style.color = '#16A34A';
      setTimeout(function () { removeOnbOverlay(); window.location.hash = '#' + landing; }, 800);
    } catch (e) {
      msg.textContent = 'Could not save: ' + e.message;
      msg.style.color = '#DC2626';
      btn.disabled = false; btn.textContent = 'Save and continue';
    }
  }

  // ─── Auto-trigger on first load ──────────────────────────────────────
  // Runs at IIFE eval time (pre-DOMContentLoaded). All `defer` scripts run
  // in source order before DOMContentLoaded fires, so by setting the hash
  // here we ensure Shell.startApp() reads '#onboarding' on its first render
  // pass and routes directly to the wizard. Previously this ran on a 400 ms
  // setTimeout after DOMContentLoaded, which raced the dashboard's async
  // /agency/dashboard fetch — the dashboard append resolved last and
  // overwrote the wizard.
  // ── Onboarding GATE ─────────────────────────────────────────────────
  // Until onboarding is complete the user must not reach any other screen —
  // not via the back button (browser OR Android hardware), a deep link, a
  // reload on another hash, or in-app nav. `onboarded_at` (set server-side ONLY
  // when the wizard finishes) is the single source of truth. Skipped entirely
  // for a super admin using "View as". Sign-out still works: it's a full-page
  // navigation to /index.html, not a hash change, so it isn't intercepted.
  function onboardingIncomplete() {
    try { if (sessionStorage.getItem('kt_impersonating') === '1') return false; } catch (e) {}
    var u = getUser();
    return !!(u && u.id && !u.onboarded_at);
  }
  /* A BOUNCE BUDGET, SO A DISAGREEMENT CANNOT LOCK THE BROWSER.

     This gate rewrites the hash on every hashchange. That is self-terminating on its own —
     the bounce sets #onboarding, the next hashchange sees #onboarding and returns — but it
     is only self-terminating while nothing else is writing the hash. If anything does, the
     two take turns forever, and each turn runs all 47 hashchange listeners in the portal
     plus a full renderScreen. Every one of those tasks is short, so nothing registers as a
     long task; the main thread simply never gets a gap. That is exactly the shape of
     ticket #55 — 14 seconds unresponsive on #today, "no long task recorded", with the
     breadcrumbs showing today → onboarding → # → today → onboarding → today.

     So the gate now gives up rather than fights. Ten bounces inside two seconds is not a
     user navigating, it is a loop; past that the gate stops rewriting until things settle.
     The gate still did its job — the first bounce landed on #onboarding — and the failure
     mode becomes "the hash is wrong" instead of "the browser is frozen".

     A crumb is left naming what it was fighting with, because that is the one fact this
     ticket did not have and the next one will. (Anthony, 2026-09-10) */
  var _bounces = [];
  var _bounceGaveUp = false;
  var BOUNCE_LIMIT = 10;
  var BOUNCE_WINDOW_MS = 2000;

  function forceGate() {
    if (!token()) return;                 // not signed in → nothing to gate
    if (!onboardingIncomplete()) return;  // done (or impersonating) → free to navigate
    var hash = (window.location.hash || '').replace('#', '').split('?')[0];
    if (hash === 'onboarding') {
      /* Settled where it should be. Anything counted before this was ordinary
         navigation, not a fight, so the budget resets. */
      _bounces.length = 0;
      _bounceGaveUp = false;
      return;
    }
    if (_bounceGaveUp) { return; }

    var now = Date.now();
    _bounces.push({ t: now, from: hash });
    while (_bounces.length && now - _bounces[0].t > BOUNCE_WINDOW_MS) { _bounces.shift(); }

    if (_bounces.length > BOUNCE_LIMIT) {
      _bounceGaveUp = true;
      var fighting = _bounces.map(function (b) { return b.from || '(empty)'; })
        .filter(function (v, i, a) { return a.indexOf(v) === i; }).join(' ↔ ');
      try {
        if (window.KT && KT.crumb) {
          KT.crumb('onboarding-gate', 'gave up after ' + _bounces.length
            + ' bounces in ' + BOUNCE_WINDOW_MS + 'ms — fighting: ' + fighting);
        }
        console.warn('[onboarding gate] stopped bouncing; something else keeps setting the hash:', fighting);
      } catch (e) {}
      return;
    }

    window.location.hash = '#onboarding'; // bounce back
  }
  // Kept for back-compat (called eagerly + by the shell); now the full gate.
  function maybeAutoTrigger() { forceGate(); }

  /* ── SIGN-IN CATCH-UP: children added after the parent onboarded ─────────
     Onboarding runs once. A parent who finished it before their centre linked any
     children saw "your centre will add them" and was never asked again, so a child
     added later never got the required photo (Anthony, 2026-10-06: Alessia and
     Adriana). Now, on every sign-in, an onboarded GUARDIAN whose enrolled children
     include any without a photo gets the same children step — photo, allergies,
     immunizations — and cannot dismiss it until each listed child has a photo.
     Sign out is always offered so nobody is trapped. Never for staff, "View as" or
     an impersonated session. The id starts kt-onboarding, so the navigation sweep
     leaves it open. */
  var _catchUpStarted = false;
  function catchUpEligible(u) {
    if (!token() || !u || !u.id || !u.onboarded_at) { return false; }
    try {
      if (sessionStorage.getItem('kt_impersonating') === '1') { return false; }
      if (sessionStorage.getItem('kt_view_as')) { return false; }
    } catch (e) {}
    var r = (u.primary_role || (u.roles && u.roles[0]) || '');
    return r === 'guardian';
  }

  function maybeCatchUp(u, attempt) {
    if (_catchUpStarted || !catchUpEligible(u)) { return; }
    _catchUpStarted = true;
    api('GET', '/parent/onboarding/catch-up').then(function (res) {
      var missing = (res && res.missing_photo) || [];
      if (missing.length) { showCatchUp(missing); }
    }).catch(function () {
      // Could not ask (offline, a blip). Ask again shortly; never assume "nothing missing".
      _catchUpStarted = false;
      if ((attempt || 0) < 3) { setTimeout(function () { maybeCatchUp(getUser(), (attempt || 0) + 1); }, 20000); }
    });
  }

  function catchUpTitle(missing) {
    var n = missing.map(function (m) { return m.name; });
    if (n.length === 1) { return 'Add ' + n[0] + '’s photo'; }
    if (n.length === 2) { return 'Add ' + n[0] + ' and ' + n[1] + '’s photos'; }
    return 'Add your children’s photos';
  }

  function catchUpSignOut() {
    if (window.KT && typeof KT.signOut === 'function') { try { KT.signOut(); return; } catch (e) {} }
    try { sessionStorage.removeItem('kt_token'); localStorage.removeItem('kt_token'); sessionStorage.removeItem('kt_user'); } catch (e) {}
    window.location.href = '/index.html';
  }

  function showCatchUp(missing) {
    if (document.getElementById('kt-onboarding-catchup')) { return; }
    var state = { kids: { list: [], schedule: [], onlyIds: missing.map(function (m) { return m.id; }) } };
    var ov = document.createElement('div');
    ov.id = 'kt-onboarding-catchup';
    ov.setAttribute('data-kt-keep-open', '1');
    ov.setAttribute('data-no-modal-guard', '1');
    ov.setAttribute('role', 'dialog');
    ov.setAttribute('aria-modal', 'true');
    ov.style.cssText = 'position:fixed;inset:0;z-index:5000;background:rgba(8,15,30,0.74);'
      + '-webkit-backdrop-filter:blur(4px);backdrop-filter:blur(4px);overflow-y:auto;overflow-x:hidden;'
      + 'display:flex;align-items:flex-start;justify-content:center;'
      /* Clear the status bar and the system nav bar (2026-10-20, Closed Testing Report issue 7):
         the APK draws under both, so a flat 24px put the header under the clock and the last
         fields under the back/home bar. */
      + 'padding:calc(24px + var(--kt-safe-top, env(safe-area-inset-top, 0px))) 14px calc(32px + var(--kt-safe-bottom, env(safe-area-inset-bottom, 0px)));';
    ov.innerHTML =
      '<div style="background:#fff;border-radius:18px;width:100%;max-width:620px;margin:auto 0;'
      + 'box-shadow:0 30px 80px -20px rgba(8,20,40,.6);overflow:hidden;">'
      + '<div style="background:linear-gradient(135deg,#0B2545,#1F6080);color:#fff;padding:20px 22px;">'
      +   '<div style="font-size:11px;font-weight:800;letter-spacing:1.2px;opacity:.8;">ONE MORE STEP</div>'
      +   '<div style="font-size:20px;font-weight:800;margin-top:4px;">' + esc(catchUpTitle(missing)) + '</div>'
      +   '<div style="font-size:13.5px;opacity:.9;margin-top:6px;line-height:1.45;">Staff use your child’s photo to recognise them at drop-off and pick-up — and in an emergency. '
      +   'While you’re here, check their allergies and immunizations too.</div>'
      + '</div>'
      + '<div id="kt-catchup-body" style="padding:18px 18px 4px;"></div>'
      + '<div id="kt-catchup-msg" style="padding:0 20px;font-size:13px;font-weight:700;min-height:18px;"></div>'
      + '<div style="display:flex;gap:10px;justify-content:space-between;align-items:center;padding:14px 18px 18px;border-top:1px solid #EEF2F6;margin-top:10px;">'
      +   '<button type="button" id="kt-catchup-out" style="background:none;border:0;color:#64748B;font-size:13px;font-weight:700;cursor:pointer;padding:8px 4px;">Sign out</button>'
      +   '<button type="button" id="kt-catchup-done" style="background:#1F6080;color:#fff;border:0;border-radius:10px;padding:10px 22px;font-size:14px;font-weight:800;cursor:pointer;">Done</button>'
      + '</div>'
      + '</div>';
    document.body.appendChild(ov);
    var body = ov.querySelector('#kt-catchup-body');
    var msg = ov.querySelector('#kt-catchup-msg');
    body.appendChild(renderChildrenStep(state));

    ov.querySelector('#kt-catchup-out').addEventListener('click', catchUpSignOut);
    ov.querySelector('#kt-catchup-done').addEventListener('click', function () {
      if (state.kids.failed || !state.kids.loaded) {
        msg.style.color = '#DC2626';
        msg.textContent = 'We could not load your children yet — press Try again above, then add the photos.';
        return;
      }
      var kids = state.kids.list || [];
      var noPhoto = kids.filter(function (k) { return !k.photo_url; });
      if (noPhoto.length) {
        msg.style.color = '#DC2626';
        msg.textContent = noPhoto.length === 1
          ? 'Please add a photo of ' + noPhoto[0].name + '.'
          : 'Please add a photo of each child: ' + noPhoto.map(function (k) { return k.name; }).join(', ') + '.';
        return;
      }
      // Allergies, dietary needs, notes and immunizations: saved the way onboarding saves them.
      try { collectChildren(state, body); } catch (e) {}
      if (ov.parentNode) { ov.parentNode.removeChild(ov); }
      try { if (window.KT && KT.toast) { KT.toast('✅', 'Thank you', 'Your child’s details are saved.', '#16A34A'); } } catch (e) {}
    });
  }

  // Register screen for every role
  if (Shell && Shell.registerScreen) {
    ['agency_admin', 'centre_director', 'educator', 'guardian', 'auditor', 'home_visitor', 'sales_rep'].forEach(function (r) {
      Shell.registerScreen(r + ':onboarding', render);
    });
  }
  window.KT = window.KT || {};
  window.KT.Onboarding = { render: render, maybeAutoTrigger: maybeAutoTrigger, forceGate: forceGate, catchUp: maybeCatchUp };

  // Install the navigation guard ONCE: every hash change while onboarding is
  // incomplete bounces straight back to #onboarding — this catches the browser
  // back button AND the Android hardware back button (both fire hashchange).
  if (!window.__ktOnbGuard) {
    window.__ktOnbGuard = true;
    window.addEventListener('hashchange', forceGate);
    try {
      var CapApp = window.Capacitor && Capacitor.Plugins && Capacitor.Plugins.App;
      if (CapApp && CapApp.addListener) {
        CapApp.addListener('backButton', function () { if (onboardingIncomplete()) window.location.hash = '#onboarding'; });
      }
    } catch (e) {}
  }

  // Eager check at script-eval time (before Shell.startApp runs) + once more
  // after the shell boots (covers a kt_user that loads a beat later).
  forceGate();
  setTimeout(forceGate, 1200);

  // The SERVER is the source of truth for onboarding — the cached kt_user can go
  // stale or partial (app resume, re-auth, an older cache that predates the
  // onboarded_at field), which was re-prompting already-onboarded users on
  // sign-in. Sync kt_user from /auth/me and, if the server says onboarded,
  // release any gate that fired off the stale cache.
  function syncOnboardingFromServer() {
    if (!token()) return;
    /* The top bar's boot read (KT.bootMe, kt-topbar.js) when it belongs to this sign-in and is under 20 s old -
       one /auth/me per boot. A copy, so neither side can change what the other was given. */
    var bm = window.KT && window.KT.bootMe, ask = null;
    try {
      if (bm && bm.p && bm.tok === token() && Date.now() - bm.at < 20000) {
        ask = bm.p.then(function (d) { return d && typeof d === 'object' ? JSON.parse(JSON.stringify(d)) : d; });
      }
    } catch (e) { ask = null; }
    (ask || fetch(apiBase() + '/auth/me', { headers: { 'Authorization': 'Bearer ' + token(), 'Accept': 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; }))
      .then(function (fresh) {
        if (!fresh || !fresh.id) return;
        var u = getUser(); if (!u || !u.id) u = {};
        setUser(Object.assign({}, u, fresh));   // fresh (incl. onboarded_at) wins
        if (fresh.onboarded_at) {
          maybeCatchUp(getUser());
          var h = (window.location.hash || '').replace('#', '').split('?')[0];
          if (h === 'onboarding') {              // stuck on the wizard but actually done → release
            removeOnbOverlay();
            window.location.hash = '';
            if (window.KT && KT.Shell && KT.Shell.renderScreen) { try { KT.Shell.renderScreen(); } catch (e) {} }
          }
        } else {
          forceGate();                            // genuinely not onboarded → keep gating
        }
      })
      .catch(function () {
        /* offline / transient — leave the eager gate as-is; the catch-up can still ask
           from the cached user (it retries on its own if that request fails too). */
        maybeCatchUp(getUser());
      });
  }
  syncOnboardingFromServer();
})(window);
