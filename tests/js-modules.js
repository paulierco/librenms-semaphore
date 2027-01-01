'use strict';

const assert = require('node:assert/strict');
const path = require('node:path');

const consoleControls = require(path.join(__dirname, '..', 'resources', 'js', 'console-controls.js'));
const consoleHighlight = require(path.join(__dirname, '..', 'resources', 'js', 'console-highlight.js'));
const adhocTable = require(path.join(__dirname, '..', 'resources', 'js', 'adhoc-table.js'));
const reportViewer = require(path.join(__dirname, '..', 'resources', 'js', 'report-viewer.js'));
const changeImpact = require(path.join(__dirname, '..', 'resources', 'js', 'change-impact.js'));
const taskPoller = require(path.join(__dirname, '..', 'resources', 'js', 'task-poller.js'));

function makeNode(tag, text = '') {
    const classes = new Set();
    const attrs = {};
    const handlers = {};
    const node = {
        tagName: tag,
        nodeType: tag === '#text' ? 3 : 1,
        nodeValue: tag === '#text' ? text : null,
        _text: text,
        children: [],
        parentNode: null,
        previousElementSibling: null,
        style: {},
        hidden: false,
        title: '',
        href: '',
        className: '',
        classList: {
            add: (...c) => c.forEach(x => classes.add(x)),
            remove: (...c) => c.forEach(x => classes.delete(x)),
            contains: (c) => classes.has(c),
            toggle: (c, force) => {
                const on = force === undefined ? !classes.has(c) : !!force;
                if (on) classes.add(c); else classes.delete(c);
                return on;
            },
        },
        setAttribute: (k, v) => { attrs[k] = String(v); },
        getAttribute: (k) => attrs[k] ?? null,
        addEventListener: (ev, fn) => { handlers[ev] = fn; },
        handlers,
        get textContent() {
            if (node.nodeType === 3) return node.nodeValue || '';
            if (node.children.length === 0) return node._text;
            return node.children.map(c => c.textContent).join('');
        },
        set textContent(v) {
            node._text = String(v);
            node.children = [];
        },
        appendChild(child) {
            if (child.tagName === '#fragment') {
                child.children.forEach(c => node.appendChild(c));
                return child;
            }
            if (node.children.length > 0) {
                child.previousElementSibling = node.children[node.children.length - 1];
            }
            child.parentNode = node;
            node.children.push(child);
            return child;
        },
        replaceChild(newChild, oldChild) {
            const idx = node.children.indexOf(oldChild);
            if (idx === -1) return oldChild;
            const replacement = newChild.tagName === '#fragment' ? newChild.children : [newChild];
            replacement.forEach(c => { c.parentNode = node; });
            node.children.splice(idx, 1, ...replacement);
            return oldChild;
        },
    };
    return node;
}

function makeDoc() {
    const body = makeNode('BODY');
    return {
        body,
        handlers: {},
        addEventListener(ev, fn) { this.handlers[ev] = fn; },
        createElement: (t) => makeNode(t.toUpperCase()),
        createTextNode: (s) => makeNode('#text', String(s)),
        createDocumentFragment: () => makeNode('#fragment'),
        createTreeWalker(root) {
            const list = [];
            (function walk(n) {
                if (n.nodeType === 3) list.push(n);
                (n.children || []).forEach(walk);
            })(root);
            let i = 0;
            return { nextNode: () => (i < list.length ? list[i++] : null) };
        },
    };
}

// 1. console-controls.js tests
assert.equal(consoleControls.clampConsoleFontSize(4), 9);
assert.equal(consoleControls.clampConsoleFontSize(99), 24);
assert.equal(consoleControls.clampConsoleFontSize('bad'), 12);
assert.equal(consoleControls.clampConsoleHeight(50, 900), 160);
assert.equal(consoleControls.clampConsoleHeight(2000, 900), 760);

