/* ═══════════════════════════════════════════════════════════════════════
   📻 WALKIE-TALKIE (2026-11-27). Live push-to-talk between an agency's own staff (never parents).
   Server: App\Support\Walkie (how it works, who may talk to whom), WalkieController (the API).

   This file does three things, for staff roles only:
   1. LISTENS in every open portal tab: reads the person's "doorbell" (/wt/b/<hmac>.txt, a static file) every half
      second; a ring for a new talk carries the talk itself (sealed under the person's bell_key, 2026-11-28), so it
      plays at once - GET /walkie/inbox follows for the badge and replies (and is the way in for an old-style ring).
      Pieces as they arrive: AES-GCM pieces /wt/<dir>/<seq>.bin -> G.711 mu-law 16 kHz -> Web Audio, ~0.3 s jitter buffer. One tab plays
      (the leader, like kt-reminders.js). Inside the Android app the native listener plays instead (KtWalkie plugin),
      so the page only shows the "Amna is talking" card.
   2. TALKS: hold the 🎙 button (or the spacebar on the Walkie-talkie screen). The mic is captured at once, cut into
      ~400 ms mu-law pieces and posted to /walkie/talk/{id}/chunk; one speaker per channel (409 = someone is talking).
   3. The #walkie screen: channels, people, history (play back). Its settings live in Settings (2026-11-27, Anthony:
      "move the settings from the walkie talkie to the settings section"): yours (Do not disturb, Walkie sounds) in
      My settings › Notifications › 📻 Walkie-talkie (KT.walkie.myCard), the agency's in Settings › Agency
      notifications › 📻 Walkie-talkie (KT.walkie.agencyPane). The screen keeps a ⚙️ link to each.
   4. RADIO SOUNDS (see KIT below): press, release (roger), incoming, end of transmission.
   ═══════════════════════════════════════════════════════════════════════ */
