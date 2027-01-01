'use strict';
// Admin page. Uses the helpers defined in app.js.
const renderAdmin = async () => {
  try {
    const s = await api('admin_status');
    if (S.tab !== 'admin') return;
    const card = (title, ...kids) => h('div', { class: 'card' }, h('h2', {}, title), ...kids);
    const btn = (label, fn, cls) => h('button', { class: cls, onclick: run(fn) }, label);
    const pw = { key: 'password', label: 'Your password', type: 'password' };

    const updateInfo = h('div', {});
    const check = async () => {
      updateInfo.replaceChildren(h('p', {}, 'Checking GitHub…'));
      let r;
      try { r = await api('update_check'); } catch (e) { updateInfo.replaceChildren(h('p', {}, e.message)); return; }
      if (r.tag === r.current) return updateInfo.replaceChildren(h('p', {}, `You have the latest version (${r.tag}).`));
      updateInfo.replaceChildren(h('p', {}, h('b', {}, `New version: ${r.tag}`)), h('pre', {}, r.notes),
        btn(`Update to ${r.tag}`, () => ask(`Install ${r.tag}?`, [pw], async v => {
          await api('update', { tag: r.tag, password: v.password });
          location.reload();
        }, 'Install'), 'primary'));
    };

    const file = h('input', { type: 'file', accept: '.json,application/json', 'aria-label': 'Backup file' });
    main.replaceChildren(h('div', { class: 'cards' },
      card('App version', h('p', {}, `Installed: ${s.version}`), h('p', { class: 'muted' }, s.signed ? 'Only releases you signed are installed.' : 'Release signing is off.'), h('p', { class: 'muted' }, s.repo ? `Source: github.com/${s.repo}` : ''),
        h('div', { class: 'row' }, btn('Check for updates', check),
          s.previous ? btn(`Go back to ${s.previous}`, () => ask(`Go back to ${s.previous}?`, [pw], async v => { await api('rollback', v); location.reload(); }, 'Go back')) : null),
        updateInfo),
      card('Health', h('ul', { class: 'list' }, s.checks.map(([label, ok]) => h('li', {}, h('div', {}, label), h('b', {}, ok ? '✓ OK' : '✗ Problem')))),
        h('p', { class: 'muted' }, `${s.apartments} apartments, ${s.users} users, private folder ${(s.privateBytes / 1e6).toFixed(1)} MB of the 1 GB plan. Inventory is kept ${s.storage || 'in this browser only'}.`),
        s.ip ? h('p', { class: 'muted' }, `The server sees your address as ${s.ip}. It should be your own internet address; sign-in limits depend on it.`) : null),
      card('alwaysdata login reminder',
        h('p', {}, s.lastLogin ? `Last recorded login: ${new Date(s.lastLogin).toLocaleDateString()}. ${s.loginDaysLeft} days left.` : 'No login recorded yet.'),
        h('p', { class: 'muted' }, 'Log in to the alwaysdata admin panel first, then record it here.'),
        h('div', { class: 'row' }, btn('I logged in today', () => ask('Record today\'s login', [
          { key: 'interval', label: 'Age of the alwaysdata account', type: 'select', value: '120', options: [['120', 'Under 1 year (log in every 120 days)'], ['180', '1 to 4 years (every 6 months)'], ['365', '4 years or more (yearly)']] }
        ], async v => { S.loginDaysLeft = (await api('mark_login', { interval: Number(v.interval) })).loginDaysLeft; render(); })))),
      card('Backup and restore',
        h('p', {}, s.lastBackup ? `Last Koofr backup: ${new Date(s.lastBackup).toLocaleString()}.` : 'No Koofr backup yet.'),
        s.koofr ? h('button', {
          class: 'primary', onclick: async e => {
            const b = e.currentTarget;
            b.disabled = true; b.textContent = 'Backing up…';
            try { toast(`Saved to Koofr: ${(await api('koofr_backup', {})).file}`); renderAdmin(); }
            catch (err) { toast(err.message); b.disabled = false; b.textContent = 'Back up to Koofr'; }
          }
        }, 'Back up to Koofr') : h('p', { class: 'muted' }, 'To enable one-click backup, add your Koofr email and app password to config.php.'),
        h('p', { class: 'muted' }, 'A backup holds all apartments, users, password hashes and two-factor keys, encrypted with your backup passphrase. History is not included.'),
        btn('Download backup', () => ask('Download backup', [pw], async v => {
          const data = await api('backup', v);
          const url = URL.createObjectURL(new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' }));
          h('a', { href: url, download: `homemap-backup-${new Date().toISOString().slice(0, 10)}.json` }).click();
          setTimeout(() => URL.revokeObjectURL(url), 1000);
        }, 'Download')),
        h('p', { class: 'muted' }, 'Restore adds missing apartments and users. It never overwrites.'),
        h('div', { class: 'row' }, file, btn('Restore', async () => {
          if (!file.files[0]) throw new Error('Choose a backup file first.');
          const backup = JSON.parse(await file.files[0].text());
          ask('Restore backup', [pw,
            { key: 'passphrase', label: 'Backup passphrase (empty: use the one in config.php)', type: 'password' },
            { key: 'withUsers', label: 'Also restore missing users', type: 'checkbox' }
          ], async v => {
            const r = await api('restore', { backup, password: v.password, passphrase: v.passphrase, withUsers: v.withUsers });
            await reload(); render(); toast(`Added ${r.apartments} apartments and ${r.users} users.${r.skipped ? ` Skipped ${r.skipped} damaged apartments.` : ''}`);
          }, 'Restore');
        }))),
      card('Sessions', h('div', { class: 'row' },
        btn('Sign out all other users', async () => { if (confirm('Sign out everyone except you?')) { await api('signout_all', {}); toast('Done.'); } }),
        btn('Clear lockouts and old sessions', () => ask('Clear lockouts', [pw], async v => { await api('cleanup', v); toast('Cleared.'); }, 'Clear'))))
    ));
  } catch (e) { toast(e.message); }
};
