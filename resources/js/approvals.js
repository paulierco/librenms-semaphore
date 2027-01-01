(function (root, factory) {
    const api = factory();
    if (typeof module === 'object' && module.exports) {
        module.exports = api;
    }
    if (root && typeof root === 'object') {
        root.SemaphoreModules = root.SemaphoreModules || {};
        root.SemaphoreModules.approvals = api;
    }
})(typeof window !== 'undefined' ? window : globalThis, function () {
    'use strict';

    /**
     * Build the exact execution payload for "Run approved change" from an approval record.
     * Never allows editing parameters here; any change requires a new approval request.
     */
    function buildApprovedRunPayload(approval, confirmText) {
        const ap = approval || {};
        const payload = (ap.payload && typeof ap.payload === 'object') ? ap.payload : {};
        const prepared = (payload.prepared_params && typeof payload.prepared_params === 'object') ? payload.prepared_params : {};
        const deviceIds = Array.isArray(payload.device_ids)
            ? payload.device_ids.map(function (id) { return Number(id); }).filter(function (id) { return id > 0; })
            : [];

        const out = {
            project_id: Number(ap.project_id || 0),
            template_id: Number(ap.template_id || 0),
            device_ids: deviceIds,
            selected_device_ids: deviceIds,
            dry_run: Boolean(prepared.dry_run),
            diff: Boolean(prepared.diff),
            tags: prepared.tags || '',
            skip_tags: prepared.skip_tags || '',
            git_branch: prepared.git_branch || '',
            survey: (prepared.survey && typeof prepared.survey === 'object') ? prepared.survey : {},
            maintenance_minutes: Number(prepared.maintenance_minutes || 0),
            change_ticket: ap.change_ticket || '',
            approval_id: Number(ap.id || 0),
        };
        if (confirmText !== undefined && confirmText !== null && String(confirmText).trim() !== '') {
            out.confirm_text = String(confirmText).trim();
        }
        return out;
    }

    function wireApprovalsPane(rootEl, opts) {
        if (!rootEl) return;
        const cfg = opts || {};
        const base = cfg.base || rootEl.dataset.semApprovalsBase || '';
        const csrf = cfg.csrf || rootEl.dataset.semApprovalsCsrf || '';
        const adhocRunUrl = cfg.adhocRunUrl || rootEl.dataset.semAdhocRunUrl || '';
        const deviceRunTpl = cfg.deviceRunTpl || rootEl.dataset.semDeviceRunTpl || '';
        const err = rootEl.querySelector('[data-sem-appr-err]');
        const notice = rootEl.querySelector('[data-sem-appr-notice]');
        const fetchFn = cfg.fetchFn || (typeof fetch === 'function' ? fetch.bind(globalThis) : null);
        const confirmFn = cfg.confirmFn || (typeof confirm === 'function' ? confirm : function () { return true; });
        const reloadFn = cfg.reloadFn || function () { if (typeof window !== 'undefined' && window.location) window.location.reload(); };

        function showErr(msg) {
            if (err) {
                err.textContent = String(msg || 'Approval action failed.');
                err.hidden = false;
            }
            if (notice) notice.hidden = true;
        }

        function showNotice(msg) {
            if (notice) {
                notice.textContent = String(msg || '');
                notice.hidden = false;
            }
            if (err) err.hidden = true;
        }

        rootEl.addEventListener('click', async function (ev) {
            const target = ev.target && ev.target.closest ? ev.target.closest('[data-sem-appr-act]') : null;
            if (!target || !rootEl.contains(target) || target.disabled) return;
            const act = target.dataset.semApprAct || '';
            const id = target.dataset.semApprId || '';
            if (!act || !id || !fetchFn) return;

            if (act === 'approve' || act === 'reject') {
                if (!base) return;
                const verb = act === 'approve' ? 'Approve' : 'Reject';
                if (!confirmFn(verb + ' change request #' + id + '?')) return;
                if (err) { err.hidden = true; err.textContent = ''; }
                target.disabled = true;
                try {
                    const res = await fetchFn(base + '/' + encodeURIComponent(id) + '/' + act, {
                        method: 'POST',
                        headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                        body: JSON.stringify({}),
                    });
                    const data = await res.json();
                    if (!res.ok || !data.ok) {
                        showErr((data && data.error) || 'Approval action failed.');
                        target.disabled = false;
                        return;
                    }
                    reloadFn();
                } catch (e) {
                    showErr((e && e.message) || 'Network error.');
                    target.disabled = false;
                }
                return;
            }

            if (act === 'run') {
                let approvalObj = null;
                try {
                    approvalObj = JSON.parse(target.dataset.semApprPayload || 'null');
                } catch (e) {
                    showErr('Stored approval parameters could not be parsed.');
                    return;
                }
                const confirmInput = rootEl.querySelector('[data-sem-appr-confirm="' + id + '"]');
                const confirmVal = confirmInput ? String(confirmInput.value || '').trim() : '';
                if (approvalObj && approvalObj.requires_confirm) {
                    const expected = String(approvalObj.confirm_expected || '');
                    if (!confirmVal || (expected && confirmVal !== expected)) {
                        showErr('Type "' + (expected || 'CONFIRM') + '" to confirm execution of this approved change.');
                        if (confirmInput && typeof confirmInput.focus === 'function') confirmInput.focus();
                        return;
                    }
                }
                const runPayload = buildApprovedRunPayload(approvalObj, confirmVal);
                if (!runPayload.approval_id || !runPayload.template_id || runPayload.device_ids.length === 0) {
                    showErr('Approval record is missing required execution parameters.');
                    return;
                }
                const runUrl = (runPayload.device_ids.length === 1 && deviceRunTpl)
                    ? deviceRunTpl.replace('999999', String(runPayload.device_ids[0]))
                    : adhocRunUrl;
                if (!runUrl) {
                    showErr('Run endpoint is unavailable on this page.');
                    return;
                }
                if (!confirmFn('Run approved change #' + id + ' now using its approved parameters?')) return;
                target.disabled = true;
                try {
                    const res = await fetchFn(runUrl, {
                        method: 'POST',
                        headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                        body: JSON.stringify(runPayload),
                    });
                    const data = await res.json();
                    if (!res.ok || !data.ok) {
                        showErr((data && data.error) || 'Failed to execute approved change.');
                        target.disabled = false;
                        return;
                    }
                    const taskId = data.task && data.task.id ? data.task.id : '';
                    showNotice('Approved change #' + id + ' started' + (taskId ? ' (task #' + taskId + ')' : '') + '.');
                    if (typeof cfg.onStarted === 'function') {
                        cfg.onStarted(data);
                    } else {
                        setTimeout(reloadFn, 800);
                    }
                } catch (e) {
                    showErr((e && e.message) || 'Network error while running approved change.');
                    target.disabled = false;
                }
            }
        });
    }

    return {
        buildApprovedRunPayload: buildApprovedRunPayload,
        wireApprovalsPane: wireApprovalsPane,
    };
});
