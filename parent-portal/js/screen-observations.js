/* ============================================================
   KIDDIETRAC v21 - AI Observation Notes (educator)
   ============================================================ */
(function (window) {
  'use strict';
  const { Api, Dom, Shell } = window.KT;
  const { emptyState } = Shell;

  function esc(s) {
    return s == null ? '' : String(s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;')
      .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  function fmt(d) {
    if (!d) return '-';
    try {
      // Agency-local time (kt-tz.js): the raw value is UTC with no marker.
      var _d = (window.KT && KT.parseTs) ? KT.parseTs(d) : new Date(String(d).replace(' ', 'T') + 'Z');
      return _d.toLocaleString('en-CA', {
        timeZone: (window.KT && KT.tz) ? KT.tz() : 'America/Toronto',
        month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit',
      });
    } catch (e) { return d; }
  }

  /* The agency's learning framework (2026-09-29): observation links are to ITS areas
     (HDLH foundations, EYFS areas, ...). Loaded once; labels fall back to the HDLH names
     and then to a readable key, so a link from an older framework still shows. */
  var FW = null;
  var FW_LEGACY = { belonging: 'Belonging', wellbeing: 'Well-being', engagement: 'Engagement', expression: 'Expression' };
  var FW_COLOURS = [['#FEF3C7', '#92400E'], ['#DCFCE7', '#166534'], ['#DBEAFE', '#1E40AF'], ['#EDE9FE', '#5B21B6'],
                    ['#FCE7F3', '#9D174D'], ['#FFEDD5', '#9A3412'], ['#CCFBF1', '#115E59'], ['#E0E7FF', '#3730A3']];
  async function loadFramework() {
    if (FW) { return FW; }
    try { FW = (await Api.get('/agency/learning-framework')).framework; } catch (e) { FW = null; }
    return FW;
  }
  function fwShort() { return FW ? (FW.short || 'Framework') : 'HDLH'; }
  function foundationBadge(f) {
    var idx = -1, label = null;
    if (FW && FW.areas) {
      for (var i = 0; i < FW.areas.length; i++) { if (FW.areas[i].key === f) { idx = i; label = FW.areas[i].label; break; } }
    }
    if (idx < 0) { idx = ['belonging', 'wellbeing', 'engagement', 'expression'].indexOf(f); label = FW_LEGACY[f] || null; }
    var c = idx >= 0 ? FW_COLOURS[idx % FW_COLOURS.length] : ['#F3F4F6', '#374151'];
    label = label || String(f || '').replace(/_/g, ' ').replace(/^\w/, function (x) { return x.toUpperCase(); });
    return '<span style="background:' + c[0] + ';color:' + c[1] + ';padding:3px 9px;border-radius:10px;font-size:11px;font-weight:700;">' + esc(label) + '</span>';
  }

  /* ============================================================
     OBSERVATIONS LIST
     ============================================================ */
  /* Columns that still look like bubbles. One grid template shared by the header and
     every row keeps them aligned without a <table> — which would pull in the row-actions
     kebab and lose the card look. Below 760px the columns collapse and each row falls
     back to the stacked bubble it always was. */
  /* The last track is FIXED, not auto. Sized to content it measured one width in the
     header (empty) and another in a row (badges), and that difference redistributed every
     fr track - the header drifted 80px right of its own data. */
  var OBS_COLS = '1.35fr .85fr 1.1fr 1.1fr .9fr 172px';

  function ensureObsCss() {
    if (document.getElementById('kt-obs-css')) { return; }
    var s = document.createElement('style');
    s.id = 'kt-obs-css';
    s.textContent =
      /* !important: #kt-obs-bar carries an inline display:flex from the markup. */
      '#kt-obs-bar{display:none !important;}' +
      '.kt-obs-head{display:grid;grid-template-columns:' + OBS_COLS + ';gap:12px;align-items:center;' +
        /* 19px = the row's 18px padding + its 1px border, so column one starts level. */
        'padding:0 19px 8px;font-size:11.5px;font-weight:800;letter-spacing:.4px;text-transform:uppercase;' +
        'color:#64748B;}' +   /* was --kt-text-faint: 2.8:1, too light to read (2026-11-06) */
      '.kt-obs-head button{background:none;border:0;padding:0;font:inherit;color:inherit;cursor:pointer;' +
        'display:inline-flex;align-items:center;gap:4px;text-align:left;}' +
      '.kt-obs-head button:hover{color:#334155;}' +
      '.kt-obs-head .on{color:var(--kt-primary,#1F6080);}' +
      '.kt-obs-row{display:grid;grid-template-columns:' + OBS_COLS + ';gap:12px;align-items:center;' +
        'background:var(--kt-surface);border:1px solid var(--kt-border);border-radius:14px;' +
        'padding:13px 18px;margin-bottom:10px;cursor:pointer;transition:box-shadow .15s,border-color .15s;}' +
      '.kt-obs-row:hover{border-color:#BFDBFE;box-shadow:0 2px 10px rgba(15,23,42,.07);}' +
      '.kt-obs-cell{font-size:13.5px;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}' +
      '.kt-obs-child{font-weight:700;font-size:14.5px;}' +
      '.kt-obs-muted{color:var(--kt-text-muted);}' +
      '.kt-obs-pill{display:inline-block;font-size:11px;font-weight:700;border-radius:999px;padding:2px 9px;' +
        'background:#EEF2FF;color:#3730A3;white-space:nowrap;}' +
      '.kt-obs-flags{display:flex;gap:5px;justify-content:flex-end;align-items:center;}' +
      '.kt-obs-body{grid-column:1/-1;margin:8px 0 0;padding-top:10px;border-top:1px solid var(--kt-border);' +
        'font-size:13.5px;line-height:1.6;white-space:normal;}' +
      '.kt-obs-chev{color:var(--kt-text-faint);font-size:11px;}' +
      '@media (max-width:760px){' +
        '#kt-obs-bar{display:flex !important;}' +   /* no header to sort with on a phone */
        '.kt-obs-head{display:none;}' +
        '.kt-obs-row{grid-template-columns:1fr;gap:4px;padding:15px 16px;}' +
        '.kt-obs-cell{white-space:normal;}' +
        '.kt-obs-flags{justify-content:flex-start;margin-top:4px;}' +
      '}';
    document.head.appendChild(s);
  }

  async function renderObservations(main, ctx) {
    Dom.clear(main);
    const wrap = document.createElement('div');
    main.appendChild(wrap);

    wrap.insertAdjacentHTML('beforeend',
      '<div class="page-header-v17">' +
        '<div>' +
          '<div class="crumbs"><span>Home</span><span class="sep">&gt;</span><span style="color:var(--kt-text-muted);">Observations</span></div>' +
          '<h1>Learning Observations</h1>' +
          '<div class="sub">Capture and share developmental moments</div>' +
        '</div>' +
        '<div class="actions">' +
          '<button class="btn btn-primary" id="kt-new-obs">+ New observation</button>' +
        '</div>' +
      '</div>' +
      '<div id="kt-obs-bar" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:0 0 14px;">' +
        '<label for="kt-obs-sort" style="font-size:13px;font-weight:600;color:var(--kt-text-muted);">Sort by</label>' +
        '<select id="kt-obs-sort" style="height:30px;padding:0 8px;border:1px solid var(--kt-border);border-radius:8px;font-size:13px;background:var(--kt-surface);color:inherit;">' +
          '<option value="date|desc">Newest first</option>' +
          '<option value="date|asc">Oldest first</option>' +
          '<option value="child|asc">Child (A-Z)</option>' +
          '<option value="educator|asc">Educator (A-Z)</option>' +
          '<option value="centre|asc">Provider / centre (A-Z)</option>' +
          '<option value="domain|asc">Domain (A-Z)</option>' +
        '</select>' +
      '</div>' +
      '<div id="kt-obs-head"></div>' +
      '<div id="kt-obs-list"><div class="loading-state"><div class="spinner"></div></div></div>'
    );

    ensureObsCss();

    wrap.querySelector('#kt-new-obs').addEventListener('click', function () {
      window.location.hash = '#observation-new';
    });

    // Sorting is a server round-trip, not a client re-order — see the note at the top.
    var obsSort = 'date', obsDir = 'desc';
    var sortSel = wrap.querySelector('#kt-obs-sort');
    sortSel.addEventListener('change', function () {
      var parts = String(sortSel.value || 'date|desc').split('|');
      obsSort = parts[0] || 'date';
      obsDir = parts[1] || 'desc';
      loadList();
    });

    // Header doubles as the sort control on wide screens; the dropdown stays for
    // phones, where the header is hidden. Both drive the same server-side sort.
    function paintObsHead() {
      var head = wrap.querySelector('#kt-obs-head');
      if (!head) { return; }
      head.className = 'kt-obs-head';

      reseatObsHead();
      var cols = [['child', 'Child'], ['date', 'When'], ['educator', 'Educator'],
                  ['centre', 'Provider'], ['domain', 'Domain']];
      head.innerHTML = cols.map(function (c) {
        var on = obsSort === c[0];
        return '<div><button type="button" data-obs-sort="' + c[0] + '" class="' + (on ? 'on' : '') + '">'
          + esc(c[1]) + (on ? ' <span>' + (obsDir === 'asc' ? '\u25b4' : '\u25be') + '</span>' : '') + '</button></div>';
      }).join('') + '<div></div>';

      head.querySelectorAll('[data-obs-sort]').forEach(function (b) {
        b.addEventListener('click', function () {
          var key = b.getAttribute('data-obs-sort');
          // Same column toggles direction; a new column starts in its natural order —
          // newest-first for dates, A-Z for names.
          if (obsSort === key) { obsDir = (obsDir === 'asc' ? 'desc' : 'asc'); }
          else { obsSort = key; obsDir = (key === 'date' ? 'desc' : 'asc'); }
          if (sortSel) { sortSel.value = obsSort + '|' + obsDir; }
          loadList();
        });
      });
    }

    /* kt-list-controls attaches its search/count bar AFTER this screen renders, via its
       own observer, and inserts it directly before the list — back between the header and
       the rows. Re-seat immediately, then again after the current task and once more a
       moment later, so the header ends up directly above its rows whichever order the two
       modules settle in. Cheap, and idempotent: it moves nothing once already correct. */
    function reseatObsHead() {
      var head = wrap.querySelector('#kt-obs-head');
      var listNow = wrap.querySelector('#kt-obs-list');
      if (!head || !listNow || !listNow.parentElement) { return; }
      if (head.nextElementSibling !== listNow) {
        listNow.parentElement.insertBefore(head, listNow);
      }
    }

    /* Watch for the controls bar arriving rather than guessing a delay. It attaches
       through its own observer, so the moment it inserts itself before the list we put
       the header back directly above its rows. Self-disconnects after a few seconds:
       nothing should keep observing a screen the user has left. */
    var _obsHeadWatch = null;
    function watchObsHead() {
      reseatObsHead();
      var listNow = wrap.querySelector('#kt-obs-list');
      if (!listNow || !listNow.parentElement || typeof MutationObserver !== 'function') { return; }
      if (_obsHeadWatch) { _obsHeadWatch.disconnect(); }
      _obsHeadWatch = new MutationObserver(function () { reseatObsHead(); });
      _obsHeadWatch.observe(listNow.parentElement, { childList: true });
      setTimeout(function () {
        if (_obsHeadWatch) { _obsHeadWatch.disconnect(); _obsHeadWatch = null; }
      }, 5000);
    }

    async function loadList() {
    const listEl = wrap.querySelector('#kt-obs-list');
    listEl.innerHTML = '<div class="loading-state"><div class="spinner"></div></div>';

    let data;
    try {
      await loadFramework();
      data = await Api.get('/provider/observations?limit=30&sort=' + encodeURIComponent(obsSort) + '&dir=' + encodeURIComponent(obsDir));
    } catch (e) {
      Dom.clear(listEl);
      listEl.appendChild(emptyState('!', 'Could not load', (e && e.message) || 'Server error'));
      return;
    }

    const rows = (data && data.observations) || [];
    Dom.clear(listEl);

    if (rows.length === 0) {
      // Do NOT mark an empty list as [data-kt-list]: the bottom count bar counts
      // the container's children, so the "No observations yet" placeholder itself
      // was counted as "1 record" (shown a count, displayed nothing).
      listEl.removeAttribute('data-kt-list');
      listEl.appendChild(emptyState('-', 'No observations yet',
        'Click "+ New observation" to capture your first one with AI structuring.'));
      return;
    }
    listEl.setAttribute('data-kt-list', '1');
    paintObsHead();

    var DOMAIN_LABEL = {
      social_emotional: 'Social & emotional', physical: 'Physical',
      language_literacy: 'Language & literacy', cognitive: 'Cognitive',
      creative_arts: 'Creative arts', self_care: 'Self-care', outdoor: 'Outdoor',
    };

    function renderObsCard(o) {
      const card = document.createElement('div');
      card.className = 'kt-obs-row';
      const milestones = Array.isArray(o.hdlh_milestones) ? o.hdlh_milestones : [];
      const badges = milestones.map(function (m) { return foundationBadge(m.foundation); }).join(' ');
      // Blanks come back as an em dash from the API; show nothing rather than a stray rule.
      var clean = function (v) { return (v && v !== '\u2014') ? String(v) : ''; };
      var domain = o.domain ? (DOMAIN_LABEL[o.domain] || String(o.domain).replace(/_/g, ' ')) : '';

      card.innerHTML =
        '<div class="kt-obs-cell kt-obs-child">' + esc(o.child_name || '') + '</div>' +
        '<div class="kt-obs-cell kt-obs-muted">' + esc(fmt(o.observed_at)) + '</div>' +
        '<div class="kt-obs-cell kt-obs-muted">' + esc(clean(o.educator_name)) + '</div>' +
        '<div class="kt-obs-cell kt-obs-muted">' + esc(clean(o.centre_name) || clean(o.room_name)) + '</div>' +
        '<div class="kt-obs-cell">' + (domain ? '<span class="kt-obs-pill">' + esc(domain) + '</span>' : '') + '</div>' +
        '<div class="kt-obs-flags">' + badges +
          (o.ai_generated ? ' <span style="background:#E0F2FE;color:#0369A1;padding:3px 9px;border-radius:10px;font-size:11px;font-weight:700;">AI</span>' : '') +
          (o.shared_with_family ? ' <span style="background:#DCFCE7;color:#166534;padding:3px 9px;border-radius:10px;font-size:11px;font-weight:700;">SHARED</span>' : '') +
          ' <span class="kt-obs-chev">\u25b4</span>' +
        '</div>';

      // Open by default: the note is what people come to this screen to read, and
      // hiding it behind a click made the list scannable at the cost of being useful.
      // The row still collapses for anyone who wants the dense view.
      var body = document.createElement('div');
      body.className = 'kt-obs-body';
      body.innerHTML =
        '<p style="margin:0;">' + esc(o.family_summary || o.body || '') + '</p>' +
        (milestones.length > 0 ?
          '<div style="margin-top:10px;">' +
            '<div style="font-size:11px;font-weight:700;text-transform:uppercase;color:var(--kt-text-faint);margin-bottom:6px;">Milestones</div>' +
            '<ul style="margin:0;padding-left:20px;font-size:13px;line-height:1.6;">' +
              milestones.map(function (m) {
                return '<li>' + esc(m.milestone) + (m.evidence ? ' <em style="color:var(--kt-text-muted);">("' + esc(m.evidence) + '")</em>' : '') + '</li>';
              }).join('') +
            '</ul>' +
          '</div>' : '');
      card.appendChild(body);

      card.addEventListener('click', function () {
        body.hidden = !body.hidden;
        var chev = card.querySelector('.kt-obs-chev');
        if (chev) { chev.textContent = body.hidden ? '\u25be' : '\u25b4'; }
      });
      return card;
    }
    (window.KT && KT.cardPager)
      ? KT.cardPager(listEl, rows, renderObsCard, 10)
      : rows.forEach(function (o) { listEl.appendChild(renderObsCard(o)); });

    watchObsHead();
    }

    await loadList();
  }

  /* ============================================================
     NEW OBSERVATION (educator: type -> structure -> edit -> save)
     ============================================================ */
  /* An unsaved observation survives leaving the screen. Module scope, not nested in a
     render function: a declaration inside another function body is invisible to its
     siblings (see CONVENTIONS.md). */
  function draftUserId() {
    try {
      var raw = sessionStorage.getItem('kt_user') || localStorage.getItem('kt_user') || '{}';
      var u = JSON.parse(raw);
      if (u && u.user) { u = u.user; }
      return (u && u.id) ? String(u.id) : '';
    } catch (e) { return ''; }
  }

  function draftKey() {
    var uid = draftUserId();
    // No identifiable user means no draft. Better to lose a draft than to hand one
    // person's words to whoever signs in next on a shared tablet.
    return uid ? ('kt_obs_draft_u' + uid) : '';
  }

  function saveDraft(childId, rawText) {
    var k = draftKey();
    if (!k) { return; }
    try {
      if (!rawText || !rawText.trim()) { localStorage.removeItem(k); return; }
      localStorage.setItem(k, JSON.stringify({
        uid: draftUserId(), child_id: childId || '', raw_text: rawText, ts: Date.now(),
      }));
    } catch (e) {}
  }

  function loadDraft() {
    var k = draftKey();
    if (!k) { return null; }
    try {
      var d = JSON.parse(localStorage.getItem(k) || 'null');
      if (!d || !d.raw_text) { return null; }
      // Re-check ownership on READ as well as write: a stale key from an older build,
      // or a device that changed hands, must not surface somebody else's words.
      if (String(d.uid || '') !== draftUserId()) { localStorage.removeItem(k); return null; }
      // A fortnight is long enough to come back to; older than that it is clutter.
      if (d.ts && (Date.now() - d.ts) > 14 * 24 * 3600 * 1000) { localStorage.removeItem(k); return null; }
      return d;
    } catch (e) { return null; }
  }

  function clearDraft() {
    var k = draftKey();
    if (k) { try { localStorage.removeItem(k); } catch (e) {} }
  }

  /* ── Speak it (2026-09-29) ─────────────────────────────────────────────
     Anthony: educators should be able to SAY what they saw. The browser's own speech
     recognition (Chrome, Edge, Safari) turns speech into text in the box, live, in the
     portal's language; nothing is recorded or uploaded by us. The Android app's WebView
     has no speech recognition, so there -- and in any browser without it -- we point to
     the microphone on the phone's keyboard, which does the same job. The educator
     always reviews the text before "Structure with AI". */
  function mountDictation(box, ta, onChange) {
    if (!box || !ta) { return; }
    var SR = window.SpeechRecognition || window.webkitSpeechRecognition;
    if (!SR) {
      box.innerHTML = '<span style="font-size:12px; color:var(--kt-text-muted);">🎤 Prefer to talk? Tap the microphone on your keyboard and speak, then check the text.</span>';
      return;
    }
    var langs = { fr: 'fr-CA', es: 'es-MX', hi: 'hi-IN' };
    var ui = '';
    try { ui = (window.KT && KT.i18n && KT.i18n.locale && KT.i18n.locale()) || document.documentElement.lang || ''; } catch (e) {}
    ui = String(ui).slice(0, 2).toLowerCase();
    if (!document.getElementById('kt-mic-css')) {
      var st = document.createElement('style');
      st.id = 'kt-mic-css';
      // #appMain button[aria-pressed] styles every pressed-state button as a toggle switch (the popup body,
      // .kt-obs-pop, takes the same rules)
      // (padding 0 !important), so these rules out-rank it: id + classes + attribute.
      st.textContent =
        ':is(#appMain,.kt-obs-pop) button.kt-mic.kt-mic[aria-pressed]{display:inline-flex!important;align-items:center;gap:7px;height:32px!important;min-height:0!important;padding:0 14px 0 11px!important;' +
        'border-radius:999px!important;border:1.5px solid #1F6080!important;background:#fff!important;color:#1F6080!important;font:inherit;font-size:13px!important;' +
        'font-weight:700!important;cursor:pointer;line-height:1!important;white-space:nowrap;box-shadow:0 1px 2px rgba(15,23,42,.06)!important;' +
        'transition:background .15s,color .15s,border-color .15s,box-shadow .15s;width:auto!important;margin:0!important}' +
        ':is(#appMain,.kt-obs-pop) button.kt-mic.kt-mic[aria-pressed]:hover{background:#EEF6FA!important}' +
        ':is(#appMain,.kt-obs-pop) button.kt-mic.kt-mic[aria-pressed]:focus-visible{outline:none;box-shadow:0 0 0 3px rgba(31,96,128,.25)!important}' +
        ':is(#appMain,.kt-obs-pop) button.kt-mic.kt-mic[aria-pressed] svg{width:16px;height:16px;flex:0 0 16px}' +
        ':is(#appMain,.kt-obs-pop) button.kt-mic.kt-mic[aria-pressed] .kt-mic-dot{display:none;width:8px;height:8px;border-radius:50%;background:#fff;animation:ktMicPulse 1.1s ease-in-out infinite}' +
        ':is(#appMain,.kt-obs-pop) button.kt-mic.kt-mic[aria-pressed].on{background:#DC2626!important;border-color:#DC2626!important;color:#fff!important;box-shadow:0 0 0 4px rgba(220,38,38,.15)!important}' +
        ':is(#appMain,.kt-obs-pop) button.kt-mic.kt-mic[aria-pressed].on:hover{background:#B91C1C!important;border-color:#B91C1C!important}' +
        ':is(#appMain,.kt-obs-pop) button.kt-mic.kt-mic[aria-pressed].on svg{display:none}:is(#appMain,.kt-obs-pop) button.kt-mic.kt-mic[aria-pressed].on .kt-mic-dot{display:inline-block}' +
        '.kt-mic-state{font-size:12px;color:#64748B}.kt-mic-state.on{color:#DC2626;font-weight:600}.kt-mic-state.warn{color:#B45309}' +
        '@keyframes ktMicPulse{0%,100%{opacity:1;transform:scale(1)}50%{opacity:.35;transform:scale(.7)}}' +
        '@media (prefers-reduced-motion:reduce){:is(#appMain,.kt-obs-pop) button.kt-mic.kt-mic[aria-pressed] .kt-mic-dot{animation:none}}';
      document.head.appendChild(st);
    }
    box.innerHTML =
      '<button type="button" class="kt-mic" id="kt-mic" aria-pressed="false">' +
        '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 10v1a7 7 0 0 0 14 0v-1"/><path d="M12 18v4"/></svg>' +
        '<span class="kt-mic-dot" aria-hidden="true"></span><span class="kt-mic-label">Speak it</span></button>' +
      '<span id="kt-mic-state" class="kt-mic-state" aria-live="polite">Talk instead of typing — the words appear in the box for you to check.</span>';
    var btn = box.querySelector('#kt-mic'), state = box.querySelector('#kt-mic-state');
    /* NO REPEATS (2026-11-06, Anthony: "using the mic - its repeating what it picks up"). Chrome on Android sends
       each result again as the phrase grows ("the", "the boy", "the boy stacked"), often all marked final, and
       restarts after every pause; the words were appended once per result, so the box filled with repeats. Now the
       text of this listening run is rebuilt from the WHOLE result list on every event (never added to), and a
       segment that repeats or extends the one before replaces it instead of being added. On Android the
       recogniser listens one phrase at a time (continuous is what repeats there) and is restarted until Stop. */
    var rec = null, on = false, base = '', kept = '', runText = '';
    var ANDROID = /Android/i.test(navigator.userAgent || '');
    function norm(s) { return String(s || '').toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim(); }
    function join(a, b) {
      a = String(a || '').trim(); b = String(b || '').trim();
      if (!a) return b;
      if (!b) return a;
      var na = norm(a), nb = norm(b);
      if (!nb || na === nb || na.endsWith(' ' + nb) ) return a;           // the same words again
      if (nb.indexOf(na) === 0) return b;                                    // the phrase grew: keep the longer one
      // The new piece starts with the end of what we have ("...stacked the blocks" + "the blocks and laughed").
      var wa = na.split(' '), wb = nb.split(' ');
      for (var k = Math.min(wa.length, wb.length); k >= 1; k--) {
        if (wa.slice(-k).join(' ') === wb.slice(0, k).join(' ')) {
          return a + ' ' + b.split(/\s+/).slice(k).join(' ');
        }
      }
      return a + ' ' + b;
    }
    function compose(results) {
      var text = '', interim = '';
      for (var i = 0; i < results.length; i++) {
        var t = results[i][0] && results[i][0].transcript;
        if (results[i].isFinal) text = join(text, t); else interim = join(interim, t);
      }
      return { fin: text, all: join(text, interim) };
    }
    function show(extra) {
      ta.value = (base + join(kept, extra)).slice(0, 3000);
      if (onChange) { onChange(); }
    }
    function setOn(v) {
      on = v;
      btn.setAttribute('aria-pressed', v ? 'true' : 'false');
      btn.classList.toggle('on', !!v);
      btn.querySelector('.kt-mic-label').textContent = v ? 'Stop' : 'Speak it';
      state.className = 'kt-mic-state' + (v ? ' on' : '');
      state.textContent = v ? 'Listening… speak naturally, then press Stop.' : 'Talk instead of typing — the words appear in the box for you to check.';
    }
    function start() {
      rec = new SR();
      rec.lang = langs[ui] || 'en-CA';
      rec.continuous = !ANDROID;
      rec.interimResults = true;
      base = ta.value && !/\s$/.test(ta.value) ? ta.value + ' ' : ta.value;
      kept = ''; runText = '';
      rec.onresult = function (ev) {
        var c = compose(ev.results);
        runText = c.fin;
        show(c.all);
      };
      // A new listening run (after a pause) starts with an empty result list: keep what the last run heard.
      rec.onstart = function () { if (runText) { kept = join(kept, runText); runText = ''; } };
      rec.onerror = function (ev) {
        var why = ev && ev.error;
        setOn(false);
        state.className = 'kt-mic-state warn';
        state.textContent = why === 'not-allowed' || why === 'service-not-allowed'
          ? 'Microphone access was blocked. Allow the microphone for this site, or use the mic on your keyboard.'
          : (why === 'no-speech' ? 'We didn\u2019t hear anything. Try again a little closer to the microphone.' : 'Speech recognition stopped. You can press Speak it again.');
      };
      rec.onend = function () {
        // The run is over: only its final words stay (an unfinished guess is dropped, never left in the box).
        if (runText) { kept = join(kept, runText); runText = ''; }
        show('');
        if (on && btn.isConnected) { try { rec.start(); return; } catch (e) {} }   // browsers stop after a pause; keep going until Stop
        setOn(false);
        ta.value = ta.value.replace(/\s+$/, '');
        if (onChange) { onChange(); }
      };
      try { rec.start(); setOn(true); } catch (e) { setOn(false); }
    }
    function stop() { on = false; try { rec && rec.stop(); } catch (e) {} setOn(false); }
    btn.addEventListener('click', function () { if (on) { stop(); } else { start(); } });
    // Leaving the form stops the microphone: a page change, or closing the popup (KT.openObservation).
    window.addEventListener('hashchange', stop, { once: true });
    document.addEventListener('kt:obs-close', stop, { once: true });
  }

  /* The New observation buttons. #appMain + id-free classes out-rank the portal's generic button rules (kt-buttons,
     the pressed-toggle rule), so every button here is the same 38px height and radius as the Speak it pill's row. */
  function obsActCss() {
    if (document.getElementById('kt-obs-act-css')) { return; }
    var st = document.createElement('style');
    st.id = 'kt-obs-act-css';
    var B = ':is(#appMain,.kt-obs-pop) .kt-obs-act button.kt-ob';
    st.textContent =
      '.kt-obs-act{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-top:18px;padding-top:16px;border-top:1px solid #EEF2F7;}' +
      B + '{display:inline-flex !important;align-items:center;justify-content:center;gap:8px;height:38px !important;min-height:0 !important;' +
        'padding:0 16px !important;border-radius:10px !important;font:inherit;font-size:14px !important;font-weight:700 !important;line-height:1 !important;' +
        'width:auto !important;margin:0 !important;white-space:nowrap;cursor:pointer;transition:background .15s,box-shadow .15s,border-color .15s,filter .15s;}' +
      B + ':focus-visible{outline:none;box-shadow:0 0 0 3px rgba(124,58,237,.3) !important;}' +
      B + '.ai{background:linear-gradient(135deg,#7C3AED,#4F46E5) !important;color:#fff !important;border:0 !important;box-shadow:0 2px 8px rgba(79,70,229,.28) !important;}' +
      B + '.ai::before{content:"\\2728";font-size:15px;}' +
      B + '.ai:hover{filter:brightness(1.08);}' +
      B + '.save{background:#1F6080 !important;color:#fff !important;border:0 !important;box-shadow:0 2px 8px rgba(31,96,128,.25) !important;}' +
      B + '.save::before{content:"\\2713";font-size:15px;font-weight:900;}' +
      B + '.save:hover{background:#174C66 !important;}' +
      B + '.sec{background:#fff !important;color:#334155 !important;border:1.5px solid #CBD5E1 !important;box-shadow:none !important;}' +
      B + '.sec::before{content:"\\270E";font-size:15px;color:#64748B;}' +
      B + '.sec.redo::before{content:"\\21BA";}' +
      B + '.sec:hover{background:#F8FAFC !important;border-color:#94A3B8 !important;}' +
      B + '.ghost{background:none !important;border:0 !important;color:#64748B !important;box-shadow:none !important;margin-left:auto !important;padding:0 10px !important;}' +
      B + '.ghost:hover{color:#0F172A !important;background:#F1F5F9 !important;}' +
      B + ':disabled{opacity:1 !important;cursor:progress !important;}' +
      B + '.ai:disabled{filter:saturate(.7) brightness(1.05);}' +
      '.kt-obs-hint{font-size:12px;color:#64748B;margin-top:10px;line-height:1.45;}' +
      '@media (max-width:600px){.kt-obs-act{gap:8px;}' + B + '.ai,' + B + '.save,' + B + '.sec{flex:1 1 100%;height:44px !important;}' +
        B + '.ghost{margin:0 auto !important;}}';
    document.head.appendChild(st);
  }

  /* opts (2026-11-09, Anthony: "log a moment and observation should be a popup"): { popup, childId, onDone(saved) }.
     As a popup (KT.openObservation) the page header is left out, the child comes from childId, and Cancel / Save
     call onDone instead of changing the page. */
  async function renderObservationNew(main, ctx, opts) {
    opts = opts || {};
    Dom.clear(main);

    // Load the children the educator can actually see.
    //
    // This used to read `room.children` off /provider/bootstrap — but bootstrap
    // returns plain room rows and has NO children array on them, so the list was
    // always empty and the child dropdown had nothing to pick. The empty catch
    // below hid it: the screen looked fine and simply refused to let you choose a
    // child. The roster lives on /provider/rooms/{id}/roster, one call per room
    // (an educator has a handful), which is also what the Today screen and the
    // Daily log use — and it respects room assignment.
    let children = [];
    let childLoadError = null;
    /* ADMINS SEE THE WHOLE AGENCY (2026-09-29). Anthony, as super admin: "I don't see all
       of the children". /provider/bootstrap answers with ONE centre's rooms for an admin,
       so every other centre's children were missing. Admins and directors read
       /admin/children (the active agency, scoped server-side); educators keep the room
       rosters, which respect room assignment. If the admin list is refused or empty we
       fall through to the rosters rather than show nothing. */
    let _roles = [];
    try { _roles = window.ktRoles ? window.ktRoles() : ((JSON.parse(sessionStorage.getItem('kt_user') || localStorage.getItem('kt_user') || '{}').roles) || []); } catch (e) {}
    const _isAdmin = ['platform_admin', 'agency_admin', 'centre_director'].some(function (r) { return _roles.indexOf(r) !== -1; });
    if (_isAdmin) {
      try {
        const res = await Api.get('/admin/children');
        const list = (res && (res.children || res.data)) || [];
        children = list.filter(function (c) { return !c.archived_at && !c.deleted_at && (!c.status || /active|enrolled/i.test(String(c.status))); })
          .map(function (c) {
            return {
              id: c.id, first_name: c.first_name, last_name: c.last_name,
              display_name: ((c.first_name || '') + ' ' + (c.last_name || '')).trim() || c.display_name || c.preferred_name,
              room_name: c.room_name || c.room || c.centre_name || '',
              is_at_centre: !!c.is_at_centre,
            };
          });
        children.sort(function (a, b) { if (!!a.is_at_centre !== !!b.is_at_centre) { return a.is_at_centre ? -1 : 1; } return String(a.display_name).localeCompare(String(b.display_name)); });
      } catch (e) { children = []; }
    }
    if (!children.length) try {
      const boot = await Api.get('/provider/bootstrap');
      const rooms = (boot && boot.rooms) || [];
      const rosters = await Promise.all(rooms.map(function (room) {
        return Api.get('/provider/rooms/' + room.id + '/roster')
          .then(function (d) {
            return ((d && d.roster) || []).map(function (c) {
              return {
                id: c.id,
                first_name: c.first_name,
                last_name: c.last_name,
                display_name: ((c.first_name || '') + ' ' + (c.last_name || '')).trim() || c.display_name,
                room_name: room.name,
                is_at_centre: !!c.is_at_centre,
              };
            });
          })
          .catch(function () { return []; });
      }));
      children = rosters.reduce(function (a, b) { return a.concat(b); }, []);

      // Children who are here now first — they're the ones you're observing.
      children.sort(function (a, b) {
        if (!!a.is_at_centre !== !!b.is_at_centre) return a.is_at_centre ? -1 : 1;
        return String(a.display_name).localeCompare(String(b.display_name));
      });
    } catch (e) {
      childLoadError = e && e.message ? e.message : 'Could not load your children.';
    }

    const wrap = document.createElement('div');
    /* NOT REBUILT UNDER YOU (2026-12-04, #dupobs). "Structure with AI" is a POST, so the live-refresh bus (kt-live.js)
       rebuilt this screen ~600 ms later whenever nothing looked busy - on Android and desktop a tapped button takes the
       focus - and the AI review vanished before it could be read, back to an empty form. The form is somebody's
       unsaved words from start to finish: KT.uiBusy reads this mark and leaves the screen alone. Saving leaves it. */
    wrap.setAttribute('data-kt-no-autorefresh', '');
    main.appendChild(wrap);
    wrap.insertAdjacentHTML('beforeend',
      (opts.popup ? '' : '<div class="page-header-v17">' +
        '<div>' +
          '<div class="crumbs">' +
            '<a href="#observations" style="color:var(--kt-text-muted);">Observations</a>' +
            '<span class="sep">&gt;</span>' +
            '<span style="color:var(--kt-text-muted);">New</span>' +
          '</div>' +
          '<h1>New observation</h1>' +
          '<div class="sub">Step 1: type what you observed. Step 2: AI structures it. Step 3: review and save.</div>' +
        '</div>' +
      '</div>') +

      '<div id="kt-step-1" style="' + (opts.popup ? '' : 'background:var(--kt-surface); border:1px solid var(--kt-border); border-radius:14px; padding:24px; max-width:760px;') + '">' +
        '<h2 style="font-family:var(--kt-font-display); font-size:18px; margin-bottom:14px;">Step 1: Capture the moment</h2>' +

        '<div class="form-row">' +
          '<label>Child *</label>' +
          '<select id="kt-child" required style="padding:10px; border:1.5px solid var(--kt-border); border-radius:8px; width:100%;">' +
            '<option value="">- select -</option>' +
            children.map(function (c) {
              // Say where they are and whether they're here — an educator covering
              // two rooms needs to tell two Aidans apart.
              var label = esc(c.display_name || ((c.first_name || '') + ' ' + (c.last_name || '')).trim());
              if (c.is_at_centre) label += ' · at Centre';
              if (c.room_name) label += ' · ' + esc(c.room_name);
              return '<option value="' + c.id + '">' + label + '</option>';
            }).join('') +
          '</select>' +
          // Never leave an empty dropdown standing there with no explanation.
          (children.length ? '' :
            '<div style="color:#B45309;font-size:12.5px;margin-top:6px;">'
            + (childLoadError
                ? 'Could not load your children: ' + esc(childLoadError)
                : 'No children found in your rooms. Ask your director to assign you to a room.')
            + '</div>') +
        '</div>' +

        '<div class="form-row" style="margin-top:14px;">' +
          '<label>What did you observe? *</label>' +
          '<textarea id="kt-raw" rows="6" required minlength="10" maxlength="3000" placeholder="Be factual and specific. Example: \'Aria stacked five blocks in a vertical tower, knocked them down, and laughed. She tried again, this time arranging them in a circle and asked Sophia to join her.\'" style="padding:12px; border:1.5px solid var(--kt-border); border-radius:8px; font-family:inherit; line-height:1.5; width:100%;"></textarea>' +
          '<div id="kt-dictate" style="display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-top:8px;"></div>' +
          '<div style="font-size:11px; color:var(--kt-text-faint); margin-top:6px;">Tip: write what you saw, not how you felt about it. The AI will surface skills.</div>' +
        '</div>' +

        /* ONE ACTION ROW (2026-11-06, Anthony: "the buttons make these look better for structure with AI and etc"):
           the AI step leads (✨, violet), writing it yourself is the plain second choice, Cancel steps aside. */
        '<div class="kt-obs-act">' +
          '<button type="button" class="kt-ob ai" id="kt-structure">Structure with AI</button>' +
          '<button type="button" class="kt-ob sec" id="kt-manual">Write it myself</button>' +
          '<button type="button" class="kt-ob ghost" id="kt-cancel">Cancel</button>' +
        '</div>' +
        '<div class="kt-obs-hint">AI turns your notes into a family summary and links them to learning goals. You check it before anything is saved.</div>' +

        '<div id="kt-status" style="margin-top:14px; font-size:13px;"></div>' +
      '</div>' +

      '<div id="kt-step-2" style="display:none; margin-top:14px;"></div>'
    );

    // Persist as they type. Cheap, and the only thing standing between a written
    // observation and losing it to an idle sign-out.
    var rawEl = wrap.querySelector('#kt-raw');
    var childEl = wrap.querySelector('#kt-child');
    /* #observation-new?child=ID (2026-11-04): opened from a child's quick actions on the educator's Today screen -
       that child is chosen and the cursor waits in the text box on a desktop (never pops a phone keyboard). Only a child already in the list is picked. */
    (function () {
      var m = opts.childId ? [0, String(opts.childId)] : (opts.popup ? null : /[?&]child=(\d+)/.exec(location.hash || ''));
      if (!m || !childEl || !childEl.querySelector('option[value="' + m[1] + '"]')) return;
      childEl.value = m[1];
      if (rawEl && !(window.matchMedia && matchMedia('(pointer: coarse)').matches)) setTimeout(function () { try { rawEl.focus({ preventScroll: true }); } catch (e) {} }, 50);
    })();
    if (rawEl) {
      rawEl.addEventListener('input', function () {
        saveDraft(childEl ? childEl.value : '', rawEl.value);
      });
    }
    if (childEl) {
      childEl.addEventListener('change', function () {
        if (rawEl && rawEl.value.trim()) { saveDraft(childEl.value, rawEl.value); }
      });
    }

    obsActCss();
    mountDictation(wrap.querySelector('#kt-dictate'), rawEl, function () {
      saveDraft(childEl ? childEl.value : '', rawEl.value);
    });

    // Offer back anything left unfinished.
    (function () {
      var d = loadDraft();
      if (!d || !rawEl || rawEl.value.trim()) { return; }
      var note = document.createElement('div');
      note.style.cssText = 'background:#EFF6FF; border:1px solid #BFDBFE; color:#1E40AF; border-radius:10px; padding:10px 12px; font-size:13px; margin-bottom:12px;';
      note.innerHTML = '<strong>You have an unfinished observation.</strong> '
        + '<span style="opacity:.85;">Started ' + esc(new Date(d.ts).toLocaleString()) + '.</span> '
        + '<button type="button" id="kt-draft-restore" style="margin-left:8px; background:#1E40AF; color:#fff; border:0; border-radius:7px; padding:5px 11px; font-size:12.5px; cursor:pointer;">Restore it</button> '
        + '<button type="button" id="kt-draft-discard" style="margin-left:4px; background:none; border:0; color:#1E40AF; text-decoration:underline; font-size:12.5px; cursor:pointer;">Discard</button>';
      rawEl.parentNode.insertBefore(note, rawEl);
      note.querySelector('#kt-draft-restore').addEventListener('click', function () {
        rawEl.value = d.raw_text;
        if (childEl && d.child_id) { childEl.value = d.child_id; }
        note.remove();
        rawEl.focus();
      });
      note.querySelector('#kt-draft-discard').addEventListener('click', function () {
        clearDraft();
        note.remove();
      });
    })();

    // Opened from Daily log → Log a moment (?from=care, 2026-11-09): Cancel and Save go back there, not to the list.
    var backTo = /[?&]from=care(?:&|$)/.test(location.hash || '') ? '#care-log' : '#observations';
    var done = function (saved) { if (opts.onDone) opts.onDone(!!saved); else window.location.hash = backTo; };
    /* One key per form: however often this note is saved (a lost reply, a second tap), the server keeps ONE observation. */
    var formCtx = { opts: opts, done: done,
      clientRef: 'obs-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10) };
    wrap.querySelector('#kt-cancel').addEventListener('click', function () { done(false); });

    /* v22p72: manual fallback — save a moment without the AI structure step
       (works even when Anthropic credits are exhausted) */
    wrap.querySelector('#kt-manual').addEventListener('click', function () {
      const childId = wrap.querySelector('#kt-child').value;
      const rawText = wrap.querySelector('#kt-raw').value.trim();
      const status = wrap.querySelector('#kt-status');
      if (!childId) { status.innerHTML = '<span style="color:#DC2626;">Please select a child.</span>'; return; }
      if (rawText.length < 10) { status.innerHTML = '<span style="color:#DC2626;">Need at least 10 characters.</span>'; return; }
      renderStep2(wrap, {
        structured: { domain: 'social_emotional', hdlh_milestones: [], parent_summary: rawText },
        meta: { model: 'manual (no AI)' }
      }, childId, rawText, formCtx);
    });

    wrap.querySelector('#kt-structure').addEventListener('click', async function () {
      const childId = wrap.querySelector('#kt-child').value;
      const rawText = wrap.querySelector('#kt-raw').value.trim();
      const status = wrap.querySelector('#kt-status');
      const btn = wrap.querySelector('#kt-structure');

      if (!childId) { status.innerHTML = '<span style="color:#DC2626;">Please select a child.</span>'; return; }
      if (rawText.length < 10) { status.innerHTML = '<span style="color:#DC2626;">Need at least 10 characters.</span>'; return; }

      btn.disabled = true; btn.textContent = 'AI is structuring...';
      status.innerHTML = '<span style="color:var(--kt-text-muted);">Calling Claude... usually 5-10 seconds.</span>';

      try {
        const res = await Api.post('/provider/observations/structure', {
          child_id: parseInt(childId, 10),
          raw_text: rawText,
        });
        renderStep2(wrap, res, childId, rawText, formCtx);
      } catch (e) {
        let detail = (e && e.message) || 'Server error';
        if (e && e.body) {
          try {
            const parsed = typeof e.body === 'string' ? JSON.parse(e.body) : e.body;
            detail = parsed.detail || parsed.error || detail;
          } catch (_) {}
        }
        status.innerHTML = '<span style="color:#DC2626;">AI failed: ' + esc(detail) + '</span>';
        btn.disabled = false; btn.textContent = 'Structure with AI';
      }
    });
  }

  function renderStep2(wrap, res, childId, rawText, ctx) {
    ctx = ctx || { opts: {}, done: function () { window.location.hash = '#observations'; }, clientRef: null };
    if (!FW) { loadFramework().then(function () { if (FW) { renderStep2(wrap, res, childId, rawText, ctx); } }); }
    const step1 = wrap.querySelector('#kt-step-1');
    const step2 = wrap.querySelector('#kt-step-2');
    if (!step1 || !step2) { return; }
    step1.style.opacity = '0.6';
    step1.style.pointerEvents = 'none';

    const structured = (res && res.structured) || {};
    const milestones = Array.isArray(structured.hdlh_milestones) ? structured.hdlh_milestones : [];
    const meta = (res && res.meta) || {};
    // The family turned AI off for this child (2026-12-04, App\Support\AiOptOut): their words, unchanged, and why.
    if (meta.ai_opt_out && window.KT && KT.toast) KT.toast('🤖', 'No AI for this child', meta.message || 'This family has asked that AI isn\'t used for their child.', '#475569');

    step2.style.display = 'block';
    step2.innerHTML =
      '<div style="background:var(--kt-surface); border:1px solid var(--kt-border); border-radius:14px; padding:24px; max-width:760px;">' +
        '<h2 style="font-family:var(--kt-font-display); font-size:18px; margin-bottom:6px;">Step 2: Review and save</h2>' +
        // Said in the affirmative, because the previous step dims itself and reads as
        // finished. An observation was structured and then lost this way: the educator
        // never saw this panel on a phone, and assumed it had saved.
        '<div style="background:#FEF3C7; border:1px solid #FDE68A; color:#92400E; border-radius:10px; padding:10px 12px; font-size:13px; margin-bottom:12px;">' +
          '<strong>Not saved yet.</strong> Check it over and press <em>Save observation</em> at the bottom.' +
        '</div>' +
        '<div style="font-size:12px; color:var(--kt-text-faint); margin-bottom:14px;">' +
          'Powered by ' + esc(meta.model || 'Claude') + (meta.tokens_used ? ' &middot; ' + meta.tokens_used + ' tokens' : '') +
        '</div>' +

        '<div class="form-row">' +
          '<label>Domain</label>' +
          '<select id="kt-domain" style="padding:10px; border:1.5px solid var(--kt-border); border-radius:8px; width:100%;">' +
            /* The vocabulary the rest of the platform stores and groups by — lesson
               plans, reports and 439 of 446 existing observations. `language` and
               `creative_expression` were offered here and exist nowhere else, so
               choosing either filed the observation outside every other screen. */
            [['social_emotional','Social & emotional'],
             ['physical','Physical'],
             ['language_literacy','Language & literacy'],
             ['cognitive','Cognitive'],
             ['creative_arts','Creative arts'],
             ['self_care','Self-care'],
             ['outdoor','Outdoor']].map(function (d) {
              return '<option value="' + d[0] + '"' + (d[0] === structured.domain ? ' selected' : '') + '>' + esc(d[1]) + '</option>';
            }).join('') +
          '</select>' +
        '</div>' +

        '<div class="form-row" style="margin-top:14px;">' +
          '<label>Family summary (parent will see this)</label>' +
          '<textarea id="kt-summary" rows="4" style="padding:12px; border:1.5px solid var(--kt-border); border-radius:8px; font-family:inherit; line-height:1.5; width:100%;">' + esc(structured.parent_summary || '') + '</textarea>' +
          '<div style="font-size:11px; color:var(--kt-text-faint); margin-top:6px;">You can edit before publishing.</div>' +
        '</div>' +

        (milestones.length > 0 ?
          '<div style="margin-top:14px;">' +
            '<label style="font-size:13px; font-weight:600;">' + esc(fwShort()) + ' links detected</label>' +
            '<div style="margin-top:8px;">' +
              milestones.map(function (m) {
                return '<div style="background:var(--kt-bg); padding:10px; border-radius:8px; margin-bottom:6px;">' +
                  foundationBadge(m.foundation) +
                  ' <strong style="font-size:13px;">' + esc(m.milestone) + '</strong>' +
                  (m.evidence ? '<div style="font-size:12px; color:var(--kt-text-muted); margin-top:4px;"><em>Evidence: ' + esc(m.evidence) + '</em></div>' : '') +
                '</div>';
              }).join('') +
            '</div>' +
          '</div>' : '<div style="margin-top:14px; padding:12px; background:var(--kt-bg); border-radius:8px; font-size:13px; color:var(--kt-text-muted);">No specific ' + esc(fwShort()) + ' links detected. The observation will still save.</div>') +

        '<div style="margin-top:18px; display:flex; gap:10px; align-items:center;">' +
          '<label style="display:flex; align-items:center; gap:6px; cursor:pointer;">' +
            '<input type="checkbox" id="kt-share" checked>' +
            '<span style="font-size:13px;">Share with family right away</span>' +
          '</label>' +
        '</div>' +

        /* data-kt-always-save: what the AI wrote is new and unsaved, so Save is ready at once - the "no changes" rule
           (kt-dirty-save) greyed it out until something was edited (2026-11-06). */
        '<div class="kt-obs-act" data-kt-always-save>' +
          '<button type="button" class="kt-ob save" id="kt-save">Save observation</button>' +
          '<button type="button" class="kt-ob sec redo" id="kt-redo">Start over</button>' +
        '</div>' +

        '<div id="kt-save-status" style="margin-top:12px; font-size:13px;"></div>' +
      '</div>';

    // Bring it on screen. Step 2 renders below step 1, which is off the bottom of a
    // phone — the button existed but was never seen.
    try {
      step2.scrollIntoView({ behavior: 'smooth', block: 'start' });
    } catch (e) {
      try { step2.scrollIntoView(); } catch (_) {}
    }

    step2.querySelector('#kt-redo').addEventListener('click', function () {
      step1.style.opacity = '1';
      step1.style.pointerEvents = 'auto';
      step2.style.display = 'none';
      wrap.querySelector('#kt-structure').disabled = false;
      wrap.querySelector('#kt-structure').textContent = 'Structure with AI';
      wrap.querySelector('#kt-status').innerHTML = '';
    });

    step2.querySelector('#kt-save').addEventListener('click', async function () {
      const btn = step2.querySelector('#kt-save');
      const status = step2.querySelector('#kt-save-status');
      const domain = step2.querySelector('#kt-domain').value;
      const summary = step2.querySelector('#kt-summary').value.trim();
      const share = step2.querySelector('#kt-share').checked;

      if (!summary) { status.innerHTML = '<span style="color:#DC2626;">Summary cannot be empty.</span>'; return; }
      if (btn.dataset.ktSaved) { return; }
      btn.disabled = true; btn.textContent = 'Saving...';

      /* SAVED ONCE, AND ONLY ONCE (2026-12-04, Anthony: "for mareena educator why is the observations logging repeated
       obversations that are the same - full sweep"). renderStep2 used `opts` and `done`, which only exist inside
       renderObservationNew (opts.popup arrived with the popup on 2026-11-09). So every save threw "opts is not defined"
       AFTER the server had stored it: the catch below re-enabled Save, left the words in the box and showed an error,
       and the educator pressed Save again - Mareena, 04 Dec 14:56-14:59 UTC: six copies of one note, each one also a
       "New learning observation" alert to the family; 12 Nov: three. Now the form's own context is handed in, the
       request is the only thing inside the try, and once the server has answered nothing can offer Save again. The
       form's client_ref makes the server treat a repeat as the same observation (AiObservationController::save). */
      try {
        await Api.post('/provider/observations/save', {
          child_id: parseInt(childId, 10),
          raw_text: rawText,
          structured: {
            domain: domain,
            hdlh_milestones: milestones,
            parent_summary: summary,
          },
          shared_with_family: share,
          ai_generated: (meta.model || '').indexOf('manual') === -1,
          ai_model_used: meta.model,
          ai_tokens_used: meta.tokens_used,
          client_ref: ctx.clientRef || undefined,
        });
      } catch (e) {
        status.innerHTML = '<span style="color:#DC2626;">' + esc((e && e.message) || 'Could not save') + '</span>';
        btn.disabled = false; btn.textContent = 'Save observation';
        return;
      }
      // Saved. From here on nothing may put the Save button back.
      btn.dataset.ktSaved = '1'; btn.disabled = true; btn.textContent = 'Saved \u2713';
      var redo = step2.querySelector('#kt-redo'); if (redo) { redo.disabled = true; }
      status.innerHTML = '<span style="color:#15803D;">Saved.</span>';
      try { clearDraft(); } catch (e) {}   // it is a record now, not an unfinished note
      try { Dom.toast('Observation saved', 'success'); } catch (e) {}
      setTimeout(function () {
        try { ctx.done(true); } catch (e) { window.location.hash = '#observations'; }
      }, ctx.opts && ctx.opts.popup ? 0 : 500);
    });
  }

  /* ============================================================
     Register
     ============================================================ */
  window.KT = window.KT || {};
  window.KT.renderObservations    = renderObservations;
  window.KT.renderObservationNew  = renderObservationNew;
  /* KT.openObservation({ childId, onSaved }) - the New observation form in a popup (Daily log → Log a moment, the
     ✨ Log a moment quick action). Same form, same AI help, same save as the #observation-new page. */
  window.KT.openObservation = function (o) {
    o = o || {};
    if (!Shell || !Shell.Modal) { location.hash = '#observation-new' + (o.childId ? '?child=' + o.childId : ''); return; }
    var body = document.createElement('div');
    body.setAttribute('data-kt-nospin', '');
    body.className = 'kt-obs-pop';
    body.innerHTML = '<div style="color:#64748B;font-size:13px;padding:8px 0;">Loading…</div>';
    var closed = function () { document.dispatchEvent(new CustomEvent('kt:obs-close')); };
    var h = Shell.Modal.open({ title: '🌱 New observation', body: body, large: true, onClose: closed });
    renderObservationNew(body, null, { popup: true, childId: o.childId, onDone: function (saved) {
      try { h && h.close && h.close(); } catch (e) {}
      closed();
      if (saved && typeof o.onSaved === 'function') o.onSaved();
    } });
  };

  if (Shell && Shell.registerScreen) {
    // platform_admin too (2026-11-27): a platform admin inside an agency opened an unregistered screen.
    ['educator', 'centre_director', 'agency_admin', 'platform_admin'].forEach(function (r) {
      Shell.registerScreen(r + ':observations',     renderObservations);
      Shell.registerScreen(r + ':observation-new',  renderObservationNew);
    });
  }
})(window);
