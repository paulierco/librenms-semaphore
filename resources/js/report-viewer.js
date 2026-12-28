/**
 * Task report artifact viewer helpers (DOM-only, zero innerHTML).
 */
(function (global) {
    'use strict';

    function formatReportBytes(size) {
        const n = Number(size || 0);
        if (!Number.isFinite(n) || n <= 0) return '0 B';
        if (n < 1024) return Math.round(n) + ' B';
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

    function buildReportFileUrl(urlTemplate, taskId, fileName, download, projectId) {
        let url = String(urlTemplate || '').replace('999999', String(taskId));
        url += '?file=' + encodeURIComponent(String(fileName || ''));
        if (download) url += '&download=1';
        if (projectId) url += '&project=' + encodeURIComponent(String(projectId));
        return url;
    }

    function renderTaskReportsPanel(panel, taskId, data, urlTemplate, projectId, doc) {
        if (!panel) return;
        const d = doc || (typeof document !== 'undefined' ? document : null);
        if (!d) return;

        panel.textContent = '';
        panel.hidden = false;

        const box = d.createElement('div');
        box.className = 'sem-members-box';

        const head = d.createElement('div');
        head.style.display = 'flex';
        head.style.alignItems = 'center';
        head.style.justifyContent = 'space-between';
        head.style.gap = '8px';

        const title = d.createElement('strong');
        const files = Array.isArray(data && data.files) ? data.files : [];
        title.textContent = 'Task #' + taskId + ' reports (' + files.length + ')';
        head.appendChild(title);

        const close = d.createElement('button');
        close.type = 'button';
        close.className = 'btn btn-default btn-xs';
        close.textContent = 'Close';
        close.addEventListener('click', () => { panel.hidden = true; panel.textContent = ''; });
        head.appendChild(close);
        box.appendChild(head);

        if (!files.length) {
            const empty = d.createElement('div');
            empty.className = 'text-muted';
            empty.style.marginTop = '6px';
            empty.textContent = 'No report files found for the devices in this task yet.';
            box.appendChild(empty);
            panel.appendChild(box);
            return;
        }

        const wrap = d.createElement('div');
        wrap.style.overflowX = 'auto';
        const table = d.createElement('table');
        table.className = 'sem-table';
        const thead = d.createElement('thead');
        const htr = d.createElement('tr');
        ['Host', 'Type', 'File', 'Size', 'Modified', 'Actions'].forEach(label => {
            const th = d.createElement('th');
            th.textContent = label;
            htr.appendChild(th);
        });
        thead.appendChild(htr);
        table.appendChild(thead);

        const tbody = d.createElement('tbody');
        files.forEach(f => {
            const tr = d.createElement('tr');
            const tdHost = d.createElement('td');
            tdHost.textContent = f.host || '—';
            const tdKind = d.createElement('td');
            tdKind.textContent = reportKindLabel(f.kind);
            const tdFile = d.createElement('td');
            const code = d.createElement('code');
            code.style.fontSize = '11px';
            code.textContent = f.name || '';
            tdFile.appendChild(code);
            const tdSize = d.createElement('td');
            tdSize.textContent = formatReportBytes(f.size);
            const tdTime = d.createElement('td');
            tdTime.textContent = f.mtime ? new Date(Number(f.mtime) * 1000).toLocaleString() : '—';
            const tdAct = d.createElement('td');
            const actionsWrap = d.createElement('div');
            actionsWrap.style.display = 'flex';
            actionsWrap.style.gap = '4px';

            const view = d.createElement('a');
            view.className = 'btn btn-default btn-xs';
            view.target = '_blank';
            view.rel = 'noopener noreferrer';
            view.href = buildReportFileUrl(urlTemplate, taskId, f.name || '', false, projectId);
            view.textContent = 'View';

            const dl = d.createElement('a');
            dl.className = 'btn btn-default btn-xs';
            dl.href = buildReportFileUrl(urlTemplate, taskId, f.name || '', true, projectId);
            dl.textContent = 'Download';

            actionsWrap.appendChild(view);
            actionsWrap.appendChild(dl);
            tdAct.appendChild(actionsWrap);

            tr.appendChild(tdHost);
            tr.appendChild(tdKind);
            tr.appendChild(tdFile);
            tr.appendChild(tdSize);
            tr.appendChild(tdTime);
            tr.appendChild(tdAct);
            tbody.appendChild(tr);
        });
        table.appendChild(tbody);
        wrap.appendChild(table);
        box.appendChild(wrap);
        panel.appendChild(box);
    }

    const api = {
        formatReportBytes,
        reportKindLabel,
        buildReportFileUrl,
        renderTaskReportsPanel,
    };

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }
    global.SemaphoreModules = global.SemaphoreModules || {};
    global.SemaphoreModules.reportViewer = api;
})(typeof window !== 'undefined' ? window : globalThis);
