'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '..', 'resources', 'views', 'hooks', 'task-script.blade.php'), 'utf8')
    .match(/<script>([\s\S]*?)<\/script>/)[1];

function makeEl(extra = {}) {
    const handlers = {};
    return {
        hidden: false,
        disabled: false,
        checked: false,
        required: false,
        value: '',
        textContent: '',
        className: '',
        placeholder: '',
        href: '',
        scrollTop: 0,
        scrollHeight: 200,
        style: {},
        dataset: {},
        children: [],
        handlers,
        appendChild(c) { this.children.push(c); return c; },
        setAttribute(k, v) { this[k] = v; },
        addEventListener(ev, fn) { handlers[ev] = fn; },
        ...extra,
    };
}

async function main() {
    const tplSelect = makeEl({
        value: '2',
        selectedIndex: 0,
        options: [
            { value: '2', textContent: 'Upgrade Switch OS', dataset: { requiresConfirm: '1', desc: 'Firmware upgrade', playbook: 'upgrade.yml' } },
        ],
    });
    const dryRunBox = makeEl({ checked: false });
    const debugBox = makeEl({ checked: false });
    const noteInput = makeEl({ value: 'Nightly maintenance' });
    const confirmBox = makeEl({ hidden: true });
    const confirmInput = makeEl({ value: 'sw1.lan' });
    const formError = makeEl({ hidden: true });
    const submitBtn = makeEl();
    const tplMeta = makeEl();
    const logPanel = makeEl({ hidden: true });
    const logTitle = makeEl();
    const logStatus = makeEl();
    const logMeta = makeEl();
    const consoleEl = makeEl();
    const stopBtn = makeEl({ hidden: true });
    const extLink = makeEl({ hidden: true });

    const form = makeEl({
        querySelector: s => s === 'input[name="debug"]' ? debugBox : s === 'input[name="note"]' ? noteInput : null,
    });

    const elements = {
        '[data-sem-run-form]': form,
        '[data-sem-template]': tplSelect,
        '[data-sem-dry-run]': dryRunBox,
        '[data-sem-tpl-meta]': tplMeta,
        '[data-sem-confirm-box]': confirmBox,
        '[data-sem-confirm-input]': confirmInput,
        '[data-sem-form-error]': formError,
        '[data-sem-submit]': submitBtn,
        '[data-sem-log-panel]': logPanel,
        '[data-sem-log-title]': logTitle,
        '[data-sem-log-status]': logStatus,
        '[data-sem-log-meta]': logMeta,
        '[data-sem-console]': consoleEl,
        '[data-sem-stop]': stopBtn,
        '[data-sem-external]': extLink,
    };

    const root = {
        dataset: {
            semCsrf: 'csrf123',
            semMode: 'device',
            semRunUrl: '/plugin/semaphore/device/12/run',
            semTaskUrlTemplate: '/plugin/semaphore/tasks/999999',
            semStopUrlTemplate: '/plugin/semaphore/tasks/999999/stop',
            semCanRun: '1',
        },
        querySelector: s => elements[s] || null,
        querySelectorAll: () => [],
    };

    const fetchCalls = [];
    let cleared = false;
    const fakeFetch = async (url, opts) => {
        fetchCalls.push({ url, opts });
        if (url.endsWith('/run')) {
            return { ok: true, json: async () => ({ ok: true, task: { id: 77, status: 'running' } }) };
        }
        return {
            ok: true,
            json: async () => ({
                ok: true,
                terminal: true,
                task: { id: 77, status: 'success', limit: 'sw1.lan', dry_run: false, durationSeconds: 12, url: 'https://sem.test/t/77' },
                lines: [{ output: 'PLAY [Upgrade]' }, { output: 'ok=2 changed=1' }],
            }),
        };
    };

    vm.runInNewContext(script, {
        document: { querySelector: s => s === '[data-sem-root]' ? root : null, createElement: () => makeEl() },
        fetch: fakeFetch,
        setInterval: () => 42,
        clearInterval: () => { cleared = true; },
        setTimeout: () => 1,
        navigator: {},
        Number, String, Array, JSON,
    });

    // Confirmation box is visible for upgrade template when dry-run is unchecked.
    assert.equal(confirmBox.hidden, false);
    assert.equal(confirmInput.required, true);
    assert.match(tplMeta.textContent, /upgrade\.yml/);

    // Enabling dry-run hides typed confirmation requirement.
    dryRunBox.checked = true;
    dryRunBox.handlers.change();
    assert.equal(confirmBox.hidden, true);
    assert.equal(confirmInput.required, false);

    // Submitting form triggers POST and opens live console log viewer.
    dryRunBox.checked = false;
    dryRunBox.handlers.change();
    await form.handlers.submit({ preventDefault() {} });
    await new Promise(r => setImmediate(r));

    assert.equal(fetchCalls[0].url, '/plugin/semaphore/device/12/run');
    assert.equal(fetchCalls[0].opts.headers['X-CSRF-TOKEN'], 'csrf123');
    assert.equal(logPanel.hidden, false);
    assert.equal(logStatus.textContent, 'success');
    assert.match(consoleEl.textContent, /ok=2 changed=1/);
    assert.equal(stopBtn.hidden, true);
    assert.equal(cleared, true);
    console.log('PASS Semaphore task script: confirmation guard, CSRF run trigger, and live console log polling');
}

main().catch(err => { console.error(err); process.exitCode = 1; });
