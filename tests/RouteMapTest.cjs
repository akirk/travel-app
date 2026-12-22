const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

test('map instances keep their controls local and wait for consent', () => {
    const roots = [0, 1].map(() => {
        const listeners = {};
        const load = { addEventListener(name, handler, options) { listeners[name] = { handler, options }; } };
        return {
            dataset: {}, listeners,
            querySelector(selector) {
                if (selector === '[data-route-map-data]') return { content: { textContent: '{"entries":[]}' } };
                if (selector === '[data-map-load]') return load;
                return null;
            }
        };
    });
    const context = {
        window: {},
        document: {
            querySelectorAll(selector) {
                if (selector === '[data-route-map]') return roots;
                if (selector === '[data-shared-map-toggle]') return [];
                throw new Error('Unexpected global selector: ' + selector);
            }
        }
    };
    vm.runInNewContext(fs.readFileSync('assets/js/map.js', 'utf8'), context);
    for (const root of roots) {
        assert.equal(root.dataset.mapInitialized, '1');
        assert.equal(root.listeners.click.options.once, true);
    }
    assert.notEqual(roots[0].listeners.click.handler, roots[1].listeners.click.handler);
    new context.window.TravelAppRouteMap(roots[0], {});
});

test('shared map toggle updates visibility and asks the map to resize', () => {
    let handler;
    let expanded;
    let resized = false;
    const map = { dispatchEvent(event) { resized = event.type === 'route-map-resize'; } };
    const content = { hidden: true, querySelector() { return map; } };
    const toggle = {
        addEventListener(name, callback) { handler = callback; },
        setAttribute(name, value) { expanded = value; },
        getAttribute() { return 'shared-route-map-panel'; }
    };
    vm.runInNewContext(fs.readFileSync('assets/js/map.js', 'utf8'), {
        window: {}, Event,
        document: {
            querySelectorAll(selector) { return selector === '[data-shared-map-toggle]' ? [toggle] : []; },
            getElementById() { return content; }
        }
    });
    handler();
    assert.equal(content.hidden, false);
    assert.equal(expanded, 'true');
    assert.equal(resized, true);
    handler();
    assert.equal(content.hidden, true);
    assert.equal(expanded, 'false');
});

test('fullscreen expands in place, marks outside siblings inert, and document Escape restores the map', () => {
    let click;
    let docKeydown;
    let resized = 0;
    const classes = new Set();
    const bodyClasses = new Set();
    const classList = set => ({ toggle(name, enabled) { enabled ? set.add(name) : set.delete(name); } });
    const buttonAttributes = {};
    const rootAttributes = {};
    const outsideSibling = { inert: false };
    const alreadyInertSibling = { inert: true };
    const button = {
        dataset: { expandLabel: 'Expand map', collapseLabel: 'Restore map size' },
        addEventListener(name, handler) { click = handler; },
        setAttribute(name, value) { buttonAttributes[name] = value; },
        focus() {}
    };
    const root = {
        dataset: {}, classList: classList(classes),
        querySelector(selector) {
            if (selector === '[data-route-map-data]') return { content: { textContent: '{}' } };
            if (selector === '[data-map-fullscreen]') return button;
            if (selector === '[data-map-load]') return { addEventListener() {} };
            return null;
        },
        setAttribute(name, value) { rootAttributes[name] = value; },
        removeAttribute(name) { delete rootAttributes[name]; },
        dispatchEvent() { resized++; }
    };
    const body = { classList: classList(bodyClasses), children: [root, outsideSibling, alreadyInertSibling] };
    root.parentElement = body;
    vm.runInNewContext(fs.readFileSync('assets/js/map.js', 'utf8'), {
        window: {}, Event,
        document: {
            body,
            addEventListener(name, handler) { if (name === 'keydown') docKeydown = handler; },
            querySelectorAll(selector) { return selector === '[data-route-map]' ? [root] : []; }
        }
    });
    click();
    assert.equal(classes.has('is-fullscreen'), true);
    assert.equal(bodyClasses.has('has-route-map-fullscreen'), true);
    assert.equal(rootAttributes.role, 'dialog');
    assert.equal(rootAttributes['aria-modal'], 'true');
    assert.equal(outsideSibling.inert, true);
    assert.equal(alreadyInertSibling.inert, true);
    assert.equal(buttonAttributes['aria-pressed'], 'true');
    assert.equal(buttonAttributes['aria-label'], 'Restore map size');
    docKeydown({ key: 'Escape', preventDefault() {}, stopImmediatePropagation() {} });
    assert.equal(classes.has('is-fullscreen'), false);
    assert.equal(bodyClasses.has('has-route-map-fullscreen'), false);
    assert.equal(rootAttributes.role, undefined);
    assert.equal(rootAttributes['aria-modal'], undefined);
    assert.equal(outsideSibling.inert, false);
    assert.equal(alreadyInertSibling.inert, true);
    assert.equal(buttonAttributes['aria-pressed'], 'false');
    assert.equal(buttonAttributes['aria-label'], 'Expand map');
    assert.equal(resized, 2);
});

