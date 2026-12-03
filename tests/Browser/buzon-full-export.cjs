const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {spawnSync} = require('node:child_process');
const withBrowser = require('./helpers/chromium.cjs');
const service = fs.readFileSync('app/Services/BuzonDataTable.php', 'utf8');
const columns = [...service.match(/EXCEL_COLUMNS = \[([\s\S]*?)\];/)[1].matchAll(/'([^']+)'\s*=>\s*'([^']+)'/g)].map(match => ({key: match[1], label: match[2]}));
assert.equal(columns.length, 21);
const scripts = ['vendor/select2/js/jquery.min.js', 'vendor/datatables/dataTables.min.js', 'vendor/datatables/dataTables.responsive.min.js',
    'vendor/datatables/dataTables.buttons.min.js', 'vendor/datatables/jszip.min.js', 'vendor/datatables/pdfmake.min.js',
    'vendor/datatables/vfs_fonts.js', 'vendor/datatables/buttons.html5.min.js', 'js/buzon-table.js'];
const assets = new Map(scripts.map(file => ['/' + file, path.resolve('public', file)]));
const headers = fs.readFileSync('resources/views/buzon/partials/entries.blade.php', 'utf8').match(/<thead>[\s\S]*?<\/thead>/)[0];
let rows = Array.from({length: 31}, (_, index) => ({...Object.fromEntries(columns.map(column => [column.key, 'Dato de prueba'])),
    opinion_date: '02/12/2026', entry_id: index + 1, list_id: 42, phone: '004120000000', age: index,
    full_name: 'Persona de prueba ' + index, comment: 'Primera línea\nSegunda línea', improvement: '=HYPERLINK("bad")', actions: ''}));
withBrowser((req, res) => {
    const url = new URL(req.url, 'http://127.0.0.1');
    if (assets.has(url.pathname)) {res.setHeader('Content-Type', 'application/javascript'); res.end(fs.readFileSync(assets.get(url.pathname))); return;}
    if (url.pathname === '/data') {
        const exportType = url.searchParams.get('export_type');
        const data = exportType ? rows : rows.slice(Number(url.searchParams.get('start') || 0), Number(url.searchParams.get('start') || 0) + Number(url.searchParams.get('length') || 20));
        res.setHeader('Content-Type', 'application/json');
        res.end(JSON.stringify({draw: Number(url.searchParams.get('draw')), recordsTotal: rows.length, recordsFiltered: rows.length, data,
            ...(exportType === 'excel' ? {export_columns: columns} : {})})); return;
    }
    res.setHeader('Content-Type', 'text/html;charset=utf-8');
    res.end(`<!doctype html><html><head><meta charset="utf-8"></head><body><section class="content-card"><p id="buzon-export-status" hidden></p>
        <table id="buzon-table" data-url="/data" data-filters="{}" data-can-export="1">${headers}<tbody></tbody></table></section>
        ${scripts.map(file => `<script src="/${file}"></script>`).join('')}</body></html>`);
}, async ({origin, send, evaluate, delay, artifacts}) => {
    await send('Browser.setDownloadBehavior', {behavior: 'allow', downloadPath: artifacts});
    await send('Page.navigate', {url: origin});
    for (let attempt = 0; attempt < 150; attempt++) {
        if (await evaluate(`Boolean(document.querySelector('.buzon-export-excel')) && document.querySelectorAll('#buzon-table tbody tr').length === 20`)) break;
        await delay(100);
    }
    const waitFile = async extension => {
        for (let attempt = 0; attempt < 200; attempt++) {
            const found = fs.readdirSync(artifacts).find(file => file.endsWith(extension));
            if (found) return path.join(artifacts, found);
            await delay(100);
        }
        throw new Error('Missing ' + extension + ' download: ' + await evaluate(`document.getElementById('buzon-export-status').textContent`));
    };
    await evaluate(`document.querySelector('.buzon-export-excel').click()`);
    const xlsx = await waitFile('.xlsx');
    const check = spawnSync('php', ['-r', `require 'vendor/autoload.php'; $sheet=PhpOffice\\PhpSpreadsheet\\IOFactory::load($argv[1])->getActiveSheet(); echo json_encode(['columns'=>$sheet->getHighestDataColumn(),'rows'=>$sheet->getHighestDataRow(),'headers'=>$sheet->rangeToArray('A2:U2')[0],'first'=>$sheet->rangeToArray('A3:U3')[0],'phoneType'=>$sheet->getCell('L3')->getDataType()]);`, xlsx], {encoding: 'utf8', windowsHide: true});
    assert.equal(check.status, 0, check.stderr || check.stdout);
    const result = JSON.parse(check.stdout);
    assert.equal(result.columns, 'U'); assert.equal(result.rows, 33);
    assert.deepEqual(result.headers, columns.map(column => column.label));
    assert.equal(result.first[11], '004120000000'); assert.ok(['s', 'inlineStr'].includes(result.phoneType));
    assert.equal(String(result.first[12]), '0'); assert.equal(result.first[16], 'Primera línea\nSegunda línea');
    assert.equal(result.first[17], '\'=HYPERLINK("bad")');
    await evaluate(`document.querySelector('.buzon-export-pdf').click()`);
    const pdf = await waitFile('.pdf');
    assert.equal(fs.readFileSync(pdf).subarray(0, 4).toString(), '%PDF');
    console.log(JSON.stringify({excel: 'passed', columns: result.headers.length, opinions: result.rows - 2, phoneZeros: 'preserved', pdf: 'passed'}));
}).catch(error => {console.error(error); process.exitCode = 1;});
