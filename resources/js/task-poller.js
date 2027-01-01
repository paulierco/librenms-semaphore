(function (root, factory) {
    const api = factory();
    if (typeof module === 'object' && module.exports) {
        module.exports = api;
    }
    if (root && typeof root === 'object') {
        root.SemaphoreModules = root.SemaphoreModules || {};
        root.SemaphoreModules.taskPoller = api;
    }
})(typeof window !== 'undefined' ? window : globalThis, function () {
    'use strict';

    const BACKOFF_STEPS_MS = [2000, 4000, 8000, 16000, 30000];
    const DEFAULT_ACTIVE_MS = 1200;
    const DEFAULT_HIDDEN_MS = 5000;
    const DEFAULT_DRAIN_MS = 2600;

    function computeBackoffDelay(attempt, randomFn) {
        const idx = Math.max(0, Math.min(BACKOFF_STEPS_MS.length - 1, Number(attempt || 0)));
        const base = BACKOFF_STEPS_MS[idx];
        const rnd = typeof randomFn === 'function' ? randomFn() : Math.random();
        // Add 0–20% jitter to avoid thundering herds across open browser tabs.
        return Math.round(base + (base * 0.2 * Math.max(0, Math.min(1, rnd))));
    }

    function isSessionExpiredResponse(res, contentType) {
        if (!res) return false;
        if (res.status === 401 || res.status === 419) return true;
        if (res.redirected === true) return true;
        const ct = String(contentType || '').toLowerCase();
        if (ct !== '' && ct.indexOf('application/json') === -1) return true;
        return false;
    }

    function readContentType(res) {
        if (!res || !res.headers) return '';
        if (typeof res.headers.get === 'function') {
            return String(res.headers.get('content-type') || '');
        }
        return String(res.headers['content-type'] || res.headers['Content-Type'] || '');
    }

    function createPoller(opts) {
        const fetchFn = opts.fetchFn || (typeof fetch === 'function' ? fetch : null);
        const setTimeoutFn = opts.setTimeoutFn || setTimeout;
        const clearTimeoutFn = opts.clearTimeoutFn || clearTimeout;
        const randomFn = opts.randomFn || Math.random;
        const isHiddenFn = opts.isHiddenFn || (() => false);
        const activeMs = typeof opts.activeMs === 'number' ? opts.activeMs : DEFAULT_ACTIVE_MS;
        const hiddenMs = typeof opts.hiddenMs === 'number' ? opts.hiddenMs : DEFAULT_HIDDEN_MS;
        const drainMs = typeof opts.drainMs === 'number' ? opts.drainMs : DEFAULT_DRAIN_MS;

        let activeTaskId = null;
        let generation = 0;
        let pollTimer = null;
        let retryAttempt = 0;
        let finalDrainPending = false;
        let stopped = true;
        let inFlight = false;
        let inFlightGen = -1;

        function clearTimer() {
            if (pollTimer !== null) {
                clearTimeoutFn(pollTimer);
                pollTimer = null;
            }
        }

        function stop() {
            stopped = true;
            generation++;
            clearTimer();
            activeTaskId = null;
            retryAttempt = 0;
            finalDrainPending = false;
            inFlight = false;
            inFlightGen = -1;
        }

        function schedule(delayMs, fn) {
            clearTimer();
            pollTimer = setTimeoutFn(() => {
                pollTimer = null;
                if (!stopped && activeTaskId !== null) {
                    fn();
                }
            }, delayMs);
        }

        function isCurrent(taskId, gen) {
            return !stopped && activeTaskId === taskId && generation === gen;
        }

        async function pollOnce(taskId, gen) {
            if (!isCurrent(taskId, gen) || !fetchFn) return;
            if (inFlight && inFlightGen === gen) return;
            inFlight = true;
            inFlightGen = gen;
            const releaseInFlight = () => {
                if (inFlightGen === gen) {
                    inFlight = false;
                    inFlightGen = -1;
                }
            };
            const url = opts.buildUrl(taskId);
            let res;
            try {
                res = await fetchFn(url, { headers: { 'Accept': 'application/json' } });
            } catch (err) {
                releaseInFlight();
                if (!isCurrent(taskId, gen)) return;
                handleTransientError(taskId, gen, 'Connection lost');
                return;
            }
            if (!isCurrent(taskId, gen)) {
                releaseInFlight();
                return;
            }

            const ct = readContentType(res);
            if (isSessionExpiredResponse(res, ct)) {
                releaseInFlight();
                clearTimer();
                stopped = true;
                if (typeof opts.onSessionExpired === 'function') {
                    opts.onSessionExpired(taskId);
                }
                return;
            }

            let data = null;
            try {
                data = await res.json();
            } catch (err) {
                releaseInFlight();
                if (!isCurrent(taskId, gen)) return;
                // Invalid/HTML body despite missing content-type header -> treat as session expired.
                clearTimer();
                stopped = true;
                if (typeof opts.onSessionExpired === 'function') {
                    opts.onSessionExpired(taskId);
                }
                return;
            }
            releaseInFlight();
            if (!isCurrent(taskId, gen)) return;

            if (!res.ok || !data || !data.ok) {
                const msg = (data && data.error) ? String(data.error) : ('HTTP ' + String(res.status || 'error'));
                if (res.status === 403 || res.status === 404) {
                    clearTimer();
                    stopped = true;
                    if (typeof opts.onFatalError === 'function') {
                        opts.onFatalError(taskId, msg);
                    }
                    return;
                }
                handleTransientError(taskId, gen, msg);
                return;
            }

            // Successful poll resets backoff immediately and clears any warning banner.
            retryAttempt = 0;
            if (typeof opts.onClearBanner === 'function') {
                opts.onClearBanner(taskId);
            }

            const result = opts.onData(taskId, data);
            if (!isCurrent(taskId, gen)) return;

            if (result && result.terminal) {
                clearTimer();
                if (!finalDrainPending) {
                    finalDrainPending = true;
                    schedule(drainMs, () => {
                        pollOnce(taskId, gen);
                    });
                    return;
                }
                finalDrainPending = false;
                stopped = true;
                if (typeof opts.onFinalDone === 'function') {
                    opts.onFinalDone(taskId, data);
                }
                return;
            }

            finalDrainPending = false;
            const nextDelay = isHiddenFn() ? hiddenMs : activeMs;
            schedule(nextDelay, () => {
                pollOnce(taskId, gen);
            });
        }

        function handleTransientError(taskId, gen, reason) {
            if (!isCurrent(taskId, gen)) return;
            const delayMs = computeBackoffDelay(retryAttempt, randomFn);
            const attempt = retryAttempt;
            retryAttempt = Math.min(BACKOFF_STEPS_MS.length - 1, retryAttempt + 1);
            if (typeof opts.onTransientError === 'function') {
                opts.onTransientError(taskId, {
                    reason,
                    attempt,
                    delayMs,
                    delaySeconds: Math.max(1, Math.round(delayMs / 1000)),
                });
            }
            schedule(delayMs, () => {
                pollOnce(taskId, gen);
            });
        }

        function start(taskId) {
            clearTimer();
            generation++;
            const gen = generation;
            activeTaskId = Number(taskId);
            retryAttempt = 0;
            finalDrainPending = false;
            stopped = false;
            inFlight = false;
            inFlightGen = -1;
            return pollOnce(activeTaskId, gen);
        }

        function retryNow() {
            if (stopped || activeTaskId === null) return;
            if (inFlight && inFlightGen === generation) return;
            clearTimer();
            return pollOnce(activeTaskId, generation);
        }

        function pollIfVisible() {
            if (!stopped && activeTaskId !== null && !isHiddenFn()) {
                if (inFlight && inFlightGen === generation) return;
                clearTimer();
                return pollOnce(activeTaskId, generation);
            }
        }

        return {
            start,
            stop,
            retryNow,
            pollIfVisible,
            getActiveTaskId: () => activeTaskId,
            getRetryAttempt: () => retryAttempt,
            isStopped: () => stopped,
        };
    }

    return {
        BACKOFF_STEPS_MS,
        computeBackoffDelay,
        isSessionExpiredResponse,
        createPoller,
    };
});
