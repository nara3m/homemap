'use strict';
const app = document.getElementById('app'), dlg = document.getElementById('dlg'), toastBox = document.getElementById('toast');
const S = { user: null, apts: [], aid: null, tab: 'home', editing: false, sel: null, place: null, query: '' };

// ---------- theme: dark unless this browser chose light ----------
function setTheme(t) {
  document.documentElement.dataset.theme = t;
  try { localStorage.setItem('theme', t); } catch { /* storage blocked: the choice lasts until reload */ }
}
try { document.documentElement.dataset.theme = localStorage.getItem('theme') === 'light' ? 'light' : 'dark'; } catch { /* stays dark */ }
function themeButton() {
  const light = () => document.documentElement.dataset.theme === 'light';
  const label = () => light() ? 'Dark theme' : 'Light theme';
  const icon = () => light() ? '☾' : '☀';
  const b = h('button', { type: 'button', 'aria-label': label(), title: label(), onclick: () => {
    setTheme(light() ? 'dark' : 'light');
    b.textContent = icon(); b.title = label(); b.setAttribute('aria-label', label());
  } }, icon());
  return b;
}

// ---------- helpers ----------
function h(tag, attrs, ...kids) {
  const svg = ['svg', 'rect', 'text', 'line', 'g'].includes(tag);
  const el = svg ? document.createElementNS('http://www.w3.org/2000/svg', tag) : document.createElement(tag);
  for (const [k, v] of Object.entries(attrs || {})) {
    if (v === undefined || v === null || v === false) continue;
    if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
    else if (k === 'value' || k === 'checked') el[k] = v;
    else el.setAttribute(k, v === true ? '' : v);
  }
  for (const c of kids.flat(3)) if (c !== null && c !== undefined && c !== false) el.append(c);
  return el;
}
const uid = () => Array.from(crypto.getRandomValues(new Uint8Array(6)), b => b.toString(16).padStart(2, '0')).join('');
const round = n => Math.round(n * 10) / 10;
const clamp = (n, lo, hi) => Math.min(Math.max(n, lo), hi);
let toastTimer;
function toast(msg) { toastBox.textContent = msg; toastBox.hidden = false; clearTimeout(toastTimer); toastTimer = setTimeout(() => toastBox.hidden = true, 4000); }

async function api(action, body, query = '') {
  // The public demo site has no server: demo.js answers instead.
  if (window.DEMO) return structuredClone(await window.DEMO(action, body, new URLSearchParams(query)));
  const res = await fetch(`api.php?a=${action}${query}`, body
    ? { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'homemap' }, body: JSON.stringify(body) }
    : {});
  let data;
  try { data = await res.json(); } catch { throw new Error('The server gave an unreadable answer.'); }
  if (!res.ok) {
    if (res.status === 401 && action !== 'login' && S.user) { S.user = null; dlg.close(); renderLogin(false); }
    const e = new Error(data.error || 'Request failed'); e.status = res.status; throw e;
  }
  return data;
}
const run = fn => async (...a) => { try { await fn(...a); } catch (e) { toast(e.message); } };

// Small form in a dialog. fields: {key,label,type,value,options}
function ask(title, fields, onOk, okLabel = 'Save') {
  const inputs = {};
  const rows = fields.map(f => {
    let el;
    if (f.type === 'select') el = h('select', {}, f.options.map(([v, t]) => h('option', { value: v }, t)));
    else el = h('input', { type: f.type || 'text', step: f.type === 'number' ? 'any' : null, autocomplete: f.type === 'password' ? 'new-password' : 'off', maxlength: f.key === 'note' ? 500 : f.type ? null : 100 });
    if (f.type === 'checkbox') el.checked = !!f.value; else el.value = f.value ?? '';
    inputs[f.key] = el;
    return f.type === 'checkbox' ? h('label', { class: 'check' }, el, f.label) : h('label', {}, f.label, el);
  });
  const form = h('form', {
    onsubmit: run(async e => {
      e.preventDefault();
      const v = {};
      for (const f of fields) v[f.key] = f.type === 'checkbox' ? inputs[f.key].checked : f.type === 'number' ? Number(inputs[f.key].value) : inputs[f.key].value.trim();
      await onOk(v);
      dlg.close();
    })
  }, h('h3', {}, title), rows,
    h('div', { class: 'row' }, h('button', { class: 'primary' }, okLabel), h('button', { type: 'button', onclick: () => dlg.close() }, 'Cancel')));
  dlg.replaceChildren(form);
  dlg.showModal();
}
function required(v, what = 'a name') { if (!v) throw new Error(`Please enter ${what}.`); return v.slice(0, 100); }

// ---------- data ----------
const apt = () => S.apts.find(a => a.id === S.aid);
const canEdit = () => apt() && apt().role !== 'view';
const boxesAndItems = sec => sec.items.length + sec.boxes.reduce((n, b) => n + b.items.length, 0);
const shelfCount = s => s.levels.reduce((n, l) => n + l.sections.reduce((m, sec) => m + boxesAndItems(sec), 0), 0);

