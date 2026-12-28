<script>
(function () {
    'use strict';
    const root = document.querySelector('[data-sem-root]');
    if (!root) return;

    const csrf = root.dataset.semCsrf || '';
    const mode = root.dataset.semMode || 'device';
    const projectId = Number(root.dataset.semProjectId || 0);
    const taskUrlTpl = root.dataset.semTaskUrlTemplate || '';
    const downloadUrlTpl = root.dataset.semDownloadUrlTemplate || '';
    const stopUrlTpl = root.dataset.semStopUrlTemplate || '';
    const scheduleUrlTpl = root.dataset.semScheduleUrlTemplate || '';
    const scheduleCreateUrl = root.dataset.semScheduleCreateUrl || '';
    const scheduleDeleteUrlTpl = root.dataset.semScheduleDeleteUrlTemplate || '';
    const tplTasksUrlTpl = root.dataset.semTplTasksUrlTemplate || '';
    const historyUrl = root.dataset.semHistoryUrl || '';
    const groupRunUrlTpl = root.dataset.semGroupRunUrlTemplate || '';
    const adhocRunUrl = root.dataset.semAdhocRunUrl || '';
    const rediscoverUrl = root.dataset.semRediscoverUrl || '';
    const endMaintUrlTpl = root.dataset.semEndMaintUrlTemplate || '';
    const preflightUrl = root.dataset.semPreflightUrl || '';
    const validateUrlTpl = root.dataset.semValidateUrlTemplate || '';
    const canRun = root.dataset.semCanRun === '1';

    const form = root.querySelector('[data-sem-run-form]');
    const tplSelect = root.querySelector('[data-sem-template]');
    const groupSelect = root.querySelector('[data-sem-group]');
    const dryRunBox = root.querySelector('[data-sem-dry-run]');
    const tplMeta = root.querySelector('[data-sem-tpl-meta]');
    const surveyContainer = root.querySelector('[data-sem-survey-container]');
    const confirmBox = root.querySelector('[data-sem-confirm-box]');
    const confirmTarget = root.querySelector('[data-sem-confirm-target]');
    const confirmInput = root.querySelector('[data-sem-confirm-input]');
    const formNotice = root.querySelector('[data-sem-form-notice]');
    const formError = root.querySelector('[data-sem-form-error]');
    const submitBtn = root.querySelector('[data-sem-submit]');
    const preflightBtn = root.querySelector('[data-sem-preflight-btn]');
    const preflightPanel = root.querySelector('[data-sem-preflight-panel]');
    const groupPreview = root.querySelector('[data-sem-group-preview]');

    const logPanel = root.querySelector('[data-sem-log-panel]');
    const logTitle = root.querySelector('[data-sem-log-title]');
    const logStatus = root.querySelector('[data-sem-log-status]');
    const logMeta = root.querySelector('[data-sem-log-meta]');
    const consoleEl = root.querySelector('[data-sem-console]');
    const fullscreenBtn = root.querySelector('[data-sem-console-fullscreen]');
    const consoleResize = root.querySelector('[data-sem-console-resize]');
    const logSearch = root.querySelector('[data-sem-log-search]');
    const logMatches = root.querySelector('[data-sem-log-matches]');
    const autoScrollBox = root.querySelector('[data-sem-autoscroll]');
    const notifyDoneBox = root.querySelector('[data-sem-notify-done]');
    const recapPanel = root.querySelector('[data-sem-recap-panel]');
    const validationPanel = root.querySelector('[data-sem-validation-panel]');
    const validateBtn = root.querySelector('[data-sem-validate-btn]');
    const basePageTitle = typeof document.title === 'string' ? document.title : '';
    let notifiedTaskId = null;

    if (notifyDoneBox) {
        notifyDoneBox.addEventListener('change', () => {
            if (notifyDoneBox.checked && typeof Notification !== 'undefined' && Notification.permission === 'default' && typeof Notification.requestPermission === 'function') {
                Notification.requestPermission().catch(() => {});
            }
        });
    }

    function updateTabTitle(taskId, status, terminal) {
        if (typeof document.title !== 'string') return;
        const st = String(status || '').toLowerCase();
        const prefix = terminal
            ? (st === 'success' ? '✓ ' : '✗ ')
            : '⏳ ';
        document.title = prefix + '#' + taskId + ' ' + st + (basePageTitle ? ' — ' + basePageTitle : '');
    }

    function restoreTabTitle() {
        if (typeof document.title === 'string' && basePageTitle !== '') {
            document.title = basePageTitle;
        }
    }

    function maybeNotifyDone(taskId, status, label) {
        if (notifiedTaskId === taskId) return;
        notifiedTaskId = taskId;
        if (notifyDoneBox && notifyDoneBox.checked && typeof Notification !== 'undefined' && Notification.permission === 'granted') {
            try {
                new Notification('Semaphore task #' + taskId + ' ' + status, { body: label || ('Task #' + taskId) });
            } catch (e) {}
        }
    }
    const rediscoverBtn = root.querySelector('[data-sem-rediscover]');
    const endMaintBtn = root.querySelector('[data-sem-end-maint]');
    const stopBtn = root.querySelector('[data-sem-stop]');
    let activeMaintScheduleId = 0;
    const copyBtn = root.querySelector('[data-sem-copy-log]');
    const downloadLink = root.querySelector('[data-sem-download-log]');
    const reportsBtn = root.querySelector('[data-sem-reports-btn]');
    const reportsPanel = root.querySelector('[data-sem-reports-panel]');
    const taskReportsUrlTpl = root.dataset.semTaskReportsUrlTemplate || '';
    const taskReportFileUrlTpl = root.dataset.semTaskReportFileUrlTemplate || '';
    const extLink = root.querySelector('[data-sem-external]');
    const closeBtn = root.querySelector('[data-sem-close-log]');

    const CONSOLE_HEIGHT_KEY = 'sem-console-height';
    const CONSOLE_MIN_HEIGHT = 160;
    const CONSOLE_DEFAULT_HEIGHT = 440;
    const CONSOLE_FONT_KEY = 'sem-console-font-size';
    const CONSOLE_FONT_DEFAULT = 12;
    const CONSOLE_FONT_MIN = 9;
    const CONSOLE_FONT_MAX = 24;
    const consoleFontUp = root.querySelector('[data-sem-console-font-up]');
    const consoleFontDown = root.querySelector('[data-sem-console-font-down]');
    let consoleFontSize = CONSOLE_FONT_DEFAULT;
    function clampConsoleFontSize(size) {
        const n = Math.round(Number(size));
        if (!Number.isFinite(n)) return CONSOLE_FONT_DEFAULT;
        return Math.min(CONSOLE_FONT_MAX, Math.max(CONSOLE_FONT_MIN, n));
    }
    function applyConsoleFontSize(size, persist) {
        consoleFontSize = clampConsoleFontSize(size);
        if (consoleEl) consoleEl.style.fontSize = consoleFontSize + 'px';
        if (persist) {
            try { window.localStorage.setItem(CONSOLE_FONT_KEY, String(consoleFontSize)); } catch (e) {}
        }
    }
    try {
        if (typeof window !== 'undefined' && window.localStorage) {
            const savedFont = window.localStorage.getItem(CONSOLE_FONT_KEY);
            if (savedFont !== null && savedFont !== '') consoleFontSize = clampConsoleFontSize(savedFont);
        }
    } catch (e) {}
    applyConsoleFontSize(consoleFontSize, false);
    if (consoleFontUp) consoleFontUp.addEventListener('click', () => applyConsoleFontSize(consoleFontSize + 1, true));
    if (consoleFontDown) consoleFontDown.addEventListener('click', () => applyConsoleFontSize(consoleFontSize - 1, true));

    function clampConsoleHeight(height) {
        const available = Math.max(CONSOLE_MIN_HEIGHT, (window.innerHeight || 800) - 140);
        return Math.min(Math.max(Math.round(height), CONSOLE_MIN_HEIGHT), available);
    }

    function applyConsoleHeight(height, persist) {
        if (!consoleEl) return;
        const clamped = clampConsoleHeight(height);
        consoleEl.style.height = clamped + 'px';
        consoleEl.style.maxHeight = 'none';
        if (persist) {
            try { window.localStorage.setItem(CONSOLE_HEIGHT_KEY, String(clamped)); } catch (e) {}
        }
    }

    function consoleIsFullscreen() {
        return !!(logPanel && logPanel.classList.contains('sem-log-fullscreen'));
    }

    function setConsoleFullscreen(on) {
        if (!logPanel) return;
        logPanel.classList.toggle('sem-log-fullscreen', !!on);
        document.body.classList.toggle('sem-log-fullscreen-open', !!on);
        if (fullscreenBtn) {
            fullscreenBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
            fullscreenBtn.innerHTML = on
                ? '<i class="fa fa-compress"></i> Exit full screen'
                : '<i class="fa fa-expand"></i> Full screen';
            fullscreenBtn.title = on ? 'Exit full-screen console' : 'Toggle full-screen console';
        }
        if (on && consoleEl) {
            const scrollToBottom = () => {
                if (!autoScrollBox || autoScrollBox.checked) consoleEl.scrollTop = consoleEl.scrollHeight;
            };
            if (typeof window.requestAnimationFrame === 'function') {
                window.requestAnimationFrame(scrollToBottom);
            } else {
                scrollToBottom();
            }
        }
    }

    if (consoleEl) {
        try {
            const saved = parseInt(window.localStorage.getItem(CONSOLE_HEIGHT_KEY) || '', 10);
            if (Number.isFinite(saved) && saved > 0) applyConsoleHeight(saved, false);
        } catch (e) {}
    }

    if (consoleResize && consoleEl) {
        let dragging = false;
        let startY = 0;
        let startHeight = 0;
        const pointerY = (ev) => (ev.touches && ev.touches.length ? ev.touches[0].clientY : ev.clientY);
        const onMove = (ev) => {
            if (!dragging || consoleIsFullscreen()) return;
            const y = pointerY(ev);
            if (typeof y !== 'number') return;
            const next = Math.min(Math.max(startHeight + (y - startY), CONSOLE_MIN_HEIGHT), Math.max(CONSOLE_MIN_HEIGHT, (window.innerHeight || 800) - 140));
            consoleEl.style.height = next + 'px';
            consoleEl.style.maxHeight = 'none';
            if (ev.cancelable) ev.preventDefault();
        };
        const onEnd = () => {
            if (!dragging) return;
            dragging = false;
            consoleResize.classList.remove('is-dragging');
            window.removeEventListener('mousemove', onMove);
            window.removeEventListener('mouseup', onEnd);
            window.removeEventListener('touchmove', onMove);
            window.removeEventListener('touchend', onEnd);
            try {
                window.localStorage.setItem(CONSOLE_HEIGHT_KEY, String(Math.round(consoleEl.getBoundingClientRect().height)));
            } catch (e) {}
        };
        const onStart = (ev) => {
            if (consoleIsFullscreen()) return;
            if (typeof ev.button === 'number' && ev.button !== 0) return;
            dragging = true;
            startY = pointerY(ev);
            startHeight = consoleEl.getBoundingClientRect().height;
            consoleResize.classList.add('is-dragging');
            window.addEventListener('mousemove', onMove);
            window.addEventListener('mouseup', onEnd);
            window.addEventListener('touchmove', onMove, { passive: false });
            window.addEventListener('touchend', onEnd);
            if (ev.cancelable) ev.preventDefault();
        };
        consoleResize.addEventListener('mousedown', onStart);
        consoleResize.addEventListener('touchstart', onStart, { passive: false });
        consoleResize.addEventListener('keydown', (ev) => {
            if (consoleIsFullscreen()) return;
            if (ev.key !== 'ArrowUp' && ev.key !== 'ArrowDown') return;
            ev.preventDefault();
            const current = consoleEl.getBoundingClientRect().height;
            applyConsoleHeight(current + (ev.key === 'ArrowDown' ? 40 : -40), true);
        });
        consoleResize.addEventListener('dblclick', () => {
            if (consoleIsFullscreen()) return;
            consoleEl.style.height = CONSOLE_DEFAULT_HEIGHT + 'px';
            consoleEl.style.maxHeight = 'none';
            try { window.localStorage.removeItem(CONSOLE_HEIGHT_KEY); } catch (e) {}
        });
    }

    if (fullscreenBtn) {
        fullscreenBtn.addEventListener('click', () => setConsoleFullscreen(!consoleIsFullscreen()));
    }
    document.addEventListener('keydown', (ev) => {
        if (ev.key === 'Escape' && consoleIsFullscreen()) {
            ev.preventDefault();
            setConsoleFullscreen(false);
        }
    });
    if (closeBtn) {
        closeBtn.addEventListener('click', () => {
            if (consoleIsFullscreen()) setConsoleFullscreen(false);
        });
    }
    if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
        window.addEventListener('pageshow', (ev) => {
            if (ev && ev.persisted) window.location.reload();
        });
    }

    let activeTaskId = null;
    let pollTimer = null;
    let lastLines = [];
    let logCursor = 0;
    let logTruncated = false;
    let lastTerminal = false;
    let finalDrainPending = false;
    let runStartedAt = null;
    const MAX_CLIENT_LINES = 5000;
    const POLL_ACTIVE_MS = 2500;
    const POLL_HIDDEN_MS = 15000;

    let groupsData = [];
    const groupsPayload = root.querySelector('[data-sem-groups-payload]');
    if (groupsPayload) {
        try { groupsData = JSON.parse(groupsPayload.textContent || '[]'); } catch (e) { groupsData = []; }
    }
    let adhocDevicesData = [];
    const adhocPayload = root.querySelector('[data-sem-adhoc-payload]');
    if (adhocPayload) {
        try { adhocDevicesData = JSON.parse(adhocPayload.textContent || '[]'); } catch (e) { adhocDevicesData = []; }
    }
    let targetMode = (mode === 'group' && groupsData.length === 0 && adhocDevicesData.length > 0) ? 'adhoc' : 'group';
    const adhocSelected = new Set();
    let templatesData = [];
    const templatesPayload = root.querySelector('[data-sem-templates-payload]');
    if (templatesPayload) {
        try { templatesData = JSON.parse(templatesPayload.textContent || '[]'); } catch (e) { templatesData = []; }
    }
    let projectInfoData = {};
    const projectInfoPayload = root.querySelector('[data-sem-project-info-payload]');
    if (projectInfoPayload) {
        try { projectInfoData = JSON.parse(projectInfoPayload.textContent || '{}'); } catch (e) { projectInfoData = {}; }
    }

    function withProject(url) {
        if (!url || !projectId) return url;
        return url + (url.indexOf('?') === -1 ? '?project=' : '&project=') + String(projectId);
    }

    function statusClass(st) {
        const s = String(st || '').toLowerCase();
        if (s === 'success') return 'sem-badge sem-badge-ok';
        if (s === 'running' || s === 'waiting') return 'sem-badge sem-badge-run';
        if (s === 'error' || s === 'failed') return 'sem-badge sem-badge-err';
        if (s === 'stopped') return 'sem-badge sem-badge-warn';
        return 'sem-badge sem-badge-muted';
    }

    function selectedOption(select) {
        if (!select || !select.options || select.selectedIndex < 0) return null;
        return select.options[select.selectedIndex];
    }

    function renderSurveyFields(templateId) {
        if (!surveyContainer) return;
        surveyContainer.textContent = '';
        const tpl = templatesData.find(t => Number(t.id) === Number(templateId));
        const vars = tpl && Array.isArray(tpl.surveyVars) ? tpl.surveyVars : [];
        if (!vars.length) {
            surveyContainer.hidden = true;
            return;
        }
        surveyContainer.hidden = false;
        vars.forEach(sv => {
            const wrap = document.createElement('div');
            wrap.className = 'form-group';
            wrap.style.marginBottom = '0';
            wrap.style.flex = '1 1 320px';
            wrap.style.minWidth = '280px';
            wrap.style.maxWidth = '620px';

            const fieldId = 'sem-survey-' + String(sv.name || '').replace(/[^a-zA-Z0-9_-]/g, '_');
            const label = document.createElement('label');
            label.setAttribute('for', fieldId);
            label.style.display = 'block';
            label.style.fontSize = '11px';
            label.textContent = (sv.title || sv.name) + (sv.required ? ' *' : '');
            if (sv.description) label.title = sv.description;
            wrap.appendChild(label);

            let input;
            if (sv.type === 'enum' && Array.isArray(sv.values) && sv.values.length) {
                input = document.createElement('select');
                input.className = 'form-control input-sm';
                if (!sv.required) {
                    const empty = document.createElement('option');
                    empty.value = '';
                    empty.textContent = '— Select —';
                    input.appendChild(empty);
                }
                sv.values.forEach(opt => {
                    const o = document.createElement('option');
                    o.value = opt.value;
                    o.textContent = opt.name || opt.value;
                    input.appendChild(o);
                });
            } else {
                input = document.createElement('input');
                input.className = 'form-control input-sm';
                input.type = sv.type === 'secret' ? 'password' : (sv.type === 'int' || sv.type === 'integer' ? 'number' : 'text');
                input.placeholder = sv.description || sv.name;
            }
            input.style.width = '100%';
            input.id = fieldId;
            if (sv.description) input.setAttribute('aria-label', (sv.title || sv.name) + ': ' + sv.description);
            input.setAttribute('data-sem-survey-field', sv.name);
            input.required = !!sv.required;
            wrap.appendChild(input);
            if (sv.description) {
                const help = document.createElement('div');
                help.className = 'sem-sub';
                help.style.fontSize = '11px';
                help.style.marginTop = '3px';
                help.textContent = sv.description;
                wrap.appendChild(help);
            }
            surveyContainer.appendChild(wrap);
        });
    }

    function syncTemplateCardHighlight() {
        const currentId = tplSelect ? String(tplSelect.value) : '';
        root.querySelectorAll('[data-sem-tpl-card]').forEach(card => {
            if (card.classList) card.classList.toggle('is-active', card.dataset.semTplCard === currentId);
        });
    }

    function syncFormState() {
        const opt = selectedOption(tplSelect);
        if (opt && tplMeta) {
            const parts = [];
            if (opt.dataset.playbook) parts.push('Playbook: ' + opt.dataset.playbook);
            if (opt.dataset.desc) parts.push(opt.dataset.desc);
            const tplObjMeta = templatesData.find(t => Number(t.id) === Number(tplSelect ? tplSelect.value : 0));
            if (tplObjMeta && tplObjMeta.policy) {
                const p = tplObjMeta.policy;
                parts.push('Risk: ' + (p.risk_label || p.risk_level));
                if (Array.isArray(p.supported_os) && p.supported_os.length) parts.push('OS: ' + p.supported_os.join(', '));
                if (Array.isArray(p.supported_models) && p.supported_models.length) parts.push('Models: ' + p.supported_models.join(', '));
                if (p.max_parallel_hosts) parts.push('Max parallel: ' + p.max_parallel_hosts);
            }
            tplMeta.textContent = parts.join(' · ');
        }
        if (tplSelect) {
            renderSurveyFields(Number(tplSelect.value || 0));
            syncTemplateCardHighlight();
            const tplObj = templatesData.find(t => Number(t.id) === Number(tplSelect.value || 0));
            const branchEl = form ? form.querySelector('input[name="git_branch"]') : null;
            if (branchEl && tplObj) {
                const allowBranch = !!tplObj.allowBranch;
                branchEl.disabled = !allowBranch;
                if (!allowBranch) {
                    branchEl.value = '';
                    branchEl.placeholder = 'Branch override disabled on template';
                } else {
                    branchEl.placeholder = 'Optional branch, tag, or commit SHA';
                }
            }
        }
        const dryBypass = !!(dryRunBox && dryRunBox.checked && opt && opt.dataset.safeDryRun === '1');
        const needsConfirm = !!(opt && opt.dataset.requiresConfirm === '1' && !dryBypass);
        if (confirmBox) confirmBox.hidden = !needsConfirm;
        if (confirmInput) confirmInput.required = needsConfirm;

        if (mode === 'group') {
            if (targetMode === 'adhoc') {
                if (confirmTarget) confirmTarget.textContent = 'CONFIRM';
                if (confirmInput) confirmInput.placeholder = 'CONFIRM';
            } else if (groupSelect) {
                const grpOpt = selectedOption(groupSelect);
                const grpName = grpOpt ? (grpOpt.dataset.groupName || '') : '';
                if (confirmTarget) confirmTarget.textContent = grpName;
                if (confirmInput) confirmInput.placeholder = grpName;
                renderGroupPreview(Number(groupSelect.value || 0));
            }
        }
    }

    function renderGroupPreview(groupId) {
        if (!groupPreview) return;
        const grp = groupsData.find(g => Number(g.id) === groupId);
        groupPreview.textContent = '';
        if (!grp) return;

        const bar = document.createElement('div');
        bar.style.display = 'flex';
        bar.style.flexWrap = 'wrap';
        bar.style.alignItems = 'center';
        bar.style.justifyContent = 'space-between';
        bar.style.gap = '6px';
        bar.style.marginBottom = '6px';

        const header = document.createElement('span');
        header.textContent = 'Target hosts in "' + grp.name + '" (' + grp.members.length + ' devices · Ansible group: ' + grp.ansibleGroup + '):';
        bar.appendChild(header);

        if (grp.members.length > 0) {
            const tools = document.createElement('span');
            tools.style.display = 'inline-flex';
            tools.style.gap = '4px';
            const makeTool = (label, fn) => {
                const b = document.createElement('button');
                b.type = 'button';
                b.className = 'btn btn-default btn-xs';
                b.textContent = label;
                b.addEventListener('click', fn);
                return b;
            };
            tools.appendChild(makeTool('Select all', () => {
                groupPreview.querySelectorAll('input[data-sem-host-pick]').forEach(cb => { cb.checked = true; });
            }));
            tools.appendChild(makeTool('None', () => {
                groupPreview.querySelectorAll('input[data-sem-host-pick]').forEach(cb => { cb.checked = false; });
            }));
            tools.appendChild(makeTool('Pick 1 canary', () => {
                let first = true;
                groupPreview.querySelectorAll('input[data-sem-host-pick]').forEach(cb => { cb.checked = first; first = false; });
            }));
            bar.appendChild(tools);
        }
        groupPreview.appendChild(bar);

        if (!grp.members.length) {
            const empty = document.createElement('span');
            empty.className = 'text-muted';
            empty.textContent = 'No authorized devices with valid hostnames in this group.';
            groupPreview.appendChild(empty);
            return;
        }
        grp.members.forEach(m => {
            const lbl = document.createElement('label');
            lbl.className = 'sem-member-chip';
            lbl.style.cursor = 'pointer';
            lbl.style.fontWeight = '500';
            const cb = document.createElement('input');
            cb.type = 'checkbox';
            cb.checked = true;
            cb.value = String(m.device_id);
            cb.setAttribute('data-sem-host-pick', String(m.device_id));
            cb.style.marginRight = '5px';
            cb.style.verticalAlign = 'middle';
            lbl.appendChild(cb);
            lbl.appendChild(document.createTextNode(m.hostname + ' (' + m.os + ')' + (m.inMaintenance ? ' [maint]' : '')));
            groupPreview.appendChild(lbl);
        });
    }

    if (tplSelect) tplSelect.addEventListener('change', syncFormState);
    if (groupSelect) groupSelect.addEventListener('change', syncFormState);
    if (dryRunBox) dryRunBox.addEventListener('change', syncFormState);
    syncFormState();

    // Ad-hoc Multi-Switch Picker (OS / Location / search filter) in Global Runner.
    const targetModeBtns = Array.from(root.querySelectorAll('[data-sem-target-mode]'));
    const groupFieldWrap = root.querySelector('[data-sem-group-field]');
    const adhocPanel = root.querySelector('[data-sem-adhoc-panel]');
    const adhocOs = root.querySelector('[data-sem-adhoc-os]');
    const adhocLoc = root.querySelector('[data-sem-adhoc-loc]');
    const adhocSearch = root.querySelector('[data-sem-adhoc-search]');
    const adhocList = root.querySelector('[data-sem-adhoc-list]');
    const adhocCount = root.querySelector('[data-sem-adhoc-count]');
    const adhocAllBtn = root.querySelector('[data-sem-adhoc-all]');
    const adhocNoneBtn = root.querySelector('[data-sem-adhoc-none]');
    const adhocCanaryBtn = root.querySelector('[data-sem-adhoc-canary]');
    const adhocSortHeaders = Array.from(root.querySelectorAll('[data-sem-adhoc-sort]'));
    const adhocCollator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });
    let adhocSortKey = '';
    let adhocSortDir = 1;

    function policyPatternMatches(value, pattern, caseSensitive) {
        let v = String(value || '');
        let p = String(pattern || '');
        if (!caseSensitive) {
            v = v.toLowerCase();
            p = p.toLowerCase();
        }
        if (p === '') return false;
        const escaped = p.replace(/[.+?^${}()|[\]\\]/g, '\\$&').replace(/\*/g, '.*');
        try {
            return new RegExp('^' + escaped + '$').test(v);
        } catch (e) {
            return v === p;
        }
    }
    function selectedTemplatePolicy() {
        if (!tplSelect) return null;
        const tpl = templatesData.find(t => Number(t.id) === Number(tplSelect.value));
        return (tpl && tpl.policy && typeof tpl.policy === 'object') ? tpl.policy : null;
    }
    function adhocDeviceCompatible(device) {
        const policy = selectedTemplatePolicy();
        if (!policy) return true;
        const osPatterns = Array.isArray(policy.supported_os) ? policy.supported_os : [];
        const modelPatterns = Array.isArray(policy.supported_models) ? policy.supported_models : [];
        const devOs = String(device.os || '');
        const devModel = String(device.hardware || '');
        if (osPatterns.length && (!devOs || !osPatterns.some(pat => policyPatternMatches(devOs, pat, false)))) {
            return false;
        }
        if (modelPatterns.length && (!devModel || !modelPatterns.some(pat => policyPatternMatches(devModel, pat, true)))) {
            return false;
        }
        return true;
    }
    function pruneAdhocSelectionForTemplate() {
        if (!adhocSelected.size) return;
        const byId = new Map();
        adhocDevicesData.forEach(d => byId.set(Number(d.device_id), d));
        Array.from(adhocSelected).forEach(id => {
            const dev = byId.get(Number(id));
            if (!dev || !adhocDeviceCompatible(dev)) {
                adhocSelected.delete(Number(id));
            }
        });
    }
    function updateAdhocSortHeaders() {
        adhocSortHeaders.forEach(th => {
            const active = th.getAttribute('data-sem-adhoc-sort') === adhocSortKey;
            th.classList.toggle('is-asc', active && adhocSortDir === 1);
            th.classList.toggle('is-desc', active && adhocSortDir === -1);
            th.setAttribute('aria-sort', !active ? 'none' : (adhocSortDir === 1 ? 'ascending' : 'descending'));
        });
    }
    function adhocSortValue(device, key) {
        if (key === 'uptime') return Number(device.uptime_seconds ?? -1);
        if (key === 'maintenance') return device.inMaintenance ? 0 : 1;
        if (key === 'hardware') return String(device.hardware || '');
        if (key === 'version') return String(device.version || '');
        if (key === 'hostname') return String(device.hostname || '');
        if (key === 'location') return String(device.location || '');
        if (key === 'os') return String(device.os || '');
        if (key === 'last_job') {
            const created = device.last_job && device.last_job.created ? Date.parse(device.last_job.created) : 0;
            return Number.isNaN(created) ? 0 : created;
        }
        return '';
    }
    function filteredAdhocDevices() {
        const osVal = adhocOs ? adhocOs.value : '';
        const locVal = adhocLoc ? adhocLoc.value : '';
        const q = adhocSearch ? adhocSearch.value.trim().toLowerCase() : '';
        const list = adhocDevicesData.filter(d => {
            if (!adhocDeviceCompatible(d)) return false;
            if (osVal && d.os !== osVal) return false;
            if (locVal && d.location !== locVal) return false;
            if (q && (String(d.hostname || '') + ' ' + String(d.display || '') + ' ' + String(d.os || '') + ' ' + String(d.location || '') + ' ' + String(d.version || '') + ' ' + String(d.hardware || '')).toLowerCase().indexOf(q) === -1) return false;
            return true;
        });
        if (adhocSortKey) {
            list.sort((a, b) => {
                const av = adhocSortValue(a, adhocSortKey);
                const bv = adhocSortValue(b, adhocSortKey);
                const cmp = (typeof av === 'number' && typeof bv === 'number') ? (av - bv) : adhocCollator.compare(String(av), String(bv));
                return cmp * adhocSortDir;
            });
        }
        return list;
    }
    function renderAdhocList() {
        if (!adhocList) return;
        const list = filteredAdhocDevices();
        adhocList.textContent = '';
        if (adhocCount) {
            const visibleSelected = list.filter(d => adhocSelected.has(Number(d.device_id))).length;
            const hiddenSelected = Math.max(0, adhocSelected.size - visibleSelected);
            adhocCount.textContent = adhocSelected.size + ' selected'
                + (hiddenSelected > 0 ? ' (' + hiddenSelected + ' hidden by filters)' : '')
                + ' · ' + list.length + ' shown';
        }
        if (!list.length) {
            const tr = document.createElement('tr');
            const td = document.createElement('td');
            td.colSpan = 9;
            td.className = 'text-muted';
            td.textContent = 'No compatible switches match the selected template and OS / Location filter.';
            tr.appendChild(td);
            adhocList.appendChild(tr);
            return;
        }
        const frag = document.createDocumentFragment();
        list.forEach(d => {
            const tr = document.createElement('tr');
            const tdPick = document.createElement('td');
            tdPick.className = 'sem-device-pick-cell';
            const cb = document.createElement('input');
            cb.type = 'checkbox';
            cb.checked = adhocSelected.has(Number(d.device_id));
            cb.value = String(d.device_id);
            cb.setAttribute('data-sem-adhoc-pick', String(d.device_id));
            cb.setAttribute('aria-label', 'Select ' + d.hostname);
            cb.addEventListener('change', () => {
                if (cb.checked) adhocSelected.add(Number(d.device_id));
                else adhocSelected.delete(Number(d.device_id));
                if (adhocCount) {
                    const visibleSelected = list.filter(x => adhocSelected.has(Number(x.device_id))).length;
                    const hiddenSelected = Math.max(0, adhocSelected.size - visibleSelected);
                    adhocCount.textContent = adhocSelected.size + ' selected'
                        + (hiddenSelected > 0 ? ' (' + hiddenSelected + ' hidden by filters)' : '')
                        + ' · ' + list.length + ' shown';
                }
            });
            tdPick.appendChild(cb);
            const tdHost = document.createElement('td');
            tdHost.className = 'sem-device-host';
            if (d.device_url) {
                const hostLink = document.createElement('a');
                hostLink.href = d.device_url;
                hostLink.textContent = d.hostname;
                hostLink.title = 'Open LibreNMS device page';
                tdHost.appendChild(hostLink);
            } else {
                tdHost.textContent = d.hostname;
            }
            if (d.display && d.display !== d.hostname) tdHost.title = d.display;
            const tdModel = document.createElement('td');
            tdModel.className = 'sem-device-model';
            tdModel.textContent = d.hardware || '—';
            const tdVersion = document.createElement('td');
            tdVersion.className = 'sem-device-version';
            tdVersion.textContent = d.version || '—';
            const tdUptime = document.createElement('td');
            tdUptime.className = 'sem-device-uptime';
            tdUptime.textContent = d.uptime || '—';
            const tdOs = document.createElement('td');
            tdOs.textContent = d.os || 'unknown';
            const tdLoc = document.createElement('td');
            tdLoc.className = 'sem-device-loc';
            tdLoc.textContent = d.location || '—';
            const tdMaint = document.createElement('td');
            tdMaint.className = 'sem-device-maint';
            if (d.inMaintenance) {
                const badge = document.createElement('span');
                badge.className = 'sem-badge sem-badge-warn';
                badge.textContent = 'in maintenance';
                tdMaint.appendChild(badge);
            } else {
                tdMaint.textContent = '—';
            }
            const tdLast = document.createElement('td');
            tdLast.className = 'sem-device-lastjob';
            if (d.last_job && d.last_job.task_id) {
                const job = d.last_job;
                const when = job.created ? Date.parse(job.created) : NaN;
                let rel = '—';
                if (!Number.isNaN(when)) {
                    const sec = Math.max(0, Math.round((Date.now() - when) / 1000));
                    if (sec < 60) rel = 'just now';
                    else if (sec < 3600) rel = Math.floor(sec / 60) + 'm ago';
                    else if (sec < 86400) rel = Math.floor(sec / 3600) + 'h ago';
                    else if (sec < 14 * 86400) rel = Math.floor(sec / 86400) + 'd ago';
                    else rel = new Date(when).toLocaleDateString();
                }
                const label = '#' + job.task_id + ' · ' + rel;
                if (job.url) {
                    const link = document.createElement('a');
                    link.href = job.url;
                    link.target = '_blank';
                    link.rel = 'noopener noreferrer';
                    link.textContent = label;
                    tdLast.appendChild(link);
                } else {
                    tdLast.textContent = label;
                }
                const fullTime = (!Number.isNaN(when)) ? new Date(when).toLocaleString() : (job.created || '');
                tdLast.title = (job.template_name || 'Task') + (job.status ? ' · ' + job.status : '') + (fullTime ? ' · ' + fullTime : '');
            } else {
                tdLast.textContent = '—';
                tdLast.title = 'No job recorded for this device';
            }
            tr.appendChild(tdPick);
            tr.appendChild(tdHost);
            tr.appendChild(tdModel);
            tr.appendChild(tdVersion);
            tr.appendChild(tdUptime);
            tr.appendChild(tdOs);
            tr.appendChild(tdLoc);
            tr.appendChild(tdMaint);
            tr.appendChild(tdLast);
            frag.appendChild(tr);
        });
        adhocList.appendChild(frag);
    }
    if (tplSelect) {
        tplSelect.addEventListener('change', () => {
            pruneAdhocSelectionForTemplate();
            renderAdhocList();
        });
    }
    if (adhocOs) adhocOs.addEventListener('change', renderAdhocList);
    if (adhocLoc) adhocLoc.addEventListener('change', renderAdhocList);
    if (adhocSearch) adhocSearch.addEventListener('input', renderAdhocList);
    adhocSortHeaders.forEach(th => {
        const toggleSort = () => {
            const key = th.getAttribute('data-sem-adhoc-sort') || '';
            if (!key) return;
            if (adhocSortKey === key) {
                adhocSortDir = adhocSortDir === 1 ? -1 : 1;
            } else {
                adhocSortKey = key;
                adhocSortDir = 1;
            }
            updateAdhocSortHeaders();
            renderAdhocList();
        };
        th.addEventListener('click', toggleSort);
        th.addEventListener('keydown', ev => {
            if (ev.key === 'Enter' || ev.key === ' ') {
                ev.preventDefault();
                toggleSort();
            }
        });
    });
    updateAdhocSortHeaders();
    if (adhocAllBtn) {
        adhocAllBtn.addEventListener('click', () => {
            filteredAdhocDevices().forEach(d => adhocSelected.add(Number(d.device_id)));
            renderAdhocList();
        });
    }
    if (adhocNoneBtn) {
        adhocNoneBtn.addEventListener('click', () => {
            adhocSelected.clear();
            renderAdhocList();
        });
    }
    if (adhocCanaryBtn) {
        adhocCanaryBtn.addEventListener('click', () => {
            adhocSelected.clear();
            const list = filteredAdhocDevices();
            if (list.length) adhocSelected.add(Number(list[0].device_id));
            renderAdhocList();
        });
    }
    targetModeBtns.forEach(btn => {
        btn.addEventListener('click', () => {
            const nextMode = btn.dataset.semTargetMode === 'adhoc' ? 'adhoc' : 'group';
            targetMode = nextMode;
            targetModeBtns.forEach(b => b.setAttribute('aria-selected', String(b === btn)));
            if (groupFieldWrap) groupFieldWrap.hidden = (nextMode === 'adhoc');
            if (groupPreview) groupPreview.hidden = (nextMode === 'adhoc');
            if (adhocPanel) adhocPanel.hidden = (nextMode !== 'adhoc');
            if (submitBtn) submitBtn.textContent = nextMode === 'adhoc' ? 'Run on selected switches' : 'Run on group';
            if (nextMode === 'adhoc') renderAdhocList();
            syncFormState();
        });
    });
    pruneAdhocSelectionForTemplate();
    if (targetMode === 'adhoc') renderAdhocList();

    // Template card search + OS-match filter + Semaphore Views pills + Select / Quick Dry Run / Re-run / Inspect buttons.
    const tplSearch = root.querySelector('[data-sem-tpl-search]');
    const osOnlyBox = root.querySelector('[data-sem-os-only]');
    const viewButtons = Array.from(root.querySelectorAll('[data-sem-view-filter]'));
    let activeViewFilter = 'all';
    function filterTemplateCards() {
        const q = tplSearch ? tplSearch.value.trim().toLowerCase() : '';
        const osOnly = !!(osOnlyBox && osOnlyBox.checked);
        root.querySelectorAll('[data-sem-tpl-card]').forEach(card => {
            const matchText = q === '' || (card.dataset.semTplText || '').indexOf(q) !== -1;
            const matchOs = !osOnly || card.dataset.semTplOs === '1';
            const matchView = activeViewFilter === 'all' || String(card.dataset.semTplView || '0') === activeViewFilter;
            card.hidden = !(matchText && matchOs && matchView);
        });
    }
    if (tplSearch) tplSearch.addEventListener('input', filterTemplateCards);
    if (osOnlyBox) osOnlyBox.addEventListener('change', filterTemplateCards);
    viewButtons.forEach(btn => {
        btn.addEventListener('click', () => {
            activeViewFilter = String(btn.dataset.semViewFilter || 'all');
            viewButtons.forEach(b => b.setAttribute('aria-selected', String(b === btn)));
            filterTemplateCards();
        });
    });

    // Template Inspector (metadata + per-template recent runs).
    const inspectorPanel = root.querySelector('[data-sem-inspector-panel]');
    const inspectorTitle = root.querySelector('[data-sem-inspector-title]');
    const inspectorMeta = root.querySelector('[data-sem-inspector-meta]');
    const inspectorLinks = root.querySelector('[data-sem-inspector-links]');
    const inspectorTbody = root.querySelector('[data-sem-inspector-tbody]');
    const inspectorClose = root.querySelector('[data-sem-inspector-close]');
    if (inspectorClose && inspectorPanel) {
        inspectorClose.addEventListener('click', () => { inspectorPanel.hidden = true; });
    }
    function lookupName(list, id) {
        if (!Array.isArray(list) || !id) return '';
        const found = list.find(x => Number(x.id) === Number(id));
        return found ? (found.name || ('#' + id)) : ('#' + id);
    }
    async function openTemplateInspector(tplId) {
        if (!inspectorPanel || !tplId) return;
        const tpl = templatesData.find(t => Number(t.id) === Number(tplId));
        inspectorPanel.hidden = false;
        if (inspectorTitle) inspectorTitle.textContent = tpl ? ('Template: ' + tpl.name) : ('Template #' + tplId);
        if (inspectorMeta) inspectorMeta.textContent = tpl && tpl.playbook ? ('Playbook: ' + tpl.playbook) : '';
        if (inspectorLinks) {
            const parts = [];
            if (tpl) {
                if (tpl.repository_id) parts.push('Repository: ' + lookupName(projectInfoData.repositories, tpl.repository_id));
                if (tpl.inventory_id) parts.push('Inventory: ' + lookupName(projectInfoData.inventories, tpl.inventory_id));
                if (tpl.environment_id) parts.push('Variable group: ' + lookupName(projectInfoData.environments, tpl.environment_id));
                if (Array.isArray(tpl.surveyVars) && tpl.surveyVars.length) {
                    parts.push('Survey vars: ' + tpl.surveyVars.map(v => v.name).join(', '));
                }
            }
            inspectorLinks.textContent = parts.length ? parts.join(' · ') : 'Loading template runs…';
        }
        if (inspectorTbody) {
            inspectorTbody.textContent = '';
            const tr = document.createElement('tr');
            const td = document.createElement('td');
            td.colSpan = 6;
            td.textContent = 'Loading recent runs for this template…';
            tr.appendChild(td);
            inspectorTbody.appendChild(tr);
        }
        if (!tplTasksUrlTpl) return;
        try {
            const url = withProject(tplTasksUrlTpl.replace('999999', String(tplId)));
            const res = await fetch(url, { headers: { 'Accept': 'application/json' } });
            const data = await res.json();
            if (!inspectorTbody) return;
            inspectorTbody.textContent = '';
            const tasks = (res.ok && data.ok && Array.isArray(data.tasks)) ? data.tasks : [];
            if (!tasks.length) {
                const tr = document.createElement('tr');
                const td = document.createElement('td');
                td.colSpan = 6;
                td.textContent = res.ok ? 'No recent runs recorded for this template.' : (data.error || 'Failed to load template runs.');
                tr.appendChild(td);
                inspectorTbody.appendChild(tr);
                return;
            }
            tasks.forEach(task => {
                const tr = document.createElement('tr');
                const tdId = document.createElement('td');
                const codeId = document.createElement('code');
                codeId.textContent = '#' + task.id;
                tdId.appendChild(codeId);

                const tdSt = document.createElement('td');
                const badge = document.createElement('span');
                badge.className = statusClass(task.status);
                badge.textContent = task.status || 'unknown';
                tdSt.appendChild(badge);

                const tdLim = document.createElement('td');
                const codeLim = document.createElement('code');
                codeLim.textContent = task.limit || 'all';
                tdLim.appendChild(codeLim);

                const tdMsg = document.createElement('td');
                tdMsg.textContent = task.message || '—';

                const tdCr = document.createElement('td');
                tdCr.className = 'text-nowrap';
                tdCr.textContent = task.created ? String(task.created).slice(0, 19).replace('T', ' ') + ' UTC' : '—';

                const tdAct = document.createElement('td');
                const viewBtn = document.createElement('button');
                viewBtn.type = 'button';
                viewBtn.className = 'btn btn-default btn-xs';
                viewBtn.textContent = 'View log';
                viewBtn.addEventListener('click', () => openLog(task.id, '#' + task.id + ' · ' + (tpl ? tpl.name : ('Template #' + tplId))));
                tdAct.appendChild(viewBtn);

                tr.appendChild(tdId); tr.appendChild(tdSt); tr.appendChild(tdLim); tr.appendChild(tdMsg); tr.appendChild(tdCr); tr.appendChild(tdAct);
                inspectorTbody.appendChild(tr);
            });
        } catch (err) {
            if (inspectorTbody) {
                inspectorTbody.textContent = '';
                const tr = document.createElement('tr');
                const td = document.createElement('td');
                td.colSpan = 6;
                td.textContent = 'Error loading template runs: ' + String(err);
                tr.appendChild(td);
                inspectorTbody.appendChild(tr);
            }
        }
    }
    root.querySelectorAll('[data-sem-inspect-tpl]').forEach(btn => {
        btn.addEventListener('click', () => openTemplateInspector(Number(btn.dataset.semInspectTpl || 0)));
    });

    function selectTemplate(tplId, scrollToForm, replayParams) {
        if (!tplSelect) return;
        tplSelect.value = String(tplId);
        if (replayParams && typeof replayParams === 'object') {
            if (dryRunBox && replayParams.dry_run !== undefined) dryRunBox.checked = !!replayParams.dry_run;
        }
        syncFormState();
        if (replayParams && typeof replayParams === 'object' && form) {
            const setChecked = (sel, val) => {
                const el = form.querySelector(sel);
                if (el && val !== undefined) el.checked = !!val;
            };
            const setVal = (sel, val) => {
                const el = form.querySelector(sel);
                if (el && val !== undefined) el.value = String(val);
            };
            setChecked('input[name="diff"]', replayParams.diff);
            setChecked('input[name="debug"]', replayParams.debug);
            setVal('input[name="tags"]', replayParams.tags || '');
            setVal('input[name="skip_tags"]', replayParams.skip_tags || '');
            setVal('input[name="git_branch"]', replayParams.git_branch || '');
            if (replayParams.survey && typeof replayParams.survey === 'object' && surveyContainer) {
                surveyContainer.querySelectorAll('[data-sem-survey-field]').forEach(el => {
                    const key = el.getAttribute('data-sem-survey-field');
                    if (key && el.type !== 'password' && Object.prototype.hasOwnProperty.call(replayParams.survey, key)) {
                        el.value = String(replayParams.survey[key]);
                    }
                });
            }
        }
        if (scrollToForm && form && typeof form.scrollIntoView === 'function') {
            form.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
    }
    root.querySelectorAll('[data-sem-select-tpl]').forEach(btn => {
        btn.addEventListener('click', () => selectTemplate(btn.dataset.semSelectTpl, true));
    });
    root.querySelectorAll('[data-sem-rerun-tpl]').forEach(btn => {
        btn.addEventListener('click', () => {
            let params = null;
            if (btn.dataset.semRerunParams) {
                try { params = JSON.parse(btn.dataset.semRerunParams); } catch (e) { params = null; }
            }
            selectTemplate(btn.dataset.semRerunTpl, true, params);
        });
    });
    root.querySelectorAll('[data-sem-quick-dry]').forEach(btn => {
        btn.addEventListener('click', () => {
            const tplId = Number(btn.dataset.semQuickDry || 0);
            if (!tplId) return;
            triggerRun({
                project_id: projectId,
                template_id: tplId,
                dry_run: true,
                diff: true,
                debug: false,
                note: 'Quick dry run',
                confirm_text: '',
                survey: {}
            });
        });
    });

    // History & Schedules tabs + Status pills + History search.
    const historyTabs = Array.from(root.querySelectorAll('[data-sem-history-tab]'));
    const historyPanes = Array.from(root.querySelectorAll('[data-sem-history-pane]'));
    const historyFiltersBar = root.querySelector('[data-sem-history-filters]');
    const statusButtons = Array.from(root.querySelectorAll('[data-sem-status-filter]'));
    const historySearch = root.querySelector('[data-sem-history-search]');
    let activeStatusFilter = 'all';

    historyTabs.forEach(btn => {
        btn.addEventListener('click', () => {
            const key = btn.dataset.semHistoryTab;
            historyTabs.forEach(b => b.setAttribute('aria-selected', String(b === btn)));
            historyPanes.forEach(p => { p.hidden = p.dataset.semHistoryPane !== key; });
            if (historyFiltersBar) historyFiltersBar.hidden = (key === 'rollouts' || key === 'firmware' || key === 'approvals' || key === 'schedules' || key === 'project-info' || key === 'events' || key === 'manage-templates');
        });
    });

    function filterJobRows() {
        const q = historySearch ? historySearch.value.trim().toLowerCase() : '';
        root.querySelectorAll('[data-sem-job-row]').forEach(row => {
            const matchSt = activeStatusFilter === 'all' || row.dataset.semJobStatus === activeStatusFilter;
            const matchText = q === '' || (row.dataset.semJobText || '').indexOf(q) !== -1;
            row.hidden = !(matchSt && matchText);
        });
    }
    statusButtons.forEach(btn => {
        btn.addEventListener('click', () => {
            activeStatusFilter = btn.dataset.semStatusFilter || 'all';
            statusButtons.forEach(b => {
                if (b.classList) {
                    b.classList.toggle('btn-primary', b === btn);
                    b.classList.toggle('btn-default', b !== btn);
                }
            });
            filterJobRows();
        });
    });
    if (historySearch) historySearch.addEventListener('input', filterJobRows);

    // Schedule pause/resume, delete, and create.
    function bindScheduleToggle(btn) {
        btn.addEventListener('click', async () => {
            const schedId = Number(btn.dataset.semToggleSched || 0);
            if (!schedId) return;
            const nextActive = btn.dataset.semSchedActive !== '1';
            btn.disabled = true;
            try {
                const url = withProject(scheduleUrlTpl.replace('999999', String(schedId)));
                const res = await fetch(url, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({ active: nextActive, project_id: projectId })
                });
                const data = await res.json();
                if (res.ok && data.ok) {
                    const isOn = !!data.active;
                    btn.dataset.semSchedActive = isOn ? '1' : '0';
                    btn.textContent = isOn ? 'Pause' : 'Resume';
                    const badge = root.querySelector('[data-sem-sched-badge="' + schedId + '"]');
                    if (badge) {
                        badge.className = 'sem-badge ' + (isOn ? 'sem-badge-ok' : 'sem-badge-warn');
                        badge.textContent = isOn ? 'Active' : 'Paused';
                    }
                }
            } finally {
                btn.disabled = false;
            }
        });
    }
    function bindScheduleDelete(btn) {
        btn.addEventListener('click', async () => {
            const schedId = Number(btn.dataset.semDeleteSched || 0);
            if (!schedId || !scheduleDeleteUrlTpl) return;
            if (typeof confirm === 'function' && !confirm('Delete Semaphore schedule #' + schedId + '?')) return;
            btn.disabled = true;
            try {
                const url = withProject(scheduleDeleteUrlTpl.replace('999999', String(schedId)));
                const res = await fetch(url, {
                    method: 'DELETE',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }
                });
                const data = await res.json();
                if (res.ok && data.ok) {
                    const row = root.querySelector('[data-sem-sched-row="' + schedId + '"]');
                    if (row && typeof row.remove === 'function') row.remove();
                }
            } finally {
                btn.disabled = false;
            }
        });
    }
    root.querySelectorAll('[data-sem-toggle-sched]').forEach(bindScheduleToggle);
    root.querySelectorAll('[data-sem-delete-sched]').forEach(bindScheduleDelete);

    const cronPreset = root.querySelector('[data-sem-cron-preset]');
    const cronInput = root.querySelector('[data-sem-cron-input]');
    if (cronPreset && cronInput) {
        cronPreset.addEventListener('change', () => {
            if (cronPreset.value) cronInput.value = cronPreset.value;
        });
    }
    const createSchedForm = root.querySelector('[data-sem-create-sched-form]');
    const schedError = root.querySelector('[data-sem-sched-error]');
    if (createSchedForm && scheduleCreateUrl) {
        createSchedForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (schedError) { schedError.hidden = true; schedError.textContent = ''; }
            const nameEl = createSchedForm.querySelector('input[name="name"]');
            const tplEl = createSchedForm.querySelector('select[name="template_id"]');
            const btn = createSchedForm.querySelector('[data-sem-create-sched-btn]');
            if (btn) btn.disabled = true;
            try {
                const res = await fetch(withProject(scheduleCreateUrl), {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({
                        project_id: projectId,
                        name: nameEl ? nameEl.value : '',
                        template_id: Number(tplEl ? tplEl.value : 0),
                        cron: cronInput ? cronInput.value : '',
                        active: true
                    })
                });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    if (schedError) { schedError.textContent = data.error || 'Failed to create schedule.'; schedError.hidden = false; }
                    return;
                }
                const s = data.schedule || {};
                const tbody = root.querySelector('[data-sem-sched-tbody]');
                const wrap = root.querySelector('[data-sem-sched-table-wrap]');
                const emptyMsg = root.querySelector('[data-sem-sched-empty]');
                if (wrap) wrap.hidden = false;
                if (emptyMsg) emptyMsg.hidden = true;
                if (tbody && s.id) {
                    const tr = document.createElement('tr');
                    tr.setAttribute('data-sem-sched-row', String(s.id));
                    const tdName = document.createElement('td');
                    const strong = document.createElement('strong');
                    strong.textContent = s.name || ('Schedule #' + s.id);
                    tdName.appendChild(strong);
                    const tdTpl = document.createElement('td');
                    tdTpl.textContent = s.template_name || '';
                    const tdCron = document.createElement('td');
                    const code = document.createElement('code');
                    code.textContent = s.cron || '';
                    tdCron.appendChild(code);
                    const tdState = document.createElement('td');
                    const badge = document.createElement('span');
                    badge.className = 'sem-badge ' + (s.active ? 'sem-badge-ok' : 'sem-badge-warn');
                    badge.setAttribute('data-sem-sched-badge', String(s.id));
                    badge.textContent = s.active ? 'Active' : 'Paused';
                    tdState.appendChild(badge);
                    const tdAct = document.createElement('td');
                    const toggleBtn = document.createElement('button');
                    toggleBtn.type = 'button';
                    toggleBtn.className = 'btn btn-default btn-xs';
                    toggleBtn.dataset.semToggleSched = String(s.id);
                    toggleBtn.dataset.semSchedActive = s.active ? '1' : '0';
                    toggleBtn.textContent = s.active ? 'Pause' : 'Resume';
                    bindScheduleToggle(toggleBtn);
                    const delBtn = document.createElement('button');
                    delBtn.type = 'button';
                    delBtn.className = 'btn btn-danger btn-xs';
                    delBtn.style.marginLeft = '4px';
                    delBtn.dataset.semDeleteSched = String(s.id);
                    delBtn.textContent = 'Delete';
                    bindScheduleDelete(delBtn);
                    tdAct.appendChild(toggleBtn);
                    tdAct.appendChild(delBtn);
                    tr.appendChild(tdName); tr.appendChild(tdTpl); tr.appendChild(tdCron); tr.appendChild(tdState); tr.appendChild(tdAct);
                    tbody.appendChild(tr);
                }
                if (nameEl) nameEl.value = '';
            } catch (err) {
                if (schedError) { schedError.textContent = 'Request error: ' + String(err); schedError.hidden = false; }
            } finally {
                if (btn) btn.disabled = false;
            }
        });
    }

    // Live job history refresh.
    function renderHistoryRows(tbody, tasks) {
        if (!tbody || !Array.isArray(tasks)) return;
        tbody.textContent = '';
        tasks.forEach(task => {
            const st = String(task.status || 'unknown');
            const stBucket = (st === 'running' || st === 'waiting') ? 'running' : (st === 'success' ? 'success' : ((st === 'error' || st === 'failed' || st === 'stopped') ? 'failed' : 'other'));
            const tr = document.createElement('tr');
            tr.setAttribute('data-sem-job-row', '');
            tr.dataset.semJobStatus = stBucket;
            tr.dataset.semJobText = ('#' + task.id + ' ' + (task.template_name || '') + ' ' + (task.limit || '') + ' ' + (task.message || '')).toLowerCase();

            const tdId = document.createElement('td');
            const cId = document.createElement('code');
            cId.textContent = '#' + task.id;
            tdId.appendChild(cId);

            const tdTpl = document.createElement('td');
            const sTpl = document.createElement('strong');
            sTpl.textContent = task.template_name || '';
            tdTpl.appendChild(sTpl);
            if (task.dry_run) {
                const b = document.createElement('span');
                b.className = 'sem-badge sem-badge-warn';
                b.style.marginLeft = '4px';
                b.textContent = 'dry-run';
                tdTpl.appendChild(b);
            }

            const tdSt = document.createElement('td');
            const bSt = document.createElement('span');
            bSt.className = statusClass(st);
            bSt.textContent = st;
            tdSt.appendChild(bSt);

            const tdLim = document.createElement('td');
            const cLim = document.createElement('code');
            cLim.textContent = task.limit || 'all';
            tdLim.appendChild(cLim);

            const tdMsg = document.createElement('td');
            tdMsg.textContent = task.message || '—';

            const tdCr = document.createElement('td');
            tdCr.className = 'text-nowrap';
            tdCr.textContent = task.created ? String(task.created).slice(0, 19).replace('T', ' ') + ' UTC' : '—';

            const tdAct = document.createElement('td');
            const viewBtn = document.createElement('button');
            viewBtn.type = 'button';
            viewBtn.className = 'btn btn-default btn-xs';
            viewBtn.textContent = 'View log';
            viewBtn.addEventListener('click', () => openLog(task.id, '#' + task.id + ' · ' + (task.template_name || '')));
            tdAct.appendChild(viewBtn);
            if (canRun && mode === 'device' && Number(task.template_id) > 0) {
                const reBtn = document.createElement('button');
                reBtn.type = 'button';
                reBtn.className = 'btn btn-default btn-xs';
                reBtn.style.marginLeft = '4px';
                reBtn.textContent = 'Re-run';
                reBtn.addEventListener('click', () => selectTemplate(task.template_id, true, {
                    template_id: task.template_id,
                    dry_run: !!task.dry_run,
                    diff: !!task.diff,
                    debug: !!task.debug,
                    tags: task.tags || '',
                    skip_tags: task.skip_tags || '',
                    git_branch: task.git_branch || '',
                    survey: task.survey || {}
                }));
                tdAct.appendChild(reBtn);
            }
            if (task.url) {
                const ext = document.createElement('a');
                ext.className = 'btn btn-default btn-xs';
                ext.style.marginLeft = '4px';
                ext.href = task.url;
                ext.target = '_blank';
                ext.rel = 'noopener noreferrer';
                ext.textContent = 'Semaphore';
                tdAct.appendChild(ext);
            }
            tr.appendChild(tdId); tr.appendChild(tdTpl); tr.appendChild(tdSt); tr.appendChild(tdLim); tr.appendChild(tdMsg); tr.appendChild(tdCr); tr.appendChild(tdAct);
            tbody.appendChild(tr);
        });
        filterJobRows();
    }

    async function refreshHistory() {
        if (!historyUrl) return;
        try {
            const res = await fetch(withProject(historyUrl), { headers: { 'Accept': 'application/json' } });
            const data = await res.json();
            if (!res.ok || !data.ok) return;
            const devBody = root.querySelector('[data-sem-history-tbody="device"]');
            const allBody = root.querySelector('[data-sem-history-tbody="all"]');
            if (devBody && Array.isArray(data.deviceTasks)) renderHistoryRows(devBody, data.deviceTasks);
            if (allBody && Array.isArray(data.allTasks)) renderHistoryRows(allBody, data.allTasks);
            const cDev = root.querySelector('[data-sem-count-device]');
            const cAll = root.querySelector('[data-sem-count-all]');
            if (cDev && Array.isArray(data.deviceTasks)) cDev.textContent = String(data.deviceTasks.length);
            if (cAll && Array.isArray(data.allTasks)) cAll.textContent = String(data.allTasks.length);
        } catch (e) {}
    }

    const refreshHistBtn = root.querySelector('[data-sem-refresh-history]');
    if (refreshHistBtn) refreshHistBtn.addEventListener('click', refreshHistory);

    // Safe ANSI SGR color parser (DOM text nodes only — zero innerHTML).
    const ansiColorMap = {
        31: 'sem-ansi-red', 91: 'sem-ansi-red',
        32: 'sem-ansi-green', 92: 'sem-ansi-green',
        33: 'sem-ansi-yellow', 93: 'sem-ansi-yellow',
        34: 'sem-ansi-blue', 94: 'sem-ansi-blue',
        35: 'sem-ansi-magenta', 95: 'sem-ansi-magenta',
        36: 'sem-ansi-cyan', 96: 'sem-ansi-cyan',
        90: 'sem-ansi-gray'
    };

    function semanticConsoleClass(token) {
        const t = String(token || '').toLowerCase();
        if (t === 'before') return 'sem-hl-before';
        if (t === 'after') return 'sem-hl-after';
        if (t === 'up') return 'sem-hl-up';
        if (t === 'down') return 'sem-hl-down';
        if (t === 'missing' || t === 'lost' || t === 'failed' || t === 'fail' || t === 'invalid' || t === 'poe lost') return 'sem-hl-bad';
        if (t === 'new/changed' || t === 'new' || t === 'poe new') return 'sem-hl-change';
        if (t === 'valid' || t === 'passed' || t === 'pass') return 'sem-hl-good';
        return '';
    }

    function applySemanticConsoleColors(lineEl) {
        if (!lineEl) return;
        const fullText = lineEl.textContent || '';
        if (fullText.indexOf('BEFORE VS. AFTER REPORT') !== -1) {
            lineEl.classList.add('sem-console-title');
        }
        if (/^\s*-?\s*DIFF\s*-/.test(fullText)) {
            lineEl.classList.add('sem-console-diff');
        }
        const prevLine = lineEl.previousElementSibling;
        const prevWasResult = !!(prevLine && prevLine.classList && prevLine.classList.contains('sem-console-result-line'));
        const isResultLine = /PRE-FLIGHT\s+(PASS|FAIL)\b/i.test(fullText)
            || (prevWasResult && /^\s+\S/.test(fullText) && !/^\s*(ok:|changed:|failed=|TASK \[|PLAY RECAP)/.test(fullText));
        if (isResultLine) {
            lineEl.classList.add('sem-console-result-line');
        }
        const tokenRe = /\b(PoE Lost|PoE New|New\/Changed|Before|After|UP|DOWN|Missing|MISSING|Lost|LOST|Failed|FAILED|Fail|FAIL|Invalid|INVALID|Valid|VALID|Passed|PASSED|Pass|PASS)\b/g;
        const walker = document.createTreeWalker(lineEl, NodeFilter.SHOW_TEXT, null);
        const textNodes = [];
        let currentNode;
        while ((currentNode = walker.nextNode())) {
            textNodes.push(currentNode);
        }
        textNodes.forEach(textNode => {
            const text = textNode.nodeValue || '';
            tokenRe.lastIndex = 0;
            if (!tokenRe.test(text)) return;
            tokenRe.lastIndex = 0;
            const frag = document.createDocumentFragment();
            let last = 0;
            let match;
            while ((match = tokenRe.exec(text)) !== null) {
                if (match.index > last) {
                    frag.appendChild(document.createTextNode(text.slice(last, match.index)));
                }
                const cls = semanticConsoleClass(match[0]);
                if (cls) {
                    const span = document.createElement('span');
                    span.className = cls;
                    span.textContent = match[0];
                    frag.appendChild(span);
                } else {
                    frag.appendChild(document.createTextNode(match[0]));
                }
                last = tokenRe.lastIndex;
            }
            if (last < text.length) {
                frag.appendChild(document.createTextNode(text.slice(last)));
            }
            if (textNode.parentNode) {
                textNode.parentNode.replaceChild(frag, textNode);
            }
        });
    }

    function appendAnsiLine(container, rawText, highlight) {
        const div = document.createElement('div');
        div.className = 'sem-console-line' + (highlight ? ' is-match' : '');
        const regex = /\x1B\[([0-9;]*)m/g;
        let lastIndex = 0;
        let colorCls = '';
        let bold = false;
        let match;
        while ((match = regex.exec(rawText)) !== null) {
            if (match.index > lastIndex) {
                const chunk = rawText.slice(lastIndex, match.index);
                if (colorCls || bold) {
                    const span = document.createElement('span');
                    span.className = (colorCls ? colorCls + ' ' : '') + (bold ? 'sem-ansi-bold' : '');
                    span.textContent = chunk;
                    div.appendChild(span);
                } else {
                    div.appendChild(document.createTextNode(chunk));
                }
            }
            const codes = (match[1] || '0').split(';').map(Number);
            codes.forEach(c => {
                if (c === 0) { colorCls = ''; bold = false; }
                else if (c === 1) { bold = true; }
                else if (ansiColorMap[c]) { colorCls = ansiColorMap[c]; }
            });
            lastIndex = regex.lastIndex;
        }
        if (lastIndex < rawText.length) {
            const tail = rawText.slice(lastIndex);
            if (colorCls || bold) {
                const span = document.createElement('span');
                span.className = (colorCls ? colorCls + ' ' : '') + (bold ? 'sem-ansi-bold' : '');
                span.textContent = tail;
                div.appendChild(span);
            } else {
                div.appendChild(document.createTextNode(tail));
            }
        }
        container.appendChild(div);
        applySemanticConsoleColors(div);
    }

    // Ansible PLAY RECAP parser (per-host ok/changed/unreachable/failed/skipped summary).
    function parsePlayRecap(lines) {
        const rows = [];
        let inRecap = false;
        lines.forEach(item => {
            const plain = String(item.output || '');
            if (plain.indexOf('PLAY RECAP') !== -1) {
                inRecap = true;
                return;
            }
            if (!inRecap) return;
            const m = plain.match(/^\s*([A-Za-z0-9._:@-]+)\s*:\s*(ok=\d+.*)$/);
            if (!m) return;
            const host = m[1];
            const stats = m[2];
            const pick = k => {
                const km = stats.match(new RegExp('\\b' + k + '=(\\d+)'));
                return km ? Number(km[1]) : 0;
            };
            rows.push({
                host,
                ok: pick('ok'),
                changed: pick('changed'),
                unreachable: pick('unreachable'),
                failed: pick('failed'),
                skipped: pick('skipped')
            });
        });
        return rows;
    }

    function renderRecap(lines) {
        if (!recapPanel) return;
        const rows = parsePlayRecap(lines);
        recapPanel.textContent = '';
        if (!rows.length) {
            recapPanel.hidden = true;
            return;
        }
        recapPanel.hidden = false;
        const title = document.createElement('div');
        title.className = 'sem-sub';
        title.style.marginBottom = '4px';
        title.textContent = 'Ansible PLAY RECAP (click a host to filter console output):';
        recapPanel.appendChild(title);

        const tbl = document.createElement('table');
        tbl.className = 'sem-table';
        tbl.style.marginTop = '0';
        const thead = document.createElement('thead');
        const htr = document.createElement('tr');
        ['Host', 'ok', 'changed', 'unreachable', 'failed', 'skipped'].forEach(h => {
            const th = document.createElement('th');
            th.textContent = h;
            htr.appendChild(th);
        });
        thead.appendChild(htr);
        tbl.appendChild(thead);

        const tbody = document.createElement('tbody');
        rows.forEach(r => {
            const tr = document.createElement('tr');
            const tdHost = document.createElement('td');
            const hBtn = document.createElement('button');
            hBtn.type = 'button';
            hBtn.className = 'btn btn-link btn-xs';
            hBtn.style.padding = '0';
            hBtn.setAttribute('data-sem-recap-host', r.host);
            hBtn.textContent = r.host;
            hBtn.addEventListener('click', () => {
                if (logSearch) {
                    logSearch.value = r.host;
                    renderConsole();
                }
            });
            tdHost.appendChild(hBtn);
            tr.appendChild(tdHost);

            [
                { val: r.ok, cls: 'sem-badge sem-badge-ok' },
                { val: r.changed, cls: r.changed > 0 ? 'sem-badge sem-badge-warn' : 'sem-badge sem-badge-muted' },
                { val: r.unreachable, cls: r.unreachable > 0 ? 'sem-badge sem-badge-err' : 'sem-badge sem-badge-muted' },
                { val: r.failed, cls: r.failed > 0 ? 'sem-badge sem-badge-err' : 'sem-badge sem-badge-muted' },
                { val: r.skipped, cls: 'sem-badge sem-badge-muted' }
            ].forEach(c => {
                const td = document.createElement('td');
                const b = document.createElement('span');
                b.className = c.cls;
                b.textContent = String(c.val);
                td.appendChild(b);
                tr.appendChild(td);
            });
            tbody.appendChild(tr);
        });
        tbl.appendChild(tbody);
        recapPanel.appendChild(tbl);
    }

    function renderConsole() {
        if (!consoleEl) return;
        const q = logSearch ? logSearch.value.trim().toLowerCase() : '';
        consoleEl.textContent = '';
        if (!lastLines.length) {
            consoleEl.textContent = lastTerminal ? '(No console output recorded.)' : 'Waiting for Ansible output…';
            if (logMatches) logMatches.textContent = '';
            return;
        }
        let matchCount = 0;
        lastLines.forEach(item => {
            const plain = String(item.output || '');
            const raw = String(item.raw !== undefined ? item.raw : plain);
            const isMatch = q !== '' && plain.toLowerCase().indexOf(q) !== -1;
            if (isMatch) matchCount++;
            if (q === '' || isMatch) {
                appendAnsiLine(consoleEl, raw, isMatch);
            }
        });
        if (logMatches) {
            logMatches.textContent = q === '' ? '' : (matchCount + ' matching line' + (matchCount === 1 ? '' : 's'));
        }
        if (!autoScrollBox || autoScrollBox.checked) {
            consoleEl.scrollTop = consoleEl.scrollHeight;
        }
    }

    if (logSearch) logSearch.addEventListener('input', renderConsole);

    function stopPolling() {
        if (pollTimer !== null) {
            clearTimeout(pollTimer);
            pollTimer = null;
        }
    }

    function scheduleNextPoll() {
        stopPolling();
        if (activeTaskId === null || lastTerminal) return;
        const hidden = (typeof document !== 'undefined' && !!document.hidden);
        const delay = hidden ? POLL_HIDDEN_MS : POLL_ACTIVE_MS;
        pollTimer = setTimeout(() => {
            if (activeTaskId !== null && !lastTerminal) {
                fetchTaskLog(activeTaskId);
            }
        }, delay);
    }

    if (typeof document !== 'undefined' && typeof document.addEventListener === 'function') {
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden && activeTaskId !== null && !lastTerminal) {
                fetchTaskLog(activeTaskId);
            }
        });
    }

    async function fetchTaskLog(taskId) {
        let url = withProject(taskUrlTpl.replace('999999', String(taskId)));
        if (logCursor > 0) {
            url += (url.indexOf('?') === -1 ? '?after=' : '&after=') + String(logCursor);
        }
        try {
            const res = await fetch(url, { headers: { 'Accept': 'application/json' } });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                if (consoleEl) consoleEl.textContent = data.error || ('Failed to load task #' + taskId);
                stopPolling();
                return;
            }
            const task = data.task || {};
            lastTerminal = !!data.terminal;
            const incoming = Array.isArray(data.lines) ? data.lines : [];
            const isIncremental = !!data.incremental && logCursor > 0;
            const hadLinesBefore = lastLines.length > 0;
            if (data.truncated) logTruncated = true;

            if (isIncremental) {
                if (incoming.length > 0) {
                    lastLines = lastLines.concat(incoming);
                    if (lastLines.length > MAX_CLIENT_LINES) {
                        lastLines = lastLines.slice(lastLines.length - MAX_CLIENT_LINES);
                        logTruncated = true;
                    }
                }
            } else {
                lastLines = incoming.length > MAX_CLIENT_LINES
                    ? incoming.slice(incoming.length - MAX_CLIENT_LINES)
                    : incoming;
                if (incoming.length > MAX_CLIENT_LINES) logTruncated = true;
            }

            if (typeof data.nextCursor === 'number' && data.nextCursor >= 0) {
                logCursor = data.nextCursor;
            } else {
                logCursor = lastLines.length;
            }

            if (logStatus) {
                logStatus.className = statusClass(task.status);
                logStatus.textContent = task.status || 'unknown';
            }
            if (logMeta) {
                const bits = [];
                if (task.limit) bits.push('limit: ' + task.limit);
                if (task.dry_run) bits.push('dry-run');
                if (task.diff) bits.push('diff');
                if (logTruncated) bits.push('showing latest ' + lastLines.length + ' lines');
                if (task.durationSeconds !== null && task.durationSeconds !== undefined) {
                    bits.push(task.durationSeconds + 's');
                } else if (!lastTerminal && runStartedAt !== null) {
                    bits.push(Math.max(1, Math.round((Date.now() - runStartedAt) / 1000)) + 's elapsed');
                }
                logMeta.textContent = bits.join(' · ');
            }
            if (extLink) {
                if (task.url) { extLink.href = task.url; extLink.hidden = false; }
                else { extLink.hidden = true; }
            }
            if (downloadLink && downloadUrlTpl) {
                downloadLink.href = withProject(downloadUrlTpl.replace('999999', String(taskId)));
                downloadLink.hidden = false;
            }
            if (stopBtn) {
                stopBtn.hidden = !(canRun && !lastTerminal);
            }
            if (rediscoverBtn) {
                rediscoverBtn.hidden = !(canRun && rediscoverUrl && lastTerminal && String(task.status || '').toLowerCase() === 'success');
            }
            if (endMaintBtn) {
                endMaintBtn.hidden = !(canRun && endMaintUrlTpl && activeMaintScheduleId > 0 && lastTerminal);
            }
            if (validateBtn) {
                validateBtn.hidden = !(validateUrlTpl && lastTerminal && data.hasBeforeSnapshot);
            }
            if (data.validation && typeof data.validation === 'object') {
                renderValidationReport(data.validation);
            }
            renderRecap(lastLines);
            const q = logSearch ? logSearch.value.trim() : '';
            if (isIncremental && hadLinesBefore && q === '' && !logTruncated && consoleEl) {
                if (incoming.length > 0) {
                    incoming.forEach(item => {
                        const plain = String(item.output || '');
                        const raw = String(item.raw !== undefined ? item.raw : plain);
                        appendAnsiLine(consoleEl, raw, false);
                    });
                    if (!autoScrollBox || autoScrollBox.checked) {
                        consoleEl.scrollTop = consoleEl.scrollHeight;
                    }
                }
            } else {
                renderConsole();
            }
            updateTabTitle(taskId, task.status || 'unknown', lastTerminal);
            if (lastTerminal) {
                stopPolling();
                if (!finalDrainPending) {
                    // Re-fetch once after the short server cache expires to pick up any
                    // last output batch flushed just after the terminal status update.
                    finalDrainPending = true;
                    pollTimer = setTimeout(() => {
                        if (activeTaskId !== null) fetchTaskLog(activeTaskId);
                    }, 2600);
                    return;
                }
                finalDrainPending = false;
                refreshHistory();
                maybeNotifyDone(taskId, task.status || 'finished', logTitle ? logTitle.textContent : '');
            } else {
                finalDrainPending = false;
                scheduleNextPoll();
            }
        } catch (err) {
            if (consoleEl) consoleEl.textContent = 'Error polling task log: ' + String(err);
            stopPolling();
        }
    }

    function openLog(taskId, label) {
        stopPolling();
        activeTaskId = Number(taskId);
        notifiedTaskId = null;
        lastLines = [];
        logCursor = 0;
        logTruncated = false;
        lastTerminal = false;
        finalDrainPending = false;
        runStartedAt = Date.now();
        if (logPanel) logPanel.hidden = false;
        if (reportsPanel) { reportsPanel.hidden = true; reportsPanel.textContent = ''; }
        if (reportsBtn) reportsBtn.hidden = !(taskReportsUrlTpl && taskReportFileUrlTpl);
        if (recapPanel) { recapPanel.hidden = true; recapPanel.textContent = ''; }
        if (validationPanel) { validationPanel.hidden = true; validationPanel.textContent = ''; }
        if (validateBtn) { validateBtn.hidden = true; validateBtn.disabled = false; validateBtn.textContent = 'Validate after-state'; }
        if (rediscoverBtn) { rediscoverBtn.hidden = true; rediscoverBtn.disabled = false; rediscoverBtn.textContent = 'Force LibreNMS discovery'; }
        if (endMaintBtn) { endMaintBtn.hidden = true; endMaintBtn.disabled = false; endMaintBtn.textContent = 'End maintenance now'; }
        if (logTitle) logTitle.textContent = label || ('Task #' + activeTaskId);
        if (logStatus) { logStatus.className = 'sem-badge sem-badge-run'; logStatus.textContent = 'loading'; }
        if (consoleEl) consoleEl.textContent = 'Loading console output…';
        fetchTaskLog(activeTaskId);
    }

    root.querySelectorAll('[data-sem-view-task]').forEach(btn => {
        btn.addEventListener('click', () => {
            openLog(btn.dataset.semViewTask, btn.dataset.semTaskLabel);
        });
    });

    function formatReportBytes(bytes) {
        const n = Number(bytes || 0);
        if (n < 1024) return n + ' B';
        if (n < 1024 * 1024) return (n / 1024).toFixed(1) + ' KB';
        return (n / (1024 * 1024)).toFixed(1) + ' MB';
    }
    function reportKindLabel(kind) {
        const k = String(kind || '');
        if (k === 'report') return 'Report';
        if (k === 'progress') return 'Progress log';
        if (k === 'transcript') return 'CLI transcript';
        if (k === 'baseline') return 'Baseline JSON';
        return k || 'File';
    }
    function reportFileUrl(taskId, fileName, download) {
        let url = taskReportFileUrlTpl.replace('999999', String(taskId));
        url += '?file=' + encodeURIComponent(fileName);
        if (download) url += '&download=1';
        if (projectId) url += '&project=' + encodeURIComponent(String(projectId));
        return url;
    }
    function renderTaskReports(taskId, data) {
        if (!reportsPanel) return;
        reportsPanel.textContent = '';
        reportsPanel.hidden = false;
        const box = document.createElement('div');
        box.className = 'sem-members-box';
        const head = document.createElement('div');
        head.style.display = 'flex';
        head.style.alignItems = 'center';
        head.style.justifyContent = 'space-between';
        head.style.gap = '8px';
        const title = document.createElement('strong');
        const files = Array.isArray(data.files) ? data.files : [];
        title.textContent = 'Task #' + taskId + ' reports (' + files.length + ')';
        head.appendChild(title);
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'btn btn-default btn-xs';
        close.textContent = 'Close';
        close.addEventListener('click', () => { reportsPanel.hidden = true; reportsPanel.textContent = ''; });
        head.appendChild(close);
        box.appendChild(head);
        if (!files.length) {
            const empty = document.createElement('div');
            empty.className = 'text-muted';
            empty.style.marginTop = '6px';
            empty.textContent = 'No report files found for the devices in this task yet.';
            box.appendChild(empty);
            reportsPanel.appendChild(box);
            return;
        }
        const wrap = document.createElement('div');
        wrap.style.overflowX = 'auto';
        const table = document.createElement('table');
        table.className = 'sem-table';
        const thead = document.createElement('thead');
        const htr = document.createElement('tr');
        ['Host', 'Type', 'File', 'Size', 'Modified', 'Actions'].forEach(label => {
            const th = document.createElement('th');
            th.textContent = label;
            htr.appendChild(th);
        });
        thead.appendChild(htr);
        table.appendChild(thead);
        const tbody = document.createElement('tbody');
        files.forEach(f => {
            const tr = document.createElement('tr');
            const tdHost = document.createElement('td');
            tdHost.textContent = f.host || '—';
            const tdKind = document.createElement('td');
            tdKind.textContent = reportKindLabel(f.kind);
            const tdFile = document.createElement('td');
            const code = document.createElement('code');
            code.style.fontSize = '11px';
            code.textContent = f.name || '';
            tdFile.appendChild(code);
            const tdSize = document.createElement('td');
            tdSize.textContent = formatReportBytes(f.size);
            const tdTime = document.createElement('td');
            tdTime.textContent = f.mtime ? new Date(Number(f.mtime) * 1000).toLocaleString() : '—';
            const tdAct = document.createElement('td');
            const view = document.createElement('a');
            view.className = 'btn btn-default btn-xs';
            view.target = '_blank';
            view.rel = 'noopener noreferrer';
            view.href = reportFileUrl(taskId, f.name || '', false);
            view.textContent = 'View';
            const dl = document.createElement('a');
            dl.className = 'btn btn-default btn-xs';
            dl.style.marginLeft = '4px';
            dl.href = reportFileUrl(taskId, f.name || '', true);
            dl.textContent = 'Download';
            tdAct.appendChild(view);
            tdAct.appendChild(dl);
            tr.appendChild(tdHost); tr.appendChild(tdKind); tr.appendChild(tdFile);
            tr.appendChild(tdSize); tr.appendChild(tdTime); tr.appendChild(tdAct);
            tbody.appendChild(tr);
        });
        table.appendChild(tbody);
        wrap.appendChild(table);
        box.appendChild(wrap);
        reportsPanel.appendChild(box);
    }
    async function loadTaskReports(taskId) {
        if (!reportsPanel || !taskReportsUrlTpl || activeTaskId === null) return;
        reportsPanel.hidden = false;
        reportsPanel.textContent = '';
        const loading = document.createElement('div');
        loading.className = 'sem-members-box text-muted';
        loading.textContent = 'Loading task reports…';
        reportsPanel.appendChild(loading);
        try {
            const url = withProject(taskReportsUrlTpl.replace('999999', String(taskId)));
            const res = await fetch(url, { headers: { 'Accept': 'application/json' } });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                reportsPanel.textContent = '';
                const err = document.createElement('div');
                err.className = 'alert alert-warning';
                err.style.margin = '0';
                err.textContent = (data && data.error) ? data.error : 'Unable to load task reports.';
                reportsPanel.appendChild(err);
                return;
            }
            renderTaskReports(taskId, data);
        } catch (e) {
            reportsPanel.textContent = '';
            const err = document.createElement('div');
            err.className = 'alert alert-warning';
            err.style.margin = '0';
            err.textContent = 'Reports request error: ' + String(e);
            reportsPanel.appendChild(err);
        }
    }
    if (reportsBtn) {
        reportsBtn.addEventListener('click', () => {
            if (activeTaskId === null) return;
            if (reportsPanel && !reportsPanel.hidden) {
                reportsPanel.hidden = true;
                reportsPanel.textContent = '';
                return;
            }
            loadTaskReports(activeTaskId);
        });
    }
    if (closeBtn) {
        closeBtn.addEventListener('click', () => {
            stopPolling();
            activeTaskId = null;
            restoreTabTitle();
            if (reportsPanel) { reportsPanel.hidden = true; reportsPanel.textContent = ''; }
            if (reportsBtn) reportsBtn.hidden = true;
            if (logPanel) logPanel.hidden = true;
        });
    }

    // Plain-HTTP clipboard helper with textarea fallback (#25).
    async function semCopyText(text, btn, defaultLabel) {
        let ok = false;
        try {
            if (navigator.clipboard && navigator.clipboard.writeText) {
                await navigator.clipboard.writeText(text);
                ok = true;
            }
        } catch (e) {}
        if (!ok) {
            try {
                const ta = document.createElement('textarea');
                ta.value = text;
                ta.setAttribute('readonly', '');
                ta.style.position = 'fixed';
                ta.style.left = '-9999px';
                document.body.appendChild(ta);
                ta.select();
                ok = document.execCommand('copy');
                document.body.removeChild(ta);
            } catch (e) {}
        }
        if (btn) {
            btn.textContent = ok ? '\u2713 Copied' : 'Copy failed';
            setTimeout(() => { btn.textContent = defaultLabel; }, 1500);
        }
        return ok;
    }

    // Safe JSON fetch wrapper handling 419/500 HTML responses without throwing SyntaxError (#24).
    async function semFetchJson(url, opts) {
        const res = await fetch(url, opts);
        const ct = (res.headers && res.headers.get('content-type')) || '';
        if (res.status === 419) {
            return { res, data: { ok: false, error: 'Session expired (CSRF 419) — please reload the page.' } };
        }
        if (ct === '' || ct.indexOf('application/json') !== -1) {
            try {
                if (typeof res.json === 'function') {
                    return { res, data: await res.json() };
                }
            } catch (e) {}
        }
        const text = typeof res.text === 'function' ? await res.text().catch(() => '') : '';
        return {
            res,
            data: { ok: false, error: res.ok ? 'Unexpected non-JSON response.' : ('HTTP ' + res.status + (text ? ': ' + text.slice(0, 140) : '')) }
        };
    }

    if (copyBtn) {
        copyBtn.addEventListener('click', async () => {
            const plain = lastLines.map(l => String(l.output || '')).join('\n');
            await semCopyText(plain, copyBtn, 'Copy log');
        });
    }

    if (endMaintBtn && endMaintUrlTpl) {
        endMaintBtn.addEventListener('click', async () => {
            if (!activeMaintScheduleId) return;
            endMaintBtn.disabled = true;
            try {
                const res = await fetch(endMaintUrlTpl.replace('999999', String(activeMaintScheduleId)), {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }
                });
                const data = await res.json();
                if (res.ok && data.ok) {
                    activeMaintScheduleId = 0;
                    endMaintBtn.textContent = 'Maintenance ended';
                    if (formNotice) {
                        formNotice.textContent = data.message || 'Maintenance window ended — alerting resumed.';
                        formNotice.hidden = false;
                    }
                } else {
                    endMaintBtn.disabled = false;
                }
            } catch (err) {
                endMaintBtn.disabled = false;
            }
        });
    }

    if (rediscoverBtn && rediscoverUrl) {
        rediscoverBtn.addEventListener('click', async () => {
            rediscoverBtn.disabled = true;
            try {
                const res = await fetch(rediscoverUrl, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }
                });
                const data = await res.json();
                if (res.ok && data.ok) {
                    rediscoverBtn.textContent = 'Discovery scheduled';
                    if (formNotice) {
                        formNotice.textContent = data.message || 'Device scheduled for LibreNMS discovery.';
                        formNotice.hidden = false;
                    }
                } else {
                    rediscoverBtn.disabled = false;
                    if (formError) {
                        formError.textContent = data.error || 'Failed to schedule LibreNMS discovery.';
                        formError.hidden = false;
                    }
                }
            } catch (err) {
                rediscoverBtn.disabled = false;
            }
        });
    }

    // 3.3 Pre-flight readiness report
    function renderPreflightReport(report) {
        if (!preflightPanel || !report) return;
        preflightPanel.textContent = '';
        preflightPanel.hidden = false;

        const head = document.createElement('div');
        head.style.display = 'flex';
        head.style.justifyContent = 'space-between';
        head.style.alignItems = 'center';
        head.style.marginBottom = '6px';
        const title = document.createElement('strong');
        title.textContent = 'Pre-flight report' + (report.template ? ' · ' + report.template : '') + ' (' + (report.targetCount || 0) + ' target' + (report.targetCount === 1 ? '' : 's') + ')';
        const badge = document.createElement('span');
        badge.className = 'sem-badge ' + (report.ready ? 'sem-badge-ok' : 'sem-badge-err');
        badge.textContent = report.ready
            ? 'Ready'
            : ((report.blockerCount || 0) + ' blocker' + (report.blockerCount === 1 ? '' : 's'));
        head.appendChild(title);
        head.appendChild(badge);
        preflightPanel.appendChild(head);

        const tbl = document.createElement('table');
        tbl.className = 'sem-table';
        tbl.style.marginTop = '0';
        const tbody = document.createElement('tbody');
        (Array.isArray(report.checks) ? report.checks : []).forEach(c => {
            const tr = document.createElement('tr');
            const tdLbl = document.createElement('td');
            tdLbl.textContent = c.label || c.key;
            if (Array.isArray(c.failedDevices) && c.failedDevices.length) {
                const sub = document.createElement('div');
                sub.className = 'sem-sub';
                sub.textContent = 'Failed: ' + c.failedDevices.join(', ');
                tdLbl.appendChild(sub);
            }
            const tdVal = document.createElement('td');
            const st = document.createElement('span');
            st.className = 'sem-badge ' + (c.status === 'pass' ? 'sem-badge-ok' : (c.status === 'fail' ? 'sem-badge-err' : (c.status === 'warn' ? 'sem-badge-warn' : 'sem-badge-muted')));
            st.textContent = c.display || c.status;
            tdVal.appendChild(st);
            tr.appendChild(tdLbl);
            tr.appendChild(tdVal);
            tbody.appendChild(tr);
        });
        tbl.appendChild(tbody);
        preflightPanel.appendChild(tbl);

        if (!report.ready) {
            const warn = document.createElement('div');
            warn.className = 'text-danger';
            warn.style.marginTop = '6px';
            warn.style.fontWeight = '600';
            warn.textContent = 'Deployment blocked — resolve failed checks first.';
            preflightPanel.appendChild(warn);
        }
    }

    if (preflightBtn && preflightUrl) {
        preflightBtn.addEventListener('click', async () => {
            if (!tplSelect) return;
            preflightBtn.disabled = true;
            if (formError) { formError.hidden = true; formError.textContent = ''; }
            const maintEl = form ? form.querySelector('select[name="maintenance_minutes"]') : null;
            const body = {
                project_id: projectId,
                template_id: Number(tplSelect.value || 0),
                dry_run: !!(dryRunBox && dryRunBox.checked),
                maintenance_minutes: maintEl ? Number(maintEl.value || 0) : 0
            };
            if (mode === 'device') {
                body.device_id = Number(root.dataset.semDeviceId || 0);
            } else if (targetMode === 'adhoc') {
                body.selected_device_ids = Array.from(adhocSelected);
            } else if (groupSelect) {
                body.group_id = Number(groupSelect.value || 0);
                if (groupPreview) {
                    const picks = Array.from(groupPreview.querySelectorAll('input[data-sem-host-pick]:checked')).map(cb => Number(cb.value));
                    if (picks.length) body.selected_device_ids = picks;
                }
            }
            try {
                const res = await fetch(withProject(preflightUrl), {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify(body)
                });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    if (formError) { formError.textContent = data.error || 'Pre-flight check failed.'; formError.hidden = false; }
                    return;
                }
                renderPreflightReport(data);
            } catch (err) {
                if (formError) { formError.textContent = 'Pre-flight request error: ' + String(err); formError.hidden = false; }
            } finally {
                preflightBtn.disabled = false;
            }
        });
    }

    // 3.4 Post-flight before/after validation renderer
    function renderValidationReport(validation) {
        if (!validationPanel || !validation || !Array.isArray(validation.devices)) return;
        validationPanel.textContent = '';
        validationPanel.hidden = false;

        const head = document.createElement('div');
        head.style.display = 'flex';
        head.style.justifyContent = 'space-between';
        head.style.alignItems = 'center';
        head.style.marginBottom = '6px';
        const title = document.createElement('strong');
        title.textContent = 'Post-flight LibreNMS validation (Before vs After)';
        const badge = document.createElement('span');
        badge.className = 'sem-badge ' + (validation.passed ? 'sem-badge-ok' : 'sem-badge-err');
        badge.textContent = validation.passed ? 'All checks passed' : ((validation.failedChecks || 0) + ' failed');
        head.appendChild(title);
        head.appendChild(badge);
        validationPanel.appendChild(head);

        validation.devices.forEach(dev => {
            const devTitle = document.createElement('div');
            devTitle.className = 'sem-sub';
            devTitle.style.marginTop = '6px';
            devTitle.textContent = dev.hostname + (dev.passed ? ' — Pass' : ' — ' + dev.failedChecks + ' failed');
            validationPanel.appendChild(devTitle);

            const tbl = document.createElement('table');
            tbl.className = 'sem-table';
            tbl.style.marginTop = '2px';
            const thead = document.createElement('thead');
            const htr = document.createElement('tr');
            ['Validation', 'Before', 'After', 'Result'].forEach(h => {
                const th = document.createElement('th');
                th.textContent = h;
                htr.appendChild(th);
            });
            thead.appendChild(htr);
            tbl.appendChild(thead);

            const tbody = document.createElement('tbody');
            (Array.isArray(dev.metrics) ? dev.metrics : []).forEach(m => {
                const tr = document.createElement('tr');
                const tdL = document.createElement('td'); tdL.textContent = m.label || m.key;
                const tdB = document.createElement('td'); tdB.textContent = m.before || '—';
                const tdA = document.createElement('td'); tdA.textContent = m.after || '—';
                const tdR = document.createElement('td');
                const b = document.createElement('span');
                b.className = 'sem-badge ' + (m.status === 'pass' ? 'sem-badge-ok' : (m.status === 'fail' ? 'sem-badge-err' : 'sem-badge-muted'));
                b.textContent = m.status === 'pass' ? 'Pass' : (m.status === 'fail' ? 'Fail' : 'Info');
                tdR.appendChild(b);
                tr.appendChild(tdL); tr.appendChild(tdB); tr.appendChild(tdA); tr.appendChild(tdR);
                tbody.appendChild(tr);
            });
            tbl.appendChild(tbody);
            validationPanel.appendChild(tbl);
        });
    }

    if (validateBtn && validateUrlTpl) {
        validateBtn.addEventListener('click', async () => {
            if (activeTaskId === null) return;
            validateBtn.disabled = true;
            validateBtn.textContent = 'Validating…';
            try {
                const url = withProject(validateUrlTpl.replace('999999', String(activeTaskId)));
                const res = await fetch(url, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }
                });
                const data = await res.json();
                if (res.ok && data.ok && data.validation) {
                    renderValidationReport(data.validation);
                    validateBtn.textContent = 'Re-validate after-state';
                } else {
                    validateBtn.textContent = 'Validate after-state';
                    if (formError) { formError.textContent = data.error || 'Post-flight validation failed.'; formError.hidden = false; }
                }
            } catch (err) {
                validateBtn.textContent = 'Validate after-state';
            } finally {
                validateBtn.disabled = false;
            }
        });
    }

    function confirmStopTaskDialog(taskId) {
        return new Promise(resolve => {
            if (!document.body || typeof document.body.appendChild !== 'function') {
                resolve(false);
                return;
            }
            const overlay = document.createElement('div');
            overlay.className = 'sem-confirm-overlay';
            overlay.setAttribute('role', 'dialog');
            overlay.setAttribute('aria-modal', 'true');
            overlay.setAttribute('aria-labelledby', 'sem-stop-confirm-title');

            const dialog = document.createElement('div');
            dialog.className = 'sem-confirm-dialog';

            const title = document.createElement('h4');
            title.id = 'sem-stop-confirm-title';
            title.textContent = 'Stop task #' + taskId + '?';

            const msg = document.createElement('p');
            msg.textContent = 'This sends a stop request to Semaphore immediately. If a switch upgrade or reload is in progress, it may not complete cleanly. Are you sure you want to stop this task?';

            const actions = document.createElement('div');
            actions.className = 'sem-confirm-actions';

            const cancel = document.createElement('button');
            cancel.type = 'button';
            cancel.className = 'btn btn-default btn-sm';
            cancel.textContent = 'Cancel';

            const confirm = document.createElement('button');
            confirm.type = 'button';
            confirm.className = 'btn btn-danger btn-sm';
            confirm.textContent = 'Yes, stop task';

            function close(confirmed) {
                document.removeEventListener('keydown', onKey);
                if (overlay.parentNode) overlay.parentNode.removeChild(overlay);
                resolve(confirmed);
            }
            function onKey(ev) {
                if (ev.key === 'Escape') {
                    ev.preventDefault();
                    close(false);
                }
            }

            cancel.addEventListener('click', () => close(false));
            confirm.addEventListener('click', () => close(true));
            overlay.addEventListener('click', ev => {
                if (ev.target === overlay) close(false);
            });
            document.addEventListener('keydown', onKey);

            actions.appendChild(cancel);
            actions.appendChild(confirm);
            dialog.appendChild(title);
            dialog.appendChild(msg);
            dialog.appendChild(actions);
            overlay.appendChild(dialog);
            document.body.appendChild(overlay);
            if (typeof cancel.focus === 'function') cancel.focus();
        });
    }

    if (stopBtn) {
        stopBtn.addEventListener('click', async () => {
            if (activeTaskId === null || stopBtn.disabled) return;
            const taskId = activeTaskId;
            const confirmed = await confirmStopTaskDialog(taskId);
            if (!confirmed) return;
            stopBtn.disabled = true;
            try {
                const url = withProject(stopUrlTpl.replace('999999', String(taskId)));
                await fetch(url, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({ project_id: projectId })
                });
                fetchTaskLog(taskId);
            } finally {
                stopBtn.disabled = false;
            }
        });
    }

    let runInFlight = false;
    async function triggerRun(payload) {
        if (runInFlight) return;
        runInFlight = true;
        if (formError) { formError.hidden = true; formError.textContent = ''; }
        if (formNotice) { formNotice.hidden = true; formNotice.textContent = ''; }
        let runUrl = root.dataset.semRunUrl || '';
        if (mode === 'group') {
            if (targetMode === 'adhoc' && adhocRunUrl) {
                runUrl = adhocRunUrl;
            } else if (groupSelect) {
                runUrl = groupRunUrlTpl.replace('999999', String(groupSelect.value));
            }
        }
        if (!runUrl) { runInFlight = false; return; }

        if (submitBtn) submitBtn.disabled = true;
        root.querySelectorAll('[data-sem-quick-dry]').forEach(b => { b.disabled = true; });
        try {
            let requestPayload = payload;
            let maintenancePrompted = false;
            while (true) {
                const { res, data } = await semFetchJson(runUrl, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify(requestPayload)
                });
                if (!res.ok || !data.ok) {
                    if (!maintenancePrompted && data.maintenance_required) {
                        maintenancePrompted = true;
                        const minutes = Number(data.suggested_maintenance_minutes || 60);
                        const targetLabel = mode === 'device'
                            ? (root.dataset.semTargetName || 'this switch')
                            : 'the selected switch(es)';
                        const promptText = 'LibreNMS maintenance is required for ' + targetLabel + '.\n\n'
                            + 'Create a LibreNMS maintenance window automatically for ' + minutes + ' minutes and continue?\n\n'
                            + 'OK = Yes, create maintenance and continue\nCancel = No, stop';
                        const approved = (typeof window !== 'undefined' && typeof window.confirm === 'function')
                            ? window.confirm(promptText)
                            : false;
                        if (!approved) {
                            if (formError) {
                                formError.textContent = 'Run stopped: no LibreNMS maintenance window was created for ' + targetLabel + '.';
                                formError.hidden = false;
                            }
                            return;
                        }
                        const maintSelect = form ? form.querySelector('select[name="maintenance_minutes"]') : null;
                        if (maintSelect && Array.from(maintSelect.options).some(opt => Number(opt.value) === minutes)) {
                            maintSelect.value = String(minutes);
                        }
                        requestPayload = Object.assign({}, requestPayload, { maintenance_minutes: minutes });
                        continue;
                    }
                    if (data.preflight) renderPreflightReport(data.preflight);
                    if (formError) { formError.textContent = data.error || 'Failed to start Semaphore task.'; formError.hidden = false; }
                    return;
                }
                if (confirmInput) confirmInput.value = '';
                activeMaintScheduleId = Number(data.maintenance_schedule_id || 0);
                if (formNotice) {
                    const notes = [];
                    if (Number(data.maintenance_minutes || 0) > 0 && activeMaintScheduleId > 0) {
                        notes.push('LibreNMS Maintenance Mode scheduled for ' + data.maintenance_minutes + ' minutes (schedule #' + activeMaintScheduleId + ') — alerts silenced during execution.');
                    }
                    if (Array.isArray(data.excludedHosts) && data.excludedHosts.length > 0) {
                        notes.push('Excluded ' + data.excludedHosts.length + ' switch(es) already in LibreNMS maintenance: ' + data.excludedHosts.join(', '));
                    }
                    if (notes.length > 0) {
                        formNotice.textContent = notes.join(' ');
                        formNotice.hidden = false;
                    }
                }
                const t = data.task || {};
                const tpl = templatesData.find(x => Number(x.id) === Number(requestPayload.template_id));
                const tplName = tpl ? tpl.name : ('Template #' + requestPayload.template_id);
                openLog(t.id, '#' + t.id + ' · ' + tplName);
                return;
            }
        } catch (err) {
            if (formError) { formError.textContent = 'Request error: ' + String(err); formError.hidden = false; }
        } finally {
            runInFlight = false;
            if (submitBtn) submitBtn.disabled = false;
            root.querySelectorAll('[data-sem-quick-dry]').forEach(b => { b.disabled = false; });
        }
    }

    if (form) {
        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            const survey = {};
            if (surveyContainer) {
                surveyContainer.querySelectorAll('[data-sem-survey-field]').forEach(el => {
                    const key = el.getAttribute('data-sem-survey-field');
                    if (key) survey[key] = el.value;
                });
            }
            const getVal = sel => {
                const el = form.querySelector(sel);
                return el ? (el.value || '') : '';
            };
            const getChecked = sel => {
                const el = form.querySelector(sel);
                return !!(el && el.checked);
            };
            const payload = {
                project_id: projectId,
                template_id: Number(tplSelect ? tplSelect.value : 0),
                dry_run: !!(dryRunBox && dryRunBox.checked),
                diff: getChecked('input[name="diff"]'),
                debug: getChecked('input[name="debug"]'),
                note: getVal('input[name="note"]'),
                tags: getVal('input[name="tags"]'),
                skip_tags: getVal('input[name="skip_tags"]'),
                git_branch: getVal('input[name="git_branch"]'),
                maintenance_minutes: Number(getVal('select[name="maintenance_minutes"]') || 0),
                exclude_in_maintenance: getChecked('input[name="exclude_in_maintenance"]'),
                confirm_text: confirmInput ? confirmInput.value : '',
                survey
            };
            if (mode === 'group') {
                let picks = [];
                if (targetMode === 'adhoc') {
                    picks = Array.from(adhocSelected);
                } else if (groupPreview) {
                    groupPreview.querySelectorAll('input[data-sem-host-pick]').forEach(cb => {
                        if (cb.checked) picks.push(Number(cb.value));
                    });
                }
                if (!picks.length) {
                    if (formError) {
                        formError.textContent = targetMode === 'adhoc'
                            ? 'Select at least one switch before running.'
                            : 'Select at least one host in the group before running.';
                        formError.hidden = false;
                    }
                    return;
                }
                payload.selected_device_ids = picks;
            }
            await triggerRun(payload);
        });
    }

    // Full Project & Template Management CRUD (v0.6.0 & v0.7.0).
    const manageUrls = {
        templates: root.dataset.semManageTemplatesUrl || '',
        views: root.dataset.semManageViewsUrl || '',
        repositories: root.dataset.semManageRepositoriesUrl || '',
        inventories: root.dataset.semManageInventoriesUrl || '',
        environments: root.dataset.semManageEnvironmentsUrl || '',
        keys: root.dataset.semManageKeysUrl || '',
        integrations: root.dataset.semManageIntegrationsUrl || '',
        users: root.dataset.semManageUsersUrl || '',
        runners: root.dataset.semManageRunnersUrl || '',
        global_users: root.dataset.semManageGlobalUsersUrl || ''
    };
    const tokensUrl = root.dataset.semManageTokensUrl || '';
    const projectUpdateUrl = root.dataset.semManageProjectUrl || '';
    const projectsCreateUrl = root.dataset.semManageProjectsUrl || '';
    const projectRestoreUrl = root.dataset.semManageRestoreUrl || '';
    const inventorySyncUrl = root.dataset.semInventorySyncUrl || '';
    const taskDeleteUrlTpl = root.dataset.semTaskDeleteUrlTemplate || '';
    const tplStopAllUrlTpl = root.dataset.semTplStopAllUrlTemplate || '';
    const projOk = root.querySelector('[data-sem-proj-ok]');
    function reloadSoon() {
        if (typeof window !== 'undefined' && window.location && typeof window.location.reload === 'function') {
            setTimeout(() => window.location.reload(), 400);
        }
    }

    // Key Store type switcher (show password or SSH key inputs dynamically).
    const keyTypeSel = root.querySelector('[data-sem-key-type]');
    if (keyTypeSel) {
        const syncKeyFields = () => {
            const t = keyTypeSel.value;
            root.querySelectorAll('[data-sem-key-pass]').forEach(el => { el.hidden = (t !== 'login_password'); });
            root.querySelectorAll('[data-sem-key-ssh]').forEach(el => { el.hidden = (t !== 'ssh'); });
        };
        keyTypeSel.addEventListener('change', syncKeyFields);
        syncKeyFields();
    }

    // Generic Create / Edit Resource forms (repositories, inventories, environments, keys, integrations, users).
    const projErr = root.querySelector('[data-sem-proj-err]');
    root.querySelectorAll('[data-sem-edit-resource]').forEach(btn => {
        btn.addEventListener('click', () => {
            const resType = btn.dataset.semEditResource || '';
            const details = root.querySelector('[data-sem-resource-details="' + resType + '"]');
            const rForm = root.querySelector('[data-sem-create-resource="' + resType + '"]');
            const summary = root.querySelector('[data-sem-resource-summary="' + resType + '"]');
            const submit = root.querySelector('[data-sem-resource-submit="' + resType + '"]');
            if (!rForm) return;
            let item = {};
            try { item = JSON.parse(btn.dataset.semEditPayload || '{}'); } catch (e) { item = {}; }
            if (details) details.open = true;
            const editEl = rForm.querySelector('input[name="edit_id"]');
            if (editEl) editEl.value = String(item.id || 0);
            ['name', 'git_url', 'git_branch', 'type'].forEach(k => {
                const el = rForm.querySelector('[name="' + k + '"]');
                if (el && item[k] !== undefined) el.value = String(item[k]);
            });
            if (summary) summary.textContent = 'Edit #' + (item.id || '') + ' — ' + (item.name || resType);
            if (submit) submit.textContent = 'Save changes';
        });
    });

    root.querySelectorAll('[data-sem-create-resource]').forEach(rForm => {
        rForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const resType = rForm.dataset.semCreateResource || '';
            const base = manageUrls[resType] || '';
            if (!base) return;
            if (projErr) { projErr.hidden = true; projErr.textContent = ''; }
            if (projOk) { projOk.hidden = true; projOk.textContent = ''; }
            const payload = { project_id: projectId };
            let editId = 0;
            rForm.querySelectorAll('input,select,textarea').forEach(el => {
                if (!el.name) return;
                if (el.name === 'edit_id') { editId = Number(el.value || 0); return; }
                payload[el.name] = (el.type === 'checkbox') ? !!el.checked : el.value;
            });
            const url = editId > 0 ? (base + '/' + editId) : base;
            const method = editId > 0 ? 'PUT' : 'POST';
            try {
                const res = await fetch(withProject(url), {
                    method,
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify(payload)
                });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    if (projErr) { projErr.textContent = data.error || ('Failed to save ' + resType); projErr.hidden = false; }
                    return;
                }
                reloadSoon();
            } catch (err) {
                if (projErr) { projErr.textContent = 'Request error: ' + String(err); projErr.hidden = false; }
            }
        });
    });

    // Sync LibreNMS Device Group (or all devices) directly into a Semaphore Static Inventory.
    const syncInvForm = root.querySelector('[data-sem-sync-inventory-form]');
    if (syncInvForm && inventorySyncUrl) {
        syncInvForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (projErr) { projErr.hidden = true; projErr.textContent = ''; }
            if (projOk) { projOk.hidden = true; projOk.textContent = ''; }
            const payload = { project_id: projectId };
            syncInvForm.querySelectorAll('input,select').forEach(el => {
                if (el.name) payload[el.name] = el.value;
            });
            try {
                const res = await fetch(withProject(inventorySyncUrl), {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify(payload)
                });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    if (projErr) { projErr.textContent = data.error || 'Failed to sync inventory to Semaphore.'; projErr.hidden = false; }
                    return;
                }
                const inv = data.inventory || {};
                if (projOk) {
                    projOk.textContent = 'Inventory "' + (inv.name || '') + '" ' + (inv.action || 'synced') + ' in Semaphore (' + (inv.hostCount || 0) + ' hosts).';
                    projOk.hidden = false;
                }
                reloadSoon();
            } catch (err) {
                if (projErr) { projErr.textContent = 'Request error: ' + String(err); projErr.hidden = false; }
            }
        });
    }

    // Project settings update, project create, and project restore from JSON.
    const updateProjForm = root.querySelector('[data-sem-update-project-form]');
    if (updateProjForm && projectUpdateUrl) {
        updateProjForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (projErr) { projErr.hidden = true; projErr.textContent = ''; }
            const g = s => { const el = updateProjForm.querySelector(s); return el ? el.value : ''; };
            const alertEl = updateProjForm.querySelector('input[name="alert"]');
            const res = await fetch(withProject(projectUpdateUrl), {
                method: 'PUT',
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({
                    project_id: projectId,
                    name: g('input[name="name"]'),
                    max_parallel_tasks: Number(g('input[name="max_parallel_tasks"]') || 0),
                    alert_chat: g('input[name="alert_chat"]'),
                    alert: !!(alertEl && alertEl.checked)
                })
            });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                if (projErr) { projErr.textContent = data.error || 'Failed to update project settings.'; projErr.hidden = false; }
                return;
            }
            if (projOk) { projOk.textContent = 'Project settings updated in Semaphore.'; projOk.hidden = false; }
            reloadSoon();
        });
    }
    const createProjForm = root.querySelector('[data-sem-create-project-form]');
    if (createProjForm && projectsCreateUrl) {
        createProjForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (projErr) { projErr.hidden = true; projErr.textContent = ''; }
            const nEl = createProjForm.querySelector('input[name="name"]');
            const mEl = createProjForm.querySelector('input[name="max_parallel_tasks"]');
            const res = await fetch(projectsCreateUrl, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({ name: nEl ? nEl.value : '', max_parallel_tasks: Number(mEl ? mEl.value : 0) })
            });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                if (projErr) { projErr.textContent = data.error || 'Failed to create project.'; projErr.hidden = false; }
                return;
            }
            if (projOk) { projOk.textContent = 'Created Semaphore project #' + (data.project ? data.project.id : '?') + '.'; projOk.hidden = false; }
            reloadSoon();
        });
    }
    const restoreProjForm = root.querySelector('[data-sem-restore-project-form]');
    if (restoreProjForm && projectRestoreUrl) {
        restoreProjForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (projErr) { projErr.hidden = true; projErr.textContent = ''; }
            const jEl = restoreProjForm.querySelector('textarea[name="backup_json"]');
            const res = await fetch(projectRestoreUrl, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({ backup_json: jEl ? jEl.value : '' })
            });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                if (projErr) { projErr.textContent = data.error || 'Failed to restore project.'; projErr.hidden = false; }
                return;
            }
            if (projOk) { projOk.textContent = 'Restored Semaphore project #' + (data.project ? data.project.id : '?') + '!'; projOk.hidden = false; }
            reloadSoon();
        });
    }

    // Inline project team role switcher.
    root.querySelectorAll('[data-sem-user-role]').forEach(sel => {
        sel.addEventListener('change', async () => {
            const uid = Number(sel.dataset.semUserRole || 0);
            if (!uid || !manageUrls.users) return;
            const res = await fetch(withProject(manageUrls.users + '/' + uid), {
                method: 'PUT',
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({ project_id: projectId, role: sel.value })
            });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                if (projErr) { projErr.textContent = data.error || 'Failed to update role.'; projErr.hidden = false; }
            } else if (projOk) {
                projOk.textContent = 'Updated role for user #' + uid + ' to ' + sel.value + '.';
                projOk.hidden = false;
            }
        });
    });

    // Delete individual task from history & Emergency Stop All running tasks for a template.
    root.querySelectorAll('[data-sem-delete-task]').forEach(btn => {
        btn.addEventListener('click', async () => {
            const tid = Number(btn.dataset.semDeleteTask || 0);
            if (!tid || !taskDeleteUrlTpl) return;
            if (typeof confirm === 'function' && !confirm('Delete Semaphore task #' + tid + ' from history?')) return;
            btn.disabled = true;
            const res = await fetch(withProject(taskDeleteUrlTpl.replace('999999', String(tid))), {
                method: 'DELETE',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }
            });
            const data = await res.json();
            if (res.ok && data.ok) {
                const tr = btn.closest ? btn.closest('tr') : null;
                if (tr && typeof tr.remove === 'function') tr.remove();
            } else {
                btn.disabled = false;
            }
        });
    });
    root.querySelectorAll('[data-sem-stop-all-tpl]').forEach(btn => {
        btn.addEventListener('click', async () => {
            const tplId = Number(btn.dataset.semStopAllTpl || 0);
            const label = btn.dataset.semStopAllLabel || ('#' + tplId);
            if (!tplId || !tplStopAllUrlTpl) return;
            if (typeof confirm === 'function' && !confirm('Stop ALL currently running tasks for "' + label + '"?')) return;
            btn.disabled = true;
            try {
                const res = await fetch(withProject(tplStopAllUrlTpl.replace('999999', String(tplId))), {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({ project_id: projectId })
                });
                const data = await res.json();
                if (res.ok && data.ok) {
                    refreshHistory();
                }
            } finally {
                btn.disabled = false;
            }
        });
    });

    // Runner Pause / Resume toggle.
    root.querySelectorAll('[data-sem-toggle-runner]').forEach(btn => {
        btn.addEventListener('click', async () => {
            const rid = Number(btn.dataset.semToggleRunner || 0);
            if (!rid || !manageUrls.runners) return;
            const nextActive = btn.dataset.semRunnerActive !== '1';
            btn.disabled = true;
            try {
                const res = await fetch(withProject(manageUrls.runners + '/' + rid + '/toggle'), {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({ project_id: projectId, active: nextActive })
                });
                const data = await res.json();
                if (res.ok && data.ok) {
                    const isOn = !!data.active;
                    btn.dataset.semRunnerActive = isOn ? '1' : '0';
                    btn.textContent = isOn ? 'Pause' : 'Resume';
                    const badge = root.querySelector('[data-sem-runner-badge="' + rid + '"]');
                    if (badge) {
                        badge.className = 'sem-badge ' + (isOn ? 'sem-badge-ok' : 'sem-badge-warn');
                        badge.textContent = isOn ? 'active' : 'paused';
                    }
                }
            } finally {
                btn.disabled = false;
            }
        });
    });

    // Global Semaphore API Token create & revoke.
    const createTokenBtn = root.querySelector('[data-sem-create-token]');
    const newTokenBox = root.querySelector('[data-sem-new-token-box]');
    if (createTokenBtn && tokensUrl) {
        createTokenBtn.addEventListener('click', async () => {
            createTokenBtn.disabled = true;
            try {
                const res = await fetch(tokensUrl, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({})
                });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    if (projErr) { projErr.textContent = data.error || 'Failed to generate API token.'; projErr.hidden = false; }
                    return;
                }
                const tokId = data.token ? (data.token.id || '') : '';
                if (newTokenBox) {
                    newTokenBox.textContent = '';
                    const wrap = document.createElement('div');
                    wrap.style.display = 'flex';
                    wrap.style.gap = '6px';
                    wrap.style.alignItems = 'center';
                    wrap.style.flexWrap = 'wrap';
                    const lbl = document.createElement('span');
                    lbl.textContent = 'New API token (copy now — shown once): ';
                    const code = document.createElement('code');
                    code.textContent = tokId;
                    const cBtn = document.createElement('button');
                    cBtn.type = 'button';
                    cBtn.className = 'btn btn-xs btn-default';
                    cBtn.textContent = 'Copy';
                    cBtn.addEventListener('click', () => { semCopyText(tokId, cBtn, 'Copy'); });
                    wrap.appendChild(lbl);
                    wrap.appendChild(code);
                    wrap.appendChild(cBtn);
                    newTokenBox.appendChild(wrap);
                    newTokenBox.hidden = false;
                }
            } finally {
                createTokenBtn.disabled = false;
            }
        });
    }
    root.querySelectorAll('[data-sem-revoke-token]').forEach(btn => {
        btn.addEventListener('click', async () => {
            const tid = btn.dataset.semRevokeToken || '';
            if (!tid || !tokensUrl) return;
            if (typeof confirm === 'function' && !confirm('Revoke this Semaphore API token?')) return;
            btn.disabled = true;
            const res = await fetch(tokensUrl, {
                method: 'DELETE',
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({ token_id: tid })
            });
            const data = await res.json();
            if (res.ok && data.ok) reloadSoon();
            else btn.disabled = false;
        });
    });

    // Webhook Integration Details (Aliases, Matchers, Extracted Values).
    const intgPanel = root.querySelector('[data-sem-intg-panel]');
    const intgTitle = root.querySelector('[data-sem-intg-title]');
    const intgClose = root.querySelector('[data-sem-intg-close]');
    const intgAliasesEl = root.querySelector('[data-sem-intg-aliases]');
    const intgMatchersEl = root.querySelector('[data-sem-intg-matchers]');
    const intgValuesEl = root.querySelector('[data-sem-intg-values]');
    const intgAddAliasBtn = root.querySelector('[data-sem-intg-add-alias]');
    const intgMatcherForm = root.querySelector('[data-sem-intg-matcher-form]');
    const intgValueForm = root.querySelector('[data-sem-intg-value-form]');
    let activeIntgId = 0;

    if (intgClose && intgPanel) {
        intgClose.addEventListener('click', () => { intgPanel.hidden = true; activeIntgId = 0; });
    }

    async function loadIntegrationDetails(intgId, name) {
        if (!intgPanel || !intgId || !manageUrls.integrations) return;
        activeIntgId = intgId;
        intgPanel.hidden = false;
        if (intgTitle) intgTitle.textContent = 'Webhook Integration: ' + (name || ('#' + intgId));
        if (intgAliasesEl) intgAliasesEl.textContent = 'Loading…';
        if (intgMatchersEl) intgMatchersEl.textContent = 'Loading…';
        if (intgValuesEl) intgValuesEl.textContent = 'Loading…';
        try {
            const res = await fetch(withProject(manageUrls.integrations + '/' + intgId + '/details'), { headers: { 'Accept': 'application/json' } });
            const data = await res.json();
            if (!res.ok || !data.ok) return;

            if (intgAliasesEl) {
                intgAliasesEl.textContent = '';
                const aliases = Array.isArray(data.aliases) ? data.aliases : [];
                if (!aliases.length) {
                    const p = document.createElement('div'); p.className = 'sem-sub'; p.textContent = 'No webhook URL aliases yet.'; intgAliasesEl.appendChild(p);
                } else {
                    aliases.forEach(a => {
                        const row = document.createElement('div');
                        row.style.marginTop = '4px'; row.style.display = 'flex'; row.style.gap = '4px'; row.style.alignItems = 'center';
                        const c = document.createElement('code'); c.style.wordBreak = 'break-all'; c.textContent = a.url || a.alias;
                        row.appendChild(c);
                        const del = document.createElement('button'); del.type = 'button'; del.className = 'btn btn-link btn-xs'; del.style.color = '#b42318'; del.textContent = '×';
                        del.addEventListener('click', async () => {
                            await fetch(withProject(manageUrls.integrations + '/' + intgId + '/aliases/' + a.id), { method: 'DELETE', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf } });
                            loadIntegrationDetails(intgId, name);
                        });
                        row.appendChild(del);
                        intgAliasesEl.appendChild(row);
                    });
                }
            }
            if (intgMatchersEl) {
                intgMatchersEl.textContent = '';
                const matchers = Array.isArray(data.matchers) ? data.matchers : [];
                if (!matchers.length) {
                    const p = document.createElement('div'); p.className = 'sem-sub'; p.textContent = 'No matchers configured.'; intgMatchersEl.appendChild(p);
                } else {
                    matchers.forEach(m => {
                        const row = document.createElement('div');
                        row.style.marginTop = '4px'; row.style.display = 'flex'; row.style.justifyContent = 'space-between'; row.style.gap = '4px';
                        const txt = document.createElement('span'); txt.textContent = m.name + ' (' + m.match_type + '.' + m.key + ' ' + m.method + ' ' + m.value + ')';
                        row.appendChild(txt);
                        const del = document.createElement('button'); del.type = 'button'; del.className = 'btn btn-link btn-xs'; del.style.color = '#b42318'; del.textContent = '×';
                        del.addEventListener('click', async () => {
                            await fetch(withProject(manageUrls.integrations + '/' + intgId + '/matchers/' + m.id), { method: 'DELETE', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf } });
                            loadIntegrationDetails(intgId, name);
                        });
                        row.appendChild(del);
                        intgMatchersEl.appendChild(row);
                    });
                }
            }
            if (intgValuesEl) {
                intgValuesEl.textContent = '';
                const vals = Array.isArray(data.values) ? data.values : [];
                if (!vals.length) {
                    const p = document.createElement('div'); p.className = 'sem-sub'; p.textContent = 'No extracted values configured.'; intgValuesEl.appendChild(p);
                } else {
                    vals.forEach(v => {
                        const row = document.createElement('div');
                        row.style.marginTop = '4px'; row.style.display = 'flex'; row.style.justifyContent = 'space-between'; row.style.gap = '4px';
                        const txt = document.createElement('span'); txt.textContent = v.name + ' (' + v.value_source + '.' + v.key + ' → ' + v.variable + ')';
                        row.appendChild(txt);
                        const del = document.createElement('button'); del.type = 'button'; del.className = 'btn btn-link btn-xs'; del.style.color = '#b42318'; del.textContent = '×';
                        del.addEventListener('click', async () => {
                            await fetch(withProject(manageUrls.integrations + '/' + intgId + '/values/' + v.id), { method: 'DELETE', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf } });
                            loadIntegrationDetails(intgId, name);
                        });
                        row.appendChild(del);
                        intgValuesEl.appendChild(row);
                    });
                }
            }
        } catch (e) {}
    }

    root.querySelectorAll('[data-sem-inspect-intg]').forEach(btn => {
        btn.addEventListener('click', () => loadIntegrationDetails(Number(btn.dataset.semInspectIntg || 0), btn.dataset.semIntgName || ''));
    });
    if (intgAddAliasBtn) {
        intgAddAliasBtn.addEventListener('click', async () => {
            if (!activeIntgId || !manageUrls.integrations) return;
            await fetch(withProject(manageUrls.integrations + '/' + activeIntgId + '/aliases'), {
                method: 'POST', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify({ project_id: projectId })
            });
            loadIntegrationDetails(activeIntgId, intgTitle ? intgTitle.textContent.replace('Webhook Integration: ', '') : '');
        });
    }
    if (intgMatcherForm) {
        intgMatcherForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (!activeIntgId || !manageUrls.integrations) return;
            const p = { project_id: projectId };
            intgMatcherForm.querySelectorAll('input,select').forEach(el => { if (el.name) p[el.name] = el.value; });
            const res = await fetch(withProject(manageUrls.integrations + '/' + activeIntgId + '/matchers'), {
                method: 'POST', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(p)
            });
            const d = await res.json();
            if (res.ok && d.ok) {
                if (typeof intgMatcherForm.reset === 'function') intgMatcherForm.reset();
                loadIntegrationDetails(activeIntgId, intgTitle ? intgTitle.textContent.replace('Webhook Integration: ', '') : '');
            }
        });
    }
    if (intgValueForm) {
        intgValueForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (!activeIntgId || !manageUrls.integrations) return;
            const p = { project_id: projectId };
            intgValueForm.querySelectorAll('input,select').forEach(el => { if (el.name) p[el.name] = el.value; });
            const res = await fetch(withProject(manageUrls.integrations + '/' + activeIntgId + '/values'), {
                method: 'POST', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(p)
            });
            const d = await res.json();
            if (res.ok && d.ok) {
                if (typeof intgValueForm.reset === 'function') intgValueForm.reset();
                loadIntegrationDetails(activeIntgId, intgTitle ? intgTitle.textContent.replace('Webhook Integration: ', '') : '');
            }
        });
    }

    // Create Semaphore View form.
    const createViewForm = root.querySelector('[data-sem-create-view-form]');
    if (createViewForm && manageUrls.views) {
        createViewForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const titleEl = createViewForm.querySelector('input[name="title"]');
            const res = await fetch(withProject(manageUrls.views), {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({ project_id: projectId, title: titleEl ? titleEl.value : '' })
            });
            const data = await res.json();
            if (res.ok && data.ok) reloadSoon();
        });
    }

    // Generic Delete Resource buttons (templates, views, repositories, inventories, environments, keys).
    root.querySelectorAll('[data-sem-del-resource]').forEach(btn => {
        btn.addEventListener('click', async () => {
            const resType = btn.dataset.semDelResource || '';
            const id = Number(btn.dataset.semDelId || 0);
            const label = btn.dataset.semDelLabel || ('#' + id);
            const base = manageUrls[resType] || '';
            if (!base || !id) return;
            if (typeof confirm === 'function' && !confirm('Delete Semaphore ' + resType + ' "' + label + '"?')) return;
            btn.disabled = true;
            try {
                const res = await fetch(withProject(base + '/' + id), {
                    method: 'DELETE',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }
                });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    if (projErr) { projErr.textContent = data.error || 'Delete failed.'; projErr.hidden = false; }
                    btn.disabled = false;
                    return;
                }
                reloadSoon();
            } catch (err) {
                btn.disabled = false;
            }
        });
    });

    // Task Template Create / Edit form + Survey Variables builder.
    const tplCrudForm = root.querySelector('[data-sem-tpl-crud-form]');
    const tplEditIdEl = root.querySelector('[data-sem-tpl-edit-id]');
    const tplHeadingEl = root.querySelector('[data-sem-tpl-form-heading]');
    const tplResetBtn = root.querySelector('[data-sem-tpl-form-reset]');
    const tplSubmitBtn = root.querySelector('[data-sem-tpl-submit-btn]');
    const tplCrudOk = root.querySelector('[data-sem-tpl-crud-ok]');
    const tplCrudErr = root.querySelector('[data-sem-tpl-crud-err]');
    const surveyBuilder = root.querySelector('[data-sem-survey-builder]');
    const addSurveyRowBtn = root.querySelector('[data-sem-add-survey-row]');

    function appendSurveyBuilderRow(sv) {
        if (!surveyBuilder) return;
        const row = document.createElement('div');
        row.setAttribute('data-sem-sv-row', '1');
        row.style.display = 'flex';
        row.style.flexWrap = 'wrap';
        row.style.gap = '6px';
        row.style.alignItems = 'center';

        const mkIn = (name, ph, val, w) => {
            const i = document.createElement('input');
            i.type = 'text';
            i.className = 'form-control input-sm';
            i.setAttribute('data-sv-field', name);
            i.placeholder = ph;
            i.value = val || '';
            i.style.width = w;
            return i;
        };
        row.appendChild(mkIn('name', 'var_name', sv ? sv.name : '', '140px'));
        row.appendChild(mkIn('title', 'Display label', sv ? sv.title : '', '160px'));

        const sel = document.createElement('select');
        sel.className = 'form-control input-sm';
        sel.setAttribute('data-sv-field', 'type');
        ['string', 'int', 'secret', 'enum'].forEach(t => {
            const o = document.createElement('option');
            o.value = t;
            o.textContent = t;
            if (sv && sv.type === t) o.selected = true;
            sel.appendChild(o);
        });
        row.appendChild(sel);
        row.dataset.svExtra = JSON.stringify({
            description: (sv && sv.description) ? sv.description : '',
            values: (sv && Array.isArray(sv.values)) ? sv.values : undefined
        });

        const reqLbl = document.createElement('label');
        reqLbl.style.fontSize = '11px';
        reqLbl.style.fontWeight = 'normal';
        reqLbl.style.margin = '0';
        const reqCb = document.createElement('input');
        reqCb.type = 'checkbox';
        reqCb.setAttribute('data-sv-field', 'required');
        reqCb.checked = !!(sv && sv.required);
        reqLbl.appendChild(reqCb);
        reqLbl.appendChild(document.createTextNode(' Required'));
        row.appendChild(reqLbl);

        const rmBtn = document.createElement('button');
        rmBtn.type = 'button';
        rmBtn.className = 'btn btn-default btn-xs';
        rmBtn.textContent = 'Remove';
        rmBtn.addEventListener('click', () => { if (typeof row.remove === 'function') row.remove(); });
        row.appendChild(rmBtn);

        surveyBuilder.appendChild(row);
    }

    if (addSurveyRowBtn) {
        addSurveyRowBtn.addEventListener('click', () => appendSurveyBuilderRow(null));
    }

    function resetTemplateCrudForm() {
        if (!tplCrudForm) return;
        if (tplEditIdEl) tplEditIdEl.value = '0';
        if (tplHeadingEl) tplHeadingEl.textContent = 'Create New Task Template';
        if (tplSubmitBtn) tplSubmitBtn.textContent = 'Create template';
        if (tplResetBtn) tplResetBtn.hidden = true;
        if (surveyBuilder) surveyBuilder.textContent = '';
        if (typeof tplCrudForm.reset === 'function') tplCrudForm.reset();
    }
    if (tplResetBtn) tplResetBtn.addEventListener('click', resetTemplateCrudForm);

    function populateTemplateCrudForm(tpl, isClone) {
        if (!tplCrudForm || !tpl) return;
        if (typeof tplCrudForm.reset === 'function') tplCrudForm.reset();
        if (tplEditIdEl) tplEditIdEl.value = isClone ? '0' : String(tpl.id);
        if (tplHeadingEl) {
            tplHeadingEl.textContent = isClone
                ? ('Clone Template: ' + tpl.name)
                : ('Edit Template #' + tpl.id + ' — ' + tpl.name);
        }
        if (tplSubmitBtn) tplSubmitBtn.textContent = isClone ? 'Create cloned template' : 'Save template changes';
        if (tplResetBtn) tplResetBtn.hidden = false;
        const setF = (sel, val) => { const el = tplCrudForm.querySelector(sel); if (el) el.value = String(val ?? ''); };
        const setC = (sel, val) => { const el = tplCrudForm.querySelector(sel); if (el) el.checked = !!val; };
        setF('input[name="name"]', isClone ? (tpl.name + ' (copy)') : tpl.name);
        setF('input[name="playbook"]', tpl.playbook);
        setF('input[name="description"]', tpl.description);
        setF('select[name="repository_id"]', tpl.repository_id || 0);
        setF('select[name="inventory_id"]', tpl.inventory_id || 0);
        setF('select[name="environment_id"]', tpl.environment_id || 0);
        setF('select[name="view_id"]', tpl.view_id || 0);
        setF('select[name="type"]', tpl.type || '');
        setC('input[name="allow_override_branch_in_task"]', tpl.allowBranch ?? tpl.allowOverrideBranch);
        setC('input[name="allow_override_limit"]', tpl.allowOverrideLimit !== false);
        setC('input[name="allow_override_tags"]', tpl.allowOverrideTags !== false);
        setC('input[name="allow_override_skip_tags"]', tpl.allowOverrideSkipTags !== false);
        tplCrudForm.dataset.origFlags = JSON.stringify({
            allow_override_limit: tpl.allowOverrideLimit,
            allow_override_tags: tpl.allowOverrideTags,
            allow_override_skip_tags: tpl.allowOverrideSkipTags
        });
        if (surveyBuilder) {
            surveyBuilder.textContent = '';
            (tpl.surveyVars || []).forEach(sv => appendSurveyBuilderRow(sv));
        }
        if (typeof tplCrudForm.scrollIntoView === 'function') {
            tplCrudForm.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
    }

    root.querySelectorAll('[data-sem-edit-tpl]').forEach(btn => {
        btn.addEventListener('click', () => {
            const id = Number(btn.dataset.semEditTpl || 0);
            populateTemplateCrudForm(templatesData.find(t => Number(t.id) === id), false);
        });
    });
    root.querySelectorAll('[data-sem-clone-tpl]').forEach(btn => {
        btn.addEventListener('click', () => {
            const id = Number(btn.dataset.semCloneTpl || 0);
            populateTemplateCrudForm(templatesData.find(t => Number(t.id) === id), true);
        });
    });

    if (tplCrudForm && manageUrls.templates) {
        tplCrudForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (tplCrudOk) { tplCrudOk.hidden = true; tplCrudOk.textContent = ''; }
            if (tplCrudErr) { tplCrudErr.hidden = true; tplCrudErr.textContent = ''; }
            const editId = Number(tplEditIdEl ? tplEditIdEl.value : 0);
            const getV = sel => { const el = tplCrudForm.querySelector(sel); return el ? el.value : ''; };
            const getC = sel => { const el = tplCrudForm.querySelector(sel); return !!(el && el.checked); };
            const surveyVars = [];
            if (surveyBuilder) {
                surveyBuilder.querySelectorAll('[data-sem-sv-row]').forEach(row => {
                    const f = k => row.querySelector('[data-sv-field="' + k + '"]');
                    const n = f('name') ? f('name').value.trim() : '';
                    if (!n) return;
                    const extra = (() => { try { return JSON.parse(row.dataset.svExtra || '{}'); } catch (_) { return {}; } })();
                    const item = {
                        name: n,
                        title: f('title') ? f('title').value.trim() : n,
                        type: f('type') ? f('type').value : 'string',
                        required: !!(f('required') && f('required').checked)
                    };
                    if (extra.description) item.description = extra.description;
                    if (Array.isArray(extra.values)) item.values = extra.values;
                    surveyVars.push(item);
                });
            }
            const payload = {
                project_id: projectId,
                name: getV('input[name="name"]'),
                playbook: getV('input[name="playbook"]'),
                description: getV('input[name="description"]'),
                repository_id: Number(getV('select[name="repository_id"]') || 0),
                inventory_id: Number(getV('select[name="inventory_id"]') || 0),
                environment_id: Number(getV('select[name="environment_id"]') || 0),
                view_id: Number(getV('select[name="view_id"]') || 0),
                type: getV('select[name="type"]'),
                allow_override_limit: getC('input[name="allow_override_limit"]'),
                allow_override_branch_in_task: getC('input[name="allow_override_branch_in_task"]'),
                allow_override_tags: getC('input[name="allow_override_tags"]'),
                allow_override_skip_tags: getC('input[name="allow_override_skip_tags"]'),
                survey_vars: surveyVars
            };
            const url = editId > 0 ? (manageUrls.templates + '/' + editId) : manageUrls.templates;
            const method = editId > 0 ? 'PUT' : 'POST';
            if (tplSubmitBtn) tplSubmitBtn.disabled = true;
            try {
                const res = await fetch(withProject(url), {
                    method,
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify(payload)
                });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    if (tplCrudErr) { tplCrudErr.textContent = data.error || 'Failed to save template.'; tplCrudErr.hidden = false; }
                    return;
                }
                if (tplCrudOk) {
                    tplCrudOk.textContent = editId > 0 ? 'Template updated in Semaphore!' : 'Template created in Semaphore!';
                    tplCrudOk.hidden = false;
                }
                reloadSoon();
            } catch (err) {
                if (tplCrudErr) { tplCrudErr.textContent = 'Request error: ' + String(err); tplCrudErr.hidden = false; }
            } finally {
                if (tplSubmitBtn) tplSubmitBtn.disabled = false;
            }
        });
    }
})();
</script>