test('shared timeline items point at their pins and pins lead back to their item', () => {
    const makeNode = extra => Object.assign({
        listeners: {}, attributes: {}, classes: new Set(),
        addEventListener(name, handler) { this.listeners[name] = handler; },
        setAttribute(name, value) { this.attributes[name] = value; }
    }, extra);
    const buttons = [];
    const makeItem = (id, top) => {
        const row = { firstElementChild: { id: '' }, appendChild(button) { buttons.push(button); } };
        const classes = new Set();
        return {
            id, classes, closest() { return null; },
            classList: { add: name => classes.add(name), remove: name => classes.delete(name) },
            querySelector: () => row,
            getBoundingClientRect: () => ({ top, height: 50 })
        };
    };
    // A flight, a stop without a location, and the return of a car driven from 2 to 3.
    const nodes = [makeItem('segment-7', 0), makeItem('segment-8', 100), makeItem('segment-9-return', 2000)];
    const timeline = { querySelectorAll: () => nodes, getBoundingClientRect: () => ({ right: 500 }) };
    const shown = [];
    const root = makeNode({
        dataset: {},
        querySelector: selector => selector === '[data-route-map-data]'
            ? { content: { textContent: JSON.stringify({ items: { 7: [0, 1], 9: [2, 3] }, i18n: { show_on_map: 'Show on map' } }) } }
            : (selector === '[data-map-load]' ? { addEventListener() {} } : null),
        dispatchEvent(event) { if (event.type === 'route-map-show') shown.push(event.detail); }
    });
    const content = { hidden: false, querySelector: () => root, getBoundingClientRect: () => ({ left: 520 }) };
    const toggle = { addEventListener() {}, getAttribute: () => 'shared-route-map-panel' };
    const scrolls = [];
    const window = {
        innerHeight: 800, scrollY: 0, addEventListener() {}, clearTimeout() {},
        setTimeout(callback) { callback(); return 1; },
        requestAnimationFrame(callback) { callback(); return 0; },
        getComputedStyle: () => ({ position: 'sticky', top: '18px' }),
        matchMedia: () => ({ matches: true }),
        scrollTo(options) { scrolls.push(options); }
    };
    vm.runInNewContext(fs.readFileSync('assets/js/map.js', 'utf8'), {
        window, Event,
        CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init.detail; } },
        document: {
            documentElement: { scrollHeight: 5000 },
            createElement: () => makeNode({}),
            getElementById: id => id === 'timeline' ? timeline : content,
            querySelectorAll: selector => selector === '[data-shared-map-toggle]' ? [toggle] : [root]
        }
    });

    // Only items with a place get a button, numbered like their pins.
    root.listeners['route-map-rendered']({ detail: { numbers: { 0: 1, 1: 2, 2: 3, 3: 4 } } });
    assert.deepEqual(buttons.map(button => button.textContent), ['1–2', '4']);

    // The item without a location is being read: the map stays on the last known place.
    assert.equal(nodes[1].classes.has('is-on-map'), true);
    assert.deepEqual(Array.from(shown.at(-1).indexes), [0, 1]);

    buttons[1].listeners.click();
    assert.deepEqual(Array.from(shown.at(-1).indexes), [3]);
    assert.equal(nodes[1].classes.has('is-on-map'), false);

    root.listeners['route-map-select']({ detail: { index: 0 } });
    assert.equal(nodes[0].classes.has('is-on-map'), true);
    assert.equal(shown.at(-1).keepView, true);
    assert.equal(scrolls.length, 1);
});
