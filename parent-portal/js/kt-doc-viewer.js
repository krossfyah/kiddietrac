/* ═══════════════════════════════════════════════════════════════════
   KiddieTrac — global document viewer (2026-08-12)

   Viewing a document keeps you inside the portal: it opens in a panel over a
   dimmed backdrop, the way Forms Manager already opened its PDFs. Handing the
   file to the browser instead opened a new tab — and in the APK an EXTERNAL
   browser, which loses the session and strands the user outside the app with
   no way back but the task switcher.

   Two ways in, so no screen has to be rewritten to benefit:

     1. KT.viewDocument(url, { title, label, filename }) — call it directly.
     2. A capture-phase click delegate that catches ordinary links to documents
        (/storage/…, .pdf, images, blob:) and routes them here instead.

   VIEW ONLY. Anything that genuinely downloads is left alone: a link carrying
   `download`, or `data-kt-download`, or an explicit `data-kt-no-viewer`, still
   behaves exactly as it did. The panel offers "Open in new tab" as the escape
   hatch for anyone who prefers the browser's own viewer or wants to save it.
   ═══════════════════════════════════════════════════════════════════ */
(function (w) {
  'use strict';
  var d = w.document;

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  var IMAGE_RE = /\.(png|jpe?g|gif|webp|bmp|svg)(\?|#|$)/i;
  var VIEWABLE_RE = /\.(pdf|png|jpe?g|gif|webp|bmp|svg|txt)(\?|#|$)/i;
  /* Files a browser cannot draw in a frame (2026-10-09). Framed, a .docx is a blank white
     panel or a silent download; they get a card with the name and a Download button. */
  var OFFICE_RE = /\.(docx?|xlsx?|pptx?|odt|ods|odp|rtf|zip|csv)(\?|#|$)/i;
  var OFFICE_MIME_RE = /(msword|officedocument|ms-excel|ms-powerpoint|opendocument|rtf|zip|text\/csv)/i;

  function isImage(url) { return IMAGE_RE.test(String(url || '')); }

  /* True when this is the packaged app, whose web view ignores window.print().
     Checked through Capacitor rather than by sniffing the user agent, because that is
     the same signal kt-doc-viewer already trusts for openExternally(). */
  function nativePrintUnavailable() {
    try {
      var C = w.Capacitor;
      return !!(C && (C.isNativePlatform ? C.isNativePlatform() : C.isNative));
    } catch (e) { return false; }
  }

  /* PAGES DRAWN BY pdf.js ON A TOUCH PHONE TOO (2026-10-20), not only in the app. A phone
     browser's PDF frame shows one flat page (iOS) or nothing at all (Android Chrome), and
     either way nothing inside it can be pinched. Drawn pages zoom like everything else. */
  function touchPhone() {
    try {
      return !!(w.matchMedia && w.matchMedia('(pointer:coarse)').matches)
        && Math.min(w.screen.width || 9999, w.screen.height || 9999) < 820;
    } catch (e) { return false; }
  }
  function canvasPdf() { return nativePrintUnavailable() || touchPhone(); }

  /* PINCH TO ZOOM (2026-10-20, Anthony: "have ability to pinch zoom when opening up
     forms/documents etc in the popup - full sweep"). kt-pinch-zoom.js does the gesture;
     these attach it to a pane of drawn pages or to a single picture. */
  function zoomPages(host) {
    if (!w.KT || !w.KT.pinchZoom) { return; }
    w.KT.pinchZoom(host, { mode: 'zoom', onSettle: function (z) { if (host.__ktSharpen) { host.__ktSharpen(z); } } });
  }
  function zoomPicture(host) {
    if (!w.KT || !w.KT.pinchZoom) { return; }
    w.KT.pinchZoom(host, { mode: 'size', target: function () { return host.querySelector('img'); } });
  }

  // Open a URL the old way — a real new tab, or the in-app browser on the APK.
  // The panel's "Open in new tab" button, and every link in an email frame (frameLinks below).
  function openExternally(url) {
    // mailto:/tel:/sms: are the phone's (or the computer's mail app) - navigating to one never leaves the portal.
    var phone = /^(mailto|tel|sms|geo):/i.test(String(url || ''));
    try {
      var C = w.Capacitor;
      var native = C && (C.isNativePlatform ? C.isNativePlatform() : C.isNative);
      var B = C && C.Plugins && C.Plugins.Browser;
      if (native && !phone && B && B.open) { B.open({ url: url }); return; }
      // In the app without the Browser plugin, and mailto:/tel: anywhere: the app hands it to the phone
      // (Capacitor launchIntent / UIApplication.open), a computer to its mail or phone app.
      if (native || phone) { w.location.href = url; return; }
      /* A NEW TAB, NEVER THIS ONE (2026-11-13). window.open with 'noopener' returns null even when the tab opened, so
         the old "if (!t) location.href = url" replaced the portal with the link every time. A link with rel=noopener
         opens the tab and leaves the portal where it is. */
      var a = w.document.createElement('a');
      a.href = url; a.target = '_blank'; a.rel = 'noopener noreferrer';
      w.document.body.appendChild(a); a.click();
      setTimeout(function () { try { a.remove(); } catch (e) {} }, 300);
    } catch (e) { try { w.open(url, '_blank', 'noopener'); } catch (_e) {} }
  }

  /* LINKS IN AN EMAIL OPEN IN THE BROWSER (2026-11-13, Anthony: "click in on links on the email client doesn't trigger
     my browser to view the links"). An email is drawn in a sandboxed srcdoc frame with <base target="_blank">, so each
     link asks for a NEW WINDOW. A desktop browser opens a tab; the KiddieTrac app has nowhere to put one - the Android
     WebView never enables multiple windows, so the tap went nowhere or loaded the site inside the little frame (where
     most sites refuse to be framed and it stays blank). Every link in such a frame is now caught in the frame and
     opened the one way above: the phone's browser in the app, a new tab on a computer. Same-page #anchors still scroll
     the email; javascript: and anything else is dropped. Re-attached on every load (a srcdoc change is a new document). */
  function frameLinks(frame) {
    if (!frame || frame.__ktLinks) { return; }
    frame.__ktLinks = true;
    var hook = function () {
      var doc; try { doc = frame.contentDocument; } catch (e) { return; }
      if (!doc || doc.__ktLinks) { return; }
      doc.__ktLinks = true;
      doc.addEventListener('click', function (e) {
        if (e.defaultPrevented || e.button > 1) { return; }
        var a = e.target && e.target.closest ? e.target.closest('a[href], area[href]') : null;
        if (!a) { return; }
        var raw = (a.getAttribute('href') || '').trim();
        if (/^#/.test(raw)) { return; }
        e.preventDefault();
        var url = a.href;
        if (/^(https?|mailto|tel|sms):/i.test(url)) { openExternally(url); }
      }, true);
    };
    frame.addEventListener('load', hook);
    hook();
  }

  /* ANDROID'S WEBVIEW CANNOT RENDER A PDF. AT ALL.

     Desktop Chrome and iOS WKWebView both have a built-in PDF viewer, so
     `<iframe src="…pdf">` shows the document and the panel looked finished. Android's
     WebView has no such viewer and no plugin to fall back on: the iframe loads, renders
     nothing, and you get a blank white rectangle inside a correct-looking dialog.
     Anthony, 2026-09-15: "viewing immuzation upload files on mobile apk doesnt show the
     contents in the popup and a blank window."

     pdf.js draws to a canvas, which a WebView renders like any other drawing — it is how
     kt-form-filler already shows a fillable form inside the APK, so the library, the
     version and the worker URL are deliberately the same three constants. A second
     viewer built a different way would disagree with that one within a month.

     Only PDFs, and only where the frame cannot do it: an image is an <img>, and desktop
     keeps the iframe, which is lighter and needs no network. And if the library will not
     load — offline, CDN blocked — the panel says so and offers to hand the file to the
     system, which is the one thing it must never do SILENTLY. */
  /* SERVED BY US, NOT BY A CDN, and that is the whole reason this works.

     From unpkg, getDocument() parsed the file fine — page count, page size, all
     correct — and page.render() then hung forever against a blank canvas. Rendering
     is the part that needs the WORKER, and a Worker cannot be constructed from
     another origin; pdf.js falls back to a fake worker that never settles here,
     with nothing in the console to say so. Measured: settled='pending', ink=0 on a
     900x585 canvas that was fully opaque and completely empty.

     Same-origin also means it works with no network at all, which matters for an
     app people open in a car park. 1.4MB, fetched only when somebody actually opens
     a PDF. (2026-09-15) */
  /* Generous: a health-unit printout on a slow phone is a real case, and cutting a
     working render short to show an error would be its own bug. */
  var RENDER_WATCHDOG_MS = 12000;

  /* WHERE THIS FILE CAME FROM, not where the page is. The no-login sign page lives on the API
     host and loads this script from the app host; a bare '/js/vendor/...' asked the API host
     for the PDF worker, got a 404, and pdf.js put "Setting up fake worker failed: Cannot load
     script at ..." in front of a parent (2026-10-25). */
  var ASSET = (function () {
    try { var cs = document.currentScript; if (cs && cs.src) return new URL(cs.src, location.href).origin; } catch (e) {}
    return '';
  })();

  /* An error for a person. Library and loading failures (a script that would not load, the
     PDF worker, a damaged file) are never shown word for word: they name files and URLs. */
  var LIB_RX = /fake worker|Cannot load script|Could not load\b|failed to load|importScripts|Invalid PDF|PDF header|PDFException|Unexpected server response|NetworkError|Failed to fetch|Worker/i;
  function ktSaid(e, fallback) {
    var m = (e && e.message) || (typeof e === 'string' ? e : '');
    if (!m || LIB_RX.test(m)) return fallback;
    return w.__ktCleanError ? w.__ktCleanError(m) : m;
  }
  var PDFJS_URL = ASSET + '/js/vendor/pdf.min.js';
  var PDFJS_WORKER = ASSET + '/js/vendor/pdf.worker.compat.js?v=20261025';   // shims for older WebViews (tickets #175/#176)

  function loadScript(src) {
    return new Promise(function (res, rej) {
      var existing = d.querySelector('script[data-kt-lib="' + src + '"]');
      if (existing) {
        if (existing.dataset.loaded) { return res(); }
        existing.addEventListener('load', function () { res(); });
        existing.addEventListener('error', rej);
        return;
      }
      var el = d.createElement('script');
      el.src = src; el.async = true; el.setAttribute('data-kt-lib', src);
      el.onload = function () { el.dataset.loaded = '1'; res(); };
      el.onerror = function () { rej(new Error('Could not load ' + src)); };
      d.head.appendChild(el);
    });
  }

  function ensurePdfJs() {
    return loadScript(PDFJS_URL).then(function () {
      var lib = w.pdfjsLib || w.pdfjsDistBuildPdf;
      if (!lib) { throw new Error('PDF viewer failed to load'); }
      try { lib.GlobalWorkerOptions.workerSrc = PDFJS_WORKER; } catch (e) {}
      return lib;
    });
  }

  /* Every page, top to bottom, in one scrolling column. A card is one page and a health
     unit printout is three; paging controls would be furniture for a document you are
     going to scroll anyway. */
  function renderPdfInto(host, buf) {
    return ensurePdfJs().then(function (pdfjs) {
      return pdfjs.getDocument({ data: new Uint8Array(buf.slice(0)) }).promise;
    }).then(function (doc) {
      host.innerHTML = '';
      var width = Math.max(280, Math.min(900, host.clientWidth - 24));
      var chain = Promise.resolve();
      var drawn = [];
      zoomPages(host);
      /* Zoomed in, the pages are re-drawn at the new resolution once the fingers stop, so
         text is crisp rather than a stretched bitmap. Capped by area: a 5x page on a 3x
         screen would be a canvas larger than a phone will allocate. */
      host.__ktSharpen = function (z) {
        var dpr0 = Math.min(2, w.devicePixelRatio || 1);
        drawn.forEach(function (pg) {
          var k = Math.min(4, dpr0 * Math.max(1, z));
          var area = pg.vp.width * pg.vp.height;
          if (area * k * k > 16e6) { k = Math.sqrt(16e6 / area); }
          k = Math.round(k * 4) / 4;
          if (pg.k === k) { return; }
          pg.k = k;
          var off = d.createElement('canvas');
          off.width = Math.floor(pg.vp.width * k); off.height = Math.floor(pg.vp.height * k);
          var oc = off.getContext('2d'); oc.scale(k, k);
          var AM2 = w.pdfjsLib && w.pdfjsLib.AnnotationMode;
          pg.page.render({ canvasContext: oc, viewport: pg.vp, annotationMode: AM2 ? AM2.ENABLE : undefined }).promise.then(function () {
            if (pg.k !== k) { return; }               // a newer zoom already asked for another size
            pg.canvas.width = off.width; pg.canvas.height = off.height;
            pg.canvas.getContext('2d').drawImage(off, 0, 0);
          }).catch(function () {});
        });
      };
      for (var i = 1; i <= doc.numPages; i++) {
        (function (n) {
          chain = chain.then(function () {
            return doc.getPage(n).then(function (page) {
              var base = page.getViewport({ scale: 1 });
              var viewport = page.getViewport({ scale: width / base.width });
              var canvas = d.createElement('canvas');
              // Device resolution so text stays crisp, capped at 2 — at dpr 3 the canvas
              // is 9x the pixel area for no perceptible gain, which is most of why the
              // form filler used to crawl in the APK.
              var dpr = Math.min(2, w.devicePixelRatio || 1);
              canvas.width = Math.floor(viewport.width * dpr);
              canvas.height = Math.floor(viewport.height * dpr);
              // No max-width: the page is already drawn to fit, and pinch-zoom scales it up.
              canvas.style.cssText = 'display:block;margin:0 auto 12px;width:'
                + Math.floor(viewport.width) + 'px;border-radius:6px;background:#fff;'
                + 'box-shadow:0 2px 10px rgba(8,20,40,.25);';
              drawn.push({ page: page, vp: viewport, canvas: canvas, k: dpr });
              host.appendChild(canvas);
              var ctx = canvas.getContext('2d');
              ctx.scale(dpr, dpr);
              /* ANNOTATIONS ON THE CANVAS. pdf.js by default leaves form-field values for
                 an HTML layer this viewer does not build, so a filled form that kept its
                 fields drew with every box EMPTY. ENABLE paints the field appearances
                 (typed answers, ticks) the way a desktop viewer shows them. */
              var AM = w.pdfjsLib && w.pdfjsLib.AnnotationMode;
              return page.render({ canvasContext: ctx, viewport: viewport, annotationMode: AM ? AM.ENABLE : undefined }).promise;
            });
          });
        }(i));
      }
      return chain;
    });
  }

  /* ── PRINTING, ONE WAY (2026-11-06) ──────────────────────────────────────
     Anthony: "for some reason the print function on the mobile isn't working - fully sweep". Every Print on a phone
     printed an IFRAME: a hidden one, or the panel's frame. A phone browser ignores that or prints the page behind it,
     and the apps' web views ignore print() altogether. So:
       - the apps:   the document goes to the app's own print plugin (KtPrint, Android PrintManager / iOS AirPrint),
                     as HTML or as the PDF's bytes. An app built before it says to update, unless the screen has a
                     session-less link for the device's browser (externalPrint), which it still uses;
       - a phone:    the top page is printed, with everything but a print-only copy of the document hidden;
       - a desktop:  the frame is printed, as it always was.
     KT.printDoc({ html } | { url, mime } | { blob }, { title }) is the entry point; the viewer's Print buttons, docWindow's
     print(), window.print() inside a printout and window.print() in the apps all come here. */
  function printPlugin() {
    try { var P = w.Capacitor && w.Capacitor.Plugins && w.Capacitor.Plugins.KtPrint; return (P && P.print) ? P : null; }
    catch (e) { return null; }
  }
  function printSaid(head, body) {
    if (w.KT && w.KT.toast) { w.KT.toast('🖨️', head, body, '#B45309'); }
  }
  function needAppUpdate() {
    printSaid('Update the app to print', 'Printing needs the latest KiddieTrac app from the App Store or Google Play.');
    return Promise.resolve(false);
  }
  function printFailed(e) {
    printSaid('Could not print', ktSaid(e, 'Please try again.'));
    return false;
  }
  function blobToBase64(blob) {
    return new Promise(function (res, rej) {
      var r = new FileReader();
      r.onload = function () { var s = String(r.result || ''); res(s.slice(s.indexOf(',') + 1)); };
      r.onerror = function () { rej(new Error('The document could not be read.')); };
      r.readAsDataURL(blob);
    });
  }
  function blobToDataUrl(blob) {
    return new Promise(function (res, rej) {
      var r = new FileReader();
      r.onload = function () { res(String(r.result || '')); };
      r.onerror = function () { rej(new Error('The document could not be read.')); };
      r.readAsDataURL(blob);
    });
  }
  // A protected /api file needs the session; a blob:, a signed link or a public file does not.
  function blobForPrint(url) {
    var u = String(url || '');
    if (/^(blob|data):/i.test(u)) { return w.fetch(u).then(function (r) { return r.blob(); }); }
    var abs; try { abs = new URL(u, w.location.href); } catch (e) { abs = null; }
    if (abs && abs.origin === w.location.origin && /\/api\//.test(abs.pathname) && !/[?&](signature|expires)=/.test(abs.search)) {
      return fetchFileBlob(abs.href);
    }
    return w.fetch(u, { credentials: 'omit' }).then(function (r) {
      if (!r.ok) { throw new Error('That file is no longer available.'); }
      return r.blob();
    });
  }
  function sheetsDoc(sheets, title) {
    return '<!doctype html><meta charset="utf-8"><title>' + esc(title) + '</title>'
      + '<style>@page{margin:10mm}body{margin:0}img{display:block;width:100%;page-break-after:always;break-after:page}'
      + 'img:last-child{page-break-after:auto;break-after:auto}</style>'
      + sheets.map(function (src) { return '<img src="' + src + '">'; }).join('');
  }
  function textDoc(txt, title) {
    return '<!doctype html><meta charset="utf-8"><title>' + esc(title) + '</title><pre style="margin:0;white-space:pre-wrap;overflow-wrap:anywhere;font:12.5px/1.5 ui-monospace,Consolas,monospace;">' + esc(txt) + '</pre>';
  }

  /* The phone browser: a print-only copy of the document in a shadow root, so its styles and the portal's stay apart,
     and the top page printed - the one print() a phone browser honours. Synchronous when it can be, so it stays inside
     the tap. */
  var PRINT_CSS_ID = 'kt-printdoc-css';   // not kt-print-css: kt-polish-v2's print rules own that id
  function printTop(html, title) {
    if (!d.getElementById(PRINT_CSS_ID)) {
      var st = d.createElement('style');
      st.id = PRINT_CSS_ID;
      st.textContent = '@media screen{#kt-print-host{display:none !important}}'
        + '@media print{html.kt-printing,html.kt-printing body{height:auto !important;min-height:0 !important;overflow:visible !important;background:#fff !important}'
        + 'html.kt-printing body>*:not(#kt-print-host){display:none !important}'
        + 'html.kt-printing #kt-print-host{display:block !important;position:static !important}}';
      d.head.appendChild(st);
    }
    var old = d.getElementById('kt-print-host'); if (old) { old.remove(); }
    var host = d.createElement('div');
    host.id = 'kt-print-host';
    var root = host.attachShadow ? host.attachShadow({ mode: 'open' }) : host;
    // The document's own html/body rules would match nothing in a shadow root: they move onto its wrapper.
    var body = String(html).replace(/<style([^>]*)>([\s\S]*?)<\/style>/gi, function (m, a, css) {
      return '<style' + a + '>' + css.replace(/(^|[\s,{}>+~])(html|body)(?![\w-])/g, '$1.kt-pb') + '</style>';
    }).replace(/<script[\s\S]*?<\/script>/gi, '');
    root.innerHTML = '<style>:host{display:block;background:#fff;color:#000}</style><div class="kt-pb">' + body + '</div>';
    d.body.appendChild(host);
    var was = d.title;
    if (title) { d.title = title; }
    d.documentElement.classList.add('kt-printing');
    function done() {
      w.removeEventListener('afterprint', done);
      d.documentElement.classList.remove('kt-printing');
      d.title = was;
      try { host.remove(); } catch (e) {}
    }
    function go() {
      w.addEventListener('afterprint', done);
      try { w.print(); } catch (e) { done(); }
    }
    // Pictures must be decoded first or they print blank; plain documents print inside the tap.
    var imgs = Array.prototype.slice.call(root.querySelectorAll('img')).filter(function (i) { return !i.complete; });
    if (!imgs.length) { go(); return Promise.resolve(true); }
    return new Promise(function (res) {
      var left = imgs.length;
      function one() { if (--left === 0) { go(); res(true); } }
      imgs.forEach(function (i) { i.addEventListener('load', one); i.addEventListener('error', one); });
    });
  }

  /* A frame's print() holds the page while Chrome's print preview is open, and the frame's afterprint never reaches
     the freeze watchdog: an org chart left in preview for 20s was filed as a UI freeze (ticket #282, 2026-11-27).
     Tell the watchdog a dialog was open, the same as kt-qr.js does for its poster. */
  function noteDialog() { try { (w.__ktNoteBlockingDialog || function () {})(); } catch (e) {} }

  // The desktop: a hidden frame, printed on its own so the dashboard does not come out with it.
  function printInFrame(html) {
    var pf = d.createElement('iframe');
    pf.setAttribute('aria-hidden', 'true');
    pf.style.cssText = 'position:fixed;left:-10000px;top:0;width:800px;height:600px;border:0;';
    d.body.appendChild(pf);
    return new Promise(function (res) {
      pf.addEventListener('load', function () {
        w.setTimeout(function () {
          try { pf.contentWindow.focus(); pf.contentWindow.print(); } catch (e) {} noteDialog();
          // Removing it during print cancels the job in some browsers.
          w.setTimeout(function () { try { pf.remove(); } catch (e) {} }, 60000);
          res(true);
        }, 150);
      });
      pf.srcdoc = String(html);
    });
  }

  function printHtml(html, title, opts) {
    opts = opts || {};
    if (nativePrintUnavailable()) {
      var P = printPlugin();
      if (!P) {
        if (opts.externalPrint) { return legacyExternal(opts.externalPrint); }
        return needAppUpdate();
      }
      return Promise.resolve(P.print({ html: String(html), baseUrl: w.location.origin + '/', name: title || 'KiddieTrac' }))
        .then(function () { return true; }, printFailed);
    }
    if (touchPhone()) { return printTop(html, title); }
    return printInFrame(html);
  }

  // An app built before KtPrint: the device's own browser, given a link that needs no session.
  function legacyExternal(getUrl) {
    return Promise.resolve().then(getUrl).then(function (u) {
      if (!u) { throw new Error('no link'); }
      openExternally(u);
      return true;
    }).catch(function () { return needAppUpdate(); });
  }

  // A file, in the apps: its bytes go to the plugin - a PDF as itself, a picture or text in a page.
  function nativePrintFile(url, mime, title, opts) {
    var P = printPlugin();
    if (!P) {
      if (opts && opts.externalPrint) { return legacyExternal(opts.externalPrint); }
      if (!/^(blob|data):/i.test(String(url))) { return legacyExternal(function () { return url; }); }
      return needAppUpdate();
    }
    var name = title || 'KiddieTrac';
    return blobForPrint(url).then(function (blob) {
      return blob.slice(0, 5).text().then(function (head) {
        var type = blob.type || mime || '';
        if (head === '%PDF-' || /pdf/i.test(type)) {
          return blobToBase64(blob).then(function (b64) { return P.print({ pdf: b64, name: name }); });
        }
        if (/^image\//i.test(type)) {
          return blobToDataUrl(blob).then(function (du) { return P.print({ html: sheetsDoc([du], name), name: name }); });
        }
        return blob.text().then(function (txt) {
          var html = /html/i.test(type) || /^\s*</.test(txt) ? txt : textDoc(txt, name);
          return P.print({ html: html, baseUrl: w.location.origin + '/', name: name });
        });
      });
    }).then(function () { return true; }, printFailed);
  }

  /* KT.printDoc(src, { title, filename, mime, externalPrint }) -> Promise
       src: an HTML string or { html }   - a printout built by the screen (an invoice, a certificate, a summary)
            { blob } or { url, mime }    - a file; it opens in the viewer and its Print runs once the pages are drawn
     Call it inside the tap where possible: a phone browser keeps the print in the gesture. */
  function printDoc(src, opts) {
    opts = opts || {};
    var title = opts.title || 'KiddieTrac';
    if (typeof src === 'string') { src = { html: src }; }
    if (!src) { return Promise.resolve(false); }
    // Every printout in the audit log: what and from where (KT.logExport, kt-table-export.js; 2026-12-03).
    try { if (w.KT && w.KT.logExport) { w.KT.logExport(title, 'print', null); } } catch (e) {}
    if (src.html != null) { return printHtml(src.html, title, opts); }
    var vo = Object.assign({}, opts, { mime: src.mime || opts.mime });
    var h = src.blob ? viewBlob(src.blob, vo) : (src.url ? view(String(src.url), vo) : null);
    return h && h.print ? h.print() : Promise.resolve(false);
  }

  /* window.print() IN THE APPS (Reports' 🖨, anything that prints the page itself): the app's print service, with the
     page's own print rules. */
  if (nativePrintUnavailable()) {
    w.print = function () {
      var P = printPlugin();
      if (!P) { needAppUpdate(); return; }
      Promise.resolve(P.print({ name: d.title || 'KiddieTrac' })).catch(printFailed);
    };
  }

  /* A printout in the panel's frame that prints itself (an onload print(), a "Print" button inside the document)
     comes here on a phone and in the apps, instead of printing the frame. */
  var framePrints = {};
  var framePrintSeq = 0;
  function framePrintShim(html, title) {
    if (!nativePrintUnavailable() && !touchPhone()) { return ''; }
    var id = 'p' + (++framePrintSeq);
    framePrints[id] = { html: html, title: title };
    return '<script>window.print=function(){try{parent.KT.__framePrint(' + JSON.stringify(id) + ');}catch(e){}};<\/script>';
  }
  function withShim(html, shim) {
    if (!shim) { return html; }
    var m = /<head[^>]*>/i.exec(html);
    return m ? html.slice(0, m.index + m[0].length) + shim + html.slice(m.index + m[0].length) : html + shim;
  }

  function view(url, opts) {
    if (!url) return null;
    opts = opts || {};
    var title = opts.title || opts.filename || 'Document';
    var label = (opts.label || 'Document').toUpperCase();

    var ov = d.createElement('div');
    // Same scrim + guard flag as the Forms Manager viewer this generalises, so it
    // dims like every other overlay in the portal and the modal guard leaves it be.
    ov.setAttribute('data-no-modal-guard', '1');
    ov.className = 'kt-scrim kt-doc-viewer';
    ov.style.cssText = 'position:fixed;inset:0;z-index:2147481200;display:flex;align-items:center;justify-content:center;padding:calc(18px + var(--kt-safe-top, env(safe-area-inset-top, 0px))) 18px calc(18px + var(--kt-safe-bottom, env(safe-area-inset-bottom, 0px)));box-sizing:border-box;';

    /* A blob: URL carries no file extension, so isImage() cannot tell a photo from a
       PDF and everything fetched through an authorised request landed in the iframe.
       An <img> scales and centres properly where an iframe shows a scrollbox, so the
       caller — who has the Blob and therefore its MIME type — can say. */
    /* A PDF in a WebView needs canvas, not a frame — see the note above. Decided from
       the MIME type the caller passed (it holds the Blob) and the URL as a fallback,
       because a blob: URL has no extension to read. */
    /* IN THE APP, DECIDED BY THE BYTES, NOT THE NAME (2026-10-05).
       Anthony: "viewing signed forms in the forms manager in the mobile apk doesnt show
       anything." The completed form is served through a signed media link
       (/api/v1/media/f?expires=…&p=…) with no ".pdf" on the end and no MIME type passed,
       so this read it as "not a PDF" and framed it — blank in Android's WebView. The same
       was true of every protected document opened through a signed link.

       So in the app, anything that is not plainly an image is fetched and sniffed: "%PDF-"
       (or a pdf Content-Type) is drawn with pdf.js, an image is shown as one, and anything
       else (generated HTML, text) goes in a frame, which the WebView can display. Desktop
       is unchanged — its iframe shows PDFs natively. */
    var mime = String(opts.mime || '');
    var native = nativePrintUnavailable();
    var fname = String(opts.filename || opts.name || title || 'file');
    // A signed link has no extension; the file's name or type says it is a picture.
    var plainImage = !/pdf/i.test(mime) && (isImage(url) || opts.image || /^image\//i.test(mime) || isImage(fname));
    var office = !opts.image && !/pdf|^image\//i.test(mime)
      && (OFFICE_RE.test(String(url)) || OFFICE_RE.test(fname) || OFFICE_MIME_RE.test(mime));
    /* TEXT AND WEB PAGES ARE READ, NOT FRAMED (2026-10-30). A .txt / .html file opened from a signed link showed a
       broken-page icon: the media endpoint answers every file with X-Frame-Options: DENY (no file of ours may be framed
       by another site), and that applies to our own viewer too. So a text or HTML file is fetched and shown through
       srcdoc in a sandboxed frame with no scripts - plain text as a <pre>, HTML as the page itself. */
    var textual = !plainImage && !office && !/pdf|^image\//i.test(mime)
      && (/^text\/(plain|html|csv|markdown)/i.test(mime) || /\.(txt|log|md|csv|html?)$/i.test(fname));
    /* OFFICE VIEW OF A PROTECTED FILE (Payroll P2, 2026-11-27, Anthony: "password only applies when sending the payslip
       to the staff member or downloading it to anyone's computer"). The caller shows an unprotected copy for reading in the
       portal and passes opts.protectedDownload(): the function that saves the PASSWORD-PROTECTED file. Then the copy is
       drawn with pdf.js (the browser's own PDF toolbar would save the unprotected copy), and every Download / Open
       outside button calls that function instead of handing over the copy on screen. Printing stays as it is. */
    var guarded = typeof opts.protectedDownload === 'function';
    var usePdfJs = (canvasPdf() || guarded) && !plainImage && !office && !textual;
    /* DOWNLOAD IN THE PANEL (2026-10-09, Anthony: viewing a file "should be a popup and not a
       new window"). The panel is now where every file opens, so saving it starts here too.
       Not in the app: its WebView has nowhere to save, and the app's own net turns a
       download into this same panel. */
    var dlBtn = native ? '' : guarded ? '<button type="button" class="ktdv-dl ktdv-pdl" data-kt-iconized="1" data-kttip="Saves the password-protected copy" '
      + 'style="background:rgba(255,255,255,.14);color:#fff;border:0;border-radius:9px;padding:7px 12px;font-size:12.5px;font-weight:800;cursor:pointer;white-space:nowrap;">⬇ Download</button>'
      : '<a class="ktdv-dl" href="' + esc(url) + '" download="' + esc(fname) + '" data-kt-no-viewer="1" data-kt-download="1" target="_blank" rel="noopener" data-kt-iconized="1" '
      + 'style="background:rgba(255,255,255,.14);color:#fff;border:0;border-radius:9px;padding:7px 12px;font-size:12.5px;font-weight:800;cursor:pointer;white-space:nowrap;text-decoration:none;">⬇ Download</a>';
    var officeIcon = /xls|ods|csv/i.test(fname + mime) ? '📊' : /ppt|odp/i.test(fname + mime) ? '📽️' : /zip/i.test(fname + mime) ? '🗜️' : '📝';

    var inner = office
      ? '<div style="flex:1;overflow:auto;background:#0B1220;display:flex;align-items:center;justify-content:center;padding:16px;">'
        + '<div style="max-width:420px;width:100%;background:#fff;border-radius:14px;padding:24px;text-align:center;color:#334155;">'
        + '<div style="font-size:44px;line-height:1;margin-bottom:10px;">' + officeIcon + '</div>'
        + '<div style="font-weight:800;color:#0F172A;font-size:15px;overflow-wrap:anywhere;">' + esc(fname) + '</div>'
        + '<div style="font-size:13px;color:#64748B;margin:6px 0 16px;line-height:1.5;">This type of file can\'t be previewed here. '
        + (native ? 'Open it with an app on your device.' : 'Download it to open it in Word, Excel or another app.') + '</div>'
        + '<div style="display:flex;gap:8px;justify-content:center;flex-wrap:wrap;">'
        + (native ? '' : '<a class="ktdv-dl2" href="' + esc(url) + '" download="' + esc(fname) + '" data-kt-no-viewer="1" data-kt-download="1" target="_blank" rel="noopener" data-kt-iconized="1" style="background:#1F6080;color:#fff;border-radius:9px;padding:9px 16px;font-size:13.5px;font-weight:800;text-decoration:none;">⬇ Download</a>')
        + '<button type="button" class="ktdv-ext" data-kt-iconized="1" style="background:#fff;color:#1F6080;border:1px solid #1F6080;border-radius:9px;padding:9px 16px;font-size:13.5px;font-weight:800;cursor:pointer;">' + (native ? 'Open with an app' : 'Open in a new tab') + '</button>'
        + '</div></div></div>'
      : usePdfJs
      ? '<div class="ktdv-pdf" data-kt-scroll="1" style="flex:1;overflow:auto;background:#0B1220;padding:14px 12px;">'
        + '<div style="color:#94A3B8;font-size:13px;text-align:center;padding:18px;">Opening the document…</div>'
        + '</div>'
      : textual
      ? '<iframe class="ktdv-text" sandbox="allow-same-origin allow-modals" title="' + esc(title) + '" style="flex:1;width:100%;border:0;background:#fff;"></iframe>'
      : plainImage
      ? '<div class="ktdv-img" style="flex:1;overflow:auto;background:#0B1220;display:flex;align-items:center;justify-content:center;padding:16px;">'
        + '<img src="' + esc(url) + '" alt="' + esc(title) + '" style="max-width:100%;max-height:100%;object-fit:contain;border-radius:8px;background:#fff;">'
        + '</div>'
      : '<iframe src="' + esc(url) + '" title="' + esc(title) + '" style="flex:1;width:100%;border:0;background:#fff;"></iframe>';

    ov.innerHTML =
      '<div style="background:#F6F9FC;border-radius:16px;width:100%;max-width:960px;height:min(92vh,1100px);max-height:100%;'
      + 'display:flex;flex-direction:column;overflow:hidden;box-shadow:0 30px 80px -20px rgba(8,20,40,.6);">'
      + '<div style="background:' + HEAD_BG + ';color:#fff;padding:13px 16px;display:flex;align-items:center;gap:12px;flex:0 0 auto;">'
      +   '<div style="min-width:0;flex:1;">'
      +     '<div style="font-size:10.5px;font-weight:800;letter-spacing:1.2px;opacity:.75;">' + esc(label) + '</div>'
      +     '<div style="font-size:15.5px;font-weight:800;margin-top:2px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' + esc(title) + '</div>'
      +   '</div>'
      +   dlBtn
      +   '<button class="ktdv-fprint" type="button" data-kt-iconized="1" style="background:rgba(255,255,255,.14);color:#fff;border:0;border-radius:9px;padding:7px 12px;font-size:12.5px;font-weight:800;cursor:pointer;white-space:nowrap;' + (office ? 'display:none;' : '') + '">🖨 Print</button>'
      +   '<button class="ktdv-close" type="button" aria-label="Close" style="background:rgba(255,255,255,.14);color:#fff;border:0;border-radius:9px;width:34px;height:34px;font-size:17px;line-height:1;cursor:pointer;flex:0 0 auto;">✕</button>'
      + '</div>'
      + inner
      + '</div>';

    d.body.appendChild(ov);
    // Settles once the document is on screen, so print() can wait for the pages.
    var ready = Promise.resolve();
    if (ov.querySelector('.ktdv-img')) { zoomPicture(ov.querySelector('.ktdv-img')); }
    if (textual) {
      var tf = ov.querySelector('.ktdv-text');
      var isHtml = /html/i.test(mime) || /\.html?$/i.test(fname);
      tf.srcdoc = '<p style="font:14px system-ui,sans-serif;color:#64748B;padding:18px;">Opening…</p>';
      ready = w.fetch(url, { credentials: 'omit' }).then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); }).then(function (txt) {
        tf.__ktPrintHtml = isHtml ? txt : textDoc(txt, title);
        tf.srcdoc = isHtml ? txt
          : '<!doctype html><meta charset="utf-8"><title>' + esc(title) + '</title><pre style="margin:0;padding:18px 20px;font:13.5px/1.55 ui-monospace,SFMono-Regular,Consolas,monospace;white-space:pre-wrap;overflow-wrap:anywhere;color:#0F172A;">' + esc(txt) + '</pre>';
      }).catch(function () {
        tf.srcdoc = '<p style="font:14px system-ui,sans-serif;color:#B91C1C;padding:18px;">This file could not be opened here. Use Download to open it.</p>';
      });
    }
    function close() {
      if (ov.parentNode) ov.parentNode.removeChild(ov);
      d.removeEventListener('keydown', onKey, true);
      // Lets a caller release what it created — an object URL leaks for the life of the
      // document otherwise, and "revoke after 60 seconds" races a reader who is still
      // looking at it.
      try { if (opts.onClose) opts.onClose(); } catch (e) {}
    }
    function onKey(e) { if (e.key === 'Escape') { e.preventDefault(); close(); } }
    if (usePdfJs) {
      var pdfHost = ov.querySelector('.ktdv-pdf');
      /* A WATCHDOG, because "it renders" is not something this can assume.

         pdf.js draws through a scheduler that depends on the page being live. A web view
         that has throttled the document — backgrounded, or mid-transition — stalls the
         render with the promise still pending and the canvas opaque and empty, and
         nothing is logged. That is indistinguishable, to the reader, from the blank
         iframe this was written to replace.

         So the render races a timer. If it has not produced a page in time the panel says
         so and offers the system viewer, which is the one thing that always works. Never
         a blank rectangle: whatever fails, the reader gets a sentence and a way forward. */
      var settled = false;
      var watchdog = new Promise(function (_res, rej) {
        w.setTimeout(function () {
          if (!settled) { rej(new Error('The document viewer did not finish loading.')); }
        }, RENDER_WATCHDOG_MS);
      });
      ready = Promise.race([
        w.fetch(url)
          .then(function (r) {
            if (!r.ok) { throw new Error('HTTP ' + r.status); }
            var ct = (r.headers && r.headers.get('content-type')) || mime;
            return r.arrayBuffer().then(function (buf) { return { buf: buf, ct: ct }; });
          })
          .then(function (x) {
            var head = String.fromCharCode.apply(null, new Uint8Array(x.buf.slice(0, 5)));
            if (head === '%PDF-' || /pdf/i.test(x.ct)) { return renderPdfInto(pdfHost, x.buf); }
            if (/^image\//i.test(x.ct)) {
              var iu = w.URL.createObjectURL(new Blob([x.buf], { type: x.ct }));
              pdfHost.style.cssText = 'flex:1;overflow:auto;background:#0B1220;display:flex;align-items:center;justify-content:center;padding:16px;';
              pdfHost.innerHTML = '<img src="' + esc(iu) + '" alt="' + esc(title) + '" style="max-width:100%;max-height:100%;object-fit:contain;border-radius:8px;background:#fff;">';
              zoomPicture(pdfHost);
              return;
            }
            // Not a PDF and not an image (generated HTML, text): a frame shows it in the web view.
            pdfHost.style.cssText = 'flex:1;display:flex;background:#fff;';
            pdfHost.innerHTML = '<iframe src="' + esc(url) + '" title="' + esc(title) + '" style="flex:1;width:100%;border:0;background:#fff;"></iframe>';
          })
          .then(function () { settled = true; }),
        watchdog,
      ])
        .catch(function (e) {
          settled = true;
          /* NEVER A BLANK PANEL. Say what happened and offer the one thing that still
             works — handing the file to the system viewer. */
          pdfHost.innerHTML = '';
          var box = d.createElement('div');
          box.style.cssText = 'max-width:420px;margin:40px auto;background:#fff;border-radius:12px;'
            + 'padding:20px;text-align:center;font-size:13.5px;color:#334155;';
          box.innerHTML = '<div style="font-size:30px;margin-bottom:8px;">📄</div>'
            + '<div style="font-weight:800;color:#0F172A;margin-bottom:6px;">'
            + 'This document could not be shown here</div>'
            + '<div style="color:#64748B;margin-bottom:14px;">'
            + esc(ktSaid(e, 'The viewer could not load.'))
            + ' You can still open it outside the app.</div>';
          var b2 = d.createElement('button');
          b2.type = 'button';
          b2.setAttribute('data-kt-iconized', '1');
          b2.textContent = guarded ? '⬇ Download (password-protected)' : 'Open the document';
          b2.style.cssText = 'background:#1F6080;color:#fff;border:0;border-radius:9px;'
            + 'padding:10px 18px;font-size:13.5px;font-weight:800;cursor:pointer;';
          b2.addEventListener('click', function () { if (guarded) { opts.protectedDownload(); } else { openExternally(url); } });
          box.appendChild(b2);
          pdfHost.appendChild(box);
        });
    }

    ov.querySelector('.ktdv-close').addEventListener('click', close);
    var extBtn = ov.querySelector('.ktdv-ext');
    var pdl = ov.querySelector('.ktdv-pdl');
    if (pdl) { pdl.addEventListener('click', function (e) { e.preventDefault(); try { opts.protectedDownload(); } catch (x) {} }); }
    if (guarded) { ov.addEventListener('contextmenu', function (e) { if (e.target && e.target.tagName === 'CANVAS') { e.preventDefault(); } }); }
    if (extBtn) { extBtn.addEventListener('click', function () { openExternally(url); }); }
    /* PRINT, WHERE "OPEN IN NEW TAB" USED TO BE.

       In the APK there was no way to print a record at all: the panel offered a new tab,
       which on a phone is the wrong idea anyway, and window.print() is a no-op in both
       web views — a host app has to drive the platform's print service, which needs a
       native rebuild. So on a native platform the file is handed to the device's real
       browser, where Print works normally. That needs a URL with no session on it, which
       is what the caller's externalPrint supplies (ProtectedMedia::sign). A blob: URL is
       useless to another app, so it is never what gets handed over.

       On desktop the frame is printed directly — printing the FRAME prints the document
       rather than the portal behind it — and an image is wrapped in a one-line document
       so it prints on its own page instead of dragging the dashboard along with it.
       (Anthony, 2026-09-15: "no print button in mobile apk, replace the open in new tab
       with print".) */
    /* 2026-11-06: in the apps the file's bytes go to the app's print plugin (printDoc above); on a phone the drawn
       pages are printed from the top page, never from a hidden frame. */
    var fprintBtn = ov.querySelector('.ktdv-fprint');
    function printNow() {
      if (nativePrintUnavailable()) {
        var was = fprintBtn.textContent;
        fprintBtn.disabled = true;
        fprintBtn.textContent = 'Preparing…';
        return nativePrintFile(url, mime, title, opts).then(function (ok) {
          fprintBtn.textContent = was; fprintBtn.disabled = false;
          return ok;
        });
      }
      if (touchPhone()) {
        var tfr = ov.querySelector('.ktdv-text');
        if (tfr && tfr.__ktPrintHtml) { return printTop(tfr.__ktPrintHtml, title); }
        var pages = [];
        var pim = ov.querySelector('img');
        if (pim) { pages.push(pim.src); }
        Array.prototype.forEach.call(ov.querySelectorAll('.ktdv-pdf canvas'), function (c) {
          try { pages.push(c.toDataURL('image/png')); } catch (e) {}
        });
        if (pages.length) { return printTop(sheetsDoc(pages, title), title); }
        // A framed file (rare on a phone): its frame is all there is.
      }
      printDesktop();
      return Promise.resolve(true);
    }
    fprintBtn.addEventListener('click', function () { printNow(); });

    function printDesktop() {
      var f = ov.querySelector('iframe');
      if (f) {
        try { f.contentWindow.focus(); f.contentWindow.print(); } catch (e) {} noteDialog();
        return;
      }
      // An image, or pages drawn to canvas: print just the document.
      var sheets = [];
      var im = ov.querySelector('img');
      if (im) { sheets.push(im.src); }
      Array.prototype.forEach.call(ov.querySelectorAll('.ktdv-pdf canvas'), function (c) {
        try { sheets.push(c.toDataURL('image/png')); } catch (e) {}
      });
      if (!sheets.length) { return; }
      var pf = d.createElement('iframe');
      pf.setAttribute('aria-hidden', 'true');
      pf.style.cssText = 'position:fixed;left:-10000px;top:0;width:1px;height:1px;border:0;';
      d.body.appendChild(pf);
      var doc = pf.contentDocument;
      doc.open();
      doc.write('<!doctype html><meta charset="utf-8"><title>' + esc(title) + '</title>'
        + '<style>@page{margin:10mm}body{margin:0}img{display:block;width:100%;page-break-after:always}'
        + 'img:last-child{page-break-after:auto}</style>'
        + sheets.map(function (src) { return '<img src="' + src + '">'; }).join(''));
      doc.close();
      var go = function () {
        try { pf.contentWindow.focus(); pf.contentWindow.print(); } catch (e) {} noteDialog();
        w.setTimeout(function () { try { pf.remove(); } catch (e) {} }, 1000);
      };
      // Wait for the images to decode, or the sheet prints blank.
      var imgs = doc.images ? Array.prototype.slice.call(doc.images) : [];
      var left = imgs.length;
      if (!left) { go(); return; }
      imgs.forEach(function (i2) {
        if (i2.complete) { if (--left === 0) { go(); } return; }
        i2.addEventListener('load', function () { if (--left === 0) { go(); } });
        i2.addEventListener('error', function () { if (--left === 0) { go(); } });
      });
    }
    ov.addEventListener('click', function (e) { if (e.target === ov) close(); });
    d.addEventListener('keydown', onKey, true);
    // print(): what the panel's Print does, once the document has finished drawing (a ⋮ "Print" opens and prints).
    return { close: close, el: ov, ready: ready, print: function () { return ready.then(printNow); } };
  }

  /* ── generated HTML, shown in the same panel ─────────────────────────────
     view() takes a URL. Several screens instead BUILD a document — the emergency
     card, the compliance report, an invoice, a help article — and showed it with
     `window.open('', '_blank')` followed by document.write().

     That is the trap this file was written about, arriving by a second route.
     document.write() replaces the whole document, and everything the portal is
     goes with it: the router, so the bottom bar stops navigating; kt-native-ui's
     runtime StatusBar paint and dashboard.html's <meta name="theme-color">, so the
     Android/iOS status bar drops from navy to default; and any way back, because a
     written-into window has no history to go back through and close() is refused
     inside a web view.

     Reported three times over on the emergency card: "I cannot close the card",
     "cannot move to other screens using the bottom bar", "the top bar is no longer
     navy". One cause, and it is not worth diagnosing which of those a given web
     view does — keeping the portal's own document alive makes all three impossible.

     The document goes in an iframe, so its styles cannot leak into the portal and
     the portal's cannot leak into what gets printed.
     ──────────────────────────────────────────────────────────────────────── */
  /* THE PORTAL'S POPUP HEADER (2026-10-28, Anthony: "the popup top bar is not gradient (like how we have the rest of
     the portal - needs to be consistent here)"). The same gradient kt-modal-guard gives every dialog (its HEAD), for
     both document panels - files (view) and printouts/statements (viewHtml). */
  var HEAD_BG = 'linear-gradient(135deg,#1B3A63 0%,#265B7A 50%,#2F8C86 100%)';

  /* A short document does not need a 92%-high panel ("a lot of white space at the popup (bottom area)"). Once the
     frame has laid out, the panel shrinks to the document's height - never taller than before, never below 280px -
     and re-checks once late images (a logo) have loaded. Same-origin (srcdoc), so its height can be read. */
  function fitToContent(panel, frame) {
    if (!panel || !frame) { return; }
    function fit() {
      try {
        var doc = frame.contentDocument; if (!doc || !doc.documentElement) { return; }
        var head = panel.firstElementChild ? panel.firstElementChild.getBoundingClientRect().height : 60;
        // The body's real bottom, not scrollHeight: a frame's document is never "shorter" than the frame itself, so
        // scrollHeight always read as full height and the panel never shrank.
        if (!doc.body) { return; }
        var br = doc.body.getBoundingClientRect(), cs = frame.contentWindow.getComputedStyle(doc.body);
        var h = Math.ceil(br.bottom + (parseFloat(cs.marginBottom) || 0) + (frame.contentWindow.scrollY || 0));
        var max = Math.min(window.innerHeight * 0.92, 1100);
        panel.style.height = Math.max(280, Math.min(max, Math.ceil(head + h + 4))) + 'px';
      } catch (e) { /* cross-origin or gone: keep the default height */ }
    }
    frame.addEventListener('load', function () { fit(); setTimeout(fit, 400); setTimeout(fit, 1500); });
  }

  function viewHtml(html, opts) {
    if (!html) return null;
    opts = opts || {};
    var title = opts.title || 'Document';
    var label = (opts.label || 'Document').toUpperCase();

    /* The embedded document usually carries its own toolbar, built for the standalone
       tab it used to open in. The panel supplies Close and Print, so hide the
       duplicate — its Close would act on the IFRAME, which is worse than useless. */
    var doc = String(html);
    if (opts.hide) {
      doc += '<style>' + String(opts.hide) + '{display:none !important;}</style>';
    }

    var ov = d.createElement('div');
    ov.setAttribute('data-no-modal-guard', '1');
    ov.className = 'kt-scrim kt-doc-viewer';
    ov.style.cssText = 'position:fixed;inset:0;z-index:2147481200;display:flex;align-items:center;justify-content:center;padding:calc(18px + var(--kt-safe-top, env(safe-area-inset-top, 0px))) 18px calc(18px + var(--kt-safe-bottom, env(safe-area-inset-bottom, 0px)));box-sizing:border-box;';

    ov.innerHTML =
      '<div style="background:#F6F9FC;border-radius:16px;width:100%;max-width:960px;height:min(92vh,1100px);max-height:100%;'
      + 'display:flex;flex-direction:column;overflow:hidden;box-shadow:0 30px 80px -20px rgba(8,20,40,.6);">'
      + '<div style="background:' + HEAD_BG + ';color:#fff;padding:13px 16px;display:flex;align-items:center;gap:12px;flex:0 0 auto;">'
      +   '<div style="min-width:0;flex:1;">'
      +     '<div style="font-size:10.5px;font-weight:800;letter-spacing:1.2px;opacity:.75;">' + esc(label) + '</div>'
      +     '<div style="font-size:15.5px;font-weight:800;margin-top:2px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' + esc(title) + '</div>'
      +   '</div>'
      // No "Open in new tab": there is no URL to open, and a new tab is the thing
      // being moved away from.
      +   '<button class="ktdv-print" type="button" data-kt-iconized="1" style="background:rgba(255,255,255,.14);color:#fff;border:0;border-radius:9px;padding:7px 12px;font-size:12.5px;font-weight:800;cursor:pointer;white-space:nowrap;">'
      +     (nativePrintUnavailable() && opts.externalPrint && !printPlugin() ? '🖨 Print in browser' : '🖨 Print') + '</button>'
      +   '<button class="ktdv-close" type="button" aria-label="Close" style="background:rgba(255,255,255,.14);color:#fff;border:0;border-radius:9px;width:34px;height:34px;font-size:17px;line-height:1;cursor:pointer;flex:0 0 auto;">✕</button>'
      + '</div>'
      + '<iframe class="ktdv-frame" title="' + esc(title) + '" style="flex:1;width:100%;border:0;background:#fff;"></iframe>'
      + '</div>';

    d.body.appendChild(ov);
    try { fitToContent(ov.querySelector('.ktdv-frame').parentNode, ov.querySelector('.ktdv-frame')); } catch (e) {}

    /* srcdoc rather than document.write into the frame: one assignment, no open/close
       dance, and the frame keeps its own origin-less sandbox for styling purposes. */
    var frame = ov.querySelector('.ktdv-frame');
    frame.__ktPrintHtml = doc;
    var shown = withShim(doc, framePrintShim(doc, title));
    try { frame.srcdoc = shown; } catch (e) {
      try {
        var fd = frame.contentWindow.document;
        fd.open(); fd.write(shown); fd.close();
      } catch (e2) {}
    }

    function close() {
      if (ov.parentNode) ov.parentNode.removeChild(ov);
      d.removeEventListener('keydown', onKey, true);
    }
    function onKey(e) { if (e.key === 'Escape') { e.preventDefault(); close(); } }

    ov.querySelector('.ktdv-close').addEventListener('click', close);
    /* IN THE APP, window.print() DOES NOTHING, and on a phone a frame's print() is ignored or prints the page behind
       it. Both go through printHtml (the app's print plugin / the top page); an app built before the plugin uses the
       caller's session-less link (`externalPrint`) in the device's browser. The desktop prints the frame. */
    function printNow() {
      if (nativePrintUnavailable() || touchPhone()) {
        return printHtml(frame.__ktPrintHtml || doc, title, opts);
      }
      // Printing the FRAME prints the document, not the portal behind it.
      try { frame.contentWindow.focus(); frame.contentWindow.print(); } catch (e) {}
      return Promise.resolve(true);
    }
    ov.querySelector('.ktdv-print').addEventListener('click', function (ev) {
      var btn = ev.currentTarget;
      var was = btn.textContent;
      btn.disabled = true;
      Promise.resolve(printNow()).then(function () { btn.disabled = false; btn.textContent = was; });
    });
    ov.addEventListener('click', function (e) { if (e.target === ov) close(); });
    d.addEventListener('keydown', onKey, true);

    return { close: close, el: ov, frame: frame, print: printNow };
  }

  /* A stand-in for `window.open('', '_blank')`.

     Ten screens build a document and write it into a blank window. Rewriting each of
     those long HTML concatenations to hand viewHtml a string would be a big diff over
     code that is fiddly and rarely touched — and every one of them would be a chance to
     drop a closing tag.

     So this answers the same small API those call sites actually use — document.open,
     document.write, document.close, document.body.innerHTML, print(), close() — and
     renders into the portal's own panel instead of a window. A call site changes one
     line and nothing else.

     Writes are buffered and flushed on a microtask, so the pattern of writing a
     "Loading…" placeholder and replacing it a moment later still shows both. */
  function docWindow(opts) {
    opts = opts || {};
    var buf = '';
    var handle = null;
    var queued = false;

    function paint() {
      queued = false;
      var html = buf || '<p style="font-family:sans-serif;padding:20px;color:#64748B;">Loading…</p>';
      if (handle && handle.frame) {
        try {
          var full = html + (opts.hide ? '<style>' + opts.hide + '{display:none !important;}</style>' : '');
          handle.frame.__ktPrintHtml = full;
          handle.frame.srcdoc = withShim(full, framePrintShim(full, opts.title));
          return;
        }
        catch (e) { /* fall through and rebuild */ }
      }
      handle = viewHtml(html, opts);
    }

    function schedule() {
      if (queued) return;
      queued = true;
      // A microtask, so a run of .write() calls paints once.
      Promise.resolve().then(paint);
    }

    var bodyShim = {
      get innerHTML() { return buf; },
      set innerHTML(v) { buf = String(v == null ? '' : v); schedule(); },
    };

    return {
      document: {
        open: function () { buf = ''; },
        write: function (x) { buf += (x == null ? '' : String(x)); schedule(); },
        writeln: function (x) { buf += (x == null ? '' : String(x)) + '\n'; schedule(); },
        close: function () { schedule(); },
        get body() { return bodyShim; },
      },
      focus: function () { try { handle && handle.frame && handle.frame.contentWindow.focus(); } catch (e) {} },
      print: function () {
        // Printed straight after a write: paint now rather than on the microtask.
        if (queued || !handle) { paint(); }
        if (handle && handle.print) { handle.print(); }
      },
      close: function () { try { handle && handle.close(); } catch (e) {} },
      get closed() { return !handle || !handle.el || !handle.el.parentNode; },
    };
  }

  // ── the delegate: ordinary document links, without touching each screen ──
  function docUrlFrom(a) {
    var href = a.getAttribute('data-kt-doc-url') || a.getAttribute('href') || '';
    if (!href || href.charAt(0) === '#' || /^(mailto|tel|javascript):/i.test(href)) return null;
    if (/^blob:/i.test(href)) return href;                       // authed fetch → blob
    var abs;
    try { abs = new URL(href, w.location.href); } catch (e) { return null; }
    // Only OUR files. A link out to another site is that site's business.
    if (abs.origin !== w.location.origin && !/kiddietrac\.com$/i.test(abs.hostname)) return null;
    if (VIEWABLE_RE.test(abs.pathname) || OFFICE_RE.test(abs.pathname) || /\/storage\//i.test(abs.pathname)
        || /\/api\/v1\/media\//i.test(abs.pathname)) return abs.href;
    return null;
  }

  d.addEventListener('click', function (e) {
    var t = e.target, a = null, hops = 0;
    while (t && t.nodeType === 1 && hops < 4) {
      if (t.tagName === 'A' || (t.getAttribute && t.getAttribute('data-kt-doc-url'))) { a = t; break; }
      t = t.parentElement; hops++;
    }
    if (!a) return;
    /* PHOTO SETS ARE NOT DOCUMENTS (2026-10-10, Anthony: "viewing photos in daily overview
       apparently doesnt allow to move to next and previous pictures like it once did").
       18c1fa7f taught this delegate to claim /api/v1/media/ links, and it runs in the
       capture phase on document and stops propagation — so the Daily Overview grid's own
       handler (one gallery over the whole day, with ‹ › and swipe) never saw the tap, and
       each photo opened alone in the document panel. A click another handler already took
       (e.defaultPrevented: kt-media-viewer's chat-photo delegate runs first), or a link that
       is part of a photo set, is left to the gallery (KT.mediaViewer). */
    if (e.defaultPrevented) return;
    if (a.closest && a.closest('[data-kt-gallery],[data-pd-media],[data-kt-media-group],[data-kt-media-src],[data-pf-media],[data-kt-thread-photo]')) return;
    if (a.querySelector && a.querySelector('[data-kt-gallery],[data-kt-media-group],[data-kt-media-src],[data-pf-media],[data-kt-thread-photo]')) return;
    // Downloading is not viewing — leave every save/download path exactly as it was.
    if (a.hasAttribute('download') || a.hasAttribute('data-kt-download') || a.hasAttribute('data-kt-no-viewer')) return;
    if (a.closest && a.closest('.kt-doc-viewer')) return;        // the panel's own controls
    var url = docUrlFrom(a);
    if (!url) return;
    e.preventDefault();
    e.stopPropagation();
    view(url, {
      title: a.getAttribute('data-kt-doc-title') || (a.textContent || '').trim().slice(0, 90) || 'Document',
      label: a.getAttribute('data-kt-doc-label') || 'Document'
    });
  }, true);

  w.KT = w.KT || {};
  /* ── a file you had to FETCH ──────────────────────────────────────────────
     A child's health record, a payslip, an incident report: not a public URL but an
     authorised request, so the screen ends up holding a Blob. Every one of them then
     did the same thing — createObjectURL, window.open — which is exactly what this
     file exists to stop. In the APK that opens an EXTERNAL browser, loses the session
     and strands the reader outside the app with no way back but the task switcher.

     So the Blob goes in the same panel as everything else, the MIME type decides
     whether it renders as an image, and the object URL is released when the panel
     closes rather than on a timer that races the reader. (Anthony, 2026-09-15) */
  function viewBlob(blob, opts) {
    if (!blob) { return null; }
    opts = opts || {};
    var url;
    try { url = w.URL.createObjectURL(blob); } catch (e) { return null; }
    var caller = opts.onClose;
    return view(url, Object.assign({}, opts, {
      mime: opts.mime || blob.type || '',
      // The blob cannot be printed by another app; the caller's session-less URL can.
      externalPrint: opts.externalPrint,
      image: opts.image != null ? opts.image : /^image\//i.test(blob.type || ''),
      onClose: function () {
        try { w.URL.revokeObjectURL(url); } catch (e) {}
        try { if (caller) caller(); } catch (e) {}
      },
    }));
  }

  /* ── embedding a document INSIDE another dialog ───────────────────────────
     The counter-sign review shows the parent's form inside its own two-step dialog,
     so it cannot hand off to view(). It framed the PDF, which Android's WebView draws
     as a blank white panel. This fills a host element the same way view() fills its
     panel: a frame on desktop, pdf.js in the app. `src` is a URL or the PDF's bytes. */
  function renderDocumentInto(host, src, opts) {
    opts = opts || {};
    if (!host) return Promise.resolve();
    var title = opts.title || 'Document';
    function frame(u) {
      host.innerHTML = '<iframe src="' + esc(u) + '" title="' + esc(title) + '" style="flex:1;width:100%;height:100%;border:0;background:#fff;"></iframe>';
    }
    if (typeof src === 'string' && !canvasPdf()) { frame(src); return Promise.resolve(); }
    host.innerHTML = '<div style="color:#94A3B8;font-size:13px;text-align:center;padding:18px;">Opening the document…</div>';
    var got = (typeof src === 'string')
      ? w.fetch(src).then(function (r) {
          if (!r.ok) { throw new Error('HTTP ' + r.status); }
          var ct = (r.headers && r.headers.get('content-type')) || '';
          return r.arrayBuffer().then(function (buf) { return { buf: buf, ct: ct }; });
        })
      : Promise.resolve({ buf: src, ct: 'application/pdf' });
    return got.then(function (x) {
      var head = String.fromCharCode.apply(null, new Uint8Array(x.buf.slice(0, 5)));
      if (head === '%PDF-' || /pdf/i.test(x.ct)) { return renderPdfInto(host, x.buf); }
      if (/^image\//i.test(x.ct)) {
        var iu = w.URL.createObjectURL(new Blob([x.buf], { type: x.ct }));
        host.innerHTML = '<img src="' + esc(iu) + '" alt="' + esc(title) + '" style="display:block;margin:0 auto;max-width:100%;border-radius:8px;background:#fff;">';
        zoomPicture(host);
        return;
      }
      if (typeof src === 'string') { frame(src); }
    }).catch(function (e) {
      host.innerHTML = '<div style="max-width:420px;margin:40px auto;background:#fff;border-radius:12px;padding:20px;text-align:center;font-size:13.5px;color:#334155;">'
        + '<div style="font-weight:800;color:#0F172A;margin-bottom:6px;">This document could not be shown here</div>'
        + '<div style="color:#64748B;">' + esc(ktSaid(e, 'The viewer could not load.')) + '</div></div>';
    });
  }

  /* ── THE APP'S SAFETY NET for every screen that still opens files the browser way ──
     Anthony, 2026-10-05: "viewing signed forms in the forms manager in the mobile apk
     doesnt show anything - check this with all forms viewable in the mobile apk."

     Sixty-odd call sites across twenty-five screens still do one of three things, and in
     the APK's WebView each of them silently does nothing:
       1. window.open(url)                       → a stub window; nothing opens.
       2. var win = window.open(''); … win.location = url / win.document.write(html)
                                                  → the same stub, written to and discarded.
       3. a.href = URL.createObjectURL(blob); a.download = name; a.click()
                                                  → WebView has no download manager; nothing.
     Rewriting each one is sixty chances to miss one, and the next screen written would
     bring the pattern back. So in the app only, these three entry points are answered
     here: our own documents open in the viewer panel (pdf.js for PDFs), a page on another
     site goes to the in-app browser tab, and a downloaded Blob is shown rather than lost.
     The browser build is untouched — every patch checks nativePrintUnavailable() first. */
  (function installNativeNet() {
    var blobs = {};
    var origCreate = w.URL && w.URL.createObjectURL;
    var origRevoke = w.URL && w.URL.revokeObjectURL;
    if (origCreate && origRevoke) {
      // Remember the Blob behind each object URL, because callers revoke the URL right
      // after a.click() — before anything here could fetch it back.
      w.URL.createObjectURL = function (o) {
        var u = origCreate.apply(w.URL, arguments);
        try { if (nativePrintUnavailable() && o instanceof Blob) { blobs[u] = o; } } catch (e) {}
        return u;
      };
      w.URL.revokeObjectURL = function (u) {
        if (blobs[u]) { w.setTimeout(function () { delete blobs[u]; }, 120000); }
        return origRevoke.apply(w.URL, arguments);
      };
    }

    var VIEWABLE_TYPE = /^(application\/pdf|image\/|text\/)/i;

    function ours(u) {
      try {
        var abs = new URL(u, w.location.href);
        return abs.origin === w.location.origin || /(^|\.)kiddietrac\.com$/i.test(abs.hostname);
      } catch (e) { return false; }
    }

    function showBlob(blob, name) {
      var type = blob.type || '';
      if (!type || VIEWABLE_TYPE.test(type) || /\.(pdf|png|jpe?g|gif|webp|txt|csv|html?)$/i.test(name || '')) {
        return viewBlob(blob, { title: name || 'Document', filename: name });
      }
      // A spreadsheet or archive: the WebView cannot show it and has nowhere to save it.
      // Say so, rather than the button appearing to do nothing.
      if (w.KT && w.KT.toast) {
        w.KT.toast('📄', 'Open on a computer', (name || 'This file') + ' can only be downloaded from the KiddieTrac website, not inside the app.', '#B45309');
      }
      return null;
    }

    function openNative(url, name) {
      url = String(url || '');
      if (!url || url === 'about:blank') return;
      if (/^blob:/i.test(url)) { return blobs[url] ? showBlob(blobs[url], name) : view(url, { title: name || 'Document' }); }
      if (/^data:/i.test(url)) { return view(url, { title: name || 'Document', mime: (url.match(/^data:([^;,]+)/i) || [])[1] }); }
      // mailto:/tel:/sms: — the WebView hands these to the phone when navigated to.
      if (/^(mailto|tel|sms|geo|intent):/i.test(url)) { w.location.href = url; return; }
      if (ours(url)) {
        var abs = new URL(url, w.location.href);
        // One of the portal's own pages ("open in new tab"): just go there.
        if (abs.origin === w.location.origin && /(\.html?$|^\/$)/i.test(abs.pathname)) { w.location.href = abs.href; return; }
        return view(abs.href, { title: name || 'Document' });
      }
      openExternally(url);
    }

    // A window handle answering what the call sites use: location (set, .href, .assign,
    // .replace), document.write & co. (through docWindow), focus, print, close.
    function pseudoWindow() {
      var dw = docWindow({});
      function go(u) { try { dw.close(); } catch (e) {} openNative(u); }
      var loc = {};
      Object.defineProperty(loc, 'href', { get: function () { return 'about:blank'; }, set: go });
      loc.assign = go; loc.replace = go;
      loc.toString = function () { return 'about:blank'; };
      Object.defineProperty(dw, 'location', { get: function () { return loc; }, set: go });
      dw.opener = null;
      return dw;
    }

    var origOpen = w.open;
    w.open = function (url) {
      if (!nativePrintUnavailable()) { return origOpen.apply(w, arguments); }
      var u = url == null ? '' : String(url);
      if (u && u !== 'about:blank') { openNative(u); }
      return pseudoWindow();
    };

    function handleAnchor(a) {
      var href = a.href || a.getAttribute('href') || '';
      if (!href) return false;
      var name = a.getAttribute('download') || '';
      if (/^(blob|data):/i.test(href) || ours(href)) { openNative(href, name); return true; }
      return false;
    }

    // Programmatic downloads: a.download = …; a.click().
    var AP = w.HTMLAnchorElement && w.HTMLAnchorElement.prototype;
    if (AP && AP.click) {
      var origClick = AP.click;
      AP.click = function () {
        if (nativePrintUnavailable() && this.hasAttribute('download') && handleAnchor(this)) return;
        return origClick.apply(this, arguments);
      };
    }
    // …and real taps on a download link, which the viewer delegate above leaves alone.
    d.addEventListener('click', function (e) {
      if (!nativePrintUnavailable() || e.defaultPrevented) return;
      var a = e.target && e.target.closest ? e.target.closest('a[download]') : null;
      if (!a || (a.closest && a.closest('.kt-doc-viewer'))) return;
      if (handleAnchor(a)) { e.preventDefault(); e.stopPropagation(); }
    }, true);
  }());

  /* ONE WAY TO VIEW A FILE (2026-10-09).
     KT.openFile(src, { title, label, filename, mime })
       src: a URL, a Blob, a Promise of either, or a function returning one.
     Always the in-portal panel — never a new window — with Download in its header and a
     card for files that cannot be drawn (Word, Excel…). Errors become a toast.
     KT.fetchFileBlob(url) fetches a protected file with the session's token and agency. */
  function fetchFileBlob(url) {
    var h = { Accept: '*/*' };
    try {
      var t = (w.KT && w.KT.Auth && w.KT.Auth.token && w.KT.Auth.token()) || w.sessionStorage.getItem('kt_token') || w.localStorage.getItem('kt_token');
      if (t) h.Authorization = 'Bearer ' + t;
      var ag = w.sessionStorage.getItem('kt_active_agency_id'); if (ag) h['X-Active-Agency-Id'] = ag;
    } catch (e) {}
    return w.fetch(url, { headers: h }).then(function (r) {
      if (!r.ok) { throw new Error(r.status === 403 ? 'You do not have access to this file.' : r.status === 404 ? 'That file is no longer available.' : 'HTTP ' + r.status); }
      return r.blob();
    });
  }
  function openFile(src, opts) {
    opts = opts || {};
    function fail(e) {
      if (w.KT && w.KT.toast) { w.KT.toast('⚠️', 'Could not open the file', ktSaid(e, 'Please try again.'), '#DC2626'); }
      return null;
    }
    try {
      if (!src) { return fail(new Error('There is no file to open.')); }
      if (typeof src === 'function') { return Promise.resolve().then(src).then(function (r) { return openFile(r, opts); }, fail); }
      if (typeof src.then === 'function') { return src.then(function (r) { return openFile(r, opts); }, fail); }
      if (typeof Blob !== 'undefined' && src instanceof Blob) { return viewBlob(src, opts); }
      return view(String(src), opts);
    } catch (e) { return fail(e); }
  }
  w.KT.openFile = openFile;
  w.KT.fetchFileBlob = fetchFileBlob;

  w.KT.viewDocument = view;
  w.KT.renderDocumentInto = renderDocumentInto;
  w.KT.isNativeApp = nativePrintUnavailable;
  w.KT.viewBlob = viewBlob;
  w.KT.viewHtml = viewHtml;
  w.KT.docWindow = docWindow;
  w.KT.printDoc = printDoc;
  w.KT.__framePrint = function (id) {
    var p = framePrints[id];
    if (p) { printHtml(p.html, p.title); }
  };
  w.KT.openDocumentExternally = openExternally;
  w.KT.openExternal = openExternally;
  w.KT.frameLinks = frameLinks;
})(window);
