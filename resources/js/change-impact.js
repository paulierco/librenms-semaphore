(function (root, factory) {
    const api = factory();
    if (typeof module === 'object' && module.exports) {
        module.exports = api;
    }
    if (root && typeof root === 'object') {
        root.SemaphoreModules = root.SemaphoreModules || {};
        root.SemaphoreModules.changeImpact = api;
    }
})(typeof window !== 'undefined' ? window : globalThis, function () {
    'use strict';

    function validationBadgeMeta(state) {
        const key = String(state || '').toLowerCase().trim();
        switch (key) {
            case 'validation_successful':
            case 'passed':
                return {
                    key: 'passed',
                    label: 'passed',
                    badgeClass: 'sem-badge-ok',
                    title: 'Post-run LibreNMS validation passed',
                };
            case 'validation_warnings':
            case 'warnings':
                return {
                    key: 'warnings',
                    label: 'warnings',
                    badgeClass: 'sem-badge-warn',
                    title: 'Post-run LibreNMS validation completed with warnings',
                };
            case 'validation_failed':
            case 'failed':
            case 'manual_investigation_required':
                return {
                    key: 'failed',
                    label: 'failed',
                    badgeClass: 'sem-badge-err',
                    title: 'Post-run LibreNMS validation detected regressions',
                };
            case 'validation_pending':
            case 'pending':
                return {
                    key: 'pending',
                    label: 'pending',
                    badgeClass: 'sem-badge-run',
                    title: 'Waiting for a fresh LibreNMS poll after job completion',
                };
            case 'validation_inconclusive':
            case 'inconclusive':
                return {
                    key: 'inconclusive',
                    label: 'inconclusive',
                    badgeClass: 'sem-badge-muted',
                    title: 'Inconclusive — no fresh LibreNMS poll before timeout',
                };
            default:
                return null;
        }
    }

    function formatPortsDown(portsDown, totalCount) {
        const list = Array.isArray(portsDown) ? portsDown.filter(Boolean).map(String) : [];
        if (list.length === 0) return '';
        const total = typeof totalCount === 'number' && totalCount > list.length ? totalCount : list.length;
        const extra = total > list.length ? (' (+' + (total - list.length) + ' more)') : '';
        return 'Ports down after change: ' + list.join(', ') + extra;
    }

    function buildOxidizedDiffUrl(urlTpl, taskId, hostname, projectId) {
        if (!urlTpl || !taskId || !hostname) return '';
        let url = String(urlTpl).replace('999999', String(taskId));
        const sep = url.indexOf('?') === -1 ? '?' : '&';
        url += sep + 'hostname=' + encodeURIComponent(String(hostname));
        if (projectId && Number(projectId) > 0) {
            url += '&project=' + encodeURIComponent(String(projectId));
        }
        return url;
    }

    function deriveDeviceSummary(dev) {
        if (dev && dev.summary && typeof dev.summary === 'object') {
            return dev.summary;
        }
        // Fallback for older stored validation_result payloads that predate dev.summary
        const map = {};
        (Array.isArray(dev && dev.metrics) ? dev.metrics : []).forEach(m => {
            if (m && m.key) map[m.key] = m;
        });
        const num = (v, fb) => {
            const n = parseInt(String(v === undefined || v === null ? '' : v), 10);
            return Number.isFinite(n) ? n : fb;
        };
        const bPorts = num(map.active_interfaces && map.active_interfaces.before, 0);
        const aPorts = num(map.active_interfaces && map.active_interfaces.after, 0);
        const bLldp = num(map.lldp_neighbors && map.lldp_neighbors.before, 0);
        const aLldp = num(map.lldp_neighbors && map.lldp_neighbors.after, 0);
        const bAlerts = num(map.critical_alerts && map.critical_alerts.before, 0);
        const aAlerts = num(map.critical_alerts && map.critical_alerts.after, 0);
        const bLacp = num(map.lacp_members && map.lacp_members.before, 0);
        const aLacp = num(map.lacp_members && map.lacp_members.after, 0);
        const bStack = num(map.stack_members && map.stack_members.before, 0);
        const aStack = num(map.stack_members && map.stack_members.after, 0);
        const bFw = (map.firmware && map.firmware.before) ? String(map.firmware.before) : '—';
        const aFw = (map.firmware && map.firmware.after) ? String(map.firmware.after) : '—';
        return {
            snmp_reachable: !(map.snmp_reachable && map.snmp_reachable.status === 'fail'),
            firmware_before: bFw,
            firmware_after: aFw,
            firmware_changed: bFw !== aFw && bFw !== '—' && aFw !== '—',
            ports_up_before: bPorts,
            ports_up_after: aPorts,
            ports_down: Array.isArray(dev && dev.ports_down) ? dev.ports_down : [],
            ports_down_total: typeof (dev && dev.ports_down_total) === 'number' ? dev.ports_down_total : 0,
            critical_alerts_before: bAlerts,
            critical_alerts_after: aAlerts,
            critical_alerts_new: Math.max(0, aAlerts - bAlerts),
            lldp_before: bLldp,
            lldp_after: aLldp,
            lldp_lost: Math.max(0, bLldp - aLldp),
            lacp_before: bLacp,
            lacp_after: aLacp,
            lacp_down_before: num(map.lacp_down && map.lacp_down.before, 0),
            lacp_down_after: num(map.lacp_down && map.lacp_down.after, 0),
            psu_total_before: 0,
            psu_total_after: 0,
            psu_failed_before: 0,
            psu_failed_after: 0,
            stack_before: bStack,
            stack_after: aStack,
            last_polled: (map.fresh_poll && map.fresh_poll.after) ? String(map.fresh_poll.after) : null,
        };
    }

    function overallVerdictMeta(validation, validationState) {
        const rawVerdict = String(
            (validation && (validation.verdict || validation.outcome)) || validationState || ''
        ).toLowerCase().trim();
        const failedCount = (validation && typeof validation.failedChecks === 'number') ? validation.failedChecks : 0;
        const warnCount = (validation && typeof validation.warningChecks === 'number') ? validation.warningChecks : 0;

        if (rawVerdict === 'inconclusive' || rawVerdict === 'validation_inconclusive') {
            return { key: 'inconclusive', cls: 'sem-badge-muted', accent: 'is-muted', text: 'Inconclusive – no fresh poll' };
        }
        if (rawVerdict === 'pending' || rawVerdict === 'validation_pending') {
            return { key: 'pending', cls: 'sem-badge-run', accent: 'is-pending', text: 'Validation pending' };
        }
        if (rawVerdict === 'failed' || rawVerdict === 'validation_failed' || rawVerdict === 'manual_investigation_required' || (validation && !validation.passed && failedCount > 0)) {
            return { key: 'failed', cls: 'sem-badge-err', accent: 'is-err', text: failedCount > 0 ? (failedCount + ' failed') : 'Validation failed' };
        }
        if (rawVerdict === 'warnings' || rawVerdict === 'validation_warnings' || warnCount > 0) {
            return { key: 'warnings', cls: 'sem-badge-warn', accent: 'is-warn', text: warnCount > 0 ? (warnCount + ' warning' + (warnCount === 1 ? '' : 's')) : 'Warnings' };
        }
        if (rawVerdict === 'passed' || rawVerdict === 'validation_successful' || (validation && validation.passed)) {
            return { key: 'passed', cls: 'sem-badge-ok', accent: 'is-ok', text: 'All checks passed' };
        }
        return null;
    }

    function deviceAccentAndBadge(dev) {
        const v = String(dev && dev.verdict ? dev.verdict : (dev && dev.passed ? 'passed' : 'failed')).toLowerCase();
        if (v === 'failed') {
            return { accent: 'is-err', cls: 'sem-badge-err', text: ((dev.failedChecks || 1) + ' failed') };
        }
        if (v === 'warnings') {
            return { accent: 'is-warn', cls: 'sem-badge-warn', text: ((dev.warningChecks || 1) + ' warning' + ((dev.warningChecks || 1) === 1 ? '' : 's')) };
        }
        if (v === 'pending') {
            return { accent: 'is-pending', cls: 'sem-badge-run', text: 'pending poll' };
        }
        return { accent: 'is-ok', cls: 'sem-badge-ok', text: 'passed' };
    }

    function appendFact(dl, label, valueText, tone, doc) {
        const dt = doc.createElement('dt');
        dt.textContent = label;
        const dd = doc.createElement('dd');
        if (tone) {
            dd.className = 'sem-impact-val is-' + tone;
        }
        dd.textContent = valueText;
        dl.appendChild(dt);
        dl.appendChild(dd);
        return dd;
    }

    function renderImpactPanel(panel, opts, doc) {
        if (!panel || !doc) return;
        const validation = opts && opts.validation && typeof opts.validation === 'object' ? opts.validation : null;
        const validationState = String((opts && opts.validationState) || (validation && validation.outcome) || 'not_run');
        const oxidizedChanges = (opts && opts.oxidizedChanges && typeof opts.oxidizedChanges === 'object') ? opts.oxidizedChanges : {};
        const oxidizedDiffUrlTpl = String((opts && opts.oxidizedDiffUrlTpl) || '');
        const taskId = opts && opts.taskId ? Number(opts.taskId) : 0;
        const projectId = opts && opts.projectId ? Number(opts.projectId) : 0;
        const fetchFn = (opts && typeof opts.fetchFn === 'function')
            ? opts.fetchFn
            : (typeof fetch === 'function' ? fetch : null);

        const verdict = overallVerdictMeta(validation, validationState);
        panel.textContent = '';
        if (!verdict) {
            panel.hidden = true;
            return;
        }
        panel.hidden = false;

        const box = doc.createElement('div');
        box.className = 'sem-impact-box ' + verdict.accent;

        // Header
        const head = doc.createElement('div');
        head.className = 'sem-impact-head';
        const titleWrap = doc.createElement('div');
        titleWrap.className = 'sem-impact-title-wrap';
        const title = doc.createElement('strong');
        title.textContent = 'Change impact';
        titleWrap.appendChild(title);

        if (validation && validation.validatedAt) {
            const ts = doc.createElement('span');
            ts.className = 'sem-sub';
            ts.textContent = ' · ' + String(validation.validatedAt).slice(0, 19).replace('T', ' ') + ' UTC';
            titleWrap.appendChild(ts);
        }

        const badge = doc.createElement('span');
        badge.className = 'sem-badge ' + verdict.cls;
        if (verdict.key === 'pending') {
            const dot = doc.createElement('span');
            dot.className = 'sem-dot is-live';
            dot.setAttribute('aria-hidden', 'true');
            dot.style.marginRight = '5px';
            badge.appendChild(dot);
            badge.appendChild(doc.createTextNode(verdict.text));
        } else {
            badge.textContent = verdict.text;
        }
        head.appendChild(titleWrap);
        head.appendChild(badge);
        box.appendChild(head);

        // Pending state without snapshot diff yet
        if (!validation && verdict.key === 'pending') {
            const note = doc.createElement('div');
            note.className = 'sem-impact-note';
            note.textContent = 'Waiting for LibreNMS to poll all target devices after task completion. Validation completes automatically once a fresh poll arrives, or click "Re-validate now".';
            box.appendChild(note);
            panel.appendChild(box);
            return;
        }

        // Inconclusive / stale-poll explanation banner
        if (verdict.key === 'inconclusive') {
            const note = doc.createElement('div');
            note.className = 'sem-impact-note';
            let reason = (validation && validation.inconclusiveReason)
                ? String(validation.inconclusiveReason)
                : 'Inconclusive – no fresh LibreNMS poll arrived before timeout.';
            const stale = validation && Array.isArray(validation.staleDevices) ? validation.staleDevices : [];
            if (stale.length > 0) {
                reason += ' Stale device(s): ' + stale.join(', ') + '.';
            }
            note.textContent = reason;
            box.appendChild(note);
        } else if (verdict.key === 'failed' && validation && validation.failureReason) {
            const note = doc.createElement('div');
            note.className = 'sem-impact-note is-err';
            note.textContent = String(validation.failureReason);
            box.appendChild(note);
        } else if (verdict.key === 'pending') {
            const note = doc.createElement('div');
            note.className = 'sem-impact-note';
            note.textContent = 'Waiting for a fresh LibreNMS poll after task completion; metrics below may still reflect pre-change state.';
            box.appendChild(note);
        }

        // Per-device compact Change impact cards
        const devices = validation && Array.isArray(validation.devices) ? validation.devices : [];
        if (devices.length > 0) {
            const grid = doc.createElement('div');
            grid.className = 'sem-impact-grid';

            devices.forEach(dev => {
                const s = deriveDeviceSummary(dev);
                const devMeta = deviceAccentAndBadge(dev);
                const card = doc.createElement('div');
                card.className = 'sem-impact-card ' + devMeta.accent;

                const cHead = doc.createElement('div');
                cHead.className = 'sem-impact-card-head';
                const hostEl = doc.createElement('strong');
                hostEl.className = 'sem-impact-host';
                hostEl.textContent = String(dev.hostname || ('device-' + (dev.device_id || '')));
                const cBadge = doc.createElement('span');
                cBadge.className = 'sem-badge ' + devMeta.cls;
                cBadge.textContent = devMeta.text;
                cHead.appendChild(hostEl);
                cHead.appendChild(cBadge);
                card.appendChild(cHead);

                const dl = doc.createElement('dl');
                dl.className = 'sem-impact-facts';

                // SNMP unreachable warning first if down
                if (s.snmp_reachable === false) {
                    appendFact(dl, 'SNMP', 'Unreachable', 'err', doc);
                }

                // Firmware before -> after
                const fwText = s.firmware_before === s.firmware_after
                    ? (s.firmware_after || '—')
                    : ((s.firmware_before || '—') + ' \u2192 ' + (s.firmware_after || '—'));
                appendFact(dl, 'Firmware', fwText, s.firmware_changed ? 'ok' : '', doc);

                // Ports up before -> after
                const bPorts = Number(s.ports_up_before || 0);
                const aPorts = Number(s.ports_up_after || 0);
                const portsDown = Array.isArray(s.ports_down) ? s.ports_down : [];
                const portsDownTotal = Number(s.ports_down_total || portsDown.length);
                let portsText = bPorts + ' \u2192 ' + aPorts;
                let portsTone = '';
                if (aPorts < bPorts) {
                    portsText += ' (' + (aPorts - bPorts) + ')';
                    portsTone = 'err';
                } else if (portsDown.length > 0) {
                    portsTone = 'warn';
                }
                appendFact(dl, 'Ports up', portsText, portsTone, doc);

                // Critical alerts
                const bAl = Number(s.critical_alerts_before || 0);
                const aAl = Number(s.critical_alerts_after || 0);
                const newAl = Number(s.critical_alerts_new || Math.max(0, aAl - bAl));
                const alertText = newAl > 0
                    ? (bAl + ' \u2192 ' + aAl + ' (+' + newAl + ' new)')
                    : (aAl > 0 ? (aAl + ' active (unchanged)') : '0');
                const alertTone = newAl > 0 ? 'err' : (aAl > 0 ? 'warn' : '');
                appendFact(dl, 'Critical alerts', alertText, alertTone, doc);

                // LLDP neighbours
                const bLldp = Number(s.lldp_before || 0);
                const aLldp = Number(s.lldp_after || 0);
                const lldpLost = Number(s.lldp_lost || Math.max(0, bLldp - aLldp));
                const lldpText = lldpLost > 0
                    ? (bLldp + ' \u2192 ' + aLldp + ' (' + lldpLost + ' lost)')
                    : (bLldp === aLldp ? String(aLldp) : (bLldp + ' \u2192 ' + aLldp));
                appendFact(dl, 'LLDP neighbours', lldpText, lldpLost > 0 ? 'err' : '', doc);

                // LACP members / down
                const bLacp = Number(s.lacp_before || 0);
                const aLacp = Number(s.lacp_after || 0);
                const bLacpDown = Number(s.lacp_down_before || 0);
                const aLacpDown = Number(s.lacp_down_after || 0);
                if (bLacp > 0 || aLacp > 0 || bLacpDown > 0 || aLacpDown > 0) {
                    let lacpText = bLacp === aLacp ? (aLacp + ' up') : (bLacp + ' \u2192 ' + aLacp + ' up');
                    if (aLacpDown > 0) {
                        lacpText += ' · ' + aLacpDown + ' down';
                    }
                    const lacpTone = (aLacp < bLacp || aLacpDown > bLacpDown)
                        ? 'err'
                        : (aLacpDown > 0 ? 'warn' : '');
                    appendFact(dl, 'LACP members', lacpText, lacpTone, doc);
                }

                // PSU status (only when device has PSU sensors)
                const bPsuT = Number(s.psu_total_before || 0);
                const aPsuT = Number(s.psu_total_after || 0);
                const bPsuF = Number(s.psu_failed_before || 0);
                const aPsuF = Number(s.psu_failed_after || 0);
                if (bPsuT > 0 || aPsuT > 0 || bPsuF > 0 || aPsuF > 0) {
                    const psuText = aPsuF > 0
                        ? (aPsuF + ' failed / ' + aPsuT)
                        : (aPsuT + ' OK');
                    const psuTone = (aPsuF > bPsuF || (bPsuT > 0 && aPsuT < bPsuT))
                        ? 'err'
                        : (aPsuF > 0 ? 'warn' : '');
                    appendFact(dl, 'PSU', psuText, psuTone, doc);
                }

                // Stack / VC members (only when stack/VC detected)
                const bStack = Number(s.stack_before || 0);
                const aStack = Number(s.stack_after || 0);
                if (bStack > 1 || aStack > 1) {
                    const stackText = bStack === aStack ? (aStack + ' members') : (bStack + ' \u2192 ' + aStack + ' members');
                    appendFact(dl, 'Stack / VC', stackText, aStack < bStack ? 'err' : '', doc);
                }

                card.appendChild(dl);

                // Explicit port-down callout line
                const downLine = formatPortsDown(portsDown, portsDownTotal);
                if (downLine) {
                    const downEl = doc.createElement('div');
                    downEl.className = 'sem-impact-ports-down ' + (aPorts < bPorts ? 'is-err' : 'is-warn');
                    downEl.textContent = downLine;
                    card.appendChild(downEl);
                }

                // Optional Oxidized config diff link + inline expandable diff (rendered strictly with textContent)
                const hostname = String(dev.hostname || '');
                const ox = hostname && oxidizedChanges[hostname] && typeof oxidizedChanges[hostname] === 'object'
                    ? oxidizedChanges[hostname]
                    : null;
                if (ox && ox.before && ox.after && ox.before !== ox.after) {
                    const oxRow = doc.createElement('div');
                    oxRow.className = 'sem-impact-oxidized';
                    const lineCount = Number(ox.changed_lines || 0);
                    const oxLabel = doc.createElement('span');
                    oxLabel.textContent = lineCount > 0
                        ? ('Config changed: ' + lineCount + ' line' + (lineCount === 1 ? '' : 's') + ' \u2014 ')
                        : 'Config changed \u2014 ';
                    oxRow.appendChild(oxLabel);

                    const diffUrl = buildOxidizedDiffUrl(oxidizedDiffUrlTpl, taskId, hostname, projectId);
                    const toggleBtn = doc.createElement('button');
                    toggleBtn.type = 'button';
                    toggleBtn.className = 'btn btn-link btn-xs sem-impact-diff-toggle';
                    toggleBtn.setAttribute('data-sem-ox-diff-btn', hostname);
                    toggleBtn.textContent = 'view diff';

                    const diffPre = doc.createElement('pre');
                    diffPre.className = 'sem-impact-diff';
                    diffPre.hidden = true;
                    let loaded = false;

                    toggleBtn.addEventListener('click', async () => {
                        if (!diffPre.hidden) {
                            diffPre.hidden = true;
                            toggleBtn.textContent = 'view diff';
                            return;
                        }
                        diffPre.hidden = false;
                        toggleBtn.textContent = 'hide diff';
                        if (loaded) return;
                        if (!diffUrl || !fetchFn) {
                            diffPre.textContent = 'Diff endpoint unavailable.';
                            return;
                        }
                        diffPre.textContent = 'Loading Oxidized diff\u2026';
                        try {
                            const res = await fetchFn(diffUrl, { headers: { 'Accept': 'application/json' } });
                            const data = await res.json();
                            if (!res.ok || !data.ok) {
                                diffPre.textContent = (data && data.error) ? String(data.error) : 'Unable to load Oxidized diff.';
                                return;
                            }
                            loaded = true;
                            const text = typeof data.diff === 'string' && data.diff.trim() !== ''
                                ? data.diff
                                : '(No configuration differences reported.)';
                            diffPre.textContent = text;
                        } catch (e) {
                            diffPre.textContent = 'Diff request error: ' + String(e);
                        }
                    });

                    oxRow.appendChild(toggleBtn);
                    card.appendChild(oxRow);
                    card.appendChild(diffPre);
                }

                // Collapsible full check breakdown
                const metrics = Array.isArray(dev.metrics) ? dev.metrics : [];
                if (metrics.length > 0) {
                    const details = doc.createElement('details');
                    details.className = 'sem-impact-details';
                    const summary = doc.createElement('summary');
                    summary.textContent = 'All checks (' + metrics.length + ')';
                    details.appendChild(summary);

                    const tbl = doc.createElement('table');
                    tbl.className = 'sem-table sem-impact-table';
                    const thead = doc.createElement('thead');
                    const htr = doc.createElement('tr');
                    ['Check', 'Before', 'After', 'Result'].forEach(h => {
                        const th = doc.createElement('th');
                        th.textContent = h;
                        htr.appendChild(th);
                    });
                    thead.appendChild(htr);
                    tbl.appendChild(thead);

                    const tbody = doc.createElement('tbody');
                    metrics.forEach(m => {
                        const tr = doc.createElement('tr');
                        const tdL = doc.createElement('td');
                        tdL.textContent = String(m.label || m.key || '');
                        if (m.detail) {
                            const sub = doc.createElement('div');
                            sub.className = 'sem-sub';
                            sub.textContent = String(m.detail);
                            tdL.appendChild(sub);
                        }
                        const tdB = doc.createElement('td');
                        tdB.textContent = String(m.before || '—');
                        const tdA = doc.createElement('td');
                        tdA.textContent = String(m.after || '—');
                        const tdR = doc.createElement('td');
                        const mb = doc.createElement('span');
                        const st = String(m.status || 'info');
                        mb.className = 'sem-badge ' + (
                            st === 'pass' ? 'sem-badge-ok'
                                : (st === 'fail' ? 'sem-badge-err'
                                    : (st === 'warn' ? 'sem-badge-warn' : 'sem-badge-muted'))
                        );
                        mb.textContent = st === 'pass' ? 'Pass'
                            : (st === 'fail' ? 'Fail' : (st === 'warn' ? 'Warn' : 'Info'));
                        tdR.appendChild(mb);
                        tr.appendChild(tdL);
                        tr.appendChild(tdB);
                        tr.appendChild(tdA);
                        tr.appendChild(tdR);
                        tbody.appendChild(tr);
                    });
                    tbl.appendChild(tbody);
                    details.appendChild(tbl);
                    card.appendChild(details);
                }

                grid.appendChild(card);
            });

            box.appendChild(grid);
        }

        panel.appendChild(box);
    }

    return {
        validationBadgeMeta,
        formatPortsDown,
        buildOxidizedDiffUrl,
        renderImpactPanel,
    };
});
