const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {spawnSync} = require('node:child_process');
const withBrowser = require('./helpers/chromium.cjs');
const service = fs.readFileSync('app/Services/ReportDataTable.php', 'utf8');
const columns = [...service.match(/\$labels = \[([\s\S]*?)\];/)[1].matchAll(/'([^']+)'\s*=>\s*'([^']+)'/g)].map(match => ({key: match[1], label: match[2]}));
assert.equal(columns.length, 15);
const visible = columns.filter(column => !['full_name', 'national_id', 'phone'].includes(column.key));
const scripts = ['vendor/select2/js/jquery.min.js', 'vendor/datatables/dataTables.min.js', 'vendor/datatables/dataTables.buttons.min.js',
    'vendor/datatables/jszip.min.js', 'vendor/datatables/buttons.html5.min.js', 'js/report-export.js'];
const assets = new Map(scripts.map(file => ['/' + file, path.resolve('public', file)]));
const rows = Array.from({length: 31}, (_, index) => ({...Object.fromEntries(columns.map(column => [column.key, 'Dato de prueba'])),
    full_name: 'PERSONA EXPORTABLE ' + index, national_id: '00123456', phone: '004120000000', services: '=HYPERLINK("bad")'}));
withBrowser((req, res) => {
    const url = new URL(req.url, 'http://127.0.0.1');
    if (assets.has(url.pathname)) {res.setHeader('Content-Type', 'application/javascript');res.end(fs.readFileSync(assets.get(url.pathname)));return;}
    if (url.pathname === '/data') {
        const exported = url.searchParams.get('export_type') === 'excel';
        res.setHeader('Content-Type', 'application/json');res.end(JSON.stringify({draw: Number(url.searchParams.get('draw')), recordsTotal: rows.length, recordsFiltered: rows.length,
            data: exported ? rows : rows.slice(0, 20).map(row => Object.fromEntries(visible.map(column => [column.key, row[column.key]]))),
            ...(exported ? {export_columns: columns} : {})}));return;
    }
    res.setHeader('Content-Type', 'text/html;charset=utf-8');res.end(`<!doctype html><html><head><meta charset="utf-8"></head><body>
        <p id="report-export-status" hidden></p><table id="report-table"><thead><tr>${visible.map(column => `<th>${column.label}</th>`).join('')}</tr></thead></table>
        ${scripts.map(file => `<script src="/${file}"></script>`).join('')}<script>new DataTable('#report-table',{serverSide:true,ajax:'/data',columns:${JSON.stringify(visible.map(column => ({data: column.key})))},
        layout:{topStart:{buttons:[{extend:'excelHtml5',text:'Exportar Excel',className:'test-excel',title:'Registros',filename:'coordinador',exportOptions:{columns:':not(.no-export)'},action:reportExportAction('excel',{}),async:100}]}},pageLength:20});</script></body></html>`);
}, async ({origin, send, evaluate, delay, artifacts}) => {
    await send('Browser.setDownloadBehavior', {behavior:'allow',downloadPath:artifacts});
    await send('Page.navigate', {url:origin});
    for (let attempt = 0; attempt < 150; attempt++) {
        if (await evaluate(`document.querySelectorAll('#report-table tbody tr').length === 20 && Boolean(document.querySelector('.test-excel'))`)) break;
        await delay(100);
    }
    assert.equal(await evaluate(`document.querySelectorAll('#report-table th').length`), 12);
    assert.equal(await evaluate(`document.body.textContent.includes('PERSONA EXPORTABLE')`), false);
    await evaluate(`document.querySelector('.test-excel').click()`);
    let file;
    for (let attempt = 0; attempt < 200; attempt++) {
        file = fs.readdirSync(artifacts).find(file => file.endsWith('.xlsx'));
        if (file) break;
        await delay(100);
    }
    assert.ok(file, await evaluate(`document.getElementById('report-export-status').textContent`));
    const output = spawnSync('php', ['-r', `require 'vendor/autoload.php'; $s=PhpOffice\\PhpSpreadsheet\\IOFactory::load($argv[1])->getActiveSheet();echo json_encode(['columns'=>$s->getHighestDataColumn(),'rows'=>$s->getHighestDataRow(),'headers'=>$s->rangeToArray('A2:O2')[0],'first'=>$s->rangeToArray('A3:O3')[0]]);`, path.join(artifacts,file)], {encoding:'utf8',windowsHide:true});
    assert.equal(output.status, 0, output.stderr || output.stdout);
    const book = JSON.parse(output.stdout);
    assert.equal(book.columns, 'O'); assert.equal(book.rows, 33);
    assert.deepEqual(book.headers, columns.map(column => column.label));
    assert.equal(book.first[3], 'PERSONA EXPORTABLE 0');
    assert.equal(book.first[4], '00123456');assert.equal(book.first[5], '004120000000');
    assert.equal(book.first[11], '\'=HYPERLINK("bad")');
    console.log(JSON.stringify({download:'passed',opinions:31,tableColumns:12,excelColumns:15,personalData:'included only in Excel',formulaSafety:'passed'}));
}).catch(error=>{console.error(error);process.exitCode=1;});