function roomOf(d, s) {
  const cx = s.x + s.w / 2, cy = s.y + s.h / 2;
  return d.rooms.find(r => cx >= r.x && cx <= r.x + r.w && cy >= r.y && cy <= r.y + r.h);
}
function whereIs(d, s) {
  const r = roomOf(d, s), area = r || { x: 0, y: 0, w: d.width, h: d.depth };
  const names = d.compass ? ['west', 'east', 'north', 'south'] : ['left', 'right', 'top', 'bottom'];
  const gaps = [s.x - area.x, area.x + area.w - s.x - s.w, s.y - area.y, area.y + area.h - s.y - s.h];
  const i = gaps.indexOf(Math.min(...gaps));
  let side = gaps[i] > 0.5 ? 'middle of the room' : `${names[i]} wall`;
  if (gaps[i] <= 0.5) {
    const along = i < 2 ? (s.y + s.h / 2 - area.y) / area.h : (s.x + s.w / 2 - area.x) / area.w;
    const ends = i < 2 ? [names[2], names[3]] : [names[0], names[1]];
    side += along < 0.34 ? `, ${ends[0]} end` : along > 0.66 ? `, ${ends[1]} end` : ', centre';
  }
  return `${r ? r.name : 'Outside rooms'}, ${side}`;
}
// Every place that can hold items: a level section or a box.
function places(d) {
  const out = [];
  for (const s of d.shelves) for (const l of s.levels) for (const sec of l.sections) {
    const label = [s.name, l.name, l.sections.length > 1 ? sec.name : null].filter(Boolean).join(' › ');
    out.push({ id: sec.id, shelf: s, level: l, section: sec, target: sec, label });
    for (const b of sec.boxes) out.push({ id: b.id, shelf: s, level: l, section: sec, box: b, target: b, label: `${label} › ${b.name}` });
  }
  return out;
}
const findPlace = (d, id) => places(d).find(p => p.id === id);
const newSection = n => ({ id: uid(), name: `Section ${n}`, items: [], boxes: [] });
const newLevel = n => ({ id: uid(), name: `Level ${n}`, sections: [newSection(1)] });

// Apply a change and save it. If someone else saved first, reload and apply it again.
let queue = Promise.resolve();
function change(message, fn) {
  const id = S.aid;
  const job = queue.then(async () => {
    for (let attempt = 0; attempt < 3; attempt++) {
      const a = S.apts.find(x => x.id === id);
      if (!a) throw new Error('This apartment is no longer available.');
      const data = structuredClone(a.data);
      if (fn(data) === false) { render(); throw new Error('That was changed or removed by someone else.'); }
      try {
        a.sha = (await api('save', { id, sha: a.sha, data, message })).sha;
        a.data = data; render(); return;
      } catch (e) {
        if (e.status !== 409) { render(); throw e; }
        await reload();
      }
    }
    throw new Error('Could not save. Please try again.');
  });
  queue = job.catch(() => {});
  return job;
}
async function reload() {
  S.apts = await api('load');
  S.apts.sort((a, b) => a.data.name.localeCompare(b.data.name));
  if (!apt()) { S.aid = S.apts[0]?.id ?? null; S.sel = S.place = null; }
}

// ---------- sign in ----------
function renderLogin(setup) {
  const u = h('input', { autocomplete: 'username', required: true, autocapitalize: 'none' });
  const p = h('input', { type: 'password', autocomplete: setup ? 'new-password' : 'current-password', required: true });
  const k = setup ? h('input', { type: 'password', required: true }) : null;
  const code = h('input', { autocomplete: 'one-time-code', autocapitalize: 'none' });
  const codeRow = h('label', { hidden: true }, 'Code from your authenticator app, or a recovery code ', code);
  app.replaceChildren(h('form', {
    class: 'card narrow', onsubmit: run(async e => {
      e.preventDefault();
      const r = await api(setup ? 'setup' : 'login', { username: u.value.trim().toLowerCase(), password: p.value, setupKey: k?.value, code: code.value.trim() });
      if (r.needCode) { codeRow.hidden = false; code.focus(); return; }
      await boot();
    })
  }, h('h2', {}, setup ? 'Create the first admin' : 'Home Map'),
    setup ? h('label', {}, 'Setup key from config.php ', k) : null,
    h('label', {}, 'Username ', u), h('label', {}, setup ? 'Password (10+ characters) ' : 'Password ', p), codeRow,
    h('button', { class: 'primary' }, setup ? 'Create admin' : 'Sign in'), themeButton()));
}

async function boot() {
  const st = await api('status');
  S.user = st.user;
  S.loginDaysLeft = st.loginDaysLeft ?? null;
  if (!S.user) return renderLogin(st.setupNeeded);
  S.tab = 'home'; S.sel = S.place = null; S.editing = false; S.query = '';
  if (S.user.mustEnroll) return renderEnroll();
  await reload();
  render();
}

