/* ===================================================================
   KIDDIETRAC service worker v16
   v11: caching + offline; v14: + Web Push support
   v15: network-first for HTML so deploys show up without a cache trap.
   v16: on SW UPDATE, wipe caches AND reload open windows once, so a deploy
        actually reaches the APK/PWA without the user manually clearing cache
        (the app was holding stale JS: tiles/toasts/etc. didn't update).
   v17 (2026-07-23): cache-bust — force stale clients onto the latest tasks tile,
        chat avatars/card, top-bar tooltips and quick-add fixes.
   v18 (2026-07-27): assets (JS/CSS/img) are now NETWORK-FIRST, not cache-first —
        cache-first was serving stale scripts after a deploy (HTML updated but old
        JS/CSS kept loading → the phone "didn't change"). Always online = always
        fresh; cache is now only an offline fallback.
   v19 (2026-07-27): SW fetch now uses {cache:'reload'} so network-first actually
        bypasses the browser HTTP cache (max-age JS/CSS was being served stale).
   v20 (2026-08-08): PERFORMANCE. v18/v19 made EVERY launch re-download all ~180
        JS/CSS assets from the network (slow on mobile/APK). But those assets are
        VERSIONED (?v=… in the URL), so a URL is immutable: when a file changes the
        deploy bumps its ?v=, producing a NEW url → guaranteed cache miss → fresh
        fetch. So versioned /js|/css assets are now CACHE-FIRST from a PERSISTENT
        cache (STATIC) that survives deploys — instant launches, zero staleness
        (the old staleness came from cache-first on UNVERSIONED urls). HTML + any
        unversioned asset stay network-first. Net: near-instant repeat launches.
   v21 (2026-09-01): design tokens consolidated into kt-tokens.css. Eight
        stylesheets had their :root removed, changing their CONTENT without
        changing their ?v= — and versioned assets are cache-first from STATIC,
        which survives deploys. A client holding the old copies would be fine
        (they are self-consistent) but a partial refresh would leave it with a
        tokenless kt-polish-v22.css and a 13-token kt-tokens.css, losing seven
        values. Both cache names bumped to flush the lot exactly once.
   =================================================================== */
const CACHE = 'kt-20261204cmplayout2';
// Persistent store for ?v= assets. Bumping this NAME force-deletes the old one on
// activate → a one-time flush that re-fetches every versioned asset fresh. Do this
// whenever stale assets need clearing wholesale (e.g. a ?v= bump was missed on a
// changed file, which used to freeze that file forever under cache-first).
const STATIC = "kt-static-v3";
const ASSETS = ['/', '/index.html', '/dashboard.html', '/manifest.json'];

self.addEventListener('install', (e) => {
  e.waitUntil(caches.open(CACHE).then(c => c.addAll(ASSETS).catch(() => {})));
  self.skipWaiting();
});

