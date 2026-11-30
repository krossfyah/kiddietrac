/* ═══════════════════════════════════════════════════════════════════════
   🌈 RAINBOW EDGE (2026-11-29, Anthony: "when walkie talkie received message - make the edges of the phone size multi
   colour to show that there is a message (rainbow chasing colour)" ... "this includes receiving messages from the
   messenger system as well"). ONE helper for every "a message is coming in" moment:

     KT.edgeGlow({ kind: 'walkie' | 'emergency' | 'chat', ms })  -> { stop(afterMs) }
         a frame of colour around the whole window for ms (the walkie: from the card until 3 s after the talk ends;
         a chat message: 4 s). A tap or a key anywhere ends it. The newest call wins; stop() of an older one does nothing.
     KT.edgeGlow.on() / KT.edgeGlow.set(bool)
         the person's "Rainbow edge on new messages" (ui-prefs edge_glow {on}, default on, staff and parents alike;
         a copy in localStorage so it is known at once). The emergency channel always glows, like its beep.
     KT.edgeGlow.row()
         its On/Off row (with 🌈 Try) for a settings card: My settings › Notifications › 🔊 Sounds & vibration and
         📻 Walkie-talkie.

   The frame: ~6px, its colours chasing round (a big conic gradient turning behind a mask that keeps only the frame),
   rounded like a phone's corners on a phone, square on a computer. Emergency = red and white. With reduced motion
   on, the frame stays still. pointer-events none; above the app and the walkie card, under the idle warning and
   #kt-urgent. The Android app's full-screen walkie view (KtWalkieCallActivity) draws the same frame natively.

   MESSENGER: kt:badges (kt-badges.js) - when the unread message count (chats / parent messages + team threads) rises
   since the last count in this tab and agency view, the tab is on screen and no conversation is open on screen (the
   open one is read straight away), one 4 s glow. The first count after loading only sets the start (old unread never
   glows), and your own sends are never unread. A kt:badges listener NEVER fetches (kt-badges-listener-no-fetch).
   ═══════════════════════════════════════════════════════════════════════ */
