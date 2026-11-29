/* ═══════════════════════════════════════════════════════════════════
   KIDDIETRAC v22p68 — Help & Guide (rebuilt)
   • Collapsible accordion categories (only one expanded at a time)
   • Live search across titles + body
   • Article TOC right rail (jump links from ##headings)
   • Mobile drawer (sidebar collapses to category dropdown <640px)
   • Print article button + "Was this helpful?" feedback
   • Quick category pills + Featured / Popular / Recent panels on home
   • Keeps AI Ask widget + floating button from previous build
   ═══════════════════════════════════════════════════════════════════ */

(function (window) {
  'use strict';
  const { Api, Dom, Shell } = window.KT;

  let state = {
    categorized: null,
    expandedCategory: null,
    currentSlug: null,
    currentArticle: null,
    featured: [],
    popular: [],
    recent: JSON.parse(localStorage.getItem('kt_help_recent') || '[]'),
    searchTerm: '',
  };

  function catIcon(cat) {
    var name = String(cat || '').trim();
    // Explicit, one-to-one icons so no two topics share the same glyph.
    var MAP = {
      'AI': '🤖', 'Administration': '🏢', 'Billing': '💳', 'Billing & Payments': '🧾',
      'Children': '👶', 'Communications': '💬', 'Compliance': '🛡️', 'Daily Operations': '📆',
      'Enrollment': '📝', 'Family Engagement': '👪', 'Getting Started': '🚀', 'Marketing': '📣',
      'Mobile': '📱', 'Programs': '🎨', 'Reporting': '📊', 'Settings': '⚙️', 'Settings & security': '🔒',
      'Staff': '🧑‍🏫', 'Staff Management': '🗂️', 'Troubleshooting': '🛠️', 'Your Account': '👤',
    };
    if (MAP[name]) return MAP[name];
    var c = name.toLowerCase();
    if (/start|begin|welcome|intro|basic/.test(c)) return '🚀';
    if (/attend|check|sign.?in|arriv/.test(c)) return '✅';
    if (/messag|chat|communica/.test(c)) return '💬';
    if (/bill|payment|invoice|financ|fee/.test(c)) return '💳';
    if (/photo|media|gallery|video/.test(c)) return '📸';
    if (/report|incident/.test(c)) return '⚠️';
    if (/staff|educator|team|hr|employ/.test(c)) return '🧑‍🏫';
    if (/child|kid|famil|parent|guardian/.test(c)) return '👶';
    if (/setting|config|admin|manage/.test(c)) return '⚙️';
    if (/health|medic|allerg|safe|wellness/.test(c)) return '🩺';
    if (/menu|meal|food|nutri/.test(c)) return '🍽️';
    if (/schedul|calendar|time|hour|shift/.test(c)) return '📅';
    if (/form|document|paper|consent/.test(c)) return '📋';
    if (/role|responsib|permiss|access/.test(c)) return '🔑';
    if (/notif|alert|announc/.test(c)) return '🔔';
    if (/room|centre|center|classroom/.test(c)) return '🏫';
    return '📚';
  }

  async function renderHelp(main) {
    Dom.clear(main);
    injectStyles();

    const wrap = Dom.el('div', { class: 'kt-help-wrap' });
    main.appendChild(wrap);

    // Guides | Training — Training lives inside Help & guides (2026-10-02).
    try { if (window.KT && KT.Training && KT.Training.tabs) wrap.appendChild(KT.Training.tabs('guides')); } catch (e) {}

    // The shell renders the standard "Help & guides" banner; we only add the action
    // buttons in a row beneath it (previously they lived inside a second, screen-owned
    // banner). Styled solid so they stay visible on the light page.
    const actions = Dom.el('div', { class: 'kt-help-actions' });
    const tourBtn = Dom.el('button', { class: 'kt-help-ask-btn', style: 'background:#7C3AED;' }, ['🎬', Dom.el('span', {}, 'Take the tour')]);
    tourBtn.addEventListener('click', function () { if (window.KT && window.KT.showTour) window.KT.showTour(); });
    actions.appendChild(tourBtn);
    // Help is what KiddieTrac does; the knowledge base is what THIS agency does.
    // Both belong on this page, so either answer is one click away.
    const kbBtn = Dom.el('button', { class: 'kt-help-ask-btn', style: 'background:#0FA3B1;' }, ['📚', Dom.el('span', {}, 'Knowledge base')]);
    kbBtn.addEventListener('click', function () { location.hash = '#knowledge-base'; });
    actions.appendChild(kbBtn);
    const askBtn = Dom.el('button', { class: 'kt-help-ask-btn' }, ['✨', Dom.el('span', {}, 'Ask AI')]);
    askBtn.addEventListener('click', showAskModal);
    actions.appendChild(askBtn);
    wrap.appendChild(actions);

    /* v22p70: search lives inside sidebar — declare input here, attach inside renderSidebar */
    const searchInput = Dom.el('input', {
      class: 'kt-help-search',
      type: 'search',
      placeholder: '\u{1F50D}  Search topics\u{2026}',
    });
    searchInput.addEventListener('input', (e) => {
      state.searchTerm = e.target.value.trim().toLowerCase();
      const caret = e.target.selectionStart;
      renderSidebar();
      // renderSidebar() clears the sidebar and re-appends THIS input node, which
      // detaches it mid-keystroke and drops focus — so you couldn't type past the
      // first character and search "did nothing". Restore focus + caret afterwards.
      searchInput.focus();
      try { searchInput.setSelectionRange(caret, caret); } catch (_) {}
      if (state.searchTerm.length >= 2) {
        renderSearchResults();
      } else if (state.currentSlug) {
        loadArticle(state.currentSlug);
      } else {
        renderHomePanels();
      }
    });

    // Mobile category select (hidden on desktop)
    const mobileSelect = Dom.el('select', { class: 'kt-help-mobile-select' });
    mobileSelect.addEventListener('change', (e) => {
      const cat = e.target.value;
      if (cat) {
        state.expandedCategory = cat;
        const firstArticle = (state.categorized[cat] || [])[0];
        if (firstArticle) loadArticle(firstArticle.slug);
      }
    });
    wrap.appendChild(mobileSelect);

    // Layout: sidebar + content + TOC
    const layout = Dom.el('div', { class: 'kt-help-layout' });
    /* v22p71: restore collapsed state from last session */
    try { if (localStorage.getItem('kt_help_sidebar_collapsed') === '1') layout.classList.add('kt-help-sidebar-collapsed'); } catch (e) {}
    wrap.appendChild(layout);

    const sidebar = Dom.el('aside', { class: 'kt-help-sidebar' });
    layout.appendChild(sidebar);

    const content = Dom.el('main', { class: 'kt-help-content' });
    layout.appendChild(content);

    const toc = Dom.el('aside', { class: 'kt-help-toc' });
    layout.appendChild(toc);

    content.appendChild(Dom.el('p', { class: 'kt-help-loading' }, 'Loading articles…'));

    try {
      const [data, extra] = await Promise.all([
        Api.get('/help'),
        Api.get('/help/dashboard').catch(() => ({ featured: [], popular: [] })),
      ]);
      state.categorized = data.categorized || {};
      state.featured = extra.featured || [];
      state.popular = extra.popular || [];

      /* v22p72: default-expand the first category so topics are visible on load */
      if (!state.expandedCategory) {
        const cats = Object.keys(state.categorized).sort();
        if (cats.length) state.expandedCategory = cats[0];
      }

      renderSidebar();
      renderMobileSelect();

      // Initial view: hash → article OR home panels
      const hash = (location.hash.split('/')[1] || '').trim();
      if (hash) loadArticle(hash);
      else renderHomePanels();
    } catch (e) {
      Dom.clear(content);
      content.appendChild(Dom.el('p', { class: 'kt-help-error' }, 'Could not load help: ' + e.message));
    }

    function renderSidebar() {
      /* v22p71: preserve sidebar scroll position across re-render */
      const prevScroll = sidebar.scrollTop;
      Dom.clear(sidebar);
      /* v22p70: search lives at top of sidebar */
      const searchBox = Dom.el('div', { class: 'kt-help-search-box' });
      /* v22p71: collapse toggle */
      const collapseBtn = Dom.el('button', { class: 'kt-help-collapse-btn', title: 'Collapse topics' }, '⟨⟨');
      collapseBtn.addEventListener('click', () => {
        layout.classList.toggle('kt-help-sidebar-collapsed');
        const collapsed = layout.classList.contains('kt-help-sidebar-collapsed');
        collapseBtn.textContent = collapsed ? '⟩⟩' : '⟨⟨';
        collapseBtn.title = collapsed ? 'Show topics' : 'Collapse topics';
        try { localStorage.setItem('kt_help_sidebar_collapsed', collapsed ? '1' : '0'); } catch (e) {}
      });
      searchBox.appendChild(collapseBtn);
      searchBox.appendChild(searchInput);
      sidebar.appendChild(searchBox);
      const allCats = Object.keys(state.categorized).sort();

      // Category pills (quick jump)
      const pills = Dom.el('div', { class: 'kt-help-pills' });
      allCats.forEach(cat => {
        const pill = Dom.el('button', {
          class: 'kt-help-pill' + (cat === state.expandedCategory ? ' is-active' : ''),
        }, cat);
        pill.addEventListener('click', () => {
          state.expandedCategory = (state.expandedCategory === cat) ? null : cat;
          renderSidebar();
        });
        pills.appendChild(pill);
      });
      sidebar.appendChild(pills);

      // Filter by search
      const filtered = {};
      const term = state.searchTerm;
      Object.entries(state.categorized).forEach(([cat, arts]) => {
        const matches = term
          ? arts.filter(a => a.title.toLowerCase().includes(term) || cat.toLowerCase().includes(term))
          : arts;
        if (matches.length) filtered[cat] = matches;
      });

      // Accordion categories
      Object.entries(filtered).forEach(([cat, arts]) => {
        const isExpanded = term ? true : (cat === state.expandedCategory);
        const block = Dom.el('div', { class: 'kt-help-accordion' + (isExpanded ? ' is-open' : '') });

        const head = Dom.el('button', { class: 'kt-help-accordion-head' });
        head.appendChild(Dom.el('span', { class: 'kt-help-cat-name' }, cat));
        const meta = Dom.el('span', { class: 'kt-help-cat-meta' });
        meta.appendChild(Dom.el('span', { class: 'kt-help-cat-count' }, String(arts.length)));
        meta.appendChild(Dom.el('span', { class: 'kt-help-chev' }, isExpanded ? '▾' : '▸'));
        head.appendChild(meta);
        head.addEventListener('click', () => {
          state.expandedCategory = (state.expandedCategory === cat) ? null : cat;
          renderSidebar();
        });
        block.appendChild(head);

        if (isExpanded) {
          const body = Dom.el('div', { class: 'kt-help-accordion-body' });
          arts.forEach(a => {
            const link = Dom.el('a', {
              href: '#help/' + a.slug,
              class: 'kt-help-link' + (a.slug === state.currentSlug ? ' is-active' : ''),
            }, a.title);
            link.addEventListener('click', (ev) => {
              ev.preventDefault();
              loadArticle(a.slug);
            });
            body.appendChild(link);
          });
          block.appendChild(body);
        }
        sidebar.appendChild(block);
      });

      if (term && Object.keys(filtered).length === 0) {
        sidebar.appendChild(Dom.el('p', { class: 'kt-help-empty' }, 'No matches for "' + term + '"'));
      }

      /* v22p71: restore sidebar scroll position so clicking a topic doesn't jump to top */
      sidebar.scrollTop = prevScroll;
    }

    function renderMobileSelect() {
      Dom.clear(mobileSelect);
      mobileSelect.appendChild(Dom.el('option', { value: '' }, 'Pick a category…'));
      Object.keys(state.categorized).sort().forEach(cat => {
        const opt = Dom.el('option', { value: cat }, cat + ' (' + state.categorized[cat].length + ')');
        if (cat === state.expandedCategory) opt.selected = true;
        mobileSelect.appendChild(opt);
      });
    }

    function catTiles() {
      var panel = Dom.el('div', { class: 'kt-help-panel' });
      panel.appendChild(Dom.el('h3', { class: 'kt-help-panel-h' }, '📚 Browse topics'));
      var grid = Dom.el('div', { class: 'kt-help-cattiles' });
      var PAL = [['#EFF6FF', '#1D4ED8'], ['#F5F3FF', '#7C3AED'], ['#ECFDF5', '#047857'], ['#FFF7ED', '#C2410C'], ['#FDF2F8', '#BE185D'], ['#ECFEFF', '#0E7490']];
      Object.keys(state.categorized).sort().forEach(function (cat, i) {
        var arts = state.categorized[cat] || [];
        var g = PAL[i % PAL.length];
        var tile = Dom.el('button', { class: 'kt-help-cattile' });
        tile.appendChild(Dom.el('span', { class: 'kt-help-cattile-ic', style: 'background:' + g[0] + ';color:' + g[1] + ';' }, catIcon(cat)));
        var tx = Dom.el('div', { style: 'min-width:0;' });
        tx.appendChild(Dom.el('div', { class: 'kt-help-cattile-nm' }, cat));
        tx.appendChild(Dom.el('div', { class: 'kt-help-cattile-ct' }, arts.length + ' guide' + (arts.length === 1 ? '' : 's')));
        tile.appendChild(tx);
        tile.addEventListener('click', function () { showCategory(cat); });
        grid.appendChild(tile);
      });
      panel.appendChild(grid);
      return panel;
    }

    /* A TOPIC PAGE, FILTERED (HR Phase 4 batch 10, 2026-11-27): Guides (every article), Videos (the articles with a
       narrated tutorial) and FAQs (every question and answer in the topic's articles, the answer with its click path
       and Show me button). Filter chips use .on + aria-current, never aria-pressed (kt-consistency-polish). */
    function showCategory(cat, kind) {
      kind = kind || 'guides';
      Dom.clear(content); Dom.clear(toc);
      state.currentSlug = null; state.currentArticle = null; state.expandedCategory = cat;
      try { renderMobileSelect(); } catch (e) {}
      kindsCss();
      var box = Dom.el('div', { class: 'kt-help-home' });
      var back = Dom.el('button', { class: 'kt-help-catback' }, '‹  All topics');
      back.addEventListener('click', function () { renderHomePanels(); });
      box.appendChild(back);
      box.appendChild(Dom.el('h2', { class: 'kt-help-home-h' }, catIcon(cat) + '  ' + cat));
      var arts = state.categorized[cat] || [];
      var vids = arts.filter(function (a) { return a.video; });
      var nFaq = arts.reduce(function (n, a) { return n + (+a.faqs || 0); }, 0);
      var chips = Dom.el('div', { class: 'kt-help-kinds', role: 'tablist', 'aria-label': 'Show' });
      [['guides', '📘 Guides', arts.length], ['videos', '🎬 Videos', vids.length], ['faqs', '❓ FAQs', nFaq]].forEach(function (k) {
        var b = Dom.el('button', { type: 'button', role: 'tab', class: 'kt-help-kind' + (k[0] === kind ? ' on' : ''), 'data-kt-iconized': '1' }, k[1], Dom.el('span', { 'data-no-i18n': '1' }, ' (' + k[2] + ')'));
        if (k[0] === kind) { b.setAttribute('aria-current', 'true'); b.setAttribute('aria-selected', 'true'); } else { b.setAttribute('aria-selected', 'false'); }
        b.addEventListener('click', function () { if (k[0] !== kind) showCategory(cat, k[0]); });
        chips.appendChild(b);
      });
      box.appendChild(chips);
      var list = kind === 'videos' ? vids : arts;
      if (kind !== 'faqs') {
        box.appendChild(Dom.el('p', { class: 'kt-help-home-sub' }, kind === 'videos'
          ? (list.length ? list.length + ' guide' + (list.length === 1 ? '' : 's') + ' with a short video' : 'No videos in this topic yet.')
          : arts.length + ' guide' + (arts.length === 1 ? '' : 's') + ' in this topic'));
        var grid = Dom.el('div', { class: 'kt-help-grid' });
        list.forEach(function (a) {
          var card = Dom.el('button', { class: 'kt-help-card' });
          if (kind === 'videos') card.appendChild(Dom.el('div', { class: 'kt-help-card-cat' }, '▶ Video'));   // kt-i18n: "Video"
          card.appendChild(Dom.el('div', { class: 'kt-help-card-ttl' }, a.title || a.slug));
          card.addEventListener('click', function () { loadArticle(a.slug); });
          grid.appendChild(card);
        });
        box.appendChild(grid);
      } else {
        var holder = Dom.el('div', {}, Dom.el('p', { class: 'kt-help-home-sub' }, 'Loading…'));
        box.appendChild(holder);
        (state.faqs ? Promise.resolve(state.faqs) : Api.get('/help/faqs').then(function (r) { state.faqs = (r && r.faqs) || []; return state.faqs; }))
          .then(function (all) {
            if (!holder.isConnected) return;
            var mine = all.filter(function (f) { return f.category === cat; });
            Dom.clear(holder);
            if (!mine.length) { holder.appendChild(Dom.el('p', { class: 'kt-help-home-sub' }, 'No questions and answers in this topic yet.')); return; }
            holder.appendChild(Dom.el('p', { class: 'kt-help-home-sub' }, 'Tap a question to see the answer and where to click.'));
            var md = Dom.el('div', { class: 'kt-help-markdown kt-help-faqs' });
            md.innerHTML = mine.map(function (f, i) {
              return renderMarkdown('??? ' + f.q + ' | ' + f.a).replace('</div></details>', '<div class="kt-help-faq-src">From <a href="#help/' + f.slug + '" data-faq-src="' + i + '"></a></div></div></details>');
            }).join('');
            md.querySelectorAll('[data-faq-src]').forEach(function (a) {
              var f = mine[+a.getAttribute('data-faq-src')];
              a.textContent = f.title;
              a.addEventListener('click', function (ev) { ev.preventDefault(); loadArticle(f.slug); });
            });
            holder.appendChild(md);
            try { wireInteractive(md, 'faqs-' + slugify(cat)); } catch (e) {}
          }, function () { if (holder.isConnected) { Dom.clear(holder); holder.appendChild(Dom.el('p', { class: 'kt-help-home-sub' }, 'The questions could not be loaded just now. Please try again.')); } });
      }
      content.appendChild(box);
      try { content.scrollIntoView({ behavior: 'smooth', block: 'start' }); } catch (e) {}
    }
    function kindsCss() {
      if (document.getElementById('kt-help-kinds-css')) return;
      var st = document.createElement('style'); st.id = 'kt-help-kinds-css';
      st.textContent = '.kt-help-kinds{display:flex;gap:6px;flex-wrap:wrap;margin:2px 0 10px;}'
        + '.kt-help-kind{height:30px;padding:0 13px;border-radius:999px;border:1px solid #E2E8F0;background:#fff;font-size:12.5px;font-weight:700;cursor:pointer;color:#475569;font-family:inherit;}'
        + '.kt-help-kind.on{background:#0E7490;border-color:#0E7490;color:#fff;}'
        + '.kt-help-faq-src{margin-top:8px;font-size:12px;color:#64748B;}.kt-help-faq-src a{color:#0E7490;font-weight:700;}'
        + 'html.kt-dark .kt-help-kind{background:#0F172A;border-color:#334155;color:#E2E8F0;}html.kt-dark .kt-help-kind.on{background:#0E7490;border-color:#0E7490;color:#fff;}';
      document.head.appendChild(st);
    }

    /**
     * "How the guides are doing" — views, helpful rate, and what people said.
     *
     * /help/analytics has existed the whole time and no client ever called it, so the
     * 👍/👎 on every article wrote to a table nobody read. This is the other half of
     * that loop. Rendered only when the endpoint answers: it is restricted to
     * agency_admin / centre_director / platform_admin, and a 403 just means the panel
     * is not for this person, so it disappears rather than showing an error.
     * (Anthony, 2026-08-27)
     */
    async function renderFeedbackPanel(host) {
      /* ASK ONLY IF IT IS YOURS TO SEE (2026-10-09). The 403 below was harmless to the
         page, but every educator, parent and home visitor who opened Help left a
         "get:api/v1/help/analytics (failed)" row in the audit log (Lloydene's home-visitor
         account, twice) — noise that reads like a fault. The shell puts the resolved role
         on <body>; only the roles the endpoint serves make the request. */
      const b = document.body && document.body.classList;
      if (!b || !(b.contains('role-agency-admin') || b.contains('role-centre-director') || b.contains('role-platform-admin'))) {
        host.remove();
        return;
      }
      let d;
      try { d = await Api.get('/help/analytics'); }
      catch (e) { host.remove(); return; }
      if (!d || !d.totals) { host.remove(); return; }

      const esc = (v) => String(v == null ? '' : v).replace(/[&<>"]/g, (c) =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
      const title = (slug) => esc(String(slug || '').replace(/-/g, ' ').replace(/^./, (c) => c.toUpperCase()));

      const t = d.totals || {};
      const pct = t.helpful_pct;

      /* No rating at all is its own state, and it is the common one — five votes in
         four months. "—" with a plain explanation beats a green 0% or a fake 100%. */
      const pctText = (pct === null || pct === undefined) ? '—' : pct + '%';
      const pctCol = (pct === null || pct === undefined) ? '#64748B'
        : (pct >= 75 ? '#166534' : (pct >= 50 ? '#92400E' : '#B91C1C'));

      const stat = (label, value, colour) =>
        '<div style="flex:1;min-width:120px;">'
        + '<div style="font-size:11.5px;font-weight:800;letter-spacing:.04em;text-transform:uppercase;color:#64748B;">'
          + esc(label) + '</div>'
        + '<div style="font-size:20px;font-weight:800;margin-top:2px;color:' + (colour || '#0F172A') + ';">'
          + esc(value) + '</div></div>';

      const rows = (d.top_views || []).slice(0, 8).map((r) => {
        const fb = r.feedback || { yes: 0, no: 0 };
        const votes = fb.yes + fb.no;
        const verdict = votes
          ? '<span style="color:' + (fb.no > fb.yes ? '#B91C1C' : '#166534') + ';font-weight:700;">'
            + fb.yes + ' 👍 · ' + fb.no + ' 👎</span>'
          : '<span style="color:#94A3B8;">no rating yet</span>';
        return '<div style="display:flex;align-items:center;gap:10px;padding:7px 0;border-top:1px solid #F1F5F9;">'
          + '<span style="flex:1;min-width:0;font-size:13px;color:#0F172A;overflow:hidden;'
            + 'text-overflow:ellipsis;white-space:nowrap;">' + title(r.slug) + '</span>'
          + '<span style="font-size:12px;color:#64748B;font-variant-numeric:tabular-nums;">'
            + r.views + ' views</span>'
          + '<span style="font-size:12px;min-width:96px;text-align:right;">' + verdict + '</span>'
          + '</div>';
      }).join('');

      const comments = (d.negative_comments || []).slice(0, 6).map((c) =>
        '<div style="padding:8px 0;border-top:1px solid #FEE2E2;">'
        + '<div style="font-size:11.5px;color:#B91C1C;font-weight:700;">' + title(c.slug) + '</div>'
        + '<div style="font-size:13px;color:#7F1D1D;line-height:1.5;margin-top:2px;">'
          + esc(c.comment) + '</div></div>').join('');

      host.innerHTML =
        '<div style="background:#fff;border:1px solid #E8EDF3;border-radius:14px;padding:16px 18px;margin:4px 0 22px;'
          + 'box-shadow:0 1px 3px rgba(0,0,0,.04);">'
        + '<div style="font-size:12px;font-weight:800;letter-spacing:.04em;text-transform:uppercase;color:#64748B;">'
          + 'How the guides are doing</div>'
        + '<div style="display:flex;gap:18px;flex-wrap:wrap;margin-top:10px;">'
          + stat('Views (30 days)', t.views_30d || 0)
          + stat('Ratings', t.feedback_count || 0)
          + stat('Found helpful', pctText, pctCol)
        + '</div>'
        + (rows
            ? '<div style="margin-top:14px;">'
              + '<div style="font-size:11.5px;font-weight:800;letter-spacing:.04em;text-transform:uppercase;'
                + 'color:#64748B;margin-bottom:2px;">Most read</div>' + rows + '</div>'
            : '<div style="margin-top:12px;font-size:13px;color:#94A3B8;">'
              + 'No articles have been opened in the last 30 days.</div>')
        + (comments
            ? '<div style="margin-top:16px;background:#FEF2F2;border:1px solid #FECACA;border-radius:10px;padding:10px 13px;">'
              + '<div style="font-size:11.5px;font-weight:800;letter-spacing:.04em;text-transform:uppercase;'
                + 'color:#B91C1C;">What people said was missing</div>' + comments + '</div>'
            : (t.feedback_count
                ? ''
                : '<div style="margin-top:14px;font-size:12.5px;color:#64748B;line-height:1.5;">'
                  + 'Nobody has rated a guide yet. The 👍 / 👎 at the foot of each article feeds this, '
                  + 'and a 👎 now asks what was missing.</div>'))
        + '</div>';
    }

    function renderHomePanels() {
      Dom.clear(content);
      Dom.clear(toc);
      state.currentSlug = null;
      state.currentArticle = null;

      const home = Dom.el('div', { class: 'kt-help-home' });
      content.appendChild(home);

      home.appendChild(Dom.el('h2', { class: 'kt-help-home-h' }, '👋  Where to start'));
      home.appendChild(Dom.el('p', { class: 'kt-help-home-sub' }, 'Tap a topic below, search at the top, or ask our AI assistant anything.'));

      /* What the guides are actually doing — before the topic tiles, not after.
         Sat at the foot of the page first, which meant scrolling past twenty topic
         tiles to reach it; something you have to hunt for is something you stop
         checking. It only renders for the people who maintain the guides (the endpoint
         refuses everybody else), so it costs an educator or a parent nothing. */
      const fbPanel = Dom.el('div', { id: 'kt-help-feedback-panel' });
      home.appendChild(fbPanel);
      renderFeedbackPanel(fbPanel);

      if (Object.keys(state.categorized).length) home.appendChild(catTiles());

      if (state.featured.length) {
        home.appendChild(panelOfCards('⭐ Featured', state.featured));
      }
      if (state.recent.length) {
        home.appendChild(panelOfCards('🕘 Recently viewed', state.recent.slice(0, 6)));
      }
      if (state.popular.length) {
        home.appendChild(panelOfCards('🔥 Popular this month', state.popular));
      }

      // Welcome / quick-start card (redesigned)
      const qs = Dom.el('div', { class: 'kt-help-quickstart' });
      qs.appendChild(Dom.el('div', { class: 'kt-help-qs-icon' }, '📘'));
      const qsBody = Dom.el('div', { class: 'kt-help-qs-body' });
      qsBody.appendChild(Dom.el('div', { class: 'kt-help-qs-eyebrow' }, '👋 WELCOME'));
      qsBody.appendChild(Dom.el('h3', { class: 'kt-help-qs-h' }, 'New to KiddieTrac?'));
      qsBody.appendChild(Dom.el('p', { class: 'kt-help-qs-p' }, 'Start with the master roles & responsibilities guide to see who can do what — or browse the getting-started guides.'));
      const qsBtns = Dom.el('div', { class: 'kt-help-qs-btns' });
      const qsBtn = Dom.el('button', { class: 'kt-help-quickstart-btn', 'data-kt-iconized': '1' }, 'Roles & responsibilities  →');
      qsBtn.addEventListener('click', () => loadArticle('roles-and-responsibilities'));
      const qsBtn2 = Dom.el('button', { class: 'kt-help-quickstart-btn ghost', 'data-kt-iconized': '1' }, 'Getting started guides');
      qsBtn2.addEventListener('click', () => { if (state.categorized['Getting Started']) showCategory('Getting Started'); });
      qsBtns.appendChild(qsBtn);
      qsBtns.appendChild(qsBtn2);
      qsBody.appendChild(qsBtns);
      qs.appendChild(qsBody);
      home.appendChild(qs);
    }

    function panelOfCards(title, articles) {
      const panel = Dom.el('div', { class: 'kt-help-panel' });
      panel.appendChild(Dom.el('h3', { class: 'kt-help-panel-h' }, title));
      const grid = Dom.el('div', { class: 'kt-help-grid' });
      articles.forEach(a => {
        const slug = a.slug || a;
        const ttl = a.title || slug;
        const cat = a.category || '';
        const card = Dom.el('button', { class: 'kt-help-card' });
        if (cat) card.appendChild(Dom.el('div', { class: 'kt-help-card-cat' }, cat));
        card.appendChild(Dom.el('div', { class: 'kt-help-card-ttl' }, ttl));
        card.addEventListener('click', () => loadArticle(slug));
        grid.appendChild(card);
      });
      panel.appendChild(grid);
      return panel;
    }

    function renderSearchResults() {
      Dom.clear(content);
      Dom.clear(toc);
      const term = state.searchTerm;
      const matches = [];
      Object.entries(state.categorized).forEach(([cat, arts]) => {
        arts.forEach(a => {
          if (a.title.toLowerCase().includes(term) || cat.toLowerCase().includes(term)) {
            matches.push({ ...a, category: cat });
          }
        });
      });
      content.appendChild(Dom.el('div', { class: 'kt-help-search-head' },
        matches.length + ' result' + (matches.length === 1 ? '' : 's') + ' for "' + term + '"'));
      if (!matches.length) {
        const ask = Dom.el('button', { class: 'kt-help-ask-fallback' }, '✨ Ask the AI about "' + term + '" instead');
        ask.addEventListener('click', () => {
          showAskModal(term);
        });
        content.appendChild(ask);
        return;
      }
      const list = Dom.el('div', { class: 'kt-help-results' });
      matches.forEach(a => {
        const row = Dom.el('button', { class: 'kt-help-result' });
        row.appendChild(Dom.el('div', { class: 'kt-help-result-cat' }, a.category));
        row.appendChild(Dom.el('div', { class: 'kt-help-result-ttl' }, a.title));
        row.addEventListener('click', () => {
          // Clear search input
          searchInput.value = '';
          state.searchTerm = '';
          loadArticle(a.slug);
        });
        list.appendChild(row);
      });
      content.appendChild(list);
    }

    async function loadArticle(slug) {
      state.currentSlug = slug;
      Dom.clear(content);
      Dom.clear(toc);
      content.appendChild(Dom.el('p', { class: 'kt-help-loading' }, 'Loading article…'));

      try {
        const data = await Api.get('/help/' + slug);
        state.currentArticle = data.article;
        renderArticle(data.article);
        renderToc(data.article);
        // Track view
        Api.post('/help/' + slug + '/view').catch(() => {});
        // Save to recent
        const rec = state.recent.filter(r => (r.slug || r) !== slug);
        rec.unshift({ slug, title: data.article.title, category: data.article.category });
        state.recent = rec.slice(0, 10);
        localStorage.setItem('kt_help_recent', JSON.stringify(state.recent));
        // Update sidebar active state
        renderSidebar();
        // Update URL
        window.history.replaceState(null, '', '#help/' + slug);
        // Find category and expand it
        Object.entries(state.categorized).forEach(([cat, arts]) => {
          if (arts.some(a => a.slug === slug)) state.expandedCategory = cat;
        });
      } catch (e) {
        Dom.clear(content);
        content.appendChild(Dom.el('p', { class: 'kt-help-error' }, 'Could not load article: ' + e.message));
      }
    }

    function renderArticle(article) {
      Dom.clear(content);

      // Breadcrumb + actions row
      const top = Dom.el('div', { class: 'kt-help-article-top' });
      const crumb = Dom.el('div', { class: 'kt-help-crumb' });
      const homeLink = Dom.el('a', { href: '#help', class: 'kt-help-crumb-link' }, 'Help');
      homeLink.addEventListener('click', (ev) => { ev.preventDefault(); renderHomePanels(); window.history.replaceState(null, '', '#help'); });
      crumb.appendChild(homeLink);
      crumb.appendChild(Dom.el('span', { class: 'kt-help-crumb-sep' }, '›'));
      crumb.appendChild(Dom.el('span', { class: 'kt-help-crumb-cat' }, article.category));
      top.appendChild(crumb);

      const actions = Dom.el('div', { class: 'kt-help-article-actions' });
      const printBtn = Dom.el('button', { class: 'kt-help-action-btn', title: 'Print article' }, '🖨️');
      printBtn.addEventListener('click', () => printArticle(article));
      actions.appendChild(printBtn);

      const copyBtn = Dom.el('button', { class: 'kt-help-action-btn', title: 'Copy link' }, '🔗');
      copyBtn.addEventListener('click', () => {
        navigator.clipboard.writeText(location.origin + location.pathname + '#help/' + article.slug);
        copyBtn.textContent = '✓';
        setTimeout(() => copyBtn.textContent = '🔗', 1200);
      });
      actions.appendChild(copyBtn);
      top.appendChild(actions);
      content.appendChild(top);

      // Title
      content.appendChild(Dom.el('h1', { class: 'kt-help-article-title' }, article.title));

      /* The narrated tutorial for this article, when there is one (Training, 2026-10-01).
         Plays in the Training player; watching here counts towards Training progress. */
      if (article.training && window.KT && KT.Training && KT.Training.play) {
        const t = article.training;
        const mins = Math.max(1, Math.round((t.duration_sec || 0) / 60));
        const tut = Dom.el('button', {
          type: 'button', class: 'kt-help-tutorial', 'data-kt-iconized': '1',
          style: 'display:flex;align-items:center;gap:10px;width:100%;margin:4px 0 16px;padding:10px 14px;border:1px solid #BAE6FD;'
            + 'border-radius:12px;background:linear-gradient(135deg,#F0F9FF,#ECFEFF);cursor:pointer;text-align:left;font:inherit;',
        });
        tut.innerHTML = '<span style="flex:0 0 auto;width:34px;height:34px;border-radius:50%;background:#0E7C90;color:#fff;display:flex;align-items:center;justify-content:center;font-size:14px;">▶</span>'
          + '<span style="flex:1;min-width:0;"><span style="display:block;font-weight:800;color:#0C4A5A;font-size:14px;">Watch the tutorial</span>'
          + '<span style="display:block;color:#0E7490;font-size:12.5px;">' + mins + ' min · narrated walk-through'
          + (t.completed ? ' · ✓ watched' : '') + (t.status === 'draft' ? ' · DRAFT (only you can see this)' : '') + '</span></span>';
        tut.addEventListener('click', () => KT.Training.play(t));
        content.appendChild(tut);
      }

      // Markdown body (with ## headings → anchors for TOC)
      /* The reading style the help drawer uses (kt-contextual-help.js KT.helpReader, 2026-11-27): steps as cards,
         button names as chips, callouts, FAQ rows. The article's own leading "# Title" goes - it is the H1 above. */
      if (window.KT && KT.helpReader) { try { KT.helpReader.css(); } catch (e) {} }
      const reader = Dom.el('div', { class: 'kt-help-read' });
      const wrapper = Dom.el('div', { class: 'kt-help-markdown' });
      reader.appendChild(wrapper);
      wrapper.innerHTML = renderMarkdown(String(article.body || '').replace(/^\s*#\s+[^\n]*\n+/, ''));
      // Add IDs to h2/h3 for TOC anchors
      wrapper.querySelectorAll('h2, h3').forEach((h, i) => {
        h.id = 'h-' + slugify(h.textContent) + '-' + i;
      });
      content.appendChild(reader);
      try { wireInteractive(wrapper, article.slug); } catch (e) {}

      // Feedback widget
      const feedback = renderFeedbackWidget(article);
      content.appendChild(feedback);
    }

    function renderToc(article) {
      Dom.clear(toc);
      const headings = content.querySelectorAll('.kt-help-markdown h2, .kt-help-markdown h3');
      if (!headings.length) return;

      toc.appendChild(Dom.el('div', { class: 'kt-help-toc-title' }, 'On this page'));
      const list = Dom.el('div', { class: 'kt-help-toc-list' });
      headings.forEach(h => {
        const link = Dom.el('a', {
          href: '#' + h.id,
          class: 'kt-help-toc-link kt-help-toc-' + h.tagName.toLowerCase(),
        }, h.textContent);
        link.addEventListener('click', (ev) => {
          ev.preventDefault();
          h.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
        list.appendChild(link);
      });
      toc.appendChild(list);
    }

    function renderFeedbackWidget(article) {
      const wrap = Dom.el('div', { class: 'kt-help-feedback' });
      wrap.appendChild(Dom.el('div', { class: 'kt-help-feedback-q' }, 'Was this article helpful?'));
      const btns = Dom.el('div', { class: 'kt-help-feedback-btns' });
      const yes = Dom.el('button', { class: 'kt-help-fb-btn' }, '👍  Yes');
      const no = Dom.el('button', { class: 'kt-help-fb-btn' }, '👎  No');

      const thanks = (msg) => {
        Dom.clear(wrap);
        wrap.appendChild(Dom.el('div', { class: 'kt-help-feedback-thanks' }, msg));
      };

      /* A thumbs-down on its own says an article failed, and nothing about how.
         Every piece of feedback ever recorded here was a bare vote — the API has
         always accepted a `comment`, and the analytics endpoint singles out negative
         comments as the actionable ones, but nothing on screen ever asked. So ask,
         once, in one line, with an obvious way out. (Anthony, 2026-08-27)

         The vote is already saved by the time this appears: it posts on the click, and
         the comment updates that same row. Someone who types nothing and walks away is
         still counted. */
      function askWhy() {
        Dom.clear(wrap);
        wrap.appendChild(Dom.el('div', { class: 'kt-help-feedback-q' },
          'Sorry about that — what were you looking for?'));

        const box = Dom.el('textarea', {
          class: 'kt-help-fb-comment',
          rows: '2',
          maxlength: '1000',
          placeholder: 'It would help to know what was missing or unclear (optional).',
          style: 'width:100%;box-sizing:border-box;margin-top:8px;padding:8px 10px;'
               + 'border:1.5px solid #CBD5E1;border-radius:8px;font-family:inherit;'
               + 'font-size:13px;line-height:1.45;resize:vertical;',
        });
        wrap.appendChild(box);

        const row = Dom.el('div', { class: 'kt-help-feedback-btns', style: 'margin-top:8px;' });
        const send = Dom.el('button', { class: 'kt-help-fb-btn' }, 'Send');
        const skip = Dom.el('button', { class: 'kt-help-fb-btn' }, 'No thanks');

        send.addEventListener('click', async () => {
          const comment = String(box.value || '').trim();
          if (!comment) { thanks('🙏  Thanks for the feedback!'); return; }
          send.disabled = true; skip.disabled = true;
          try {
            await Api.post('/help/' + article.slug + '/feedback', { helpful: false, comment });
            thanks('🙏  Thank you — that tells us what to fix.');
          } catch (e) {
            // The vote is already recorded; only the note failed. Say so honestly
            // rather than pretending it sent.
            send.disabled = false; skip.disabled = false;
            thanks('🙏  Your feedback was recorded, but the note could not be sent.');
          }
        });
        skip.addEventListener('click', () => thanks('🙏  Thanks for the feedback!'));

        row.appendChild(send); row.appendChild(skip);
        wrap.appendChild(row);
        box.focus();
      }

      [yes, no].forEach((b, i) => {
        b.addEventListener('click', async () => {
          const helpful = (i === 0);
          yes.disabled = true; no.disabled = true;
          try {
            await Api.post('/help/' + article.slug + '/feedback', { helpful });
            if (helpful) { thanks('🙏  Thanks for the feedback!'); }
            else { askWhy(); }
          } catch (e) {
            yes.disabled = false; no.disabled = false;
          }
        });
        btns.appendChild(b);
      });
      wrap.appendChild(btns);
      return wrap;
    }

    function printArticle(article) {
      /* Keeps the portal alive. The w.print() below still opens the print dialog on
         a desktop; inside the app it is a no-op, as it already was — the web view
         has no window.print() — but the article is now readable and closable
         instead of replacing the portal. */
      const w = (window.KT && KT.docWindow)
        ? KT.docWindow({ title: article.title || 'Article', label: 'Help article' })
        : window.open('', 'print', 'width=900,height=700');
      const md = renderMarkdown(article.body);
      w.document.write(`<!DOCTYPE html><html><head><title>${article.title}</title>
        <style>
          body { font-family: -apple-system, BlinkMacSystemFont, sans-serif; max-width: 700px; margin: 40px auto; padding: 0 20px; color: #1F2937; line-height: 1.6; }
          h1 { color: #1F6080; border-bottom: 2px solid #1F6080; padding-bottom: 8px; }
          h2 { color: #1F6080; margin-top: 28px; }
          h3 { color: #1F2937; }
          code { background: #F3F4F6; padding: 2px 6px; border-radius: 4px; font-size: 0.9em; }
          table { border-collapse: collapse; margin: 16px 0; }
          th, td { border: 1px solid #E5E7EB; padding: 8px 12px; text-align: left; }
          th { background: #F9FAFB; }
          .meta { color: #6B7280; font-size: 12px; margin-bottom: 24px; }
          @media print { body { max-width: none; padding: 0; } }
        </style>
        </head><body>
        <div class="meta">KiddieTrac help guide · ${article.category} · ${article.slug}</div>
        <h1>${article.title}</h1>
        ${md}
        </body></html>`);
      w.document.close();
      setTimeout(() => w.print(), 300);
    }
  }

  // ─── Markdown renderer (same as v6) ─────────────────────────

  function slugify(t) {
    return t.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/(^-|-$)/g, '').slice(0, 50);
  }

  /* Is this slug one of the articles THIS reader is served? state.categorized is the
     role-filtered list the sidebar is built from, so it is the same answer the server
     would give. Unknown before the list has loaded, and the honest answer then is yes —
     a link that briefly works and then resolves is better than one silently flattened
     on a slow connection. */
  function visibleSlug(slug) {
    var cats = state && state.categorized;
    if (!cats) { return true; }
    for (var c in cats) {
      if (!Object.prototype.hasOwnProperty.call(cats, c)) { continue; }
      var list = cats[c] || [];
      for (var i = 0; i < list.length; i++) {
        if ((list[i].slug || list[i]) === slug) { return true; }
      }
    }
    return false;
  }

  /* The interactive half of the guides: checklists that remember, buttons that take
     you to the screen, screenshots you can zoom. */
  function wireInteractive(root, slug) {
    // Checklists — ticks remembered per article, in this browser only.
    var boxes = Array.prototype.slice.call(root.querySelectorAll('.kt-help-check input'));
    if (boxes.length) {
      var key = 'kt_help_ck_' + slug, saved = [];
      try { saved = JSON.parse(localStorage.getItem(key) || '[]'); } catch (e) {}
      var bar = document.createElement('div');
      bar.className = 'kt-help-progress';
      var paint = function () {
        var n = boxes.filter(function (b) { return b.checked; }).length;
        bar.innerHTML = '<div class="kt-help-progress-t">' + (n === boxes.length ? '🎉 All done' : n + ' of ' + boxes.length + ' done') + '</div>'
          + '<div class="kt-help-progress-bar"><span style="width:' + Math.round(100 * n / boxes.length) + '%"></span></div>';
      };
      boxes.forEach(function (b, i) {
        b.checked = saved.indexOf(i) !== -1;
        b.closest('li').classList.toggle('done', b.checked);
        b.addEventListener('change', function () {
          b.closest('li').classList.toggle('done', b.checked);
          var on = []; boxes.forEach(function (x, j) { if (x.checked) on.push(j); });
          try { localStorage.setItem(key, JSON.stringify(on)); } catch (e) {}
          paint();
        });
      });
      var firstList = boxes[0].closest('ul');
      if (firstList) { firstList.classList.add('kt-help-checklist'); firstList.parentNode.insertBefore(bar, firstList); }
      root.querySelectorAll('.kt-help-check').forEach(function (li) { var ul = li.closest('ul'); if (ul) ul.classList.add('kt-help-checklist'); });
      paint();
    }
    // Open / Show me buttons.
    root.querySelectorAll('.kt-help-go').forEach(function (b) {
      b.addEventListener('click', function () { window.KT.helpGo(b.getAttribute('data-go'), b.getAttribute('data-find') || ''); });
    });
    // Screenshots: tap to see them full size.
    root.querySelectorAll('img.kt-help-img').forEach(function (img) {
      img.addEventListener('click', function () {
        var ov = document.createElement('div');
        ov.className = 'kt-help-zoom';
        ov.innerHTML = '<img alt=""><div class="kt-help-zoom-x">✕</div>';
        ov.querySelector('img').src = img.src;
        ov.addEventListener('click', function () { ov.remove(); });
        document.body.appendChild(ov);
      });
    });
  }

  /* Open a screen and point at something on it. `find` is the visible text of the thing
     to ring; "Voice calls > Test message" clicks the element showing the first text
     (usually a tab) and then rings the second. Defined on KT, not inside the help
     screen, because it finishes its work on the screen it navigated to. */
  window.KT = window.KT || {};
  if (!window.KT.helpGo) {
    window.KT.helpGo = function (hash, find) {
      if (!document.getElementById('kt-help-ring-css')) {
        var st = document.createElement('style');
        st.id = 'kt-help-ring-css';
        st.textContent = '.kt-help-ring{position:fixed;z-index:2147483600;pointer-events:none;border:3px solid #F59E0B;border-radius:10px;'
          + 'box-shadow:0 0 0 4px rgba(245,158,11,.25),0 0 0 9999px rgba(15,23,42,.18);animation:ktHelpPulse 1.1s ease-in-out infinite;transition:all .15s;}'
          + '.kt-help-ring-tag{position:absolute;left:0;top:-30px;background:#F59E0B;color:#1F2937;font:800 12px/1 system-ui,sans-serif;padding:6px 9px;border-radius:7px;white-space:nowrap;}'
          + '@keyframes ktHelpPulse{0%,100%{box-shadow:0 0 0 4px rgba(245,158,11,.25),0 0 0 9999px rgba(15,23,42,.18)}50%{box-shadow:0 0 0 10px rgba(245,158,11,.10),0 0 0 9999px rgba(15,23,42,.18)}}';
        document.head.appendChild(st);
      }
      var toast = function (t) { try { if (window.KT.toast) window.KT.toast('📖', 'Help', t, '#1F6080'); } catch (e) {} };
      var target = String(hash || '').replace(/^#/, '');
      if (target && location.hash.replace(/^#/, '') !== target) { location.hash = target; }
      if (!find) { return; }
      var steps = String(find).split(/\s*>\s*/).filter(Boolean);

      function visible(el) {
        if (!el || !el.getClientRects().length) return false;
        var cs = getComputedStyle(el);
        return cs.visibility !== 'hidden' && cs.display !== 'none' && parseFloat(cs.opacity || '1') > 0.05;
      }
      // A translated screen shows the translated label (2026-11-05 i18n sweep): look for that first.
      function locate(text) {
        try {
          var I = window.KT && window.KT.i18n;
          var tr = I && I.locale() !== 'en' ? I.t(text) : text;
          if (tr && tr !== text) { var hit = locateText(tr); if (hit) return hit; }
        } catch (e) {}
        return locateText(text);
      }
      function locateText(text) {
        var t = text.toLowerCase(), best = null, bestLen = 1e9;
        var scope = document.getElementById('appMain') || document.body;
        var nodes = scope.querySelectorAll('button,a,[role="tab"],label,th,h1,h2,h3,h4,summary,input,select,textarea,span,div,td,li');
        for (var i = 0; i < nodes.length; i++) {
          var el = nodes[i];
          // Never match the guide itself: straight after the hash change the help
          // article is still on screen, and it names the very things it points at.
          if (el.closest('.kt-help-markdown, .kt-help-content, .kt-help-go')) continue;
          var own = ((el.getAttribute('placeholder') || '') + ' ' + (el.getAttribute('aria-label') || '') + ' ' + (el.getAttribute('title') || '')).toLowerCase();
          var txt = (el.textContent || '').replace(/\s+/g, ' ').trim().toLowerCase();
          if ((txt.indexOf(t) === -1 && own.indexOf(t) === -1) || !visible(el)) continue;
          var len = txt.length + (/^(BUTTON|A|INPUT|SELECT|TEXTAREA|LABEL|TH|SUMMARY)$/.test(el.tagName) ? 0 : 40);
          if (len < bestLen) { best = el; bestLen = len; }
        }
        return best;
      }
      function ring(el, label) {
        var old = document.querySelectorAll('.kt-help-ring'); old.forEach(function (o) { o.remove(); });
        try { el.scrollIntoView({ block: 'center', behavior: 'auto' }); } catch (e) {}
        var box = document.createElement('div');
        box.className = 'kt-help-ring';
        box.innerHTML = '<span class="kt-help-ring-tag">👉 ' + String(label).replace(/[<>&]/g, '') + '</span>';
        document.body.appendChild(box);
        var place = function () {
          var r = el.getBoundingClientRect();
          box.style.left = (r.left - 6) + 'px'; box.style.top = (r.top - 6) + 'px';
          box.style.width = (r.width + 12) + 'px'; box.style.height = (r.height + 12) + 'px';
        };
        place();
        var tick = setInterval(place, 120);
        var done = function () { clearInterval(tick); box.remove(); document.removeEventListener('pointerdown', done, true); };
        setTimeout(function () { document.addEventListener('pointerdown', done, true); }, 300);
        setTimeout(done, 9000);
      }
      var started = Date.now(), i = 0;
      (function step() {
        // Wait for the target screen to replace the help screen before looking.
        if (document.querySelector('.kt-help-markdown') && Date.now() - started < 9000) { return setTimeout(step, 250); }
        var el = locate(steps[i]);
        if (!el) {
          if (Date.now() - started < 9000) { return setTimeout(step, 300); }
          return toast('Could not find "' + steps[i] + '" on this screen. It may be on another tab or need a permission you do not have.');
        }
        if (i < steps.length - 1) {
          try { el.click(); } catch (e) {}
          i++; started = Date.now();
          return setTimeout(step, 450);
        }
        ring(el, steps[i]);
      })();
    };
  }

  /* SOFT WRAPS (2026-11-27, the help reader): a line that starts no block of its own continues the line above, as
     in any markdown. Before, every source line break printed as <br> and a wrapped step broke its list. */
  function unwrapMarkdown(md) {
    var BLOCK = /^\s*(?:[-*+] |\d+\. |#|&gt;|>|\||\?\?\? |!\[|\[\[|<|```)/;
    var out = [];
    String(md || '').replace(/\r\n/g, '\n').split('\n').forEach(function (line) {
      var prev = out.length ? out[out.length - 1] : '';
      if (line.trim() && prev.trim() && !BLOCK.test(line) && !/^\s*(?:#|\||\?\?\? |```)/.test(prev) && !/ {2}$/.test(prev)) {
        out[out.length - 1] = prev.replace(/\s+$/, '') + ' ' + line.trim();
      } else {
        out.push(line);
      }
    });
    return out.join('\n');
  }

  function renderMarkdown(md) {
    let html = unwrapMarkdown(md);
    html = html.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

    html = html.replace(/(\|.+\|\n\|[-:| ]+\|\n(?:\|.+\|\n?)+)/g, (match) => {
      const lines = match.trim().split('\n');
      const header = lines[0].split('|').map(c => c.trim()).filter(c => c);
      const rows = lines.slice(2).map(line => line.split('|').map(c => c.trim()).filter(c => c));
      let t = '<table><thead><tr>';
      header.forEach(h => t += `<th>${h}</th>`);
      t += '</tr></thead><tbody>';
      rows.forEach(row => {
        t += '<tr>';
        row.forEach(c => t += `<td>${c}</td>`);
        t += '</tr>';
      });
      t += '</tbody></table>';
      return t;
    });

    /* INTERACTIVE GUIDES (2026-09-29). Anthony: "add visuals to help and guides with
       images etc and make it interactive". Syntax an article can use:
         ??? Question? | Answer            tap-to-expand Q&A
         - [ ] Step                        a checklist the reader ticks (remembered)
         [[open: #hash | Label]]           a button that opens that screen
         [[show: #hash @ Text | Label]]    opens it and rings the element showing Text;
                                           "@ Tab > Text" clicks the tab first
         > **Tip:** / **Note:** / **Important:**   coloured callouts
         ![Caption](url)                   a captioned screenshot; tap to zoom
       Wired up after render by wireInteractive(); the ring itself is KT.helpGo, which
       outlives this screen because it runs on the screen being shown. */
    html = html.replace(/^\?\?\? (.+?) \| (.+)$/gm, '<details class="kt-help-qa"><summary>$1</summary><div class="kt-help-qa-a">$2</div></details>');
    html = html.replace(/^- \[( |x|X)\] (.+)$/gm, '<li class="kt-help-check"><label><input type="checkbox"><span>$2</span></label></li>');

    html = html.replace(/^### (.+)$/gm, '<h3>$1</h3>');
    html = html.replace(/^## (.+)$/gm, '<h2>$1</h2>');
    html = html.replace(/^# (.+)$/gm, '<h1>$1</h1>');
    html = html.replace(/^&gt; (.+)$/gm, '<blockquote>$1</blockquote>');
    html = html.replace(/<\/blockquote>\n<blockquote>/g, '<br>');
    /* CALLOUTS BY EMOJI (2026-11-27, the help reader): "> 💡 ..." tip, "> ℹ️ ..." note, "> ⚠️ ..." caution - the same in
       every language, so a translator never has to keep a keyword. Caution/Warning words work like Important. */
    html = html.replace(/<blockquote>(💡|ℹ️?|⚠️?)\s*/g, function (m, ic) {
      var kind = ic === '💡' ? 'tip' : (ic.charAt(0) === 'ℹ' ? 'note' : 'important');
      return '<blockquote class="kt-help-callout kt-help-callout-' + kind + '"><span class="kt-help-callout-ic" aria-hidden="true">' + ic + '</span> ';
    });
    html = html.replace(/<blockquote>\*\*(Caution|Warning|Attention|Avertissement|Precaución|Advertencia|\u091a\u0947\u0924\u093e\u0935\u0928\u0940|\u0938\u093e\u0935\u0927\u093e\u0928)(\s*):\*\*/g, '<blockquote class="kt-help-callout kt-help-callout-important"><strong>⚠️ $1$2:</strong>');
    // Translated articles name the callout in their own language (2026-11-05 i18n sweep).
    var CALLOUT_WORDS = { Tip: 'Tip', Note: 'Note', Important: 'Important', Astuce: 'Tip', Remarque: 'Note',
      Consejo: 'Tip', Nota: 'Note', Importante: 'Important', '\u0938\u0941\u091d\u093e\u0935': 'Tip',
      '\u091f\u093f\u092a\u094d\u092a\u0923\u0940': 'Note', '\u092e\u0939\u0924\u094d\u0935\u092a\u0942\u0930\u094d\u0923': 'Important' };
    html = html.replace(/<blockquote>\*\*(Tip|Note|Important|Astuce|Remarque|Consejo|Nota|Importante|\u0938\u0941\u091d\u093e\u0935|\u091f\u093f\u092a\u094d\u092a\u0923\u0940|\u092e\u0939\u0924\u094d\u0935\u092a\u0942\u0930\u094d\u0923)(\s*):\*\*/g, function (m, word, sp) {
      var kind = CALLOUT_WORDS[word];
      var ic = { Tip: '💡', Note: 'ℹ️', Important: '⚠️' }[kind];
      return '<blockquote class="kt-help-callout kt-help-callout-' + kind.toLowerCase() + '"><strong>' + ic + ' ' + word + sp + ':</strong>';
    });
    html = html.replace(/`([^`]+)`/g, '<code>$1</code>');
    html = html.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
    html = html.replace(/\*([^*]+)\*/g, '<em>$1</em>');
    // Images — MUST run before the inline-link rule so ![alt](src) isn't caught
    // by the [text](url) matcher. Used for annotated screenshots in guides.
    html = html.replace(/!\[([^\]]*)\]\(([^)]+)\)/g, function (m, alt, src) {
      return '<figure class="kt-help-fig"><img src="' + src + '" alt="' + alt.replace(/"/g, '&quot;') + '" class="kt-help-img" loading="lazy">'
        + (alt ? '<figcaption>' + alt + '</figcaption>' : '') + '</figure>';
    });
    // [[open: #hash | Label]] and [[show: #hash @ Text > Text | Label]] — before the wiki rule.
    html = html.replace(/\[\[(open|show):\s*([^\]]+?)\]\]/g, function (m, kind, inner) {
      var parts = inner.split(/\s*\|\s*/);
      var target = parts[0], label = parts[1] || '';
      var hash = target, find = '';
      if (kind === 'show' && target.indexOf('@') !== -1) {
        hash = target.slice(0, target.indexOf('@')).trim();
        find = target.slice(target.indexOf('@') + 1).trim();
      }
      hash = hash.trim().replace(/^#/, '');
      var q = function (v) { return String(v).replace(/"/g, '&quot;'); };
      return '<button type="button" class="kt-help-go kt-help-go-' + kind + '" data-kt-iconized="1" data-go="' + q(hash) + '"'
        + (find ? ' data-find="' + q(find) + '"' : '') + '>' + (kind === 'show' ? '👉 ' : '▶ ')
        + (label || (kind === 'show' ? 'Show me' : 'Open')) + '</button>';
    });
    html = html.replace(/\[\[([^\]]+)\]\]/g, '<a href="#help/$1" class="kt-help-wiki">$1</a>');
    /* ANOTHER GUIDE IS NOT A WEBSITE.

       Every link was rendered as href="<target>" target="_blank", which is right for
       https://… and wrong for the way guides refer to each other: `[Refunds](refunds)`
       became a relative link, so clicking it opened app.kiddietrac.com/refunds in a new
       tab and 404'd. Three cross-references in the corpus had been dead since they were
       written, and nothing about them looked broken until somebody clicked one.

       A target with no scheme, no slash and no dot is a slug in this library — the same
       thing [[wiki-style]] links already resolve to. It opens in place, keeping the
       reader inside Help, and keeps whatever readable label the author wrote rather than
       showing them a raw slug. Anything else is still an outside link in a new tab. */
    html = html.replace(/\[([^\]]+)\]\(([^)]+)\)/g, function (m, text, href) {
      if (/^[a-z0-9][a-z0-9-]*$/i.test(href)) {
        /* A LINK THE READER CANNOT FOLLOW IS WORSE THAN NO LINK.

           Agency admins, centre directors and auditors all read the `director` library,
           and articles inside it are narrowed further by a `roles:` tag — so a guide can
           quite correctly reference one that this particular reader is not served. The
           reference is still worth making: a director should know the carrier settings
           exist even though an agency admin fills them in.

           So the SENTENCE survives and only the link is dropped. The alternative is
           either a dead link or writing every cross-reference for the least-privileged
           reader, which makes the guides worse for everybody. */
        if (!visibleSlug(href)) { return text; }
        return '<a href="#help/' + href + '" class="kt-help-wiki">' + text + '</a>';
      }
      return '<a href="' + href + '" target="_blank" rel="noopener">' + text + '</a>';
    });
    html = html.replace(/^- (.+)$/gm, '<li>$1</li>');
    html = html.replace(/(<li[^>]*>.*<\/li>(?:\n<li[^>]*>.*<\/li>)*)/g, '<ul>$1</ul>');
    html = html.replace(/^\d+\. (.+)$/gm, '<oli>$1</oli>');
    html = html.replace(/(<oli>.*<\/oli>(?:\n<oli>.*<\/oli>)*)/g, '<ol>$1</ol>');
    html = html.replace(/<oli>/g, '<li>').replace(/<\/oli>/g, '</li>');
    html = html.split(/\n\n+/).map(block => {
      if (block.match(/^<(h\d|ul|ol|table|blockquote|details|figure|div)/)) return block;
      if (block.trim() === '') return '';
      return '<p>' + block.replace(/\n/g, '<br>') + '</p>';
    }).join('\n');
    return html;
  }

  // ─── AI Ask Modal (compact) ─────────────────────────────────

  /* ─── THE ASSISTANT (2026-10-28, Anthony: "ai assistance popup in the top bar of the portal the pop up doesnt look
     good - can you redesign?"). Was a wide generic modal: one textarea, one purple button, one answer box. Now a
     panel - docked on the right on a computer, a full-height sheet on a phone - that reads like a conversation:
     a greeting, questions to tap for this person's role, the answers as chat bubbles with simple formatting and
     links to the help articles they came from, a typing indicator, Enter to send. Same server (POST /help/ask:
     every help article + the person's role), same entry point (KT.showAskModal(prefill)) for the top bar 🤖, the
     floating ✨ and Help search. The conversation stays while the page is open. ─── */
  var askLog = [];   // [{who:'me'|'ai', text, sources?}] kept while the page is open
  function askRole() {
    try {
      var u = JSON.parse(sessionStorage.getItem('kt_user') || localStorage.getItem('kt_user') || '{}') || {};
      var r = (Array.isArray(u.roles) ? u.roles : []).concat(u.primary_role ? [u.primary_role] : []);
      if (r.indexOf('guardian') > -1 && !r.some(function (x) { return /admin|director|educator|home_visitor/.test(x); })) return 'parent';
      return 'staff';
    } catch (e) { return 'staff'; }
  }
  var ASK_SUGGEST = {
    staff: ['How do I add a new family?', 'How do I check a child in or out?', 'How do I send an announcement?', 'How do I record an incident?', 'How do I fix a missed clock-out?'],
    parent: ['How do I report an absence?', 'How do I pay an invoice?', 'How do I message my child’s educator?', 'Where do I see today’s photos?'],
  };
  function askEsc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  /* Just enough markdown for the answers: **bold**, bullet and numbered lists, paragraphs. Escaped first. */
  function askFormat(t) {
    var lines = askEsc(t).split(/\n/), out = '', list = null;
    var inline = function (s) { return s.replace(/\*\*(.+?)\*\*/g, '<b>$1</b>').replace(/`([^`]+)`/g, '<code>$1</code>'); };
    var close = function () { if (list) { out += '</' + list + '>'; list = null; } };
    lines.forEach(function (ln) {
      var m;
      if ((m = /^\s*[-*•]\s+(.*)$/.exec(ln))) { if (list !== 'ul') { close(); out += '<ul>'; list = 'ul'; } out += '<li>' + inline(m[1]) + '</li>'; }
      else if ((m = /^\s*\d+[.)]\s+(.*)$/.exec(ln))) { if (list !== 'ol') { close(); out += '<ol>'; list = 'ol'; } out += '<li>' + inline(m[1]) + '</li>'; }
      else if (!ln.trim()) { close(); }
      else { close(); out += '<p>' + inline(ln) + '</p>'; }
    });
    close();
    return out;
  }
  function askCss() {
    if (document.getElementById('kt-ask-css')) return;
    var s = document.createElement('style');
    s.id = 'kt-ask-css';
    s.textContent = ''
      + '#kt-ask{position:fixed;z-index:100040;top:12px;right:12px;bottom:12px;width:min(430px,calc(100vw - 24px));display:flex;flex-direction:column;'
      +   'background:#fff;border-radius:20px;box-shadow:0 24px 60px -18px rgba(15,23,42,.45),0 0 0 1px rgba(15,23,42,.06);overflow:hidden;'
      +   'transform:translateX(24px);opacity:0;transition:transform .22s ease,opacity .22s ease;font-family:inherit;}'
      + '#kt-ask.kt-ask-in{transform:none;opacity:1;}'
      + '#kt-ask-scrim{position:fixed;inset:0;z-index:100039;background:rgba(15,23,42,.18);opacity:0;transition:opacity .2s;}'
      + '#kt-ask-scrim.kt-ask-in{opacity:1;}'
      + '.kt-ask-head{padding:16px 16px 14px;color:#fff;background:linear-gradient(135deg,#0B2545 0%,#1F6080 55%,#7C3AED 100%);display:flex;align-items:center;gap:12px;}'
      + '.kt-ask-av{width:42px;height:42px;border-radius:14px;background:rgba(255,255,255,.16);display:flex;align-items:center;justify-content:center;font-size:22px;flex:0 0 auto;box-shadow:inset 0 0 0 1px rgba(255,255,255,.25);}'
      + '.kt-ask-t{font-weight:800;font-size:16px;line-height:1.2;}'
      + '.kt-ask-s{font-size:12px;opacity:.85;margin-top:2px;display:flex;align-items:center;gap:6px;}'
      + '.kt-ask-dot{width:7px;height:7px;border-radius:50%;background:#4ADE80;box-shadow:0 0 0 3px rgba(74,222,128,.25);}'
      + '.kt-ask-x{margin-left:auto;width:34px;height:34px;border-radius:10px;border:0;background:rgba(255,255,255,.14);color:#fff;font-size:18px;cursor:pointer;}'
      + '.kt-ask-x:hover{background:rgba(255,255,255,.26);}'
      + '.kt-ask-feed{flex:1;overflow:auto;padding:16px;background:#F8FAFC;display:flex;flex-direction:column;gap:10px;overscroll-behavior:contain;}'
      + '.kt-ask-b{max-width:88%;padding:10px 13px;border-radius:16px;font-size:14px;line-height:1.55;word-wrap:break-word;}'
      + '.kt-ask-b p{margin:0 0 6px;}.kt-ask-b p:last-child{margin:0;}.kt-ask-b ul,.kt-ask-b ol{margin:4px 0 6px;padding-left:20px;}.kt-ask-b li{margin:2px 0;}'
      + '.kt-ask-b code{background:rgba(15,23,42,.06);padding:1px 5px;border-radius:5px;font-size:12.5px;}'
      + '.kt-ask-ai{align-self:flex-start;background:#fff;color:#1E293B;border:1px solid #E2E8F0;border-bottom-left-radius:6px;box-shadow:0 2px 6px -4px rgba(15,23,42,.2);}'
      + '.kt-ask-me{align-self:flex-end;background:linear-gradient(135deg,#1F6080,#2D7BA8);color:#fff;border-bottom-right-radius:6px;}'
      + '.kt-ask-src{margin-top:8px;padding-top:8px;border-top:1px dashed #E2E8F0;display:flex;flex-wrap:wrap;gap:6px;}'
      + '.kt-ask-src a{font-size:12px;font-weight:700;color:#1F6080;background:#EFF6FB;border-radius:999px;padding:3px 10px;text-decoration:none;}'
      + '.kt-ask-src a:hover{background:#DCEEF7;}'
      + '.kt-ask-chips{display:flex;flex-wrap:wrap;gap:6px;margin-top:2px;}'
      + '.kt-ask-chip{border:1px solid #DDD6FE;background:#fff;color:#5B21B6;border-radius:999px;padding:6px 11px;font-size:12.5px;font-weight:600;cursor:pointer;text-align:left;}'
      + '.kt-ask-chip:hover{background:#F5F3FF;}'
      + '.kt-ask-typing{align-self:flex-start;display:flex;gap:4px;padding:12px 14px;background:#fff;border:1px solid #E2E8F0;border-radius:16px;border-bottom-left-radius:6px;}'
      + '.kt-ask-typing i{width:7px;height:7px;border-radius:50%;background:#94A3B8;animation:ktAskDot 1s infinite ease-in-out;}'
      + '.kt-ask-typing i:nth-child(2){animation-delay:.15s}.kt-ask-typing i:nth-child(3){animation-delay:.3s}'
      + '@keyframes ktAskDot{0%,80%,100%{opacity:.3;transform:translateY(0)}40%{opacity:1;transform:translateY(-3px)}}'
      + '.kt-ask-foot{padding:10px 12px 12px;border-top:1px solid #EEF2F6;background:#fff;}'
      + '.kt-ask-row{display:flex;align-items:flex-end;gap:8px;background:#F1F5F9;border-radius:16px;padding:6px 6px 6px 12px;}'
      + '.kt-ask-row:focus-within{box-shadow:0 0 0 2px #C7D2FE;background:#fff;}'
      + '.kt-ask-field{flex:1;border:0 !important;background:transparent !important;resize:none;font:inherit;font-size:14.5px;line-height:1.45;max-height:120px;min-height:22px !important;height:auto !important;padding:6px 0 !important;outline:none;color:#0F172A;box-shadow:none !important;}'
      + '.kt-ask-go{width:38px;height:38px;flex:0 0 auto;border-radius:12px;border:0;background:linear-gradient(135deg,#7C3AED,#1F6080);color:#fff;font-size:17px;cursor:pointer;}'
      + '.kt-ask-go:disabled{opacity:.45;cursor:default;}'
      + '.kt-ask-note{font-size:11px;color:#94A3B8;margin:7px 4px 0;display:flex;justify-content:space-between;gap:8px;}'
      + '.kt-ask-note a{color:#64748B;font-weight:700;text-decoration:none;cursor:pointer;}'
      + '@media (max-width:600px){#kt-ask{top:0;right:0;bottom:0;left:0;width:100%;border-radius:0;transform:translateY(16px);}'
      +   '#kt-ask .kt-ask-head{padding-top:calc(14px + var(--kt-safe-top, env(safe-area-inset-top,0px)));}'
      +   '#kt-ask .kt-ask-foot{padding-bottom:calc(12px + var(--kt-safe-bottom, env(safe-area-inset-bottom,0px)));}'
      +   '#kt-ask .kt-ask-field{font-size:16px;}}';
    document.head.appendChild(s);
  }
  function closeAsk() {
    var p = document.getElementById('kt-ask'), sc = document.getElementById('kt-ask-scrim');
    if (p) { p.classList.remove('kt-ask-in'); setTimeout(function () { if (p.parentNode) p.parentNode.removeChild(p); }, 220); }
    if (sc) { sc.classList.remove('kt-ask-in'); setTimeout(function () { if (sc.parentNode) sc.parentNode.removeChild(sc); }, 220); }
    document.removeEventListener('keydown', askKey, true);
  }
  function askKey(e) { if (e.key === 'Escape') { e.stopPropagation(); closeAsk(); } }

  function showAskModal(prefill) {
    askCss();
    var open0 = document.getElementById('kt-ask');
    if (open0) { var ex = open0.querySelector('.kt-ask-field'); if (ex) ex.focus(); if (typeof prefill === 'string' && prefill.trim() && open0.__ask) open0.__ask(prefill.trim()); return; }
    var role = askRole();
    var scrim = document.createElement('div'); scrim.id = 'kt-ask-scrim';
    scrim.addEventListener('click', closeAsk);
    var p = document.createElement('div');
    p.id = 'kt-ask';
    p.setAttribute('role', 'dialog'); p.setAttribute('aria-label', 'KiddieTrac Assistant');
    p.setAttribute('data-no-modal-guard', '1'); p.setAttribute('data-kt-own-head', '1');
    p.innerHTML = '<div class="kt-ask-head"><div class="kt-ask-av">🤖</div><div><div class="kt-ask-t">KiddieTrac Assistant</div>'
      + '<div class="kt-ask-s"><span class="kt-ask-dot"></span>Answers from the KiddieTrac help guides</div></div>'
      + '<button type="button" class="kt-ask-x" aria-label="Close" data-kt-iconized="1" data-kt-btn-free="1">✕</button></div>'
      + '<div class="kt-ask-feed" aria-live="polite"></div>'
      + '<div class="kt-ask-foot"><div class="kt-ask-row"><textarea class="kt-ask-field" rows="1" placeholder="Ask anything about KiddieTrac…" data-kt-tall="1" data-kt-nofit="1"></textarea>'
      + '<button type="button" class="kt-ask-go" aria-label="Send" data-kt-iconized="1" data-kt-btn-free="1">➤</button></div>'
      + '<div class="kt-ask-note"><span>AI can make mistakes — check the linked guide.</span><a data-ask-clear>New chat</a></div></div>';
    document.body.appendChild(scrim);
    document.body.appendChild(p);
    requestAnimationFrame(function () { p.classList.add('kt-ask-in'); scrim.classList.add('kt-ask-in'); });
    document.addEventListener('keydown', askKey, true);

    var feed = p.querySelector('.kt-ask-feed'), input = p.querySelector('.kt-ask-field'), go = p.querySelector('.kt-ask-go');
    var busy = false;
    var scroll = function () { feed.scrollTop = feed.scrollHeight; };
    var bubble = function (m) {
      var b = document.createElement('div');
      b.className = 'kt-ask-b ' + (m.who === 'me' ? 'kt-ask-me' : 'kt-ask-ai');
      b.innerHTML = m.who === 'me' ? askEsc(m.text).replace(/\n/g, '<br>') : askFormat(m.text);
      if (m.sources && m.sources.length) {
        var src = document.createElement('div'); src.className = 'kt-ask-src';
        m.sources.slice(0, 4).forEach(function (sl) {
          /* {slug, title} from /help/ask (a bare slug is still accepted). */
          var slug = (sl && typeof sl === 'object') ? sl.slug : sl;
          var title = (sl && typeof sl === 'object' && sl.title) ? sl.title : String(slug || '').replace(/[-_]+/g, ' ').replace(/^\w/, function (c) { return c.toUpperCase(); });
          if (!slug) return;
          var a = document.createElement('a'); a.href = '#help/' + slug;
          a.textContent = '📖 ' + title;
          a.addEventListener('click', closeAsk);
          src.appendChild(a);
        });
        b.appendChild(src);
      }
      feed.appendChild(b);
    };
    var greet = function () {
      feed.innerHTML = '';
      bubble({ who: 'ai', text: 'Hi! I can help you find your way around KiddieTrac. Ask me how to do something, or pick a question below.' });
      var chips = document.createElement('div'); chips.className = 'kt-ask-chips';
      ASK_SUGGEST[role].forEach(function (q) {
        var c = document.createElement('button'); c.type = 'button'; c.className = 'kt-ask-chip';
        c.setAttribute('data-kt-iconized', '1'); c.setAttribute('data-kt-btn-free', '1');
        c.textContent = q; c.addEventListener('click', function () { ask(q); });
        chips.appendChild(c);
      });
      feed.appendChild(chips);
    };
    var render = function () { greet(); askLog.forEach(bubble); scroll(); };
    var grow = function () { input.style.setProperty('height', 'auto', 'important'); input.style.setProperty('height', Math.min(120, input.scrollHeight) + 'px', 'important'); go.disabled = busy || !input.value.trim(); };

    async function ask(q) {
      if (busy || !q) return;
      busy = true; go.disabled = true;
      var chips = feed.querySelector('.kt-ask-chips'); if (chips) chips.remove();
      askLog.push({ who: 'me', text: q }); bubble({ who: 'me', text: q });
      input.value = ''; grow();
      var typing = document.createElement('div'); typing.className = 'kt-ask-typing'; typing.innerHTML = '<i></i><i></i><i></i>';
      feed.appendChild(typing); scroll();
      var m;
      try {
        var r = await Api.post('/help/ask', { question: q.slice(0, 500) });
        m = { who: 'ai', text: (r && r.answer) || 'I couldn’t find an answer to that. Try asking it another way, or browse Help & guides.', sources: (r && !r.error && r.sources) || [] };
      } catch (e) {
        m = { who: 'ai', text: 'I can’t answer right now. You can still browse **Help & guides** from the menu.' };
      }
      typing.remove();
      askLog.push(m); bubble(m); scroll();
      busy = false; grow(); input.focus();
    }
    p.__ask = ask;

    p.querySelector('.kt-ask-x').addEventListener('click', closeAsk);
    p.querySelector('[data-ask-clear]').addEventListener('click', function () { askLog = []; render(); input.focus(); });
    go.addEventListener('click', function () { ask(input.value.trim()); });
    input.addEventListener('input', grow);
    input.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); ask(input.value.trim()); } });
    render(); grow();
    setTimeout(function () { input.focus(); }, 120);
    if (typeof prefill === 'string' && prefill.trim()) ask(prefill.trim());
  }

  // ─── Floating help button ──────────────────────────────────

  function injectFloatingHelpButton() {
    if (document.getElementById('kt-floating-help')) return;
    const btn = document.createElement('button');
    btn.id = 'kt-floating-help';
    btn.title = 'Ask a question';
    btn.innerHTML = '✨';
    btn.style.cssText = `
      position: fixed; bottom: 24px; right: 24px; z-index: 9000;
      width: 56px; height: 56px; border-radius: 28px;
      background: linear-gradient(135deg, #1F6080 0%, #2c7894 100%);
      color: white; border: none; font-size: 24px; cursor: pointer;
      box-shadow: 0 8px 20px rgba(31, 96, 128, 0.45);
      transition: transform 0.15s;
    `;
    btn.addEventListener('mouseenter', () => btn.style.transform = 'scale(1.08)');
    btn.addEventListener('mouseleave', () => btn.style.transform = 'scale(1)');
    btn.addEventListener('click', () => showAskModal());
    document.body.appendChild(btn);
  }

  function injectStyles() {
    if (document.getElementById('kt-help-v22p68-styles')) return;
    const style = document.createElement('style');
    style.id = 'kt-help-v22p68-styles';
    style.textContent = `
      .kt-help-wrap { max-width: 1800px; margin: 0 auto; padding: 24px; }
      .kt-help-hero { display: flex; justify-content: space-between; align-items: flex-end; margin-bottom: 20px; padding: 24px 28px; background: linear-gradient(135deg, #1F6080 0%, #2D7BA8 60%, #4A90B8 100%); color: white; border-radius: 20px; box-shadow: 0 6px 24px rgba(31, 96, 128, 0.18); }
      .kt-help-title { margin: 0 0 6px; font-size: 30px; font-weight: 800; }
      .kt-help-sub { margin: 0; opacity: 0.92; font-size: 14px; }
      .kt-help-actions { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin: 0 0 18px; }
      .kt-help-ask-btn { background: #1F6080; color: #fff; border: 0; padding: 10px 20px; border-radius: 24px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 8px; font-size: 14px; transition: filter 0.15s; }
      .kt-help-ask-btn:hover { filter: brightness(1.08); }

      /* v22p70: search now lives inside sidebar */
      .kt-help-search-box { margin-bottom: 14px; padding-bottom: 14px; border-bottom: 1px solid #E5E7EB; display: flex; align-items: center; gap: 8px; }
      .kt-help-search { width: 100%; padding: 10px 14px; border: 1.5px solid #E5E7EB; border-radius: 10px; font-size: 14px; font-family: inherit; background: white; transition: border-color 0.15s, box-shadow 0.15s; box-sizing: border-box; }
      .kt-help-search:focus { outline: none; border-color: #1F6080; box-shadow: 0 0 0 3px rgba(31, 96, 128, 0.12); }
      /* v22p71: sidebar collapse toggle */
      .kt-help-collapse-btn { flex: 0 0 auto; width: 30px; height: 36px; border: 1.5px solid #E5E7EB; border-radius: 8px; background: white; cursor: pointer; color: #4B5563; font-size: 12px; font-weight: 700; transition: all 0.12s; }
      .kt-help-collapse-btn:hover { background: #1F6080; color: white; border-color: #1F6080; }

      .kt-help-mobile-select { display: none; width: 100%; padding: 12px; border: 2px solid #E5E7EB; border-radius: 10px; font-size: 14px; margin-bottom: 16px; }

      .kt-help-layout { display: grid; grid-template-columns: 280px 1fr 220px; gap: 24px; align-items: flex-start; transition: grid-template-columns 0.2s ease; }
      /* v22p71: collapsed sidebar — hide topic list, keep a slim re-open rail */
      .kt-help-layout.kt-help-sidebar-collapsed { grid-template-columns: 0 1fr 220px; }
      .kt-help-layout.kt-help-sidebar-collapsed .kt-help-sidebar { padding: 0; overflow: visible; background: transparent; }
      .kt-help-layout.kt-help-sidebar-collapsed .kt-help-sidebar > * { display: none; }
      .kt-help-layout.kt-help-sidebar-collapsed .kt-help-sidebar > .kt-help-search-box { display: flex; position: absolute; }
      .kt-help-layout.kt-help-sidebar-collapsed .kt-help-search-box { border: none; padding: 0; margin: 0; }
      .kt-help-layout.kt-help-sidebar-collapsed .kt-help-search-box > .kt-help-search { display: none; }
      .kt-help-layout.kt-help-sidebar-collapsed .kt-help-collapse-btn { display: block; }

      .kt-help-sidebar { background: #F9FAFB; padding: 16px; border-radius: 14px; position: sticky; top: 150px; max-height: calc(100vh - 180px); overflow-y: auto; }
      .kt-help-pills { display: flex; flex-wrap: wrap; gap: 6px; padding-bottom: 12px; border-bottom: 1px solid #E5E7EB; margin-bottom: 12px; }
      .kt-help-pill { background: white; border: 1px solid #E5E7EB; border-radius: 16px; padding: 6px 12px; font-size: 11px; font-weight: 600; cursor: pointer; color: #4B5563; transition: all 0.12s; }
      .kt-help-pill:hover { background: #F3F4F6; }
      .kt-help-pill.is-active { background: #1F6080; color: white; border-color: #1F6080; }

      .kt-help-accordion { margin-bottom: 6px; }
      .kt-help-accordion-head { width: 100%; display: flex; justify-content: space-between; align-items: center; background: transparent; border: none; padding: 10px 8px; cursor: pointer; border-radius: 8px; font-family: inherit; color: #1F2937; transition: background 0.12s; }
      .kt-help-accordion-head:hover { background: #F3F4F6; }
      .kt-help-cat-name { font-weight: 700; font-size: 12px; letter-spacing: 0.5px; text-transform: uppercase; color: #4B5563; }
      .kt-help-cat-meta { display: flex; align-items: center; gap: 6px; }
      .kt-help-cat-count { background: #E5E7EB; color: #4B5563; padding: 1px 7px; border-radius: 8px; font-size: 11px; font-weight: 700; }
      .kt-help-chev { font-size: 14px; color: #6B7280; }
      .kt-help-accordion-body { padding: 4px 0 8px 8px; }
      .kt-help-link { display: block; padding: 7px 12px; border-radius: 6px; text-decoration: none; font-size: 13px; color: #1F2937; margin-bottom: 2px; transition: all 0.12s; }
      .kt-help-link:hover { background: white; color: #1F6080; }
      .kt-help-link.is-active { background: white; color: #1F6080; font-weight: 700; box-shadow: 0 1px 4px rgba(31, 96, 128, 0.15); }
      .kt-help-empty { color: #6B7280; padding: 16px 8px; font-size: 13px; }

      .kt-help-content { background: white; padding: 36px; border-radius: 14px; box-shadow: 0 2px 8px rgba(0,0,0,0.06); min-height: 60vh; }
      .kt-help-loading { color: #6B7280; }
      .kt-help-error { color: #c0392b; }

      .kt-help-article-top { display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; }
      .kt-help-crumb { font-size: 13px; color: #6B7280; }
      .kt-help-crumb-link { color: #1F6080; text-decoration: none; }
      .kt-help-crumb-link:hover { text-decoration: underline; }
      .kt-help-crumb-sep { margin: 0 8px; color:#64748B; }
      .kt-help-crumb-cat { font-weight: 600; color: #4B5563; }
      .kt-help-article-actions { display: flex; gap: 8px; }
      .kt-help-action-btn { background: #F3F4F6; border: none; width: 36px; height: 36px; border-radius: 10px; cursor: pointer; font-size: 16px; transition: background 0.12s; }
      .kt-help-action-btn:hover { background: #E5E7EB; }

      .kt-help-article-title { margin: 0 0 24px; font-size: 32px; font-weight: 800; color: #111827; line-height: 1.2; }

      .kt-help-markdown { font-size: 15px; line-height: 1.7; color: #1F2937; }
      .kt-help-markdown h1 { font-size: 24px; margin: 28px 0 12px; color: #111827; }
      .kt-help-markdown h2 { font-size: 20px; margin: 28px 0 12px; color: #1F6080; padding-bottom: 6px; border-bottom: 2px solid #E5E7EB; }
      .kt-help-markdown h3 { font-size: 17px; margin: 24px 0 8px; color: #1F2937; font-weight: 700; }
      .kt-help-markdown p { margin: 0 0 14px; }
      .kt-help-markdown ul, .kt-help-markdown ol { padding-left: 24px; margin: 0 0 14px; }
      .kt-help-markdown li { margin: 6px 0; }
      .kt-help-markdown code { background: #F3F4F6; padding: 2px 8px; border-radius: 5px; font-size: 13px; font-family: Menlo, Consolas, monospace; color: #1F6080; }
      .kt-help-markdown blockquote { --kt-edge:#8EC73C; padding: 8px 16px; margin: 14px 0; background: #F9FAFB; color: #4B5563; font-style: italic; border-radius: 0 8px 8px 0; }
      .kt-help-markdown table { width: 100%; border-collapse: collapse; margin: 16px 0; font-size: 14px; }
      .kt-help-markdown th { background: #F9FAFB; padding: 10px 14px; text-align: left; border-bottom: 2px solid #E5E7EB; font-weight: 700; color: #1F2937; }
      .kt-help-markdown td { padding: 10px 14px; border-bottom: 1px solid #F3F4F6; vertical-align: top; }
      .kt-help-markdown img.kt-help-img { max-width: 100%; height: auto; display: block; margin: 16px 0; border: 1px solid #E5E7EB; border-radius: 12px; box-shadow: 0 2px 10px rgba(0,0,0,.07); }
      .kt-help-markdown a { color: #1F6080; text-decoration: underline; }
      .kt-help-markdown figure.kt-help-fig { margin: 18px 0; }
      .kt-help-markdown figure.kt-help-fig img.kt-help-img { margin: 0; cursor: zoom-in; }
      .kt-help-markdown figcaption { font-size: 12.5px; color: #64748B; margin-top: 6px; text-align: center; }
      .kt-help-zoom { position: fixed; inset: 0; z-index: 2147483600; background: rgba(15,23,42,.82); display: flex; align-items: center; justify-content: center; padding: 24px; cursor: zoom-out; }
      .kt-help-zoom img { max-width: 100%; max-height: 100%; border-radius: 10px; box-shadow: 0 20px 60px rgba(0,0,0,.4); background: #fff; }
      .kt-help-zoom-x { position: absolute; top: 14px; right: 18px; color: #fff; font-size: 22px; font-weight: 800; }
      .kt-help-markdown blockquote.kt-help-callout { font-style: normal; color: #1F2937; border-radius: 10px; padding: 12px 16px; }
      .kt-help-markdown .kt-help-callout-tip { background: #F0FDF4; border-left-color: #16A34A; }
      .kt-help-markdown .kt-help-callout-note { background: #EFF6FF; border-left-color: #2563EB; }
      .kt-help-markdown .kt-help-callout-important { background: #FFFBEB; border-left-color: #D97706; }
      .kt-help-markdown button.kt-help-go { display: inline-flex; align-items: center; gap: 6px; height: 32px; padding: 0 14px; margin: 4px 6px 4px 0; border-radius: 999px; border: 1px solid #1F6080; background: #fff; color: #1F6080; font: 700 13px/1 inherit; cursor: pointer; }
      .kt-help-markdown button.kt-help-go-show { background: #1F6080; color: #fff; }
      .kt-help-markdown button.kt-help-go:hover { filter: brightness(1.08); box-shadow: 0 4px 12px rgba(31,96,128,.2); }
      .kt-help-markdown details.kt-help-qa { border: 1px solid #E5E7EB; border-radius: 10px; margin: 8px 0; background: #fff; }
      .kt-help-markdown details.kt-help-qa summary { cursor: pointer; padding: 11px 14px; font-weight: 700; color: #0F172A; list-style: none; }
      .kt-help-markdown details.kt-help-qa summary::before { content: '＋'; color: #1F6080; font-weight: 800; margin-right: 8px; }
      .kt-help-markdown details.kt-help-qa[open] summary::before { content: '－'; }
      .kt-help-markdown .kt-help-qa-a { padding: 0 14px 12px 36px; color: #475569; }
      .kt-help-markdown ul.kt-help-checklist { list-style: none; padding-left: 0; }
      .kt-help-markdown li.kt-help-check label { display: flex; gap: 10px; align-items: flex-start; cursor: pointer; padding: 8px 10px; border: 1px solid #E5E7EB; border-radius: 10px; background: #fff; }
      .kt-help-markdown li.kt-help-check input { width: 18px; height: 18px; margin-top: 1px; accent-color: #16A34A; flex: 0 0 auto; }
      .kt-help-markdown li.kt-help-check.done span { color: #94A3B8; text-decoration: line-through; }
      .kt-help-markdown .kt-help-progress { margin: 10px 0 6px; }
      .kt-help-markdown .kt-help-progress-t { font-size: 12.5px; font-weight: 800; color: #166534; margin-bottom: 4px; }
      .kt-help-markdown .kt-help-progress-bar { height: 6px; background: #E5E7EB; border-radius: 999px; overflow: hidden; }
      .kt-help-markdown .kt-help-progress-bar span { display: block; height: 100%; background: linear-gradient(90deg,#16A34A,#8EC73C); transition: width .2s; }
      .kt-help-markdown a.kt-help-wiki { background: rgba(31, 96, 128, 0.08); padding: 1px 6px; border-radius: 4px; text-decoration: none; font-weight: 600; }
      .kt-help-markdown a.kt-help-wiki:hover { background: rgba(31, 96, 128, 0.18); }
      .kt-help-markdown strong { font-weight: 700; }

      .kt-help-toc { background: white; padding: 20px; border-radius: 14px; box-shadow: 0 2px 8px rgba(0,0,0,0.06); position: sticky; top: 150px; max-height: calc(100vh - 180px); overflow-y: auto; }
      .kt-help-toc:empty { display: none; }   /* help home / a topic page has no "On this page": no empty white card */
      .kt-help-toc-title { font-size: 11px; font-weight: 700; letter-spacing: 1px; text-transform: uppercase; color: #6B7280; margin-bottom: 12px; }
      .kt-help-toc-list { display: flex; flex-direction: column; gap: 4px; }
      .kt-help-toc-link { display: block; padding: 6px 8px; font-size: 13px; color: #4B5563; text-decoration: none; border-left: 2px solid transparent; transition: all 0.12s; line-height: 1.4; }
      .kt-help-toc-link:hover { color: #1F6080; border-left-color: #1F6080; background: #F9FAFB; }
      .kt-help-toc-h3 { padding-left: 20px; font-size: 12px; }

      .kt-help-feedback { margin-top: 40px; padding: 20px; background: #F9FAFB; border-radius: 12px; text-align: center; }
      .kt-help-feedback-q { font-weight: 600; margin-bottom: 12px; color: #1F2937; }
      .kt-help-feedback-btns { display: flex; gap: 12px; justify-content: center; }
      .kt-help-fb-btn { background: white; border: 1px solid #E5E7EB; padding: 8px 20px; border-radius: 24px; font-size: 14px; cursor: pointer; transition: all 0.12s; }
      .kt-help-fb-btn:hover:not(:disabled) { border-color: #1F6080; color: #1F6080; }
      .kt-help-fb-btn:disabled { opacity: 0.5; cursor: not-allowed; }
      .kt-help-feedback-thanks { color: #1F6080; font-weight: 600; }

      .kt-help-home { display: flex; flex-direction: column; gap: 32px; }
      .kt-help-home-h { margin: 0 0 4px; font-size: 26px; color: #111827; }
      .kt-help-home-sub { margin: 0 0 12px; color: #6B7280; }
      .kt-help-panel-h { font-size: 14px; font-weight: 700; letter-spacing: 0.5px; color: #4B5563; margin: 0 0 12px; text-transform: uppercase; }
      .kt-help-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 12px; }
      .kt-help-card { background: white; border: 1px solid #E5E7EB; border-radius: 12px; padding: 16px; cursor: pointer; text-align: left; transition: all 0.15s; }
      /* A <button> centres its content up and down, so in a row of cards a one-line title sat 9px lower than a
         two-line one beside it (2026-11-28 alignment sweep): the topic and title start at the top of every card. */
      .kt-help-card { display: flex; flex-direction: column; justify-content: flex-start; align-items: stretch; }
      .kt-help-card:hover { border-color: #1F6080; box-shadow: 0 4px 12px rgba(31, 96, 128, 0.12); transform: translateY(-2px); }
      .kt-help-card-cat { font-size: 10px; font-weight: 700; letter-spacing: 0.5px; color: #8EC73C; text-transform: uppercase; margin-bottom: 4px; }
      .kt-help-card-ttl { font-size: 14px; font-weight: 600; color: #1F2937; line-height: 1.3; }

      .kt-help-quickstart { position: relative; overflow: hidden; display: flex; align-items: center; gap: 20px; background: linear-gradient(120deg, #0E7C90 0%, #159FB4 46%, #7C3AED 100%); color: #fff; padding: 24px 28px; border-radius: 18px; box-shadow: 0 16px 36px -16px rgba(21,159,180,.55); }
      .kt-help-qs-icon { flex: 0 0 auto; width: 62px; height: 62px; border-radius: 18px; background: rgba(255,255,255,.16); display: flex; align-items: center; justify-content: center; font-size: 32px; box-shadow: inset 0 0 0 1px rgba(255,255,255,.28); }
      .kt-help-qs-body { flex: 1 1 auto; min-width: 0; }
      .kt-help-qs-eyebrow { font-size: 11px; font-weight: 800; letter-spacing: 1.4px; opacity: .85; margin-bottom: 5px; }
      .kt-help-qs-h { margin: 0 0 6px; font-size: 22px; font-weight: 800; line-height: 1.2; }
      .kt-help-qs-p { margin: 0 0 16px; font-size: 14px; line-height: 1.55; opacity: .92; max-width: 640px; }
      .kt-help-qs-btns { display: flex; gap: 10px; flex-wrap: wrap; }
      .kt-help-quickstart-btn { background: #fff; color: #0E7C90; border: none; padding: 11px 20px; border-radius: 12px; font-weight: 800; cursor: pointer; font-size: 13.5px; transition: transform .12s ease, box-shadow .12s ease; }
      .kt-help-quickstart-btn:hover { transform: translateY(-1px); box-shadow: 0 9px 20px -8px rgba(0,0,0,.45); }
      .kt-help-quickstart-btn.ghost { background: rgba(255,255,255,.14); color: #fff; box-shadow: inset 0 0 0 1px rgba(255,255,255,.45); }
      .kt-help-quickstart-btn.ghost:hover { background: rgba(255,255,255,.24); box-shadow: inset 0 0 0 1px rgba(255,255,255,.6); }
      @media (max-width: 640px) { .kt-help-quickstart { flex-direction: column; align-items: flex-start; } }

      .kt-help-search-head { font-size: 14px; color: #6B7280; margin-bottom: 16px; }
      .kt-help-results { display: flex; flex-direction: column; gap: 8px; }
      .kt-help-result { background: white; border: 1px solid #E5E7EB; border-radius: 10px; padding: 14px 18px; cursor: pointer; text-align: left; transition: all 0.12s; }
      .kt-help-result:hover { border-color: #1F6080; background: #F9FAFB; }
      .kt-help-result-cat { font-size: 10px; font-weight: 700; color: #8EC73C; letter-spacing: 0.5px; text-transform: uppercase; margin-bottom: 2px; }
      .kt-help-result-ttl { font-size: 14px; font-weight: 600; color: #1F2937; }
      .kt-help-ask-fallback { background: linear-gradient(135deg, #1F6080, #2D7BA8); color: white; border: none; padding: 16px 24px; border-radius: 14px; font-weight: 700; font-size: 14px; cursor: pointer; width: 100%; }

      .kt-ask-intro { color: #6B7280; margin: 0 0 14px; font-size: 14px; }
      .kt-ask-input { width: 100%; min-height: 80px; padding: 12px; border: 1px solid #D1D5DB; border-radius: 10px; font-family: inherit; font-size: 14px; resize: vertical; box-sizing: border-box; }
      .kt-ask-input:focus { outline: none; border-color: #1F6080; }
      .kt-ask-go { background: #1F6080; color: white; border: none; padding: 12px 20px; border-radius: 10px; font-weight: 700; cursor: pointer; margin-top: 12px; width: 100%; font-size: 15px; }
      .kt-ask-answer-area { margin-top: 16px; }
      .kt-ask-pending { background: #F9FAFB; padding: 14px; border-radius: 10px; color: #6B7280; }
      .kt-ask-answer { background: linear-gradient(135deg, #1F6080, #2D7BA8); color: white; padding: 18px; border-radius: 12px; }
      .kt-ask-answer-l { font-size: 11px; font-weight: 700; letter-spacing: 1px; opacity: 0.85; margin-bottom: 8px; }
      .kt-ask-answer-body { font-size: 14px; line-height: 1.6; white-space: pre-wrap; }
      .kt-ask-sources { margin-top: 12px; padding-top: 12px; border-top: 1px solid rgba(255,255,255,0.2); }
      .kt-ask-sources-l { font-size: 11px; opacity: 0.85; margin-bottom: 6px; }
      .kt-ask-source-link { color: white; text-decoration: underline; margin-right: 12px; font-size: 13px; }
      .kt-ask-error { background: #fff5f5; color: #c53030; padding: 14px; border-radius: 10px; font-size: 14px; }

      /* TABLET — TOC hides */
      @media (max-width: 1200px) {
        .kt-help-layout { grid-template-columns: 260px 1fr; }
        .kt-help-toc { display: none; }
      }

      /* Friendly category tiles (home) */
      /* 196px, not 158 (2026-11-28 alignment sweep): at 158 a desktop row of four left ~80px for the name, so
         "Administr-ation", "Communi-cations", "Complian-ce" broke mid-word. A name now breaks only when one word is
         wider than the whole tile. Phones keep two across (the 520px rule below). */
      .kt-help-cattiles { display: grid; grid-template-columns: repeat(auto-fill, minmax(196px, 1fr)); gap: 11px; }
      .kt-help-cattile { display: flex; align-items: center; gap: 11px; background: #fff; border: 1px solid #E7EDF3; border-radius: 15px; padding: 13px 14px; cursor: pointer; text-align: left; transition: transform .15s, box-shadow .15s, border-color .15s; box-shadow: 0 2px 8px -4px rgba(15,23,42,.12); }
      .kt-help-cattile:hover { border-color: #1F6080; transform: translateY(-2px); box-shadow: 0 8px 18px -6px rgba(31,96,128,.22); }
      .kt-help-cattile-ic { flex: 0 0 auto; width: 44px; height: 44px; border-radius: 13px; display: flex; align-items: center; justify-content: center; font-size: 22px; }
      .kt-help-cattile > div:not(.kt-help-cattile-ic) { min-width: 0; }
      .kt-help-cattile-nm { font-size: 14px; font-weight: 800; color: #0F172A; line-height: 1.25; overflow-wrap: break-word; }
      @media (max-width: 520px) {
        .kt-help-cattiles { grid-template-columns: repeat(auto-fill, minmax(140px, 1fr)); }
        .kt-help-cattile { flex-direction: column; align-items: flex-start; gap: 8px; }
        .kt-help-cattile-ic { width: 38px; height: 38px; font-size: 19px; }
        .kt-help-cattile-nm { font-size: 13.5px; }
      }
      .kt-help-cattile-ct { font-size: 11.5px; color: #64748B; margin-top: 2px; }
      .kt-help-catback { display: inline-flex; align-items: center; gap: 4px; background: none; border: none; color: #1F6080; font-weight: 800; font-size: 14px; cursor: pointer; padding: 6px 0; margin-bottom: 8px; }
      .kt-help-catback:hover { color: #0E7C90; }

      /* MOBILE — sidebar hides, friendly single column */
      @media (max-width: 768px) {
        .kt-help-wrap { padding: 12px; }
        .kt-help-hero { flex-direction: column; align-items: flex-start; gap: 14px; padding: 18px; }
        .kt-help-title { font-size: 22px; }
        .kt-help-layout { grid-template-columns: 1fr; gap: 12px; }
        .kt-help-sidebar { display: none; }
        .kt-help-mobile-select { display: block; }
        .kt-help-content { padding: 18px; }
        .kt-help-article-title { font-size: 24px; }
        .kt-help-search-wrap { position: static; }
        .kt-help-home { gap: 22px; }
        .kt-help-home-h { font-size: 22px; }
        .kt-help-grid { grid-template-columns: 1fr; }
      }
      /* The APK WebView can report a desktop width — apply the same single-column
         friendly layout whenever we're in the native app, regardless of width. */
      html.kt-native .kt-help-wrap { padding: 12px; }
      html.kt-native .kt-help-hero { flex-direction: column; align-items: flex-start; gap: 14px; padding: 18px; }
      html.kt-native .kt-help-title { font-size: 22px; }
      html.kt-native .kt-help-layout { grid-template-columns: 1fr; gap: 12px; }
      html.kt-native .kt-help-sidebar { display: none; }
      html.kt-native .kt-help-toc { display: none; }
      html.kt-native .kt-help-mobile-select { display: block; }
      html.kt-native .kt-help-content { padding: 18px; }
      html.kt-native .kt-help-home { gap: 22px; }
      html.kt-native .kt-help-home-h { font-size: 22px; }
      html.kt-native .kt-help-grid { grid-template-columns: 1fr; }
    `;
    document.head.appendChild(style);
  }

  /* THE SHELL OWNS ROUTING, and this had been quietly agreeing with it by accident.

     This looked for `main, .kt-main, #app-main`. The portal's container is `#appMain`,
     so the selector never matched, `main` was always null and the handler has never
     rendered anything — which is the only reason it did not fight the shell for the same
     node on every hash change.

     Now that #help/<slug> routes properly, leaving a second renderer listening would be
     two writers on #appMain. Removed rather than repaired: renderHelp reads the slug out
     of the hash when the shell calls it, which is the whole job. */
  document.addEventListener('DOMContentLoaded', () => {
    setTimeout(injectFloatingHelpButton, 500);
  });

  window.KT = window.KT || {};
  window.KT.renderHelp = renderHelp;
  // HR Phase 4 batch 10: the "?" help drawer (kt-contextual-help.js) renders articles the same way as this screen.
  window.KT.helpMarkdown = { render: renderMarkdown, wire: wireInteractive };
  window.KT.showAskModal = showAskModal;
  Shell.registerScreen("guardian:help", renderHelp);
  Shell.registerScreen("home_visitor:help", renderHelp);
  Shell.registerScreen("sales_rep:help", renderHelp);
  Shell.registerScreen("educator:help", renderHelp);
  Shell.registerScreen("centre_director:help", renderHelp);
  Shell.registerScreen("auditor:help", renderHelp);
  Shell.registerScreen("agency_admin:help", renderHelp);
  Shell.registerScreen("agency_admin:help", renderHelp);
  Shell.registerScreen("platform_admin:help", renderHelp);
  // Resellers' menu has Help too (2026-11-13 role audit): it drew their hub instead.
  Shell.registerScreen("reseller_admin:help", renderHelp);
})(window);