self.addEventListener('activate', (e) => {
  e.waitUntil((async () => {
    try {
      var keys = await caches.keys();
      // Delete old SHELL caches, but KEEP the persistent versioned-asset cache so
      // immutable ?v= assets survive the deploy (that's what makes launches fast).
      await Promise.all(keys.filter(function (k) { return k !== CACHE && k !== STATIC; }).map(function (k) { return caches.delete(k); }));
    } catch (e) {}
    /* OLD SCRIPT BUNDLES OUT (2026-11-28, portal speed step 4). dashboard.html loads its always-on scripts as a few
       bundles, js/ktb-<n>-<hash>.js (backend/build/kt-bundle.cjs); a deploy that changes one file makes a new hash. STATIC keeps
       every exact URL, so without this each deploy would leave ~1 MB of old bundles in it. Keep only the bundles the
       dashboard.html just cached by install names; if that copy is missing, delete nothing. */
    try {
      var shell = await (await caches.open(CACHE)).match('/dashboard.html');
      var html = shell ? await shell.text() : '';
      var live = {}; (html.match(/\/js\/ktb-\d+-[0-9a-f]{12}\.js/g) || []).forEach(function (p) { live[p] = 1; });
      if (Object.keys(live).length) {
        var st = await caches.open(STATIC);
        var reqs = await st.keys();
        await Promise.all(reqs.filter(function (r) { var p = new URL(r.url).pathname; return /^\/js\/ktb-\d+-[0-9a-f]{12}\.js$/.test(p) && !live[p]; }).map(function (r) { return st.delete(r); }));
      }
    } catch (e) {}
    /* claim() is the whole update mechanism. It hands every open page the new
       worker, which fires `controllerchange` in each of them — and kt-native-ui.js
       has been listening for that since 2026-08-27, reloading only once the page is
       idle: no dialog open, nobody typing, tab actually on screen.

       THIS IS WHERE c.navigate(c.url) USED TO BE, AND IT MUST NOT COME BACK.

       It reloaded every open window the instant a deploy landed — through open
       dialogs, through half-typed forms, in tabs nobody was looking at, all at the
       same moment. Each of those reloads re-parses 5.01 MB across 193 scripts, so
       several windows at once contend for the same core and every one of them stops
       responding. From the outside that is a frozen tab that loses your work and
       comes back on a different screen, once per deploy. It is the answer to "my
       browser tab froze", reported three times on 2026-09-04 and once before that.

       It was never needed to DELIVER the update, only to deliver it rudely: claim()
       already did the delivering. The polite path was written for this exact problem
       and simply never got to run, because this call always won the race. */
    try { await self.clients.claim(); } catch (e) {}
  })());
});

/* WHY THERE IS NO MEDIA CACHE HERE. (2026-09-21)

   Tried, measured, removed. Signed media lives under /api/, so the blanket skip below
   was sending every avatar to the network — which looked like the obvious thing to fix.
   It is not worth doing:

   - An <img> without crossorigin fetches no-cors, so what a service worker gets back is
     an OPAQUE response. Chrome pads opaque entries in storage accounting (~7 MB each
     regardless of real size), so a cache of 120 faces can be accounted at hundreds of
     megabytes and push the APK over quota — evicting the versioned-asset cache above,
     which is the thing that actually makes launches fast.
   - It buys almost nothing. The endpoint now sends max-age=14400 with an ETag, and the
     signed URL is stable for six hours, so a repeat view is already served by the HTTP
     cache with ZERO bytes transferred. Measured on a live roster.
   - The real fix was upstream: avatars were being served as the original camera file
     (median 72 KB, largest 1.5 MB) and are now 384px thumbnails — 88% fewer bytes, and
     a fraction of the decode.

   If this is ever revisited, the way to do it without the quota risk is crossorigin
   ="anonymous" on the avatar <img> tags (the endpoint already sends
   Access-Control-Allow-Origin: *), which makes the response CORS rather than opaque. */

