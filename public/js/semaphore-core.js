/**
 * LibreNMS Semaphore — shared browser helpers (v1.0.0).
 * Plain-HTTP clipboard fallback, safe JSON fetch (419/HTML aware), and confirm helper.
 * Zero innerHTML usage; safe for strict CSP when served as a static asset.
 */
(function (global) {
    'use strict';

    async function semCopyText(text, btn, defaultLabel) {
        let ok = false;
        try {
            if (global.navigator && global.navigator.clipboard && global.navigator.clipboard.writeText) {
                await global.navigator.clipboard.writeText(text);
                ok = true;
            }
        } catch (e) {}
        if (!ok && typeof document !== 'undefined') {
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

    async function semFetchJson(url, opts) {
        const res = await fetch(url, opts);
        const ct = (res.headers && typeof res.headers.get === 'function' ? res.headers.get('content-type') : '') || '';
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

    function semConfirm(message) {
        if (typeof global.confirm === 'function') {
            return !!global.confirm(message);
        }
        return true;
    }

    global.SemaphoreCore = {
        copyText: semCopyText,
        fetchJson: semFetchJson,
        confirm: semConfirm,
    };
})(typeof window !== 'undefined' ? window : globalThis);
