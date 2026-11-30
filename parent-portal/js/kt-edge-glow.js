/* ═══════════════════════════════════════════════════════════════════════
   🌈 RAINBOW EDGE (2026-11-29, Anthony: "when walkie talkie received message - make the edges of the phone size multi
   colour to show that there is a message (rainbow chasing colour)" ... "this includes receiving messages from the
   messenger system as well"). ONE helper for every "a message is coming in" moment:

     KT.edgeGlow({ kind: 'walkie' | 'emergency' | 'chat', ms, brief })  -> { stop(afterMs), clear() }
         a frame of colour around the whole window. The newest call wins; an older handle does nothing.
     KT.edgeGlow.clear(kind?)   the message was dealt with (opened / read / replied / Busy / ✕): the frame goes.
     KT.edgeGlow.on() / .mode() / .set(mode)
         the person's "Rainbow edge" (ui-prefs edge_glow {on, mode}; a copy in localStorage so it is known at once):
           'until' (default)  stays until the message is dealt with - stop() (the talk finished playing) does NOT end it;
           '10s'              10 seconds, then it goes by itself;
           'off'              never (the emergency channel always glows, like its beep).
     KT.edgeGlow.row()  its row (with 🌈 Try) for a settings card.

   UNTIL READ (2026-11-29, Anthony: "can you make this display longer or non stop until the alert is cleared/read etc?").
   It goes when: the walkie-talkie (or the conversation) is opened; Reply, Busy or ✕ on the talk card; the Android
   notification is swiped away (the app tells the page: KtWalkie 'edge' event); a tap on the edge itself (the outer
   ~22px of the screen); Escape; the unread count drops (read here or on another device). Never longer than 30 minutes:
   then the colours stop and a dim still ring stays until one of the above. Battery: one CSS animation on its own layer
   (the browser's compositor), stepped at ~30 frames a second, paused while the page is not on screen.
   Before 2026-11-29 any tap anywhere ended it and it lasted 4-8 s.

   The frame: ~6px, its colours chasing round (a big conic gradient turning behind a mask that keeps only the frame),
   rounded like a phone's corners on a phone, square on a computer. Emergency = red and white. With reduced motion
   on, the frame stays still. pointer-events none; above the app and the walkie card, under the idle warning and
   #kt-urgent. The Android app's full-screen walkie view (KtWalkieCallActivity) draws the same frame natively.

   MESSENGER: kt:badges (kt-badges.js) - when the unread message count (chats / parent messages + team threads) rises
   since the last count in this tab and agency view, the tab is on screen and no conversation is open on screen (the
   open one is read straight away). The first count after loading only sets the start (old unread never glows), and
   your own sends are never unread. A kt:badges listener NEVER fetches (kt-badges-listener-no-fetch).
   ═══════════════════════════════════════════════════════════════════════ */
