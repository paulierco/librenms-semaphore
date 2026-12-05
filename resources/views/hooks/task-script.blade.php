<script>
(function () {
    'use strict';
    const root = document.querySelector('[data-sem-root]');
    if (!root) return;

    const csrf = root.dataset.semCsrf || '';
    const mode = root.dataset.semMode || 'device';
    const taskUrlTpl = root.dataset.semTaskUrlTemplate || '';
    const stopUrlTpl = root.dataset.semStopUrlTemplate || '';
    const groupRunUrlTpl = root.dataset.semGroupRunUrlTemplate || '';
    const canRun = root.dataset.semCanRun === '1';

    const form = root.querySelector('[data-sem-run-form]');
    const tplSelect = root.querySelector('[data-sem-template]');
    const groupSelect = root.querySelector('[data-sem-group]');
    const dryRunBox = root.querySelector('[data-sem-dry-run]');
    const tplMeta = root.querySelector('[data-sem-tpl-meta]');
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
    const stopBtn = root.querySelector('[data-sem-stop]');
    const copyBtn = root.querySelector('[data-sem-copy-log]');
    const extLink = root.querySelector('[data-sem-external]');
    const closeBtn = root.querySelector('[data-sem-close-log]');

    let activeTaskId = null;
    let pollTimer = null;

    let groupsData = [];
    const groupsPayload = root.querySelector('[data-sem-groups-payload]');
    if (groupsPayload) {
        try { groupsData = JSON.parse(groupsPayload.textContent || '[]'); } catch (e) { groupsData = []; }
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

    function syncFormState() {
        const opt = selectedOption(tplSelect);
        if (opt && tplMeta) {
            const parts = [];
            if (opt.dataset.playbook) parts.push('Playbook: ' + opt.dataset.playbook);
            if (opt.dataset.desc) parts.push(opt.dataset.desc);
            tplMeta.textContent = parts.join(' · ');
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
            a.href = '/device/' + m.device_id + '/semaphore';
            a.textContent = m.hostname + ' (' + m.os + ')';
            groupPreview.appendChild(a);
        });
    }

    if (tplSelect) tplSelect.addEventListener('change', syncFormState);
    if (groupSelect) groupSelect.addEventListener('change', syncFormState);
    if (dryRunBox) dryRunBox.addEventListener('change', syncFormState);
    syncFormState();

    // History tabs on device page.
    const historyTabs = Array.from(root.querySelectorAll('[data-sem-history-tab]'));
    const historyPanes = Array.from(root.querySelectorAll('[data-sem-history-pane]'));
    historyTabs.forEach(btn => {
        btn.addEventListener('click', () => {
            const key = btn.dataset.semHistoryTab;
            historyTabs.forEach(b => b.setAttribute('aria-selected', String(b === btn)));
            historyPanes.forEach(p => { p.hidden = p.dataset.semHistoryPane !== key; });
        });
    });

    function stopPolling() {
        if (pollTimer !== null) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
    }

    async function fetchTaskLog(taskId) {
        const url = taskUrlTpl.replace('999999', String(taskId));
        try {
            const res = await fetch(url, { headers: { 'Accept': 'application/json' } });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                if (consoleEl) consoleEl.textContent = data.error || ('Failed to load task #' + taskId);
                stopPolling();
                return;
            }
            const task = data.task || {};
            if (logStatus) {
                logStatus.className = statusClass(task.status);
                logStatus.textContent = task.status || 'unknown';
            }
            if (logMeta) {
                const bits = [];
                if (task.limit) bits.push('limit: ' + task.limit);
                if (task.dry_run) bits.push('dry-run');
                if (task.durationSeconds !== null && task.durationSeconds !== undefined) bits.push(task.durationSeconds + 's');
                logMeta.textContent = bits.join(' · ');
            }
            if (extLink) {
                if (task.url) { extLink.href = task.url; extLink.hidden = false; }
                else { extLink.hidden = true; }
            }
            if (stopBtn) {
                stopBtn.hidden = !(canRun && !data.terminal);
            }
            if (consoleEl) {
                const lines = Array.isArray(data.lines) ? data.lines.map(l => l.output) : [];
                consoleEl.textContent = lines.length ? lines.join('\n') : (data.terminal ? '(No console output recorded.)' : 'Waiting for Ansible output…');
                consoleEl.scrollTop = consoleEl.scrollHeight;
            }
            if (data.terminal) {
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

    if (copyBtn && consoleEl) {
        copyBtn.addEventListener('click', async () => {
            try {
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    await navigator.clipboard.writeText(consoleEl.textContent || '');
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
                const url = stopUrlTpl.replace('999999', String(activeTaskId));
                await fetch(url, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: '{}'
                });
                fetchTaskLog(activeTaskId);
            } finally {
                stopBtn.disabled = false;
            }
        });
    }

    if (form) {
        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (formError) { formError.hidden = true; formError.textContent = ''; }
            const opt = selectedOption(tplSelect);
            const payload = {
                template_id: Number(tplSelect ? tplSelect.value : 0),
                dry_run: !!(dryRunBox && dryRunBox.checked),
                debug: !!(form.querySelector('input[name="debug"]') && form.querySelector('input[name="debug"]').checked),
                note: (form.querySelector('input[name="note"]') || {}).value || '',
                confirm_text: confirmInput ? confirmInput.value : ''
            };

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
                const tplName = opt ? opt.textContent.trim() : ('Template #' + payload.template_id);
                openLog(t.id, '#' + t.id + ' · ' + tplName);
            } catch (err) {
                if (formError) { formError.textContent = 'Request error: ' + String(err); formError.hidden = false; }
            } finally {
                if (submitBtn) submitBtn.disabled = false;
            }
        });
    }
})();
</script>
