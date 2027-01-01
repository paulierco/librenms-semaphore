'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const rawBlade = fs.readFileSync(path.join(__dirname, '..', 'resources', 'views', 'hooks', 'task-script.blade.php'), 'utf8');
const startIdx = rawBlade.indexOf('<script>');
const endIdx = rawBlade.indexOf('</script>', startIdx + 8);
assert.ok(startIdx !== -1 && endIdx !== -1, 'Could not locate inline <script> block in task-script.blade.php');
const script = rawBlade.slice(startIdx + 8, endIdx);

const moduleScripts = ['console-controls.js', 'console-highlight.js', 'adhoc-table.js', 'report-viewer.js', 'change-impact.js', 'task-poller.js']
    .map(f => fs.readFileSync(path.join(__dirname, '..', 'resources', 'js', f), 'utf8'));

function makeEl(extra = {}) {
    const handlers = {};
    const attrs = {};
    let _text = extra.textContent || '';
    const el = {
        hidden: false,
        disabled: false,
        checked: false,
        required: false,
        value: '',
        className: '',
        placeholder: '',
        href: '',
        scrollTop: 0,
        scrollHeight: 200,
        style: {},
        dataset: {},
        children: [],
        handlers,
        attrs,
        get textContent() { return _text; },
        set textContent(v) { _text = String(v); this.children = []; },
        classList: {
            _set: new Set(),
            toggle(c, force) {
                const on = force === undefined ? !this._set.has(c) : !!force;
                if (on) this._set.add(c); else this._set.delete(c);
                return on;
            },
            add(c) { this._set.add(c); },
            remove(c) { this._set.delete(c); },
            contains(c) { return this._set.has(c); },
        },
        appendChild(c) {
            if (c && c.isFragment) {
                (c.children || []).forEach(child => { child.parentNode = this; this.children.push(child); });
                return c;
            }
            if (c && typeof c === 'object') c.parentNode = this;
            this.children.push(c);
            return c;
        },
        replaceChild(newNode, oldNode) {
            const idx = this.children.indexOf(oldNode);
            if (idx >= 0) {
                if (newNode && newNode.isFragment) {
                    (newNode.children || []).forEach(child => { child.parentNode = this; });
                    this.children.splice(idx, 1, ...(newNode.children || []));
                } else {
                    if (newNode && typeof newNode === 'object') newNode.parentNode = this;
                    this.children.splice(idx, 1, newNode);
                }
            }
            return oldNode;
        },
        setAttribute(k, v) { attrs[k] = String(v); this[k] = v; },
        getAttribute(k) { return attrs[k] ?? null; },
        addEventListener(ev, fn) { handlers[ev] = fn; },
        querySelectorAll(sel) {
            const out = [];
            const walk = node => {
                (node.children || []).forEach(c => {
                    if (sel === '[data-sem-survey-field]' && c.getAttribute && c.getAttribute('data-sem-survey-field')) out.push(c);
                    walk(c);
                });
            };
            walk(this);
            return out;
        },
        ...extra,
    };
    return el;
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
    const diffBox = makeEl({ checked: true });
    const debugBox = makeEl({ checked: false });
    const noteInput = makeEl({ value: 'Nightly maintenance' });
    const tagsInput = makeEl({ value: 'upgrade' });
    const skipTagsInput = makeEl({ value: 'reboot' });
    const branchInput = makeEl({ value: 'main' });
    const confirmBox = makeEl({ hidden: true });
    const confirmInput = makeEl({ value: 'sw1.lan' });
    const formError = makeEl({ hidden: true });
    const submitBtn = makeEl();
    const tplMeta = makeEl();
    const surveyContainer = makeEl({ hidden: true });
    const logPanel = makeEl({ hidden: true });
    const logTitle = makeEl();
    const logStatus = makeEl();
    const logMeta = makeEl();
    const consoleEl = makeEl();
    const logSearch = makeEl();
    const logMatches = makeEl();
    const autoScrollBox = makeEl({ checked: true });
    const recapPanel = makeEl({ hidden: true });
    const validationPanel = makeEl({ hidden: true });
    const validateBtn = makeEl({ hidden: true, textContent: 'Re-validate now' });
    const rediscoverBtn = makeEl({ hidden: true });
    const formNotice = makeEl({ hidden: true });
    const stopBtn = makeEl({ hidden: true });
    const downloadLink = makeEl({ hidden: true });
    const extLink = makeEl({ hidden: true });
    const schedBadge = makeEl({ textContent: 'Active' });
    const schedBtn = makeEl({ dataset: { semToggleSched: '11', semSchedActive: '1' }, textContent: 'Pause' });
    const viewAllBtn = makeEl({ dataset: { semViewFilter: 'all' } });
    const viewUpgradeBtn = makeEl({ dataset: { semViewFilter: '8' } });
    const cardBackup = makeEl({ dataset: { semTplCard: '1', semTplText: 'backup config', semTplOs: '0', semTplView: '7' } });
    const cardUpgrade = makeEl({ dataset: { semTplCard: '2', semTplText: 'upgrade switch os', semTplOs: '1', semTplView: '8' } });
    const inspectBtn = makeEl({ dataset: { semInspectTpl: '2' } });
    const rerunBtn = makeEl({
        dataset: {
            semRerunTpl: '2',
            semRerunParams: JSON.stringify({
                template_id: 2, dry_run: true, diff: false, debug: true,
                tags: 'backup', skip_tags: 'reboot', git_branch: 'dev',
                survey: { target_version: '7.18' },
            }),
        },
    });
    const inspectorPanel = makeEl({ hidden: true });
    const inspectorTitle = makeEl();
    const inspectorMeta = makeEl();
    const inspectorLinks = makeEl();
    const inspectorTbody = makeEl();
    const inspectorClose = makeEl();

    const form = makeEl({
        querySelector: s => ({
            'input[name="diff"]': diffBox,
            'input[name="debug"]': debugBox,
            'input[name="note"]': noteInput,
            'input[name="tags"]': tagsInput,
            'input[name="skip_tags"]': skipTagsInput,
            'input[name="git_branch"]': branchInput,
        })[s] || null,
    });

    const templatesPayload = {
        textContent: JSON.stringify([{
            id: 2,
            name: 'Upgrade Switch OS',
            playbook: 'upgrade.yml',
            repository_id: 1,
            inventory_id: 2,
            environment_id: 3,
            allowBranch: true,
            surveyVars: [{ name: 'target_version', title: 'Target version', type: 'string', required: true, values: [] }],
        }]),
    };
    const projectInfoPayload = {
        textContent: JSON.stringify({
            repositories: [{ id: 1, name: 'Net Playbooks' }],
            inventories: [{ id: 2, name: 'LibreNMS Dynamic' }],
            environments: [{ id: 3, name: 'Prod Switches' }],
        }),
    };

    const elements = {
        '[data-sem-run-form]': form,
        '[data-sem-template]': tplSelect,
        '[data-sem-dry-run]': dryRunBox,
        '[data-sem-tpl-meta]': tplMeta,
        '[data-sem-survey-container]': surveyContainer,
        '[data-sem-templates-payload]': templatesPayload,
        '[data-sem-project-info-payload]': projectInfoPayload,
        '[data-sem-inspector-panel]': inspectorPanel,
        '[data-sem-inspector-title]': inspectorTitle,
        '[data-sem-inspector-meta]': inspectorMeta,
        '[data-sem-inspector-links]': inspectorLinks,
        '[data-sem-inspector-tbody]': inspectorTbody,
        '[data-sem-inspector-close]': inspectorClose,
        '[data-sem-confirm-box]': confirmBox,
        '[data-sem-confirm-input]': confirmInput,
        '[data-sem-form-error]': formError,
        '[data-sem-form-notice]': formNotice,
        '[data-sem-submit]': submitBtn,
        '[data-sem-log-panel]': logPanel,
        '[data-sem-log-title]': logTitle,
        '[data-sem-log-status]': logStatus,
        '[data-sem-log-meta]': logMeta,
        '[data-sem-console]': consoleEl,
        '[data-sem-log-search]': logSearch,
        '[data-sem-log-matches]': logMatches,
        '[data-sem-autoscroll]': autoScrollBox,
        '[data-sem-recap-panel]': recapPanel,
        '[data-sem-validation-panel]': validationPanel,
        '[data-sem-validate-btn]': validateBtn,
        '[data-sem-rediscover]': rediscoverBtn,
        '[data-sem-stop]': stopBtn,
        '[data-sem-download-log]': downloadLink,
        '[data-sem-external]': extLink,
        '[data-sem-sched-badge="11"]': schedBadge,
    };

    const root = {
        dataset: {
            semCsrf: 'csrf123',
            semMode: 'device',
            semProjectId: '3',
            semRunUrl: '/plugin/semaphore/device/12/run',
            semValidateUrlTemplate: '/plugin/semaphore/tasks/999999/validate',
            semOxidizedDiffUrlTemplate: '/plugin/semaphore/tasks/999999/oxidized-diff',
            semRediscoverUrl: '/plugin/semaphore/device/12/rediscover',
            semTaskUrlTemplate: '/plugin/semaphore/tasks/999999',
            semDownloadUrlTemplate: '/plugin/semaphore/tasks/999999/download',
            semStopUrlTemplate: '/plugin/semaphore/tasks/999999/stop',
            semScheduleUrlTemplate: '/plugin/semaphore/schedules/999999/toggle',
            semTplTasksUrlTemplate: '/plugin/semaphore/templates/999999/tasks',
            semCanRun: '1',
        },
        querySelector: s => elements[s] || null,
        querySelectorAll: s => ({
            '[data-sem-toggle-sched]': [schedBtn],
            '[data-sem-view-filter]': [viewAllBtn, viewUpgradeBtn],
            '[data-sem-tpl-card]': [cardBackup, cardUpgrade],
            '[data-sem-inspect-tpl]': [inspectBtn],
            '[data-sem-rerun-tpl]': [rerunBtn],
        })[s] || [],
    };

    const fetchCalls = [];
    let cleared = false;
    const fakeFetch = async (url, opts) => {
        fetchCalls.push({ url, opts });
        if (url.endsWith('/run')) {
            return { ok: true, json: async () => ({ ok: true, task: { id: 77, status: 'running' } }) };
        }
        if (url.includes('/schedules/11/toggle')) {
            return { ok: true, json: async () => ({ ok: true, active: false }) };
        }
        if (url.includes('/templates/2/tasks')) {
            return {
                ok: true,
                json: async () => ({
                    ok: true,
                    tasks: [{ id: 201, status: 'success', limit: 'sw1.lan', message: 'Pre-check', created: '2026-12-05T11:30:00Z' }],
                }),
            };
        }
        if (url.endsWith('/rediscover')) {
            return { ok: true, json: async () => ({ ok: true, message: 'Scheduled LibreNMS discovery for sw1.lan.' }) };
        }
        return {
            ok: true,
            json: async () => ({
                ok: true,
                terminal: true,
                hasBeforeSnapshot: true,
                validationState: 'validation_pending',
                validation: null,
                oxidizedChanges: {},
                task: { id: 77, status: 'success', limit: 'sw1.lan', dry_run: false, diff: true, durationSeconds: 12, url: 'https://sem.test/t/77' },
                lines: [
                    { raw: '\x1B[32mok: [sw1.lan]\x1B[0m', output: 'ok: [sw1.lan]' },
                    { raw: '\x1B[33mchanged: [sw1.lan]\x1B[0m', output: 'changed: [sw1.lan]' },
                    { raw: 'PLAY RECAP *****', output: 'PLAY RECAP *****' },
                    { raw: 'sw1.lan : ok=2 changed=1 unreachable=0 failed=0 skipped=0', output: 'sw1.lan : ok=2 changed=1 unreachable=0 failed=0 skipped=0' },
                ],
            }),
        };
    };

    const doc = {
        title: 'LibreNMS Automation',
        hidden: false,
        body: { classList: { add: () => {}, remove: () => {}, contains: () => false } },
        addEventListener: () => {},
        removeEventListener: () => {},
        execCommand: () => false,
        querySelector: s => s === '[data-sem-root]' ? root : null,
        createElement: tag => makeEl({ tag }),
        createTextNode: text => ({ nodeType: 3, nodeValue: text, textContent: text, parentNode: null }),
        createDocumentFragment: () => ({
            nodeType: 11,
            isFragment: true,
            children: [],
            appendChild(c) {
                if (c && c.isFragment) {
                    (c.children || []).forEach(child => this.children.push(child));
                } else {
                    this.children.push(c);
                }
                return c;
            },
        }),
        createTreeWalker(rootEl) {
            const nodes = [];
            const walk = node => {
                (node.children || []).forEach(c => {
                    if (c && c.nodeType === 3) nodes.push(c);
                    else if (c) walk(c);
                });
            };
            walk(rootEl);
            let i = 0;
            return { nextNode() { return i < nodes.length ? nodes[i++] : null; } };
        },
    };

    let scheduledPolls = 0;
    const winCtx = { innerHeight: 900, addEventListener: () => {}, removeEventListener: () => {} };
    const vmContext = vm.createContext({
        window: winCtx,
        document: doc,
        fetch: fakeFetch,
        setInterval: () => 42,
        clearInterval: () => { cleared = true; },
        setTimeout: () => { scheduledPolls++; return 1; },
        clearTimeout: () => { cleared = true; },
        navigator: {},
        NodeFilter: { SHOW_TEXT: 4 },
        Date, Math, Number, String, Array, JSON, Intl,
    });
    moduleScripts.forEach(src => vm.runInContext(src, vmContext));
    vm.runInContext(script, vmContext);

    // Dynamic survey field rendered and editable.
    assert.equal(surveyContainer.hidden, false);
    const surveyFields = surveyContainer.querySelectorAll('[data-sem-survey-field]');
    assert.equal(surveyFields.length, 1);
    surveyFields[0].value = '7.17';

    // Submit form and verify diff, tags, branch, and survey JSON are sent.
    await form.handlers.submit({ preventDefault() {} });
    await new Promise(r => setImmediate(r));

    const sentBody = JSON.parse(fetchCalls[0].opts.body);
    assert.equal(sentBody.diff, true);
    assert.equal(sentBody.tags, 'upgrade');
    assert.equal(sentBody.skip_tags, 'reboot');
    assert.equal(sentBody.git_branch, 'main');
    assert.deepEqual(sentBody.survey, { target_version: '7.17' });

    // Colored ANSI spans rendered safely + download link + PLAY RECAP + Force discovery button.
    assert.equal(logPanel.hidden, false);
    assert.equal(consoleEl.children.length, 4);
    assert.match(consoleEl.children[0].children[0].className, /sem-ansi-green/);
    assert.match(downloadLink.href, /\/tasks\/77\/download\?project=3/);
    assert.equal(recapPanel.hidden, false);
    assert.equal(validationPanel.hidden, false);
    assert.equal(validateBtn.hidden, false);
    assert.equal(validateBtn.textContent, 'Re-validate now');
    assert.equal(rediscoverBtn.hidden, false);
    assert.equal(scheduledPolls, 1); // one final-drain re-fetch is scheduled after terminal status
    assert.match(doc.title, /^✓ #77 success — LibreNMS Automation$/);

    // Force LibreNMS discovery button triggers rediscover endpoint.
    await rediscoverBtn.handlers.click();
    assert.equal(rediscoverBtn.textContent, 'Discovery scheduled');
    assert.equal(formNotice.hidden, false);

    // In-log search filters console output.
    logSearch.value = 'changed:';
    logSearch.handlers.input();
    assert.equal(consoleEl.children.length, 1);
    assert.equal(logMatches.textContent, '1 matching line');

    // Schedule pause/resume toggle updates badge and button text.
    await schedBtn.handlers.click();
    assert.equal(schedBtn.textContent, 'Resume');
    assert.equal(schedBadge.textContent, 'Paused');

    // Semaphore Views filter pills filter template cards by view_id.
    viewUpgradeBtn.handlers.click();
    assert.equal(cardBackup.hidden, true);
    assert.equal(cardUpgrade.hidden, false);
    viewAllBtn.handlers.click();
    assert.equal(cardBackup.hidden, false);

    // Template Inspector loads linked repo/inv/env names + per-template runs.
    await inspectBtn.handlers.click();
    await new Promise(r => setImmediate(r));
    assert.equal(inspectorPanel.hidden, false);
    assert.match(inspectorLinks.textContent, /Net Playbooks/);
    assert.match(inspectorLinks.textContent, /LibreNMS Dynamic/);
    assert.equal(inspectorTbody.children.length, 1);

    // Full Re-run parameter replay restores flags, tags, branch, and non-secret survey vars.
    rerunBtn.handlers.click();
    assert.equal(dryRunBox.checked, true);
    assert.equal(diffBox.checked, false);
    assert.equal(debugBox.checked, true);
    assert.equal(tagsInput.value, 'backup');
    assert.equal(branchInput.value, 'dev');
    assert.equal(surveyContainer.querySelectorAll('[data-sem-survey-field]')[0].value, '7.18');

    console.log('PASS Semaphore v0.8.0 task script: survey vars, advanced flags, ANSI color renderer, PLAY RECAP, tab title badge, rediscover, log search, download, schedule toggle, view pills, template inspector, and full parameter replay');
}

main().catch(err => { console.error(err); process.exitCode = 1; });