const doc = makeDoc();
const storage = {};
const win = {
    innerHeight: 900,
    localStorage: {
        getItem: (k) => storage[k] ?? null,
        setItem: (k, v) => { storage[k] = String(v); },
        removeItem: (k) => { delete storage[k]; },
    },
};
const logPanel = makeNode('DIV');
const consoleEl = makeNode('DIV');
const fullscreenBtn = makeNode('BUTTON');
const fontUp = makeNode('BUTTON');
const fontDown = makeNode('BUTTON');

const ctrl = consoleControls.attach({
    logPanel,
    consoleEl,
    fullscreenBtn,
    consoleFontUp: fontUp,
    consoleFontDown: fontDown,
    win,
    doc,
});
fontUp.handlers.click();
assert.equal(ctrl.getFontSize(), 13);
assert.equal(consoleEl.style.fontSize, '13px');
assert.equal(storage['sem-console-font-size'], '13');

fullscreenBtn.handlers.click();
assert.equal(ctrl.consoleIsFullscreen(), true);
assert.equal(fullscreenBtn.getAttribute('aria-pressed'), 'true');
assert.equal(logPanel.classList.contains('sem-log-fullscreen'), true);
assert.equal(doc.body.classList.contains('sem-log-fullscreen-open'), true);
assert.match(fullscreenBtn.textContent, /Exit full screen/);

doc.handlers.keydown({ key: 'Escape', preventDefault() {} });
assert.equal(ctrl.consoleIsFullscreen(), false);
assert.equal(fullscreenBtn.getAttribute('aria-pressed'), 'false');

// 2. console-highlight.js tests
assert.equal(consoleHighlight.semanticConsoleClass('Before'), 'sem-hl-before');
assert.equal(consoleHighlight.semanticConsoleClass('PoE Lost'), 'sem-hl-bad');
assert.equal(consoleHighlight.semanticConsoleClass('PASSED'), 'sem-hl-good');
assert.equal(consoleHighlight.semanticConsoleClass('New/Changed'), 'sem-hl-change');

const line = makeNode('DIV');
line.appendChild(doc.createTextNode('PRE-FLIGHT FAIL: PoE Lost on port 1/1/1'));
consoleHighlight.applySemanticConsoleColors(line, doc);
assert.equal(line.classList.contains('sem-console-result-line'), true);
const spans = line.children.filter(c => c.tagName === 'SPAN');
assert.equal(spans.length, 2);
assert.equal(spans[0].className, 'sem-hl-bad');
assert.equal(spans[0].textContent, 'FAIL');
assert.equal(spans[1].className, 'sem-hl-bad');
assert.equal(spans[1].textContent, 'PoE Lost');

// 3. adhoc-table.js tests
assert.equal(adhocTable.policyPatternMatches('aos8', 'AOS*', false), true);
assert.equal(adhocTable.policyPatternMatches('OS6860N', 'OS6860*', true), true);
assert.equal(adhocTable.policyPatternMatches('os6860n', 'OS6860*', true), false);

const devs = [
    { device_id: 1, hostname: 'sw-10', os: 'aos8', hardware: 'OS6860N', location: 'SiteB', uptime_seconds: 100 },
    { device_id: 2, hostname: 'sw-2', os: 'aos8', hardware: 'OS6860E', location: 'SiteA', uptime_seconds: 500 },
    { device_id: 3, hostname: 'sw-old', os: 'aos6', hardware: 'OS6450', location: 'SiteA', uptime_seconds: 900 },
];
const filtered = adhocTable.filterAndSortDevices(devs, {
    policy: { supported_os: ['aos8'], supported_models: ['OS6860*'] },
    sortKey: 'hostname',
    sortDir: 1,
});
assert.deepEqual(filtered.map(d => d.hostname), ['sw-2', 'sw-10']);

const byUptimeDesc = adhocTable.filterAndSortDevices(devs, { sortKey: 'uptime', sortDir: -1 });
assert.deepEqual(byUptimeDesc.map(d => d.device_id), [3, 2, 1]);

