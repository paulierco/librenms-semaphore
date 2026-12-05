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
    const groupRunUrlTpl = root.dataset.semGroupRunUrlTemplate || '';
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
    const formError = root.querySelector('[data-sem-form-error]');
    const submitBtn = root.querySelector('[data-sem-submit]');
    const groupPreview = root.querySelector('[data-sem-group-preview]');

    const logPanel = root.querySelector('[data-sem-log-panel]');
    const logTitle = root.querySelector('[data-sem-log-title]');
    const logStatus = root.querySelector('[data-sem-log-status]');
    const logMeta = root.querySelector('[data-sem-log-meta]');
    const consoleEl = root.querySelector('[data-sem-console]');
    const logSearch = root.querySelector('[data-sem-log-search]');
    const logMatches = root.querySelector('[data-sem-log-matches]');
    const autoScrollBox = root.querySelector('[data-sem-autoscroll]');
    const stopBtn = root.querySelector('[data-sem-stop]');
    const copyBtn = root.querySelector('[data-sem-copy-log]');
    const downloadLink = root.querySelector('[data-sem-download-log]');
    const extLink = root.querySelector('[data-sem-external]');
    const closeBtn = root.querySelector('[data-sem-close-log]');

    let activeTaskId = null;
    let pollTimer = null;
    let lastLines = [];
    let lastTerminal = false;
    let runStartedAt = null;

    let groupsData = [];
    const groupsPayload = root.querySelector('[data-sem-groups-payload]');
    if (groupsPayload) {
        try { groupsData = JSON.parse(groupsPayload.textContent || '[]'); } catch (e) { groupsData = []; }
    }
    let templatesData = [];
    const templatesPayload = root.querySelector('[data-sem-templates-payload]');
    if (templatesPayload) {
        try { templatesData = JSON.parse(templatesPayload.textContent || '[]'); } catch (e) { templatesData = []; }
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

            const label = document.createElement('label');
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
                input.style.width = '185px';
            }
            input.setAttribute('data-sem-survey-field', sv.name);
            input.required = !!sv.required;
            wrap.appendChild(input);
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
            tplMeta.textContent = parts.join(' · ');
        }
        if (tplSelect) {
            renderSurveyFields(Number(tplSelect.value || 0));
            syncTemplateCardHighlight();
        }
        const needsConfirm = !!(opt && opt.dataset.requiresConfirm === '1' && !(dryRunBox && dryRunBox.checked));
        if (confirmBox) confirmBox.hidden = !needsConfirm;
        if (confirmInput) confirmInput.required = needsConfirm;

        if (mode === 'group' && groupSelect) {
            const grpOpt = selectedOption(groupSelect);
            const grpName = grpOpt ? (grpOpt.dataset.groupName || '') : '';
            if (confirmTarget) confirmTarget.textContent = grpName;
            if (confirmInput) confirmInput.placeholder = grpName;
            renderGroupPreview(Number(groupSelect.value || 0));
        }
    }

    function renderGroupPreview(groupId) {
        if (!groupPreview) return;
        const grp = groupsData.find(g => Number(g.id) === groupId);
        groupPreview.textContent = '';
        if (!grp) return;
        const header = document.createElement('div');
        header.style.marginBottom = '6px';
        header.textContent = 'Target hosts in "' + grp.name + '" (' + grp.members.length + ' devices · Ansible group: ' + grp.ansibleGroup + '):';
        groupPreview.appendChild(header);
        if (!grp.members.length) {
            const empty = document.createElement('span');
            empty.className = 'text-muted';
            empty.textContent = 'No authorized devices with valid hostnames in this group.';
            groupPreview.appendChild(empty);
            return;
        }
        grp.members.forEach(m => {
            const a = document.createElement('a');
            a.className = 'sem-member-chip';
            a.href = '/device/' + m.device_id + '/semaphore' + (projectId ? '?project=' + projectId : '');
            a.textContent = m.hostname + ' (' + m.os + ')';
            groupPreview.appendChild(a);
        });
    }

    if (tplSelect) tplSelect.addEventListener('change', syncFormState);
    if (groupSelect) groupSelect.addEventListener('change', syncFormState);
    if (dryRunBox) dryRunBox.addEventListener('change', syncFormState);
    syncFormState();

    // Template card search + OS-match filter + Select / Quick Dry Run / Re-run buttons.
    const tplSearch = root.querySelector('[data-sem-tpl-search]');
    const osOnlyBox = root.querySelector('[data-sem-os-only]');
    function filterTemplateCards() {
        const q = tplSearch ? tplSearch.value.trim().toLowerCase() : '';
        const osOnly = !!(osOnlyBox && osOnlyBox.checked);
        root.querySelectorAll('[data-sem-tpl-card]').forEach(card => {
            const matchText = q === '' || (card.dataset.semTplText || '').indexOf(q) !== -1;
            const matchOs = !osOnly || card.dataset.semTplOs === '1';
            card.hidden = !(matchText && matchOs);
        });
    }
    if (tplSearch) tplSearch.addEventListener('input', filterTemplateCards);
    if (osOnlyBox) osOnlyBox.addEventListener('change', filterTemplateCards);

    function selectTemplate(tplId, scrollToForm) {
        if (!tplSelect) return;
        tplSelect.value = String(tplId);
        syncFormState();
        if (scrollToForm && form && typeof form.scrollIntoView === 'function') {
            form.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
    }
    root.querySelectorAll('[data-sem-select-tpl]').forEach(btn => {
        btn.addEventListener('click', () => selectTemplate(btn.dataset.semSelectTpl, true));
    });
    root.querySelectorAll('[data-sem-rerun-tpl]').forEach(btn => {
        btn.addEventListener('click', () => selectTemplate(btn.dataset.semRerunTpl, true));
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
            if (historyFiltersBar) historyFiltersBar.hidden = key === 'schedules';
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

    // Schedule pause/resume toggles.
    root.querySelectorAll('[data-sem-toggle-sched]').forEach(btn => {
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
    });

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
            clearInterval(pollTimer);
            pollTimer = null;
        }
    }

    async function fetchTaskLog(taskId) {
        const url = withProject(taskUrlTpl.replace('999999', String(taskId)));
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
            lastLines = Array.isArray(data.lines) ? data.lines : [];
            if (logStatus) {
                logStatus.className = statusClass(task.status);
                logStatus.textContent = task.status || 'unknown';
            }
            if (logMeta) {
                const bits = [];
                if (task.limit) bits.push('limit: ' + task.limit);
                if (task.dry_run) bits.push('dry-run');
                if (task.diff) bits.push('diff');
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
            renderConsole();
            if (lastTerminal) {
                stopPolling();
            }
        } catch (err) {
            if (consoleEl) consoleEl.textContent = 'Error polling task log: ' + String(err);
            stopPolling();
        }
    }

    function openLog(taskId, label) {
        stopPolling();
        activeTaskId = Number(taskId);
        lastLines = [];
        lastTerminal = false;
        runStartedAt = Date.now();
        if (logPanel) logPanel.hidden = false;
        if (logTitle) logTitle.textContent = label || ('Task #' + activeTaskId);
        if (logStatus) { logStatus.className = 'sem-badge sem-badge-run'; logStatus.textContent = 'loading'; }
        if (consoleEl) consoleEl.textContent = 'Loading console output…';
        fetchTaskLog(activeTaskId);
        pollTimer = setInterval(() => {
            if (activeTaskId !== null) fetchTaskLog(activeTaskId);
        }, 2500);
    }

    root.querySelectorAll('[data-sem-view-task]').forEach(btn => {
        btn.addEventListener('click', () => {
            openLog(btn.dataset.semViewTask, btn.dataset.semTaskLabel);
        });
    });

    if (closeBtn) {
        closeBtn.addEventListener('click', () => {
            stopPolling();
            activeTaskId = null;
            if (logPanel) logPanel.hidden = true;
        });
    }

    if (copyBtn) {
        copyBtn.addEventListener('click', async () => {
            try {
                const plain = lastLines.map(l => String(l.output || '')).join('\n');
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    await navigator.clipboard.writeText(plain);
                    copyBtn.textContent = 'Copied';
                    setTimeout(() => { copyBtn.textContent = 'Copy log'; }, 1500);
                }
            } catch (e) {}
        });
    }

    if (stopBtn) {
        stopBtn.addEventListener('click', async () => {
            if (activeTaskId === null) return;
            stopBtn.disabled = true;
            try {
                const url = withProject(stopUrlTpl.replace('999999', String(activeTaskId)));
                await fetch(url, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({ project_id: projectId })
                });
                fetchTaskLog(activeTaskId);
            } finally {
                stopBtn.disabled = false;
            }
        });
    }

    async function triggerRun(payload) {
        if (formError) { formError.hidden = true; formError.textContent = ''; }
        let runUrl = root.dataset.semRunUrl || '';
        if (mode === 'group' && groupSelect) {
            runUrl = groupRunUrlTpl.replace('999999', String(groupSelect.value));
        }
        if (!runUrl) return;

        if (submitBtn) submitBtn.disabled = true;
        try {
            const res = await fetch(runUrl, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                if (formError) { formError.textContent = data.error || 'Failed to start Semaphore task.'; formError.hidden = false; }
                return;
            }
            if (confirmInput) confirmInput.value = '';
            const t = data.task || {};
            const tpl = templatesData.find(x => Number(x.id) === Number(payload.template_id));
            const tplName = tpl ? tpl.name : ('Template #' + payload.template_id);
            openLog(t.id, '#' + t.id + ' · ' + tplName);
        } catch (err) {
            if (formError) { formError.textContent = 'Request error: ' + String(err); formError.hidden = false; }
        } finally {
            if (submitBtn) submitBtn.disabled = false;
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
            await triggerRun({
                project_id: projectId,
                template_id: Number(tplSelect ? tplSelect.value : 0),
                dry_run: !!(dryRunBox && dryRunBox.checked),
                diff: getChecked('input[name="diff"]'),
                debug: getChecked('input[name="debug"]'),
                note: getVal('input[name="note"]'),
                tags: getVal('input[name="tags"]'),
                skip_tags: getVal('input[name="skip_tags"]'),
                git_branch: getVal('input[name="git_branch"]'),
                confirm_text: confirmInput ? confirmInput.value : '',
                survey
            });
        });
    }
})();
</script>
