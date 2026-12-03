/* Tele Manager SV2 — giao diện quản lý nhóm gọn nhẹ */
(() => {
  'use strict';
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => [...r.querySelectorAll(s)];
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const ST = { csrf: '', user: null, site: 'Tele Manager', timers: [], groups: null };
  const app = $('#app');

  // ---------- Tiện ích ----------
  async function api(r, body, query) {
    const qs = new URLSearchParams({ r, ...(query || {}) });
    const opt = { headers: { 'X-CSRF-Token': ST.csrf }, credentials: 'same-origin' };
    if (body !== undefined) { opt.method = 'POST'; opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(body); }
    const res = await fetch('api.php?' + qs, opt);
    let d;
    try { d = await res.json(); } catch (e) { throw new Error('Máy chủ trả về dữ liệu lỗi (' + res.status + ')'); }
    if (res.status === 401 && r !== 'login') { ST.user = null; go('/login'); }
    if (!d.ok) throw new Error(d.error || 'Có lỗi xảy ra');
    return d;
  }
  function toast(msg, err) {
    const t = document.createElement('div');
    t.className = 'toast' + (err ? ' err' : '');
    t.textContent = msg;
    $('#toasts').append(t);
    setTimeout(() => t.remove(), err ? 4500 : 2500);
  }
  const fail = (e) => toast(e.message || String(e), true);
  async function busy(btn, fn) {
    if (btn) btn.disabled = true;
    try { return await fn(); } catch (e) { fail(e); } finally { if (btn) btn.disabled = false; }
  }
  const plain = (h) => { const t = document.createElement('textarea'); t.innerHTML = String(h || '').replace(/<br\s*\/?>/gi, '\n').replace(/<[^>]+>/g, ''); return t.value; };
  const go = (p) => { location.hash = '#' + p; };
  const num = (n) => Number(n || 0).toLocaleString('vi-VN');
  const pad = (n) => String(n).padStart(2, '0');
  function dt(ts, withDate = true) {
    if (!ts) return '—';
    const d = new Date(ts * 1000), now = new Date();
    const hm = pad(d.getHours()) + ':' + pad(d.getMinutes());
    if (!withDate || d.toDateString() === now.toDateString()) return hm;
    return hm + ' ' + pad(d.getDate()) + '/' + pad(d.getMonth() + 1) + (d.getFullYear() !== now.getFullYear() ? '/' + d.getFullYear() : '');
  }
  function ago(ts) {
    if (!ts) return 'chưa có';
    const s = Math.floor(Date.now() / 1000) - ts;
    if (s < 60) return 'vừa xong';
    if (s < 3600) return Math.floor(s / 60) + ' phút trước';
    if (s < 86400) return Math.floor(s / 3600) + ' giờ trước';
    return Math.floor(s / 86400) + ' ngày trước';
  }
  const COLORS = ['#3b6cf6', '#16a34a', '#d97706', '#db2777', '#7c3aed', '#0891b2', '#dc2626', '#4f46e5'];
  const av = (name, id) => `<div class="av" style="background:${COLORS[Math.abs(Number(String(id).slice(-6)) || 0) % COLORS.length]}">${esc((name || '?').trim().charAt(0).toUpperCase())}</div>`;
  const dur = (m) => (!m ? 'vĩnh viễn' : m % 1440 === 0 ? m / 1440 + ' ngày' : m % 60 === 0 ? m / 60 + ' giờ' : m + ' phút');

  function sheet(html, mount) {
    const ov = document.createElement('div');
    ov.className = 'ov';
    ov.innerHTML = `<div class="sheet">${html}</div>`;
    const close = () => { ov.remove(); document.removeEventListener('keydown', onKey); };
    const onKey = (e) => { if (e.key === 'Escape') close(); };
    ov.addEventListener('click', (e) => { if (e.target === ov || e.target.closest('[data-close]')) close(); });
    document.addEventListener('keydown', onKey);
    document.body.append(ov);
    if (mount) mount($('.sheet', ov), close);
    return close;
  }
  function ask(text, okLabel = 'Đồng ý', danger) {
    return new Promise((res) => {
      const close = sheet(`<h2>${esc(text)}</h2><div class="row"><button class="btn grow" data-close>Huỷ</button><button class="btn grow ${danger ? 'bad' : 'pri'}" data-ok>${esc(okLabel)}</button></div>`, (el, c) => {
        $('[data-ok]', el).onclick = () => { c(); res(true); };
      });
      void close;
    });
  }

  // ---------- Ô nhập form ----------
  const sw = (k, label, on, hint = '') => `<label class="sw"><div class="grow"><b>${label}</b>${hint ? `<div class="hint">${hint}</div>` : ''}</div><input type="checkbox" data-k="${k}" ${on ? 'checked' : ''}><i></i></label>`;
  const fld = (label, inner, hint = '') => `<label class="f"><span>${label}</span>${inner}${hint ? `<div class="hint">${hint}</div>` : ''}</label>`;
  const inNum = (k, label, v, hint = '', min = 0) => fld(label, `<input class="in" type="number" min="${min}" data-k="${k}" value="${esc(v ?? 0)}">`, hint);
  const inTxt = (k, label, v, hint = '') => fld(label, `<input class="in" data-k="${k}" value="${esc(v ?? '')}">`, hint);
  const inArea = (k, label, v, hint = '', rows = 3) => fld(label, `<textarea class="in" rows="${rows}" data-k="${k}">${esc(Array.isArray(v) ? v.join('\n') : v ?? '')}</textarea>`, hint);
  const inSel = (k, label, v, opts, hint = '') => fld(label, `<select class="in" data-k="${k}">${opts.map(([a, b]) => `<option value="${a}" ${String(a) === String(v) ? 'selected' : ''}>${b}</option>`).join('')}</select>`, hint);
  const sub = (k, html, on) => `<div class="sub" data-show="${k}" ${on ? '' : 'hidden'}>${html}</div>`;
  const sec = (ico, title, status, body, open) => `<details class="sec card" ${open ? 'open' : ''}><summary><div class="ico">${ico}</div><div class="grow"><b>${title}</b><div class="xs muted">${status}</div></div></summary><div class="body">${body}</div></details>`;
  function bindShow(root) {
    const upd = () => $$('[data-show]', root).forEach((el) => { const c = $(`[data-k="${el.dataset.show}"]`, root); el.hidden = c ? !c.checked : false; });
    root.addEventListener('change', upd);
    upd();
  }
  function collect(root) {
    const out = {};
    $$('[data-k]', root).forEach((el) => {
      const path = el.dataset.k.split('.');
      let v = el.type === 'checkbox' ? el.checked : el.type === 'number' ? Number(el.value || 0) : el.value;
      let o = out;
      path.slice(0, -1).forEach((p) => { o = o[p] ||= {}; });
      o[path[path.length - 1]] = v;
    });
    return out;
  }

  // ---------- Khung trang ----------
  const NAV = [['/', '🏠', 'Tổng quan'], ['/groups', '👥', 'Nhóm'], ['/rules', '💬', 'Lệnh'], ['/posts', '📣', 'Đăng tin'], ['/more', '☰', 'Thêm']];
  const MORE = ['/more', '/bots', '/logs', '/dm', '/requests', '/system'];
  function shell(path, title, body, back) {
    const cur = path.startsWith('/g/') ? '/groups' : MORE.includes(path) ? '/more' : path;
    return `<div class="shell"><div class="top">${back ? `<a class="back" href="#${back}">‹</a>` : ''}<h1>${esc(title)}</h1></div>
      <main class="main">${body}</main>
      <nav class="nav">${NAV.map(([p, i, t]) => `<a href="#${p}" class="${p === cur ? 'on' : ''}"><span class="i">${i}</span>${t}</a>`).join('')}</nav></div>`;
  }

  const ROUTES = [];
  const route = (re, fn) => ROUTES.push([re, fn]);
  async function render() {
    ST.timers.forEach(clearInterval);
    ST.timers = [];
    $$('.ov').forEach((o) => o.remove());
    const path = location.hash.replace(/^#/, '') || '/';
    if (!ST.user && !['/login', '/install'].includes(path)) return go('/login');
    for (const [re, fn] of ROUTES) {
      const m = path.match(re);
      if (!m) continue;
      try {
        const p = await fn(...m.slice(1));
        if (!p) return;
        app.innerHTML = p.raw ? p.raw : shell(path, p.title, p.body, p.back);
        document.title = p.title + ' · SV2';
        if (p.mount) p.mount(app);
      } catch (e) {
        app.innerHTML = shell(path, 'Lỗi', `<div class="card pad">${esc(e.message)}</div>`, '/');
      }
      window.scrollTo(0, 0);
      return;
    }
    go('/');
  }
  window.addEventListener('hashchange', render);

  // ---------- Đăng nhập / cài đặt ----------
  route(/^\/login$/, async () => {
    const s = await api('status');
    if (!s.installed) return go('/install');
    if (s.user) { ST.user = s.user; return go('/'); }
    return { title: 'Đăng nhập', raw: `<div class="login"><form class="card stack" id="f">
      <div><h1>${esc(s.site_name)}</h1><div class="muted small">Bản gọn SV2 · đăng nhập bằng tài khoản quản trị</div></div>
      ${fld('Tên đăng nhập', '<input class="in" name="username" autocomplete="username" required>')}
      ${fld('Mật khẩu', '<input class="in" name="password" type="password" autocomplete="current-password" required>')}
      <button class="btn pri block">Đăng nhập</button><a class="small muted" href="../">← Mở bản chính</a></form></div>`,
      mount: (r) => { $('#f', r).onsubmit = (e) => { e.preventDefault(); const f = e.target; busy(f.querySelector('button'), async () => { const d = await api('login', { username: f.username.value, password: f.password.value }); ST.user = d.user; ST.csrf = d.csrf; go('/'); }); }; } };
  });
  route(/^\/install$/, async () => {
    const s = await api('status');
    if (s.installed) return go('/login');
    return { title: 'Cài đặt', raw: `<div class="login"><form class="card stack" id="f"><div><h1>Cài đặt SV2</h1><div class="muted small">Chưa có bản chính: tạo database và tài khoản quản trị.</div></div>
      ${fld('Database', '<select class="in" name="driver"><option value="sqlite">SQLite (đơn giản)</option><option value="mysql">MySQL</option></select>')}
      <div id="my" hidden class="stack">${['db_host', 'db_name', 'db_user'].map((k) => fld(k, `<input class="in" name="${k}">`)).join('')}${fld('db_pass', '<input class="in" name="db_pass" type="password">')}</div>
      ${fld('Tên đăng nhập', '<input class="in" name="username" required>')}${fld('Mật khẩu', '<input class="in" name="password" type="password" required>')}
      <button class="btn pri block">Cài đặt</button></form></div>`,
      mount: (r) => {
        const f = $('#f', r);
        f.driver.onchange = () => { $('#my', r).hidden = f.driver.value !== 'mysql'; };
        f.onsubmit = (e) => { e.preventDefault(); busy(f.querySelector('button'), async () => { await api('install', Object.fromEntries(new FormData(f))); toast('Đã cài đặt'); go('/login'); }); };
      } };
  });

  // ---------- Tổng quan ----------
  route(/^\/$/, async () => {
    const d = await api('dashboard');
    const max = Math.max(1, ...d.week.map((w) => w.messages));
    return { title: 'Tổng quan', body: `
      ${d.warnings.length ? `<div class="stack" style="margin-bottom:12px">${d.warnings.map(([t, l]) => `<a class="note" href="#${l}">⚠️ ${esc(t)}</a>`).join('')}</div>` : ''}
      <div class="grid g2 g4">
        <div class="card stat"><b>${num(d.groups.length)}</b><span>Nhóm đang quản lý</span></div>
        <div class="card stat"><b>${num(d.members)}</b><span>Thành viên</span></div>
        <div class="card stat"><b>${num(d.today.messages)}</b><span>Tin nhắn hôm nay</span></div>
        <div class="card stat"><b>${num(d.today.actions)}</b><span>Lượt xử lý hôm nay</span></div>
      </div>
      ${d.pending ? `<a class="note info" style="display:block;margin-top:12px" href="#/requests">🙋 ${d.pending} yêu cầu tham gia đang chờ duyệt</a>` : ''}
      <div class="sec-t"><h2>Tin nhắn 7 ngày</h2><span class="xs muted">+${num(d.week.reduce((a, w) => a + w.joins, 0))} vào · −${num(d.week.reduce((a, w) => a + w.leaves, 0))} rời</span></div>
      <div class="card pad"><div class="bars">${d.week.map((w) => `<div title="${w.messages} tin"><small>${w.messages ? num(w.messages) : ''}</small><i style="height:${(w.messages / max) * 70}%"></i><small>${w.day.slice(8)}/${w.day.slice(5, 7)}</small></div>`).join('')}</div></div>
      <div class="sec-t"><h2>Nhóm</h2><a href="#/groups" class="small">Xem tất cả</a></div>
      <div class="card list">${d.groups.map((g) => `<a class="item" href="#/g/${g.id}">${av(g.title, g.id)}<div class="grow"><div class="t">${esc(g.title)}</div><div class="xs muted">${num(g.members)} thành viên</div></div>${g.admin ? '' : '<span class="tag warn">Bot chưa là admin</span>'}</a>`).join('') || '<div class="empty">Chưa có nhóm. Thêm bot vào nhóm để bắt đầu.</div>'}</div>
      <div class="sec-t"><h2>Hoạt động gần đây</h2><a href="#/logs" class="small">Nhật ký</a></div>
      <div class="card list">${logList(d.logs, true)}</div>`, mount: bindLogs };
  });

  // ---------- Nhật ký ----------
  const ACT = {
    warn: ['⚠️', 'Cảnh cáo'], unwarn: ['↩️', 'Gỡ cảnh cáo'], resetwarn: ['🧹', 'Xoá cảnh cáo'], mute: ['🔇', 'Cấm chat'], unmute: ['🔊', 'Bỏ cấm chat'],
    kick: ['👢', 'Đuổi'], ban: ['⛔', 'Cấm'], unban: ['✅', 'Gỡ cấm'], points: ['⭐', 'Điểm'], setpoints: ['⭐', 'Đặt điểm'], delete: ['🗑', 'Xoá tin'],
    join: ['➕', 'Vào nhóm'], leave: ['➖', 'Rời nhóm'], captcha: ['🤖', 'Captcha'], captcha_ok: ['✅', 'Qua captcha'], captcha_fail: ['❌', 'Trượt captcha'],
    raid_lock: ['🛡', 'Khoá chống raid'], raid_unlock: ['🔓', 'Mở khoá raid'], name_decline: ['🚫', 'Từ chối (tên)'], name_guard: ['🚫', 'Lọc tên'],
    settings: ['⚙️', 'Cài đặt'], send: ['📤', 'Gửi tin'], checkin: ['📅', 'Điểm danh'], call_admin: ['🚨', 'Gọi admin'], bot_added: ['🤖', 'Thêm bot'],
    bot_removed: ['🤖', 'Xoá bot'], username: ['🔖', 'Nhắc username'], pin: ['📌', 'Ghim'], unpin: ['📌', 'Bỏ ghim'],
  };
  function logList(rows, showGroup) {
    if (!rows.length) return '<div class="empty">Chưa có hoạt động</div>';
    return rows.map((l, i) => { const [e, t] = ACT[l.action] || ['•', l.action];
      return `<div class="log" data-log="${i}"><div class="e">${e}</div><div class="grow"><div class="d"><b>${t}</b>${l.target ? ' · ' + esc(l.target) : ''}${l.detail ? ' · <span class="muted">' + esc(l.detail) + '</span>' : ''}</div>
      <div class="xs muted">${dt(l.time)} · ${esc(l.actor || '')}${showGroup && l.group ? ' · ' + esc(l.group) : ''}</div></div></div>`; }).join('');
  }
  function bindLogs(root, rows) {
    root.addEventListener('click', (e) => {
      const el = e.target.closest('[data-log]');
      if (!el) return;
      const list = rows || root._logs || [];
      const l = list[el.dataset.log];
      if (!l) return;
      const [ico, t] = ACT[l.action] || ['•', l.action];
      const ev = l.evidence, m = l.meta || {};
      sheet(`<h2>${ico} ${t}</h2><div class="stack small">
        ${l.target ? `<div>👤 <b>${esc(l.target)}</b> ${l.target_id ? `<code>${l.target_id}</code>` : ''}</div>` : ''}
        ${l.group ? `<div>👥 ${esc(l.group)}</div>` : ''}${l.detail ? `<div>📝 ${esc(l.detail)}</div>` : ''}
        <div>👮 ${esc(l.actor)} · 🕒 ${dt(l.time)}</div>
        ${ev ? `<div class="card pad" style="background:var(--card2)"><div class="xs muted">Nội dung vi phạm${ev.from ? ' · ' + esc(ev.from) : ''}</div><div style="white-space:pre-wrap">${esc((ev.media && ev.kind !== 'text' ? ev.media + ' ' : '') + (ev.text || ''))}</div></div>` : ''}
        ${m.link ? `<a class="btn" href="${esc(m.link)}" target="_blank" rel="noopener">Mở tin trong Telegram</a>` : ''}</div>`);
    });
  }
  // gắn dữ liệu nhật ký cho bindLogs của trang tổng quan
  const _bindLogs = bindLogs;

  route(/^\/logs$/, async () => {
    const groups = await groupList();
    return { title: 'Nhật ký', back: '/more', body: `<div class="stack"><div class="row"><input class="in grow" id="q" placeholder="Tìm tên, ID, nội dung…"><select class="in" id="g" style="width:auto;max-width:40%"><option value="">Mọi nhóm</option>${groups.map((g) => `<option value="${g.id}">${esc(g.title)}</option>`).join('')}</select></div>
      <div class="chips" id="t">${[['', 'Tất cả'], ['mod', 'Xử lý'], ['auto', 'Tự động'], ['member', 'Thành viên'], ['points', 'Điểm']].map(([k, t], i) => `<button class="chip ${i ? '' : 'on'}" data-t="${k}">${t}</button>`).join('')}</div>
      <div class="card list" id="list"><div class="empty">Đang tải…</div></div><button class="btn" id="more" hidden>Xem thêm</button></div>`,
      mount: (r) => logsPage(r, null) };
  });
  function logsPage(r, gid) {
    let type = '', page = 1, rows = [];
    const list = $('#list', r);
    const load = async (reset) => {
      if (reset) { page = 1; rows = []; }
      const d = await api('logs', undefined, { page, type, q: $('#q', r)?.value || '', group_id: gid || $('#g', r)?.value || '' });
      rows = rows.concat(d.logs);
      list._logs = rows;
      list.innerHTML = logList(rows, !gid);
      $('#more', r).hidden = d.logs.length < 50;
    };
    bindLogs(list);
    let tm;
    $('#q', r).oninput = () => { clearTimeout(tm); tm = setTimeout(() => load(true).catch(fail), 300); };
    if ($('#g', r)) $('#g', r).onchange = () => load(true).catch(fail);
    $('#t', r).onclick = (e) => { const c = e.target.closest('[data-t]'); if (!c) return; $$('.chip', $('#t', r)).forEach((x) => x.classList.toggle('on', x === c)); type = c.dataset.t; load(true).catch(fail); };
    $('#more', r).onclick = () => { page++; load().catch(fail); };
    load(true).catch(fail);
  }

  // ---------- Nhóm ----------
  async function groupList(force) {
    if (!ST.groups || force) ST.groups = (await api('groups')).groups;
    return ST.groups;
  }
  route(/^\/groups$/, async () => {
    const gs = await groupList(true);
    const act = gs.filter((g) => g.active), old = gs.filter((g) => !g.active);
    const row = (g) => `<a class="item" href="#/g/${g.id}">${av(g.title, g.id)}<div class="grow"><div class="t">${esc(g.title)}</div><div class="xs muted">${num(g.members)} thành viên · ${num(g.today)} tin hôm nay${g.bot ? ' · @' + esc(g.bot) : ''}</div></div>
      ${!g.active ? '<span class="tag">Đã rời</span>' : g.admin ? '<span class="tag ok">Hoạt động</span>' : '<span class="tag warn">Cần quyền admin</span>'}</a>`;
    return { title: 'Nhóm', body: `<div class="card list">${act.map(row).join('') || '<div class="empty">Chưa có nhóm nào.<br>Thêm bot vào nhóm Telegram và cấp quyền quản trị viên, nhóm sẽ tự hiện ở đây.</div>'}</div>
      ${old.length ? `<div class="sec-t"><h2 class="muted">Nhóm bot đã rời</h2></div><div class="card list">${old.map(row).join('')}</div>` : ''}` };
  });

  const TABS = [['', 'Tổng quan'], ['chat', '💬 Chat'], ['members', 'Thành viên'], ['settings', '⚙️ Cài đặt'], ['logs', 'Nhật ký']];
  route(/^\/g\/(\d+)(?:\/(\w+))?$/, async (id, tab = '') => {
    const d = await api('group', undefined, { id });
    const g = d.group;
    const tabs = `<div class="tabs">${TABS.map(([k, t]) => `<a href="#/g/${id}${k ? '/' + k : ''}" class="${k === tab ? 'on' : ''}">${t}</a>`).join('')}</div>`;
    const pages = { '': groupOverview, chat: groupChat, members: groupMembers, settings: groupSettings, logs: groupLogs };
    const p = (pages[tab] || groupOverview)(d);
    return { title: g.title, back: '/groups', body: tabs + p.body, mount: p.mount };
  });

  function groupOverview(d) {
    const g = d.group, c = d.counts || {}, F = d.features, s = d.settings;
    const feats = [['🤖', 'Captcha', F.captcha.enabled], ['🛡', 'Chống raid', F.antiraid.enabled], ['🚫', 'Lọc tên', F.name_guard.enabled], ['🔖', 'Bắt buộc username', F.require_username.enabled],
      ['🔗', 'Chặn link', s.anti_link], ['🌊', 'Chống spam', s.anti_flood], ['🖼', 'Đóng dấu ảnh', F.watermark.enabled], ['📅', 'Điểm danh', F.checkin.enabled],
      ['⭐', 'Điểm gửi ảnh ≥ ' + s.media_min_points, s.media_min_points > 0]];
    return { body: `
      ${!g.admin ? '<div class="note" style="margin-bottom:12px">⚠️ Bot chưa là quản trị viên của nhóm. Hãy cấp quyền (xoá tin, cấm thành viên, ghim) rồi bấm Đồng bộ.</div>' : ''}
      ${g.raid_until ? `<div class="note" style="margin-bottom:12px">🛡 Đang khoá thành viên mới đến ${dt(g.raid_until)} <button class="btn sm" data-unraid>Mở khoá</button></div>` : ''}
      <div class="grid g2 g4">
        <div class="card stat"><b>${num(g.members)}</b><span>Thành viên</span></div>
        <div class="card stat"><b>${num(c.warned)}</b><span>Đang bị cảnh cáo</span></div>
        <div class="card stat"><b>${num(c.muted)}</b><span>Đang bị cấm chat</span></div>
        <div class="card stat"><b>${num(c.banned)}</b><span>Bị cấm</span></div>
      </div>
      ${d.pending ? `<a class="note info" style="display:block;margin-top:12px" href="#/requests">🙋 ${d.pending} yêu cầu tham gia chờ duyệt</a>` : ''}
      <div class="sec-t"><h2>Tính năng</h2><a class="small" href="#/g/${g.id}/settings">Cài đặt</a></div>
      <div class="card pad"><div class="chips wrap">${feats.map(([i, t, on]) => `<span class="tag ${on ? 'ok' : ''}">${i} ${t}${on ? '' : ' · tắt'}</span>`).join('')}</div></div>
      <div class="sec-t"><h2>Gửi tin vào nhóm</h2></div>
      <form class="card pad stack" id="send"><textarea class="in" name="text" rows="3" placeholder="Nội dung (hỗ trợ <b>đậm</b>, <i>nghiêng</i>, <a href>link</a>)"></textarea>
        <div class="row wrap"><label class="row small"><input type="checkbox" name="pin"> Ghim</label><label class="row small"><input type="checkbox" name="silent"> Gửi im lặng</label><span class="grow"></span><button class="btn pri">Gửi</button></div></form>
      <div class="sec-t"><h2>Công cụ</h2></div>
      <div class="card pad row wrap"><button class="btn" data-sync>🔄 Đồng bộ</button><button class="btn" data-raid>🛡 Khoá thành viên mới</button>
        ${g.username ? `<a class="btn" href="https://t.me/${esc(g.username)}" target="_blank" rel="noopener">Mở nhóm</a>` : ''}<span class="xs muted grow">ID: <code>${g.chat_id}</code></span></div>`,
      mount: (r) => {
        $('#send', r).onsubmit = (e) => { e.preventDefault(); const f = e.target; busy(f.querySelector('button'), async () => { await api('group/send', { id: g.id, text: f.text.value, pin: f.pin.checked, silent: f.silent.checked }); f.text.value = ''; toast('Đã gửi'); }); };
        $('[data-sync]', r).onclick = (e) => busy(e.currentTarget, async () => { await api('group/sync', { id: g.id }); toast('Đã đồng bộ'); render(); });
        $('[data-raid]', r).onclick = () => sheet(`<h2>🛡 Khoá thành viên mới</h2><p class="small muted">Người vào nhóm trong thời gian khoá sẽ bị tạm cấm chat (cần bật Chống raid trong Cài đặt), yêu cầu tham gia sẽ chờ duyệt tay.</p>
          <div class="chips wrap">${[15, 30, 60, 180, 720].map((m) => `<button class="chip" data-m="${m}">${dur(m)}</button>`).join('')}</div>`, (el, close) => {
          el.onclick = (e) => { const c = e.target.closest('[data-m]'); if (c) busy(c, async () => { await api('group/raid', { id: g.id, minutes: +c.dataset.m }); close(); toast('Đã khoá'); render(); }); };
        });
        const un = $('[data-unraid]', r);
        if (un) un.onclick = () => busy(un, async () => { await api('group/raid', { id: g.id, minutes: 0 }); render(); });
      } };
  }

  // ---------- Chat ----------
  function groupChat(d) {
    const g = d.group;
    return { body: `<div class="card"><div class="chat" id="chat"><div class="empty">Đang tải…</div></div>
      <form class="composer" id="cf"><input class="in grow" name="text" placeholder="Nhắn vào nhóm với tư cách bot…" autocomplete="off"><button class="btn pri">Gửi</button></form></div>
      <div class="hint" style="margin-top:6px">Bấm vào tin để trả lời, xoá hoặc xử lý người gửi. Lưu 30 ngày gần nhất.</div>`,
      mount: (r) => {
        const box = $('#chat', r);
        let msgs = new Map(), last = 0, replyTo = null, oldest = 0;
        const media = (m) => {
          if (!m.file) return '';
          if (['photo', 'sticker', 'video', 'animation', 'video_note'].includes(m.kind) || m.kind === 'document' && /\.(jpe?g|png|webp|gif)$/i.test(m.file_name || ''))
            return `<img loading="lazy" src="api.php?r=chat/file&id=${m.id}&thumb=1" data-full="${m.id}" alt="">`;
          return `<a href="api.php?r=chat/file&id=${m.id}" target="_blank" rel="noopener">📎 ${esc(m.file_name || m.media || 'Tệp')}</a>`;
        };
        const html = (m) => m.kind === 'service' ? `<div class="msg svc">${esc(m.text)}</div>`
          : `<div class="msg ${m.bot ? 'bot' : ''} ${m.deleted ? 'del' : ''}" data-id="${m.id}">${m.bot ? '' : `<div class="n">${esc(m.name)}</div>`}
            ${m.reply ? `<div class="q"><b>${esc(m.reply.name)}</b> ${esc(m.reply.text)}</div>` : ''}${media(m)}
            <div class="x">${esc(m.kind !== 'text' && m.media && m.text === m.media ? '' : m.bot ? plain(m.text) : m.text)}</div>
            <div class="meta">${m.pinned ? '📌 ' : ''}${m.edited ? 'đã sửa · ' : ''}${m.deleted ? '🗑 ' + esc(m.note || 'đã xoá') + ' · ' : ''}${dt(m.time)}</div></div>`;
        const draw = (keep) => {
          const atBottom = box.scrollHeight - box.scrollTop - box.clientHeight < 80;
          const list = [...msgs.values()].sort((a, b) => a.id - b.id);
          box.innerHTML = (oldest ? '<button class="btn sm" data-older style="align-self:center">Tải tin cũ hơn</button>' : '') + (list.map(html).join('') || '<div class="empty">Chưa có tin nhắn</div>');
          if (!keep || atBottom) box.scrollTop = box.scrollHeight;
        };
        const add = (rows) => rows.forEach((m) => { msgs.set(m.id, m); last = Math.max(last, m.updated); });
        api('chat', undefined, { group_id: g.id }).then((x) => { add(x.messages); oldest = x.messages.length >= 40 ? x.messages[0].id : 0; draw(); }).catch(fail);
        ST.timers.push(setInterval(() => { if (document.hidden) return; api('chat', undefined, { group_id: g.id, since: last }).then((x) => { if (x.messages.length) { add(x.messages); draw(true); } }).catch(() => {}); }, 5000));
        box.onclick = async (e) => {
          if (e.target.closest('[data-older]')) {
            const x = await api('chat', undefined, { group_id: g.id, before: oldest }).catch(fail);
            if (!x) return;
            const h = box.scrollHeight;
            add(x.messages); oldest = x.messages.length >= 40 ? x.messages[0].id : 0; draw(true);
            box.scrollTop = box.scrollHeight - h;
            return;
          }
          const img = e.target.closest('[data-full]');
          if (img) { window.open('api.php?r=chat/file&id=' + img.dataset.full, '_blank'); return; }
          const el = e.target.closest('[data-id]');
          if (!el) return;
          const m = msgs.get(+el.dataset.id);
          sheet(`<h2>${esc(m.name)}</h2><div class="small muted" style="margin:-6px 0 12px">${esc((m.text || '').slice(0, 140))}</div><div class="acts">
            <button class="btn" data-a="reply"><b>↩️</b>Trả lời</button>${m.deleted ? '' : '<button class="btn" data-a="del"><b>🗑</b>Xoá tin</button>'}
            ${m.bot ? '' : `<button class="btn" data-a="member"><b>👤</b>Xử lý</button>`}</div>`, (el2, close) => {
            el2.onclick = async (ev) => {
              const a = ev.target.closest('[data-a]')?.dataset.a;
              if (!a) return;
              if (a === 'reply') { replyTo = m; close(); const inp = $('#cf input', r); inp.placeholder = '↩️ Trả lời ' + m.name + '…'; inp.focus(); }
              if (a === 'del') busy(ev.target.closest('button'), async () => { await api('chat/delete', { id: m.id }); m.deleted = 1; m.note = 'Xoá từ web'; draw(true); close(); });
              if (a === 'member') {
                const x = await api('members', undefined, { group_id: g.id, q: m.uid, filter: 'all' }).catch(fail);
                close();
                if (x?.members?.[0]) openMember(x.members[0].id);
              }
            };
          });
        };
        $('#cf', r).onsubmit = (e) => {
          e.preventDefault();
          const f = e.target;
          if (!f.text.value.trim()) return;
          busy(f.querySelector('button'), async () => {
            await api('chat/send', { group_id: g.id, text: f.text.value, reply_to: replyTo?.mid || 0 });
            f.text.value = ''; replyTo = null; f.text.placeholder = 'Nhắn vào nhóm với tư cách bot…';
            const x = await api('chat', undefined, { group_id: g.id, since: last }); add(x.messages); draw();
          });
        };
      } };
  }

  // ---------- Thành viên ----------
  const STATUS = { member: ['Thành viên', ''], muted: ['Cấm chat', 'warn'], banned: ['Bị cấm', 'bad'], left: ['Đã rời', ''] };
  function groupMembers(d) {
    const g = d.group;
    return { body: `<div class="stack"><input class="in" id="q" placeholder="Tìm tên, @username, ID…">
      <div class="chips" id="flt">${[['', 'Trong nhóm'], ['warned', 'Bị cảnh cáo'], ['muted', 'Cấm chat'], ['banned', 'Bị cấm'], ['admin', 'Admin'], ['left', 'Đã rời'], ['all', 'Tất cả']].map(([k, t], i) => `<button class="chip ${i ? '' : 'on'}" data-f="${k}">${t}</button>`).join('')}</div>
      <div class="row"><span class="small muted grow" id="cnt"></span><select class="in" id="sort" style="width:auto"><option value="points">Điểm cao</option><option value="messages">Nhiều tin</option><option value="active">Mới hoạt động</option><option value="joined">Mới vào</option><option value="warns">Cảnh cáo</option></select></div>
      <div class="card list" id="list"></div><button class="btn" id="more" hidden>Xem thêm</button></div>`,
      mount: (r) => {
        let filter = '', page = 1, rows = [];
        const load = async (reset) => {
          if (reset) { page = 1; rows = []; }
          const x = await api('members', undefined, { group_id: g.id, q: $('#q', r).value, filter, sort: $('#sort', r).value, page });
          rows = rows.concat(x.members);
          $('#cnt', r).textContent = num(x.total) + ' người';
          $('#list', r).innerHTML = rows.map((m) => `<div class="item" data-m="${m.id}">${av(m.name, m.tg_user_id)}<div class="grow"><div class="t">${esc(m.name)} ${m.is_admin ? '<span class="tag pri">Admin</span>' : ''}</div>
            <div class="xs muted">${m.username ? '@' + esc(m.username) + ' · ' : ''}⭐ ${num(m.points)} · 💬 ${num(m.messages)}${m.warns ? ' · ⚠️ ' + m.warns : ''}</div></div>
            ${STATUS[m.status] && m.status !== 'member' ? `<span class="tag ${STATUS[m.status][1]}">${STATUS[m.status][0]}</span>` : ''}</div>`).join('') || '<div class="empty">Không có ai</div>';
          $('#more', r).hidden = x.members.length < 30;
        };
        let tm;
        $('#q', r).oninput = () => { clearTimeout(tm); tm = setTimeout(() => load(true).catch(fail), 300); };
        $('#sort', r).onchange = () => load(true).catch(fail);
        $('#flt', r).onclick = (e) => { const c = e.target.closest('[data-f]'); if (!c) return; $$('.chip', $('#flt', r)).forEach((x) => x.classList.toggle('on', x === c)); filter = c.dataset.f; load(true).catch(fail); };
        $('#more', r).onclick = () => { page++; load().catch(fail); };
        $('#list', r).onclick = (e) => { const el = e.target.closest('[data-m]'); if (el) openMember(+el.dataset.m, () => load(true)); };
        load(true).catch(fail);
      } };
  }

  async function openMember(id, onChange) {
    const d = await api('member', undefined, { id }).catch(fail);
    if (!d) return;
    const m = d.member;
    const st = STATUS[m.status] || [m.status, ''];
    const close = sheet(`<div class="row" style="margin-bottom:12px">${av(m.name, m.tg_user_id)}<div class="grow"><h2 style="margin:0">${esc(m.name)}</h2>
        <div class="xs muted">${m.username ? '@' + esc(m.username) + ' · ' : ''}<code>${m.tg_user_id}</code></div></div><span class="tag ${st[1]}">${m.is_admin ? 'Admin' : st[0]}</span></div>
      <div class="grid g2" style="grid-template-columns:repeat(4,1fr);margin-bottom:12px;text-align:center">
        <div><b>${num(m.points)}</b><div class="xs muted">Điểm · #${d.rank}</div></div><div><b>${num(m.messages)}</b><div class="xs muted">Tin nhắn</div></div>
        <div><b>${m.warns}/${d.warn_limit}</b><div class="xs muted">Cảnh cáo</div></div><div><b>${m.joined_at ? dt(m.joined_at).split(' ').pop() : '—'}</b><div class="xs muted">Vào nhóm</div></div></div>
      ${m.status === 'muted' ? `<div class="note" style="margin-bottom:10px">🔇 Cấm chat ${m.muted_until ? 'đến ' + dt(m.muted_until) : 'vĩnh viễn'}</div>` : ''}
      <input class="in" id="why" placeholder="Lý do (tuỳ chọn)" style="margin-bottom:10px">
      <div class="acts">
        <button class="btn" data-a="warn"><b>⚠️</b>Cảnh cáo</button>
        ${m.warns ? '<button class="btn" data-a="unwarn"><b>↩️</b>Gỡ 1 cảnh cáo</button>' : ''}
        ${m.status === 'muted' ? '<button class="btn" data-a="unmute"><b>🔊</b>Bỏ cấm chat</button>' : '<button class="btn" data-a="mute"><b>🔇</b>Cấm chat</button>'}
        <button class="btn" data-a="points"><b>⭐</b>Cộng / trừ điểm</button>
        <button class="btn" data-a="kick"><b>👢</b>Đuổi</button>
        ${m.status === 'banned' ? '<button class="btn" data-a="unban"><b>✅</b>Gỡ cấm</button>' : '<button class="btn bad" data-a="ban"><b>⛔</b>Cấm</button>'}
      </div>
      <label class="row small" style="margin-top:10px"><input type="checkbox" id="silent"> Không thông báo vào nhóm</label>
      ${fld('Ghi chú nội bộ', `<textarea class="in" id="note" rows="2">${esc(m.note || '')}</textarea>`)}
      ${d.others.length ? `<div class="small muted" style="margin-top:10px">Nhóm khác: ${d.others.map((o) => esc(o.title) + ' (' + o.points + ' điểm)').join(', ')}</div>` : ''}
      <div class="sec-t"><h2>Lịch sử</h2></div><div class="card list" id="mlogs">${logList(d.logs)}</div>`, (el, close) => {
      bindLogs($('#mlogs', el), d.logs);
      $('#note', el).onchange = (e) => api('member/note', { id, note: e.target.value }).then(() => toast('Đã lưu ghi chú')).catch(fail);
      const run = (btn, action, extra = {}) => busy(btn, async () => {
        await api('member/act', { id, action, reason: $('#why', el).value, silent: $('#silent', el).checked, ...extra });
        toast('Đã thực hiện');
        close();
        onChange?.();
      });
      el.onclick = async (e) => {
        const b = e.target.closest('[data-a]');
        if (!b) return;
        const a = b.dataset.a;
        if (a === 'mute') {
          sheet(`<h2>🔇 Cấm chat bao lâu?</h2><div class="chips wrap">${[10, 60, 360, 1440, 10080, 0].map((x) => `<button class="chip" data-min="${x}">${dur(x)}</button>`).join('')}</div>`, (e2, c2) => {
            e2.onclick = (ev) => { const c = ev.target.closest('[data-min]'); if (c) { c2(); run(b, 'mute', { minutes: +c.dataset.min }); } };
          });
          return;
        }
        if (a === 'points') {
          sheet(`<h2>⭐ Cộng / trừ điểm</h2><div class="stack"><input class="in" type="number" id="amt" placeholder="VD 10 hoặc -5"><button class="btn pri" id="ok">Xác nhận</button></div>`, (e2, c2) => {
            $('#ok', e2).onclick = () => { const v = +$('#amt', e2).value; if (!v) return toast('Nhập số điểm', true); c2(); run(b, 'points', { amount: v }); };
          });
          return;
        }
        if (['ban', 'kick'].includes(a) && !(await ask(a === 'ban' ? `Cấm ${m.name} khỏi nhóm?` : `Đuổi ${m.name}?`, a === 'ban' ? 'Cấm' : 'Đuổi', true))) return;
        run(b, a);
      };
    });
    void close;
  }

  function groupLogs(d) {
    return { body: `<div class="stack"><input class="in" id="q" placeholder="Tìm…"><div class="chips" id="t">${[['', 'Tất cả'], ['mod', 'Xử lý'], ['auto', 'Tự động'], ['member', 'Thành viên'], ['points', 'Điểm']].map(([k, t], i) => `<button class="chip ${i ? '' : 'on'}" data-t="${k}">${t}</button>`).join('')}</div>
      <div class="card list" id="list"></div><button class="btn" id="more" hidden>Xem thêm</button></div>`, mount: (r) => logsPage(r, d.group.id) };
  }

  // ---------- Cài đặt nhóm ----------
  function groupSettings(d) {
    const s = d.settings, F = d.features, g = d.group;
    const C = F.captcha, R = F.antiraid, N = F.name_guard, U = F.require_username, W = F.watermark, K = F.checkin;
    const onoff = (...xs) => xs.filter(Boolean).length ? xs.filter(Boolean).join(' · ') : 'Đang tắt';
    const locks = [['lock_photo', 'Ảnh'], ['lock_video', 'Video'], ['lock_sticker', 'Sticker'], ['lock_gif', 'GIF'], ['lock_document', 'Tệp'], ['lock_voice', 'Âm thanh'], ['lock_poll', 'Bình chọn']];
    const mtypes = [['photo', 'Ảnh'], ['video', 'Video'], ['gif', 'GIF'], ['document', 'Tệp'], ['sticker', 'Sticker'], ['voice', 'Âm thanh']];
    const vars = '<div class="hint">Biến: {mention} {name} {username} {group} {count}. Định dạng: &lt;b&gt;đậm&lt;/b&gt; &lt;i&gt;nghiêng&lt;/i&gt;</div>';
    const body = `<form id="fs" class="stack">
      ${sec('👋', 'Chào mừng & nội quy', onoff(s.welcome_enabled && 'Chào mừng', s.goodbye_enabled && 'Tạm biệt', s.delete_service_messages && 'Xoá tin hệ thống'), `
        ${sw('settings.welcome_enabled', 'Chào thành viên mới', s.welcome_enabled)}
        ${sub('settings.welcome_enabled', inArea('settings.welcome_text', 'Lời chào', s.welcome_text, '', 3) + vars + inNum('settings.welcome_autodel', 'Tự xoá lời chào sau (giây)', s.welcome_autodel, '0 = không xoá'), s.welcome_enabled)}
        ${sw('settings.goodbye_enabled', 'Tạm biệt khi rời nhóm', s.goodbye_enabled)}
        ${sub('settings.goodbye_enabled', inArea('settings.goodbye_text', 'Lời tạm biệt', s.goodbye_text, '', 2), s.goodbye_enabled)}
        ${inArea('settings.rules_text', 'Nội quy (/rules)', s.rules_text, '', 5)}
        ${sw('settings.delete_service_messages', 'Xoá tin "đã tham gia / đã rời"', s.delete_service_messages)}`)}

      ${sec('🛡', 'Bảo vệ khi có người mới vào', onoff(C.enabled && 'Captcha', R.enabled && 'Chống raid', N.enabled && 'Lọc tên', U.enabled && 'Bắt buộc username'), `
        ${sw('features.captcha.enabled', '🤖 Captcha xác minh người thật', C.enabled, 'Người mới bị tạm cấm chat cho tới khi bấm nút xác minh')}
        ${sub('features.captcha.enabled', `<div class="grid g2">${inSel('features.captcha.mode', 'Kiểu', C.mode, [['button', 'Bấm 1 nút'], ['math', 'Giải phép tính']])}
          ${inNum('features.captcha.timeout', 'Thời gian (giây)', C.timeout)}
          ${inSel('features.captcha.fail_action', 'Không xác minh thì', C.fail_action, [['kick', 'Đuổi'], ['ban', 'Cấm'], ['mute', 'Giữ cấm chat']])}
          ${inNum('features.captcha.attempts', 'Số lần chọn sai', C.attempts, '', 1)}</div>
          ${inTxt('features.captcha.button', 'Chữ trên nút', C.button)}
          ${sw('features.captcha.skip_admin_added', 'Bỏ qua người do admin thêm', C.skip_admin_added)}${sw('features.captcha.delete_join', 'Xoá tin "đã tham gia" của người phải xác minh', C.delete_join)}`, C.enabled)}
        ${sw('features.antiraid.enabled', '🛡 Chống raid (vào hàng loạt)', R.enabled, 'Nhiều người vào cùng lúc → tạm cấm chat người mới, giữ yêu cầu tham gia chờ duyệt')}
        ${sub('features.antiraid.enabled', `<div class="grid g2">${inNum('features.antiraid.threshold', 'Số người', R.threshold, '', 2)}${inNum('features.antiraid.window', 'Trong (giây)', R.window, '', 5)}</div>
          ${inNum('features.antiraid.lock_minutes', 'Khoá trong (phút)', R.lock_minutes, '', 1)}
          ${sw('features.antiraid.auto_approve', 'Tự duyệt yêu cầu tham gia khi bình thường', R.auto_approve, 'Áp dụng khi nhóm bật "Phê duyệt thành viên mới"')}${sw('features.antiraid.notify_group', 'Báo vào nhóm khi khoá / mở', R.notify_group)}`, R.enabled)}
        ${sw('features.name_guard.enabled', '🚫 Cấm tên chứa từ cấm', N.enabled, 'VD “admin”, “hỗ trợ”, “cskh” — bắt cả kiểu lách 4dm1n, chữ kiểu, chữ Nga')}
        ${sub('features.name_guard.enabled', `${inArea('features.name_guard.words', 'Từ cấm (mỗi dòng 1 từ)', N.words, '', 3)}
          ${inSel('features.name_guard.action', 'Xử lý', N.action, [['ban', 'Cấm'], ['kick', 'Đuổi'], ['mute', 'Cấm chat'], ['delete', 'Chỉ xoá tin + nhắc đổi tên']])}
          ${sw('features.name_guard.impersonate', 'Chặn giả tên quản trị viên', N.impersonate)}${sw('features.name_guard.on_request', 'Từ chối yêu cầu tham gia có tên cấm', N.on_request)}
          ${sw('features.name_guard.on_message', 'Kiểm tra cả khi nhắn tin (người đổi tên sau khi vào)', N.on_message)}
          ${inArea('features.name_guard.allow_ids', 'ID được bỏ qua', N.allow_ids, '', 1)}`, N.enabled)}
        ${sw('features.require_username.enabled', '🔖 Bắt buộc có @username', U.enabled)}
        ${sub('features.require_username.enabled', `${inSel('features.require_username.action', 'Chưa có username thì', U.action, [['remind', 'Chỉ nhắc'], ['delete', 'Xoá tin + nhắc'], ['mute', 'Cấm chat đến khi đặt']])}
          ${inArea('features.require_username.text', 'Tin nhắc', U.text, '', 3)}${inNum('features.require_username.autodel', 'Tự xoá tin nhắc sau (giây)', U.autodel)}`, U.enabled)}`)}

      ${sec('🚫', 'Lọc tin nhắn', onoff(s.anti_link && 'Chặn link', s.anti_flood && 'Chống spam', s.banned_words.length && s.banned_words.length + ' từ cấm', s.anti_forward && 'Chặn chuyển tiếp', locks.filter(([k]) => s[k]).length && 'Khoá ' + locks.filter(([k]) => s[k]).map(([, t]) => t.toLowerCase()).join(', '), s.media_min_points > 0 && 'Ảnh cần ≥ ' + s.media_min_points + ' điểm'), `
        ${sw('settings.anti_link', '🔗 Chặn link', s.anti_link)}
        ${sub('settings.anti_link', inArea('settings.link_whitelist', 'Tên miền được phép (mỗi dòng 1)', s.link_whitelist, 'VD youtube.com, t.me/kenhcuaban', 2), s.anti_link)}
        ${sw('settings.anti_forward', '↪️ Chặn tin chuyển tiếp', s.anti_forward)}
        ${sw('settings.anti_flood', '🌊 Chống spam (gửi dồn dập)', s.anti_flood, 'Vượt giới hạn → xoá tin + cấm chat')}
        ${sub('settings.anti_flood', `<div class="grid g2">${inNum('settings.flood_limit', 'Tối đa (tin)', s.flood_limit, '', 2)}${inNum('settings.flood_seconds', 'Trong (giây)', s.flood_seconds, '', 1)}</div>`, s.anti_flood)}
        ${inArea('settings.banned_words', '🤬 Từ cấm trong tin nhắn (mỗi dòng 1)', s.banned_words, '', 3)}
        <div class="f"><span>🔒 Khoá loại nội dung (bấm để khoá)</span><div class="chips wrap">${locks.map(([k, t]) => `<label class="chip ${s[k] ? 'on' : ''}"><input type="checkbox" hidden data-k="settings.${k}" ${s[k] ? 'checked' : ''}>${t}</label>`).join('')}</div></div>
        ${inNum('settings.media_min_points', '⭐ Điểm tối thiểu để gửi ảnh / media', s.media_min_points, '0 = tắt. Chưa đủ điểm → xoá tin + nhắc (không tính vi phạm)')}
        <div class="f"><span>Áp dụng điểm tối thiểu cho</span><div class="chips wrap">${mtypes.map(([k, t]) => `<label class="chip ${s.media_min_types.includes(k) ? 'on' : ''}"><input type="checkbox" hidden data-mt="${k}" ${s.media_min_types.includes(k) ? 'checked' : ''}>${t}</label>`).join('')}</div></div>
        ${sw('settings.admins_exempt', 'Quản trị viên không bị lọc', s.admins_exempt)}`)}

      ${sec('⚖️', 'Cảnh cáo & xử phạt', `${s.warn_limit ? s.warn_limit + ' cảnh cáo → ' + { mute: 'cấm chat ' + dur(s.mute_minutes), kick: 'đuổi', ban: 'cấm' }[s.warn_action] : 'Không giới hạn cảnh cáo'}`, `
        ${sw('settings.violation_warn', 'Vi phạm bộ lọc thì cảnh cáo', s.violation_warn, 'Tắt: chỉ xoá tin + nhắc')}
        <div class="grid g2">${inNum('settings.warn_limit', 'Số cảnh cáo tối đa', s.warn_limit, '0 = không giới hạn')}
        ${inSel('settings.warn_action', 'Đủ cảnh cáo thì', s.warn_action, [['mute', 'Cấm chat'], ['kick', 'Đuổi'], ['ban', 'Cấm']])}</div>
        ${inNum('settings.mute_minutes', 'Thời gian cấm chat mặc định (phút)', s.mute_minutes, '0 = vĩnh viễn')}
        ${sw('settings.mod_notify', 'Thông báo vào nhóm khi xử lý', s.mod_notify)}
        ${sub('settings.mod_notify', sw('settings.mod_notify_detail', 'Thông báo chi tiết', s.mod_notify_detail) + sw('settings.mod_show_admin', 'Hiện người xử lý', s.mod_show_admin) + sw('settings.mod_show_evidence', 'Hiện nội dung vi phạm', s.mod_show_evidence), s.mod_notify)}`)}

      ${sec('⭐', 'Điểm & điểm danh', onoff(s.points_enabled && `+${s.points_per_message} điểm / tin`, K.enabled && 'Điểm danh +' + K.points), `
        ${sw('settings.points_enabled', 'Tính điểm khi nhắn tin', s.points_enabled)}
        ${sub('settings.points_enabled', `<div class="grid g2">${inNum('settings.points_per_message', 'Điểm mỗi tin', s.points_per_message)}${inNum('settings.points_cooldown', 'Cách nhau tối thiểu (giây)', s.points_cooldown)}
          ${inNum('settings.points_min_length', 'Tin dài tối thiểu (ký tự)', s.points_min_length)}${inNum('settings.points_per_join', 'Thưởng khi mời bạn vào', s.points_per_join)}</div>`, s.points_enabled)}
        ${sw('features.checkin.enabled', '📅 Điểm danh hằng ngày (/diemdanh)', K.enabled)}
        ${sub('features.checkin.enabled', `<div class="grid g2">${inNum('features.checkin.points', 'Điểm mỗi lần', K.points)}${inNum('features.checkin.streak_bonus', 'Thưởng thêm mỗi ngày liên tiếp', K.streak_bonus)}
          ${inNum('features.checkin.streak_max', 'Tối đa số ngày cộng thưởng', K.streak_max)}${inNum('features.checkin.cmd_autodel', 'Tự xoá lệnh + trả lời (giây)', K.cmd_autodel)}</div>`, K.enabled)}`)}

      ${sec('🖼', 'Đóng dấu ảnh chống copy', W.enabled ? 'Đang bật' : 'Đang tắt', `
        ${d.watermark_ready ? '' : '<div class="note">Máy chủ thiếu PHP GD (FreeType) nên chưa đóng dấu được.</div>'}
        ${sw('features.watermark.enabled', 'Đóng dấu ảnh thành viên gửi', W.enabled, 'Bot gửi lại ảnh có chữ mờ (tên người gửi…) rồi xoá ảnh gốc')}
        ${sub('features.watermark.enabled', `${inTxt('features.watermark.text', 'Chữ đóng dấu', W.text, 'Biến: {name} {username} {id} {group} {date}')}
          <div class="grid g2">${inSel('features.watermark.style', 'Kiểu', W.style, [['tile', 'Lặp chéo kín ảnh'], ['corner', 'Góc dưới phải'], ['center', 'Giữa ảnh']])}
          ${inSel('features.watermark.color', 'Màu chữ', W.color, [['white', 'Trắng'], ['black', 'Đen']])}
          ${inNum('features.watermark.opacity', 'Độ đậm (%)', W.opacity, '', 5)}${inNum('features.watermark.size', 'Cỡ chữ (% chiều rộng)', W.size, '', 1)}</div>
          ${inTxt('features.watermark.caption', 'Chú thích ảnh', W.caption, 'Biến: {tag} {mention} {name}')}
          ${sw('features.watermark.exempt_admins', 'Không đóng dấu ảnh của admin', W.exempt_admins)}
          <button type="button" class="btn" data-preview>👁 Xem trước</button><div class="wm" id="wm"></div>`, W.enabled)}`)}

      ${sec('💬', 'Lệnh bot', s.commands_enabled ? 'Đang bật' : 'Đang tắt', `
        ${sw('settings.commands_enabled', 'Bật lệnh bot trong nhóm', s.commands_enabled)}
        ${sw('settings.member_commands', 'Thành viên được dùng lệnh (/me, /top, /rules…)', s.member_commands)}
        <a class="btn" href="#/rules">Lệnh tự tạo & trả lời tự động →</a>`)}
      <div class="savebar"><button class="btn pri block" style="height:48px">💾 Lưu cài đặt</button></div></form>

      <div class="sec-t"><h2>Khác</h2></div>
      <div class="card pad row wrap"><button class="btn" data-copy>📋 Chép cài đặt sang nhóm khác</button><button class="btn bad" data-leave>Cho bot rời nhóm</button><button class="btn bad" data-del>Xoá dữ liệu nhóm</button></div>`;
    return { body, mount: (r) => {
      const f = $('#fs', r);
      bindShow(f);
      f.addEventListener('change', (e) => { const c = e.target.closest('.chip input'); if (c) c.parentElement.classList.toggle('on', c.checked); });
      f.onsubmit = (e) => {
        e.preventDefault();
        const data = collect(f);
        data.settings.media_min_types = $$('[data-mt]', f).filter((x) => x.checked).map((x) => x.dataset.mt);
        busy(f.querySelector('.savebar button'), async () => { await api('group/save', { id: g.id, ...data }); toast('Đã lưu cài đặt'); });
      };
      $('[data-preview]', r).onclick = (e) => busy(e.currentTarget, async () => {
        const x = await api('watermark/preview', { id: g.id, config: collect(f).features.watermark });
        $('#wm', r).innerHTML = `<img src="${x.image}" alt="Xem trước">`;
      });
      $('[data-copy]', r).onclick = async () => {
        const gs = (await groupList()).filter((x) => x.active && x.id !== g.id);
        if (!gs.length) return toast('Chưa có nhóm khác', true);
        sheet(`<h2>Chép cài đặt sang</h2><p class="small muted">Chép toàn bộ bộ lọc, bảo vệ, xử phạt, điểm… của nhóm này. (Lưu cài đặt trước khi chép.)</p>
          <div class="chips wrap" id="to">${gs.map((x) => `<label class="chip"><input type="checkbox" hidden value="${x.id}">${esc(x.title)}</label>`).join('')}</div>
          <label class="row small" style="margin:12px 0"><input type="checkbox" id="texts"> Chép cả lời chào, tạm biệt, nội quy</label><button class="btn pri block" id="ok">Chép</button>`, (el, close) => {
          el.addEventListener('change', (e) => { const c = e.target.closest('.chip input'); if (c) c.parentElement.classList.toggle('on', c.checked); });
          $('#ok', el).onclick = (e) => busy(e.currentTarget, async () => {
            const to = $$('#to input', el).filter((x) => x.checked).map((x) => +x.value);
            const x = await api('group/copy', { id: g.id, to, texts: $('#texts', el).checked });
            toast('Đã chép sang ' + x.copied + ' nhóm'); close();
          });
        });
      };
      $('[data-leave]', r).onclick = async () => { if (await ask('Cho bot rời nhóm ' + g.title + '?', 'Rời nhóm', true)) busy(null, async () => { await api('group/leave', { id: g.id }); toast('Bot đã rời nhóm'); go('/groups'); }); };
      $('[data-del]', r).onclick = async () => { if (await ask('Xoá toàn bộ dữ liệu (thành viên, điểm, nhật ký…) của nhóm này?', 'Xoá', true)) busy(null, async () => { await api('group/delete', { id: g.id }); ST.groups = null; go('/groups'); }); };
    } };
  }

  // ---------- Lệnh tự tạo ----------
  const TRIG = { command: 'Lệnh /…', contains: 'Tin chứa từ khoá', exact: 'Tin đúng nguyên câu', starts: 'Tin bắt đầu bằng', regex: 'Regex' };
  const ACTS = { reply: '💬 Trả lời', send: '📤 Gửi tin (không reply)', delete: '🗑 Xoá tin', pin: '📌 Ghim tin', points: '⭐ Cộng / trừ điểm', warn: '⚠️ Cảnh cáo', mute: '🔇 Cấm chat', unmute: '🔊 Bỏ cấm chat', kick: '👢 Đuổi', ban: '⛔ Cấm', unban: '✅ Gỡ cấm' };
  route(/^\/rules$/, async () => {
    const [d, gs] = await Promise.all([api('rules'), groupList()]);
    const gname = (id) => (id ? gs.find((x) => x.id === id)?.title || 'Nhóm #' + id : 'Mọi nhóm');
    return { title: 'Lệnh & trả lời tự động', body: `
      <div class="row"><p class="small muted grow" style="margin:0">Tự trả lời khi có người gõ lệnh hoặc nhắc tới từ khoá. VD: gõ “giá” → bot gửi bảng giá.</p><button class="btn pri" data-new>+ Thêm</button></div>
      <div class="card list" style="margin-top:12px">${d.rules.map((x) => `<div class="item" data-id="${x.id}"><div class="grow"><div class="t">${x.trigger_type === 'command' ? '/' + esc(x.trigger_value) : esc(x.name)}</div>
        <div class="xs muted">${TRIG[x.trigger_type] || x.trigger_type}${x.trigger_type !== 'command' ? ': ' + esc(x.trigger_value.slice(0, 50)) : ''} · ${esc(gname(x.group_id))} · ${x.actions.map((a) => (ACTS[a.type] || a.type).split(' ')[0]).join(' ')} · ${num(x.uses)} lượt</div></div>
        ${x.supported ? `<label class="sw" data-tog="${x.id}"><input type="checkbox" ${x.enabled ? 'checked' : ''}><i></i></label>` : '<span class="tag">Chỉ ở bản chính</span>'}</div>`).join('') || '<div class="empty">Chưa có lệnh tự tạo</div>'}</div>
      <details class="sec card" style="margin-top:16px"><summary><div class="ico">📚</div><div class="grow"><b>Lệnh có sẵn của bot</b><div class="xs muted">${d.builtin.length} lệnh · dùng trong nhóm</div></div></summary>
        <div class="body">${d.builtin.map((c) => `<div class="row small"><code>${esc(c.syntax)}</code><span class="grow muted">${esc(c.desc)}</span>${c.scope === 'admin' ? '<span class="tag pri">Admin</span>' : ''}</div>`).join('')}
        <div class="hint">Lệnh admin: reply tin của người cần xử lý, hoặc thêm @username / ID. Thành viên gõ @admin để gọi quản trị viên.</div></div></details>`,
      mount: (r) => {
        r.querySelector('[data-new]').onclick = () => ruleEditor(null, gs);
        r.querySelector('.list').onclick = (e) => {
          const t = e.target.closest('[data-tog]');
          if (t) { if (e.target.tagName === 'INPUT') api('rules/toggle', { id: +t.dataset.tog }).catch(fail); return; }
          const it = e.target.closest('[data-id]');
          if (it) { const x = d.rules.find((y) => y.id === +it.dataset.id); if (x.supported) ruleEditor(x, gs); else toast('Lệnh này dùng tính năng của bản chính, hãy sửa ở bản chính', true); }
        };
      } };
  });

  function ruleEditor(x, gs) {
    const c = x?.conditions || {};
    let acts = x ? x.actions.map((a) => ({ ...a })) : [{ type: 'reply', who: 'sender', text: '' }];
    sheet(`<h2>${x ? 'Sửa lệnh' : 'Lệnh mới'}</h2><form class="stack" id="rf">
      <div class="grid g2">${fld('Khi', `<select class="in" name="trigger_type">${Object.entries(TRIG).map(([k, t]) => `<option value="${k}" ${x?.trigger_type === k ? 'selected' : ''}>${t}</option>`).join('')}</select>`)}
      ${fld('Áp dụng', `<select class="in" name="group_id"><option value="">Mọi nhóm</option>${gs.filter((g) => g.active).map((g) => `<option value="${g.id}" ${x?.group_id === g.id ? 'selected' : ''}>${esc(g.title)}</option>`).join('')}</select>`)}</div>
      ${fld('<span id="tvl">Tên lệnh</span>', `<input class="in" name="trigger_value" value="${esc(x?.trigger_value || '')}" required>`, '<span id="tvh"></span>')}
      ${fld('Tên hiển thị (tuỳ chọn)', `<input class="in" name="name" value="${esc(x?.name || '')}">`)}
      <label class="row small" id="menu"><input type="checkbox" name="show_in_menu" ${x?.show_in_menu ? 'checked' : ''}> Hiện trong /help</label>
      <div class="f"><span>Thì</span><div id="acts" class="stack"></div><button type="button" class="btn sm" id="add" style="align-self:flex-start">+ Thêm hành động</button></div>
      <details class="sec card"><summary><div class="grow"><b>Điều kiện & tự xoá</b><div class="xs muted">Ai được dùng, điểm tối thiểu, thời gian chờ…</div></div></summary><div class="body">
        <div class="grid g2">${fld('Ai được dùng', `<select class="in" name="who">${[['all', 'Mọi người'], ['admin', 'Chỉ admin'], ['member', 'Chỉ thành viên']].map(([k, t]) => `<option value="${k}" ${c.who === k ? 'selected' : ''}>${t}</option>`).join('')}</select>`)}
        ${fld('Điểm tối thiểu', `<input class="in" type="number" min="0" name="min_points" value="${c.min_points || 0}">`)}
        ${fld('Chờ giữa 2 lần (giây)', `<input class="in" type="number" min="0" name="cooldown" value="${c.cooldown || 0}">`)}
        ${fld('Tự xoá sau (giây)', `<input class="in" type="number" min="0" name="autodel_after" value="${c.autodel_after ?? 30}">`)}</div>
        <label class="row small"><input type="checkbox" name="autodel" ${c.autodel ? 'checked' : ''}> Tự xoá tin kích hoạt + tin bot trả lời</label>
        <label class="row small"><input type="checkbox" name="require_reply" ${c.require_reply ? 'checked' : ''}> Phải reply tin của 1 người</label></div></details>
      <div class="row">${x ? '<button type="button" class="btn bad" id="del">Xoá</button>' : ''}<button class="btn pri grow">Lưu</button></div></form>`, (el, close) => {
      const f = $('#rf', el);
      const updTrig = () => {
        const t = f.trigger_type.value;
        $('#tvl', el).textContent = t === 'command' ? 'Tên lệnh (không cần /)' : 'Từ khoá';
        $('#tvh', el).textContent = t === 'command' ? 'VD: gia → thành viên gõ /gia' : t === 'regex' ? 'Biểu thức chính quy' : 'Nhiều từ khoá cách nhau bằng dấu |, VD: giá bao nhiêu|bảng giá';
        $('#menu', el).hidden = t !== 'command';
      };
      const drawActs = () => {
        $('#acts', el).innerHTML = acts.map((a, i) => `<div class="card pad stack" style="background:var(--card2)" data-i="${i}"><div class="row">
          <select class="in grow" data-f="type">${Object.entries(ACTS).map(([k, t]) => `<option value="${k}" ${a.type === k ? 'selected' : ''}>${t}</option>`).join('')}</select>
          <select class="in" data-f="who" style="width:auto"><option value="sender" ${a.who !== 'target' ? 'selected' : ''}>Người gửi</option><option value="target" ${a.who === 'target' ? 'selected' : ''}>Người được reply</option></select>
          <button type="button" class="btn sm" data-rm>✕</button></div>
          ${['reply', 'send'].includes(a.type) ? `<textarea class="in" rows="3" data-f="text" placeholder="Nội dung. Biến: {mention} {name} {points} {rank} {args} {target_mention}…">${esc(a.text || '')}</textarea>` : ''}
          ${a.type === 'points' ? `<input class="in" type="number" data-f="amount" value="${a.amount || 1}" placeholder="Số điểm (âm để trừ)">` : ''}
          ${a.type === 'mute' ? `<input class="in" type="number" data-f="minutes" value="${a.minutes ?? 60}" placeholder="Số phút (0 = vĩnh viễn)">` : ''}
          ${['warn', 'mute', 'kick', 'ban', 'unban', 'unmute'].includes(a.type) ? `<input class="in" data-f="reason" value="${esc(a.reason || '')}" placeholder="Lý do">` : ''}</div>`).join('');
      };
      $('#acts', el).addEventListener('input', (e) => { const b = e.target.closest('[data-i]'), k = e.target.dataset.f; if (b && k) { acts[b.dataset.i][k] = e.target.type === 'number' ? +e.target.value : e.target.value; if (k === 'type') drawActs(); } });
      $('#acts', el).addEventListener('click', (e) => { if (e.target.closest('[data-rm]')) { acts.splice(+e.target.closest('[data-i]').dataset.i, 1); drawActs(); } });
      $('#add', el).onclick = () => { acts.push({ type: 'reply', who: 'sender', text: '' }); drawActs(); };
      f.trigger_type.onchange = updTrig;
      updTrig(); drawActs();
      if ($('#del', el)) $('#del', el).onclick = async () => { if (await ask('Xoá lệnh này?', 'Xoá', true)) busy(null, async () => { await api('rules/delete', { id: x.id }); close(); render(); }); };
      f.onsubmit = (e) => {
        e.preventDefault();
        busy(f.querySelector('.btn.pri'), async () => {
          await api('rules/save', { id: x?.id || 0, name: f.name.value, trigger_type: f.trigger_type.value, trigger_value: f.trigger_value.value, group_id: +f.group_id.value || 0,
            show_in_menu: f.show_in_menu.checked, enabled: x ? !!x.enabled : true, actions: acts,
            conditions: { who: f.who.value, min_points: +f.min_points.value, cooldown: +f.cooldown.value, autodel: f.autodel.checked, autodel_after: +f.autodel_after.value, require_reply: f.require_reply.checked } });
          toast('Đã lưu'); close(); render();
        });
      };
    });
  }

  // ---------- Tin hẹn giờ ----------
  route(/^\/posts$/, async () => {
    const d = await api('posts');
    const gname = (ids) => ids.map((id) => d.groups.find((g) => +g.id === id)?.title || '#' + id).join(', ');
    return { title: 'Đăng tin hẹn giờ', body: `
      <div class="row"><p class="small muted grow" style="margin:0">Bot tự đăng tin vào nhóm theo chu kỳ hoặc giờ cố định (nhắc nội quy, quảng cáo kênh…).</p><button class="btn pri" data-new>+ Tạo</button></div>
      ${now() - d.cron > 600 ? '<a class="note" href="#/system" style="display:block;margin-top:12px">⚠️ Cron SV2 chưa chạy — tin hẹn giờ cần cron mỗi phút. Xem Hệ thống.</a>' : ''}
      <div class="card list" style="margin-top:12px">${d.posts.map((p) => `<div class="item" data-id="${p.id}"><div class="grow"><div class="t">${p.photo ? '🖼 ' : ''}${esc(p.title)}</div>
        <div class="xs muted">${p.mode === 'daily' ? 'Hằng ngày lúc ' + esc(p.times) : 'Mỗi ' + dur(p.every_min)} · ${esc(gname(p.group_ids))}</div>
        <div class="xs muted">${p.enabled && p.next_run ? 'Lần tới: ' + dt(p.next_run) : 'Đang tắt'}${p.runs ? ' · đã gửi ' + p.runs + ' lần' : ''}${p.last_error ? ' · <span style="color:var(--bad)">' + esc(p.last_error) + '</span>' : ''}</div></div>
        <label class="sw" data-tog="${p.id}"><input type="checkbox" ${p.enabled ? 'checked' : ''}><i></i></label></div>`).join('') || '<div class="empty">Chưa có tin hẹn giờ</div>'}</div>`,
      mount: (r) => {
        $('[data-new]', r).onclick = () => postEditor(null, d.groups);
        $('.list', r).onclick = (e) => {
          const t = e.target.closest('[data-tog]');
          if (t) { if (e.target.tagName === 'INPUT') api('posts/toggle', { id: +t.dataset.tog }).then(render).catch(fail); return; }
          const it = e.target.closest('[data-id]');
          if (it) postEditor(d.posts.find((p) => p.id === +it.dataset.id), d.groups);
        };
      } };
  });
  const now = () => Math.floor(Date.now() / 1000);

  function postEditor(p, groups) {
    let image = '';
    sheet(`<h2>${p ? 'Sửa tin hẹn giờ' : 'Tin hẹn giờ mới'}</h2><form class="stack" id="pf">
      ${fld('Tên gợi nhớ', `<input class="in" name="title" value="${esc(p?.title || '')}" placeholder="VD Nhắc nội quy">`)}
      <div class="f"><span>Gửi vào nhóm</span><div class="chips wrap" id="gs">${groups.map((g) => { const on = p?.group_ids.includes(+g.id); return `<label class="chip ${on ? 'on' : ''}"><input type="checkbox" hidden value="${g.id}" ${on ? 'checked' : ''}>${esc(g.title)}</label>`; }).join('')}</div></div>
      ${fld('Nội dung', `<textarea class="in" name="text" rows="5" placeholder="Hỗ trợ <b>đậm</b>, <i>nghiêng</i>, <a href=&quot;…&quot;>link</a>">${esc(p?.text || '')}</textarea>`)}
      <div class="f"><span>Ảnh (tuỳ chọn)</span><div class="row"><input type="file" accept="image/*" id="img" class="grow small">${p?.photo ? '<label class="row small"><input type="checkbox" name="remove_image"> Bỏ ảnh</label>' : ''}</div></div>
      ${fld('Nút bấm (tuỳ chọn)', `<textarea class="in" name="buttons" rows="2" placeholder="Tên nút | https://link  (mỗi dòng 1 hàng; nhiều nút 1 hàng cách bằng ;;)">${esc(p?.buttons || '')}</textarea>`)}
      <div class="grid g2">${fld('Lịch gửi', `<select class="in" name="mode"><option value="interval" ${p?.mode !== 'daily' ? 'selected' : ''}>Lặp lại mỗi…</option><option value="daily" ${p?.mode === 'daily' ? 'selected' : ''}>Giờ cố định mỗi ngày</option></select>`)}
        <div id="iv">${fld('Mỗi (phút)', `<input class="in" type="number" min="5" name="every_min" value="${p?.every_min || 60}">`)}</div>
        <div id="dl">${fld('Giờ gửi', `<input class="in" name="times" value="${esc(p?.times || '08:00')}" placeholder="08:00, 20:30">`)}</div></div>
      <label class="row small"><input type="checkbox" name="del_prev" ${!p || p.del_prev ? 'checked' : ''}> Xoá tin lần trước khi gửi tin mới (đỡ trôi nhóm)</label>
      <label class="row small"><input type="checkbox" name="pin" ${p?.pin ? 'checked' : ''}> Ghim tin</label>
      <label class="row small"><input type="checkbox" name="silent" ${!p || p.silent ? 'checked' : ''}> Gửi im lặng (không kêu thông báo)</label>
      <label class="row small"><input type="checkbox" name="enabled" ${!p || p.enabled ? 'checked' : ''}> Bật</label>
      ${p ? '' : '<label class="row small"><input type="checkbox" name="start_now" checked> Gửi lần đầu ngay (ở lần cron tới)</label>'}
      <div class="row wrap">${p ? '<button type="button" class="btn bad" id="del">Xoá</button><button type="button" class="btn" id="run">Gửi ngay</button>' : ''}<button class="btn pri grow">Lưu</button></div></form>`, (el, close) => {
      const f = $('#pf', el);
      const upd = () => { $('#iv', el).hidden = f.mode.value === 'daily'; $('#dl', el).hidden = f.mode.value !== 'daily'; };
      f.mode.onchange = upd; upd();
      el.addEventListener('change', (e) => { const c = e.target.closest('.chip input'); if (c) c.parentElement.classList.toggle('on', c.checked); });
      $('#img', el).onchange = (e) => {
        const file = e.target.files[0];
        if (!file) return;
        if (file.size > 8 * 1048576) return toast('Ảnh tối đa 8 MB', true);
        const rd = new FileReader(); rd.onload = () => { image = rd.result; }; rd.readAsDataURL(file);
      };
      if ($('#del', el)) $('#del', el).onclick = async () => { if (await ask('Xoá tin hẹn giờ này?', 'Xoá', true)) busy(null, async () => { await api('posts/delete', { id: p.id }); close(); render(); }); };
      if ($('#run', el)) $('#run', el).onclick = (e) => busy(e.currentTarget, async () => { const x = await api('posts/run', { id: p.id }); toast('Đã gửi tới ' + x.sent + ' nhóm'); });
      f.onsubmit = (e) => {
        e.preventDefault();
        const data = Object.fromEntries(new FormData(f));
        ['del_prev', 'pin', 'silent', 'enabled', 'start_now', 'remove_image'].forEach((k) => { data[k] = !!f[k]?.checked; });
        data.group_ids = $$('#gs input', el).filter((x) => x.checked).map((x) => +x.value);
        busy(f.querySelector('.btn.pri'), async () => { await api('posts/save', { id: p?.id || 0, ...data, image }); toast('Đã lưu'); close(); render(); });
      };
    });
  }

  // ---------- Thêm ----------
  route(/^\/more$/, async () => ({ title: 'Thêm', body: `<div class="card list">
      ${[['/bots', '🤖', 'Bot', 'Thêm bot, chuyển webhook giữa SV2 và bản chính'], ['/requests', '🙋', 'Duyệt thành viên', 'Yêu cầu tham gia đang chờ'], ['/dm', '📨', 'Nhắn riêng thành viên', 'Gửi tin riêng qua bot cho người đã Start bot'],
        ['/logs', '📜', 'Nhật ký', 'Mọi hành động trong các nhóm'], ['/system', '⚙️', 'Hệ thống', 'Địa chỉ web, cron, tài khoản quản trị']]
        .map(([p, i, t, h]) => `<a class="item" href="#${p}"><div class="av" style="background:var(--pri-soft);font-size:19px">${i}</div><div class="grow"><div class="t">${t}</div><div class="xs muted">${h}</div></div><span class="muted">›</span></a>`).join('')}
      </div><div class="row" style="margin-top:14px"><button class="btn grow" id="theme">🌓 Đổi giao diện sáng / tối</button><a class="btn" href="../">Bản chính</a></div>`,
    mount: (r) => { $('#theme', r).onclick = () => { const cur = document.documentElement.dataset.theme || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'); const t = cur === 'dark' ? 'light' : 'dark'; document.documentElement.dataset.theme = t; try { localStorage.setItem('sv2_theme', t); } catch (e) {} }; } }));

  // ---------- Bot ----------
  route(/^\/bots$/, async () => {
    const d = await api('bots', undefined, { check: 1 });
    const tgt = { sv2: ['ok', 'Đang chạy SV2'], main: ['warn', 'Đang chạy bản chính'], none: ['bad', 'Chưa có webhook'] };
    return { title: 'Bot', back: '/more', body: `
      <div class="card list">${d.bots.map((b) => `<div class="pad stack"><div class="row">${av(b.name || b.username, b.id)}<div class="grow"><div class="t"><b>@${esc(b.username)}</b></div><div class="xs muted">${esc(b.name)} · ${b.groups} nhóm</div></div>
          ${!b.enabled ? '<span class="tag">Đã tắt</span>' : b.webhook ? `<span class="tag ${tgt[b.webhook.target][0]}">${tgt[b.webhook.target][1]}</span>` : ''}</div>
        ${b.webhook?.error ? `<div class="note">Telegram báo lỗi webhook: ${esc(b.webhook.error)}</div>` : ''}${b.last_error ? `<div class="hint">Lỗi gần nhất: ${esc(b.last_error)}</div>` : ''}
        <div class="row wrap">${b.webhook?.target !== 'sv2' ? `<button class="btn pri sm" data-wh="${b.id}" data-t="sv2">Chuyển sang SV2</button>` : `<button class="btn sm" data-wh="${b.id}" data-t="main">Trả về bản chính</button>`}
          <a class="btn sm" href="https://t.me/${esc(b.username)}?startgroup=1&admin=delete_messages+restrict_members+pin_messages+invite_users" target="_blank" rel="noopener">➕ Thêm vào nhóm</a>
          <button class="btn sm" data-tog="${b.id}">${b.enabled ? 'Tắt' : 'Bật'}</button><button class="btn sm bad" data-del="${b.id}">Xoá</button></div></div>`).join('') || '<div class="empty">Chưa có bot</div>'}</div>
      <div class="sec-t"><h2>Thêm bot</h2></div>
      <form class="card pad stack" id="add">${fld('Token bot (lấy từ @BotFather)', '<input class="in" name="token" placeholder="123456:ABC-DEF…" required>')}
        <div class="hint">Nhớ tắt Privacy Mode trong @BotFather (Bot Settings → Group Privacy → Turn off) để bot đọc được tin nhắn và tính điểm.</div><button class="btn pri">Thêm bot</button></form>
      <div class="note info" style="margin-top:12px">ℹ️ Mỗi bot chỉ chạy ở 1 bản tại 1 thời điểm. SV2 và bản chính dùng chung dữ liệu, nên chuyển qua lại không mất gì. Khi đã chuyển sang SV2, đổi cron sang <code>sv2/cron.php</code>.</div>`,
      mount: (r) => {
        r.onclick = async (e) => {
          const w = e.target.closest('[data-wh]'), t = e.target.closest('[data-tog]'), dl = e.target.closest('[data-del]');
          if (w) busy(w, async () => { await api('bots/webhook', { id: +w.dataset.wh, target: w.dataset.t }); toast(w.dataset.t === 'sv2' ? 'Bot đã chạy trên SV2' : 'Đã trả bot về bản chính'); render(); });
          if (t) busy(t, async () => { await api('bots/toggle', { id: +t.dataset.tog }); render(); });
          if (dl && await ask('Xoá bot này khỏi web?', 'Xoá', true)) busy(dl, async () => { await api('bots/delete', { id: +dl.dataset.del }); render(); });
        };
        $('#add', r).onsubmit = (e) => { e.preventDefault(); busy(e.target.querySelector('button'), async () => { const x = await api('bots/add', { token: e.target.token.value.trim() }); toast(x.warning ? 'Đã thêm, nhưng: ' + x.warning : 'Đã thêm bot', !!x.warning); render(); }); };
      } };
  });

  // ---------- Duyệt thành viên ----------
  route(/^\/requests$/, async () => {
    const d = await api('requests');
    return { title: 'Duyệt thành viên', back: '/more', body: `
      <p class="small muted">Yêu cầu tham gia khi nhóm bật “Phê duyệt thành viên mới”. Bật Chống raid để bot tự duyệt lúc bình thường.</p>
      ${d.requests.length ? `<div class="row" style="margin-bottom:10px"><label class="row small grow"><input type="checkbox" id="all"> Chọn tất cả</label><button class="btn sm" data-d="0">Từ chối</button><button class="btn pri sm" data-d="1">Duyệt</button></div>` : ''}
      <div class="card list">${d.requests.map((x) => `<label class="item"><input type="checkbox" value="${x.id}">${av(x.name, x.tg_user_id)}<div class="grow"><div class="t">${esc(x.name)}</div>
        <div class="xs muted">${x.username ? '@' + esc(x.username) + ' · ' : ''}${esc(x.title)} · ${ago(+x.created_at)}</div>${x.bio ? `<div class="xs">${esc(x.bio)}</div>` : ''}</div></label>`).join('') || '<div class="empty">Không có yêu cầu nào đang chờ</div>'}</div>`,
      mount: (r) => {
        const all = $('#all', r);
        if (all) all.onchange = () => $$('.list input', r).forEach((x) => { x.checked = all.checked; });
        $$('[data-d]', r).forEach((b) => { b.onclick = () => busy(b, async () => {
          const ids = $$('.list input', r).filter((x) => x.checked).map((x) => +x.value);
          if (!ids.length) return toast('Chọn ít nhất 1 người', true);
          const x = await api('requests/decide', { ids, approve: b.dataset.d === '1' });
          toast('Đã xử lý ' + x.done + ' yêu cầu'); render();
        }); });
      } };
  });

  // ---------- Nhắn riêng ----------
  route(/^\/dm$/, async () => {
    const [d, gs] = await Promise.all([api('dm'), groupList()]);
    const st = { sending: ['pri', 'Đang gửi'], done: ['ok', 'Xong'], cancelled: ['', 'Đã huỷ'] };
    return { title: 'Nhắn riêng thành viên', back: '/more', body: `
      <div class="note info">Bot chỉ nhắn riêng được cho người đã từng nhắn / bấm Start với bot${d.bot ? ' @' + esc(d.bot) : ''} (hiện có <b>${num(d.started)}</b> người). Gửi ~25 tin/giây qua cron.</div>
      <form class="card pad stack" id="f" style="margin-top:12px"><div class="f"><span>Thành viên của nhóm</span><div class="chips wrap" id="gs">${gs.filter((g) => g.active).map((g) => `<label class="chip"><input type="checkbox" hidden value="${g.id}">${esc(g.title)}</label>`).join('')}</div></div>
        <div class="small" id="cnt">Chọn nhóm để xem số người nhận</div>
        ${fld('Nội dung', '<textarea class="in" name="text" rows="5" placeholder="Hỗ trợ <b>đậm</b>, <i>nghiêng</i>, <a href>link</a>"></textarea>')}<button class="btn pri">Gửi</button></form>
      <div class="sec-t"><h2>Đã gửi</h2></div>
      <div class="card list">${d.jobs.map((j) => `<div class="pad"><div class="row"><div class="grow small">${esc(String(j.text).replace(/<[^>]+>/g, '').slice(0, 80))}</div><span class="tag ${st[j.status]?.[0] || ''}">${st[j.status]?.[1] || j.status}</span></div>
        <div class="xs muted">${dt(+j.created_at)} · ✅ ${j.sent}/${j.total}${+j.failed ? ' · ❌ ' + j.failed : ''}${j.status === 'sending' ? ` · <a href="#" data-cancel="${j.id}">Huỷ</a>` : ''}</div></div>`).join('') || '<div class="empty">Chưa gửi lần nào</div>'}</div>`,
      mount: (r) => {
        const f = $('#f', r);
        const sel = () => $$('#gs input', r).filter((x) => x.checked).map((x) => +x.value);
        $('#gs', r).onchange = async (e) => {
          e.target.parentElement.classList.toggle('on', e.target.checked);
          const ids = sel();
          if (!ids.length) { $('#cnt', r).textContent = 'Chọn nhóm để xem số người nhận'; return; }
          const x = await api('dm', undefined, { 'group_ids[]': ids }).catch(fail);
          if (x) $('#cnt', r).innerHTML = `📨 Sẽ gửi tới <b>${num(x.count)}</b> người`;
        };
        f.onsubmit = (e) => { e.preventDefault(); busy(f.querySelector('button'), async () => { await api('dm/create', { group_ids: sel(), text: f.text.value }); toast('Đã xếp hàng gửi'); render(); }); };
        r.addEventListener('click', (e) => { const c = e.target.closest('[data-cancel]'); if (c) { e.preventDefault(); api('dm/cancel', { id: +c.dataset.cancel }).then(render).catch(fail); } });
        if (d.jobs.some((j) => j.status === 'sending')) ST.timers.push(setInterval(() => { if (!document.hidden && !$('.ov')) render(); }, 8000));
      } };
  });

  // ---------- Hệ thống ----------
  route(/^\/system$/, async () => {
    const d = await api('system');
    return { title: 'Hệ thống', back: '/more', body: `<div class="stack">
      <form class="card pad stack" id="site"><h2>Website</h2>${fld('Tên hiển thị', `<input class="in" name="site_name" value="${esc(d.site_name)}">`)}
        ${fld('Địa chỉ web (bản chính)', `<input class="in" name="site_url" value="${esc(d.site_url || '')}" placeholder="https://tenmien.com">`, 'SV2 chạy ở: <code>' + esc(d.sv2_url) + '</code>. Webhook cần HTTPS.')}<button class="btn pri">Lưu</button></form>
      <div class="card pad stack"><h2>Cron (mỗi 1 phút)</h2>
        <div class="${now() - d.cron_last > 600 ? 'note' : 'note info'}">${d.cron_last ? 'Chạy lần cuối: ' + dt(d.cron_last) + ' (' + ago(d.cron_last) + ')' : 'Chưa chạy lần nào'}</div>
        <div class="small">aaPanel → Cron → Shell Script, chu kỳ 1 phút:</div><span class="code">${esc(d.cron)}</span>
        <div class="small">Hoặc kiểu Access URL:</div><span class="code">${esc(d.cron_url)}</span>
        <div class="hint">Khi bot đã chuyển sang SV2: dùng cron này thay cho cron của bản chính (không chạy cả hai).</div></div>
      <div class="card pad stack"><h2>Tài khoản quản trị</h2>
        <div class="list">${d.admins.map((a) => `<div class="row" style="padding:8px 0"><div class="grow"><b>${esc(a.username)}</b><div class="xs muted">Đăng nhập: ${a.last_login ? dt(+a.last_login) : '—'}</div></div>${+a.id === d.me ? '<span class="tag pri">Bạn</span>' : `<button class="btn sm bad" data-rm="${a.id}">Gỡ</button>`}</div>`).join('')}</div>
        <form class="row wrap" id="adm"><input class="in grow" name="username" placeholder="Tên đăng nhập" style="min-width:130px"><input class="in grow" name="password" type="password" placeholder="Mật khẩu" style="min-width:130px"><button class="btn">Thêm</button></form></div>
      <form class="card pad stack" id="pw"><h2>Đổi mật khẩu</h2><input class="in" name="current" type="password" placeholder="Mật khẩu hiện tại"><input class="in" name="new" type="password" placeholder="Mật khẩu mới"><button class="btn">Đổi mật khẩu</button></form>
      <div class="card pad row wrap"><span class="grow small muted">SV2 v${esc(d.version)} · PHP ${esc(d.php)} · ${esc(d.db)} · GD ${d.gd ? '✓' : '✗'}</span><button class="btn bad" id="out">Đăng xuất</button></div></div>`,
      mount: (r) => {
        $('#site', r).onsubmit = (e) => { e.preventDefault(); busy(e.target.querySelector('button'), async () => { await api('system/save', Object.fromEntries(new FormData(e.target))); toast('Đã lưu'); render(); }); };
        $('#adm', r).onsubmit = (e) => { e.preventDefault(); busy(e.target.querySelector('button'), async () => { await api('admins/add', Object.fromEntries(new FormData(e.target))); toast('Đã thêm'); render(); }); };
        $('#pw', r).onsubmit = (e) => { e.preventDefault(); busy(e.target.querySelector('button'), async () => { await api('account/password', Object.fromEntries(new FormData(e.target))); toast('Đã đổi mật khẩu'); e.target.reset(); }); };
        r.addEventListener('click', async (e) => { const b = e.target.closest('[data-rm]'); if (b && await ask('Gỡ quyền quản trị của tài khoản này?', 'Gỡ', true)) busy(b, async () => { await api('admins/remove', { id: +b.dataset.rm }); render(); }); });
        $('#out', r).onclick = () => busy(null, async () => { await api('logout', {}); ST.user = null; go('/login'); });
      } };
  });

  // ---------- Khởi động ----------
  (async () => {
    try {
      const s = await api('status');
      ST.csrf = s.csrf; ST.user = s.user; ST.site = s.site_name;
      if (!s.installed) location.hash = '#/install';
    } catch (e) { fail(e); }
    render();
  })();
  void _bindLogs;
})();
