const assert = require('node:assert/strict');
const fs = require('node:fs');
const test = require('node:test');
const vm = require('node:vm');

function tick() {
    return new Promise(resolve => setImmediate(resolve));
}

test('trip.js confirms destructive forms via native dialog without window.confirm', () => {
    let submitListener;
    let closeListener;
    let confirmCalled = false;
    let modalShown = 0;
    let requestSubmits = 0;
    const messageNode = { textContent: '' };
    const dialog = {
        returnValue: '',
        querySelector(selector) { return selector === '[data-confirm-message]' ? messageNode : null; },
        addEventListener(name, handler) { if (name === 'close') closeListener = handler; },
        showModal() { modalShown++; }
    };
    const form = {
        closest(selector) { return selector === 'form[data-confirm]' ? form : null; },
        getAttribute(name) { return name === 'data-confirm' ? 'Delete this travel plan?' : ''; },
        requestSubmit() {
            requestSubmits++;
            const event = { target: form, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
            submitListener(event);
            assert.equal(event.defaultPrevented, false);
        }
    };
    vm.runInNewContext(fs.readFileSync('assets/js/trip.js', 'utf8'), {
        window: {
            addEventListener() {},
            confirm() { confirmCalled = true; return true; }
        },
        document: {
            getElementById(id) { return id === 'travel-app-confirm-dialog' ? dialog : null; },
            addEventListener(name, handler) { if (name === 'submit') submitListener = handler; },
            querySelector() { return null; },
            querySelectorAll() { return []; }
        },
        navigator: {},
        WeakSet
    });

    const firstEvent = { target: form, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
    submitListener(firstEvent);
    assert.equal(firstEvent.defaultPrevented, true);
    assert.equal(confirmCalled, false);
    assert.equal(modalShown, 1);
    assert.equal(messageNode.textContent, 'Delete this travel plan?');

    dialog.returnValue = 'cancel';
    closeListener();
    assert.equal(requestSubmits, 0);
    assert.equal(dialog.returnValue, '');

    submitListener({ target: form, preventDefault() {} });
    dialog.returnValue = 'confirm';
    closeListener();
    assert.equal(requestSubmits, 1);
    assert.equal(dialog.returnValue, '');
    assert.equal(modalShown, 2);
});

test('trip.js shows inline lodging range error and honors reduced motion on prefill scroll', () => {
    let prefillClick;
    let boxChange;
    let alertCalled = false;
    let scrollArgs = null;
    const errorNode = { textContent: '', hidden: true };
    const nights = [
        { value: '2026-08-01', checked: true },
        { value: '2026-08-03', checked: true }
    ].map(night => ({
        ...night,
        closest() { return { querySelector() { return { value: 'Berlin' }; } }; }
    }));
    const checkerBox = {
        querySelector(selector) { return selector === '[data-lodging-error]' ? errorNode : null; },
        querySelectorAll(selector) { return selector === '[data-lodging-night]:checked' ? nights.filter(n => n.checked) : []; },
        addEventListener(name, handler) { if (name === 'change') boxChange = handler; }
    };
    const prefillButton = {
        closest(selector) { return selector === '[data-lodging-checker-box]' ? checkerBox : null; },
        addEventListener(name, handler) { if (name === 'click') prefillClick = handler; }
    };
    const toggleButton = { addEventListener() {}, setAttribute() {} };
    const fields = {
        segment_title: { value: '', focus() {}, select() {} },
        segment_type: { value: '' },
        segment_location: { value: '' },
        segment_date: { value: '' },
        segment_end_date: { value: '' },
        segment_details: { value: '' }
    };
    const addForm = {
        hasAttribute() { return true; },
        removeAttribute() {},
        setAttribute() {},
        querySelector(selector) {
            const match = selector.match(/name="([^"]+)"/);
            return match ? fields[match[1]] : null;
        },
        scrollIntoView(args) { scrollArgs = args; }
    };

    vm.runInNewContext(fs.readFileSync('assets/js/trip.js', 'utf8'), {
        window: {
            travelAppTripData: { continuousLodgingRange: 'Select one continuous range.' },
            matchMedia(query) { return { matches: query === '(prefers-reduced-motion: reduce)' }; },
            addEventListener() {},
            alert() { alertCalled = true; }
        },
        document: {
            getElementById(id) { return id === 'add-item-form' ? addForm : null; },
            addEventListener() {},
            querySelector(selector) {
                if (selector === '[data-add-item-toggle]') return toggleButton;
                if (selector === '[data-lodging-checker-box]') return checkerBox;
                return null;
            },
            querySelectorAll(selector) { return selector === '[data-lodging-prefill]' ? [prefillButton] : []; }
        },
        navigator: {},
        WeakSet
    });

    prefillClick();
    assert.equal(alertCalled, false);
    assert.equal(errorNode.hidden, false);
    assert.equal(errorNode.textContent, 'Select one continuous range.');

    boxChange({ target: { matches(selector) { return selector === '[data-lodging-night]'; } } });
    assert.equal(errorNode.hidden, true);
    assert.equal(errorNode.textContent, '');

    nights[1].value = '2026-08-02';
    prefillClick();
    assert.equal(scrollArgs.behavior, 'auto');
    assert.equal(scrollArgs.block, 'start');
    assert.equal(fields.segment_date.value, '2026-08-01');
    assert.equal(fields.segment_end_date.value, '2026-08-03');
});

test('index.js reports clipboard failure without window.prompt or false Copied label', async () => {
    let clickHandler;
    let promptCalled = false;
    const status = { textContent: '' };
    const button = {
        textContent: 'Copy URL',
        getAttribute(name) { return name === 'data-copy-url' ? 'https://example.test/cal.ics' : ''; },
        addEventListener(name, handler) { if (name === 'click') clickHandler = handler; }
    };
    const control = {
        querySelector(selector) {
            if (selector === '[data-copy-url]') return button;
            if (selector === '[data-copy-status]') return status;
            return null;
        }
    };

    vm.runInNewContext(fs.readFileSync('assets/js/index.js', 'utf8'), {
        window: {
            travelAppIndexData: { copyUrl: 'Copy URL', copyFailed: 'Copy failed.' },
            setTimeout() { return 1; },
            clearTimeout() {},
            prompt() { promptCalled = true; }
        },
        document: {
            getElementById() { return null; },
            querySelector(selector) { return selector === '[data-calendar-subscription]' ? control : null; }
        },
        navigator: {
            clipboard: {
                writeText() { return Promise.reject(new Error('denied')); }
            }
        }
    });

    clickHandler();
    await tick();
    assert.equal(promptCalled, false);
    assert.equal(button.textContent, 'Copy URL');
    assert.equal(status.textContent, 'Copy failed.');
});

test('share links open with the map only when the option is checked, and never for calendars', async () => {
    const copied = [];
    const option = { checked: false };
    const makeButton = (kind, url) => {
        const attributes = { 'data-share-kind': kind, 'data-share-mode': 'fellow', 'data-share-url': url };
        return {
            textContent: kind, classList: { add() {}, remove() {} },
            getAttribute: name => attributes[name] || null,
            setAttribute(name, value) { attributes[name] = value; },
            addEventListener(name, handler) { this.click = handler; }
        };
    };
    const timeline = makeButton('timeline', 'https://example.com/share/2/?token=abc');
    const calendar = makeButton('calendar', 'https://example.com/?travel_app_calendar=2');
    const control = {
        querySelector: selector => selector === '[data-share-with-map]' ? option : null,
        querySelectorAll: selector => selector === '[data-share-copy]' ? [timeline, calendar] : [],
        getAttribute: () => ''
    };
    vm.runInNewContext(fs.readFileSync('assets/js/trip.js', 'utf8'), {
        URL, URLSearchParams, WeakSet,
        window: { addEventListener() {}, setTimeout() {}, clearTimeout() {}, location: { href: 'https://example.com/' } },
        document: {
            getElementById: () => null, addEventListener() {},
            querySelector: selector => selector === '[data-share-control]' ? control : null,
            querySelectorAll: () => []
        },
        navigator: { clipboard: { writeText: async url => { copied.push(url); } } }
    });
    timeline.click();
    option.checked = true;
    timeline.click();
    calendar.click();
    await tick();
    assert.deepEqual(copied, [
        'https://example.com/share/2/?token=abc',
        'https://example.com/share/2/?token=abc&map=1',
        'https://example.com/?travel_app_calendar=2'
    ]);
});
