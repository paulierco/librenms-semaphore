/**
 * Console controls module: font size clamping & persistence, vertical resize
 * clamping/drag/keyboard, and full-screen toggle (DOM-only, zero innerHTML).
 */
(function (global) {
    'use strict';

    const CONSOLE_HEIGHT_KEY = 'sem-console-height';
    const CONSOLE_MIN_HEIGHT = 160;
    const CONSOLE_DEFAULT_HEIGHT = 440;
    const CONSOLE_FONT_KEY = 'sem-console-font-size';
    const CONSOLE_FONT_DEFAULT = 12;
    const CONSOLE_FONT_MIN = 9;
    const CONSOLE_FONT_MAX = 24;

    function clampConsoleFontSize(size) {
        const n = Math.round(Number(size));
        if (!Number.isFinite(n)) return CONSOLE_FONT_DEFAULT;
        return Math.min(CONSOLE_FONT_MAX, Math.max(CONSOLE_FONT_MIN, n));
    }

    function clampConsoleHeight(height, viewportHeight) {
        const vh = typeof viewportHeight === 'number' && viewportHeight > 0
            ? viewportHeight
            : (typeof window !== 'undefined' && window.innerHeight ? window.innerHeight : 800);
        const available = Math.max(CONSOLE_MIN_HEIGHT, vh - 140);
        return Math.min(Math.max(Math.round(Number(height) || CONSOLE_DEFAULT_HEIGHT), CONSOLE_MIN_HEIGHT), available);
    }

    function setFullscreenButtonLabel(btn, on, doc) {
        if (!btn) return;
        const d = doc || (typeof document !== 'undefined' ? document : null);
        btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        btn.title = on ? 'Exit full-screen console' : 'Toggle full-screen console';
        btn.textContent = '';
        if (d && typeof d.createElement === 'function') {
            const icon = d.createElement('i');
            icon.className = on ? 'fa fa-compress' : 'fa fa-expand';
            icon.setAttribute('aria-hidden', 'true');
            btn.appendChild(icon);
            btn.appendChild(d.createTextNode(on ? ' Exit full screen' : ' Full screen'));
        } else {
            btn.textContent = on ? 'Exit full screen' : 'Full screen';
        }
    }

    function attach(opts) {
        const logPanel = opts.logPanel || null;
        const consoleEl = opts.consoleEl || null;
        const consoleResize = opts.consoleResize || null;
        const fullscreenBtn = opts.fullscreenBtn || null;
        const closeBtn = opts.closeBtn || null;
        const autoScrollBox = opts.autoScrollBox || null;
        const consoleFontUp = opts.consoleFontUp || null;
        const consoleFontDown = opts.consoleFontDown || null;
        const win = opts.win || (typeof window !== 'undefined' ? window : {});
        const doc = opts.doc || (typeof document !== 'undefined' ? document : null);

        let consoleFontSize = CONSOLE_FONT_DEFAULT;

        function applyConsoleFontSize(size, persist) {
            consoleFontSize = clampConsoleFontSize(size);
            if (consoleEl) consoleEl.style.fontSize = consoleFontSize + 'px';
            if (persist) {
                try { win.localStorage.setItem(CONSOLE_FONT_KEY, String(consoleFontSize)); } catch (e) {}
            }
        }

        function applyConsoleHeight(height, persist) {
            if (!consoleEl) return;
            const clamped = clampConsoleHeight(height, win.innerHeight);
            consoleEl.style.height = clamped + 'px';
            consoleEl.style.maxHeight = 'none';
            if (persist) {
                try { win.localStorage.setItem(CONSOLE_HEIGHT_KEY, String(clamped)); } catch (e) {}
            }
        }

        function consoleIsFullscreen() {
            return !!(logPanel && logPanel.classList && logPanel.classList.contains('sem-log-fullscreen'));
        }

        function setConsoleFullscreen(on) {
            if (!logPanel) return;
            if (logPanel.classList) logPanel.classList.toggle('sem-log-fullscreen', !!on);
            if (doc && doc.body && doc.body.classList) doc.body.classList.toggle('sem-log-fullscreen-open', !!on);
            setFullscreenButtonLabel(fullscreenBtn, !!on, doc);
            if (on && consoleEl) {
                const scrollToBottom = () => {
                    if (!autoScrollBox || autoScrollBox.checked) consoleEl.scrollTop = consoleEl.scrollHeight;
                };
                if (typeof win.requestAnimationFrame === 'function') {
                    win.requestAnimationFrame(scrollToBottom);
                } else {
                    scrollToBottom();
                }
            }
        }

        try {
            if (win && win.localStorage) {
                const savedFont = win.localStorage.getItem(CONSOLE_FONT_KEY);
                if (savedFont !== null && savedFont !== '') consoleFontSize = clampConsoleFontSize(savedFont);
            }
        } catch (e) {}
        applyConsoleFontSize(consoleFontSize, false);
        if (consoleFontUp) consoleFontUp.addEventListener('click', () => applyConsoleFontSize(consoleFontSize + 1, true));
        if (consoleFontDown) consoleFontDown.addEventListener('click', () => applyConsoleFontSize(consoleFontSize - 1, true));

        if (consoleEl) {
            try {
                const saved = parseInt((win.localStorage && win.localStorage.getItem(CONSOLE_HEIGHT_KEY)) || '', 10);
                if (Number.isFinite(saved) && saved > 0) applyConsoleHeight(saved, false);
            } catch (e) {}
        }

        if (consoleResize && consoleEl) {
            let dragging = false;
            let startY = 0;
            let startHeight = 0;
            const pointerY = (ev) => (ev.touches && ev.touches.length ? ev.touches[0].clientY : ev.clientY);
            const onMove = (ev) => {
                if (!dragging || consoleIsFullscreen()) return;
                const y = pointerY(ev);
                if (typeof y !== 'number') return;
                const next = clampConsoleHeight(startHeight + (y - startY), win.innerHeight);
                consoleEl.style.height = next + 'px';
                consoleEl.style.maxHeight = 'none';
                if (ev.cancelable) ev.preventDefault();
            };
            const onEnd = () => {
                if (!dragging) return;
                dragging = false;
                if (consoleResize.classList) consoleResize.classList.remove('is-dragging');
                if (typeof win.removeEventListener === 'function') {
                    win.removeEventListener('mousemove', onMove);
                    win.removeEventListener('mouseup', onEnd);
                    win.removeEventListener('touchmove', onMove);
                    win.removeEventListener('touchend', onEnd);
                }
                try {
                    win.localStorage.setItem(CONSOLE_HEIGHT_KEY, String(Math.round(consoleEl.getBoundingClientRect().height)));
                } catch (e) {}
            };
            const onStart = (ev) => {
                if (consoleIsFullscreen()) return;
                if (typeof ev.button === 'number' && ev.button !== 0) return;
                dragging = true;
                startY = pointerY(ev);
                startHeight = consoleEl.getBoundingClientRect().height;
                if (consoleResize.classList) consoleResize.classList.add('is-dragging');
                if (typeof win.addEventListener === 'function') {
                    win.addEventListener('mousemove', onMove);
                    win.addEventListener('mouseup', onEnd);
                    win.addEventListener('touchmove', onMove, { passive: false });
                    win.addEventListener('touchend', onEnd);
                }
                if (ev.cancelable) ev.preventDefault();
            };
            consoleResize.addEventListener('mousedown', onStart);
            consoleResize.addEventListener('touchstart', onStart, { passive: false });
            consoleResize.addEventListener('keydown', (ev) => {
                if (consoleIsFullscreen()) return;
                if (ev.key !== 'ArrowUp' && ev.key !== 'ArrowDown') return;
                ev.preventDefault();
                const current = consoleEl.getBoundingClientRect().height;
                applyConsoleHeight(current + (ev.key === 'ArrowDown' ? 40 : -40), true);
            });
            consoleResize.addEventListener('dblclick', () => {
                if (consoleIsFullscreen()) return;
                consoleEl.style.height = CONSOLE_DEFAULT_HEIGHT + 'px';
                consoleEl.style.maxHeight = 'none';
                try { win.localStorage.removeItem(CONSOLE_HEIGHT_KEY); } catch (e) {}
            });
        }

        if (fullscreenBtn) {
            fullscreenBtn.addEventListener('click', () => setConsoleFullscreen(!consoleIsFullscreen()));
        }
        if (doc && typeof doc.addEventListener === 'function') {
            doc.addEventListener('keydown', (ev) => {
                if (ev.key === 'Escape' && consoleIsFullscreen()) {
                    ev.preventDefault();
                    setConsoleFullscreen(false);
                }
            });
        }
        if (closeBtn) {
            closeBtn.addEventListener('click', () => {
                if (consoleIsFullscreen()) setConsoleFullscreen(false);
            });
        }

        return {
            applyConsoleFontSize,
            applyConsoleHeight,
            consoleIsFullscreen,
            setConsoleFullscreen,
            getFontSize: () => consoleFontSize,
        };
    }

    const api = {
        CONSOLE_FONT_DEFAULT,
        CONSOLE_FONT_MIN,
        CONSOLE_FONT_MAX,
        CONSOLE_MIN_HEIGHT,
        CONSOLE_DEFAULT_HEIGHT,
        clampConsoleFontSize,
        clampConsoleHeight,
        setFullscreenButtonLabel,
        attach,
    };

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }
    global.SemaphoreModules = global.SemaphoreModules || {};
    global.SemaphoreModules.consoleControls = api;
})(typeof window !== 'undefined' ? window : globalThis);