// ---------- two-factor sign-in ----------
function renderEnroll() {
  app.replaceChildren(h('div', { class: 'card narrow' }, h('h2', {}, 'Protect your admin account'),
    h('p', {}, 'Admins need a second factor. Install an authenticator app on your phone first.'),
    h('button', { class: 'primary', onclick: startTwoFactor }, 'Set up two-factor sign-in'),
    h('button', { onclick: run(async () => { await api('logout', {}); S.user = null; await boot(); }) }, 'Sign out')));
}
function startTwoFactor() {
  const replace = S.user.twoFactor;
  ask(replace ? 'Move two-factor sign-in to a new phone' : 'Set up two-factor sign-in', [{ key: 'password', label: 'Your password', type: 'password' },
    ...(replace ? [{ key: 'code', label: 'Code from your old authenticator, or a recovery code' }] : [])], async v => {
    const r = await api('totp_start', v);
    setTimeout(() => ask('Add this key to your authenticator app', [
      { key: 'secret', label: 'Key (type "time based")', value: r.secret.match(/.{1,4}/g).join(' ') },
      { key: 'code', label: 'Then enter the 6-digit code it shows' }
    ], async w => {
      const done = await api('totp_enable', { code: w.code.replace(/\s/g, '') });
      setTimeout(() => showRecovery(done.recovery));
    }, 'Turn on'));
    setTimeout(() => dlg.querySelector('form h3')?.after(h('p', {}, h('a', { href: r.uri }, 'Open in authenticator app (on this phone)'))));
  }, 'Continue');
}
function showRecovery(codes) {
  dlg.replaceChildren(h('div', {}, h('h3', {}, 'Recovery codes'),
    h('p', {}, 'Save these in your password manager. Each works once if you lose your phone. They are shown only now.'),
    h('pre', { id: 'recovery' }, codes.join('\n')),
    h('button', { class: 'primary', onclick: run(async () => { dlg.close(); await boot(); }) }, 'I saved them')));
  dlg.showModal();
}

// ---------- layout ----------
let main;
function render() {
  if (!S.user) return;
  const tab = (id, label) => h('button', { class: S.tab === id ? 'on' : '', onclick: () => { S.tab = id; render(); } }, label);
  const search = h('input', { type: 'search', placeholder: 'Find an item or box…', value: S.query, 'aria-label': 'Search', oninput: e => { S.query = e.target.value; renderMain(); } });
  main = h('main', {});
  const days = S.loginDaysLeft;
  const warn = S.user.admin && days !== null && days <= 30
    ? h('div', { class: 'warn' }, days > 0 ? `Log in to the alwaysdata admin panel within ${days} days, then record it on the Admin page.` : 'The alwaysdata login is overdue. Log in to the admin panel now.') : null;
  app.replaceChildren(h('header', {},
    S.apts.length ? h('select', { 'aria-label': 'Apartment', onchange: e => { S.aid = e.target.value; S.sel = S.place = null; render(); } },
      S.apts.map(a => h('option', { value: a.id, selected: a.id === S.aid }, a.data.name))) : null,
    h('div', { class: 'grow' }, search),
    tab('home', 'Home'), apt() ? tab('history', 'History') : null, S.user.admin ? tab('users', 'Users') : null, S.user.admin ? tab('admin', 'Admin') : null, tab('account', S.user.username), themeButton()
  ), warn || '', main);
  renderMain();
}
function renderMain() {
  if (S.query.trim()) return renderSearch();
  ({ home: renderHome, history: renderHistory, users: renderUsers, admin: renderAdmin, account: renderAccount })[S.tab]();
}

function aptForm(existing) {
  const d = existing?.data;
  ask(existing ? 'Apartment settings' : 'New apartment', [
    { key: 'name', label: 'Name', value: d?.name },
    { key: 'width', label: 'Width, left to right (metres)', type: 'number', value: d?.width ?? 10 },
    { key: 'depth', label: 'Depth, top to bottom (metres)', type: 'number', value: d?.depth ?? 8 },
    { key: 'compass', label: 'Top of the plan is north (name walls by compass)', type: 'checkbox', value: d?.compass }
  ], async v => {
    required(v.name);
    if (!(v.width >= 2 && v.width <= 50 && v.depth >= 2 && v.depth <= 50)) throw new Error('Use sizes from 2 to 50 metres.');
    if (existing) return change('Change apartment settings', x => { Object.assign(x, v); });
    const { id } = await api('create', { data: { ...v, rooms: [], shelves: [] }, message: `Create apartment ${v.name}` });
    S.aid = id; S.editing = true; S.sel = null; S.tab = 'home';
    await reload(); render();
  });
}

function renderHome() {
  if (!apt()) {
    main.replaceChildren(h('div', { class: 'card narrow' }, h('h2', {}, 'No apartment yet'),
      S.user.admin ? h('button', { class: 'primary', onclick: () => aptForm() }, 'Add an apartment')
        : h('p', {}, 'Ask an admin to give you access.')));
    return;
  }
  const d = apt().data;
  if (!canEdit()) S.editing = false;
  const bar = h('div', { class: 'row' },
    canEdit() ? h('button', { class: S.editing ? 'on' : '', onclick: () => { S.editing = !S.editing; S.sel = S.place = null; render(); } }, S.editing ? 'Done building' : 'Edit layout') : null,
    S.editing ? [
      h('button', { onclick: () => addThing('room') }, '+ Room'),
      h('button', { onclick: () => addThing('shelf') }, '+ Shelf'),
      h('button', { onclick: () => aptForm(apt()) }, 'Apartment size'),
    ] : null,
    S.user.admin ? [
      h('button', { onclick: () => aptForm() }, '+ Apartment'),
      S.editing ? h('button', { class: 'danger', onclick: run(deleteApt) }, 'Delete apartment') : null
    ] : null);
  main.replaceChildren(h('div', { class: 'split' },
    h('section', { class: 'card' }, bar, floorPlan(d),
      h('p', { class: 'muted' }, `${d.width} × ${d.depth} m. ` + (S.editing ? 'Drag to move. Drag the dot to resize.' : 'Tap a shelf to open it.'))),
    h('section', { class: 'card' }, sidePanel(d))));
}
function deleteApt() {
  const id = S.aid;
  ask(`Delete "${apt().data.name}" and everything in it?`, [{ key: 'password', label: 'Your password', type: 'password' }], async v => {
    await api('delete', { id, password: v.password });
    S.aid = null; S.editing = false; await reload(); render();
  }, 'Delete');
}

