/* ═══════════════════════════════════════════════════════════════════
   KiddieTrac — Parent QR check-in scanner (2026-07-10).
   A full-screen camera view that reads the centre's daily check-in QR
   ("KTCHK.<centre>.<ymd>.<sig>") and toggles the parent's enrolled
   children in / out via POST /parent/checkin/scan.

   • Decoding, in order: the native @capacitor/barcode-scanner plugin, then
     BarcodeDetector, then manual code entry. BarcodeDetector is a Chromium API
     and does NOT exist in WKWebView, so on iOS the native plugin is the only
     thing that scans — without it an iPhone silently falls through to typing
     the code by hand. The plugin is absent from Android APKs built before
     2026-07-17, which is why BarcodeDetector stays as the fallback.
   • No CDN; nothing leaves the device until a valid KiddieTrac code is submitted.
   • Camera stream is always stopped on leave (back, success, or navigating
     away) so the light/indicator never stays on.
   • Registered as the `scan` screen for guardians; `checkin` also routes
     here so the Home “Check-in” tile opens the scanner.
   ═══════════════════════════════════════════════════════════════════ */
(function (window) {
  'use strict';
  var KT = window.KT;
  if (!KT || !KT.Shell || !KT.Shell.registerScreen) return;
  var Shell = KT.Shell;

  var TEAL = '#0E7C90', NAVY = '#0D1B2A';
  var stream = null, rafId = null, detector = null, busy = false;

  /* Has a scan already finished during THIS visit to the screen?
     render() used to call startCamera() unconditionally, so anything that re-rendered
     the screen re-opened the camera. Returning from the native scanner fires resize /
     visibilitychange on Android, the shell re-renders the current hash, and the camera
     comes straight back — the reported "it keeps switching back to the camera and never
     returns to the app". A completed scan must not be restarted by a repaint.
     (Anthony, 2026-08-26) */
  var scanDone = false;
  var lastResult = null;
  /* "Who are you here for?" that is still waiting for an answer (2026-10-02).
     scanDone is set the moment a code is submitted, BEFORE the server says it needs a
     choice of children — so a repaint of #scan while the parent was choosing replaced
     the choice with "All done", and nobody had been checked in. Found while recording
     the parent check-in tutorial (two children, typed code). A repaint now puts the
     same question back, with the same children ticked. */
  var pendingSelect = null;

  function stopCamera() {
    if (rafId) { cancelAnimationFrame(rafId); rafId = null; }
    if (stream) { try { stream.getTracks().forEach(function (t) { t.stop(); }); } catch (e) {} stream = null; }
  }

  // Whenever we leave #scan, kill the camera.
  window.addEventListener('hashchange', function () {
    var h = (location.hash || '').replace('#', '').split('?')[0];
    if (h !== 'scan') {
      stopCamera();
      // Leaving the screen is the only thing that arms it again.
      scanDone = false; lastResult = null; busy = false; pendingSelect = null;
    }
  });

  function el(tag, style, text) {
    var e = document.createElement(tag);
    if (style) e.style.cssText = style;
    if (text != null) e.textContent = text;
    return e;
  }

  function post(code, childIds) {
    var payload = { code: code };
    if (childIds && childIds.length) payload.child_ids = childIds;
    if (KT.Api && KT.Api.post) return KT.Api.post('/parent/checkin/scan', payload);
    var t = sessionStorage.getItem('kt_token') || localStorage.getItem('kt_token');
    var base = (window.KT_CONFIG && window.KT_CONFIG.apiBase) || 'https://api.kiddietrac.com/api/v1';
    var h = { 'Content-Type': 'application/json', 'Accept': 'application/json', 'Authorization': 'Bearer ' + t };
    try { var aid = sessionStorage.getItem('kt_active_agency_id'); if (aid) h['X-Active-Agency-Id'] = aid; } catch (e) {}
    return fetch(base + '/parent/checkin/scan', { method: 'POST', headers: h, body: JSON.stringify(payload) })
      .then(function (r) { return r.json().then(function (j) { if (!r.ok) throw new Error(j.message || 'Check-in failed'); return j; }); });
  }

  function render(main) {
    stopCamera();
    /* A re-render after a completed scan shows the RESULT again, never the camera. */
    if (scanDone) {
      main.innerHTML = '';
      if (pendingSelect) { showSelect(pendingSelect.code, pendingSelect.children, pendingSelect.chosen); return; }
      showDone(main);
      return;
    }
    busy = false;
    main.innerHTML = '';

    var ov = el('div', 'position:fixed;inset:0;z-index:9700;background:' + NAVY + ';display:flex;flex-direction:column;overflow:hidden;');

    // Header
    var head = el('div', 'position:relative;z-index:3;display:flex;align-items:center;gap:10px;padding:calc(var(--kt-safe-top, env(safe-area-inset-top,0px)) + 12px) 14px 12px;color:#fff;');
    var close = el('button', 'background:rgba(255,255,255,.16);color:#fff;border:none;width:38px;height:38px;border-radius:50%;font-size:22px;line-height:1;cursor:pointer;flex-shrink:0;', '‹');
    close.setAttribute('aria-label', 'Back');
    close.addEventListener('click', function () { stopCamera(); (window.ktBack ? window.ktBack() : (location.hash = '#home')); });   // back to where you came from (2026-12-02)
    head.appendChild(close);
    head.appendChild(el('div', 'font-weight:800;font-size:16px;', 'One-Tap check-in / out'));
    ov.appendChild(head);

    // Camera area
    var camWrap = el('div', 'position:absolute;inset:0;z-index:1;background:#000;');
    var video = document.createElement('video');
    video.setAttribute('playsinline', ''); video.muted = true; video.autoplay = true;
    video.style.cssText = 'width:100%;height:100%;object-fit:cover;';
    camWrap.appendChild(video);
    ov.appendChild(camWrap);

    // Dim + scan frame overlay
    var frameWrap = el('div', 'position:absolute;inset:0;z-index:2;display:flex;align-items:center;justify-content:center;pointer-events:none;');
    var frame = el('div', 'width:min(68vw,260px);aspect-ratio:1;border-radius:26px;box-shadow:0 0 0 100vmax rgba(13,27,42,.55);position:relative;');
    // corner accents
    ['top:-2px;left:-2px;border-top;border-left;border-radius:26px 0 0 0',
     'top:-2px;right:-2px;border-top;border-right;border-radius:0 26px 0 0',
     'bottom:-2px;left:-2px;border-bottom;border-left;border-radius:0 0 0 26px',
     'bottom:-2px;right:-2px;border-bottom;border-right;border-radius:0 0 26px 0'].forEach(function (spec) {
      var parts = spec.split(';');
      var c = el('div', 'position:absolute;width:34px;height:34px;' + parts[0] + ';' + parts[1] + ';' +
        parts[2] + ':4px solid ' + TEAL + ';' + parts[3] + ':4px solid ' + TEAL + ';' + parts[4] + ';');
      frame.appendChild(c);
    });
    frameWrap.appendChild(frame);
    ov.appendChild(frameWrap);

    // Status / footer
    var foot = el('div', 'position:absolute;left:0;right:0;bottom:0;z-index:3;padding:20px 20px calc(var(--kt-safe-bottom, env(safe-area-inset-bottom,0px)) + 24px);text-align:center;color:#fff;');
    var status = el('div', 'font-size:15px;font-weight:600;line-height:1.5;text-shadow:0 1px 6px rgba(0,0,0,.6);min-height:44px;', 'Point your camera at the centre’s One-Tap QR code.');
    foot.appendChild(status);
    ov.appendChild(foot);

    main.appendChild(ov);

    startCamera(video, status, foot);
  }

  // The native scanner, when we're running inside the app and the plugin is in the
  // build. Returns null in a browser, and in any Android APK built before the plugin
  // was added — both of which fall through to the BarcodeDetector path below.
  function nativeScanner() {
    try {
      var C = window.Capacitor;
      if (!C || typeof C.isNativePlatform !== 'function' || !C.isNativePlatform()) return null;
      var p = C.Plugins && C.Plugins.CapacitorBarcodeScanner;
      return (p && typeof p.scanBarcode === 'function') ? p : null;
    } catch (e) { return null; }
  }

  /* KT.scanQR({prompt, accept}) -> Promise<string|null> (2026-11-24, temporary pickup passes at staff sign-out).
     The SAME decoding order as the One-Tap scanner above: the native @capacitor/barcode-scanner plugin (the only
     thing that scans in the iOS app's WKWebView), then BarcodeDetector over getUserMedia (Android app + Chrome).
     Resolves the first value `accept` likes, null if the person cancels; rejects with a friendly message when there
     is no camera, permission is refused, or the device can't scan (callers keep typing as the fallback). */
  KT.scanQR = function (opts) {
    opts = opts || {};
    var accept = opts.accept || function () { return true; };
    var prompt = opts.prompt || 'Point the camera at the QR code.';
    var np = nativeScanner();
    if (np) {
      return np.scanBarcode({ hint: 0, cameraDirection: 1, scanInstructions: prompt }).then(function (res) {
        var v = (res && res.ScanResult) || '';
        if (!v) return null;
        if (!accept(v)) throw new Error('That QR code isn’t the right kind. Type the code instead.');
        return v;
      }, function (err) {
        if (/cancel/i.test(String((err && (err.message || err.errorMessage)) || ''))) return null;
        throw new Error('Could not open the camera. Check camera access for this app in your phone settings, or type the code.');
      });
    }
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) return Promise.reject(new Error('No camera on this device. Type the code instead.'));
    if (!('BarcodeDetector' in window)) return Promise.reject(new Error('This device can’t scan QR codes here. Type the code instead.'));
    var det;
    try { det = new window.BarcodeDetector({ formats: ['qr_code'] }); } catch (e) { return Promise.reject(new Error('This device can’t scan QR codes here. Type the code instead.')); }
    return new Promise(function (resolve, reject) {
      var s = null, done = false, raf = null;
      var ov = el('div', 'position:fixed;inset:0;z-index:2147483600;background:#000;display:flex;flex-direction:column;align-items:center;justify-content:center;');
      var video = el('video', 'width:100%;max-width:520px;max-height:70vh;object-fit:cover;');
      video.setAttribute('playsinline', ''); video.muted = true;
      var msg = el('div', 'color:#fff;font-size:15px;font-weight:700;text-align:center;padding:14px 20px;', prompt);
      var cancel = el('button', 'margin-top:6px;height:40px;padding:0 22px;border-radius:12px;border:1.5px solid rgba(255,255,255,.6);background:transparent;color:#fff;font-size:15px;font-weight:800;cursor:pointer;', 'Cancel');
      ov.appendChild(video); ov.appendChild(msg); ov.appendChild(cancel);
      document.body.appendChild(ov);
      var finish = function (v, err) {
        if (done) return; done = true;
        if (raf) cancelAnimationFrame(raf);
        try { if (s) s.getTracks().forEach(function (t) { t.stop(); }); } catch (e) {}
        if (ov.parentNode) ov.parentNode.removeChild(ov);
        if (err) reject(err); else resolve(v);
      };
      cancel.addEventListener('click', function () { finish(null); });
      navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: false }).then(function (st) {
        s = st; video.srcObject = st;
        if (done) { finish(null); return; }
        video.play().catch(function () {});
        var tick = function () {
          if (done) return;
          det.detect(video).then(function (codes) {
            var hit = (codes || []).map(function (c) { return c.rawValue || ''; }).filter(Boolean)[0];
            if (hit && accept(hit)) { if (navigator.vibrate) { try { navigator.vibrate(40); } catch (e) {} } finish(hit); return; }
            if (hit) msg.textContent = 'That QR code isn’t the right kind. ' + prompt;
            raf = requestAnimationFrame(tick);
          }).catch(function () { raf = requestAnimationFrame(tick); });
        };
        tick();
      }, function (err) {
        finish(null, new Error(err && err.name === 'NotAllowedError'
          ? 'Camera access was refused. Allow the camera for KiddieTrac in your settings, or type the code.'
          : 'Could not open the camera. Type the code instead.'));
      });
    });
  };

  // hint 0 = QR_CODE, cameraDirection 1 = BACK. Raw numbers because the portal is
  // served remotely and can't import the plugin's TS enums.
  function nativeScan(plugin, video, status, foot) {
    // The plugin presents its own full-screen native camera; our <video> and scan
    // frame are never visible behind it, so don't leave a black rectangle there.
    try { video.style.display = 'none'; } catch (e) {}
    status.textContent = 'Opening camera…';
    plugin.scanBarcode({
      hint: 0,
      cameraDirection: 1,
      scanInstructions: 'Point your camera at the centre’s One-Tap QR code.'
    }).then(function (res) {
      var v = (res && res.ScanResult) || '';
      if (/^KTCHK\./.test(v)) { submit(v, status, foot); return; }
      if (!v) { (window.ktBack ? window.ktBack() : (location.hash = '#home')); return; }  // dismissed without scanning: back to where you came from
      fail(status, 'That isn’t a KiddieTrac check-in code.', foot);
      retryBtn(foot);
      manualFallback(status, foot, 'Or enter the code shown under the centre’s One-Tap QR:');
    }).catch(function (err) {
      // Cancelling rejects rather than resolving empty on some platforms.
      if (/cancel/i.test(String((err && (err.message || err.errorMessage)) || ''))) {
        (window.ktBack ? window.ktBack() : (location.hash = '#home')); return;
      }
      fail(status, 'Could not start the camera.', foot);
      retryBtn(foot);
      manualFallback(status, foot, 'Or enter the code shown under the centre’s One-Tap QR:');
    });
  }

  function startCamera(video, status, foot) {
    var np = nativeScanner();
    if (np) return nativeScan(np, video, status, foot);

    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      return fail(status, 'Camera not available on this device.', foot);
    }
    if ('BarcodeDetector' in window) {
      try { detector = new window.BarcodeDetector({ formats: ['qr_code'] }); } catch (e) { detector = null; }
    } else { detector = null; }

    navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: false })
      .then(function (s) {
        stream = s; video.srcObject = s;
        return video.play().catch(function () {});
      })
      .then(function () {
        if (!detector) { manualFallback(status, foot, 'This device can’t auto-scan. Enter the code shown under the centre’s One-Tap QR:'); return; }
        loop(video, status, foot);
      })
      .catch(function (err) {
        var msg = (err && err.name === 'NotAllowedError')
          ? 'Camera permission was denied. Enable camera access for KiddieTrac in your phone settings.'
          : 'Could not start the camera.';
        fail(status, msg, foot);
        manualFallback(status, foot, 'Or enter the code shown under the centre’s One-Tap QR:');
      });
  }

  function loop(video, status, foot) {
    if (!stream || busy) return;
    detector.detect(video).then(function (codes) {
      if (busy) return;
      var hit = (codes || []).map(function (c) { return c.rawValue || ''; }).find(function (v) { return /^KTCHK\./.test(v); });
      if (hit) { submit(hit, status, foot); return; }
      rafId = requestAnimationFrame(function () { loop(video, status, foot); });
    }).catch(function () {
      rafId = requestAnimationFrame(function () { loop(video, status, foot); });
    });
  }

  function submit(code, status, foot) {
    if (busy) return; busy = true;
    scanDone = true;          // from here on, a repaint must not reopen the camera
    stopCamera();
    status.textContent = 'Checking you in…';
    if (navigator.vibrate) { try { navigator.vibrate(40); } catch (e) {} }
    post(code).then(function (res) {
      if (res && res.needs_selection) { showSelect(code, res.children || []); return; }
      showResult((res && res.results) || [], status, foot, (res && res.scanned_by) || null);
    }).catch(function (e) {
      fail(status, (e && e.message) || 'Could not check in — please try again.', foot);
      retryBtn(foot);
    });
  }

  // More than one child on this account: ask WHICH to sign in/out (default all
  // selected) and let the parent commit them together in one tap.
  function showSelect(code, children, keep) {
    var main = document.getElementById('appMain'); if (!main) return;
    var chosen = keep || {};
    pendingSelect = { code: code, children: children, chosen: chosen };
    main.innerHTML = '';
    var wrap = el('div', 'position:fixed;inset:0;z-index:9700;background:linear-gradient(160deg,#0E7C90,#0D1B2A);overflow-y:auto;color:#fff;');
    var sheet = el('div', 'min-height:100%;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;padding:calc(var(--kt-safe-top, env(safe-area-inset-top,0px)) + 28px) 24px calc(var(--kt-safe-bottom, env(safe-area-inset-bottom,0px)) + 28px);box-sizing:border-box;');
    sheet.appendChild(el('div', 'font-size:52px;line-height:1;margin-bottom:8px;', '\uD83D\uDC4B'));
    sheet.appendChild(el('div', 'font-weight:800;font-size:21px;margin-bottom:4px;', 'Who are you here for?'));
    sheet.appendChild(el('div', 'font-size:13.5px;opacity:.85;margin-bottom:18px;max-width:320px;', 'Tap to include or leave out a child, then confirm — you can do them both at once.'));

    var card = el('div', 'background:rgba(255,255,255,.12);border-radius:18px;padding:8px 8px;max-width:340px;width:100%;');
    children.forEach(function (c) {
      if (!(c.child_id in chosen)) chosen[c.child_id] = true;   // default: everyone selected
      var row = el('button', 'display:flex;align-items:center;gap:12px;width:100%;background:none;border:none;color:#fff;padding:13px 12px;cursor:pointer;text-align:left;border-bottom:1px solid rgba(255,255,255,.14);');
      var box = el('span', 'flex:0 0 auto;width:24px;height:24px;border-radius:7px;border:2px solid rgba(255,255,255,.7);display:flex;align-items:center;justify-content:center;font-size:15px;font-weight:900;', '\u2713');
      var mid = el('div', 'flex:1;min-width:0;');
      mid.appendChild(el('div', 'font-weight:700;font-size:16px;', c.name));
      mid.appendChild(el('div', 'font-size:12px;opacity:.8;', c.is_in ? 'At Centre' : 'Not at Centre'));
      var tag = el('div', 'font-size:12px;font-weight:800;padding:4px 11px;border-radius:20px;white-space:nowrap;background:' + (c.action === 'check_in' ? 'rgba(52,211,153,.28)' : 'rgba(251,191,36,.28)') + ';', c.action_label);
      row.appendChild(box); row.appendChild(mid); row.appendChild(tag);
      function paint() {
        var on = chosen[c.child_id];
        box.style.background = on ? '#34D399' : 'transparent';
        box.style.borderColor = on ? '#34D399' : 'rgba(255,255,255,.7)';
        box.textContent = on ? '\u2713' : '';
        row.style.opacity = on ? '1' : '.5';
      }
      row.addEventListener('click', function () { chosen[c.child_id] = !chosen[c.child_id]; paint(); });
      paint();
      card.appendChild(row);
    });
    if (card.lastChild) card.lastChild.style.borderBottom = 'none';
    sheet.appendChild(card);

    var btns = el('div', 'display:flex;flex-direction:column;gap:10px;margin-top:22px;width:100%;max-width:340px;');
    var confirm = el('button', 'background:#fff;color:' + NAVY + ';border:none;border-radius:14px;padding:15px;font-size:16px;font-weight:800;cursor:pointer;', 'Confirm');
    confirm.addEventListener('click', function () {
      var ids = children.map(function (c) { return c.child_id; }).filter(function (id) { return chosen[id]; });
      if (!ids.length) { confirm.textContent = 'Pick at least one child'; setTimeout(function () { confirm.textContent = 'Confirm'; }, 1600); return; }
      confirm.disabled = true; confirm.textContent = 'Saving…';
      // Pass who scanned: without it the result read "Scanned by: A guardian" with a "?"
      // for every parent with more than one child (2026-10-05).
      post(code, ids).then(function (res) { pendingSelect = null; showResult((res && res.results) || [], null, null, (res && res.scanned_by) || null); })
        .catch(function (e) { confirm.disabled = false; confirm.textContent = 'Confirm'; alert((e && e.message) || 'Could not save — please try again.'); });
    });
    var cancel = el('button', 'background:transparent;color:#fff;border:1.5px solid rgba(255,255,255,.5);border-radius:14px;padding:13px;font-size:15px;font-weight:700;cursor:pointer;', 'Cancel');
    cancel.addEventListener('click', function () { (window.ktBack ? window.ktBack() : (location.hash = '#home')); });
    btns.appendChild(confirm); btns.appendChild(cancel);
    sheet.appendChild(btns);
    wrap.appendChild(sheet);
    main.appendChild(wrap);
  }

  /**
   * The person who scanned, shown big enough to check from arm's length.
   *
   * The educator's job at the door is to confirm the right adult is collecting the
   * right child. A tick and a time does not help them do that — a face, a full name
   * and the relationship does. Photo when there is one, initials when there is not.
   * (Anthony, 2026-08-26)
   */
  function verifyCard(who, results) {
    var box = el('div', 'background:rgba(255,255,255,.16);border-radius:18px;padding:16px;max-width:320px;width:100%;margin-bottom:14px;display:flex;align-items:center;gap:14px;text-align:left;');

    var size = 62;
    if (who && who.photo_url) {
      var url = String(who.photo_url);
      if (url.charAt(0) === '/') {
        var base = (window.KT_CONFIG && window.KT_CONFIG.apiBase) || 'https://api.kiddietrac.com/api/v1';
        url = base.replace(/\/api\/v1\/?$/, '') + url;
      }
      var img = el('img', 'width:' + size + 'px;height:' + size + 'px;border-radius:50%;object-fit:cover;flex:0 0 auto;background:rgba(255,255,255,.25);border:2px solid rgba(255,255,255,.5);');
      img.src = url;
      img.alt = '';
      box.appendChild(img);
    } else {
      var nm = (who && who.name) || '?';
      var initials = nm.split(/\s+/).map(function (w) { return w.charAt(0); }).slice(0, 2).join('').toUpperCase();
      box.appendChild(el('div',
        'width:' + size + 'px;height:' + size + 'px;border-radius:50%;flex:0 0 auto;display:flex;align-items:center;justify-content:center;'
        + 'font-weight:800;font-size:22px;background:rgba(255,255,255,.25);border:2px solid rgba(255,255,255,.5);', initials));
    }

    var txt = el('div', 'min-width:0;');
    txt.appendChild(el('div', 'font-size:10.5px;font-weight:800;letter-spacing:.6px;text-transform:uppercase;opacity:.75;', 'Scanned by'));
    txt.appendChild(el('div', 'font-weight:800;font-size:18px;line-height:1.25;', (who && who.name) || 'A guardian'));
    var kids = (results || []).map(function (r) { return r.name; }).filter(Boolean).join(', ');
    var sub = [];
    if (who && who.relationship) sub.push(who.relationship);
    if (kids) sub.push('for ' + kids);
    if (sub.length) {
      txt.appendChild(el('div', 'font-size:13px;opacity:.9;margin-top:2px;', sub.join(' · ')));
    }
    box.appendChild(txt);
    return box;
  }

  function showResult(results, status, foot, scannedBy) {
    var main = document.getElementById('appMain'); if (!main) return;
    /* Remembered so a repaint can show what happened instead of reopening the camera. */
    var summary = 'All set!';
    try {
      if (results && results.length) {
        summary = results.map(function (r) { return r.name + ' ' + r.label; }).join(', ');
      }
    } catch (e) {}
    lastResult = summary;
    main.innerHTML = '';
    var wrap = el('div', 'position:fixed;inset:0;z-index:9700;background:linear-gradient(160deg,#0E7C90,#0D1B2A);display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;padding:28px;color:#fff;');
    wrap.appendChild(el('div', 'font-size:74px;line-height:1;margin-bottom:10px;', '✅'));
    wrap.appendChild(el('div', 'font-weight:800;font-size:22px;margin-bottom:14px;', 'All set!'));
    // Who scanned, first — this is the bit the educator reads.
    wrap.appendChild(verifyCard(scannedBy, results));
    var card = el('div', 'background:rgba(255,255,255,.12);border-radius:18px;padding:16px 20px;max-width:320px;width:100%;');
    if (!results.length) {
      card.appendChild(el('div', 'font-size:15px;', 'Check-in recorded.'));
    } else {
      results.forEach(function (r) {
        var row = el('div', 'display:flex;align-items:center;justify-content:space-between;gap:12px;padding:9px 0;border-bottom:1px solid rgba(255,255,255,.14);');
        row.appendChild(el('div', 'font-weight:700;font-size:16px;', r.name));
        var tag = el('div', 'font-size:13px;font-weight:700;padding:4px 10px;border-radius:20px;background:' + (r.event === 'check_in' ? 'rgba(52,211,153,.25)' : 'rgba(251,191,36,.25)') + ';white-space:nowrap;', (r.label || '') + ' · ' + (r.time || ''));
        row.appendChild(tag);
        card.appendChild(row);
      });
      card.lastChild.style.borderBottom = 'none';
    }
    wrap.appendChild(card);
    // Supplies the centre asked for (2026-10-23, kt-supplies.js).
    try {
      var inIds = (results || []).filter(function (r) { return r.event === 'check_in'; }).map(function (r) { return r.child_id; });
      if (inIds.length && window.KT && KT.Supplies) { var supHost = el('div', 'width:100%;max-width:320px;display:flex;justify-content:center;'); wrap.appendChild(supHost); KT.Supplies.checkinAsk(supHost, inIds); }
    } catch (e) {}
    var btns = el('div', 'display:flex;flex-direction:column;gap:10px;margin-top:24px;width:100%;max-width:320px;');
    var done = el('button', 'background:#fff;color:' + NAVY + ';border:none;border-radius:14px;padding:15px;font-size:16px;font-weight:800;cursor:pointer;', 'Done');
    done.addEventListener('click', function () { location.hash = '#home'; });
    var again = el('button', 'background:transparent;color:#fff;border:1.5px solid rgba(255,255,255,.5);border-radius:14px;padding:13px;font-size:15px;font-weight:700;cursor:pointer;', 'Scan again');
    again.addEventListener('click', function () { render(document.getElementById('appMain')); });
    btns.appendChild(done); btns.appendChild(again);
    wrap.appendChild(btns);
    main.appendChild(wrap);
  }

  function fail(status, msg, foot) {
    status.style.color = '#FCA5A5';
    status.textContent = msg;
  }

  function retryBtn(foot) {
    if (foot.querySelector('.kt-scan-retry')) return;
    var b = el('button', 'margin-top:14px;background:#fff;color:' + NAVY + ';border:none;border-radius:12px;padding:12px 22px;font-size:15px;font-weight:800;cursor:pointer;', 'Try again');
    b.className = 'kt-scan-retry';
    b.addEventListener('click', function () { render(document.getElementById('appMain')); });
    foot.appendChild(b);
  }

  function manualFallback(status, foot, prompt) {
    if (foot.querySelector('.kt-scan-manual')) return;
    var box = el('div', 'margin-top:14px;');
    box.className = 'kt-scan-manual';
    box.appendChild(el('div', 'font-size:13px;opacity:.85;margin-bottom:8px;', prompt));
    var row = el('div', 'display:flex;gap:8px;justify-content:center;');
    var inp = document.createElement('input');
    inp.type = 'text'; inp.placeholder = 'KTCHK.…';
    inp.style.cssText = 'flex:1;max-width:220px;padding:12px 14px;border:none;border-radius:12px;font-size:16px;';
    var go = el('button', 'background:' + TEAL + ';color:#fff;border:none;border-radius:12px;padding:0 18px;font-weight:800;font-size:15px;cursor:pointer;', 'Go');
    go.addEventListener('click', function () { var v = inp.value.trim(); if (v) submit(v, status, foot); });
    row.appendChild(inp); row.appendChild(go);
    box.appendChild(row);
    foot.appendChild(box);
  }

  /**
   * What a repaint shows once a scan has completed: the outcome, and an explicit way to
   * scan again. Never the camera — reopening it is what made the app feel like it was
   * fighting the user.
   */
  function showDone(main) {
    var wrap = el('div', 'position:fixed;inset:0;z-index:9700;background:linear-gradient(160deg,' + TEAL + ',' + NAVY + ');display:flex;align-items:center;justify-content:center;text-align:center;padding:24px;color:#fff;');
    var box = el('div', 'max-width:340px;');
    box.appendChild(el('div', 'font-size:52px;line-height:1;margin-bottom:10px;', '\u2705'));
    box.appendChild(el('div', 'font-weight:800;font-size:20px;margin-bottom:6px;',
      lastResult || 'All done'));
    box.appendChild(el('div', 'font-size:13.5px;opacity:.85;margin-bottom:20px;',
      'You can close this, or scan again if you need to.'));

    var again = el('button', 'background:#fff;color:' + NAVY + ';border:none;border-radius:12px;padding:13px 22px;font-size:15px;font-weight:800;cursor:pointer;margin-right:8px;', 'Scan again');
    again.addEventListener('click', function () {
      scanDone = false; lastResult = null; busy = false;
      render(document.getElementById('appMain'));
    });
    var home = el('button', 'background:rgba(255,255,255,.16);color:#fff;border:none;border-radius:12px;padding:13px 22px;font-size:15px;font-weight:800;cursor:pointer;', 'Done');
    home.addEventListener('click', function () { location.hash = '#home'; });
    box.appendChild(again); box.appendChild(home);
    wrap.appendChild(box);
    main.appendChild(wrap);
  }

  Shell.registerScreen('guardian:scan', render);
})(window);
