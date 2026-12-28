/**
 * Ad-hoc switch table filtering, template policy OS/model matching, and sorting.
 */
(function (global) {
    'use strict';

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

    function deviceMatchesPolicy(device, policy) {
        if (!policy || typeof policy !== 'object') return true;
        const osPatterns = Array.isArray(policy.supported_os) ? policy.supported_os : [];
        const modelPatterns = Array.isArray(policy.supported_models) ? policy.supported_models : [];
        const devOs = String((device && device.os) || '');
        const devModel = String((device && device.hardware) || '');
        if (osPatterns.length && (!devOs || !osPatterns.some(pat => policyPatternMatches(devOs, pat, false)))) {
            return false;
        }
        if (modelPatterns.length && (!devModel || !modelPatterns.some(pat => policyPatternMatches(devModel, pat, true)))) {
            return false;
        }
        return true;
    }

    function adhocSortValue(device, key) {
        if (!device) return '';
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

    function filterAndSortDevices(devices, opts) {
        const o = opts || {};
        const osVal = String(o.os || '');
        const locVal = String(o.location || '');
        const q = String(o.query || '').trim().toLowerCase();
        const policy = o.policy || null;
        const sortKey = String(o.sortKey || '');
        const sortDir = Number(o.sortDir) === -1 ? -1 : 1;
        const collator = o.collator || new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });

        const list = (Array.isArray(devices) ? devices : []).filter(d => {
            if (!deviceMatchesPolicy(d, policy)) return false;
            if (osVal && d.os !== osVal) return false;
            if (locVal && d.location !== locVal) return false;
            if (q) {
                const hay = (String(d.hostname || '') + ' ' + String(d.display || '') + ' ' + String(d.os || '') + ' ' + String(d.location || '') + ' ' + String(d.version || '') + ' ' + String(d.hardware || '')).toLowerCase();
                if (hay.indexOf(q) === -1) return false;
            }
            return true;
        });

        if (sortKey) {
            list.sort((a, b) => {
                const av = adhocSortValue(a, sortKey);
                const bv = adhocSortValue(b, sortKey);
                const cmp = (typeof av === 'number' && typeof bv === 'number')
                    ? (av - bv)
                    : collator.compare(String(av), String(bv));
                return cmp * sortDir;
            });
        }

        return list;
    }

    const api = {
        policyPatternMatches,
        deviceMatchesPolicy,
        adhocSortValue,
        filterAndSortDevices,
    };

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }
    global.SemaphoreModules = global.SemaphoreModules || {};
    global.SemaphoreModules.adhocTable = api;
})(typeof window !== 'undefined' ? window : globalThis);