function addThing(kind) {
  const id = uid();
  const fields = [{ key: 'name', label: kind === 'room' ? 'Room name' : 'Shelf name' }];
  const d = apt().data;
  if (kind === 'shelf') {
    fields.push({ key: 'room', label: 'In room', type: 'select', value: d.rooms[0]?.id ?? '', options: d.rooms.map(r => [r.id, r.name]).concat([['', 'No room']]) });
    fields.push({ key: 'levels', label: 'Number of levels', type: 'number', value: 4 });
  }
  ask(kind === 'room' ? 'New room' : 'New shelf', fields, async v => {
    required(v.name);
    await change(`Add ${kind} ${v.name}`, x => {
      if (kind === 'room') x.rooms.push({ id, name: v.name, x: 0, y: 0, w: Math.min(3, x.width), h: Math.min(3, x.depth) });
      else {
        const r = x.rooms.find(q => q.id === v.room) || { x: 0, y: 0 };
        const n = clamp(Math.round(v.levels) || 1, 1, 20);
        x.shelves.push({ id, name: v.name, x: r.x, y: r.y, w: Math.min(1.2, x.width), h: 0.4, levels: Array.from({ length: n }, (_, i) => newLevel(i + 1)) });
      }
    });
    S.sel = id; render();
  });
}

// ---------- floor plan ----------
function floorPlan(d) {
  const svg = h('svg', { class: `plan${S.editing ? ' editing' : ''}`, viewBox: `-0.3 -0.3 ${d.width + 0.6} ${d.depth + 0.6}`, role: 'img', 'aria-label': `Floor plan of ${d.name}` });
  const fs = Math.max(d.width, d.depth) / (window.innerWidth < 600 ? 30 : 42); // larger text on phones
  svg.append(h('rect', { class: 'flat', x: 0, y: 0, width: d.width, height: d.depth }));
  const draw = (o, kind) => {
    const rect = h('rect', { class: `${kind}${S.sel === o.id ? ' sel' : ''}`, x: o.x, y: o.y, width: o.w, height: o.h, rx: 0.04, 'data-id': o.id });
    const label = h('text', { 'font-size': fs, x: o.x + (kind === 'room' ? 0.12 : o.w / 2), y: o.y + (kind === 'room' ? fs + 0.08 : o.h / 2 + fs / 3), 'text-anchor': kind === 'room' ? 'start' : 'middle' },
      kind === 'shelf' && !S.editing ? `${o.name} (${shelfCount(o)})` : o.name);
    // Thin shelves are hard to hit with a finger, so they get a larger invisible area.
    const min = Math.max(d.width, d.depth) / 12;
    const grab = kind === 'shelf' ? h('rect', { class: 'grab', x: o.x - Math.max(0, min - o.w) / 2, y: o.y - Math.max(0, min - o.h) / 2, width: Math.max(o.w, min), height: Math.max(o.h, min) }) : null;
    if (grab) svg.append(grab);
    svg.append(rect, label);
    if (!S.editing) {
      if (kind === 'shelf') {
        rect.setAttribute('tabindex', '0');
        const open = () => { S.sel = o.id; S.place = null; render(); };
        rect.addEventListener('click', open);
        grab.addEventListener('click', open);
        rect.addEventListener('keydown', e => { if (e.key === 'Enter') open(); });
      }
      return;
    }
    let handle = null, handleGrab = null;
    if (S.sel === o.id) { handle = h('rect', { class: 'handle', x: o.x + o.w - 0.15, y: o.y + o.h - 0.15, width: 0.3, height: 0.3, rx: 0.15 }); svg.append(handle);
      // Extends outwards from the corner, so it does not cover a small shelf.
      handleGrab = h('rect', { class: 'grab', x: o.x + o.w - 0.15, y: o.y + o.h - 0.15, width: min, height: min });
      svg.append(handleGrab);
    }
    for (const [el, resize] of [[rect, false], [grab, false], [handle, true], [handleGrab, true]]) if (el) el.addEventListener('pointerdown', e => drag(e, svg, o, kind, resize, rect, label, handle));
  };
  d.rooms.forEach(r => draw(r, 'room'));
  d.shelves.forEach(s => draw(s, 'shelf'));
  if (d.compass) svg.append(h('text', { 'font-size': fs, x: d.width / 2, y: -0.07, 'text-anchor': 'middle' }, 'N'));
  return svg;
}
function drag(e, svg, o, kind, resize, rect, label, handle) {
  e.preventDefault();
  const toPlan = ev => new DOMPoint(ev.clientX, ev.clientY).matrixTransform(svg.getScreenCTM().inverse());
  const d = apt().data, from = toPlan(e), next = { x: o.x, y: o.y, w: o.w, h: o.h };
  svg.setPointerCapture(e.pointerId);
  const move = ev => {
    const p = toPlan(ev), dx = p.x - from.x, dy = p.y - from.y;
    if (resize) { next.w = round(clamp(o.w + dx, 0.2, d.width - o.x)); next.h = round(clamp(o.h + dy, 0.2, d.depth - o.y)); }
    else { next.x = round(clamp(o.x + dx, 0, Math.max(0, d.width - o.w))); next.y = round(clamp(o.y + dy, 0, Math.max(0, d.depth - o.h))); }
    for (const [k, v] of [['x', next.x], ['y', next.y], ['width', next.w], ['height', next.h]]) rect.setAttribute(k, v);
    if (handle) { handle.setAttribute('x', next.x + next.w - 0.15); handle.setAttribute('y', next.y + next.h - 0.15); }
    label.setAttribute('visibility', 'hidden');
  };
  const up = run(async () => {
    svg.removeEventListener('pointermove', move); svg.removeEventListener('pointerup', up); svg.removeEventListener('pointercancel', up);
    S.sel = o.id;
    if (['x', 'y', 'w', 'h'].every(k => next[k] === o[k])) return render();
    await change(`${resize ? 'Resize' : 'Move'} ${kind} ${o.name}`, x => {
      const list = kind === 'room' ? x.rooms : x.shelves, t = list.find(q => q.id === o.id);
      if (!t) return false;
      // Moving a room takes its shelves with it.
      if (kind === 'room' && !resize) for (const s of x.shelves.filter(s => roomOf(x, s)?.id === t.id)) {
        s.x = round(clamp(s.x + next.x - t.x, 0, Math.max(0, x.width - s.w))); s.y = round(clamp(s.y + next.y - t.y, 0, Math.max(0, x.depth - s.h)));
      }
      Object.assign(t, next);
    });
  });
  svg.addEventListener('pointermove', move); svg.addEventListener('pointerup', up); svg.addEventListener('pointercancel', up);
}

