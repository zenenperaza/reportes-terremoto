const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const withBrowser = require('./helpers/chromium.cjs');
const layout = fs.readFileSync('resources/views/layouts/app.blade.php', 'utf8');
const internalStyles = [...new Set([...layout.matchAll(/(?:asset|\$versionedAsset)\('([^']+\.css)'\)/g)].map(match => match[1]))]
    .filter(file => file !== 'vendor/bootstrap/css/bootstrap.min.css' && file !== 'css/dark-theme.css' && fs.existsSync(path.resolve('public', file)));
const publicStyles = ['css/buzon-public.css'];
const sharedStyles = ['css/buzon-feedback.css', 'css/buzon-appearance.css'];
const scripts = ['js/buzon-feedback.js', 'js/buzon-appearance.js'];
const assets = new Map([...internalStyles, ...publicStyles, ...sharedStyles, 'css/buzon.css', 'css/dark-theme.css', ...scripts, 'icons/asonacop-app.png']
    .map(file => ['/' + file, path.resolve('public', file)]));
const banner = fs.readFileSync('resources/views/buzon/partials/child-banner.blade.php', 'utf8').replace('@if(!$showChild) hidden @endif', 'hidden');
const face = value => fs.readFileSync('resources/views/buzon/partials/opinion-face.blade.php', 'utf8')
    .replaceAll('{{ $faceValue }}', value)
    .replace(/@if\([^)]*\)([\s\S]*?)@elseif\([^)]*\)([\s\S]*?)@else([\s\S]*?)@endif/, (_, good, bad, neutral) => value === 'very_good' ? good : value === 'bad' ? bad : neutral);
const radioGroup = (name, label, options) => `<fieldset class="buzon-feedback-options buzon-demographic-options" data-buzon-demographic="${name}"><legend>${label}</legend><div class="buzon-feedback-choices">`
    + options.map(([value, text], index) => `<label class="buzon-feedback-choice"><input type="radio" name="${name}" value="${value}" ${index === 0 ? 'checked' : ''}><span>${text}</span></label>`).join('') + '</div></fieldset>';
function fixture(isPublic) {
    const styles = isPublic ? [...publicStyles, ...sharedStyles] : [...internalStyles, 'css/buzon.css', ...sharedStyles, 'css/dark-theme.css'];
    const formAttributes = isPublic ? 'data-public-buzon-form' : 'data-buzon-entry';
    const grid = isPublic ? 'grid' : 'form-grid two-cols', full = isPublic ? 'full' : 'span-two';
    return `<!doctype html><html lang="es"><head><meta name="viewport" content="width=device-width,initial-scale=1">
        ${styles.map(file => `<link rel="stylesheet" href="/${file}">`).join('')}
        <script>window.testErrors=[];window.addEventListener('error',event=>testErrors.push(event.message));</script></head>
        <body class="${isPublic ? '' : 'admin-layout'}" style="margin:0"><main class="${isPublic ? 'public-buzon' : ''} buzon-appearance" data-buzon-appearance style="${isPublic ? '' : 'max-width:1420px;margin:20px auto'}">
        ${isPublic ? '<header><img src="/icons/asonacop-app.png" width="72" height="72" alt="ASONACOP"><div><p class="eyebrow">Opiniones, sugerencias y quejas</p><h1>Buzón</h1><p>Proyecto de prueba</p></div></header>' : '<section class="page-heading"><div><p class="eyebrow">Uso de buzón</p><h1>Registrar opinión</h1><p class="muted">Registro de sugerencias, comentarios, quejas y solicitudes</p></div></section>'}
        <section class="${isPublic ? 'card' : 'content-card'}"><p class="${isPublic ? 'notice' : 'buzon-notice'}">Las sugerencias, comentarios y quejas pueden ser anónimos. Para una Solicitud debe indicar nombre y teléfono.</p>
        <form ${formAttributes}>${isPublic ? '' : '<fieldset class="buzon-fieldset">'}
        ${radioGroup('age_group', 'Grupo de edad (opcional)', [['', 'No indicado'], ['nna', 'NNA (menores de 18 años)'], ['adult', 'Adultos (18 años o más)']])}
        ${banner}
        <fieldset class="buzon-feedback-options" data-buzon-feedback><legend>La retroalimentación se refiere a *</legend><div class="buzon-feedback-choices">
        ${[['suggestion', 'Sugerencia'], ['comment', 'Comentario'], ['complaint', 'Queja'], ['request', 'Solicitud']].map(([value, text]) => `<label class="buzon-feedback-choice"><input type="radio" name="feedback_type" value="${value}" required><span>${text}</span></label>`).join('')}</div></fieldset>
        <div class="buzon-contact-fields" data-buzon-contact><label><span data-buzon-contact-label="Nombre">Nombre (opcional)</span><input name="full_name" maxlength="150"></label><label><span data-buzon-contact-label="Teléfono">Teléfono (opcional)</span><input name="phone" maxlength="40"></label><small>Nombre y teléfono son obligatorios para Solicitudes. En las demás opciones son opcionales.</small></div>
        <div class="${grid}">${isPublic ? '' : '<label>Proyecto *<select name="proyecto_id"><option value="1">Proyecto de prueba</option></select></label>'}
        <label>Fecha de la opinión *<input type="date" name="opinion_date" value="2026-11-27" required></label><label>Lugar de la queja o sugerencia *<input name="place_name" required></label><label>Edad (opcional)<input name="age" type="number" min="0" max="120"></label>
        ${radioGroup('gender', 'Género (opcional)', [['', 'No indicado'], ['female', 'Femenino'], ['male', 'Masculino'], ['non_binary_other', 'No binario / Otro']])}
        <fieldset class="buzon-options"><legend>Discapacidad (opcional)</legend><label class="choice"><input name="disabilities[]" type="checkbox" value="none"> Ninguna</label></fieldset>
        ${radioGroup('afro_descendant', 'Afrodescendiente (opcional)', [['', 'No indicado'], ['1', 'Sí'], ['0', 'No']])}
        <fieldset class="${full} buzon-options buzon-opinions"><legend>¿Cómo se sintió con la actividad? *</legend>
        ${[['very_good', 'Muy buena'], ['neutral', 'Ni buena ni mala'], ['bad', 'Mala']].map(([value, label]) => `<label class="choice"><input name="opinion" type="radio" value="${value}" required>${face(value)}${label}</label>`).join('')}</fieldset>
        <label class="${full}">Comentario, sugerencia, queja o solicitud<textarea name="comment" rows="5"></textarea></label>
        <label class="${full}">¿Qué podemos hacer para mejorar?<textarea name="improvement" rows="4"></textarea></label></div>${isPublic ? '' : '</fieldset>'}
        <div class="form-actions"><button type="submit" class="button button-primary" ${isPublic ? 'data-public-buzon-submit' : ''}>${isPublic ? 'Enviar opinión' : 'Guardar formulario del Buzón'}</button></div>
        </form></section></main>${scripts.map(file => `<script src="/${file}"></script>`).join('')}</body></html>`;
}
withBrowser((req, res) => {
    const url = new URL(req.url, 'http://127.0.0.1');
    if (assets.has(url.pathname)) {
        res.setHeader('Content-Type', url.pathname.endsWith('.css') ? 'text/css' : url.pathname.endsWith('.png') ? 'image/png' : 'application/javascript');
        res.end(fs.readFileSync(assets.get(url.pathname))); return;
    }
    if (!['/internal', '/public'].includes(url.pathname)) {res.writeHead(404); res.end(); return;}
    res.setHeader('Content-Type', 'text/html; charset=utf-8'); res.end(fixture(url.pathname === '/public'));
}, async ({origin, send, evaluate, delay, screenshot}) => {
    for (const mode of ['internal', 'public']) for (const width of [360, 1280]) {
        await send('Emulation.setDeviceMetricsOverride', {width, height: 1100, deviceScaleFactor: 1, mobile: false});
        await send('Page.navigate', {url: origin + '/' + mode});
        for (let attempt = 0; attempt < 100; attempt++) {
            if (await evaluate(`Boolean(document.querySelector('input[name="age_group"][value="nna"]'))`)) break;
            await delay(50);
        }
        await delay(100);
        const before = await evaluate(`getComputedStyle(document.querySelector('[data-buzon-appearance] .${mode === 'public' ? 'card' : 'content-card'}')).borderRadius`);
        await evaluate(`document.querySelector('input[name="full_name"]').value='Persona de prueba';document.querySelector('input[name="phone"]').value='04120000000';
            document.querySelector('textarea[name="comment"]').value='Texto que debe conservarse';document.querySelector('input[name="opinion"][value="bad"]').checked=true;
            document.querySelector('input[name="age_group"][value="nna"]').click();`);
        assert.ok(await evaluate(`document.querySelector('[data-buzon-appearance]').classList.contains('buzon-nna')`));
        assert.equal(await evaluate(`document.querySelector('[data-buzon-child-banner]').hidden`), false);
        // Flex items are blockified by Chromium; the face must be visible in either case.
        assert.notEqual(await evaluate(`getComputedStyle(document.querySelector('.buzon-opinion-face')).display`), 'none');
        assert.ok(await evaluate(`document.documentElement.scrollWidth <= innerWidth+1`), mode + ' child view overflows at ' + width);
        assert.equal(await evaluate(`document.querySelector('input[name="age_group"]:checked').value`), 'nna');
        await screenshot(mode + '-nna-' + width);
        await evaluate(`document.querySelector('.buzon-opinions').scrollIntoView({block:'center'})`);
        await screenshot(mode + '-nna-opinions-' + width);
        if (mode === 'internal') {
            await evaluate(`document.documentElement.dataset.layoutMode='dark'`);
            await delay(200);
            assert.equal(await evaluate(`getComputedStyle(document.querySelector('input[name="full_name"]')).color`), 'rgb(239, 245, 255)');
            await screenshot(mode + '-nna-dark-' + width);
            await evaluate(`delete document.documentElement.dataset.layoutMode`);
        }
        await evaluate('scrollTo(0,0)');
        await evaluate(`document.querySelector('input[name="feedback_type"][value="request"]').click()`);
        assert.equal(await evaluate(`document.querySelector('input[name="full_name"]').required && document.querySelector('input[name="phone"]').required`), true);
        for (const group of ['adult', '']) {
            await evaluate(`document.querySelector('input[name="age_group"][value="${group}"]').click()`);
            assert.equal(await evaluate(`document.querySelector('[data-buzon-appearance]').classList.contains('buzon-nna')`), false);
            assert.equal(await evaluate(`document.querySelector('[data-buzon-child-banner]').hidden`), true);
            assert.equal(await evaluate(`getComputedStyle(document.querySelector('.buzon-opinion-face')).display`), 'none');
            assert.deepEqual(await evaluate(`['full_name','phone'].map(name=>document.querySelector('input[name="'+name+'"]').value)`), ['Persona de prueba', '04120000000']);
            assert.equal(await evaluate(`document.querySelector('textarea[name="comment"]').value`), 'Texto que debe conservarse');
            assert.equal(await evaluate(`document.querySelector('input[name="opinion"]:checked').value`), 'bad');
            assert.equal(await evaluate(`document.querySelector('input[name="full_name"]').required`), true);
        }
        assert.equal(await evaluate(`getComputedStyle(document.querySelector('[data-buzon-appearance] .${mode === 'public' ? 'card' : 'content-card'}')).borderRadius`), before);
        assert.deepEqual(await evaluate('window.testErrors'), []);
        console.log(JSON.stringify({mode, width, childTheme: 'passed', dataPreserved: true, validationsPreserved: true}));
    }
}).catch(error => {console.error(error); process.exitCode = 1;});
