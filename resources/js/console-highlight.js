/**
 * Semantic console log highlighter for upgrade reports, DIFF banners,
 * and PRE-FLIGHT PASS/FAIL blocks (DOM-only, zero innerHTML).
 */
(function (global) {
    'use strict';

    const TOKEN_RE = /\b(PoE Lost|PoE New|New\/Changed|Before|After|UP|DOWN|Missing|MISSING|Lost|LOST|Failed|FAILED|Fail|FAIL|Invalid|INVALID|Valid|VALID|Passed|PASSED|Pass|PASS)\b/g;

    function semanticConsoleClass(token) {
        const t = String(token || '').toLowerCase();
        if (t === 'before') return 'sem-hl-before';
        if (t === 'after') return 'sem-hl-after';
        if (t === 'up') return 'sem-hl-up';
        if (t === 'down') return 'sem-hl-down';
        if (t === 'missing' || t === 'lost' || t === 'failed' || t === 'fail' || t === 'invalid' || t === 'poe lost') return 'sem-hl-bad';
        if (t === 'new/changed' || t === 'new' || t === 'poe new') return 'sem-hl-change';
        if (t === 'valid' || t === 'passed' || t === 'pass') return 'sem-hl-good';
        return '';
    }

    function applySemanticConsoleColors(lineEl, doc) {
        if (!lineEl) return;
        const d = doc || (typeof document !== 'undefined' ? document : null);
        const fullText = lineEl.textContent || '';
        if (fullText.indexOf('BEFORE VS. AFTER REPORT') !== -1 && lineEl.classList) {
            lineEl.classList.add('sem-console-title');
        }
        if (/^\s*-?\s*DIFF\s*-/.test(fullText) && lineEl.classList) {
            lineEl.classList.add('sem-console-diff');
        }
        const prevLine = lineEl.previousElementSibling;
        const prevWasResult = !!(prevLine && prevLine.classList && prevLine.classList.contains('sem-console-result-line'));
        const isResultLine = /PRE-FLIGHT\s+(PASS|FAIL)\b/i.test(fullText)
            || (prevWasResult && /^\s+\S/.test(fullText) && !/^\s*(ok:|changed:|failed=|TASK \[|PLAY RECAP)/.test(fullText));
        if (isResultLine && lineEl.classList) {
            lineEl.classList.add('sem-console-result-line');
        }
        if (!d || typeof d.createTreeWalker !== 'function') return;

        const showText = typeof NodeFilter !== 'undefined' ? NodeFilter.SHOW_TEXT : 4;
        const walker = d.createTreeWalker(lineEl, showText, null);
        const textNodes = [];
        let currentNode;
        while ((currentNode = walker.nextNode())) {
            textNodes.push(currentNode);
        }
        textNodes.forEach(textNode => {
            const text = textNode.nodeValue || '';
            TOKEN_RE.lastIndex = 0;
            if (!TOKEN_RE.test(text)) return;
            TOKEN_RE.lastIndex = 0;
            const frag = d.createDocumentFragment();
            let last = 0;
            let match;
            while ((match = TOKEN_RE.exec(text)) !== null) {
                if (match.index > last) {
                    frag.appendChild(d.createTextNode(text.slice(last, match.index)));
                }
                const cls = semanticConsoleClass(match[0]);
                if (cls) {
                    const span = d.createElement('span');
                    span.className = cls;
                    span.textContent = match[0];
                    frag.appendChild(span);
                } else {
                    frag.appendChild(d.createTextNode(match[0]));
                }
                last = TOKEN_RE.lastIndex;
            }
            if (last < text.length) {
                frag.appendChild(d.createTextNode(text.slice(last)));
            }
            if (textNode.parentNode) {
                textNode.parentNode.replaceChild(frag, textNode);
            }
        });
    }

    const api = {
        semanticConsoleClass,
        applySemanticConsoleColors,
    };

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }
    global.SemaphoreModules = global.SemaphoreModules || {};
    global.SemaphoreModules.consoleHighlight = api;
})(typeof window !== 'undefined' ? window : globalThis);