// ---------- side panel ----------
function sidePanel(d) {
  const shelf = d.shelves.find(s => s.id === S.sel);
  const room = d.rooms.find(r => r.id === S.sel);
  if (S.editing && (shelf || room)) return editPanel(d, shelf || room, shelf ? 'shelf' : 'room');
  if (!S.editing && shelf) return shelfView(d, shelf);
  return [h('h2', {}, 'Shelves'), d.shelves.length ? h('ul', { class: 'list' }, d.shelves.map(s => h('li', {},
    h('div', {}, h('b', {}, s.name), h('div', { class: 'muted' }, whereIs(d, s))),
    h('button', { class: 'small', onclick: () => { S.sel = s.id; S.place = null; render(); } }, S.editing ? 'Edit' : 'Open'))))
    : h('p', { class: 'muted' }, canEdit() ? 'Press "Edit layout", add your rooms, then add shelves.' : 'No shelves yet.')];
}

function editPanel(d, o, kind) {
  const list = x => kind === 'shelf' ? x.shelves : x.rooms;
  const edit = () => ask(`Edit ${kind}`, [
    { key: 'name', label: 'Name', value: o.name },
    { key: 'x', label: 'Distance from left (m)', type: 'number', value: o.x }, { key: 'y', label: 'Distance from top (m)', type: 'number', value: o.y },
    { key: 'w', label: 'Width (m)', type: 'number', value: o.w }, { key: 'h', label: 'Depth (m)', type: 'number', value: o.h }
  ], async v => {
    required(v.name);
    if (!(v.w >= 0.1 && v.h >= 0.1 && v.x >= 0 && v.y >= 0)) throw new Error('Sizes must be at least 0.1 m.');
    await change(`Edit ${kind} ${v.name}`, x => { const t = list(x).find(q => q.id === o.id); if (!t) return false; Object.assign(t, v); });
  });
  const remove = run(async () => {
    const n = kind === 'shelf' ? shelfCount(o) : 0;
    if (!confirm(`Delete ${kind} "${o.name}"${n ? ` and its ${n} items` : ''}?`)) return;
    await change(`Delete ${kind} ${o.name}`, x => { const l = list(x), i = l.findIndex(q => q.id === o.id); if (i < 0) return false; l.splice(i, 1); });
    S.sel = null; render();
  });
  return [h('h2', {}, o.name), kind === 'shelf' ? h('p', { class: 'muted' }, whereIs(d, o)) : null,
    h('div', { class: 'row' }, h('button', { onclick: edit }, 'Name and size'),
      kind === 'shelf' ? h('button', { onclick: () => { const t = o.w; change(`Turn shelf ${o.name}`, x => { const s = x.shelves.find(q => q.id === o.id); if (!s) return false; s.w = s.h; s.h = t; }).catch(e => toast(e.message)); } }, 'Turn 90°') : null,
      h('button', { class: 'danger', onclick: remove }, 'Delete')),
    kind === 'shelf' ? levelEditor(o) : null];
}

