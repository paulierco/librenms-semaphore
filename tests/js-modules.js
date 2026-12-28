'use strict';

const assert = require('node:assert/strict');
const path = require('node:path');

const consoleControls = require(path.join(__dirname, '..', 'resources', 'js', 'console-controls.js'));
const consoleHighlight = require(path.join(__dirname, '..', 'resources', 'js', 'console-highlight.js'));
const adhocTable = require(path.join(__dirname, '..', 'resources', 'js', 'adhoc-table.js'));
const reportViewer = require(path.join(__dirname, '..', 'resources', 'js', 'report-viewer.js'));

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

console.log('PASS all 4 frontend JS modules (console-controls, console-highlight, adhoc-table, report-viewer)');