(function (w, d) {
  'use strict';
  var KT = w.KT = w.KT || {};
  if (KT.edgeGlow) return;
  var LS = 'kt_edge_glow', pref = null, el = null, timer = null, seq = 0;

  function T(s) { try { return (KT.i18n && KT.i18n.t) ? KT.i18n.t(s) : s; } catch (e) { return s; } }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function store(v) { try { if (v === undefined) return localStorage.getItem(LS); localStorage.setItem(LS, v); } catch (e) { return null; } return null; }
  function tok() { try { return sessionStorage.getItem('kt_token') || localStorage.getItem('kt_token'); } catch (e) { return null; } }
  function on() { if (pref === null) pref = store() !== '0'; return pref; }

  function css() {
    if (d.getElementById('kt-edge-css')) return;
    var s = d.createElement('style'); s.id = 'kt-edge-css';
    s.textContent = ''
      + '#kt-edge{position:fixed;inset:0;z-index:2147483600;pointer-events:none;box-sizing:border-box;padding:6px;border-radius:0;overflow:hidden;opacity:0;transition:opacity .25s ease;'
      +   '-webkit-mask:linear-gradient(#000 0 0) content-box,linear-gradient(#000 0 0);-webkit-mask-composite:xor;mask:linear-gradient(#000 0 0) content-box,linear-gradient(#000 0 0);mask-composite:exclude;}'
      + '#kt-edge.on{opacity:1;}'
      + '#kt-edge i{position:absolute;left:50%;top:50%;width:150vmax;height:150vmax;margin:-75vmax 0 0 -75vmax;'
      +   'background:conic-gradient(#ff2d55,#ff9500,#ffd60a,#34c759,#00c7ff,#5856d6,#d63af9,#ff2d55);animation:ktEdgeSpin 1.6s linear infinite;will-change:transform;}'
      + '#kt-edge.em i{background:repeating-conic-gradient(#DC2626 0deg 30deg,#fff 30deg 45deg);animation-duration:1s;}'
      + '@keyframes ktEdgeSpin{to{transform:rotate(360deg);}}'
      + '@media (pointer:coarse) and (max-width:900px){#kt-edge{border-radius:36px;padding:7px;}}'
      + '@media (prefers-reduced-motion:reduce){#kt-edge i{animation:none;}}';
    (d.head || d.documentElement).appendChild(s);
  }
  function hide() {
    clearTimeout(timer);
    if (!el) return;
    el.classList.remove('on');
    var x = el; setTimeout(function () { if (!x.classList.contains('on') && x.parentNode) x.parentNode.removeChild(x); }, 300);
  }
  function glow(o) {
    o = o || {};
    var kind = o.kind || 'walkie', id = ++seq, none = { stop: function () {} };
    if (kind !== 'emergency' && !on()) return none;
    if (!d.body) return none;
    css();
    if (!el) { el = d.createElement('div'); el.id = 'kt-edge'; el.setAttribute('aria-hidden', 'true'); el.innerHTML = '<i></i>'; }
    el.className = kind === 'emergency' ? 'em' : '';
    if (!el.parentNode) d.body.appendChild(el);
    void el.offsetWidth;   // so the fade-in runs
    el.classList.add('on');
    clearTimeout(timer);
    var ms = +o.ms > 0 ? +o.ms : 4000;
    timer = setTimeout(function () { if (seq === id) hide(); }, ms);
    return { stop: function (after) {
      if (seq !== id) return;
      clearTimeout(timer);
      if (+after > 0) timer = setTimeout(function () { if (seq === id) hide(); }, +after); else hide();
    } };
  }
  // A tap / click / key anywhere ends it (pointer-events none: the tap still does what it was for).
  function dismiss() { if (el && el.classList.contains('on')) { seq++; hide(); } }
  d.addEventListener('pointerdown', dismiss, true);
  d.addEventListener('keydown', dismiss, true);

  /* ---- the setting ---- */
  function set(v) {
    pref = !!v; store(pref ? '1' : '0');
    if (!KT.Api || !KT.Api.request) return Promise.reject(new Error('offline'));
    return KT.Api.request('/auth/me/ui-prefs', { method: 'PUT', body: { edge_glow: { on: pref } } });
  }
  var synced = false;
  function sync() {
    if (synced || !tok() || !KT.Api || !KT.Api.request) return;
    synced = true;
    KT.Api.request('/auth/me/ui-prefs', { method: 'GET', quiet: true }).then(function (j) {
      var g = j && j.prefs && j.prefs.edge_glow;
      if (g && typeof g.on === 'boolean') { pref = g.on; store(pref ? '1' : '0'); }
    }, function () { synced = false; });
  }
  // once, a few seconds after the portal is up (never from inside a kt:badges listener)
  function boot() { setTimeout(sync, 4000); }
  if (d.readyState === 'loading') d.addEventListener('DOMContentLoaded', boot); else boot();
  w.addEventListener('kt:signed-in', function () { synced = false; setTimeout(sync, 1500); });

  function row() {
    var box = d.createElement('div'); box.setAttribute('data-kt-edge-row', '1');
    var SEL = 'flex:1;height:30px;border:1px solid #CBD5E1;border-radius:8px;padding:0 8px;font-size:13px;background:#fff;color:#0f172a;min-width:0;';
    box.innerHTML = '<label style="display:block;font-size:12px;font-weight:700;color:#334155;margin-bottom:3px;">' + esc(T('Rainbow edge on new messages')) + '</label>'
      + '<div style="display:flex;gap:6px;"><select data-eg style="' + SEL + '"><option value="1">' + esc(T('On')) + '</option><option value="0">' + esc(T('Off')) + '</option></select>'
      + '<button type="button" class="btn" data-eg-try style="height:30px;font-size:13px;white-space:nowrap;" data-kttip="' + esc(T('See the rainbow edge')) + '">🌈 ' + esc(T('Try')) + '</button></div>'
      + '<div style="font-size:12px;color:#64748B;margin-top:3px;">' + esc(T('Colours chase round the edge of the screen when a walkie talk or a chat message comes in. The emergency channel always shows it.')) + '</div>';
    var sel = box.querySelector('[data-eg]');
    sel.value = on() ? '1' : '0';
    sel.addEventListener('change', function () {
      var v = sel.value === '1';
      set(v).then(function () { try { KT.toast && KT.toast('✅', T('Saved'), '', '#16A34A'); } catch (e) {} },
        function () { try { KT.toast && KT.toast('⚠️', T('Could not save'), T('That did not work. Please try again.'), '#DC2626'); } catch (e) {} });
      if (v) glow({ kind: 'chat', ms: 2500 });
    });
    box.querySelector('[data-eg-try]').addEventListener('click', function (e) {
      if (e) e.stopPropagation();
      if (sel.value !== '1') { try { KT.toast && KT.toast('🌈', T('The rainbow edge is off'), '', '#475569'); } catch (x) {} return; }
      setTimeout(function () { glow({ kind: 'chat', ms: 3000 }); }, 0);   // after this click's own pointerdown
    });
    return box;
  }

  /* ---- messenger: a new message from someone else ---- */
  var base = {};
  function count(b) { return Math.max(+b.chats || 0, +b.parent_messages || 0) + (+b.team_threads || 0); }
  function scope() { try { return (sessionStorage.getItem('kt_active_agency_id') || '') + '|' + (sessionStorage.getItem('kt_view_as') || ''); } catch (e) { return ''; } }
  function threadOpen() {
    var l = d.querySelectorAll('.kt-thread-body');
    for (var i = 0; i < l.length; i++) { var r = l[i].getBoundingClientRect(); if (r.width > 0 && r.height > 0) return true; }
    return false;
  }
  w.addEventListener('kt:badges', function (e) {
    var b = e && e.detail; if (!b || typeof b !== 'object') return;
    var k = scope(), n = count(b), was = base[k];
    base[k] = n;
    if (was === undefined || n <= was) return;
    if (d.visibilityState !== 'visible' || threadOpen()) return;
    glow({ kind: 'chat', ms: 4000 });
  });

  glow.on = on; glow.set = set; glow.row = row; glow.hide = dismiss;
  KT.edgeGlow = glow;
})(window, document);