self.addEventListener('fetch', (e) => {
  if (e.request.method !== 'GET') return;
  if (e.request.url.includes('/api/')) return; // Don't cache the API
  /* WALKIE-TALKIE FILES GO STRAIGHT TO THE NETWORK (2026-11-28, "long delay receiving walkie-talkie messages"). The
     doorbell (/wt/b/<x>.txt, read every half second) and the live pieces (/wt/<dir>/<n>.bin) each carry a fresh ?r=,
     so the network-first rule below stored EVERY read as a new cache entry (3,600 an hour per open tab) and put the
     worker in the middle of the most time-critical fetches. Never through the worker, never cached. */
  if (e.request.url.indexOf(self.location.origin + '/wt/') === 0) return;

  const accept = e.request.headers.get('accept') || '';
  const isDoc = e.request.mode === 'navigate' || accept.includes('text/html');

  // ── SELF-HOSTED LIBRARIES (2026-10-30) ──
  // /vendor/<name>-<version>/ never changes at the same address (the folder carries the version). The face
  // check's WebAssembly is 9 MB; the network-first rule further down would download it again on every profile
  // photo, so these are cache-first from STATIC with no background refetch.
  if (!isDoc) {
    let vu = null;
    try { vu = new URL(e.request.url); } catch (err) {}
    if (vu && vu.origin === self.location.origin && vu.pathname.startsWith('/vendor/')) {
      e.respondWith(caches.open(STATIC).then((c) => c.match(e.request).then((hit) => hit || fetch(e.request).then((res) => {
        if (res && res.status === 200) { try { c.put(e.request, res.clone()); } catch (err) {} }
        return res;
      }))));
      return;
    }
  }

  // ── FAST PATH: versioned static assets (cache-first, persistent) ──
  // /js/… or /css/… with a ?v= are immutable per version — a content change ships
  // a new ?v= (new URL). So a cache hit is ALWAYS the right bytes, served instantly
  // with no network round-trip. This is the single biggest mobile/APK speed win.
  if (!isDoc) {
    let u = null;
    try { u = new URL(e.request.url); } catch (err) {}
    const versioned = u && u.origin === self.location.origin
      && (u.pathname.startsWith('/js/') || u.pathname.startsWith('/css/'))
      && /[?&]v=/.test(u.search);
    if (versioned) {
      e.respondWith(
        caches.open(STATIC).then((c) => c.match(e.request).then((hit) => {
          // STALE-WHILE-REVALIDATE (not pure cache-first). Serve the cached bytes
          // instantly for a fast launch, but ALWAYS refetch in the background and
          // update the cache. Pure cache-first assumed every content change bumps
          // ?v=; when a bump was missed the old bytes were served forever (the
          // "some things old, some new" bug). With SWR a missed bump self-heals on
          // the NEXT load — no asset can stay frozen. {cache:'reload'} bypasses the
          // browser HTTP cache so the refetch is genuinely fresh.
          /* NOT ON EVERY LAUNCH (2026-10-29). Anthony: "on poor or slow internet connections
             things don't load or very slow to load". The refetch below ran for EVERY cached
             asset on EVERY page load - ~330 scripts and stylesheets re-downloaded behind the
             page, on a 3G link competing with the API calls the person is waiting for. The
             URLs are versioned (deploy.py stamps ?v=), so the refetch is only insurance
             against a missed bump: it now runs when the cached copy is over 12 hours old,
             and never on a slow or data-saver connection. */
          let skip = false;
          try {
            const age = hit ? Date.now() - Date.parse(hit.headers.get('date') || '') : Infinity;
            const nc = self.navigator && self.navigator.connection;
            const slow = !!(nc && (nc.saveData || /(^|-)2g|3g/.test(nc.effectiveType || '')));
            skip = !!hit && ((age >= 0 && age < 12 * 3600e3) || slow);
          } catch (err) { skip = false; }
          const network = skip ? Promise.resolve(null) : fetch(new Request(e.request, { cache: 'reload' })).then((res) => {
            if (res && res.status === 200) { try { c.put(e.request, res.clone()); } catch (err) {} }
            return res;
          }).catch(() => null);
          /* ONE MORE TRY BEFORE GIVING UP (2026-10-13). With no cached copy and the
             refetch cut off, this resolved to nothing and the page rendered WITHOUT the
             file: kt-topnav-fix.css missing = the Everything launcher stacked one tile per
             row ("this sometimes happens"). A second, plain request usually gets through;
             kt-css-guard.js reloads any stylesheet that still did not. */
          return hit || network.then((r) => r || caches.match(e.request))
            .then((r) => r || fetch(e.request));
        }))
      );
      return;
    }
  }

  if (isDoc) {
    // Network-first for the app shell (HTML): always try the fresh page so a
    // deploy is picked up immediately; fall back to cache only when offline.
    // {cache:'reload'} BYPASSES the browser HTTP cache — otherwise fetch() can
    // return a stale copy that .htaccess marked max-age, defeating "network-first".
    e.respondWith(
      fetch(new Request(e.request, { cache: 'reload' }))
        .then(res => {
          const copy = res.clone();
          caches.open(CACHE).then(c => c.put(e.request, copy)).catch(() => {});
          return res;
        })
        .catch(() => caches.match(e.request).then(c => c || caches.match('/dashboard.html')))
    );
    return;
  }

  // Other GETs (assets = JS/CSS/img): NETWORK-FIRST. The APK/PWA is effectively
  // always online, and cache-first was serving STALE scripts/styles even after a
  // deploy (the HTML updated network-first but the old JS/CSS kept being served
  // from cache → bar/gear/cards rendered with old code). Always try the network,
  // refresh the cache, and fall back to cache only when the network truly fails
  // (offline). This ends the recurring "fix deployed but the phone didn't change".
  e.respondWith(
    fetch(new Request(e.request, { cache: 'reload' }))   // bypass the browser HTTP cache so a stale max-age JS/CSS can't be served — TRUE network-first
      .then(res => {
        try {
          if (res && res.status === 200 && (res.type === 'basic' || res.type === 'default')) {
            const copy = res.clone();
            caches.open(CACHE).then(c => c.put(e.request, copy)).catch(() => {});
          }
        } catch (e) {}
        return res;
      })
      // Fall back to the CACHED COPY of this asset when offline — but never to
      // /dashboard.html. Substituting the HTML shell for a failed image/PDF/font
      // made a blocked request look like a SUCCESSFUL html response: a
      // cross-origin PDF fetch came back as the dashboard page, and pdf.js
      // reported "Invalid PDF structure" instead of a network error.
      .catch(() => caches.match(e.request).then(c => c || new Response('', {
        status: 504, statusText: 'Offline and not cached',
      })))
  );
});

