/* v22p58 — 9 features. Uses kt-design-v22p55.css conventions. */
(function (window) {
  'use strict';
  const KT = (window.KT = window.KT || {});
  const Api = new Proxy({}, {
    get(_, prop) {
      const a = window.KT && window.KT.Api;
      if (!a) throw new Error('KT.Api not loaded yet — call after app.js initialises');
      const v = a[prop];
      return typeof v === 'function' ? v.bind(a) : v;
    }
  });

  const apiBase = () => (KT.API_BASE) || 'https://api.kiddietrac.com/api/v1';
  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const fmtDate = (s) => { if (!s) return ''; const d = new Date(s); return d.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' }); };
  const fmtMoney = (n) => '$' + (Number(n) || 0).toFixed(2);

  async function downloadAuthed(path, filename) {
    const r = await fetch(apiBase() + path, { headers: { Authorization: 'Bearer ' + sessionStorage.getItem('kt_token') } });
    if (!r.ok) { (window.KT && window.KT.toast) ? KT.toast('Download failed: ' + r.status, /save|sent|added|created|approved|deleted|removed|done|charged/i.test('Download failed: ' + r.status) ? 'success' : 'info') : alert('Download failed: ' + r.status); return; }
    const blob = await r.blob();
    const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = filename; a.click();
  }

  // ============================ Parent Wallet ============================
  async function renderWallet(main) {
    main.setAttribute('data-kt-pretty', '1');
    main.innerHTML = '<div style="padding:24px;">Loading wallet…</div>';
    const r = await Api.get('/parent/wallet').catch(() => ({ data: [], limit: 6 }));
    const methods = r.data || [];
    main.innerHTML = `<div style="padding:24px;max-width:1800px;margin:0 auto;">
      <div class="kt-page-hero">
        <h2>💳 Wallet</h2>
        <p>${methods.length} of ${r.limit || 6} saved payment methods. Set any one as the default for autopay.</p>
        <div class="kt-hero-actions">
          <button class="kt-btn kt-btn-ghost" id="w-add-card">+ Add credit/debit card</button>
          <button class="kt-btn kt-btn-ghost" id="w-add-ach">+ Add bank account (ACH)</button>
        </div>
      </div>
      <div data-kt-list="1" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:16px;">
        ${methods.map(m => `<div class="kt-card" style="position:relative;">
          ${m.is_default ? '<span class="kt-pill kt-pill-success" style="position:absolute;top:12px;right:12px;">DEFAULT</span>' : ''}
          <div style="font-size:36px;">${m.type === 'card' ? '💳' : '🏦'}</div>
          <div style="font-weight:700;color:#0F172A;font-size:16px;margin-top:8px;">${esc(m.brand ? m.brand.toUpperCase() : (m.bank_name || 'Bank account'))}</div>
          <div style="color:#475569;font-size:14px;">•••• ${esc(m.last4 || '****')}</div>
          ${m.exp_month ? `<div style="color:#64748B;font-size:12px;margin-top:4px;">Expires ${String(m.exp_month).padStart(2, '0')}/${m.exp_year}</div>` : ''}
          ${m.nickname ? `<div style="color:#475569;font-size:13px;margin-top:6px;font-style:italic;">"${esc(m.nickname)}"</div>` : ''}
          <div style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap;">
            ${!m.is_default ? `<button class="kt-btn kt-btn-primary" data-default="${m.id}" style="font-size:13px;">Set default</button>` : ''}
            <button class="kt-btn kt-btn-danger" data-rm="${m.id}" style="font-size:13px;">Remove</button>
          </div></div>`).join('') || '<div class="kt-card" style="grid-column:1/-1;text-align:center;padding:60px;color:#64748B;">No payment methods yet.</div>'}
      </div>
    </div>`;
    // Scope to `main`, don't reach into the document. renderWallet awaits
    // /parent/wallet first, so a parent who navigates away mid-fetch leaves `main`
    // detached — document.getElementById then returns null and the old code threw
    // "Cannot set properties of null (setting 'onclick')", which surfaced to the
    // parent as the "KiddieTrac had a problem" crash prompt.
    const addCard = main.querySelector('#w-add-card');
    const addAch = main.querySelector('#w-add-ach');
    /* A failure here used to escape as an unhandled promise and file a crash ticket
       (#177: "Card payments are not set up for this agency yet."). Say it instead. */
    const walletFail = (e) => {
      const msg = (e && e.message) || 'Could not start adding a payment method.';
      const friendly = /not set up/i.test(msg)
        ? 'Card and bank payments aren\u2019t set up for your centre yet. Please pay the way your centre has asked (for example e-Transfer), or ask them.'
        : msg;
      (window.KT && KT.toast) ? KT.toast('\u26A0\uFE0F', 'Payment method', friendly, '#B45309') : alert(friendly);
    };
    if (addCard) addCard.onclick = () => startWalletAddFlow('card').catch(walletFail);
    if (addAch) addAch.onclick = () => startWalletAddFlow('acss_debit').catch(walletFail);
    main.querySelectorAll('button[data-default]').forEach(b => b.onclick = async () => {
      await Api.post(`/parent/wallet/${b.dataset.default}/default`, {});
      renderWallet(main);
    });
    main.querySelectorAll('button[data-rm]').forEach(b => b.onclick = async () => {
      if (!await KT.confirm('Remove this payment method?')) return;
      await Api.delete(`/parent/wallet/${b.dataset.rm}`);
      renderWallet(main);
    });
  }
  async function startWalletAddFlow(type) {
    if (!window.Stripe) {
      const s = document.createElement('script'); s.src = 'https://js.stripe.com/v3/';
      document.head.appendChild(s);
      await new Promise(r => s.onload = r);
    }
    const intent = await Api.post('/parent/wallet/setup-intent', { type });
    const stripe = window.Stripe(intent.publishable_key);
    if (type === 'card') {
      const m = document.createElement('div');
      m.style.cssText = 'position:fixed;inset:0;background:rgba(15,23,42,0.55);z-index:99999;display:flex;align-items:center;justify-content:center;';
      m.innerHTML = `<div style="background:#fff;padding:22px;border-radius:14px;max-width:460px;width:94%;max-height:100%;overflow-y:auto;box-sizing:border-box;">
        <h3 style="margin:0 0 16px;color:#0F172A;">Add card</h3>
        <div id="w-card-el" style="padding:14px;border:1px solid #E2E8F0;border-radius:8px;"></div>
        <label style="display:block;font-size:13px;font-weight:600;margin:14px 0 4px;">Nickname (optional)</label>
        <input id="w-nick" placeholder="My everyday card" style="width:100%;padding:9px;border:1px solid #E2E8F0;border-radius:8px;">
        <div id="w-err" style="color:#B91C1C;font-size:13px;margin-top:8px;"></div>
        <div style="margin-top:20px;text-align:right;">
          <button id="w-cancel" style="background:#F1F5F9;border:0;padding:10px 18px;border-radius:8px;cursor:pointer;font-weight:600;">Cancel</button>
          <button id="w-save" class="kt-btn kt-btn-primary" style="margin-left:8px;">Save card</button>
        </div></div>`;
      document.body.appendChild(m);
      // The one card form (kt-card-form.js): labelled fields where the phone can offer its camera card scan.
      const cardEl = m.querySelector('#w-card-el');
      cardEl.style.cssText = '';
      const form = await KT.cardForm.mount(cardEl, { publishableKey: intent.publishable_key, clientSecret: intent.client_secret });
      m.querySelector('#w-cancel').onclick = () => m.remove();
      m.querySelector('#w-save').onclick = async () => {
        let pm;
        try { pm = await form.confirm(); } catch (e) { m.querySelector('#w-err').textContent = e.message; return; }
        await Api.post('/parent/wallet', {
          payment_method: pm,
          nickname: m.querySelector('#w-nick').value,
        });
        m.remove();
        renderWallet(document.querySelector('main'));
      };
    } else {
      const { setupIntent, error } = await stripe.collectBankAccountForSetup({
        clientSecret: intent.client_secret,
        params: {
          payment_method_type: 'acss_debit',
          payment_method_data: {
            billing_details: {
              name: (JSON.parse(sessionStorage.getItem('kt_user') || '{}').first_name || '') + ' ' + (JSON.parse(sessionStorage.getItem('kt_user') || '{}').last_name || ''),
              email: JSON.parse(sessionStorage.getItem('kt_user') || '{}').email,
            },
          },
        },
      });
      if (error) { (window.KT && window.KT.toast) ? KT.toast(error.message, /save|sent|added|created|approved|deleted|removed|done|charged/i.test(error.message) ? 'success' : 'info') : alert(error.message); return; }
      await Api.post('/parent/wallet', { payment_method: setupIntent.payment_method });
      renderWallet(document.querySelector('main'));
    }
  }

  // ============================ Ledger ============================
  function ldIsMobile() { return window.innerWidth <= 700 || document.documentElement.classList.contains('kt-native'); }
  function ldTypeMeta(t) {
    return t === 'payment' ? { icon: '💳', bg: '#ECFDF5', fg: '#047857' }
      : t === 'refund' ? { icon: '↩️', bg: '#FEF3C7', fg: '#B45309' }
      : { icon: '🧾', bg: '#EFF6FF', fg: '#1D4ED8' };
  }
  /* The key the three invoice actions carry: our invoice's id, or "x<id>" for an invoice that
     came from the billing integration (iLearn), which has its own document routes (2026-11-28). */
  function ldInvKey(row) {
    if (!row || row.type !== 'invoice') return null;
    if (row.invoice_id) return String(row.invoice_id);
    if (row.external_invoice_id) return 'x' + row.external_invoice_id + (row.external_has_doc ? '' : 'p');
    return null;
  }
  // An imported invoice: the source's own document (HTML) when there is one, else the PDF made here.
  async function ldOpenExternal(key) {
    var id = String(key).replace(/^x/, '').replace(/p$/, '');
    var paths = /p$/.test(key) ? ['/pdf'] : ['/document', '/pdf'];
    var h = { Authorization: 'Bearer ' + (sessionStorage.getItem('kt_token') || localStorage.getItem('kt_token') || '') };
    try { var aid = sessionStorage.getItem('kt_active_agency_id'); if (aid) h['X-Active-Agency-Id'] = aid; } catch (e) {}
    var last = '';
    for (var i = 0; i < paths.length; i++) {
      try {
        var r = await fetch(apiBase() + '/invoices/external/' + id + paths[i], { headers: h });
        if (r.ok) {
          var blob = await r.blob();
          if (window.KT && KT.openFile) { KT.openFile(blob, { title: 'Invoice', filename: 'Invoice-' + id + (/html/i.test(blob.type) ? '.html' : '.pdf'), label: 'Invoice' }); }
          else { window.open(URL.createObjectURL(blob), '_blank'); }
          return;
        }
        last = ((await r.json().catch(function () { return {}; })) || {}).message || ('The invoice could not be opened (' + r.status + ').');
        if (r.status !== 404 && r.status !== 502) break;   // 410 = deleted at source, 403 = not yours: the PDF would say the same
      } catch (e) { last = (e && e.message) || ''; }
    }
    if (window.KT && KT.toast) KT.toast('⚠️', 'Could not open the invoice', last || 'Please try again.', '#DC2626');
  }

  function ldTxnCard(row) {
    var m = ldTypeMeta(row.type);
    var isInv = ldInvKey(row);
    var amt = row.debit > 0 ? '−' + fmtMoney(row.debit) : (row.credit > 0 ? '+' + fmtMoney(row.credit) : fmtMoney(0));
    var amtColor = row.debit > 0 ? '#B91C1C' : (row.credit > 0 ? '#047857' : '#64748B');
    var late = row.days_late > 0 ? ' <span style="display:inline-block;margin-left:6px;padding:1px 8px;border-radius:10px;background:#FEE2E2;color:#B91C1C;font-size:10.5px;font-weight:800;white-space:nowrap;">' + row.days_late + ' day' + (row.days_late === 1 ? '' : 's') + ' late</span>' : '';
    // #34 — invoice rows carry the three per-invoice actions as a PURE last-child
    // bar so kt-row-actions collapses them into the standard ⋮ kebab.
    var actionBar = isInv ? '<div style="flex:0 0 auto;display:flex;align-items:center;">' + ldActionButtons(isInv) + '</div>' : '';
    return '<div class="kt-ldx" style="display:flex;align-items:center;gap:10px;background:#fff;border:1px solid #EDF1F6;border-radius:14px;padding:12px 10px 12px 13px;margin-bottom:9px;box-shadow:0 1px 4px rgba(15,23,42,.05);">'
      + '<span style="flex:0 0 auto;width:40px;height:40px;border-radius:50%;background:' + m.bg + ';color:' + m.fg + ';display:flex;align-items:center;justify-content:center;font-size:19px;">' + m.icon + '</span>'
      + '<div style="flex:1;min-width:0;">'
      +   '<div style="font-weight:700;font-size:14px;color:#0F172A;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' + esc(row.description) + '</div>'
      +   '<div style="font-size:11.5px;color:#94A3B8;margin-top:2px;">' + esc(fmtDate(row.date)) + late + '</div>'
      + '</div>'
      + '<div style="flex:0 0 auto;text-align:right;min-width:92px;">'
      +   '<div style="font-weight:800;font-size:14.5px;color:' + amtColor + ';white-space:nowrap;font-variant-numeric:tabular-nums;">' + amt + '</div>'
      +   '<div style="font-size:11px;color:#94A3B8;margin-top:2px;white-space:nowrap;font-variant-numeric:tabular-nums;">bal ' + fmtMoney(row.running_balance) + '</div>'
      + '</div>'
      + actionBar
      + '</div>';
  }

  // #34 — the three per-invoice actions, rendered as a PURE bar of action
  // controls in the row's last cell. The global kt-row-actions.js engine then
  // collapses them into the app's standard ⋮ kebab (View / Download / Email) on
  // desktop — identical to every other list — and shows them inline on phones.
  function ldActionButtons(invId) {
    var b = 'class="kt-act-icon" style="display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;margin-left:4px;border:1px solid #E2E8F0;border-radius:8px;background:#fff;color:#475569;cursor:pointer;font-size:15px;line-height:1;padding:0;vertical-align:middle;"';
    return '<button type="button" ' + b + ' data-inv-view="' + invId + '" title="View invoice" aria-label="View invoice">👁️</button>'
      + '<button type="button" ' + b + ' data-inv-dl="' + invId + '" title="Download PDF" aria-label="Download PDF">⬇️</button>'
      + '<button type="button" ' + b + ' data-inv-email="' + invId + '" title="Email to me" aria-label="Email invoice to me">✉️</button>';
  }

  async function ldEmailInvoice(invId) {
    try {
      var xid = /^x/.test(String(invId)) ? String(invId).replace(/^x/, '').replace(/p$/, '') : null;
      var r = await Api.post(xid ? '/parent/external-invoices/' + xid + '/email' : '/parent/invoices/' + invId + '/email', {});
      if (window.KT && KT.toast) KT.toast('✉️', 'Invoice emailed', 'Sent to ' + (r.email || 'your email') + '.', '#16A34A');
    } catch (e) {
      if (window.KT && KT.toast) KT.toast('⚠️', 'Could not email invoice', (e && e.message) || 'Please try again.', '#DC2626');
    }
  }
  async function renderLedger(main, famId) {
    /* The shell invokes every registered screen as fn(main, ctx), so on a normal render
       this second argument is the shell's context object, not a family id. Only a plain
       string or number here came from our own tab handler; anything else is the shell
       and means "no family chosen". */
    if (typeof famId !== 'string' && typeof famId !== 'number') { famId = null; }
    main.setAttribute('data-kt-pretty', '1');
    main.innerHTML = '<div style="padding:24px;">Loading ledger…</div>';
    /* A guardian can belong to more than one family — two on this platform do — and the
       API used to answer with whichever row came back first, so the other family's
       invoices were unreachable and nothing said a second account existed. */
    const r = await Api.get('/parent/ledger' + (famId ? ('?family_id=' + encodeURIComponent(famId)) : ''))
      .catch(() => null);
    if (!r) { main.innerHTML = '<div class="kt-card" style="margin:24px;text-align:center;color:#64748B;padding:40px;">No ledger available.</div>'; return; }
    const rows = r.data || [];
    const bal = Number(r.current_balance || 0);
    const owed = bal > 0.005, credit = bal < -0.005;
    const balGrad = owed ? '#E11D48,#B91C1C' : (credit ? '#7C3AED,#5B21B6' : '#0FA3B1,#0E7C90');
    const balLabel = owed ? 'Balance due' : (credit ? 'Account credit' : 'Account balance');
    const balSub = owed
      ? (r.days_overdue > 0 ? (r.days_overdue + ' day' + (r.days_overdue === 1 ? '' : 's') + ' overdue') : 'Please settle when you can')
      : (credit ? 'A credit is on your account' : 'You\'re all settled — thank you! 🎉');

    /* Only drawn when there is something to switch between; one family sees no tabs at
       all. Each family keeps its OWN balance, statement and PDF — they are separate
       billing accounts and merging them would produce a statement matching neither. */
    const fams = Array.isArray(r.families) ? r.families : [];
    const activeFam = r.family_id || (r.family && r.family.id);
    const famTabs = fams.length > 1
      ? '<div style="display:flex;gap:8px;flex-wrap:wrap;margin:0 2px 12px;">'
        + fams.map((f) => {
            const on = String(f.id) === String(activeFam);
            return `<button type="button" data-fam="${esc(String(f.id))}" style="height:34px;padding:0 16px;`
              + `border-radius:999px;font-weight:800;font-size:13px;cursor:pointer;`
              + `border:1px solid ${on ? '#1F6080' : '#CBD5E1'};background:${on ? '#1F6080' : '#fff'};`
              + `color:${on ? '#fff' : '#334155'};">${esc(f.family_name || ('Family #' + f.id))}</button>`;
          }).join('')
        + '</div>'
      : '';

    const txnHtml = rows.length
      ? (ldIsMobile()
          ? '<div data-kt-list="1">' + rows.map(ldTxnCard).join('') + '</div>'
          : `<div class="kt-card" style="padding:0;"><table style="width:100%;border-collapse:collapse;table-layout:auto;">
              <thead><tr>
                <th style="text-align:left;white-space:nowrap;">Date</th>
                <th style="text-align:left;">Type</th>
                <th style="text-align:left;">Description</th>
                <th style="text-align:right;white-space:nowrap;">Debit</th>
                <th style="text-align:right;white-space:nowrap;">Credit</th>
                <th style="text-align:right;white-space:nowrap;">Balance</th>
                <th style="width:1%;"></th>
              </tr></thead>
              <tbody>${rows.map(row => { const _inv = ldInvKey(row); return `<tr style="vertical-align:middle;">
                <td style="white-space:nowrap;vertical-align:middle;">${fmtDate(row.date)}</td>
                <td style="text-transform:capitalize;vertical-align:middle;">${esc(row.type)}</td>
                <td style="vertical-align:middle;">${esc(row.description)}${row.days_late > 0 ? ' <span style="display:inline-block;margin-left:6px;padding:1px 7px;border-radius:10px;background:#FEE2E2;color:#B91C1C;font-size:11px;font-weight:700;white-space:nowrap;">' + row.days_late + ' day' + (row.days_late === 1 ? '' : 's') + ' late</span>' : ''}</td>
                <td style="text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums;vertical-align:middle;color:${row.debit > 0 ? '#B91C1C' : '#94A3B8'};">${row.debit ? fmtMoney(row.debit) : ''}</td>
                <td style="text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums;vertical-align:middle;color:${row.credit > 0 ? '#047857' : '#94A3B8'};">${row.credit ? fmtMoney(row.credit) : ''}</td>
                <td style="text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums;vertical-align:middle;font-weight:700;">${fmtMoney(row.running_balance)}</td>
                <td style="white-space:nowrap;vertical-align:middle;text-align:right;padding-right:10px;">${_inv ? ldActionButtons(_inv) : ''}</td>
              </tr>`; }).join('')}</tbody>
            </table></div>`)
      : '<div style="text-align:center;padding:34px 16px;color:#64748B;background:#fff;border:1px dashed #CBD5E1;border-radius:14px;">No transactions yet.</div>';

    main.innerHTML = `<div style="padding:18px 14px;max-width:1000px;margin:0 auto;">
      <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px;flex-wrap:wrap;margin:2px 2px 12px;">
        <div><h2 style="margin:0;font-size:20px;color:#0F172A;">📒 Account ledger</h2>
          <div style="font-size:12.5px;color:#64748B;margin-top:2px;">${esc(r.family.family_name)}</div></div>
        <button id="ld-pdf" style="flex:0 0 auto;background:#fff;border:1px solid #E2E8F0;color:#1F6080;font-weight:700;font-size:13px;border-radius:10px;padding:9px 15px;cursor:pointer;">⤓ Statement PDF</button>
      </div>

      ${famTabs}

      <div style="background:linear-gradient(135deg,${balGrad});color:#fff;border-radius:18px;padding:20px;margin-bottom:14px;box-shadow:0 12px 28px -14px rgba(0,0,0,.45);">
        <div style="font-size:11.5px;font-weight:800;letter-spacing:.9px;opacity:.9;text-transform:uppercase;">${balLabel}</div>
        <div style="font-size:36px;font-weight:900;line-height:1;margin-top:7px;">${fmtMoney(Math.abs(bal))}</div>
        <div style="font-size:12.5px;opacity:.92;margin-top:7px;">${esc(balSub)}</div>
      </div>

      <div class="kt-kpi-grid" style="margin-bottom:14px;">
        <div class="kt-kpi kt-kpi-info"><div class="kt-kpi-label">Total invoiced</div><div class="kt-kpi-value">${fmtMoney(r.total_invoiced)}</div></div>
        <div class="kt-kpi kt-kpi-success"><div class="kt-kpi-label">Total paid</div><div class="kt-kpi-value">${fmtMoney(r.total_paid)}</div></div>
        <div class="kt-kpi kt-kpi-danger"><div class="kt-kpi-label">Total refunded</div><div class="kt-kpi-value">${fmtMoney(r.total_refunded)}</div></div>
        <div class="kt-kpi ${r.days_overdue > 0 ? 'kt-kpi-danger' : 'kt-kpi-success'}"><div class="kt-kpi-label">Payment status</div><div class="kt-kpi-value">${r.days_overdue > 0 ? r.days_overdue + (r.days_overdue === 1 ? ' day late' : ' days late') : 'On time'}</div></div>
      </div>

      <div style="font-size:12px;font-weight:800;letter-spacing:.5px;text-transform:uppercase;color:#64748B;margin:2px 2px 10px;">Transactions</div>
      ${txnHtml}
    </div>`;

    // #34 — per-invoice actions (View / Download PDF / Email to me). One delegated
    // handler so it fires whether the button is clicked inline (mobile) OR
    // forwarded by the kt-row-actions kebab menu (desktop) via el.click().
    main.addEventListener('click', (e) => {
      const v = e.target.closest('[data-inv-view]');
      if (v) { e.preventDefault(); const id = v.getAttribute('data-inv-view'); if (/^x/.test(id)) { ldOpenExternal(id); return; } if (window.KT && KT.openInvoiceById) KT.openInvoiceById(id); return; }
      const dl = e.target.closest('[data-inv-dl]');
      if (dl) { e.preventDefault(); const id = dl.getAttribute('data-inv-dl'); const xid = /^x/.test(id) ? id.replace(/^x/, '').replace(/p$/, '') : null;
        downloadAuthed(xid ? '/invoices/external/' + xid + '/pdf' : '/parent/invoices/' + id + '/pdf', 'Invoice-' + (xid || id) + '.pdf'); return; }
      const em = e.target.closest('[data-inv-email]');
      if (em) { e.preventDefault(); ldEmailInvoice(em.getAttribute('data-inv-email')); return; }
    });
    // Collapse the per-row action buttons into the app's standard ⋮ kebab now
    // (don't wait for the 4s sweep bus) so it's there on first paint.
    try { if (window.KT && KT.sweepRowActions) KT.sweepRowActions(); } catch (e) {}

    /* Attached ONCE. renderLedger runs again on every tab click, and re-adding here
       would stack a handler per switch until one click fired a render for each family
       the parent had ever looked at. */
    if (main.getAttribute('data-fam-wired') !== '1') {
      main.setAttribute('data-fam-wired', '1');
      main.addEventListener('click', (e) => {
        const f = e.target.closest('[data-fam]');
        if (!f) return;
        e.preventDefault();
        renderLedger(main, f.getAttribute('data-fam'));
      });
    }

    const _ldPdf = main.querySelector('#ld-pdf');
    // The statement must be for the family being LOOKED at, not the first one.
    if (_ldPdf) _ldPdf.onclick = () => downloadAuthed(
      '/parent/ledger/pdf' + (activeFam ? ('?family_id=' + encodeURIComponent(activeFam)) : ''),
      'statement-' + ((window.KT && KT.agencyToday) ? KT.agencyToday() : new Date().toISOString().slice(0, 10)) + '.pdf');
  }

  // ============================ Refunds (director) ============================
  async function renderRefunds(main) {
    main.setAttribute('data-kt-pretty', '1');
    main.innerHTML = `<div style="padding:24px;max-width:1800px;margin:0 auto;">
      <div class="kt-page-hero">
        <h2>↩ Refunds</h2>
        <p>Refund all or part of a payment. Choose how each refund is paid: back to the card automatically, or one of your own ways (e-Transfer, cheque, cash). Every refund is listed under History.</p>
      </div>
      <div class="rf-tabs kt-subtabs" role="tablist" style="margin:0 0 12px;">
        <button type="button" role="tab" data-tab="issue" aria-selected="true">↩ Issue a refund</button>
        <button type="button" role="tab" data-tab="history" aria-selected="false">🗂 History</button>
      </div>
      <div id="rf-pane-history" hidden></div>
      <div class="kt-card" id="rf-pane-issue">
        <label style="font-size:13px;font-weight:600;">Choose the payment to refund</label>
        <select id="rf-picker" style="width:100%;padding:11px;border:1px solid #E2E8F0;border-radius:8px;margin-top:6px;">
          <option value="">Finding payments with money on them…</option>
        </select>
        <div style="display:flex;gap:8px;margin-top:10px;align-items:center;flex-wrap:wrap;">
          <span style="font-size:12px;color:#64748B;">Or enter the invoice number to refund:</span>
          <!-- TEXT, not number. Invoice numbers are 'iL-INV-1779383993378' and
               'INV-202606-0016-079'; a numeric input could not hold either. -->
          <input id="rf-inv" type="text" placeholder="e.g. iL-INV-1779383993378" style="width:250px;padding:9px;border:1px solid #E2E8F0;border-radius:8px;">
          <button id="rf-load" class="kt-btn kt-btn-primary">Find invoice</button>
        </div>
        <div id="rf-lookup" style="margin-top:10px;"></div>
        <div id="rf-detail" style="margin-top:20px;"></div>
      </div>
    </div>`;
    /* HISTORY (2026-12-02, Anthony: "there should be a history table as a subtab to show what refunds were issued").
       Every refund in the centres this person runs, newest first, a page at a time; each row's refund receipt. */
    const hist = { page: 1, q: '' };
    const paneIssue = main.querySelector('#rf-pane-issue'), paneHist = main.querySelector('#rf-pane-history');
    main.querySelectorAll('.rf-tabs [data-tab]').forEach((b) => b.addEventListener('click', () => {
      const t = b.getAttribute('data-tab');
      main.querySelectorAll('.rf-tabs [data-tab]').forEach((x) => x.setAttribute('aria-selected', String(x === b)));
      paneIssue.hidden = t !== 'issue'; paneHist.hidden = t !== 'history';
      if (t === 'history') loadHistory();
    }));
    async function loadHistory() {
      if (!paneHist.querySelector('#rfh-q')) {
        paneHist.innerHTML = `<div class="kt-card">
          <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:10px;">
            <input id="rfh-q" type="search" placeholder="Search family, invoice or RF number" style="flex:1 1 260px;max-width:360px;padding:8px 10px;border:1px solid #E2E8F0;border-radius:8px;">
            <span id="rfh-sum" style="font-size:12.5px;color:#64748B;margin-left:auto;"></span>
          </div>
          <div id="rfh-body" style="color:#64748B;font-size:13px;">Loading refunds…</div>
          <div id="rfh-pager" style="display:flex;gap:8px;align-items:center;justify-content:flex-end;margin-top:10px;font-size:12.5px;color:#64748B;"></div>
        </div>`;
        let tm = null;
        paneHist.querySelector('#rfh-q').addEventListener('input', (ev) => {
          clearTimeout(tm); tm = setTimeout(() => { hist.q = ev.target.value.trim(); hist.page = 1; loadHistory(); }, 300);
        });
      }
      const body = paneHist.querySelector('#rfh-body'), pager = paneHist.querySelector('#rfh-pager'), sumEl = paneHist.querySelector('#rfh-sum');
      let res;
      try {
        res = await Api.get('/refunds/history?page=' + hist.page + '&per=50' + (hist.q ? '&q=' + encodeURIComponent(hist.q) : ''));
      } catch (e) {
        body.innerHTML = `<div style="color:#991B1B;">${esc((e && e.message) || 'The refund history could not be loaded.')}</div>`; return;
      }
      const rows = res.refunds || [];
      sumEl.textContent = res.total ? (res.total + ' refund' + (res.total === 1 ? '' : 's') + ' · ' + fmtMoney(res.sum) + ' in total') : '';
      if (!rows.length) {
        body.innerHTML = `<div style="padding:22px;text-align:center;">${hist.q ? 'No refunds match that search.' : 'No refunds have been issued yet.'}</div>`;
        pager.innerHTML = ''; return;
      }
      const pill = (s) => `<span class="kt-pill ${s === 'succeeded' ? 'kt-pill-success' : s === 'failed' ? 'kt-pill-danger' : 'kt-pill-warning'}">${esc(s === 'succeeded' ? 'Refunded' : s === 'pending' ? 'On its way' : s === 'manual' ? 'Approved' : s)}</span>`;
      body.innerHTML = `<div style="overflow-x:auto;"><table class="kt-table" data-kt-server-paged="1" style="width:100%;font-size:13px;">
        <thead><tr><th>Date</th><th>Refund</th><th>Family</th><th>Invoice</th><th style="text-align:right;">Amount</th><th>Paid back</th><th>Invoice after</th><th>Reason</th><th>Approved by</th><th>Status</th><th></th></tr></thead>
        <tbody>${rows.map((h) => `<tr>
          <td style="white-space:nowrap;">${esc(h.date)}<div style="font-size:11.5px;color:#94A3B8;">${esc(h.time)}</div></td>
          <td style="white-space:nowrap;">${esc(h.number)}</td>
          <td>${esc(h.family)}${h.family_ref ? `<div style="font-size:11.5px;color:#94A3B8;">${esc(h.family_ref)}</div>` : ''}</td>
          <td style="white-space:nowrap;">${esc(h.invoice || '—')}</td>
          <td style="text-align:right;font-weight:700;white-space:nowrap;">${fmtMoney(h.amount)}</td>
          <td>${esc(h.via)}</td>
          <td>${esc(h.invoice_after)}</td>
          <td style="max-width:260px;">${esc(h.reason || '—')}</td>
          <td>${esc(h.approved_by || '—')}</td>
          <td>${pill(h.status)}</td>
          <td style="text-align:center;white-space:nowrap;">
            <button type="button" class="rfh-view" data-id="${h.id}" title="View this refund and who signed it off">👁 View</button>
            <button type="button" class="rfh-edit" data-id="${h.id}" title="Correct this refund">✏️ Edit</button>
            <button type="button" class="rfh-receipt" data-id="${h.id}" data-no="${esc(h.number)}" title="The refund receipt">🧾 Refund receipt</button>
            <button type="button" class="rfh-invoice" data-id="${h.id}" data-no="${esc(h.invoice)}" title="The invoice this refund came off">📄 Original invoice</button>
            ${h.status !== 'failed' ? `<button type="button" class="rfh-resend" data-id="${h.id}" title="Email the refund receipt again, to the family or anyone else">📧 Email receipt again</button>` : ''}
          </td>
        </tr>`).join('')}</tbody></table></div>`;
      body.querySelectorAll('.rfh-receipt').forEach((b) => b.addEventListener('click', () => openRefundPdf(b.getAttribute('data-id'), 'receipt', 'Refund receipt ' + b.getAttribute('data-no'))));
      body.querySelectorAll('.rfh-invoice').forEach((b) => b.addEventListener('click', () => openRefundPdf(b.getAttribute('data-id'), 'invoice', 'Invoice ' + (b.getAttribute('data-no') || ''))));
      body.querySelectorAll('.rfh-view').forEach((b) => b.addEventListener('click', () => viewRefund(b.getAttribute('data-id'))));
      body.querySelectorAll('.rfh-edit').forEach((b) => b.addEventListener('click', () => editRefund(b.getAttribute('data-id'))));
      body.querySelectorAll('.rfh-resend').forEach((b) => b.addEventListener('click', () => resendRefund(b.getAttribute('data-id'))));
      // The portal's one pager (KT.pagerBar), so the table filter knows the screen pages it.
      const pages = Math.max(1, Math.ceil(res.total / res.per));
      pager.innerHTML = '';
      if (pages > 1 && window.KT && KT.pagerBar) {
        pager.classList.add('kt-pager-bar');
        KT.pagerBar(pager, hist.page, pages, (p) => { hist.page = p; loadHistory(); });
      }
    }

    /* VIEW / EDIT / RECEIPT / ORIGINAL INVOICE from the History ⋮ (2026-12-02, Anthony: "where does it show the sign off
       and signature ... link the original invoice ... ability to edit a refund as well and view the receipt"). Files open
       in the portal's viewer (KT.openFile), the record in the house popup. */
    function openRefundPdf(id, what, title) {
      const url = apiBase() + '/refunds/' + id + '/' + what;
      if (window.KT && KT.openFile && KT.fetchFileBlob) {
        KT.openFile(() => KT.fetchFileBlob(url), { title: title, filename: title.trim() + '.pdf', mime: 'application/pdf' });
      } else {
        downloadAuthed('/refunds/' + id + '/' + what, title.trim() + '.pdf');
      }
    }
    const kv = (k, v) => `<div style="display:grid;grid-template-columns:150px 1fr;gap:10px;padding:6px 0;border-bottom:1px solid #F1F5F9;font-size:13px;"><div style="color:#64748B;">${esc(k)}</div><div style="color:#0F172A;font-weight:600;min-width:0;overflow-wrap:anywhere;">${v}</div></div>`;
    const sect = (t) => `<div style="font-size:11.5px;font-weight:800;letter-spacing:.5px;text-transform:uppercase;color:#64748B;margin:16px 0 4px;">${esc(t)}</div>`;
    const sigBlock = (who, s) => !who ? '' : `${kv('Signed by', esc(who.name || '—'))}
      ${(who.stamp || []).map((l) => { const i = String(l).indexOf(':'); return i > 0 ? kv(String(l).slice(0, i), esc(String(l).slice(i + 1).trim())) : kv('', esc(l)); }).join('')}
      ${who.signature ? `<div style="margin-top:8px;padding:8px;border:1px solid #E2E8F0;border-radius:10px;background:#fff;display:inline-block;"><img src="${esc(who.signature)}" alt="Signature of ${esc(who.name || '')}" style="display:block;max-width:320px;max-height:120px;"></div>` : kv('Signature', 'Not on file')}`;
    async function viewRefund(id) {
      let d;
      try { d = await Api.get('/refunds/' + id); } catch (e) { (window.KT && KT.toast) && KT.toast((e && e.message) || 'Could not open that refund.', 'error'); return; }
      const body = document.createElement('div');
      body.innerHTML = sect('The refund')
        + kv('Refund', esc(d.number)) + kv('Amount', `<span style="font-size:15px;">${fmtMoney(d.amount)}</span>`) + kv('Date', esc(d.date || '—'))
        + kv('Status', esc(d.status === 'succeeded' ? 'Refunded' : d.status === 'pending' ? 'On its way' : d.status === 'manual' ? 'Approved' : d.status))
        + kv('Paid back', esc(d.via)) + kv('Invoice after', esc(d.invoice_after)) + kv('Family', esc(d.family))
        + kv('Reason', esc(d.reason || '—')) + (d.notes ? kv('Notes', esc(d.notes)) : '')
        + sect('Original invoice and payment')
        + kv('Invoice', esc(d.original.invoice || '—') + (d.original.has_invoice ? ` <button type="button" class="kt-btn" data-rv-inv style="font-size:12px;padding:3px 10px;margin-left:6px;">📄 Open invoice</button>` : ''))
        + kv('Original payment', esc(d.original.payment || '—')) + kv('Original receipt', esc(d.original.receipt || '—'))
        + sect('Approved by') + sigBlock(d.approval)
        + (d.edit ? sect('Last edited') + kv('Edited by', esc(d.edit.by || d.edit.name || '—')) + kv('When', esc(d.edit.at || '—')) + kv('Why', esc(d.edit.note || '—')) + sigBlock(d.edit) : '');
      const ib = body.querySelector('[data-rv-inv]');
      if (ib) ib.onclick = () => openRefundPdf(d.id, 'invoice', 'Invoice ' + (d.original.invoice || ''));
      KT.Shell.Modal.open({ title: '↩ Refund ' + d.number, body: body, large: true, actions: [
        { label: 'Close' },
        { label: '🧾 Refund receipt', handler: () => { openRefundPdf(d.id, 'receipt', 'Refund receipt ' + d.number); } },
        ...(d.status !== 'failed' ? [{ label: '📧 Email receipt again', handler: () => { resendRefund(d.id, d); } }] : []),
        { label: '✏️ Edit', primary: true, handler: () => { editRefund(d.id, d); } },
      ] });
    }
    /* EMAIL RECEIPT AGAIN (2026-12-02, Anthony: "kebab add email refund receipt again option to send to parent and use a
       popup to allow to add any other emails or notes"). The family is a tick box (never pre-ticked: no default
       recipient), other addresses and a note are optional; POST /refunds/{id}/resend sends the refund email again. */
    async function resendRefund(id, d0) {
      let d = d0;
      if (!d || !d.receipt_to) { try { d = await Api.get('/refunds/' + id); } catch (e) { (window.KT && KT.toast) && KT.toast((e && e.message) || 'Could not open that refund.', 'error'); return; } }
      const fam = d.receipt_to || [];
      const inp = 'width:100%;padding:9px;border:1px solid #E2E8F0;border-radius:8px;font-family:inherit;';
      const lab = (t) => `<label style="font-size:13px;font-weight:600;margin-top:12px;display:block;">${esc(t)}</label>`;
      const body = document.createElement('div');
      body.innerHTML = `<div style="font-size:12.5px;color:#64748B;">${esc(d.number)} · ${esc(d.family)} · ${fmtMoney(d.amount)} · invoice ${esc(d.original.invoice || '—')}</div>
        <div style="font-size:12.5px;color:#64748B;margin-top:4px;">The same email as the refund, with the refund receipt and the updated invoice attached.</div>
        <label style="display:flex;gap:8px;align-items:flex-start;margin-top:12px;font-size:13.5px;font-weight:600;cursor:${fam.length ? 'pointer' : 'default'};">
          <input type="checkbox" id="rfs-parent" ${fam.length ? '' : 'disabled'} style="margin-top:2px;">
          <span>Send to the family${fam.length ? `<span style="display:block;font-weight:400;font-size:12.5px;color:#64748B;">${fam.map((g) => esc((g.name ? g.name + ' · ' : '') + g.email)).join('<br>')}</span>`
            : '<span style="display:block;font-weight:400;font-size:12.5px;color:#64748B;">No family email address on file.</span>'}</span>
        </label>
        ${lab('Other emails (optional)')}<textarea id="rfs-emails" rows="2" style="${inp}" placeholder="name@example.com, another@example.com"></textarea>
        <div style="font-size:11.5px;color:#64748B;margin-top:4px;">Separate with commas or new lines. Up to 10. Each person gets their own email.</div>
        ${lab('Note (optional)')}<textarea id="rfs-note" rows="3" maxlength="1000" style="${inp}" placeholder="Shown in the email above the refund details"></textarea>
        <div id="rfs-msg" style="min-height:18px;margin-top:8px;font-size:12.5px;color:#991B1B;"></div>`;
      const msg = body.querySelector('#rfs-msg');
      KT.Shell.Modal.open({ title: '📧 Email refund receipt ' + d.number, body: body, actions: [
        { label: 'Cancel' },
        { label: '📧 Send', primary: true, busyLabel: 'Sending…', handler: () => {
          msg.textContent = '';
          const toParent = body.querySelector('#rfs-parent').checked;
          const emails = body.querySelector('#rfs-emails').value.split(/[\s,;]+/).map((x) => x.trim()).filter(Boolean);
          const bad = emails.filter((x) => !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(x));
          if (bad.length) { msg.textContent = '"' + bad[0] + '" is not an email address.'; return false; }
          if (emails.length > 10) { msg.textContent = 'Add at most 10 other email addresses.'; return false; }
          if (!toParent && !emails.length) { msg.textContent = 'Tick the family or add at least one email address.'; return false; }
          return Api.post('/refunds/' + d.id + '/resend', { to_parent: toParent, emails: emails, note: body.querySelector('#rfs-note').value.trim() }).then((r) => {
            (window.KT && KT.toast) && KT.toast('Refund receipt ' + d.number + ' sent to ' + (r.sent_to || []).join(', ')
              + ((r.skipped || []).length ? ' · not sent to ' + r.skipped.join(', ') + ' (an earlier email bounced)' : ''), (r.skipped || []).length ? 'warning' : 'success');
          }).catch((e) => { msg.textContent = (e && e.message) || 'The receipt could not be sent.'; return false; });
        } },
      ] });
    }
    async function editRefund(id, d0) {
      let d = d0;
      if (!d) { try { d = await Api.get('/refunds/' + id); } catch (e) { (window.KT && KT.toast) && KT.toast((e && e.message) || 'Could not open that refund.', 'error'); return; } }
      const money = d.can_change_money;
      const reasons = [['requested_by_customer', 'Family requested it'], ['overpayment', 'Overpayment'], ['duplicate', 'Duplicate charge'], ['vacation_credit', 'Vacation credit'], ['goodwill', 'Goodwill']];
      if (d.reason_code && !reasons.some((x) => x[0] === d.reason_code)) reasons.push([d.reason_code, d.reason]);
      const vias = (d.refund_methods || []).slice();
      if (money && d.refund_method && !vias.some((v) => v.value === d.refund_method) && d.refund_method !== 'manual') vias.push({ value: d.refund_method, label: d.via });
      const inp = 'width:100%;padding:9px;border:1px solid #E2E8F0;border-radius:8px;';
      const lab = (t) => `<label style="font-size:13px;font-weight:600;margin-top:10px;display:block;">${esc(t)}</label>`;
      const body = document.createElement('div');
      body.innerHTML = `<div style="font-size:12.5px;color:#64748B;">${esc(d.number)} · ${esc(d.family)} · invoice ${esc(d.original.invoice || '—')}</div>
        ${lab('Amount')}<input id="rfe-amt" type="number" step="0.01" min="0.01" max="${d.max_amount}" value="${Number(d.amount).toFixed(2)}" style="${inp}" ${money ? '' : 'disabled'}>
        <div style="font-size:11.5px;color:#64748B;margin-top:4px;">${money ? 'At most ' + fmtMoney(d.max_amount) + ' of this payment can be refunded.' : 'This refund went back to the card through the processor, so the amount and how it was paid stay as they are.'}</div>
        ${lab('How the refund is paid')}<select id="rfe-via" style="${inp}" ${money ? '' : 'disabled'}>
          ${money ? '' : `<option>${esc(d.via)}</option>`}
          ${money && d.refund_method === 'manual' ? '<option value="">Recorded (choose how it was paid)</option>' : ''}
          ${money ? vias.map((v) => `<option value="${esc(v.value)}" ${v.value === d.refund_method ? 'selected' : ''}>${esc(v.label)}</option>`).join('') : ''}
        </select>
        ${lab('The invoice after this refund')}<select id="rfe-bal" style="${inp}">
          <option value="reopen" ${d.reopens_balance ? 'selected' : ''}>Keep it as billed: the balance goes back up by this amount</option>
          <option value="reduce" ${d.reopens_balance ? '' : 'selected'}>Take this amount off the invoice: the balance stays the same</option>
        </select>
        ${lab('Reason')}<select id="rfe-reason" style="${inp}">${reasons.map((x) => `<option value="${esc(x[0])}" ${x[0] === d.reason_code ? 'selected' : ''}>${esc(x[1])}</option>`).join('')}</select>
        ${lab('Notes')}<textarea id="rfe-notes" rows="2" style="${inp}font-family:inherit;">${esc(d.notes || '')}</textarea>
        ${lab('What changed and why')}<textarea id="rfe-why" rows="2" style="${inp}font-family:inherit;" placeholder="e.g. Amount corrected to the 7 subsidy days"></textarea>
        <div style="margin-top:14px;padding-top:12px;border-top:1px solid #E2E8F0;">
          ${lab('Your name')}<input id="rfe-name" type="text" placeholder="Your full name" style="${inp}">
          ${lab('Signature')}<div style="font-size:12px;color:#64748B;margin-bottom:6px;">Stored with this change, along with the date and time. The original approval is kept.</div>
          <div id="rfe-pad"></div>
        </div>
        <label style="display:flex;gap:8px;align-items:center;margin-top:12px;font-size:13px;cursor:pointer;"><input id="rfe-notify" type="checkbox"> Email the family the updated refund (with the refund receipt and their invoice)</label>
        <div id="rfe-msg" style="min-height:18px;margin-top:8px;font-size:12.5px;color:#991B1B;"></div>`;
      const pad = (window.KT && KT.signaturePadInline) ? KT.signaturePadInline(body.querySelector('#rfe-pad'), { hint: 'Sign here to approve this change' }) : null;
      const msg = body.querySelector('#rfe-msg');
      KT.Shell.Modal.open({ title: '✏️ Edit refund ' + d.number, body: body, large: true, actions: [
        { label: 'Cancel' },
        { label: 'Save changes', primary: true, busyLabel: 'Saving…', handler: () => {
          msg.textContent = '';
          const why = body.querySelector('#rfe-why').value.trim();
          const name = body.querySelector('#rfe-name').value.trim();
          const amt = parseFloat(body.querySelector('#rfe-amt').value);
          if (money && !(amt > 0)) { msg.textContent = 'Enter the refund amount.'; return false; }
          if (money && amt > Number(d.max_amount) + 0.005) { msg.textContent = 'That is more than the ' + fmtMoney(d.max_amount) + ' that can be refunded.'; return false; }
          if (why.length < 3) { msg.textContent = 'Say what changed and why.'; return false; }
          if (name.length < 2) { msg.textContent = 'Type your full name to approve this change.'; return false; }
          if (!pad || pad.isEmpty()) { msg.textContent = 'Please sign in the box to approve this change.'; return false; }
          const payload = { balance: body.querySelector('#rfe-bal').value, reason: body.querySelector('#rfe-reason').value,
            notes: body.querySelector('#rfe-notes').value, edit_note: why, signed_name: name, signature: pad.toDataURL(),
            notify: body.querySelector('#rfe-notify').checked };
          if (money) { payload.amount = Number(amt.toFixed(2)); const v = body.querySelector('#rfe-via').value; if (v) payload.refund_via = v; }
          return Api.patch('/refunds/' + d.id, payload).then((r) => {
            (window.KT && KT.toast) && KT.toast('Refund ' + d.number + ' updated' + (r && r.emailed ? ' · family emailed' : ''), 'success');
            loadHistory();
          }).catch((e) => { msg.textContent = (e && e.message) || 'The change could not be saved.'; return false; });
        } },
      ] });
    }

    // v22p98: populate a picker of recent payments so no raw Payment ID is needed.
    (async () => {
      const sel = document.getElementById('rf-picker');
      try {
        const res = await Api.get('/refunds/recent-payments');
        const pays = res.data || [];
        window.__rfEntries = pays;
        /* Both kinds in one list. A 'payment' is a receipt already on file; an
           'external' is an invoice holding money that never got one, which is all of
           iLearn's $40,261.54 — the receipt is written if it is actually refunded. */
        sel.innerHTML = pays.length
          ? '<option value="">— Choose a payment —</option>' + pays.map((p, i) =>
              `<option value="${i}">${esc(p.family_name)} · ${fmtMoney(p.refundable)} refundable · ${p.reference ? esc(p.reference) : '#' + p.id}${p.date ? ' · ' + fmtDate(p.date) : ''}${p.refunded > 0 ? ' · ' + fmtMoney(p.refunded) + ' already refunded' : ''}</option>`).join('')
          : '<option value="">Nothing on this agency has money that can be refunded</option>';
        sel.onchange = () => {
          /* "" is the placeholder, and +"" is 0 — a real index. Checked as a string
             first, or picking "— Choose a payment —" loads the first family on the
             list and offers to refund them. */
          if (sel.value === '') { document.getElementById('rf-detail').innerHTML = ''; return; }
          const e = (window.__rfEntries || [])[Number(sel.value)];
          if (!e) return;
          // #rf-pid is gone — the manual field takes an invoice number now.
          const lk = document.getElementById('rf-lookup');
          if (lk) lk.innerHTML = '';
          if (e.kind === 'external') { loadInvoice(e); } else { loadPayment(e.id); }
        };
      } catch (e) { sel.innerHTML = '<option value="">Could not load payments — enter an ID below</option>'; }
    })();
    const _rfLoad = main.querySelector('#rf-load');
    if (_rfLoad) _rfLoad.onclick = () => lookupInvoice();
    const _rfInv = main.querySelector('#rf-inv');
    // Enter should work — nobody types a number then reaches for the mouse.
    if (_rfInv) _rfInv.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); lookupInvoice(); } });

    /* One number can belong to several invoices — 'PINVO-05082026' belongs to eleven
       families — so every match is listed and a person chooses. Picking one for them
       would eventually offer to refund a stranger. */
    async function lookupInvoice() {
      const box = document.getElementById('rf-lookup');
      const num = (document.getElementById('rf-inv').value || '').trim();
      document.getElementById('rf-detail').innerHTML = '';
      if (!num) { box.innerHTML = '<div style="color:#64748B;font-size:12.5px;">Enter an invoice number.</div>'; return; }
      box.innerHTML = '<div style="color:#64748B;font-size:12.5px;">Looking for ' + esc(num) + '…</div>';
      try {
        const r = await Api.get('/refunds/lookup?number=' + encodeURIComponent(num));
        const ms = r.matches || [];
        if (!ms.length) {
          box.innerHTML = `<div style="background:#FEF3C7;color:#92400E;padding:11px 13px;border-radius:8px;font-size:12.5px;">
            No invoice found with the number ${esc(num)}. Check the number, or choose the family from the list above.</div>`;
          return;
        }
        if (ms.length === 1 && ms[0].refundable > 0.005) { box.innerHTML = ''; openMatch(ms[0]); return; }
        box.innerHTML = `<div style="font-size:12.5px;color:#334155;margin-bottom:6px;">${ms.length} invoice${ms.length > 1 ? 's' : ''} with that number${ms.length > 1 ? ' — choose the right family' : ''}:</div>`
          + ms.map((m, i) => `<div style="display:flex;gap:10px;align-items:center;padding:9px 11px;border:1px solid #E2E8F0;border-radius:9px;margin-bottom:6px;">
              <div style="flex:1;min-width:0;">
                <strong>${esc(m.family_name || '—')}</strong>
                <div style="font-size:11.5px;color:#64748B;">${esc(m.number)} · ${esc(m.method)} · billed ${fmtMoney(m.total)} · received ${fmtMoney(m.amount)}</div>
                ${m.reason ? `<div style="font-size:11.5px;color:#B45309;margin-top:2px;">${esc(m.reason)}</div>` : ''}
              </div>
              <div style="text-align:right;white-space:nowrap;">
                <div style="font-size:10.5px;color:#64748B;text-transform:uppercase;font-weight:800;">Refundable</div>
                <div style="font-weight:800;">${fmtMoney(m.refundable)}</div>
              </div>
              ${m.refundable > 0.005 ? `<button class="kt-btn kt-btn-primary" data-match="${i}" style="font-size:12px;padding:6px 12px;">Refund</button>` : ''}
            </div>`).join('');
        box.querySelectorAll('[data-match]').forEach(b => {
          b.onclick = () => { box.innerHTML = ''; openMatch(ms[+b.dataset.match]); };
        });
      } catch (e) {
        box.innerHTML = `<div style="background:#FEE2E2;color:#991B1B;padding:11px 13px;border-radius:8px;font-size:12.5px;">${esc(e.message || 'Could not look that up.')}</div>`;
      }
    }

    /* A native invoice already has a receipt, so its existing panel (with the refund
       history on it) is the better one. An external invoice has none until it is
       refunded, which is what loadInvoice handles. Both support partial and full. */
    function openMatch(m) {
      if (m.kind === 'native' && m.payment_id) { loadPayment(m.payment_id); return; }
      loadInvoice({
        kind: 'external', id: m.id, reference: m.number, amount: m.amount,
        refunded: m.refunded, refundable: m.refundable, method: m.method,
        refund_methods: m.refund_methods,   // how it can be paid back (RefundVia)
      });
    }
    async function loadPayment(pid) {
      if (!pid) return;
      const r = await Api.get(`/refunds/payment/${pid}`);
      const det = document.getElementById('rf-detail');
      if (det && !det.__rfpActs) {
        det.__rfpActs = true;
        det.addEventListener('click', (ev) => {
          const b = ev.target.closest && ev.target.closest('[data-rfp]');
          if (!b) return;
          const id = b.getAttribute('data-id');
          if (b.getAttribute('data-rfp') === 'view') viewRefund(id);
          else if (b.getAttribute('data-rfp') === 'resend') resendRefund(id);
          else if (b.getAttribute('data-rfp') === 'receipt') openRefundPdf(id, 'receipt', 'Refund receipt RF-' + String(id).padStart(6, '0'));
        });
      }
      document.getElementById('rf-detail').innerHTML = `
        <div class="kt-kpi-grid">
          <div class="kt-kpi"><div class="kt-kpi-label">Payment amount</div><div class="kt-kpi-value">${fmtMoney(r.payment.amount)}</div></div>
          <div class="kt-kpi kt-kpi-warning"><div class="kt-kpi-label">Already refunded</div><div class="kt-kpi-value">${fmtMoney(r.total_refunded)}</div></div>
          <div class="kt-kpi kt-kpi-success"><div class="kt-kpi-label">Refundable</div><div class="kt-kpi-value">${fmtMoney(r.remaining_refundable)}</div></div>
        </div>
        <h3 style="margin-top:18px;font-size:15px;color:#0F172A;">Refund history</h3>
        <table><thead><tr><th>Date</th><th>Amount</th><th>Reason</th><th>Status</th><th></th></tr></thead>
        <tbody>${(r.data || []).map(rf => `<tr>
          <td>${fmtDate(rf.refunded_at)}</td>
          <td>${fmtMoney(rf.amount)}</td>
          <td>${esc(rf.reason || '')}</td>
          <td><span class="kt-pill ${rf.status === 'succeeded' ? 'kt-pill-success' : rf.status === 'failed' ? 'kt-pill-danger' : 'kt-pill-warning'}">${esc(rf.status)}</span></td>
          <td style="text-align:center;white-space:nowrap;">
            <button type="button" data-rfp="view" data-id="${rf.id}" title="View this refund and who signed it off">👁 View</button>
            ${rf.status !== 'failed' ? `<button type="button" data-rfp="receipt" data-id="${rf.id}" title="The refund receipt">🧾 Refund receipt</button>
            <button type="button" data-rfp="resend" data-id="${rf.id}" title="Email the refund receipt again, to the family or anyone else">📧 Email receipt again</button>` : ''}
          </td></tr>`).join('') || '<tr><td colspan="5" style="text-align:center;padding:24px;color:#64748B;">No prior refunds.</td></tr>'}</tbody></table>
        <div style="max-width:440px;">
        <h3 style="margin-top:18px;font-size:15px;color:#0F172A;">Issue new refund</h3>
        <label style="font-size:13px;font-weight:600;">Amount</label>
        <input id="rf-amt" type="number" step="0.01" max="${r.remaining_refundable}" min="0.01" style="width:100%;padding:9px;border:1px solid #E2E8F0;border-radius:8px;">
        <label style="font-size:13px;font-weight:600;margin-top:10px;display:block;">Reason</label>
        <select id="rf-reason" style="width:100%;padding:9px;border:1px solid #E2E8F0;border-radius:8px;">
          <option value="requested_by_customer">Customer requested</option>
          <option value="duplicate">Duplicate charge</option>
          <option value="overpayment">Overpayment</option>
          <option value="goodwill">Goodwill</option>
          <option value="vacation_credit">Vacation credit</option>
        </select>
        <label style="font-size:13px;font-weight:600;margin-top:10px;display:block;">Notes</label>
        <textarea id="rf-notes" rows="3" style="width:100%;padding:9px;border:1px solid #E2E8F0;border-radius:8px;font-family:inherit;"></textarea>
        <label style="font-size:13px;font-weight:600;margin-top:10px;display:block;">How the refund is paid</label>
        <select id="rf-via" style="width:100%;padding:9px;border:1px solid #E2E8F0;border-radius:8px;">
          ${(r.refund_methods || []).length === 1 ? '' : '<option value="">Choose…</option>'}
          ${(r.refund_methods || []).map(m => `<option value="${esc(m.value)}">${esc(m.label)}</option>`).join('')}
        </select>
        <label style="font-size:13px;font-weight:600;margin-top:10px;display:block;">The invoice after this refund</label>
        <select id="rf-bal" style="width:100%;padding:9px;border:1px solid #E2E8F0;border-radius:8px;">
          <option value="">Choose…</option>
          <option value="reopen">Keep it as billed: the balance goes back up by this amount</option>
          <option value="reduce">Take this amount off the invoice: the balance stays the same</option>
        </select>
        <div style="margin-top:14px;padding-top:12px;border-top:1px solid #E2E8F0;">
          <label style="font-size:13px;font-weight:600;display:block;">Your name</label>
          <input id="rf-name" type="text" placeholder="Your full name" style="width:100%;padding:9px;border:1px solid #E2E8F0;border-radius:8px;">
          <label style="font-size:13px;font-weight:600;margin-top:10px;display:block;">Signature</label>
          <div style="font-size:12px;color:#64748B;margin-bottom:6px;">Stored with the refund, along with the date and time.</div>
          <div id="rf-pad"></div>
          <button id="rf-clear" type="button" class="kt-btn" style="margin-top:6px;font-size:12px;padding:4px 10px;">Clear signature</button>
        </div>
        <button id="rf-go" class="kt-btn kt-btn-danger" style="margin-top:14px;">Issue refund</button>
        <div id="rf-out" style="margin-top:10px;"></div>
        </div>
      `;
      /* The server requires a signature on every route that can refund, so this
         screen captures one too — otherwise the change that made refunds accountable
         would simply have broken this page. */
      const _rfPadHost = main.querySelector('#rf-pad');
      const _rfPad = (_rfPadHost && window.KT && KT.signaturePadInline)
        ? KT.signaturePadInline(_rfPadHost, { hint: 'Sign here to approve' })
        : null;
      const _rfClear = main.querySelector('#rf-clear');
      if (_rfClear && _rfPad) _rfClear.onclick = () => _rfPad.clear();

      const _rfGo = main.querySelector('#rf-go');
      if (_rfGo) _rfGo.onclick = async () => {
        const amt = parseFloat(document.getElementById('rf-amt').value);
        const _say = (m) => (window.KT && window.KT.toast) ? KT.toast(m, 'info') : alert(m);
        if (!amt) return _say('Amount required');
        const _name = (document.getElementById('rf-name').value || '').trim();
        if (_name.length < 2) return _say('Type your full name to approve this refund.');
        if (!_rfPad || _rfPad.isEmpty()) return _say('Please sign in the box to approve this refund.');
        const _bal = document.getElementById('rf-bal').value;
        if (!_bal) return _say('Choose what happens to the invoice after this refund.');
        const _via = document.getElementById('rf-via').value;
        if (!_via) return _say('Choose how the refund is paid.');
        try {
          const out = await Api.post('/refunds', {
            payment_id: pid, amount: amt,
            reason: document.getElementById('rf-reason').value,
            notes: document.getElementById('rf-notes').value,
            signature: _rfPad.toDataURL(),
            signed_name: _name, balance: _bal, refund_via: _via,
          });
          var _done = `<div style="background:#DCFCE7;color:#166534;padding:14px;border-radius:8px;">✓ Refund ${out.status} (${out.stripe_refund_id || 'manual'})</div>`;
          /* A manual refund has moved no money — the invoice is reversed and the family
             has been told their centre will arrange it. Offering the transfer here is
             the difference between that promise being kept and being remembered. */
          if (out.payout) {
            _done += `<div style="margin-top:10px;background:#FFF7ED;border:1px solid #FED7AA;color:#9A3412;padding:14px;border-radius:8px;">
              <div style="font-weight:800;margin-bottom:4px;">No money has been sent yet</div>
              <div style="font-size:13px;margin-bottom:10px;">This refund is recorded against the invoice, and
                ${esc(out.payout.name)} has been told you will arrange payment.</div>
              <button id="rf-payout" class="kt-btn kt-btn-primary" type="button">Send $${Number(out.payout.amount).toFixed(2)} by Interac now</button>
              <button id="rf-nopayout" class="kt-btn" type="button" style="margin-left:6px;">I'll arrange it myself</button>
            </div>`;
          }
          document.getElementById('rf-out').innerHTML = _done;
          if (out.payout) {
            var _po = document.getElementById('rf-payout');
            var _no = document.getElementById('rf-nopayout');
            if (_no) _no.onclick = function () { document.getElementById('rf-out').innerHTML = _done.split('<div style="margin-top:10px;')[0]; };
            if (_po) _po.onclick = async function () {
              _po.disabled = true; _po.textContent = 'Sending…';
              try {
                var r2 = await Api.post('/director/zum/send', {
                  user_id: out.payout.user_id,
                  amount: out.payout.amount,
                  comment: 'Refund of payment #' + pid,
                });
                document.getElementById('rf-out').innerHTML =
                  `<div style="background:#DCFCE7;color:#166534;padding:14px;border-radius:8px;">✓ ${esc(r2.message || 'Sent.')}</div>`;
              } catch (e2) {
                // The server's own sentence — "not enough balance in wallet" is actionable.
                _po.disabled = false; _po.textContent = 'Try again';
                document.getElementById('rf-out').insertAdjacentHTML('beforeend',
                  `<div style="margin-top:8px;background:#FEE2E2;color:#991B1B;padding:12px;border-radius:8px;">${esc(e2.message || 'That could not be sent.')}</div>`);
              }
            };
          }
          // The panel already knows which payment it is showing.
          setTimeout(() => loadPayment(pid), 2500);
        } catch (e) { document.getElementById('rf-out').innerHTML = `<div style="background:#FEE2E2;color:#991B1B;padding:14px;border-radius:8px;">${esc(e.message || 'Failed')}</div>`; }
      };
    }
  }

  /* An invoice holding money that never got a receipt row.

     All of iLearn's $40,261.54 is this shape: the integration writes external_invoices
     and no payment, so there is nothing for loadPayment to fetch and no refund history
     to list. The receipt is written by the server at the moment a refund is approved.

     Separate from loadPayment for that reason, but it posts to /refunds/invoice, so the
     guards, the signature, the audit row and the ledger effect are identical. */
  function loadInvoice(entry) {
    if (!entry) return;
    document.getElementById('rf-detail').innerHTML = `
      <div class="kt-kpi-grid">
        <div class="kt-kpi"><div class="kt-kpi-label">Received</div><div class="kt-kpi-value">${fmtMoney(entry.amount)}</div></div>
        <div class="kt-kpi kt-kpi-success"><div class="kt-kpi-label">Refundable</div><div class="kt-kpi-value">${fmtMoney(entry.refundable)}</div></div>
        <div class="kt-kpi"><div class="kt-kpi-label">Invoice</div><div class="kt-kpi-value" style="font-size:16px;">${esc(entry.reference || ('#' + entry.id))}</div></div>
      </div>
      <div style="margin-top:14px;padding:11px 13px;background:#EEF2FF;border:1px solid #C7D2FE;border-radius:9px;color:#3730A3;font-size:12.5px;">
        This money was received in ${esc(entry.method || 'the source system')} and has no payment record here yet.
        Approving a refund creates that record first, so the refund has something to reverse.
      </div>
      <div style="max-width:440px;">
      <h3 style="margin-top:18px;font-size:15px;color:#0F172A;">Issue new refund</h3>
      <label style="font-size:13px;font-weight:600;">Amount</label>
      <input id="rfi-amt" type="number" step="0.01" max="${entry.refundable}" min="0.01" value="${Number(entry.refundable).toFixed(2)}" style="width:100%;padding:9px;border:1px solid #E2E8F0;border-radius:8px;">
      <div style="font-size:11.5px;color:#64748B;margin-top:4px;">At most ${fmtMoney(entry.refundable)} can be refunded against this invoice.</div>
      <label style="font-size:13px;font-weight:600;margin-top:10px;display:block;">Reason</label>
      <select id="rfi-reason" style="width:100%;padding:9px;border:1px solid #E2E8F0;border-radius:8px;">
        <option value="requested_by_customer">Family requested it</option>
        <option value="overpayment">Overpayment</option>
        <option value="duplicate">Duplicate charge</option>
        <option value="vacation_credit">Vacation credit</option>
        <option value="goodwill">Goodwill</option>
      </select>
      <label style="font-size:13px;font-weight:600;margin-top:10px;display:block;">Notes</label>
      <textarea id="rfi-notes" rows="3" style="width:100%;padding:9px;border:1px solid #E2E8F0;border-radius:8px;font-family:inherit;"></textarea>
      <label style="font-size:13px;font-weight:600;margin-top:10px;display:block;">How the refund is paid</label>
        <select id="rfi-via" style="width:100%;padding:9px;border:1px solid #E2E8F0;border-radius:8px;">
          ${(entry.refund_methods || []).length === 1 ? '' : '<option value="">Choose…</option>'}
          ${(entry.refund_methods || []).map(m => `<option value="${esc(m.value)}">${esc(m.label)}</option>`).join('')}
        </select>
      <label style="font-size:13px;font-weight:600;margin-top:10px;display:block;">The invoice after this refund</label>
        <select id="rfi-bal" style="width:100%;padding:9px;border:1px solid #E2E8F0;border-radius:8px;">
          <option value="">Choose…</option>
          <option value="reopen">Keep it as billed: the balance goes back up by this amount</option>
          <option value="reduce">Take this amount off the invoice: the balance stays the same</option>
        </select>
      <div style="margin-top:14px;padding-top:12px;border-top:1px solid #E2E8F0;">
        <label style="font-size:13px;font-weight:600;display:block;">Your name</label>
        <input id="rfi-name" type="text" placeholder="Your full name" style="width:100%;padding:9px;border:1px solid #E2E8F0;border-radius:8px;">
        <label style="font-size:13px;font-weight:600;margin-top:10px;display:block;">Signature</label>
        <div style="font-size:12px;color:#64748B;margin-bottom:6px;">Stored with the refund, along with the date and time.</div>
        <div id="rfi-pad"></div>
        <button id="rfi-clear" type="button" class="kt-btn" style="margin-top:6px;font-size:12px;padding:4px 10px;">Clear signature</button>
      </div>
      <button id="rfi-go" class="kt-btn kt-btn-danger" style="margin-top:14px;">Issue refund</button>
      <div id="rfi-out" style="margin-top:10px;"></div>
      </div>`;

    const padHost = document.getElementById('rfi-pad');
    const pad = (padHost && window.KT && KT.signaturePadInline)
      ? KT.signaturePadInline(padHost, { hint: 'Sign here to approve' }) : null;
    const clr = document.getElementById('rfi-clear');
    if (clr && pad) clr.onclick = () => pad.clear();

    const go = document.getElementById('rfi-go');
    go.onclick = async () => {
      const out = document.getElementById('rfi-out');
      const fail = (m) => { out.innerHTML = `<div style="background:#FEE2E2;color:#991B1B;padding:12px;border-radius:8px;">${esc(m)}</div>`; };
      const amt = parseFloat(document.getElementById('rfi-amt').value);
      if (!(amt > 0)) return fail('Enter the amount to refund.');
      if (amt > Number(entry.refundable) + 0.005) return fail('That is more than the ' + fmtMoney(entry.refundable) + ' available on this invoice.');
      const name = (document.getElementById('rfi-name').value || '').trim();
      if (name.length < 2) return fail('Type your full name to approve this refund.');
      if (!pad || pad.isEmpty()) return fail('Please sign in the box to approve this refund.');
      const bal = document.getElementById('rfi-bal').value;
      if (!bal) return fail('Choose what happens to the invoice after this refund.');
      const via = document.getElementById('rfi-via').value;
      if (!via) return fail('Choose how the refund is paid.');

      go.disabled = true; go.textContent = 'Approving…';
      try {
        const res = await Api.post('/refunds/invoice', {
          kind: 'external', invoice_id: entry.id, amount: Number(amt.toFixed(2)),
          reason: document.getElementById('rfi-reason').value,
          notes: document.getElementById('rfi-notes').value,
          signature: pad.toDataURL(), signed_name: name, balance: bal, refund_via: via,
        });
        out.innerHTML = `<div style="background:#DCFCE7;color:#166534;padding:14px;border-radius:8px;">✓ Refund ${esc(res.status)} — ${fmtMoney(amt)} recorded against ${esc(entry.reference || ('#' + entry.id))}.${res.status === 'manual' ? ' No money has been sent yet; arrange the payment as usual.' : ''}</div>`;
        go.textContent = 'Refund recorded';
      } catch (e) {
        go.disabled = false; go.textContent = 'Issue refund';
        fail(e.message || 'The refund could not be recorded.');
      }
    };
  }

  // ============================ Custom report builder ============================
  async function renderReports(main) {
    main.setAttribute('data-kt-pretty', '1');
    main.innerHTML = '<div style="padding:24px;">Loading reports…</div>';
    const r = await Api.get('/reports').catch(() => ({ data: [], favorites: [], recent: [], report_types: {} }));
    main.innerHTML = `<div style="padding:24px;max-width:1800px;margin:0 auto;">
      <div class="kt-page-hero">
        <h2>📋 Reports</h2>
        <p>Build a report with any combination of columns + filters. Save it. Re-run any time.</p>
        <div class="kt-hero-actions"><button class="kt-btn kt-btn-ghost" id="rep-new">+ New report</button></div>
      </div>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-bottom:20px;">
        <div class="kt-card">
          <div class="kt-card-header"><h3 class="kt-card-title">⭐ Favourites</h3></div>
          ${(r.favorites || []).map(f => `<div style="padding:10px 0;border-bottom:1px solid #F1F5F9;display:flex;justify-content:space-between;align-items:center;">
            <div><strong>${esc(f.name)}</strong><div style="color:#64748B;font-size:12px;">${esc(r.report_types[f.report_type] || f.report_type)}</div></div>
            <button class="kt-btn kt-btn-primary" data-run="${f.id}" style="font-size:12px;padding:6px 12px;">Run</button>
          </div>`).join('') || '<div style="color:#64748B;">No favourites yet.</div>'}
        </div>
        <div class="kt-card">
          <div class="kt-card-header"><h3 class="kt-card-title">🕘 Recently run</h3></div>
          ${(r.recent || []).map(f => `<div style="padding:10px 0;border-bottom:1px solid #F1F5F9;display:flex;justify-content:space-between;align-items:center;">
            <div><strong>${esc(f.name)}</strong><div style="color:#64748B;font-size:12px;">last run ${fmtDate(f.last_run_at)}</div></div>
            <button class="kt-btn kt-btn-primary" data-run="${f.id}" style="font-size:12px;padding:6px 12px;">Run</button>
          </div>`).join('') || '<div style="color:#64748B;">No reports run yet.</div>'}
        </div>
      </div>
      <div class="kt-card">
        <div class="kt-card-header"><h3 class="kt-card-title">All saved reports</h3></div>
        <table>
          <thead><tr><th>Name</th><th>Type</th><th>Runs</th><th>Last run</th><th></th></tr></thead>
          <tbody>${(r.data || []).map(f => `<tr>
            <td><strong>${esc(f.name)}</strong>${f.is_favorite ? ' ⭐' : ''}</td>
            <td><span class="kt-pill kt-pill-info">${esc(r.report_types[f.report_type] || f.report_type)}</span></td>
            <td>${f.run_count}</td>
            <td>${f.last_run_at ? fmtDate(f.last_run_at) : '—'}</td>
            <td>
              <button class="kt-btn kt-btn-primary" data-run="${f.id}" style="font-size:12px;padding:6px 12px;">Run</button>
              <button class="kt-btn kt-btn-danger" data-del="${f.id}" style="font-size:12px;padding:6px 12px;margin-left:4px;">Delete</button>
            </td></tr>`).join('') || '<tr><td colspan="5" style="text-align:center;padding:30px;color:#64748B;">No reports yet.</td></tr>'}</tbody>
        </table>
      </div>
    </div>`;
    const _repNew = main.querySelector('#rep-new');
    if (_repNew) _repNew.onclick = () => openReportBuilder(r.report_types);
    main.querySelectorAll('button[data-run]').forEach(b => b.onclick = () => runReport(+b.dataset.run, r.report_types));
    main.querySelectorAll('button[data-del]').forEach(b => b.onclick = async () => {
      if (!await KT.confirm('Delete this saved report?')) return;
      await Api.delete(`/reports/${b.dataset.del}`);
      renderReports(main);
    });
  }
  function openReportBuilder(types) {
    const m = document.createElement('div');
    m.style.cssText = 'position:fixed;inset:0;background:rgba(15,23,42,0.55);z-index:99999;display:flex;align-items:center;justify-content:center;';
    m.innerHTML = `<div style="background:#fff;padding:28px;border-radius:14px;max-width:560px;width:92%;">
      <h3 style="margin:0 0 16px;color:#0F172A;">New report</h3>
      <label style="display:block;font-size:13px;font-weight:600;margin-bottom:4px;">Name</label>
      <input id="rb-name" style="width:100%;padding:9px;border:1px solid #E2E8F0;border-radius:8px;">
      <label style="display:block;font-size:13px;font-weight:600;margin:14px 0 4px;">Data source</label>
      <select id="rb-type" style="width:100%;padding:9px;border:1px solid #E2E8F0;border-radius:8px;">
        ${Object.entries(types || {}).map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join('')}
      </select>
      <label style="display:block;font-size:13px;font-weight:600;margin:14px 0 4px;">Sort by (column name)</label>
      <input id="rb-sort" placeholder="e.g. created_at, last_name" style="width:100%;padding:9px;border:1px solid #E2E8F0;border-radius:8px;">
      <label style="display:flex;align-items:center;gap:8px;margin-top:14px;font-size:13.5px;font-weight:600;">
        <input id="rb-share" type="checkbox"> Share with my agency
      </label>
      <label style="display:flex;align-items:center;gap:8px;font-size:13.5px;font-weight:600;">
        <input id="rb-fav" type="checkbox"> Add to favourites
      </label>
      <div style="margin-top:20px;text-align:right;">
        <button id="rb-cancel" style="background:#F1F5F9;border:0;padding:10px 18px;border-radius:8px;cursor:pointer;font-weight:600;">Cancel</button>
        <button id="rb-save" class="kt-btn kt-btn-primary" style="margin-left:8px;">Save report</button>
      </div></div>`;
    document.body.appendChild(m);
    m.querySelector('#rb-cancel').onclick = () => m.remove();
    m.querySelector('#rb-save').onclick = async () => {
      const r = await Api.post('/reports', {
        report_type: m.querySelector('#rb-type').value,
        name: m.querySelector('#rb-name').value,
        sort_column: m.querySelector('#rb-sort').value || null,
        is_shared: m.querySelector('#rb-share').checked,
      });
      if (m.querySelector('#rb-fav').checked) {
        await Api.patch(`/reports/${r.id}`, { is_favorite: true });
      }
      m.remove();
      renderReports(document.querySelector('main'));
    };
  }
  async function runReport(id, types) {
    const r = await Api.get(`/reports/${id}/run`);
    const m = document.createElement('div');
    m.style.cssText = 'position:fixed;inset:0;background:rgba(15,23,42,0.55);z-index:99999;display:flex;align-items:center;justify-content:center;padding:24px;';
    const rows = r.rows || [];
    const cols = rows.length ? Object.keys(rows[0]) : [];
    m.innerHTML = `<div style="background:#fff;padding:28px;border-radius:14px;max-width:1400px;width:96%;max-height:90vh;overflow:auto;">
      <h3 style="margin:0 0 8px;color:#0F172A;">${esc(r.name)}</h3>
      <div style="color:#475569;font-size:13px;margin-bottom:14px;">${esc(types[r.report_type] || r.report_type)} · ${r.count} rows</div>
      <table style="width:100%;border-collapse:separate;border-spacing:0;">
        <thead><tr>${cols.map(c => `<th style="background:#F1F5F9;text-align:left;padding:10px 12px;font-size:11px;color:#475569;font-weight:700;letter-spacing:0.05em;text-transform:uppercase;border-bottom:2px solid #E2E8F0;">${esc(c)}</th>`).join('')}</tr></thead>
        <tbody>${rows.slice(0, 200).map(row => `<tr>${cols.map(c => `<td style="padding:8px 12px;border-bottom:1px solid #F1F5F9;font-size:13px;">${esc(row[c])}</td>`).join('')}</tr>`).join('')}</tbody>
      </table>
      <div style="text-align:right;margin-top:16px;"><button id="rep-close" class="kt-btn kt-btn-primary">Close</button></div>
    </div>`;
    document.body.appendChild(m);
    m.querySelector('#rep-close').onclick = () => m.remove();
  }

  // ============================ Video feed ============================
  async function renderVideoFeed(main) {
    main.setAttribute('data-kt-pretty', '1');
    main.innerHTML = '<div style="padding:24px;">Loading videos…</div>';
    const r = await Api.get('/videos/feed').catch(() => ({ data: [] }));
    main.innerHTML = `<div style="padding:24px;max-width:1800px;margin:0 auto;">
      <div class="kt-page-hero">
        <h2>🎬 Video feed</h2>
        <p>${(r.data || []).length} video(s). React with a heart / smile / clap.</p>
        ${r.can_upload ? '<div class="kt-hero-actions"><button class="kt-btn kt-btn-ghost" id="v-upload">+ Upload video</button></div>' : ''}
      </div>
      <div data-kt-list="1" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(360px,1fr));gap:18px;">
        ${(r.data || []).map(v => {
          const reacts = v.reactions || {};
          return `<div class="kt-card" style="padding:0;overflow:hidden;">
            <video src="${esc(v.url)}" controls style="width:100%;display:block;background:#000;max-height:300px;"></video>
            <div style="padding:14px 18px;">
              <div style="font-size:12.5px;color:#475569;">${fmtDate(v.taken_at)} · ${esc(v.uploader_name || '')}</div>
              <div style="font-size:13.5px;color:#0F172A;margin-top:6px;">${esc(v.caption || '')}</div>
              <div style="margin-top:10px;display:flex;flex-wrap:wrap;gap:6px;align-items:center;">
                ${['heart', 'smile', 'wow', 'celebrate', 'clap'].map(rx => {
                  const emoji = { heart: '❤️', smile: '😊', wow: '😮', celebrate: '🎉', clap: '👏' }[rx];
                  return `<button data-vid="${v.id}" data-rx="${rx}" style="background:#F1F5F9;border:0;padding:6px 10px;border-radius:14px;cursor:pointer;font-size:15px;">${emoji} ${reacts[rx] || 0}</button>`;
                }).join('')}
              </div></div></div>`;
        }).join('') || '<div class="kt-card" style="grid-column:1/-1;text-align:center;padding:60px;color:#64748B;">No videos yet.</div>'}
      </div>
    </div>`;
    const _vUp = main.querySelector('#v-upload');
    if (_vUp) _vUp.onclick = () => openVideoUpload();
    main.querySelectorAll('button[data-vid][data-rx]').forEach(b => b.onclick = async () => {
      await Api.post('/reactions', { target_type: 'video', target_id: +b.dataset.vid, reaction: b.dataset.rx });
      renderVideoFeed(main);
    });
  }
  function openVideoUpload() {
    const m = document.createElement('div');
    m.style.cssText = 'position:fixed;inset:0;background:rgba(15,23,42,0.55);z-index:99999;display:flex;align-items:center;justify-content:center;';
    m.innerHTML = `<div style="background:#fff;padding:28px;border-radius:14px;max-width:480px;width:92%;">
      <h3 style="margin:0 0 16px;color:#0F172A;">Share a video</h3>
      <input id="v-file" type="file" accept="video/mp4,video/quicktime,video/webm" style="width:100%;padding:9px;border:2px dashed #CBD5E1;border-radius:8px;background:#F8FAFC;">
      <div id="v-tags" style="margin-top:14px;"><div style="font-size:12.5px;color:#94A3B8;">Loading children…</div></div>
      <label style="display:block;font-size:13px;font-weight:600;margin:14px 0 4px;">Caption</label>
      <textarea id="v-cap" rows="3" style="width:100%;padding:9px;border:1px solid #E2E8F0;border-radius:8px;font-family:inherit;"></textarea>
      <div style="margin-top:20px;text-align:right;">
        <button id="v-cancel" style="background:#F1F5F9;border:0;padding:10px 18px;border-radius:8px;cursor:pointer;font-weight:600;">Cancel</button>
        <button id="v-go" class="kt-btn kt-btn-primary" style="margin-left:8px;">Upload</button>
      </div></div>`;
    document.body.appendChild(m);
    m.firstElementChild.style.maxHeight = '92vh'; m.firstElementChild.style.overflow = 'auto';
    /* Tag the children in it (2026-11-27), the same picker as photo sharing. Without tags a video reached no
       family: the parent feed shows a family only the videos that tag one of its children. The picker greys out
       children whose family said "do not photograph" and the server refuses them too. */
    let tagger = null;
    const say = (msg, kind) => { if (window.KT && KT.toast) KT.toast(msg, kind || 'info', 7000); };
    if (window.KT && KT.childTagger) {
      KT.childTagger.load().then((kids) => {
        const host = m.querySelector('#v-tags'); host.innerHTML = '';
        tagger = KT.childTagger.mount(host, { children: kids });
      }).catch(() => { m.querySelector('#v-tags').innerHTML = '<div style="font-size:12.5px;color:#B91C1C;">Could not load the children to tag.</div>'; });
    }
    m.querySelector('#v-cancel').onclick = () => m.remove();
    m.querySelector('#v-go').onclick = async () => {
      const f = m.querySelector('#v-file').files[0];
      if (!f) { say('Pick a video'); return; }
      const tagged = tagger ? tagger.value() : [];
      if (!tagged.length) { say('Tag at least one child so their family sees it.'); return; }
      const fd = new FormData(); fd.append('video', f); fd.append('caption', m.querySelector('#v-cap').value);
      fd.append('child_ids', JSON.stringify(tagged));
      try {
        const r = await fetch(apiBase() + '/videos', {
          method: 'POST', headers: { Authorization: 'Bearer ' + sessionStorage.getItem('kt_token') }, body: fd,
        });
        if (!r.ok) {
          let detail = 'Upload failed (' + r.status + ')';
          try {
            const j = await r.json();
            if (j.message) detail = j.message;
            if (j.errors) detail = Object.values(j.errors).flat().join('. ');
            if (r.status === 413) detail = 'File too large. Max video size is 50MB.';
          } catch (e) {}
          throw new Error(detail);
        }
        m.remove();
        let notice = '';
        try { notice = ((await r.json()) || {}).notice || ''; } catch (e) {}
        if (window.KT && window.KT.toast) window.KT.toast(notice || 'Video shared', notice ? 'info' : 'success', notice ? 9000 : undefined);
        renderVideoFeed(document.querySelector('main'));
      } catch (e) { say(e.message || 'The video could not be shared. Please try again.', 'error'); }
    };
  }

  // ============================ Immunization Due At Age ============================

  /* TWO VIEWS, NOT TWO CARDS STACKED.

     "Children needing attention" and "Schedule defaults" answer different questions and
     are used by different people on different days — one is the morning chase list, the
     other is a policy table somebody edits once a year. Stacked, the policy table pushed
     the chase list off the screen on a laptop and the schedule was read-only besides.
     Subtabs, so each is a whole screen when you are in it. (Anthony, 2026-09-10) */
  var IMS_TAB = 'due';

  function imsTabBar(active) {
    return [['due', '⚠️ Children due'], ['defaults', '💉 Schedule defaults']].map(function (t) {
      var on = t[0] === active;
      return '<button class="ims-tab" data-t="' + t[0] + '" type="button" style="padding:8px 16px;margin-right:8px;'
        + 'border:1px solid ' + (on ? '#1F6080' : '#D1D5DB') + ';border-radius:9px;background:'
        + (on ? '#1F6080' : '#fff') + ';color:' + (on ? '#fff' : '#374151')
        + ';font-weight:700;font-size:13.5px;cursor:pointer;">' + t[1] + '</button>';
    }).join('');
  }

  /* Months read as an age, not as a number. "18 months" is fine; "48 months" is a
     four-year-old and nobody thinks in 48s. */
  function imsAge(m) {
    m = Number(m) || 0;
    if (m < 24) { return m + ' month' + (m === 1 ? '' : 's'); }
    var y = Math.floor(m / 12), r = m % 12;
    return y + ' year' + (y === 1 ? '' : 's') + (r ? ' ' + r + ' mo' : '');
  }

  /* Add or edit one schedule row. The same dialog for both — a separate "add" form is
     how two things that should agree start disagreeing about what a dose looks like. */
  function imsEdit(row, after) {
    var isNew = !row || !row.id;
    var r = row || { vaccine: '', dose_label: '', due_at_age_months: 2, is_required: 1, notes: '' };

    var ov = document.createElement('div');
    ov.className = 'kt-scrim';
    ov.setAttribute('data-no-modal-guard', '1');
    ov.style.cssText = 'position:fixed;inset:0;z-index:2147479000;display:flex;align-items:flex-start;'
      + 'justify-content:center;padding:20px;overflow-y:auto;background:rgba(8,20,40,.55);';
    var lab = 'display:block;font-size:12px;font-weight:700;color:#475569;margin-bottom:4px;';
    var inp = 'width:100%;padding:9px 12px;border:1px solid #D1D5DB;border-radius:9px;font-size:14px;box-sizing:border-box;';
    ov.innerHTML =
      '<div style="background:#fff;border-radius:16px;max-width:520px;width:100%;margin:auto;overflow:hidden;box-shadow:0 30px 80px -20px rgba(8,20,40,.6);">'
      + '<div style="padding:18px 22px;border-bottom:1px solid #EEF2F7;display:flex;align-items:center;gap:12px;">'
      +   '<div style="font-size:17px;font-weight:800;color:#0F172A;">💉 ' + (isNew ? 'Add a schedule item' : 'Edit schedule item') + '</div>'
      +   '<button class="modal-close" type="button" aria-label="Close" data-kt-iconized="1" style="margin-left:auto;background:#F1F5F9;border:0;border-radius:9px;width:34px;height:34px;font-size:17px;cursor:pointer;color:#475569;">✕</button>'
      + '</div>'
      + '<div style="padding:18px 22px;display:grid;gap:12px;">'
      +   '<div><label style="' + lab + '">Vaccine *</label><input id="ims-v" style="' + inp + '" value="' + esc(r.vaccine) + '" placeholder="e.g. MMR"></div>'
      +   '<div><label style="' + lab + '">Dose *</label><input id="ims-d" style="' + inp + '" value="' + esc(r.dose_label) + '" placeholder="e.g. 1st dose"></div>'
      +   '<div><label style="' + lab + '">Due at age (months) *</label><input id="ims-m" type="number" min="0" max="300" style="' + inp + '" value="' + esc(r.due_at_age_months) + '">'
      +     '<div id="ims-age" style="font-size:12px;color:#64748B;margin-top:4px;"></div></div>'
      +   '<label style="display:flex;gap:9px;align-items:center;cursor:pointer;font-size:13.5px;font-weight:600;color:#334155;">'
      +     '<input id="ims-r" type="checkbox" style="width:18px;height:18px;accent-color:#1F6080;"' + (r.is_required ? ' checked' : '') + '> Required'
      +   '</label>'
      +   '<div><label style="' + lab + '">Notes</label><textarea id="ims-n" rows="2" style="' + inp + 'resize:vertical;">' + esc(r.notes || '') + '</textarea></div>'
      +   '<div id="ims-msg" style="font-size:13px;color:#B91C1C;min-height:18px;"></div>'
      + '</div>'
      + '<div style="padding:14px 22px;border-top:1px solid #EEF2F7;display:flex;gap:10px;justify-content:flex-end;">'
      +   '<button class="modal-close" type="button" style="padding:10px 18px;border:1px solid #D1D5DB;background:#fff;border-radius:10px;font-size:13.5px;font-weight:700;cursor:pointer;color:#475569;">Cancel</button>'
      +   '<button id="ims-save" type="button" style="padding:10px 22px;border:0;background:#1F6080;color:#fff;border-radius:10px;font-size:13.5px;font-weight:800;cursor:pointer;">' + (isNew ? 'Add' : 'Save') + '</button>'
      + '</div></div>';
    document.body.appendChild(ov);

    var months = ov.querySelector('#ims-m');
    var ageEl = ov.querySelector('#ims-age');
    var paintAge = function () { ageEl.textContent = '= ' + imsAge(months.value); };
    months.addEventListener('input', paintAge);
    paintAge();

    ov.querySelectorAll('.modal-close').forEach(function (b) {
      b.addEventListener('click', function () { ov.remove(); });
    });

    ov.querySelector('#ims-save').addEventListener('click', function () {
      var msg = ov.querySelector('#ims-msg');
      var payload = {
        vaccine: (ov.querySelector('#ims-v').value || '').trim(),
        dose_label: (ov.querySelector('#ims-d').value || '').trim(),
        due_at_age_months: parseInt(months.value, 10),
        is_required: ov.querySelector('#ims-r').checked,
        notes: (ov.querySelector('#ims-n').value || '').trim() || null,
      };
      if (!payload.vaccine || !payload.dose_label) { msg.textContent = 'Vaccine and dose are both required.'; return; }
      if (!(payload.due_at_age_months >= 0)) { msg.textContent = 'Due at age must be a number of months.'; return; }
      if (!isNew) { payload.id = r.id; }

      var btn = ov.querySelector('#ims-save');
      btn.disabled = true; btn.textContent = 'Saving…';
      Api.post('/immunization/schedule', payload).then(function () {
        ov.remove();
        if (KT.toast) { KT.toast('💉', isNew ? 'Added' : 'Saved', payload.vaccine + ' · ' + payload.dose_label, '#16A34A'); }
        if (after) { after(); }
      }).catch(function (e) {
        btn.disabled = false; btn.textContent = isNew ? 'Add' : 'Save';
        msg.textContent = (e && e.message) || 'Could not save.';
      });
    });
  }

  /* Read-only detail. Asked for alongside edit because most visits to this table are to
     CHECK something, and opening an edit form to read a value is how a value gets changed
     by accident. */
  function imsView(r) {
    var ov = document.createElement('div');
    ov.className = 'kt-scrim';
    ov.setAttribute('data-no-modal-guard', '1');
    ov.style.cssText = 'position:fixed;inset:0;z-index:2147479000;display:flex;align-items:flex-start;'
      + 'justify-content:center;padding:20px;overflow-y:auto;background:rgba(8,20,40,.55);';
    var line = function (k, v) {
      return '<div style="display:flex;justify-content:space-between;gap:14px;padding:8px 0;border-bottom:1px solid #F1F5F9;font-size:13.5px;">'
        + '<span style="color:#64748B;">' + k + '</span><span style="font-weight:700;color:#0F172A;text-align:right;">' + v + '</span></div>';
    };
    ov.innerHTML =
      '<div style="background:#fff;border-radius:16px;max-width:460px;width:100%;margin:auto;overflow:hidden;box-shadow:0 30px 80px -20px rgba(8,20,40,.6);">'
      + '<div style="padding:18px 22px;border-bottom:1px solid #EEF2F7;display:flex;align-items:center;gap:12px;">'
      +   '<div style="font-size:17px;font-weight:800;color:#0F172A;">💉 ' + esc(r.vaccine) + '</div>'
      +   '<button class="modal-close" type="button" aria-label="Close" data-kt-iconized="1" style="margin-left:auto;background:#F1F5F9;border:0;border-radius:9px;width:34px;height:34px;font-size:17px;cursor:pointer;color:#475569;">✕</button>'
      + '</div>'
      + '<div style="padding:8px 22px 18px;">'
      +   line('Dose', esc(r.dose_label))
      /* The raw figure only when it says something the label does not. Under two years the
         two are the same string, and "2 months (2 months)" reads like a bug. */
      +   line('Due at age', esc(imsAge(r.due_at_age_months))
            + (Number(r.due_at_age_months) >= 24
                ? ' <span style="color:#94A3B8;font-weight:500;">(' + esc(r.due_at_age_months) + ' months)</span>'
                : ''))
      +   line('Required', r.is_required ? 'Yes' : 'No')
      +   (r.notes ? '<div style="padding:10px 0;font-size:13px;color:#475569;line-height:1.55;"><strong>Notes:</strong> ' + esc(r.notes) + '</div>' : '')
      + '</div></div>';
    document.body.appendChild(ov);
    ov.querySelectorAll('.modal-close').forEach(function (b) {
      b.addEventListener('click', function () { ov.remove(); });
    });
  }

  /* EMBEDDABLE.

     These two views used to live on their own screen (#immun-schedule) while the roster,
     the records table and the received-documents list lived on another (#immunizations).
     Same subject, two places, and neither one complete — so somebody chasing an overdue
     dose had to know which of the two to open.

     `opts.embed` renders the panes WITHOUT their own hero and tab bar, so
     screen-immunizations.js can host them under its own tabs; `opts.pane` picks which.
     Called standalone (no opts) it behaves exactly as before, which keeps the old hash
     working for anything that still links to it. (Anthony, 2026-09-10) */
  async function renderImmunSchedule(main, opts) {
    opts = (opts && typeof opts === 'object' && (opts.embed || opts.pane)) ? opts : {};
    main.setAttribute('data-kt-pretty', '1');
    main.innerHTML = '<div style="padding:24px;">Loading schedule…</div>';
    const [sched, due] = await Promise.all([
      Api.get('/immunization/schedule'),
      Api.get('/immunization/due-report').catch(() => ({ data: [] })),
    ]);
    const rows = sched.data || [];
    const kids = due.data || [];
    const reload = () => renderImmunSchedule(main, opts);
    const pane = opts.pane || IMS_TAB;

    /* EVERY CHILD, NOT ONLY THE ONES IN TROUBLE.

       This pane and the old "Children" tab read the SAME endpoint and differed only in
       that this one hid anybody up to date — two tabs, one query, and a reader who had to
       know which of them answered their question. Merged: the whole roster, ordered so the
       ones needing attention are already at the top, with the status pill and the running
       totals the Children tab carried.

       Ordered overdue → due soon → up to date, then by name. A list you open every morning
       should put the work first without anybody sorting it. */
    const rank = (c) => (c.overdue > 0 ? 0 : (c.due_soon > 0 ? 1 : 2));
    const ordered = kids.slice().sort((a, b) =>
      (rank(a) - rank(b)) || String(a.child_name || '').localeCompare(String(b.child_name || '')));

    const nOver = kids.filter(c => c.overdue > 0).length;
    const nSoon = kids.filter(c => c.overdue === 0 && c.due_soon > 0).length;
    const nOk = kids.length - nOver - nSoon;

    const duePane = `
      <div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px;font-size:13px;">
        <span style="padding:6px 12px;border-radius:20px;background:#FEE2E2;color:#991B1B;font-weight:700;">${nOver} overdue</span>
        <span style="padding:6px 12px;border-radius:20px;background:#FEF3C7;color:#92400E;font-weight:700;">${nSoon} due soon</span>
        <span style="padding:6px 12px;border-radius:20px;background:#DCFCE7;color:#166534;font-weight:700;">${nOk} up to date</span>
      </div>
      <div class="kt-card">
        <div class="kt-card-header" style="display:flex;align-items:center;gap:12px;">
          <h3 class="kt-card-title" style="margin:0;">Every enrolled child</h3>
          <span style="font-size:12.5px;color:#64748B;">Worked out from each date of birth against the schedule — complete whether or not anybody has typed a dose in.</span>
        </div>
        <table data-kt-filter-always="1" data-kt-paginate="25">
          <thead><tr><th>Child</th><th>Family</th><th>Provider</th><th>Overdue</th><th>Due soon</th><th>Uploaded</th><th>Status</th><th></th></tr></thead>
          <tbody>${ordered.map(c => {
            const st = c.overdue > 0
              ? ['Overdue', 'kt-pill-danger', '0']
              : (c.due_soon > 0 ? ['Due soon', 'kt-pill-warning', '1'] : ['Up to date', 'kt-pill-success', '2']);
            return `<tr>
          <td data-kt-sort="${esc(String(c.child_name || '').toLowerCase())}"><button type="button" class="imm-child" data-id="${esc(c.child_id || '')}" data-n="${esc(c.child_name || '')}" style="background:none;border:0;padding:0;font:inherit;font-weight:700;color:#1F6080;cursor:pointer;text-align:left;text-decoration:underline;">${esc(c.child_name)}</button></td>
          <td data-kt-sort="${esc(String(c.family_name || '').toLowerCase())}">${esc(c.family_name)}</td>
          <td data-kt-sort="${esc(String(c.centre_name || '').toLowerCase())}">${esc(c.centre_name)}</td>
          <td data-kt-sort="${String(c.overdue || 0).padStart(3, '0')}">${c.overdue > 0 ? `<span class="kt-pill kt-pill-danger">${c.overdue}</span>` : '—'}</td>
          <td data-kt-sort="${String(c.due_soon || 0).padStart(3, '0')}">${c.due_soon > 0 ? `<span class="kt-pill kt-pill-warning">${c.due_soon}</span>` : '—'}</td>
          <td data-kt-sort="${esc(String(c.record_filed_at || ''))}">${(() => {
            /* Sorted on the RAW timestamp, shown as a date — sorting on "3 days ago"
               orders alphabetically, which is how a column like this ends up putting
               April before yesterday. */
            if (!c.record_filed_at) {
              return '<span style="color:#CBD5E1;">—</span>';
            }
            const when = String(c.record_filed_at).slice(0, 10);
            const who = c.record_filed_by ? `<div style="color:#94A3B8;font-size:11.5px;margin-top:2px;">${esc(c.record_filed_by)}</div>` : '';
            const flag = c.record_pending
              ? '<div style="margin-top:3px;"><span style="background:#FEF3C7;border:1px solid #FDE68A;border-radius:999px;padding:1px 7px;font-size:10.5px;font-weight:700;color:#92400E;white-space:nowrap;">Needs details</span></div>'
              : '';
            return `<span style="color:#334155;white-space:nowrap;">${esc(when)}</span>${who}${flag}`;
          })()}</td>
          <td data-kt-sort="${st[2]}"><span class="kt-pill ${st[1]}">${st[0]}</span></td>
          <td style="text-align:right;white-space:nowrap;">
            <button type="button" data-kt-iconized="1" class="imm-child" data-id="${esc(c.child_id || '')}" data-n="${esc(c.child_name || '')}" style="padding:6px 12px;border-radius:8px;border:1px solid #CBD5E1;background:#fff;font-size:12.5px;font-weight:700;cursor:pointer;color:#0F172A;">View immunizations</button>
            <button type="button" data-kt-iconized="1" class="imm-recs" data-id="${esc(c.child_id || '')}" data-n="${esc(c.child_name || '')}" style="margin-left:6px;padding:6px 12px;border-radius:8px;border:1px solid #CBD5E1;background:#fff;font-size:12.5px;font-weight:700;cursor:pointer;color:#0F172A;">📄 Records on file</button>
            <button type="button" data-kt-iconized="1" class="imm-childrec" data-id="${esc(c.child_id || '')}" style="margin-left:6px;padding:6px 12px;border-radius:8px;border:1px solid #CBD5E1;background:#fff;font-size:12.5px;font-weight:700;cursor:pointer;color:#0F172A;">Open child record</button>
          </td>
        </tr>`;
          }).join('') || '<tr><td colspan="8" style="text-align:center;padding:30px;color:#64748B;">No enrolled children.</td></tr>'}</tbody>
        </table>
      </div>`;

    /* data-kt-no-kebab: this table draws its OWN ⋮, and kt-row-actions would otherwise
       wrap it in a second one. (The global guard now catches that too — this says it out
       loud where a reader of this file will see it.) */
    const defaultsPane = `
      <div class="kt-card">
        <div class="kt-card-header" style="display:flex;align-items:center;gap:12px;">
          <h3 class="kt-card-title" style="margin:0;">Schedule defaults</h3>
          <span style="font-size:12.5px;color:#64748B;">What each child is measured against. Changing a row re-computes every child's status.</span>
          <button id="ims-add" type="button" data-kt-iconized="1" style="margin-left:auto;background:#1F6080;color:#fff;border:0;border-radius:10px;padding:9px 16px;font-size:13px;font-weight:800;cursor:pointer;white-space:nowrap;">+ Add item</button>
        </div>
        <table data-kt-no-kebab="1" data-kt-filter-always="1" data-kt-paginate="25">
          <thead><tr><th>Vaccine</th><th>Dose</th><th>Due at age</th><th>Required</th><th>Notes</th><th style="text-align:right;"></th></tr></thead>
          <tbody>${rows.map(r => `<tr>
            <td data-kt-sort="${esc(String(r.vaccine).toLowerCase())}"><strong>${esc(r.vaccine)}</strong></td>
            <td>${esc(r.dose_label)}</td>
            <td data-kt-sort="${String(r.due_at_age_months).padStart(4, '0')}">${esc(imsAge(r.due_at_age_months))}</td>
            <td>${r.is_required ? '<span class="kt-pill kt-pill-info">Required</span>' : '<span style="color:#94A3B8;">Optional</span>'}</td>
            <td style="max-width:280px;color:#475569;">${r.notes ? esc(r.notes) : '<span style="color:#CBD5E1;">—</span>'}</td>
            <td style="text-align:right;"><button class="ims-kebab" data-id="${r.id}" type="button" title="Actions" data-kt-iconized="1"
              style="width:32px;height:32px;border:1px solid #E5E7EB;background:#fff;border-radius:8px;cursor:pointer;font-size:17px;color:#475569;">⋮</button></td>
          </tr>`).join('') || '<tr><td colspan="6" style="text-align:center;padding:30px;color:#64748B;">No schedule items yet. Add the first one.</td></tr>'}</tbody>
        </table>
      </div>`;

    const kpis = `<div class="kt-kpi-grid">
        <div class="kt-kpi kt-kpi-danger"><div class="kt-kpi-label">Children with overdue doses</div><div class="kt-kpi-value">${kids.filter(c => c.overdue > 0).length}</div></div>
        <div class="kt-kpi kt-kpi-warning"><div class="kt-kpi-label">Due in next 2 months</div><div class="kt-kpi-value">${kids.filter(c => c.due_soon > 0).length}</div></div>
        <div class="kt-kpi kt-kpi-info"><div class="kt-kpi-label">Schedule items</div><div class="kt-kpi-value">${rows.length}</div></div>
      </div>`;

    main.innerHTML = opts.embed
      ? `${kpis}${pane === 'defaults' ? defaultsPane : duePane}`
      : `<div style="padding:24px;max-width:1800px;margin:0 auto;">
      <div class="kt-page-hero">
        <h2>💉 Immunization "Due At Age"</h2>
        <p>Age-based schedule. Status auto-computed per child from their DOB + administered records.</p>
      </div>
      ${kpis}
      <div style="margin:18px 0 16px;">${imsTabBar(pane)}</div>
      ${pane === 'defaults' ? defaultsPane : duePane}
    </div>`;

    main.querySelectorAll('.ims-tab').forEach(b => b.addEventListener('click', () => {
      IMS_TAB = b.getAttribute('data-t');
      renderImmunSchedule(main, opts);
    }));

    const addBtn = main.querySelector('#ims-add');
    if (addBtn) {
      addBtn.addEventListener('click', () => imsEdit(null, reload));
      /* STANDARD SCHEDULES (2026-10-09): replace this agency's schedule with Canada's (NACI) or
         the US one (ACIP, which covers Ohio's required vaccines). The old rows are switched off,
         not deleted. */
      const preset = document.createElement('select');
      preset.style.cssText = 'height:34px;padding:0 10px;border:1px solid #CBD5E1;border-radius:10px;font-size:13px;background:#fff;color:#334155;font-weight:700;';
      preset.innerHTML = '<option value="">Load a standard schedule…</option><option value="naci">Canada (NACI)</option><option value="acip">United States (ACIP — covers Ohio)</option>';
      addBtn.parentNode.insertBefore(preset, addBtn);
      preset.addEventListener('change', async () => {
        const v = preset.value; if (!v) return;
        const name = v === 'naci' ? 'Canada (NACI)' : 'United States (ACIP)';
        const ok = KT.confirm ? await KT.confirm({ title: 'Replace the schedule?', description: 'Every row in this schedule is replaced with the ' + name + ' schedule. Your current rows are switched off, not deleted. Children\'s due dates are recalculated from it.', okLabel: 'Replace' }) : window.confirm('Replace the schedule with ' + name + '?');
        if (!ok) { preset.value = ''; return; }
        try { await Api.post('/immunization/schedule/preset', { preset: v }); if (KT.toast) KT.toast('💉', 'Schedule replaced', name, '#16A34A'); reload(); }
        catch (e) { preset.value = ''; if (KT.toast) KT.toast('⚠️', 'Could not load the schedule', (e && e.message) || '', '#DC2626'); }
      });
    }

    const byId = {};
    rows.forEach(r => { byId[String(r.id)] = r; });
    main.querySelectorAll('.ims-kebab').forEach(btn => {
      btn.addEventListener('click', (ev) => {
        ev.stopPropagation();
        const r = byId[btn.getAttribute('data-id')];
        if (!r) { return; }
        imsMenu(btn, r, reload);
      });
    });

    /* A name opens that child: what is due, the records on file, and the upload —
       the same panel the family sees. */
    /* .imm-child is now BOTH the underlined name and the row action — one selector,
       one handler, so the two cannot drift apart. stopPropagation because the action
       sits inside a row that may gain a click of its own later, and a kebab item that
       also triggers the row is the classic double-fire. */
    main.querySelectorAll('.imm-child').forEach(b => b.addEventListener('click', (e) => {
      e.stopPropagation();
      const id = parseInt(b.getAttribute('data-id'), 10);
      if (!id) { return; }
      if (KT.openChildImmun) { KT.openChildImmun(id, b.getAttribute('data-n')); }
    }));
    /* Straight to the card the family sent in. Same panel as View immunizations, one
       tab along - which is where somebody chasing a missing record is actually going,
       and it saves them the click every time. The leading glyph is deliberate: the
       fallback icon picker tests view/open/details before anything else, so an unlabelled
       "Records on file" would come out as a third eye in the menu. */
    main.querySelectorAll('.imm-recs').forEach(b => b.addEventListener('click', (e) => {
      e.stopPropagation();
      const id = parseInt(b.getAttribute('data-id'), 10);
      if (!id) { return; }
      if (KT.openChildImmun) { KT.openChildImmun(id, b.getAttribute('data-n'), 'recs'); }
    }));
    main.querySelectorAll('.imm-childrec').forEach(b => b.addEventListener('click', (e) => {
      e.stopPropagation();
      const id = parseInt(b.getAttribute('data-id'), 10);
      if (id) { window.location.hash = '#child-detail?id=' + id; }
    }));

    /* Both panes render on a tab switch, which changes no hash — so the shared sweep
       would never see either table. See KT.enhanceTables. */
    if (KT.enhanceTables) { KT.enhanceTables(); }
  }

  /* One ⋮ per row: view, edit, delete. Deliberately the same three a reader expects from
     every other row menu in the portal, in the same order. */
  function imsMenu(btn, r, after) {
    const menu = document.createElement('div');
    menu.style.cssText = 'position:fixed;z-index:2147483000;background:#fff;border:1px solid #E5E7EB;'
      + 'border-radius:12px;box-shadow:0 12px 34px rgba(15,23,42,.18);padding:6px 0;min-width:170px;';
    const close = () => {
      if (menu.parentNode) { menu.remove(); }
      document.removeEventListener('click', onDoc, true);
      window.removeEventListener('scroll', close, true);
    };
    const onDoc = (e) => { if (!menu.contains(e.target) && e.target !== btn) { close(); } };
    const item = (icon, label, danger, fn) => {
      const mi = document.createElement('button');
      mi.type = 'button';
      mi.style.cssText = 'display:flex;align-items:center;gap:10px;width:100%;text-align:left;background:none;'
        + 'border:none;padding:10px 15px;font-size:13.5px;cursor:pointer;font-family:inherit;white-space:nowrap;color:'
        + (danger ? '#B91C1C' : '#111827') + ';';
      mi.innerHTML = '<span style="width:18px;text-align:center;">' + icon + '</span><span>' + label + '</span>';
      mi.onmouseenter = () => { mi.style.background = '#F1F5F9'; };
      mi.onmouseleave = () => { mi.style.background = 'none'; };
      mi.onclick = (e) => { e.stopPropagation(); close(); fn(); };
      menu.appendChild(mi);
    };

    item('👁', 'View', false, () => imsView(r));
    item('✏️', 'Edit', false, () => imsEdit(r, after));
    item('🗑', 'Delete', true, () => {
      /* Says what it costs. This row is what every child's status is measured against, so
         removing it silently changes numbers on a screen somebody else is reading. */
      const msg = 'Remove ' + r.vaccine + ' · ' + r.dose_label + ' from the schedule?\n\n'
        + 'Every child’s due/overdue status is recalculated against the remaining items.';
      Promise.resolve(KT.confirm ? KT.confirm(msg) : confirm(msg)).then(ok => {
        if (!ok) { return; }
        Api.delete('/immunization/schedule/' + r.id).then(() => {
          if (KT.toast) { KT.toast('🗑️', 'Removed', r.vaccine + ' · ' + r.dose_label, '#B91C1C'); }
          if (after) { after(); }
        }).catch(e => {
          if (KT.toast) { KT.toast('⚠️', 'Could not remove', (e && e.message) || '', '#B91C1C'); }
        });
      });
    });

    document.body.appendChild(menu);
    const rect = btn.getBoundingClientRect();
    const mw = menu.offsetWidth || 170, mh = menu.offsetHeight || 130;
    menu.style.left = Math.max(8, Math.min(rect.right - mw, innerWidth - mw - 8)) + 'px';
    menu.style.top = (rect.bottom + 6 + mh > innerHeight - 8 ? Math.max(8, rect.top - mh - 6) : rect.bottom + 6) + 'px';
    setTimeout(() => {
      document.addEventListener('click', onDoc, true);
      window.addEventListener('scroll', close, true);
    }, 0);
  }

  // ============================ CACFP =================================
  /* Tiers (2026-11-28): set on the family, or on one child over the family's. Tier I / Tier II for family child care
     homes, Free / Reduced / Paid for centres. The monthly claim (CSV + printout) is built from GET /cacfp/claim. */
  let cacfpCentreId = null;
  let cacfpMonth = null;
  /* A date-only value is a calendar day, not a UTC midnight (fmtDate showed the day before west of UTC). */
  const cfDate = (d) => d ? new Date(String(d).slice(0, 10) + 'T12:00:00').toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' }) : '';
  const CACFP_TIERS = { tier1: 'Tier I', tier2: 'Tier II', free: 'Free', reduced: 'Reduced', paid: 'Paid' };
  const CACFP_INCOME = { tier1: 1, free: 1, reduced: 1 };
  const cacfpTierPill = (t) => {
    if (t && t.tier) {
      const tone = t.tier === 'paid' || t.tier === 'tier2' ? 'kt-pill-info' : 'kt-pill-success';
      return `<span class="kt-pill ${tone}">${esc(CACFP_TIERS[t.tier] || t.tier)}</span>${t.source === 'child' ? ' <span style="font-size:11px;color:#64748B;">child</span>' : ''}${t.expires ? `<div style="font-size:11px;color:#64748B;margin-top:2px;">until ${esc(cfDate(t.expires))}</div>` : ''}`;
    }
    if (t && t.set) return `<span class="kt-pill kt-pill-warning">${t.expired ? 'Expired' : 'Not yet'}</span><div style="font-size:11px;color:#64748B;margin-top:2px;">${esc(CACFP_TIERS[t.set] || t.set)}${t.expires ? ' · ended ' + esc(cfDate(t.expires)) : ''}</div>`;
    return '<span style="color:#64748B;">Not set</span>';
  };

  function cacfpTierPopup(row, onSaved) {
    const Modal = KT.Shell && KT.Shell.Modal;
    if (!Modal) return;
    const wrap = document.createElement('div');
    const opt = (v, cur) => `<option value="${v}" ${v === cur ? 'selected' : ''}>${esc(CACFP_TIERS[v])}</option>`;
    const fill = (who) => {
      const cur = who === 'child' ? row.child_tier : row.family_tier;
      const date = (who === 'child' ? row.child_eligibility_date : row.family_eligibility_date) || '';
      const note = (who === 'child' ? row.child_evidence_note : row.family_evidence_note) || '';
      wrap.querySelector('#cf-tier').innerHTML = `<option value="">${who === 'child' ? 'Use the family\'s tier' : 'Not set'}</option>`
        + `<optgroup label="Family child care home">${opt('tier1', cur)}${opt('tier2', cur)}</optgroup>`
        + `<optgroup label="Centre">${opt('free', cur)}${opt('reduced', cur)}${opt('paid', cur)}</optgroup>`;
      wrap.querySelector('#cf-date').value = String(date).slice(0, 10);
      wrap.querySelector('#cf-note').value = note;
    };
    wrap.innerHTML = `
      <div style="display:flex;gap:16px;flex-wrap:wrap;font-size:13px;margin-bottom:12px;">
        <label style="display:flex;align-items:center;gap:6px;"><input type="radio" name="cf-who" value="family" checked> The whole family${row.family_name ? ' (' + esc(row.family_name) + ')' : ''}</label>
        <label style="display:flex;align-items:center;gap:6px;"><input type="radio" name="cf-who" value="child"> Only this child (${esc(row.child_name)})</label>
      </div>
      <label style="display:block;font-size:13px;font-weight:600;">Tier
        <select id="cf-tier" style="display:block;width:100%;margin-top:4px;"></select></label>
      <label style="display:block;font-size:13px;font-weight:600;margin-top:12px;">Eligibility date
        <input id="cf-date" type="date" style="display:block;width:100%;margin-top:4px;"></label>
      <div style="font-size:12px;color:#64748B;margin-top:4px;">Tier I, Free and Reduced count for 12 months from this date. Tier II and Paid need no date.</div>
      <label style="display:block;font-size:13px;font-weight:600;margin-top:12px;">Evidence seen
        <textarea id="cf-note" maxlength="1000" placeholder="For example: income eligibility form signed 2026-09-02, SNAP letter" style="display:block;width:100%;margin-top:4px;min-height:84px;box-sizing:border-box;"></textarea></label>
      <div id="cf-msg" style="margin-top:10px;font-size:13px;"></div>`;
    fill('family');
    wrap.querySelectorAll('input[name="cf-who"]').forEach(r => r.onchange = () => fill(r.value));
    Modal.open({
      title: 'CACFP tier · ' + row.child_name,
      body: wrap,
      actions: [
        { label: 'Cancel' },
        {
          label: 'Save', style: 'btn-primary', busyLabel: 'Saving…',
          handler: async () => {
            const who = wrap.querySelector('input[name="cf-who"]:checked').value;
            const tier = wrap.querySelector('#cf-tier').value;
            const date = wrap.querySelector('#cf-date').value;
            const msg = wrap.querySelector('#cf-msg');
            if (tier && CACFP_INCOME[tier] && !date) { msg.innerHTML = '<span style="color:#B91C1C;">Enter the date eligibility was determined.</span>'; return false; }
            try {
              const path = who === 'child' ? `/cacfp/child/${row.child_id}` : `/cacfp/family/${row.family_id}`;
              await Api.patch(path, { cacfp_tier: tier || null, eligibility_date: date || null, evidence_note: wrap.querySelector('#cf-note').value });
              if (KT.toast) KT.toast('Tier saved.', 'success');
              onSaved();
            } catch (e) {
              msg.innerHTML = `<span style="color:#B91C1C;">${esc((e && e.message) || 'The tier could not be saved. Please try again.')}</span>`;
              return false;
            }
          },
        },
      ],
    });
  }

  async function cacfpClaim(centreId, month) {
    return Api.get(`/cacfp/claim?centre_id=${centreId}&month=${month}`);
  }
  const cacfpTierCols = (c) => Object.keys(c.tiers).filter(t => t === 'paid' || t === 'none' ? (t === 'paid' || c.by_tier[t] > 0 || c.enrolled[t] > 0) : (c.by_tier[t] > 0 || c.enrolled[t] > 0));
  const cacfpMonthLabel = (m) => { const d = new Date(m + '-01T12:00:00'); return d.toLocaleDateString(undefined, { year: 'numeric', month: 'long' }); };

  function cacfpCsv(c) {
    const q = (v) => { const s = String(v == null ? '' : v); return /[",\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s; };
    const tiers = Object.keys(c.tiers);
    const lines = [];
    const row = (a) => lines.push(a.map(q).join(','));
    row(['CACFP monthly claim']); row(['Agency', c.agency]); row(['Site', c.centre.name]); row(['Licence', c.centre.license_number || '']);
    row(['Address', c.centre.address || '']); row(['Claim month', c.month]); row(['Operating days', c.operating_days]);
    row(['Average daily participation', c.average_daily_participation]);
    row(['Enrolled', c.enrolled_total].concat(tiers.map(t => c.tiers[t] + ': ' + (c.enrolled[t] || 0))));
    row([]);
    row(['Meal type'].concat(tiers.map(t => c.tiers[t]), ['Total']));
    Object.keys(c.meal_types).forEach(mt => { const r = c.totals[mt]; row([c.meal_types[mt]].concat(tiers.map(t => r[t] || 0), [tiers.reduce((a, t) => a + (r[t] || 0), 0)])); });
    row(['All meals'].concat(tiers.map(t => c.by_tier[t] || 0), [c.grand_total]));
    row([]);
    row(['Date', 'Site', 'Meal type'].concat(tiers.map(t => c.tiers[t]), ['Total', 'Children served that day']));
    c.days.forEach(d => Object.keys(c.meal_types).forEach(mt => {
      const r = d.meals[mt]; const tot = tiers.reduce((a, t) => a + (r[t] || 0), 0);
      if (tot) row([d.date, c.centre.name, c.meal_types[mt]].concat(tiers.map(t => r[t] || 0), [tot, d.children_served]));
    }));
    return '﻿' + lines.join('\r\n') + '\r\n';
  }

  function cacfpPrintHtml(c) {
    const tiers = cacfpTierCols(c);
    const th = (s) => `<th style="border:1px solid #CBD5E1;padding:5px 7px;background:#F1F5F9;text-align:left;font-size:11px;">${esc(s)}</th>`;
    const td = (s, r) => `<td style="border:1px solid #CBD5E1;padding:5px 7px;font-size:11px;${r ? 'text-align:right;' : ''}">${esc(s)}</td>`;
    const mts = Object.keys(c.meal_types);
    const sum = (r) => Object.keys(c.tiers).reduce((a, t) => a + (r[t] || 0), 0);
    const daily = c.days.map(d => `<tr>${td(cfDate(d.date))}${mts.map(mt => td(sum(d.meals[mt]) || '', 1)).join('')}${td(mts.reduce((a, mt) => a + sum(d.meals[mt]), 0), 1)}${td(d.children_served, 1)}</tr>`).join('');
    const missing = c.no_tier_children.length ? `<h3 style="font-size:13px;margin:18px 0 6px;">Children with no tier on file (${c.no_tier_children.length})</h3><p style="font-size:11px;margin:0;">${c.no_tier_children.map(k => esc(k.name) + (k.reason === 'expired' ? ' (expired)' : '')).join(', ')}</p>` : '';
    return `<!doctype html><html><head><meta charset="utf-8"><title>CACFP claim ${esc(c.month)}</title></head><body style="font-family:Arial,Helvetica,sans-serif;color:#0F172A;margin:24px;">
      <h1 style="font-size:18px;margin:0 0 4px;">CACFP monthly claim · ${esc(cacfpMonthLabel(c.month))}</h1>
      <div style="font-size:12px;color:#334155;">${esc(c.agency)} · <strong>${esc(c.centre.name)}</strong>${c.centre.license_number ? ' · Licence ' + esc(c.centre.license_number) : ''}${c.centre.address ? '<br>' + esc(c.centre.address) : ''}</div>
      <table style="border-collapse:collapse;margin:14px 0;"><tr>${th('Operating days')}${th('Enrolled')}${tiers.map(t => th('Enrolled ' + c.tiers[t])).join('')}${th('Average daily participation')}</tr>
        <tr>${td(c.operating_days, 1)}${td(c.enrolled_total, 1)}${tiers.map(t => td(c.enrolled[t] || 0, 1)).join('')}${td(c.average_daily_participation, 1)}</tr></table>
      <h3 style="font-size:13px;margin:14px 0 6px;">Meals served by type and tier</h3>
      <table style="border-collapse:collapse;width:100%;"><tr>${th('Meal type')}${tiers.map(t => th(c.tiers[t])).join('')}${th('Total')}</tr>
        ${mts.map(mt => `<tr>${td(c.meal_types[mt])}${tiers.map(t => td(c.totals[mt][t] || 0, 1)).join('')}${td(sum(c.totals[mt]), 1)}</tr>`).join('')}
        <tr>${td('All meals')}${tiers.map(t => td(c.by_tier[t] || 0, 1)).join('')}${td(c.grand_total, 1)}</tr></table>
      <h3 style="font-size:13px;margin:18px 0 6px;">Meals served by day</h3>
      <table style="border-collapse:collapse;width:100%;"><tr>${th('Date')}${mts.map(mt => th(c.meal_types[mt])).join('')}${th('Total')}${th('Children served')}</tr>${daily || `<tr><td colspan="${mts.length + 3}" style="border:1px solid #CBD5E1;padding:5px 7px;font-size:11px;">No meals recorded this month.</td></tr>`}</table>
      ${missing}
      <p style="font-size:10px;color:#64748B;margin-top:18px;">Meals are counted under the tier that applied on the day they were served. Tier I, Free and Reduced count for 12 months from the eligibility date.</p>
    </body></html>`;
  }

  async function renderCacfp(main) {
    main.setAttribute('data-kt-pretty', '1');
    main.innerHTML = '<div style="padding:24px;">Loading CACFP…</div>';
    const _cr = await Api.get('/admin/centres').catch(() => ({})); const centres = _cr.centres || _cr.data || [];
    if (!centres.length) { main.innerHTML = '<div class="kt-card" style="margin:24px;text-align:center;color:#64748B;padding:40px;">No centres.</div>'; return; }
    // Was fixed to the first centre with no way to reach the others (2026-10-24): select first, then switch.
    if (!cacfpCentreId || !centres.some(c => +c.id === +cacfpCentreId)) cacfpCentreId = centres.length === 1 ? centres[0].id : null;
    if (!cacfpCentreId && window.KT && KT.selectFirst) { KT.selectFirst(main, { items: centres, onPick: function (id) { cacfpCentreId = id; renderCacfp(main); } }); return; }
    const centreId = cacfpCentreId;
    const date = ((window.KT && KT.agencyToday) ? KT.agencyToday() : new Date().toISOString().slice(0, 10));
    const month = date.slice(0, 7);
    if (!cacfpMonth) cacfpMonth = month;
    const [roster, report] = await Promise.all([
      Api.get(`/cacfp/roster?centre_id=${centreId}&date=${date}`),
      Api.get(`/cacfp/monthly?month=${month}&centre_id=${centreId}`),
    ]);
    if (!main.isConnected) return;
    const rows = roster.data || [];
    const canTier = !!roster.can_set_tier;
    const shown = ['tier1', 'tier2', 'free', 'reduced'].filter(t => (report.totals[t] || 0) > 0 || rows.some(r => r.cacfp_tier === t));
    const tile = (label, n, tone) => `<div class="kt-kpi ${tone || ''}"><div class="kt-kpi-label">${esc(label)}</div><div class="kt-kpi-value">${n || 0}</div></div>`;
    main.innerHTML = `<div style="padding:24px;max-width:1800px;margin:0 auto;">
      <div class="kt-page-hero">
        <h2>🍽 CACFP meal tracking</h2>
        <p>${esc((centres.find(c => +c.id === +centreId) || centres[0]).name)} · ${cfDate(date)} · ${rows.length} enrolled children. Tap to record served meals — totals roll into the monthly reimbursement claim.</p>
      </div>
      <div class="kt-kpi-grid">
        ${shown.map(t => tile(CACFP_TIERS[t], report.totals[t], 'kt-kpi-success')).join('')}
        ${tile('Paid', report.totals.paid, 'kt-kpi-info')}
        ${(report.totals.no_tier || 0) > 0 ? tile('No tier', report.totals.no_tier, 'kt-kpi-warning') : ''}
        ${tile('Total meals this month', report.totals.grand_total)}
      </div>
      <div class="kt-card" style="display:flex;flex-wrap:wrap;align-items:center;gap:10px;">
        <strong style="font-size:14px;">Monthly claim</strong>
        <input id="cf-month" type="month" value="${esc(cacfpMonth)}" max="${esc(month)}" aria-label="Claim month">
        <button id="cf-csv" type="button" class="kt-btn">⬇️ Claim CSV</button>
        <button id="cf-print" type="button" class="kt-btn">🖨 Print claim</button>
        <span id="cf-claim-msg" style="font-size:12.5px;color:#64748B;">Meals by type, tier and day for this centre, as a sponsor claim asks for them.</span>
      </div>
      <div class="kt-card">
        <div class="kt-card-header"><h3 class="kt-card-title">Today's roster — ${cfDate(date)}</h3></div>
        <table>
          <thead><tr><th>Child</th><th>Tier</th><th>Breakfast</th><th>AM snack</th><th>Lunch</th><th>PM snack</th><th>Dinner</th><th></th></tr></thead>
          <tbody>${rows.map(r => {
            const cell = (mt) => `<td><input type="checkbox" data-meal="${mt}" data-child="${r.child_id}" ${r[mt] ? 'checked' : ''} style="width:22px;height:22px;cursor:pointer;"></td>`;
            return `<tr>
              <td><strong>${esc(r.child_name)}</strong></td>
              <td>${cacfpTierPill(r.tier)}</td>
              ${cell('breakfast')}${cell('morning_snack')}${cell('lunch')}${cell('afternoon_snack')}${cell('dinner')}
              <td style="text-align:center;white-space:nowrap;">${canTier ? `<button type="button" data-tier-child="${r.child_id}" title="Set CACFP tier">Set tier</button>` : ''}</td>
            </tr>`;
          }).join('') || '<tr><td colspan="8" style="text-align:center;padding:30px;color:#64748B;">No children enrolled.</td></tr>'}</tbody>
        </table>
      </div>
    </div>`;
    if (window.KT && KT.centreBar) KT.centreBar(main, { items: centres, current: centreId, onChange: function (id) { cacfpCentreId = id; renderCacfp(main); } });
    main.querySelectorAll('button[data-tier-child]').forEach(b => b.onclick = () => {
      const row = rows.find(r => +r.child_id === +b.dataset.tierChild);
      if (row) cacfpTierPopup(row, () => renderCacfp(main));
    });
    const monthEl = main.querySelector('#cf-month');
    monthEl.onchange = () => { if (/^\d{4}-\d{2}$/.test(monthEl.value)) cacfpMonth = monthEl.value; };
    const claimMsg = main.querySelector('#cf-claim-msg');
    const getClaim = async () => {
      claimMsg.textContent = 'Building the claim…';
      try { const c = await cacfpClaim(centreId, cacfpMonth); claimMsg.textContent = c.no_tier_children.length ? `${c.no_tier_children.length} child${c.no_tier_children.length === 1 ? ' has' : 'ren have'} no tier on file for ${cacfpMonthLabel(c.month)}: their meals are counted as "No tier".` : `${c.grand_total} meals over ${c.operating_days} operating days.`; return c; }
      catch (e) { claimMsg.textContent = (e && e.message) || 'The claim could not be built. Please try again.'; return null; }
    };
    main.querySelector('#cf-csv').onclick = async () => {
      const c = await getClaim(); if (!c) return;
      const blob = new Blob([cacfpCsv(c)], { type: 'text/csv;charset=utf-8' });
      const a = document.createElement('a'); a.href = URL.createObjectURL(blob);
      a.download = `cacfp-claim-${c.month}-${String(c.centre.name).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '')}.csv`;
      document.body.appendChild(a); a.click(); setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
    };
    main.querySelector('#cf-print').onclick = async () => {
      const c = await getClaim(); if (!c) return;
      if (KT.printDoc) KT.printDoc({ html: cacfpPrintHtml(c) }, { title: `CACFP claim ${c.month} · ${c.centre.name}` });
    };
    main.querySelectorAll('input[type="checkbox"][data-meal]').forEach(cb => cb.onchange = async () => {
      // A refused save puts the tick back (2026-11-27): it used to stay ticked although nothing was recorded.
      try {
        await Api.post('/cacfp/meal', {
          centre_id: centreId,
          child_id: +cb.dataset.child,
          meal_date: date,
          meal_type: cb.dataset.meal,
          served: cb.checked,
        });
      } catch (e) {
        cb.checked = !cb.checked;
        if (window.KT && KT.toast) KT.toast((e && e.message) || 'That meal could not be saved. Please try again.', 'error', 7000);
      }
    });
  }

  // ============================ Billing schedule =================================
  async function renderBillingSchedule(main) {
    main.setAttribute('data-kt-pretty', '1');
    main.innerHTML = `<div style="padding:24px;max-width:1800px;margin:0 auto;">
      <div class="kt-page-hero">
        <h2>🧮 Billing schedule</h2>
        <p>Bill a family weekly, every two weeks or monthly. Each date raises their invoice by itself, and autopay families are charged.</p>
      </div>
      <div class="kt-card">
        <label style="font-size:13px;font-weight:600;">Family</label>
        <div style="display:flex;gap:8px;margin-top:6px;flex-wrap:wrap;align-items:center;">
          <select id="bs-fid" style="flex:1;min-width:240px;padding:11px;border:1px solid #E2E8F0;border-radius:8px;"><option value="">Loading families…</option></select>
          <button id="bs-load" class="kt-btn kt-btn-primary">Load</button>
        </div>
        <div id="bs-detail" style="margin-top:20px;"></div>
      </div>
    </div>`;
    // Pick a family by NAME (no more typing a raw ID).
    try {
      const fr = await Api.get('/admin/families');
      const fams = (fr && (fr.families || fr.data)) || [];
      const sel = document.getElementById('bs-fid');
      sel.innerHTML = '<option value="">— Select a family —</option>' +
        fams.map(f => `<option value="${f.id}">${esc(f.family_name || ('Family #' + f.id))}</option>`).join('');
      sel.onchange = () => { if (+sel.value) document.getElementById('bs-load').click(); };
    } catch (e) {
      document.getElementById('bs-fid').innerHTML = '<option value="">Could not load families</option>';
    }
    const _bsLoad = main.querySelector('#bs-load');
    if (_bsLoad) _bsLoad.onclick = async () => {
      const fid = +document.getElementById('bs-fid').value;
      const detail = document.getElementById('bs-detail');
      if (!fid) { detail.innerHTML = '<div style="color:#B91C1C;font-size:13px;">Choose a family first.</div>'; return; }
      let r;
      try { r = await Api.get(`/billing/schedule/${fid}`); }
      catch (e) { detail.innerHTML = '<div style="color:#B91C1C;font-size:13px;">' + esc((e && e.message) || 'Could not load this family\u2019s schedule.') + '</div>'; return; }
      /* THE SCHEDULE RUNS (2026-11-28, App\Support\BillingSchedules): on each date (agency time) the family's invoice is
         raised and, with autopay, charged. Day pickers instead of typed numbers, the next invoice date worked out live,
         and the log of what each date did. A schedule saved before this ran nothing; it starts when saved again. */
      const on = !!(r && r.data && +r.data.active);
      const running = !!(r && r.running);
      const s = on ? r.data : { frequency: 'monthly', day_of_month: 1, day_of_week: 1 };
      const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
      const fd = (d) => d ? new Date(d + 'T12:00:00').toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' }) : '';
      const sd = (d) => d ? new Date(d + 'T12:00:00').toLocaleDateString(undefined, { month: 'short', day: 'numeric' }) : '';
      const PILL = { invoiced: ['Invoiced', '#DBEAFE', '#1E40AF'], charged: ['Charged', '#DCFCE7', '#166534'], charge_failed: ['Charge failed', '#FEE2E2', '#991B1B'],
        failed: ['Failed', '#FEE2E2', '#991B1B'], skipped: ['Skipped', '#F1F5F9', '#475569'], running: ['Running', '#FEF3C7', '#92400E'] };
      const pill = (st) => { const p = PILL[st] || [st, '#F1F5F9', '#475569']; return `<span style="display:inline-block;padding:2px 9px;border-radius:999px;font-size:11.5px;font-weight:700;background:${p[1]};color:${p[2]};">${esc(p[0])}</span>`; };
      const state = running
        ? '<span style="color:#166534;font-weight:600;">✅ Running.</span> Each date raises this family’s invoice and emails it; with autopay the card is charged.'
        : on ? '<span style="color:#92400E;font-weight:600;">⏸ Not running yet.</span> This schedule was saved before schedules raised invoices. Press <strong>Save schedule</strong> to start it.'
          : 'No billing schedule is set for this family. Save one to start it; until then the family is billed by the monthly invoice run.';
      const runs = (r && r.runs) || [];
      const sel = 'width:100%;padding:8px 9px;border:1px solid #E2E8F0;border-radius:8px;margin-top:6px;font-size:13.5px;';
      detail.innerHTML = `
        <div style="font-size:13px;color:#475569;margin-bottom:12px;">${state}</div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;max-width:760px;">
          <div><label for="bs-freq" style="font-size:13px;font-weight:600;display:block;">How often</label>
            <select id="bs-freq" style="${sel}">
              <option value="weekly" ${s.frequency === 'weekly' ? 'selected' : ''}>Weekly</option>
              <option value="biweekly" ${s.frequency === 'biweekly' ? 'selected' : ''}>Every two weeks</option>
              <option value="monthly" ${s.frequency === 'monthly' ? 'selected' : ''}>Monthly</option>
            </select></div>
          <div id="bs-dow-wrap"><label for="bs-dow" style="font-size:13px;font-weight:600;display:block;">Invoice on</label>
            <select id="bs-dow" style="${sel}">${DAYS.map((d, i) => `<option value="${i}" ${+(s.day_of_week ?? 1) === i ? 'selected' : ''}>${d}</option>`).join('')}</select></div>
          <div id="bs-dom-wrap"><label for="bs-dom" style="font-size:13px;font-weight:600;display:block;">Invoice on day</label>
            <select id="bs-dom" style="${sel}">${Array.from({ length: 31 }, (_, i) => i + 1).map(n => `<option value="${n}" ${+(s.day_of_month || 1) === n ? 'selected' : ''}>${n}</option>`).join('')}</select></div>
        </div>
        <div id="bs-cover" style="font-size:12.5px;color:#64748B;margin-top:8px;max-width:760px;"></div>
        <div id="bs-next" style="margin-top:12px;font-size:13.5px;color:#0F172A;min-height:20px;"></div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px;">
          <button id="bs-save" class="kt-btn kt-btn-primary"${running ? '' : ' data-kt-always-save'}>Save schedule</button>
          ${on ? `<button id="bs-off" class="kt-btn kt-btn-danger">Stop schedule</button>` : ''}
        </div>
        <div id="bs-msg" role="status" style="font-size:13px;min-height:18px;margin-top:10px;"></div>
        <h3 style="font-size:14px;margin:18px 0 8px;">Recent runs</h3>
        ${runs.length ? `<div style="overflow-x:auto;"><table class="kt-table" style="width:100%;font-size:13px;">
          <thead><tr><th>Date</th><th>Covers</th><th>Result</th><th style="text-align:right;">Amount</th><th>Invoice</th><th>Note</th></tr></thead>
          <tbody>${runs.map(x => `<tr><td>${esc(fd(x.run_on))}</td><td>${esc(sd(x.period_start))} – ${esc(sd(x.period_end))}</td><td>${pill(x.status)}</td>
            <td style="text-align:right;">${x.amount != null ? '$' + Number(x.amount).toFixed(2) : '—'}</td><td>${esc(x.invoice_number || '—')}</td><td style="color:#475569;">${esc(x.message || '')}</td></tr>`).join('')}</tbody>
        </table></div>` : '<div style="font-size:13px;color:#64748B;">Nothing has run for this family yet.</div>'}`;
      const $ = (id) => document.getElementById(id);
      const body = () => {
        const f = $('bs-freq').value;
        return { family_id: fid, frequency: f, day_of_week: f === 'monthly' ? null : +$('bs-dow').value, day_of_month: f === 'monthly' ? +$('bs-dom').value : null };
      };
      let seq = 0;
      const refresh = async () => {
        const f = $('bs-freq').value;
        // !important: the page polish sets grid children to display:block, which beat a plain inline display:none.
        const show = (id, yes) => { const e = $(id); e.hidden = !yes; if (yes) e.style.removeProperty('display'); else e.style.setProperty('display', 'none', 'important'); };
        show('bs-dow-wrap', f !== 'monthly');
        show('bs-dom-wrap', f === 'monthly');
        $('bs-cover').textContent = f === 'weekly' ? 'Each invoice covers the 7 days from its date: the monthly tuition × 12 ÷ 52. Due 7 days after.'
          : f === 'biweekly' ? 'Each invoice covers the 14 days from its date: the monthly tuition × 24 ÷ 52. Due 7 days after.'
            : 'An invoice on the 1st covers that month; on any later day it covers the next month (billed ahead). Due 15 days after. Days 29–31 use the last day of a shorter month.';
        const my = ++seq;
        $('bs-next').innerHTML = '<span style="color:#64748B;">Working out the next invoice…</span>';
        try {
          const p = await Api.post('/billing/schedule/preview', body());
          if (my !== seq) return;
          $('bs-next').innerHTML = `📅 Next invoice: <strong>${esc(fd(p.next_invoice))}</strong>, for ${esc(sd(p.next_period.start))} – ${esc(fd(p.next_period.end))}${running ? '' : ' <span style="color:#64748B;">(once saved)</span>'}`;
        } catch (e) { if (my === seq) $('bs-next').innerHTML = `<span style="color:#B91C1C;">${esc((e && e.message) || 'Could not work out the next date.')}</span>`; }
      };
      ['bs-freq', 'bs-dow', 'bs-dom'].forEach(id => $(id).addEventListener('change', refresh));
      refresh();
      // Say what went wrong (2026-11-27): a failed Save or Stop used to leave the screen exactly as it was.
      const fail = (e, what) => {
        const m = $('bs-msg');
        if (m) { m.style.color = '#B91C1C'; m.textContent = (e && e.message) || what; }
      };
      const _bsSave = $('bs-save');
      if (_bsSave) _bsSave.onclick = async () => {
        _bsSave.disabled = true;
        let res;
        try { res = await Api.post('/billing/schedule', body()); }
        catch (e) { _bsSave.disabled = false; fail(e, 'Could not save the schedule. Please try again.'); return; }
        if (KT.Dom && KT.Dom.toast) KT.Dom.toast('Billing schedule saved. Next invoice ' + fd(res && res.next_invoice), 'success');
        $('bs-load').click();
      };
      const off = $('bs-off');
      if (off) off.onclick = async () => {
        const ok = KT.confirm ? await KT.confirm({ title: 'Stop this billing schedule?', description: 'No more invoices will be raised on its dates. Invoices already raised stay as they are.', okLabel: 'Stop schedule' }) : true;
        if (!ok) return;
        off.disabled = true;
        try { await Api.delete(`/billing/schedule/${fid}`); }
        catch (e) { off.disabled = false; fail(e, 'Could not stop the schedule. Please try again.'); return; }
        if (KT.Dom && KT.Dom.toast) KT.Dom.toast('Billing schedule stopped', 'success');
        $('bs-load').click();
      };
    };
  }

  window.KT = KT;
  window.KT.V22p58 = {
    renderWallet, renderLedger, renderRefunds, renderReports,
    renderVideoFeed, renderImmunSchedule, renderCacfp, renderBillingSchedule,
  };
})(window);