(function (w, d) {
  'use strict';
  var KT = w.KT = w.KT || {};
  /* THE WALKIE MARK (2026-12-04, Anthony: the deck's walkie-talkie icon "throughout all marketing and platform"): the
     feature's own mark wherever 📻 stood for the walkie-talkie itself. A channel's own icon (📻 is the default a channel
     picks), toasts and phone notification text stay emoji - they are text, not the feature's badge. */
  var WT_MARK = '<img src="/img/walkie-talkie-sm.svg" alt="" aria-hidden="true" class="kt-wt-mark" style="width:1.1em;height:1.1em;vertical-align:-.2em;border-radius:24%;display:inline-block;margin-right:.32em">';
  KT.walkieMark = function () { return WT_MARK; };
  var STAFF_CLASSES = ['role-agency-admin', 'role-centre-director', 'role-educator', 'role-home-visitor'];
  var RATE = 16000, PIECE = 6400;            // 400 ms of 16 kHz samples
  /* FASTER TO THE EAR (2026-11-28, Anthony: "long delay receiving walkie-talkie messages, can you check to see why it's
     not instant"). Measured press -> voice heard was 1.8-4.8 s (median 3.7 s with the server busy). The path had four
     server round trips in a row (start, then the first piece; the listener's doorbell read, then walkie/inbox for the
     key), a 400 ms first piece, a 1 s doorbell read, and the 0.6 s incoming sound played only AFTER the first piece came.
     Now: the first piece is 200 ms and rides inside the start request; the doorbell carries the talk (no walkie/inbox
     wait); the doorbell is read every 0.5 s by the leader tab, on a worker clock (a hidden tab's own timers are slowed
     to once a minute by Chrome); the incoming sound plays the moment the ring is seen, the voice right after it. */
  var FIRST = 3200, POLL_MS = 500, POLL_SLOW_MS = 1500, START_WAIT_MS = 300, LEAD = 0.25;
  /* A WORKER CLOCK: timers inside a Worker are not throttled when the tab is in the background (main-page timers are,
     down to once a minute after five minutes hidden). later(fn, ms) = setTimeout that keeps time in a hidden tab. */
  var later = (function () {
    var wk = null, n = 0, cbs = {};
    try {
      var src = 'onmessage=function(e){var d=e.data;setTimeout(function(){postMessage(d)},d.ms)};';
      wk = new Worker(URL.createObjectURL(new Blob([src], { type: 'text/javascript' })));
      wk.onmessage = function (e) { var f = cbs[e.data.id]; delete cbs[e.data.id]; if (f) try { f(); } catch (x) {} };
      wk.onerror = function () { wk = null; };
    } catch (e) { wk = null; }
    return function (fn, ms) { if (!wk) return setTimeout(fn, ms); var id = ++n; cbs[id] = fn; wk.postMessage({ id: id, ms: ms }); return id; };
  })();
  var ID = Math.random().toString(36).slice(2);
  var S = { me: null, bell: null, bellV: null, played: {}, queue: [], busyPlay: false, ctx: null, nativeOn: false, talk: null,
    sel: null, replies: {}, card: null, timer: null, booted: false, worker: null, lastInbox: 0, bellKey: null, nativeBuild: 0, btns: [], micOk: false, eng: null, lat: null };

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function T(s, c) { try { return (KT.i18n && KT.i18n.t) ? KT.i18n.t(s, c) : s; } catch (e) { return s; } }   // c = context key ('walkie' -> 'walkie::Play')
  function toast(i, t, m, c) { try { KT.toast && KT.toast(i, T(t), m ? T(m) : '', c); } catch (e) {} }
  function api() { return KT.Api; }
  function errMsg(e) { var m = (e && ((e.data && e.data.message) || e.message)) || ''; return m && !/fetch|network|undefined|null|status \d/i.test(m) ? m : 'That did not work. Please try again.'; }
  function isStaff() { var b = d.body; if (!b) return false; for (var i = 0; i < STAFF_CLASSES.length; i++) if (b.classList.contains(STAFF_CLASSES[i])) return true; return false; }
  function ls(k, v) { try { if (v === undefined) return localStorage.getItem(k); if (v === null) localStorage.removeItem(k); else localStorage.setItem(k, v); } catch (e) { return null; } }
  function native() { try { return w.Capacitor && w.Capacitor.Plugins && w.Capacitor.Plugins.KtWalkie; } catch (e) { return null; } }

  /* ---- one tab plays (the most recently focused), like kt-reminders.js ---- */
  var LKEY = 'kt_walkie_leader', STALE = 5000;
  function leaderRec() { try { return JSON.parse(ls(LKEY) || 'null'); } catch (e) { return null; } }
  function claim() { ls(LKEY, JSON.stringify({ id: ID, at: Date.now() })); }
  function isLeader() { var r = leaderRec(); if (!r || !r.id || Date.now() - (r.at || 0) > STALE) { claim(); return true; } return r.id === ID; }
  w.addEventListener('focus', claim);
  w.addEventListener('pagehide', function () { var r = leaderRec(); if (r && r.id === ID) ls(LKEY, null); });

  /* ---- G.711 mu-law ---- */
  var DEC = new Float32Array(256);
  (function () { for (var i = 0; i < 256; i++) { var u = ~i & 0xff, s = u & 0x80, e = (u >> 4) & 7, m = u & 15; var x = ((m << 3) + 0x84) << e; x -= 0x84; DEC[i] = (s ? -x : x) / 32768; } })();
  function mulaw(f) {
    var x = Math.max(-1, Math.min(1, f)) * 32767 | 0, s = x < 0 ? 0x80 : 0; if (s) x = -x; x = Math.min(x + 0x84, 32635 + 0x84);
    var e = 7; for (var m = 0x4000; (x & m) === 0 && e > 0; m >>= 1) e--;
    return ~(s | (e << 4) | ((x >> (e + 3)) & 15)) & 0xff;
  }
  function b64(u8) { var s = ''; for (var i = 0; i < u8.length; i += 8192) s += String.fromCharCode.apply(null, u8.subarray(i, i + 8192)); return btoa(s); }
  function unb64(s) { var b = atob(s), u = new Uint8Array(b.length); for (var i = 0; i < b.length; i++) u[i] = b.charCodeAt(i); return u; }

  /* ---- audio out ---- */
  function ctx() {
    if (!S.ctx) { var C = w.AudioContext || w.webkitAudioContext; if (!C) return null; S.ctx = new C(); preload(S.ctx); }
    if (S.ctx.state === 'suspended') { try { S.ctx.resume(); } catch (e) {} }
    return S.ctx;
  }
  function unlocked() { return !!(S.ctx && S.ctx.state === 'running'); }
  ['pointerdown', 'keydown', 'touchend'].forEach(function (ev) { d.addEventListener(ev, function () { if (S.me) ctx(); }, { capture: true, passive: true }); });
  /* RADIO SOUNDS (2026-11-27, Anthony: "use a walkie talkie type sound like how zello has it for receiving and sending
     messages"). Our OWN sounds, made here from tones and a little filtered noise - no audio files, nothing copied:
       press     two quick rising blips: you have the channel, talk now;
       release   a roger beep and a short squelch tail: you let go;
       rx        a squelch click and a rising sweep: someone starts talking to you;
       rxEnd     a short beep and a soft squelch: they finished;
       emergency three urgent beeps (the emergency channel; plays even with Walkie sounds off).
     Each is 0.1-0.4 s, quiet (well under speech), and never on top of a voice: it plays before or after it. The SAME
     recipe (segments, the noise generator) is in the Android app, KtWalkie.sound(), so a phone sounds the same.
     Segment = [t]one or [n]oise, start s, length s, from Hz, to Hz, level. */
  /* ZELLO-STYLE BEEPS (2026-11-29, Anthony: "this needs to sound when hitting the mic ... and when you release it beeps
     again ... the other side should beep as well"). Crisp, louder synthesised beeps replace the quiet recorded press /
     roger / end-of-transmission sounds; none of them is one of the six alert tones. The SAME segments are in the
     Android app (KtWalkie.KIT), so a phone sounds the same:
       press    "talk permit": two quick rising blips (1320, 1980 Hz; 0.13 s) the moment the mic is live - talk now
       release  "roger": two falling notes (1760, 1175 Hz; 0.17 s) as you let go
       rxStart  the listener's start chirp: a squelch tick and a 1480 Hz blip (0.10 s) just before the voice
       rxEnd    the listener's end beep: the same roger as the speaker's release
       nudge    the no-answer alert: three rings of a 1300 / 1700 Hz warble (~4.2 s)
     The listener's alert tone (rx, the person's choice) still plays first when a talk comes in. */
  var KIT = {
    press: [['t', 0, 0.04, 1320, 1320, 0.5], ['t', 0.06, 0.07, 1980, 1980, 0.5]],
    release: [['t', 0, 0.06, 1760, 1760, 0.5], ['t', 0.08, 0.09, 1175, 1175, 0.5]],
    rx: [['n', 0, 0.035, 0, 0, 0.05], ['t', 0.035, 0.085, 900, 1500, 0.15]],
    rxStart: [['n', 0, 0.025, 0, 0, 0.25], ['t', 0.03, 0.07, 1480, 1480, 0.45]],
    rxEnd: [['t', 0, 0.06, 1760, 1760, 0.5], ['t', 0.08, 0.09, 1175, 1175, 0.5]],
    nudge: (function () { var r, j, s = []; for (r = 0; r < 3; r++) for (j = 0; j < 18; j++) s.push(['t', r * 1.65 + j * 0.05, 0.05, j % 2 ? 1700 : 1300, j % 2 ? 1700 : 1300, 0.55]); return s; })(),
    emergency: [['t', 0, 0.09, 1500, 1500, 0.22], ['t', 0.16, 0.09, 1500, 1500, 0.22], ['t', 0.32, 0.09, 1900, 1900, 0.22]]
  };
  var PCM = {};
  function soundPcm(name) {
    var segs = KIT[name] || [], len = 0;
    segs.forEach(function (s) { len = Math.max(len, s[1] + s[2]); });
    var n = Math.ceil(len * RATE), out = new Float32Array(n), seed = 12345, lp1 = 0, lp2 = 0, edge = Math.round(0.003 * RATE);
    segs.forEach(function (s) {
      var i0 = Math.round(s[1] * RATE), m = Math.round(s[2] * RATE), ph = 0;
      for (var i = 0; i < m && i0 + i < n; i++) {
        var env = Math.min(1, i / edge, (m - i) / edge), v;
        if (s[0] === 't') { ph += 2 * Math.PI * (s[3] + (s[4] - s[3]) * i / m) / RATE; v = Math.sin(ph); }
        else {   // band-limited hiss (two one-pole low-passes, subtracted), fading out: a radio squelch
          seed = (Math.imul(seed, 1103515245) + 12345) & 0x7fffffff;
          var x = seed / 1073741824 - 1; lp1 += 0.55 * (x - lp1); lp2 += 0.08 * (x - lp2); v = (lp1 - lp2) * 2.2; env *= Math.pow(1 - i / m, 1.6);
        }
        out[i0 + i] += v * env * s[5];
      }
    });
    return out;
  }
  /* ALERT TONES (2026-11-29, Anthony: "add more different tones for the walkie-talkie (distinctive to catch the users
     attention)"). The person picks one in My settings › Notifications › 📻 Walkie-talkie (walkie_prefs.tone); it plays
     when someone starts talking to them. "classic" is the recorded radio beep (BUF.rx); the others are made here from
     sines, sweeps and envelopes - nothing downloaded. The SAME recipe rendered the Android app's res/raw
     walkie_tone_<id>.wav (16 kHz mono), so the app and the portal sound the same. Each is soft-limited and its peak
     set to -1 dBFS, as loud as the recordings. The emergency tone is fixed (KIT.emergency) and never one of these. */
  var TONES = ['classic', 'chirp', 'trill', 'sonar', 'chime', 'pulse'];
  var TONE_LABEL = { classic: 'Classic radio beep', chirp: 'Rising chirp', trill: 'Radio trill', sonar: 'Sonar ping', chime: 'Bright chime', pulse: 'Urgent pulse' };
  function tonePcm(id) {
    var R = RATE, out, i;
    function buf(sec) { return new Float32Array(Math.ceil(sec * R)); }
    /* one note: start s, length s, f0 -> f1 Hz (exponential sweep), level, attack s, decay time constant s (0 = held),
       partials [[multiple, level], ...] (any above 8 kHz left out) */
    function note(o, s, len, f0, f1, amp, att, tau, parts) {
      var i0 = Math.round(s * R), m = Math.round(len * R), ph = [], k, a = Math.max(1, Math.round(att * R)), rel = Math.round(0.006 * R);
      for (k = 0; k < parts.length; k++) ph[k] = 0;
      for (var j = 0; j < m && i0 + j < o.length; j++) {
        var f = f0 * Math.pow(f1 / f0, j / m), env = Math.min(1, j / a, (m - j) / rel), v = 0;
        if (tau) env *= Math.exp(-j / R / tau);
        for (k = 0; k < parts.length; k++) {
          if (f * parts[k][0] >= R / 2) continue;
          ph[k] += 2 * Math.PI * f * parts[k][0] / R; v += Math.sin(ph[k]) * parts[k][1];
        }
        o[i0 + j] += v * amp * env;
      }
    }
    var BRIGHT = [[1, 1], [2, 0.35], [3, 0.2]], SQ = [[1, 1], [3, 0.33], [5, 0.2]], BELL = [[1, 1], [2.76, 0.45], [5.4, 0.2]], PURE = [[1, 1], [2, 0.12]];
    if (id === 'chirp') { out = buf(0.36); for (i = 0; i < 3; i++) note(out, i * 0.115, 0.085, 900, 2200, 1, 0.004, 0, BRIGHT); }   // three quick rising chirps
    else if (id === 'trill') { out = buf(0.5); for (i = 0; i < 10; i++) note(out, i * 0.05, 0.05, i % 2 ? 1950 : 1400, i % 2 ? 1950 : 1400, 1, 0.002, 0, BRIGHT); }   // two-tone radio warble
    else if (id === 'sonar') { out = buf(0.76); note(out, 0, 0.5, 1250, 1180, 1, 0.003, 0.14, PURE); note(out, 0.32, 0.44, 1250, 1180, 0.4, 0.003, 0.12, PURE); }   // a ping and its echo
    else if (id === 'chime') { out = buf(0.7); note(out, 0, 0.45, 1319, 1319, 1, 0.002, 0.16, BELL); note(out, 0.14, 0.56, 1976, 1976, 0.9, 0.002, 0.2, BELL); }   // two bright bell notes
    else if (id === 'pulse') { out = buf(0.42); for (i = 0; i < 4; i++) note(out, i * 0.105, 0.06, 2000, 2000, 1, 0.002, 0, SQ); }   // four hard pulses
    else return null;
    var pk = 0, x;
    for (i = 0; i < out.length; i++) { x = out[i] < 0 ? -out[i] : out[i]; if (x > pk) pk = x; }
    if (!pk) return out;
    var drive = 1.25 / pk, top = Math.tanh(1.25), lvl = 0.891 / top;   // soft limiter (tanh), then the peak to -1 dBFS
    for (i = 0; i < out.length; i++) out[i] = Math.tanh(out[i] * drive) * lvl;
    return out;
  }
  /* SPEAKER + MIC VOLUME (2026-11-29, Anthony: "add volume controls for walkie talk to allow user to control the volume
     including mic volume"). Per person, in My settings › Notifications › 📻 Walkie-talkie (walkie_prefs.speaker_vol
     0-200 %, mic_vol 50-200 %, default 100 each). Speaker: every walkie sound and voice here goes through ONE output -
     a gain and, above 100 %, a soft limiter (the sender's soft() curve, so a boost rounds off instead of clipping). The
     emergency channel never plays quieter than 100 %. Mic: scales the sender's leveller (level()) - its target and its
     most gain - so you are sent louder or quieter; the soft limiter stays last. The Android app gets the same numbers
     (KtWalkie: the push, walkie/device/wake and KtWalkie.play). */
  function pct(k, lo, hi) { var v = S.me && S.me.prefs ? S.me.prefs[k] : null; v = (v === null || v === undefined || v === '') ? 100 : +v; return (isFinite(v) ? Math.max(lo, Math.min(hi, v)) : 100) / 100; }
  function spkVol() { return pct('speaker_vol', 0, 200); }
  function micVol() { return pct('mic_vol', 50, 200); }
  function toneId() { var t = S.me && S.me.prefs && S.me.prefs.tone; return TONES.indexOf(t) > 0 ? t : 'classic'; }
  function edgeOn() { return !KT.edgeGlow || KT.edgeGlow.on(); }
  /* "Rainbow edge: Until read" (kt-edge-glow.js, 2026-11-29): the talk / Alert card then stays too, until it is dealt
     with (Reply, Busy, ✕, the walkie-talkie opened, the edge tapped). */
  function untilRead() { return !!(KT.edgeGlow && KT.edgeGlow.mode && KT.edgeGlow.mode() === 'until'); }
  function seen(why) { if (KT.edgeGlow && KT.edgeGlow.clear) KT.edgeGlow.clear('walkie', why); }
  var OUT = { c: null };
  function out(c, em) {
    if (OUT.c !== c) {
      OUT = { c: c, n: c.createGain(), e: c.createGain(), lim: c.createWaveShaper(), g: {} };
      // the shaper's input is -1..1: a boosted signal goes in at half and the curve doubles it, soft above the knee
      var cv = new Float32Array(2049);
      for (var i = 0; i < cv.length; i++) { var x = (i / 1024 - 1) * 2; cv[i] = soft(Math.max(-2, Math.min(2, x))); }
      OUT.lim.curve = cv; OUT.lim.connect(c.destination);
    }
    var g = spkVol(); route('n', g); route('e', Math.max(1, g));
    return em ? OUT.e : OUT.n;
  }
  function route(k, g) {
    var node = OUT[k], was = OUT.g[k], boost = g > 1;
    if (was === g) return;
    node.gain.value = boost ? g / 2 : g;
    if (was === undefined || (was > 1) !== boost) { try { node.disconnect(); } catch (e) {} node.connect(boost ? OUT.lim : OUT.c.destination); }
    OUT.g[k] = g;
  }
  /* Walkie sounds on? My settings › Notifications › 📻 Walkie-talkie (walkie_prefs.sounds). Emergency always beeps. */
  function soundsOn() { return !(S.me && S.me.prefs && S.me.prefs.sounds === false); }
  /* WALKIE VIBRATION (2026-11-28, Anthony: "walkie-talkie should also vibrate phone"). A tiny tick when you press to
     talk and when you let go (the press registered), a short buzz as a talk comes in, a long triple one for the
     emergency channel (which, like its beep, always comes through). Off with "Walkie vibration" in My settings ›
     Notifications; nothing in Do not disturb. navigator.vibrate: Android Chrome and the app's WebView; iPhone Safari
     has none (skipped). With the app listening natively (screen off / closed) KtWalkie.buzz() does it instead. */
  function vibOn() { return !(S.me && S.me.prefs && S.me.prefs.vibrate === false); }
  /* STRONG (2026-11-28, Anthony: "make the walkie-talkie vibrate strong"): the same patterns as the Android app's
     native listener (3.13.7). The press / release ticks stay tiny. */
  /* 2026-11-29 (Anthony: "vibrate is not working when pressing the mic button and also receiving messages no
     vibrate"). Inside the Android app navigator.vibrate is a TOUCH vibration (Chromium's WebView) - Android drops it
     when the phone's touch / system vibration feedback is off and scales it by that weak setting otherwise - and the
     14 ms tick was too short to feel. So in the app (3.13.10 / vc86+) every walkie vibration goes to the native
     vibrator (KtWalkie.vibrate: a communication-request vibration, like a call); browsers keep navigator.vibrate,
     with a tick long enough to feel. nudge = the no-answer alert. */
  var BUZZ = { press: [40], release: [25, 70, 25], rx: [450, 150, 450, 150, 450], em: [700, 200, 700, 200, 1000],
    nudge: [600, 150, 600, 700, 600, 150, 600, 700, 600, 150, 600] };
  function nativeAt(build, fn) { var n = native(); return n && n[fn] && S.nativeBuild >= build ? n : null; }
  function buzz(kind) {
    try {
      if (kind !== 'em' && (!vibOn() || ((kind === 'rx' || kind === 'nudge') && S.me && S.me.prefs && S.me.prefs.dnd))) return;
      var n = nativeAt(86, 'vibrate');
      if (n) { n.vibrate({ kind: kind }).catch(function () {}); return; }
      if (navigator.vibrate) navigator.vibrate(BUZZ[kind] || 0);
    } catch (e) {}
  }
  /* A beep now (press / release / previews): in the app (vc86+) the phone plays it itself at the speaker volume
     (KtWalkie.cue - the WebView's audio can be held back or routed to the call earpiece while the microphone is
     open); elsewhere Web Audio. */
  function cue(name, force) {
    if (!force && !soundsOn()) return;
    var n = nativeAt(86, 'cue');
    if (n) { n.cue({ kind: name, volume: Math.round(spkVol() * 100) }).catch(function () {}); return; }
    var c = ctx(); if (c) sound(c, name, c.currentTime + 0.01, force);
  }
  /* REAL RADIO SOUNDS (2026-11-27, Anthony chose them; licences allow commercial use, credited in My settings › About,
     KT.walkie.creditsCard). Recorded walkie sounds, trimmed / mono / made quieter (ffmpeg), served from /sounds/:
       press    "Function Beep.wav" by JustinBW (Freesound 70106, CC BY 4.0)
       release  "Walkie Talkie - Roger Beep" by bruce965 (Freesound 321906, CC0)
       rx       "Walkie Talkie Static Beep" by BudgetPixel AI (CC BY 4.0), 0.22-0.47 s of it with short fades
                (2026-11-28, Anthony chose a shorter incoming sound: 0.25 s, was 0.63 s; the voice follows its real length)
       rxEnd    "walkietalkie_eot.wav" by IneQuation (Freesound 27878, CC BY 3.0)
     The synthesised KIT above stays as the stand-in until a file has loaded (and for emergency). The Android app
     plays the same rx / rxEnd recordings (res/raw walkie_incoming / walkie_eot). */
  // 2026-11-29: press / release / rxEnd are the synthesised Zello-style beeps above now; only the incoming recording stays.
  var FILES = { rx: 'walkie_incoming' }, BUF = {}, LOADING = {};
  function preload(c) {
    Object.keys(FILES).forEach(function (n) {
      if (BUF[n] || LOADING[n]) return; LOADING[n] = 1;
      fetch('/sounds/' + FILES[n] + '.mp3?v=1128s').then(function (r) { if (!r.ok) throw r.status; return r.arrayBuffer(); }).then(function (ab) {
        return new Promise(function (res, rej) { c.decodeAudioData(ab, res, rej); });   // callback form: older Safari
      }).then(function (b) { BUF[n] = b; }, function () { LOADING[n] = 0; });
    });
  }
  /** Play one radio sound at `at` (AudioContext time); returns when it ends (= at when it does not play). */
  /* force: play even with Walkie sounds off (the settings' ▶ previews); tone: this alert tone instead of the saved one. */
  function sound(c, name, at, force, tone) {
    if (!c || (!force && name !== 'emergency' && !soundsOn())) return at;
    var o = out(c, name === 'emergency');
    if (name === 'rx') { tone = TONES.indexOf(tone) >= 0 ? tone : toneId(); if (tone !== 'classic') name = 'tone:' + tone; }   // the person's alert tone
    if (BUF[name]) { var fs = c.createBufferSource(); fs.buffer = BUF[name]; fs.connect(o); fs.start(at); return at + BUF[name].duration; }
    if (FILES[name]) preload(c);
    var pcm = PCM[name] || (PCM[name] = (name.indexOf('tone:') === 0 && tonePcm(name.slice(5))) || soundPcm(name));
    if (!pcm.length) return at;
    var buf = c.createBuffer(1, pcm.length, RATE); buf.getChannelData(0).set(pcm);
    var src = c.createBufferSource(); src.buffer = buf; src.connect(o); src.start(at);
    return at + buf.duration;
  }
  /* Before a voice: the person's alert tone, then the start chirp (2026-11-29). Returns when they end. */
  function chirp(c, at, emergency) {
    if (emergency) return sound(c, 'emergency', at);
    var t1 = sound(c, 'rx', at);
    return sound(c, 'rxStart', t1 > at ? t1 + 0.04 : at);
  }
  function schedule(c, u8, at, em) {
    var buf = c.createBuffer(1, u8.length, RATE), ch = buf.getChannelData(0);
    for (var i = 0; i < u8.length; i++) ch[i] = DEC[u8[i]];
    var src = c.createBufferSource(); src.buffer = buf; src.connect(out(c, !!em)); src.start(at);
    return at + buf.duration;
  }

  /* ---- listening ---- */
  function poll() {
    if (!S.me || !S.bell || d.visibilityState === 'hidden' && !isLeader()) return Promise.resolve();
    return fetch(S.bell + '?r=' + Date.now() + Math.random().toString(36).slice(2, 6), { cache: 'no-store', credentials: 'omit' }).then(function (r) { return r.ok ? r.text() : ''; }).then(function (v) {
      v = (v || '').trim();
      if (!v) return;
      if (S.bellV === null) { S.bellV = v; return; }
      if (v === S.bellV) return;
      S.bellV = v;
      return openBell(v).then(function (t) {
        if (t) { enqueue(t); later(inbox, 1500); }   // the talk is already playing; the badge / replies can wait
        else inbox();
      });
    }).catch(function () {});
  }
  /* The doorbell loop: the leader every 0.5 s (also while hidden: it is the tab that plays), other open tabs every
     1.5 s (they only show the card), hidden followers not at all. Each read starts when the last one is done. */
  function pollLoop() { poll().then(next1, next1); function next1() { later(pollLoop, isLeader() ? POLL_MS : POLL_SLOW_MS); } }
  /* "<ms>.<base64 iv|ciphertext|tag>" -> the live talk (walkie/inbox's row), or null (an old-style ring, a ring for
     something else, a stale one, no key) - then walkie/inbox is asked as before. */
  function openBell(v) {
    var i = v.indexOf('.');
    if (i < 0 || !S.me || !S.me.bell_key || !(w.crypto && w.crypto.subtle)) return Promise.resolve(null);
    var kp = S.bellKey || (S.bellKey = w.crypto.subtle.importKey('raw', unb64(S.me.bell_key), 'AES-GCM', false, ['decrypt']));
    return kp.then(function (k) {
      var u = unb64(v.slice(i + 1));
      return w.crypto.subtle.decrypt({ name: 'AES-GCM', iv: u.subarray(0, 12) }, k, u.subarray(12));
    }).then(function (b) {
      var o = JSON.parse(new TextDecoder().decode(b));
      if (o && o.nudge && o.nudge.id) { nudgeIn(o.nudge); return null; }   // the no-answer alert (2026-11-29); inbox follows for any reply
      if (!o || !o.live || !o.live.id || !o.live.key) return null;
      if (o.ts && Math.abs(Date.now() - o.ts) > 120000) return null;   // old (or a skewed clock): walkie/inbox decides
      return o.live;
    }).catch(function () { S.bellKey = null; return null; });
  }
  function enqueue(t) {
    if (!t || S.played[t.id]) return;
    S.played[t.id] = 1;
    api().post('/walkie/tx/' + t.id + '/heard', { got: true }, { quiet: true }).catch(function () {});   // received (2026-12-04)
    nativePlay(t);
    webNote(t);
    S.queue.push(t); next();
  }

  /* INCOMING-TALK ALERTS (2026-11-28, Anthony: "an alert sent to the phone to ensure user hears it - walkie talkie beep
     beep sound"). The Android app (vc81) posts its own notification with the beep-beep (KtWalkie.showNote). In a browser,
     a talk that arrives while this tab is in the background also shows a browser notification - only where the person
     allowed them (alertsRow asks). The page plays its own radio sound when it can (audio unlocked, sounds on), so the
     notification is silent then; otherwise the browser's own notification sound plays. Clicking it opens this talk. */
  function webNote(t) {
    try {
      if (S.nativeOn || !d.hidden || !('Notification' in w) || Notification.permission !== 'granted' || !navigator.serviceWorker) return;
      var from = t.from || T('A colleague');
      var title = t.nudge ? '🔔 ' + T('{name} is trying to reach you on the walkie-talkie').replace('{name}', from)
        : t.emergency ? '🚨 ' + T('{name} · emergency channel').replace('{name}', from) : '📻 ' + T('{name} is talking').replace('{name}', from);
      var url = '/dashboard.html#walkie' + (t.channel ? '?ch=' + encodeURIComponent(t.channel) : '');
      navigator.serviceWorker.ready.then(function (reg) {
        return reg.showNotification(title, { body: (t.label || T('Walkie-talkie')) + ' · ' + T('click to reply'), tag: t.nudge ? 'kt-walkie-nudge' : 'kt-walkie', renotify: true,
          icon: '/icon-192.png', badge: '/icon-192.png', silent: !!(unlocked() && (soundsOn() || t.emergency)), requireInteraction: !!t.nudge,
          vibrate: t.nudge && vibOn() ? BUZZ.nudge : undefined, data: { url: url } });
      }).catch(function () {});
    } catch (e) {}
  }
  /* ONE "can a talk alert me here?" row (My settings > Walkie-talkie, and once on the Walkie-talkie screen while alerts
     are off). Android app: notifications on/off for KiddieTrac (askAlerts: the system prompt once, then the app's
     notification settings) and, in builds that may use it (sideload APK; the Google Play build cannot), the full-screen
     lock-screen alert. Browser: the notification permission. Resolves to an element, or null when there is nothing to
     say (no support). onlyIfOff: null when alerts are already on. */
  function alertsRow(onlyIfOff) {
    var n = native();
    function row(ok, html, btnLabel, act) {
      var el = d.createElement('div'); el.className = 'wt-note wt-alerts' + (ok ? ' ok' : ''); el.setAttribute('data-wt-alertrow', '1');
      el.innerHTML = html + (btnLabel ? ' <button type="button" class="btn" data-wt-allow style="height:28px;font-size:12.5px;margin-left:6px;">' + esc(btnLabel) + '</button>' : '');
      var b = el.querySelector('[data-wt-allow]');
      if (b) b.addEventListener('click', function () {
        b.disabled = true;
        Promise.resolve(act()).then(function () {
          function again() { if (d.hidden) return; d.removeEventListener('visibilitychange', again); alertsRow(false).then(function (x) { if (x && el.parentNode) el.parentNode.replaceChild(x, el); else if (el.parentNode) el.remove(); }); }
          d.addEventListener('visibilitychange', again); setTimeout(again, 2500);
        }, function () { b.disabled = false; });
      });
      return el;
    }
    if (S.nativeOn && n && n.alerts) {
      return n.alerts().then(function (a) {
        var on = !!(a && a.notifications && a.channel);
        if (!on) return row(false, '🔕 ' + esc(T('Notifications are off for KiddieTrac on this phone, so a talk can come in without an alert while the app is closed.')), T('Allow notifications'), function () { return n.askAlerts(); });
        if (a.fullScreenPossible && !a.fullScreen) return onlyIfOff ? null : row(true, '✅ ' + esc(T('This phone beeps twice and shows who is talking, even when the app is closed.')) + ' ' + esc(T('It can also open full screen over the lock screen.')), T('Allow full screen'), function () { return n.openSettings({ what: 'fullscreen' }); });
        return onlyIfOff ? null : row(true, '✅ ' + esc(T('This phone beeps twice and shows who is talking, even when the app is closed.')));
      }).catch(function () { return null; });
    }
    if (!('Notification' in w) || !navigator.serviceWorker) return Promise.resolve(null);
    var p = Notification.permission;
    if (p === 'granted') return Promise.resolve(onlyIfOff ? null : row(true, '✅ ' + esc(T('Browser alerts are on: you get a notification when someone talks to you while this tab is in the background.'))));
    if (p === 'denied') return Promise.resolve(row(false, '🔕 ' + esc(T('Browser alerts are blocked for this site. To get them, allow notifications in the browser\'s site settings.'))));
    return Promise.resolve(row(false, '🔔 ' + esc(T('Get a notification when someone talks to you while this tab is in the background?')), T('Allow browser alerts'), function () { return Notification.requestPermission(); }));
  }
  /* The Walkie-talkie screen asks ONCE (per browser / phone) while alerts are off: "Not now" or asking ends it. */
  var ASKED = 'kt-wt-alerts-asked';
  function askedAlerts() { try { return w.localStorage.getItem(ASKED) === '1'; } catch (e) { return false; } }
  function markAsked() { try { w.localStorage.setItem(ASKED, '1'); } catch (e) {} }
  function screenAlerts(slot) {
    if (!slot || askedAlerts()) return;
    alertsRow(true).then(function (el) {
      if (!el || !slot.isConnected) return;
      var b = el.querySelector('[data-wt-allow]');
      if (b) b.addEventListener('click', markAsked);
      var x = d.createElement('button'); x.type = 'button'; x.className = 'btn'; x.textContent = T('Not now');
      x.style.cssText = 'height:28px;font-size:12.5px;margin-left:6px;';
      x.addEventListener('click', function () { markAsked(); el.remove(); });
      el.appendChild(x);
      slot.appendChild(el);
    });
  }
  /* Inside the Android app (3.13.5 / vc81+) the native listener plays it straight away from the ring, without waiting
     for Google's push (which still comes, and is skipped as already played). Older apps: the push plays it. */
  function nativePlay(t) {
    var n = native();
    if (!S.nativeOn || S.nativeBuild < 81 || !n || !n.play) return;
    try { n.play({ talk: JSON.stringify(t), sounds: soundsOn(), vibrate: vibOn(), volume: Math.round(spkVol() * 100), tone: toneId(), edge: edgeOn() }).catch(function () {}); } catch (e) {}
  }
  function inbox() {
    S.lastInbox = Date.now();
    api().get('/walkie/inbox').then(function (r) {
      (r.live || []).forEach(function (t) { if (!S.played[t.id]) { S.played[t.id] = 1; nativePlay(t); S.queue.push(t); } });
      (r.replies || []).forEach(function (x) { var k = x.tx + ':' + x.from; if (!S.replies[k]) { S.replies[k] = 1; toast('📻', x.from + ' can\'t talk right now', 'Walkie-talkie reply', '#B45309'); } });
      (r.nudges || []).forEach(nudgeIn);
      emit('kt:walkie-inbox', { unplayed: +r.unplayed || 0, latest: r.latest || null });
      next();
    }).catch(function () {});
  }
  /* THE NO-ANSWER ALERT, ARRIVING (2026-11-29, Anthony: "need to add alert option to alert other side if they are not
     answering the walkie-talkie"). From the doorbell (at once) or walkie/inbox (nudges, last 30 s); once each. A loud
     ring (three rings, ~4 s) and a strong vibration - in the Android app the phone does both itself (KtWalkie.nudge,
     which also posts the notification when the app is not on screen) - the rainbow edge, a browser notification when
     this tab is in the background, and the card: "<name> is trying to reach you" with the hold-to-talk mic straight
     back to them and Busy. Not the emergency alert: its own sound, the walkie (rainbow) edge, never red / white. */
  var NUDGED = {};
  function nudgeIn(n) {
    if (!n || !n.id || NUDGED[n.id] || !S.me) return;
    NUDGED[n.id] = 1;
    if (n.ts && Math.abs(Date.now() / 1000 - n.ts) > 90) return;
    if (S.me.prefs && S.me.prefs.dnd) return;
    if (d.visibilityState === 'hidden' && !isLeader()) return;   // one tab rings
    var nat = S.nativeOn ? nativeAt(86, 'nudge') : null;
    if (nat) nat.nudge({ nudge: JSON.stringify(n), sounds: soundsOn(), vibrate: vibOn(), volume: Math.round(spkVol() * 100) }).catch(function () {});
    else {
      buzz('nudge');
      var c = ctx(); if (c && unlocked()) sound(c, 'nudge', c.currentTime + 0.02);
      webNote({ id: 'n' + n.id, from: n.from, label: n.label, channel: n.channel, nudge: true });
    }
    if (KT.edgeGlow) KT.edgeGlow({ kind: 'walkie' });   // until read (or 10 s; kt-edge-glow.js)
    showNudge(n);
  }
  function showNudge(n) {
    var t = { id: 'n' + n.id, from: n.from, label: n.label || 'Direct', channel: n.channel, back: n.channel, nudge: n.id };
    var c = showCard(t, false); if (!c || !S.card || S.card.t !== t) return;
    var st = c.querySelector('[data-wt-state]'); if (st) st.textContent = T('is trying to reach you on the walkie-talkie');
    var rm = c.querySelector('[data-wt-rmic]'); if (rm) rm.classList.remove('busy');
    var dot = c.querySelector('.wt-livedot'); if (dot) dot.style.background = '#F59E0B';
    c.addEventListener('click', function (e) {
      var b = e.target.closest('[data-wt]'); if (!b) return;
      var a = b.getAttribute('data-wt');
      if (a === 'busy') { seen(); api().post('/walkie/nudge/' + n.id + '/busy', {}, { quiet: true }).catch(function () {}); toast('📻', 'Told ' + n.from + ' you can\'t talk', '', '#475569'); hideCard(); }
      if (a === 'reply') { seen('read'); hideCard(); talkTo(n.channel); }
    });
    var card = S.card; if (!untilRead()) card.hideT = setTimeout(function () { if (S.card === card && !card.touched && !card.talking) hideCard(); }, 30000);
  }
  /* Open the walkie-talkie on this person / channel (already on the screen: just pick it). */
  function talkTo(key) { if (onWalkieScreen() && S.redraw) S.redraw(key); else location.hash = '#walkie?ch=' + encodeURIComponent(key); }
  /* SENDING IT: the 🔔 Alert button (the screen, the reply card). The server says who it reached; one per 15 s. */
  function sendNudge(key, btn) {
    if (!key || (btn && btn.disabled)) return;
    if (btn) btn.disabled = true;
    api().post('/walkie/nudge', { channel: key }, { quiet: true }).then(function (r) {
      var nobody = !(+r.people), np = +r.no_phone_count || 0;
      if (nobody) toast('🔕', 'Nobody to alert', +r.dnd ? 'They have Do not disturb on.' : 'Nobody else is on this channel.', '#B45309');
      else if (np && +r.people === 1) toast('🔔', 'Alert sent', (r.no_phone && r.no_phone[0] ? r.no_phone[0] : T('They')) + ' ' + T('has no phone with KiddieTrac, so it only rings in an open KiddieTrac tab.'), '#B45309');
      else if (np) toast('🔔', 'Alert sent to ' + r.people + ' people', np + ' ' + T('of them have no phone with KiddieTrac (an open KiddieTrac tab still rings).'), '#0E7490');
      else toast('🔔', 'Alert sent', +r.people > 1 ? r.people + ' ' + T('people') : '', '#0E7490');
      cooldown(btn, 15);
    }, function (e) {
      if (e && e.status === 429) { toast('⏳', 'Alert already sent', errMsg(e), '#B45309'); cooldown(btn, +(e.data && e.data.wait) || 5); return; }
      if (btn) btn.disabled = false;
      toast('⚠️', 'Could not send the alert', errMsg(e), '#DC2626');
    });
  }
  function cooldown(btn, s) {
    if (!btn) return;
    var label = btn.getAttribute('data-label') || btn.innerHTML; btn.setAttribute('data-label', label);
    btn.disabled = true;
    (function tick() { if (!btn.isConnected) return; if (s <= 0) { btn.disabled = false; btn.innerHTML = label; return; } btn.textContent = '🔔 ' + s + 's'; s--; setTimeout(tick, 1000); })();
  }
  function next() {
    if (S.busyPlay || !S.queue.length) return;
    var t = S.queue.shift();
    S.busyPlay = true;
    play(t).then(function () { S.busyPlay = false; next(); }, function () { S.busyPlay = false; next(); });
  }

  /* THE REPLY CARD (2026-11-28, Anthony: "if a message comes through pop up the mic button to talk"). Someone talks to
     you anywhere in the portal or the app (walkie on, not Do not disturb): ONE card on top (just under the urgent and
     idle-warning layers) with who is talking + a live dot, a BIG hold-to-talk mic that answers straight back to them
     (their direct line for a direct talk, the channel for a channel talk; it becomes the last chat), ▶ Replay once they
     finish, and ✕. A new talk updates the same card (never a stack). It goes ~20s after the talk ends unless touched.
     Not on the Walkie-talkie screen (it has its own mic) and not for the emergency channel (its own alert stays). */
  var MIC = '<svg class="wt-mic" viewBox="0 0 24 24" width="1em" height="1em" fill="none" stroke="#fff" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><rect x="8.6" y="2.2" width="6.8" height="12.2" rx="3.4" fill="#fff" stroke="none"/><path d="M5 11a7 7 0 0 0 14 0M12 18.2v3.3M8.4 21.5h7.2"/></svg>';
  /* ONE HOLD-TO-TALK HANDLER for every talk button (the screen, the top-bar popover / phone sheet, the reply card).
     Press: pointerdown (finger, mouse, pen) or Space/Enter held on it. Let go: pointerup / pointercancel / touchend /
     touchcancel ANYWHERE on the page (the button may be re-drawn, disabled or under the finger no more), the finger
     sliding well off the button (> 48px), the window losing focus, the app/tab going to the background, the button
     leaving the page. Long-press callout, text selection and the context menu are blocked on it. getKey() says who to
     talk to; ui.state() as talkStart. Returns { release }. */
  function bindPtt(btn, getKey, ui) {
    if (!btn || btn._ptt) return btn && btn._ptt;
    var held = null, wd = null, box = null;
    btn.style.touchAction = 'none'; btn.style.webkitUserSelect = 'none'; btn.style.userSelect = 'none'; btn.style.webkitTouchCallout = 'none';
    btn.setAttribute('draggable', 'false');
    function on(t, f, o) { w.addEventListener(t, f, o); }
    function off(t, f, o) { w.removeEventListener(t, f, o); }
    function arm() {
      on('pointerup', onUp, true); on('pointercancel', onUp, true); on('pointermove', onMove, true);
      on('touchend', onTouch, true); on('touchcancel', onTouch, true); on('blur', release); on('pagehide', release);
      d.addEventListener('visibilitychange', onVis);
      wd = setInterval(function () { if (held === null) return; if (!btn.isConnected || (S.talk === null && !btn.classList.contains('on') && Date.now() - held.t > 1500)) release(btn.isConnected ? 'idle' : 'button-gone'); }, 700);
    }
    function disarm() {
      off('pointerup', onUp, true); off('pointercancel', onUp, true); off('pointermove', onMove, true);
      off('touchend', onTouch, true); off('touchcancel', onTouch, true); off('blur', release); off('pagehide', release);
      d.removeEventListener('visibilitychange', onVis); clearInterval(wd);
    }
    function press(pid, e) {
      if (held !== null || btn.disabled) return;
      var k = getKey(); if (!k) return;
      if (e && e.preventDefault) e.preventDefault();
      held = { id: pid, t: Date.now() }; box = btn.getBoundingClientRect();
      // recording first (2026-11-29, "it needs to record right away"): talkStart takes the warm microphone at once
      S.pressAt = e && e.timeStamp ? e.timeStamp : performance.now();
      talkStart(k, ui); arm(); buzz('press');
    }
    /* WHY IT LET GO (2026-11-30, Anthony: "i am trying to hold the mic down for a longer message and it stops mid way").
       Each way the button lets go names itself; the name rides on the talk's end (?why=...&held=ms, in the access log
       only: no person, no audio), so a talk that stops early says what stopped it. */
    function release(x) {
      if (held === null) return;
      S.endWhy = typeof x === 'string' ? x : (x && x.type) || 'call';
      held = null; disarm(); buzz('release'); talkEnd();
    }
    function tag(e) { var t = e && e.target; return t && t.nodeType === 1 ? (t === btn ? 'btn' : btn.contains(t) ? 'inbtn' : (t.id || t.nodeName || '').toString().toLowerCase().slice(0, 20)) : 'win'; }
    function onUp(e) { if (held !== null && (held.id === 'key' || e.pointerId === held.id || e.type === 'pointercancel')) release(e.type + '-' + tag(e)); }
    function onTouch(e) { if (held !== null && held.id !== 'key' && (!e.touches || !e.touches.length)) release(e.type); }
    function onVis() { if (d.hidden) release('hidden'); }
    function onMove(e) {
      if (held === null || e.pointerId !== held.id || !box) return;
      var m = 48; if (e.clientX < box.left - m || e.clientX > box.right + m || e.clientY < box.top - m || e.clientY > box.bottom + m) release('moved-off');
    }
    btn.addEventListener('pointerdown', function (e) { if (e.button && e.button !== 0) return; try { btn.setPointerCapture(e.pointerId); } catch (x) {} press(e.pointerId, e); });
    btn.addEventListener('lostpointercapture', function () { if (held !== null && !btn.isConnected) release('button-gone'); });
    btn.addEventListener('touchstart', function (e) { if (e.cancelable) e.preventDefault(); }, { passive: false });   // no long-press callout, no emulated mouse
    btn.addEventListener('contextmenu', function (e) { e.preventDefault(); });
    btn.addEventListener('click', function (e) { e.preventDefault(); });
    btn.addEventListener('keydown', function (e) { if ((e.key === ' ' || e.key === 'Enter') && !e.repeat) press('key', e); else if (e.key === ' ' || e.key === 'Enter') e.preventDefault(); });
    btn.addEventListener('keyup', function (e) { if ((e.key === ' ' || e.key === 'Enter') && held && held.id === 'key') { e.preventDefault(); release('key-up'); } });
    S.btns.push(btn); warm();
    btn._ptt = { release: release, held: function () { return held !== null; } };
    return btn._ptt;
  }
  function onWalkieScreen() { return /^#walkie\b/.test(location.hash || ''); }
  function showCard(t, needTap) {
    if (S.card && S.card.talking) return S.card.el;   // replying right now: leave that card (and the held mic) alone
    hideCard();
    var reply = !t.emergency && !onWalkieScreen() && !!(t.back || t.channel);
    var c = d.createElement('div'); c.id = 'kt-wt-card'; c.setAttribute('role', 'alert'); c.setAttribute('data-kt-iconized', '1');
    c.className = (t.emergency ? 'em' : '') + (reply ? ' wt-rc' : '');
    var who = '<div class="wt-who"><i class="wt-livedot" aria-hidden="true"></i><span><b data-no-i18n>' + esc(t.from) + '</b> <span data-wt-state>' + esc(T('is talking')) + '</span></span></div>';
    if (!reply) {
      c.innerHTML = '<div class="wt-ch">' + (t.emergency ? '🚨 ' : WT_MARK) + esc(T(t.label)) + '</div>' + who
        + '<div class="wt-act">' + (needTap ? '<button type="button" class="btn btn-primary" data-wt="listen">▶ ' + esc(T('Listen')) + '</button>' : '')
        + '<button type="button" class="btn" data-wt="busy">' + esc(T('Busy, can\'t talk')) + '</button>'
        + '<button type="button" class="btn" data-wt="reply">🎙 ' + esc(T('Reply')) + '</button></div>';
    } else {
      c.innerHTML = '<div class="wt-ch"><span>' + WT_MARK + esc(T(t.label)) + '</span><button type="button" class="wt-rx" data-wt="x" aria-label="' + esc(T('Close')) + '" data-kttip="' + esc(T('Close')) + '">✕</button></div>'
        + '<div class="wt-rbody"><button type="button" class="wt-rmic kt-ptt-o busy" data-wt-rmic aria-label="' + esc(T('Hold to reply')) + '">' + MIC + '</button><div class="wt-rside">' + who
        + '<div class="wt-rst" aria-live="polite">' + esc(T('Hold the mic to reply')) + '</div>'
        + '<div class="wt-act">' + (needTap ? '<button type="button" class="btn btn-primary" data-wt="listen">▶ ' + esc(T('Listen')) + '</button>' : '')
        + '<button type="button" class="btn" data-wt="replay" hidden>▶ ' + esc(T('Replay')) + '</button>'
        + '<button type="button" class="btn" data-wt="busy">' + esc(T('Busy, can\'t talk')) + '</button>'
        + '<button type="button" class="btn" data-wt="nudge" data-kt-iconized="1" data-kttip="' + esc(T('Not answering? Ring their phone')) + '">🔔 ' + esc(T('Alert')) + '</button></div></div></div>';
    }
    d.body.appendChild(c);
    var card = S.card = { el: c, t: t, reply: reply, talking: false, touched: false, hideT: null };
    if (reply) wireReply(card);
    emit('kt:walkie-live', { on: true, from: t.from, label: t.label, channel: t.channel, emergency: !!t.emergency });
    return c;
  }
  function wireReply(card) {
    var c = card.el, t = card.t, mic = c.querySelector('[data-wt-rmic]'), st = c.querySelector('.wt-rst'), key = t.back || t.channel;
    function touch() { card.touched = true; clearTimeout(card.hideT); }
    c.addEventListener('pointerdown', touch, true);
    c.addEventListener('keydown', touch, true);
    var ui = { stEl: function () { return st; }, btnEl: function () { return mic; }, state: function (s, x) {
      card.talking = s === 'live' || s === 'opening';
      mic.classList.toggle('on', card.talking);
      if (s === 'opening') st.textContent = T('Starting…');
      else if (s === 'live') st.textContent = T('Talking…') + (x && x.recipients !== undefined ? ' · ' + x.recipients + ' ' + T('hearing') : '');
      else st.textContent = x && x.duration_ms ? T('Sent') + ' · ' + (Math.round(x.duration_ms / 100) / 10) + 's' : T('Hold the mic to reply');
      if (!card.talking && !S.card) c.remove();   // dismissed while talking: let go, then go
    } };
    bindPtt(mic, function () { remember(key); return key; }, ui);
    c.addEventListener('click', function (e) {
      var b = e.target.closest('[data-wt]'); if (!b) return;
      var a = b.getAttribute('data-wt');
      if (a === 'x') { if (card.talking) { S.endWhy = 'card-x'; talkEnd(); } seen(); hideCard(); }
      if (a === 'replay') { b.disabled = true; playClip(t.id).then(function (secs) { setTimeout(function () { b.disabled = false; }, Math.round((+secs || 0) * 1000)); }); }
      if (a === 'nudge') { touch(); sendNudge(key, b); }
    });
  }
  /* They finished: the reply card stays (live dot off, ▶ Replay), and goes ~20s later unless touched. */
  function endCard(t) {
    var card = S.card; if (!card || card.t !== t) return false;
    if (!card.reply) return false;
    var c = card.el; c.classList.add('ended');
    var rm = c.querySelector('[data-wt-rmic]'); if (rm) rm.classList.remove('busy');
    var s = c.querySelector('[data-wt-state]'); if (s) s.textContent = T('talked to you') + (t.label && t.label !== 'Direct' ? ' · ' + T(t.label) : '');
    var rp = c.querySelector('[data-wt="replay"]'); if (rp && !t.nudge) rp.hidden = false;
    var ls1 = c.querySelector('[data-wt="listen"]'); if (ls1) ls1.remove();
    emit('kt:walkie-live', { on: false });
    clearTimeout(card.hideT);
    if (!card.touched && !untilRead()) card.hideT = setTimeout(function () { if (S.card === card && !card.touched && !card.talking) hideCard(); }, 20000);
    return true;
  }
  function hideCard() {
    var had = !!S.card, card = S.card;
    if (card) { clearTimeout(card.hideT); if (!card.talking && card.el) card.el.remove(); }
    S.card = null; if (had) emit('kt:walkie-live', { on: false });
  }
  /* LOCKED OR SIGNED OUT: LET GO (2026-11-30, Anthony: "i was timedout/signed out but the walkie-talkie still showed
     up"). session-timeout.js signals kt:session-lock; the mic is released (a held talk ends, why=locked) and the
     incoming-talk card goes. Talks still arrive and play while the phone is only locked, like a radio. */
  w.addEventListener('kt:session-lock', function (e) {
    if (((e && e.detail) || {}).state === 'unlocked') return;
    S.btns.forEach(function (b) { try { if (b._ptt && b._ptt.held()) b._ptt.release('locked'); } catch (x) {} });
    if (S.card) { S.card.talking = false; if (S.card.el) S.card.el.remove(); hideCard(); }
    var m = d.getElementById('kt-wt-meter'); if (m) m.hidden = true;
  });
  /* Hooks for the top-bar 📻 quick popover (kt-walkie-quick.js, 2026-11-28): window events, never a fetch of their own.
     kt:walkie-me (the /walkie/me answer), kt:walkie-inbox {unplayed, latest}, kt:walkie-live {on, from, label}. */
  function emit(name, detail) { try { w.dispatchEvent(new CustomEvent(name, { detail: detail })); } catch (e) {} }
  function remember(k) {
    if (!k || (S.me && S.me.last === k)) return;
    if (S.me) S.me.last = k;
    emit('kt:walkie-last', { key: k });
    api().request('/walkie/prefs', { method: 'PUT', body: { last: k }, quiet: true }).catch(function () {});
  }

  function play(t) {
    return new Promise(function (resolve) {
      var c = ctx();
      var playHere = !S.nativeOn && isLeader() && !!c && !!(w.crypto && w.crypto.subtle);
      var card = showCard(t, playHere && !unlocked());
      // Until read (default): stays after the talk ends, until Reply / Busy / ✕ / the walkie-talkie / a tap on the edge.
      // 10 seconds: goes by itself. (kt-edge-glow.js; the talk has no 60 s limit since 2026-11-29.)
      var glow = KT.edgeGlow ? KT.edgeGlow({ kind: t.emergency ? 'emergency' : 'walkie' }) : null;
      if (!S.nativeOn) buzz(t.emergency ? 'em' : 'rx');   // the app's own listener buzzes when it is the one playing
      var stop = false, done = false, key = null, heard = false;
      function finish() { if (done) return; done = true; if (glow) glow.stop(3000); setTimeout(function () { if (S.card && S.card.t === t && (stop || !endCard(t))) hideCard(); if (S.view && d.querySelector('[data-wt-hist]')) S.view.history(); resolve(); }, 900); }
      function markHeard(busy) { if (heard && !busy) return; heard = true; api().post('/walkie/tx/' + t.id + '/heard', { busy: !!busy }, { quiet: true }).catch(function () {}); }
      card.addEventListener('click', function (e) {
        var b = e.target.closest('[data-wt]'); if (!b) return;
        var a = b.getAttribute('data-wt');
        if (a === 'listen') { ctx(); b.remove(); }
        if (a === 'busy') { stop = true; seen(); markHeard(true); toast('📻', 'Told ' + t.from + ' you can\'t talk', '', '#475569'); hideCard(); finish(); }
        if (a === 'reply') { stop = true; seen('read'); hideCard(); finish(); talkTo(t.channel); }
      });
      if (!playHere) {   // the Android app's own listener plays it; this page only shows who is talking
        var waitT = setTimeout(finish, 15000);
        var iv = setInterval(function () { if (stop) { clearInterval(iv); clearTimeout(waitT); } }, 500);
        if (S.nativeOn) setTimeout(function () { clearInterval(iv); finish(); }, 6000);
        return;
      }
      var chirpEnd = null;
      w.crypto.subtle.importKey('raw', unb64(t.key), 'AES-GCM', false, ['decrypt']).then(function (k) {
        key = k;
        // The incoming sound NOW, while the first piece is still on its way (it used to wait for it: +0.6 s).
        if (unlocked()) { var c1 = ctx(); chirpEnd = chirp(c1, c1.currentTime + 0.02, t.emergency); }
        loop(0, 0, null, Date.now());
      }, finish);
      function loop(seq, misses, at, since) {
        if (stop) return finish();
        fetch(t.live + seq + '.bin?r=' + Date.now(), { cache: 'no-store', credentials: 'omit' }).then(function (r) {
          if (!r.ok) throw 404;
          return r.arrayBuffer();
        }).then(function (ab) {
          var u = new Uint8Array(ab);
          return w.crypto.subtle.decrypt({ name: 'AES-GCM', iv: u.subarray(0, 12) }, key, u.subarray(12)).then(function (pcm) {
            var c2 = ctx();
            if (!unlocked()) { loop(seq + 1, 0, at, Date.now()); return; }    // locked tab: catch up silently until "Listen" is tapped
            var now = c2.currentTime;
            if (at === null) at = Math.max(now + LEAD, (chirpEnd !== null ? chirpEnd : chirp(c2, now + 0.02, t.emergency)) + 0.06);   // the incoming sound, then the voice
            else if (at < now + 0.05) at = now + 0.12;
            at = schedule(c2, new Uint8Array(pcm), at, t.emergency);
            markHeard(false);
            loop(seq + 1, 0, at, Date.now());
          });
        }).catch(function () {
          if (Date.now() - since > 12000) return finish();
          if (misses % 4 === 3) {
            fetch(t.live + 'end.txt?r=' + Date.now(), { cache: 'no-store', credentials: 'omit' }).then(function (r) { return r.ok ? r.text() : ''; }).then(function (v) {
              var n = parseInt(v, 10);
              if (!isNaN(n) && seq >= n) {
                var c3 = S.ctx, end = c3 && at ? sound(c3, 'rxEnd', Math.max(at, c3.currentTime) + 0.03) : 0;   // they finished
                var left = c3 && end ? Math.max(0, (end - c3.currentTime) * 1000) : 0; setTimeout(finish, left);
              }
              else later(function () { loop(seq, misses + 1, at, since); }, 100);
            }).catch(function () { later(function () { loop(seq, misses + 1, at, since); }, 150); });
          } else later(function () { loop(seq, misses + 1, at, since); }, 100);
        });
      }
    });
  }

  /* ---- talking ---- */
  /* A QUICK, NEVER-STUCK TALK BUTTON (2026-11-28, Anthony: "the walkie talkie is not quick on the mobile app, the mic
     button tends to stick"). Causes found: (1) every press asked for the microphone again (getUserMedia: the Android
     WebView goes through its permission bridge each time, ~0.3-1s) and the button only went "live" after the server
     answered too; (2) the release was heard only by the button itself - a re-drawn or disabled button, a finger lifted
     off it, a long-press callout or the app going to the background lost the "up" and the talk ran on, and a talk whose
     microphone or server answer never came left S.talk set, so every later press was ignored.
     Now: the microphone stays open ("warm") while a talk button is on screen and for 30s after the last talk, recording
     starts the moment it is pressed (the press sound and the red button with it) while the server start runs alongside
     (pieces wait for it), the release is caught anywhere on the page (bindPtt), and a watchdog lets go of anything that
     did not finish (no microphone after 6s, no server answer 8s after letting go, the button gone). */
  /* THE PHONE'S CALL PROCESSING SWALLOWED THE FIRST WORDS (2026-11-30, Anthony: "voice is still not coming through -
     the first few seconds nothing"). The stored talks from both Android phones showed one pattern: the talk-permit beep
     leaking into the microphone about 0.35 s in, then 0.5-1.2 s of EXACT digital silence (every sample zero, which a real
     microphone in a room never gives) while the person was already speaking, then the voice. Asking for echo cancelling
     puts Android's microphone on its phone-call path (voice communication), whose echo suppressor and noise gate muted
     the microphone after hearing the beep and opened again only after the first words. Talks with no beep had room sound
     from the start and no gap. A walkie-talkie is one way at a time (you never talk while a voice plays), so it does not
     need echo cancelling: the plain microphone now, with the browser's own noise suppression (it never mutes) and no
     automatic gain (the leveller below sets the level, the same every time). */
  /* NOISE SUPPRESSION OFF (2026-12-04, Anthony: "walkie-talkie again is struggling to provide clear messages - see the
     last message sent by Safia to me"). Her talk #372 was 82 % digital near-zero (below -78 dBFS, far under any real
     room) in short holes between and inside words; 17 of the talks since 2026-11-30 had 20 %+ of it. The holes come from
     the browser's own noise suppression (WebRTC's, which the Android app's WebView uses too): fed the same speech over a
     room through Chrome's microphone, noiseSuppression:true pushed the room between and under the words to -73 dBFS
     (18.7 % of samples below mu-law's zero step); noiseSuppression:false kept the room and every word. In a childcare
     room the children ARE the noise, so it cut into the speaker's own words. "It never mutes" (the note above) was
     wrong. Now the plain microphone, and our own gentle noise handling in level(): a 100 Hz high-pass (take) and a
     downward expander that lowers the room between words by up to 9 dB - never to silence. */
  var WARM_MS = 30000, AUDIO = { audio: { echoCancellation: false, noiseSuppression: false, autoGainControl: false, channelCount: 1 } };
  /* RECORDING STARTS THE MOMENT THE FINGER LANDS (2026-11-29, Anthony: "as soon as you press the mic for walkie-talkie it
     needs to record right away - we noticed it takes a few milliseconds to do so - full sweep"). What was slow:
       - the warm microphone went cold 30 s after the screen opened (WARM_MS ran from the button being drawn, not from
         the button going away), so a press after half a minute on the screen asked for the microphone all over again
         (getUserMedia; in the Android app that goes through the WebView's permission bridge: 0.3-1 s);
       - inside the Android app the browser's own "is the microphone allowed?" (navigator.permissions) does not say
         "granted", so the microphone was never opened ahead of a press there at all;
       - even when warm, each press built a new recorder and its first audio arrived a buffer (~43 ms) after the press.
     Now, while a talk button is on screen (this screen, the reply card, the top-bar popover) and the page is in front,
     ONE recorder runs on the open microphone (the engine), writing into a half-second ring that nobody hears or sends.
     A press takes the last PRE_MS of that ring (what the microphone heard as the finger came down) and everything
     after it into the talk at once; the server start runs alongside and the pieces wait for it. The talk-permit beep
     plays at the same moment. With no echo cancelling (above) the beep leaking from the speaker into the microphone
     arrives 0.2-0.3 s after the press, so the 0.45 s after the press is recorded very quietly (-22 dB, easing back
     over the last 60 ms): listeners hear their own start chirp, not your beep. People talk after the beep.
     The microphone is let go the moment the page goes to the background, and 30 s after the last talk button left
     the screen (the phone's microphone light is on while a talk button is on screen - as before). */
  var PRE_MS = 150, DUCK_MS = 450, DUCK_FADE = 960, DUCK_LOW = 0.08;
  function liveStream(st) { return !!(st && st.getAudioTracks && st.getAudioTracks().some(function (x) { return x.readyState === 'live'; })); }
  function buttonsUp() { S.btns = S.btns.filter(function (b) { return b.isConnected; }); return S.btns.some(function (b) { return b.getClientRects().length > 0; }); }
  function cool() {
    clearTimeout(S.warmT);
    if (S.talk) { S.warmT = setTimeout(cool, WARM_MS); return; }
    if (!d.hidden && buttonsUp()) { S.warmT = setTimeout(cool, WARM_MS); return; }   // still on screen: stay ready
    stopEngine();
    var st = S.warm; S.warm = null; try { st && st.getTracks().forEach(function (x) { x.stop(); }); } catch (e) {}
  }
  function keepWarm() { clearTimeout(S.warmT); S.warmT = setTimeout(cool, WARM_MS); }
  /* The page went to the background: let go of the microphone now (no talk running). */
  function coolSoon() { if (S.talk) return; clearTimeout(S.warmT); S.warmT = setTimeout(function () { if (d.hidden && !S.talk) { stopEngine(); var st = S.warm; S.warm = null; try { st && st.getTracks().forEach(function (x) { x.stop(); }); } catch (e) {} } }, 1500); }
  /* Open the microphone ahead of the press - only when it is already allowed (never a permission prompt just for
     opening a screen): the browser says "granted", or the Android app holds the microphone permission (status().mic),
     or this page has had the microphone before. Only while a talk button is on screen and the page is in front. */
  function warm() {
    keepWarm();
    if (d.hidden || !buttonsUp()) return;
    if (liveStream(S.warm)) { engine(S.warm); return; }
    if (S.warming) return;
    var md = navigator.mediaDevices; if (!md || !md.getUserMedia) return;
    function open() {
      S.warming = true;
      md.getUserMedia(AUDIO).then(function (st) {
        S.warming = false; S.micOk = true;
        if (liveStream(S.warm) || d.hidden || !buttonsUp()) { st.getTracks().forEach(function (x) { x.stop(); }); if (liveStream(S.warm)) engine(S.warm); return; }
        S.warm = st; engine(st); keepWarm();
      }, function () { S.warming = false; });
    }
    if (S.micOk) return open();
    var pq = navigator.permissions && navigator.permissions.query;
    if (!pq) return;
    navigator.permissions.query({ name: 'microphone' }).then(function (r) { if (r.state === 'granted') open(); }).catch(function () {});
  }
  /* THE ENGINE: one recorder on the open microphone, resampled to 16 kHz into a 1 s ring; a talk in progress (e.tk)
     gets every sample as it comes. */
  function engine(stream) {
    var c = ctx(); if (!c || !liveStream(stream)) return null;
    var e = S.eng;
    if (e && e.stream === stream && e.c === c) return e;
    stopEngine();
    var src = c.createMediaStreamSource(stream), proc = c.createScriptProcessor(1024, 1, 1), ratio = c.sampleRate / RATE;
    e = S.eng = { c: c, stream: stream, src: src, proc: proc, ring: new Float32Array(RATE), w: 0, pos: 0, ratio: ratio, tk: null, at: 0 };
    proc.onaudioprocess = function (ev) {
      if (S.eng !== e) return;
      var inp = ev.inputBuffer.getChannelData(0), tk = e.tk;
      e.at = performance.now();
      for (; e.pos < inp.length; e.pos += ratio) {
        var i = e.pos | 0, f = e.pos - i, v = inp[i] + ((inp[i + 1] !== undefined ? inp[i + 1] : inp[i]) - inp[i]) * f;
        e.ring[e.w % e.ring.length] = v; e.w++;
        if (tk && !tk.stopped) take(tk, v);
      }
      e.pos -= inp.length;
    };
    src.connect(proc); proc.connect(c.destination);
    return e;
  }
  function stopEngine() { var e = S.eng; S.eng = null; if (!e) return; e.tk = null; try { e.proc.onaudioprocess = null; e.proc.disconnect(); e.src.disconnect(); } catch (x) {} }
  /* WHAT THE MICROPHONE REALLY GAVE (2026-12-04). Talks #319/#348/#291 began with 1.2-2.3 s of digital zero and #354
     was ALL zero (the phone gave the page no microphone - another app had it, or it was waking up) and was still sent
     as a normal talk. Now, before anything else: until the microphone gives a real sample (MIC_REAL, about -70 dBFS -
     every working microphone's own hiss is above it) nothing is kept, so a dead start is not sent; after 1.5 s of
     nothing while held the speaker is told; a talk that never got real sound is not sent at all (talkEnd). Raw
     near-zero is counted for the talk's microphone diagnostics. Then a 100 Hz high-pass (rumble, handling, wind). */
  var MIC_REAL = 3e-4, MU_ZERO = 4 / 32767, HP_A = 0.962;
  function take(tk, v) {
    var a0 = v < 0 ? -v : v;
    if (!tk.real) {
      if (a0 < MIC_REAL) {
        tk.lead = (tk.lead || 0) + 1;
        if (tk.duck > 0) tk.duck--;   // the beep window still runs in real time
        if (tk.lead === RATE * 3 / 2 && !tk.released && !tk.quietTold) { tk.quietTold = true; toast('🎙', 'Your microphone is not picking anything up', 'Another app may be using it. Let go, close that app, and try again.', '#B45309'); }
        return;
      }
      tk.real = true;
    }
    tk.rawN = (tk.rawN || 0) + 1; tk.rawSq = (tk.rawSq || 0) + v * v;
    if (a0 < MU_ZERO) tk.rawZero = (tk.rawZero || 0) + 1;
    var hy = HP_A * ((tk.hpy || 0) + v - (tk.hpx || 0)); tk.hpx = v; tk.hpy = hy; v = hy;
    if (tk.duck > 0) {   // the leaked beep: quiet, and left out of the leveller's measuring (dkFrom..dkTo in tk.buf)
      v *= tk.duck > DUCK_FADE ? DUCK_LOW : DUCK_LOW + (1 - DUCK_LOW) * (1 - tk.duck / DUCK_FADE); tk.duck--;
      if (tk.dkTo !== tk.fill) tk.dkFrom = tk.fill;
      tk.dkTo = tk.fill + 1;
    }
    tk.buf[tk.fill++] = v;
    if (tk.meter) meterTake(tk, v);
    if (tk.fill === (tk.seq === 0 ? FIRST : PIECE)) piece(tk);
  }
  /* MIC LEVEL METER (2026-11-30, Anthony: "add a microphone volume indicator when talking with walkie-talkie").
     While you talk, a bar under the button you are holding shows how loud the microphone hears you, live (every
     frame, from the same samples that are sent, before the leveller) with a word: Speak up / Good / Too loud. The bar
     follows whichever talk button is held (the walkie screen, the reply card, the quick panel), so it is one meter
     for every place you can talk from. It is fixed-positioned under the button, so nothing on the page moves. */
  var MTR_N = 14;
  function meterTake(tk, v) { var a = v < 0 ? -v : v; tk.mSq = (tk.mSq || 0) + v * v; tk.mN = (tk.mN || 0) + 1; if (a > (tk.mPk || 0)) tk.mPk = a; }
  function meterEl() {
    var el = document.getElementById('kt-wt-meter');
    if (el) return el;
    if (!document.getElementById('kt-wt-meter-css')) {
      var st = document.createElement('style'); st.id = 'kt-wt-meter-css';
      st.textContent = '#kt-wt-meter{position:fixed;z-index:2147483100;display:flex;align-items:center;gap:8px;padding:6px 10px;border-radius:14px;background:rgba(15,23,42,.86);color:#fff;font:700 12px/1 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;pointer-events:none;box-shadow:0 4px 14px rgba(15,23,42,.25);transform:translateX(-50%);}'
        + '#kt-wt-meter[hidden]{display:none;}#kt-wt-meter .m-ic{font-size:13px;}#kt-wt-meter .m-bars{display:flex;gap:2px;align-items:flex-end;height:16px;}'
        + '#kt-wt-meter .m-bar{width:5px;border-radius:2px;background:rgba(255,255,255,.18);transition:background .06s linear;}'
        + '#kt-wt-meter .m-bar.g{background:#22C55E;}#kt-wt-meter .m-bar.a{background:#F59E0B;}#kt-wt-meter .m-bar.r{background:#EF4444;}'
        + '#kt-wt-meter .m-bar.pk{box-shadow:0 0 0 1px #fff inset;}#kt-wt-meter .m-w{min-width:58px;text-align:left;}'
        + '#kt-wt-meter .m-w.q{color:#FCD34D;}#kt-wt-meter .m-w.ok{color:#86EFAC;}#kt-wt-meter .m-w.hi{color:#FCA5A5;}';
      document.head.appendChild(st);
    }
    el = document.createElement('div'); el.id = 'kt-wt-meter'; el.hidden = true;
    el.setAttribute('role', 'meter'); el.setAttribute('aria-label', T('Microphone level')); el.setAttribute('aria-valuemin', '0'); el.setAttribute('aria-valuemax', '100');
    var h = '<span class="m-ic" aria-hidden="true">🎙</span><span class="m-bars" aria-hidden="true">';
    for (var i = 0; i < MTR_N; i++) h += '<span class="m-bar" style="height:' + (5 + Math.round(11 * i / (MTR_N - 1))) + 'px"></span>';
    el.innerHTML = h + '</span><span class="m-w"></span>';
    document.body.appendChild(el);
    return el;
  }
  function meterBtn() {
    var all = document.querySelectorAll('.kt-ptt-o.on, button.wt-rmic.on, .wt-btn.on');
    for (var i = 0; i < all.length; i++) { var r = all[i].getBoundingClientRect(); if (r.width > 0 && r.height > 0) return r; }
    return null;
  }
  function meterStart(tk) {
    if (tk.meter) return;
    tk.meter = true; tk.mSq = 0; tk.mN = 0; tk.mPk = 0;
    var el = meterEl(), bars = el.querySelectorAll('.m-bar'), word = el.querySelector('.m-w'), lv = 0, pk = 0, pkAt = 0, quiet = 0, t0 = performance.now(), last = '';
    word.textContent = ''; word.className = 'm-w'; for (var b0 = 0; b0 < bars.length; b0++) bars[b0].className = 'm-bar';   // a fresh talk starts empty
    function frame(now) {
      if (S.talk !== tk || tk.released || tk.stopped || tk.failed) { el.hidden = true; tk.meter = false; return; }
      var r = meterBtn();
      if (!r) { el.hidden = true; requestAnimationFrame(frame); return; }
      var rms = tk.mN ? Math.sqrt(tk.mSq / tk.mN) * micVol() : 0, peak = (tk.mPk || 0) * micVol(); tk.mSq = 0; tk.mN = 0; tk.mPk = 0;
      // -54 dBFS .. -6 dBFS across the bar: ordinary speech fills about two thirds of it.
      var db = rms > 0 ? 20 * Math.log(rms) / Math.LN10 : -100, x = Math.max(0, Math.min(1, (db + 54) / 48));
      lv = x > lv ? x : lv * 0.88 + x * 0.12;   // up at once, down gently
      var on = Math.round(lv * MTR_N);
      if (on - 1 > pk || now - pkAt > 900) { pk = Math.max(0, on - 1); pkAt = now; }
      for (var i = 0; i < MTR_N; i++) {
        var c = i < on ? (i >= MTR_N - 2 ? 'm-bar r' : i >= MTR_N - 5 ? 'm-bar a' : 'm-bar g') : 'm-bar';
        if (i === pk && pk > 0) c += ' pk';
        if (bars[i].className !== c) bars[i].className = c;
      }
      // The word: Too loud when the mic clips; Speak up after ~1.2 s of talking that barely moves the bar.
      quiet = lv < 0.3 ? quiet + 1 : 0;
      var w = peak >= 0.99 ? 'hi' : (now - t0 > 1200 && quiet > 40) ? 'q' : lv >= 0.3 ? 'ok' : last;
      if (w !== last) { word.className = 'm-w ' + (w || ''); word.textContent = w === 'hi' ? T('Too loud') : w === 'q' ? T('Speak up') : w === 'ok' ? T('Good') : ''; last = w; }
      el.setAttribute('aria-valuenow', String(Math.round(lv * 100)));
      var below = r.bottom + 44 < window.innerHeight;
      el.style.left = Math.round(r.left + r.width / 2) + 'px';
      el.style.top = Math.round(below ? r.bottom + 10 : Math.max(6, r.top - 40)) + 'px';
      el.hidden = false;
      requestAnimationFrame(frame);
    }
    requestAnimationFrame(frame);
  }
  function talkStart(channel, ui) {
    if (S.talk) {   // a talk that never finished (no microphone / no server answer): let go of it rather than refuse
      if (Date.now() - S.talk.t0 < 1500 || S.talk.id) return;
      forceEnd(S.talk);
    }
    var md = navigator.mediaDevices;
    if (!md || !md.getUserMedia) { toast('⚠️', 'This browser cannot use the microphone', '', '#DC2626'); return; }
    var c = ctx(); if (!c) return;
    if (S.me && channel && channel.indexOf('emergency') !== 0) { S.me.last = channel; emit('kt:walkie-last', { key: channel }); }
    var tk = S.talk = { channel: channel, id: null, seq: 0, all: [], buf: new Float32Array(PIECE), fill: 0, released: false, t0: Date.now(), ui: ui, duck: 0,
      ref: newRef(), lref: newRef(), fails: 0, out: 'recording', label: chanLabel(channel) };
    if (ui) { ui._outTk = null; try { var ob = ui.btnEl && ui.btnEl(); if (ob) ob.removeAttribute('data-wt-out'); var oe = ui.stEl && ui.stEl(); if (oe) oe.classList.remove('wt-out-fail'); } catch (e) {} }
    var pressAt = S.pressAt || performance.now(); S.pressAt = 0;
    ui && ui.state('opening');
    var gotMic = function (stream) {
      clearTimeout(tk.micT);
      if (tk.failed || tk.forced) { if (stream !== S.warm) { S.warm = liveStream(S.warm) ? S.warm : stream; } keepWarm(); return; }   // the start was refused meanwhile: keep the mic warm for the next press
      tk.stream = stream; S.warm = stream; S.micOk = true; keepWarm();
      var e = engine(stream); if (!e) { noMic(); return; }
      // What the microphone heard as the finger came down (the ring), then everything from now on.
      var pre = e.at ? Math.min(e.w, Math.round(RATE * PRE_MS / 1000), e.ring.length) : 0;
      for (var k = e.w - pre; k < e.w; k++) take(tk, e.ring[k % e.ring.length]);
      tk.duck = Math.round(RATE * DUCK_MS / 1000);
      e.tk = tk;
      var now = performance.now();
      // press -> first captured sample (ms; negative = recorded from before the press). For KT.walkie.state().lat.
      S.lat = { warm: !!pre, pre_ms: Math.round(pre * 1000 / RATE), first_sample_ms: Math.round((pre ? (e.at - pre * 1000 / RATE) : now) - pressAt), mic_ms: Math.round(now - pressAt) };
      // The talk-permit beep and the live button now, not after the server answers (it runs alongside).
      if (!tk.released) { cue('press'); tk.liveUi = true; ui && ui.state('live', tk.ack || null); meterStart(tk); }
      if (tk.released) talkEnd();
    };
    var noMic = function () {
      clearTimeout(tk.micT); clearTimeout(tk.goT);
      if (tk.failed || tk.forced) return;
      tk.failed = true; teardown(tk); if (S.talk === tk) S.talk = null; ui && ui.state('idle');
      if (tk.id) api().post('/walkie/talk/' + tk.id + '/end', { chunks: 0, discard: true }, { quiet: true }).catch(function () {});
      else if (tk.wantStart) tk.discardOnStart = true;
      toast('🎙', 'Microphone blocked', 'Allow the microphone for KiddieTrac to talk.', '#DC2626');
    };
    if (liveStream(S.warm)) gotMic(S.warm);   // warm: recording starts now, no wait at all
    else {
      md.getUserMedia(AUDIO).then(gotMic, noMic);
      tk.micT = setTimeout(function () { if (!tk.stream && !tk.failed) { noMic(); } }, 6000);   // a permission bridge that never answers
    }
    /* The start goes with the first 0.2 s piece (one round trip, and the piece is there when the doorbells ring); when
       the microphone is not running yet it goes on its own after START_WAIT_MS, and the pieces follow (pump). */
    tk.go = function () { if (tk.wantStart || tk.failed || tk.forced) return; tk.wantStart = true; clearTimeout(tk.goT); pump(tk); };
    tk.goT = setTimeout(function () { tk.go(); }, START_WAIT_MS);
    // The server's safety stop (Walkie::MAX_SECS, 15 minutes since 2026-11-29 - it was 60 s).
    tk.cap = setTimeout(function () { if (S.talk === tk) { S.endWhy = 'cap'; talkEnd(); } }, ((S.me && S.me.max_secs) || 900) * 1000);
  }
  /* VOICE LEVEL (2026-11-29, Anthony: "walkie talkie volume still too low - make this louder"). Measured on the stored
     talks: the same phone sent anything from a whisper (RMS 66 of 32768) to clipped full scale, and a normal talk sat
     around -15 dBFS - quiet next to a real radio. Each piece is now levelled to one loud radio level before it is
     encoded: gain = LV_TARGET / the piece's RMS (1x to LV_MAX), never raised on a near-silent piece (no hiss pumped
     up), ramped across the piece (down at once, up at most 2x per piece) so it never jumps, then a soft limiter so
     the loud parts round off instead of clipping. Done here, at the sender, so every listener and every app build
     hears it, and the stored copy (Play latest) is the levelled one. */
  /* 2026-11-30 (Anthony, on app 86 at 200 % speaker: "still too low"): target 0.3 -> 0.45 (+3.5 dB for everyone, every
     app build, no app update), up to 0.7 with the mic volume (was 0.6 at 200 %), most gain 12x -> 18x; the knee moves up
     so the limiter only rounds the very top. Radio-style: dense and loud rather than wide range. */
  var LV_TARGET = 0.45, LV_TOP = 0.7, LV_MAX = 18, LV_GATE = 0.004, LV_KNEE = 0.62;
  /* GARBLED TALKS (2026-12-01, Anthony: "the last few walkie-talkie messages coming in garbaled"). The stored talks were
     2-9 % flat at full scale. The gain was set from the voice's AVERAGE level only: speech peaks run 3-5x its average,
     so at 0.45 (0.7 at 200 % mic) the bulk of every word sat above the limiter's knee and was squashed into a buzz.
     The gain is now also held to what keeps the piece's own loudest moments at LV_PEAK, so the limiter only rounds
     the odd spike, and a gain coming down comes down from the first sample (it used to ease down across the piece, so
     the start of a quieter-but-peaky piece still went in too hot). Loud stays loud: the peaks still reach 0.9. */
  var LV_PEAK = 0.9;
  function soft(x) { var a = x < 0 ? -x : x; if (a <= LV_KNEE) return x; var y = LV_KNEE + (0.98 - LV_KNEE) * Math.tanh((a - LV_KNEE) / (0.98 - LV_KNEE)); return x < 0 ? -y : y; }
  /* Mic volume (2026-11-29): 50-200 % scales the target and the most gain (and lets a quiet setting go under 1x). */
  /* THE FIRST WORDS AT FULL LEVEL (2026-11-30, Anthony: "its still not capturing the first bits of voice recording
     properly"). The stored talks showed it: the first second or so of speech sat 20-30 dB under the rest (e.g. -30 dBFS
     for 1.2 s, then -5). The words were recorded, but too quietly to hear. The cause was the leveller. The first piece
     (0.2 s) is nearly always the quiet before you speak, so the gain started at 1x, and it could only climb 2x per
     0.4 s piece: 1x, 2x, 4x, 8x, 16x, about 1.6 s to reach a normal voice. Now:
       - the level is measured on the parts of the piece that have sound in them (20 ms frames over the gate), so a
         piece that is half silence is not mistaken for a quiet voice;
       - the first piece with real speech in it (60 ms or more) gets its full gain straight away, with no climb. Each
         piece is levelled only once it is complete, so its gain is set from its own sound. The very first 0.2 s
         piece (the pre-roll and the talk-permit beep, which can leak from the speaker into the microphone) still gets
         its own level, but it does not count as the first words, so a leaked beep never sets a low gain;
       - after that, as before: the gain comes down at once and goes up at most 2x per piece. */
  var LV_FRAME = 320, LV_SPEECH = 960;   // 20 ms frames; 60 ms of sound = speech has started
  /* OUR OWN NOISE HANDLING (2026-12-04, replaces the browser's noise suppression - see AUDIO). The room's floor (tk.nf)
     follows the quietest 20 ms frames (down fast, up slowly); a frame is speech when it is well over that floor (and over
     LV_GATE), so the level is set from the voice, never from the children around it. Frames that are not speech are
     turned down by up to EX_MIN (-9 dB), eased frame to frame - the room stays audible, the voice never gets holes. */
  var EX_MIN = 0.35, NF_OVER = 3;
  function level(tk, n) {
    var sq = 0, act = 0, pk = 0, i, j, mv = micVol(), lo = Math.min(1, mv), ex = [];
    for (i = 0; i < n; i += LV_FRAME) {
      var fs = 0, m = Math.min(n, i + LV_FRAME);
      for (j = i; j < m; j++) fs += tk.buf[j] * tk.buf[j];
      if (tk.dkTo !== undefined && i >= tk.dkFrom && m <= tk.dkTo) { ex.push(1); continue; }   // the quietened beep is not speech
      for (j = i; j < m; j++) { var ab = tk.buf[j] < 0 ? -tk.buf[j] : tk.buf[j]; if (ab > pk) pk = ab; }
      var fr = Math.sqrt(fs / (m - i));
      tk.nf = !tk.nf ? Math.max(fr, 1e-4) : (fr < tk.nf ? tk.nf * 0.6 + fr * 0.4 : tk.nf * 1.004);
      if (tk.nf < 1e-4) tk.nf = 1e-4;
      var isSp = fr > LV_GATE && fr > tk.nf * NF_OVER;
      if (isSp) { sq += fs; act += m - i; }
      ex.push(isSp ? 1 : Math.max(EX_MIN, Math.min(1, fr > tk.nf * 1.5 ? 0.7 : EX_MIN)));
    }
    tk.dkFrom = tk.dkTo = undefined;
    var rms = act ? Math.sqrt(sq / act) : 0, g0 = tk.lvg, want, g1;
    if (rms > LV_GATE) want = Math.max(lo, Math.min(LV_MAX * mv, Math.min(LV_TOP, LV_TARGET * mv) / rms, pk > 0 ? LV_PEAK / pk : Infinity));
    else want = g0 || lo;   // silence: hold the gain it had
    if (!tk.lvSpoke && tk.seq !== 0 && act >= LV_SPEECH) { tk.lvSpoke = true; g0 = g1 = want; }   // the first words: their own level at once
    else { if (!g0 || want < g0) g0 = want; g1 = Math.min(want, g0 * 2); }   // down at once, up at most 2x per piece
    var exPrev = tk.exg || 1;
    for (i = 0; i < n; i++) {
      var fi = (i / LV_FRAME) | 0, et = ex[fi] !== undefined ? ex[fi] : 1, e0 = fi ? ex[fi - 1] : exPrev, ef = e0 + (et - e0) * ((i % LV_FRAME) / LV_FRAME);
      tk.buf[i] = soft(tk.buf[i] * (g0 + (g1 - g0) * i / n) * ef);
    }
    tk.exg = ex.length ? ex[ex.length - 1] : exPrev;
    tk.lvg = g1;
  }
  function piece(tk) {
    var n = tk.fill, out = new Uint8Array(n);
    level(tk, n);
    for (var i = 0; i < n; i++) out[i] = mulaw(tk.buf[i]);
    tk.fill = 0;
    var p = { seq: tk.seq++, data: b64(out), ok: false };
    tk.all.push(p);
    if (p.seq === 0 && !tk.wantStart) { tk.go(); return; }   // the first piece rides with the start
    pump(tk);
  }
  /* ==== SENT AND RECEIVED (2026-12-04, Anthony: "add an indicator the walkie-talkie to show that the message was sent or
     waiting to be sent or error - etc - full sweep", then "sent and received").
     WHERE TALKS WERE LOST BEFORE (found in this sweep): every failed piece upload was swallowed (`function () {}`) and
     the talk was finished without it (holes, no sign); a start that failed (no connection, server busy) threw the talk
     away with "Could not start talking"; letting go before the start answered gave up after 8 s (forceEnd) and the
     talk was gone; a failed end left "Sent" unknown; a connection gone for longer than the server's 20 s sweep left a
     broken half-talk delivered; a sign-in that ran out mid-send lost it with the page.
     NOW every talk lives in an OUTBOX until the server has all of it: each piece is kept and retried (0.5 s .. 30 s
     apart; at once when the browser says it is back online), the start carries the page's own id (`ref`) so asking
     twice never makes two talks, a talk the server closed early is sent again whole (`replaces` drops the broken
     half), and a talk not yet sent is kept on this device (IndexedDB, this person and agency only) so a reload or
     signing in again sends it. What the speaker sees, on the talk button's status line and the button's ring:
       Sending… (with % on a long talk) · ⏳ Waiting to send (no connection / server busy / someone is talking - it sends
       by itself; Cancel) · ✓ Sent · ✓✓ Received by N of M · heard by H (who: tap) · ⚠️ Not sent: <reason> (Retry/Discard).
     Received = it reached the person's device (an open tab's doorbell, the Android app, the inbox hand-over, or it
     played) - walkie_recipients.received_at; GET walkie/tx/{id}/receipts is for the speaker only. */
  var BACK = [500, 1000, 2000, 4000, 8000, 15000, 30000], GIVE_UP_MS = 5 * 60000, OUTBOX = [], RESUME_MS = 10 * 60000;
  function newRef() { try { if (w.crypto && w.crypto.randomUUID) return w.crypto.randomUUID(); } catch (e) {} return Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12); }
  function chanLabel(k) { try { var v = S.lastAll && S.lastAll[k]; return v ? v.label : ''; } catch (e) { return ''; } }
  function isDm(k) { return /^dm:/.test(k || ''); }
  function retryable(e) { var s = e && e.status; return !s || s === 408 || s === 409 || s === 425 || s === 429 || s >= 500; }
  function waitWhy(e) {
    if (navigator.onLine === false) return 'No connection';
    if (e && e.status === 409) return e.data && e.data.talking ? e.data.talking + ' is talking' : 'Someone is talking';
    return 'The server is busy';
  }
  function pump(tk) {
    if (tk.cancelled || tk.out === 'sent' || tk.out === 'failed' || tk.pumpT || tk.forced || tk.failed) return;
    if (!tk.id) { if (tk.wantStart && !tk.starting) startReq(tk); return; }
    var fly = 0, i;
    for (i = 0; i < tk.all.length; i++) if (tk.all[i].fly) fly++;
    for (i = 0; i < tk.all.length && fly < 4; i++) { var p = tk.all[i]; if (!p.ok && !p.fly) { fly++; chunkReq(tk, p); } }
    if (tk.released && !tk.ending && !fly && tk.all.every(function (x) { return x.ok; })) endReq(tk);
    else if (tk.released && tk.out === 'sending') paintOut(tk);
  }
  function again(tk) {   // try again after a pause that grows; at once when the connection comes back
    if (tk.pumpT) return;
    var ms = BACK[Math.min(tk.fails, BACK.length - 1)]; tk.fails++;
    tk.pumpT = setTimeout(function () { tk.pumpT = 0; pump(tk); }, ms);
  }
  w.addEventListener('online', function () { OUTBOX.concat(S.talk ? [S.talk] : []).forEach(function (tk) { if (tk.pumpT) { clearTimeout(tk.pumpT); tk.pumpT = 0; tk.fails = 0; pump(tk); } }); });
  function waiting(tk, e) {
    if (!tk.waitSince) tk.waitSince = Date.now();
    if (tk.released && Date.now() - tk.waitSince > GIVE_UP_MS) return failOut(tk, navigator.onLine === false ? 'No connection for 5 minutes' : 'The server did not take it for 5 minutes');
    var why = waitWhy(e);
    if ((tk.fails >= 1 || navigator.onLine === false || (e && e.status === 409)) && (tk.out !== 'waiting' || tk.outWhy !== why)) {
      setOut(tk, 'waiting', why);
      if (!tk.released && !tk.toldWait) { tk.toldWait = true; toast('⏳', 'Keep talking - it will send when it can', T(why) + '.', '#B45309'); }
      if (tk.released) idbPut(tk);
    }
    again(tk);
  }
  function settled(tk) { tk.fails = 0; tk.waitSince = 0; if (tk.out === 'waiting') setOut(tk, tk.released ? 'sending' : 'recording'); }
  function startReq(tk) {
    tk.starting = true;
    var body = { channel: tk.channel, ref: tk.ref }, p0 = tk.all[0];
    if (p0 && p0.seq === 0 && !p0.ok) body.first = p0.data;
    if (tk.replaces) body.replaces = tk.replaces;
    api().post('/walkie/talk', body, { quiet: true }).then(function (r) {
      tk.starting = false;
      if (tk.cancelled || tk.discardOnStart || tk.forced || tk.failed) { api().post('/walkie/talk/' + r.id + '/end', { chunks: 0, discard: true }, { quiet: true }).catch(function () {}); return; }
      tk.id = r.id; tk.ack = r; tk.replaces = 0;
      if (body.first && r.first !== false) p0.ok = true;
      settled(tk);
      if (tk.liveUi && !tk.released) tk.ui && tk.ui.state('live', r);   // now with how many are hearing
      pump(tk);
    }, function (e) {
      tk.starting = false;
      if (tk.cancelled) return;
      if (e && e.status === 409 && !tk.released && !tk.resumed) return refuse(tk, e);   // live radio: someone else has the channel right now
      if (e && e.status === 401) return failOut(tk, 'You were signed out. Sign in again and it will send.');
      if (retryable(e)) return waiting(tk, e);
      if (!tk.released) return refuse(tk, e);
      failOut(tk, errMsg(e));
    });
  }
  function refuse(tk, e) {
    tk.failed = true; teardown(tk); if (S.talk === tk) S.talk = null; tk.ui && tk.ui.state('idle');
    if (e && e.status === 409) toast('📻', (e.data && e.data.talking ? e.data.talking + ' is talking' : 'Someone is talking'), 'Try again in a moment.', '#B45309');
    else toast('⚠️', 'Could not start talking', errMsg(e), '#DC2626');
  }
  function chunkReq(tk, p) {
    p.fly = true; var id = tk.id;
    api().post('/walkie/talk/' + id + '/chunk', { seq: p.seq, data: p.data }, { quiet: true }).then(function (r) {
      p.fly = false; if (id !== tk.id || tk.cancelled) return;
      if (r && r.ended) return resend(tk);   // the server closed this talk before all of it came: send it again, whole
      p.ok = true; settled(tk);
      if (r && r.stop && S.talk === tk) { S.endWhy = 'server-stop'; talkEnd(); }
      pump(tk);
    }, function (e) {
      p.fly = false; if (id !== tk.id || tk.cancelled) return;
      if (e && e.status === 404) return resend(tk);
      if (e && e.status === 422) { p.ok = true; return pump(tk); }   // a piece the server cannot read: never hold the talk for it
      if (e && e.status === 401) return failOut(tk, 'You were signed out. Sign in again and it will send.');
      waiting(tk, e);
    });
  }
  function resend(tk) {
    if (tk.cancelled || tk.resending) return;
    tk.resending = true;
    tk.replaces = tk.id; tk.id = null; tk.ref = newRef(); tk.ending = false;
    tk.all.forEach(function (x) { x.ok = false; x.fly = false; });
    tk.wantStart = true; tk.resending = false;
    pump(tk);
  }
  function endReq(tk) {
    tk.ending = true; var id = tk.id;
    api().post('/walkie/talk/' + id + '/end?why=' + (tk.why || 'other'), { chunks: tk.all.length, diag: tk.diag || null }, { quiet: true }).then(function (r) {
      if (id !== tk.id || tk.cancelled) return;
      if (r && r.kept === false) return failOut(tk, 'Nothing was recorded');
      tk.ms = r && r.duration_ms; idbDel(tk);
      setOut(tk, 'sent'); receipts(tk);
      if (S.view) S.view.history();
    }, function (e) {
      tk.ending = false; if (id !== tk.id || tk.cancelled) return;
      if (e && e.status === 404) return resend(tk);
      if (e && e.status === 401) return failOut(tk, 'You were signed out. Sign in again and it will send.');
      waiting(tk, e);
    });
  }
  function failOut(tk, why) { clearTimeout(tk.pumpT); tk.pumpT = 0; setOut(tk, 'failed', why); idbPut(tk); }
  function retryOut(tk) { if (!tk || tk.cancelled) return; tk.fails = 0; tk.waitSince = 0; tk.ending = false; if (!tk.id) tk.wantStart = true; setOut(tk, 'sending'); pump(tk); }
  function cancelOut(tk) {
    if (!tk || tk.cancelled) return;
    tk.cancelled = true; clearTimeout(tk.pumpT); tk.pumpT = 0;
    if (tk.id) api().post('/walkie/talk/' + tk.id + '/end', { chunks: 0, discard: true }, { quiet: true }).catch(function () {});
    idbDel(tk); setOut(tk, 'cancelled');
    OUTBOX = OUTBOX.filter(function (x) { return x !== tk; });
    if (S.view && S.view.outbox) S.view.outbox();
  }
  /* Received: the speaker's own receipts, every 1.5 s for 20 s, then every 5 s, until everyone heard it (2 minutes at most). */
  function receipts(tk) {
    var t0 = Date.now();
    (function poll() {
      if (tk.cancelled || !tk.id || tk.out !== 'sent') return;
      api().request('/walkie/tx/' + tk.id + '/receipts', { quiet: true }).then(function (rc) {
        tk.rc = rc; paintOut(tk);
        var done = !rc.recipients || rc.heard >= rc.recipients, age = Date.now() - t0;
        if (!done && age < 120000) setTimeout(poll, age < 20000 ? 1500 : 5000);
      }, function () { if (Date.now() - t0 < 60000) setTimeout(poll, 5000); });
    })();
  }
  function setOut(tk, st, why) {
    tk.out = st; tk.outWhy = why || '';
    paintOut(tk);
    emit('kt:walkie-out', { ref: tk.lref, state: st, why: tk.outWhy, id: tk.id || null });
    if (S.view && S.view.outbox) S.view.outbox();
  }
  function outView(tk) {   // {cls, text, acts}
    var secs = tk.ms ? ' · ' + (Math.round(tk.ms / 100) / 10) + 's' : '', rc = tk.rc, dm = isDm(tk.channel);
    if (tk.out === 'sending') {
      var ok = tk.all.filter(function (p) { return p.ok; }).length, n = tk.all.length;
      return { cls: 'send', icon: '⏫', text: T('Sending…') + (n >= 5 ? ' ' + Math.round(100 * ok / n) + '%' : '') };
    }
    if (tk.out === 'waiting') return { cls: 'wait', icon: '⏳', text: T('Waiting to send') + ' · ' + T(tk.outWhy) + ' · ' + T('it sends by itself'), acts: [['cancel', T('Cancel')]] };
    if (tk.out === 'failed') return { cls: 'fail', icon: '⚠️', text: T('Not sent') + ': ' + T(tk.outWhy), acts: [['retry', T('Retry')], ['cancel', T('Discard')]] };
    if (tk.out === 'cancelled') return { cls: 'send', icon: '✕', text: T('Cancelled - not sent') };
    if (tk.out !== 'sent') return null;
    if (!rc) return { cls: 'ok', icon: '✓', text: T('Sent') + secs };
    if (!rc.recipients) return { cls: 'ok', icon: '✓', text: T('Sent') + secs + ' · ' + T('nobody can hear it right now') + (rc.dnd ? ' (' + rc.dnd + ' ' + T('on Do not disturb') + ')' : '') + (rc.off_shift ? ' (' + rc.off_shift + ' ' + T('not on shift') + ')' : '') };
    if (dm) return { cls: 'ok', icon: rc.received ? '✓✓' : '✓', text: (rc.busy ? T('Busy, can\'t talk') : rc.heard ? T('Heard') : rc.received ? T('Received') : T('Sent') + ' · ' + T('not received yet')) + secs };
    return { cls: 'ok', icon: rc.received ? '✓✓' : '✓', text: T('Received by {n} of {m}').replace('{n}', rc.received).replace('{m}', rc.recipients) + (rc.heard ? ' · ' + T('heard by {n}').replace('{n}', rc.heard) : '') + secs, acts: [['who', T('Who')]] };
  }
  function outHtml(tk) {
    var v = outView(tk); if (!v) return '';
    return '<span class="wt-out wt-out-' + v.cls + '">' + v.icon + ' ' + esc(v.text) + '</span>'
      + (v.acts || []).map(function (a) { return '<button type="button" class="wt-out-b" data-wt-o="' + a[0] + '">' + esc(a[1]) + '</button>'; }).join('');
  }
  function outCss() {
    if (d.getElementById('kt-wt-out-css')) return;
    var s = d.createElement('style'); s.id = 'kt-wt-out-css';
    s.textContent = '.wt-out{font-weight:600}.wt-out-ok{color:#15803D}.wt-out-wait{color:#B45309}.wt-out-fail,.wt-out-fail .wt-out{color:#DC2626}.wt-out-send{color:#475569}'
      + '.wt-out-b{margin-left:8px;border:1px solid currentColor;background:transparent;border-radius:999px;padding:1px 10px;font:600 12px/1.6 inherit;cursor:pointer;color:inherit;vertical-align:baseline}'
      + '.wt-out-b:focus-visible{outline:2px solid currentColor;outline-offset:2px}'
      + 'html.kt-dark .wt-out-ok,html[data-theme="dark"] .wt-out-ok{color:#4ADE80}html.kt-dark .wt-out-wait,html[data-theme="dark"] .wt-out-wait{color:#FBBF24}'
      + 'html.kt-dark .wt-out-fail,html[data-theme="dark"] .wt-out-fail{color:#F87171}html.kt-dark .wt-out-send,html[data-theme="dark"] .wt-out-send{color:#CBD5E1}'
      + '[data-wt-out="sending"]{outline:3px solid rgba(59,130,246,.6)!important;outline-offset:3px}[data-wt-out="waiting"]{outline:3px solid #F59E0B!important;outline-offset:3px}'
      + '[data-wt-out="failed"]{outline:3px solid #DC2626!important;outline-offset:3px}[data-wt-out="sent"]{outline:3px solid #16A34A!important;outline-offset:3px}'
      + '.wt-pend .wt-m2{white-space:normal}.wt-pend{border-left:3px solid #F59E0B}.wt-pend.fail{border-left-color:#DC2626}';
    d.head.appendChild(s);
  }
  /* The status line under the talk button (and the button's ring) for the talk just given there. */
  function paintOut(tk) {
    var ui = tk.ui; if (!ui || ui._outTk !== tk) return;
    outCss();
    try {
      var b = ui.btnEl && ui.btnEl();
      if (b) {
        if (tk.out === 'sent' || tk.out === 'cancelled') { if (!tk.flashed && tk.out === 'sent') { tk.flashed = true; b.setAttribute('data-wt-out', 'sent'); setTimeout(function () { if (b.getAttribute('data-wt-out') === 'sent') b.removeAttribute('data-wt-out'); }, 3000); } else if (tk.out === 'cancelled') b.removeAttribute('data-wt-out'); }
        else b.setAttribute('data-wt-out', tk.out);
      }
      var el = ui.stEl && ui.stEl(); if (!el) return;
      el.setAttribute('aria-live', 'polite'); el._wtTk = tk; el.classList.remove('wt-out-fail');
      if (!el._wtO) { el._wtO = true; el.addEventListener('click', function (e) { var a = e.target.closest('[data-wt-o]'); if (a) { e.preventDefault(); outAct(el._wtTk, a.getAttribute('data-wt-o')); } }); }
      el.innerHTML = outHtml(tk);
    } catch (e) {}
  }
  function outAct(tk, a) {
    if (!tk) return;
    if (a === 'retry') retryOut(tk);
    else if (a === 'cancel') cancelOut(tk);
    else if (a === 'who') whoGot(tk.id, tk.label);
  }
  /* Who it reached: the speaker's own talk only (GET walkie/tx/{id}/receipts). */
  function whoGot(id, label) {
    if (!id) return;
    api().request('/walkie/tx/' + id + '/receipts', { quiet: true }).then(function (rc) {
      var box = d.createElement('div'), word = { heard: T('Heard'), busy: T('Busy, can\'t talk'), received: T('Received'), sent: T('Not received yet') }, icon = { heard: '✓✓', busy: '✓✓', received: '✓✓', sent: '✓' };
      box.innerHTML = '<div class="wt-sub" style="margin:0 0 8px">' + esc(T('Received by {n} of {m}').replace('{n}', rc.received).replace('{m}', rc.recipients)) + (rc.heard ? ' · ' + esc(T('heard by {n}').replace('{n}', rc.heard)) : '')
        + (rc.dnd ? ' · ' + rc.dnd + ' ' + esc(T('on Do not disturb')) : '') + (rc.off_shift ? ' · ' + rc.off_shift + ' ' + esc(T('not on shift')) : '') + '</div>'
        + (rc.people || []).map(function (p) { return '<div style="display:flex;justify-content:space-between;gap:12px;padding:6px 0;border-top:1px solid rgba(148,163,184,.25)"><span data-no-i18n>' + esc(p.name) + '</span><span class="wt-out wt-out-' + (p.state === 'sent' ? 'send' : 'ok') + '">' + icon[p.state] + ' ' + esc(word[p.state]) + '</span></div>'; }).join('');
      outCss();
      modal({ title: T('Who it reached') + (label ? ' · ' + label : ''), body: box, actions: [{ label: T('Close') }] });
    }, function (e) { toast('⚠️', 'Could not load who it reached', errMsg(e), '#DC2626'); });
  }

  /* KEPT ON THIS DEVICE UNTIL SENT (IndexedDB 'kt-walkie-out', this person + agency): a reload, the app being closed or
     signing in again does not lose a talk that had not gone yet. Under 10 minutes old it sends by itself on the next
     load; older ones wait in Recent talks with Send / Discard. Deleted once sent or discarded; anything a day old goes. */
  var IDBP = null;
  function idb() {
    if (IDBP) return IDBP;
    IDBP = new Promise(function (res, rej) {
      try { var r = w.indexedDB.open('kt-walkie-out', 1); r.onupgradeneeded = function () { r.result.createObjectStore('out', { keyPath: 'lref' }); }; r.onsuccess = function () { res(r.result); }; r.onerror = function () { rej(r.error); }; }
      catch (e) { rej(e); }
    });
    IDBP.catch(function () { IDBP = null; });
    return IDBP;
  }
  function myAid() { try { return String(sessionStorage.getItem('kt_active_agency_id') || localStorage.getItem('kt_active_agency_id') || ''); } catch (e) { return ''; } }
  function myUid() { return S.me && S.me.me ? String(S.me.me.id) : ''; }
  function idbPut(tk) {
    if (tk.cancelled || !tk.all.length || !myUid()) return;
    var rec = { lref: tk.lref, uid: myUid(), aid: myAid(), channel: tk.channel, label: tk.label || '', t0: tk.t0, pieces: tk.all.map(function (p) { return p.data; }), replaces: tk.id || tk.replaces || 0, diag: tk.diag || null, why: tk.why || '' };
    idb().then(function (db) { db.transaction('out', 'readwrite').objectStore('out').put(rec); }).catch(function () {});
  }
  function idbDel(tk) { idb().then(function (db) { db.transaction('out', 'readwrite').objectStore('out').delete(tk.lref); }).catch(function () {}); }
  function idbResume() {
    if (!w.indexedDB || S.resumed) return; S.resumed = true;
    idb().then(function (db) {
      var q = db.transaction('out', 'readonly').objectStore('out').getAll();
      q.onsuccess = function () {
        (q.result || []).forEach(function (o) {
          var age = Date.now() - (o.t0 || 0);
          if (age > 86400000) { db.transaction('out', 'readwrite').objectStore('out').delete(o.lref); return; }
          if (o.uid !== myUid() || o.aid !== myAid() || OUTBOX.some(function (x) { return x.lref === o.lref; })) return;
          var tk = { channel: o.channel, label: o.label, id: null, all: (o.pieces || []).map(function (p, i) { return { seq: i, data: p, ok: false }; }), released: true, resumed: true,
            t0: o.t0, ref: newRef(), lref: o.lref, replaces: o.replaces || 0, fails: 0, diag: o.diag, why: (o.why || 'other') + '&resumed=1', out: 'sending', ui: null, wantStart: true };
          tk.seq = tk.all.length;
          OUTBOX.unshift(tk);
          if (age < RESUME_MS) { setOut(tk, 'sending'); pump(tk); } else setOut(tk, 'failed', 'Not sent earlier');
        });
      };
    }).catch(function () {});
  }
  w.addEventListener('pagehide', function () { OUTBOX.forEach(function (tk) { if (tk.out === 'sending' || tk.out === 'waiting') idbPut(tk); }); });

  function teardown(tk) {
    tk.stopped = true;
    if (S.eng && S.eng.tk === tk) S.eng.tk = null;   // the engine keeps running (warm) for the next press
    // The microphone itself stays open while a talk button is on screen (warm); cool() closes it.
    if (tk.stream && tk.stream !== S.warm) { try { tk.stream.getTracks().forEach(function (x) { x.stop(); }); } catch (e) {} }
    keepWarm();
    clearTimeout(tk.cap); clearTimeout(tk.micT); clearTimeout(tk.relT); clearTimeout(tk.goT);
  }
  /* Let go of a talk whose microphone never answered after the release: the button is free again. */
  function forceEnd(tk) {
    if (!tk || tk.forced) return;
    tk.forced = true; teardown(tk); if (S.talk === tk) S.talk = null;
    if (tk.id) api().post('/walkie/talk/' + tk.id + '/end', { chunks: 0, discard: true }, { quiet: true }).catch(function () {});
    else if (tk.wantStart) tk.discardOnStart = true;
    tk.ui && tk.ui.state('idle');
  }
  function talkEnd() {
    var tk = S.talk; if (!tk) return;
    tk.released = true;
    tk.why = (S.endWhy || 'other') + '&held=' + (Date.now() - tk.t0); S.endWhy = '';
    var micDead = tk.stream && !tk.real && (tk.lead || 0) > RATE * 0.4;   // held long enough to talk, and the microphone gave nothing
    if (micDead) {
      tk.forced = true; teardown(tk); if (S.talk === tk) S.talk = null; tk.ui && tk.ui.state('idle');
      if (tk.id) api().post('/walkie/talk/' + tk.id + '/end', { chunks: 0, discard: true }, { quiet: true }).catch(function () {});
      else if (tk.wantStart) tk.discardOnStart = true;
      micFail(tk.ui);
      return;
    }
    if (!tk.wantStart && !(tk.stream && (tk.fill > 0 || tk.seq > 0))) {   // let go before anything was recorded: no talk at all
      tk.forced = true; teardown(tk); if (S.talk === tk) S.talk = null; tk.ui && tk.ui.state('idle'); return;
    }
    if (!tk.stream) {   // the microphone has not answered yet: finish when it does (gotMic), but never wait forever
      if (tk.failed) S.talk = null;
      else { clearTimeout(tk.relT); tk.relT = setTimeout(function () { forceEnd(tk); }, 8000); }
      return;
    }
    if (tk.fill > 0) piece(tk);
    teardown(tk);
    cue('release');   // roger: the mic is already off
    S.talk = null;
    var ui = tk.ui;
    ui && ui.state('idle');   // the button lets go at once; the status line follows the talk from here
    tk.diag = micDiag(tk);
    // Real sound at first, then the microphone went (almost) entirely to digital zero: another app took it. Not sent.
    if (tk.diag.zero_pct >= 90 && (tk.rawN || 0) > RATE) {
      tk.cancelled = true; clearTimeout(tk.pumpT);
      if (tk.id) api().post('/walkie/talk/' + tk.id + '/end', { chunks: 0, discard: true, diag: tk.diag }, { quiet: true }).catch(function () {});
      else tk.discardOnStart = true;
      micFail(ui); return;
    }
    if (ui) ui._outTk = tk;
    tk.wantStart = true;
    OUTBOX.unshift(tk); if (OUTBOX.length > 20) OUTBOX.length = 20;
    setOut(tk, tk.out === 'waiting' ? 'waiting' : 'sending', tk.outWhy);
    setTimeout(function () { if (!tk.cancelled && tk.out !== 'sent') idbPut(tk); }, 800);
    pump(tk);
  }
  /* The talk's microphone, for the record (walkie_transmissions.mic_diag): what was really applied, how long it gave
     nothing at the start, how much raw near-zero, its level, a short hash of its name, the app build. */
  function micDiag(tk) {
    var o = {}, tr = null;
    try { tr = tk.stream && tk.stream.getAudioTracks()[0]; var s = tr && tr.getSettings ? tr.getSettings() : {}; o.ns = s.noiseSuppression === undefined ? null : !!s.noiseSuppression; o.ec = s.echoCancellation === undefined ? null : !!s.echoCancellation; o.agc = s.autoGainControl === undefined ? null : !!s.autoGainControl; o.sr = s.sampleRate || (S.eng && S.eng.c && S.eng.c.sampleRate) || null; } catch (e) {}
    try { var lb = (tr && tr.label) || '', h = 2166136261; for (var i = 0; i < lb.length; i++) { h ^= lb.charCodeAt(i); h = Math.imul(h, 16777619) >>> 0; } o.ch = lb ? h.toString(36) : ''; } catch (e) {}
    o.lead_ms = Math.round((tk.lead || 0) * 1000 / RATE);
    o.zero_pct = tk.rawN ? Math.round(1000 * (tk.rawZero || 0) / tk.rawN) / 10 : 100;
    o.rms_db = tk.rawN ? Math.round(10 * Math.log10((tk.rawSq || 0) / tk.rawN + 1e-12)) : null;
    o.nf_db = tk.nf ? Math.round(20 * Math.log10(tk.nf)) : null;
    o.hp = 1; o.warm = !!(S.lat && S.lat.warm);
    o.app = S.nativeBuild ? 'android b' + S.nativeBuild : 'web';
    return o;
  }
  /* The microphone gave nothing (or was taken away): say so where the person was talking, in plain words. */
  function micFail(ui) {
    var msg = T('Not sent: your microphone didn\'t pick anything up. Another app may be using it - close it and try again.');
    try { var el = ui && ui.stEl && ui.stEl(); if (el) { el.textContent = '⚠️ ' + msg; el.classList.add('wt-out-fail'); } } catch (e) {}
    toast('🎙', 'Not sent: your microphone didn\'t pick anything up', 'Another app may be using it - close it and try again.', '#DC2626');
  }

  /* A talk of mine in Recent talks: how far it got (2026-12-04). */
  function rcvLabel(it) {
    var m = it.sent || 0, r = it.received || 0, h = it.heard || 0;
    if (!m) return '✓ ' + T('Sent') + ' · ' + T('nobody could hear it');
    if (/^dm:/.test(it.channel || '')) return it.busy ? '✓✓ ' + T('Busy, can\'t talk') : h ? '✓✓ ' + T('Heard') : r ? '✓✓ ' + T('Received') : '✓ ' + T('Sent');
    return (r ? '✓✓ ' : '✓ ') + T('Received') + ' ' + r + '/' + m + (h ? ' · ' + T('heard') + ' ' + h : '') + (it.busy ? ' · ' + it.busy + ' ' + T('busy') : '');
  }

  /* ---- boot ---- */
  function load() {
    return api().get('/walkie/me').then(function (r) {
      emit('kt:walkie-me', r || null);
      if (!r || !r.enabled) { S.me = r && r.me ? r : null; S.bell = null; return r; }
      S.me = r; S.bell = r.bell; S.bellKey = null;
      setTimeout(idbResume, 1500);   // talks kept on this device from before (sent/received, 2026-12-04)
      var n = native();
      if (n && n.status) {
        n.status().then(function (st) {
          S.nativeOn = !!(st && st.configured && String(st.userId) === String(r.me.id));
          S.nativeBuild = +(st && st.build) || 0;
          if (st && st.mic) { S.micOk = true; warm(); }   // the app holds the microphone permission: keep it ready (3.13.10)
          var bk = 'kt-wt-build-' + r.me.id;
          if (S.nativeOn && st.pushToken && ls(bk) !== String(S.nativeBuild)) {
            api().request('/walkie/prefs', { method: 'PUT', body: { app_build: String(S.nativeBuild), push_token: st.pushToken }, quiet: true }).then(function () { ls(bk, String(S.nativeBuild)); }, function () {});
          }
          if (!S.nativeOn && st && st.pushToken) {
            api().post('/walkie/device', { push_token: st.pushToken, platform: 'android', app_build: st.build || '' }, { quiet: true }).then(function (x) {
              return n.configure({ base: location.origin, secret: x.secret, userId: String(r.me.id), name: r.me.name });
            }).then(function () { S.nativeOn = true; }).catch(function () {});
          }
        }).catch(function () {});
      }
      return r;
    }, function (e) {
      S.me = null; S.bell = null; emit('kt:walkie-me', null);
      var n = native(); if (n && n.disable && e && (e.status === 401 || e.status === 403)) { try { n.disable(); } catch (x) {} }
      throw e;
    });
  }
  function boot() {
    if (S.booted) return;
    if (!isStaff() || !api()) return;
    S.booted = true;
    load().then(function () { if (S.bell) inbox(); }).catch(function () {}).then(pollLoop);
    // A hidden tab's timers slow down: on return, ask straight away.
    // In the Android app a notification tap / Reply lands its deep link ~0.6 s after the app comes back (MainActivity
    // handleDeepLink): wait for it, so a talk it opens #walkie for is not first drawn as a floating reply card.
    d.addEventListener('visibilitychange', function () {
      if (d.hidden) { coolSoon(); return; }
      if (!S.me) return;
      claim(); warm();
      if (Date.now() - S.lastInbox > 3000) { if (S.nativeOn) setTimeout(inbox, 900); else inbox(); }
    });
    css();
  }
  var tries = 0;
  (function waitBody() { if (isStaff() && api()) return boot(); if (++tries < 120) setTimeout(waitBody, 1000); })();

  /* ---- styles (house look: tight controls, navy-teal) ---- */
  function css() {
    if (d.getElementById('kt-wt-css')) return;
    var s = d.createElement('style'); s.id = 'kt-wt-css';
    s.textContent = ''
      + '#kt-wt-card{position:fixed;right:16px;bottom:16px;z-index:2147483000;width:min(340px,calc(100vw - 32px));background:#fff;border:1px solid #CBD5E1;border-left:5px solid #159FB4;border-radius:14px;box-shadow:0 12px 32px rgba(15,23,42,.22);padding:12px 14px;font-size:14px;}'
      + '#kt-wt-card.em{border-left-color:#DC2626;}#kt-wt-card .wt-ch{font-size:12px;font-weight:800;color:#0E7490;text-transform:uppercase;letter-spacing:.04em;}#kt-wt-card.em .wt-ch{color:#B91C1C;}'
      + '#kt-wt-card .wt-who{margin:4px 0 9px;font-size:15px;}#kt-wt-card .wt-act{display:flex;gap:6px;flex-wrap:wrap;}#kt-wt-card .btn{height:30px;padding:0 10px;font-size:13px;}'
      + '@media (max-width:760px){#kt-wt-card{bottom:calc(env(safe-area-inset-bottom,0px) + 84px);}}'
      + '#kt-wt-card .wt-livedot{display:inline-block;width:9px;height:9px;border-radius:50%;background:#16A34A;margin-right:7px;vertical-align:1px;animation:wtLive 1s ease-in-out infinite;}#kt-wt-card.em .wt-livedot{background:#DC2626;}#kt-wt-card.ended .wt-livedot{animation:none;background:#94A3B8;}'
      + '@keyframes wtLive{50%{opacity:.25;}}'
      + '#kt-wt-card.wt-rc{width:min(360px,calc(100vw - 24px));padding:10px 12px 12px;color:#0F172A;}'
      + '#kt-wt-card.wt-rc .wt-ch{display:flex;align-items:center;justify-content:space-between;gap:8px;}'
      + '#kt-wt-card button.wt-rx{width:28px;height:28px;min-width:0;min-height:0;padding:0;border:0;border-radius:8px;background:transparent;color:#334155;font-size:15px;font-weight:800;cursor:pointer;}#kt-wt-card button.wt-rx:hover{background:#F1F5F9;}'
      + '#kt-wt-card .wt-rbody{display:flex;align-items:center;gap:12px;margin-top:6px;}'
      + '#kt-wt-card button.wt-rmic{flex:0 0 auto;width:96px;height:96px;min-height:0;border-radius:50%;border:0;background:radial-gradient(circle at 35% 30%,#2DB3C7,#0E5A75);color:#fff;font-size:44px;box-shadow:0 8px 22px rgba(14,90,117,.35);cursor:pointer;touch-action:none;user-select:none;-webkit-user-select:none;-webkit-touch-callout:none;transition:transform .08s;}'
      + '#kt-wt-card button.wt-rmic.on{transform:scale(.96);background:radial-gradient(circle at 35% 30%,#F87171,#B91C1C);box-shadow:0 0 0 9px rgba(220,38,38,.15),0 8px 22px rgba(185,28,28,.35);}'
      + '#kt-wt-card button.wt-rmic:focus-visible{outline:3px solid #0E7490;outline-offset:3px;}'
      + '#kt-wt-card .wt-rside{flex:1;min-width:0;}#kt-wt-card.wt-rc .wt-who{margin:0 0 3px;}#kt-wt-card .wt-rst{font-size:13px;font-weight:600;color:#334155;margin-bottom:8px;}'
      + '#kt-wt-card .btn[hidden]{display:none;}'
      /* phones: the reply mic big and central (2026-11-28, Anthony: "the mic button needs to be bigger") */
      + '@media (max-width:600px){#kt-wt-card.wt-rc .wt-rbody{flex-direction:column;align-items:stretch;gap:8px;}#kt-wt-card.wt-rc button.wt-rmic{align-self:center;width:clamp(150px,44vw,172px);height:clamp(150px,44vw,172px);font-size:clamp(62px,18vw,74px);order:2;}'
      +   '#kt-wt-card.wt-rc .wt-rside{display:contents;}#kt-wt-card.wt-rc .wt-who{order:1;}#kt-wt-card.wt-rc .wt-rst{order:3;text-align:center;margin:0;}#kt-wt-card.wt-rc .wt-act{order:4;justify-content:center;}}'
      /* THE TALK BUTTON IS ORANGE (2026-11-28, Anthony: "the hold-to-talk mic button should be a bold ORANGE that stands
         out"). Same everywhere (this screen, the top-bar popover, the phone sheet, the reply card): bright #F97316 rim
         into a #C2410C middle so the white mic sits on 5.2:1 (white on #F97316 alone is 2.8:1); transmitting = deeper
         #9A3412 with a glowing orange ring; someone else talking = slate; the emergency channel keeps red. A functional
         colour: white-label tints never restyle it. */
      + '.kt-ptt-o{background:radial-gradient(circle at 50% 50%,#C2410C 0,#C2410C 44%,#EA580C 68%,#F97316 100%) !important;color:#fff !important;box-shadow:0 8px 22px rgba(194,65,12,.38),inset 0 2px 0 rgba(255,255,255,.25) !important;}'
      + '.kt-ptt-o:hover{filter:brightness(1.05);}'
      + '.kt-ptt-o.on{background:radial-gradient(circle at 50% 50%,#9A3412 0,#9A3412 50%,#C2410C 78%,#EA580C 100%) !important;box-shadow:0 0 0 8px rgba(249,115,22,.30),0 0 26px 8px rgba(249,115,22,.45) !important;animation:ktPttGlow 1.1s ease-in-out infinite;}'
      + '@keyframes ktPttGlow{50%{box-shadow:0 0 0 12px rgba(249,115,22,.18),0 0 32px 12px rgba(249,115,22,.30);}}'
      + '.kt-ptt-o.busy:not(.on){background:radial-gradient(circle at 50% 50%,#475569 0,#475569 50%,#64748B 100%) !important;box-shadow:0 0 0 3px rgba(100,116,139,.25) !important;}'
      + '.kt-ptt-o.em:not(.busy){background:radial-gradient(circle at 50% 50%,#991B1B 0,#991B1B 46%,#B91C1C 72%,#DC2626 100%) !important;box-shadow:0 8px 22px rgba(153,27,27,.4) !important;}'
      + '.kt-ptt-o.em.on{background:radial-gradient(circle at 50% 50%,#7F1D1D 0,#7F1D1D 50%,#991B1B 100%) !important;box-shadow:0 0 0 8px rgba(220,38,38,.28),0 0 26px 8px rgba(220,38,38,.4) !important;}'
      + '.kt-ptt-o[disabled]{opacity:.45;}.kt-ptt-o .wt-mic{display:block;margin:auto;filter:drop-shadow(0 1px 1px rgba(0,0,0,.25));}'
      + '@media (prefers-reduced-motion:reduce){.kt-ptt-o.on{animation:none;}}'
      + '.wt-wrap{display:grid;grid-template-columns:minmax(250px,320px) 1fr;gap:12px;height:560px;min-height:0;}'
      + '.wt-list{display:flex;flex-direction:column;min-height:0;background:#fff;border:1px solid #E2E8F0;border-radius:12px;overflow:hidden;}'
      + '.wt-lhead{padding:8px;border-bottom:1px solid #E2E8F0;background:#F8FAFC;flex:0 0 auto;}.wt-q{display:block;width:100%;height:30px;border:1px solid #CBD5E1;border-radius:8px;padding:0 9px;font-size:13px;box-sizing:border-box;}'
      + '.wt-scroll{flex:1;min-height:0;overflow-y:auto;overflow-x:hidden;overscroll-behavior:contain;scrollbar-width:thin;scrollbar-color:#CBD5E1 transparent;}.wt-scroll::-webkit-scrollbar{width:6px;}.wt-scroll::-webkit-scrollbar-thumb{background:#CBD5E1;border-radius:6px;}'
      + '.wt-gh[data-gtog]{cursor:pointer;user-select:none;}.wt-gh[data-gtog]:hover{filter:brightness(.97);}.wt-gh[data-gtog]:focus-visible{outline:2px solid #0E7490;outline-offset:-2px;}'
      + '.wt-gchev{display:inline-block;margin-right:5px;transition:transform .15s;}.wt-gcol .wt-gchev{transform:rotate(-90deg);}'
      + '.wt-list:not(.wt-searching) .wt-grp.wt-gcol > .wt-row{display:none !important;}'
      + '.wt-gh{position:sticky;top:0;z-index:1;display:flex;justify-content:space-between;gap:6px;padding:6px 12px;font-size:11px;font-weight:800;letter-spacing:.05em;text-transform:uppercase;color:#0E7490;background:#F1F7F9;border-bottom:1px solid #E2E8F0;}.wt-gn{font-weight:700;color:#64748B;text-transform:none;letter-spacing:0;white-space:nowrap;}'
      + '.wt-row{display:flex;align-items:center;gap:9px;width:100%;padding:5px 12px;border:0;border-bottom:1px solid #F1F5F9;background:#fff;text-align:left;font-size:13.5px;cursor:pointer;min-height:38px;}.wt-row:hover{background:#F0FAFC;}.wt-row.on{background:#E0F4F7;box-shadow:inset 3px 0 0 #159FB4;}'
      + '.wt-rt{display:flex;flex-direction:column;min-width:0;flex:1;}.wt-nm{white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}.wt-sub{font-size:12px;color:#64748B;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}'
      + '.wt-row .wt-live{margin-left:auto;font-size:11.5px;font-weight:700;color:#B45309;white-space:nowrap;}.wt-ico{width:26px;text-align:center;font-size:17px;flex:0 0 26px;}'
      + '.wt-av{position:relative;display:inline-flex;flex:0 0 auto;}.wt-dot{position:absolute;right:-1px;bottom:-1px;width:9px;height:9px;border-radius:50%;background:#16A34A;border:2px solid #fff;}.wt-dot.ph{background:#159FB4;}'
      + '.wt-empty{padding:12px;font-size:13px;color:#64748B;}'
      + '.wt-right{display:flex;flex-direction:column;gap:12px;min-height:0;min-width:0;}'
      + '.wt-talk{background:#fff;border:1px solid #E2E8F0;border-radius:12px;padding:10px 14px;flex:0 0 auto;}'
      + '.wt-tto{font-size:13px;font-weight:700;color:#475569;}.wt-chg{border:0;background:none;padding:0;min-height:0;color:#0E7490;font-size:13px;font-weight:700;cursor:pointer;text-decoration:underline;text-underline-offset:2px;}'
      + '.wt-head{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap;}.wt-head h2{margin:0;font-size:17px;}.wt-state{font-size:13px;font-weight:700;color:#B45309;}'
      + '.wt-ptt{display:flex;flex-direction:column;align-items:center;gap:6px;margin:8px 0 4px;}'
      + '.wt-btn{width:136px;height:136px;border-radius:50%;border:0;background:radial-gradient(circle at 35% 30%,#2DB3C7,#0E5A75);color:#fff;font-size:58px;line-height:1;box-shadow:0 10px 26px rgba(14,90,117,.35);cursor:pointer;touch-action:none;user-select:none;-webkit-user-select:none;-webkit-touch-callout:none;transition:transform .08s;}'
      + '.wt-btn:active,.wt-btn.on{transform:scale(.96);background:radial-gradient(circle at 35% 30%,#F87171,#B91C1C);box-shadow:0 0 0 10px rgba(220,38,38,.15),0 10px 26px rgba(185,28,28,.35);}.wt-btn[disabled]{opacity:.45;cursor:not-allowed;}'
      + '.wt-ptt .wt-nudge{height:28px;min-height:0;padding:0 12px;font-size:12.5px;font-weight:700;border-radius:14px;}.wt-ptt .wt-nudge[hidden]{display:none;}'
      + '.wt-hint{font-size:12px;color:#64748B;text-align:center;}.wt-tip{cursor:help;color:#64748B;font-size:13px;}'
      + '.wt-recent{display:flex;flex-direction:column;flex:1;min-height:0;background:#fff;border:1px solid #E2E8F0;border-radius:12px;overflow:hidden;}'
      + 'button.wt-rtog{display:inline-flex;align-items:center;gap:6px;border:0;background:none;padding:2px 4px;min-height:0;margin:0;color:#0F172A;font:inherit;cursor:pointer;border-radius:6px;}button.wt-rtog:hover{background:#EEF2F6;}'
      + '.wt-rchev{display:inline-block;font-size:12px;color:#475569;transition:transform .15s;}'
      + '@media (min-width:861px){.wt-recent.wt-rcol{flex:0 0 auto;}.wt-recent.wt-rcol .wt-rchev{transform:rotate(-90deg);}.wt-recent.wt-rcol .wt-chips,.wt-recent.wt-rcol .wt-auto,.wt-recent.wt-rcol [data-wt-hist]{display:none;}.wt-recent.wt-rcol .wt-rhead{border-bottom:0;}}'
      + '@media (max-width:860px){button.wt-rtog{display:none;}}'
      + '.wt-rhead{display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding:7px 10px;border-bottom:1px solid #E2E8F0;background:#F8FAFC;flex:0 0 auto;}.wt-rt-title{font-size:13px;}'
      + '.wt-chips{display:flex;gap:4px;flex-wrap:wrap;}.wt-wrap .wt-chips button.wt-chip{height:26px;min-height:0;padding:0 10px;border-radius:13px;border:1px solid #CBD5E1;background:#fff;font-size:12.5px;line-height:24px;font-weight:600;color:#334155;cursor:pointer;box-shadow:none;}.wt-wrap .wt-chips button.wt-chip.on{background:#0E7490;border-color:#0E7490;color:#fff;}'
      + '.wt-auto{margin-left:auto;font-size:12.5px;color:#334155;display:inline-flex;align-items:center;gap:5px;white-space:nowrap;cursor:pointer;}'
      + '.wt-day{position:sticky;top:0;z-index:1;padding:5px 12px;font-size:11px;font-weight:800;letter-spacing:.05em;text-transform:uppercase;color:#475569;background:#F8FAFC;border-bottom:1px solid #EEF2F6;}'
      + '.wt-msg{display:flex;align-items:center;gap:10px;padding:7px 8px 7px 12px;border-bottom:1px solid #F1F5F9;}.wt-msg:hover{background:#F0FAFC;}.wt-msg.new{box-shadow:inset 3px 0 0 #159FB4;background:#F5FBFC;}.wt-msg.new .wt-m1 b{font-weight:800;}.wt-msg.em{box-shadow:inset 3px 0 0 #DC2626;}'
      + '.wt-mb{flex:1;min-width:0;}.wt-m1{font-size:13.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}.wt-m1 b{font-weight:600;}.wt-to{color:#94A3B8;}.wt-m2{font-size:12px;color:#64748B;margin-top:1px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}'
      + '.wt-new{display:inline-block;margin-left:6px;padding:0 6px;border-radius:8px;background:#159FB4;color:#fff;font-size:10.5px;font-weight:800;vertical-align:1px;}'
      + '.wt-prog{height:3px;border-radius:2px;margin-top:4px;overflow:hidden;}.wt-msg.playing .wt-prog{background:#E2E8F0;}.wt-prog i{display:block;height:100%;width:0;background:#159FB4;}'
      + '.wt-play{flex:0 0 36px;width:36px;height:36px;min-height:0;padding:0;border-radius:50%;border:0;background:#0E7490;color:#fff;font-size:14px;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;}.wt-play:hover{background:#0B5F75;}.wt-msg.playing .wt-play{background:#B91C1C;}'
      + '.wt-back{flex:0 0 30px;width:30px;height:30px;min-height:0;padding:0;border-radius:8px;border:1px solid #CBD5E1;background:#fff;color:#0E7490;font-size:15px;cursor:pointer;}.wt-back:hover{background:#F0FAFC;}.wt-back-sp{flex:0 0 30px;}'
      + '.wt-more{flex:0 0 28px;width:28px;height:30px;min-height:0;padding:0;border:0;background:none;font-size:18px;color:#475569;cursor:pointer;border-radius:8px;}.wt-more:hover{background:#F1F5F9;}'
      + '.wt-badge{display:inline-block;min-width:16px;padding:0 5px;border-radius:8px;background:#DC2626;color:#fff;font-size:11px;line-height:16px;}.wt-badge[hidden]{display:none;}'
      + '.wt-seg{display:none;}'
      + '@media (max-width:860px){.wt-wrap{display:flex;flex-direction:column;gap:8px;}.wt-right{display:contents;}.wt-talk{order:1;padding:8px 12px;}'
      + '.wt-seg{order:2;display:flex;gap:4px;background:#EEF2F6;border-radius:10px;padding:3px;flex:0 0 auto;}.wt-seg button{flex:1;height:32px;min-height:0;border:0;border-radius:8px;background:none;font-size:13.5px;font-weight:700;color:#475569;}.wt-seg button.on{background:#fff;color:#0E7490;box-shadow:0 1px 3px rgba(15,23,42,.12);}'
      + '.wt-list,.wt-recent{order:3;flex:1;min-height:0;}.wt-wrap:not(.show-recent) .wt-recent{display:none;}.wt-wrap.show-recent .wt-list{display:none;}'
      + '.wt-btn{width:clamp(150px,46vw,180px);height:clamp(150px,46vw,180px);font-size:clamp(64px,19vw,78px);}.wt-ptt{margin:4px 0 2px;}.wt-hint{display:none;}.wt-head h2{font-size:15px;}.wt-talk .wt-links{margin:2px 0 0;font-size:12.5px;gap:10px;}.wt-rhead .wt-rt-title{display:none;}}'
      + '.wt-sec{font-size:12px;font-weight:800;letter-spacing:.05em;text-transform:uppercase;color:#0E7490;margin:16px 0 8px;}'
      + '.wt-set{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(230px,100%),1fr));gap:10px;}.wt-set label{display:block;font-size:12px;font-weight:700;color:#334155;margin-bottom:3px;}.wt-set select,.wt-set input[type=text],.wt-set input[type=number]{width:100%;height:30px;border:1px solid #CBD5E1;border-radius:8px;padding:0 8px;font-size:13px;}'
      + '.wt-rng{display:flex;align-items:center;gap:8px;height:30px;}.wt-rng input[type=range]{flex:1;min-width:90px;height:6px;margin:0;accent-color:#159FB4;}.wt-rng span{font-size:12px;color:#475569;min-width:38px;text-align:right;font-variant-numeric:tabular-nums;}.wt-rng .btn{height:30px;font-size:13px;white-space:nowrap;}'
      + '.wt-note{font-size:12.5px;color:#475569;background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:8px 10px;margin-top:10px;}'
      + '.wt-alerts{background:#FFFBEB;border-color:#FDE68A;color:#78350F;}.wt-alerts.ok{background:#F0FDFA;border-color:#99F6E4;color:#134E4A;}'
      + '.wt-links{display:flex;gap:14px;flex-wrap:wrap;align-items:center;justify-content:center;margin:4px 0 8px;font-size:13px;}.wt-links a{color:#0E7490;font-weight:700;text-decoration:none;}.wt-links a:hover{text-decoration:underline;}'
      + '.wt-dndon{font-size:12.5px;font-weight:700;color:#B45309;}.wt-card .wt-links{justify-content:flex-start;margin-top:10px;}'
      /* custom channels (2026-11-28): ＋ row, the ⋮ by a selected channel, Manage channels + the editor popups */
      + '.wt-row.wt-addch .wt-ico{color:#0E7490;font-weight:800;}.wt-row.wt-addch .wt-nm{color:#0E7490;font-weight:700;}'
      + '.wt-head .wt-chmore{align-self:center;height:26px;}.wt-head .wt-chmore[hidden]{display:none;}'
      + '.wt-mrow{display:flex;align-items:center;gap:10px;padding:7px 4px 7px 8px;border-bottom:1px solid #F1F5F9;cursor:pointer;border-radius:8px;}.wt-mrow:hover{background:#F0FAFC;}'
      + '.wt-fl{display:block;font-size:12px;font-weight:700;color:#334155;margin:10px 0 4px;}.wt-ed .wt-fl:first-child{margin-top:0;}.wt-flrow{display:flex;justify-content:space-between;align-items:baseline;gap:8px;}.wt-cnt{font-weight:600;color:#0E7490;}'
      + '.wt-in{display:block;width:100%;height:30px;border:1px solid #CBD5E1;border-radius:8px;padding:0 9px;font-size:13px;box-sizing:border-box;background:#fff;color:#0F172A;}'
      + '.wt-icons{display:flex;flex-wrap:wrap;gap:4px;}button.wt-ic{width:32px;height:30px;min-height:0;min-width:0;padding:0;border:1px solid #CBD5E1;border-radius:8px;background:#fff;font-size:16px;line-height:1;cursor:pointer;box-shadow:none;}button.wt-ic.on{border-color:#0E7490;background:#E0F4F7;box-shadow:inset 0 0 0 1px #0E7490;}'
      + '.wt-edq{display:flex;gap:10px;align-items:center;flex-wrap:wrap;}.wt-edq .wt-in{flex:1 1 180px;width:auto;}'
      + '.wt-plist{margin-top:6px;border:1px solid #E2E8F0;border-radius:10px;overflow:hidden;}'
      + '.wt-pgh{padding:5px 10px;font-size:11px;font-weight:800;letter-spacing:.05em;text-transform:uppercase;color:#0E7490;background:#F1F7F9;border-bottom:1px solid #E2E8F0;}'
      + '.wt-prow{display:flex;align-items:center;gap:9px;padding:5px 10px;border-bottom:1px solid #F1F5F9;cursor:pointer;min-height:36px;font-size:13.5px;margin:0;font-weight:400;}.wt-prow:hover{background:#F0FAFC;}.wt-prow input{flex:0 0 auto;width:16px;height:16px;margin:0;accent-color:#0E7490;}'
      + '.wt-names{margin:0;padding-left:18px;font-size:13.5px;line-height:1.7;color:#0F172A;}';
    d.head.appendChild(s);
  }

  /* ---- the #walkie screen ---- */
  function fmtWhen(s) { var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(s || ''); if (!m) return s || ''; var h = +m[4], ap = h >= 12 ? 'PM' : 'AM'; h = h % 12 || 12; return ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][+m[2] - 1] + ' ' + (+m[3]) + ', ' + h + ':' + m[5] + ' ' + ap; }
  function avatar(p) { try { if (KT.avatar) return KT.avatar(p.name, { size: 26, photoUrl: p.photo_url, sex: p.sex, userId: p.id }); } catch (e) {} return '<span class="wt-ico">👤</span>'; }

  function render(main) {
    css();
    /* ONE REPLY SURFACE (2026-11-29, Anthony: "when I hit reply on the android notification this shows up twice"). Reply
       on the phone's notification brings the app back, and the page asks walkie/inbox AT ONCE (visibilitychange) - the
       talk is still live, so it drew the floating reply card (hold-to-talk mic, Busy, ✕) while the page was still on
       its old screen; ~0.6 s later the app's deep link opened #walkie?ch=<them> - this screen, with its own big mic on
       the same person - and the card stayed on top: two mics. This screen IS the reply surface, so a reply card that is
       not being talked into goes when it opens (and the card is never made while this screen is open: showCard). */
    if (S.card && S.card.reply && !S.card.talking) hideCard();
    seen('read');   // the walkie-talkie is open: the rainbow edge (and the app's notification) has done its job
    main.innerHTML = '<div class="kt-section"><div class="kt-hero"><div class="kt-hero-greet">' + WT_MARK + esc(T('WALKIE-TALKIE')) + '</div><h1>' + esc(T('Walkie-talkie')) + '</h1>'
      + '<div class="kt-hero-sub">' + esc(T('Hold the button to talk. Everyone on the channel hears you live.')) + '</div></div><div id="wt-body"><div class="hr-sub" style="padding:12px 2px;">' + esc(T('Loading…')) + '</div></div></div>';
    var body = main.querySelector('#wt-body');
    if (!S.booted) boot();
    load().then(function (r) { draw(main, body, r); }, function (e) { body.innerHTML = '<div class="wt-note">' + esc(T(errMsg(e))) + '</div>'; });
  }

  /* THE SCREEN (redesigned 2026-11-27, Anthony: "the list of all users gets too long can you make this scrollable
     within the view and the table with the recorded walkie talkie needs to be redesigned to look better (things need
     to be quick and easy to use here)").
       - The screen fits the window (fit()): nothing below the talk button pushes it away. Each list scrolls inside
         its own panel (one scroll region each, slim bar); the page itself does not scroll.
       - LEFT "Talk to": one search box for channels and people, then Channels, then People grouped by centre under
         sticky headers, people on shift or with the phone listening first (green dot / 📱). Tap = select.
       - RIGHT: the talk panel (who is selected, the 🎙 button), then "Recent talks": a message-style list grouped by
         day, newest first; each talk = who → to whom, "2 min ago", length, a big ▶ with its own progress bar,
         ↩ Talk back, and ⋮ for the rest (KT.openActionMenu). Chips: All · To me · Mine · This channel; "Play next".
         New (not yet heard) talks are marked.
       - PHONE (≤860px): the talk panel stays on top and small; under it a two-way switch, Talk to | Recent talks,
         shows one list at a time in the space left. */
  var HSCOPE = 'all';
  function ago(s) {
    s = +s || 0;
    if (s < 45) return T('just now');
    if (s < 3600) return Math.max(1, Math.round(s / 60)) + ' ' + T('min ago');
    if (s < 86400) return Math.round(s / 3600) + ' ' + T('h ago');
    return '';
  }
  function hm(s) { var m = /[ T](\d{2}):(\d{2})/.exec(s || ''); if (!m) return ''; var h = +m[1]; return (h % 12 || 12) + ':' + m[2] + ' ' + (h >= 12 ? 'PM' : 'AM'); }
  function dayLabel(date, today) {
    if (date === today) return T('Today');
    var t = new Date(today + 'T12:00:00Z'); t.setUTCDate(t.getUTCDate() - 1);
    if (date === t.toISOString().slice(0, 10)) return T('Yesterday');
    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(date); if (!m) return date;
    var dd = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], 12));
    return ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'][dd.getUTCDay()] + ', ' + ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][+m[2] - 1] + ' ' + (+m[3]);
  }
  /* The fixed bars along the bottom of the window (the phone bar, which educators also get on a computer). */
  function bottomInset() {
    var h = 0, H = w.innerHeight, W = w.innerWidth;
    [].slice.call(d.body.children).forEach(function (el) {
      [el].concat([].slice.call(el.children || [])).forEach(function (x) {
        if (!x.getBoundingClientRect || x.id === 'kt-wt-card') return;
        var cs = w.getComputedStyle(x); if (cs.position !== 'fixed' || cs.display === 'none' || cs.visibility === 'hidden') return;
        var r = x.getBoundingClientRect();
        if (r.height > 0 && r.height < 160 && r.width > W * 0.6 && r.bottom >= H - 2) h = Math.max(h, H - r.top);
      });
    });
    return h;
  }
  function fitWrap(wrap) {
    if (!wrap || !d.body.contains(wrap)) return;
    var top = wrap.getBoundingClientRect().top + (w.scrollY || 0) - (w.scrollY || 0);
    var phone = w.innerWidth <= 860;
    var min = phone ? 430 : 470, hgt = Math.max(min, Math.floor(w.innerHeight - Math.max(0, top) - bottomInset() - 10));
    wrap.style.height = hgt + 'px';
    var se = d.scrollingElement || d.documentElement, over = se.scrollHeight - w.innerHeight;
    if (over > 0 && hgt > min) wrap.style.height = Math.max(min, hgt - over) + 'px';   // main's own bottom padding (room for the phone bar)
  }

  function draw(main, body, r) {
    if (!r.enabled) {
      body.innerHTML = '<div class="wt-note">' + esc(T('The walkie-talkie is switched off for your agency.')) + (r.can_admin ? '' : ' ' + esc(T('Ask an agency admin to turn it on.'))) + '</div>'
        + (r.can_admin ? '<div class="wt-links"><a href="' + AGENCY_LINK + '">⚙️ ' + esc(T('Agency walkie settings')) + '</a></div>' : '');
      return;
    }
    var q = (location.hash.split('?')[1] || '').split('&').reduce(function (a, kv) { var p = kv.split('='); if (p[0]) a[p[0]] = decodeURIComponent(p[1] || ''); return a; }, {});
    var all = S.lastAll = {}; r.channels.forEach(function (c) { all[c.key] = { key: c.key, label: c.label, icon: c.icon, can_talk: c.can_talk, emergency: c.emergency, talking: c.talking,
      custom: c.kind === 'custom', id: c.id, members: c.members, member_names: c.member_names, can_manage: !!c.can_manage }; });
    S.redraw = function (sel) { if (sel) S.sel = sel; load().then(function (r2) { if (d.body.contains(body)) draw(main, body, r2); }, function () {}); };
    r.people.forEach(function (p) { all[p.key] = { key: p.key, label: p.name, person: p, can_talk: true, talking: p.talking }; });
    var first = r.channels.filter(function (c) { return c.can_talk && !c.emergency; })[0] || r.channels[0] || null;
    /* THE LAST CHAT (2026-11-28, Anthony: "keep that as the last chat to make it easier to continue talking"): the person
       or channel last talked to or picked, kept per person and agency on the server (/walkie/me "last") - so a refresh,
       another device and the top-bar 📻 all open on it. Gone out of reach: the default channel. */
    S.sel = all[q.ch] ? q.ch : (S.sel && all[S.sel] ? S.sel : (r.last && all[r.last] ? r.last : (first ? first.key : null)));

    // People by centre: the agency-wide people (admins, no centre) first, then each centre; on shift / listening first.
    var groups = {}, order = [], LEAD = T('Admins and leaders');
    r.people.forEach(function (p) { var g = (p.centres && p.centres[0]) || LEAD; if (!groups[g]) { groups[g] = []; order.push(g); } groups[g].push(p); });
    order.sort(function (a, b) { return a === LEAD ? -1 : b === LEAD ? 1 : a.localeCompare(b); });
    function up(p) { return p.on_shift || p.listening ? 0 : 1; }
    var chRows = r.channels.map(function (c) {
      return '<button type="button" class="wt-row" data-ch="' + esc(c.key) + '" data-name="' + esc(String(c.label).toLowerCase()) + '"><span class="wt-ico">' + c.icon + '</span><span class="wt-rt"><span class="wt-nm" data-no-i18n>' + esc(c.label) + '</span>'
        + (c.can_talk ? (c.kind === 'custom' ? '<span class="wt-sub">' + esc(T('Custom channel')) + ' · ' + (+c.members || 0) + ' ' + esc(T('people')) + '</span>' : '') : '<span class="wt-sub">' + esc(T('Listen only')) + '</span>') + '</span>' + (c.talking ? '<span class="wt-live">' + esc(c.talking) + ' ' + esc(T('is talking')) + '</span>' : '') + '</button>';
    }).join('');
    // Admins and directors: make a channel of their own choosing (2026-11-28).
    if (r.can_channels) chRows += '<button type="button" class="wt-row wt-addch" data-wt-newch data-kt-iconized="1" data-name="' + esc(T('New channel').toLowerCase()) + '"><span class="wt-ico">＋</span><span class="wt-rt"><span class="wt-nm">' + esc(T('New channel')) + '</span><span class="wt-sub">' + esc(T('Pick the people in it')) + '</span></span></button>';
    var pRows = order.map(function (g) {
      var list = groups[g].slice().sort(function (a, b) { return up(a) - up(b) || String(a.name).localeCompare(String(b.name)); });
      var on = list.filter(function (p) { return up(p) === 0; }).length;
      return '<div class="wt-grp" data-grp data-gk="' + esc(g) + '"><div class="wt-gh" data-gtog role="button" tabindex="0" aria-expanded="true"><span data-no-i18n><span class="wt-gchev" aria-hidden="true">▾</span>' + esc(g) + '</span><span class="wt-gn">' + (on ? on + ' ' + esc(T('on now')) + ' · ' : '') + list.length + '</span></div>'
        + list.map(function (p) {
          var st = p.on_shift ? T('On shift') : (p.listening ? T('Phone listening') : '');
          return '<button type="button" class="wt-row" data-ch="' + esc(p.key) + '" data-name="' + esc(String(p.name).toLowerCase()) + '"><span class="wt-av">' + avatar(p) + (up(p) === 0 ? '<i class="wt-dot' + (p.on_shift ? '' : ' ph') + '"></i>' : '') + '</span>'
            + '<span class="wt-rt"><span class="wt-nm" data-no-i18n>' + esc(p.name) + '</span><span class="wt-sub">' + esc(T(p.role || '')) + (st ? ' · ' + esc(st) : '') + '</span></span>'
            + (p.talking ? '<span class="wt-live">' + esc(T('talking')) + '</span>' : '') + '</button>';
        }).join('') + '</div>';
    }).join('');
    var tipNote = native() ? T('This phone listens all the time, even with the screen off, unless you turn on Do not disturb.')
      : (/iPhone|iPad/.test(navigator.userAgent) ? T('On iPhone, talks arrive as a notification: tap it to listen.') : T('In a browser you hear talks only while a KiddieTrac tab is open. The Android app listens all the time.'));
    var chip = function (k, l) { return '<button type="button" class="wt-chip" data-scope="' + k + '">' + esc(T(l)) + '</button>'; };
    body.innerHTML = '<div class="wt-wrap" data-i18n-ctx="walkie" data-kt-nofill>'
      + '<div class="wt-list"><div class="wt-lhead"><input class="wt-q" type="search" data-wtq placeholder="' + esc(T('Search channels and people')) + '"></div>'
      + '<div class="wt-scroll" data-wt-lscroll><div class="wt-grp" data-grp data-gk="__channels"><div class="wt-gh wt-ghc" data-gtog role="button" tabindex="0" aria-expanded="true"><span><span class="wt-gchev" aria-hidden="true">▾</span>' + esc(T('Channels')) + '</span><span class="wt-gn">' + r.channels.length + '</span></div>' + chRows + '</div>'
      + (pRows || '<div class="wt-empty">' + esc(T('Nobody to call yet.')) + '</div>') + '<div class="wt-empty" data-wt-none hidden>' + esc(T('No match.')) + '</div></div></div>'
      + '<div class="wt-right"><div class="wt-talk"><div class="wt-head"><span class="wt-tto">' + esc(T('Talking to:')) + '</span><h2 data-wt-title data-no-i18n></h2><button type="button" class="wt-chg" data-wt-change data-kt-iconized="1">' + esc(T('change')) + '</button><button type="button" class="kt-ka-kebab wt-more wt-chmore" data-wt-chmore hidden aria-label="' + esc(T('Channel options')) + '" data-kttip="' + esc(T('Channel options')) + '">⋮</button><span class="wt-state" data-wt-state></span></div>'
      + '<div class="wt-ptt"><button type="button" class="wt-btn kt-ptt-o" data-wt-ptt data-kt-iconized="1" aria-label="' + esc(T('Hold to talk')) + '">' + MIC + '</button>'
      + '<div class="wt-hint">' + esc(T('Hold to talk, let go to finish.')) + (matchMedia('(pointer:fine)').matches ? ' ' + esc(T('On a computer you can hold the spacebar.')) : '') + '</div>'
      + '<button type="button" class="btn wt-nudge" data-wt-nudge data-kt-iconized="1" data-kttip="' + esc(T('Not answering? Ring their phone')) + '">🔔 ' + esc(T('Alert')) + '</button></div>'
      + '<div data-wt-alerts></div><div class="wt-links">' + (r.prefs && r.prefs.dnd ? '<span class="wt-dndon">🔕 ' + esc(T('Do not disturb is on')) + '</span>' : '')
      + '<a href="' + MY_LINK + '">⚙️ ' + esc(T('My walkie settings')) + '</a>' + (r.can_admin ? '<a href="' + AGENCY_LINK + '">⚙️ ' + esc(T('Agency walkie settings')) + '</a>' : '')
      + (r.can_channels ? '<a href="#walkie" data-wt-manage>👥 ' + esc(T('Manage channels')) + '</a>' : '')
      + '<span class="wt-tip" data-kttip="' + esc(tipNote + ' ' + T('The emergency channel always plays.') + ' ' + T('Talks are kept for') + ' ' + (r.settings.retention_days || 30) + ' ' + T('days, encrypted.')) + '">ⓘ</span></div></div>'
      + '<div class="wt-seg" role="tablist"><button type="button" role="tab" data-seg="list">' + esc(T('Talk to')) + '</button><button type="button" role="tab" data-seg="recent">' + esc(T('Recent talks')) + ' <span class="wt-badge" data-wt-newn hidden></span></button></div>'
      + '<div class="wt-recent"><div class="wt-rhead"><button type="button" class="wt-rtog" data-wt-rtog aria-expanded="true" data-kt-iconized="1"><span class="wt-rchev" aria-hidden="true">▾</span><b class="wt-rt-title">' + esc(T('Recent talks')) + '</b><span class="wt-badge" data-wt-newn2 hidden></span></button><div class="wt-chips" data-kt-noband>' + chip('all', 'All') + chip('to_me', 'To me') + chip('mine', 'Mine') + chip('channel', 'This channel') + '</div>'
      + '<label class="wt-auto"><input type="checkbox" data-wt-auto> ' + esc(T('Play next')) + '</label></div>'
      + '<div class="wt-scroll" data-wt-hist></div></div></div></div>';

    var wrap = body.querySelector('.wt-wrap');
    var title = body.querySelector('[data-wt-title]'), btn = body.querySelector('[data-wt-ptt]'), state = body.querySelector('[data-wt-state]');
    screenAlerts(body.querySelector('[data-wt-alerts]'));
    var segView = 'list';
    function seg(v) {
      segView = v; wrap.classList.toggle('show-recent', v === 'recent');
      body.querySelectorAll('[data-seg]').forEach(function (b) { var on = b.getAttribute('data-seg') === v; b.classList.toggle('on', on); b.setAttribute('aria-selected', on ? 'true' : 'false'); });
    }
    body.querySelectorAll('[data-seg]').forEach(function (b) { b.addEventListener('click', function () { seg(b.getAttribute('data-seg')); }); });
    seg(q.play ? 'recent' : 'list');
    function select(k, keep) {
      S.sel = k; var c = all[k];
      if (keep && c && c.can_talk && !c.emergency) remember(k);
      body.querySelectorAll('.wt-row').forEach(function (b) { b.classList.toggle('on', b.getAttribute('data-ch') === k); });
      title.textContent = c ? ((c.icon ? c.icon + ' ' : '📻 ') + c.label) : T('Pick a channel or person');
      btn.disabled = !c || !c.can_talk;
      var nb1 = body.querySelector('[data-wt-nudge]'); if (nb1) nb1.hidden = !c || !c.can_talk || !!c.emergency;
      btn.classList.toggle('busy', !!(c && c.talking)); btn.classList.toggle('em', !!(c && c.emergency));
      state.textContent = c && !c.can_talk ? T('Listen only') : (c && c.talking ? c.talking + ' ' + T('is talking') : '');
      if (ui && ui._outTk && ui._outTk.channel === k && !(c && c.talking) && !btn.classList.contains('on')) paintOut(ui._outTk);   // a refresh keeps the last talk's sent/received line
      var chc = body.querySelector('[data-scope="channel"]'); if (chc) chc.title = c ? c.label : '';
      var cm = body.querySelector('[data-wt-chmore]'); if (cm) cm.hidden = !(c && c.custom);
      if (HSCOPE === 'channel') history();
    }
    /* CUSTOM CHANNELS on the screen (2026-11-28): ＋ New channel (last row under Channels), 👥 Manage channels (links),
       and ⋮ next to a selected custom channel (Who's in it; Edit / Delete for the people who manage it). */
    var nb = body.querySelector('[data-wt-newch]');
    if (nb) nb.addEventListener('click', function () { nb.blur(); openChannelEditor(null); });
    var mg = body.querySelector('[data-wt-manage]');
    if (mg) mg.addEventListener('click', function (e) { e.preventDefault(); openChannels(); });
    var cmb = body.querySelector('[data-wt-chmore]');
    if (cmb) cmb.addEventListener('click', function () {
      var c = all[S.sel]; if (!c || !c.custom) return;
      var mk = function (l, fn) { var b = d.createElement('button'); b.type = 'button'; b.textContent = l; b.addEventListener('click', fn); return b; };
      var acts = [mk('👥 ' + T('Who\'s in it'), function () { whoIn(c); })];
      if (c.can_manage) {
        acts.push(mk('✏️ ' + T('Edit channel'), function () { editById(c.id); }));
        acts.push(mk('🗑 ' + T('Delete channel'), function () { deleteChannel({ id: c.id, name: c.label }); }));
      }
      if (KT.openActionMenu) KT.openActionMenu(cmb, acts);
    });
    var ui = { stEl: function () { return state; }, btnEl: function () { return btn; }, state: function (s, x) {
      clearInterval(ui._iv);
      btn.classList.toggle('on', s === 'live' || s === 'opening');
      if (s === 'opening') state.textContent = T('Starting…');
      else if (s === 'live') { var t0 = Date.now(); state.textContent = T('Talking…') + (x && x.recipients !== undefined ? ' · ' + x.recipients + ' ' + T('hearing') : ''); ui._iv = setInterval(function () { if (!btn.classList.contains('on')) return clearInterval(ui._iv); state.textContent = T('Talking…') + ' ' + Math.round((Date.now() - t0) / 1000) + 's' + (x && x.recipients !== undefined ? ' · ' + x.recipients + ' ' + T('hearing') : ''); }, 500); }
      else { clearInterval(ui._iv); state.textContent = x && x.duration_ms ? T('Sent') + ' · ' + (Math.round(x.duration_ms / 100) / 10) + 's' : ''; }
    } };
    var ptt = bindPtt(btn, function () { return S.sel; }, ui);
    /* The screen is redrawn by live refreshes: the newest talk given from here keeps its sent/received line on the new one. */
    (function () { var last = OUTBOX.filter(function (x) { return x.ui && x.ui.stEl === undefined ? false : true; })[0] || OUTBOX[0];
      if (last && last.channel === S.sel && last.out !== 'cancelled' && (last.out !== 'sent' || Date.now() - last.t0 < 180000)) { last.ui = ui; ui._outTk = last; paintOut(last); } })();
    var nbtn = body.querySelector('[data-wt-nudge]');
    if (nbtn) nbtn.addEventListener('click', function () { sendNudge(S.sel, nbtn); });
    function down(e) { if (btn.disabled || !S.sel || S.talk) return; if (e) e.preventDefault(); talkStart(S.sel, ui); }
    function upEv(e) { if (e) e.preventDefault(); if (ptt && ptt.held()) ptt.release('space-up'); else { S.endWhy = 'space-up'; talkEnd(); } }
    function kd(e) { if (e.code !== 'Space' || e.repeat || !d.body.contains(btn) || /INPUT|TEXTAREA|SELECT|BUTTON/.test((d.activeElement || {}).tagName || '') || (d.activeElement && d.activeElement.isContentEditable)) return; down(e); }
    function ku(e) { if (e.code !== 'Space' || !d.body.contains(btn)) return; if (S.talk) upEv(e); }
    if (S.keys) { d.removeEventListener('keydown', S.keys[0]); d.removeEventListener('keyup', S.keys[1]); }
    S.keys = [kd, ku]; d.addEventListener('keydown', kd); d.addEventListener('keyup', ku);
    body.querySelectorAll('.wt-row[data-ch]').forEach(function (b) { b.addEventListener('click', function () { select(b.getAttribute('data-ch'), true); b.blur(); }); });
    var chg = body.querySelector('[data-wt-change]');
    if (chg) chg.addEventListener('click', function () { seg('list'); var q2 = body.querySelector('[data-wtq]'); if (q2) { try { q2.focus({ preventScroll: true }); } catch (e) {} } });
    var qi = body.querySelector('[data-wtq]');
    qi.addEventListener('input', function () {
      var s = qi.value.trim().toLowerCase(), any = false;
      body.querySelectorAll('[data-wt-lscroll] .wt-row').forEach(function (b) { var hit = !s || b.getAttribute('data-name').indexOf(s) >= 0; b.style.display = hit ? '' : 'none'; if (hit) any = true; });
      body.querySelectorAll('[data-grp]').forEach(function (g) { g.style.display = [].some.call(g.querySelectorAll('.wt-row'), function (b) { return b.style.display !== 'none'; }) ? '' : 'none'; });
      body.querySelector('.wt-list').classList.toggle('wt-searching', !!s);   // a search looks inside folded groups too
      body.querySelector('[data-wt-none]').hidden = any;
    });

    /* Groups fold (2026-11-28, Anthony: "make CHANNELS collapsible too"): Channels, Admins and leaders and each centre;
       tap the header (▾), kept per person. */
    var gkey = 'kt_wt_gcol_' + ((r.me && r.me.id) || 0), gcol = {};
    try { gcol = JSON.parse(ls(gkey) || '{}') || {}; } catch (e) { gcol = {}; }
    function gfold(g, col) { g.classList.toggle('wt-gcol', col); var h = g.querySelector('[data-gtog]'); if (h) h.setAttribute('aria-expanded', col ? 'false' : 'true'); }
    body.querySelectorAll('[data-grp]').forEach(function (g) {
      gfold(g, !!gcol[g.getAttribute('data-gk')]);
      var h = g.querySelector('[data-gtog]'); if (!h) return;
      function tog(e) { if (e) e.preventDefault(); var k = g.getAttribute('data-gk'), col = !g.classList.contains('wt-gcol'); gfold(g, col); if (col) gcol[k] = 1; else delete gcol[k]; ls(gkey, Object.keys(gcol).length ? JSON.stringify(gcol) : null); }
      h.addEventListener('click', tog);
      h.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') tog(e); });
    });

    /* ---- Recent talks ---- */
    var hist = body.querySelector('[data-wt-hist]'), auto = body.querySelector('[data-wt-auto]');
    /* Recent talks folds (2026-11-28, Anthony: "make the recent list collapsible"): ▾ + the unplayed count, kept per person. */
    var rtog = body.querySelector('[data-wt-rtog]'), rpane = body.querySelector('.wt-recent'), rkey = 'kt_wt_rcol_' + ((r.me && r.me.id) || 0);
    function rfold(col) { rpane.classList.toggle('wt-rcol', col); rtog.setAttribute('aria-expanded', col ? 'false' : 'true'); }
    rfold(ls(rkey) === '1');
    rtog.addEventListener('click', function () { var col = !rpane.classList.contains('wt-rcol'); rfold(col); ls(rkey, col ? '1' : null); });
    try { auto.checked = ls('kt_walkie_autonext') === '1'; } catch (e) {}
    auto.addEventListener('change', function () { ls('kt_walkie_autonext', auto.checked ? '1' : null); });
    function chips() { body.querySelectorAll('[data-scope]').forEach(function (b) { b.classList.toggle("on", b.getAttribute("data-scope") === HSCOPE); }); /* class only: #appMain button[aria-pressed] is restyled by kt-consistency-polish */ }
    body.querySelectorAll('[data-scope]').forEach(function (b) { b.addEventListener('click', function () { HSCOPE = b.getAttribute('data-scope'); chips(); history(); }); });
    chips();
    var items = [];
    function history() {
      var params = { scope: HSCOPE === 'channel' ? 'all' : HSCOPE };
      if (HSCOPE === 'channel') { if (!S.sel) { hist.innerHTML = ''; return; } params.channel = S.sel; }
      if (!hist.children.length) hist.innerHTML = '<div class="wt-empty">' + esc(T('Loading…')) + '</div>';
      api().get('/walkie/history', params).then(function (h) {
        items = h.items || [];
        var fresh = items.filter(function (it) { return !it.mine && !it.played; }).length, badge = body.querySelector('[data-wt-newn]');
        if (badge) { badge.hidden = !fresh; badge.textContent = fresh; }
        var badge2 = body.querySelector('[data-wt-newn2]'); if (badge2) { badge2.hidden = !fresh; badge2.textContent = fresh; }
        if (!items.length) { hist.innerHTML = '<div class="wt-empty">' + esc(T(HSCOPE === 'all' ? 'No talks yet. Hold the button to say something.' : 'Nothing here yet.')) + '</div>'; return; }
        var day = null, out = '';
        items.forEach(function (it) {
          var dd = String(it.at || '').slice(0, 10);
          if (dd !== day) { day = dd; out += '<div class="wt-day">' + esc(dayLabel(dd, h.today)) + '</div>'; }
          var fresh1 = !it.mine && !it.played, a = ago(it.ago_s);
          var meta = [a, hm(it.at), it.seconds + 's'];
          if (it.mine) meta.push(rcvLabel(it));
          else if (it.my_status && it.my_status !== 'heard' && it.my_status !== 'sent') meta.push({ busy: T('Busy'), dnd: T('Do not disturb'), off_shift: T('Not on shift') }[it.my_status] || '');
          out += '<div class="wt-msg' + (fresh1 ? ' new' : '') + (it.emergency ? ' em' : '') + '" data-id="' + it.id + '">'
            + '<span class="wt-av">' + avatar({ name: it.from_name, photo_url: it.from_photo, sex: it.from_sex, id: it.from_id }) + '</span>'
            + '<div class="wt-mb"><div class="wt-m1"><b data-no-i18n>' + (it.emergency ? '🚨 ' : '') + esc(it.mine ? T('You') : it.from_name) + '</b> <span class="wt-to">→</span> <span data-no-i18n>' + esc(it.to_label) + '</span>' + (fresh1 ? '<span class="wt-new">' + esc(T('New')) + '</span>' : '') + '</div>'
            + '<div class="wt-m2">' + meta.filter(Boolean).map(esc).join(' · ') + '</div><div class="wt-prog"><i></i></div></div>'
            + '<button type="button" class="wt-play" data-play aria-label="' + esc(T('Play', 'walkie')) + '" data-kttip="' + esc(T('Play', 'walkie')) + '">▶</button>'
            + (it.back ? '<button type="button" class="wt-back" data-back data-kttip="' + esc(T('Talk back')) + '" aria-label="' + esc(T('Talk back')) + '">↩</button>' : '<span class="wt-back-sp"></span>')
            + '<button type="button" class="kt-ka-kebab wt-more" data-more aria-label="' + esc(T('More')) + '">⋮</button></div>';
        });
        hist.innerHTML = out;
      }, function (e) { hist.innerHTML = '<div class="wt-note">' + esc(T(errMsg(e))) + '</div>'; });
    }
    hist.addEventListener('click', function (e) {
      var row = e.target.closest('.wt-msg'); if (!row) return;
      var it = items.filter(function (x) { return String(x.id) === row.getAttribute('data-id'); })[0]; if (!it) return;
      if (e.target.closest('[data-play]')) return playRow(row, it);
      if (e.target.closest('[data-back]')) return talkBack(it);
      if (e.target.closest('[data-more]')) {
        var mk = function (l, fn) { var b = d.createElement('button'); b.type = 'button'; b.textContent = l; b.addEventListener('click', fn); return b; };
        var acts = [mk('▶ ' + T('Play', 'walkie'), function () { playRow(row, it); })];
        if (it.back) acts.push(mk('↩ ' + T('Talk back'), function () { talkBack(it); }));
        if (all[it.channel] && it.channel !== S.sel) acts.push(mk('📻 ' + T('Open this channel'), function () { select(it.channel, true); seg('list'); }));
        if (!it.mine && !it.played) acts.push(mk('✓ ' + T('Mark as heard'), function () {
          api().post('/walkie/tx/' + it.id + '/heard', { busy: false }, { quiet: true }).then(function () { it.played = true; row.classList.remove('new'); var n = row.querySelector('.wt-new'); if (n) n.remove(); });
        }));
        if (it.mine) acts.push(mk('✓✓ ' + T('Who it reached') + ' · ' + rcvLabel(it), function () { whoGot(it.id, it.to_label); }));
        if (KT.openActionMenu) KT.openActionMenu(e.target.closest('[data-more]'), acts);
      }
    });
    function talkBack(it) {
      if (!all[it.back]) { toast('📻', 'You cannot call them from here', '', '#B45309'); return; }
      select(it.back, true); seg('list');
      var row = body.querySelector('.wt-row[data-ch="' + it.back.replace(/"/g, '') + '"]'); if (row && row.scrollIntoView) row.scrollIntoView({ block: 'nearest' });
      toast('📻', 'Hold the button to talk back', '', '#0E7490');
    }
    function playRow(row, it) {
      if (S.clip && S.clip.row === row) { stopClip(); return; }
      stopClip();
      var c = ctx(); if (!c) return;
      var bt = row.querySelector('[data-play]'), bar = row.querySelector('.wt-prog i');
      var me = S.clip = { row: row, srcs: [], raf: 0 };
      row.classList.add('playing'); bt.textContent = '■';
      api().get('/walkie/tx/' + it.id + '/audio').then(function (a) {
        if (S.clip !== me) return;
        var u = unb64(a.data || ''); if (!u.length) { stopClip(); return; }
        var t0 = chirp(c, c.currentTime + 0.05) + 0.04;
        var buf = c.createBuffer(1, u.length, RATE), ch = buf.getChannelData(0);
        for (var i = 0; i < u.length; i++) ch[i] = DEC[u[i]];
        var src = c.createBufferSource(); src.buffer = buf; src.connect(out(c)); src.start(t0); me.srcs.push(src);
        var t1 = t0 + buf.duration; sound(c, 'rxEnd', t1 + 0.03);
        if (KT.edgeGlow) me.glow = KT.edgeGlow({ kind: 'walkie', ms: Math.round((t1 - c.currentTime) * 1000) + 3000, brief: true });
        if (!it.mine && !it.played) { it.played = true; row.classList.remove('new'); var n = row.querySelector('.wt-new'); if (n) n.remove(); }
        (function tick() {
          if (S.clip !== me) return;
          var p = Math.max(0, Math.min(1, (c.currentTime - t0) / (t1 - t0)));
          bar.style.width = (p * 100) + '%';
          if (c.currentTime < t1 + 0.1) { me.raf = requestAnimationFrame(tick); return; }
          stopClip();
          if (auto.checked) { var nx = row.nextElementSibling; while (nx && !nx.classList.contains('wt-msg')) nx = nx.nextElementSibling; if (nx) nx.querySelector('[data-play]').click(); }
        })();
      }, function (e) { stopClip(); toast('⚠️', 'Could not play it', errMsg(e), '#DC2626'); });
    }
    function stopClip() {
      var m = S.clip; if (!m) return; S.clip = null;
      cancelAnimationFrame(m.raf); m.srcs.forEach(function (s) { try { s.stop(); } catch (e) {} });
      if (m.glow) m.glow.stop(3000);
      m.row.classList.remove('playing'); var b = m.row.querySelector('[data-play]'); if (b) b.textContent = '▶';
      var bar = m.row.querySelector('.wt-prog i'); if (bar) bar.style.width = '0';
    }
    /* Talks not sent yet (sending / waiting / not sent), above the list, each with its status and Retry / Cancel. */
    var pend = d.createElement('div'); pend.setAttribute('data-wt-pend', ''); hist.parentNode.insertBefore(pend, hist);
    function drawPend() {
      if (!pend.isConnected) return;
      var list = OUTBOX.filter(function (x) { return x.out === 'sending' || x.out === 'waiting' || x.out === 'failed'; });
      outCss();
      pend.innerHTML = list.map(function (x) {
        return '<div class="wt-msg wt-pend' + (x.out === 'failed' ? ' fail' : '') + '" data-lref="' + esc(x.lref) + '"><div class="wt-mb"><div class="wt-m1"><b>' + esc(T('You')) + '</b> <span class="wt-to">→</span> <span data-no-i18n>' + esc(x.label || T('Walkie-talkie')) + '</span></div>'
          + '<div class="wt-m2">' + esc(ago(Math.max(0, Math.round((Date.now() - x.t0) / 1000)))) + ' · ' + (Math.round(x.all.length * 4) / 10) + 's · ' + outHtml(x) + '</div></div></div>';
      }).join('');
    }
    pend.addEventListener('click', function (e) { var a = e.target.closest('[data-wt-o]'); if (!a) return; var row = a.closest('[data-lref]'); var tk = OUTBOX.filter(function (x) { return x.lref === row.getAttribute('data-lref'); })[0]; outAct(tk, a.getAttribute('data-wt-o')); });
    S.view = { history: history, outbox: drawPend };
    drawPend();
    select(S.sel);
    history();
    if (q.play) setTimeout(function () { var row = hist.querySelector('.wt-msg[data-id="' + (+q.play) + '"]'); var it = items.filter(function (x) { return x.id === +q.play; })[0]; if (row && it) playRow(row, it); else playClip(+q.play); }, 1200);
    fitWrap(wrap); setTimeout(function () { fitWrap(wrap); }, 400);
    if (S.fitter) w.removeEventListener('resize', S.fitter);
    S.fitter = function () { fitWrap(wrap); }; w.addEventListener('resize', S.fitter);
  }

  /* ---- CUSTOM CHANNELS (2026-11-28, Anthony: "have the ability to create new custom channels for walkie talkie to add
     people to a channel"). Agency admins (whole agency) and centre directors (people of their own centres and their
     leaders) make a channel, name it, pick an icon and the people in it. Only its people see it and hear it; everyone in
     it can talk. The server re-checks every person on save and at every talk (Walkie::customFor / customMembers).
     All in the house popup (KT.Shell.Modal); ⋮ menus are KT.openActionMenu. ---- */
  function modal(o) { if (KT.Shell && KT.Shell.Modal && KT.Shell.Modal.open) return KT.Shell.Modal.open(o); }
  function chanData() { return api().get('/walkie/channels'); }
  function refreshAfter(sel) { if (S.redraw) S.redraw(sel); else load().catch(function () {}); }
  function openChannels() {
    css();
    chanData().then(function (m) {
      if (!m.can_manage) { toast('📻', 'Only agency admins and centre directors can manage channels', '', '#B45309'); return; }
      var box = d.createElement('div'); box.className = 'wt-mg'; box.setAttribute('data-i18n-ctx', 'walkie');
      var items = m.items || [];
      box.innerHTML = '<div class="wt-note" style="margin:0 0 10px;">' + esc(T('Make a channel for any group of staff: only the people in it see it and hear it, and everyone in it can talk.')) + '</div>'
        + (items.length ? items.map(function (it) {
          var meta = [it.members.length + ' ' + T('people'), it.agency_wide ? T('Whole agency') : T('Your centres')];
          if (it.in_it) meta.push(T('You are in it'));
          if (it.left_out) meta.push(it.left_out + ' ' + T('no longer on staff (left out)'));
          return '<div class="wt-mrow" data-id="' + it.id + '"><span class="wt-ico">' + esc(it.icon) + '</span><div class="wt-mb"><div class="wt-m1"><b data-no-i18n>' + esc(it.name) + '</b></div><div class="wt-m2">' + meta.map(esc).join(' · ') + '</div></div>'
            + '<button type="button" class="kt-ka-kebab wt-more" data-mmore aria-label="' + esc(T('More')) + '">⋮</button></div>';
        }).join('') : '<div class="wt-empty">' + esc(T('No channels yet. Press ＋ New channel to make one.')) + '</div>');
      box.addEventListener('click', function (e) {
        var row = e.target.closest('.wt-mrow'); if (!row) return;
        var it = items.filter(function (x) { return String(x.id) === row.getAttribute('data-id'); })[0]; if (!it) return;
        if (!e.target.closest('[data-mmore]')) { openChannelEditor(it, m, openChannels); return; }
        var mk = function (l, fn) { var b = d.createElement('button'); b.type = 'button'; b.textContent = l; b.addEventListener('click', fn); return b; };
        var acts = [mk('✏️ ' + T('Edit channel'), function () { openChannelEditor(it, m, openChannels); })];
        if (it.in_it) acts.push(mk('📻 ' + T('Talk on it'), function () {
          var x = d.querySelector('#modalRoot .modal-close'); if (x) x.click();
          if (onWalkieScreen() && S.redraw) S.redraw(it.key); else location.hash = '#walkie?ch=' + encodeURIComponent(it.key);
        }));
        acts.push(mk('🗑 ' + T('Delete channel'), function () { deleteChannel(it, openChannels); }));
        if (KT.openActionMenu) KT.openActionMenu(e.target.closest('[data-mmore]'), acts);
      });
      modal({ title: '👥 ' + T('Walkie channels'), body: box, actions: [{ label: T('Close') }, { label: '＋ ' + T('New channel'), primary: true, handler: function () { openChannelEditor(null, m, openChannels); } }] });
    }, function (e) { toast('⚠️', 'Could not load the channels', errMsg(e), '#DC2626'); });
  }
  function editById(id) {
    chanData().then(function (m) {
      var it = (m.items || []).filter(function (x) { return x.id === +id; })[0];
      if (!it) { toast('📻', 'That channel was not found.', '', '#B45309'); return; }
      openChannelEditor(it, m);
    }, function (e) { toast('⚠️', 'Could not load the channels', errMsg(e), '#DC2626'); });
  }
  function openChannelEditor(it, m, after) {
    css();
    if (!m) { chanData().then(function (x) { if (!x.can_manage) { toast('📻', 'Only agency admins and centre directors can manage channels', '', '#B45309'); return; } openChannelEditor(it, x, after); }, function (e) { toast('⚠️', 'Could not load the channels', errMsg(e), '#DC2626'); }); return; }
    var icons = m.icons && m.icons.length ? m.icons : ['📻'];
    var icon = it && icons.indexOf(it.icon) >= 0 ? it.icon : icons[0];
    var chosen = {};
    if (it) it.members.forEach(function (p) { chosen[p.id] = 1; }); else if (m.me) chosen[m.me] = 1;
    var people = (m.people || []).slice();
    // People by centre, admins and leaders first (the same grouping as Talk to).
    var groups = {}, order = [], LEAD = T('Admins and leaders');
    people.forEach(function (p) { var g = (p.centres && p.centres[0]) || LEAD; if (!groups[g]) { groups[g] = []; order.push(g); } groups[g].push(p); });
    order.sort(function (a, b) { return a === LEAD ? -1 : b === LEAD ? 1 : a.localeCompare(b); });
    var box = d.createElement('div'); box.className = 'wt-ed'; box.setAttribute('data-i18n-ctx', 'walkie');
    box.innerHTML = '<label class="wt-fl" for="wt-ed-name">' + esc(T('Channel name')) + '</label><input id="wt-ed-name" class="wt-in" data-ed-name maxlength="60" autocomplete="off" placeholder="' + esc(T('For example: Kitchen team')) + '" value="' + esc(it ? it.name : '') + '">'
      + '<div class="wt-fl">' + esc(T('Icon')) + '</div><div class="wt-icons" data-kt-noband>' + icons.map(function (x) { return '<button type="button" class="wt-ic' + (x === icon ? ' on' : '') + '" data-ic="' + esc(x) + '" data-kt-iconized="1">' + esc(x) + '</button>'; }).join('') + '</div>'
      + '<div class="wt-fl wt-flrow"><span>' + esc(T('People in it')) + '</span><span class="wt-cnt" data-ed-n></span></div>'
      + '<div class="wt-edq"><input type="search" class="wt-in" data-ed-q autocomplete="off" placeholder="' + esc(T('Search people')) + '"><button type="button" class="wt-chg" data-ed-all data-kt-iconized="1">' + esc(T('Select all shown')) + '</button><button type="button" class="wt-chg" data-ed-none data-kt-iconized="1">' + esc(T('Clear')) + '</button></div>'
      + '<div class="wt-plist" data-ed-list>' + (people.length ? order.map(function (g) {
        return '<div class="wt-pg" data-pg><div class="wt-pgh" data-no-i18n>' + esc(g) + '</div>' + groups[g].map(function (p) {
          return '<label class="wt-prow" data-name="' + esc(String(p.name).toLowerCase()) + '"><input type="checkbox" value="' + p.id + '"' + (chosen[p.id] ? ' checked' : '') + '>'
            + '<span class="wt-av">' + avatar(p) + '</span><span class="wt-rt"><span class="wt-nm" data-no-i18n>' + esc(p.name) + (p.id === m.me ? ' (' + esc(T('you')) + ')' : '') + '</span><span class="wt-sub">' + esc(T(p.role || '')) + (p.centres && p.centres.length ? ' · <span data-no-i18n>' + esc(p.centres.join(', ')) + '</span>' : '') + '</span></span></label>';
        }).join('') + '</div>';
      }).join('') : '<div class="wt-empty">' + esc(T('Nobody to call yet.')) + '</div>') + '<div class="wt-empty" data-ed-none-hit hidden>' + esc(T('No match.')) + '</div></div>'
      + '<div class="wt-note">' + esc(T('Only the people in it see this channel and hear it, and everyone in it can talk. Anyone who leaves your staff is taken out automatically.')) + '</div>';
    var nEl = box.querySelector('[data-ed-n]'), q = box.querySelector('[data-ed-q]');
    function boxes() { return [].slice.call(box.querySelectorAll('[data-ed-list] input[type=checkbox]')); }
    function count() { var n = boxes().filter(function (b) { return b.checked; }).length; nEl.textContent = n + ' ' + T('chosen'); return n; }
    count();
    box.addEventListener('change', function (e) { if (e.target.type === 'checkbox') count(); });
    box.querySelectorAll('[data-ic]').forEach(function (b) { b.addEventListener('click', function () { icon = b.getAttribute('data-ic'); box.querySelectorAll('[data-ic]').forEach(function (x) { x.classList.toggle('on', x === b); }); }); });
    q.addEventListener('input', function () {
      var s = q.value.trim().toLowerCase(), any = false;
      box.querySelectorAll('.wt-prow').forEach(function (r) { var hit = !s || r.getAttribute('data-name').indexOf(s) >= 0; r.style.display = hit ? '' : 'none'; if (hit) any = true; });
      box.querySelectorAll('[data-pg]').forEach(function (g) { g.style.display = [].some.call(g.querySelectorAll('.wt-prow'), function (r) { return r.style.display !== 'none'; }) ? '' : 'none'; });
      var nh = box.querySelector('[data-ed-none-hit]'); if (nh) nh.hidden = any || !people.length;
    });
    box.querySelector('[data-ed-all]').addEventListener('click', function () { boxes().forEach(function (b) { if (b.closest('.wt-prow').style.display !== 'none') b.checked = true; }); count(); });
    box.querySelector('[data-ed-none]').addEventListener('click', function () { boxes().forEach(function (b) { if (b.closest('.wt-prow').style.display !== 'none') b.checked = false; }); count(); });
    function save() {
      var name = box.querySelector('[data-ed-name]').value.trim();
      var ids = boxes().filter(function (b) { return b.checked; }).map(function (b) { return +b.value; });
      if (!name) { toast('⚠️', 'Give the channel a name', '', '#B45309'); box.querySelector('[data-ed-name]').focus(); return false; }
      if (ids.length < 2) { toast('⚠️', 'A channel needs at least two people.', '', '#B45309'); return false; }
      var body = { name: name, icon: icon, members: ids };
      var p = it ? api().put('/walkie/channels/' + it.id, body) : api().post('/walkie/channels', body);
      return p.then(function (x) {
        toast('✅', it ? 'Channel saved' : 'Channel made', '', '#16A34A');
        refreshAfter(x && x.key);
        if (after) setTimeout(after, 0);
      }, function (e) { toast('⚠️', 'Could not save', errMsg(e), '#DC2626'); return false; });
    }
    modal({ title: (it ? '✏️ ' + T('Edit channel') : '＋ ' + T('New channel')), body: box, actions: [{ label: T('Cancel') }, { label: T('Save'), primary: true, busyLabel: T('Saving…'), handler: save }] });
  }
  function whoIn(c) {
    css();
    var names = c.member_names || [];
    var box = d.createElement('div'); box.className = 'wt-mg';
    box.innerHTML = '<div class="wt-sub" style="margin-bottom:8px;">' + (+c.members || names.length) + ' ' + esc(T('people')) + ' · ' + esc(T('everyone in it can talk')) + '</div>'
      + '<ul class="wt-names" data-no-i18n>' + names.map(function (n) { return '<li>' + esc(n) + '</li>'; }).join('') + '</ul>'
      + ((+c.members || 0) > names.length ? '<div class="wt-sub">' + esc(T('and more')) + '</div>' : '');
    modal({ title: (c.icon || '📻') + ' ' + c.label, body: box, actions: [{ label: T('Close') }] });
  }
  function deleteChannel(it, after) {
    var ask = KT.confirm ? KT.confirm({ title: T('Delete this channel?'), description: '“' + it.name + '” ' + T('goes for everyone in it. Its old talks stay in Recent talks.'), okLabel: T('Delete') }) : Promise.resolve(w.confirm(T('Delete this channel?')));
    Promise.resolve(ask).then(function (ok) {
      if (!ok) return;
      api().delete('/walkie/channels/' + it.id).then(function () {
        toast('🗑', 'Channel deleted', '', '#475569');
        if (S.sel === 'custom:' + it.id) S.sel = null;
        refreshAfter();
        if (after) after();
      }, function (e) { toast('⚠️', 'Could not delete it', errMsg(e), '#DC2626'); });
    });
  }

  function playClip(id) {
    var c = ctx(); if (!c) return Promise.resolve(0);
    return api().get('/walkie/tx/' + id + '/audio').then(function (a) {
      var u = unb64(a.data || ''); if (!u.length) return 0;
      var at = chirp(c, c.currentTime + 0.05) + 0.04; at = schedule(c, u, at); sound(c, 'rxEnd', at + 0.03);
      if (KT.edgeGlow) KT.edgeGlow({ kind: 'walkie', ms: Math.round((at - c.currentTime) * 1000) + 3000, brief: true });
      return Math.max(0, at - c.currentTime);   // seconds until it finishes
    }, function (e) { toast('⚠️', 'Could not play it', errMsg(e), '#DC2626'); return 0; });
  }

  function settingsHtml(r) {
    var s = r.settings || {};
    function opt(v, l, cur) { return '<option value="' + v + '"' + (String(cur) === String(v) ? ' selected' : '') + '>' + esc(T(l)) + '</option>'; }
    return '<div class="wt-set" data-wt-set>'
      + '<div><label>' + esc(T('Walkie-talkie')) + '</label><select data-k="enabled">' + opt('1', 'On', s.enabled ? '1' : '0') + opt('0', 'Off', s.enabled ? '1' : '0') + '</select></div>'
      + '<div><label>' + esc(T('Phones listen')) + '</label><select data-k="listen">' + opt('always', 'All the time (24/7)', s.listen) + opt('on_shift', 'Only while clocked in', s.listen) + '</select></div>'
      + '<div><label>' + esc(T('Keep recordings for (days)')) + '</label><input type="number" min="1" max="365" data-k="retention_days" value="' + esc(s.retention_days || 30) + '"></div>'
      + '<div><label>' + esc(T('Emergency channel')) + '</label><select data-k="emergency">' + opt('1', 'On (always plays)', s.emergency ? '1' : '0') + opt('0', 'Off', s.emergency ? '1' : '0') + '</select></div>'
      + '<div><label>' + esc(T('Emergency channel name')) + '</label><input type="text" maxlength="40" data-k="emergency_name" value="' + esc(s.emergency_name || 'Emergency') + '"></div>'
      + '<div><label>' + esc(T('Who can talk on it')) + '</label><select data-k="emergency_talkers">' + opt('leaders', 'Directors and admins', s.emergency_talkers) + opt('admins', 'Admins only', s.emergency_talkers) + '</select></div>'
      + '<div><label>' + esc(T('Educators can call')) + '</label><select data-k="educators_agency">' + opt('0', 'Staff at their own centres', s.educators_agency ? '1' : '0') + opt('1', 'Anyone on staff in the agency', s.educators_agency ? '1' : '0') + '</select></div>'
      + '</div><div class="wt-note">' + esc(T('Changes save as you make them and are recorded in the audit log.')) + '</div>';
  }
  function wireSettings(body, r, repaint) {
    var box = body.querySelector('[data-wt-set]'); if (!box) return;
    box.addEventListener('change', function (e) {
      var k = e.target.getAttribute('data-k'); if (!k) return;
      var v = e.target.value, o = {};
      o[k] = (k === 'enabled' || k === 'emergency' || k === 'educators_agency') ? v === '1' : (k === 'retention_days' ? +v : v);
      api().request('/walkie/settings', { method: 'PUT', body: o }).then(function () {
        toast('✅', 'Saved', '', '#16A34A');
        if (S.me && S.me.settings) S.me.settings[k] = o[k];
        if (repaint && (k === 'enabled' || k === 'emergency')) repaint();
      }, function (x) { toast('⚠️', 'Could not save', errMsg(x), '#DC2626'); });
    });
  }

  /* ---- THE WALKIE'S SETTINGS, DRAWN IN THE SETTINGS SCREENS (2026-11-27, Anthony: "move the settings from the walkie
     talkie to the settings section somewhere appropriate"). Your own: My settings › Notifications › 📻 Walkie-talkie
     (screen-settings.js asks KT.walkie.myCard). The agency's: Settings › Agency notifications › 📻 Walkie-talkie
     (screen-notification-settings.js asks KT.walkie.agencyPane; agency admins and super admins). ---- */
  var MY_LINK = '#settings?tab=notifications&sub=walkie', AGENCY_LINK = '#notification-settings?tab=walkie';
  function cardHead(title, sub) {
    return '<div style="font-weight:800;font-size:15px;color:#0F172A;">' + title + '</div>' + (sub ? '<div class="wt-sub" style="font-size:12.5px;color:#64748B;margin:2px 0 10px;">' + esc(T(sub)) + '</div>' : '');
  }
  function myCard() {
    css();
    var box = d.createElement('div'); box.className = 'kt-card wt-card'; box.setAttribute('data-wt-my', '1');
    box.innerHTML = cardHead(WT_MARK + esc(T('Walkie-talkie')), 'Do not disturb and the radio sounds. Only for you.') + '<div class="wt-sub">' + esc(T('Loading…')) + '</div>';
    load().then(function (r) { paintMy(box, r); }, function (e) {
      box.innerHTML = cardHead(WT_MARK + esc(T('Walkie-talkie'))) + '<div class="wt-note">' + esc(T(errMsg(e))) + '</div>';
    });
    return box;
  }
  function paintMy(box, r) {
    var p = r.prefs || {};
    function opt(v, l) { return '<option value="' + v + '">' + esc(T(l)) + '</option>'; }
    var nativeNote = native() ? T('This phone listens all the time, even with the screen off, unless you turn on Do not disturb.')
      : (/iPhone|iPad/.test(navigator.userAgent) ? T('On iPhone, talks arrive as a notification: tap it to listen.') : T('In a browser you hear talks only while a KiddieTrac tab is open. The Android app listens all the time.'));
    box.innerHTML = cardHead(WT_MARK + esc(T('Walkie-talkie')), 'Do not disturb, sounds, volume, alert tone and vibration. Only for you.')
      + '<div class="wt-set">'
      + '<div><label>' + esc(T('Do not disturb')) + '</label><select data-wt-dnd>' + opt('off', 'Off') + opt('60', 'For 1 hour') + opt('240', 'For 4 hours') + opt('0', 'Until I turn it off') + '</select>'
      + '<div class="wt-sub" data-wt-dndnote style="font-size:12px;color:#64748B;margin-top:3px;"></div></div>'
      + '<div><label>' + esc(T('Walkie sounds')) + '</label><div style="display:flex;gap:6px;"><select data-wt-snd style="flex:1;">' + opt('1', 'On (radio beeps)') + opt('0', 'Off') + '</select>'
      + '<button type="button" class="btn" data-wt-try style="height:30px;font-size:13px;white-space:nowrap;">▶ ' + esc(T('Try')) + '</button></div></div>'
      + '<div><label>' + esc(T('Walkie vibration')) + '</label><div style="display:flex;gap:6px;"><select data-wt-vib style="flex:1;">' + opt('1', 'On') + opt('0', 'Off') + '</select>'
      + (navigator.vibrate || native() ? '<button type="button" class="btn" data-wt-vtry style="height:30px;font-size:13px;white-space:nowrap;">📳 ' + esc(T('Try')) + '</button>' : '') + '</div>'
      + (navigator.vibrate || native() ? '' : '<div class="wt-sub" style="font-size:12px;color:#64748B;margin-top:3px;">' + esc(T('This device cannot vibrate from a web page (iPhone). The Android app and Android Chrome can.')) + '</div>') + '</div>'
      + '<div><label>' + esc(T('Speaker volume')) + '</label><div class="wt-rng"><input type="range" min="0" max="200" step="5" data-wt-spk aria-label="' + esc(T('Speaker volume')) + '" data-kttip="' + esc(T('How loud talks and walkie sounds play for you. Over 100% is a boost.')) + '"><span data-wt-spkv></span></div></div>'
      + '<div><label>' + esc(T('Mic volume')) + '</label><div class="wt-rng"><input type="range" min="50" max="200" step="5" data-wt-mic aria-label="' + esc(T('Mic volume')) + '" data-kttip="' + esc(T('How loud you are sent to others. Over 100% makes a quiet voice louder.')) + '"><span data-wt-micv></span>'
      + '<button type="button" class="btn" data-wt-mtry data-kttip="' + esc(T('Record 3 seconds and hear how you sound to others')) + '">🎙 ' + esc(T('Test')) + '</button></div></div>'
      + '<div><label>' + esc(T('Alert tone')) + '</label><div style="display:flex;gap:6px;"><select data-wt-tone style="flex:1;">' + TONES.map(function (k) { return opt(k, TONE_LABEL[k]); }).join('') + '</select>'
      + '<button type="button" class="btn" data-wt-ttry style="height:30px;font-size:13px;white-space:nowrap;" data-kttip="' + esc(T('Hear this tone')) + '">▶ ' + esc(T('Try')) + '</button></div></div>'
      + (KT.edgeGlow ? '<div data-wt-edge></div>' : '')
      + '</div><div class="wt-note">' + esc(T('A talk-permit beep and a short vibration the moment you press to talk, a roger beep when you let go. When someone talks to you: your alert tone, a start chirp, their voice, then their roger beep. 🔔 Alert rings a person who is not answering. The emergency channel always beeps and always plays.'))
      + ' ' + esc(nativeNote) + '</div>'
      + (r.enabled ? '<div class="wt-links"><a href="#walkie">' + WT_MARK + esc(T('Open the Walkie-talkie')) + '</a></div>' : '<div class="wt-note">' + esc(T('The walkie-talkie is switched off for your agency.')) + '</div>');
    alertsRow(false).then(function (el) { var at = box.querySelector('.wt-note'); if (el && at && box.isConnected && !box.querySelector('[data-wt-alertrow]')) at.parentNode.insertBefore(el, at.nextSibling); });
    var dnd = box.querySelector('[data-wt-dnd]'), dndNote = box.querySelector('[data-wt-dndnote]'), snd = box.querySelector('[data-wt-snd]');
    function showDnd(x) {
      dnd.value = x.dnd ? (x.dnd_until ? 'x' : '0') : 'off';
      if (dnd.value === '' || (x.dnd && x.dnd_until)) { if (!dnd.querySelector('option[value="x"]')) { var o = d.createElement('option'); o.value = 'x'; o.textContent = T('On'); dnd.appendChild(o); } dnd.value = 'x'; }
      dndNote.textContent = x.dnd ? (x.dnd_until ? T('On until') + ' ' + fmtWhen(x.dnd_until) : T('On until you turn it off')) : '';
    }
    showDnd(p);
    snd.value = p.sounds === false ? '0' : '1';
    var vib = box.querySelector('[data-wt-vib]'); vib.value = p.vibrate === false ? '0' : '1';
    vib.addEventListener('change', function () { save({ vibrate: vib.value === '1' }); });
    var vtry = box.querySelector('[data-wt-vtry]');
    if (vtry) vtry.addEventListener('click', function () {
      if (vib.value !== '1') { toast('📴', 'Walkie vibration is off', '', '#475569'); return; }
      var nv = nativeAt(86, 'vibrate');
      if (nv) { nv.vibrate({ kind: 'press' }); setTimeout(function () { nv.vibrate({ kind: 'rx' }); }, 500); setTimeout(function () { nv.vibrate({ kind: 'release' }); }, 2400); return; }
      try { navigator.vibrate && navigator.vibrate(BUZZ.press.concat([400], BUZZ.rx, [400], BUZZ.release)); } catch (e) {}
    });
    function save(body, after) {
      return api().request('/walkie/prefs', { method: 'PUT', body: body }).then(function (x) {
        if (S.me) S.me.prefs = Object.assign({}, S.me.prefs || {}, x);
        after && after(x); toast('✅', 'Saved', '', '#16A34A');
      }, function (e) { toast('⚠️', 'Could not save', errMsg(e), '#DC2626'); });
    }
    dnd.addEventListener('change', function () { var v = dnd.value; if (v === 'x') return; save({ dnd: v !== 'off', minutes: v === 'off' ? 0 : +v }, showDnd); });
    snd.addEventListener('change', function () { save({ sounds: snd.value === '1' }); });
    /* Speaker / mic volume + alert tone (2026-11-29): take effect while dragging, saved when let go. */
    var spk = box.querySelector('[data-wt-spk]'), spkv = box.querySelector('[data-wt-spkv]'), mic = box.querySelector('[data-wt-mic]'), micv = box.querySelector('[data-wt-micv]'), tone = box.querySelector('[data-wt-tone]');
    function pv(k) { var v = p[k]; return v === null || v === undefined ? 100 : +v; }
    spk.value = String(pv('speaker_vol')); mic.value = String(pv('mic_vol'));
    tone.value = TONES.indexOf(p.tone) >= 0 ? p.tone : 'classic';
    function showV() { spkv.textContent = spk.value + '%'; micv.textContent = mic.value + '%'; }
    function live(k, v) { if (S.me) { S.me.prefs = Object.assign({}, S.me.prefs || {}); S.me.prefs[k] = v; } }
    showV();
    spk.addEventListener('input', function () { live('speaker_vol', +spk.value); showV(); if (S.ctx) out(S.ctx); });
    spk.addEventListener('change', function () { save({ speaker_vol: +spk.value }); var c = ctx(); if (c) sound(c, 'rx', c.currentTime + 0.05, true); });
    mic.addEventListener('input', function () { live('mic_vol', +mic.value); showV(); });
    mic.addEventListener('change', function () { save({ mic_vol: +mic.value }); });
    function tryTone() { var c = ctx(); if (c) sound(c, 'rx', c.currentTime + 0.05, true, tone.value); }
    tone.addEventListener('change', function () { live('tone', tone.value); save({ tone: tone.value }); tryTone(); });
    box.querySelector('[data-wt-ttry]').addEventListener('click', tryTone);
    var mtry = box.querySelector('[data-wt-mtry]'); mtry.addEventListener('click', function () { micTest(mtry); });
    var eslot = box.querySelector('[data-wt-edge]'); if (eslot && KT.edgeGlow) eslot.parentNode.replaceChild(KT.edgeGlow.row(), eslot);
    box.querySelector('[data-wt-try]').addEventListener('click', function () {
      var c = ctx(); if (!c) return;
      if (snd.value !== '1') { toast('🔇', 'Walkie sounds are off', '', '#475569'); return; }
      var t = c.currentTime + 0.05;
      ['press', 'release', 'rx', 'rxStart', 'rxEnd'].forEach(function (n) { t = sound(c, n, t) + 0.35; });
    });
  }
  /* 🎙 TEST (2026-11-29): 3 seconds of your microphone through the same leveller and Mic volume as a real talk, played
     straight back here (nothing is sent or kept), so you can hear how loud you are to others. */
  function micTest(btn) {
    var c = ctx(), md = navigator.mediaDevices;
    if (!c || !md || !md.getUserMedia) { toast('⚠️', 'This browser cannot use the microphone', '', '#DC2626'); return; }
    if (S.talk || btn.disabled) return;
    var label = btn.innerHTML; btn.disabled = true;
    function back() { btn.disabled = false; btn.innerHTML = label; }
    function go(st) {
      var src = c.createMediaStreamSource(st), proc = c.createScriptProcessor(2048, 1, 1), ratio = c.sampleRate / RATE;
      var tk = { buf: new Float32Array(PIECE), fill: 0, pos: 0 }, all = [], done = false;
      btn.textContent = '● ' + T('Speak now…');
      proc.onaudioprocess = function (e) {
        if (done) return;
        var inp = e.inputBuffer.getChannelData(0);
        for (; tk.pos < inp.length; tk.pos += ratio) {
          var i = tk.pos | 0, f = tk.pos - i;
          tk.buf[tk.fill++] = inp[i] + ((inp[i + 1] !== undefined ? inp[i + 1] : inp[i]) - inp[i]) * f;
          if (tk.fill === PIECE) { level(tk, PIECE); for (var j = 0; j < PIECE; j++) all.push(mulaw(tk.buf[j])); tk.fill = 0; }
        }
        tk.pos -= inp.length;
        if (all.length >= RATE * 3) { done = true; setTimeout(stop, 0); }
      };
      src.connect(proc); proc.connect(c.destination);
      function stop() {
        try { proc.disconnect(); src.disconnect(); } catch (e) {}
        if (st !== S.warm) { try { st.getTracks().forEach(function (x) { x.stop(); }); } catch (e) {} }
        btn.textContent = '▶ ' + T('Playing it back…');
        var end = schedule(c, new Uint8Array(all), c.currentTime + 0.1);
        setTimeout(back, Math.max(0, (end - c.currentTime) * 1000) + 200);
      }
    }
    if (liveStream(S.warm)) go(S.warm);
    else md.getUserMedia(AUDIO).then(go, function () { back(); toast('🎙', 'Microphone blocked', 'Allow the microphone for KiddieTrac to talk.', '#DC2626'); });
  }
  /* SOUND CREDITS (CC BY needs them; CC0 credited too). Shown in My settings › About for everyone. */
  var CREDITS = [
    // 2026-11-29: the press, roger and end sounds are made in the app now (KIT); only this recording is still played.
    ['Walkie Talkie Static Beep', 'BudgetPixel AI', 'https://budgetpixel.com/sfx/walkie-talkie-static-beep-2d99529f', 'CC BY 4.0', 'https://creativecommons.org/licenses/by/4.0/', 'Walkie-talkie: someone starts talking']
  ];
  function creditsCard() {
    var box = d.createElement('div'); box.className = 'kt-card'; box.setAttribute('data-wt-credits', '1');
    box.style.cssText = 'background:#fff;border-radius:16px;box-shadow:0 1px 6px rgba(15,23,42,.06);padding:16px;margin-bottom:14px;';
    box.innerHTML = '<div style="font-weight:800;font-size:15px;margin-bottom:6px;">🔊 ' + esc(T('Sound credits')) + '</div>'
      + '<ul style="margin:0;padding-left:18px;font-size:13px;line-height:1.55;color:#334155;">' + CREDITS.map(function (c) {
        return '<li><span data-no-i18n>“<a href="' + c[2] + '" target="_blank" rel="noopener">' + esc(c[0]) + '</a>” ' + esc(T('by')) + ' ' + esc(c[1]) + ' — <a href="' + c[4] + '" target="_blank" rel="noopener">' + esc(c[3]) + '</a></span> <span style="color:#64748B;">(' + esc(T(c[5])) + ')</span></li>';
      }).join('') + '</ul><div style="font-size:12px;color:#64748B;margin-top:6px;">' + esc(T('Changes: shortened, made mono and quieter.')) + '</div>';
    return box;
  }
  function agencyPane(pane) {
    css();
    pane.innerHTML = '<div class="kt-card wt-card" style="max-width:860px;">' + cardHead(WT_MARK + esc(T('Walkie-talkie'))) + '<div class="wt-sub">' + esc(T('Loading…')) + '</div></div>';
    return load().then(function (r) {
      var card = pane.firstChild;
      if (!r.can_admin) { card.innerHTML = cardHead(WT_MARK + esc(T('Walkie-talkie'))) + '<div class="wt-note">' + esc(T('Only agency administrators can change this.')) + '</div>'; return; }
      card.innerHTML = cardHead(WT_MARK + esc(T('Walkie-talkie')), 'For the whole agency: on or off, when phones listen, how long talks are kept, the emergency channel and who educators can call.')
        + settingsHtml(r) + '<div class="wt-links"><a href="#walkie">' + WT_MARK + esc(T('Open the Walkie-talkie')) + '</a><a href="' + MY_LINK + '">⚙️ ' + esc(T('My walkie settings')) + '</a></div>';
      wireSettings(card, r, function () { agencyPane(pane); });
    }, function (e) {
      pane.firstChild.innerHTML = cardHead(WT_MARK + esc(T('Walkie-talkie'))) + '<div class="wt-note">' + esc(T(errMsg(e))) + '</div>';
    });
  }

  function reg() {
    if (!KT.Shell || !KT.Shell.registerScreen) return setTimeout(reg, 200);
    ['agency_admin', 'centre_director', 'educator', 'home_visitor'].forEach(function (role) { KT.Shell.registerScreen(role + ':walkie', render); });
  }
  reg();
  KT.walkie = { outbox: function () { return OUTBOX.slice(); }, retry: retryOut, cancel: cancelOut, whoGot: whoGot, talkStart: talkStart, talkEnd: talkEnd, bindPtt: bindPtt, warm: warm, myCard: myCard, agencyPane: agencyPane, creditsCard: creditsCard,
    me: function () { return S.me; }, load: load, remember: remember, playClip: playClip, refresh: function () { if (S.me && S.bell) inbox(); }, talking: function () { return !!S.talk; },
    live: function () { return S.card ? { from: S.card.t.from, label: S.card.t.label, emergency: !!S.card.t.emergency } : null; }, myLink: MY_LINK, nudge: sendNudge, sound: function (n) { var c = ctx(); return c ? sound(c, n, c.currentTime + 0.02) : 0; }, state: function () { return { me: !!S.me, native: S.nativeOn, leader: isLeader(), unlocked: unlocked(), queue: S.queue.length, warm: liveStream(S.warm), engine: !!S.eng, lat: S.lat }; } };
})(window, document);