// 4. report-viewer.js tests
assert.equal(reportViewer.formatReportBytes(512), '512 B');
assert.equal(reportViewer.formatReportBytes(2048), '2.0 KB');
assert.equal(reportViewer.reportKindLabel('transcript'), 'CLI transcript');
assert.equal(
    reportViewer.buildReportFileUrl('/tasks/999999/report-file', 42, 'sw1.txt', true, 3),
    '/tasks/42/report-file?file=sw1.txt&download=1&project=3'
);

const panel = makeNode('DIV');
reportViewer.renderTaskReportsPanel(
    panel,
    42,
    { files: [{ host: 'sw1', kind: 'report', name: 'sw1.txt', size: 1024, mtime: 1700000000 }] },
    '/tasks/999999/report-file',
    3,
    doc
);
assert.equal(panel.hidden, false);
assert.match(panel.textContent, /Task #42 reports \(1\)/);
assert.match(panel.textContent, /sw1\.txt/);

// 5. change-impact.js tests
assert.equal(changeImpact.validationBadgeMeta('validation_successful').label, 'passed');
assert.equal(changeImpact.validationBadgeMeta('validation_warnings').badgeClass, 'sem-badge-warn');
assert.equal(changeImpact.validationBadgeMeta('validation_failed').badgeClass, 'sem-badge-err');
assert.equal(changeImpact.validationBadgeMeta('validation_pending').badgeClass, 'sem-badge-run');
assert.equal(changeImpact.validationBadgeMeta('validation_inconclusive').badgeClass, 'sem-badge-muted');
assert.equal(changeImpact.validationBadgeMeta('not_run'), null);

assert.equal(
    changeImpact.formatPortsDown(['1/1/12', '1/1/31'], 2),
    'Ports down after change: 1/1/12, 1/1/31'
);
assert.equal(
    changeImpact.formatPortsDown(['1/1/12', '1/1/31'], 5),
    'Ports down after change: 1/1/12, 1/1/31 (+3 more)'
);

(async () => {
    const impactPanel = makeNode('DIV');

    // Pending state renders pulsing live dot and waiting text
    changeImpact.renderImpactPanel(impactPanel, {
        taskId: 88,
        validation: null,
        validationState: 'validation_pending',
    }, doc);
    assert.equal(impactPanel.hidden, false);
    assert.match(impactPanel.textContent, /Validation pending/);
    assert.match(impactPanel.textContent, /Waiting for LibreNMS to poll/);

    // Failed state with ports down, untrusted SNMP hostname/port name, and optional Oxidized diff
    const xssHost = 'sw-01<img src=x onerror=alert(1)>';
    const xssPort = '1/1/12<script>bad()</script>';
    const fetchedUrls = [];
    changeImpact.renderImpactPanel(impactPanel, {
        taskId: 88,
        projectId: 3,
        validationState: 'validation_failed',
        oxidizedDiffUrlTpl: '/plugin/semaphore/tasks/999999/oxidized-diff',
        oxidizedChanges: {
            [xssHost]: { before: '1111111', after: '2222222', changed_lines: 4 },
        },
        fetchFn: async (url) => {
            fetchedUrls.push(url);
            return {
                ok: true,
                json: async () => ({ ok: true, diff: '-ntp server 10.0.0.1\n+ntp server 10.0.0.2\n' }),
            };
        },
        validation: {
            passed: false,
            outcome: 'validation_failed',
            verdict: 'failed',
            failedChecks: 2,
            warningChecks: 0,
            validatedAt: '2026-12-30T14:05:00Z',
            devices: [{
                device_id: 10,
                hostname: xssHost,
                passed: false,
                verdict: 'failed',
                failedChecks: 2,
                warningChecks: 0,
                ports_down: [xssPort, '1/1/31'],
                ports_down_total: 2,
                summary: {
                    snmp_reachable: true,
                    firmware_before: '8.10.93',
                    firmware_after: '8.10.95',
                    firmware_changed: true,
                    ports_up_before: 48,
                    ports_up_after: 46,
                    ports_down: [xssPort, '1/1/31'],
                    ports_down_total: 2,
                    critical_alerts_before: 0,
                    critical_alerts_after: 1,
                    critical_alerts_new: 1,
                    lldp_before: 6,
                    lldp_after: 5,
                    lldp_lost: 1,
                    lacp_before: 4,
                    lacp_after: 3,
                    lacp_down_before: 0,
                    lacp_down_after: 1,
                    psu_total_before: 2,
                    psu_total_after: 2,
                    psu_failed_before: 0,
                    psu_failed_after: 1,
                    stack_before: 2,
                    stack_after: 2,
                },
                metrics: [
                    { key: 'active_interfaces', label: 'Active interfaces', before: '48', after: '46', status: 'fail' },
                ],
            }],
        },
    }, doc);

    assert.equal(impactPanel.hidden, false);
    assert.match(impactPanel.textContent, /8\.10\.93 → 8\.10\.95/);
    assert.match(impactPanel.textContent, /Ports down after change: 1\/1\/12<script>bad\(\)<\/script>, 1\/1\/31/);
    assert.match(impactPanel.textContent, /\+1 new/);
    assert.match(impactPanel.textContent, /1 lost/);
    assert.match(impactPanel.textContent, /1 down/);
    assert.match(impactPanel.textContent, /1 failed \/ 2/);
    assert.match(impactPanel.textContent, /Config changed: 4 lines/);

    // Verify zero <script> or <img> DOM elements were created (strictly textContent)
    const walkNodes = (n, out = []) => {
        out.push(n);
        (n.children || []).forEach(c => walkNodes(c, out));
        return out;
    };
    const allNodes = walkNodes(impactPanel);
    assert.equal(allNodes.some(n => n.tagName === 'SCRIPT' || n.tagName === 'IMG'), false);

    // Clicking "view diff" fetches oxidized-diff and renders inline pre via textContent
    const diffBtn = allNodes.find(n => n.getAttribute && n.getAttribute('data-sem-ox-diff-btn') === xssHost);
    assert.ok(diffBtn, 'Expected Oxidized view diff toggle button');
    await diffBtn.handlers.click();
    assert.equal(fetchedUrls.length, 1);
    assert.match(fetchedUrls[0], /\/plugin\/semaphore\/tasks\/88\/oxidized-diff\?hostname=/);
    const diffPre = allNodes.find(n => n.tagName === 'PRE');
    assert.ok(diffPre);
    assert.equal(diffPre.hidden, false);
    assert.match(diffPre.textContent, /\+ntp server 10\.0\.0\.2/);
    // Clicking again hides the diff
    await diffBtn.handlers.click();
    assert.equal(diffPre.hidden, true);

    // When Oxidized is NOT configured (empty oxidizedChanges), no Oxidized row/button is rendered
    const noOxPanel = makeNode('DIV');
    changeImpact.renderImpactPanel(noOxPanel, {
        taskId: 89,
        validationState: 'validation_warnings',
        oxidizedChanges: {},
        validation: {
            passed: true,
            outcome: 'validation_warnings',
            verdict: 'warnings',
            failedChecks: 0,
            warningChecks: 1,
            devices: [{
                device_id: 10,
                hostname: 'sw-clean',
                passed: true,
                verdict: 'warnings',
                failedChecks: 0,
                warningChecks: 1,
                ports_down: ['1/1/9'],
                ports_down_total: 1,
                summary: {
                    snmp_reachable: true,
                    firmware_before: '8.10.95',
                    firmware_after: '8.10.95',
                    firmware_changed: false,
                    ports_up_before: 24,
                    ports_up_after: 24,
                    ports_down: ['1/1/9'],
                    ports_down_total: 1,
                    critical_alerts_before: 0,
                    critical_alerts_after: 0,
                    critical_alerts_new: 0,
                    lldp_before: 4,
                    lldp_after: 4,
                    lldp_lost: 0,
                    lacp_before: 0,
                    lacp_after: 0,
                    lacp_down_before: 0,
                    lacp_down_after: 0,
                    psu_total_before: 0,
                    psu_total_after: 0,
                    psu_failed_before: 0,
                    psu_failed_after: 0,
                    stack_before: 0,
                    stack_after: 0,
                },
                metrics: [],
            }],
        },
    }, doc);
    assert.doesNotMatch(noOxPanel.textContent, /Config changed/);
    assert.match(noOxPanel.textContent, /1 warning/);

    // Inconclusive state displays reason & stale devices
    const incPanel = makeNode('DIV');
    changeImpact.renderImpactPanel(incPanel, {
        taskId: 90,
        validationState: 'validation_inconclusive',
        validation: {
            passed: false,
            outcome: 'validation_inconclusive',
            verdict: 'inconclusive',
            inconclusiveReason: 'Inconclusive – no fresh poll within 30 min',
            staleDevices: ['sw-slow-1'],
            devices: [],
        },
    }, doc);
    assert.match(incPanel.textContent, /Inconclusive – no fresh poll/);
    assert.match(incPanel.textContent, /sw-slow-1/);

    // Failed unreachable-at-timeout state renders failureReason banner via textContent
    const failReasonPanel = makeNode('DIV');
    changeImpact.renderImpactPanel(failReasonPanel, {
        taskId: 91,
        validationState: 'validation_failed',
        validation: {
            passed: false,
            outcome: 'validation_failed',
            verdict: 'failed',
            failedChecks: 1,
            failureReason: 'Unreachable after change: sw-bricked-01',
            devices: [],
        },
    }, doc);
    assert.match(failReasonPanel.textContent, /Unreachable after change: sw-bricked-01/);

    // 6. task-poller.js tests (race guard, transient backoff, session expiry, backoff reset)
    assert.equal(taskPoller.computeBackoffDelay(0, () => 0), 2000);
    assert.equal(taskPoller.computeBackoffDelay(1, () => 0), 4000);
    assert.equal(taskPoller.computeBackoffDelay(2, () => 0), 8000);
    assert.equal(taskPoller.computeBackoffDelay(3, () => 0), 16000);
    assert.equal(taskPoller.computeBackoffDelay(4, () => 0), 30000);
    assert.equal(taskPoller.computeBackoffDelay(9, () => 0), 30000);

    // 6a. Stale response ignored when user switches tasks mid-flight
    let resolveFirst;
    const receivedData = [];
    const racePoller = taskPoller.createPoller({
        fetchFn: (url) => {
            if (url.includes('/101')) {
                return new Promise((res) => { resolveFirst = res; });
            }
            return Promise.resolve({
                ok: true,
                status: 200,
                headers: { get: () => 'application/json' },
                json: async () => ({ ok: true, terminal: true, task: { id: 102, status: 'success' } }),
            });
        },
        setTimeoutFn: () => 1,
        clearTimeoutFn: () => {},
        buildUrl: (id) => '/tasks/' + id,
        onData: (id, data) => { receivedData.push({ id, status: data.task.status }); return { terminal: data.terminal }; },
    });
    const p1 = racePoller.start(101);
    await racePoller.start(102);
    resolveFirst({
        ok: true,
        status: 200,
        headers: { get: () => 'application/json' },
        json: async () => ({ ok: true, terminal: false, task: { id: 101, status: 'running' } }),
    });
    await p1;
    assert.deepEqual(receivedData, [{ id: 102, status: 'success' }]);

    // 6b. Transient failure keeps console intact, retries with exponential backoff, and resets on success
    let failCount = 0;
    const transientEvents = [];
    let clearedCount = 0;
    const scheduledDelays = [];
    const retryPoller = taskPoller.createPoller({
        fetchFn: async () => {
            if (failCount < 2) {
                failCount++;
                throw new Error('ECONNRESET');
            }
            return {
                ok: true,
                status: 200,
                headers: { get: () => 'application/json' },
                json: async () => ({ ok: true, terminal: false, task: { id: 200, status: 'running' } }),
            };
        },
        setTimeoutFn: (_fn, ms) => { scheduledDelays.push(ms); return scheduledDelays.length; },
        clearTimeoutFn: () => {},
        randomFn: () => 0,
        buildUrl: (id) => '/tasks/' + id,
        onData: () => ({ terminal: false }),
        onTransientError: (_id, info) => transientEvents.push(info.delayMs),
        onClearBanner: () => { clearedCount++; },
    });
    await retryPoller.start(200);
    assert.equal(retryPoller.getRetryAttempt(), 1);
    await retryPoller.retryNow();
    assert.equal(retryPoller.getRetryAttempt(), 2);
    assert.deepEqual(transientEvents, [2000, 4000]);
    await retryPoller.retryNow();
    assert.equal(retryPoller.getRetryAttempt(), 0);
    assert.equal(clearedCount, 1);

    // 6c. HTML login redirect/response triggers session-expired path and stops polling
    let expiredCalls = 0;
    const htmlPoller = taskPoller.createPoller({
        fetchFn: async () => ({
            ok: true,
            status: 200,
            redirected: false,
            headers: { get: () => 'text/html; charset=utf-8' },
            json: async () => { throw new SyntaxError('Unexpected token <'); },
        }),
        setTimeoutFn: () => 1,
        clearTimeoutFn: () => {},
        buildUrl: (id) => '/tasks/' + id,
        onData: () => ({ terminal: false }),
        onSessionExpired: () => { expiredCalls++; },
    });
    await htmlPoller.start(300);
    assert.equal(expiredCalls, 1);
    assert.equal(htmlPoller.isStopped(), true);

    // 6d. In-flight guard prevents retryNow() and pollIfVisible() from starting a duplicate request
    let resolveInFlight;
    let inFlightFetchCount = 0;
    const guardPoller = taskPoller.createPoller({
        fetchFn: () => {
            inFlightFetchCount++;
            return new Promise((resolve) => {
                resolveInFlight = () => resolve({
                    ok: true,
                    status: 200,
                    headers: { get: () => 'application/json' },
                    json: async () => ({ ok: true, terminal: false, task: { id: 400, status: 'running' } }),
                });
            });
        },
        setTimeoutFn: () => 1,
        clearTimeoutFn: () => {},
        isHiddenFn: () => false,
        buildUrl: (id) => '/tasks/' + id,
        onData: () => ({ terminal: false }),
    });
    const firstPromise = guardPoller.start(400);
    assert.equal(inFlightFetchCount, 1);
    guardPoller.retryNow();
    guardPoller.pollIfVisible();
    assert.equal(inFlightFetchCount, 1, 'retryNow and pollIfVisible must NOT start a second request while one is in flight');
    resolveInFlight();
    await firstPromise;
    const secondPromise = guardPoller.pollIfVisible();
    assert.equal(inFlightFetchCount, 2, 'pollIfVisible must work again after the in-flight request finishes');
    resolveInFlight();
    await secondPromise;

    // 7. review-step.js
    const reviewStep = require(path.join(__dirname, '..', 'resources', 'js', 'review-step.js'));
    const summary = reviewStep.buildSummarySentence({
        template_name: 'Upgrade Firmware',
        target_devices: [{ device_id: 10, hostname: 'dc1-access-sw07' }],
        survey: { target_ver: '8.10.107.R01', vlan_id: '230' },
        survey_labels: { target_ver: 'Target version' },
        maintenance_minutes: 60,
        git_branch: 'main',
    });
    assert.match(summary, /Upgrade Firmware/);
    assert.match(summary, /Target version: 8\.10\.107\.R01/);
    assert.match(summary, /vlan_id=230/);
    assert.match(summary, /1 switch \(dc1-access-sw07\)/);
    assert.match(summary, /60-minute maintenance window/);
    assert.match(summary, /branch main/);

    // Render approval-required panel & ensure zero SCRIPT/IMG elements and reason validation
    const revContainer = makeNode('DIV');
    let requestedApproval = null;
    reviewStep.renderReviewPanel(revContainer, {
        template_name: 'Core Reboot',
        approval_required: true,
        required_approvals: 2,
        ticket_required: true,
        target_devices: [{ device_id: 1, hostname: '<script>evil</script>' }],
        checks: [
            { key: 'compatible', label: 'Compatible', status: 'ok', detail: 'Matches OS' },
            { key: 'approval', label: 'Approval', status: 'warn', detail: 'Needs 2 approvers' },
        ],
    }, {
        onRequestApproval: async (r) => { requestedApproval = r; },
    }, doc);
    const revNodes = walkNodes(revContainer);
    assert.equal(revNodes.some(n => n.tagName === 'SCRIPT' || n.tagName === 'IMG'), false);
    assert.match(revContainer.textContent, /Approval required \(2 approvers\)/);
    const reqBtn = revNodes.find(n => n.getAttribute && n.getAttribute('data-sem-review-request-approval') === '1');
    assert.ok(reqBtn, 'Expected Request approval button');
    // Empty reason must fail validation
    await reqBtn.handlers.click();
    assert.equal(requestedApproval, null);
    // Provide reason & ticket -> callback fires
    const reasonEl = revNodes.find(n => n.id === 'sem-review-reason');
    const ticketEl = revNodes.find(n => n.id === 'sem-review-ticket');
    reasonEl.value = 'Planned patching';
    ticketEl.value = 'CHG0012345';
    await reqBtn.handlers.click();
    assert.deepEqual(requestedApproval, { reason: 'Planned patching', change_ticket: 'CHG0012345' });

    // 8. approvals.js
    const approvalsMod = require(path.join(__dirname, '..', 'resources', 'js', 'approvals.js'));
    const runPayload = approvalsMod.buildApprovedRunPayload({
        id: 77,
        project_id: 3,
        template_id: 12,
        change_ticket: 'CHG0012345',
        payload: {
            device_ids: [10, 20],
            prepared_params: {
                dry_run: false,
                diff: true,
                tags: 'ntp',
                skip_tags: 'reboot',
                git_branch: 'main',
                survey: { vlan_id: '230' },
                maintenance_minutes: 30,
            },
        },
    });
    assert.equal(runPayload.approval_id, 77);
    assert.equal(runPayload.project_id, 3);
    assert.equal(runPayload.template_id, 12);
    assert.deepEqual(runPayload.device_ids, [10, 20]);
    assert.equal(runPayload.diff, true);
    assert.equal(runPayload.tags, 'ntp');
    assert.equal(runPayload.skip_tags, 'reboot');
    assert.equal(runPayload.git_branch, 'main');
    assert.deepEqual(runPayload.survey, { vlan_id: '230' });
    assert.equal(runPayload.maintenance_minutes, 30);
    const confirmedPayload = approvalsMod.buildApprovedRunPayload({
        id: 78,
        project_id: 3,
        template_id: 12,
        payload: { device_ids: [10], prepared_params: { dry_run: false } },
    }, 'dc1-access-sw07');
    assert.equal(confirmedPayload.confirm_text, 'dc1-access-sw07');

    // 9. ui-a11y.js (plain-HTTP clipboard fallback + tablist keyboard nav)
    const uiA11y = require(path.join(__dirname, '..', 'resources', 'js', 'ui-a11y.js'));
    let execCopied = false;
    const mockDoc = {
        body: { appendChild: () => {}, removeChild: () => {} },
        createElement: () => ({ value: '', style: {}, setAttribute: () => {}, select: () => {} }),
        execCommand: (cmd) => { execCopied = cmd === 'copy'; return true; },
    };
    const copied = await uiA11y.copyText('diag-output', { navigator: {}, document: mockDoc });
    assert.equal(copied, true);
    assert.equal(execCopied, true);

    const tabs = [0, 1, 2].map((i) => {
        let focused = false;
        let clicked = false;
        return {
            hidden: false,
            disabled: false,
            focus: () => { focused = true; },
            click: () => { clicked = true; },
            get focused() { return focused; },
            get clicked() { return clicked; },
        };
    });
    const tablistHandlers = {};
    const mockTablist = {
        addEventListener: (ev, fn) => { tablistHandlers[ev] = fn; },
        querySelectorAll: () => tabs,
    };
    uiA11y.bindTablistKeyboard(mockTablist);
    tablistHandlers.keydown({ key: 'ArrowRight', target: tabs[0], preventDefault: () => {} });
    assert.equal(tabs[1].focused, true);
    assert.equal(tabs[1].clicked, true);
    tablistHandlers.keydown({ key: 'End', target: tabs[1], preventDefault: () => {} });
    assert.equal(tabs[2].focused, true);

    // 10. settings-nav.js (section activation + policy search)
    const settingsNav = require(path.join(__dirname, '..', 'resources', 'js', 'settings-nav.js'));
    const mkBtn = (id) => ({
        dataset: { semSettingsNavBtn: id },
        attrs: {},
        classes: new Set(),
        classList: { toggle(c, on) { if (on) this._s.add(c); else this._s.delete(c); }, _s: new Set() },
        setAttribute(k, v) { this.attrs[k] = v; },
    });
    const navBtns = [mkBtn('connection'), mkBtn('policies'), mkBtn('diagnostics')];
    const secs = ['connection', 'policies', 'diagnostics'].map((id) => ({ dataset: { semSettingsSection: id }, hidden: false }));
    const active = settingsNav.activateSection(navBtns, secs, 'policies');
    assert.equal(active, 'policies');
    assert.equal(secs[0].hidden, true);
    assert.equal(secs[1].hidden, false);
    assert.equal(navBtns[1].attrs['aria-selected'], 'true');
    const polRows = [
        { dataset: { semPolicySearchText: '7 firmware aos8 os6860' }, textContent: '', hidden: false },
        { dataset: { semPolicySearchText: '9 backup aos6 os6450' }, textContent: '', hidden: false },
    ];
    assert.equal(settingsNav.filterPolicyRows(polRows, 'aos8'), 1);
    assert.equal(polRows[0].hidden, false);
    assert.equal(polRows[1].hidden, true);

    // 11. yaml-highlight.js (DOM-only tokenizer, zero innerHTML)
    const yamlHl = require(path.join(__dirname, '..', 'resources', 'js', 'yaml-highlight.js'));
    const kv = yamlHl.tokenizeLine('  enabled: true # flag');
    assert.equal(kv[0].type, 'indent');
    assert.equal(kv[1].type, 'key');
    assert.equal(kv[1].value, 'enabled');
    assert.equal(kv[4].type, 'scalar');
    assert.equal(kv[5].type, 'comment');

    const yamlContainer = makeNode('DIV');
    yamlHl.renderYaml(yamlContainer, 'name: <script>x</script>\n# comment', doc);
    const yNodes = walkNodes(yamlContainer);
    assert.equal(yNodes.some(n => n.tagName === 'SCRIPT'), false);
    assert.match(yamlContainer.textContent, /<script>x<\/script>/);

    console.log('PASS all 11 frontend JS modules (console-controls, console-highlight, adhoc-table, report-viewer, change-impact, task-poller, review-step, approvals, ui-a11y, settings-nav, yaml-highlight)');
})().catch(err => { console.error(err); process.exitCode = 1; });
