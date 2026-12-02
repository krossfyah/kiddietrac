/* ═══════════════════════════════════════════════════════════════════
   KiddieTrac — THE PHONE SIGN-IN FITS ONE SCREEN (2026-10-31).

   Anthony: "for iphone the emulator login page shrink it automatically to fit display size without
   needing to scroll - not sure if this impacts production but check as well".

   Measured (scratchpad lf/loginfit.mjs + demofit.mjs): the phone sign-in was sized for a tall phone.
   The website demo iPhone (393x852 with the 59/34 notch and home-indicator insets, Google +
   Microsoft buttons showing) ran 31px past the bottom - the copyright sat under the home indicator.
   In real phone browsers it scrolled on every short screen: 375x667 (iPhone SE/8) 117px,
   320x568 253px, Android 360x780 58px; the iPhone app on a 320x568 82px.

   Media queries can't know the sign-in's real height: the Google/Microsoft row is there or not
   (hidden in the iPhone app), a signed-out or error banner may show, the authenticator row opens,
   the brand's logo has its own shape, and the safe areas differ per phone. So this measures, and
   steps the page down only as far as it has to - one step at a time, re-measured after each:
     1  tighter spacing everywhere
     2  the logo block a little smaller; fields/buttons a little shorter
     3  logo block, Google/Microsoft row and small print smaller
     4  smaller again, rows closer
     5  (short screens only) the "#1" pill, the subtitle, "No account yet?" and the copyright line go
     6  the slogan / brand tagline goes; an error or signed-out notice compact
   Never hidden: the fields, Log in, Forgot?, passkey, Google/Microsoft, Terms and Privacy.

   THE BROWSER LOOKS LIKE THE APP (2026-12-02, Anthony: "this is the login page using web browser on mobile phone vs
   how it looks like on a true app - make the browser look like the app login screen"). A phone browser's own bars
   take ~150px the app doesn't lose, so the steps above dropped the slogan, the "#1" pill, the subtitle, "No account
   yet?" and the copyright on every phone browser - and Samsung Internet shrinks the page while the keyboard is up,
   so a fit taken then left it at step 5 after the keyboard closed. Now the first four steps only SHRINK (spacing,
   logo block, Google/Microsoft row, text sizes - every piece the app shows stays); pieces go only on a screen
   shorter than ~560px (5, 6). The fields keep their font size (a smaller one makes an iPhone zoom in on focus).
   A keyboard that shrinks the page (a text field focused and the window 120px+ shorter than it has been at this
   width) freezes the fit; it re-fits when the keyboard closes, and again as the page settles.
   Phone layout only (<=768px, or the app on a phone); desktop is untouched. While the keyboard is
   open (html.kt-kb-open, kt-ios-safearea.js) that rule owns the hero; this re-fits when it closes.
   ═══════════════════════════════════════════════════════════════════ */
