/* ═══════════════════════════════════════════════════════════════════
   kt-auto-refresh.js — keep the current screen fresh without a manual reload.

   Two triggers, both heavily guarded so a refresh NEVER interrupts the user:
     1. Return-to-app: when the tab / APK regains visibility after being hidden
        for ≥ 12s, re-render the current screen so stale data is refreshed. A
        scroll-to-top on return is expected, so this fires on any screen.
     2. Gentle live poll: for a small allowlist of read-only "live" screens
        (dashboard, agency overview, ratios, waitlist, notifications, chat…),
        re-render every 45s — but ONLY while the user is at the top of the page
        (scrollY < 80), so a refresh can never yank someone reading further down.

   Guards — skip the refresh entirely if ANY is true:
     • the boot / reload gate is still up (html.kt-gating or #kt-splash visible)
     • a modal / lightbox / menu is open
     • an input / textarea / select / contenteditable is focused (user typing)
     • the screen opted out with [data-kt-no-autorefresh]
     • the shell isn't ready yet

   The shell re-render (KT.Shell.renderScreen) is the same code a hashchange runs,
   so this reuses the exact, tested render path — no bespoke fetching here.
   ═══════════════════════════════════════════════════════════════════ */
(function () {
  'use strict';
  var KT = window.KT || (window.KT = {});

  var PERIODIC_MS  = 45000;   // live-screen poll cadence
  var MIN_HIDDEN_MS = 12000;  // how long away before a return-to-app refresh
  var START_DELAY_MS = 9000;  // don't poll until well past first boot

  // Read-only screens that are safe + worth refreshing on a timer. Anything not
  // listed still gets the return-to-app refresh, just not the periodic one.
  var LIVE_SCREENS = {
    'dashboard': 1, 'agency-overview': 1, 'overview': 1, 'provider-overview': 1,
    'provider-day': 1, 'room-ratios': 1, 'waitlist': 1, 'tours': 1,
    'incidents': 1, 'notifications': 1,
    /* chat / messages are NOT here. Messenger polls its own list and its open thread
       in place; a full re-render on top of that only produced a visible flash, and on
       desktop it orphaned the conversation held in the floating dock. See kt-live.js's
       SELF_LIVE for the same rule applied to write-triggered refreshes. */
    'attendance': 1, 'time-clock': 1,
    /* Screens whose whole purpose is watching what people are doing right now.
       Without these the Users table showed the last-login time as at whenever the
       page happened to load, which read as "last login is not updating". */
    'admin-users': 1, 'users': 1, 'user-management': 1,
    'staff': 1, 'audit-logs': 1, 'email-logs': 1
  };

  /* Screens that are a HISTORICAL RECORD rather than a live picture. They belong in
     LIVE_SCREENS — an admin watching entries arrive wants them to arrive — but the
     reading is the point, and new rows land at the TOP, so a reader who has scrolled
     down gains nothing from a rebuild and loses their place to it. Refreshed only
     while they are at the top; scrolling back up starts it again. Operational screens
     (ratios, attendance, the users list) are deliberately NOT here: those refresh
     wherever you are standing, which is the whole reason the old blanket scroll guard
     was removed. */
  var HISTORY_SCREENS = { 'audit-logs': 1, 'email-logs': 1 };
  var HISTORY_TOP_PX = 120;

  function readingHistory() {
    try {
      if (!HISTORY_SCREENS[currentHash()]) { return false; }
      /* KT.scroll, not window.scrollY. On a phone #appMain scrolls and the window never
         moves, so this read 0 there, called every reader "at the top", and rebuilt the
         audit log under them every 45 seconds — APK only. (2026-09-25) */
      var y = (window.KT && KT.scroll) ? KT.scroll.pos()
        : (window.scrollY || (document.scrollingElement || {}).scrollTop || 0);
      return y > HISTORY_TOP_PX;
    } catch (e) { return false; }
  }

  function now() { return Date.now(); }
  function currentHash() {
    return (window.location.hash || '').replace('#', '').split('?')[0] || 'dashboard';
  }
  function shellReady() {
    return !!(KT.Shell && typeof KT.Shell.renderScreen === 'function');
  }

  function booting() {
    try {
      if (document.documentElement.classList.contains('kt-gating')) return true;
      var sp = document.getElementById('kt-splash');
      if (sp && sp.offsetParent !== null) return true; // splash still visible
    } catch (e) {}
    return false;
  }

  function busy() {
    try {
      /* The shared answer first. This file's own list missed .kt-modal-overlay (five
         screens) and every dialog built with inline position:fixed and no class — which
         is how a refresh could tear the screen down under an open dialog. The checks
         below stay as a fallback for before the shell has loaded. */
      if (window.KT && typeof KT.uiBusy === 'function' && KT.uiBusy()) return true;

      // Modal / overlay / menu open.
      var mr = document.getElementById('modalRoot');
      if (mr && mr.firstElementChild) return true;
      var dl = document.querySelectorAll('.kt-modal, .kt-lightbox, [data-kt-open-menu], .kt-sheet-open');   // rendered only (live1201)
      for (var di = 0; di < dl.length; di++) { try { if (dl[di].getClientRects().length) return true; } catch (e) {} }
      // User is interacting with a control.
      var a = document.activeElement;
      if (a) {
        var t = (a.tagName || '').toUpperCase();
        if (t === 'INPUT' || t === 'TEXTAREA' || t === 'SELECT') return true;
        if (a.isContentEditable) return true;
      }
      /* Explicit opt-out, and a screen that updates itself in place: on the CURRENT screen (live1201). A docked
         widget's flag (website-chat strip, text-replies dock) is about the widget, which a refresh never rebuilds. */
      var onScr = function (sel) { return window.KT && KT.onScreen ? KT.onScreen(sel) : document.querySelector('#appMain' + sel + ', #appMain ' + sel); };
      if (onScr('[data-kt-no-autorefresh]')) return true;
      if (onScr('[data-kt-self-live]')) return true;
    } catch (e) {}
    return false;
  }

  /* A screen cannot otherwise tell a periodic re-render from somebody navigating
     to it — both call renderScreen() and both look like a fresh mount. Screens that
     restore state across a refresh (the audit log's subtab) need that difference:
     keeping your place through a refresh is right, and keeping it when you clicked
     the menu is how "Audit log" started opening the Email log. */
  var refreshing = false;
  /* NOTHING NEW, NOTHING REBUILT (2026-12-03, ticket #428: the audit log froze a Galaxy S25 for 9 s). Every 45 s a
     live screen was torn down and rebuilt - cover, fresh rows, every layout sweep - whether or not anything had
     changed, and on a phone a long list costs seconds of a frozen screen each time. A screen can now register a
     cheap "is there anything new?" check (KT.autoRefresh.check(hash, fn), fn returns a promise of true/false); the
     rebuild happens only on a yes. No check, a check that fails, or anything but a plain false: rebuilt as before. */
  var checks = {};
  function refresh() {
    if (!shellReady() || booting() || busy()) return;
    var h = currentHash(), chk = checks[h], p = null;
    if (chk) { try { p = chk(); } catch (e) { p = null; } }
    if (p && typeof p.then === 'function') {
      p.then(function (changed) {
        if (changed === false || currentHash() !== h) return;
        rebuild();
      }, function () { rebuild(); });
      return;
    }
    rebuild();
  }
  function rebuild() {
    if (!shellReady() || booting() || busy()) return;
    refreshing = true;
    // Tell the shell this one is ours, so it covers the blank moment instead of
    // letting the screen visibly disappear and come back.
    try { window.__ktSilentRefresh = true; } catch (e) {}
    try { KT.Shell.renderScreen(); } catch (e) {}
    // Cleared on a timer, not immediately: a screen's async part renders after
    // renderScreen() returns, and that is where the flag is read.
    setTimeout(function () { refreshing = false; }, 4000);
  }

  /* ── 1. Return-to-app visibility refresh ──────────────────────────

     GLANCING AT ANOTHER APP IS NOT A REASON TO REBUILD THE PAGE YOU WERE READING.

     This used to re-render whatever screen you were on after 12s away, on the reasoning
     that data goes stale. True for a screen whose whole point is what is happening right
     now — ratios, attendance, the users list — and a poor trade everywhere else: a
     re-render resets in-screen tabs, collapses anything expanded, and rebuilds a report
     somebody was halfway through reading. Only two screens in the portal bother to
     remember their sub-tab, so for the rest "refreshed" and "moved away from what I was
     looking at" are the same event.

     Anthony, 2026-09-16: "when looking at reports and refresh it moves away from the
     screen". Reports is not a live screen — the periodic poll never touched it — so this
     was the one doing it.

     Now it refreshes on return only for the screens that are actually about live data;
     the rest are left exactly as they were found. Anything genuinely stale is still one
     pull-to-refresh or one navigation away, and a write anywhere still rings kt-live. */
  var hiddenAt = 0;
  document.addEventListener('visibilitychange', function () {
    if (document.hidden) { hiddenAt = now(); return; }
    var away = now() - (hiddenAt || 0);
    if (hiddenAt && away >= MIN_HIDDEN_MS && LIVE_SCREENS[currentHash()]) { refresh(); }
    hiddenAt = 0;
  });

  // ── 2. Gentle top-of-page periodic refresh for live screens ──────
  var started = now();
  setInterval(function () {
    if (now() - started < START_DELAY_MS) return;
    if (document.hidden) return;
    if (!LIVE_SCREENS[currentHash()]) return;
    if (readingHistory()) return;
    /* The old rule was "scrolled past 80px? do not refresh". Combined with the 45s
       cadence and the LIVE_SCREENS whitelist it meant a scrolled screen never refreshed
       at all until you navigated away, which is exactly what "it takes minutes to catch
       up" was. Scroll position is restored instead, so a refresh no longer costs you
       your place. */
    /* No scroll bookkeeping here any more. There were TWO restores fighting each
       other — this fixed 60ms one and the shell's own — and both fired before the
       async part of a screen had rendered, so each clamped to the height of a
       half-built page and the reader ended up somewhere neither intended. The shell
       owns this now (__ktSettleScroll): it re-applies the position while the page is
       still growing and yields the moment the reader scrolls. */
    refresh();
  }, PERIODIC_MS);

  KT.autoRefresh = {
    refresh: refresh,
    LIVE_SCREENS: LIVE_SCREENS,
    HISTORY_SCREENS: HISTORY_SCREENS,
    // kt-live asks this too, so both refresh paths obey one rule rather than two.
    readingHistory: readingHistory,
    isRefreshing: function () { return refreshing; },
    // A screen's "anything new?" check for the timed and return-to-app refreshes (see refresh()). null removes it.
    check: function (hash, fn) { if (fn) { checks[hash] = fn; } else { delete checks[hash]; } },
  };
})();
