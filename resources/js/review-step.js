(function (root, factory) {
    const api = factory();
    if (typeof module === 'object' && module.exports) {
        module.exports = api;
    }
    if (root && typeof root === 'object') {
        root.SemaphoreModules = root.SemaphoreModules || {};
        root.SemaphoreModules.reviewStep = api;
    }
})(typeof window !== 'undefined' ? window : globalThis, function () {
    'use strict';

    function makeEl(doc, tag, className, text) {
        const el = doc.createElement(tag);
        if (className) el.className = className;
        if (text !== undefined && text !== null) el.textContent = String(text);
        return el;
    }

    /**
     * Build a plain-language summary sentence describing exactly what will run.
     * Uses survey variable labels when provided; falls back to key=value.
     */
    function buildSummarySentence(state) {
        const s = state || {};
        const tplName = String(s.template_name || 'Template').trim();
        const isDry = Boolean(s.dry_run);
        const devices = Array.isArray(s.target_devices) ? s.target_devices : [];
        const devCount = devices.length;
        const devLabel = devCount === 1
            ? '1 switch (' + String(devices[0].hostname || devices[0].target || '') + ')'
            : (devCount > 1 ? devCount + ' switches' : 'selected devices');

        const survey = (s.survey && typeof s.survey === 'object') ? s.survey : {};
        const labels = (s.survey_labels && typeof s.survey_labels === 'object') ? s.survey_labels : {};
        const surveyParts = [];
        Object.keys(survey).sort().forEach(function (k) {
            const val = survey[k];
            if (val === undefined || val === null || String(val).trim() === '') return;
            const lbl = String(labels[k] || '').trim();
            if (lbl && lbl !== k) {
                surveyParts.push(lbl + ': ' + String(val));
            } else {
                surveyParts.push(k + '=' + String(val));
            }
        });

        const clauses = [];
        const verb = isDry ? 'Dry-run (--check) ' : 'Run ';
        clauses.push(verb + tplName + (surveyParts.length ? ' (' + surveyParts.join(', ') + ')' : '') + ' on ' + devLabel);

        const maint = Number(s.maintenance_minutes || 0);
        if (maint > 0) {
            clauses.push('with a ' + maint + '-minute maintenance window');
        }
        if (s.git_branch) {
            clauses.push('from branch ' + String(s.git_branch));
        }
        if (s.tags) {
            clauses.push('tags: ' + String(s.tags));
        }
        if (s.skip_tags) {
            clauses.push('skip-tags: ' + String(s.skip_tags));
        }
        if (s.diff) {
            clauses.push('with --diff');
        }

        return clauses.join(', ') + '.';
    }

    /**
     * Format a read-only summary list of parameters ("What will run").
     */
    function buildSummaryDetails(state) {
        const s = state || {};
        const items = [];
        items.push({ label: 'Template', value: String(s.template_name || ('#' + (s.template_id || ''))) });
        const devs = Array.isArray(s.target_devices) ? s.target_devices : [];
        if (devs.length > 0) {
            const names = devs.slice(0, 8).map(function (d) { return String(d.hostname || d.target || ''); }).filter(Boolean);
            const extra = devs.length > 8 ? ' (+' + (devs.length - 8) + ' more)' : '';
            items.push({ label: 'Targets', value: devs.length + ' device(s): ' + names.join(', ') + extra });
        }
        const survey = (s.survey && typeof s.survey === 'object') ? s.survey : {};
        const labels = (s.survey_labels && typeof s.survey_labels === 'object') ? s.survey_labels : {};
        const surveyStrs = [];
        Object.keys(survey).sort().forEach(function (k) {
            const v = survey[k];
            if (v === undefined || v === null || String(v).trim() === '') return;
            const lbl = String(labels[k] || '').trim();
            surveyStrs.push((lbl || k) + '=' + String(v));
        });
        if (surveyStrs.length > 0) {
            items.push({ label: 'Parameters', value: surveyStrs.join('; ') });
        }
        const opts = [];
        if (s.dry_run) opts.push('dry-run');
        if (s.diff) opts.push('diff');
        if (s.git_branch) opts.push('branch=' + String(s.git_branch));
        if (s.tags) opts.push('tags=' + String(s.tags));
        if (s.skip_tags) opts.push('skip-tags=' + String(s.skip_tags));
        if (Number(s.maintenance_minutes || 0) > 0) opts.push('maintenance=' + Number(s.maintenance_minutes) + 'm');
        if (opts.length > 0) {
            items.push({ label: 'Options', value: opts.join(', ') });
        }
        return items;
    }

    function clearEl(el) {
        while (el.firstChild) {
            el.removeChild(el.firstChild);
        }
    }

    /**
     * Render the Review step panel inside `container` using pure DOM APIs (zero innerHTML).
     *
     * callbacks:
     *   - onBack()
     *   - onRun(extraPayload: { confirm_text?, change_ticket? })
     *   - onDryRun()
     *   - onRequestApproval(req: { reason, change_ticket })
     */
    function renderReviewPanel(container, state, callbacks, docOpt) {
        if (!container) return null;
        const doc = docOpt || (typeof document !== 'undefined' ? document : null);
        if (!doc) return null;
        const s = state || {};
        const cb = callbacks || {};

        clearEl(container);
        container.hidden = false;
        container.className = 'sem-review-panel';
        container.setAttribute('role', 'region');
        container.setAttribute('aria-label', 'Review automation run');

        // 1. Stepper: Template -> Targets -> Options -> Review
        const stepper = makeEl(doc, 'div', 'sem-stepper');
        stepper.setAttribute('role', 'list');
        ['Template', 'Targets', 'Options', 'Review'].forEach(function (label, idx) {
            const step = makeEl(doc, 'span', 'sem-step' + (idx === 3 ? ' is-active' : ' is-done'), label);
            step.setAttribute('role', 'listitem');
            if (idx === 3) step.setAttribute('aria-current', 'step');
            stepper.appendChild(step);
        });
        container.appendChild(stepper);

        // 2. Plain-language summary
        const summaryBox = makeEl(doc, 'div', 'sem-review-summary');
        const summaryTitle = makeEl(doc, 'div', 'sem-review-summary-title', 'Summary');
        const summaryText = makeEl(doc, 'p', 'sem-review-summary-text', buildSummarySentence(s));
        summaryBox.appendChild(summaryTitle);
        summaryBox.appendChild(summaryText);
        container.appendChild(summaryBox);

        // 3. Two-column checklist grid
        const checklist = makeEl(doc, 'div', 'sem-review-checklist');
        checklist.setAttribute('role', 'list');
        const checks = Array.isArray(s.checks) ? s.checks : [];
        let hasBlocker = false;
        checks.forEach(function (c) {
            const st = String(c.status || 'ok');
            if (st === 'block') hasBlocker = true;
            const icon = st === 'ok' ? '✓' : (st === 'warn' ? '!' : '✕');
            const row = makeEl(doc, 'div', 'sem-review-check is-' + st);
            row.setAttribute('role', 'listitem');
            const badge = makeEl(doc, 'span', 'sem-review-check-icon', icon);
            badge.setAttribute('aria-hidden', 'true');
            const body = makeEl(doc, 'div', 'sem-review-check-body');
            body.appendChild(makeEl(doc, 'strong', 'sem-review-check-label', String(c.label || c.key || '')));
            body.appendChild(makeEl(doc, 'span', 'sem-review-check-detail', String(c.detail || '')));
            row.appendChild(badge);
            row.appendChild(body);
            checklist.appendChild(row);
        });
        container.appendChild(checklist);

        // 4. Error / notice line
        const errBox = makeEl(doc, 'div', 'sem-banner sem-banner-err');
        errBox.hidden = true;
        errBox.setAttribute('data-sem-review-err', '1');
        errBox.setAttribute('role', 'alert');
        container.appendChild(errBox);

        function showError(msg) {
            errBox.textContent = String(msg || 'Action failed.');
            errBox.hidden = false;
        }

        // 5. Interactive fields (approval request form OR typed confirmation)
        let reasonInput = null;
        let ticketInput = null;
        let confirmInput = null;

        const approvalRequired = Boolean(s.approval_required);
        const ticketRequired = Boolean(s.ticket_required);
        const confirmRequired = Boolean(s.confirm_required) && !approvalRequired;

        if (approvalRequired) {
            const apprBox = makeEl(doc, 'div', 'sem-review-approval');
            apprBox.appendChild(makeEl(
                doc,
                'div',
                'sem-review-approval-head',
                'Approval required (' + String(s.required_approvals || 1) + ' approver' + (Number(s.required_approvals || 1) === 1 ? '' : 's') + ')'
            ));

            const reasonWrap = makeEl(doc, 'div', 'sem-review-field');
            const reasonLbl = makeEl(doc, 'label', null, 'Reason for change (required)');
            reasonLbl.setAttribute('for', 'sem-review-reason');
            reasonInput = makeEl(doc, 'textarea', 'form-control input-sm');
            reasonInput.id = 'sem-review-reason';
            reasonInput.rows = 2;
            reasonInput.maxLength = 500;
            reasonInput.placeholder = 'Describe why this change is needed and any rollback plan…';
            reasonInput.required = true;
            reasonWrap.appendChild(reasonLbl);
            reasonWrap.appendChild(reasonInput);
            apprBox.appendChild(reasonWrap);

            if (ticketRequired || s.show_ticket_field) {
                const tkWrap = makeEl(doc, 'div', 'sem-review-field');
                const tkLbl = makeEl(doc, 'label', null, ticketRequired ? 'Change ticket (required, e.g. CHG0012345)' : 'Change ticket (optional)');
                tkLbl.setAttribute('for', 'sem-review-ticket');
                ticketInput = makeEl(doc, 'input', 'form-control input-sm');
                ticketInput.type = 'text';
                ticketInput.id = 'sem-review-ticket';
                ticketInput.maxLength = 64;
                ticketInput.placeholder = 'CHG0012345';
                if (s.change_ticket) ticketInput.value = String(s.change_ticket);
                tkWrap.appendChild(tkLbl);
                tkWrap.appendChild(ticketInput);
                apprBox.appendChild(tkWrap);
            }

            // Read-only parameter snapshot
            const detailsBox = makeEl(doc, 'dl', 'sem-approval-dl');
            buildSummaryDetails(s).forEach(function (it) {
                detailsBox.appendChild(makeEl(doc, 'dt', null, it.label));
                detailsBox.appendChild(makeEl(doc, 'dd', null, it.value));
            });
            apprBox.appendChild(detailsBox);
            container.appendChild(apprBox);
        } else {
            if (ticketRequired) {
                const tkWrap = makeEl(doc, 'div', 'sem-review-field');
                const tkLbl = makeEl(doc, 'label', null, 'Change ticket (required, e.g. CHG0012345)');
                tkLbl.setAttribute('for', 'sem-review-ticket');
                ticketInput = makeEl(doc, 'input', 'form-control input-sm');
                ticketInput.type = 'text';
                ticketInput.id = 'sem-review-ticket';
                ticketInput.maxLength = 64;
                ticketInput.placeholder = 'CHG0012345';
                if (s.change_ticket) ticketInput.value = String(s.change_ticket);
                tkWrap.appendChild(tkLbl);
                tkWrap.appendChild(ticketInput);
                container.appendChild(tkWrap);
            }
            if (confirmRequired) {
                const expected = String(s.confirm_expected || '');
                const cWrap = makeEl(doc, 'div', 'sem-review-field');
                const cLbl = makeEl(doc, 'label', null, 'Type "' + expected + '" to confirm execution');
                cLbl.setAttribute('for', 'sem-review-confirm');
                confirmInput = makeEl(doc, 'input', 'form-control input-sm');
                confirmInput.type = 'text';
                confirmInput.id = 'sem-review-confirm';
                confirmInput.setAttribute('autocomplete', 'off');
                confirmInput.placeholder = expected;
                cWrap.appendChild(cLbl);
                cWrap.appendChild(confirmInput);
                container.appendChild(cWrap);
            }
        }

        // 6. Footer actions
        const footer = makeEl(doc, 'div', 'sem-review-footer');
        const leftActions = makeEl(doc, 'div', 'sem-review-footer-left');
        const rightActions = makeEl(doc, 'div', 'sem-review-footer-right');

        const backBtn = makeEl(doc, 'button', 'btn btn-default btn-sm', 'Back');
        backBtn.type = 'button';
        backBtn.setAttribute('data-sem-review-back', '1');
        backBtn.addEventListener('click', function () {
            container.hidden = true;
            if (typeof cb.onBack === 'function') cb.onBack();
        });
        leftActions.appendChild(backBtn);

        if (s.dry_run_allowed && !s.dry_run) {
            const dryBtn = makeEl(doc, 'button', 'btn btn-default btn-sm', 'Dry run first');
            dryBtn.type = 'button';
            dryBtn.setAttribute('data-sem-review-dry', '1');
            dryBtn.addEventListener('click', function () {
                if (typeof cb.onDryRun === 'function') cb.onDryRun();
            });
            leftActions.appendChild(dryBtn);
        }

        if (approvalRequired) {
            const reqBtn = makeEl(doc, 'button', 'btn btn-warning btn-sm', 'Request approval');
            reqBtn.type = 'button';
            reqBtn.setAttribute('data-sem-review-request-approval', '1');
            if (hasBlocker || s.read_only) reqBtn.disabled = true;
            reqBtn.addEventListener('click', function () {
                errBox.hidden = true;
                const reasonVal = reasonInput ? String(reasonInput.value || '').trim() : '';
                if (!reasonVal) {
                    showError('Please provide a reason for this change request.');
                    if (reasonInput && typeof reasonInput.focus === 'function') reasonInput.focus();
                    return;
                }
                const tkVal = ticketInput ? String(ticketInput.value || '').trim() : '';
                if (ticketRequired && !tkVal) {
                    showError('Please enter a change ticket number (e.g. CHG0012345).');
                    if (ticketInput && typeof ticketInput.focus === 'function') ticketInput.focus();
                    return;
                }
                reqBtn.disabled = true;
                if (typeof cb.onRequestApproval === 'function') {
                    Promise.resolve(cb.onRequestApproval({ reason: reasonVal, change_ticket: tkVal }))
                        .catch(function (e) { showError((e && e.message) || 'Failed to submit approval request.'); })
                        .finally(function () { reqBtn.disabled = false; });
                }
            });
            rightActions.appendChild(reqBtn);
        } else {
            const runBtn = makeEl(doc, 'button', 'btn btn-primary btn-sm', s.dry_run ? 'Run dry check' : 'Run');
            runBtn.type = 'button';
            runBtn.setAttribute('data-sem-review-run', '1');
            if (hasBlocker || s.read_only) runBtn.disabled = true;
            runBtn.addEventListener('click', function () {
                errBox.hidden = true;
                const extra = {};
                if (confirmInput) {
                    const typed = String(confirmInput.value || '').trim();
                    if (typed !== String(s.confirm_expected || '')) {
                        showError('Confirmation text must match "' + String(s.confirm_expected || '') + '".');
                        if (typeof confirmInput.focus === 'function') confirmInput.focus();
                        return;
                    }
                    extra.confirm_text = typed;
                }
                if (ticketInput) {
                    const tkVal = String(ticketInput.value || '').trim();
                    if (ticketRequired && !tkVal) {
                        showError('Please enter a change ticket number (e.g. CHG0012345).');
                        if (typeof ticketInput.focus === 'function') ticketInput.focus();
                        return;
                    }
                    if (tkVal) extra.change_ticket = tkVal;
                }
                runBtn.disabled = true;
                if (typeof cb.onRun === 'function') {
                    Promise.resolve(cb.onRun(extra))
                        .catch(function (e) { showError((e && e.message) || 'Failed to start run.'); })
                        .finally(function () { runBtn.disabled = false; });
                }
            });
            rightActions.appendChild(runBtn);
        }

        footer.appendChild(leftActions);
        footer.appendChild(rightActions);
        container.appendChild(footer);

        return { showError: showError };
    }

    return {
        buildSummarySentence: buildSummarySentence,
        buildSummaryDetails: buildSummaryDetails,
        renderReviewPanel: renderReviewPanel,
    };
});
