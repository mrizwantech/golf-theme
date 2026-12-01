const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../../plugins/tee-time-nexus-bookings/assets/sms-campaign.js'), 'utf8');

function element() {
    return {
        listeners: {},
        addEventListener(name, callback) { this.listeners[name] = callback; },
        fire(name, event = {}) { this.listeners[name](event); },
    };
}

function setup() {
    const form = element();
    const controls = { hidden: true };
    const search = element();
    search.value = '';
    const count = { textContent: '' };
    const error = { textContent: '' };
    const json = { value: '' };
    const select = element();
    const clear = element();
    const rows = ['Alice +15555550101 alice@example.test', 'Bob +15555550102 bob@example.test'].map((text, index) => {
        const row = { textContent: text, hidden: false };
        const checkbox = element();
        checkbox.checked = false;
        checkbox.disabled = false;
        checkbox.value = '+1555555010' + (index + 1);
        checkbox.closest = () => row;
        checkbox.focus = () => { checkbox.focused = true; };
        row.querySelector = () => checkbox;
        row.checkbox = checkbox;
        return row;
    });
    form.querySelectorAll = (selector) => selector === '.ttn-sms-recipient' ? rows : rows.map((row) => row.checkbox);
    const elements = {
        'ttn-sms-campaign-form': form,
        'ttn-sms-controls': controls,
        'ttn-sms-search': search,
        'ttn-sms-selected-count': count,
        'ttn-sms-selection-error': error,
        'ttn-sms-recipient-json': json,
        'ttn-sms-select-visible': select,
        'ttn-sms-clear': clear,
    };
    const window = element();
    vm.runInNewContext(source, { document: { getElementById: (id) => elements[id] }, window });
    return { form, controls, search, count, error, json, select, clear, rows, window };
}

const page = setup();
assert.equal(page.controls.hidden, false);
assert.equal(page.count.textContent, '0 selected');
let prevented = false;
page.form.fire('submit', { preventDefault() { prevented = true; } });
assert.equal(prevented, true, 'An empty selection must not submit');
assert.match(page.error.textContent, /Select at least one/);

page.search.value = 'alice';
page.search.fire('input');
assert.equal(page.rows[1].hidden, true);
page.select.fire('click');
assert.equal(page.rows[0].checkbox.checked, true);
assert.equal(page.rows[1].checkbox.checked, false);
page.search.value = 'bob';
page.search.fire('input');
page.select.fire('click');
assert.equal(page.count.textContent, '2 selected (1 hidden)');
page.form.fire('submit', { preventDefault() { throw new Error('Selected recipients must submit'); } });
assert.deepEqual(JSON.parse(page.json.value), ['+15555550101', '+15555550102']);
assert.ok(page.rows.every((row) => row.checkbox.disabled), 'Only the JSON selection is submitted when JavaScript is active');
page.window.fire('pageshow');
assert.ok(page.rows.every((row) => !row.checkbox.disabled), 'Back navigation restores checkboxes');
page.clear.fire('click');
assert.equal(page.count.textContent, '0 selected');
console.log('Twilio campaign UI tests passed.');
