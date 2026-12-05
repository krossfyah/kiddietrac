/* ═══════════════════════════════════════════════════════════════════
   KiddieTrac — Nova Scotia records (2026-12-05, Phase 3).

   For every location of a Nova Scotia agency:
   - Parent committee: members and positions against the composition rule
     (5+, 3+ parents, a licensee representative, a staff member or care
     provider, parents the majority), meetings (2+ a year, linked to an
     RSVP event when one went out) and the minutes of each, kept on file.
   - Postings: what must be posted in a visible place, and when it was.
   - Child files: complete before the first day; the 6-monthly
     development report due dates.
   - Daily records: each infant and toddler's comments from parents
     today, and the educators' answers (kept 6 months).
   - Home grants (family home agencies): Infant Toddler Grant days,
     classification grant, retirement and benefits.

   #ns-records (agency_admin, centre_director; platform admins inside an
   agency). Nova Scotia only: the menu item shows where /director/ns-records
   answers enabled. API: /director/ns-records* (NsRecordsController).
   House style: plain buttons in the last cell (kt-row-actions makes the ⋮),
   edits in the house popup.
   ═══════════════════════════════════════════════════════════════════ */
(function (window) {
  'use strict';
  var KT = window.KT || {};
  var Shell = KT.Shell, Api = KT.Api;
  if (!Shell || !Api) return;

  var BASE = '/director/ns-records';
  var MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  var KIND = { parent: 'Parent', licensee: 'Licensee representative', staff: 'Staff member', provider: 'Care provider', other: 'Other' };
  var S = { tab: 'committee', loc: null, date: null, month: null, boot: null };

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; });
  }
  function day(ymd) {
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(ymd || '');
    return m ? MON[+m[2] - 1] + ' ' + (+m[3]) + ', ' + m[1] : '—';
  }
  function money(n) { return n == null ? '—' : '$' + (+n || 0).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
  function toast(icon, title, msg, colour) { if (KT.toast) KT.toast(icon, title, msg || '', colour); }
  function fail(e) { toast('⚠️', 'Could not save', e && e.message, '#DC2626'); return false; }

  var INPUT = 'box-sizing:border-box;height:32px;padding:4px 8px;border:1px solid #CBD5E1;border-radius:7px;font-size:13px;background:#fff;color:#0F172A;';
  var BTN = 'height:30px;padding:0 12px;border-radius:8px;border:1px solid #CBD5E1;background:#fff;color:#1E293B;font-size:12.5px;font-weight:600;cursor:pointer;';
  var PRIMARY = BTN + 'background:#0F2540;border-color:#0F2540;color:#fff;';
  var NOTE = 'background:#FFF7ED;border:1px solid #FED7AA;color:#7C2D12;border-radius:10px;padding:10px 12px;font-size:12.5px;margin:0 0 12px;';
  var INFO = 'background:#F1F5F9;border:1px solid #E2E8F0;color:#334155;border-radius:10px;padding:10px 12px;font-size:12.5px;margin:0 0 12px;line-height:1.5;';
  var TH = 'text-align:left;padding:8px 10px;font-size:12px;color:#475569;border-bottom:1px solid #E2E8F0;white-space:nowrap;';
  var TD = 'padding:8px 10px;font-size:13px;border-bottom:1px solid #F1F5F9;vertical-align:top;';
  var LBL = 'display:block;font-size:12px;font-weight:600;color:#475569;margin:0 0 4px;';
  var PILL = { ok: ['#047857', '#D1FAE5'], missing: ['#92600A', '#FEF3C7'], stale: ['#92600A', '#FEF3C7'], due_soon: ['#92600A', '#FEF3C7'], overdue: ['#BE4038', '#FDECEA'], na: ['#475569', '#F1F5F9'] };

  function pill(state, text) {
    var c = PILL[state] || PILL.na;
    return '<span style="display:inline-block;font-size:11px;font-weight:700;color:' + c[0] + ';background:' + c[1] + ';border-radius:20px;padding:2px 9px;white-space:nowrap;">' + esc(text) + '</span>';
  }
  function table(head, rows) {
    return '<div style="overflow-x:auto;border:1px solid #E2E8F0;border-radius:12px;background:#fff;margin:0 0 14px;"><table class="kt-table" style="width:100%;border-collapse:collapse;">'
      + '<thead><tr>' + head.map(function (h) { return '<th style="' + TH + '">' + esc(h) + '</th>'; }).join('') + '</tr></thead><tbody>'
      + (rows.length ? rows.join('') : '<tr><td colspan="' + head.length + '" style="' + TD + 'color:#64748B;">Nothing yet.</td></tr>') + '</tbody></table></div>';
  }
  function loc() { return ((S.boot && S.boot.locations) || []).filter(function (c) { return String(c.id) === String(S.loc); })[0] || null; }
  function modal(title, wrap, save) {
    Shell.Modal.open({ title: title, body: wrap, actions: [{ label: 'Cancel' }, { label: 'Save', primary: true, busyLabel: 'Saving…', handler: save }] });
  }
  function loading(body) { body.innerHTML = '<p style="color:#64748B;font-size:13px;">Loading…</p>'; }
  function loadErr(body, e) { body.innerHTML = '<div style="' + NOTE + '">' + esc((e && e.message) || 'Could not load.') + '</div>'; }

  // ── Parent committee ──────────────────────────────────────────────
  function paintCommittee(body) {
    loading(body);
    Api.get(BASE + '/committee?centre_id=' + encodeURIComponent(S.loc)).then(function (d) {
      var ck = d.check || { items: [] };
      body.innerHTML = '<div style="' + INFO + '"><span>' + esc((S.boot.committee_rules || {}).rule || '') + '</span></div>'
        + '<div style="display:flex;flex-wrap:wrap;gap:6px;margin:0 0 14px;">' + ck.items.map(function (i) { return pill(i.ok ? 'ok' : 'overdue', (i.ok ? '✓ ' : '✗ ') + i.text); }).join('') + '</div>'
        + '<div style="display:flex;justify-content:space-between;align-items:center;margin:0 0 8px;"><h3 style="font-size:14px;margin:0;">Members</h3><button type="button" data-nsr-add style="' + PRIMARY + '">+ Add member</button></div>'
        + table(['Name', 'Member as', 'Position', 'Joined', ''], d.members.map(function (m, i) {
          return '<tr><td style="' + TD + '">' + esc(m.name) + '</td><td style="' + TD + '">' + esc(KIND[m.kind] || m.kind) + '</td><td style="' + TD + '">' + esc(m.position || '—') + '</td>'
            + '<td style="' + TD + '">' + day(m.joined_on) + '</td><td style="' + TD + '" class="kt-row-actions"><button type="button" data-nsr-edit="' + i + '" style="' + BTN + '">Edit</button> '
            + '<button type="button" data-nsr-left="' + i + '" style="' + BTN + '">Stepped down</button></td></tr>';
        }))
        + '<div style="display:flex;justify-content:space-between;align-items:center;margin:6px 0 8px;"><h3 style="font-size:14px;margin:0;">Meetings</h3><button type="button" data-nsr-meet style="' + PRIMARY + '">+ Record a meeting</button></div>'
        + table(['Held on', 'RSVP', 'Minutes', 'Notes', ''], d.meetings.map(function (m, i) {
          return '<tr><td style="' + TD + '">' + day(m.held_on) + '</td><td style="' + TD + '">' + (m.rsvp_event_id ? esc(m.event_title || 'RSVP event') + (m.registered != null ? ' · ' + m.registered + ' <span>coming</span>' : '') : '—') + '</td>'
            + '<td style="' + TD + '">' + (m.minutes_document_id ? pill('ok', 'On file') : pill('missing', 'Not on file')) + '</td><td style="' + TD + '">' + esc(m.notes || '') + '</td>'
            + '<td style="' + TD + '" class="kt-row-actions"><button type="button" data-nsr-min="' + i + '" style="' + BTN + '">' + (m.minutes_document_id ? 'Replace minutes' : 'Upload minutes') + '</button>'
            + (m.minutes_document_id ? ' <button type="button" data-nsr-dl="' + i + '" style="' + BTN + '">Download minutes</button>' : ' <button type="button" data-nsr-del="' + i + '" style="' + BTN + '">Remove</button>') + '</td></tr>';
        }))
        + '<div style="font-size:12px;color:#64748B;">Post the member list and the latest minutes at the location (Postings tab). Send the meeting invitation from RSVP events, then link it here.</div>';
      body.querySelector('[data-nsr-add]').onclick = function () { openMember(body, null); };
      body.querySelectorAll('[data-nsr-edit]').forEach(function (b) { b.onclick = function () { openMember(body, d.members[+b.getAttribute('data-nsr-edit')]); }; });
      body.querySelectorAll('[data-nsr-left]').forEach(function (b) {
        b.onclick = function () {
          var m = d.members[+b.getAttribute('data-nsr-left')];
          var w = document.createElement('div');
          w.innerHTML = '<p style="font-size:13px;margin:0;">' + esc(m.name) + ' <span>leaves the committee today. The record is kept.</span></p>';
          modal('Stepped down', w, function () { return Api.delete(BASE + '/committee/members/' + m.id).then(function () { toast('✅', 'Saved', '', '#16A34A'); paintCommittee(body); }).catch(fail); });
        };
      });
      body.querySelector('[data-nsr-meet]').onclick = function () { openMeeting(body, d.events); };
      body.querySelectorAll('[data-nsr-min]').forEach(function (b) { b.onclick = function () { openMinutes(body, d.meetings[+b.getAttribute('data-nsr-min')]); }; });
      body.querySelectorAll('[data-nsr-dl]').forEach(function (b) {
        b.onclick = function () {
          var m = d.meetings[+b.getAttribute('data-nsr-dl')];
          if (!KT.fetchFileBlob) return;
          var base = KT.API_BASE || 'https://api.kiddietrac.com/api/v1';
          KT.fetchFileBlob(base + BASE + '/committee/meetings/' + m.id + '/minutes').then(function (blob) {
            var a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = 'parent-committee-minutes-' + m.held_on;
            document.body.appendChild(a); a.click(); a.remove(); setTimeout(function () { URL.revokeObjectURL(a.href); }, 60000);
          }).catch(function (e) { toast('⚠️', 'Download failed', e && e.message, '#DC2626'); });
        };
      });
      body.querySelectorAll('[data-nsr-del]').forEach(function (b) {
        b.onclick = function () {
          var m = d.meetings[+b.getAttribute('data-nsr-del')];
          var w = document.createElement('div');
          w.innerHTML = '<p style="font-size:13px;margin:0;"><span>Remove the meeting of</span> ' + day(m.held_on) + '?</p>';
          modal('Remove meeting', w, function () { return Api.delete(BASE + '/committee/meetings/' + m.id).then(function () { paintCommittee(body); }).catch(fail); });
        };
      });
    }).catch(function (e) { loadErr(body, e); });
  }
  function openMember(body, m) {
    var w = document.createElement('div');
    w.innerHTML = '<label style="display:block;margin:0 0 10px;"><span style="' + LBL + '">Name</span><input type="text" maxlength="120" data-f-name value="' + esc(m ? m.name : '') + '" style="' + INPUT + 'width:100%;"></label>'
      + '<label style="display:block;margin:0 0 10px;"><span style="' + LBL + '">Member as</span><select data-f-kind style="' + INPUT + 'width:100%;">' + Object.keys(KIND).map(function (k) { return '<option value="' + k + '"' + (m && m.kind === k ? ' selected' : '') + '>' + KIND[k] + '</option>'; }).join('') + '</select></label>'
      + '<label style="display:block;margin:0 0 10px;"><span style="' + LBL + '">Position (chair, secretary…)</span><input type="text" maxlength="80" data-f-pos value="' + esc(m ? m.position || '' : '') + '" style="' + INPUT + 'width:100%;"></label>'
      + '<label style="display:block;"><span style="' + LBL + '">Joined</span><input type="date" data-f-join value="' + esc(m ? m.joined_on || '' : '') + '" style="' + INPUT + '"></label>';
    modal(m ? 'Edit member' : 'Add member', w, function () {
      var payload = { centre_id: S.loc, name: w.querySelector('[data-f-name]').value.trim(), kind: w.querySelector('[data-f-kind]').value,
        position: w.querySelector('[data-f-pos]').value.trim() || null, joined_on: w.querySelector('[data-f-join]').value || null };
      var call = m ? Api.put(BASE + '/committee/members/' + m.id, payload) : Api.post(BASE + '/committee/members', payload);
      return call.then(function () { toast('✅', 'Saved', '', '#16A34A'); paintCommittee(body); }).catch(fail);
    });
  }
  function openMeeting(body, events) {
    var w = document.createElement('div');
    w.innerHTML = '<label style="display:block;margin:0 0 10px;"><span style="' + LBL + '">Held on</span><input type="date" data-f-on value="' + esc(S.boot.today) + '" style="' + INPUT + '"></label>'
      + '<label style="display:block;margin:0 0 10px;"><span style="' + LBL + '">RSVP event (optional)</span><select data-f-ev style="' + INPUT + 'width:100%;"><option value="">None</option>'
      + (events || []).map(function (e) { return '<option value="' + e.id + '">' + esc(e.title) + (e.on ? ' · ' + day(e.on) : '') + '</option>'; }).join('') + '</select></label>'
      + '<label style="display:block;"><span style="' + LBL + '">Notes (optional)</span><textarea data-f-notes rows="3" maxlength="2000" style="' + INPUT + 'width:100%;height:auto;"></textarea></label>';
    modal('Record a meeting', w, function () {
      return Api.post(BASE + '/committee/meetings', { centre_id: S.loc, held_on: w.querySelector('[data-f-on]').value, rsvp_event_id: +w.querySelector('[data-f-ev]').value || null,
        notes: w.querySelector('[data-f-notes]').value.trim() || null }).then(function () { toast('✅', 'Saved', '', '#16A34A'); paintCommittee(body); }).catch(fail);
    });
  }
  function openMinutes(body, m) {
    var w = document.createElement('div');
    w.innerHTML = '<p style="font-size:13px;color:#334155;margin:0 0 10px;"><span>Minutes of the meeting of</span> ' + day(m.held_on) + ' <span>(PDF, Word, text or a photo; up to 10 MB). Kept on file.</span></p>'
      + '<input type="file" data-f-file accept=".pdf,.doc,.docx,.txt,.jpg,.jpeg,.png,.heic">';
    modal('Minutes', w, function () {
      var f = w.querySelector('[data-f-file]').files[0];
      if (!f) { toast('⚠️', 'Choose a file', '', '#DC2626'); return false; }
      var fd = new FormData(); fd.append('file', f);
      var up = Api.postForm(BASE + "/committee/meetings/" + m.id + "/minutes", fd);
      return up.then(function () { toast('✅', 'Minutes filed', '', '#16A34A'); paintCommittee(body); }).catch(fail);
    });
  }

  // ── Postings ──────────────────────────────────────────────────────
  function paintPostings(body) {
    loading(body);
    Api.get(BASE + '/postings?centre_id=' + encodeURIComponent(S.loc)).then(function (d) {
      var label = { ok: 'Posted', missing: 'Not recorded', stale: 'Newer one to post', na: 'Not applicable' };
      body.innerHTML = '<div style="' + INFO + '"><span>Section G 4.2: these must be posted in a visible place at each facility and family home. Record the date each was last put up; the parent handbook must say they are posted.</span></div>'
        + table(['What', 'Status', 'Posted on', 'Note', ''], d.items.map(function (it, i) {
          return '<tr><td style="' + TD + '">' + esc(it.label) + ' <span style="color:#94A3B8;font-size:11.5px;">' + esc(it.ref || '') + '</span>' + (it.hint ? '<div style="font-size:11.5px;color:#64748B;margin-top:2px;">' + esc(it.hint) + '</div>' : '') + '</td>'
            + '<td style="' + TD + '">' + pill(it.state, label[it.state] || it.state) + '</td><td style="' + TD + '">' + day(it.posted_on) + '</td><td style="' + TD + '">' + esc(it.note || '') + '</td>'
            + '<td style="' + TD + '" class="kt-row-actions"><button type="button" data-nsp="' + i + '" style="' + BTN + '">Edit</button></td></tr>';
        }));
      body.querySelectorAll('[data-nsp]').forEach(function (b) {
        b.onclick = function () {
          var it = d.items[+b.getAttribute('data-nsp')];
          var w = document.createElement('div');
          w.innerHTML = '<div style="font-size:13px;margin:0 0 10px;"><b>' + esc(it.label) + '</b></div>'
            + '<label style="display:block;margin:0 0 10px;"><span style="' + LBL + '">Posted on</span><input type="date" data-f-on value="' + esc(it.posted_on || S.boot.today) + '" style="' + INPUT + '"></label>'
            + '<label style="display:block;"><span style="' + LBL + '">Note (where it is posted)</span><input type="text" maxlength="300" data-f-note value="' + esc(it.note || '') + '" style="' + INPUT + 'width:100%;"></label>';
          modal('Posting', w, function () {
            return Api.post(BASE + '/postings', { centre_id: S.loc, item: it.key, posted_on: w.querySelector('[data-f-on]').value || null, note: w.querySelector('[data-f-note]').value.trim() || null })
              .then(function () { toast('✅', 'Saved', '', '#16A34A'); paintPostings(body); }).catch(fail);
          });
        };
      });
    }).catch(function (e) { loadErr(body, e); });
  }

  // ── Child files ───────────────────────────────────────────────────
  function paintFiles(body) {
    loading(body);
    Api.get(BASE + '/child-files?centre_id=' + encodeURIComponent(S.loc)).then(function (d) {
      var dev = { ok: 'Up to date', due_soon: 'Due soon', overdue: 'Overdue', missing: 'No start date' };
      body.innerHTML = '<div style="' + INFO + '"><span>Each child\'s file must be complete before the first day. Items marked "from the record" are read from the child\'s profile; tick the rest when they are on file. The development report is shared with parents every</span> ' + d.dev_report_months + ' <span>months.</span></div>'
        + table(['Child', 'File', 'Missing', 'Development report', ''], d.children.map(function (k, i) {
          return '<tr><td style="' + TD + '">' + esc(k.name) + '</td><td style="' + TD + '">' + (k.missing ? pill('missing', k.missing + ' missing') : pill('ok', 'Complete')) + '</td>'
            + '<td style="' + TD + 'font-size:12px;color:#64748B;">' + k.items.filter(function (x) { return !x.ok; }).map(function (x) { return esc((d.items.filter(function (y) { return y.key === x.key; })[0] || {}).label || x.key); }).join('<br>') + '</td>'
            + '<td style="' + TD + '">' + pill(k.dev_report.state, dev[k.dev_report.state] || '') + '<div style="font-size:12px;color:#64748B;margin-top:3px;"><span>Last</span>: ' + day(k.dev_report.last) + ' · <span>Next due</span>: ' + day(k.dev_report.due) + '</div></td>'
            + '<td style="' + TD + '" class="kt-row-actions"><button type="button" data-nsc="' + i + '" style="' + BTN + '">Edit</button></td></tr>';
        }));
      body.querySelectorAll('[data-nsc]').forEach(function (b) { b.onclick = function () { openFile(body, d, d.children[+b.getAttribute('data-nsc')]); }; });
    }).catch(function (e) { loadErr(body, e); });
  }
  function openFile(body, d, k) {
    var w = document.createElement('div');
    var labels = {}; d.items.forEach(function (y) { labels[y.key] = y; });
    w.innerHTML = '<div style="font-size:13px;margin:0 0 10px;"><b>' + esc(k.name) + '</b></div>'
      + k.items.map(function (x) {
        var y = labels[x.key] || {};
        return '<label style="display:flex;gap:8px;align-items:center;margin:0 0 7px;font-size:13px;"><input type="checkbox" data-f-item="' + x.key + '"' + (x.done_on || x.auto ? ' checked' : '') + (x.auto && !x.done_on ? ' disabled' : '') + '> <span>' + esc(y.label || x.key) + '</span>'
          + (x.auto && !x.done_on ? ' <span style="font-size:11.5px;color:#64748B;">· <span>from the record</span></span>' : '') + '</label>';
      }).join('')
      + '<label style="display:block;margin:10px 0 0;"><span style="' + LBL + '">Development report shared with parents on (if not through report cards)</span><input type="date" data-f-dev value="" style="' + INPUT + '"></label>';
    modal('Child file', w, function () {
      var calls = [];
      k.items.forEach(function (x) {
        var cb = w.querySelector('[data-f-item="' + x.key + '"]');
        if (!cb || cb.disabled) return;
        var on = cb.checked, was = !!x.done_on;
        if (on !== was) calls.push(Api.post(BASE + '/child-files', { child_id: k.child_id, item: x.key, done_on: on ? S.boot.today : null }));
      });
      var dv = w.querySelector('[data-f-dev]').value;
      if (dv) calls.push(Api.post(BASE + '/child-files', { child_id: k.child_id, item: 'dev_report', done_on: dv }));
      return Promise.all(calls).then(function () { toast('✅', 'Saved', '', '#16A34A'); paintFiles(body); }).catch(fail);
    });
  }

  // ── Daily records (infants and toddlers) ──────────────────────────
  function paintDaily(body) {
    if (!S.date) S.date = S.boot.today;
    body.innerHTML = '<div style="' + INFO + '"><span>' + esc(S.boot.daily_rule || '') + '</span></div>'
      + '<label style="display:block;margin:0 0 12px;"><span style="' + LBL + '">Day</span><input type="date" data-nsd-date value="' + esc(S.date) + '" max="' + esc(S.boot.today) + '" style="' + INPUT + '"></label><div data-nsd-body></div>';
    body.querySelector('[data-nsd-date]').onchange = function () { S.date = this.value || S.boot.today; paintDailyBody(body.querySelector('[data-nsd-body]')); };
    paintDailyBody(body.querySelector('[data-nsd-body]'));
  }
  function paintDailyBody(el) {
    loading(el);
    Api.get(BASE + '/daily?centre_id=' + encodeURIComponent(S.loc) + '&date=' + encodeURIComponent(S.date)).then(function (d) {
      el.innerHTML = table(['Child', 'Entries on the record', 'Parents\' comments and answers', ''], d.children.map(function (k, i) {
        return '<tr><td style="' + TD + '">' + esc(k.name) + '</td><td style="' + TD + '">' + k.entries + '</td><td style="' + TD + '">'
          + (k.comments.length ? k.comments.map(function (c) { return '<div style="margin:0 0 4px;"><b>' + esc(c.kind === 'parent' ? (c.by || 'Parent') : (c.by || 'Staff') + ' · staff') + ':</b> ' + esc(c.body) + '</div>'; }).join('') : '<span style="color:#94A3B8;">—</span>')
          + '</td><td style="' + TD + '" class="kt-row-actions"><button type="button" data-nsd-reply="' + i + '" style="' + BTN + '">Answer</button></td></tr>';
      })) + '<div style="font-size:12px;color:#64748B;"><span>Kept at least 6 months (from</span> ' + day(d.kept_from) + ').</div>';
      el.querySelectorAll('[data-nsd-reply]').forEach(function (b) {
        b.onclick = function () {
          var k = d.children[+b.getAttribute('data-nsd-reply')];
          var w = document.createElement('div');
          w.innerHTML = '<div style="font-size:13px;margin:0 0 8px;"><b>' + esc(k.name) + '</b> · ' + day(d.date) + '</div><textarea data-f-body rows="3" maxlength="1000" style="' + INPUT + 'width:100%;height:auto;"></textarea>';
          modal('Answer the parent', w, function () {
            var t = w.querySelector('[data-f-body]').value.trim();
            if (!t) return false;
            return Api.post(BASE + '/daily/reply', { child_id: k.child_id, date: d.date, body: t }).then(function () { toast('✅', 'Saved', '', '#16A34A'); paintDailyBody(el); }).catch(fail);
          });
        };
      });
    }).catch(function (e) { loadErr(el, e); });
  }

  // ── Family home grants ────────────────────────────────────────────
  function paintGrants(body) {
    if (!S.month) S.month = S.boot.month;
    body.innerHTML = '<label style="display:block;margin:0 0 12px;"><span style="' + LBL + '">Month</span><input type="month" data-nsg-m value="' + esc(S.month) + '" style="' + INPUT + '"></label><div data-nsg-body></div>';
    body.querySelector('[data-nsg-m]').onchange = function () { if (/^\d{4}-\d{2}$/.test(this.value)) { S.month = this.value; paintGrantsBody(body.querySelector('[data-nsg-body]')); } };
    paintGrantsBody(body.querySelector('[data-nsg-body]'));
  }
  function paintGrantsBody(el) {
    loading(el);
    Api.get(BASE + '/grants?month=' + encodeURIComponent(S.month)).then(function (g) {
      el.innerHTML = (g.rate == null ? '<div style="' + NOTE + '"><b>To be confirmed:</b> ' + esc(g.rate_note || '') + '</div>' : '')
        + '<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:0 0 12px;font-size:13px;"><span>Infant Toddler Grant: <b>' + (g.rate == null ? '—' : money(g.rate)) + '</b> <span>a day per enrolled child 0–35 months</span></span>'
        + (g.rate_editable ? '<button type="button" data-nsg-rate style="' + BTN + '">Set rate</button>' : '') + '</div>'
        + table(['Family home', 'Infant Toddler Grant', 'Classification', 'Classification grant', 'Retirement / benefits', ''], g.homes.map(function (h, i) {
          return '<tr><td style="' + TD + '">' + esc(h.name) + '</td><td style="' + TD + '">' + h.itg_days + ' <span>child days</span> · <b>' + money(h.itg) + '</b>'
            + (h.children.length ? '<div style="font-size:11.5px;color:#64748B;margin-top:2px;">' + h.children.map(function (c) { return esc(c.name) + ' ' + c.days + (c.turns_3 ? ' (<span>turns 3</span> ' + day(c.turns_3) + ')' : ''); }).join(', ') + '</div>' : '') + '</td>'
            + '<td style="' + TD + '">' + esc(h.classification || 'Not classified') + '</td><td style="' + TD + '">' + money(h.classification_grant) + '</td>'
            + '<td style="' + TD + '">' + (h.retirement ? '<span>Retirement</span>' : '') + (h.retirement && h.benefits ? ' · ' : '') + (h.benefits ? '<span>Benefits</span>' : '') + (!h.retirement && !h.benefits ? '—' : '') + (h.since ? '<div style="font-size:11.5px;color:#64748B;"><span>Since</span> ' + day(h.since) + '</div>' : '') + '</td>'
            + '<td style="' + TD + '" class="kt-row-actions"><button type="button" data-nsg="' + i + '" style="' + BTN + '">Edit</button></td></tr>';
        }))
        + '<div style="font-size:12.5px;margin:0 0 6px;"><b>Total estimate:</b> ' + money(g.total) + '</div>'
        + '<div style="font-size:12px;color:#64748B;">' + (g.notes || []).map(esc).join('<br>') + '<br><span>Estimates for your records - the Department\'s figures are final.</span></div>';
      var rb = el.querySelector('[data-nsg-rate]');
      if (rb) rb.onclick = function () {
        var w = document.createElement('div');
        w.innerHTML = '<label style="display:block;"><span style="' + LBL + '">Daily rate per enrolled child 0–35 months</span><input type="number" min="0" step="0.01" data-f-rate value="' + esc(g.rate == null ? '' : g.rate) + '" style="' + INPUT + 'width:140px;"></label>';
        modal('Infant Toddler Grant rate', w, function () {
          var v = w.querySelector('[data-f-rate]').value;
          return Api.post(BASE + '/grants/rate', { itg_rate: v === '' ? null : +v }).then(function () { paintGrantsBody(el); }).catch(fail);
        });
      };
      el.querySelectorAll('[data-nsg]').forEach(function (b) {
        b.onclick = function () {
          var h = g.homes[+b.getAttribute('data-nsg')];
          var w = document.createElement('div');
          w.innerHTML = '<div style="font-size:13px;margin:0 0 10px;"><b>' + esc(h.name) + '</b></div>'
            + '<label style="display:block;margin:0 0 10px;"><span style="' + LBL + '">Classification grant a month (from your agreement)</span><input type="number" min="0" step="0.01" data-f-cls value="' + esc(h.classification_grant == null ? '' : h.classification_grant) + '" style="' + INPUT + 'width:140px;"></label>'
            + '<label style="display:flex;gap:8px;align-items:center;margin:0 0 6px;font-size:13px;"><input type="checkbox" data-f-ret' + (h.retirement ? ' checked' : '') + '> <span>Enrolled in the retirement plan</span></label>'
            + '<label style="display:flex;gap:8px;align-items:center;margin:0 0 10px;font-size:13px;"><input type="checkbox" data-f-ben' + (h.benefits ? ' checked' : '') + '> <span>Enrolled in benefits</span></label>'
            + '<label style="display:block;margin:0 0 10px;"><span style="' + LBL + '">Since</span><input type="date" data-f-since value="' + esc(h.since || '') + '" style="' + INPUT + '"></label>'
            + '<label style="display:block;"><span style="' + LBL + '">Notes</span><input type="text" maxlength="500" data-f-notes value="' + esc(h.notes || '') + '" style="' + INPUT + 'width:100%;"></label>';
          modal('Family home grants', w, function () {
            var cls = w.querySelector('[data-f-cls]').value;
            return Api.post(BASE + '/grants/home', { centre_id: h.centre_id, classification_grant: cls === '' ? null : +cls, retirement: w.querySelector('[data-f-ret]').checked,
              benefits: w.querySelector('[data-f-ben]').checked, since: w.querySelector('[data-f-since]').value || null, notes: w.querySelector('[data-f-notes]').value.trim() || null })
              .then(function () { toast('✅', 'Saved', '', '#16A34A'); paintGrantsBody(el); }).catch(fail);
          });
        };
      });
    }).catch(function (e) { loadErr(el, e); });
  }

  // ── Shell ─────────────────────────────────────────────────────────
  var PAINT = { committee: paintCommittee, postings: paintPostings, files: paintFiles, daily: paintDaily, grants: paintGrants };
  function paintTab(main) {
    main.querySelectorAll('[data-nsr-tab]').forEach(function (b) { var on = b.getAttribute('data-nsr-tab') === S.tab; b.style.background = on ? '#0F2540' : '#fff'; b.style.color = on ? '#fff' : '#1E293B'; });
    main.querySelector('[data-nsr-locwrap]').style.display = S.tab === 'grants' ? 'none' : '';
    var body = main.querySelector('[data-nsr-body]');
    if (S.tab !== 'grants' && !loc()) { body.innerHTML = '<div style="' + NOTE + '">No locations to show.</div>'; return; }
    PAINT[S.tab](body);
  }

  async function render(main) {
    var h = (location.hash.split('?')[1] || '');
    h.split('&').forEach(function (kv) { var p = kv.split('='); if (p[0] === 'tab' && p[1]) S.tab = p[1]; if (p[0] === 'centre_id' && p[1]) S.loc = p[1]; });
    var head = '<div class="kt-page-hero"><h2>📋 Nova Scotia records</h2><p>The parent committee, what must be posted at each location, children\'s files, infant and toddler daily records and family home grants.</p></div>';
    main.innerHTML = '<div class="kt-section" data-nsr-root>' + head + '<p style="color:#64748B;font-size:13px;">Loading…</p></div>';
    var data;
    try { data = await Api.get(BASE); }
    catch (e) { main.innerHTML = '<div class="kt-section" data-nsr-root>' + head + '<div style="' + NOTE + '">' + esc((e && e.message) || 'Only agency admins and directors can open this screen.') + '</div></div>'; return; }
    if (!data.enabled) { main.innerHTML = '<div class="kt-section" data-nsr-root>' + head + '<div style="' + NOTE + '">' + esc(data.message) + '</div></div>'; return; }
    S.boot = data;
    if (S.loc && !data.locations.some(function (c) { return String(c.id) === String(S.loc); })) S.loc = null;
    if (!S.loc && data.locations.length) S.loc = String(data.locations[0].id);
    var tabs = [['committee', 'Parent committee'], ['postings', 'Postings'], ['files', 'Child files'], ['daily', 'Daily records']];
    if (data.has_homes) tabs.push(['grants', 'Home grants']);
    if (!tabs.some(function (t) { return t[0] === S.tab; })) S.tab = 'committee';
    main.innerHTML = '<div class="kt-section" data-nsr-root>' + head
      + '<div style="display:flex;gap:8px;flex-wrap:wrap;margin:0 0 12px;">' + tabs.map(function (t) { return '<button type="button" data-nsr-tab="' + t[0] + '" style="' + BTN + '">' + esc(t[1]) + '</button>'; }).join('') + '</div>'
      + '<label data-nsr-locwrap style="display:block;margin:0 0 14px;"><span style="' + LBL + '">Location</span><select data-nsr-loc style="' + INPUT + 'min-width:220px;">'
      +   data.locations.map(function (c) { return '<option value="' + c.id + '"' + (String(c.id) === String(S.loc) ? ' selected' : '') + '>' + esc(c.name) + '</option>'; }).join('')
      + '</select></label><div data-nsr-body></div></div>';
    main.querySelectorAll('[data-nsr-tab]').forEach(function (b) { b.onclick = function () { S.tab = b.getAttribute('data-nsr-tab'); paintTab(main); }; });
    main.querySelector('[data-nsr-loc]').onchange = function () { S.loc = this.value || null; paintTab(main); };
    paintTab(main);
  }

  ['agency_admin', 'centre_director', 'platform_admin'].forEach(function (r) { Shell.registerScreen(r + ':ns-records', render); });
})(window);