function levelEditor(s) {
  const inShelf = (x, fn) => { const t = x.shelves.find(q => q.id === s.id); return t ? fn(t) : false; };
  const inLevel = (x, lid, fn) => inShelf(x, t => { const l = t.levels.find(q => q.id === lid); return l ? fn(l, t) : false; });
  const rename = (title, old, apply) => ask(title, [{ key: 'name', label: 'Name', value: old }], async v => { required(v.name); await apply(v.name); });
  const addLevel = run(() => change(`Add level to ${s.name}`, x => inShelf(x, t => { t.levels.push(newLevel(t.levels.length + 1)); })));
  return [h('h3', {}, 'Levels, top to bottom'), h('ul', { class: 'list' }, s.levels.map(l => h('li', {}, h('div', {},
    h('div', { class: 'row' }, h('b', {}, l.name),
      h('button', { class: 'small', onclick: () => rename('Rename level', l.name, n => change(`Rename level to ${n}`, x => inLevel(x, l.id, q => { q.name = n; }))) }, 'Rename'),
      h('button', { class: 'small', onclick: run(() => change(`Add section to ${s.name} › ${l.name}`, x => inLevel(x, l.id, q => { q.sections.push(newSection(q.sections.length + 1)); }))) }, '+ Section'),
      h('button', {
        class: 'small danger', onclick: run(async () => {
          if (l.sections.some(boxesAndItems) || l.sections.some(q => q.boxes.length)) { if (!confirm(`"${l.name}" is not empty. Delete it with its contents?`)) return; }
          await change(`Delete ${s.name} › ${l.name}`, x => inLevel(x, l.id, (q, t) => { t.levels.splice(t.levels.indexOf(q), 1); }));
        })
      }, 'Delete')),
    l.sections.length > 1 ? l.sections.map(sec => h('div', { class: 'row' }, h('span', {}, sec.name),
      h('button', { class: 'small', onclick: () => rename('Rename section', sec.name, n => change(`Rename section to ${n}`, x => inLevel(x, l.id, q => { const t = q.sections.find(z => z.id === sec.id); if (!t) return false; t.name = n; }))) }, 'Rename'),
      h('button', {
        class: 'small danger', onclick: run(async () => {
          if ((sec.items.length || sec.boxes.length) && !confirm(`"${sec.name}" is not empty. Delete it with its contents?`)) return;
          await change(`Delete ${s.name} › ${l.name} › ${sec.name}`, x => inLevel(x, l.id, q => { const i = q.sections.findIndex(z => z.id === sec.id); if (i < 0) return false; q.sections.splice(i, 1); }));
        })
      }, 'Delete'))) : null)))),
    h('button', { onclick: addLevel }, '+ Level')];
}

// ---------- shelf front view ----------
function shelfView(d, s) {
  const pick = id => () => { S.place = id; render(); };
  const unit = h('div', { class: 'unit' }, s.levels.map(l => h('div', { class: 'level' }, h('b', {}, l.name),
    h('div', { class: 'sections' }, l.sections.map(sec => h('div', { class: 'section' },
      l.sections.length > 1 ? h('div', { class: 'muted' }, sec.name) : null,
      h('button', { class: `tile${S.place === sec.id ? ' sel' : ''}`, onclick: pick(sec.id) }, `Loose items (${sec.items.length})`),
      sec.boxes.map(b => h('button', { class: `tile box${S.place === b.id ? ' sel' : ''}`, onclick: pick(b.id) }, `📦 ${b.name} (${b.items.length})`)),
      canEdit() ? h('button', { class: 'tile muted', onclick: () => addBox(sec.id) }, '+ Box') : null))))));
  const p = S.place ? places(d).find(q => q.id === S.place && q.shelf.id === s.id) : null;
  return [h('div', { class: 'row' }, h('button', { class: 'small', onclick: () => { S.sel = S.place = null; render(); } }, '← All shelves')),
    h('h2', {}, s.name), h('p', { class: 'muted' }, whereIs(d, s)), unit,
    p ? itemList(d, p) : h('p', { class: 'muted' }, 'Tap a box or "Loose items" to see what is inside.')];
}
function addBox(secId) {
  const id = uid();
  ask('New box', [{ key: 'name', label: 'Box name or label' }], async v => {
    required(v.name);
    await change(`Add box ${v.name}`, x => { const p = findPlace(x, secId); if (!p) return false; p.section.boxes.push({ id, name: v.name, items: [] }); });
    S.place = id; render();
  });
}
function itemList(d, p) {
  const at = x => findPlace(x, p.id);
  const name = h('input', { placeholder: 'Item name', 'aria-label': 'Item name', required: true, maxlength: 100 });
  const qty = h('input', { type: 'number', min: 1, value: 1, 'aria-label': 'Quantity', size: 4 });
  const add = h('form', {
    class: 'row', onsubmit: run(async e => {
      e.preventDefault();
      const item = { id: uid(), name: name.value.trim(), qty: Math.max(1, Math.round(Number(qty.value)) || 1), note: '' };
      if (!item.name) return;
      await change(`Add "${item.name}" to ${p.label}`, x => { const q = at(x); if (!q) return false; q.target.items.push(item); });
      app.querySelector('form.row input')?.focus();
    })
  }, name, qty, h('button', { class: 'primary' }, 'Add'));
  const others = places(d).filter(q => q.id !== p.id);
  const editItem = it => ask('Edit item', [
    { key: 'name', label: 'Name', value: it.name }, { key: 'qty', label: 'Quantity', type: 'number', value: it.qty },
    { key: 'note', label: 'Note', value: it.note },
    { key: 'to', label: 'Place', type: 'select', value: p.id, options: [[p.id, p.label]].concat(others.map(q => [q.id, q.label])) }
  ], async v => {
    required(v.name);
    await change(v.to === p.id ? `Edit "${v.name}" in ${p.label}` : `Move "${v.name}" from ${p.label} to ${findPlace(d, v.to).label}`, x => {
      const from = at(x), to = findPlace(x, v.to), i = from?.target.items.findIndex(z => z.id === it.id);
      if (!from || !to || i < 0) return false;
      const [moved] = from.target.items.splice(i, 1);
      Object.assign(moved, { name: v.name, qty: Math.max(1, Math.round(v.qty) || 1), note: v.note });
      to.target.items.splice(v.to === p.id ? i : to.target.items.length, 0, moved);
    });
  });
  const removeItem = it => run(async () => {
    if (!confirm(`Remove "${it.name}"?`)) return;
    await change(`Remove "${it.name}" from ${p.label}`, x => { const q = at(x), i = q?.target.items.findIndex(z => z.id === it.id); if (!q || i < 0) return false; q.target.items.splice(i, 1); });
  });
  const boxTools = p.box && canEdit() ? h('div', { class: 'row' },
    h('button', {
      class: 'small', onclick: () => ask('Edit box', [
        { key: 'name', label: 'Name', value: p.box.name },
        { key: 'to', label: 'Where the box stands', type: 'select', value: p.section.id, options: places(d).filter(q => !q.box).map(q => [q.id, q.label]) }
      ], async v => {
        required(v.name);
        await change(`Edit box ${v.name}`, x => {
          const from = at(x), to = findPlace(x, v.to);
          if (!from || !to) return false;
          from.box.name = v.name;
          if (to.section.id !== from.section.id) { from.section.boxes.splice(from.section.boxes.indexOf(from.box), 1); to.section.boxes.push(from.box); }
        });
        S.sel = findPlace(apt().data, p.id).shelf.id; render();
      })
    }, 'Rename or move box'),
    h('button', {
      class: 'small danger', onclick: run(async () => {
        if (!confirm(`Delete box "${p.box.name}" with ${p.box.items.length} items?`)) return;
        await change(`Delete box ${p.box.name}`, x => { const q = at(x); if (!q) return false; q.section.boxes.splice(q.section.boxes.indexOf(q.box), 1); });
        S.place = null; render();
      })
    }, 'Delete box')) : null;
  return h('div', {}, h('h3', {}, p.label), boxTools,
    h('ul', { class: 'list' }, p.target.items.map(it => h('li', {},
      h('div', {}, `${it.name}${it.qty > 1 ? ` × ${it.qty}` : ''}`, it.note ? h('div', { class: 'muted' }, it.note) : null),
      canEdit() ? [h('button', { class: 'small', onclick: () => editItem(it) }, 'Edit'), h('button', { class: 'small danger', 'aria-label': `Remove ${it.name}`, onclick: removeItem(it) }, '✕')] : null))),
    p.target.items.length ? null : h('p', { class: 'muted' }, 'Nothing here yet.'),
    canEdit() ? add : null);
}