// --- PUSH -----------------------------------------------------------
self.addEventListener('push', (event) => {
  let payload = { title: 'Kiddietrac', body: 'You have a new notification' };
  try {
    if (event.data) payload = event.data.json();
  } catch (e) {
    try { payload.body = event.data.text(); } catch (_) {}
  }

  const options = {
    body: payload.body || '',
    icon: payload.icon || '/icon-192.png',
    badge: payload.badge || '/icon-192.png',
    tag: payload.tag,
    data: { url: payload.url || '/dashboard.html' },
  };
  /* EMERGENCY (App\Support\EmergencyMessage): stays until dealt with, long vibration, and
     any open KiddieTrac window is told so it can ring (kt-urgent-alert.js). A browser
     cannot loop a notification sound itself; the open page does the ringing. */
  const em = !!payload.emergency;
  if (em) {
    options.requireInteraction = true;
    options.renotify = !!payload.tag;
    options.vibrate = [900, 300, 900, 300, 1200, 300, 1200];
  }

  /* Every push also tells the open windows that something arrived (2026-11-05): kt-badges asks for the counts at once,
     so a text reply or a chat shows in the open portal now instead of on the next 10 s poll. */
  event.waitUntil(Promise.all([
    self.registration.showNotification(payload.title || 'Kiddietrac', options),
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
      list.forEach((c) => {
        c.postMessage({ type: 'kt-push', url: payload.url || '' });
        if (em) c.postMessage({ type: 'kt-emergency', title: payload.title, body: payload.body, url: payload.url });
      });
    }),
  ]));
});

/* TAPPING A NOTIFICATION MUST LAND ON THE THING IT ANNOUNCED.

   The old version focused an existing window ONLY when its URL already ended with the
   target, and otherwise called openWindow(). But when the app is already open, openWindow
   generally just focuses the window that exists and does NOT navigate it — so tapping a
   chat notification brought the app forward on whatever screen it was last on and looked
   like the tap had done nothing. Reported as "I click open and it just goes into the
   portal".

   Now an open window is always TOLD where to go: a postMessage the page acts on (which is
   what actually works for a '#chat?c=8' hash change, where navigate() to the same document
   may be a no-op), with client.navigate() as the fallback, and openWindow only when there
   is genuinely no window to reuse. includeUncontrolled matters — a freshly loaded page may
   not be controlled by this worker yet and would otherwise be invisible here.
   (Anthony, 2026-09-09) */
self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const url = (event.notification.data && event.notification.data.url) || '/dashboard.html';
  event.waitUntil((async () => {
    const clients = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const c of clients) {
      if (!('focus' in c)) continue;
      try { c.postMessage({ type: 'kt-notification-click', url: url }); } catch (e) {}
      if (!c.url.endsWith(url) && 'navigate' in c) {
        try { await c.navigate(url); } catch (e) { /* cross-origin or blocked; the message above still routes it */ }
      }
      return c.focus();
    }
    if (self.clients.openWindow) return self.clients.openWindow(url);
  })());
});
