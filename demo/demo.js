'use strict';
// Stands in for the server on the public demo site. Nothing is stored; reloading resets it.
(() => {
  let n = 0;
  const id = () => (++n).toString(16).padStart(12, '0');
  const item = (name, qty = 1) => ({ id: id(), name, qty, note: '' });
  const box = (name, items) => ({ id: id(), name, items });
  const section = (name, items = [], boxes = []) => ({ id: id(), name, items, boxes });
  const level = (name, ...sections) => ({ id: id(), name, sections });
  const shelf = (name, x, y, w, h, levels) => ({ id: id(), name, x, y, w, h, levels });
  const home = {
    name: 'Demo flat', width: 9, depth: 7, compass: false,
    rooms: [{ id: id(), name: 'Bedroom', x: 0, y: 0, w: 4, h: 4 }, { id: id(), name: 'Living room', x: 4, y: 0, w: 5, h: 4 }, { id: id(), name: 'Storage', x: 0, y: 4, w: 4, h: 3 }],
    shelves: [
      shelf('White shelf', 0, 0.8, 0.4, 1.8, [level('Top', section('Left', [item('Winter hat', 2)]), section('Right', [], [box('Documents', [item('Passport folder'), item('Insurance papers')])])), level('Middle', section('All', [item('Books', 12)])), level('Bottom', section('All', [], [box('Cables', [item('HDMI cable', 2), item('USB charger')])]))]),
      shelf('TV shelf', 5.5, 0, 2, 0.5, [level('Level 1', section('Section 1', [item('Remote control'), item('Board games', 3)]))]),
      shelf('Tool rack', 0.2, 6.5, 2.4, 0.5, [level('Upper', section('Section 1', [], [box('Tools', [item('Drill'), item('Screwdriver set')])])), level('Lower', section('Section 1', [item('Paint bucket', 2)]))])
    ]
  };
  const HOME = 'de0000000001';
  const apts = new Map([[HOME, home]]);
  const log = new Map();
  const users = new Map([['admin', { admin: true, access: {} }], ['editor', { admin: false, access: { [HOME]: 'edit' } }], ['viewer', { admin: false, access: { [HOME]: 'view' } }]]);
  const record = (aid, message) => {
    if (!log.has(aid)) log.set(aid, []);
    log.get(aid).unshift({ ref: id(), author: me, date: new Date().toISOString(), message, data: structuredClone(apts.get(aid)) });
  };
  let me = 'admin';
  record(HOME, 'Demo data');
  const user = () => me && { username: me, ...users.get(me) };
  const role = aid => users.get(me).admin ? 'admin' : users.get(me).access[aid];
  const no = msg => { throw new Error(msg); };

  window.DEMO = async (action, body, params) => {
    const aid = body?.id ?? params.get('id');
    switch (action) {
      case 'status': return { setupNeeded: false, user: user(), loginDaysLeft: null };
      case 'login': { const u = body.username; if (!users.has(u)) no('Demo users: admin, editor, viewer (any password).'); me = u; return {}; }
      case 'logout': me = null; return {};
      case 'load': return [...apts].filter(([k]) => role(k)).map(([k, data]) => ({ id: k, role: role(k), sha: '1', data }));
      case 'save': if (!['edit', 'admin'].includes(role(aid))) no('Your role does not allow this.'); apts.set(aid, structuredClone(body.data)); record(aid, body.message); return { sha: '1' };
      case 'create': { const k = 'de' + id().slice(2); apts.set(k, structuredClone(body.data)); record(k, body.message); return { id: k }; }
      case 'delete': apts.delete(aid); return {};
      case 'history': return (log.get(aid) || []).map(({ data, ...c }) => c);
      case 'version': return { data: (log.get(aid) || []).find(c => c.ref === params.get('ref'))?.data ?? null };
      case 'users': return [...users].map(([username, u]) => ({ username, ...u }));
      case 'user_save': users.set(body.username, { admin: body.admin, access: body.access }); return {};
      case 'user_delete': users.delete(body.username); return {};
      case 'admin_status': return { version: document.querySelector('meta[name=version]')?.content, previous: null, checks: [['Demo mode: no server', true]], apartments: apts.size, users: users.size, privateBytes: 0, loginDaysLeft: null, lastLogin: null, repo: '' };
      default: return no('Not available in the demo.');
    }
  };
})();