(function (w, d) {
  'use strict';
  var KT = w.KT = w.KT || {};
  if (KT.edgeGlow) return;
  var LS = 'kt_edge_glow', MODES = ['until', '10s', 'off'], CAP_MS = 30 * 60 * 1000, EDGE_PX = 22;
  var pref = null, el = null, timer = null, capT = null, seq = 0, cur = null;

  function T(s) { try { return (KT.i18n && KT.i18n.t) ? KT.i18n.t(s) : s; } catch (e) { return s; } }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function store(v) { try { if (v === undefined) return localStorage.getItem(LS); localStorage.setItem(LS, v); } catch (e) { return null; } return null; }
  function tok() { try { return sessionStorage.getItem('kt_token') || localStorage.getItem('kt_token'); } catch (e) { return null; } }
  function norm(v) { if (v === '0' || v === false) return 'off'; if (v === '1' || v === true || v == null) return 'until'; return MODES.indexOf(v) >= 0 ? v : 'until'; }
  function mode() { if (pref === null) pref = norm(store()); return pref; }
  function on() { return mode() !== 'off'; }
  function nat() { try { var P = w.Capacitor && w.Capacitor.Plugins && w.Capacitor.Plugins.KtWalkie; return P && P.edge ? P : null; } catch (e) { return null; } }

  function css() {
    if (d.getElementById('kt-edge-css')) return;
    var s = d.createElement('style'); s.id = 'kt-edge-css';
    s.textContent = ''
      + '#kt-edge{position:fixed;inset:0;z-index:2147483600;pointer-events:none;box-sizing:border-box;padding:6px;border-radius:0;overflow:hidden;opacity:0;transition:opacity .25s ease;'
      +   '-webkit-mask:linear-gradient(#000 0 0) content-box,linear-gradient(#000 0 0);-webkit-mask-composite:xor;mask:linear-gradient(#000 0 0) content-box,linear-gradient(#000 0 0);mask-composite:exclude;}'
      + '#kt-edge.on{opacity:1;}'
      + '#kt-edge i{position:absolute;left:50%;top:50%;width:150vmax;height:150vmax;margin:-75vmax 0 0 -75vmax;'
      +   'background:conic-gradient(#ff2d55,#ff9500,#ffd60a,#34c759,#00c7ff,#5856d6,#d63af9,#ff2d55);animation:ktEdgeSpin 1.6s steps(48) infinite;will-change:transform;}'
      + '#kt-edge.em i{background:repeating-conic-gradient(#DC2626 0deg 30deg,#fff 30deg 45deg);animation-duration:1s;animation-timing-function:steps(30);}'
      + '#kt-edge.paused i{animation-play-state:paused;}'
      + '#kt-edge.dim.on{opacity:.38;}#kt-edge.dim i{animation:none;}'
      + '@keyframes ktEdgeSpin{to{transform:rotate(360deg);}}'
      + '@media (pointer:coarse) and (max-width:900px){#kt-edge{border-radius:36px;padding:7px;}}'
      + '@media (prefers-reduced-motion:reduce){#kt-edge i{animation:none;}}';
    (d.head || d.documentElement).appendChild(s);
  }
  function hide() {
    clearTimeout(timer); clearTimeout(capT); cur = null;
    if (!el) return;
    el.classList.remove('on');
    var x = el; setTimeout(function () { if (!x.classList.contains('on') && x.parentNode) x.parentNode.removeChild(x); }, 300);
  }
  function glow(o) {
    o = o || {};
    var kind = o.kind || 'walkie', id = ++seq, none = { stop: function () {}, clear: function () {} };
    var m = kind === 'emergency' ? (mode() === '10s' ? '10s' : 'until') : mode();
    if (m === 'off') return none;
    if (!d.body) return none;
    css();
    if (!el) { el = d.createElement('div'); el.id = 'kt-edge'; el.setAttribute('aria-hidden', 'true'); el.innerHTML = '<i></i>'; }
    el.className = kind === 'emergency' ? 'em' : '';
    if (d.hidden) el.classList.add('paused');
    if (!el.parentNode) d.body.appendChild(el);
    void el.offsetWidth;   // so the fade-in runs
    el.classList.add('on');
    clearTimeout(timer); clearTimeout(capT);
    // brief: a clip the person is playing themselves (they are already looking) - only while it plays.
    var brief = !!o.brief, ms = +o.ms > 0 ? +o.ms : 4000;
    cur = { id: id, kind: kind, brief: brief, at: Date.now() };
    if (brief) timer = setTimeout(function () { if (seq === id) hide(); }, ms);
    else if (m === '10s') timer = setTimeout(function () { if (seq === id) hide(); }, 10000);
    else capT = setTimeout(function () { if (seq === id && el) el.classList.add('dim'); }, +o.capMs > 0 ? +o.capMs : CAP_MS);   // 30 min: still and dim
    return {
      // the talk / clip finished: ends a brief glow; 'until' keeps it until the message is dealt with (clear)
      stop: function (after) {
        if (seq !== id) return;
        if (!brief && mode() !== 'off') return;
        clearTimeout(timer);
        if (+after > 0) timer = setTimeout(function () { if (seq === id) hide(); }, +after); else hide();
      },
      clear: function () { if (seq === id) clear(); }
    };
  }
  /* Dealt with: the frame goes now (and the Android app forgets its "not seen yet" flag). kind: only that kind. */
  function clear(kind, why) {
    if (kind && cur && cur.kind !== kind && !(kind === 'walkie' && cur.kind === 'emergency')) return;
    var had = !!cur;
    if (el && el.classList.contains('on')) { seq++; hide(); }
    if ((had || why === 'read') && (!kind || kind !== 'chat')) { var P = nat(); if (P) P.edge({ clear: true, cancel: why === 'read' }).catch(function () {}); }
  }
  /* A tap on the edge itself (pointer-events none: the tap still does what it was for), or Escape. */
  d.addEventListener('pointerdown', function (e) {
    if (!el || !el.classList.contains('on')) return;
    var x = e.clientX, y = e.clientY, W = w.innerWidth, H = w.innerHeight;
    if (x <= EDGE_PX || y <= EDGE_PX || x >= W - EDGE_PX || y >= H - EDGE_PX) clear();
  }, true);
  d.addEventListener('keydown', function (e) { if (e.key === 'Escape' && el && el.classList.contains('on')) clear(); }, true);
  d.addEventListener('visibilitychange', function () {
    if (el) el.classList.toggle('paused', !!d.hidden);
    if (!d.hidden) setTimeout(fromApp, 1200);
  });

  /* The Android app (3.13.10): a walkie talk / alert that came in while the app was away and is not dealt with yet ->
     the frame here when the app comes back; the notification swiped away -> the frame goes. */
  function fromApp() {
    var P = nat(); if (!P) return;
    P.edge({}).then(function (r) {
      if (!r || !r.pending || mode() === 'off' && r.pending !== 'emergency') return;
      if (cur && !cur.brief) return;
      var age = Date.now() - (+r.since || Date.now());
      if (mode() === '10s' && age > 10000) return;
      var g = glow({ kind: r.pending === 'emergency' ? 'emergency' : 'walkie', capMs: Math.max(1000, CAP_MS - age) });
      void g;
    }, function () {});
  }
  var listening = false;
  function listen() {
    var P = nat(); if (!P || listening || !P.addListener) return;
    listening = true;
    try { P.addListener('edge', function (x) { if (x && x.on === false) { if (el && el.classList.contains('on') && cur && cur.kind !== 'chat') { seq++; hide(); } } }); } catch (e) { listening = false; }
  }

  /* ---- the setting ---- */
  function set(v) {
    pref = norm(v); store(pref);
    var P = nat(); if (P) P.edge({ mode: pref }).catch(function () {});
    if (pref === 'off' && cur && cur.kind !== 'emergency') clear();
    if (!KT.Api || !KT.Api.request) return Promise.reject(new Error('offline'));
    return KT.Api.request('/auth/me/ui-prefs', { method: 'PUT', body: { edge_glow: { on: pref !== 'off', mode: pref } } });
  }
  var synced = false;
  function sync() {
    listen();
    if (synced || !tok() || !KT.Api || !KT.Api.request) return;
    synced = true;
    KT.Api.request('/auth/me/ui-prefs', { method: 'GET', quiet: true }).then(function (j) {
      var g = j && j.prefs && j.prefs.edge_glow;
      if (g && (typeof g.on === 'boolean' || g.mode)) { pref = g.on === false ? 'off' : norm(g.mode || 'until'); store(pref); }
      var P = nat(); if (P) P.edge({ mode: mode() }).catch(function () {});
      fromApp();
    }, function () { synced = false; });
  }
  // once, a few seconds after the portal is up (never from inside a kt:badges listener)
  function boot() { setTimeout(sync, 4000); }
  if (d.readyState === 'loading') d.addEventListener('DOMContentLoaded', boot); else boot();
  w.addEventListener('kt:signed-in', function () { synced = false; setTimeout(sync, 1500); });

  function row() {
    var box = d.createElement('div'); box.setAttribute('data-kt-edge-row', '1');
    var SEL = 'flex:1;height:30px;border:1px solid #CBD5E1;border-radius:8px;padding:0 8px;font-size:13px;background:#fff;color:#0f172a;min-width:0;';
    box.innerHTML = '<label style="display:block;font-size:12px;font-weight:700;color:#334155;margin-bottom:3px;">' + esc(T('Rainbow edge')) + '</label>'
      + '<div style="display:flex;gap:6px;"><select data-eg style="' + SEL + '"><option value="until">' + esc(T('Until read')) + '</option><option value="10s">' + esc(T('10 seconds')) + '</option><option value="off">' + esc(T('Off')) + '</option></select>'
      + '<button type="button" class="btn" data-eg-try style="height:30px;font-size:13px;white-space:nowrap;" data-kttip="' + esc(T('See the rainbow edge')) + '">🌈 ' + esc(T('Try')) + '</button></div>'
      + '<div style="font-size:12px;color:#64748B;margin-top:3px;">' + esc(T('Colours chase round the edge of the screen when a walkie talk, an Alert or a chat message comes in. Until read: it stays until you open it, reply, tap Busy, clear the notification or tap the edge (at most 30 minutes, then a dim ring). The emergency channel always shows it.')) + '</div>';
    var sel = box.querySelector('[data-eg]');
    sel.value = mode();
    sel.addEventListener('change', function () {
      var v = sel.value;
      set(v).then(function () { try { KT.toast && KT.toast('✅', T('Saved'), '', '#16A34A'); } catch (e) {} },
        function () { try { KT.toast && KT.toast('⚠️', T('Could not save'), T('That did not work. Please try again.'), '#DC2626'); } catch (e) {} });
      if (v !== 'off') glow({ kind: 'chat', ms: 2500, brief: true });
    });
    box.querySelector('[data-eg-try]').addEventListener('click', function (e) {
      if (e) e.stopPropagation();
      if (sel.value === 'off') { try { KT.toast && KT.toast('🌈', T('The rainbow edge is off'), '', '#475569'); } catch (x) {} return; }
      setTimeout(function () { glow({ kind: 'chat', ms: 3000, brief: true }); }, 0);
    });
    return box;
  }

  /* ---- messenger: a new message from someone else; it goes when the conversation is open or the count drops ---- */
  var base = {}, chatAt = null;
  function count(b) { return Math.max(+b.chats || 0, +b.parent_messages || 0) + (+b.team_threads || 0); }
  function scope() { try { return (sessionStorage.getItem('kt_active_agency_id') || '') + '|' + (sessionStorage.getItem('kt_view_as') || ''); } catch (e) { return ''; } }
  function threadOpen() {
    var l = d.querySelectorAll('.kt-thread-body');
    for (var i = 0; i < l.length; i++) { var r = l[i].getBoundingClientRect(); if (r.width > 0 && r.height > 0) return true; }
    return false;
  }
  function chatSeen() { if (cur && cur.kind === 'chat' && !cur.brief && threadOpen()) clear('chat'); }
  w.addEventListener('kt:badges', function (e) {
    var b = e && e.detail; if (!b || typeof b !== 'object') return;
    var k = scope(), n = count(b), was = base[k];
    base[k] = n;
    if (cur && cur.kind === 'chat' && !cur.brief && chatAt !== null && n < chatAt) { clear('chat'); chatAt = null; }   // read (here or elsewhere)
    if (was === undefined || n <= was) { chatSeen(); return; }
    if (d.visibilityState !== 'visible' || threadOpen()) return;
    chatAt = n;
    glow({ kind: 'chat' });
  });
  w.addEventListener('hashchange', function () { setTimeout(chatSeen, 900); });
  d.addEventListener('click', function () { if (cur && cur.kind === 'chat') setTimeout(chatSeen, 900); }, true);

  glow.on = on; glow.mode = mode; glow.set = set; glow.row = row; glow.clear = clear; glow.hide = function () { clear(); };
  KT.edgeGlow = glow;
})(window, document);
