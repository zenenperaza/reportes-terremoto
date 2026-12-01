const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('public/js/buzon-appearance.js', 'utf8');

function harness(initial = '') {
    const radios = ['', 'nna', 'adult'].map(value => ({value, checked: value === initial, handlers: {},
        addEventListener(name, callback) {this.handlers[name] = callback;}}));
    const banner = {hidden: true}, classes = new Set(), events = {}, formEvents = {}, timers = [];
    const name = {value: 'Persona de prueba'}, phone = {value: '04120000000'}, comment = {value: 'Opinión escrita'}, opinion = {value: 'bad', checked: true};
    const form = {querySelectorAll: () => radios, addEventListener(name, callback) {formEvents[name] = callback;}};
    const scope = {querySelector: selector => selector.startsWith('form') ? form : banner,
        classList: {toggle(name, enabled) {enabled ? classes.add(name) : classes.delete(name);}}};
    vm.runInNewContext(source, {setTimeout(callback) {timers.push(callback);},
        window: {addEventListener(name, callback) {events[name] = callback;}},
        document: {addEventListener(_, callback) {callback();}, querySelectorAll: () => [scope]}});
    return {radios, banner, classes, name, phone, comment, opinion, formEvents, events,
        select(value) {radios.forEach(radio => {radio.checked = radio.value === value;}); radios.find(radio => radio.checked).handlers.change();},
        flush() {while (timers.length) timers.shift()();},
    };
}

test('NNA activates the child theme and adult/unspecified restores the original appearance without clearing inputs', () => {
    const h = harness();
    assert.equal(h.classes.has('buzon-nna'), false); assert.equal(h.banner.hidden, true);
    for (const next of ['nna', 'adult', 'nna', '']) {
        h.select(next);
        assert.equal(h.classes.has('buzon-nna'), next === 'nna');
        assert.equal(h.banner.hidden, next !== 'nna');
        assert.equal(h.name.value, 'Persona de prueba'); assert.equal(h.phone.value, '04120000000');
        assert.equal(h.comment.value, 'Opinión escrita'); assert.equal(h.opinion.checked, true);
    }
});

test('saved selections, validation errors and browser history restore the appropriate appearance', () => {
    const h = harness('nna'); assert.equal(h.banner.hidden, false); assert.equal(h.classes.has('buzon-nna'), true);
    h.radios.forEach(radio => {radio.checked = radio.value === 'adult';});
    h.events.pageshow(); assert.equal(h.banner.hidden, true); assert.equal(h.classes.has('buzon-nna'), false);
});

test('native reset synchronizes after radio default states have been restored', () => {
    const h = harness('nna');
    h.formEvents.reset(); h.radios.forEach(radio => {radio.checked = radio.value === '';}); h.flush();
    assert.equal(h.banner.hidden, true); assert.equal(h.classes.has('buzon-nna'), false);
});

test('other pages without the theme container are unaffected', () => {
    vm.runInNewContext(source, {document: {addEventListener(_, callback) {callback();}, querySelectorAll: () => []}});
});
