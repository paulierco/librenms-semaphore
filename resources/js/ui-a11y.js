(function (root, factory) {
    const api = factory();
    if (typeof module === 'object' && module.exports) {
        module.exports = api;
    }
    if (root && typeof root === 'object') {
        root.SemaphoreModules = root.SemaphoreModules || {};
        root.SemaphoreModules.uiA11y = api;
    }
})(typeof window !== 'undefined' ? window : globalThis, function () {
    'use strict';

    /**
     * Plain-HTTP-safe clipboard copy helper (navigator.clipboard with hidden textarea fallback).
     */
    async function copyText(text, opts) {
        const cfg = opts || {};
        const nav = cfg.navigator || (typeof navigator !== 'undefined' ? navigator : null);
        const doc = cfg.document || (typeof document !== 'undefined' ? document : null);
        const value = String(text || '');

        if (nav && nav.clipboard && typeof nav.clipboard.writeText === 'function') {
            try {
                await nav.clipboard.writeText(value);
                return true;
            } catch (e) {
                // Fall through to execCommand fallback (e.g. plain HTTP origins)
            }
        }

        if (!doc || !doc.body || typeof doc.createElement !== 'function') {
            return false;
        }
        const ta = doc.createElement('textarea');
        ta.value = value;
        ta.setAttribute('readonly', 'readonly');
        if (ta.style) {
            ta.style.position = 'fixed';
            ta.style.left = '-9999px';
            ta.style.opacity = '0';
        }
        doc.body.appendChild(ta);
        if (typeof ta.select === 'function') ta.select();
        let ok = false;
        try {
            ok = typeof doc.execCommand === 'function' ? Boolean(doc.execCommand('copy')) : false;
        } catch (e) {
            ok = false;
        }
        if (doc.body.removeChild) doc.body.removeChild(ta);
        return ok;
    }

    /**
     * Attach ArrowLeft / ArrowRight / Home / End keyboard navigation to a [role="tablist"].
     */
    function bindTablistKeyboard(tablist) {
        if (!tablist || typeof tablist.addEventListener !== 'function') return;
        tablist.addEventListener('keydown', function (ev) {
            const key = ev.key;
            if (key !== 'ArrowRight' && key !== 'ArrowLeft' && key !== 'Home' && key !== 'End') return;
            const tabs = Array.from(tablist.querySelectorAll('[role="tab"]')).filter(function (t) {
                return !t.hidden && !t.disabled;
            });
            if (tabs.length === 0) return;
            const currentIdx = tabs.indexOf(ev.target);
            if (currentIdx === -1) return;

            let nextIdx = currentIdx;
            if (key === 'ArrowRight') nextIdx = (currentIdx + 1) % tabs.length;
            else if (key === 'ArrowLeft') nextIdx = (currentIdx - 1 + tabs.length) % tabs.length;
            else if (key === 'Home') nextIdx = 0;
            else if (key === 'End') nextIdx = tabs.length - 1;

            if (typeof ev.preventDefault === 'function') ev.preventDefault();
            const target = tabs[nextIdx];
            if (typeof target.focus === 'function') target.focus();
            if (typeof target.click === 'function') target.click();
        });
    }

    function initTablists(scope) {
        const root = scope || (typeof document !== 'undefined' ? document : null);
        if (!root || typeof root.querySelectorAll !== 'function') return;
        root.querySelectorAll('[role="tablist"]').forEach(bindTablistKeyboard);
    }

    return {
        copyText: copyText,
        bindTablistKeyboard: bindTablistKeyboard,
        initTablists: initTablists,
    };
});
