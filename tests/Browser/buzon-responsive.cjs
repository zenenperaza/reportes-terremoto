// Real browser QA using the installed Edge/Chrome and local assets only. No app
// login, real records, database writes, external requests or npm packages.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const http = require('node:http');
const {spawn} = require('node:child_process');
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));
const browserPath = process.env.SIA_BROWSER_PATH || 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe';
assert.ok(fs.existsSync(browserPath), 'Set SIA_BROWSER_PATH to an installed Chromium browser.');
const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'sia-buzon-browser-'));
const artifacts = fs.mkdtempSync(path.join(os.tmpdir(), 'sia-buzon-screenshots-'));
const layout = fs.readFileSync('resources/views/layouts/app.blade.php', 'utf8');
const globalStyles = [...new Set([...layout.matchAll(/(?:asset|\$versionedAsset)\('([^']+\.css)'\)/g)].map(match => match[1]))]
    .filter(file => file !== 'vendor/bootstrap/css/bootstrap.min.css' && file !== 'css/dark-theme.css' && fs.existsSync(path.resolve('public', file)));
const styles = [...globalStyles, 'vendor/datatables/dataTables.dataTables.min.css', 'vendor/datatables/buttons.dataTables.min.css',
    'vendor/datatables/responsive.dataTables.min.css', 'css/buzon.css', 'css/dark-theme.css'];
const scripts = ['vendor/select2/js/jquery.min.js', 'vendor/datatables/dataTables.min.js', 'vendor/datatables/dataTables.responsive.min.js',
    'vendor/datatables/dataTables.buttons.min.js', 'vendor/datatables/jszip.min.js', 'vendor/datatables/pdfmake.min.js',
    'vendor/datatables/vfs_fonts.js', 'vendor/datatables/buttons.html5.min.js', 'js/buzon-table.js', 'js/buzon.js'];
const assets = new Map([...styles, ...scripts].map(file => ['/' + file, path.resolve('public', file)]));
const blade = fs.readFileSync('resources/views/buzon/partials/entries.blade.php', 'utf8');
const headers = blade.match(/<thead>[\s\S]*?<\/thead>/)[0];
const rows = Array.from({length: 32}, (_, index) => ({opinion_date: '25/11/2026',
    project: 'CBPF-VEN-26-RNGO-NSFT-40248 — Proyecto de pruebas', place_name: 'Comunidad de pruebas',
    opinion: 'Muy buena', feedback_type: 'Comentario', full_name: 'Persona de prueba ' + index,
    user_name: 'Externo (sin usuario) · Responsable del enlace: Responsable de pruebas', origin: 'Enlace externo', age_group: 'No indicado',
    actions: '<div class="buzon-entry-actions"><a href="#ver">Ver formulario</a><a href="#editar">Editar</a>'
        + '<form data-buzon-delete><button type="submit" class="button buzon-delete-button">Eliminar</button></form></div>',
}));
const server = http.createServer((req, res) => {
    res.setHeader('Content-Security-Policy', "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; font-src 'self' data:; img-src 'self' data:");
    const url = new URL(req.url, 'http://127.0.0.1');
    if (assets.has(url.pathname)) {
        res.setHeader('Content-Type', url.pathname.endsWith('.css') ? 'text/css' : 'application/javascript');
        res.end(fs.readFileSync(assets.get(url.pathname))); return;
    }
    if (url.pathname === '/data') {
        const start = Number(url.searchParams.get('start') || 0), length = Number(url.searchParams.get('length') || 20);
        res.setHeader('Content-Type', 'application/json');
        res.end(JSON.stringify({draw: Number(url.searchParams.get('draw')), recordsTotal: rows.length, recordsFiltered: rows.length, data: rows.slice(start, start + length)})); return;
    }
    res.setHeader('Content-Type', 'text/html; charset=utf-8');
    res.end(`<!doctype html><html lang="es"><head><meta name="viewport" content="width=device-width,initial-scale=1">
        ${styles.map(file => `<link rel="stylesheet" href="/${file}">`).join('')}
        <script>window.testErrors=[];window.addEventListener('error',event=>testErrors.push(event.message));</script>
        </head><body style="margin:0"><main style="max-width:1680px;padding:24px;margin:auto">
        <section class="content-card buzon-data-table-card"><h2>Opiniones registradas</h2>
        <p class="muted">Datos sintéticos para comprobar el Buzón en distintos anchos.</p>
        <p id="buzon-table-help" class="muted buzon-table-help">Pulse + para ver los demás datos.</p>
        <p id="buzon-export-status" hidden></p><div class="table-wrap buzon-data-table-wrap">
        <table id="buzon-table" class="buzon-table display" style="width:100%" data-url="/data" data-filters="{}" data-can-export="1">${headers}<tbody></tbody></table>
        </div><div data-buzon-fallback-pagination>Respaldo</div></section></main>
        ${scripts.map(file => `<script src="/${file}"></script>`).join('')}</body></html>`);
});
let browser, socket, send;
(async () => {
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    browser = spawn(browserPath, ['--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check',
        '--disable-background-networking', '--remote-debugging-port=0', '--user-data-dir=' + profile, 'about:blank'], {windowsHide: true, stdio: 'ignore'});
    const portFile = path.join(profile, 'DevToolsActivePort');
    for (let attempt = 0; !fs.existsSync(portFile) && attempt < 150; attempt++) await delay(100);
    assert.ok(fs.existsSync(portFile), 'Browser did not expose its local debugging port.');
    const port = fs.readFileSync(portFile, 'utf8').split('\n')[0];
    const pages = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json();
    socket = new WebSocket(pages.find(page => page.type === 'page').webSocketDebuggerUrl);
    await new Promise((resolve, reject) => {socket.onopen = resolve; socket.onerror = reject;});
    let next = 0;
    const pending = new Map();
    socket.onmessage = event => {
        const message = JSON.parse(event.data), callback = pending.get(message.id);
        if (!callback) return;
        pending.delete(message.id);
        message.error ? callback.reject(new Error(JSON.stringify(message.error))) : callback.resolve(message.result);
    };
    send = (method, params = {}) => new Promise((resolve, reject) => {
        const id = ++next;
        pending.set(id, {resolve, reject}); socket.send(JSON.stringify({id, method, params}));
    });
    const evaluate = async expression => {
        const result = await send('Runtime.evaluate', {expression, returnByValue: true, awaitPromise: true});
        assert.ok(!result.exceptionDetails, JSON.stringify(result.exceptionDetails));
        return result.result.value;
    };
    await send('Page.enable');
    for (const width of [320, 360, 768, 1024, 1366, 1741]) {
        await send('Emulation.setDeviceMetricsOverride', {width, height: 1000, deviceScaleFactor: 1, mobile: false});
        await send('Page.navigate', {url: `http://127.0.0.1:${server.address().port}/?width=${width}`});
        let ready = false;
        for (let attempt = 0; attempt < 150; attempt++) {
            ready = await evaluate(`Boolean(window.DataTable && DataTable.isDataTable('#buzon-table') && document.querySelector('#buzon-table tbody tr td')?.textContent === '25/11/2026')`);
            if (ready) break;
            await delay(50);
        }
        assert.ok(ready, 'Table did not finish loading at width ' + width);
        await delay(200);
        assert.deepEqual(await evaluate('window.testErrors'), []);
        const measure = await evaluate(`(() => {
            const table=document.querySelector('#buzon-table'), wrap=table.closest('.table-wrap'), search=document.querySelector('.dt-search input');
            const controls=[...document.querySelectorAll('.dt-search input,.dt-buttons button,.dt-length select')];
            const bounds=wrap.getBoundingClientRect();
            return {pageWidth:document.documentElement.scrollWidth,viewport:innerWidth,tableWidth:table.getBoundingClientRect().width,wrapWidth:wrap.clientWidth,
                wrapScrollWidth:wrap.scrollWidth,controlsFit:controls.every(node=>{const rect=node.getBoundingClientRect();return rect.left>=bounds.left-1 && rect.right<=bounds.right+1;}),
                buttons:document.querySelectorAll('.dt-buttons button').length,collapsed:table.classList.contains('collapsed'),searchWidth:search.getBoundingClientRect().width};
        })()`);
        console.log(JSON.stringify({width, ...measure}));
        assert.ok(measure.pageWidth <= width + 1, 'Page overflows at width ' + width);
        assert.ok(measure.tableWidth <= measure.wrapWidth + 1, 'Table overflows at width ' + width);
        assert.ok(measure.wrapScrollWidth <= measure.wrapWidth + 1, 'Table controls create a horizontal scrollbar at width ' + width);
        assert.ok(measure.controlsFit, 'Toolbar controls overflow at width ' + width);
        assert.equal(measure.buttons, 2, 'Export buttons remain available.');
        assert.ok(measure.searchWidth >= Math.min(180, width / 2));
        if (width <= 768) {
            assert.ok(measure.collapsed, 'Small screens must offer expandable details.');
            await evaluate(`window.originalDelete=document.querySelector('#buzon-table tbody tr form');document.querySelector('#buzon-table tbody tr td.dtr-control').click()`);
            assert.ok(await evaluate(`document.querySelector('#buzon-table tbody tr.child').textContent.includes('Responsable de pruebas')`));
            if (width === 360) {
                assert.ok(await evaluate(`document.querySelector('#buzon-table tr.child form') === window.originalDelete`), 'Actions use the real form, not a duplicate.');
                assert.equal(await evaluate(`window.confirmations=0;window.confirm=()=>{confirmations++;return false};
                    document.querySelector('#buzon-table tr.child form').dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}));window.confirmations`), 1);
            }
            assert.ok(await evaluate(`document.documentElement.scrollWidth <= innerWidth+1`), 'Expanded details overflow.');
        }
        const screenshot = await send('Page.captureScreenshot', {format: 'png'});
        fs.writeFileSync(path.join(artifacts, `buzon-${width}.png`), Buffer.from(screenshot.data, 'base64'));
    }
    await send('Emulation.setDeviceMetricsOverride', {width: 360, height: 1000, deviceScaleFactor: 1, mobile: false});
    await delay(500);
    assert.ok(await evaluate(`document.querySelector('#buzon-table').classList.contains('collapsed')`), 'Resizing without a reload must collapse the table.');
    await send('Emulation.setDeviceMetricsOverride', {width: 1741, height: 1000, deviceScaleFactor: 1, mobile: false});
    await delay(500);
    assert.equal(await evaluate(`document.querySelector('#buzon-table').classList.contains('collapsed')`), false, 'Resizing back must restore desktop columns.');
    console.log('Screenshots: ' + artifacts);
})().catch(error => {console.error(error); process.exitCode = 1;}).finally(async () => {
    if (socket?.readyState === WebSocket.OPEN) {socket.send(JSON.stringify({id: 99999, method: 'Browser.close'})); socket.close();}
    if (browser) {
        for (let attempt = 0; browser.exitCode === null && attempt < 30; attempt++) await delay(100);
        if (browser.exitCode === null) browser.kill();
    }
    server.closeAllConnections(); server.close();
    // Delete only the exact task-specific temporary browser profile, never a user's profile.
    const resolved = fs.realpathSync(profile), temporary = fs.realpathSync(os.tmpdir());
    if (path.dirname(resolved) === temporary && path.basename(resolved).startsWith('sia-buzon-browser-')) {
        try {fs.rmSync(resolved, {recursive: true, force: true, maxRetries: 5, retryDelay: 100});} catch {}
    }
});
