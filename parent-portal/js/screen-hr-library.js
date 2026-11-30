/* ═══════════════════════════════════════════════════════════════════════
   screen-hr-library.js - KiddieTrac HR: the COMPANY DOCUMENT LIBRARY (2026-11-29, Anthony: "documents and letters
   section should be a full controlled file repository for company documents").

   - HR > Documents & letters > Company documents (tab 'docs', managers): folders and subfolders (drag a document or a
     folder onto a folder, or "Move to…"), documents with owner, review date, tags; every version kept (history,
     download any version, "Restore as new version"); Draft -> Waiting for approval -> Published (or Returned with a
     reason) -> Archived; who can see each folder / document (everyone, managers only, roles / centres / named people,
     or the same as the folder above); read & acknowledge (send, who has / hasn't, remind, re-acknowledge on a new
     version); search that only ever finds what the caller may open.
   - HR dashboard: a "Company documents" card (to approve, reviews overdue / due soon).
   - My HR > Company documents: "To read" (open it, then tick "I have read and understood") and the published
     documents this person may see, by folder, with search.
   Files are private (ProtectedMedia): a short-lived signed link is fetched only when someone opens one.
   Server: App\Http\Controllers\Api\HrLibraryController + App\Support\HrLibrary.
   Lazy: a "d" dependency of screen-hr.js and screen-hr-talent.js, never loaded on its own.
   ═══════════════════════════════════════════════════════════════════════ */
