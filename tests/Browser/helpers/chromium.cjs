const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const http = require('node:http');
const {spawn} = require('node:child_process');
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));

// Local Chromium automation without external packages, an app login or real data.
module.exports = async function withBrowser(serve, scenario) {
    const binary = process.env.SIA_BROWSER_PATH || 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe';
    assert.ok(fs.existsSync(binary), 'Set SIA_BROWSER_PATH to an installed Chromium browser.');
    const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'sia-buzon-appearance-browser-'));
    const artifacts = fs.mkdtempSync(path.join(os.tmpdir(), 'sia-buzon-appearance-shots-'));
    const server = http.createServer((req, res) => {
        res.setHeader('Content-Security-Policy', "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:");
        serve(req, res);
    });
    let browser, socket;
    try {
        await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
        browser = spawn(binary, ['--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check',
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
        const send = (method, params = {}) => new Promise((resolve, reject) => {
            const id = ++next;
            pending.set(id, {resolve, reject}); socket.send(JSON.stringify({id, method, params}));
        });
        const evaluate = async expression => {
            const result = await send('Runtime.evaluate', {expression, returnByValue: true, awaitPromise: true});
            assert.ok(!result.exceptionDetails, JSON.stringify(result.exceptionDetails));
            return result.result.value;
        };
        await send('Page.enable');
        await scenario({origin: `http://127.0.0.1:${server.address().port}`, send, evaluate, delay, artifacts,
            async screenshot(name) {
                const shot = await send('Page.captureScreenshot', {format: 'png'});
                const file = path.join(artifacts, name + '.png');
                fs.writeFileSync(file, Buffer.from(shot.data, 'base64')); return file;
            }});
        console.log('Screenshots: ' + artifacts);
    } finally {
        if (socket?.readyState === WebSocket.OPEN) {socket.send(JSON.stringify({id: 99999, method: 'Browser.close'})); socket.close();}
        if (browser) {
            for (let attempt = 0; browser.exitCode === null && attempt < 30; attempt++) await delay(100);
            if (browser.exitCode === null) browser.kill();
        }
        server.closeAllConnections(); server.close();
        const resolved = fs.realpathSync(profile), temporary = fs.realpathSync(os.tmpdir());
        if (path.dirname(resolved) === temporary && path.basename(resolved).startsWith('sia-buzon-appearance-browser-')) {
            try {fs.rmSync(resolved, {recursive: true, force: true, maxRetries: 5, retryDelay: 100});} catch {}
        }
    }
};