(function (w, d) {
  'use strict';
  if (w.__ktLoginFit) { return; }
  w.__ktLoginFit = true;
  var STEPS = 6, root = d.documentElement;

  function css() {
    if (d.getElementById('kt-login-fit-css')) { return; }
    var P = 'html.kt-fit-', st = d.createElement('style');
    st.id = 'kt-login-fit-css';
    st.textContent = ''
      // 1 - tighter spacing
      + P + '1 body .ktl-form-side{padding-top:calc(var(--kt-safe-top, env(safe-area-inset-top, 0px)) + 10px)!important;padding-bottom:calc(var(--kt-safe-bottom, env(safe-area-inset-bottom, 0px)) + 8px)!important}'
      + P + '1 .ktl-mobile-hero{margin-bottom:10px!important}'
      + P + '1 .ktl-mobile-hero .ktl-mhero-tag,' + P + '1 .ktl-mobile-hero .kt-wl-tagline{margin-top:8px!important}'
      + P + '1 .kt-lockup{gap:6px!important}'
      + P + '1 .ktl-title{margin-bottom:2px!important}'
      + P + '1 .ktl-sub{margin-bottom:10px!important}'
      + P + '1 .ktl-wrap #kt-social{margin:0 0 2px!important}'
      + P + '1 .ktl-wrap .auth-form .form-row{margin-bottom:12px!important}'
      // the password row keeps room for "Forgot?" hanging under it (it sits 21px below the field)
      + P + '1 .ktl-wrap .auth-form .form-row.kt-pw-row{margin-bottom:24px!important}'
      + P + '1 .ktl-wrap #submitBtn{margin-top:4px!important}'
      + P + '1 #ktPasskeyWrap{margin-top:8px!important}'
      + P + '1 #ktPasskeyWrap>div:first-child{margin:0 0 8px!important}'
      + P + '1 .ktl-foot{margin-top:8px!important}'
      + P + '1 .ktl-legal{margin-top:8px!important}'
      // 2 - the logo block a little smaller; fields and buttons a little shorter
      // zoom, not width: the KiddieTrac wordmark is the card's background, a white-label logo is an <img> on a white
      // tile - zoom shrinks either as a whole and the layout follows (a transform would leave the old space behind).
      /* THE "GET IT ON GOOGLE PLAY" BADGE GOES FIRST (2026-12-02, Anthony, phone browser: "doesnt have all of the details
         such as the bottom words, smart management platform words"). kt-get-app.js adds it to the sign-in on phone
         browsers only - the app never has it - with the footer's class (.ktl-foot), so on a phone its ~55px tipped the
         fit to step 5, whose ".ktl-foot" rule then hid it too: the slogan, "#1", subtitle, "No account yet?" and
         copyright went for a badge that was not shown either. It is the first thing to make room now, so the page keeps
         everything the app shows. */
      /* (2026-12-02, "the google play download icon briefly shows up and goes away") It now starts hidden and fit()
         shows it (html.kt-ga-ok) only when the page fits with it at full size, so it is never drawn and taken away. */
      + 'html:not(.kt-ga-ok) #ktGetApp{display:none!important}'
      + P + '2 .ktl-mobile-hero{zoom:.86}'
      + P + '2 .ktl-wrap .auth-form input{padding-top:12px!important;padding-bottom:12px!important}'
      + P + '2 .ktl-wrap .auth-form .form-row>label,' + P + '2 .ktl-wrap .auth-form .pw-label-row label{top:14px}'
      + P + '2 .ktl-wrap #submitBtn{padding-top:11px!important;padding-bottom:11px!important}'
      + P + '2 #ktPasskeyBtn{padding:9px!important}'
      // 3 - logo block, Google/Microsoft row and the small print smaller (all still there)
      + P + '3 .ktl-mobile-hero{zoom:.76}'
      + P + '3 .ktl-wrap #kt-social{zoom:.86}'
      + P + '3 .ktl-title{font-size:21px!important}'
      + P + '3 .ktl-sub{font-size:12.5px!important;margin-bottom:8px!important}'
      + P + '3 .ktl-foot{font-size:11.5px!important;line-height:1.4!important}'
      + P + '3 .ktl-legal{font-size:10.5px!important}'
      // 4 - smaller again, rows a little closer
      + P + '4 .ktl-mobile-hero{zoom:.68}'
      + P + '4 .ktl-wrap #kt-social{zoom:.76}'
      + P + '4 .ktl-title{font-size:19px!important}'
      + P + '4 .ktl-wrap .auth-form .form-row{margin-bottom:9px!important}'
      + P + '4 .ktl-wrap .auth-form .form-row.kt-pw-row{margin-bottom:22px!important}'
      // 5 - a very short screen only: no "#1" pill, subtitle, "No account yet?" or copyright line (Terms - Privacy stay)
      + P + '5 .ktl-mobile-hero .kt-no1,' + P + '5 .ktl-sub,' + P + '5 .ktl-foot:not(.kt-ga),' + P + '5 .ktl-legal .kt-copyright,' + P + '5 .ktl-legal br{display:none!important}'
      + P + '5 .ktl-legal{margin-top:10px!important}'
      // 6 - no slogan / brand tagline; an error or signed-out notice compact (a notice can arrive late)
      + P + '6 .ktl-mobile-hero .ktl-mhero-tag,' + P + '6 .ktl-mobile-hero .kt-wl-tagline{display:none!important}'
      + P + '6 .ktl-mobile-hero{zoom:.6}'
      + P + '6 .ktl-wrap #errorMsg,' + P + '6 #signedOutBanner{padding:7px 10px!important;margin:0 0 8px!important;font-size:12px!important}';
    (d.head || root).appendChild(st);
  }

  function phone() {
    try { return w.matchMedia('(max-width: 768px)').matches || root.classList.contains('kt-native'); } catch (e) { return false; }
  }
  function px(v) { var n = parseFloat(v); return isNaN(n) ? 0 : n; }
  var probe = null;
  function safeBottom() {
    var v = px(getComputedStyle(root).getPropertyValue('--kt-safe-bottom'));
    if (v) { return v; }
    if (!probe) {
      probe = d.createElement('div');
      probe.style.cssText = 'position:fixed;left:-9999px;top:0;width:1px;height:0;padding-bottom:env(safe-area-inset-bottom,0px);visibility:hidden;pointer-events:none';
      (d.body || root).appendChild(probe);
    }
    return probe.offsetHeight || 0;
  }
  /* THE SIGN-IN'S OWN HEIGHT, NOT THE PAGE'S (2026-12-02, measured on Anthony's Android Chrome, 411x751: the sign-in
     ended at 627px, but the page was 807px tall - something outside the sign-in added 56px under it. Measuring the
     page's scrollHeight, the fit stepped all the way to 6 trying to remove height it could never remove, and took the
     slogan, "#1", subtitle and footer with it.) Only the sign-in counts: its last line against the bottom of the
     screen, and its first line against the top (centred content that is too tall runs above the screen). */
  function over() {
    var se = d.scrollingElement || root, sy = w.pageYOffset || se.scrollTop || 0;
    var vh = (w.innerHeight || se.clientHeight) - safeBottom();
    var o = -Infinity;
    var legal = d.querySelector('.ktl-legal') || d.querySelector('.ktl-foot');
    if (legal && legal.offsetParent !== null) { o = Math.ceil(legal.getBoundingClientRect().bottom + sy - vh); }
    var first = d.querySelector('.ktl-mobile-hero');
    if (first && first.offsetParent !== null) { o = Math.max(o, Math.ceil(-(first.getBoundingClientRect().top + sy))); }
    return o === -Infinity ? se.scrollHeight - se.clientHeight : o;
  }
  function set(n) {
    for (var i = 1; i <= STEPS; i++) { root.classList.toggle('kt-fit-' + i, i <= n); }
  }

  /* The tallest the window has been at this width: a keyboard that resizes the page (Samsung Internet, Chrome with
     resizes-content) makes it 120px+ shorter while a text field has focus. */
  var tall = { w: 0, h: 0 };
  function pageKeyboard() {
    var iw = w.innerWidth || 0, ih = w.innerHeight || 0;
    if (iw !== tall.w) { tall.w = iw; tall.h = ih; }
    var a = d.activeElement, typing = !!(a && (a.tagName === 'INPUT' || a.tagName === 'TEXTAREA') && !/^(checkbox|radio|button|submit)$/i.test(a.type || ''));
    if (!typing || ih > tall.h) { tall.h = Math.max(tall.h, ih); }
    return typing && ih < tall.h - 120;
  }
  var busy = false, queued = false;
  function fit() {
    queued = false;
    if (!d.querySelector('.ktl-form-side')) { return; }
    if (root.classList.contains('kt-kb-open')) { return; }        // the keyboard rule owns the hero while typing
    if (pageKeyboard()) { return; }                                 // Android browsers: the keyboard shrank the page
    if (!phone()) { set(0); root.classList.add('kt-ga-ok'); return; }
    busy = true;
    root.classList.remove('kt-ga-ok');                              // fit everything the app shows first
    set(0);
    var n = 0;
    while (n < STEPS && over() > 1) { n++; set(n); }
    // Then the Google Play badge, only if it fits as well - decided before it is ever drawn, so it never flashes.
    var ga = d.getElementById('ktGetApp');
    if (n === 0 && ga && !ga.hidden) { root.classList.add('kt-ga-ok'); if (over() > 1) { root.classList.remove('kt-ga-ok'); } }
    root.setAttribute('data-kt-fit', String(n));
    busy = false;
  }
  // setTimeout, not requestAnimationFrame: a frame callback can be held back (a page still hidden while it loads),
  // and a fit that never runs leaves the page scrolling.
  function soon() { if (queued) { return; } queued = true; setTimeout(fit, 30); }
  /* Late arrivals that change nothing we watch (web fonts swapping in, the social sign-in row deciding, the launch
     scene handing over): look again every second for the first eight seconds - a few cheap reflows, phone sign-in only. */
  function later() { for (var i = 1; i <= 8; i++) { setTimeout(soon, i * 1000); } }

  function boot() {
    css();
    try { var pw = d.getElementById('password'), row = pw && pw.closest ? pw.closest('.form-row') : null; if (row) { row.classList.add('kt-pw-row'); } } catch (e) {}
    fit();
    later();
    // A resize can land while the browser is still animating its bars or keyboard: look again once it has settled.
    w.addEventListener('resize', function () { soon(); setTimeout(soon, 350); setTimeout(soon, 900); });
    d.addEventListener('focusout', function () { setTimeout(soon, 350); }, true);
    w.addEventListener('load', soon);
    w.addEventListener('orientationchange', soon);
    if (d.fonts && d.fonts.ready) { d.fonts.ready.then(soon); }
    try { if (d.fonts && d.fonts.addEventListener) { d.fonts.addEventListener('loadingdone', soon); } } catch (e) {}
    d.addEventListener('visibilitychange', function () { if (!d.hidden) { soon(); } });
    // A logo that loads late (the brand's own) changes the hero's height.
    d.addEventListener('load', function (e) { if (e.target && e.target.tagName === 'IMG') { soon(); } }, true);
    try {
      var side = d.querySelector('.ktl-form-side');
      if (side) {
        new MutationObserver(function () { if (!busy) { soon(); } })
          .observe(side, { childList: true, subtree: true, attributes: true, attributeFilter: ['hidden', 'style', 'src'] });
      }
      /* The brand arrives on its own schedule (boot.js / branding-loader add a stylesheet and swap the logo): a white-label
         sign-in measured before its brand styles landed fitted, then grew past the bottom (Starlight at 375x667). Watch the
         parts' own sizes, and stylesheets being added. A size we caused ourselves settles: the next fit lands on the same step. */
      if (w.ResizeObserver) {
        var ro = new ResizeObserver(function () { if (!busy) { soon(); } });
        ['.ktl-mobile-hero', '.ktl-form-inner', '.ktl-legal'].forEach(function (sel) { var el = d.querySelector(sel); if (el) { ro.observe(el); } });
      }
      if (d.head) { new MutationObserver(function () { if (!busy) { soon(); } }).observe(d.head, { childList: true }); }
      // Keyboard closed (kt-kb-open removed), the app shape decided (kt-native), white label applied (kt-wl): fit again.
      var last = '';
      new MutationObserver(function () {
        if (busy) { return; }
        var c = root.className.replace(/\bkt-fit-\d\b/g, '').replace(/\s+/g, ' ').trim();
        if (c !== last) { last = c; soon(); }
      }).observe(root, { attributes: true, attributeFilter: ['class', 'style'] });
    } catch (e) {}
  }
  /* WHAT A REAL PHONE BROWSER MEASURES (2026-12-02, Anthony: "i refreshed and reloaded it but dont see the new changes").
     A desktop frame of the same size kept every line; his Android browser still did not. One report per page load from
     a phone BROWSER (never the app), 4 s in: window and screen sizes, the step chosen, each part's height, whether a
     field had focus. Numbers only - no values, no names - to the boot-diag log, like the iPhone keyboard trace. */
  function report() {
    try {
      var C = w.Capacitor;
      if (!phone() || (C && C.isNativePlatform && C.isNativePlatform()) || !d.querySelector('.ktl-form-side')) { return; }
      var hgt = function (s) { var e = d.querySelector(s); if (!e) { return null; } var r = e.getBoundingClientRect(); return [Math.round(r.top), Math.round(r.height), getComputedStyle(e).display]; };
      var se = d.scrollingElement || root, vv = w.visualViewport, ae = d.activeElement;
      var data = { k: 'loginfit', v: 3, iw: w.innerWidth, ih: w.innerHeight, ch: root.clientHeight, vvh: vv ? Math.round(vv.height) : null,
        sw: screen.width, sh: screen.height, dpr: w.devicePixelRatio, fit: root.getAttribute('data-kt-fit'), over: Math.round(over()),
        sH: se.scrollHeight, tall: tall.h, kb: pageKeyboard() ? 1 : 0, ae: (ae && ae.tagName) || '', cls: root.className.replace(/\s+/g, ' ').slice(0, 300),
        hero: hgt('.ktl-mobile-hero'), tag: hgt('.ktl-mhero-tag'), no1: hgt('.kt-no1'), title: hgt('.ktl-title'), sub: hgt('.ktl-sub'), social: hgt('#kt-social'),
        below: (function () { var out = []; try { [].forEach.call(d.querySelectorAll('body > *, body > * > *'), function (e) { var r = e.getBoundingClientRect(), cs = getComputedStyle(e);
            if (r.height > 0 && r.bottom > w.innerHeight + 1 && cs.display !== 'none') { out.push([e.tagName + (e.id ? '#' + e.id : '') + (typeof e.className === 'string' && e.className ? '.' + e.className.trim().split(/\s+/).slice(0, 3).join('.') : ''), Math.round(r.top), Math.round(r.height), cs.position]); } }); } catch (x) {} return out.slice(0, 12); })(),
        form: hgt('#loginForm'), foot: hgt('.ktl-foot:not(.kt-ga)'), ga: hgt('#ktGetApp'), legal: hgt('.ktl-legal'), side: hgt('.ktl-form-side'), inner: hgt('.ktl-form-inner') };
      var body = JSON.stringify({ data: JSON.stringify(data) });
      if (navigator.sendBeacon && navigator.sendBeacon('/api/v1/diag/boot', new Blob([body], { type: 'application/json' }))) { return; }
      fetch('/api/v1/diag/boot', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: body, keepalive: true });
    } catch (e) {}
  }
  setTimeout(report, 4000);
  if (d.readyState === 'loading') { d.addEventListener('DOMContentLoaded', boot); } else { boot(); }
  w.KT = w.KT || {}; w.KT.loginFit = fit;
})(window, document);