// ---------- search across apartments ----------
function renderSearch() {
  const words = S.query.toLowerCase().split(/\s+/).filter(Boolean);
  const hits = [];
  for (const a of S.apts) for (const p of places(a.data)) {
    const test = text => words.every(w => text.toLowerCase().includes(w));
    const where = `${a.data.name} › ${whereIs(a.data, p.shelf)} › ${p.label}`;
    if (p.box && test(p.box.name)) hits.push({ a, p, title: `📦 ${p.box.name}`, where });
    for (const it of p.target.items) if (test(`${it.name} ${it.note}`)) hits.push({ a, p, title: `${it.name}${it.qty > 1 ? ` × ${it.qty}` : ''}`, where });
  }
  const open = x => () => { S.aid = x.a.id; S.sel = x.p.shelf.id; S.place = x.p.id; S.tab = 'home'; S.editing = false; S.query = ''; render(); };
  main.replaceChildren(h('div', { class: 'pad' }, h('div', { class: 'card' }, h('h2', {}, `${hits.length} found`),
    h('ul', { class: 'list' }, hits.slice(0, 200).map(x => h('li', {}, h('div', {}, h('b', {}, x.title), h('div', { class: 'muted' }, x.where)),
      h('button', { class: 'small', onclick: open(x) }, 'Show'))))),
  ));
}

