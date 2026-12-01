const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const withBrowser = require('./helpers/chromium.cjs');
const layout = fs.readFileSync('resources/views/layouts/app.blade.php', 'utf8');
const styles = [...new Set([...layout.matchAll(/(?:asset|\$versionedAsset)\('([^']+\.css)'\)/g)].map(match => match[1]))]
    .filter(file => file !== 'vendor/bootstrap/css/bootstrap.min.css' && fs.existsSync(path.resolve('public', file)));
styles.push('css/system-maintenance.css');
const files = new Map([...styles, 'js/system-live-maintenance.js'].map(file => ['/' + file, path.resolve('public', file)]));
const view = fs.readFileSync('resources/views/maintenance/index.blade.php', 'utf8');
const usersSection = view.match(/<section class="content-card maintenance-users"[\s\S]*?<\/section>/)[0]
    .replace(/@forelse[\s\S]*?@endforelse/, '<tr><td colspan="3">Esperando actualización…</td></tr>');
const user = {id: 1, name: 'Persona de prueba con nombre y apellido largo', role: 'Registrador', last_seen_at: '2026-11-27T16:00:00+00:00', last_seen_label: '27/11/2026 12:00:00'};
let roster = [user, {...user, id: 2, name: '<b>Nombre literal de prueba</b>', role: 'Administrador'}];
withBrowser((req, res) => {
    if (files.has(req.url)) {
        res.setHeader('Content-Type', req.url.endsWith('.css') ? 'text/css' : 'application/javascript');
        res.end(fs.readFileSync(files.get(req.url))); return;
    }
    if (req.url === '/status') {
        let data = '';
        req.on('data', chunk => {data += chunk;});
        req.on('end', () => {
            assert.equal(JSON.parse(data).include_connected_users, true);
            res.setHeader('Content-Type', 'application/json');
            res.end(JSON.stringify({enabled: false, scheduled: false, server_now: new Date().toISOString(), connected_users: roster.length, connected_user_list: roster}));
        });
        return;
    }
    res.setHeader('Content-Type', 'text/html;charset=utf-8');
    res.end(`<!doctype html><html lang="es"><head><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="test">
        ${styles.map(file => `<link rel="stylesheet" href="/${file}">`).join('')}</head><body class="admin-layout">
        <div id="system-live-notice" data-administrator="1" data-status-url="/status" hidden><span data-live-title></span><span data-live-message></span><span data-live-countdown></span></div>
        <main style="padding:20px;max-width:1400px;margin:auto"><h1>Mantenimiento del sistema</h1>
        <section class="content-card maintenance-presence"><div><p class="eyebrow">Usuarios conectados</p><strong data-connected-count>0</strong></div><div><p>Sesiones que respondieron en los últimos 2 minutos.</p><small data-live-connection></small></div></section>
        ${usersSection}</main><script src="/js/system-live-maintenance.js"></script></body></html>`);
}, async ({origin, send, evaluate, delay, screenshot}) => {
    for (const width of [360, 1280]) {
        roster = [user, {...user, id: 2, name: '<b>Nombre literal de prueba</b>', role: 'Administrador'}];
        await send('Emulation.setDeviceMetricsOverride', {width, height: 1000, deviceScaleFactor: 1, mobile: false});
        await send('Page.navigate', {url: origin});
        for (let attempt = 0; attempt < 100; attempt++) {
            if (await evaluate(`document.querySelector('[data-connected-count]')?.textContent === '2'`)) break;
            await delay(50);
        }
        assert.equal(await evaluate(`document.querySelectorAll('[data-connected-users-list] tr').length`), 2);
        assert.equal(await evaluate(`document.querySelectorAll('[data-connected-users-list] b').length`), 0);
        assert.ok(await evaluate('document.documentElement.scrollWidth <= innerWidth+1'), 'Horizontal overflow at ' + width);
        await screenshot('maintenance-users-' + width);
        roster = [user];
        await evaluate(`window.dispatchEvent(new Event('focus'))`);
        for (let attempt = 0; attempt < 100; attempt++) {
            if (await evaluate(`document.querySelector('[data-connected-count]').textContent === '1'`)) break;
            await delay(50);
        }
        assert.equal(await evaluate(`document.querySelectorAll('[data-connected-users-list] tr').length`), 1);
        console.log(JSON.stringify({width, responsive: true, refreshed: true, safeText: true}));
    }
}).catch(error => {console.error(error); process.exitCode = 1;});
