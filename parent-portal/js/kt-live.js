/* ═══════════════════════════════════════════════════════════════════
   KiddieTrac — live refresh (2026-08-13)

   A change made anywhere in the portal should be visible everywhere, without
   anyone reaching for the reload button.

   Screens already re-render themselves after their OWN save. What was missing
   is everything else: a change made on one screen left another screen's copy
   of the same data stale, and a change made in one TAB was invisible in
   another until it was reloaded by hand.

   So: every successful write (POST / PUT / PATCH / DELETE through KT.Api)
   announces itself, and the current screen re-renders shortly afterwards —
   in this tab and in every other tab this user has open, via a storage event.
   No websockets, no polling, no server work.

   The whole design rests on one rule: NEVER yank the page out from under
   someone. A refresh is deferred while a dialog is open, while the user is
   typing, while the tab is hidden, and while a menu is open — and retried
   until it is safe. A refresh that interrupts is worse than a stale list.
   ═══════════════════════════════════════════════════════════════════ */
(function (w) {
  'use strict';
  var d = w.document;
  var KEY = 'kt_data_changed';          // cross-tab signal (localStorage 'storage' event)
  var QUIET_MS = 600;                   // let the initiating screen finish its own re-render
  var RETRY_MS = 1500;                  // how often to re-check when it is not safe yet

  // Writes that say nothing about what the user is looking at. Refreshing for
  // these is pure churn — a read receipt or a typing ping is not a data change.
  /* `\/read\b` only ever matched a path ENDING in "/read". The endpoint this app
     actually uses is /notifications/mark-read — the character before "read" is a
     hyphen, not a slash — so every read receipt rang the bus and triggered a full
     re-render. On the mobile parent screens that closed a loop: render billing →
     POST mark-read → bus → renderScreen → render billing → ... every 3s, forever
     (MIN_GAP_MS was the only thing keeping it from being tighter). That is the
     "billing keeps reloading over and over".
     Matched on intent now, not on one spelling: /read, -read, mark-read, read-all
     and /seen are all receipts, and a receipt says nothing about what the user is
     looking at. (Anthony, 2026-09-08) */
  /* Carrier TESTS (2026-09-29): a test call, test text or connection check changes
     nothing another screen shows, but as a POST it rang the bus and re-rendered
     Carrier settings half a second later, which put it back on the Text messages
     tab and wiped the test message being typed. Reported as "when testing voice
     calls the screen keeps jumping back to text messages". */
  var IGNORE = /([\/-]read\b|\bmark[-_]?read\b|\bread[-_]?all\b|[\/-]seen\b|typing|heartbeat|presence|ping|push\/device|push\/subscribe|diag\/|auth\/refresh|\/view\b|track|admin\/voice\/test-call|admin\/sms-settings\/test(-send)?\b|\/me\/markers\b|\/me\/ui-prefs\b|\/me\/notification-(sounds|prefs)\b|\/me\/contact-prefs\b|\/me\/saved-signatures\b)/i;
  /* /me/saved-signatures (2026-12-02, Anthony: "refund page keeps closing after i click to use my signature and before
     I can click to submit the refund"). "Use my saved signature" records the use (a POST) half-way through a form;
     as a write it rang the bus and rebuilt the screen 600 ms later, and the half-filled refund went with it. Saving
     one "for next time" is the same: a personal store, not the screen's data. The document itself saves on submit. */
  /* /me/notification-sounds, /me/notification-prefs, /me/contact-prefs (2026-10-21): a
     person's own notification choices, saved from Settings, which already shows them. As
     a write each rang the bus and rebuilt Settings 600 ms later — on its first tab — so
     picking a tone in the app threw you back to Profile ("when choosing new notifications
     and sounds the screen just goes back to profile in apk mobile"). */
  /* /me/ui-prefs (2026-10-16): how a person arranges their own screen (Quick access
     tiles, the chat popup's size) is interface state, like /me/markers. As a PUT it rang
     the bus and rebuilt the home screen 3s later, which dropped Quick access out of
     Customize after every ✕, ◀ ▶ or + Add: "the editor keeps closing on its own". */

  /* Screens that keep THEMSELVES fresh, and must never be torn down and rebuilt
     underneath the person using them.

     Messenger is the case that made this visible. Sending a message is a POST, so the
     bus fired, and 600ms later the entire screen was cleared and re-rendered — while
     the reader was looking at it. That is the "flashing / it keeps refreshing" in
     Messenger, and on desktop it was worse than cosmetic: the re-mount orphaned the
     conversation the floating dock was still showing, so the thread stopped repainting
     and the message you had just sent never appeared.

     These screens already poll their own data in place, which is both cheaper and
     smoother than a full re-render. A blanket re-render adds nothing but the flash.
     Any screen can join them by putting data-kt-self-live on an element it renders.
     (Anthony, 2026-08-26) */
  var SELF_LIVE = { 'chat': 1, 'messages': 1, 'messenger': 1 };

  function ownApi(u) {
    try {
      var a = new URL(u, w.location.href);
      if (!/\/api\/v1\//.test(a.pathname)) { return false; }
      return a.origin === w.location.origin || /(^|\.)kiddietrac\.com$/i.test(a.hostname);
    } catch (e) { return false; }
  }

  function currentHash() {
    return (w.location.hash || '').replace('#', '').split('?')[0] || '';
  }
  function selfLive() {
    try {
      if (SELF_LIVE[currentHash()]) return true;
      /* The screen being shown, not the page (live1201, 2026-12-01): the website-chat strip and the text-replies
         dock carry this flag on every screen, and read from the whole page it dropped every refresh after a save. */
      if (w.KT && w.KT.onScreen ? w.KT.onScreen('[data-kt-self-live]') : d.querySelector('#appMain[data-kt-self-live], #appMain [data-kt-self-live]')) return true;
    } catch (e) {}
    return false;
  }

  function dialogOpen() {
    // Rendered ones only (live1201): a hidden scrim left on the page is not an open dialog.
    var n = d.querySelectorAll('.modal-backdrop, .kt-scrim, .kt-doc-viewer, .kt-av-zoom, [role="dialog"]');
    for (var i = 0; i < n.length; i++) { try { if (n[i].getClientRects().length) return true; } catch (e) {} }
    return false;
  }
  function typing() {
    var a = d.activeElement;
    if (!a) return false;
    if (/^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName)) return true;
    return a.isContentEditable === true;
  }
  // A refresh must never interrupt. Anything here defers it, it does not cancel it.
  function unsafe() {
    /* KT.uiBusy() is the shared answer — this file's dialogOpen() missed
       .kt-modal-overlay and the class-less inline dialogs entirely. Kept alongside as a
       fallback for before the shell has loaded. */
    if (w.KT && typeof w.KT.uiBusy === 'function' && w.KT.uiBusy()) return true;
    return d.hidden || dialogOpen() || typing();
  }

  var timer = null;
  var pending = false;
  var lastRender = 0;
  /* THE SAVE IS NOT DRAWN TWICE (2026-11-13, portal speed sweep). A screen redraws itself after its own save; this
     then rebuilt it again 600 ms later and fetched all of its data a second time, queued behind the first lot on the
     server - the slow "save" Anthony saw. When the change came from THIS tab and the whole screen has been drawn again
     since (kt:main-swapped), that second rebuild is dropped. A change from another tab always refreshes. */
  var signalAt = 0, remoteSignal = false, swappedAt = 0;
  d.addEventListener('kt:main-swapped', function () { swappedAt = Date.now(); });
  var MIN_GAP_MS = 3000;   // floor between automatic renders

  function run() {
    timer = null;
    if (!pending) return;
    if (unsafe()) { timer = setTimeout(run, RETRY_MS); return; }   // wait, do not drop

    // A screen that writes something while rendering (marking as read, stamping a
    // last-seen) would otherwise render → write → render forever. The IGNORE list
    // above covers the known ones; this floor makes an unknown one merely wasteful
    // instead of a spin. Deliberately a floor, not a cancel: the refresh still
    // happens, just not immediately.
    var since = Date.now() - lastRender;
    if (since < MIN_GAP_MS) { timer = setTimeout(run, MIN_GAP_MS - since); return; }

    pending = false;
    var local = !remoteSignal;
    remoteSignal = false;
    if (local && swappedAt >= signalAt) { return; }   // already redrawn by the screen itself (see signalAt above)
    lastRender = Date.now();
    /* DROPPED, not deferred. Everything else here waits for a safe moment because the
       refresh is still wanted; this one is not wanted at all — the screen has already
       shown the change itself. Deferring would just fire the same pointless teardown
       a second later. */
    if (selfLive()) { return; }
    /* DROPPED for the same reason, one layer along: somebody reading down a log does
       not want it rebuilt because an unrelated write happened elsewhere in the app.
       Dropped rather than deferred — the periodic refresh picks it up the moment they
       scroll back to the top, so nothing is lost by not queueing it. */
    try {
      if (w.KT && w.KT.autoRefresh && w.KT.autoRefresh.readingHistory
          && w.KT.autoRefresh.readingHistory()) { return; }
    } catch (e) {}
    try {
      // Somebody else's write should not make this reader's screen flicker.
      try { w.__ktSilentRefresh = true; } catch (e2) {}
      if (w.KT && w.KT.Shell && w.KT.Shell.renderScreen) w.KT.Shell.renderScreen();
    } catch (e) { /* a failed refresh must never break the page */ }
  }

  function schedule(remote) {
    if (!pending) { signalAt = Date.now(); }
    if (remote) remoteSignal = true;
    pending = true;
    if (timer) return;
    timer = setTimeout(run, QUIET_MS);
  }

  /**
   * Announce that data changed. Called automatically for every successful write
   * through KT.Api; call it directly after any change made another way.
   */
  function dataChanged(topic) {
    schedule();
    // Tell this user's other tabs. localStorage fires 'storage' in every OTHER
    // tab on the same origin — the cheapest cross-tab channel there is, and it
    // needs nothing from the server.
    try { w.localStorage.setItem(KEY, Date.now() + '|' + (topic || '')); } catch (e) {}
    /* Same-tab listeners: the storage event above only reaches OTHER tabs, so
       without this a component could not react to a write made beside it. */
    try {
      w.dispatchEvent(new CustomEvent('kt:data-changed', { detail: { topic: topic || '' } }));
    } catch (e) {}
  }

  w.addEventListener('storage', function (e) {
    if (e && e.key === KEY) schedule(true);
  });

  // Refresh on return, too: a tab left open in the background can be arbitrarily
  // stale, and coming back to it is exactly when you expect to see the truth.
  d.addEventListener('visibilitychange', function () {
    if (!d.hidden && pending) schedule();
  });

  w.KT = w.KT || {};
  w.KT.dataChanged = dataChanged;

  /* Successful writes ring the bus.
     The bus was fully built and nothing called it -- every screen waited for the 45s
     poll instead. Chaining fetch once here means no write path can forget, and it
     covers the ones written before this existed.

     Chained, not replaced: kt-progress.js also wraps fetch for its loading bar, and
     whichever loads second must not drop the other. GET/HEAD are ignored (they change
     nothing), as are the polling paths already listed in IGNORE, so this fires on real
     changes rather than on traffic. */
  (function () {
    if (w.__ktLiveFetchWrapped) { return; }
    w.__ktLiveFetchWrapped = true;

    /* Deliberately narrow: only paths that look like a badge count, and only for a
       few seconds. Nothing here can serve a stale write or mask a real change. */
    var COUNTISH = /(unread|unread-count|notif|badge)/i;
    var COUNT_TTL_MS = 8000;
    var countCache = {};

    var inner = w.fetch;
    if (typeof inner !== 'function') { return; }

    w.fetch = function (input, init) {
      /* Count-shaped GETs are de-duplicated for a few seconds.
         Four components poll the same unread/notification figures; without this they
         each hit the network on their own timer and could render different numbers for
         the same thing. Sharing one in-flight response makes them agree, and more than
         pays for the faster cadences above. Writes and everything else are untouched. */
      try {
        var m0 = String((init && init.method) || (input && input.method) || 'GET').toUpperCase();
        var u0 = String((input && input.url) || input || '');
        if ((m0 === 'GET' || m0 === 'HEAD') && COUNTISH.test(u0)) {
          var hit = countCache[u0];
          var t0 = Date.now();
          if (hit && (t0 - hit.at) < COUNT_TTL_MS) {
            return hit.p.then(function (r) { return r.clone(); });
          }
          var p0 = inner.apply(this, arguments);
          countCache[u0] = { at: t0, p: p0 };
          return p0.then(function (r) { return r.clone(); });
        }
      } catch (e) {}

      /* Any write empties the count cache, before AND after it lands (2026-09-29).
         Marking announcements read and then repainting the badge got the count cached a
         moment earlier -- the pre-read number -- so the badge stayed lit for up to 8s
         after "read", and a repaint asked for right then showed it unchanged. mark-read
         is in IGNORE (it must not ring the data bus), which is exactly why it has to be
         handled here separately. */
      var mW = String((init && init.method) || (input && input.method) || 'GET').toUpperCase();
      if (mW !== 'GET' && mW !== 'HEAD') { countCache = {}; }

      var res = inner.apply(this, arguments);
      try {
        var method = mW;
        if (method === 'GET' || method === 'HEAD') { return res; }
        res = res.then(function (r) { countCache = {}; return r; }, function (err) { countCache = {}; throw err; });

        var url = String((input && input.url) || input || '');
        if (IGNORE.test(url)) { return res; }
        /* OUR API ONLY (2026-10-06). The wrap is on window.fetch, so it also saw writes
           that are nothing to do with KiddieTrac data - a browser extension's
           POST /eventbus/web, analytics beacons, the payment provider - and each one
           re-rendered the screen. Together with /me/markers (interface state, saved on
           every sign-in) that was the redraw ~4s after signing in, under a cover the
           modal guard then dressed as a dialog: "the hero banner redraws and it has a
           scroll bar". Only a write to /api/v1/ on our own host is a data change. */
        if (!ownApi(url)) { return res; }

        return res.then(function (r) {
          try { if (r && r.ok) { dataChanged(url); } } catch (e) {}
          return r;
        });
      } catch (e) {}
      return res;
    };
  })();
  w.KT.liveRefresh = {
    // Screens doing their own thing can suppress or force a pass.
    now: function () { pending = true; run(); },
    /* A write that did not go through window.fetch (live1201: kt-upload-progress sends every save carrying a file by
       XMLHttpRequest, outside the hook above). Same rules as the hook: our API, not a receipt or a ping. */
    noteWrite: function (url, method) {
      try {
        var mm = String(method || 'POST').toUpperCase();
        if (mm === 'GET' || mm === 'HEAD') { return; }
        var u = String(url || '');
        if (IGNORE.test(u) || !ownApi(u)) { return; }
        dataChanged(u);
      } catch (e) {}
    },
    shouldIgnore: function (path) { return IGNORE.test(String(path || '')); },
  };
})(window);