// ---------- history ----------
function flatten(d) {
  const m = new Map();
  if (!d) return m;
  for (const r of d.rooms) m.set(r.id, `Room ${r.name} (${r.w} × ${r.h} m at ${r.x}, ${r.y})`);
  for (const s of d.shelves) {
    m.set(s.id, `Shelf ${s.name} (${s.w} × ${s.h} m at ${s.x}, ${s.y})`);
    for (const l of s.levels) { m.set(l.id, `Level ${s.name} › ${l.name}`); for (const c of l.sections) m.set(c.id, `Section ${s.name} › ${l.name} › ${c.name}`); }
  }
  for (const p of places(d)) {
    if (p.box) m.set(p.id, `Box ${p.label}`);
    for (const it of p.target.items) m.set(it.id, `"${it.name}" × ${it.qty}${it.note ? ` (${it.note})` : ''} in ${p.label}`);
  }
  return m;
}
function differences(before, after) {
  const a = flatten(before), b = flatten(after), out = [];
  for (const [id, t] of b) if (!a.has(id)) out.push(`Added: ${t}`); else if (a.get(id) !== t) out.push(`Changed: ${a.get(id)} → ${t}`);
  for (const [id, t] of a) if (!b.has(id)) out.push(`Removed: ${t}`);
  return out;
}
const renderHistory = run(async () => {
  const id = S.aid, box = h('div', { class: 'card' }, h('h2', {}, 'History'), h('p', {}, 'Loading…'));
  main.replaceChildren(h('div', { class: 'pad' }, box));
  const log = await api('history', null, `&id=${id}`);
  const version = async ref => ref ? (await api('version', null, `&id=${id}&ref=${ref}`)).data : null;
  const items = log.map((c, i) => {
    const detail = h('div', {});
    const show = run(async () => {
      const [now, prev] = await Promise.all([version(c.ref), version(log[i + 1]?.ref)]);
      // With 50 entries, older versions may be gone, so the oldest one has nothing to compare with.
      const list = !prev && log.length >= 50 && i === log.length - 1 ? ['Oldest version kept.'] : differences(prev, now);
      detail.replaceChildren(h('ul', {}, list.length ? list.map(t => h('li', {}, t)) : h('li', {}, 'No item or layout changes.')),
        canEdit() && i > 0 ? h('button', {
          class: 'small', onclick: run(async () => {
            if (!confirm('Put the apartment back to how it was after this change?')) return;
            await change(`Restore version of ${new Date(c.date).toLocaleString()}`, x => { for (const k of Object.keys(x)) delete x[k]; Object.assign(x, structuredClone(now)); });
            toast('Restored.');
          })
        }, 'Restore this version') : '');
    });
    return h('li', {}, h('div', {}, h('b', {}, c.message), h('div', { class: 'muted' }, `${c.author}, ${new Date(c.date).toLocaleString()}`), detail),
      h('button', { class: 'small', onclick: show }, 'Details'));
  });
  box.replaceChildren(h('h2', {}, `History (${log.length} versions)`), h('ul', { class: 'list' }, items));
});

// ---------- users and account ----------
const renderUsers = run(async () => {
  const users = await api('users');
  if (S.tab !== 'users') return;
  const form = u => ask(u ? `User ${u.username}` : 'New user', [
    ...(u ? [] : [{ key: 'username', label: 'Username' }]),
    ...(u?.username === S.user.username ? [] : [{ key: 'password', label: u ? 'New password (leave empty to keep)' : 'Password (10+ characters)', type: 'password' }]),
    { key: 'admin', label: 'Admin: manages users and all apartments', type: 'checkbox', value: u?.admin },
    ...S.apts.map(a => ({ key: `a_${a.id}`, label: a.data.name, type: 'select', value: u?.access[a.id] ?? '', options: [['', 'No access'], ['view', 'View only'], ['edit', 'Can edit']] })),
    ...(u?.twoFactor && u.username !== S.user.username ? [{ key: 'reset2fa', label: 'Reset two-factor sign-in (lost phone)', type: 'checkbox' }] : []),
    { key: 'adminPassword', label: 'Your own password, to confirm', type: 'password' }
  ], async v => {
    const access = {};
    for (const a of S.apts) if (v[`a_${a.id}`]) access[a.id] = v[`a_${a.id}`];
    await api('user_save', { username: u?.username ?? v.username, isNew: !u, password: v.password ?? '', admin: v.admin, access, adminPassword: v.adminPassword, reset2fa: !!v.reset2fa });
    renderUsers();
  });
  const rights = u => u.admin ? 'Admin' : S.apts.filter(a => u.access[a.id]).map(a => `${a.data.name}: ${u.access[a.id]}`).join(', ') || 'No access';
  const summary = u => `${rights(u)}${u.twoFactor ? ' · two-factor on' : ''}`;
  main.replaceChildren(h('div', { class: 'pad' }, h('div', { class: 'card' }, h('h2', {}, 'Users'),
    h('ul', { class: 'list' }, users.map(u => h('li', {}, h('div', {}, h('b', {}, u.username), h('div', { class: 'muted' }, summary(u))),
      h('button', { class: 'small', onclick: () => form(u) }, 'Edit'),
      u.username !== S.user.username ? h('button', { class: 'small danger', onclick: () => ask(`Delete user ${u.username}?`, [{ key: 'adminPassword', label: 'Your password', type: 'password' }], async v => { await api('user_delete', { username: u.username, adminPassword: v.adminPassword }); renderUsers(); }, 'Delete user') }, 'Delete') : null))),
    h('button', { class: 'primary', onclick: () => form() }, '+ User'))));
});
function renderAccount() {
  main.replaceChildren(h('div', { class: 'card narrow' }, h('h2', {}, S.user.username),
    h('button', {
      onclick: () => ask('Change password', [{ key: 'old', label: 'Current password', type: 'password' }, { key: 'password', label: 'New password (10+ characters)', type: 'password' }],
        async v => { await api('password', v); toast('Password changed.'); })
    }, 'Change password'),
    S.user.twoFactor ? h('div', {}, h('p', { class: 'muted' }, `Two-factor sign-in is on. ${S.user.recoveryLeft} recovery codes left.`),
        h('button', { onclick: startTwoFactor }, 'New phone or new recovery codes'))
      : h('button', { onclick: startTwoFactor }, 'Set up two-factor sign-in'),
    apt() ? h('button', {
      onclick: () => {
        const url = URL.createObjectURL(new Blob([JSON.stringify(apt().data, null, 2)], { type: 'application/json' }));
        h('a', { href: url, download: 'apartment.json' }).click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
      }
    }, 'Download this apartment as JSON') : null,
    h('button', { onclick: run(async () => { await api('logout', {}); S.user = null; S.apts = []; S.aid = null; await boot(); }) }, 'Sign out')));
}

run(boot)();