(function (window) {
  'use strict';
  var KT = window.KT;
  if (!KT || !KT.Api) return;
  var Api = KT.Api;

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function toast(i, t, m, c) { try { KT.toast && KT.toast(i, t, m || '', c); } catch (e) {} }
  function saved(m) { toast('✅', 'Saved', m || '', '#16A34A'); }
  function errMsg(e) {
    var d = e && e.data;
    if (d && d.errors) { var k = Object.keys(d.errors)[0]; if (k && d.errors[k] && d.errors[k][0]) return d.errors[k][0]; }
    return (d && d.message) || (e && e.message && !/^HTTP \d|fetch|network/i.test(e.message) ? e.message : '') || 'Something went wrong. Please try again.';
  }
  function fail(t, e) { toast('⚠️', t, errMsg(e), '#DC2626'); }
  function day(s) { return s ? (KT.dayLabel ? KT.dayLabel(String(s).slice(0, 10)) : String(s).slice(0, 10)) : ''; }
  function dateOf(ts) { return ts ? (KT.fmtDate ? KT.fmtDate(ts) : String(ts).slice(0, 10)) : ''; }   // a timestamp's date, in the agency's time zone
  function when(ts) { return ts ? (KT.fmtDateTime ? KT.fmtDateTime(ts) : String(ts)) : ''; }
  function today() { try { if (KT.agencyToday) return KT.agencyToday(); } catch (e) {} return new Date().toISOString().slice(0, 10); }
  function addMonths(ymd, n) { var p = ymd.split('-'); var d = new Date(Date.UTC(+p[0], +p[1] - 1 + n, Math.min(+p[2], 28))); return d.toISOString().slice(0, 10); }
  function pill(bg, fg, t) { return '<span data-kt-no-tone class="hrl-pill" style="background:' + bg + ';color:' + fg + ';">' + esc(t) + '</span>'; }
  function modal(o) { return KT.Shell.Modal.open(o); }
  function closeModal() { try { var r = document.getElementById('modalRoot'); var x = r && r.querySelector('.modal-close'); if (x) x.click(); } catch (e) {} }
  function later(fn) { setTimeout(fn, 0); }
  function el(html) { var d = document.createElement('div'); d.innerHTML = html; return d; }
  function val(box, k) { var e = box.querySelector('[data-f="' + k + '"]'); if (!e) return null; if (e.type === 'checkbox') return e.checked; var v = String(e.value || '').trim(); return v === '' ? null : v; }
  function msg(box, t) { var m = box.querySelector('[data-msg]'); if (m) m.textContent = t || ''; }
  function field(label, inner, wide) { return '<div' + (wide ? ' style="grid-column:1/-1;"' : '') + '><label class="hr-l">' + esc(label) + '</label>' + inner + '</div>'; }
  function input(k, v, type, extra) { return '<input class="hr-i" data-f="' + k + '" type="' + (type || 'text') + '" value="' + esc(v == null ? '' : v) + '" style="width:100%;"' + (extra || '') + '>'; }
  function select(k, inner) { return '<select class="hr-i" data-f="' + k + '" style="width:100%;">' + inner + '</select>'; }
  function check(k, v, label) { return '<label class="hrl-ck"><input type="checkbox" class="kt-nosw" data-f="' + k + '"' + (v ? ' checked' : '') + '> <span>' + esc(label) + '</span></label>'; }
  function size(b) { b = +b || 0; return b > 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB'; }
  var ERR = '<div data-msg style="color:#B91C1C;font-size:13px;margin-top:8px;"></div>';
  function kebabBtn(key) { return '<button type="button" class="kt-ka-kebab hrl-keb" data-keb="' + esc(key) + '" aria-label="Actions" data-kt-iconized="1">⋮</button>'; }
  /* ⋮ on a card row or inside a popup (no table there for kt-row-actions): KT.openActionMenu with detached buttons. */
  function menu(anchor, items) {
    var bs = items.filter(Boolean).map(function (it) { var b = document.createElement('button'); b.type = 'button'; b.textContent = it[0]; b.addEventListener('click', function () { it[1](); }); return b; });
    if (KT.openActionMenu) KT.openActionMenu(anchor, bs); else if (bs[0]) bs[0].click();
  }

  var CSS_ID = 'kt-hrl-css';
  function css() {
    if (document.getElementById(CSS_ID)) return;
    var s = document.createElement('style'); s.id = CSS_ID;
    s.textContent = '.hrl-pill{display:inline-block;padding:2px 9px;border-radius:999px;font-size:12px;font-weight:700;white-space:nowrap;}'
      + '.hrl-wrap{display:flex;gap:12px;align-items:flex-start;flex-wrap:wrap;}.hrl-tree{flex:0 0 230px;min-width:0;padding:8px 6px;}.hrl-list{flex:1 1 480px;min-width:0;}'
      + '.hrl-node{display:flex;align-items:center;gap:6px;padding:4px 6px;border-radius:8px;cursor:pointer;font-size:13.5px;min-height:30px;}'
      + '.hrl-node .n{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}.hrl-node .c{font-size:11.5px;color:#64748B;}'
      + '.hrl-node:hover{background:var(--kt-row-hover,rgba(14,116,144,.08));}.hrl-node.on{background:var(--kt-row-selected,rgba(14,116,144,.14));font-weight:700;}'
      + '.hrl-node.drop{outline:2px dashed #0E7490;outline-offset:-2px;}'
      + '.hrl-keb{width:28px;height:28px;border-radius:8px;border:1px solid #E2E8F0;background:#fff;cursor:pointer;font-size:15px;line-height:1;color:#334155;flex:0 0 auto;}'
      + '.hrl-chips{display:flex;gap:6px;flex-wrap:wrap;margin:0 0 10px;}.hrl-chip{border:1px solid #E2E8F0;background:#fff;border-radius:999px;padding:4px 11px;font-size:12.5px;cursor:pointer;min-height:28px;}'
      + '.hrl-chip.on{background:#0E7490;border-color:#0E7490;color:#fff;}.hrl-chip b{margin-left:4px;}'
      + '.hrl-row{display:flex;gap:10px;align-items:center;padding:8px 2px;border-bottom:1px solid #F1F5F9;}.hrl-row:last-child{border-bottom:0;}.hrl-row .t{flex:1;min-width:0;}.hrl-row .t b{font-size:13.5px;word-break:break-word;}'
      + '.hrl-sec{font-size:12px;letter-spacing:.05em;text-transform:uppercase;color:#0E7490;font-weight:800;margin:14px 0 6px;}'
      + '.hrl-ck{display:flex;gap:8px;align-items:center;font-size:13px;padding:2px 0;}.hrl-ck input{flex:0 0 auto;width:16px;height:16px;}'
      + '.hrl-pick{max-height:190px;overflow:auto;border:1px solid #E2E8F0;border-radius:8px;padding:6px 9px;}'
      + '.hrl-kv{display:grid;grid-template-columns:150px minmax(0,1fr);gap:4px 10px;font-size:13px;}.hrl-kv span{color:#64748B;}'
      + '.hrl-tags span{display:inline-block;background:#F1F5F9;color:#334155;border-radius:6px;padding:1px 7px;font-size:11.5px;margin:2px 4px 0 0;}'
      + '.hrl-path{font-size:12px;color:#64748B;}'
      + 'html.kt-dark .hrl-keb,html.kt-dark .hrl-chip{background:#0F172A;border-color:#334155;color:#E2E8F0;}html.kt-dark .hrl-chip.on{background:#0E7490;color:#fff;}'
      + 'html.kt-dark .hrl-row{border-color:#1E293B;}html.kt-dark .hrl-sec{color:#5EEAD4;}html.kt-dark .hrl-pick{border-color:#334155;}'
      + 'html.kt-dark .hrl-tags span{background:#1E293B;color:#CBD5E1;}html.kt-dark .hrl-node .c,html.kt-dark .hrl-path,html.kt-dark .hrl-kv span{color:#94A3B8;}'
      + '@media (max-width:760px){.hrl-tree{flex:1 1 100%;}.hrl-kv{grid-template-columns:110px minmax(0,1fr);}}';
    document.head.appendChild(s);
  }

  var ST = {
    draft: ['#F1F5F9', '#475569', 'Draft'], submitted: ['#FFFBEB', '#B45309', 'Waiting for approval'], returned: ['#FEF2F2', '#B91C1C', 'Returned'],
    published: ['#ECFDF5', '#047857', 'Published'], archived: ['#E2E8F0', '#334155', 'Archived'], superseded: ['#F8FAFC', '#64748B', 'Earlier version']
  };
  function statusPill(s) { var p = ST[s] || ST.draft; return pill(p[0], p[1], p[2]); }
  function reviewPill(d) {
    if (!d.review_on) return '<span class="hr-sub">—</span>';
    if (d.review_state === 'overdue') return pill('#FEF2F2', '#B91C1C', 'Review overdue') + '<div class="hr-sub">' + esc(day(d.review_on)) + '</div>';
    if (d.review_state === 'soon') return pill('#FFFBEB', '#B45309', 'Review due soon') + '<div class="hr-sub">' + esc(day(d.review_on)) + '</div>';
    return '<span style="white-space:nowrap;">' + esc(day(d.review_on)) + '</span>';
  }
  function verLabel(d) {
    var live = d.live ? 'v' + d.live.no : '';
    var lat = d.latest && (!d.live || d.latest.id !== d.live.id) ? 'v' + d.latest.no + ' ' : '';
    return (live ? '<b data-no-i18n>' + esc(live) + '</b>' : '<span class="hr-sub">' + esc('Not published') + '</span>')
      + (lat ? '<div class="hr-sub"><span data-no-i18n>' + esc(lat) + '</span>' + esc((ST[d.latest.status] || ST.draft)[2]) + '</div>' : '');
  }
  function tagsHtml(t) { return (t || []).length ? '<div class="hrl-tags" data-no-i18n>' + t.map(function (x) { return '<span>' + esc(x) + '</span>'; }).join('') + '</div>' : ''; }

  /* Preview without downloading: the house document viewer, fed a short-lived signed link. */
  async function openFile(vid, title, download) {
    var r;
    try { r = await Api.get('/hr/library/versions/' + vid + '/open'); } catch (e) { fail('Could not open the document', e); return false; }
    if (download || !r.previewable || !KT.viewDocument) {
      var a = document.createElement('a'); a.href = r.url; a.setAttribute('download', r.name || 'document'); a.setAttribute('data-kt-download', '1');
      document.body.appendChild(a); a.click(); a.remove(); return true;
    }
    KT.viewDocument(r.url, { title: r.title || title, filename: r.name, mime: r.mime, label: 'Company document' });
    return true;
  }

  // ── shared state of the manager tab ──────────────────────────────────────
  var S = { folder: null, q: '', archived: false, chip: '', data: null };

  function folderPath(folders, id) {
    var by = {}; folders.forEach(function (f) { by[f.id] = f; });
    var out = [], f = by[id], g = 0;
    while (f && g++ < 40) { out.unshift(f.name); f = f.parent_id ? by[f.parent_id] : null; }
    return out.join(' › ');
  }
  function folderOptions(folders, sel, skipId, blank) {
    var kids = {}; folders.forEach(function (f) { var p = f.parent_id || 0; (kids[p] = kids[p] || []).push(f); });
    var out = blank != null ? '<option value="">' + esc(blank) + '</option>' : '';
    (function walk(pid, depth) {
      (kids[pid] || []).forEach(function (f) {
        if (skipId && f.id === skipId) return;
        out += '<option value="' + f.id + '"' + (String(sel) === String(f.id) ? ' selected' : '') + '>' + '  '.repeat(depth) + esc(f.name) + '</option>';
        walk(f.id, depth + 1);
      });
    })(0, 0);
    return out;
  }

  // ── HR > Documents & letters > Company documents ─────────────────────────
  async function drawLibrary(host) {
    css();
    var qs = [];
    if (S.q) qs.push('q=' + encodeURIComponent(S.q));
    if (S.archived) qs.push('archived=1');
    var r;
    try { r = await Api.get('/hr/library' + (qs.length ? '?' + qs.join('&') : '')); } catch (e) { host.innerHTML = '<div class="hr-note">' + esc(errMsg(e)) + '</div>'; return; }
    if (!host.isConnected) return;
    S.data = r;
    var can = r.can || {}, fs = r.folders || [], docs = r.documents || [], sm = r.summary || {};
    if (S.folder && !fs.some(function (f) { return f.id === S.folder; })) S.folder = null;
    var reload = function () { if (host.isConnected) drawLibrary(host); };
    var h = '<div class="hr-note">Company documents: policies, procedures, handbooks and forms, kept under control. Every version is kept, a new version is approved before staff see it, '
      + 'each document has an owner and a review date, and you can ask people to read and acknowledge it. Staff find what they may see in My HR.</div>';
    h += '<div class="hr-bar" data-kt-nofb>' + (can.manage ? '<button type="button" class="hr-b p" data-act="up" data-kt-iconized="1">Upload document</button><button type="button" class="hr-b" data-act="nf" data-kt-iconized="1">New folder</button>' : '')
      + '<input class="hr-i" data-q type="search" placeholder="Search title, tags, description" value="' + esc(S.q) + '" style="flex:1 1 220px;min-width:0;max-width:360px;">'
      + '<button type="button" class="hr-b" data-act="q" data-kt-iconized="1">Search</button>'
      + (can.manage ? '<label class="hrl-ck" style="margin-left:4px;"><input type="checkbox" class="kt-nosw" data-arch' + (S.archived ? ' checked' : '') + '> <span>Show archived</span></label>' : '') + '</div>';
    if (can.manage) {
      var chips = [['approve', 'To approve', sm.to_approve], ['returned', 'Returned', sm.returned], ['drafts', 'Drafts', sm.drafts], ['overdue', 'Reviews overdue', sm.review_overdue], ['soon', 'Reviews due soon', sm.review_soon]];
      h += '<div class="hrl-chips">' + chips.map(function (c) {
        return '<button type="button" class="hrl-chip' + (S.chip === c[0] ? ' on' : '') + '" data-chip="' + c[0] + '" data-kt-iconized="1">' + esc(c[1]) + '<b data-no-i18n>' + (+c[2] || 0) + '</b></button>';
      }).join('') + '</div>';
    }
    // The list: the chosen folder, or search / a chip across every folder.
    var across = !!(S.q || S.chip);
    var rows = docs.filter(function (d) {
      if (S.chip === 'approve') return d.status === 'submitted';
      if (S.chip === 'returned') return d.status === 'returned';
      if (S.chip === 'drafts') return d.status === 'draft';
      if (S.chip === 'overdue') return d.review_state === 'overdue';
      if (S.chip === 'soon') return d.review_state === 'soon';
      if (across) return true;
      return S.folder ? d.folder_id === S.folder : true;
    });
    h += '<div class="hrl-wrap"><div class="kt-card hrl-tree" data-tree></div><div class="hrl-list"><div class="kt-card" data-list></div></div></div>';
    host.innerHTML = h;
    drawTree(host.querySelector('[data-tree]'), fs, docs, can, reload);
    drawRows(host.querySelector('[data-list]'), rows, fs, can, across || !S.folder, reload);
    var qi = host.querySelector('[data-q]');
    var go = function () { S.q = String(qi.value || '').trim(); S.chip = ''; reload(); };
    host.querySelector('[data-act="q"]').addEventListener('click', go);
    qi.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); go(); } });
    var ar = host.querySelector('[data-arch]'); if (ar) ar.addEventListener('change', function () { S.archived = ar.checked; reload(); });
    host.querySelectorAll('[data-chip]').forEach(function (b) { b.addEventListener('click', function () { var c = b.getAttribute('data-chip'); S.chip = S.chip === c ? '' : c; reload(); }); });
    var up = host.querySelector('[data-act="up"]'); if (up) up.addEventListener('click', function () { openEditDoc(null, r, reload); });
    var nf = host.querySelector('[data-act="nf"]'); if (nf) nf.addEventListener('click', function () { openFolder(null, S.folder, r, reload); });
  }

  function drawTree(box, fs, docs, can, reload) {
    var kids = {}; fs.forEach(function (f) { var p = f.parent_id || 0; (kids[p] = kids[p] || []).push(f); });
    var total = docs.filter(function (d) { return !d.archived; }).length;
    var h = '<div class="hrl-node' + (!S.folder ? ' on' : '') + '" data-fid=""><span aria-hidden="true">🗂️</span><span class="n">' + esc('All documents') + '</span><span class="c" data-no-i18n>' + total + '</span></div>';
    (function walk(pid, depth) {
      (kids[pid] || []).forEach(function (f) {
        h += '<div class="hrl-node' + (S.folder === f.id ? ' on' : '') + '" data-fid="' + f.id + '" style="padding-left:' + (6 + depth * 16) + 'px;"' + (f.can_manage ? ' draggable="true"' : '') + '>'
          + '<span aria-hidden="true">📁</span><span class="n" data-no-i18n data-kttip="' + esc(f.access_label || '') + '">' + esc(f.name) + '</span><span class="c" data-no-i18n>' + (f.count || 0) + '</span>'
          + (can.manage ? kebabBtn('f' + f.id) : '') + '</div>';
        walk(f.id, depth + 1);
      });
    })(0, 0);
    if (!fs.length) h += '<div class="hr-sub" style="padding:8px 6px;">' + esc(can.manage ? 'No folders yet. Start with one for your staff handbook.' : 'No company documents are shared with you yet.') + '</div>';
    box.innerHTML = h;
    var byId = {}; fs.forEach(function (f) { byId[f.id] = f; });
    box.querySelectorAll('.hrl-node').forEach(function (n) {
      var fid = n.getAttribute('data-fid') ? +n.getAttribute('data-fid') : null;
      n.addEventListener('click', function (e) { if (e.target.closest('[data-keb]')) return; S.folder = fid; S.q = ''; S.chip = ''; reload(); });
      // Drag a document (or a folder) onto a folder to move it.
      n.addEventListener('dragstart', function (e) { if (!fid) return; e.dataTransfer.setData('text/plain', 'f:' + fid); e.dataTransfer.effectAllowed = 'move'; });
      if (!fid || !can.manage) return;
      n.addEventListener('dragover', function (e) { e.preventDefault(); n.classList.add('drop'); });
      n.addEventListener('dragleave', function () { n.classList.remove('drop'); });
      n.addEventListener('drop', function (e) {
        e.preventDefault(); n.classList.remove('drop');
        var t = String(e.dataTransfer.getData('text/plain') || ''), m = /^(d|f):(\d+)$/.exec(t); if (!m || (m[1] === 'f' && +m[2] === fid)) return;
        var p = m[1] === 'd' ? Api.post('/hr/library/' + m[2] + '/move', { folder_id: fid }) : Api.post('/hr/library/folders/' + m[2] + '/move', { parent_id: fid });
        p.then(function () { toast('✅', 'Moved', byId[fid] ? byId[fid].name : '', '#16A34A'); reload(); }, function (er) { fail('Could not move it', er); });
      });
    });
    box.querySelectorAll('[data-keb]').forEach(function (b) {
      b.addEventListener('click', function (e) {
        e.stopPropagation();
        var f = byId[+b.getAttribute('data-keb').slice(1)]; if (!f) return;
        menu(b, [['New subfolder', function () { openFolder(null, f.id, S.data, reload); }],
          f.can_manage ? ['Rename and who can see it', function () { openFolder(f, null, S.data, reload); }] : null,
          f.can_manage ? ['Move to…', function () { openMoveFolder(f, reload); }] : null,
          ['Upload document here', function () { openEditDoc(null, S.data, reload, f.id); }],
          f.can_manage ? ['Delete folder', function () { deleteFolder(f, reload); }] : null]);
      });
    });
  }

  function drawRows(box, rows, fs, can, showFolder, reload) {
    if (!rows.length) {
      box.innerHTML = '<div class="hr-sub" style="padding:16px;">' + esc(S.q ? 'Nothing matches your search.' : (S.chip ? 'Nothing here right now.' : (S.folder ? 'No documents in this folder yet.' : 'No documents yet.'))) + '</div>';
      return;
    }
    box.innerHTML = '<table><thead><tr><th>Document</th><th>Status</th><th>Owner</th><th>Review</th><th>Read</th><th></th></tr></thead><tbody>'
      + rows.map(function (d) {
        var m = d.can && d.can.manage;
        var lat = d.latest || {};
        var acts = '<button type="button" data-a="view" data-id="' + d.id + '">View</button>';
        if (d.live) acts += '<button type="button" data-a="dl" data-id="' + d.id + '">Download</button>';
        if (m && !d.archived) {
          acts += '<button type="button" data-a="edit" data-id="' + d.id + '">Edit details</button><button type="button" data-a="ver" data-id="' + d.id + '">Upload new version</button>';
          if (lat.status === 'draft' || lat.status === 'returned') acts += '<button type="button" data-a="sub" data-id="' + d.id + '">Send for approval</button>';
          if (lat.status === 'draft' || lat.status === 'submitted') acts += '<button type="button" data-a="ok" data-id="' + d.id + '">Approve and publish</button>';
          if (lat.status === 'submitted') acts += '<button type="button" data-a="ret" data-id="' + d.id + '">Return with a reason</button>';
          if (d.live) acts += '<button type="button" data-a="send" data-id="' + d.id + '">Ask staff to read it</button><button type="button" data-a="acks" data-id="' + d.id + '">Who has read it</button>'
            + '<button type="button" data-a="rev" data-id="' + d.id + '">Mark reviewed</button>';
          acts += '<button type="button" data-a="move" data-id="' + d.id + '">Move to…</button><button type="button" data-a="arch" data-id="' + d.id + '">Archive</button>';
        } else if (m && d.archived) {
          acts += '<button type="button" data-a="unarch" data-id="' + d.id + '">Restore from archive</button>';
        }
        return '<tr data-doc="' + d.id + '"' + (m ? ' draggable="true"' : '') + '><td><b data-no-i18n>' + esc(d.title) + '</b><div class="hr-sub" data-no-i18n>' + esc(d.ref || '') + (d.category ? ' · ' + esc(d.category) : '') + (d.centre ? ' · ' + esc(d.centre) : '') + '</div>' + (showFolder ? '<div class="hrl-path" data-no-i18n>📁 ' + esc(folderPath(fs, d.folder_id)) + '</div>' : '') + tagsHtml(d.tags) + '</td>'
          + '<td>' + statusPill(d.status || 'published') + '<div style="margin-top:3px;">' + verLabel(d) + '</div></td>'
          + '<td data-no-i18n>' + esc(d.owner ? d.owner.name : '') + (d.owner ? '' : '<span class="hr-sub">—</span>') + '</td><td>' + reviewPill(d) + '</td>'
          + '<td style="white-space:nowrap;">' + (d.ack && d.ack.asked ? '<span data-no-i18n>' + esc(d.ack.done + ' / ' + d.ack.asked) + '</span>' : '<span class="hr-sub">—</span>') + '</td>'
          + '<td style="text-align:center;white-space:nowrap;">' + acts + '</td></tr>';
      }).join('') + '</tbody></table>';
    var byId = {}; rows.forEach(function (d) { byId[d.id] = d; });
    box.querySelectorAll('tr[data-doc][draggable]').forEach(function (tr) {
      tr.addEventListener('dragstart', function (e) { e.dataTransfer.setData('text/plain', 'd:' + tr.getAttribute('data-doc')); e.dataTransfer.effectAllowed = 'move'; });
    });
    box.querySelectorAll('[data-a]').forEach(function (b) {
      b.addEventListener('click', function () {
        var d = byId[+b.getAttribute('data-id')]; if (!d) return;
        var a = b.getAttribute('data-a');
        if (a === 'view') openView(d.id, reload);
        else if (a === 'dl') openFile(d.live.id, d.title, true);
        else if (a === 'edit') openEditDoc(d, S.data, reload);
        else if (a === 'ver') openNewVersion(d, reload);
        else if (a === 'sub') submitVersion(d, d.latest.id, reload);
        else if (a === 'ok') openApprove(d, d.latest, reload);
        else if (a === 'ret') openReturn(d, d.latest, reload);
        else if (a === 'send') openSend(d, S.data, reload);
        else if (a === 'acks') openAcks(d, null, reload);
        else if (a === 'rev') openReviewed(d, reload);
        else if (a === 'move') openMoveDoc(d, reload);
        else if (a === 'arch') archiveDoc(d, true, reload);
        else if (a === 'unarch') archiveDoc(d, false, reload);
      });
    });
    try { if (KT.enhanceTables) KT.enhanceTables(); } catch (e) {}
  }

  // ── who can see it (shared by documents and folders) ─────────────────────
  var MODES = { inherit: 'Same as the folder it is in', all: 'Everyone on staff', managers: 'Managers only (admins, and directors of its centre)', custom: 'Chosen roles, centres or people' };
  function accessBox(a, ch, isRootFolder) {
    a = a || { mode: isRootFolder ? 'managers' : 'inherit', roles: [], centres: [], people: [] };
    var modes = Object.keys(MODES).filter(function (k) { return !(isRootFolder && k === 'inherit'); });
    var roles = ch.roles || {}, centres = ch.centres || [], staff = ch.staff || [];
    return '<div data-acc><label class="hr-l">Who can see it</label><select class="hr-i" data-f="access_mode" style="width:100%;">'
      + modes.map(function (k) { return '<option value="' + k + '"' + (a.mode === k ? ' selected' : '') + '>' + esc(MODES[k]) + '</option>'; }).join('') + '</select>'
      + '<div data-custom style="margin-top:8px;"><div class="hr-sub" style="margin-bottom:6px;">' + esc('A person can see it when they hold one of the roles (if you pick any) and work at one of the centres (if you pick any), or when you name them. Managers always see what they manage.') + '</div>'
      + '<div class="hr-g"><div><label class="hr-l">Roles</label><div class="hrl-pick">' + Object.keys(roles).map(function (k) {
        return '<label class="hrl-ck"><input type="checkbox" class="kt-nosw" data-role="' + esc(k) + '"' + ((a.roles || []).indexOf(k) >= 0 ? ' checked' : '') + '> <span>' + esc(roles[k]) + '</span></label>';
      }).join('') + '</div></div><div><label class="hr-l">Centres</label><div class="hrl-pick">' + (centres.length ? centres.map(function (c) {
        return '<label class="hrl-ck"><input type="checkbox" class="kt-nosw" data-centre="' + c.id + '"' + ((a.centres || []).indexOf(c.id) >= 0 ? ' checked' : '') + '> <span data-no-i18n>' + esc(c.name) + '</span></label>';
      }).join('') : '<span class="hr-sub">—</span>') + '</div></div></div>'
      + '<label class="hr-l" style="margin-top:8px;">Named people</label><input class="hr-i" data-pq type="search" placeholder="Search names" style="width:100%;margin-bottom:6px;"><div class="hrl-pick" data-people>'
      + staff.map(function (s) {
        return '<label class="hrl-ck" data-pn="' + esc(String(s.name).toLowerCase()) + '"><input type="checkbox" class="kt-nosw" data-pid="' + s.id + '"' + ((a.people || []).indexOf(s.id) >= 0 ? ' checked' : '') + '> <span data-no-i18n>' + esc(s.name) + '</span></label>';
      }).join('') + '</div></div></div>';
  }
  function wireAccess(box) {
    var sel = box.querySelector('[data-f="access_mode"]'), cu = box.querySelector('[data-custom]');
    if (!sel || !cu) return;
    var sync = function () { cu.style.display = sel.value === 'custom' ? '' : 'none'; };
    sel.addEventListener('change', sync); sync();
    var pq = box.querySelector('[data-pq]');
    if (pq) pq.addEventListener('input', function () { var q = pq.value.trim().toLowerCase(); box.querySelectorAll('[data-pn]').forEach(function (l) { l.style.display = !q || l.getAttribute('data-pn').indexOf(q) >= 0 ? '' : 'none'; }); });
  }
  function readAccess(box) {
    var o = { access_mode: val(box, 'access_mode') || 'inherit', access_roles: [], access_centres: [], access_people: [] };
    if (o.access_mode !== 'custom') return o;
    box.querySelectorAll('[data-role]').forEach(function (c) { if (c.checked) o.access_roles.push(c.getAttribute('data-role')); });
    box.querySelectorAll('[data-centre]').forEach(function (c) { if (c.checked) o.access_centres.push(+c.getAttribute('data-centre')); });
    box.querySelectorAll('[data-pid]').forEach(function (c) { if (c.checked) o.access_people.push(+c.getAttribute('data-pid')); });
    return o;
  }
  function centreSelect(ch, cur, admin) {
    var cs = ch.centres || [];
    return select('centre_id', (admin ? '<option value="">' + esc('Whole agency (agency admins manage it)') + '</option>' : '')
      + cs.map(function (c) { return '<option value="' + c.id + '"' + (String(cur) === String(c.id) ? ' selected' : '') + '>' + esc(c.name) + '</option>'; }).join(''));
  }

  // ── documents ────────────────────────────────────────────────────────────
  function openEditDoc(d, ctx, done, folderId) {
    ctx = ctx || S.data || {};
    var ch = ctx.choices || {}, can = ctx.can || {}, isNew = !d;
    var fid = folderId || (d ? d.folder_id : S.folder);
    var fs = ctx.folders || [];
    if (isNew && !fs.length) { toast('ℹ️', 'Create a folder first', 'Documents live in folders.'); return; }
    var cats = (ch.categories || []).map(function (c) { return '<option value="' + esc(c) + '">'; }).join('');
    var staffOpts = '<option value="">' + esc('No owner') + '</option>' + (ch.staff || []).map(function (s) {
      var sel = d ? (d.owner && d.owner.id === s.id) : false;
      return '<option value="' + s.id + '"' + (sel ? ' selected' : '') + '>' + esc(s.name) + '</option>';
    }).join('');
    var box = el('<div class="hr-g">'
      + (isNew ? field('File (PDF, photo or Office document, up to 15 MB)', '<input class="hr-i" data-f="file" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,.heic,.heif,.doc,.docx,.xls,.xlsx,.txt" style="width:100%;">', true)
        + field('Folder', select('folder_id', folderOptions(fs, fid)), true) : '')
      + field('Title', input('title', d ? d.title : ''), true)
      + field('Description', '<textarea class="hr-i" data-f="description" rows="3" style="width:100%;min-height:72px;">' + esc(d ? d.description || '' : '') + '</textarea>', true)
      + field('Category', input('category', d ? d.category : '', 'text', ' list="hrl-cats"') + '<datalist id="hrl-cats">' + cats + '</datalist>')
      + field('Tags (comma separated)', input('tags', d ? (d.tags || []).join(', ') : ''))
      + field('Owner (reviews it)', select('owner_user_id', staffOpts))
      + field('Belongs to', centreSelect(ch, d ? d.centre_id : null, can.admin))
      + field('Next review date', input('review_on', d ? d.review_on : '', 'date'))
      + field('Review every (months)', input('review_every_months', d ? d.review_every_months : '12', 'number', ' min="1" max="60"'))
      + (isNew ? field('What this version is', input('change_note', 'First version'), true) : '')
      + '<div style="grid-column:1/-1;">' + accessBox(d ? d.access : null, ch, false) + '</div></div>'
      + (isNew ? '<div class="hr-sub" style="margin-top:8px;">' + esc('It starts as a draft that only managers see. Send it for approval, or approve and publish it yourself, when it is ready.') + '</div>' : '') + ERR);
    if (isNew && d == null) {
      // A new document is owned by whoever adds it, when they are on the staff list.
      var me = KT.user && KT.user.id ? +KT.user.id : 0, os = box.querySelector('[data-f="owner_user_id"]');
      if (me && os && os.querySelector('option[value="' + me + '"]')) os.value = String(me);
    }
    wireAccess(box);
    modal({ title: isNew ? 'Upload a company document' : 'Edit details', body: box, large: true, actions: [{ label: 'Cancel' }, { label: isNew ? 'Upload' : 'Save', primary: true, busyLabel: 'Saving…', handler: function () {
      var o = { title: val(box, 'title'), description: val(box, 'description'), category: val(box, 'category'), tags: val(box, 'tags'), owner_user_id: val(box, 'owner_user_id'),
        review_on: val(box, 'review_on'), review_every_months: val(box, 'review_every_months'), centre_id: val(box, 'centre_id') };
      var acc = readAccess(box);
      if (!o.title) { msg(box, 'Give the document a title.'); return false; }
      if (isNew) {
        var f = box.querySelector('[data-f="file"]').files[0];
        if (!f) { msg(box, 'Choose a file.'); return false; }
        var fd = new FormData();
        fd.append('file', f); fd.append('folder_id', val(box, 'folder_id') || '');
        Object.keys(o).forEach(function (k) { if (o[k] != null) fd.append(k, o[k]); });
        fd.append('change_note', val(box, 'change_note') || 'First version');
        fd.append('access_mode', acc.access_mode);
        ['access_roles', 'access_centres', 'access_people'].forEach(function (k) { acc[k].forEach(function (x) { fd.append(k + '[]', x); }); });
        return Api.postForm('/hr/library', fd).then(function () { saved('Uploaded as a draft.'); done(); }, function (e) { msg(box, errMsg(e)); return false; });
      }
      Object.keys(acc).forEach(function (k) { o[k] = acc[k]; });
      return Api.put('/hr/library/' + d.id, o).then(function () { saved(); done(); }, function (e) { msg(box, errMsg(e)); return false; });
    } }] });
  }

  function openNewVersion(d, done) {
    var box = el('<div class="hr-g">' + field('File', '<input class="hr-i" data-f="file" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,.heic,.heif,.doc,.docx,.xls,.xlsx,.txt" style="width:100%;">', true)
      + field('What changed', '<textarea class="hr-i" data-f="change_note" rows="3" style="width:100%;min-height:72px;"></textarea>', true) + '</div>'
      + '<div class="hr-sub" style="margin-top:8px;">' + esc('Every earlier version is kept. Staff keep seeing the published version until this one is approved.') + '</div>' + ERR);
    modal({ title: 'New version', body: box, actions: [{ label: 'Cancel' }, { label: 'Upload', primary: true, busyLabel: 'Uploading…', handler: function () {
      var f = box.querySelector('[data-f="file"]').files[0];
      if (!f) { msg(box, 'Choose a file.'); return false; }
      if (!val(box, 'change_note')) { msg(box, 'Say what changed in this version.'); return false; }
      var fd = new FormData(); fd.append('file', f); fd.append('change_note', val(box, 'change_note'));
      return Api.postForm('/hr/library/' + d.id + '/versions', fd).then(function () { saved('New version uploaded as a draft.'); done(); }, function (e) { msg(box, errMsg(e)); return false; });
    } }] });
  }

  async function submitVersion(d, vid, done) {
    try { await Api.post('/hr/library/versions/' + vid + '/submit', {}); toast('✅', 'Sent for approval', d.title, '#16A34A'); done(); } catch (e) { fail('Could not send it for approval', e); }
  }

  function openApprove(d, ver, done) {
    var box = el('<div class="hr-sub" style="margin-bottom:10px;">' + esc('Staff will see this version from now on. Your approval is recorded with the date, time and your approximate location.') + '</div>'
      + (d.live ? check('reack', false, 'Ask everyone who was asked to read the earlier version to acknowledge this one again') : '') + ERR);
    modal({ title: 'Approve and publish', body: box, actions: [{ label: 'Cancel' }, { label: 'Approve and publish', primary: true, busyLabel: 'Publishing…', handler: function () {
      return Api.post('/hr/library/versions/' + ver.id + '/approve', { reack: !!val(box, 'reack') }).then(function (r) {
        toast('✅', 'Published', r && r.reack ? 'Asked to read it again: ' + r.reack : '', '#16A34A'); done();
      }, function (e) { msg(box, errMsg(e)); return false; });
    } }] });
  }

  function openReturn(d, ver, done) {
    var box = el(field('What needs to change', '<textarea class="hr-i" data-f="reason" rows="3" style="width:100%;min-height:72px;"></textarea>', true) + ERR);
    modal({ title: 'Return with a reason', body: box, actions: [{ label: 'Cancel' }, { label: 'Return it', primary: true, busyLabel: 'Saving…', handler: function () {
      if (!val(box, 'reason')) { msg(box, 'Say what needs to change.'); return false; }
      return Api.post('/hr/library/versions/' + ver.id + '/return', { reason: val(box, 'reason') }).then(function () { saved('Returned.'); done(); }, function (e) { msg(box, errMsg(e)); return false; });
    } }] });
  }

  function openSend(d, ctx, done) {
    var ch = (ctx || S.data || {}).choices || {}, roles = ch.roles || {};
    var box = el('<div class="hr-sub" style="margin-bottom:8px;">' + esc('Each person gets a notice and a "To read" item in My HR. Only people who can see this document are asked.') + '</div>'
      + check('all', false, 'Everyone who can see it')
      + '<div class="hr-g" style="margin-top:8px;"><div><label class="hr-l">Roles</label><div class="hrl-pick">' + Object.keys(roles).map(function (k) {
        return '<label class="hrl-ck"><input type="checkbox" class="kt-nosw" data-role="' + esc(k) + '"> <span>' + esc(roles[k]) + '</span></label>'; }).join('') + '</div></div>'
      + '<div><label class="hr-l">Centres</label><div class="hrl-pick">' + (ch.centres || []).map(function (c) {
        return '<label class="hrl-ck"><input type="checkbox" class="kt-nosw" data-centre="' + c.id + '"> <span data-no-i18n>' + esc(c.name) + '</span></label>'; }).join('') + '</div></div></div>'
      + '<label class="hr-l" style="margin-top:8px;">Named people</label><input class="hr-i" data-pq type="search" placeholder="Search names" style="width:100%;margin-bottom:6px;"><div class="hrl-pick">'
      + (ch.staff || []).map(function (s) { return '<label class="hrl-ck" data-pn="' + esc(String(s.name).toLowerCase()) + '"><input type="checkbox" class="kt-nosw" data-pid="' + s.id + '"> <span data-no-i18n>' + esc(s.name) + '</span></label>'; }).join('') + '</div>'
      + '<div class="hr-g" style="margin-top:8px;">' + field('Read it by (optional)', input('due_on', '', 'date', ' min="' + today() + '"')) + '</div>' + ERR);
    var pq = box.querySelector('[data-pq]');
    pq.addEventListener('input', function () { var q = pq.value.trim().toLowerCase(); box.querySelectorAll('[data-pn]').forEach(function (l) { l.style.display = !q || l.getAttribute('data-pn').indexOf(q) >= 0 ? '' : 'none'; }); });
    modal({ title: 'Ask staff to read it', body: box, large: true, actions: [{ label: 'Cancel' }, { label: 'Send', primary: true, busyLabel: 'Sending…', handler: function () {
      var o = { all: !!val(box, 'all'), roles: [], centres: [], people: [], due_on: val(box, 'due_on') };
      box.querySelectorAll('[data-role]').forEach(function (c) { if (c.checked) o.roles.push(c.getAttribute('data-role')); });
      box.querySelectorAll('[data-centre]').forEach(function (c) { if (c.checked) o.centres.push(+c.getAttribute('data-centre')); });
      box.querySelectorAll('[data-pid]').forEach(function (c) { if (c.checked) o.people.push(+c.getAttribute('data-pid')); });
      if (!o.all && !o.roles.length && !o.centres.length && !o.people.length) { msg(box, 'Choose who should read it.'); return false; }
      return Api.post('/hr/library/' + d.id + '/send', o).then(function (r) {
        var m = 'Asked: ' + (r.asked || 0) + ' · Already asked: ' + (r.already || 0) + ' · Cannot see it: ' + (r.no_access || 0);
        toast('✅', 'Sent', m, '#16A34A'); done();
      }, function (e) { msg(box, errMsg(e)); return false; });
    } }] });
  }

  async function openAcks(d, versionId, done) {
    css();
    var r;
    try { r = await Api.get('/hr/library/' + d.id + '/acks' + (versionId ? '?version=' + versionId : '')); } catch (e) { return fail('Could not load who has read it', e); }
    var ppl = r.people || [], vs = r.versions || [];
    var done2 = ppl.filter(function (p) { return p.acknowledged_at; }).length, opened = ppl.filter(function (p) { return p.read_at && !p.acknowledged_at; }).length;
    var box = el((vs.length > 1 ? '<div class="hr-bar" data-kt-nofb><label class="hr-l" style="margin:0;">Version</label><select class="hr-i" data-ver>' + vs.map(function (x) {
        return '<option value="' + x.id + '"' + (x.id === r.version_id ? ' selected' : '') + '>v' + x.no + (x.id === r.live_version_id ? ' (published)' : '') + ' · ' + x.asked + '</option>'; }).join('') + '</select></div>' : '')
      + '<div class="hr-stats"><div class="hr-stat"><b>' + ppl.length + '</b><span>Asked</span></div><div class="hr-stat"><b>' + done2 + '</b><span>Acknowledged</span></div>'
      + '<div class="hr-stat"><b>' + opened + '</b><span>Opened, not acknowledged</span></div><div class="hr-stat"><b>' + (ppl.length - done2 - opened) + '</b><span>Not opened</span></div></div>'
      + (ppl.length ? ppl.map(function (p) {
        var st = p.acknowledged_at ? pill('#ECFDF5', '#047857', 'Acknowledged') + '<div class="hr-sub">' + esc(when(p.acknowledged_at)) + '</div>'
          + (p.stamp ? '<div class="hr-sub" data-no-i18n>' + esc(p.stamp.ip) + '<br>' + esc(p.stamp.location) + '</div>' : '')
          : p.read_at ? pill('#E0F2FE', '#075985', 'Opened') + '<div class="hr-sub">' + esc(when(p.read_at)) + '</div>' : pill('#FFFBEB', '#B45309', 'Not yet');
        return '<div class="hrl-row"><div class="t"><b data-no-i18n>' + esc(p.name) + '</b><div class="hr-sub">' + (p.due_on ? esc('Read by') + ' ' + esc(day(p.due_on)) : '')
          + (p.remind_count ? ' · ' + esc('Reminded') + ' <span data-no-i18n>' + p.remind_count + '×</span>' : '') + '</div></div><div style="text-align:right;">' + st + '</div></div>';
      }).join('') : '<div class="hr-sub" style="padding:10px 2px;">Nobody has been asked to read this version.</div>'));
    var outstanding = r.version_id === r.live_version_id && ppl.some(function (p) { return !p.acknowledged_at; });
    var acts = [{ label: 'Close' }];
    if (outstanding) acts.push({ label: 'Remind the ones outstanding', primary: true, busyLabel: 'Sending…', handler: function () {
      return Api.post('/hr/library/' + d.id + '/remind', {}).then(function (x) { toast('✅', 'Reminded', (x.reminded || 0) ? String(x.reminded) : 'Everyone outstanding was reminded in the last 12 hours.', '#16A34A'); if (done) done(); },
        function (e) { fail('Could not send the reminder', e); return false; });
    } });
    modal({ title: 'Who has read it', body: box, large: true, actions: acts });
    var vsel = box.querySelector('[data-ver]'); if (vsel) vsel.addEventListener('change', function () { later(function () { openAcks(d, +vsel.value, done); }); });
  }

  function openReviewed(d, done) {
    var next = d.review_every_months ? addMonths(today(), d.review_every_months) : addMonths(today(), 12);
    var box = el('<div class="hr-sub" style="margin-bottom:8px;">' + esc('Confirm the document is still right. If anything changed, upload a new version first.') + '</div><div class="hr-g">'
      + field('Next review date', input('next_review_on', next, 'date', ' min="' + today() + '"')) + '</div>' + ERR);
    modal({ title: 'Mark reviewed', body: box, actions: [{ label: 'Cancel' }, { label: 'Mark reviewed', primary: true, busyLabel: 'Saving…', handler: function () {
      return Api.post('/hr/library/' + d.id + '/reviewed', { next_review_on: val(box, 'next_review_on') }).then(function () { saved('Marked reviewed.'); done(); }, function (e) { msg(box, errMsg(e)); return false; });
    } }] });
  }

  function openMoveDoc(d, done) {
    var fs = (S.data || {}).folders || [];
    var box = el(field('Move to folder', select('folder_id', folderOptions(fs, d.folder_id)), true) + ERR);
    modal({ title: 'Move to…', body: box, actions: [{ label: 'Cancel' }, { label: 'Move', primary: true, busyLabel: 'Moving…', handler: function () {
      return Api.post('/hr/library/' + d.id + '/move', { folder_id: +val(box, 'folder_id') }).then(function () { toast('✅', 'Moved', '', '#16A34A'); done(); }, function (e) { msg(box, errMsg(e)); return false; });
    } }] });
  }

  async function archiveDoc(d, on, done) {
    if (on) {
      var ok = KT.confirm ? await KT.confirm({ title: 'Archive this document?', description: 'Staff stop seeing it. Its versions, files and acknowledgements are kept, and you can restore it from "Show archived".', okLabel: 'Archive' }) : true;
      if (!ok) return;
    }
    try { await Api.post('/hr/library/' + d.id + (on ? '/archive' : '/unarchive'), {}); toast('✅', on ? 'Archived' : 'Restored', d.title, '#16A34A'); done(); } catch (e) { fail('Could not change it', e); }
  }

  // ── folders ──────────────────────────────────────────────────────────────
  function openFolder(f, parentId, ctx, done) {
    ctx = ctx || S.data || {};
    var ch = ctx.choices || {}, can = ctx.can || {}, fs = ctx.folders || [];
    var isRoot = f ? !f.parent_id : !parentId;
    var box = el('<div class="hr-g">' + field('Folder name', input('name', f ? f.name : ''), true)
      + (!f ? field('Inside', select('parent_id', folderOptions(fs, parentId, null, 'Top level')), true) : '')
      + field('Belongs to', centreSelect(ch, f ? f.centre_id : null, can.admin), true)
      + '<div style="grid-column:1/-1;">' + accessBox(f ? f.access : null, ch, isRoot) + '</div></div>'
      + '<div class="hr-sub" style="margin-top:8px;">' + esc('Documents in this folder follow who can see it, unless a document says otherwise.') + '</div>' + ERR);
    var ps = box.querySelector('[data-f="parent_id"]');
    if (ps) ps.addEventListener('change', function () {
      // A top-level folder has no folder above it to copy.
      var am = box.querySelector('[data-f="access_mode"]'), inh = am && am.querySelector('option[value="inherit"]');
      if (!ps.value && inh) { inh.remove(); if (am.value === 'inherit' || !am.value) am.value = 'managers'; am.dispatchEvent(new Event('change')); }
      if (ps.value && am && !inh) { var o = document.createElement('option'); o.value = 'inherit'; o.textContent = MODES.inherit; am.insertBefore(o, am.firstChild); }
    });
    wireAccess(box);
    modal({ title: f ? 'Folder' : 'New folder', body: box, large: true, actions: [{ label: 'Cancel' }, { label: 'Save', primary: true, busyLabel: 'Saving…', handler: function () {
      var o = readAccess(box);
      o.name = val(box, 'name'); o.centre_id = val(box, 'centre_id');
      if (!o.name) { msg(box, 'Give the folder a name.'); return false; }
      if (!f) o.parent_id = val(box, 'parent_id');
      return (f ? Api.put('/hr/library/folders/' + f.id, o) : Api.post('/hr/library/folders', o)).then(function (r) {
        saved('Folder saved.'); if (!f && r && r.id) S.folder = r.id; done();
      }, function (e) { msg(box, errMsg(e)); return false; });
    } }] });
  }

  function openMoveFolder(f, done) {
    var fs = (S.data || {}).folders || [];
    var box = el(field('Move into', select('parent_id', folderOptions(fs, f.parent_id, f.id, 'Top level')), true) + ERR);
    modal({ title: 'Move to…', body: box, actions: [{ label: 'Cancel' }, { label: 'Move', primary: true, busyLabel: 'Moving…', handler: function () {
      return Api.post('/hr/library/folders/' + f.id + '/move', { parent_id: val(box, 'parent_id') ? +val(box, 'parent_id') : null }).then(function () { toast('✅', 'Moved', '', '#16A34A'); done(); },
        function (e) { msg(box, errMsg(e)); return false; });
    } }] });
  }

  async function deleteFolder(f, done) {
    var ok = KT.confirm ? await KT.confirm({ title: 'Delete this folder?', description: 'Only an empty folder can be deleted.', okLabel: 'Delete folder' }) : true;
    if (!ok) return;
    try { await Api.post('/hr/library/folders/' + f.id + '/delete', {}); if (S.folder === f.id) S.folder = null; toast('✅', 'Deleted', f.name, '#16A34A'); done(); } catch (e) { fail('Could not delete the folder', e); }
  }

  // ── one document ─────────────────────────────────────────────────────────
  async function openView(id, done) {
    css();
    var r;
    try { r = await Api.get('/hr/library/' + id); } catch (e) { return fail('Could not open the document', e); }
    var d = r.document, vs = r.versions || [], m = d.can && d.can.manage;
    var kv = function (k, v) { return '<span>' + esc(k) + '</span><div data-no-i18n>' + (v == null || v === '' ? '<span class="hr-sub">—</span>' : v) + '</div>'; };
    var h = '<div class="hrl-kv">' + kv('Reference', esc(d.ref || '')) + (r.path && r.path.length ? kv('Folder', esc(r.path.join(' › '))) : '')
      + (m ? kv('Status', statusPill(d.status)) : '') + kv('Published version', d.live ? 'v' + d.live.no + ' · ' + esc(when(d.live.published_at)) : '')
      + kv('Owner', d.owner ? esc(d.owner.name) : '') + kv('Next review', d.review_on ? reviewPill(d) : '') + kv('Last reviewed', d.last_reviewed_at ? esc(when(d.last_reviewed_at)) : '')
      + (d.category ? kv('Category', esc(d.category)) : '') + (d.tags && d.tags.length ? kv('Tags', tagsHtml(d.tags)) : '')
      + (m ? kv('Who can see it', esc(d.access_label || '')) + kv('Belongs to', esc(d.centre || 'Whole agency')) : '') + '</div>'
      + (d.description ? '<div style="margin-top:10px;font-size:13.5px;white-space:pre-wrap;" data-no-i18n>' + esc(d.description) + '</div>' : '');
    if (d.mine && d.mine.asked && d.mine.current) {
      h += '<div class="hr-note" style="margin-top:10px;">' + (d.mine.acknowledged_at ? esc('You acknowledged this version') + ' · ' + esc(when(d.mine.acknowledged_at)) : esc('You are asked to read this document and confirm you have read and understood it.')) + '</div>';
    }
    h += '<div class="hrl-sec">' + esc(m ? 'Version history' : 'Document') + '</div>' + vs.map(function (x) {
      var who = [];
      if (x.uploaded_by) who.push(esc('Uploaded by') + ' <span data-no-i18n>' + esc(x.uploaded_by) + '</span> · ' + esc(when(x.created_at)));
      if (x.submitted_by && x.submitted_at) who.push(esc('Sent for approval by') + ' <span data-no-i18n>' + esc(x.submitted_by) + '</span> · ' + esc(when(x.submitted_at)));
      if (x.approved_by) who.push(esc('Approved by') + ' <span data-no-i18n>' + esc(x.approved_by) + '</span> · ' + esc(when(x.approved_at)) + (x.approval_stamp ? ' <span data-no-i18n class="hr-sub">(' + esc(x.approval_stamp.ip) + '; ' + esc(x.approval_stamp.location) + ')</span>' : ''));
      else if (x.published_at && x.status !== 'draft') who.push(esc('Published') + ' · ' + esc(when(x.published_at)));
      if (x.returned_by) who.push(esc('Returned by') + ' <span data-no-i18n>' + esc(x.returned_by) + '</span> · ' + esc(when(x.returned_at)) + (x.return_reason ? ': <i data-no-i18n>' + esc(x.return_reason) + '</i>' : ''));
      if (x.reack_required) who.push(esc('Everyone asked before was asked to acknowledge it again'));
      return '<div class="hrl-row"><div class="t"><b data-no-i18n>v' + x.no + '</b> ' + (x.live ? pill('#ECFDF5', '#047857', 'Published') : statusPill(x.status))
        + (x.restored_from_no ? ' <span class="hr-sub">' + esc('Restored from version') + ' <span data-no-i18n>' + x.restored_from_no + '</span></span>' : '')
        + '<div class="hr-sub" data-no-i18n>' + esc(x.file_name || '') + ' · ' + esc(size(x.file_size)) + (x.change_note ? ' · ' + esc(x.change_note) : '') + '</div>'
        + '<div class="hr-sub">' + who.join('<br>') + '</div></div>' + kebabBtn('v' + x.id) + '</div>';
    }).join('');
    if (m && (r.acks || []).length) {
      h += '<div class="hrl-sec">Read and acknowledged</div>' + r.acks.map(function (a) {
        return '<div class="hrl-row"><div class="t"><b data-no-i18n>v' + a.no + '</b> <span class="hr-sub" data-no-i18n>' + esc(a.done + ' / ' + a.asked) + '</span> <span class="hr-sub">' + esc('acknowledged') + '</span></div>'
          + '<button type="button" class="hr-b" data-acks="' + a.version_id + '" data-kt-iconized="1">Who has read it</button></div>';
      }).join('');
    }
    if (m && (r.history || []).length) {
      var LBL = { 'hr.library.created': 'Added (first version)', 'hr.library.updated': 'Details or access changed', 'hr.library.version_added': 'New version uploaded', 'hr.library.version_restored': 'Earlier version restored as a new version',
        'hr.library.submitted': 'Sent for approval', 'hr.library.approved': 'Approved and published', 'hr.library.returned': 'Returned with a reason', 'hr.library.archived': 'Archived', 'hr.library.unarchived': 'Restored from archive',
        'hr.library.moved': 'Moved to another folder', 'hr.library.reviewed': 'Marked reviewed', 'hr.library.sent': 'Sent to staff to read', 'hr.library.reminded': 'Reminder sent', 'hr.library.acknowledged': 'Acknowledged', 'hr.library.migrated': 'Moved from the earlier company documents' };
      h += '<div class="hrl-sec">History</div>' + r.history.slice(0, 40).map(function (x) {
        return '<div class="hrl-row"><div class="t">' + esc(LBL[x.action] || 'Changed') + (x.version ? ' <span data-no-i18n>(v' + x.version + ')</span>' : '') + '<div class="hr-sub"><span data-no-i18n>' + esc(x.who || '') + '</span>' + (x.who ? ' · ' : '') + esc(when(x.at)) + '</div></div></div>';
      }).join('');
    }
    var box = el(h);
    var acts = [{ label: 'Close' }];
    if (m && !d.archived) acts.push({ label: 'Edit details', handler: function () { later(function () { openEditDoc(d, S.data, done || function () {}); }); } });
    modal({ title: d.title, body: box, large: true, actions: acts });
    var byId = {}; vs.forEach(function (x) { byId[x.id] = x; });
    box.querySelectorAll('[data-keb]').forEach(function (b) {
      b.addEventListener('click', function () {
        var x = byId[+b.getAttribute('data-keb').slice(1)]; if (!x) return;
        menu(b, [x.previewable ? ['Preview', function () { openFile(x.id, d.title); }] : null, ['Download', function () { openFile(x.id, d.title, true); }],
          m && !d.archived && !(d.latest && d.latest.id === x.id) ? ['Restore as new version', function () { restoreVersion(d, x, done); }] : null]);
      });
    });
    box.querySelectorAll('[data-acks]').forEach(function (b) { b.addEventListener('click', function () { later(function () { openAcks(d, +b.getAttribute('data-acks'), done); }); }); });
  }

  async function restoreVersion(d, x, done) {
    var ok = KT.confirm ? await KT.confirm({ title: 'Restore version ' + x.no + '?', description: 'It becomes the newest version, as a draft. It still needs approval before staff see it.', okLabel: 'Restore as new version' }) : true;
    if (!ok) return;
    try { await Api.post('/hr/library/versions/' + x.id + '/restore', {}); toast('✅', 'Restored as a new version', d.title, '#16A34A'); closeModal(); if (done) later(done); } catch (e) { fail('Could not restore it', e); }
  }

  // ── HR dashboard card ────────────────────────────────────────────────────
  async function dashCard(grid) {
    if (!grid) return;
    css();
    var card = document.createElement('div'); card.className = 'hr-pc'; card.innerHTML = '<h4>Company documents</h4><div class="hr-sub">Loading…</div>';
    grid.appendChild(card);
    var r;
    try { r = await Api.get('/hr/library?summary=1'); } catch (e) { card.remove(); return; }
    if (!card.isConnected) return;
    var s = r.summary || {}, at = r.attention || [];
    var line = function (n, label, chip) {
      return '<div class="hrr-ck"><span class="m ' + (n ? 'n' : 'y') + '">' + (n ? '' : '✓') + '</span><div class="t"><b>' + esc(label) + '</b><div class="hr-sub" data-no-i18n>' + (+n || 0) + '</div></div>'
        + (n ? '<button type="button" class="hr-link" data-kt-iconized="1" data-chip="' + chip + '">See the list</button>' : '') + '</div>';
    };
    card.innerHTML = '<h4>Company documents</h4>' + line(s.to_approve, 'Waiting for approval', 'approve') + line(s.review_overdue, 'Reviews overdue', 'overdue') + line(s.review_soon, 'Reviews due in the next 14 days', 'soon')
      + (at.length ? '<div class="hrl-sec">Needs attention</div>' + at.map(function (d) {
        return '<div class="hrl-row"><div class="t"><b data-no-i18n>' + esc(d.title) + '</b><div class="hr-sub">' + (d.status === 'submitted' ? esc('Waiting for approval') : esc(d.review_state === 'overdue' ? 'Review overdue' : 'Review due soon') + ' · ' + esc(day(d.review_on))) + '</div></div></div>';
      }).join('') : '')
      + '<div class="hr-bar" style="margin:8px 0 0;"><button type="button" class="hr-b" data-open data-kt-iconized="1">Open company documents</button></div>';
    card.querySelectorAll('[data-chip]').forEach(function (b) { b.addEventListener('click', function () { S.chip = b.getAttribute('data-chip'); S.q = ''; location.hash = '#hr-documents'; }); });
    card.querySelector('[data-open]').addEventListener('click', function () { S.chip = ''; location.hash = '#hr-documents'; });
  }

  // ── My HR > Company documents (staff: published only, what they may see) ─
  async function mine(host) {
    css();
    var wrap = document.createElement('div'); wrap.setAttribute('data-hrl-mine', '1'); host.appendChild(wrap);
    var q = wrap.getAttribute('data-q') || '';
    var draw = async function (query) {
      var r, m;
      try { r = await Api.get('/hr/library' + (query ? '?q=' + encodeURIComponent(query) : '')); m = await Api.get('/hr/library/mine'); } catch (e) { wrap.innerHTML = ''; return; }
      if (!wrap.isConnected) return;
      var docs = (r.documents || []).filter(function (d) { return d.live; }), fs = r.folders || [], toRead = m.to_read || [], reviews = m.reviews || [];
      if (!docs.length && !toRead.length && !query) { wrap.innerHTML = ''; return; }
      var byId = {}; docs.forEach(function (d) { byId[d.id] = d; });
      var h = '<div class="hrt-sec">Company documents' + (toRead.length ? ' <span class="hr-sub">(<span data-no-i18n>' + toRead.length + '</span> ' + esc('to read') + ')</span>' : '') + '</div>';
      if (toRead.length) {
        h += '<div class="kt-card" style="padding:4px 12px;margin-bottom:10px;"><div class="hrl-sec">To read</div>' + toRead.map(function (t) {
          var d = byId[t.id] || { id: t.id, title: t.title };
          return '<div class="hrl-row"><div class="t"><b data-no-i18n>' + esc(t.title) + '</b><div class="hr-sub">' + (t.due_on ? (t.overdue ? pill('#FEF2F2', '#B91C1C', 'Overdue') + ' ' : '') + esc('Read by') + ' ' + esc(day(t.due_on)) : '')
            + (t.read_at ? (t.due_on ? ' · ' : '') + esc('Opened') : '') + '</div></div>'
            + '<span style="display:flex;gap:6px;flex-wrap:wrap;justify-content:flex-end;"><button type="button" class="hr-b" data-open="' + d.id + '" data-kt-iconized="1">Open</button>'
            + '<button type="button" class="hr-b p" data-ack="' + d.id + '" data-kt-iconized="1"' + (t.read_at ? '' : ' disabled data-kttip="' + esc('Open the document first') + '"') + '>I have read and understood</button></span></div>';
        }).join('') + '</div>';
      }
      if (reviews.length) {
        h += '<div class="kt-card" style="padding:4px 12px;margin-bottom:10px;"><div class="hrl-sec">Reviews due on documents you own</div>' + reviews.map(function (x) {
          return '<div class="hrl-row"><div class="t"><b data-no-i18n>' + esc(x.title) + '</b><div class="hr-sub">' + (x.overdue ? pill('#FEF2F2', '#B91C1C', 'Review overdue') : pill('#FFFBEB', '#B45309', 'Review due soon')) + ' ' + esc(day(x.review_on)) + '</div></div>'
            + '<button type="button" class="hr-b" data-rev="' + x.id + '" data-kt-iconized="1">Mark reviewed</button></div>';
        }).join('') + '</div>';
      }
      h += '<div class="kt-card" style="padding:8px 12px;"><div class="hr-bar" data-kt-nofb style="margin:0 0 4px;"><input class="hr-i" data-mq type="search" placeholder="Search company documents" value="' + esc(query || '') + '" style="flex:1 1 200px;min-width:0;max-width:340px;">'
        + '<button type="button" class="hr-b" data-ms data-kt-iconized="1">Search</button></div>';
      if (!docs.length) h += '<div class="hr-sub" style="padding:10px 2px;">' + esc(query ? 'Nothing matches your search.' : 'No company documents are shared with you yet.') + '</div>';
      var groups = {};
      docs.forEach(function (d) { var p = folderPath(fs, d.folder_id); (groups[p] = groups[p] || []).push(d); });
      Object.keys(groups).sort().forEach(function (p) {
        h += '<div class="hrl-sec" data-no-i18n>📁 ' + esc(p) + '</div>' + groups[p].map(function (d) {
          var st = d.mine && d.mine.current ? (d.mine.acknowledged_at ? pill('#ECFDF5', '#047857', 'Acknowledged') : pill('#E0F2FE', '#075985', 'To read')) : '';
          return '<div class="hrl-row"><div class="t"><b data-no-i18n>' + esc(d.title) + '</b> ' + st + '<div class="hr-sub"><span data-no-i18n>' + esc(d.ref || '') + ' · v' + d.live.no + '</span> · ' + esc(dateOf(d.live.published_at)) + '</div>' + tagsHtml(d.tags) + '</div>' + kebabBtn('d' + d.id) + '</div>';
        }).join('');
      });
      h += '</div>';
      wrap.innerHTML = h;
      var redraw = function () { draw(query); };
      var mq = wrap.querySelector('[data-mq]'), ms = wrap.querySelector('[data-ms]');
      var go = function () { draw(String(mq.value || '').trim()); };
      if (ms) ms.addEventListener('click', go);
      if (mq) mq.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); go(); } });
      wrap.querySelectorAll('[data-open]').forEach(function (b) { b.addEventListener('click', async function () {
        var d = byId[+b.getAttribute('data-open')];
        var vid = d && d.live ? d.live.id : null;
        if (!vid) { try { var one = await Api.get('/hr/library/' + b.getAttribute('data-open')); vid = one.document.live && one.document.live.id; d = one.document; } catch (e) { return fail('Could not open the document', e); } }
        if (vid && await openFile(vid, d.title)) setTimeout(redraw, 600);
      }); });
      wrap.querySelectorAll('[data-ack]').forEach(function (b) { b.addEventListener('click', function () { var id = +b.getAttribute('data-ack'); openAck(byId[id] || { id: id, title: (toRead.filter(function (t) { return t.id === id; })[0] || {}).title }, redraw); }); });
      wrap.querySelectorAll('[data-rev]').forEach(function (b) { b.addEventListener('click', function () { var id = +b.getAttribute('data-rev'); openReviewed(byId[id] || { id: id }, redraw); }); });
      wrap.querySelectorAll('[data-keb]').forEach(function (b) {
        b.addEventListener('click', function () {
          var d = byId[+b.getAttribute('data-keb').slice(1)]; if (!d) return;
          menu(b, [d.live.previewable ? ['Preview', function () { openFile(d.live.id, d.title).then(function (ok) { if (ok && d.mine && !d.mine.read_at) setTimeout(redraw, 600); }); }] : null,
            ['Download', function () { openFile(d.live.id, d.title, true).then(function (ok) { if (ok && d.mine && !d.mine.read_at) setTimeout(redraw, 600); }); }],
            ['Details', function () { openView(d.id, redraw); }],
            d.mine && d.mine.current && !d.mine.acknowledged_at ? ['I have read and understood', function () { openAck(d, redraw); }] : null,
            d.can && d.can.review && d.review_on ? ['Mark reviewed', function () { openReviewed(d, redraw); }] : null]);
        });
      });
    };
    await draw(q);
  }

  function openAck(d, done) {
    var box = el('<div style="font-size:14px;margin-bottom:10px;"><b data-no-i18n>' + esc(d.title || '') + '</b></div>'
      + check('ok', false, 'I have read and understood this document') + '<div class="hr-sub" style="margin-top:8px;">' + esc('Your agency sees the date and time you confirmed, with your approximate location.') + '</div>' + ERR);
    modal({ title: 'Read and acknowledge', body: box, actions: [{ label: 'Cancel' }, { label: 'Confirm', primary: true, busyLabel: 'Saving…', handler: function () {
      if (!val(box, 'ok')) { msg(box, 'Tick the box to confirm.'); return false; }
      return Api.post('/hr/library/' + d.id + '/acknowledge', {}).then(function () { toast('✅', 'Thank you', 'Acknowledged.', '#16A34A'); if (done) done(); try { if (KT.hrQuick && KT.hrQuick.sync) KT.hrQuick.sync(); } catch (e) {} },
        function (e) { msg(box, errMsg(e)); return false; });
    } }] });
  }

  window.KTHrLibrary = {
    has: function (tab) { return tab === 'docs'; },
    draw: function (tab, host) { if (tab === 'docs') return drawLibrary(host); },
    dashCard: dashCard,
    mine: mine,
    openView: openView
  };
})(window);
