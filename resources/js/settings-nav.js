(function (root, factory) {
    const api = factory();
    if (typeof module === 'object' && module.exports) {
        module.exports = api;
    }
    if (root && typeof root === 'object') {
        root.SemaphoreModules = root.SemaphoreModules || {};
        root.SemaphoreModules.settingsNav = api;
    }
})(typeof window !== 'undefined' ? window : globalThis, function () {
    'use strict';

    /**
     * Filter template policy rows by search query (case-insensitive substring).
     */
    function filterPolicyRows(rows, query) {
        const q = String(query || '').trim().toLowerCase();
        let visible = 0;
        (rows || []).forEach(function (row) {
            const hay = String((row.dataset && row.dataset.semPolicySearchText) || row.textContent || '').toLowerCase();
            const match = q === '' || hay.indexOf(q) !== -1;
            row.hidden = !match;
            if (match) visible++;
        });
        return visible;
    }

    /**
     * Activate a single settings section by id, syncing nav buttons and aria-selected.
     */
    function activateSection(navButtons, sections, targetId) {
        let matched = null;
        (sections || []).forEach(function (sec) {
            const id = sec.dataset ? sec.dataset.semSettingsSection : '';
            if (id === targetId) matched = id;
        });
        const activeId = matched || ((sections && sections[0] && sections[0].dataset) ? sections[0].dataset.semSettingsSection : '');

        (sections || []).forEach(function (sec) {
            const id = sec.dataset ? sec.dataset.semSettingsSection : '';
            sec.hidden = (id !== activeId);
        });
        (navButtons || []).forEach(function (btn) {
            const id = btn.dataset ? btn.dataset.semSettingsNavBtn : '';
            const active = (id === activeId);
            btn.classList.toggle('is-active', active);
            btn.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        return activeId;
    }

    function initSettingsNav(rootEl, opts) {
        if (!rootEl) return;
        const cfg = opts || {};
        const win = cfg.window || (typeof window !== 'undefined' ? window : null);
        const navButtons = Array.from(rootEl.querySelectorAll('[data-sem-settings-nav-btn]'));
        const sections = Array.from(rootEl.querySelectorAll('[data-sem-settings-section]'));
        const dirtyBadge = rootEl.querySelector('[data-sem-dirty-badge]');
        let isDirty = false;

        function setDirty(flag) {
            isDirty = Boolean(flag);
            if (dirtyBadge) dirtyBadge.hidden = !isDirty;
        }

        if (navButtons.length > 0 && sections.length > 0) {
            const hashId = win && win.location && win.location.hash ? win.location.hash.replace(/^#sec-/, '').replace(/^#/, '') : '';
            activateSection(navButtons, sections, hashId);
            navButtons.forEach(function (btn) {
                btn.addEventListener('click', function () {
                    const id = btn.dataset.semSettingsNavBtn || '';
                    activateSection(navButtons, sections, id);
                    if (win && win.history && typeof win.history.replaceState === 'function') {
                        win.history.replaceState(null, '', '#sec-' + id);
                    }
                });
            });
        }

        // Unsaved-changes tracking on main settings form
        const mainForm = rootEl.querySelector('[data-sem-settings-main-form]');
        if (mainForm) {
            mainForm.addEventListener('change', function () { setDirty(true); });
            mainForm.addEventListener('input', function () { setDirty(true); });
            mainForm.addEventListener('submit', function () { setDirty(false); });
        }
        if (win && typeof win.addEventListener === 'function') {
            win.addEventListener('beforeunload', function (ev) {
                if (!isDirty) return;
                ev.preventDefault();
                ev.returnValue = '';
            });
        }

        // Template policies live search
        const polSearch = rootEl.querySelector('[data-sem-policy-search]');
        const polRows = Array.from(rootEl.querySelectorAll('[data-sem-policy-row]'));
        if (polSearch && polRows.length > 0) {
            polSearch.addEventListener('input', function () {
                filterPolicyRows(polRows, polSearch.value);
            });
        }

        // Copy diagnostics button (plain-HTTP safe)
        const diagBtn = rootEl.querySelector('[data-sem-copy-diag]');
        const diagPre = rootEl.querySelector('[data-sem-diag-text]');
        if (diagBtn && diagPre) {
            diagBtn.addEventListener('click', async function () {
                const a11y = win && win.SemaphoreModules && win.SemaphoreModules.uiA11y;
                const ok = a11y && typeof a11y.copyText === 'function'
                    ? await a11y.copyText(diagPre.textContent || '')
                    : false;
                const orig = diagBtn.dataset.origLabel || diagBtn.textContent || 'Copy diagnostics';
                diagBtn.dataset.origLabel = orig;
                diagBtn.textContent = ok ? '✓ Copied' : 'Copy failed';
                setTimeout(function () { diagBtn.textContent = orig; }, 2000);
            });
        }

        return { setDirty: setDirty };
    }

    return {
        filterPolicyRows: filterPolicyRows,
        activateSection: activateSection,
        initSettingsNav: initSettingsNav,
    };
});
